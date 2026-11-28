<?php

namespace Kanboard\Plugin\Deploy\Test;

use Kanboard\Plugin\Deploy\Model\SealError;
use Kanboard\Plugin\Deploy\Model\SealKeyFile;
use Kanboard\Plugin\Deploy\Model\Sealer;
use KanboardTests\units\Base;
use ReflectionClass;
use ReflectionMethod;

require_once __DIR__.'/DeployHarness.php';

final class SealerTest extends Base
{
    use DeployHarness {
        tearDown as private tearDownDeploy;
    }

    private const KEY = 'test-seal-key-do-not-disclose-01';
    private const VALUES = ['TOKEN' => 'private-env-token-0001', 'BYTES' => "private-binary-\xFF\x00\n", 'EMPTY' => ''];

    private string $dir;
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDeploy();
        $this->dir = sys_get_temp_dir().'/deploy-sealer-'.bin2hex(random_bytes(12));
        mkdir($this->dir, 0700);
        $this->path = $this->dir.'/deploy/seal.key';
    }

    protected function tearDown(): void
    {
        try {
            foreach (new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            ) as $entry) {
                if ($entry->isDir() && ! $entry->isLink()) {
                    rmdir($entry->getPathname());
                } else {
                    unlink($entry->getPathname());
                }
            }
            rmdir($this->dir);
        } finally {
            $this->tearDownDeploy();
        }
    }

    public function testRegisteredSealerCreatesPrivateRandomKeyOnFirstSeal(): void
    {
        $prior = getenv('DEPLOY_SEAL_KEY_FILE');
        putenv('DEPLOY_SEAL_KEY_FILE='.$this->path);
        try {
            $sealer = $this->container['deploySealer'];
            $this->assertInstanceOf(Sealer::class, $sealer);
            $this->assertFileDoesNotExist($this->path);
            $blob = $sealer->seal(17, self::VALUES);
            $firstKey = file_get_contents($this->path);
            $this->assertSame(32, strlen($firstKey));
            $this->assertSame(0600, fileperms($this->path) & 0777);
            $this->assertSame(0700, fileperms(dirname($this->path)) & 0777);
            $this->assertTrue($sealer->open(17, $blob) === self::VALUES, 'The persisted key did not open the seal');

            $secondPath = $this->dir.'/deploy/second.key';
            (new Sealer(new SealKeyFile($secondPath)))->seal(17, self::VALUES);
            $this->assertTrue($firstKey !== file_get_contents($secondPath), 'Independent key files reused a key');
        } finally {
            putenv($prior === false ? 'DEPLOY_SEAL_KEY_FILE' : 'DEPLOY_SEAL_KEY_FILE='.$prior);
        }
    }

    public function testUnderDataDirBeforeKeyCreation(): void
    {
        $prior = getenv('DEPLOY_SEAL_KEY_FILE');
        putenv('DEPLOY_SEAL_KEY_FILE');
        try {
            $this->assertTrue((new SealKeyFile())->underDataDir());
            $this->assertFalse((new SealKeyFile($this->path))->underDataDir());
        } finally {
            putenv($prior === false ? 'DEPLOY_SEAL_KEY_FILE' : 'DEPLOY_SEAL_KEY_FILE='.$prior);
        }
    }

    public function testKeyFileExposesOnlySealingOperationsAndPathCheck(): void
    {
        $methods = (new ReflectionClass(SealKeyFile::class))->getMethods(ReflectionMethod::IS_PUBLIC);
        $names = array_map(static fn (ReflectionMethod $method): string => $method->getName(), $methods);
        $this->assertEqualsCanonicalizing(['__construct', 'underDataDir', 'seal', 'open'], $names);
    }

    /** @dataProvider unsafeFiles */
    public function testUnsafeKeyFilesAreRefused(int $mode, int $length, bool $link, bool $foreignOwner): void
    {
        mkdir(dirname($this->path), 0700);
        $original = $link ? $this->dir.'/original.key' : $this->path;
        $bytes = substr(self::KEY."\x01", 0, $length);
        file_put_contents($original, $bytes);
        chmod($original, $mode);
        if ($link) {
            symlink($original, $this->path);
        }
        $keyFile = new SealKeyFile($this->path, $foreignOwner ? posix_geteuid() + 1 : null);
        $sealer = new Sealer($keyFile);

        $this->assertSealError('key_file_unsafe', fn () => $sealer->seal(17, self::VALUES));

        $this->assertSame($link, is_link($this->path));
        $this->assertSame($mode, fileperms($original) & 0777);
        $this->assertTrue(file_get_contents($original) === $bytes, 'The refused key file was changed');
    }

    public static function unsafeFiles(): array
    {
        return [
            'group readable' => [0640, 32, false, false],
            'world readable' => [0604, 32, false, false],
            'symlink' => [0600, 32, true, false],
            'short key' => [0600, 31, false, false],
            'oversized key' => [0600, 33, false, false],
            'foreign owner' => [0600, 32, false, true],
        ];
    }

    public function testExistingPublicKeyDirectoryIsRefused(): void
    {
        $directory = dirname($this->path);
        mkdir($directory, 0700);
        chmod($directory, 0755);
        $sealer = new Sealer(new SealKeyFile($this->path));

        $this->assertSealError('key_file_unsafe', fn () => $sealer->seal(17, self::VALUES));
        $this->assertFileDoesNotExist($this->path);
        $this->assertSame(0755, fileperms($directory) & 0777);
    }

    public function testRoundTripBindsTheRequestAndRejectsTampering(): void
    {
        mkdir(dirname($this->path), 0700);
        file_put_contents($this->path, self::KEY);
        chmod($this->path, 0600);
        $sealer = new Sealer(new SealKeyFile($this->path));
        $blob = $sealer->seal(17, self::VALUES);

        $this->assertTrue($sealer->open(17, $blob) === self::VALUES, 'The sealed values did not round trip');
        foreach (array_filter(self::VALUES, static fn (string $value): bool => $value !== '') as $value) {
            $this->assertFalse(str_contains($blob, $value), 'The seal contains a plaintext env value');
        }
        $this->assertFalse(str_contains($blob, self::KEY), 'The seal contains the key');
        $this->assertSealError('bad_seal', fn () => $sealer->open(18, $blob));

        $blob[strlen($blob) - 1] = $blob[strlen($blob) - 1] ^ "\x01";
        $this->assertSealError('bad_seal', fn () => $sealer->open(17, $blob));
    }

    public function testSealerEncodesJsonAndReadsExistingPayloads(): void
    {
        $keyFile = new SealKeyFile($this->path);
        $sealer = new Sealer($keyFile);
        $values = ['TOKEN' => self::VALUES['TOKEN']];
        $blob = $sealer->seal(17, $values);

        $this->assertTrue($keyFile->open(17, $blob) === '17:'.json_encode($values), 'Unexpected sealed payload format');

        $legacyBlob = $keyFile->seal(17, '17:'.serialize($values));
        $this->assertTrue($sealer->open(17, $legacyBlob) === $values, 'An existing seal did not open');
    }

    public function testOpeningWithoutTheOriginalKeyDoesNotGenerateAReplacement(): void
    {
        $sealer = new Sealer(new SealKeyFile($this->path));
        $blob = $sealer->seal(17, self::VALUES);
        unlink($this->path);

        $this->assertSealError('key_file_unsafe', fn () => $sealer->open(17, $blob));
        $this->assertFileDoesNotExist($this->path);
    }

    private function assertSealError(string $reason, callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected a SealError');
        } catch (SealError $e) {
            $message = $e->getMessage();
            foreach ([self::KEY, ...array_values(self::VALUES)] as $secret) {
                $this->assertTrue($secret === '' || ! str_contains($message, $secret), 'A seal error exposed a secret');
            }
            $this->assertTrue($reason === $message, 'Unexpected seal error reason');
            $this->assertNull($e->getPrevious());
        }
    }
}
