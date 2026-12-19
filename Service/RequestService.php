<?php

namespace Kanboard\Plugin\Deploy\Service;

use Closure;
use DomainException;
use Kanboard\Plugin\Deploy\Backend\BackendException;
use Kanboard\Plugin\Deploy\Backend\BackendInterface;
use Kanboard\Plugin\Deploy\Model\Access;
use Kanboard\Plugin\Deploy\Model\EnvDiff;
use Kanboard\Plugin\Deploy\Model\KeyUnavailable;
use Kanboard\Plugin\Deploy\Model\SealError;
use Kanboard\Plugin\Deploy\Model\TaskNotes;
use Pimple\Container;
use Throwable;

final class RequestService
{
    private const NOT_PERMITTED = -32001;
    private const BACKEND_UNAVAILABLE = -32002;
    private const CONFLICT = -32003;
    private const PENDING_LIMIT = 5;

    private readonly Access $access;
    private readonly TaskNotes $notes;

    public function __construct(private readonly Container $container, ?TaskNotes $notes = null)
    {
        $this->access = new Access($container);
        $this->notes = $notes ?? new TaskNotes($container);
    }

    public function run(int $userId, int $taskId, int $targetId, bool $redeploy): array
    {
        return $this->create($userId, $taskId, $targetId, $redeploy ? 'redeploy' : 'deploy');
    }

    public function env(
        int $userId,
        int $taskId,
        int $targetId,
        #[\SensitiveParameter] array $set,
        array $unset,
    ): array {
        return $this->create($userId, $taskId, $targetId, 'env', $set, $unset);
    }

    private function create(
        int $userId,
        int $taskId,
        int $targetId,
        string $action,
        #[\SensitiveParameter] ?array $set = null,
        array $unset = [],
    ): array {
        $this->authorize($this->access->canRequest($userId, $taskId, $targetId));
        $envKeys = $set === null ? null : json_encode(EnvDiff::keys($set, $unset), JSON_THROW_ON_ERROR);
        // A protected deploy only files a request, so it needs no key yet.
        $needsKey = $set !== null || !$this->container['db']->table('deploy_targets')
            ->eq('id', $targetId)->eq('protected', 1)->exists();
        $notes = [];
        $result = $this->container['deployTargets']->withLock($targetId, function (?array $target) use (
            $userId, $taskId, $targetId, $action, $set, $envKeys, &$notes,
        ): array|Throwable {
            $this->authorize($this->access->canRequest($userId, $taskId, $targetId));
            $snapshot = $this->snapshot($target);
            $protected = $snapshot['protected'];
            $requests = $this->container['deployRequests'];
            if ($protected && $requests->countPending($targetId, $userId) >= self::PENDING_LIMIT) {
                throw new DomainException('pending_limit', self::CONFLICT);
            }
            $status = $protected ? 'pending_approval' : 'approved';
            $expiresAt = $protected ? ($this->container['deployClock'])() + 86400 : null;
            $fields = [
                'task_id' => $taskId,
                'project_id' => $target['project_id'],
                'target_id' => $targetId,
                'requested_by' => $userId,
                'action' => $action,
                'via' => 'api',
                'status' => $status,
                'expires_at' => $expiresAt,
            ];
            $backend = null;
            $current = null;
            if ($set !== null) {
                $fields['env_keys'] = $envKeys;
                try {
                    $backend = $this->backend($target);
                    $current = $backend->env($target);
                    $fields['env_base_hash'] = EnvDiff::hash($current);
                } catch (BackendException|KeyUnavailable $e) {
                    throw $this->backendFailure($e);
                }
            } else {
                $this->checkInFlight($targetId);
            }

            $id = $requests->create($fields, ['target' => $snapshot]);
            $notes[] = fn () => $this->notes->requested($taskId, $userId, $id, $action, $snapshot['label']);

            if ($protected) {
                if ($set !== null) {
                    try {
                        $blob = $this->container['deploySealer']->seal($id, $set);
                    } catch (SealError) {
                        throw new DomainException('seal_error', self::BACKEND_UNAVAILABLE);
                    }
                    $requests->setPendingSeal($id, $blob);
                }
                $approval = $this->notes->approval($id);
                $this->container['deployEvents']->append($id, $userId, 'gated', ['expires_at' => $expiresAt]);
                $notes[] = fn () => $this->notes->gated($taskId, $userId, $id, $approval['approve_url']);

                return ['request_id' => $id, 'status' => $status, ...$approval, 'expires_at' => $expiresAt];
            }

            return $this->executeApproved($requests->getById($id), $target, $userId, $notes, $backend, $set, $current);
        }, $needsKey ? 'deploy:run' : null);

        $this->publishNotes($notes);

        return $this->executionResult($result);
    }

