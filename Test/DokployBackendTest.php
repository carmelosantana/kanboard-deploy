<?php

namespace Kanboard\Plugin\Deploy\Test;

use InvalidArgumentException;
use Kanboard\Plugin\Deploy\Backend\BackendException;
use Kanboard\Plugin\Deploy\Backend\BackendInterface;
use Kanboard\Plugin\Deploy\Backend\BackendRegistry;
use Kanboard\Plugin\Deploy\Backend\CheckResult;
use Kanboard\Plugin\Deploy\Backend\Dokploy\DokployBackend;
use Kanboard\Plugin\Deploy\Backend\Http\Transport;
use Kanboard\Plugin\Deploy\Backend\Run;
use Kanboard\Plugin\Deploy\Backend\Tree;
use Kanboard\Plugin\Deploy\Plugin;
use KanboardTests\units\Base;

require_once __DIR__.'/FakeTransport.php';

final class DokployBackendTest extends Base
{
    private const KEY = 'test-key-0123456789abcdef';
    private const TOKEN = 'kb-deploy:0:0123456789abcdef';
    private const CONNECTION = ['base_url' => 'https://dokploy.example/prefix/', 'allow_private' => 0];
    private const APP = ['service_kind' => 'application', 'service_id' => 'app-1'];
    private const COMPOSE = ['service_kind' => 'compose', 'service_id' => 'compose-1'];

    private const ENV = "DEPLOY_TEST=fixture-value\n";

    private function backend(Transport $transport): DokployBackend
    {
        return (new BackendRegistry($transport))->get('dokploy', self::CONNECTION, self::KEY);
    }

    public function testCheckProjectsAndRoleWithoutUserMetadata(): void
    {
        $transport = new FakeTransport();
        $result = $this->backend($transport)->check();

        $this->assertInstanceOf(CheckResult::class, $result);
        $this->assertSame('0.31.4', $result->version);
        $this->assertSame('owner', $result->role);
        $this->assertSame(1, $result->projects);
        $this->assertSame(['version' => '0.31.4', 'role' => 'owner', 'projects' => 1], $result->toArray());
        $this->assertSame([
            ['GET', '/prefix/api/settings.getDokployVersion', []],
            ['GET', '/prefix/api/user.get', []],
            ['GET', '/prefix/api/project.all', []],
        ], $transport->requests);
    }

    /** @dataProvider versionStrings */
    public function testCheckVersionParsing(string $raw, ?string $version): void
    {
        $transport = new FakeTransport();
        $transport->replies['/prefix/api/settings.getDokployVersion'] = $raw;
        $this->assertSame($version, $this->backend($transport)->check()->version);
    }

    public static function versionStrings(): array
    {
        return [['0.31.4', '0.31.4'], ['latest', null], ["0.31.4\n", null]];
    }

    public function testTreeFlattensEnvironmentsAndBothServiceKinds(): void
    {
        $tree = $this->backend(new FakeTransport())->tree();

        $this->assertInstanceOf(Tree::class, $tree);
        $this->assertSame([
            [
                'remote_project_id' => 'project-1', 'project_name' => 'Web',
                'environment_id' => 'env-1', 'environment_name' => 'Production',
                'service_kind' => 'application', 'service_id' => 'app-1', 'service_name' => 'Whoami', 'status' => 'done',
            ],
            [
                'remote_project_id' => 'project-1', 'project_name' => 'Web',
                'environment_id' => 'env-1', 'environment_name' => 'Production',
                'service_kind' => 'compose', 'service_id' => 'compose-1', 'service_name' => 'Workers', 'status' => 'idle',
            ],
        ], $tree->entries);
    }

