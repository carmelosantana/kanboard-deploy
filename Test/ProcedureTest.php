<?php

namespace Kanboard\Plugin\Deploy\Test;

use JsonRPC\Exception\AccessDeniedException;
use JsonRPC\Exception\ResponseException;
use JsonRPC\Server;
use Kanboard\Plugin\Deploy\Api\DeployProcedure;
use Kanboard\Plugin\Deploy\Backend\BackendRegistry;
use Kanboard\Plugin\Deploy\Model\KeyUnavailable;
use Kanboard\Plugin\Deploy\Model\SealKeyFile;
use Kanboard\Plugin\Deploy\Model\Sealer;
use KanboardTests\units\Base;
use ReflectionClass;

require_once __DIR__.'/DeployHarness.php';
require_once __DIR__.'/FakeTransport.php';

final class ProcedureTest extends Base
{
    use DeployHarness {
        tearDown as private tearDownDeploy;
    }

    private const KEY = 'test-key-0123456789abcdef';
    private const OLD = 'old-procedure-value';
    private const NEW = 'new-procedure-value';
    private const NOW = 1764000000;

    private FakeTransport $transport;
    private int $target;
    private int $task;
    private int $otherTask;
    private int $now = self::NOW;
    private string $sealDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->container['api'] = new Server();
        $this->setUpDeploy();
        $this->container['deployClock'] = $this->container->protect(fn (): int => $this->now);
        $this->container['configModel']->save(['application_url' => 'https://board.example.test/']);
        $this->container['memoryCache']->flush();
        $this->sealDir = sys_get_temp_dir().'/deploy-procedures-'.bin2hex(random_bytes(12));
        mkdir($this->sealDir, 0700);
        $this->container['deploySealer'] = new Sealer(new SealKeyFile($this->sealDir.'/seal.key'));
        $this->transport = new FakeTransport();
        $this->transport->replies['/api/application.one'] = ['env' => 'OLD='.self::OLD."\nEMPTY=\n"];
        $this->container['deployBackends'] = new BackendRegistry($this->transport);
        $this->container['deployFollowTransport'] = $this->container->protect(fn (): FakeTransport => $this->transport);