    /**
     * ApprovalService owns the outer transaction. An in_flight conflict occurs before
     * any request write or backend call so it can roll back the approval to pending.
     * If execution throws and supplies $afterCommit, commit the terminal transition
     * before surfacing the exception. Invoke the callback after commit to publish task notes.
     */
    public function execute(int $requestId, int $actorId, ?Closure &$afterCommit = null): array
    {
        $afterCommit = null;
        $notes = [];
        $stored = $this->requestForOperation($requestId, null);
        $needsKey = $stored['status'] === 'approved' && $this->mappingHolds($stored);
        $result = $this->withRequest($requestId, function (#[\SensitiveParameter] array $request, ?array $target) use (
            $actorId, &$notes,
        ): array|Throwable {
            $this->requireState($request, ['approved']);
            $this->authorize($this->access->canRequest($actorId, $request['task_id'], $request['target_id']));
            if ($request['expires_at'] !== null || (bool) $target['protected']) {
                $this->authorize($this->access->canApprove($actorId, $request));
                if ((int) $request['approved_by'] !== $actorId || $request['approved_at'] === null) {
                    throw new DomainException('step_up', self::NOT_PERMITTED);
                }
            } elseif ((int) $request['requested_by'] !== $actorId) {
                throw new DomainException('own_request_only', self::NOT_PERMITTED);
            }

            if ($request['action'] !== 'env') {
                $this->checkInFlight($request['target_id']);
            }

            if (!$this->mappingMatches($request['id'], $target)) {
                $this->finish($request, 'refused', $actorId, $notes);

                return new DomainException('mapping_changed', self::CONFLICT);
            }

            return $this->executeApproved($request, $target, $actorId, $notes);
        }, keyJobRef: $needsKey ? 'deploy:run' : null);

        $afterCommit = $this->publishNotes($notes, func_num_args() === 3);

        return $this->executionResult($result);
    }

    private function executeApproved(
        #[\SensitiveParameter] array $request,
        array $target,
        int $actorId,
        array &$notes,
        ?BackendInterface $backend = null,
        #[\SensitiveParameter] ?array $set = null,
        #[\SensitiveParameter] ?string $current = null,
    ): array|Throwable {
        $id = (int) $request['id'];
        $requests = $this->container['deployRequests'];
        $accepted = false;
        try {
            $backend ??= $this->backend($target);
            if ($request['action'] === 'env') {
                $current ??= $backend->env($target);
                if (EnvDiff::hash($current) !== $request['env_base_hash']) {
                    return $this->failExecution(
                        $request, $actorId, $notes, 'stale_env', new DomainException('stale_env', self::CONFLICT),
                    );
                }
                if ($set === null) {
                    $blob = $request['sealed_values'];
                    $blob = is_resource($blob) ? stream_get_contents($blob) : $blob;
                    if (! is_string($blob)) {
                        throw new SealError('bad_seal');
                    }
                    $set = $this->container['deploySealer']->open($id, $blob);
                }
                $keys = json_decode($request['env_keys'], true, flags: JSON_THROW_ON_ERROR);
                $unset = array_keys(array_filter($keys, static fn (array $key): bool => $key['op'] === 'unset'));
                $next = EnvDiff::apply($current, $set, $unset);
                $requests->preserveScrubValues((int) $request['target_id'], EnvDiff::values($current, array_keys($keys)));
                $backend->setEnv($target, $next);
                $accepted = true;
                $this->finish($request, 'done', $actorId, $notes, eventData: ['keys' => array_keys($keys)]);

                return ['request_id' => $id, 'status' => 'done'];
            }

            if ($request['action'] === 'redeploy') {
                $backend->redeploy($target, $request['title_token']);
            } else {
                $backend->deploy($target, $request['title_token']);
            }
            $accepted = true;
            $requests->transition($id, 'queued', $actorId);

            return ['request_id' => $id, 'status' => 'queued'];
        } catch (BackendException|KeyUnavailable|SealError $e) {
            $errorCode = match (true) {
                $e instanceof KeyUnavailable => 'key_unavailable',
                $e instanceof SealError => 'seal_error',
                default => 'backend_error',
            };

            return $this->failExecution($request, $actorId, $notes, $errorCode, $this->backendFailure($e));
        } catch (Throwable $e) {
            if (!$accepted) {
                throw $e;
            }

            return $this->failExecution($request, $actorId, $notes, 'backend_error', $e);
        }
    }

