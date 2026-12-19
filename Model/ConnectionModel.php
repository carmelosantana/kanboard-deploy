<?php

namespace Kanboard\Plugin\Deploy\Model;

use DomainException;
use InvalidArgumentException;
use Kanboard\Model\ProjectModel;
use Kanboard\Plugin\Deploy\Backend\CheckResult;
use PDO;
use Pimple\Container;
use RuntimeException;
use Throwable;

final class ConnectionModel
{
    private const TABLE = 'deploy_connections';
    private const SHARES = 'deploy_connection_projects';
    private const TARGETS = 'deploy_targets';

    public function __construct(private readonly Container $container)
    {
    }

    public function create(array $input, int $actorId): int
    {
        $name = is_string($input['name'] ?? null) ? trim($input['name']) : '';
        if ($name === '' || mb_strlen($name, 'UTF-8') > 100) {
            throw new InvalidArgumentException('Invalid connection name');
        }

        $allowPrivate = in_array($input['allow_private'] ?? false, [true, 1, '1'], true);
        $url = $this->normalizeUrl($input['base_url'] ?? null, $allowPrivate);

        $ref = $input['vault_ref'] ?? null;
        if (!Ref::valid($ref)) {
            throw new InvalidArgumentException('Invalid Vault reference');
        }

        $id = $this->container['db']->table(self::TABLE)->persist([
            'name' => $name,
            'backend' => 'dokploy',
            'base_url' => $url,
            'allow_private' => (int) $allowPrivate,
            'vault_ref' => $ref,
            'created_by' => $actorId,
            'created_at' => ($this->container['deployClock'])(),
        ]);
        if ($id === false) {
            throw new RuntimeException('Could not create Deploy connection');
        }

        return (int) $id;
    }

    public function getById(int $id): ?array
    {
        return $this->container['db']->table(self::TABLE)->eq('id', $id)->findOne();
    }

    public function allForSettings(): array
    {
        $db = $this->container['db'];
        $shares = [];
        foreach ($db->table(self::SHARES)->findAll() as $share) {
            $shares[$share['connection_id']][$share['project_id']] = true;
        }

        $connections = $db->table(self::TABLE)
            ->columns('id', 'name', 'base_url', 'allow_private', 'last_check_status', 'backend_version')
            ->asc('name')->findAll();
        foreach ($connections as &$connection) {
            $connection['shares'] = $shares[$connection['id']] ?? [];
        }

        return $connections;
    }

    public function share(int $connectionId, int $projectId): void
    {
        $db = $this->container['db'];
        $onDuplicate = $db->getConnection()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'ON DUPLICATE KEY UPDATE connection_id = connection_id'
            : 'ON CONFLICT (connection_id, project_id) DO NOTHING';

        $insert = $db->execute(
            'INSERT INTO '.self::SHARES.' (connection_id, project_id)
             SELECT c.id, p.id FROM '.self::TABLE.' c CROSS JOIN '.ProjectModel::TABLE.' p
             WHERE c.id = ? AND p.id = ? '.$onDuplicate,
            [$connectionId, $projectId],
        );
        if (($insert === false || $insert->rowCount() === 0)
            && (!$db->table(self::TABLE)->eq('id', $connectionId)->exists()
                || !$db->table(ProjectModel::TABLE)->eq('id', $projectId)->exists())) {
            throw new DomainException('not_found');
        }
    }

    public function unshare(int $connectionId, int $projectId): void
    {
        $this->container['db']->table(self::SHARES)
            ->eq('connection_id', $connectionId)
            ->eq('project_id', $projectId)
            ->remove();
    }

    public function forProject(int $projectId): array
    {
        return $this->container['db']->table(self::TABLE)
            ->columns(self::TABLE.'.*')
            ->join(self::SHARES, 'connection_id', 'id')
            ->eq(self::SHARES.'.project_id', $projectId)
            ->asc(self::TABLE.'.id')
            ->findAll();
    }

    /** The connection, if it is shared with the project. */
    public function getForProject(int $projectId, int $id): ?array
    {
        return $this->container['db']->table(self::TABLE)
            ->columns(self::TABLE.'.*')
            ->join(self::SHARES, 'connection_id', 'id')
            ->eq(self::SHARES.'.project_id', $projectId)
            ->eq(self::TABLE.'.id', $id)
            ->findOne();
    }

    public function anyExists(): bool
    {
        return $this->container['db']->table(self::TABLE)->exists();
    }

    public function remove(int $id): void
    {
        $this->container['db']->table(self::TABLE)->eq('id', $id)->remove();
    }

    public function targetsCount(int $id): int
    {
        return $this->container['db']->table(self::TARGETS)->eq('connection_id', $id)->count();
    }

    /** @return list<string> Projects whose targets prevented removal. */
    public function removeIfUnused(int $id): array
    {
        $db = $this->container['db'];
        $pdo = $db->getConnection();
        $pdo->beginTransaction();
        try {
            // Lock the parent row against foreign-key inserts before checking for targets.
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $lock = $pdo->prepare('UPDATE '.self::TABLE.' SET id = id WHERE id = ?');
                $lock->execute([$id]);
                $exists = $lock->rowCount() > 0;
            } else {
                $lock = $pdo->prepare('SELECT id FROM '.self::TABLE.' WHERE id = ? FOR UPDATE');
                $lock->execute([$id]);
                $exists = $lock->fetchColumn() !== false;
            }
            $lock->closeCursor();
            if (!$exists) {
                throw new InvalidArgumentException('not_found');
            }

            $projects = [];
            if ($this->targetsCount($id) > 0) {
                $projectIds = $db->table(self::TARGETS)->eq('connection_id', $id)
                    ->distinct()->findAllByColumn('project_id');
                $projects = array_column($this->container['projectModel']->getAllByIds($projectIds), 'name');
            }
            if ($projects === []) {
                $this->remove($id);
            }
            $pdo->commit();

            return $projects;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public function recordCheck(int $id, string $status, ?CheckResult $result): void
    {
        $this->container['db']->table(self::TABLE)->eq('id', $id)->update([
            'backend_version' => $result?->version,
            'key_role' => $result?->role,
            'last_check_at' => ($this->container['deployClock'])(),
            'last_check_status' => $status,
        ]);
    }

    private function normalizeUrl(mixed $value, bool $allowPrivate): string
    {
        $url = is_string($value) ? rtrim($value, '/') : '';
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        if (
            !filter_var($url, FILTER_VALIDATE_URL) || strlen($url) > 255
            || str_contains($url, '\\')
            || isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])
            || ($scheme !== 'https' && !($scheme === 'http' && $allowPrivate))
        ) {
            throw new InvalidArgumentException('Invalid connection URL');
        }
        $host = trim($parts['host'], '[]');
        if ($scheme === 'http' && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
            throw new DomainException('insecure_url');
        }

        return $url;
    }
}
