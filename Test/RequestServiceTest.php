<?php

namespace Kanboard\Plugin\Deploy\Test;

use DomainException;
use Kanboard\Plugin\Deploy\Backend\BackendRegistry;
use Kanboard\Plugin\Deploy\Model\EnvDiff;
use Kanboard\Plugin\Deploy\Model\KeyUnavailable;
use Kanboard\Plugin\Deploy\Model\SealKeyFile;
use Kanboard\Plugin\Deploy\Model\Sealer;
use KanboardTests\units\Base;

require_once __DIR__.'/DeployHarness.php';
require_once __DIR__.'/FakeTransport.php';

final class RequestServiceTest extends Base
{
    use DeployHarness {
        tearDown as private tearDownDeploy;
    }

    private const OLD = 'old-private-value';
    private const NEW = 'new-private-value';
    private const KEEP = 'retained-private-value';
    private const API_KEY = 'test-key-0123456789abcdef';

    private FakeTransport $transport;
    private object $keySource;
    private string $sealDir;
    private int $task;
    private int $target;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDeploy();
        $this->container['configModel']->save(['application_url' => 'https://board.example.test/']);
        $this->container['memoryCache']->flush();
        $this->sealDir = sys_get_temp_dir().'/deploy-request-'.bin2hex(random_bytes(12));
        mkdir($this->sealDir, 0700);
        $this->container['deploySealer'] = new Sealer(new SealKeyFile($this->sealDir.'/seal.key'));
        $this->transport = new FakeTransport();
        $this->transport->replies['/api/application.one'] = ['env' => $this->currentEnv()];
        $this->container['deployBackends'] = new BackendRegistry($this->transport);
        $this->keySource = new class {
            public array $reads = [];
            public bool $unavailable = false;

            public function key(string $ref, string $jobRef): string
            {
                $this->reads[] = [$ref, $jobRef];
                if ($this->unavailable) {
                    throw new KeyUnavailable('vault_error');
                }
                return 'test-key-0123456789abcdef';
            }
        };
        $this->container['deployKeySource'] = $this->keySource;

