<?php

namespace Kanboard\Plugin\Deploy\Model;

use InvalidArgumentException;
use Kanboard\Plugin\Deploy\Backend\BackendException;
use Kanboard\Plugin\Deploy\Backend\CheckResult;
use Kanboard\Plugin\Deploy\Backend\Tree;
use Pimple\Container;
use Throwable;

final class ConnectionChecker
{
    private const MINIMUM_VERSION = '0.30.0';

    public function __construct(private readonly Container $container)
    {
    }

    /** @return array{status: string, result: ?CheckResult, tree?: ?Tree} */
    public function check(int $id, bool $includeTree = false): array
    {
        $connections = $this->container['deployConnections'];
        $connection = $connections->getById($id);
        if ($connection === null) {
            throw new InvalidArgumentException('unknown connection');
        }

        $result = null;
        $tree = null;
        try {
            $key = $this->container['deployKeySource']->key($connection['vault_ref'], 'deploy:check');
            $backend = $this->container['deployBackends']->get($connection['backend'], $connection, $key);
            $checked = $backend->check();
            if (strlen($checked->version ?? '') > 64) {
                throw new BackendException('bad_response');
            }
            $status = match (true) {
                $checked->version === null => 'version_unknown',
                version_compare($checked->version, self::MINIMUM_VERSION, '<') => 'version_too_old',
                in_array($checked->role, ['owner', 'admin'], true) => 'warn_owner_key',
                default => 'ok',
            };
            if ($includeTree && in_array($status, ['ok', 'warn_owner_key'], true)) {
                $tree = self::redactTree($backend->tree(), $key);
            }
            $result = $checked;
        } catch (KeyUnavailable) {
            $status = 'key_unavailable';
        } catch (BackendException $e) {
            $status = match ($e->reason()) {
                'rate_limited', 'unauthorized' => $e->reason(),
                'timeout', 'unreachable' => 'unreachable',
                default => 'bad_response',
            };
        } catch (Throwable) {
            $status = 'bad_response';
        }

        $connections->recordCheck($id, $status, $result);

        $outcome = ['status' => $status, 'result' => $result];
        if ($includeTree) {
            $outcome['tree'] = $tree;
        }

        return $outcome;
    }

    public function tree(int $id): ?Tree
    {
        $connection = $this->container['deployConnections']->getById($id);
        if ($connection === null) {
            return null;
        }

        $key = $this->container['deployKeySource']->key($connection['vault_ref'], 'deploy:target');
        try {
            $backend = $this->container['deployBackends']->get($connection['backend'], $connection, $key);

            return self::redactTree($backend->tree(), $key);
        } catch (InvalidArgumentException) {
            throw new BackendException('bad_response');
        }
    }

    private static function redactTree(Tree $tree, #[\SensitiveParameter] string $key): Tree
    {
        $entries = $tree->entries;
        foreach ($entries as &$entry) {
            foreach ($entry as $field => $value) {
                if ($value !== null) {
                    $entry[$field] = str_replace($key, '[redacted]', $value);
                }
            }
        }

        return new Tree($entries);
    }
}
