<?php

namespace Kanboard\Plugin\Deploy\Test\Live;

use Kanboard\Plugin\Deploy\Backend\BackendRegistry;
use Kanboard\Plugin\Deploy\Model\SealKeyFile;
use Kanboard\Plugin\Deploy\Model\Sealer;
use Kanboard\Plugin\Deploy\Service\Follower;
use KanboardTests\units\Base;

require_once 'tests/units/Base.php';
require_once __DIR__.'/../DeployHarness.php';

/**
 * Opt-in request path against a real Dokploy (see Test/Live/README.md): run, env set and unset,
 * then a protected run approved with step-up. Skipped unless DEPLOY_LIVE_URL and
 * DEPLOY_LIVE_KEY_FILE are set. The key is read from the file and never printed.
 */
class RequestPathLiveTest extends Base
{
    use \Kanboard\Plugin\Deploy\Test\DeployHarness {
        tearDown as private tearDownDeploy;
    }

    private const PASSWORD = 'live-approval-password';

    private string $key = '';
    private string $sealDir = '';

    public function testRequestPathEndToEnd(): void
    {
        $url = getenv('DEPLOY_LIVE_URL') ?: '';
        $keyFile = getenv('DEPLOY_LIVE_KEY_FILE') ?: '';
        if ($url === '' || $keyFile === '') {
            $this->markTestSkipped('DEPLOY_LIVE_URL and DEPLOY_LIVE_KEY_FILE not set');
        }
        $this->assertFileIsReadable($keyFile, 'DEPLOY_LIVE_KEY_FILE is not readable');
        foreach (file($keyFile, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (str_starts_with($line, 'API_KEY=')) {
                $this->key = trim(substr($line, 8), " \"'");
            }
        }
        $this->assertNotSame('', $this->key, 'no API_KEY= line in the key file');

        $this->setUpDeploy();
        $c = $this->container;
        $key = $this->key;
        $c['deployClock'] = $c->protect(static fn (): int => time());
        $c['deployKeySource'] = new class ($key) {
            public function __construct(#[\SensitiveParameter] private readonly string $key)
            {
            }

            public function key(string $ref, string $jobRef): string
            {
                return $this->key;
            }
        };
        $c['deployBackends'] = new BackendRegistry();
        $this->sealDir = sys_get_temp_dir().'/deploy-live-'.bin2hex(random_bytes(12));
        mkdir($this->sealDir, 0700);
        $c['deploySealer'] = new Sealer(new SealKeyFile($this->sealDir.'/seal.key'));

        $admin = $this->users['admin'];
        $manager = $this->users['manager'];
        $c['userModel']->update(['id' => $admin, 'password' => self::PASSWORD]);

        $connection = $c['deployConnections']->create([
            'name' => 'Local Dokploy', 'base_url' => $url, 'vault_ref' => 'vault://1/key', 'allow_private' => 1,
        ], $admin);
        $c['deployConnections']->share($connection, $this->project);
        $backend = $c['deployBackends']->get('dokploy', ['base_url' => $url, 'allow_private' => 1], $key);
        $entry = null;
        foreach ($backend->tree()->entries as $candidate) {
            if ($candidate['service_kind'] === 'application' && $candidate['service_name'] === 'whoami') {
                $entry = $candidate;
            }
        }
        $this->assertNotNull($entry, 'no application named whoami; see Test/Live/README.md');
        $targetId = $c['deployTargets']->add(
            $this->project, $connection, 'application', $entry['service_id'], $entry['environment_id'], 'whoami', $admin,
        );
        $target = $c['db']->table('deploy_targets')->eq('id', $targetId)->findOne();
        $task = (int) $c['taskCreationModel']->create(['title' => 'Ship whoami', 'project_id' => $this->project]);
        $requests = $c['deployRequestService'];

        // 1. An unprotected run is followed to done, with a scrubbed log tail.
        $run = $requests->run($manager, $task, $targetId, false);
        $this->assertSame('queued', $run['status']);
        $row = $this->followUntilEnded($run['request_id']);
        $this->assertSame('done', $row['status'], 'run ended '.$row['status'].' '.($row['error_code'] ?? ''));
        $this->assertNotSame('', (string) $row['log_tail']);
        $this->assertStringNotContainsString($key, (string) $row['log_tail']);

        // 2. An env set lands in Dokploy and its value stays out of the event log.
        $probe = bin2hex(random_bytes(12));
        try {
            $set = $requests->env($manager, $task, $targetId, ['DEPLOY_LIVE_PROBE' => $probe], []);
            $this->assertSame('done', $set['status']);
            $this->assertStringContainsString('DEPLOY_LIVE_PROBE='.$probe, $backend->env($target));
            $this->assertNoValueInEvents($set['request_id'], $probe);

            // 3. Unset it again.
            $unset = $requests->env($manager, $task, $targetId, [], ['DEPLOY_LIVE_PROBE']);
            $this->assertSame('done', $unset['status']);
            $this->assertStringNotContainsString('DEPLOY_LIVE_PROBE', $backend->env($target));
        } finally {
            // Leave the live app as it was even when an assertion above fails.
            $env = $backend->env($target);
            if (str_contains($env, 'DEPLOY_LIVE_PROBE=')) {
                $backend->setEnv($target, \Kanboard\Plugin\Deploy\Model\EnvDiff::apply($env, [], ['DEPLOY_LIVE_PROBE']));
            }
        }

        // 4. A protected run waits for approval without touching Dokploy, then runs once approved.
        $c['deployTargets']->setProtected($targetId, true, $admin);
        $gated = $requests->run($manager, $task, $targetId, false);
        $this->assertSame('pending_approval', $gated['status']);
        $token = $c['deployRequests']->getById($gated['request_id'])['title_token'];
        sleep(5);
        $this->assertNull($backend->findRun($target, $token), 'a gated request reached Dokploy');
        $approved = $c['deployApprovals']->approve($gated['request_id'], $admin, self::PASSWORD);
        $this->assertSame('queued', $approved['status']);
        $row = $this->followUntilEnded($gated['request_id']);
        $this->assertSame('done', $row['status'], 'approved run ended '.$row['status'].' '.($row['error_code'] ?? ''));
        $this->assertSame($admin, (int) $row['approved_by']);
        $this->assertStringNotContainsString($key, (string) $row['log_tail']);

        fwrite(STDERR, sprintf(
            "\nlive: request path ok (run %d, env %d/%d, approved %d)\n",
            $run['request_id'], $set['request_id'], $unset['request_id'], $gated['request_id'],
        ));
    }

    private function followUntilEnded(int $requestId): array
    {
        $follower = new Follower($this->container);
        $deadline = time() + 180;
        do {
            $follower->run(time() + 20, 'manual');
            $row = $this->container['deployRequests']->getById($requestId);
            if (!in_array($row['status'], ['queued', 'running'], true)) {
                return $row;
            }
            sleep(3);
        } while (time() < $deadline);

        $this->fail('request '.$requestId.' still '.$row['status'].' after 180 s');
    }

    private function assertNoValueInEvents(int $requestId, string $value): void
    {
        $events = $this->container['db']->table('deploy_events')->eq('request_id', $requestId)->findAll();
        $this->assertNotEmpty($events);
        $this->assertStringNotContainsString($value, json_encode($events, JSON_THROW_ON_ERROR));
    }

    protected function tearDown(): void
    {
        if ($this->sealDir !== '') {
            if (is_file($this->sealDir.'/seal.key')) {
                unlink($this->sealDir.'/seal.key');
            }
            rmdir($this->sealDir);
        }
        $this->tearDownDeploy();
    }
}
