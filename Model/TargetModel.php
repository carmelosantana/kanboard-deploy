<?php

namespace Kanboard\Plugin\Deploy\Model;

use Closure;
use DomainException;
use InvalidArgumentException;
use PDO;
use PicoDb\SQLException;
use Pimple\Container;
use Throwable;

final class TargetModel
{
    private const TABLE = 'deploy_targets';
    private const SHARES = 'deploy_connection_projects';

    public function __construct(private readonly Container $container)
    {
    }

    public function add(
        int $projectId,
        int $connectionId,
        string $serviceKind,
        string $serviceId,
        string $environmentId,
        string $label,
        ?int $actorId,
        bool $protected = false,
    ): int {
        $db = $this->container['db'];
        $connection = $this->container['deployConnections']->getForProject($projectId, $connectionId);
        if ($connection === null) {
            throw new DomainException('connection_not_shared');
        }
        $label = trim($label);
        if ($label === '' || !mb_check_encoding($label, 'UTF-8') || mb_strlen($label, 'UTF-8') > 100) {
            throw new InvalidArgumentException('Invalid target label');
        }

        $key = $this->container['deployKeySource']->key($connection['vault_ref'], 'deploy:target');
        $backend = $this->container['deployBackends']->get($connection['backend'], $connection, $key);
        foreach ($backend->tree()->entries as $service) {
            if (
                $service['service_kind'] !== $serviceKind
                || $service['service_id'] !== $serviceId
                || $service['environment_id'] !== $environmentId
            ) {
                continue;
            }

            if ($db->table(self::TABLE)
                ->eq('project_id', $projectId)
                ->eq('connection_id', $connectionId)
                ->eq('service_id', $serviceId)
                ->eq('environment_id', $environmentId)
                ->exists()) {
                throw new DomainException('target_exists');
            }

            // The share may be revoked during the backend lookup. A service that is protected anywhere, through any
            // connection, starts protected: mapping it again must not open a way around its approval.
            try {
                $insert = $db->execute(
                    'INSERT INTO '.self::TABLE.'
                        (project_id, connection_id, service_kind, service_id, environment_id,
                         remote_project_id, label, protected, created_by, created_at)
                     SELECT project_id, connection_id, ?, ?, ?, ?, ?,
                        CASE WHEN '.(int) $protected.' = 1 OR EXISTS (
                            SELECT 1 FROM '.self::TABLE.' mapped
                            WHERE mapped.service_kind = ? AND mapped.service_id = ? AND mapped.protected = 1
                        ) THEN 1 ELSE 0 END, ?, ?
                     FROM '.self::SHARES.' WHERE project_id = ? AND connection_id = ?',
                    [
                        $serviceKind, $serviceId, $environmentId, $service['remote_project_id'], $label,
                        $serviceKind, $serviceId,
                        $actorId, ($this->container['deployClock'])(), $projectId, $connectionId,
                    ],
                );
            } catch (SQLException) {
                throw new DomainException('insert_failed');
            }
            if ($insert === false) {
                throw new DomainException('insert_failed');
            }
            if ($insert->rowCount() === 0) {
                throw new DomainException('connection_not_shared');
            }

            return $db->getLastId();
        }

        throw new DomainException('service_not_found');
    }

    /**
     * Protecting covers every target that maps the same service, in any project and through any connection: one left
     * out would deploy it without the approval. Unprotecting changes only this target.
     */
    public function setProtected(int $targetId, bool $protected, int $actorId): void
    {
        if (!(new Access($this->container))->isAppAdmin($actorId)) {
            throw new DomainException('admin_only');
        }

        $table = fn () => $this->container['db']->table(self::TABLE);
        $target = $protected ? $table()->eq('id', $targetId)->findOne() : null;
        $targets = $target === null
            ? $table()->eq('id', $targetId)
            : $table()->eq('service_kind', $target['service_kind'])->eq('service_id', $target['service_id']);
        $targets->update(['protected' => (int) $protected]);
    }

    public function forProject(int $projectId): array
    {
        return $this->container['db']->table(self::TABLE)->eq('project_id', $projectId)->asc('id')->findAll();
    }

    public function getForProject(int $projectId, int $targetId): ?array
    {
        return $this->container['db']->table(self::TABLE)
            ->eq('project_id', $projectId)
            ->eq('id', $targetId)
            ->findOne();
    }

    public function remove(int $targetId, int $actorId): void
    {
        $this->withLock($targetId, function (?array $target) use ($targetId, $actorId): void {
            // Only an administrator can unprotect, and removing the target would do the same.
            if ((int) ($target['protected'] ?? 0) === 1 && !(new Access($this->container))->isAppAdmin($actorId)) {
                throw new DomainException('protected_target');
            }
            $db = $this->container['db'];
            if ($db->table('deploy_requests')
                ->eq('target_id', $targetId)
                ->in('status', ['pending_approval', 'approved', 'queued', 'running'])
                ->exists()) {
                throw new DomainException('target_busy');
            }
            $db->table(self::TABLE)->eq('id', $targetId)->remove();
        });
    }

    /**
     * Runs the operation in a transaction that locks the target. An operation that needs the Dokploy key must name its
     * Vault job ref: the key is read before the transaction opens, so check the caller's access first.
     */
    public function withLock(int $targetId, Closure $operation, ?string $keyJobRef = null): mixed
    {
        $pdo = $this->container['db']->getConnection();
        if ($keyJobRef !== null && !$pdo->inTransaction()) {
            $ref = $this->container['db']->table('deploy_connections')
                ->join(self::TABLE, 'connection_id', 'id')
                ->eq(self::TABLE.'.id', $targetId)
                ->findOneColumn('deploy_connections.vault_ref');
            if (is_string($ref)) {
                return $this->container['deployHeldKeys']->hold($ref, $keyJobRef, fn (): mixed => $this->withLock($targetId, $operation));
            }
        }
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
            if ($sqlite) {
                // SQLite has no row locks. Acquire its write lock before reading the target.
                // P1 accepts holding that lock during backend calls.
                $pdo->prepare('UPDATE '.self::TABLE.' SET id = id WHERE id = ?')->execute([$targetId]);
            }
            $statement = $pdo->prepare('SELECT * FROM '.self::TABLE.' WHERE id = ?'.($sqlite ? '' : ' FOR UPDATE'));
            $statement->execute([$targetId]);
            $target = $statement->fetch(PDO::FETCH_ASSOC);
            $statement->closeCursor();
            $result = $operation($target === false ? null : $target);
            if ($ownsTransaction) {
                $pdo->commit();
            }

            return $result;
        } catch (Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
