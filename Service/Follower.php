<?php

namespace Kanboard\Plugin\Deploy\Service;

use Closure;
use Kanboard\Plugin\Deploy\Backend\BackendException;
use Kanboard\Plugin\Deploy\Backend\BackendRegistry;
use Kanboard\Plugin\Deploy\Backend\Http\Transport;
use Kanboard\Plugin\Deploy\Model\EnvDiff;
use Kanboard\Plugin\Deploy\Model\KeyUnavailable;
use Kanboard\Plugin\Deploy\Model\Scrubber;
use Kanboard\Plugin\Deploy\Model\TaskNotes;
use PDO;
use Pimple\Container;
use RuntimeException;
use SensitiveParameterValue;
use Throwable;

final class Follower
{
    private const CURSOR = 'deploy_follow_cursor';
    private const LOST_AFTER = 600;
    private const BATCH_SIZE = 100;

    private readonly TaskNotes $notes;

    public function __construct(private readonly Container $container)
    {
        $this->notes = new TaskNotes($container);
    }

    public function run(int $deadline, string $trigger): array
    {
        $config = $this->container['configModel'];
        $cursor = (int) $config->getOption(self::CURSOR, 0);
        $last = $cursor;
        $clock = $this->container['deployClock'];
        $pdo = $this->container['db']->getConnection();
        $statement = $pdo->prepare(
            "SELECT id, target_id, status FROM deploy_requests WHERE id > ? AND (
                status IN ('queued', 'running') OR (status = 'pending_approval' AND expires_at <= ?)
            ) ORDER BY id LIMIT ".self::BATCH_SIZE,
        );
        $statement->execute([$cursor, $clock()]);
        $candidates = $statement->fetchAll(PDO::FETCH_ASSOC);
        $connections = [];

        foreach ($candidates as $candidate) {
            if ($clock() >= $deadline) {
                return $this->result('more', $cursor, $last);
            }

            $id = (int) $candidate['id'];
            $targetId = (int) $candidate['target_id'];
            try {
                if ($candidate['status'] !== 'pending_approval') {
                    // Read each connection's key once a tick, before the lock opens a transaction.
                    $connectionId = $this->container['db']->table('deploy_targets')->eq('id', $targetId)->findOneColumn('connection_id');
                    if ($connectionId) {
                        $connections[(int) $connectionId] ??= $this->connect((int) $connectionId);
                    }
                }
                $outcome = $this->container['deployTargets']->withLock(
                    $targetId,
                    function (?array $target) use ($id, $deadline, &$connections): Closure|false|null {
                        // Approval, withdrawal and cancellation use the same target lock.
                        $request = $this->container['deployRequests']->getById($id, forUpdate: true);
                        if ($request === null) {
                            return null;
                        }
                        unset($request['sealed_values']);

                        return $this->followRequest($request, $target, $deadline, $connections);
                    },
                );
            } catch (Throwable $e) {
                $reason = $e instanceof BackendException ? $e->reason() : 'backend_error';
                if (!$e instanceof BackendException) {
                    $this->container['logger']->warning(get_class($e));
                }
                $this->recordFailure($targetId, $id, $reason);
                $last = $id;
                continue;
            }
            if ($outcome === false) {
                return $this->result('more', $cursor, $last);
            }
            try {
                $outcome?->__invoke();
            } catch (Throwable) {
                $this->container['logger']->warning('task_note_write_failed');
            }
            $last = $id;
        }

        if (count($candidates) === self::BATCH_SIZE) {
            return $this->result('more', $cursor, $last);
        }