    public function testTreeAcceptsFlatProjectServices(): void
    {
        $transport = new FakeTransport();
        $transport->replies['/prefix/api/project.all'] = [[
            'projectId' => 'project-2', 'name' => 'Other',
            'applications' => [['applicationId' => 'app-2', 'appName' => 'legacy-app', 'applicationStatus' => 'idle']],
            'compose' => [['composeId' => 'compose-2', 'name' => 'Legacy workers', 'composeStatus' => 'done']],
        ]];

        $this->assertSame([
            [
                'remote_project_id' => 'project-2', 'project_name' => 'Other',
                'environment_id' => '', 'environment_name' => '',
                'service_kind' => 'application', 'service_id' => 'app-2', 'service_name' => 'legacy-app', 'status' => 'idle',
            ],
            [
                'remote_project_id' => 'project-2', 'project_name' => 'Other',
                'environment_id' => '', 'environment_name' => '',
                'service_kind' => 'compose', 'service_id' => 'compose-2', 'service_name' => 'Legacy workers', 'status' => 'done',
            ],
        ], $this->backend($transport)->tree()->entries);
    }

    public function testDeployAndRedeploySendTitleForBothKinds(): void
    {
        $transport = new FakeTransport();
        $backend = $this->backend($transport);
        $backend->deploy(self::APP, self::TOKEN);
        $backend->deploy(self::COMPOSE, self::TOKEN);
        $backend->redeploy(self::APP, self::TOKEN);
        $backend->redeploy(self::COMPOSE, self::TOKEN);

        $appBody = ['applicationId' => 'app-1', 'title' => self::TOKEN];
        $composeBody = ['composeId' => 'compose-1', 'title' => self::TOKEN];
        $this->assertSame([
            ['POST', '/prefix/api/application.deploy', $appBody],
            ['POST', '/prefix/api/compose.deploy', $composeBody],
            ['POST', '/prefix/api/application.redeploy', $appBody],
            ['POST', '/prefix/api/compose.redeploy', $composeBody],
        ], $transport->requests);
    }

    public function testFindRunMatchesTitleInEitherServiceHistory(): void
    {
        $transport = new FakeTransport();
        $backend = $this->backend($transport);
        $app = $backend->findRun(self::APP, self::TOKEN);
        $compose = $backend->findRun(self::COMPOSE, self::TOKEN);

        $this->assertInstanceOf(Run::class, $app);
        $this->assertSame('app-run-1', $app->id);
        $this->assertSame(self::TOKEN, $app->title);
        $this->assertSame('compose-run-1', $compose?->id);
        $this->assertNull($backend->findRun(self::APP, self::TOKEN.'-similar'));
        $this->assertSame([
            ['GET', '/prefix/api/deployment.all', ['applicationId' => 'app-1']],
            ['GET', '/prefix/api/deployment.allByCompose', ['composeId' => 'compose-1']],
            ['GET', '/prefix/api/deployment.all', ['applicationId' => 'app-1']],
        ], $transport->requests);
    }

    public function testRunByIdUsesOnlyTheTargetsHistoryAndReturnsStatusAndTimes(): void
    {
        $transport = new FakeTransport();
        $backend = $this->backend($transport);
        $run = $backend->runById(self::COMPOSE, 'compose-run-1');

        $this->assertInstanceOf(Run::class, $run);
        $this->assertSame('compose-run-1', $run->id);
        $this->assertSame('error', $run->status);
        $this->assertSame('2026-11-27T18:00:00.000Z', $run->createdAt);
        $this->assertSame('2026-11-27T18:00:01.000Z', $run->startedAt);
        $this->assertSame('2026-11-27T18:00:05.000Z', $run->finishedAt);
        $this->assertSame('app-run-1', $backend->runById(self::APP, 'app-run-1')?->id);
        $this->assertNull($backend->runById(self::APP, 'compose-run-1'));
        $this->assertSame([
            ['GET', '/prefix/api/deployment.allByCompose', ['composeId' => 'compose-1']],
            ['GET', '/prefix/api/deployment.all', ['applicationId' => 'app-1']],
            ['GET', '/prefix/api/deployment.all', ['applicationId' => 'app-1']],
        ], $transport->requests);
    }

    /** @dataProvider invalidDeploymentIds */
    public function testFindRunRejectsInvalidDeploymentIds(string $id): void
    {
        $transport = new FakeTransport();
        $transport->replies['/prefix/api/deployment.all'] = [[
            'deploymentId' => $id, 'title' => self::TOKEN, 'status' => 'running',
            'createdAt' => '2026-11-27T18:00:00.000Z',
        ]];

        $this->expectException(BackendException::class);
        $this->expectExceptionMessage('bad_response');
        $this->backend($transport)->findRun(self::APP, self::TOKEN);
    }

