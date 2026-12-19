<?php

namespace Kanboard\Plugin\Deploy\Test;

use Kanboard\Plugin\Deploy\Model\KeyUnavailable;
use Kanboard\Plugin\Deploy\Model\TaskNotes;
use Kanboard\Plugin\Deploy\Service\Follower;
use KanboardTests\units\Base;

require_once __DIR__.'/DeployHarness.php';
require_once __DIR__.'/FakeTransport.php';

final class FollowerTest extends Base
{
    use DeployHarness;

    private const NOW = 1764000000;
    private const KEY = 'test-key-0123456789abcdef';
    private const ENV_VALUE = 'follower-private-env';

    private int $now = self::NOW;
    private int $task;
    private int $connection;
    private int $target;
    private FakeTransport $transport;
    private object $keySource;
    private array $backendConnections = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDeploy();
        $this->container['deployClock'] = $this->container->protect(fn (): int => $this->now);
        $this->transport = new FakeTransport();
        $this->keySource = new class (self::KEY, $this->container['db']->getConnection()) {
            public array $reads = [];
            public bool $unavailable = false;

            public function __construct(#[\SensitiveParameter] private readonly string $key, private readonly \PDO $pdo)
            {
            }

            public function key(string $ref, string $jobRef): string
            {
                $this->reads[] = [$ref, $jobRef];
                // Vault cannot read inside a transaction.
                if ($this->unavailable || $this->pdo->inTransaction()) {
                    throw new KeyUnavailable('vault_error');
                }

                return $this->key;
            }
        };
        $this->container['deployKeySource'] = $this->keySource;
        $this->container['deployFollowTransport'] = $this->container->protect(function (array $connection): FakeTransport {
            $this->backendConnections[] = (int) $connection['id'];

            return $this->transport;
        });

        $this->task = $this->container['taskCreationModel']->create(['title' => 'Deploy', 'project_id' => $this->project]);
        $this->connection = $this->connection('vault://1/key');
        $this->target = $this->target($this->connection, 'application', 'app-1');
    }

    public function testMatchesQueuedRunByTitleAndAdvancesToRunning(): void
    {
        $id = $this->queued();
        $this->transport->replies['/api/deployment.all'] = [
            $this->remote('unrelated-run', 'other-title', 'running'),
            $this->remote('matched-run', $this->request($id)['title_token'], 'running'),
        ];

        $this->assertSame('done', $this->tick());
        $row = $this->request($id);
        $this->assertSame('matched-run', $row['remote_deployment_id']);
        $this->assertSame('running', $row['status']);
        $this->assertSame(self::NOW, (int) $row['started_at']);
        $this->events($id, ['requested', 'submitted', 'matched']);
    }

    public function testRemembersAnUnknownRunAndPollsItById(): void
    {
        $id = $this->queued();
        $this->transport->replies['/api/deployment.all'] = [
            $this->remote('matched-run', $this->request($id)['title_token'], 'unknown'),
        ];

        $this->assertSame('done', $this->tick());
        $this->assertSame('queued', $this->request($id)['status']);
        $this->assertSame('matched-run', $this->request($id)['remote_deployment_id']);
        $this->events($id, ['requested', 'submitted', 'matched']);

        $this->transport->replies['/api/deployment.all'] = [$this->remote('matched-run', 'changed-title', 'running')];
        $this->assertSame('done', $this->tick());
        $this->assertSame('running', $this->request($id)['status']);
        $this->events($id, ['requested', 'submitted', 'matched', 'status']);
    }

    public function testUnmatchedRunIsLostAtTenMinutes(): void
    {
        $id = $this->queued();
        $this->transport->replies['/api/deployment.all'] = [];
        $this->now += 599;
        $this->assertSame('done', $this->tick());
        $this->assertSame('queued', $this->request($id)['status']);
        $this->assertSame([], $this->comments());

        ++$this->now;
        $this->assertSame('done', $this->tick());
        $row = $this->request($id);
        $this->assertSame('error', $row['status']);
        $this->assertSame('lost_run', $row['error_code']);
        $this->assertSame($this->now, (int) $row['finished_at']);
        $this->events($id, ['requested', 'submitted', 'lost_run']);
        $this->assertSame(["Deploy: request $id error"], $this->comments());
    }

