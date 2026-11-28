<?php

namespace Kanboard\Plugin\Deploy\Service;

use Closure;
use Kanboard\Plugin\Deploy\Backend\BackendException;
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
    private const LOG_TAIL = 200;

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
            "SELECT id, target_id FROM deploy_requests WHERE id > ? AND (
                status IN ('queued', 'running') OR (status = 'pending_approval' AND expires_at <= ?)
            ) ORDER BY id",
        );
        $statement->execute([$cursor, $clock()]);
        $candidates = $statement->fetchAll(PDO::FETCH_ASSOC);
        $connections = [];

        foreach ($candidates as $candidate) {
            if ($clock() >= $deadline) {
                return $this->result('more', $cursor, $last);
            }

            $id = (int) $candidate['id'];
            $outcome = $this->container['deployTargets']->withLock(
                (int) $candidate['target_id'],
                function (?array $target) use ($id, $deadline, &$connections): Closure|false|null {
                    // Approval, withdrawal and cancellation use the same target lock.
                    $request = $this->container['deployRequests']->getById($id, forUpdate: true);
                    if ($request === null) {
                        return null;
                    }
                    unset($request['sealed_values']);

                    return $this->follow($request, $target, $deadline, $connections);
                },
            );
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

        return $this->result('done', $cursor, 0);
    }

    private function result(string $status, int $cursor, int $next): array
    {
        // Foreman's next tick can start in another PHP process.
        if ($cursor !== $next && !$this->container['configModel']->save([self::CURSOR => (string) $next])) {
            throw new RuntimeException('follow_cursor_write_failed');
        }

        return ['status' => $status];
    }

    private function follow(
        array $request,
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

        try {
            if ($target === null || (int) $target['project_id'] !== (int) $request['project_id']) {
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
                if ($matching && $clock() - (int) $request['created_at'] >= self::LOST_AFTER) {
                    return $this->finish($request, 'error', ['error_code' => 'lost_run'], ['reason' => 'lost_run']);
                }

                return null;
            }

            if (in_array($run->status, ['done', 'error', 'cancelled'], true)) {
                // Complete the backend reads before recording any change to the request.
                if ($clock() >= $deadline) {
                    return false;
                }
                $envValues = EnvDiff::values($backend->env($target));
                if ($clock() >= $deadline) {
                    return false;
                }
                $log = Scrubber::scrub($backend->log($run->id, self::LOG_TAIL), $key->getValue(), $envValues);
                $commentId = Scrubber::scrub($run->id, $key->getValue(), $envValues);
                if ($matching) {
                    $events->append($id, null, 'matched');
                }

                return $this->finish(
                    $request, $run->status, ['remote_deployment_id' => $run->id, 'log_tail' => $log],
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
        } catch (BackendException $e) {
            $events->append($id, null, 'status', ['reason' => $e->reason()]);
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
            $key = $this->container['deployKeySource']->key($connection['vault_ref'], 'deploy:follow');
            $backend = $this->container['deployBackends']->get($connection['backend'], $connection, $key);

            return [$backend, new SensitiveParameterValue($key)];
        } catch (KeyUnavailable) {
            return 'key_unavailable';
        } catch (BackendException $e) {
            return $e->reason();
        }
    }

    private function finish(
        array $request,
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