    private function failExecution(
        #[\SensitiveParameter] array $request,
        int $actorId,
        array &$notes,
        string $errorCode,
        Throwable $failure,
    ): Throwable {
        $this->finish($request, 'error', $actorId, $notes, ['error_code' => $errorCode], ['error_code' => $errorCode]);

        // Return the failure so the lock owner can commit the terminal state.
        return $failure;
    }

    public function cancel(int $userId, int $requestId): array
    {
        $request = $this->requestForOperation($requestId, $userId);
        $this->authorize($this->access->canCancel($userId, $request));
        $this->requireState($request, ['queued', 'running']);
        $notes = [];
        $result = $this->withRequest($requestId, function (#[\SensitiveParameter] array $request, ?array $target) use (
            $userId, $requestId, &$notes,
        ): array|Throwable {
            $this->authorize($this->access->canCancel($userId, $request));
            $this->requireState($request, ['queued', 'running']);
            $this->authorize($target === null || (int) $target['project_id'] !== (int) $request['project_id'] ? 'target' : null);
            try {
                $this->backend($target)->cancel($target, $request['remote_deployment_id']);
            } catch (BackendException|KeyUnavailable $e) {
                throw $this->backendFailure($e);
            }
            try {
                $this->finish($request, 'cancelled', $userId, $notes, event: 'cancel_sent');
            } catch (Throwable $e) {
                return $this->failExecution($request, $userId, $notes, 'backend_error', $e);
            }

            return ['request_id' => $requestId, 'status' => 'cancelled'];
        }, readerId: $userId, keyJobRef: 'deploy:run');
        $this->publishNotes($notes);

        return $this->executionResult($result);
    }

    public function withdraw(int $userId, int $requestId): array
    {
        $notes = [];
        $result = $this->withRequest($requestId, function (#[\SensitiveParameter] array $request) use (
            $userId, $requestId, &$notes,
        ): array {
            $this->authorize($this->access->canWithdraw($userId, $request));
            $this->requireState($request, ['pending_approval']);
            $this->finish($request, 'withdrawn', $userId, $notes);

            return ['request_id' => $requestId, 'status' => 'withdrawn'];
        }, readerId: $userId);
        $this->publishNotes($notes);

        return $result;
    }

    private function finish(
        #[\SensitiveParameter] array $request,
        string $status,
        int $actorId,
        array &$notes,
        array $set = [],
        array $eventData = [],
        ?string $event = null,
    ): void {
        $this->container['deployRequests']->transition(
            $request['id'], $status, $actorId, ['finished_at' => ($this->container['deployClock'])()] + $set, $eventData, $event,
        );
        $taskId = (int) $request['task_id'];
        $id = (int) $request['id'];
        $runId = $request['remote_deployment_id'];
        $notes[] = fn () => $this->notes->ended($taskId, $actorId, $id, $status, $runId);
    }

