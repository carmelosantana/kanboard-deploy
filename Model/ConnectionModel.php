<?php

namespace Kanboard\Plugin\Deploy\Model;

use DomainException;
use InvalidArgumentException;
use Kanboard\Model\ProjectModel;
use Kanboard\Plugin\Deploy\Backend\CheckResult;
use PDO;
use Pimple\Container;
use RuntimeException;

final class ConnectionModel
{
    private const TABLE = 'deploy_connections';
    private const SHARES = 'deploy_connection_projects';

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
            ->findAll();
    }

    public function remove(int $id): void
    {
        $this->container['db']->table(self::TABLE)->eq('id', $id)->remove();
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
