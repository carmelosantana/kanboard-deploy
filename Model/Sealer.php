<?php

namespace Kanboard\Plugin\Deploy\Model;

use Throwable;

final class Sealer
{
    public function __construct(private readonly SealKeyFile $keyFile)
    {
    }

    public function underDataDir(): bool
    {
        return $this->keyFile->underDataDir();
    }

    public function seal(int $requestId, #[\SensitiveParameter] array $values): string
    {
        if (! function_exists('sodium_crypto_secretbox') || array_filter($values, 'is_string') !== $values) {
            throw new SealError('bad_seal');
        }

        $payload = json_encode($values);
        if ($payload === false) {
            // Preserve byte strings that JSON cannot represent as UTF-8.
            $payload = serialize($values);
        }
        $plain = $requestId.':'.$payload;
        sodium_memzero($payload);
        try {
            return $this->keyFile->seal($requestId, $plain);
        } finally {
            sodium_memzero($plain);
        }
    }

    public function open(int $requestId, #[\SensitiveParameter] string $blob): array
    {
        try {
            $plain = $this->keyFile->open($requestId, $blob);
            $prefix = $requestId.':';
            if (! str_starts_with($plain, $prefix)) {
                throw new SealError('bad_seal');
            }
            $payload = substr($plain, strlen($prefix));
            $values = str_starts_with($payload, 'a:')
                ? @unserialize($payload, ['allowed_classes' => false])
                : json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($values) || array_filter($values, 'is_string') !== $values) {
                throw new SealError('bad_seal');
            }
            return $values;
        } catch (SealError $e) {
            throw $e;
        } catch (Throwable) {
            throw new SealError('bad_seal');
        } finally {
            if (isset($payload)) {
                sodium_memzero($payload);
            }
            if (isset($plain)) {
                sodium_memzero($plain);
            }
        }
    }
}