    public static function invalidDeploymentIds(): array
    {
        return [
            'too long' => [str_repeat('a', 65)],
            'Markdown punctuation' => ['run](http://x)'],
        ];
    }

    public function testUnscopedRunMethodWasRemoved(): void
    {
        $this->assertFalse((new \ReflectionClass(BackendInterface::class))->hasMethod('run'));
        $this->assertFalse((new \ReflectionClass(DokployBackend::class))->hasMethod('run'));
    }

    public function testEnvReadsBothKindsAndMapsNullToEmptyString(): void
    {
        $transport = new FakeTransport();
        $backend = $this->backend($transport);

        $this->assertTrue(self::ENV === $backend->env(self::APP), 'Application env must be preserved verbatim');
        $this->assertTrue('' === $backend->env(self::COMPOSE), 'Null env must become an empty string');
        $this->assertSame([
            ['GET', '/prefix/api/application.one', ['applicationId' => 'app-1']],
            ['GET', '/prefix/api/compose.one', ['composeId' => 'compose-1']],
        ], $transport->requests);
    }

    /** @dataProvider malformedEnvReplies */
    public function testEnvRejectsMalformedResponses(mixed $reply): void
    {
        $transport = new FakeTransport();
        $transport->replies['/prefix/api/application.one'] = $reply;

        $this->expectException(BackendException::class);
        $this->expectExceptionMessage('Dokploy bad_response');
        $this->backend($transport)->env(self::APP);
    }

    public static function malformedEnvReplies(): array
    {
        return [[null], [['applicationId' => 'app-1']], [['env' => []]]];
    }

    public function testSetEnvSendsExactBodyForEachKind(): void
    {
        $transport = new FakeTransport();
        $backend = $this->backend($transport);
        $backend->setEnv(self::APP, self::ENV);
        $backend->setEnv(self::COMPOSE, '');

        $expected = [
            ['POST', '/prefix/api/application.saveEnvironment', [
                'applicationId' => 'app-1', 'env' => self::ENV,
                'buildArgs' => null, 'buildSecrets' => null, 'createEnvFile' => true,
            ]],
            ['POST', '/prefix/api/compose.saveEnvironment', ['composeId' => 'compose-1', 'env' => '']],
        ];
        $this->assertTrue($expected === $transport->requests, 'Environment writes must send the exact Dokploy payloads');
    }

    public function testCancelWithoutRunCleansQueuesThenKillsBuildForBothKinds(): void
    {
        $transport = new FakeTransport();
        $backend = $this->backend($transport);
        $backend->cancel(self::APP, null);
        $backend->cancel(self::COMPOSE, null);

        $this->assertSame([
            ['POST', '/prefix/api/application.cleanQueues', ['applicationId' => 'app-1']],
            ['POST', '/prefix/api/application.killBuild', ['applicationId' => 'app-1']],
            ['POST', '/prefix/api/compose.cleanQueues', ['composeId' => 'compose-1']],
            ['POST', '/prefix/api/compose.killBuild', ['composeId' => 'compose-1']],
        ], $transport->requests);
    }

    /** @dataProvider cancelRuns */
    public function testCancelOnlyKillsTheProcessForARunningRun(string $id, bool $running): void
    {
        $transport = new FakeTransport();
        $this->backend($transport)->cancel(self::APP, $id);

        $expected = [
            ['POST', '/prefix/api/application.cleanQueues', ['applicationId' => 'app-1']],
            ['POST', '/prefix/api/application.killBuild', ['applicationId' => 'app-1']],
            ['GET', '/prefix/api/deployment.all', ['applicationId' => 'app-1']],
        ];
        if ($running) {
            $expected[] = ['POST', '/prefix/api/deployment.killProcess', ['deploymentId' => $id]];
        }
        $this->assertSame($expected, $transport->requests);
    }

    public static function cancelRuns(): array
    {
        return [['app-run-2', true], ['app-run-1', false], ['missing', false]];
    }