    public function testUnmatchedApprovedRunTimesOutFromSubmission(): void
    {
        $requests = $this->container['deployRequests'];
        $id = $requests->create([
            'task_id' => $this->task, 'project_id' => $this->project, 'target_id' => $this->target,
            'requested_by' => $this->users['member'], 'via' => 'web', 'action' => 'deploy',
            'status' => 'pending_approval', 'expires_at' => self::NOW + 86400,
        ]);
        $this->now = self::NOW + 3600;
        $requests->transition($id, 'approved', $this->users['admin'], ['approved_at' => $this->now]);
        $requests->transition($id, 'queued', $this->users['admin']);
        $this->transport->replies['/api/deployment.all'] = [];

        foreach ([3601, 4199] as $elapsed) {
            $this->now = self::NOW + $elapsed;
            $this->assertSame('done', $this->tick());
            $this->assertSame('queued', $this->request($id)['status']);
        }

        ++$this->now;
        $this->assertSame('done', $this->tick());
        $this->assertSame('error', $this->request($id)['status']);
        $this->assertSame('lost_run', $this->request($id)['error_code']);
        $this->events($id, ['requested', 'approved', 'submitted', 'lost_run']);
    }

    public function testMissingRunningDeploymentTimesOutAfterTenMinutesFromStart(): void
    {
        $id = $this->queued();
        $this->now += 3600;
        $this->container['deployRequests']->transition($id, 'running', null, [
            'remote_deployment_id' => 'remote-run', 'started_at' => $this->now,
        ]);
        $this->transport->replies['/api/deployment.all'] = [];
        $this->transport->replies['/api/application.one'] = ['env' => null];

        $this->now += 600;
        $this->assertSame('done', $this->tick());
        $this->assertSame('running', $this->request($id)['status']);

        ++$this->now;
        $this->assertSame('done', $this->tick());
        $row = $this->request($id);
        $this->assertSame('error', $row['status']);
        $this->assertSame('lost_run', $row['error_code']);
        $this->assertSame($this->now, (int) $row['finished_at']);
        $this->assertNull($row['log_tail']);
        $this->assertNotContains('/api/deployment.readLogs', array_column($this->transport->requests, 1));
        $this->events($id, ['requested', 'submitted', 'matched', 'lost_run']);
        $this->assertSame(["Deploy: request $id error, Dokploy run `remote-run`"], $this->comments());
    }

    public function testEndedNoteRendersLegacyRunIdAsLiteralCode(): void
    {
        $runId = 'old`[label](http://x)';
        $notes = new TaskNotes($this->container);
        $notes->ended($this->task, $this->users['member'], 1, 'error', $runId);

        $this->assertSame(
            "<p>Deploy: request 1 error, Dokploy run <code>$runId</code></p>",
            $this->container['helper']->text->markdown($this->comments()[0]),
        );
    }

    /** @dataProvider endStates */
    public function testStoresScrubbedLogsAtEndState(string $status): void
    {
        $id = $this->queued();
        $this->container['deployRequests']->transition($id, 'running', null, ['remote_deployment_id' => 'remote-run']);
        $this->transport->replies['/api/deployment.all'] = [$this->remote('remote-run', 'changed-title', $status)];
        $this->terminalReplies();

        $this->assertSame('done', $this->tick());
        $row = $this->request($id);
        $this->assertSame($status, $row['status']);
        $this->assertSame(self::NOW, (int) $row['finished_at']);
        $this->assertNoSecrets($row['log_tail']);
        $this->assertSame(str_repeat("build line\n", 199)."[redacted] [redacted] short\n", $row['log_tail']);
        $events = $this->events($id, ['requested', 'submitted', 'matched', 'finished']);
        $this->assertNoSecrets([$events, $this->comments(), $this->container['db']->getLogMessages()]);
        $this->assertSame(["Deploy: request $id $status, Dokploy run `remote-run`"], $this->comments());
        $this->assertContains(['GET', '/api/deployment.readLogs', ['deploymentId' => 'remote-run', 'tail' => 200]],
            $this->transport->requests);
    }