        return $this->result('done', $cursor, 0);
    }

    private function recordFailure(int $targetId, int $requestId, string $reason): void
    {
        // The failed operation has rolled back. Serialize the deduplication with other request updates.
        try {
            $this->container['deployTargets']->withLock($targetId, function () use ($requestId, $reason): void {
                $pdo = $this->container['db']->getConnection();
                $statement = $pdo->prepare(
                    "SELECT data FROM deploy_events WHERE request_id = ? AND event = 'status' ORDER BY id DESC LIMIT 1",
                );
                $statement->execute([$requestId]);
                $data = $statement->fetchColumn();
                $statement->closeCursor();
                $previous = $data === false ? null : json_decode($data, true);
                if (($previous['reason'] ?? null) !== $reason) {
                    $this->container['deployEvents']->append($requestId, null, 'status', ['reason' => $reason]);
                }
            });
        } catch (Throwable $e) {
            $this->container['logger']->warning(get_class($e));
        }
    }

    private function result(string $status, int $cursor, int $next): array
    {
        // Foreman's next tick can start in another PHP process.
        if ($cursor !== $next && !$this->container['configModel']->save([self::CURSOR => (string) $next])) {
            throw new RuntimeException('follow_cursor_write_failed');
        }

        return ['status' => $status];
    }

    /** Follow one request under the caller's target lock, without moving the job cursor. */
    public function follow(#[\SensitiveParameter] array $request, ?array $target, int $deadline): Closure|false|null
    {
        $connections = [];

        return $this->followRequest($request, $target, $deadline, $connections);
    }

    private function followRequest(
        #[\SensitiveParameter] array $request,
        ?array $target,
        int $deadline,
        #[\SensitiveParameter] array &$connections,
    ): Closure|false|null {
        $clock = $this->container['deployClock'];
        $now = $clock();
        if ($now >= $deadline) {
            return false;
        }
        if ($request['status'] === 'pending_approval' && $request['expires_at'] !== null && $request['expires_at'] <= $now) {
            return $this->finish($request, 'expired');
        }
        if (!in_array($request['status'], ['queued', 'running'], true)) {
            return null;
        }

        $id = (int) $request['id'];
        $requests = $this->container['deployRequests'];
        $events = $this->container['deployEvents'];
        $matching = $request['remote_deployment_id'] === null;

        if ($target === null) {
            return $this->finish($request, 'error', ['error_code' => 'target'], ['reason' => 'target']);
        }
        if ((int) $target['project_id'] !== (int) $request['project_id']) {
            throw new BackendException('target');
        }
        $connectionId = (int) $target['connection_id'];
        $connection = $connections[$connectionId] ??= $this->connect($connectionId);
        if (is_string($connection)) {
            throw new BackendException($connection);
        }
        if ($clock() >= $deadline) {
            return false;
        }

        [$backend, $key] = $connection;
        $run = $matching
            ? $backend->findRun($target, $request['title_token'])
            : $backend->runById($target, $request['remote_deployment_id']);
        if ($run === null) {
            $now = $clock();
            $submittedAt = max((int) $request['created_at'], (int) ($request['approved_at'] ?? 0));
            $unmatched = $matching && $now - $submittedAt >= self::LOST_AFTER;
            $missing = $request['status'] === 'running' && $request['started_at'] !== null
                && $now - (int) $request['started_at'] > self::LOST_AFTER;
            if ($unmatched || $missing) {
                $commentId = null;
                if (!$matching) {
                    $commentId = '[redacted]';
                    if ($now < $deadline) {
                        try {
                            $envValues = [...EnvDiff::values($backend->env($target)), ...$requests->scrubValues($request)];
                            $commentId = Scrubber::scrub($request['remote_deployment_id'], $key->getValue(), $envValues);
                        } catch (Throwable $e) {
                            $this->container['logger']->warning(get_class($e));
                        }
                    }
                }

                return $this->finish($request, 'error', ['error_code' => 'lost_run'], ['reason' => 'lost_run'], $commentId);
            }

            return null;
        }

        if (in_array($run->status, ['done', 'error', 'cancelled'], true)) {
            // Complete the backend reads before recording any change to the request.
            if ($clock() >= $deadline) {
                return false;
            }
            $envValues = [...EnvDiff::values($backend->env($target)), ...$requests->scrubValues($request)];
            if ($clock() >= $deadline) {
                return false;
            }
            $log = Scrubber::scrub($backend->log($run->id, Scrubber::STORED_LINES), $key->getValue(), $envValues);
            $commentId = Scrubber::scrub($run->id, $key->getValue(), $envValues);
            if ($matching) {
                $events->append($id, null, 'matched');
            }

            return $this->finish(
                $request, $run->status, ['remote_deployment_id' => $run->id, 'log_tail' => Scrubber::storedTail($log)],
                ['status' => $run->status], $commentId,
            );
        }

        if ($request['status'] === 'queued' && $run->status === 'running') {
            $requests->transition(
                $id, 'running', null, ['remote_deployment_id' => $run->id, 'started_at' => $clock()],
                ['status' => 'running'], $matching ? 'matched' : 'status',
            );
        } elseif ($matching) {
            // Dokploy can report an unrecognized state before it reports running.
            $pdo = $this->container['db']->getConnection();
            $statement = $pdo->prepare('UPDATE deploy_requests SET remote_deployment_id = ? WHERE id = ?');
            $statement->execute([$run->id, $id]);
            $events->append($id, null, 'matched');
        }

        return null;
    }

    private function connect(int $id): array|string
    {
        $connection = $this->container['deployConnections']->getById($id);
        if ($connection === null) {
            return 'target';
        }

        try {
            $key = $this->container['deployHeldKeys']->key($connection['vault_ref'], 'deploy:follow');
            $transport = ($this->container['deployFollowTransport'])($connection);
            $backend = (new BackendRegistry($this->memoizeDeployments($transport)))
                ->get($connection['backend'], $connection, $key);

            return [$backend, new SensitiveParameterValue($key)];
        } catch (KeyUnavailable) {
            return 'key_unavailable';
        } catch (BackendException $e) {
            return $e->reason();
        } catch (Throwable $e) {
            $this->container['logger']->warning(get_class($e));
            return 'backend_error';
        }
    }

    private function memoizeDeployments(Transport $transport): Transport
    {
        // Each connection gets a fresh transport wrapper on every tick.
        return new class ($transport) implements Transport {
            private array $listings = [];

            public function __construct(private readonly Transport $transport)
            {
            }

            public function get(string $url, array $query, #[\SensitiveParameter] string $key): mixed
            {
                if (!str_ends_with($url, '/api/deployment.all') && !str_ends_with($url, '/api/deployment.allByCompose')) {
                    return $this->transport->get($url, $query, $key);
                }

                $listing = serialize([$url, $query]);

                return $this->listings[$listing] ??= $this->transport->get($url, $query, $key);
            }

            public function post(string $url, array $body, #[\SensitiveParameter] string $key): mixed
            {
                return $this->transport->post($url, $body, $key);
            }
        };
    }

    private function finish(
        #[\SensitiveParameter] array $request,
        string $status,
        array $fields = [],
        array $eventData = [],
        ?string $runId = null,
    ): Closure {
        $id = (int) $request['id'];
        $finishedAt = ($this->container['deployClock'])();
        $this->container['deployRequests']->transition($id, $status, null, ['finished_at' => $finishedAt] + $fields, $eventData);

        $taskId = (int) $request['task_id'];
        $author = (int) $request['requested_by'];

        return fn () => $this->notes->ended($taskId, $author, $id, $status, $runId);
    }
}
