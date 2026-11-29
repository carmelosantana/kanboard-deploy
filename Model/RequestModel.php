<?php

namespace Kanboard\Plugin\Deploy\Model;

use Closure;
use LogicException;
use PDO;
use PDOException;
use PDOStatement;
use Pimple\Container;
use RuntimeException;
use Throwable;

final class RequestModel
{
    private const TABLE = 'deploy_requests';

    private const TRANSITIONS = [
        'pending_approval' => ['approved', 'expired', 'withdrawn', 'refused'],
        'approved' => ['queued', 'done', 'error', 'refused'],
        'queued' => ['running', 'done', 'error', 'cancelled'],
        'running' => ['done', 'error', 'cancelled'],
    ];

    private const EVENTS = [
        'requested', 'gated', 'approved', 'refused', 'expired', 'withdrawn', 'submitted',
        'matched', 'status', 'finished', 'env_written', 'cancel_sent', 'lost_run',
    ];

    private const FIXED_FIELDS = [
        'task_id', 'project_id', 'target_id', 'action', 'requested_by', 'via', 'title_token',
        'env_keys', 'env_base_hash', 'expires_at', 'created_at',
    ];

    private const MUTABLE_FIELDS = [
        'approved_by', 'approved_at', 'remote_deployment_id', 'started_at', 'finished_at',
        'error_code', 'log_tail', 'refreshed_at', 'sealed_values',
    ];

    public function __construct(private readonly Container $container)
    {
    }