    public function testFollowsQueuedRequestAfterTaskDeletion(): void
    {
        $id = $this->queued();
        $this->transport->replies['/api/deployment.all'] = [
            $this->remote('remote-run', $this->request($id)['title_token'], 'done'),
        ];
        $this->terminalReplies();
        $this->assertTrue($this->container['taskModel']->remove($this->task));

        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects($this->never())->method('warning')->with('task_note_write_failed');
        unset($this->container['logger']);
        $this->container['logger'] = $logger;

        $this->assertSame('done', $this->tick());
        $this->assertSame('done', $this->request($id)['status']);
        $this->events($id, ['requested', 'submitted', 'matched', 'finished']);
    }

    public function testFinishesQueuedRequestAfterProjectDeletion(): void
    {
        $id = $this->queued();
        $db = $this->container['db'];
        $db->table('deploy_requests')->eq('id', $id)->update([
            'sealed_values' => 'pending-fixture', 'scrub_values' => 'scrub-fixture',
        ]);
        $this->assertTrue($db->table('projects')->eq('id', $this->project)->remove());
        $this->assertSame(0, $db->table('deploy_targets')->eq('id', $this->target)->count());

        $this->assertSame('done', $this->tick());
        $request = $this->request($id);
        $this->assertSame('error', $request['status']);
        $this->assertSame('target', $request['error_code']);
        $this->assertNull($request['sealed_values']);
        $this->assertNull($request['scrub_values']);
        $this->assertSame('done', $this->tick());
        $this->events($id, ['requested', 'submitted', 'finished']);
        $this->assertSame([], $this->transport->requests);
    }

    public static function endStates(): array
    {
        return [['done'], ['error'], ['cancelled']];
    }

    public function testFailedEnvReadLeavesUnmatchedTerminalRunIntactUntilRetry(): void
    {
        $id = $this->queued();
        $this->transport->replies['/api/deployment.all'] = [$this->remote('remote-run', $this->request($id)['title_token'], 'done')];
        $this->terminalReplies();
        $this->transport->replies['/api/application.one'] = self::ENV_VALUE;

        $this->assertSame('done', $this->tick());
        $row = $this->request($id);
        $this->assertSame('queued', $row['status']);
        $this->assertNull($row['remote_deployment_id']);
        $this->assertNull($row['log_tail']);
        $this->assertSame([], $this->comments());
        $events = $this->events($id, ['requested', 'submitted', 'status']);
        $this->assertSame(['reason' => 'bad_response'], json_decode(end($events)['data'], true));
        $this->assertNoSecrets([$events, $this->container['db']->getLogMessages()]);

        $this->terminalReplies();
        $this->assertSame('done', $this->tick());
        $this->assertSame('done', $this->request($id)['status']);
        $this->events($id, ['requested', 'submitted', 'status', 'matched', 'finished']);
    }

