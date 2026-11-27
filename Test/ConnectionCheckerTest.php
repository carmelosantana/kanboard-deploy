<?php

namespace Kanboard\Plugin\Deploy\Test;

use InvalidArgumentException;
use Kanboard\Plugin\Deploy\Backend\BackendException;
use Kanboard\Plugin\Deploy\Backend\BackendRegistry;
use Kanboard\Plugin\Deploy\Backend\CheckResult;
use Kanboard\Plugin\Deploy\Backend\Http\Transport;
use Kanboard\Plugin\Deploy\Model\ConnectionChecker;
use Kanboard\Plugin\Deploy\Model\KeyUnavailable;
use KanboardTests\units\Base;
use Psr\Log\AbstractLogger;

require_once __DIR__.'/DeployHarness.php';
require_once __DIR__.'/FakeTransport.php';

final class ConnectionCheckerTest extends Base
{
    use DeployHarness;

    private const KEY = 'test-key-0123456789abcdef';
    private const REF = 'vault://42/api-key';
    private int $connection;
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDeploy();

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

        $this->connection = (int) $this->container['db']->table('deploy_connections')->persist([
            'name' => 'Local Dokploy',
            'backend' => 'dokploy',
            'base_url' => 'https://deploy.example.test',
            'vault_ref' => self::REF,
            'created_by' => $this->users['admin'],
            'created_at' => 1763990000,
        ]);
    }

    /** @dataProvider checkStatuses */
    public function testCheckStoresVersionRoleTimeAndStatus(string $rawVersion, string $role, ?string $version, string $status): void
    {
        $transport = new FakeTransport();
        $transport->replies['/api/settings.getDokployVersion'] = $rawVersion;
        $transport->replies['/api/user.get'] = ['role' => $role, 'apiKeys' => [['key' => self::KEY]]];
        $source = $this->installKeySource();
        $checker = $this->checker($transport);

        $outcome = $checker->check($this->connection);

        $this->assertCheck($outcome, $status, $version, $role);
        $this->assertInstanceOf(CheckResult::class, $outcome['result']);
        $this->assertSame(['version' => $version, 'role' => $role, 'projects' => 1], $outcome['result']->toArray());
        $this->assertSame([[self::REF, 'deploy:check']], $source->reads);
    }

    public static function checkStatuses(): array
    {
        return [
            ['v0.31.4', 'member', '0.31.4', 'ok'],
            ['v0.31.4', 'owner', '0.31.4', 'warn_owner_key'],
            ['0.31.4', 'admin', '0.31.4', 'warn_owner_key'],
            ['v0.30.0', 'member', '0.30.0', 'ok'],
            ['v0.29.9', 'member', '0.29.9', 'version_too_old'],
            ['0.4.0', 'member', '0.4.0', 'version_too_old'],
            ['latest', 'member', null, 'version_unknown'],
        ];
    }

    public function testOverlongVersionIsRejectedBeforePersistence(): void
    {
        $transport = new FakeTransport();
        $transport->replies['/api/settings.getDokployVersion'] = '0.31.'.str_repeat('1', 64);

        $outcome = $this->checker($transport)->check($this->connection);

        $this->assertCheck($outcome, 'bad_response', null, null);
        $this->assertNull($outcome['result']);
    }

    /** @dataProvider failureStatuses */
    public function testTransportFailureMapsToStatusWithoutLeakingDetails(string $reason, string $status): void
    {
        $transport = new class($reason, self::KEY) implements Transport {
            public function __construct(private string $reason, #[\SensitiveParameter] private string $detail)
            {
            }

            public function get(string $url, array $query, #[\SensitiveParameter] string $key): mixed
            {
                throw new BackendException($this->reason, null, $this->detail);
            }

            public function post(string $url, array $body, #[\SensitiveParameter] string $key): mixed
            {
                throw new \LogicException('Unexpected POST');
            }
        };
        $checker = $this->checker($transport);
        $this->container['db']->table('deploy_connections')->eq('id', $this->connection)->update([
            'backend_version' => '0.31.4',
            'key_role' => 'member',
            'last_check_at' => 1763990000,
            'last_check_status' => 'ok',
        ]);

        $outcome = $checker->check($this->connection);

        $this->assertCheck($outcome, $status, null, null);
        $this->assertNull($outcome['result']);
    }

    public static function failureStatuses(): array
    {
        return [
            ['rate_limited', 'rate_limited'],
            ['unauthorized', 'unauthorized'],
            ['timeout', 'unreachable'],
            ['unreachable', 'unreachable'],
            ['redirect_refused', 'bad_response'],
            ['http_error', 'bad_response'],
            ['bad_response', 'bad_response'],
            ['insecure_url', 'bad_response'],
        ];
    }

    public function testUnavailableKeyFailsClosed(): void
    {
        $source = $this->installKeySource(new KeyUnavailable(self::KEY));
        $transport = new FakeTransport();
        $checker = $this->checker($transport);

        $outcome = $checker->check($this->connection);

        $this->assertCheck($outcome, 'key_unavailable', null, null);
        $this->assertNull($outcome['result']);
        $this->assertSame([[self::REF, 'deploy:check']], $source->reads);
        $this->assertSame([], $transport->requests);
    }

    public function testUnknownConnectionDoesNotReadKeyOrCallBackend(): void
    {
        $source = $this->installKeySource();
        $transport = new FakeTransport();
        $checker = $this->checker($transport);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('unknown connection');
        try {
            $checker->check($this->connection + 1);
        } finally {
            $this->assertSame([], $source->reads);
            $this->assertSame([], $transport->requests);
        }
    }

    private function checker(Transport $transport): ConnectionChecker
    {
        unset($this->container['deployBackends']);
        $this->container['deployBackends'] = new BackendRegistry($transport);

        return new ConnectionChecker($this->container);
    }

    private function installKeySource(?KeyUnavailable $failure = null): object
    {
        unset($this->container['deployKeySource']);

        return $this->container['deployKeySource'] = new class($failure, self::KEY) {
            public array $reads = [];

            public function __construct(private ?KeyUnavailable $failure, #[\SensitiveParameter] private string $key)
            {
            }

            public function key(string $ref, string $jobRef): string
            {
                $this->reads[] = [$ref, $jobRef];
                if ($this->failure !== null) {
                    throw $this->failure;
                }

                return $this->key;
            }
        };
    }

    private function assertCheck(array $outcome, string $status, ?string $version, ?string $role): void
    {
        $row = $this->container['db']->table('deploy_connections')->eq('id', $this->connection)->findOne();
        foreach (['return value' => $outcome, 'stored row' => $row, 'logs' => $this->logged] as $surface => $value) {
            $this->assertFalse(str_contains(print_r($value, true), self::KEY), 'The Dokploy key appeared in '.$surface);
        }

        $this->assertSame($status, $outcome['status']);
        $this->assertSame($status, $row['last_check_status']);
        $this->assertSame($version, $row['backend_version']);
        $this->assertSame($role, $row['key_role']);
        $this->assertSame(1764000000, (int) $row['last_check_at']);
    }
}
