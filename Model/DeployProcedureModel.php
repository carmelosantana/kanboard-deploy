<?php

namespace Kanboard\Plugin\Deploy\Model;

use Closure;
use DomainException;
use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use JsonRPC\Exception\ResponseException;
use Kanboard\Plugin\Deploy\Backend\BackendException;
use Kanboard\Plugin\Deploy\Backend\BackendInterface;
use Kanboard\Plugin\Deploy\Service\Follower;
use Pimple\Container;
use Throwable;

final class DeployProcedureModel
{
    private const NOT_PERMITTED = -32001;
    private const BACKEND_UNAVAILABLE = -32002;
    private const CONFLICT = -32003;
    private const REFRESH_INTERVAL = 15;
    private const FOLLOW_BUDGET = 20;

    private const REASONS = [
        self::NOT_PERMITTED => [
            'role', 'project', 'target', 'self_approval', 'agent', 'own_request_only', 'step_up', 'jsonrpc_app',
        ],
        self::BACKEND_UNAVAILABLE => [
            'unauthorized', 'rate_limited', 'redirect_refused', 'http_error', 'timeout', 'unreachable',
            'bad_response', 'insecure_url', 'key_unavailable', 'version_too_old', 'seal_error',
        ],
        self::CONFLICT => ['in_flight', 'stale_env', 'expired', 'wrong_state', 'mapping_changed', 'pending_limit'],
    ];

    private const STATUSES = [
        'pending_approval', 'approved', 'queued', 'running', 'done', 'error', 'cancelled', 'withdrawn', 'expired', 'refused',
    ];

    private const SUMMARY_FIELDS = [
        'id', 'task_id', 'target_id', 'action', 'status', 'requested_by', 'approved_by', 'remote_deployment_id',
        'error_code', 'created_at', 'finished_at', 'env_keys', 'expires_at',
    ];

    private readonly Access $access;

    public function __construct(private readonly Container $container)
    {
        $this->access = new Access($container);
    }

    public function targets(mixed $projectId): array
    {
        $userId = $this->requireUser();
        $projectId = $this->positiveInt($projectId);
        $this->requireRead($userId, $projectId);

        return array_map(static fn (array $target): array => [
            'id' => (int) $target['id'],
            'project_id' => (int) $target['project_id'],
            'label' => $target['label'],
            'service_kind' => $target['service_kind'],
            'protected' => (bool) $target['protected'],
        ], $this->container['deployTargets']->forProject($projectId));
    }

    public function requests(mixed $projectId, mixed $taskId, mixed $status, mixed $limit, ?int $beforeId = null): array
    {
        $userId = $this->requireUser();
        if (($projectId === null) === ($taskId === null)
            || ($status !== null && !in_array($status, self::STATUSES, true))) {
            $this->invalidParams();
        }
        $limit = $this->positiveInt($limit, 1000);
        $query = $this->container['db']->table('deploy_requests')->columns(...self::SUMMARY_FIELDS);
        if ($taskId !== null) {
            $taskId = $this->positiveInt($taskId);
            $task = $this->container['taskFinderModel']->getById($taskId);
            if (empty($task)) {
                $this->problem(self::NOT_PERMITTED, 'project');
            }
            $projectId = (int) $task['project_id'];
            $query->eq('task_id', $taskId);
        } else {
            $projectId = $this->positiveInt($projectId);
        }
        $this->requireRead($userId, $projectId);
        // A lapsed request keeps its stored status until the follower runs. Filter by the status summary() reports.
        $now = ($this->container['deployClock'])();
        if ($status === 'expired') {
            $query->in('status', ['expired', 'pending_approval'])
                ->beginOr()->eq('status', 'expired')->lte('expires_at', $now)->closeOr();
        } elseif ($status !== null) {
            $query->eq('status', $status);
            if ($status === 'pending_approval') {
                $query->beginOr()->isNull('expires_at')->gt('expires_at', $now)->closeOr();
            }
        }
        if ($beforeId !== null) {
            $query->lt('id', $beforeId);
        }

        $rows = $query->eq('project_id', $projectId)->desc('id')->limit($limit)->findAll();

        return array_map($this->summary(...), $rows);
    }