    /** @dataProvider cancelFailures */
    public function testCancelOnlyIgnoresHttp400FromKillProcess(string $procedure, string $reason, int $status, bool $ignored): void
    {
        $transport = $this->createMock(Transport::class);
        $bundle = new FakeTransport();
        $failure = new BackendException($reason, $status);
        $transport->method('get')->willReturnCallback($bundle->get(...));
        $transport->method('post')->willReturnCallback(
            static function (string $url) use ($procedure, $failure): void {
                if (str_ends_with($url, '/'.$procedure)) {
                    throw $failure;
                }
            },
        );

        $caught = null;
        try {
            $this->backend($transport)->cancel(self::APP, 'app-run-2');
        } catch (BackendException $exception) {
            $caught = $exception;
        }
        $this->assertSame($ignored ? null : $failure, $caught);
    }

    public static function cancelFailures(): array
    {
        return [
            ['deployment.killProcess', 'http_error', 400, true],
            ['deployment.killProcess', 'http_error', 500, false],
            ['deployment.killProcess', 'bad_response', 400, false],
            ['application.cleanQueues', 'http_error', 400, false],
            ['application.killBuild', 'http_error', 400, false],
        ];
    }

    /** @dataProvider statuses */
    public function testRunNormalizesStatus(string $status, string $expected): void
    {
        $transport = new FakeTransport();
        $transport->replies['/prefix/api/deployment.all'] = [[
            'deploymentId' => 'run-1', 'title' => self::TOKEN, 'status' => $status,
            'createdAt' => '2026-11-27T18:00:00.000Z', 'startedAt' => null, 'finishedAt' => null,
        ]];

        $this->assertSame($expected, $this->backend($transport)->findRun(self::APP, self::TOKEN)?->status);
    }

    public static function statuses(): array
    {
        return [['running', 'running'], ['done', 'done'], ['error', 'error'], ['cancelled', 'cancelled'], ['queued', 'unknown']];
    }

    public function testLogUsesRequestedTailAndDefault(): void
    {
        $transport = new FakeTransport();
        $backend = $this->backend($transport);

        $this->assertSame("Building Whoami\nDeployment completed\n", $backend->log('app-run-1', 1));
        $backend->log('app-run-1', 1000);
        $backend->log('app-run-1');
        $this->assertSame([
            ['GET', '/prefix/api/deployment.readLogs', ['deploymentId' => 'app-run-1', 'tail' => 1]],
            ['GET', '/prefix/api/deployment.readLogs', ['deploymentId' => 'app-run-1', 'tail' => 1000]],
            ['GET', '/prefix/api/deployment.readLogs', ['deploymentId' => 'app-run-1', 'tail' => 100]],
        ], $transport->requests);
    }

    /** @dataProvider invalidTails */
    public function testLogRejectsInvalidTailBeforeRequest(int $tail): void
    {
        $transport = new FakeTransport();
        $backend = $this->backend($transport);
        $this->expectException(InvalidArgumentException::class);
        try {
            $backend->log('app-run-1', $tail);
        } finally {
            $this->assertSame([], $transport->requests);
        }
    }

    public static function invalidTails(): array
    {
        return [[0], [1001]];
    }

    public function testPluginRegistersRegistryAndRejectsUnknownBackend(): void
    {
        (new Plugin($this->container))->initialize();
        $registry = $this->container['deployBackends'];
        $this->assertInstanceOf(BackendRegistry::class, $registry);
        $this->assertInstanceOf(DokployBackend::class, $registry->get('dokploy', self::CONNECTION, self::KEY));

        $this->expectException(InvalidArgumentException::class);
        $registry->get('coolify');
    }

    public function testMissingProjectIdThrowsBadResponse(): void
    {
        $transport = new FakeTransport();
        $transport->replies['/prefix/api/project.all'] = [['name' => 'Web', 'environments' => []]];
        $backend = $this->backend($transport);
        $this->expectException(BackendException::class);
        try {
            $backend->tree();
        } catch (BackendException $exception) {
            $this->assertSame('bad_response', $exception->reason());
            throw $exception;
        }
    }
}
