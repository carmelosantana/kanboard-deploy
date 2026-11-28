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

        $payload = serialize($values);
        $plain = $requestId.':'.$payload;
        sodium_memzero($payload);
        try {
            return $this->keyFile->withKey(true, static function (#[\SensitiveParameter] string $key) use (&$plain): string {
                $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
                return $nonce.sodium_crypto_secretbox($plain, $nonce, $key);
            });
        } catch (SealError $e) {
            throw $e;
        } catch (Throwable) {
            throw new SealError('bad_seal');
        } finally {
            sodium_memzero($plain);
        }
    }

    public function open(int $requestId, #[\SensitiveParameter] string $blob): array
    {
        try {
            $nonceBytes = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
            if (strlen($blob) < $nonceBytes + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
                throw new SealError('bad_seal');
            }
            $plain = $this->keyFile->withKey(false, static fn (#[\SensitiveParameter] string $key): string|false
                => sodium_crypto_secretbox_open(substr($blob, $nonceBytes), substr($blob, 0, $nonceBytes), $key));
            $prefix = $requestId.':';
            if ($plain === false || ! str_starts_with($plain, $prefix)) {
                throw new SealError('bad_seal');
            }
            $payload = substr($plain, strlen($prefix));
            $values = @unserialize($payload, ['allowed_classes' => false]);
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
            if (isset($plain) && $plain !== false) {
                sodium_memzero($plain);
            }
        }
    }
}