    private function backend(array $target): BackendInterface
    {
        $connection = $this->container['deployConnections']->getById($target['connection_id']);
        if ($connection === null) {
            throw new DomainException('target', self::NOT_PERMITTED);
        }
        $key = $this->container['deployHeldKeys']->key($connection['vault_ref'], 'deploy:run');

        return $this->container['deployBackends']->get($connection['backend'], $connection, $key);
    }

    private function backendFailure(BackendException|KeyUnavailable|SealError $e): DomainException
    {
        $reason = match (true) {
            $e instanceof KeyUnavailable => 'key_unavailable',
            $e instanceof SealError => 'seal_error',
            default => $e->reason(),
        };

        return new DomainException($reason, self::BACKEND_UNAVAILABLE);
    }

    private function withRequest(int $id, Closure $operation, ?int $readerId = null, ?string $keyJobRef = null): mixed
    {
        $request = $this->requestForOperation($id, $readerId);

        return $this->container['deployTargets']->withLock($request['target_id'], function (?array $target) use (
            $id, $operation, $readerId,
        ): mixed {
            return $operation($this->requestForOperation($id, $readerId, forUpdate: true), $target);
        }, $keyJobRef);
    }

    private function requestForOperation(int $id, ?int $readerId, bool $forUpdate = false): array
    {
        $request = $this->container['deployRequests']->getById($id, forUpdate: $forUpdate);
        if ($readerId !== null && ($request === null || !$this->access->canReadProject($readerId, (int) $request['project_id']))) {
            throw new DomainException('project', self::NOT_PERMITTED);
        }
        if ($request === null) {
            throw new DomainException('wrong_state', self::CONFLICT);
        }

        return $request;
    }

    private function snapshot(array $target): array
    {
        return [
            'service_kind' => $target['service_kind'],
            'service_id' => $target['service_id'],
            'environment_id' => $target['environment_id'],
            'protected' => (bool) $target['protected'],
            'label' => $target['label'],
        ];
    }

    /** The same check as mappingMatches, before the lock, so that a request about to be refused reads no key. */
    public function mappingHolds(#[\SensitiveParameter] array $request): bool
    {
        return $this->mappingMatches(
            (int) $request['id'],
            $this->container['db']->table('deploy_targets')->eq('id', $request['target_id'])->findOne(),
        );
    }

    public function mappingMatches(int $requestId, ?array $target): bool
    {
        if ($target === null) {
            return false;
        }

        foreach ($this->container['deployEvents']->forRequest($requestId) as $event) {
            if ($event['event'] !== 'requested') {
                continue;
            }

            $snapshot = json_decode($event['data'], true)['target'] ?? null;
            if (!is_array($snapshot)) {
                return false;
            }
            $mapping = $this->snapshot($target);
            unset($mapping['label']);
            foreach ($mapping as $field => $value) {
                if (!array_key_exists($field, $snapshot) || $snapshot[$field] !== $value) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    private function authorize(?string $denial): void
    {
        if ($denial !== null) {
            throw new DomainException($denial, self::NOT_PERMITTED);
        }
    }

    private function requireState(#[\SensitiveParameter] array $request, array $states): void
    {
        if (! in_array($request['status'], $states, true)) {
            throw new DomainException('wrong_state', self::CONFLICT);
        }
    }

    private function checkInFlight(int $targetId): void
    {
        if ($this->container['deployRequests']->hasInFlight($targetId)) {
            throw new DomainException('in_flight', self::CONFLICT);
        }
    }

    private function publishNotes(array $notes, bool $canDefer = false): ?Closure
    {
        if ($notes === []) {
            return null;
        }
        $publish = function () use ($notes): void {
            foreach ($notes as $write) {
                try {
                    $write();
                } catch (Throwable) {
                    $this->container['logger']->warning('task_note_write_failed');
                }
            }
        };
        if ($this->container['db']->getConnection()->inTransaction()) {
            if ($canDefer) {
                return $publish;
            }
            $this->container['logger']->warning('task_notes_deferred_without_callback');
            return null;
        }
        $publish();

        return null;
    }

    private function executionResult(array|Throwable $result): array
    {
        if ($result instanceof Throwable) {
            throw $result;
        }

        return $result;
    }
}
