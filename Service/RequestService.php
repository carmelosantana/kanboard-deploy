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

final class RequestService
{
    private const NOT_PERMITTED = -32001;
    private const BACKEND_UNAVAILABLE = -32002;
    private const CONFLICT = -32003;

    private readonly Access $access;
    private readonly TaskNotes $notes;

    public function __construct(private readonly Container $container)
    {
        $this->access = new Access($container);
        $this->notes = new TaskNotes($container);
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
        $result = $this->container['deployTargets']->withLock($targetId, function (?array $target) use (
            $userId, $taskId, $targetId, $action, $set, $unset,
        ): array|DomainException {
            $this->authorize($this->access->canRequest($userId, $taskId, $targetId));
            $snapshot = $this->snapshot($target);
            $protected = $snapshot['protected'];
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
            if ($set !== null) {
                $fields['env_keys'] = json_encode(EnvDiff::keys($set, $unset), JSON_THROW_ON_ERROR);
                try {
                    $backend = $this->backend($target);
                    $fields['env_base_hash'] = EnvDiff::hash($backend->env($target));
                } catch (BackendException|KeyUnavailable $e) {
                    throw $this->backendFailure($e);
                }
            } else {
                $this->checkInFlight($targetId);
            }

            $requests = $this->container['deployRequests'];
            $id = $requests->create($fields, ['target' => $snapshot]);
            $this->notes->requested($taskId, $userId, $id, $action, $snapshot['label']);

            if ($protected) {
                if ($set !== null) {
                    try {
                        $blob = $this->container['deploySealer']->seal($id, $set);
                    } catch (SealError) {
                        throw new DomainException('seal_error', self::BACKEND_UNAVAILABLE);
                    }
                    $requests->setPendingSeal($id, $blob);
                }
                $url = $this->notes->approvalUrl($id);
                $this->container['deployEvents']->append($id, $userId, 'gated', ['expires_at' => $expiresAt]);
                $this->notes->gated($taskId, $userId, $id, $url);

                return ['request_id' => $id, 'status' => $status, 'approve_url' => $url, 'expires_at' => $expiresAt];
            }

            return $this->executeApproved($requests->getById($id), $target, $userId, $backend, $set);
        });

        return $this->executionResult($result);
    }

    public function execute(int $requestId, int $actorId): array
    {
        $result = $this->withRequest($requestId, function (#[\SensitiveParameter] array $request, ?array $target) use (
            $actorId,
        ): array|DomainException {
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

            // The mapping can change after ApprovalService's check and before we acquire the lock.
            $requested = $this->container['deployEvents']->forRequest($request['id'])[0] ?? [];
            $snapshot = json_decode($requested['data'] ?? '{}', true, flags: JSON_THROW_ON_ERROR)['target'] ?? [];
            if (array_diff_assoc(array_diff_key($this->snapshot($target), ['label' => true]), $snapshot)) {
                throw new DomainException('mapping_changed', self::CONFLICT);
            }
            if ($request['action'] !== 'env') {
                $this->checkInFlight($request['target_id']);
            }

            return $this->executeApproved($request, $target, $actorId);
        });

        return $this->executionResult($result);
    }

