<?php

namespace Kanboard\Plugin\Deploy\Model;

use InvalidArgumentException;
use Pimple\Container;
use Throwable;

final class KeySource
{
    private const REF = '~^vault://[1-9][0-9]{0,9}/[A-Za-z0-9%._-]{1,128}$~D';

    public function __construct(private readonly Container $container)
    {
    }

    public function key(#[\SensitiveParameter] string $ref, string $jobRef): string
    {
        try {
            return $this->vault($ref)->read('Deploy', $ref, $jobRef)->reveal();
        } catch (Throwable $e) {
            throw $this->unavailable($e);
        }
    }

    public function status(#[\SensitiveParameter] string $ref): string
    {
        try {
            $status = $this->vault($ref)->describe($ref);

            return $status->ok ? 'ok' : $status->reason;
        } catch (Throwable $e) {
            throw $this->unavailable($e);
        }
    }

    private function vault(#[\SensitiveParameter] string $ref): object
    {
        if (preg_match(self::REF, $ref) !== 1) {
            throw new KeyUnavailable('bad_ref');
        }
        if (! isset($this->container['vaultSecrets'])) {
            throw new KeyUnavailable('vault_missing');
        }

        return $this->container['vaultSecrets'];
    }

    private function unavailable(#[\SensitiveParameter] Throwable $e): KeyUnavailable
    {
        if (is_callable([$e, 'reason'])) {
            return new KeyUnavailable($e->reason());
        }

        return new KeyUnavailable($e instanceof InvalidArgumentException ? 'bad_ref' : 'vault_error');
    }
}