    public function testExpiryWipesPendingSealWithoutReadingKey(): void
    {
        $id = $this->container['deployRequests']->create([
            'task_id' => $this->task, 'project_id' => $this->project, 'target_id' => $this->target,
            'requested_by' => $this->users['member'], 'via' => 'web', 'action' => 'env',
            'status' => 'pending_approval', 'expires_at' => self::NOW + 86400,
        ]);
        $blob = 'test-sealed-payload';
        $this->container['deployRequests']->setPendingSeal($id, $blob);

        $this->now += 86399;
        $this->assertSame('done', $this->tick());
        $this->assertSame('pending_approval', $this->request($id)['status']);
        ++$this->now;
        $this->assertSame('done', $this->tick());
        $row = $this->request($id);
        $this->assertSame('expired', $row['status']);
        $this->assertNull($row['sealed_values']);
        $this->assertSame($this->now, (int) $row['finished_at']);
        $events = $this->events($id, ['requested', 'expired']);
        $this->assertSame(["Deploy: request $id expired"], $this->comments());
        $this->assertNoSecrets([$events, $this->comments(), $this->container['db']->getLogMessages()], $blob);
        $this->assertSame([], $this->keySource->reads);
    }

    public function testIsolatesBackendFailureAndReusesConnectionWithinTick(): void
    {
        $failed = $this->queued();
        $next = $this->queued($this->target($this->connection, 'compose', 'compose-1'));
        $otherConnection = $this->connection('vault://2/key');
        $other = $this->queued($this->target($otherConnection, 'compose', 'compose-2'));
        $this->transport->replies['/api/deployment.all'] = self::KEY;
        $this->transport->replies['/api/deployment.allByCompose'] = [
            $this->remote('remote-1', $this->request($next)['title_token'], 'running'),
            $this->remote('remote-2', $this->request($other)['title_token'], 'running'),
        ];

        $this->assertSame('done', $this->tick());
        $this->assertSame('queued', $this->request($failed)['status']);
        $events = $this->events($failed, ['requested', 'submitted', 'status']);
        $this->assertSame(['reason' => 'bad_response'], json_decode(end($events)['data'], true));
        $this->assertNoSecrets([$events, $this->container['db']->getLogMessages()]);
        $this->assertSame('running', $this->request($next)['status']);
        $this->assertSame('running', $this->request($other)['status']);
        $this->assertSame([['vault://1/key', 'deploy:follow'], ['vault://2/key', 'deploy:follow']], $this->keySource->reads);
        $this->assertSame([$this->connection, $otherConnection], $this->backendConnections);
    }

    public function testUnexpectedFailureDoesNotStopLaterRequests(): void
    {
        $failed = $this->queued($this->target($this->connection, 'bogus', 'bad-target'));
        $next = $this->queued();
        $this->transport->replies['/api/deployment.all'] = [
            $this->remote('remote-run', $this->request($next)['title_token'], 'running'),
        ];

        $this->assertSame('done', $this->tick());
        $this->assertSame('queued', $this->request($failed)['status']);
        $events = $this->events($failed, ['requested', 'submitted', 'status']);
        $this->assertSame(['reason' => 'backend_error'], json_decode(end($events)['data'], true));
        $this->assertSame('running', $this->request($next)['status']);
    }

    public function testRepeatedFailureIsRetriedWithoutDuplicatingTheStatusEvent(): void
    {
        $id = $this->queued();
        $this->transport->replies['/api/deployment.all'] = 'bad response';

        $this->assertSame('done', $this->tick());
        $this->assertSame('done', $this->tick());
        $this->assertSame('queued', $this->request($id)['status']);
        $events = $this->events($id, ['requested', 'submitted', 'status']);
        $this->assertSame(['reason' => 'bad_response'], json_decode(end($events)['data'], true));
        $this->assertSame(['/api/deployment.all', '/api/deployment.all'], array_column($this->transport->requests, 1));
    }

    public function testSharesTheDeploymentListWithinATickAndRefreshesItOnTheNextTick(): void
    {
        $first = $this->queued();
        $second = $this->queued();
        $this->transport->replies['/api/deployment.all'] = [
            $this->remote('first-run', $this->request($first)['title_token'], 'running'),
        ];

        $this->assertSame('done', $this->tick());
        $this->assertSame('running', $this->request($first)['status']);
        $this->assertSame('queued', $this->request($second)['status']);
        $this->assertSame(['/api/deployment.all'], array_column($this->transport->requests, 1));

        $this->transport->replies['/api/deployment.all'][] =
            $this->remote('second-run', $this->request($second)['title_token'], 'running');
        $this->assertSame('done', $this->tick());
        $this->assertSame('running', $this->request($second)['status']);
        $this->assertSame(['/api/deployment.all', '/api/deployment.all'], array_column($this->transport->requests, 1));
    }

