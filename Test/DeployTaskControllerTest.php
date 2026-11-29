<?php

namespace Kanboard\Plugin\Deploy\Test;

use DOMDocument;
use DOMXPath;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Security\AccessMap;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Deploy\Backend\BackendRegistry;
use Kanboard\Plugin\Deploy\Model\EnvDiff;
use Kanboard\Plugin\Deploy\Model\SealKeyFile;
use Kanboard\Plugin\Deploy\Model\Sealer;
use ReflectionProperty;

require_once __DIR__.'/DeployHarness.php';
require_once __DIR__.'/DeployPageTestCase.php';
require_once __DIR__.'/FakeTransport.php';

final class DeployTaskControllerTest extends DeployPageTestCase
{
    private const OLD_VALUE = 'private-old-value';
    private const NEW_VALUE = 'private-new-value';
    private const SEALED = 'private-sealed-payload';

    protected FakeTransport $transport;
    protected int $connection;
    protected int $task;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPage();
        $this->container['route']->addRoute('task/:task_id', 'TaskViewController', 'show');
        $this->transport = new FakeTransport();
        $this->container['deployBackends'] = new BackendRegistry($this->transport);
        $this->container['deployFollowTransport'] = $this->container->protect(fn (): FakeTransport => $this->transport);
        $this->connection = $this->container['deployConnections']->create([
            'name' => 'Dokploy',
            'base_url' => 'https://deploy.example.test',
            'vault_ref' => 'vault://42/api-key',
        ], $this->userId('admin'));
        $this->task = (int) $this->container['taskCreationModel']->create([
            'title' => 'Release site', 'project_id' => $this->projectId(),
        ]);
    }

    public function testMemberSeesTaskTargetsAndStateSpecificRequestActions(): void
    {
        $web = $this->target('Site <primary>', 'app-1');
        $workers = $this->target('Workers', 'app-2', true);
        $own = $this->seed($workers, 'pending_approval');
        $other = $this->seed($workers, 'pending_approval', 'manager');
        $queued = $this->seed($web, 'queued');
        $running = $this->seed($web, 'running');
        $done = $this->seed($web, 'done', 'member', [
            'action' => 'env',
            'approved_by' => $this->userId('manager'),
            'finished_at' => 1763999900,
            'env_keys' => json_encode(EnvDiff::keys(['API_TOKEN' => self::NEW_VALUE], ['LEGACY'])),
            'env_base_hash' => EnvDiff::hash(self::OLD_VALUE),
            'sealed_values' => self::SEALED,
        ]);
        $otherTask = $this->container['taskCreationModel']->create(['title' => 'Another task', 'project_id' => $this->projectId()]);
        $excluded = $this->seed($web, 'queued', fields: ['task_id' => $otherTask]);
        $this->container['userModel']->update(['id' => $this->userId('manager'), 'username' => 'manager <lead>']);

        [$status, $body] = $this->page($this->taskPath());
        $this->assertSame(200, $status);
        $xpath = $this->xpath($body);
        $targetRows = $xpath->query('//section[@id="deploy"]//tr[.//button[normalize-space(.)="Deploy"]]');
        $this->assertSame(2, $targetRows->length);
        foreach (['Site <primary>', 'Workers'] as $index => $label) {
            $row = $targetRows->item($index);
            $this->assertStringContainsString($label, $row->textContent);
            $this->assertSame(1, $xpath->query('.//form[@method="post" and @action="'.$this->runPath().'"]', $row)->length);
            $this->assertSame(1, $xpath->query('.//input[@name="csrf_token"]', $row)->length);
            $this->assertSame(1, $xpath->query('.//button[normalize-space(.)="Redeploy"]', $row)->length);
            $target = [$web, $workers][$index];
            $this->assertSame(1, $xpath->query('.//a[@href="/deploy/task/'.$this->task.'/env/'.$target.'" and normalize-space(.)="Change env"]', $row)->length);
        }
        $this->assertStringContainsString('Site &lt;primary&gt;', $body);
        $this->assertStringContainsString('needs approval', $targetRows->item(1)->textContent);

        $row = $xpath->query('//section[@id="deploy"]//tr[td[normalize-space(.)="#'.$done.'"]]')->item(0);
        $this->assertNotNull($row);
        foreach (['done', 'env', 'Site <primary>', 'member', 'manager <lead>', 'API_TOKEN', 'set', 'LEGACY', 'unset'] as $value) {
            $this->assertStringContainsString($value, $row->textContent);
        }
        $this->assertStringContainsString('manager &lt;lead&gt;', $body);
        $this->assertSame(2, $xpath->query('.//time', $row)->length);
        $this->assertSame([], $this->transport->requests);
        $this->assertStringNotContainsString($this->requestPath($done, 'cancel'), $body);
        $this->assertStringNotContainsString($this->requestPath($excluded, 'cancel'), $body);
        $this->assertStringNotContainsString($this->requestPath($other, 'withdraw'), $body);
        foreach ([[$queued, 'cancel'], [$running, 'cancel'], [$own, 'withdraw']] as [$id, $action]) {
            $form = $xpath->query('//section[@id="deploy"]//form[@method="post" and @action="'.$this->requestPath($id, $action).'"]')->item(0);
            $this->assertNotNull($form);
            $this->assertSame(1, $xpath->query('.//input[@name="csrf_token"]', $form)->length);
        }
        foreach ([$own, $other] as $id) {
            $this->assertApprovalLink($xpath, $id);
        }
    }

    public function testViewerSeesReadOnlyHistoryAndOutsiderGetsNoSection(): void
    {
        $target = $this->target('Production', 'app-1', true);
        $this->seed($target, 'pending_approval');
        $this->seed($target, 'running');
        for ($i = 0; $i < 20; ++$i) {
            $this->seed($target, 'done');
        }
        [$status, $body] = $this->page($this->taskPath(), 'viewer');
        $this->assertSame(200, $status);
        $xpath = $this->xpath($body);
        $this->assertSame(20, $xpath->query('//section[@id="deploy"]//tr[td[normalize-space(.)="done"]]')->length);
        $this->seed($target, 'pending_approval');
        $this->seed($target, 'running');
        [, $body] = $this->page($this->taskPath(), 'viewer');
        $xpath = $this->xpath($body);
        $this->assertSame(20, $xpath->query('//section[@id="deploy"]//tr[td]')->length);
        $this->assertSame(0, $xpath->query('//section[@id="deploy"]//*[self::form or self::a or self::button]')->length);

        [$status, $body] = $this->page($this->taskPath(), 'outsider');
        $this->assertSame(403, $status);
        $this->assertStringNotContainsString('id="deploy"', $body);
    }

    public function testViewerReadsLivePlainTextLogWithTheSharedThrottle(): void
    {
        $now = 1764000000;
        $this->container['deployClock'] = $this->container->protect(static function () use (&$now): int {
            return $now;
        });
        $target = $this->target('Site', 'app-1');
        $id = $this->seed($target, 'running', fields: [
            'remote_deployment_id' => 'active-run',
            'refreshed_at' => null,
        ]);
        $path = $this->requestPath($id, 'log');
        $script = '<script>alert(1)</script>';
        $this->transport->replies['/api/deployment.all'] = [
            ['deploymentId' => 'active-run', 'status' => 'running', 'createdAt' => '2025-11-24T16:00:00Z'],
        ];
        $this->transport->replies['/api/application.one'] = ['env' => 'TOKEN='.self::OLD_VALUE];
        $this->transport->replies['/api/deployment.readLogs'] =
            str_repeat("build\n", 120).$script."\n".self::OLD_VALUE." test-key-0123456789abcdef\n";

        $this->assertSame(403, $this->page($path, 'outsider')[0]);
        $this->assertSame(403, $this->page($path, 'viewer', [])[0]);
        $this->assertSame([], $this->transport->requests);

        $expected = str_repeat("build\n", 98).$script."\n[redacted] [redacted]\n";
        $this->assertSame([200, $expected, null], $this->page($path, 'viewer'));
        $this->assertLogHeaders('running');
        $this->assertSame(['/api/deployment.all', '/api/application.one', '/api/deployment.readLogs'], array_column($this->transport->requests, 1));

        $this->transport->replies['/api/deployment.readLogs'] = "new build line\n";
        $now += 14;
        $this->assertSame([200, $expected, null], $this->page($path, 'viewer'));
        $this->assertCount(3, $this->transport->requests);
        ++$now;
        $this->assertSame([200, "new build line\n", null], $this->page($path, 'viewer'));
        $this->assertCount(6, $this->transport->requests);

        $this->container['deployRequests']->transition($id, 'done', null, ['log_tail' => "final build line\n"]);
        $this->assertSame([200, "final build line\n", null], $this->page($path, 'viewer'));
        $this->assertLogHeaders('done');
        $this->assertCount(6, $this->transport->requests);
    }

    public function testLogPollFollowsTheFinishedRunAndReturnsTheStoredTail(): void
    {
        $target = $this->target('Site', 'app-1');
        $id = $this->seed($target, 'running', fields: [
            'remote_deployment_id' => 'finished-run',
            'refreshed_at' => 1763999985,
        ]);
        $path = $this->requestPath($id, 'log');
        $this->transport->replies['/api/deployment.all'] = [
            ['deploymentId' => 'finished-run', 'status' => 'done', 'createdAt' => '2025-11-24T16:00:00Z'],
        ];
        $this->transport->replies['/api/application.one'] = ['env' => 'TOKEN='.self::OLD_VALUE];
        $this->transport->replies['/api/deployment.readLogs'] = "finished ".self::OLD_VALUE."\n";
        $tail = "finished [redacted]\n";

        $this->assertSame([200, $tail, null], $this->page($path, 'viewer'));
        $this->assertLogHeaders('done');
        $request = $this->container['deployRequests']->getById($id);
        $this->assertSame($tail, $request['log_tail']);
        $this->assertSame(1764000000, (int) $request['refreshed_at']);
        $this->assertSame([
            '/api/deployment.all', '/api/application.one', '/api/deployment.readLogs',
        ], array_column($this->transport->requests, 1));

        $this->assertSame([200, $tail, null], $this->page($path, 'viewer'));
        $this->assertLogHeaders('done');
        $this->assertCount(3, $this->transport->requests);
    }

    public function testTaskSectionRendersLivePanelsAndEscapesTheStoredTail(): void
    {
        $target = $this->target('Site', 'app-1');
        $queued = $this->seed($target, 'queued');
        $running = $this->seed($target, 'running');
        $done = $this->seed($target, 'done', fields: ['log_tail' => "Finished\n<script>alert(1)</script>"]);

        [$status, $body] = $this->page($this->taskPath(), 'viewer');
        $this->assertSame(200, $status);
        $xpath = $this->xpath($body);
        $section = '//section[@id="deploy"]';
        foreach (['queued' => $queued, 'running' => $running] as $state => $id) {
            $path = $this->requestPath($id, 'log');
            $this->assertSame(1, $xpath->query($section.'//pre[@data-deploy-log="'.$path.'" and @data-deploy-status="'.$state.'"]')->length);
        }
        $this->assertSame(2, $xpath->query($section.'//pre[@data-deploy-log]')->length);
        $this->assertSame(0, $xpath->query($section.'//pre[@data-deploy-log="'.$this->requestPath($done, 'log').'"]')->length);
        $this->assertStringContainsString('Finished'."\n".'&lt;script&gt;alert(1)&lt;/script&gt;', $body);
        $this->assertSame(0, $xpath->query($section.'//script')->length);
        $this->assertSame([], $this->transport->requests);
    }

    public function testLogPollingUsesTextAndTheFiveSecondActiveStatusGate(): void
    {
        $source = file_get_contents(__DIR__.'/../Assets/js/deploy.js');
        foreach ([
            '[data-deploy-log]', 'dataset.deployStatus', "'queued'", "'running'",
            'textContent =', '5000', 'X-Deploy-Status',
        ] as $needle) {
            $this->assertStringContainsString($needle, $source);
        }
        $this->assertStringNotContainsString('innerHTML', $source);
    }

    public function testSectionReloadHasAThreeAttemptCapAndPageReloadFallback(): void
    {
        $source = file_get_contents(__DIR__.'/../Assets/js/deploy.js');
        $this->assertStringContainsString('const MAX_SECTION_RELOAD_ATTEMPTS = 3;', $source);
        $this->assertStringContainsString('window.location.reload()', $source);
    }

    public function testOnlyManagersAndAdminsSeeSetupLinkWhenThereAreNoTargets(): void
    {
        $path = '/deploy/project/'.$this->projectId().'/targets';
        foreach (['manager', 'admin', 'member', 'viewer'] as $user) {
            [$status, $body] = $this->page($this->taskPath(), $user);
            $this->assertSame(200, $status);
            if (in_array($user, ['manager', 'admin'], true)) {
                $this->assertStringContainsString('href="'.$path.'"', $body);
            } else {
                $this->assertStringNotContainsString('id="deploy"', $body);
            }
        }
    }

    public function testRunQueuesDeployAndFlashesInFlightOnRetry(): void
    {
        $target = $this->target('Site', 'app-1');
        $this->transport->replies['/api/deployment.all'] = [];
        $post = ['target_id' => (string) $target, 'redeploy' => '0'];

        $this->assertTaskRedirect($this->page($this->runPath(), post: $post));
        [, $body] = $this->page($this->taskPath());
        $this->assertStringContainsString('is queued.', $body);
        $this->assertSame(['queued'], array_column($this->requests(), 'status'));
        $this->assertSame('/api/application.deploy', $this->transport->requests[0][1]);

        $this->assertTaskRedirect($this->page($this->runPath(), post: $post));
        [, $body] = $this->page($this->taskPath());
        $this->assertStringContainsString('A deploy is already running on this target.', $body);
        $this->assertCount(1, $this->requests());
        $this->assertSame(['/api/application.deploy', '/api/deployment.all'], array_column($this->transport->requests, 1));
    }

    public function testOpeningTaskFollowsRunsAndThrottlesTheStillRunningRequest(): void
    {
        $target = $this->target('Site', 'app-1');
        $done = $this->seed($target, 'running', fields: ['remote_deployment_id' => 'finished-run', 'refreshed_at' => null]);
        $running = $this->seed($target, 'running', fields: ['remote_deployment_id' => 'active-run', 'refreshed_at' => null]);
        $this->transport->replies['/api/deployment.all'] = [
            ['deploymentId' => 'finished-run', 'status' => 'done', 'createdAt' => '2025-11-24T16:00:00Z'],
            ['deploymentId' => 'active-run', 'status' => 'running', 'createdAt' => '2025-11-24T16:00:00Z'],
        ];
        $this->transport->replies['/api/application.one'] = ['env' => 'TOKEN='.self::OLD_VALUE];
        $this->transport->replies['/api/deployment.readLogs'] = self::OLD_VALUE;

        [$status, $body] = $this->page($this->taskPath());
        $this->assertSame(200, $status);
        $this->assertSame(1, $this->xpath($body)->query('//section[@id="deploy"]//tr[td[.="#'.$done.'"] and td[.="done"]]')->length);
        $this->assertStringNotContainsString($this->requestPath($done, 'cancel'), $body);
        $this->assertStringContainsString($this->requestPath($running, 'cancel'), $body);
        $this->assertSame([
            '/api/deployment.all', '/api/deployment.all', '/api/application.one', '/api/deployment.readLogs',
        ], array_column($this->transport->requests, 1));

        $this->assertSame(200, $this->page($this->taskPath())[0]);
        $this->assertCount(4, $this->transport->requests);
    }

    public function testTaskPageRefreshesOnlyTheFiveNewestInFlightRequests(): void
    {
        $target = $this->target('Site', 'app-1');
        for ($i = 0; $i < 7; ++$i) {
            $this->seed($target, 'queued', fields: ['refreshed_at' => null, 'title_token' => 'queued-'.$i]);
        }
        $this->seed($target, 'done', fields: ['refreshed_at' => null]);
        $this->transport->replies['/api/deployment.all'] = [];

        $this->assertSame(200, $this->page($this->taskPath())[0]);
        $this->assertCount(5, $this->transport->requests);
        $this->assertSame([null, null, ...array_fill(0, 5, 1764000000), null], array_column($this->requests(), 'refreshed_at'));
    }

    public function testBackendFailureKeepsTheStoredStatusWithoutAFlashError(): void
    {
        $target = $this->target('Site', 'app-1');
        $id = $this->seed($target, 'running', fields: ['remote_deployment_id' => 'active-run', 'refreshed_at' => null]);
        $this->transport->replies['/api/deployment.all'] = 'bad response';

        [$status, $body] = $this->page($this->taskPath());
        $this->assertSame(200, $status);
        $this->assertSame(1, $this->xpath($body)->query('//section[@id="deploy"]//tr[td[.="#'.$id.'"] and td[.="running"]]')->length);
        $this->assertStringContainsString($this->requestPath($id, 'cancel'), $body);
        $this->assertStringNotContainsString('bad_response', $body);
        $this->assertStringNotContainsString('Something went wrong.', $body);
        $this->assertSame(['/api/deployment.all'], array_column($this->transport->requests, 1));
    }

    public function testExpiredApprovalIsDisplayOnlyAndHidesBothApprovalLinks(): void
    {
        $target = $this->target('Production', 'app-1', true);
        $this->assertTaskRedirect($this->page($this->runPath(), post: ['target_id' => (string) $target]));
        $expired = (int) $this->requests()[0]['id'];
        $this->container['db']->table('deploy_requests')->eq('id', $expired)->update(['expires_at' => 1764000000]);
        $live = $this->seed($target, 'pending_approval', fields: ['expires_at' => 1764000001]);
        $before = $this->requests();

        [$status, $body] = $this->page($this->taskPath());
        $this->assertSame(200, $status);
        $xpath = $this->xpath($body);
        $this->assertSame(1, $xpath->query('//section[@id="deploy"]//tr[td[.="#'.$expired.'"] and td[.="expired"]]')->length);
        $this->assertSame(0, $xpath->query('//section[@id="deploy"]//a[contains(@href, "request_id='.$expired.'")]')->length);
        $this->assertStringNotContainsString($this->requestPath($expired, 'withdraw'), $body);
        $this->assertStringContainsString($this->requestPath($live, 'withdraw'), $body);
        $this->assertApprovalLink($xpath, $live);
        $this->assertSame($before, $this->requests());
        $this->assertSame([], $this->transport->requests);
    }

    public function testProtectedRedeployFlashesApprovalLinkWithoutContactingDokploy(): void
    {
        $target = $this->target('Production', 'app-1', true);
        $this->assertTaskRedirect($this->page($this->runPath(), post: ['target_id' => (string) $target, 'redeploy' => '1']));
        [$request] = $this->requests();
        $this->assertSame('redeploy', $request['action']);
        $this->assertSame('pending_approval', $request['status']);
        $this->assertSame([], $this->transport->requests);
        [, $body] = $this->page($this->taskPath());
        $xpath = $this->xpath($body);
        $flash = $xpath->query('//section[@id="deploy"]//*[contains(@class, "alert-success")]')->item(0);
        $this->assertNotNull($flash);
        $this->assertStringContainsString('needs approval', $flash->textContent);
        $this->assertApprovalLink($xpath, (int) $request['id'], $flash);
        [, $body] = $this->page($this->taskPath());
        $this->assertSame(0, $this->xpath($body)->query('//section[@id="deploy"]//*[contains(@class, "alert-success")]')->length);
    }

    public function testEnvFormListsOnlyCurrentNamesAndWorksWithoutJavascript(): void
    {
        $target = $this->target('Site <primary>', 'app-1');
        $this->transport->replies['/api/application.one'] = ['env' => 'LEGACY='.self::OLD_VALUE."\nTOKEN=".self::OLD_VALUE];
        $path = $this->envPath($target);

        [$status, $body] = $this->page($path.'?'.http_build_query($this->envPost()));
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Site &lt;primary&gt;', $body);
        $xpath = $this->xpath($body);
        $form = $xpath->query('//form[@method="post" and @action="'.$path.'"]')->item(0);
        $this->assertNotNull($form);
        $this->assertSame(1, $xpath->query('.//input[@name="csrf_token"]', $form)->length);
        foreach (['LEGACY', 'TOKEN'] as $name) {
            $this->assertSame(1, $xpath->query('.//label[.//input[@type="checkbox" and @name="unset[]" and @value="'.$name.'" and not(@checked)]]', $form)->length);
        }
        $this->assertSame(3, $xpath->query('.//*[@data-deploy-env-rows]//input[@type="text" and @name="set_name[]" and @value=""]', $form)->length);
        $this->assertSame(3, $xpath->query('.//*[@data-deploy-env-rows]//input[@type="password" and @name="set_value[]" and @autocomplete="off" and not(@value)]', $form)->length);
        $this->assertSame([], $this->requests());
        $this->assertSame(['/api/application.one'], array_column($this->transport->requests, 1));
    }

    public function testEnvChangesWriteOnceOrWaitForApprovalWithoutRevealingValues(): void
    {
        $dir = sys_get_temp_dir().'/deploy-env-page-'.bin2hex(random_bytes(12));
        mkdir($dir, 0700);
        $keyFile = $dir.'/seal.key';
        $this->container['deploySealer'] = new Sealer(new SealKeyFile($keyFile));
        $this->transport->replies['/api/application.one'] = ['env' => 'LEGACY='.self::OLD_VALUE];

        try {
            foreach ([false, true] as $protected) {
                $target = $this->target('Site', $protected ? 'app-2' : 'app-1', $protected);
                $this->transport->requests = [];
                $this->assertTaskRedirect($this->page($this->envPath($target), post: $this->envPost()));
                [$request] = array_slice($this->requests(), -1);
                $id = (int) $request['id'];
                $this->assertSame($target, (int) $request['target_id']);
                $this->assertSame('env', $request['action']);
                $this->assertSame($protected ? 'pending_approval' : 'done', $request['status']);
                $operations = array_map(static fn (array $key): string => $key['op'], json_decode($request['env_keys'], true));
                $this->assertSame(['TOKEN' => 'set', 'LEGACY' => 'unset'], $operations);
                $calls = $this->transport->requests;
                [, $body] = $this->page($this->taskPath());
                if ($protected) {
                    $this->assertSame(['/api/application.one'], array_column($calls, 1));
                    // Postgres returns BYTEA columns as streams.
                    $sealed = is_resource($request['sealed_values']) ? stream_get_contents($request['sealed_values']) : $request['sealed_values'];
                    $this->assertNotEmpty($sealed);
                    $this->assertStringNotContainsString($sealed, $body);
                    $this->assertStringContainsString('Deploy request '.$id.' needs approval.', $body);
                    $this->assertApprovalLink($this->xpath($body), $id);
                } else {
                    $this->assertSame(['/api/application.one', '/api/application.saveEnvironment'], array_column($calls, 1));
                    $this->assertSame('TOKEN='.self::NEW_VALUE, $calls[1][2]['env']);
                    $this->assertStringContainsString('Deploy request '.$id.' is done.', $body);
                }

                $events = $this->container['db']->table('deploy_events')->eq('request_id', $id)->findAll();
                $this->assertNotEmpty($events);
                $this->assertStringNotContainsString(self::NEW_VALUE, json_encode($events));
                $this->assertStringNotContainsString(self::OLD_VALUE, json_encode($events));
            }
        } finally {
            if (is_file($keyFile)) {
                unlink($keyFile);
            }
            rmdir($dir);
        }
    }

    public function testInvalidEnvChangesKeepNamesAndClearEveryValue(): void
    {
        $target = $this->target('Site', 'app-1');
        $this->transport->replies['/api/application.one'] = ['env' => 'LEGACY='.self::OLD_VALUE];
        $tooMany = array_map(static fn (int $i): string => 'KEY_'.$i, range(1, 100));
        foreach ([
            'invalid key' => [['<bad"key>'], [self::NEW_VALUE]],
            'carriage return' => [['TOKEN'], [self::NEW_VALUE."\r"]],
            'line feed' => [['TOKEN'], [self::NEW_VALUE."\n"]],
            'too many keys' => [$tooMany, array_fill(0, count($tooMany), self::NEW_VALUE)],
            'duplicate names' => [['TOKEN', 'TOKEN'], [self::NEW_VALUE, 'alternate-private-value']],
            'mismatched row counts' => [['TOKEN', 'REGION', 'ZONE'], [self::NEW_VALUE, 'alternate-private-value']],
            'scalar name' => ['TOKEN', [self::NEW_VALUE]],
        ] as $case => [$names, $values]) {
            $this->transport->requests = [];
            [$status, $body, $redirect] = $this->page($this->envPath($target), post: [
                'set_name' => $names, 'set_value' => $values, 'unset' => ['LEGACY'],
            ]);
            $this->assertSame(200, $status, $case);
            $this->assertNull($redirect);
            $this->assertStringContainsString('Check the form and try again.', $body);
            $this->assertStringNotContainsString('alternate-private-value', $body);
            $xpath = $this->xpath($body);
            $inputs = $xpath->query('//input[@name="set_name[]" and @value!=""]');
            $this->assertSame((array) $names, array_map(static fn ($input) => $input->getAttribute('value'), iterator_to_array($inputs)));
            $this->assertSame(0, $xpath->query('//input[@name="set_value[]" and @value]')->length);
            $this->assertSame(1, $xpath->query('//input[@name="unset[]" and @value="LEGACY" and @checked]')->length);
            $this->assertSame([], $this->requests());
            $this->assertSame(['/api/application.one'], array_column($this->transport->requests, 1));
        }
    }

    public function testEnvChecksCsrfMembershipAndTargetScopeBeforeCallingDokploy(): void
    {
        $target = $this->target('Site', 'app-1');
        $outside = $this->target('Outside', 'app-2');
        $otherProject = (int) $this->container['projectModel']->create(['name' => 'Another project']);
        $this->container['projectUserRoleModel']->addUser($otherProject, $this->userId('member'), Role::PROJECT_MEMBER);
        $this->container['db']->table('deploy_targets')->eq('id', $outside)->update(['project_id' => $otherProject]);

        foreach ([null, 'wrong'] as $token) {
            $this->assertSame(403, $this->page($this->envPath($target), post: $this->envPost() + ['csrf_token' => $token])[0]);
        }
        foreach ([[null, 'viewer', $target], [$this->envPost(), 'outsider', $target], [null, 'member', $outside], [$this->envPost(), 'member', $outside]] as [$post, $user, $id]) {
            $this->assertSame(403, $this->page($this->envPath($id), $user, $post)[0]);
        }
        $this->assertSame([], $this->requests());
        $this->assertSame([], $this->transport->requests);
    }

    public function testCancelAndWithdrawFlashResultsAndFrozenFailures(): void
    {
        $target = $this->target('Site', 'app-1');
        $queued = $this->seed($target, 'queued');
        $own = $this->seed($target, 'pending_approval');
        $other = $this->seed($target, 'pending_approval', 'manager');

        foreach ([
            [$queued, 'cancel', 'cancelled', 'is cancelled.'],
            [$queued, 'cancel', 'cancelled', "This request can&#039;t do that in its current state."],
            [$other, 'withdraw', 'pending_approval', 'Only the requester can withdraw this request.'],
            [$own, 'withdraw', 'withdrawn', 'is withdrawn.'],
        ] as [$id, $action, $status, $message]) {
            $this->assertTaskRedirect($this->page($this->requestPath($id, $action), post: []));
            [, $body] = $this->page($this->taskPath());
            $this->assertStringContainsString($message, $body);
            $this->assertSame($status, $this->container['deployRequests']->getById($id)['status']);
        }
        $this->assertSame(['/api/application.cleanQueues', '/api/application.killBuild'], array_column($this->transport->requests, 1));
    }

    public function testWritesRequirePostAndCsrf(): void
    {
        $target = $this->target('Production', 'app-1', true);
        $pending = $this->seed($target, 'pending_approval');
        $queued = $this->seed($target, 'queued');
        $before = $this->requests();
        $fields = ['target_id' => (string) $target, 'redeploy' => '0'];
        foreach ([
            [$this->runPath(), $fields],
            [$this->requestPath($pending, 'withdraw'), []],
            [$this->requestPath($queued, 'cancel'), []],
        ] as [$path, $post]) {
            // A valid token in the query string must not make a GET a write.
            $query = http_build_query($post + ['csrf_token' => $this->container['token']->getCSRFToken()]);
            $this->assertSame(403, $this->page($path.'?'.$query)[0]);
            foreach ([null, 'wrong'] as $token) {
                $this->assertSame(403, $this->page($path, post: $post + ['csrf_token' => $token])[0]);
            }
            $this->assertSame($before, $this->requests());
            $this->assertSame([], $this->transport->requests);
        }
    }

    public function testRequestIdRoutesEnforceProjectAccessWithoutProjectParam(): void
    {
        $target = $this->target('Production', 'app-1', true);
        $pending = $this->seed($target, 'pending_approval', 'viewer');
        $queued = $this->seed($target, 'queued');
        $before = $this->requests();
        foreach (['viewer', 'outsider'] as $user) {
            foreach ([[$pending, 'withdraw'], [$queued, 'cancel']] as [$id, $action]) {
                $this->assertSame(403, $this->page($this->requestPath($id, $action), $user, [])[0]);
            }
        }
        $this->assertSame($before, $this->requests());
        $this->assertSame([], $this->transport->requests);
    }

    public function testOutsiderCannotReadOrChangeRequestsWithoutProjectAccessMapEntries(): void
    {
        $accessMap = $this->container['projectAccessMap'];
        $mapProperty = new ReflectionProperty(AccessMap::class, 'map');
        $map = $mapProperty->getValue($accessMap);
        foreach (['cancel', 'withdraw', 'log'] as $action) {
            unset($map['deploytaskcontroller'][$action]);
        }
        $mapProperty->setValue($accessMap, $map);

        $target = $this->target('Production', 'app-1', true);
        $pending = $this->seed($target, 'pending_approval', 'outsider');
        $queued = $this->seed($target, 'queued', fields: ['refreshed_at' => null]);
        $before = $this->requests();

        $this->assertSame(403, $this->page($this->requestPath($queued, 'cancel'), 'outsider', [])[0]);
        $this->assertSame(403, $this->page($this->requestPath($pending, 'withdraw'), 'outsider', [])[0]);
        $this->assertSame(403, $this->page($this->requestPath($queued, 'log'), 'outsider')[0]);
        $this->assertSame($before, $this->requests());
        $this->assertSame([], $this->transport->requests);
    }

    private function target(string $label, string $serviceId, bool $protected = false): int
    {
        return (int) $this->container['db']->table('deploy_targets')->persist([
            'project_id' => $this->projectId(),
            'connection_id' => $this->connection,
            'service_kind' => 'application',
            'service_id' => $serviceId,
            'environment_id' => 'env-1',
            'remote_project_id' => 'remote-1',
            'label' => $label,
            'protected' => $protected ? 1 : 0,
            'created_by' => $this->userId('admin'),
            'created_at' => 1764000000,
        ]);
    }

    private function seed(int $target, string $status, string $user = 'member', array $fields = []): int
    {
        return (int) $this->container['db']->table('deploy_requests')->persist($fields + [
            'task_id' => $this->task,
            'project_id' => $this->projectId(),
            'target_id' => $target,
            'action' => 'deploy',
            'requested_by' => $this->userId($user),
            'via' => 'web',
            'status' => $status,
            'created_at' => 1763999800,
            'refreshed_at' => 1764000000,
        ]);
    }

    private function userId(string $username): int
    {
        return (int) $this->container['userModel']->getByUsername($username)['id'];
    }

    private function requests(): array
    {
        return $this->container['db']->table('deploy_requests')->asc('id')->findAll();
    }

    private function taskPath(): string
    {
        return '/task/'.$this->task;
    }

    private function runPath(): string
    {
        return '/deploy/task/'.$this->task.'/run';
    }

    private function envPath(int $target): string
    {
        return '/deploy/task/'.$this->task.'/env/'.$target;
    }

    private function envPost(): array
    {
        return ['set_name' => ['TOKEN', '', ''], 'set_value' => [self::NEW_VALUE, '', ''], 'unset' => ['LEGACY']];
    }

    private function requestPath(int $id, string $action): string
    {
        return '/deploy/requests/'.$id.'/'.$action;
    }

    private function page(string $path, string $user = 'member', ?array $post = null): array
    {
        $this->container['memoryCache']->flush();
        $response = $this->dispatch($path, $user, $post);
        foreach ([
            self::OLD_VALUE, self::NEW_VALUE, self::SEALED,
            EnvDiff::hash(self::OLD_VALUE), EnvDiff::hash(self::NEW_VALUE),
            'test-key-0123456789abcdef', 'vault://42/api-key',
        ] as $secret) {
            $this->assertStringNotContainsString($secret, $response[1]);
        }

        return $response;
    }

    private function xpath(string $body): DOMXPath
    {
        $document = new DOMDocument();
        $document->loadHTML($body, LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($document);
    }

    private function assertTaskRedirect(array $response): void
    {
        $this->assertSame(302, $response[0]);
        $this->assertSame($this->taskPath(), parse_url($response[2], PHP_URL_PATH));
    }

    private function assertLogHeaders(string $status): void
    {
        $headers = (new ReflectionProperty(Response::class, 'httpHeaders'))->getValue($this->container['response']);
        $this->assertSame('text/plain; charset=utf-8', $headers['Content-Type'] ?? null);
        $this->assertSame('no-store', $headers['Cache-Control'] ?? null);
        $this->assertSame('nosniff', $headers['X-Content-Type-Options'] ?? null);
        $this->assertSame($status, $headers['X-Deploy-Status'] ?? null);
    }

    private function assertApprovalLink(DOMXPath $xpath, int $id, ?\DOMNode $context = null): void
    {
        $prefix = $context === null ? '//section[@id="deploy"]//' : './/';
        $links = $xpath->query($prefix.'a[normalize-space(.)="Approve"]', $context);
        $expected = 'controller=DeployApprovalController&action=show&plugin=Deploy&request_id='.$id;
        $queries = [];
        foreach ($links as $link) {
            $queries[] = parse_url($link->getAttribute('href'), PHP_URL_QUERY);
        }
        $this->assertContains($expected, $queries);
    }
}