        $db = $this->container['db'];
        $connection = $this->container['deployConnections']->create([
            'name' => 'Dokploy', 'base_url' => 'https://deploy.example.test', 'vault_ref' => 'vault://1/key',
        ], $this->users['admin']);
        $this->container['deployConnections']->share($connection, $this->project);
        $this->target = $db->table('deploy_targets')->persist([
            'project_id' => $this->project, 'connection_id' => $connection,
            'service_kind' => 'application', 'service_id' => 'app-1', 'environment_id' => 'env-1',
            'remote_project_id' => 'remote-1', 'label' => 'Web',
            'created_by' => $this->users['admin'], 'created_at' => 1764000000,
        ]);
        $this->task = $this->container['taskCreationModel']->create(['title' => 'Deploy', 'project_id' => $this->project]);
    }

    protected function tearDown(): void
    {
        $key = $this->sealDir.'/seal.key';
        if (is_file($key)) {
            unlink($key);
        }
        rmdir($this->sealDir);
        $this->tearDownDeploy();
    }

    /** @dataProvider deployActions */
    public function testRunSubmitsWithTheStoredToken(bool $redeploy, string $action): void
    {
        $result = $this->runRequest($redeploy);
        $id = $result['request_id'];
        $row = $this->request($id);
        $this->assertSame(['request_id' => $id, 'status' => 'queued'], $result);
        $this->assertSame('queued', $row['status']);
        $this->assertSame($action, $row['action']);
        $this->assertMatchesRegularExpression('/^kb-deploy:'.$id.':[0-9a-f]{16}$/D', $row['title_token']);
        $this->assertSame([['POST', '/api/application.'.$action, [
            'applicationId' => 'app-1', 'title' => $row['title_token'],
        ]]], $this->transport->requests);
        $this->assertSame([['vault://1/key', 'deploy:run']], $this->keySource->reads);
        $events = $this->events($id, ['requested', 'submitted']);
        $this->assertSnapshot($events[0], false);
        $this->assertSame(["Deploy: $action of Web requested by member (request $id)"], $this->comments());
    }

    public static function deployActions(): array
    {
        return [[false, 'deploy'], [true, 'redeploy']];
    }

    /** @dataProvider deployActions */
    public function testProtectedRunGatesWithoutReadingTheKeyOrCallingBackend(bool $redeploy, string $action): void
    {
        $this->protectTarget();
        $result = $this->runRequest($redeploy);
        $id = $result['request_id'];
        $url = 'https://board.example.test/?controller=ApprovalController&action=show&plugin=Deploy&request_id='.$id;
        $this->assertSame([
            'request_id' => $id, 'status' => 'pending_approval', 'approve_url' => $url, 'expires_at' => 1764086400,
        ], $result);
        $this->assertSame('pending_approval', $this->request($id)['status']);
        $this->assertEquals(1764086400, $this->request($id)['expires_at']);
        $events = $this->events($id, ['requested', 'gated']);
        $this->assertSnapshot($events[0], true);
        $this->assertSame([
            "Deploy: $action of Web requested by member (request $id)",
            "Deploy: request $id needs approval from a project manager: $url",
        ], $this->comments());
        $this->assertProblem('conflict', 'wrong_state', fn () => $this->service()->execute($id, $this->users['manager']));
        $this->assertSame('pending_approval', $this->runRequest()['status']);
        $this->assertSame([], $this->transport->requests);
        $this->assertSame([], $this->keySource->reads);
    }

    public function testAccessAndInFlightConflictsAreCheckedBeforeBackendCalls(): void
    {
        $this->assertProblem('not_permitted', 'role', fn () =>
            $this->service()->run($this->users['viewer'], $this->task, $this->target, false));
        $this->assertSame([], $this->transport->requests);
        $id = $this->runRequest()['request_id'];
        $this->assertProblem('conflict', 'in_flight', fn () => $this->runRequest());
        $this->container['deployRequests']->transition($id, 'running', null);
        $this->assertProblem('conflict', 'in_flight', fn () => $this->runRequest());
        $this->assertCount(1, $this->transport->requests);
    }

    public function testDirectEnvRecordsHashesAndWritesTheRebuiltEnv(): void
    {
        $result = $this->envRequest();
        $id = $result['request_id'];
        $row = $this->request($id);
        $this->assertSame(['request_id' => $id, 'status' => 'done'], $result);
        $this->assertSame('done', $row['status']);
        $this->assertSame(EnvDiff::hash($this->currentEnv()), $row['env_base_hash']);
        $this->assertSame(EnvDiff::keys(['TOKEN' => self::NEW], ['DROP']), json_decode($row['env_keys'], true));
        $this->assertNull($row['sealed_values']);
        $this->assertEnvWrite();
        $events = $this->events($id, ['requested', 'env_written']);
        $this->assertSame(['keys' => ['TOKEN', 'DROP']], json_decode($events[1]['data'], true));
        $this->assertSame([['vault://1/key', 'deploy:run']], $this->keySource->reads);
        $this->assertNoSecrets([$result, $events, $this->comments()]);
    }

    public function testProtectedEnvSealsUntilApprovedAndThenWipesTheValues(): void
    {
        $this->protectTarget();
        $result = $this->envRequest();
        $id = $result['request_id'];
        $this->assertSame('pending_approval', $result['status']);
        $this->assertSame(['/api/application.one'], array_column($this->transport->requests, 1));
        $blob = $this->request($id)['sealed_values'];
        $blob = is_resource($blob) ? stream_get_contents($blob) : $blob;
        $this->assertTrue($this->container['deploySealer']->open($id, $blob) === ['TOKEN' => self::NEW]);
        $this->assertNoSecrets([$result, $this->events($id, ['requested', 'gated']), $this->comments()], $blob);

        $this->approveForExecution($id);
        $result = $this->service()->execute($id, $this->users['manager']);
        $this->assertSame(['request_id' => $id, 'status' => 'done'], $result);
        $this->assertEnvWrite();
        $this->assertNull($this->request($id)['sealed_values']);
        $this->assertCount(2, $this->keySource->reads);
        $this->assertNoSecrets([$result, $this->events($id, ['requested', 'gated', 'approved', 'env_written']), $this->comments()], $blob);
    }

    /** @dataProvider executionFailures */
    public function testExecuteFailsClosed(string $failure, string $category, string $reason): void
    {
        $this->protectTarget();
        $id = $this->envRequest()['request_id'];
        $this->approveForExecution($id);
        match ($failure) {
            'stale_env' => $this->transport->replies['/api/application.one'] = ['env' => 'TOKEN=changed'],
            'key_unavailable' => $this->keySource->unavailable = true,
            'backend_error' => $this->transport->replies['/api/application.one'] = ['unexpected' => self::OLD],
            'seal_error' => unlink($this->sealDir.'/seal.key'),
        };

        $this->assertProblem($category, $reason, fn () => $this->service()->execute($id, $this->users['manager']));
        $row = $this->request($id);
        $this->assertSame('error', $row['status']);
        $this->assertSame($failure, $row['error_code']);
        $this->assertNull($row['sealed_values']);
        $this->assertSame(array_fill(0, $failure === 'key_unavailable' ? 1 : 2, '/api/application.one'),
            array_column($this->transport->requests, 1));
        $this->assertCount(2, $this->keySource->reads);
        $this->assertNoSecrets([$this->events($id, ['requested', 'gated', 'approved', 'finished']), $this->comments()]);
    }

    public static function executionFailures(): array
    {
        return [
            ['stale_env', 'conflict', 'stale_env'],
            ['key_unavailable', 'backend_unavailable', 'key_unavailable'],
            ['backend_error', 'backend_unavailable', 'bad_response'],
            ['seal_error', 'backend_unavailable', 'seal_error'],
        ];
    }

    /** @dataProvider cancelStates */
    public function testCancelCallsTheBackendAndRecordsTheCancellingActor(bool $running): void
    {
        $id = $this->runRequest()['request_id'];
        $this->protectTarget();
        $events = ['requested', 'submitted'];
        if ($running) {
            $this->container['deployRequests']->transition($id, 'running', null, ['remote_deployment_id' => 'run-1']);
            $events[] = 'matched';
            $this->transport->replies['/api/deployment.all'] = [];
        }
        $actor = $this->users['manager'];
        $this->assertSame(['request_id' => $id, 'status' => 'cancelled'], $this->service()->cancel($actor, $id));
        $this->assertSame('cancelled', $this->request($id)['status']);
        $this->assertSame(['/api/application.cleanQueues', '/api/application.killBuild'],
            array_slice(array_column($this->transport->requests, 1), 1, 2));
        $events = $this->events($id, [...$events, 'cancel_sent']);
        $this->assertEquals($actor, end($events)['actor_id']);
        $this->assertProblem('conflict', 'wrong_state', fn () => $this->service()->cancel($actor, $id));
        $this->assertCount(2, $this->keySource->reads);
    }

    public static function cancelStates(): array
    {
        return [[false], [true]];
    }

    public function testOnlyRequesterCanWithdrawAndTheSealIsWiped(): void
    {
        $this->protectTarget();
        $id = $this->envRequest()['request_id'];
        $this->assertProblem('not_permitted', 'own_request_only', fn () => $this->service()->withdraw($this->users['manager'], $id));
        $this->assertProblem('conflict', 'wrong_state', fn () => $this->service()->cancel($this->users['manager'], $id));
        $this->assertSame(['request_id' => $id, 'status' => 'withdrawn'], $this->service()->withdraw($this->users['member'], $id));
        $this->assertSame('withdrawn', $this->request($id)['status']);
        $this->assertNull($this->request($id)['sealed_values']);
        $this->events($id, ['requested', 'gated', 'withdrawn']);
        $this->assertContains("Deploy: request $id withdrawn", $this->comments());
        $this->assertCount(1, $this->keySource->reads);
    }

    public function testExecuteCannotSubmitAnApprovedRowWithoutRecordedApprovalForAProtectedTarget(): void
    {
        $this->protectTarget();
        $id = $this->runRequest()['request_id'];
        $this->container['deployRequests']->transition($id, 'approved', $this->users['manager']);
        $this->assertProblem('not_permitted', 'step_up', fn () => $this->service()->execute($id, $this->users['manager']));
        $this->assertSame([], $this->transport->requests);
    }

    private function service(): object
    {
        return $this->container['deployRequestService'];
    }

    private function runRequest(bool $redeploy = false): array
    {
        return $this->service()->run($this->users['member'], $this->task, $this->target, $redeploy);
    }

    private function envRequest(): array
    {
        return $this->service()->env($this->users['member'], $this->task, $this->target, ['TOKEN' => self::NEW], ['DROP']);
    }

    private function request(int $id): array
    {
        return $this->container['db']->table('deploy_requests')->eq('id', $id)->findOne();
    }

    private function protectTarget(): void
    {
        $this->container['deployTargets']->setProtected($this->target, true, $this->users['admin']);
    }

    private function approveForExecution(int $id): void
    {
        $this->container['deployRequests']->transition($id, 'approved', $this->users['manager'], [
            'approved_at' => 1764000000, 'approved_by' => $this->users['manager'],
        ]);
    }

    private function events(int $id, array $names): array
    {
        $events = $this->container['deployEvents']->forRequest($id);
        $this->assertSame($names, array_column($events, 'event'));
        return $events;
    }

    private function comments(): array
    {
        return array_column($this->container['db']->table('comments')->eq('task_id', $this->task)->asc('id')->findAll(), 'comment');
    }

    private function assertSnapshot(array $event, bool $protected): void
    {
        $this->assertSame(['target' => [
            'service_kind' => 'application', 'service_id' => 'app-1', 'environment_id' => 'env-1',
            'protected' => $protected, 'label' => 'Web',
        ]], json_decode($event['data'], true));
    }

    private function assertProblem(string $category, string $reason, callable $operation): void
    {
        try {
            $operation();
            $this->fail('Request did not report a domain error');
        } catch (DomainException $e) {
            $this->assertNoSecrets($e->getMessage());
            $this->assertSame(match ($category) {
                'not_permitted' => -32001,
                'backend_unavailable' => -32002,
                'conflict' => -32003,
            }, $e->getCode());
            $this->assertSame($reason, $e->getMessage());
        }
    }

    private function currentEnv(): string
    {
        return 'TOKEN='.self::OLD."\nKEEP=".self::KEEP."\nDROP=drop-private-value\n";
    }

    private function assertEnvWrite(): void
    {
        $this->assertSame(['/api/application.one', '/api/application.one', '/api/application.saveEnvironment'],
            array_column($this->transport->requests, 1));
        $write = $this->transport->requests[2][2];
        $this->assertTrue($write['env'] === 'TOKEN='.self::NEW."\nKEEP=".self::KEEP."\n", 'The backend received the wrong env');
    }

    private function assertNoSecrets(mixed $value, #[\SensitiveParameter] string $blob = ''): void
    {
        $raw = serialize([$value, $this->container['db']->getLogMessages()]);
        $keyPath = $this->sealDir.'/seal.key';
        $key = is_file($keyPath) ? file_get_contents($keyPath) : '';
        foreach ([self::OLD, self::NEW, self::KEEP, 'drop-private-value', self::API_KEY, $blob, $key] as $secret) {
            $this->assertFalse($secret !== '' && str_contains($raw, $secret), 'A secret was exposed');
        }
    }
}
