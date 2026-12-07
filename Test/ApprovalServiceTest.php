<?php

namespace Kanboard\Plugin\Deploy\Test;

use DomainException;
use Kanboard\Core\Security\Totp;
use Kanboard\Model\CommentModel;
use Kanboard\Model\UserLockingModel;
use Psr\Log\LoggerInterface;
use Kanboard\Plugin\Deploy\Backend\BackendRegistry;
use Kanboard\Plugin\Deploy\Model\SealKeyFile;
use Kanboard\Plugin\Deploy\Model\Sealer;
use KanboardTests\units\Base;
use PDO;

require_once __DIR__.'/DeployHarness.php';
require_once __DIR__.'/FakeTransport.php';

final class ApprovalServiceTest extends Base
{
    use DeployHarness {
        tearDown as private tearDownDeploy;
    }

    private const NOW = 1764000000;
    private const PASSWORD = 'local-approval-password';
    private const OTP_SECRET = 'JBSWY3DPEHPK3PXP';
    private const OLD_VALUE = 'approval-old-env-value';
    private const NEW_VALUE = 'approval-new-env-value';

    private int $now = self::NOW;
    private int $task;
    private int $target;
    private string $sealDir;
    private FakeTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDeploy();
        $c = $this->container;
        $c['deployClock'] = $c->protect(fn (): int => $this->now);
        $this->sealDir = sys_get_temp_dir().'/deploy-approval-'.bin2hex(random_bytes(12));
        mkdir($this->sealDir, 0700);
        $c['deploySealer'] = new Sealer(new SealKeyFile($this->sealDir.'/seal.key'));
        $this->transport = new FakeTransport();
        $this->transport->replies['/api/application.one'] = ['env' => 'TOKEN='.self::OLD_VALUE];
        $c['deployBackends'] = new BackendRegistry($this->transport);

