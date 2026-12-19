<?php

namespace Kanboard\Plugin\Deploy\Test;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use JsonRPC\Server;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Deploy\Backend\BackendRegistry;
use Kanboard\Plugin\Deploy\Model\Access;
use Kanboard\Plugin\Deploy\Model\KeyUnavailable;
use Kanboard\Plugin\Deploy\Model\SealKeyFile;
use Kanboard\Plugin\Deploy\Model\Sealer;
use Kanboard\Plugin\Deploy\Plugin;
use KanboardTests\units\Base;

require_once __DIR__.'/DeployHarness.php';
require_once __DIR__.'/FakeTransport.php';

final class McpDeployTest extends Base
{
    use DeployHarness {
        tearDown as private tearDownDeploy;
    }

    private const BOARD = 'https://board.example.test/';
    private const NOW = 1764000000;
    private const OLD = 'old-env-value';
    private const SERVICE = ['service_kind' => 'application', 'service_id' => 'app-1', 'environment_id' => 'env-1', 'label' => 'Web'];

    private FakeTransport $transport;
    private int $connection;
    private int $otherConnection;
    private int $target;
    private int $task;
    private string $sealDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->container['api'] = new Server();
        $this->setUpDeploy();
        $this->setBoardUrl(self::BOARD);
        $this->sealDir = sys_get_temp_dir().'/deploy-mcp-'.bin2hex(random_bytes(12));
        mkdir($this->sealDir, 0700);
        $this->container['deploySealer'] = new Sealer(new SealKeyFile($this->sealDir.'/seal.key'));
        $this->transport = new FakeTransport();
        $this->transport->replies['/api/application.one'] = ['env' => 'OLD='.self::OLD];
        $this->container['deployBackends'] = new BackendRegistry($this->transport);

        $this->connection = $this->connection('Main server', $this->project);
        $this->otherConnection = $this->connection('Other server', $this->otherProject);
        $this->target = $this->target($this->project, 'app-9');
        $this->task = (int) $this->container['taskCreationModel']->create(['title' => 'Ship', 'project_id' => $this->project]);