    public function create(#[\SensitiveParameter] array $fields, array $eventData = []): int
    {
        if (! in_array($fields['status'] ?? null, ['pending_approval', 'approved'], true)) {
            throw new LogicException('bad_transition');
        }
        $this->checkFields($fields, [...self::FIXED_FIELDS, ...self::MUTABLE_FIELDS, 'status']);
        $fields['created_at'] = ($this->container['deployClock'])();

        return $this->transaction(function (PDO $pdo) use ($fields, $eventData): int {
            $columns = implode(', ', array_keys($fields));
            $placeholders = implode(', ', array_fill(0, count($fields), '?'));
            $this->write($pdo, 'INSERT INTO '.self::TABLE." ($columns) VALUES ($placeholders)", $fields);
            $id = (int) $this->container['db']->getLastId();
            if ($id <= 0) {
                throw new RuntimeException('request_write_failed');
            }
            if (in_array($fields['action'], ['deploy', 'redeploy'], true) && !isset($fields['title_token'])) {
                // The token includes the generated id and is fixed before creation commits.
                $this->write($pdo, 'UPDATE '.self::TABLE.' SET title_token = ? WHERE id = ?', [
                    'kb-deploy:'.$id.':'.bin2hex(random_bytes(8)), $id,
                ]);
            }
            $this->container['deployEvents']->append($id, $fields['requested_by'], 'requested', $eventData);

            return $id;
        });
    }

    public function getById(int $id, bool $forUpdate = false): ?array
    {
        $pdo = $this->container['db']->getConnection();
        $lock = $forUpdate && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite' ? ' FOR UPDATE' : '';
        $row = $this->write($pdo, 'SELECT * FROM '.self::TABLE.' WHERE id = ?'.$lock, [$id])->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function hasInFlight(int $targetId): bool
    {
        return $this->container['db']->table(self::TABLE)
            ->eq('target_id', $targetId)
            ->in('status', ['queued', 'running'])
            ->exists();
    }

    public function countPending(int $targetId, int $requesterId): int
    {
        return $this->container['db']->table(self::TABLE)
            ->eq('target_id', $targetId)
            ->eq('status', 'pending_approval')
            ->eq('requested_by', $requesterId)
            ->gt('expires_at', ($this->container['deployClock'])())
            ->count();
    }

    public function setPendingSeal(int $id, #[\SensitiveParameter] string $blob): void
    {
        $pdo = $this->container['db']->getConnection();
        $statement = $this->write(
            $pdo,
            'UPDATE '.self::TABLE." SET sealed_values = ? WHERE id = ? AND action = 'env'"
                ." AND status = 'pending_approval' AND sealed_values IS NULL",
            ['sealed_values' => $blob, $id],
        );
        if ($statement->rowCount() !== 1) {
            throw new LogicException('stale_status');
        }
    }

    /** Call under the target lock, before submitting an env change to the backend. */
    public function preserveScrubValues(int $targetId, #[\SensitiveParameter] array $values): void
    {
        $values = array_filter($values, [Scrubber::class, 'isEnvSecret']);
        if ($values === []) {
            return;
        }

        $pdo = $this->container['db']->getConnection();
        $runs = $this->write($pdo, 'SELECT id, scrub_values FROM '.self::TABLE
            ." WHERE target_id = ? AND status IN ('queued', 'running') AND action IN ('deploy', 'redeploy')", [$targetId]);
        foreach ($runs->fetchAll(PDO::FETCH_ASSOC) as $run) {
            $id = (int) $run['id'];
            $merged = array_values(array_unique([...$this->scrubValues($run), ...$values]));
            $blob = $this->container['deploySealer']->seal($id, $merged);
            $this->write($pdo, 'UPDATE '.self::TABLE.' SET scrub_values = ? WHERE id = ?', [
                'scrub_values' => $blob, $id,
            ]);
        }
    }

    public function scrubValues(#[\SensitiveParameter] array $request): array
    {
        $blob = $request['scrub_values'];
        if ($blob === null) {
            return [];
        }
        $blob = is_resource($blob) ? stream_get_contents($blob) : $blob;
        if (! is_string($blob)) {
            throw new SealError('bad_seal');
        }

        return $this->container['deploySealer']->open((int) $request['id'], $blob);
    }

    public function transition(
        int $id,
        string $to,
        ?int $actorId,
        #[\SensitiveParameter] array $set = [],
        array $eventData = [],
        ?string $event = null,
    ): void {
        $this->checkFields($set, self::MUTABLE_FIELDS);
        if ($event !== null && ! in_array($event, self::EVENTS, true)) {
            throw new LogicException('bad_event');
        }

        $this->transaction(function (PDO $pdo) use ($id, $to, $actorId, $set, $eventData, $event): void {
            $row = $this->container['db']->table(self::TABLE)->columns('status', 'action')->eq('id', $id)->findOne();
            $from = $row['status'] ?? '';
            if (! in_array($to, self::TRANSITIONS[$from] ?? [], true)) {
                throw new LogicException('bad_transition');
            }

            if (!isset(self::TRANSITIONS[$to])) {
                $set['sealed_values'] = null;
                $set['scrub_values'] = null;
            }
            $values = ['status' => $to] + $set;
            $assignments = implode(', ', array_map(static fn (string $column): string => "$column = ?", array_keys($values)));
            $statement = $this->write(
                $pdo,
                'UPDATE '.self::TABLE." SET $assignments WHERE id = ? AND status = ?",
                [...$values, $id, $from],
            );
            if ($statement->rowCount() === 0) {
                throw new LogicException('stale_status');
            }

            $event ??= match ($to) {
                'queued' => 'submitted',
                'running' => 'matched',
                'done' => $row['action'] === 'env' ? 'env_written' : 'finished',
                'error' => ($set['error_code'] ?? null) === 'lost_run' ? 'lost_run' : 'finished',
                'cancelled' => 'finished',
                default => $to,
            };
            $this->container['deployEvents']->append($id, $actorId, $event, $eventData);
        });
    }

    private function checkFields(array $fields, array $allowed): void
    {
        if (array_diff(array_keys($fields), $allowed)) {
            throw new LogicException('fixed_field');
        }
    }

    private function transaction(Closure $operation): mixed
    {
        $pdo = $this->container['db']->getConnection();
        if ($pdo->inTransaction()) {
            // An audit write can fail after the row update. Keep both atomic so
            // the caller can record a terminal error in its outer transaction.
            $pdo->exec('SAVEPOINT deploy_request_write');
            try {
                $result = $operation($pdo);
            } catch (Throwable $e) {
                $pdo->exec('ROLLBACK TO SAVEPOINT deploy_request_write');
                throw $e;
            } finally {
                $pdo->exec('RELEASE SAVEPOINT deploy_request_write');
            }

            return $result;
        }
        $pdo->beginTransaction();
        try {
            $result = $operation($pdo);
            $pdo->commit();

            return $result;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    private function write(PDO $pdo, string $sql, #[\SensitiveParameter] array $values): PDOStatement
    {
        // Bind binary data without passing sealed values through PicoDb's query logger.
        try {
            $statement = $pdo->prepare($sql);
            $position = 1;
            foreach ($values as $column => $value) {
                $type = match (true) {
                    $value === null => PDO::PARAM_NULL,
                    in_array($column, ['sealed_values', 'scrub_values'], true) => PDO::PARAM_LOB,
                    is_int($value) => PDO::PARAM_INT,
                    default => PDO::PARAM_STR,
                };
                $statement->bindValue($position++, $value, $type);
            }
            $statement->execute();

            return $statement;
        } catch (PDOException) {
            throw new RuntimeException('request_write_failed');
        }
    }
}
