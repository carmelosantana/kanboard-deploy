<?php

namespace Kanboard\Plugin\Deploy\Test;

use Error;
use InvalidArgumentException;
use Kanboard\Plugin\Deploy\Model\KeyUnavailable;
use Kanboard\Plugin\Deploy\Model\Ref;
use Kanboard\Plugin\Deploy\Plugin;
use KanboardTests\units\Base;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Throwable;

require_once __DIR__.'/DeployHarness.php';

final class KeySourceTest extends Base
{
    use DeployHarness {
        tearDown as private tearDownDeploy;
    }

    private const KEY = 'test-key-0123456789abcdef';
    private const FIELD = 'sensitive-dokploy-field';
    private const REF = 'vault://42/'.self::FIELD;
    private const JOB = 'deploy:check';

    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDeploy();
        unset($this->container['deployKeySource']);

        $this->container['logger']->setLogger(new class($this->logged) extends AbstractLogger {
            public function __construct(private array &$logged)
            {
            }

            public function getLevel(): string
            {
                return 'debug';
            }

            public function log($level, $message, array $context = []): void
            {
                $this->logged[] = print_r([$message, $context], true);
            }
        });

        (new Plugin($this->container))->initialize();
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->logged as $line) {
                $this->assertFalse(str_contains($line, self::KEY), 'The logger captured the Dokploy key');
                $this->assertFalse(str_contains($line, self::FIELD), 'The logger captured the Vault ref field');
            }
        } finally {
            $this->tearDownDeploy();
        }
    }

    public function testKeyReadsAsDeployAndRevealsTheKey(): void
    {
        $vault = $this->installVault();

        $key = $this->container['deployKeySource']->key(self::REF, self::JOB);

        $this->assertTrue($key === self::KEY, 'Key source did not return the expected key');
        $this->assertSame([['Deploy', self::REF, self::JOB]], $vault->reads);
    }

    public function testKeyFailsWhenVaultIsMissing(): void
    {
        $this->assertUnavailable('vault_missing', fn () => $this->container['deployKeySource']->key(self::REF, self::JOB));
    }

    public function testStatusFailsWhenVaultIsMissing(): void
    {
        $this->assertUnavailable('vault_missing', fn () => $this->container['deployKeySource']->status(self::REF));
    }

    public function testBadRefDoesNotDescribeVault(): void
    {
        $vault = $this->installVault();

        $this->assertUnavailable('bad_ref', fn () => $this->container['deployKeySource']->status('vault://0/x'));
        $this->assertSame([], $vault->descriptions);
    }

    public function testRefPatternHasOneSource(): void
    {
        $root = dirname(__DIR__);
        $files = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            static fn (\SplFileInfo $file): bool => !$file->isDir() || $file->getFilename() !== '.git',
        ));
        $matches = [];
        $patternStart = '^'.'vault://';
        foreach ($files as $file) {
            if ($file->isFile() && str_contains(file_get_contents($file->getPathname()), $patternStart)) {
                $matches[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }
        $this->assertSame(['Model/Ref.php'], $matches);
        $this->assertSame(1, substr_count(file_get_contents($root.'/Model/Ref.php'), Ref::PATTERN));
        $this->assertTrue(Ref::valid(self::REF));
        $this->assertFalse(Ref::valid('vault://0/x'));
    }

    public function testVaultRefusalHasNoFallback(): void
    {
        $vault = $this->installVault();
        $vault->failure = new class(self::KEY.' '.self::FIELD) extends RuntimeException {
            public function reason(): string
            {
                return 'rate_limited';
            }
        };
        unset($this->container['configModel']);
        $this->container['configModel'] = fn () => $this->fail('A Vault refusal consulted config');

        $priorKey = getenv('DEPLOY_API_KEY');
        putenv('DEPLOY_API_KEY='.self::KEY);
        try {
            $this->assertUnavailable('rate_limited', fn () => $this->container['deployKeySource']->key(self::REF, self::JOB));
        } finally {
            putenv($priorKey === false ? 'DEPLOY_API_KEY' : 'DEPLOY_API_KEY='.$priorKey);
        }
        $this->assertSame([['Deploy', self::REF, self::JOB]], $vault->reads);
    }

    /** @dataProvider badRefs */
    public function testBadRefDoesNotReadVault(string $ref): void
    {
        $vault = $this->installVault();

        $this->assertUnavailable('bad_ref', fn () => $this->container['deployKeySource']->key($ref, self::JOB));
        $this->assertSame([], $vault->reads);
    }

    public static function badRefs(): array
    {
        return [
            ['vault://0/x'],
            ['vault://1/'],
            ['https://example.test/'.self::FIELD],
            ['vault://1/'.str_pad(self::FIELD, 200, 'x')],
            [self::REF."\n"],
        ];
    }

    public function testStatusDescribesWithoutReading(): void
    {
        $vault = $this->installVault();
        $source = $this->container['deployKeySource'];

        $this->assertSame('ok', $source->status(self::REF));
        $vault->descriptionReason = 'not_shared';
        $this->assertSame('not_shared', $source->status(self::REF));
        $this->assertSame([self::REF, self::REF], $vault->descriptions);
        $this->assertSame([], $vault->reads);
    }

    public function testVaultFailuresAreMappedWithoutOriginalExceptionDetails(): void
    {
        $vault = $this->installVault();
        $source = $this->container['deployKeySource'];
        $vault->failure = new InvalidArgumentException(self::KEY.' '.self::FIELD);
        $this->assertUnavailable('bad_ref', fn () => $source->key(self::REF, self::JOB));

        $vault->failure = new Error(self::KEY.' '.self::FIELD);
        $this->assertUnavailable('vault_error', fn () => $source->key(self::REF, self::JOB));
        $this->assertUnavailable('vault_error', fn () => $source->status(self::REF));
    }

    public function testNonStringVaultFailureReasonMapsToVaultError(): void
    {
        $vault = $this->installVault();
        $vault->failure = new class(self::KEY.' '.self::FIELD) extends RuntimeException {
            public function reason(): int
            {
                return 42;
            }
        };
        $source = $this->container['deployKeySource'];
        $this->assertUnavailable('vault_error', fn () => $source->key(self::REF, self::JOB));
        $this->assertUnavailable('vault_error', fn () => $source->status(self::REF));
    }

    private function assertUnavailable(string $reason, callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected the key source to throw KeyUnavailable');
        } catch (KeyUnavailable $e) {
            $this->assertSame($reason, $e->reason());
            $this->assertTrue($e->getPrevious() === null, 'The original Vault exception was retained');
            $this->assertFalse(str_contains($e->getMessage(), self::KEY), 'The exception message exposed the key');
            $this->assertFalse(str_contains($e->getMessage(), self::FIELD), 'The exception message exposed the ref field');
        }
    }

    private function installVault(): object
    {
        $vault = new class(self::KEY) {
            public array $reads = [];
            public array $descriptions = [];
            public ?Throwable $failure = null;
            public ?string $descriptionReason = null;

            public function __construct(private string $key)
            {
            }

            public function available(): bool
            {
                return true;
            }

            public function read(string $consumer, string $ref, string $jobRef): object
            {
                $this->reads[] = [$consumer, $ref, $jobRef];
                if ($this->failure !== null) {
                    throw $this->failure;
                }

                return new class($this->key) {
                    public function __construct(private string $key)
                    {
                    }

                    public function reveal(): string
                    {
                        return $this->key;
                    }
                };
            }

            public function describe(string $ref): object
            {
                $this->descriptions[] = $ref;
                if ($this->failure !== null) {
                    throw $this->failure;
                }

                return (object) ['ok' => $this->descriptionReason === null, 'reason' => $this->descriptionReason];
            }
        };
        $this->container['vaultSecrets'] = $vault;

        return $vault;
    }
}
