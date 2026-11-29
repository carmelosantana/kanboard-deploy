<?php

namespace Kanboard\Plugin\Deploy\Model;

use Pimple\Container;

final class SetupChecks
{
    public function __construct(private readonly Container $container)
    {
    }

    /** @return array<string, 'ok'|'warn'|'fail'> */
    public function all(): array
    {
        $sealPath = getenv('DEPLOY_SEAL_KEY_FILE');
        return [
            // Vault exposes the consumer API only while Server sharing is on.
            'vault' => isset($this->container['vaultSecrets']) ? 'ok' : 'fail',
            'foreman' => isset($this->container['foremanRegistry']) ? 'ok' : 'fail',
            'seal_key' => is_string($sealPath) && str_starts_with($sealPath, '/')
                && ! (new SealKeyFile($sealPath))->underDataDir() ? 'ok' : 'fail',
            'sodium' => extension_loaded('sodium') ? 'ok' : 'fail',
            'connections' => $this->connectionStatus(),
        ];
    }

    private function connectionStatus(): string
    {
        $db = $this->container['db'];
        if ($db->table('deploy_connections')->eq('last_check_status', 'ok')->exists()) {
            return 'ok';
        }
        if ($db->table('deploy_connections')->eq('last_check_status', 'warn_owner_key')->exists()) {
            return 'warn';
        }
        return $db->table('deploy_connections')->exists() ? 'fail' : 'warn';
    }
}