        $connection = $this->container['deployConnections']->create([
            'name' => 'Dokploy', 'base_url' => 'https://deploy.example.test', 'vault_ref' => 'vault://1/key',
        ], $this->users['admin']);
        $this->container['deployConnections']->share($connection, $this->project);
        $this->target = (int) $this->container['db']->table('deploy_targets')->persist([
            'project_id' => $this->project, 'connection_id' => $connection, 'service_kind' => 'application',
            'service_id' => 'app-1', 'environment_id' => 'env-1', 'remote_project_id' => 'remote-1',
            'label' => 'Web', 'created_by' => $this->users['admin'], 'created_at' => self::NOW,
        ]);
        $this->task = (int) $this->container['taskCreationModel']->create(['title' => 'Deploy', 'project_id' => $this->project]);
        $this->otherTask = (int) $this->container['taskCreationModel']->create(['title' => 'Other', 'project_id' => $this->otherProject]);
    }

    protected function tearDown(): void
    {
        unset($_SESSION['user']);
        if (isset($this->sealDir)) {
            if (is_file($this->sealDir.'/seal.key')) {
                unlink($this->sealDir.'/seal.key');
            }
            rmdir($this->sealDir);
        }
        $this->tearDownDeploy();
    }

    public function testEnvNamesNeedTheMemberRoleAsOnThePage(): void
    {
        $args = ['target_id' => $this->target];
        $this->login('viewer');
        $this->assertError(-32001, 'not_permitted', 'role', 'deployEnvKeys', $args);
        $this->login('outsider');
        $this->assertError(-32001, 'not_permitted', 'project', 'deployEnvKeys', $args);
        $this->assertSame([], $this->transport->requests);

        foreach (['member', 'manager', 'admin'] as $role) {
            $this->login($role);
            $this->assertSame(['OLD', 'EMPTY'], $this->call('deployEnvKeys', $args));
        }
    }

    public function testViewerReadsOnlyTheirProject(): void
    {
        $this->login('viewer');
        $this->assertSame([$this->target], array_column($this->call('deployTargetList', ['project_id' => $this->project]), 'id'));
        $id = $this->seed(['status' => 'pending_approval']);
        $reads = [
            ['deployTargetList', ['project_id' => $this->project]],
            ['deployRequestList', ['task_id' => $this->task]],
            ['deployRequestGet', ['request_id' => $id]],
            ['deployLogRead', ['request_id' => $id]],
            ['deployEnvKeys', ['target_id' => $this->target]],
            ['deployRequestGet', ['request_id' => 999999]],
            ['deployLogRead', ['request_id' => 999999]],
            ['deployEnvKeys', ['target_id' => 999999]],
        ];
        $this->login('outsider');
        foreach ($reads as [$method, $args]) {
            $this->assertError(-32001, 'not_permitted', 'project', $method, $args);
        }

        $this->login('viewer');
        $this->seed(['task_id' => $this->otherTask, 'project_id' => $this->otherProject, 'status' => 'pending_approval']);
        $this->container['db']->table('tasks')->eq('id', $this->otherTask)->update(['project_id' => $this->project]);
        $this->assertSame([], $this->call('deployRequestList', ['task_id' => $this->otherTask]));
    }

    public function testProtectedWritesReturnPendingAndOnlyOwnerCanWithdraw(): void
    {
        $this->container['deployTargets']->setProtected($this->target, true, $this->users['admin']);
        $this->login('member');
        $args = ['task_id' => $this->task, 'target_id' => $this->target];
        $result = $this->call('deployRun', $args + ['redeploy' => true]);
        $runId = $result['request_id'];
        $this->assertSame([
            'request_id' => $runId, 'status' => 'pending_approval',
            'approve_url' => 'https://board.example.test/?controller=DeployApprovalController&action=show&plugin=Deploy&request_id='.$runId,
            'expires_at' => self::NOW + 86400,
        ], $result);
        $this->assertSame([], $this->transport->requests);

        $env = $this->call('deployEnvChange', $args + ['set' => ['NEXT' => self::NEW], 'unset' => ['OLD']]);
        $id = $env['request_id'];
        $this->assertSame('pending_approval', $env['status']);
        $this->assertSame(['GET'], array_column($this->transport->requests, 0));
        $this->login('viewer');
        $summary = $this->call('deployRequestGet', ['request_id' => $id]);
        $this->assertNoSecrets($summary);
        $this->assertSame([
            'id' => $id, 'task_id' => $this->task, 'target_id' => $this->target, 'action' => 'env',
            'status' => 'pending_approval', 'requested_by' => $this->users['member'], 'approved_by' => null,
            'remote_deployment_id' => null, 'error_code' => null, 'created_at' => self::NOW, 'finished_at' => null,
            'env_keys' => ['NEXT' => ['op' => 'set'], 'OLD' => ['op' => 'unset']],
            'approve_url' => 'https://board.example.test/?controller=DeployApprovalController&action=show&plugin=Deploy&request_id='.$id,
            'expires_at' => self::NOW + 86400,
        ], $summary);
        $this->assertSame([$summary], $this->call('deployRequestList', ['task_id' => $this->task, 'limit' => 1]));
        $this->assertSame([$id, $runId], array_column($this->call('deployRequestList', [
            'project_id' => $this->project, 'status' => 'pending_approval',
        ]), 'id'));
        $this->assertSame([], $this->call('deployRequestList', ['project_id' => $this->project, 'status' => 'done']));

        $this->login('manager');
        $this->assertError(-32001, 'not_permitted', 'own_request_only', 'deployWithdraw', ['request_id' => $id]);
        $this->login('member');
        $this->assertSame(['request_id' => $id, 'status' => 'withdrawn'], $this->call('deployWithdraw', ['request_id' => $id]));
        $ended = $this->call('deployRequestGet', ['request_id' => $id]);
        $this->assertArrayNotHasKey('approve_url', $ended);
        $this->assertArrayNotHasKey('expires_at', $ended);
        $this->assertError(-32003, 'conflict', 'wrong_state', 'deployWithdraw', ['request_id' => $id]);
    }

    public function testListsShowALapsedRequestAsExpiredWithoutChangingIt(): void
    {
        $live = $this->seed(['status' => 'pending_approval', 'expires_at' => self::NOW + 1]);
        $lapsed = $this->seed(['status' => 'pending_approval', 'expires_at' => self::NOW]);
        $before = $this->container['db']->table('deploy_requests')->findAll();
        $this->login('viewer');
        $list = fn (array $filter = []): array => $this->call('deployRequestList', ['project_id' => $this->project] + $filter);

        $this->assertSame([$lapsed => 'expired', $live => 'pending_approval'], array_column($list(), 'status', 'id'));
        $this->assertArrayNotHasKey('approve_url', $list()[0]);
        $this->assertArrayHasKey('approve_url', $list()[1]);
        $this->assertSame([$live], array_column($list(['status' => 'pending_approval']), 'id'));
        $this->assertSame([$lapsed], array_column($list(['status' => 'expired']), 'id'));
        $this->assertSame($before, $this->container['db']->table('deploy_requests')->findAll());
        $this->assertSame([], $this->transport->requests);
    }

    public function testWithoutAnApplicationUrlTheApprovalLinkIsNullAndTheReplySaysWhy(): void
    {
        $this->container['configModel']->save(['application_url' => '']);
        $this->container['memoryCache']->flush();
        $this->container['deployTargets']->setProtected($this->target, true, $this->users['admin']);
        $this->login('member');

        $created = $this->call('deployRun', ['task_id' => $this->task, 'target_id' => $this->target]);
        foreach ([$created, $this->call('deployRequestGet', ['request_id' => $created['request_id']])] as $reply) {
            $this->assertNull($reply['approve_url']);
            $this->assertStringContainsString('Application URL', $reply['message']);
        }
        $comments = array_column($this->container['commentModel']->getAll($this->task), 'comment');
        $this->assertStringNotContainsString('?controller=', implode("\n", $comments));
    }

    /** @dataProvider requestMutations */
    public function testRequestMutationsHideMissingAndUnreadableRequests(string $method): void
    {
        $this->users['no_project'] = (int) $this->container['userModel']->create(['username' => 'no-project']);
        $id = $this->seed(['status' => 'pending_approval']);
        $ownId = $this->seed(['status' => 'pending_approval', 'requested_by' => $this->users['no_project']]);
        $this->login('no_project');

        foreach ([$id, $ownId, 999999] as $requestId) {
            $this->assertError(-32001, 'not_permitted', 'project', $method, ['request_id' => $requestId]);
        }
    }

    public static function requestMutations(): array
    {
        return [['deployWithdraw'], ['deployCancel']];
    }

    public function testProtectedEnvRejectsSealKeyUnderDataDirWithoutLeavingARequest(): void
    {
        $dir = realpath(DATA_DIR).'/deploy-test-'.bin2hex(random_bytes(12));
        $path = $dir.'/seal.key';
        $this->container['deploySealer'] = new Sealer(new SealKeyFile($path));
        $this->container['deployTargets']->setProtected($this->target, true, $this->users['admin']);
        $this->login('member');

        try {
            $this->assertError(-32002, 'backend_unavailable', 'seal_error', 'deployEnvChange', [
                'task_id' => $this->task, 'target_id' => $this->target, 'set' => ['TOKEN' => self::NEW], 'unset' => [],
            ]);
            $this->assertSame(0, $this->container['db']->table('deploy_requests')->count());
            $this->assertFileDoesNotExist($path);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
            if (is_dir($dir)) {
                rmdir($dir);
            }
        }
    }

    public function testRefreshFollowsOnlyTheRequestedRunAndThrottles(): void
    {
        $other = $this->queued();
        $id = $this->queued();
        $requests = $this->container['deployRequests'];
        $this->transport->replies['/api/deployment.all'] = array_map(
            fn (int $requestId, string $runId): array => [
                'deploymentId' => $runId, 'title' => $requests->getById($requestId)['title_token'],
                'status' => 'running', 'createdAt' => '2025-11-24T16:00:00Z',
            ],
            [$other, $id],
            ['other-run', 'wanted-run'],
        );
        $this->login('viewer');
        $args = ['request_id' => $id];
        $this->assertSame('running', $this->call('deployRequestGet', $args)['status']);
        $this->assertSame('queued', $requests->getById($other)['status']);
        $this->assertSame(self::NOW, (int) $requests->getById($id)['refreshed_at']);
        $this->now += 14;
        $this->call('deployRequestGet', $args);
        $this->assertCount(1, $this->transport->requests);
        ++$this->now;
        $this->call('deployRequestGet', $args);
        $this->assertCount(2, $this->transport->requests);
        $this->assertSame($this->now, (int) $requests->getById($id)['refreshed_at']);
    }

    public function testViewerReadsStoredOrScrubbedLiveLogAndMemberCanCancel(): void
    {
        $id = $this->queued();
        $args = ['request_id' => $id];
        $this->login('viewer');
        $this->assertError(-32001, 'not_permitted', 'role', 'deployCancel', $args);
        $this->container['deployRequests']->transition($id, 'running', null, ['remote_deployment_id' => 'run-1']);
        $this->transport->replies['/api/deployment.readLogs'] = str_repeat("line\n", 300).self::OLD.' '.self::KEY."\n";
        $log = $this->call('deployLogRead', $args + ['tail' => 1000]);
        $this->assertNoSecrets($log);
        $this->assertSame(str_repeat("line\n", 300)."[redacted] [redacted]\n", $log);
        $this->assertContains(['GET', '/api/deployment.readLogs', ['deploymentId' => 'run-1', 'tail' => 1000]], $this->transport->requests);
        $this->login('member');
        $this->assertSame(['request_id' => $id, 'status' => 'cancelled'], $this->call('deployCancel', $args));
        $id = $this->seed(['status' => 'approved']);
        $this->container['deployRequests']->transition($id, 'queued', null);
        $this->container['deployRequests']->transition($id, 'done', null, ['log_tail' => str_repeat("first\n", 100)."last\n"]);
        $calls = count($this->transport->requests);
        $this->assertSame("last\n", $this->call('deployLogRead', ['request_id' => $id, 'tail' => 1]));
        $this->assertSame(str_repeat("first\n", 99)."last\n", $this->call('deployLogRead', ['request_id' => $id]));
        $this->assertCount($calls, $this->transport->requests);
    }

    public function testLiveLogReadsShareTheRequestRefreshThrottle(): void
    {
        $id = $this->queued();
        $requests = $this->container['deployRequests'];
        $requests->transition($id, 'running', null, ['remote_deployment_id' => 'run-1']);
        $this->login('viewer');
        $args = ['request_id' => $id, 'tail' => 1000];
        $this->transport->replies['/api/deployment.readLogs'] = str_repeat("old\n", 201).self::OLD."\n";

        $log = $this->call('deployLogRead', $args);
        $this->assertNoSecrets($log);
        $this->assertSame(str_repeat("old\n", 201)."[redacted]\n", $log);
        $this->assertCount(3, $this->transport->requests);
        $this->assertSame(self::NOW, (int) $requests->getById($id)['refreshed_at']);
        $this->transport->replies['/api/deployment.readLogs'] = "new\n";
        $this->now += 5;
        $log = $this->call('deployLogRead', $args);
        $this->assertNoSecrets($log);
        $this->assertSame(str_repeat("old\n", 199)."[redacted]\n", $log);
        $this->assertSame('running', $this->call('deployRequestGet', ['request_id' => $id])['status']);
        $this->assertCount(3, $this->transport->requests);

        $this->now += 10;
        $this->assertSame("new\n", $this->call('deployLogRead', $args));
        $this->assertSame([
            '/api/deployment.all', '/api/application.one', '/api/deployment.readLogs',
            '/api/deployment.all', '/api/application.one', '/api/deployment.readLogs',
        ], array_column($this->transport->requests, 1));
    }

    public function testLiveAndFinalLogsScrubReplacedAndUnsetValues(): void
    {
        $id = $this->queued();
        $requests = $this->container['deployRequests'];
        $requests->transition($id, 'running', null, ['remote_deployment_id' => 'run-1']);
        $run = ['deploymentId' => 'run-1', 'title' => 'deploy', 'status' => 'running', 'createdAt' => '2025-11-24T16:00:00Z'];
        $this->transport->replies['/api/deployment.all'] = [$run];
        $this->transport->replies['/api/application.one'] = ['env' => 'TOKEN='.self::OLD."\nSHORT=short"];
        $this->transport->replies['/api/deployment.readLogs'] = self::OLD.' '.self::NEW." short\n";

        $this->login('member');
        $args = ['task_id' => $this->task, 'target_id' => $this->target];
        $this->assertSame('done', $this->call('deployEnvChange', $args + ['set' => ['TOKEN' => self::NEW], 'unset' => []])['status']);
        $this->transport->replies['/api/application.one'] = ['env' => 'TOKEN='.self::NEW."\nSHORT=short"];
        $this->assertSame('done', $this->call('deployEnvChange', $args + ['set' => [], 'unset' => ['TOKEN', 'SHORT']])['status']);
        $this->transport->replies['/api/application.one'] = ['env' => ''];

        $args = ['request_id' => $id];
        $summary = $this->call('deployRequestGet', $args);
        $this->assertArrayNotHasKey('scrub_values', $summary);
        $this->assertNoSecrets($summary);
        $this->now += 15;
        $live = $this->call('deployLogRead', $args);
        $this->assertNoSecrets($live);
        $this->assertSame("[redacted] [redacted] short\n", $live);
        $this->assertNotNull($requests->getById($id)['scrub_values']);

        $this->transport->replies['/api/deployment.all'] = [array_replace($run, ['status' => 'done'])];
        $this->assertSame('done', (new \Kanboard\Plugin\Deploy\Service\Follower($this->container))
            ->run($this->now + 60, 'test')['status']);
        $final = $requests->getById($id);
        $this->assertSame('done', $final['status']);
        $this->assertNoSecrets($final['log_tail']);
        $this->assertSame("[redacted] [redacted] short\n", $final['log_tail']);
        $this->assertNull($final['scrub_values']);
    }

    public function testReplacingEnvDuringARunFailsClosedWithSealKeyUnderDataDir(): void
    {
        $id = $this->queued();
        $requests = $this->container['deployRequests'];
        $requests->transition($id, 'running', null, ['remote_deployment_id' => 'run-1']);
        $this->container['deploySealer'] = new Sealer(new SealKeyFile(DATA_DIR.'/seal.key'));
        $this->login('member');

        $this->assertError(-32002, 'backend_unavailable', 'seal_error', 'deployEnvChange', [
            'task_id' => $this->task, 'target_id' => $this->target, 'set' => ['OLD' => self::NEW], 'unset' => [],
        ]);
        $this->assertSame(['GET'], array_column($this->transport->requests, 0));
        $this->assertSame('running', $requests->getById($id)['status']);
        $this->assertNull($requests->getById($id)['scrub_values']);
    }

    public function testPendingLimitAppliesPerRequesterOnTheTarget(): void
    {
        $this->container['deployTargets']->setProtected($this->target, true, $this->users['admin']);
        $this->login('member');
        $args = ['task_id' => $this->task, 'target_id' => $this->target];
        $ids = [];
        for ($index = 0; $index < 5; ++$index) {
            $pending = $this->call('deployRun', $args);
            $this->assertSame('pending_approval', $pending['status']);
            $ids[] = $pending['request_id'];
        }
        $this->assertError(-32003, 'conflict', 'pending_limit', 'deployRun', $args);
        $this->assertError(-32003, 'conflict', 'pending_limit', 'deployEnvChange', $args + [
            'set' => ['TOKEN' => self::NEW], 'unset' => [],
        ]);
        $this->login('manager');
        $this->assertSame('pending_approval', $this->call('deployRun', $args)['status']);
        $this->login('member');
        $this->call('deployWithdraw', ['request_id' => $ids[0]]);
        $this->assertSame('pending_approval', $this->call('deployRun', $args)['status']);
    }

    public function testExpiredRequestsDoNotCountTowardsPendingLimitBeforeFollowerRuns(): void
    {
        $this->container['deployTargets']->setProtected($this->target, true, $this->users['admin']);
        $this->login('member');
        $args = ['task_id' => $this->task, 'target_id' => $this->target];
        for ($index = 0; $index < 5; ++$index) {
            $pending = $this->call('deployRun', $args);
            $this->assertSame('pending_approval', $pending['status']);
        }

        $this->now = $pending['expires_at'];
        $this->assertSame('pending_approval', $this->call('deployRun', $args)['status']);
        $this->assertSame(6, $this->container['db']->table('deploy_requests')->eq('status', 'pending_approval')->count());
    }

    public function testEnvChangesRejectMoreThan256KiBInSetValues(): void
    {
        $this->login('member');
        $set = [];
        for ($index = 0; $index < 8; ++$index) {
            $set['VALUE_'.$index] = str_repeat('é', 16384);
        }
        $args = ['task_id' => $this->task, 'target_id' => $this->target, 'unset' => []];
        $this->assertError(-32602, 'Invalid params', null, 'deployEnvChange', $args + [
            'set' => $set + ['EXTRA' => str_repeat('a', 1024)],
        ]);
        $this->assertSame(0, $this->container['db']->table('deploy_requests')->count());
        $this->assertSame([], $this->transport->requests);
        $this->assertSame('done', $this->call('deployEnvChange', $args + ['set' => $set])['status']);
    }

    public function testLogsReturnAndCacheOnlyTheLast64KiB(): void
    {
        $id = $this->queued();
        $this->container['deployRequests']->transition($id, 'running', null, ['remote_deployment_id' => 'run-1']);
        $this->login('viewer');
        $line = str_repeat('x', 1023)."\r\n";
        $last = "last\n";
        $this->transport->replies['/api/deployment.readLogs'] = str_repeat($line, 199).$last;
        $args = ['request_id' => $id, 'tail' => 200];

        $this->assertTrue($this->call('deployLogRead', $args) === str_repeat($line, 63).$last);
        $this->assertTrue($this->call('deployLogRead', $args) === str_repeat($line, 63).$last);
    }

    public function testStrictArgumentsAndErrorMapping(): void
    {
        $this->login('member');
        $args = ['task_id' => $this->task, 'target_id' => $this->target];
        foreach ([
            ['deployTargetList', ['project_id' => (string) $this->project]],
            ['deployRequestList', []],
            ['deployRequestList', ['project_id' => $this->project, 'task_id' => $this->task]],
            ['deployRequestList', ['task_id' => $this->task, 'status' => 'unknown']],
            ['deployRequestList', ['task_id' => $this->task, 'limit' => 0]],
            ['deployRequestList', ['task_id' => $this->task, 'limit' => 1001]],
            ['deployRequestGet', ['request_id' => 1.0]],
            ['deployLogRead', ['request_id' => 1, 'tail' => 0]],
            ['deployLogRead', ['request_id' => 1, 'tail' => 1001]],
            ['deployEnvKeys', ['target_id' => true]],
            ['deployRun', $args + ['redeploy' => 1]],
            ['deployEnvChange', $args + ['set' => [], 'unset' => []]],
            ['deployEnvChange', $args + ['set' => ['X' => "a\nb"], 'unset' => []]],
            ['deployEnvChange', $args + ['set' => [], 'unset' => ['X' => 'Y']]],
            ['deployCancel', ['request_id' => '1']],
            ['deployWithdraw', ['request_id' => []]],
        ] as [$method, $params]) {
            $this->assertError(-32602, 'Invalid params', null, $method, $params);
        }
        $this->assertCount(0, $this->transport->requests);
        $this->assertError(-32001, 'not_permitted', 'target', 'deployRun', ['target_id' => 999] + $args);
        $this->assertSame('queued', $this->call('deployRun', $args)['status']);
        $this->assertError(-32003, 'conflict', 'in_flight', 'deployRun', $args);
        $this->transport->replies['/api/application.one'] = false;
        $this->assertError(-32002, 'backend_unavailable', 'bad_response', 'deployEnvKeys', ['target_id' => $this->target]);
        $this->container['deployKeySource'] = new class {
            public function key(): string
            {
                throw new KeyUnavailable('vault_error');
            }
        };
        $this->assertError(-32002, 'backend_unavailable', 'key_unavailable', 'deployEnvKeys', ['target_id' => $this->target]);
    }

    public function testAppCredentialIsDeniedEvenWithAUserSession(): void
    {
        $this->login('admin');
        $this->container['api'] = new Server('', ['PHP_AUTH_USER' => 'jsonrpc']);
        $this->expectException(AccessDeniedException::class);
        (new DeployProcedure($this->container))->deployTargetList($this->project);
    }

    public function testProcedureSurfaceHasNoApproval(): void
    {
        $methods = (new ReflectionClass(DeployProcedure::class))->getMethods();
        $names = [];
        foreach ($methods as $method) {
            if ($method->isConstructor()) {
                continue;
            }
            $names[] = $method->getName();
            foreach ($method->getParameters() as $parameter) {
                $this->assertFalse($parameter->hasType());
            }
        }
        sort($names);
        $this->assertSame([
            'deployCancel', 'deployEnvChange', 'deployEnvKeys', 'deployLogRead', 'deployRequestGet',
            'deployRequestList', 'deployRun', 'deployTargetList', 'deployWithdraw',
        ], $names);
    }

    private function seed(array $fields): int
    {
        return $this->container['deployRequests']->create($fields + [
            'project_id' => $this->project, 'task_id' => $this->task, 'target_id' => $this->target,
            'requested_by' => $this->users['member'], 'action' => 'deploy', 'via' => 'api',
        ]);
    }

    private function queued(): int
    {
        $id = $this->seed(['status' => 'approved']);
        $this->container['deployRequests']->transition($id, 'queued', null);

        return $id;
    }

    private function login(string $role): void
    {
        $_SESSION['user'] = $this->container['userModel']->getById($this->users[$role]);
    }

    private function call(string $method, #[\SensitiveParameter] array $arguments): mixed
    {
        return $this->container['api']->getProcedureHandler()->executeProcedure($method, $arguments);
    }

    private function assertError(
        int $code,
        string $message,
        ?string $reason,
        string $method,
        #[\SensitiveParameter] array $arguments,
    ): void {
        try {
            $this->call($method, $arguments);
            $this->fail('Expected a JSON-RPC error');
        } catch (ResponseException $e) {
            $this->assertNoSecrets([$e->getMessage(), $e->getData()]);
            $this->assertSame($code, $e->getCode());
            $this->assertSame($message, $e->getMessage());
            $this->assertSame($reason === null ? null : ['reason' => $reason], $e->getData());
        }
    }

    private function assertNoSecrets(#[\SensitiveParameter] mixed $value): void
    {
        $encoded = serialize($value);
        foreach ([self::KEY, self::OLD, self::NEW, hash('sha256', self::NEW)] as $secret) {
            $this->assertFalse(str_contains($encoded, $secret), 'Procedure disclosed confidential data');
        }
    }
}
