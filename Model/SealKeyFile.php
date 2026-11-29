<?php

namespace Kanboard\Plugin\Deploy\Model;

use Throwable;

/** File-backed secretbox operations. Sealer binds the request ID in the plaintext. */
final class SealKeyFile
{
    private const KEY_BYTES = 32;

    private readonly string $path;

    public function __construct(?string $path = null, private readonly ?int $expectedUid = null)
    {
        $configured = getenv('DEPLOY_SEAL_KEY_FILE');
        $this->path = $path ?? ($configured === false
            ? rtrim(self::resolve(DATA_DIR) ?? DATA_DIR, '/').'/deploy/seal.key'
            : $configured);
    }

    public function underDataDir(): bool
    {
        $directory = self::resolve(dirname($this->path));
        $data = self::resolve(DATA_DIR);

        return $directory === null || $data === null
            || $directory === $data || str_starts_with($directory, rtrim($data, '/').'/');
    }

    public function seal(int $requestId, #[\SensitiveParameter] string $plaintext): string
    {
        if ($this->underDataDir()) {
            throw new SealError('key_file_unsafe');
        }

        return $this->withKey(true, static function (#[\SensitiveParameter] string $key) use ($plaintext): string {
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            return $nonce.sodium_crypto_secretbox($plaintext, $nonce, $key);
        });
    }

    public function open(int $requestId, #[\SensitiveParameter] string $blob): string
    {
        if (! function_exists('sodium_crypto_secretbox_open')
            || strlen($blob) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            throw new SealError('bad_seal');
        }

        return $this->withKey(false, static function (#[\SensitiveParameter] string $key) use ($blob): string {
            $nonceBytes = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
            $plaintext = sodium_crypto_secretbox_open(substr($blob, $nonceBytes), substr($blob, 0, $nonceBytes), $key);
            if ($plaintext === false) {
                throw new SealError('bad_seal');
            }
            return $plaintext;
        });
    }

    private function withKey(bool $create, callable $operation): string
    {
        try {
            $key = $this->read($create);
        } catch (Throwable) {
            throw new SealError('key_file_unsafe');
        }

        try {
            return $operation($key);
        } catch (Throwable) {
            throw new SealError('bad_seal');
        } finally {
            sodium_memzero($key);
        }
    }

    private function read(bool $create): string
    {
        $uid = function_exists('posix_geteuid') ? posix_geteuid() : null;
        if ($uid === null || ! function_exists('sodium_memzero') || ! self::absolutePath($this->path)) {
            throw new SealError('key_file_unsafe');
        }

        $directory = dirname($this->path);
        $dirStat = self::statPath($directory);
        if ($dirStat === false && $create) {
            $priorUmask = umask(0077);
            try {
                @mkdir($directory, 0700);
            } finally {
                umask($priorUmask);
            }
            $dirStat = self::statPath($directory);
        }
        if ($dirStat === false || $dirStat['uid'] !== $uid || ($dirStat['mode'] & 0177777) !== 0040700) {
            throw new SealError('key_file_unsafe');
        }

        $stat = self::statPath($this->path);
        if ($stat === false && $create) {
            $this->create($directory);
            $stat = self::statPath($this->path);
        }
        $owner = $this->expectedUid ?? $uid;
        if (! self::safeKey($stat, $owner) || $stat['uid'] !== $uid || ($file = @fopen($this->path, 'rb')) === false) {
            throw new SealError('key_file_unsafe');
        }

        try {
            $opened = fstat($file);
            $current = self::statPath($this->path);
            if (! self::safeKey($opened, $uid) || ! self::safeKey($current, $uid)
                || $opened['dev'] !== $stat['dev'] || $opened['ino'] !== $stat['ino']
                || $opened['dev'] !== $current['dev'] || $opened['ino'] !== $current['ino']) {
                throw new SealError('key_file_unsafe');
            }
            $key = stream_get_contents($file, self::KEY_BYTES + 1);
            if (! is_string($key) || strlen($key) !== self::KEY_BYTES) {
                if (is_string($key)) {
                    sodium_memzero($key);
                }
                throw new SealError('key_file_unsafe');
            }
            return $key;
        } finally {
            fclose($file);
        }
    }

    private function create(string $directory): void
    {
        $resolved = realpath($directory);
        if ($resolved === false) {
            throw new SealError('key_file_unsafe');
        }
        $priorUmask = umask(0077);
        try {
            $temporary = @tempnam($resolved, '.seal-');
        } finally {
            umask($priorUmask);
        }
        if ($temporary === false) {
            throw new SealError('key_file_unsafe');
        }

        try {
            if (dirname($temporary) !== $resolved || ($file = @fopen($temporary, 'r+b')) === false) {
                throw new SealError('key_file_unsafe');
            }
            try {
                $key = random_bytes(self::KEY_BYTES);
                if (@fwrite($file, $key) !== self::KEY_BYTES || ! @fflush($file) || ! @fsync($file)) {
                    throw new SealError('key_file_unsafe');
                }
            } finally {
                if (isset($key)) {
                    sodium_memzero($key);
                }
                fclose($file);
            }

            // Publish the complete key without replacing a file created by another worker.
            @link($temporary, $this->path);
        } finally {
            @unlink($temporary);
        }
    }

    private static function safeKey(array|false $stat, int $uid): bool
    {
        return $stat !== false && ($stat['mode'] & 0177777) === 0100600
            && $stat['uid'] === $uid && $stat['size'] === self::KEY_BYTES;
    }

    private static function statPath(string $path): array|false
    {
        clearstatcache(true);
        return @lstat($path);
    }

    private static function absolutePath(string $path): bool
    {
        return str_starts_with($path, '/') && ! str_contains($path, "\0")
            && array_intersect(explode('/', $path), ['.', '..']) === [];
    }

    /** Resolve existing ancestors even before the key directory is created. */
    private static function resolve(string $path): ?string
    {
        if (! str_starts_with($path, '/') || str_contains($path, "\0")) {
            return null;
        }

        clearstatcache(true);
        $suffix = '';
        while (($resolved = realpath($path)) === false) {
            if ($path === '/') {
                return null;
            }
            $suffix = '/'.basename($path).$suffix;
            $path = dirname($path);
        }

        return rtrim($resolved, '/').$suffix ?: '/';
    }
}