    public function testUnavailableKeyIsTriedOnlyOncePerConnectionAndNeverFallsBack(): void
    {
        $first = $this->queued();
        $second = $this->queued($this->target($this->connection, 'compose', 'compose-1'));
        $this->keySource->unavailable = true;

        $this->assertSame('done', $this->tick());
        foreach ([$first, $second] as $id) {
            $this->assertSame('queued', $this->request($id)['status']);
            $events = $this->events($id, ['requested', 'submitted', 'status']);
            $this->assertSame(['reason' => 'key_unavailable'], json_decode(end($events)['data'], true));
        }
        $this->assertSame([['vault://1/key', 'deploy:follow']], $this->keySource->reads);
        $this->assertSame([], $this->backendConnections);
        $this->assertSame([], $this->transport->requests);
    }

    public function testDeadlineStopsBeforeTheNextRequest(): void
    {
        $first = $this->queued();
        $second = $this->queued($this->target($this->connection, 'compose', 'compose-1'));
        $this->transport->replies['/api/deployment.all'] = [$this->remote('remote-run', $this->request($first)['title_token'], 'running')];
        $this->container['deployClock'] = $this->container->protect(
            fn (): int => self::NOW + (int) ($this->transport->requests !== []),
        );

        $this->assertSame('more', $this->tick(self::NOW));
        $this->assertSame([], $this->keySource->reads);
        $this->assertSame('more', $this->tick(self::NOW + 1));
        $this->assertCount(1, $this->transport->requests);
        $this->assertSame('running', $this->request($first)['status']);
        $this->assertSame('queued', $this->request($second)['status']);

        $this->transport->replies['/api/deployment.allByCompose'] = [
            $this->remote('second-run', $this->request($second)['title_token'], 'running'),
        ];
        $this->assertSame('done', $this->tick(self::NOW + 2));
        $this->assertSame('running', $this->request($second)['status']);
        $this->assertSame(['/api/deployment.all', '/api/deployment.allByCompose'], array_column($this->transport->requests, 1));
    }

    public function testFollowerProcessesAtMostOneHundredCandidatesPerRun(): void
    {
        $runs = [];
        for ($index = 0; $index < 150; ++$index) {
            $id = $this->queued();
            $runs[] = $this->remote('run-'.$id, $this->request($id)['title_token'], 'running');
        }
        $this->transport->replies['/api/deployment.all'] = $runs;
        $db = $this->container['db'];

        $this->assertSame('more', $this->tick(self::NOW + 3600));
        $this->assertSame(100, $db->table('deploy_requests')->eq('status', 'running')->count());
        $this->assertSame(50, $db->table('deploy_requests')->eq('status', 'queued')->count());
        $this->assertSame('done', $this->tick(self::NOW + 3600));
        $this->assertSame(150, $db->table('deploy_requests')->eq('status', 'running')->count());
    }

    public function testStoredFinalLogKeepsOnlyCompleteLinesWithinTheByteCap(): void
    {
        $id = $this->queued();
        $this->transport->replies['/api/deployment.all'] = [
            $this->remote('remote-run', $this->request($id)['title_token'], 'done'),
        ];
        $firstLine = str_repeat('x', 1023)."\n";
        $lastLine = str_repeat('z', 1023)."\n";
        $this->transport->replies['/api/deployment.readLogs'] = str_repeat($firstLine, 199).$lastLine;

        $this->assertSame('done', $this->tick());
        $log = $this->request($id)['log_tail'];
        $this->assertLessThanOrEqual(65536, strlen($log));
        $this->assertTrue($log === str_repeat($firstLine, 63).$lastLine, 'The tail must keep the latest complete lines');
    }