    public function request(mixed $requestId): array
    {
        $userId = $this->requireUser();
        $requestId = $this->positiveInt($requestId);
        $request = $this->readRequest($userId, $requestId);
        if ($this->needsRefresh($request, ($this->container['deployClock'])())) {
            $following = in_array($request['status'], ['queued', 'running'], true);
            $this->call(fn () => $this->refresh($requestId, (int) $request['target_id'], $following));
            $request = $this->readRequest($userId, $requestId);
        }

        return $this->summary($request);
    }

    public function log(mixed $requestId, mixed $tail): string
    {
        $userId = $this->requireUser();
        $requestId = $this->positiveInt($requestId);
        $tail = $this->positiveInt($tail, 1000);
        $request = $this->readRequest($userId, $requestId);
        $log = $request['log_tail'] ?? '';
        if ($this->canReadLive($request, ($this->container['deployClock'])())) {
            $log = $this->call(fn (): string => $this->refreshLog($userId, $requestId, (int) $request['target_id'], $tail));
        }

        return Scrubber::tail($log, $tail, Scrubber::MAX_BYTES);
    }

    public function envKeys(mixed $targetId): array
    {
        $userId = $this->requireUser();
        $target = $this->target($this->positiveInt($targetId));
        $this->requireRead($userId, (int) $target['project_id']);
        // The names belong to the environment form, which is for members.
        $denial = $this->access->canCancel($userId, $target);
        if ($denial !== null) {
            $this->problem(self::NOT_PERMITTED, $denial);
        }

        return $this->call(fn (): array => $this->backendRead(
            $this->readableConnection($target),
            'deploy:target',
            static fn (BackendInterface $backend): array => array_keys(EnvDiff::parse($backend->env($target))['values']),
        ));
    }

    /** Used only to build the masked preview for an approver. */
    public function currentEnv(int $requestId): string
    {
        $userId = $this->requireUser();
        $request = $this->readRequest($userId, $requestId);
        $denial = $this->access->canApprove($userId, $request);
        if ($denial !== null) {
            $this->problem(self::NOT_PERMITTED, $denial);
        }

        $target = $this->container['deployTargets']->getForProject((int) $request['project_id'], (int) $request['target_id']);
        if ($target === null) {
            $this->problem(self::NOT_PERMITTED, 'target');
        }

        return $this->call(fn (): string => $this->backendRead(
            $this->readableConnection($target),
            'deploy:target',
            static fn (BackendInterface $backend): string => $backend->env($target),
        ));
    }

    public function run(mixed $taskId, mixed $targetId, mixed $redeploy): array
    {
        $userId = $this->requireUser();
        $taskId = $this->positiveInt($taskId);
        $targetId = $this->positiveInt($targetId);
        if (!is_bool($redeploy)) {
            $this->invalidParams();
        }

        return $this->call(fn (): array => $this->container['deployRequestService']->run($userId, $taskId, $targetId, $redeploy));
    }