        $connection = $c['deployConnections']->create([
            'name' => 'Dokploy', 'base_url' => 'https://deploy.example.test', 'vault_ref' => 'vault://1/key',
        ], $this->users['admin']);
        $c['deployConnections']->share($connection, $this->project);
        $this->target = $c['db']->table('deploy_targets')->persist([
            'project_id' => $this->project, 'connection_id' => $connection,
            'service_kind' => 'application', 'service_id' => 'app-1', 'environment_id' => 'env-1',
            'remote_project_id' => 'remote-1', 'label' => 'Web', 'protected' => 1,
            'created_by' => $this->users['admin'], 'created_at' => self::NOW,
        ]);
        $this->task = $c['taskCreationModel']->create(['title' => 'Deploy', 'project_id' => $this->project]);
        foreach (['manager', 'member', 'bot', 'admin'] as $user) {
            $c['userModel']->update(['id' => $this->users[$user], 'password' => self::PASSWORD]);
        }
    }

    protected function tearDown(): void
    {
        if (is_file($this->sealDir.'/seal.key')) {
            unlink($this->sealDir.'/seal.key');
        }
        rmdir($this->sealDir);
        $this->tearDownDeploy();
    }

    public function testApprovalRecordsTheApproverAndSubmitsOnlyOnce(): void
    {
        $id = $this->pendingDeploy();

        $this->assertSame(['request_id' => $id, 'status' => 'queued'], $this->approve($id));
        $row = $this->request($id);
        $manager = $this->users['manager'];
        $this->assertSame('queued', $row['status']);
        $this->assertSame($manager, (int) $row['approved_by']);
        $this->assertSame(self::NOW, (int) $row['approved_at']);
        $this->assertSame(['requested', 'gated', 'approved', 'submitted'], $this->eventNames($id));
        $events = $this->container['deployEvents']->forRequest($id);
        $this->assertSame([$manager, $manager], array_map('intval', array_column(array_slice($events, 2), 'actor_id')));
        $this->assertContains("Deploy: request $id approved by manager", $this->comments());

        $this->assertProblem(-32003, 'wrong_state', fn () => $this->approve($id, 'admin'));
        $this->assertSame(['/api/application.deploy'], $this->calls());
        $this->assertSame(['requested', 'gated', 'approved', 'submitted'], $this->eventNames($id));
    }

    public function testApprovalSkipsItsCommentWhenTaskDisappearsAfterCommit(): void
    {
        $id = $this->pendingDeploy();
        $c = $this->container;
        $locking = $this->getMockBuilder(UserLockingModel::class)->disableOriginalConstructor()
            ->onlyMethods(['isLocked', 'resetFailedLogin'])->getMock();
        $locking->method('isLocked')->willReturn(false);
        $locking->expects($this->once())->method('resetFailedLogin')->willReturnCallback(function () use ($c): void {
            $this->assertTrue($c['taskModel']->remove($this->task));
        });
        unset($c['userLockingModel']);
        $c['userLockingModel'] = $locking;
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning')->with('task_note_write_failed');
        unset($c['logger']);
        $c['logger'] = $logger;

        $this->assertSame(['request_id' => $id, 'status' => 'queued'], $this->approve($id));
        $this->assertSame(['requested', 'gated', 'approved', 'submitted'], $this->eventNames($id));
    }

    public function testApprovalRejectsWrongPasswordAndMissingLocalHash(): void
    {
        $id = $this->pendingDeploy();
        $this->assertProblem(-32001, 'step_up', fn () => $this->approve($id, password: 'wrong-password'));
        $this->container['db']->table('users')->eq('id', $this->users['manager'])->update(['password' => '']);
        $this->assertProblem(-32001, 'step_up', fn () => $this->approve($id));

        $this->assertPending($id);
        $this->assertSame([], $this->calls());
    }

    public function testEnrolledManagerNeedsAValidTotpCode(): void
    {
        $this->container['userModel']->update([
            'id' => $this->users['manager'], 'twofactor_activated' => 1, 'twofactor_secret' => self::OTP_SECRET,
        ]);
        $id = $this->pendingDeploy();
        $totp = new Totp();
        $secret = $totp->base32Decode(self::OTP_SECRET);
        $period = intdiv(time(), Totp::PERIOD);
        $prefix = substr($totp->hotp($secret, $period), 0, -1);
        $digits = '0123456789';
        // Exclude accepted codes in the current window and across the next rollover.
        for ($offset = -1; $offset <= 2; ++$offset) {
            $code = $totp->hotp($secret, $period + $offset);
            if (str_starts_with($code, $prefix)) {
                $digits = str_replace($code[5], '', $digits);
            }
        }
        $wrongOtp = $prefix.$digits[0];
        $this->assertProblem(-32001, 'step_up', fn () => $this->approve($id, otp: $wrongOtp));
        $this->assertPending($id);
        $this->assertSame([], $this->calls());
        $locking = $this->container['userLockingModel'];
        $this->assertSame(1, $locking->getFailedLogin('manager'));

        $otp = $totp->hotp($secret, $period);
        $this->assertSame('queued', $this->approve($id, otp: $otp)['status']);
        $this->assertSame(0, $locking->getFailedLogin('manager'));
        $this->assertSame(['/api/application.deploy'], $this->calls());
    }

    public function testEnrolledManagerCannotApproveWithoutAWellFormedCode(): void
    {
        $this->container['userModel']->update([
            'id' => $this->users['manager'], 'twofactor_activated' => 1, 'twofactor_secret' => self::OTP_SECRET,
        ]);
        $id = $this->pendingDeploy();
        $this->assertProblem(-32001, 'step_up', fn () => $this->approve($id));
        $this->assertProblem(-32001, 'step_up', fn () => $this->approve($id, otp: 'not-a-code'));
        $this->assertPending($id);
        $this->assertSame([], $this->calls());
    }

    public function testPasswordFailuresLockTheApproverAtTheKanboardThreshold(): void
    {
        $id = $this->pendingDeploy();
        $started = time();
        for ($attempt = 0; $attempt < BRUTEFORCE_LOCKDOWN; ++$attempt) {
            $this->assertProblem(-32001, 'step_up', fn () => $this->approve($id, password: 'wrong-password'));
        }

        $this->assertProblem(-32001, 'step_up', fn () => $this->approve($id));
        $this->assertPending($id);
        $this->assertSame([], $this->calls());
        $locking = $this->container['userLockingModel'];
        $this->assertSame((int) BRUTEFORCE_LOCKDOWN, $locking->getFailedLogin('manager'));
        $this->assertTrue($locking->isLocked('manager'));
        $manager = $this->container['userModel']->getById($this->users['manager']);
        $duration = BRUTEFORCE_LOCKDOWN_DURATION * 60;
        $this->assertGreaterThanOrEqual($started + $duration, (int) $manager['lock_expiration_date']);
        $this->assertLessThanOrEqual(time() + $duration, (int) $manager['lock_expiration_date']);
    }

    public function testRequesterAgentAndMemberCannotApproveWithCorrectPasswords(): void
    {
        $id = $this->pendingDeploy('manager');
        foreach (['manager' => 'self_approval', 'bot' => 'agent', 'member' => 'role'] as $user => $reason) {
            $this->assertProblem(-32001, $reason, fn () => $this->approve($id, $user));
        }
        $this->assertPending($id);
        $this->assertSame([], $this->calls());
    }

    public function testExpiryAtDeadlineEndsTheRequestAndWipesTheSeal(): void
    {
        $id = $this->pendingEnv();
        $this->now += 86400;

        $this->assertProblem(-32003, 'expired', fn () => $this->approve($id));
        $this->assertEndedWithoutApproval($id, 'expired');
    }

    /** @dataProvider changedMappings */
    public function testChangedMappingRefusesTheRequestAndWipesTheSeal(array $changes): void
    {
        $id = $this->pendingEnv();
        $this->container['db']->table('deploy_targets')->eq('id', $this->target)->update($changes);

        $this->assertProblem(-32003, 'mapping_changed', fn () => $this->approve($id));
        $this->assertEndedWithoutApproval($id, 'refused');
    }

    public static function changedMappings(): array
    {
        return [
            [['service_kind' => 'compose']],
            [['service_id' => 'app-2']],
            [['environment_id' => 'env-2']],
            [['protected' => 0]],
        ];
    }

    public function testInFlightConflictRollsBackTheApprovalAndAllowsRetry(): void
    {
        $id = $this->pendingDeploy();
        $sibling = $this->pendingDeploy();
        $this->approve($sibling);
        $comments = $this->comments();
        $locking = $this->container['userLockingModel'];
        $locking->incrementFailedLogin('manager');

        $this->assertProblem(-32003, 'in_flight', fn () => $this->approve($id));
        $this->assertSame(0, $locking->getFailedLogin('manager'));
        $this->assertPending($id);
        $this->assertSame($comments, $this->comments());
        $this->assertSame(['/api/application.deploy'], $this->calls());

        $this->container['deployRequests']->transition($sibling, 'done', $this->users['manager']);
        $this->assertSame('queued', $this->approve($id)['status']);
        $this->assertSame(['/api/application.deploy', '/api/application.deploy'], $this->calls());
    }

    public function testLostStatusUpdateMapsToWrongState(): void
    {
        $pdo = $this->container['db']->getConnection();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            $this->markTestSkipped('Uses a SQLite trigger to simulate a lost status update');
        }
        $id = $this->pendingDeploy();
        $pdo->exec("CREATE TEMP TRIGGER skip_approval BEFORE UPDATE ON deploy_requests
            WHEN NEW.status = 'approved' BEGIN SELECT RAISE(IGNORE); END");

        $this->assertProblem(-32003, 'wrong_state', fn () => $this->approve($id));
        $this->assertPending($id);
        $this->assertSame([], $this->calls());
    }

    public function testEnvApprovalWritesAndWipesTheSealAndPublishesCommentsAfterCommit(): void
    {
        $id = $this->pendingEnv();
        $this->container['db']->table('deploy_targets')->eq('id', $this->target)->update(['label' => 'Renamed']);
        $notes = [];
        $this->container['dispatcher']->addListener(CommentModel::EVENT_CREATE, function ($event) use (&$notes): void {
            $notes[] = [$event['comment']['comment'], $this->container['db']->getConnection()->inTransaction()];
        });

        $this->assertSame(['request_id' => $id, 'status' => 'done'], $this->approve($id, 'admin'));
        $this->assertSame('done', $this->request($id)['status']);
        $this->assertTrue($this->request($id)['sealed_values'] === null, 'Seal was retained');
        $this->assertSame(['requested', 'gated', 'approved', 'env_written'], $this->eventNames($id));
        $this->assertSame(['/api/application.one', '/api/application.one', '/api/application.saveEnvironment'], $this->calls());
        $this->assertTrue(
            str_contains($this->transport->requests[2][2]['env'], 'TOKEN='.self::NEW_VALUE),
            'The backend received the wrong env',
        );
        $this->assertSame([["Deploy: request $id approved by admin", false], ["Deploy: request $id done", false]], $notes);
    }

    public function testExecutionFailureCommitsErrorAndWipesTheSeal(): void
    {
        $id = $this->pendingEnv();
        $this->transport->replies['/api/application.one'] = ['env' => 'TOKEN=changed-env-value'];

        $this->assertProblem(-32003, 'stale_env', fn () => $this->approve($id));
        $row = $this->request($id);
        $this->assertSame('error', $row['status']);
        $this->assertSame('stale_env', $row['error_code']);
        $this->assertTrue($row['sealed_values'] === null, 'Seal was retained');
        $this->assertSame(['requested', 'gated', 'approved', 'finished'], $this->eventNames($id));
        $this->assertSame(['/api/application.one', '/api/application.one'], $this->calls());
        $this->assertSame(["Deploy: request $id approved by manager", "Deploy: request $id error"], array_slice($this->comments(), -2));
    }

    private function pendingDeploy(string $requester = 'member'): int
    {
        return $this->container['deployRequestService']->run($this->users[$requester], $this->task, $this->target, false)['request_id'];
    }

    private function pendingEnv(): int
    {
        $result = $this->container['deployRequestService']->env(
            $this->users['member'], $this->task, $this->target, ['TOKEN' => self::NEW_VALUE], [],
        );
        $this->assertTrue($this->request($result['request_id'])['sealed_values'] !== null, 'No pending seal');
        return $result['request_id'];
    }

    private function approve(
        int $id,
        string $user = 'manager',
        #[\SensitiveParameter] string $password = self::PASSWORD,
        #[\SensitiveParameter] ?string $otp = null,
    ): array {
        return $this->container['deployApprovals']->approve($id, $this->users[$user], $password, $otp);
    }

    private function request(int $id): array
    {
        return $this->container['deployRequests']->getById($id);
    }

    private function eventNames(int $id): array
    {
        return array_column($this->container['deployEvents']->forRequest($id), 'event');
    }

    private function comments(): array
    {
        return array_column($this->container['db']->table('comments')->eq('task_id', $this->task)->asc('id')->findAll(), 'comment');
    }

    private function calls(): array
    {
        return array_column($this->transport->requests, 1);
    }

    private function assertPending(int $id): void
    {
        $row = $this->request($id);
        $this->assertSame('pending_approval', $row['status']);
        $this->assertNull($row['approved_by']);
        $this->assertNull($row['approved_at']);
        $this->assertSame(['requested', 'gated'], $this->eventNames($id));
    }

    private function assertEndedWithoutApproval(int $id, string $state): void
    {
        $row = $this->request($id);
        $this->assertSame($state, $row['status']);
        $this->assertSame($this->now, (int) $row['finished_at']);
        $this->assertNull($row['approved_by']);
        $this->assertTrue($row['sealed_values'] === null, 'Seal was retained');
        $this->assertSame(['requested', 'gated', $state], $this->eventNames($id));
        $this->assertContains("Deploy: request $id $state", $this->comments());
        $this->assertSame(['/api/application.one'], $this->calls());
    }

    private function assertProblem(int $code, string $reason, callable $operation): void
    {
        try {
            $operation();
            $this->fail('Approval did not report a domain error');
        } catch (DomainException $e) {
            $this->assertSame($code, $e->getCode());
            $this->assertTrue($e->getMessage() === $reason, 'Approval returned the wrong reason');
        }
    }
}
