<?php

namespace Kanboard\Plugin\Deploy\Model;

use InvalidArgumentException;
use Pimple\Container;
use Throwable;

final class KeySource
{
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
        if (!Ref::valid($ref)) {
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
            $reason = $e->reason();
            return new KeyUnavailable(is_string($reason) ? $reason : 'vault_error');
        }

        return new KeyUnavailable($e instanceof InvalidArgumentException ? 'bad_ref' : 'vault_error');
    }
}