    public function env(mixed $taskId, mixed $targetId, #[\SensitiveParameter] mixed $set, mixed $unset): array
    {
        $userId = $this->requireUser();
        $taskId = $this->positiveInt($taskId);
        $targetId = $this->positiveInt($targetId);
        if (!is_array($set) || !is_array($unset) || !array_is_list($unset) || ($set === [] && $unset === [])) {
            $this->invalidParams();
        }

        return $this->call(fn (): array => $this->container['deployRequestService']->env($userId, $taskId, $targetId, $set, $unset));
    }

    public function cancel(mixed $requestId): array
    {
        $userId = $this->requireUser();
        $requestId = $this->positiveInt($requestId);

        return $this->call(fn (): array => $this->container['deployRequestService']->cancel($userId, $requestId));
    }

    public function withdraw(mixed $requestId): array
    {
        $userId = $this->requireUser();
        $requestId = $this->positiveInt($requestId);

        return $this->call(fn (): array => $this->container['deployRequestService']->withdraw($userId, $requestId));
    }

    private function needsRefresh(#[\SensitiveParameter] array $request, int $now): bool
    {
        if ($request['refreshed_at'] !== null && $now - (int) $request['refreshed_at'] < self::REFRESH_INTERVAL) {
            return false;
        }

        return in_array($request['status'], ['queued', 'running'], true)
            || self::lapsed($request, $now);
    }

    /** Whether a pending request is past its deadline but not yet marked expired. */
    public static function lapsed(array $request, int $now): bool
    {
        return $request['status'] === 'pending_approval' && $request['expires_at'] !== null && $request['expires_at'] <= $now;
    }

    private function refresh(int $requestId, int $targetId, bool $following): void
    {
        $outcome = $this->container['deployTargets']->withLock($targetId, function (?array $target) use ($requestId): Closure|BackendException|null {
            $request = $this->container['deployRequests']->getById($requestId, forUpdate: true);
            $now = ($this->container['deployClock'])();
            if ($request === null || !$this->needsRefresh($request, $now)) {
                return null;
            }
            unset($request['sealed_values']);
            $this->markRefreshed($requestId, $now);

            try {
                $note = $this->follow($request, $target, $now);

                return $note ?: null;
            } catch (BackendException $e) {
                // Commit the attempt timestamp even when the backend is temporarily unavailable.
                return $e;
            }
        }, $following ? 'deploy:follow' : null);
        if ($outcome instanceof BackendException) {
            if ($outcome->reason() === 'target') {
                $this->problem(self::NOT_PERMITTED, 'target');
            }
            throw $outcome;
        }
        if ($outcome !== null) {
            $this->writeRefreshNote($outcome);
        }
    }

    private function follow(#[\SensitiveParameter] array $request, ?array $target, int $now): Closure|false|null
    {
        return (new Follower($this->container))->follow($request, $target, $now + self::FOLLOW_BUDGET);
    }

    private function writeRefreshNote(Closure $note): void
    {
        try {
            $note();
        } catch (Throwable) {
            $this->container['logger']->warning('task_note_write_failed');
        }
    }

    private function canReadLive(#[\SensitiveParameter] array $request, int $now): bool
    {
        return $request['status'] === 'running' && $request['remote_deployment_id'] !== null
            && $this->needsRefresh($request, $now);
    }

    private function refreshLog(int $userId, int $requestId, int $targetId, int $tail): string
    {
        $outcome = $this->container['deployTargets']->withLock($targetId, function (?array $target) use ($userId, $requestId, $tail): string|Closure|BackendException|ResponseException {
            $request = $this->readRequest($userId, $requestId, withScrubValues: true);
            $now = ($this->container['deployClock'])();
            if (!$this->canReadLive($request, $now)) {
                return $request['log_tail'] ?? '';
            }
            if ($target === null || (int) $target['project_id'] !== (int) $request['project_id']) {
                $this->problem(self::NOT_PERMITTED, 'target');
            }

            $this->markRefreshed($requestId, $now);
            try {
                $connection = $this->readableConnection($target);
                $note = $this->follow($request, $target, $now);
                if ($note instanceof Closure) {
                    // The follower recorded the final tail and deferred its task note until after commit.
                    return $note;
                }
                if ($note === false) {
                    return $request['log_tail'] ?? '';
                }

                $fetchLines = max($tail, Scrubber::STORED_LINES);
                $log = $this->call(fn (): string => $this->backendRead($connection, 'deploy:live', function (
                    BackendInterface $backend,
                    #[\SensitiveParameter] string $key,
                ) use ($target, $request, $fetchLines): string {
                    $values = [
                        ...EnvDiff::values($backend->env($target)),
                        ...$this->container['deployRequests']->scrubValues($request),
                    ];

                    return Scrubber::scrub($backend->log($request['remote_deployment_id'], $fetchLines), $key, $values, $fetchLines);
                }));
            } catch (BackendException|ResponseException $e) {
                // Keep the shared attempt timestamp when the backend is unavailable.
                return $e;
            }

            $pdo = $this->container['db']->getConnection();
            $pdo->prepare('UPDATE deploy_requests SET log_tail = ? WHERE id = ?')
                ->execute([Scrubber::storedTail($log), $requestId]);

            return $log;
        }, 'deploy:live');
        if ($outcome instanceof BackendException || $outcome instanceof ResponseException) {
            throw $outcome;
        }
        if ($outcome instanceof Closure) {
            $this->writeRefreshNote($outcome);

            return $this->readRequest($userId, $requestId)['log_tail'] ?? '';
        }

        return $outcome;
    }

    private function markRefreshed(int $requestId, int $now): void
    {
        $pdo = $this->container['db']->getConnection();
        $pdo->prepare('UPDATE deploy_requests SET refreshed_at = ? WHERE id = ?')->execute([$now, $requestId]);
    }

    private function readRequest(int $userId, int $requestId, bool $withScrubValues = false): array
    {
        $fields = [...self::SUMMARY_FIELDS, 'project_id', 'log_tail', 'refreshed_at', 'started_at'];
        if ($withScrubValues) {
            $fields[] = 'scrub_values';
        }
        $request = $this->container['db']->table('deploy_requests')
            ->columns(...$fields)
            ->eq('id', $requestId)->findOne();
        if ($request === null) {
            $this->problem(self::NOT_PERMITTED, 'project');
        }
        $this->requireRead($userId, (int) $request['project_id']);

        return $request;
    }

    private function target(int $targetId): array
    {
        $target = $this->container['db']->table('deploy_targets')->eq('id', $targetId)->findOne();
        if ($target === null) {
            $this->problem(self::NOT_PERMITTED, 'project');
        }

        return $target;
    }

    private function summary(array $request): array
    {
        $summary = array_intersect_key($request, array_flip(self::SUMMARY_FIELDS));
        foreach (['id', 'task_id', 'target_id', 'requested_by', 'approved_by', 'created_at', 'finished_at'] as $field) {
            $summary[$field] = $request[$field] === null ? null : (int) $request[$field];
        }
        $keys = json_decode($request['env_keys'] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        $summary['env_keys'] = array_map(static fn (array $key): array => ['op' => $key['op']], $keys);
        unset($summary['expires_at']);
        if (self::lapsed($request, ($this->container['deployClock'])())) {
            $summary['status'] = 'expired';
        }
        if ($summary['status'] === 'pending_approval') {
            $expiresAt = $request['expires_at'] === null ? null : (int) $request['expires_at'];
            $summary += (new TaskNotes($this->container))->approval($summary['id']) + ['expires_at' => $expiresAt];
        }

        return $summary;
    }

    private function readableConnection(array $target): array
    {
        $connection = $this->container['deployConnections']->getById((int) $target['connection_id']);
        if ($connection === null) {
            $this->problem(self::NOT_PERMITTED, 'target');
        }
        if ($connection['last_check_status'] === 'version_too_old') {
            $this->problem(self::BACKEND_UNAVAILABLE, 'version_too_old');
        }

        return $connection;
    }

    private function backendRead(array $connection, string $jobRef, Closure $operation): mixed
    {
        $key = $this->container['deployHeldKeys']->key($connection['vault_ref'], $jobRef);
        $backend = $this->container['deployBackends']->get($connection['backend'], $connection, $key);

        return $operation($backend, $key);
    }

    private function requireUser(): int
    {
        $userId = (int) $this->container['userSession']->getId();
        if ($userId <= 0 || (isset($this->container['api']) && $this->container['api']->getUsername() === 'jsonrpc')) {
            throw new AccessDeniedException();
        }

        return $userId;
    }

    private function requireRead(int $userId, int $projectId): void
    {
        if (!$this->access->canReadProject($userId, $projectId)) {
            $this->problem(self::NOT_PERMITTED, 'project');
        }
    }

    private function positiveInt(mixed $value, int $max = PHP_INT_MAX): int
    {
        if (!is_int($value) || $value < 1 || $value > $max) {
            $this->invalidParams();
        }

        return $value;
    }

    private function call(Closure $operation): mixed
    {
        try {
            return $operation();
        } catch (ResponseException $e) {
            throw $e;
        } catch (DomainException $e) {
            $this->problem($e->getCode(), $e->getMessage());
        } catch (KeyUnavailable) {
            $this->problem(self::BACKEND_UNAVAILABLE, 'key_unavailable');
        } catch (SealError) {
            $this->problem(self::BACKEND_UNAVAILABLE, 'seal_error');
        } catch (BackendException $e) {
            $this->problem(self::BACKEND_UNAVAILABLE, $e->reason());
        } catch (Throwable $e) {
            if ($e instanceof InvalidArgumentException && $e->getMessage() === 'bad_env') {
                $this->invalidParams();
            }
            $this->container['logger']->warning(get_class($e));
            throw new ResponseException('Internal error', -32603);
        }
    }

    private function invalidParams(): never
    {
        throw new ResponseException('Invalid params', -32602);
    }

    private function problem(int $code, string $reason): never
    {
        if (!in_array($reason, self::REASONS[$code] ?? [], true)) {
            throw new ResponseException('Internal error', -32603);
        }

        $message = match ($code) {
            self::NOT_PERMITTED => 'not_permitted',
            self::BACKEND_UNAVAILABLE => 'backend_unavailable',
            self::CONFLICT => 'conflict',
        };
        throw new ResponseException($message, $code, null, ['reason' => $reason]);
    }
}