    private function executeApproved(
        #[\SensitiveParameter] array $request,
        array $target,
        int $actorId,
        ?BackendInterface $backend = null,
        #[\SensitiveParameter] ?array $set = null,
    ): array|DomainException {
        $id = (int) $request['id'];
        $requests = $this->container['deployRequests'];
        try {
            $backend ??= $this->backend($target);
            if ($request['action'] === 'env') {
                $current = $backend->env($target);
                if (EnvDiff::hash($current) !== $request['env_base_hash']) {
                    return $this->failExecution(
                        $request, $actorId, 'stale_env', new DomainException('stale_env', self::CONFLICT),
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
                $backend->setEnv($target, EnvDiff::apply($current, $set, $unset));
                $this->finish($request, 'done', $actorId, eventData: ['keys' => array_keys($keys)]);

                return ['request_id' => $id, 'status' => 'done'];
            }

            if ($request['action'] === 'redeploy') {
                $backend->redeploy($target, $request['title_token']);
            } else {
                $backend->deploy($target, $request['title_token']);
            }
            $requests->transition($id, 'queued', $actorId);

            return ['request_id' => $id, 'status' => 'queued'];
        } catch (BackendException|KeyUnavailable|SealError $e) {
            $errorCode = match (true) {
                $e instanceof KeyUnavailable => 'key_unavailable',
                $e instanceof SealError => 'seal_error',
                default => 'backend_error',
            };

            return $this->failExecution($request, $actorId, $errorCode, $this->backendFailure($e));
        }
    }

    private function failExecution(
        #[\SensitiveParameter] array $request,
        int $actorId,
        string $errorCode,
        DomainException $failure,
    ): DomainException {
        $this->finish($request, 'error', $actorId, ['error_code' => $errorCode], ['error_code' => $errorCode]);

        // Commit the terminal state before surfacing the domain error to the caller.
        return $failure;
    }

    public function cancel(int $userId, int $requestId): array
    {
        return $this->withRequest($requestId, function (#[\SensitiveParameter] array $request, ?array $target) use (
            $userId, $requestId,
        ): array {
            $this->authorize($this->access->canCancel($userId, $request));
            $this->requireState($request, ['queued', 'running']);
            $this->authorize($target === null || (int) $target['project_id'] !== (int) $request['project_id'] ? 'target' : null);
            try {
                $this->backend($target)->cancel($target, $request['remote_deployment_id']);
            } catch (BackendException|KeyUnavailable $e) {
                throw $this->backendFailure($e);
            }
            $this->finish($request, 'cancelled', $userId, event: 'cancel_sent');

            return ['request_id' => $requestId, 'status' => 'cancelled'];
        });
    }

    public function withdraw(int $userId, int $requestId): array
    {
        return $this->withRequest($requestId, function (#[\SensitiveParameter] array $request) use ($userId, $requestId): array {
            $this->authorize($this->access->canWithdraw($userId, $request));
            $this->requireState($request, ['pending_approval']);
            $this->finish($request, 'withdrawn', $userId);

            return ['request_id' => $requestId, 'status' => 'withdrawn'];
        });
    }

    private function finish(
        #[\SensitiveParameter] array $request,
        string $status,
        int $actorId,
        array $set = [],
        array $eventData = [],
        ?string $event = null,
    ): void {
        $this->container['deployRequests']->transition(
            $request['id'], $status, $actorId, ['finished_at' => ($this->container['deployClock'])()] + $set, $eventData, $event,
        );
        $this->notes->ended($request['task_id'], $actorId, $request['id'], $status, $request['remote_deployment_id']);
    }

    private function backend(array $target): BackendInterface
    {
        $connection = $this->container['deployConnections']->getById($target['connection_id']);
        if ($connection === null) {
            throw new DomainException('target', self::NOT_PERMITTED);
        }
        $key = $this->container['deployKeySource']->key($connection['vault_ref'], 'deploy:run');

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

    private function withRequest(int $id, Closure $operation): mixed
    {
        $requests = $this->container['deployRequests'];
        $request = $requests->getById($id);
        if ($request === null) {
            throw new DomainException('wrong_state', self::CONFLICT);
        }

        return $this->container['deployTargets']->withLock($request['target_id'], function (?array $target) use (
            $id, $operation, $requests,
        ): mixed {
            $request = $requests->getById($id, forUpdate: true);
            if ($request === null) {
                throw new DomainException('wrong_state', self::CONFLICT);
            }

            return $operation($request, $target);
        });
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

    private function executionResult(array|DomainException $result): array
    {
        if ($result instanceof DomainException) {
            throw $result;
        }

        return $result;
    }
}
