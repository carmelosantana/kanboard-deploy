<?php

namespace Kanboard\Plugin\Deploy\Model;

use InvalidArgumentException;
use Kanboard\Plugin\Deploy\Backend\BackendException;
use Kanboard\Plugin\Deploy\Backend\CheckResult;
use Pimple\Container;
use Throwable;

final class ConnectionChecker
{
    private const MINIMUM_VERSION = '0.30.0';

    public function __construct(private readonly Container $container)
    {
    }

    /** @return array{status: string, result: ?CheckResult} */
    public function check(int $id): array
    {
        $connections = $this->container['deployConnections'];
        $connection = $connections->getById($id);
        if ($connection === null) {
            throw new InvalidArgumentException('unknown connection');
        }

        $result = null;
        try {
            $key = $this->container['deployKeySource']->key($connection['vault_ref'], 'deploy:check');
            $backend = $this->container['deployBackends']->get($connection['backend'], $connection, $key);
            $checked = $backend->check();
            if (strlen($checked->version ?? '') > 64) {
                throw new BackendException('bad_response');
            }
            $result = $checked;
            $status = match (true) {
                $result->version === null => 'version_unknown',
                version_compare($result->version, self::MINIMUM_VERSION, '<') => 'version_too_old',
                in_array($result->role, ['owner', 'admin'], true) => 'warn_owner_key',
                default => 'ok',
            };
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

        return ['status' => $status, 'result' => $result];
    }
}