        // A custom role built on project-member.
        $role = $this->container['projectRoleModel']->create($this->project, 'Shipper');
        $name = $this->container['projectRoleModel']->getById($this->project, $role)['role'];
        $this->users['custom'] = (int) $this->container['userModel']->create(['username' => 'custom']);
        $this->container['projectUserRoleModel']->addUser($this->project, $this->users['custom'], $name);
    }

    protected function tearDown(): void
    {
        unset($_SESSION['user']);
        if (isset($this->sealDir)) {
            array_map('unlink', glob($this->sealDir.'/*'));
            rmdir($this->sealDir);
        }
        $this->tearDownDeploy();
    }

    public function testToolsAreHiddenUntilAConnectionExists(): void
    {
        $plugin = new Plugin($this->container);
        $this->assertTrue($plugin->isMcpProviderEnabled());
        $this->container['db']->table('deploy_targets')->remove();
        $this->container['db']->table('deploy_connections')->remove();
        $this->assertFalse($plugin->isMcpProviderEnabled());
    }

    /** @dataProvider accessRules */
    public function testEachHandlerAppliesThePageRule(string $handler, string $lowest): void
    {
        $args = [
            'listTargets' => ['project_id' => $this->project],
            'listRequests' => ['project_id' => $this->project],
            'listConnections' => ['project_id' => $this->project],
            'listServices' => ['project_id' => $this->project, 'connection_id' => $this->connection],
            'addTarget' => ['project_id' => $this->project, 'connection_id' => $this->connection] + self::SERVICE,
            'changeEnv' => ['task_id' => $this->task, 'target_id' => $this->target, 'set' => ['MODE=live']],
        ][$handler];
        $before = $this->rows();
        $ranks = ['' => 0, 'outsider' => 0, 'viewer' => 1, 'custom' => 2, 'member' => 2, 'manager' => 3, 'admin' => 3];
        foreach ($ranks as $user => $rank) {
            if ($rank < $ranks[$lowest]) {
                $this->assertDenied($handler, $args, $user);
            }
        }
        $this->assertSame([], $this->transport->requests, 'A refused call must not reach Dokploy');
        $this->assertSame($before, $this->rows());

        foreach ($ranks as $user => $rank) {
            if ($rank >= $ranks[$lowest]) {
                $this->container['db']->table('deploy_targets')->eq('service_id', 'app-1')->remove();
                $this->assertIsArray($this->callAs($user, $handler, $args));
            }
        }
    }

    public static function accessRules(): array
    {
        return [
            ['listTargets', 'viewer'], ['listRequests', 'viewer'], ['listConnections', 'manager'],
            ['listServices', 'manager'], ['addTarget', 'manager'], ['changeEnv', 'member'],
        ];
    }

    public function testTargetsPageWithoutGapsOrRepeats(): void
    {
        $ids = [$this->target];
        foreach (range(1, 25) as $number) {
            $ids[] = $this->target($this->project, 'extra-'.$number);
        }
        $this->target($this->otherProject, 'foreign');

        $first = $this->callAs('viewer', 'listTargets', ['project_id' => $this->project]);
        $this->assertCount(25, $first['targets']);
        $this->assertSame(25, $first['next_offset']);
        $this->assertSame(['id', 'project_id', 'label', 'service_kind', 'protected'], array_keys($first['targets'][0]));
        $last = $this->callAs('viewer', 'listTargets', ['project_id' => $this->project, 'offset' => 25]);
        $this->assertNull($last['next_offset']);
        $this->assertSame($ids, array_column([...$first['targets'], ...$last['targets']], 'id'));

        $this->assertCount(26, $this->callAs('viewer', 'listTargets', ['project_id' => $this->project, 'limit' => 100])['targets']);
        foreach ([['limit' => 0], ['limit' => 101], ['offset' => -1]] as $bad) {
            $this->assertRefused('listTargets', ['project_id' => $this->project] + $bad, 'viewer', 'limit');
        }
    }

    public function testRequestsPageNewestFirstAndNeedExactlyOneScope(): void
    {
        $ids = [];
        foreach (range(1, 5) as $ignored) {
            $ids[] = $this->seed();
        }
        $pages = [];
        $cursor = [];
        do {
            $page = $this->callAs('viewer', 'listRequests', ['task_id' => $this->task, 'limit' => 2] + $cursor);
            $pages[] = array_column($page['requests'], 'id');
            $cursor = ['before_id' => $page['next_before_id']];
        } while ($page['next_before_id'] !== null);
        $this->assertSame([[$ids[4], $ids[3]], [$ids[2], $ids[1]], [$ids[0]]], $pages);

        $this->assertSame([], $this->callAs('viewer', 'listRequests', ['project_id' => $this->project, 'status' => 'done'])['requests']);
        $this->assertRefused('listRequests', [], 'viewer', 'project_id or task_id');
        $this->assertRefused('listRequests', ['project_id' => $this->project, 'task_id' => $this->task], 'viewer', 'project_id or task_id');
        $this->assertRefused('listRequests', ['project_id' => $this->project, 'limit' => 101], 'viewer', 'limit');
        $this->assertDenied('listRequests', ['task_id' => 99999], 'viewer');
    }

    public function testConnectionsShowOnlyNamesAndTheLastCheckOfThisProject(): void
    {
        $this->container['db']->table('deploy_connections')->eq('id', $this->connection)->update(['last_check_status' => 'ok']);

        $this->assertSame([
            'connections' => [['id' => $this->connection, 'name' => 'Main server', 'last_check_status' => 'ok']],
            'next_offset' => null,
        ], $this->callAs('manager', 'listConnections', ['project_id' => $this->project]));
        $this->assertSame([], $this->transport->requests);
    }

    public function testServicesPageAndComeOnlyFromASharedConnection(): void
    {
        $args = ['project_id' => $this->project, 'connection_id' => $this->connection];
        $first = $this->callAs('manager', 'listServices', $args + ['limit' => 1]);
        $this->assertSame(['services' => [[
            'service_kind' => 'application', 'service_id' => 'app-1', 'service_name' => 'Whoami',
            'environment_id' => 'env-1', 'environment_name' => 'Production', 'project_name' => 'Web',
        ]], 'next_offset' => 1], $first);
        $second = $this->callAs('manager', 'listServices', $args + ['limit' => 1, 'offset' => 1]);
        $this->assertSame(['compose-1'], array_column($second['services'], 'service_id'));
        $this->assertNull($second['next_offset']);

        $this->transport->requests = [];
        foreach ([$this->otherConnection, 99999] as $foreign) {
            $this->assertRefused('listServices', ['connection_id' => $foreign] + $args, 'manager', 'connection_not_shared');
        }
        $this->assertSame([], $this->transport->requests);
    }

    public function testServiceNamesAreBoundedAndTheKeyIsRedacted(): void
    {
        $this->transport->replies['/api/project.all'] = [['projectId' => 'p', 'name' => 'test-key-0123456789abcdef', 'environments' => [[
            'environmentId' => 'env-1', 'name' => 'Production',
            'applications' => [['applicationId' => 'app-1', 'name' => str_repeat('é', 5000)]],
        ]]]];

        [$service] = $this->callAs('manager', 'listServices', ['project_id' => $this->project, 'connection_id' => $this->connection])['services'];

        $this->assertSame(str_repeat('é', 200), $service['service_name']);
        $this->assertSame('[redacted]', $service['project_name']);
    }

    public function testAddedTargetsStartProtectedAndAnAgentCannotApproveItsOwnRequest(): void
    {
        // The agent manages the project, the highest role it can hold short of administrator.
        $agent = $this->users['agent'] = (int) $this->container['userModel']->create(['username' => 'robot']);
        $this->container['projectUserRoleModel']->addUser($this->project, $agent, Role::PROJECT_MANAGER);
        $args = ['project_id' => $this->project, 'connection_id' => $this->connection] + self::SERVICE;

        $added = $this->callAs('agent', 'addTarget', $args);
        $this->assertSame(['target_id', 'protected', 'targets_url'], array_keys($added));
        $this->assertTrue($added['protected']);
        $this->assertSame(self::BOARD.'?controller=DeployTargetController&action=index&plugin=Deploy&project_id='.$this->project, $added['targets_url']);
        $row = $this->container['deployTargets']->getForProject($this->project, $added['target_id']);
        $this->assertEquals([1, $agent], [$row['protected'], $row['created_by']]);

        $request = $this->container['api']->getProcedureHandler()
            ->executeProcedure('deployRun', ['task_id' => $this->task, 'target_id' => $added['target_id']]);
        $this->assertSame('pending_approval', $request['status']);
        $stored = $this->container['deployRequests']->getById($request['request_id']);
        $access = new Access($this->container);
        $this->assertSame('self_approval', $access->canApprove($agent, $stored));
        $this->assertSame('agent', $access->canApprove($this->users['bot'], $stored));

        $this->assertRefused('addTarget', $args, 'agent', 'target_exists');
        $this->assertRefused('addTarget', ['service_id' => 'missing'] + $args, 'agent', 'service_not_found');
        $this->assertRefused('addTarget', ['label' => ' '] + $args, 'agent', 'label');
        foreach ([$this->otherConnection, 99999] as $foreign) {
            $this->assertRefused('addTarget', ['connection_id' => $foreign] + $args, 'agent', 'connection_not_shared');
        }
    }

    public function testChangeEnvAppliesNameValueEntriesAndUnsets(): void
    {
        $args = ['task_id' => $this->task, 'target_id' => $this->target];
        $result = $this->callAs('member', 'changeEnv', $args + ['set' => ['MODE=a=b', 'EMPTY='], 'unset' => ['OLD']]);

        $this->assertSame('done', $result['status']);
        $posts = array_values(array_filter($this->transport->requests, static fn (array $r): bool => $r[0] === 'POST'));
        $this->assertSame("MODE=a=b\nEMPTY=", $posts[0][2]['env']);

        $this->container['deployTargets']->setProtected($this->target, true, $this->users['admin']);
        $pending = $this->callAs('member', 'changeEnv', $args + ['set' => ['MODE=live']]);
        $this->assertSame(['request_id', 'status', 'approve_url', 'expires_at'], array_keys($pending));
        $this->assertSame('pending_approval', $pending['status']);
    }

    /** @dataProvider credentials */
    public function testChangeEnvRefusesCredentialsAndNamesThePageForThem(array $change, string $name): void
    {
        $args = ['task_id' => $this->task, 'target_id' => $this->target] + $change;
        $page = 'controller=DeployTaskController&action=env&plugin=Deploy&task_id='.$this->task.'&target_id='.$this->target;

        $message = $this->assertRefused('changeEnv', $args, 'member', $name);
        $this->assertStringContainsString(self::BOARD.'?'.$page, $message);
        $this->assertStringNotContainsString('hunter2', $message);

        $this->setBoardUrl('');
        $message = $this->assertRefused('changeEnv', $args, 'member', 'Change env');
        $this->assertStringNotContainsString('controller=', $message);

        // The role decides first, so the refusal tells a viewer nothing.
        $this->assertDenied('changeEnv', $args, 'viewer');
        $this->assertSame([], $this->rows('deploy_requests'));
        $this->assertSame([], $this->transport->requests);
    }

    public static function credentials(): iterable
    {
        foreach (['API_KEY', 'GITHUB_TOKEN', 'ClientSecret', 'DB_PASS', 'DB_PWD', 'DB_PASSWORD', 'AWS_CREDENTIALS', 'PRIVATE_PEM', 'SENTRY_DSN', 'apikey'] as $name) {
            yield "set $name" => [['set' => ['MODE=live', $name.'=hunter2']], $name];
            yield "unset $name" => [['unset' => ['MODE', $name]], $name];
        }
        yield 'login in a URL' => [['set' => ['DATABASE_URL=postgres://app:hunter2@db/app']], 'DATABASE_URL'];
        yield 'password with a slash' => [['set' => ['DATABASE_URL=postgres://app:hun/ter2@db/app']], 'DATABASE_URL'];
        yield 'token as the URL user' => [['set' => ['REPO_URL="https://hunter2@git.example.test/x"']], 'REPO_URL'];
    }

    public function testChangeEnvAcceptsAUrlWithoutALogin(): void
    {
        $args = ['task_id' => $this->task, 'target_id' => $this->target, 'set' => ['SITE=https://example.test/@me']];
        $this->assertSame('done', $this->callAs('member', 'changeEnv', $args)['status']);
    }

    /** @dataProvider badEnv */
    public function testChangeEnvRefusesMalformedEntries(array $change): void
    {
        $this->assertStringNotContainsString('hunter2', $this->assertRefused(
            'changeEnv', ['task_id' => $this->task, 'target_id' => $this->target] + $change, 'member', '',
        ));
        $this->assertSame([], $this->rows('deploy_requests'));
        $this->assertSame([], $this->transport->requests);
    }

    public static function badEnv(): array
    {
        return [
            'nothing' => [[]],
            'no equals sign' => [['set' => ['hunter2']]],
            'no name' => [['set' => ['=hunter2']]],
            'bad name' => [['set' => ['A-B=hunter2']]],
            'duplicate name' => [['set' => ['MODE=hunter2', 'MODE=b']]],
            'numeric name' => [['set' => ['1=hunter2']]],
            'line break' => [['set' => ["MODE=a\nAPI=hunter2"]]],
            'set and unset' => [['set' => ['MODE=hunter2'], 'unset' => ['MODE']]],
            '101 entries' => [['set' => array_map(static fn (int $n): string => "V$n=x", range(1, 101))]],
        ];
    }

    public function testChangeEnvRefusesATargetOrTaskOfAnotherProject(): void
    {
        $foreign = $this->target($this->otherProject, 'foreign');
        $otherTask = (int) $this->container['taskCreationModel']->create(['title' => 'Other', 'project_id' => $this->otherProject]);

        $this->assertRefused('changeEnv', ['task_id' => $this->task, 'target_id' => $foreign, 'set' => ['MODE=x']], 'member', 'target');
        $this->assertDenied('changeEnv', ['task_id' => $otherTask, 'target_id' => $foreign, 'set' => ['MODE=x']], 'member');
        $this->assertDenied('changeEnv', ['task_id' => 99999, 'target_id' => $this->target, 'set' => ['MODE=x']], 'member');
        $this->assertSame([], $this->transport->requests);
    }

    public function testBackendFailuresNameTheReasonOnly(): void
    {
        $this->transport->replies['/api/project.all'] = 'nonsense';
        $services = ['project_id' => $this->project, 'connection_id' => $this->connection];
        $this->assertRefused('listServices', $services, 'manager', 'bad_response');
        $this->assertRefused('addTarget', $services + self::SERVICE, 'manager', 'bad_response');

        $this->container['deployKeySource'] = new class {
            public function key(): string
            {
                throw new KeyUnavailable('vault_error');
            }
        };
        $this->assertRefused('listServices', $services, 'manager', 'key_unavailable');
        $this->assertRefused('addTarget', $services + self::SERVICE, 'manager', 'key_unavailable');
        $this->assertRefused('changeEnv', ['task_id' => $this->task, 'target_id' => $this->target, 'set' => ['MODE=x']], 'member', 'key_unavailable');
    }

    private function callAs(string $user, string $handler, array $args): array
    {
        if ($user === '') {
            unset($_SESSION['user']);
        } else {
            $_SESSION['user'] = $this->container['userModel']->getById($this->users[$user]);
        }
        $result = (new Plugin($this->container))->getMcpHandlers()[$handler]($args);
        $this->assertNoSecrets(json_encode($result, JSON_THROW_ON_ERROR));

        return $result;
    }

    private function assertDenied(string $handler, array $args, string $user): void
    {
        try {
            $this->callAs($user, $handler, $args);
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
            return;
        }
        $this->fail("$handler did not refuse '$user'");
    }

    private function assertRefused(string $handler, array $args, string $user, string $text): string
    {
        try {
            $this->callAs($user, $handler, $args);
        } catch (InvalidArgumentException $e) {
            $this->assertNoSecrets($e->getMessage());
            $this->assertStringContainsString($text, $e->getMessage());

            return $e->getMessage();
        }
        $this->fail("$handler did not refuse the arguments");
    }

    private function assertNoSecrets(string $text): void
    {
        foreach (['test-key-0123456789abcdef', 'vault:', 'deploy.example.test', self::OLD, hash('sha256', self::OLD)] as $secret) {
            $this->assertFalse(str_contains($text, $secret), 'A handler disclosed confidential data');
        }
    }

    private function setBoardUrl(string $url): void
    {
        $this->container['configModel']->save(['application_url' => $url]);
        $this->container['memoryCache']->flush();
    }

    private function connection(string $name, int $projectId): int
    {
        $id = $this->container['deployConnections']->create([
            'name' => $name, 'base_url' => 'https://deploy.example.test', 'vault_ref' => 'vault://1/key',
        ], $this->users['admin']);
        $this->container['deployConnections']->share($id, $projectId);

        return $id;
    }

    private function target(int $projectId, string $serviceId): int
    {
        return (int) $this->container['db']->table('deploy_targets')->persist([
            'project_id' => $projectId, 'connection_id' => $this->connection, 'service_kind' => 'application',
            'service_id' => $serviceId, 'environment_id' => 'env-1', 'remote_project_id' => 'remote-1',
            'label' => $serviceId, 'created_by' => $this->users['admin'], 'created_at' => self::NOW,
        ]);
    }

    private function seed(): int
    {
        return $this->container['deployRequests']->create([
            'project_id' => $this->project, 'task_id' => $this->task, 'target_id' => $this->target, 'status' => 'pending_approval',
            'requested_by' => $this->users['member'], 'action' => 'deploy', 'via' => 'api', 'expires_at' => self::NOW + 60,
        ]);
    }

    private function rows(string ...$tables): array
    {
        $rows = [];
        foreach ($tables ?: ['deploy_targets', 'deploy_requests', 'deploy_connections'] as $table) {
            $rows = [...$rows, ...$this->container['db']->table($table)->findAll()];
        }

        return $rows;
    }
}
