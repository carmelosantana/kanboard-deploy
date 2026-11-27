<?php

namespace Kanboard\Plugin\Deploy\Test;

use Kanboard\Plugin\Deploy\Backend\BackendException;
use Kanboard\Plugin\Deploy\Backend\BackendRegistry;
use Kanboard\Plugin\Deploy\Backend\Http\Transport;
use KanboardTests\units\Base;
use Symfony\Component\Console\Tester\CommandTester;

require_once __DIR__.'/DeployHarness.php';
require_once __DIR__.'/FakeTransport.php';

final class CheckCommandTest extends Base
{
    use DeployHarness;

    private const KEY = 'test-key-0123456789abcdef';
    private int $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDeploy();

        $this->connection = (int) $this->container['db']->table('deploy_connections')->persist([
            'name' => 'Local Dokploy',
            'backend' => 'dokploy',
            'base_url' => 'https://deploy.example.test',
            'vault_ref' => 'vault://42/api-key',
            'created_by' => $this->users['admin'],
            'created_at' => 1763990000,
        ]);
    }

    public function testSuccessfulCheckPrintsVersionRoleAndEachService(): void
    {
        $transport = new FakeTransport();
        $transport->replies['/api/user.get'] = [
            'role' => 'member',
            'user' => ['apiKeys' => [['key' => self::KEY]]],
        ];

        $this->assertCommand($transport, (string) $this->connection, 0, [
            'status: ok',
            'version: 0.31.4',
            'role: member',
            'Web / Production / application Whoami (app-1)',
            'Web / Production / compose Workers (compose-1)',
        ]);
    }

    /** @dataProvider elevatedRoles */
    public function testElevatedKeyPrintsServicesAndWarning(string $role): void
    {
        $transport = new FakeTransport();
        $transport->replies['/api/user.get'] = ['role' => $role];

        $this->assertCommand($transport, (string) $this->connection, 0, [
            'status: warn_owner_key',
            'version: 0.31.4',
            'role: '.$role,
            'Web / Production / application Whoami (app-1)',
            'Web / Production / compose Workers (compose-1)',
            'warning: the key belongs to an owner or admin; use a dedicated member user',
        ]);
    }

    public static function elevatedRoles(): array
    {
        return [['owner'], ['admin']];
    }

    public function testCheckMakesExactlyThreeDokployRequests(): void
    {
        $transport = new FakeTransport();
        $transport->replies['/api/user.get'] = ['role' => 'member'];
        $this->runCommand($transport, (string) $this->connection);

        $this->assertSame([
            ['GET', '/api/settings.getDokployVersion', []],
            ['GET', '/api/user.get', []],
            ['GET', '/api/project.all', []],
        ], $transport->requests);
    }

    public function testCheckReadsTheKeyOnce(): void
    {
        $source = $this->container['deployKeySource'] = new class(self::KEY) {
            public array $reads = [];

            public function __construct(#[\SensitiveParameter] private string $key)
            {
            }

            public function key(string $ref, string $jobRef): string
            {
                $this->reads[] = [$ref, $jobRef];

                return $this->key;
            }
        };
        $transport = new FakeTransport();
        $transport->replies['/api/user.get'] = ['role' => 'member'];
        $this->runCommand($transport, (string) $this->connection);

        $this->assertSame([['vault://42/api-key', 'deploy:check']], $source->reads);
    }

    public function testCheckRedactsTheKeyFromServiceNames(): void
    {
        $transport = new FakeTransport();
        $transport->replies['/api/user.get'] = ['role' => 'member'];
        $transport->replies['/api/project.all'] = [[
            'projectId' => 'project-1',
            'name' => 'Web',
            'applications' => [[
                'applicationId' => 'app-1',
                'name' => self::KEY,
                'environmentName' => 'Production',
            ]],
        ]];

        $this->assertCommand($transport, (string) $this->connection, 0, [
            'status: ok',
            'version: 0.31.4',
            'role: member',
            'Web / Production / application [redacted] (app-1)',
        ]);
    }

    public function testFailedCheckPrintsOnlyStatusEvenWithAnErrorDetail(): void
    {
        $transport = new class implements Transport {
            public function get(string $url, array $query, #[\SensitiveParameter] string $key): mixed
            {
                throw new BackendException('unauthorized', 401, 'Remote diagnostic: '.$key);
            }

            public function post(string $url, array $body, #[\SensitiveParameter] string $key): mixed
            {
                throw new \LogicException('Unexpected POST');
            }
        };

        $this->assertCommand($transport, (string) $this->connection, 1, ['status: unauthorized']);
    }

    public function testFailedTreeReadPrintsOnlyStatus(): void
    {
        $transport = new FakeTransport();
        $transport->replies['/api/user.get'] = ['role' => 'member'];
        $transport->replies['/api/project.all'] = [['projectId' => 'project-1']];

        $this->assertCommand($transport, (string) $this->connection, 1, ['status: bad_response']);
    }

    public function testUnknownConnectionDoesNotCallBackend(): void
    {
        $transport = new FakeTransport();

        $this->assertCommand($transport, (string) ($this->connection + 1), 2, ['unknown connection']);
        $this->assertSame([], $transport->requests);
    }

    private function assertCommand(Transport $transport, string $id, int $exitCode, array $lines): void
    {
        $tester = $this->runCommand($transport, $id);
        $display = $tester->getDisplay(true);

        $this->assertFalse(str_contains($display, self::KEY), 'The Dokploy key appeared in CLI output');
        $this->assertSame($exitCode, $tester->getStatusCode());
        $this->assertSame(implode("\n", $lines)."\n", $display);
    }

    private function runCommand(Transport $transport, string $id): CommandTester
    {
        $this->container['deployBackends'] = new BackendRegistry($transport);
        $tester = new CommandTester($this->container['cli']->find('deploy:check'));
        $tester->execute(['connection_id' => $id]);

        return $tester;
    }
}