    public function testStoredFinalLogKeepsUtf8SuffixOfAnOversizedLastLine(): void
    {
        $id = $this->queued();
        $this->transport->replies['/api/deployment.all'] = [
            $this->remote('remote-run', $this->request($id)['title_token'], 'done'),
        ];
        $lastLine = str_repeat('é', 51200)."\n";
        $this->transport->replies['/api/deployment.readLogs'] = $lastLine;

        $this->assertSame('done', $this->tick());
        $log = $this->request($id)['log_tail'];
        $this->assertLessThanOrEqual(65536, strlen($log));
        $this->assertNotSame('', $log);
        $this->assertTrue(mb_check_encoding($log, 'UTF-8'));
        $this->assertTrue($log === str_repeat('é', 32767)."\n");
    }

    public function testForemanHookRegistersAndRunsWithoutForeman(): void
    {
        $listeners = $this->container['hook']->getListeners('foreman:jobs');
        $this->assertCount(1, $listeners);
        [$job] = $listeners[0]();
        $this->assertSame('deploy.follow', $job['id']);
        $this->assertSame('Deploy', $job['plugin']);
        $this->assertSame(60, $job['interval']);
        $this->assertSame(20, $job['budget']);
        $this->assertSame('done', $job['run'](self::NOW, 'cli')['status']);
    }

    private function tick(?int $deadline = null): string
    {
        return (new Follower($this->container))->run($deadline ?? $this->now + 20, 'cli')['status'];
    }

    private function connection(string $ref): int
    {
        $id = $this->container['deployConnections']->create([
            'name' => 'Dokploy', 'base_url' => 'https://deploy.example.test', 'vault_ref' => $ref,
        ], $this->users['admin']);
        $this->container['deployConnections']->share($id, $this->project);

        return $id;
    }

    private function target(int $connection, string $kind, string $service): int
    {
        return $this->container['db']->table('deploy_targets')->persist([
            'project_id' => $this->project, 'connection_id' => $connection,
            'service_kind' => $kind, 'service_id' => $service, 'environment_id' => 'env-1',
            'remote_project_id' => 'remote-1', 'label' => 'Web',
            'created_by' => $this->users['admin'], 'created_at' => self::NOW,
        ]);
    }

    private function queued(?int $target = null): int
    {
        $requests = $this->container['deployRequests'];
        $id = $requests->create([
            'task_id' => $this->task, 'project_id' => $this->project, 'target_id' => $target ?? $this->target,
            'requested_by' => $this->users['member'], 'via' => 'web', 'action' => 'deploy', 'status' => 'approved',
        ]);
        $requests->transition($id, 'queued', $this->users['member']);

        return $id;
    }

    private function request(int $id): array
    {
        return $this->container['deployRequests']->getById($id);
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

    private function remote(string $id, string $title, string $status): array
    {
        return ['deploymentId' => $id, 'title' => $title, 'status' => $status, 'createdAt' => '2025-11-24T16:00:00Z'];
    }

    private function terminalReplies(): void
    {
        $this->transport->replies['/api/application.one'] = ['env' => 'TOKEN='.self::ENV_VALUE."\nPUBLIC=short"];
        $this->transport->replies['/api/deployment.readLogs'] =
            str_repeat("build line\n", 205)."\x1b[31m".self::KEY."\x1b[0m ".self::ENV_VALUE." short\n";
    }

    private function assertNoSecrets(mixed $output, #[\SensitiveParameter] string $blob = ''): void
    {
        $raw = serialize($output);
        foreach ([self::KEY, self::ENV_VALUE, $blob] as $secret) {
            $this->assertFalse($secret !== '' && str_contains($raw, $secret), 'A secret was exposed');
        }
    }
}
