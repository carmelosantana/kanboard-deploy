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
        $this->container['deployBackends'] = new BackendRegistry($transport);
        $tester = new CommandTester($this->container['cli']->find('deploy:check'));

        $actualExitCode = $tester->execute(['connection_id' => $id]);
        $display = $tester->getDisplay(true);

        $this->assertFalse(str_contains($display, self::KEY), 'The Dokploy key appeared in CLI output');
        $this->assertSame($exitCode, $actualExitCode);
        $this->assertSame(implode("\n", $lines)."\n", $display);
    }
}
