<?php

namespace Kanboard\Plugin\Deploy\Test;

use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Deploy\Model\Access;
use Kanboard\Plugin\Deploy\Model\AgentCheck;
use KanboardTests\units\Base;

final class AccessTest extends Base
{
    use DeployHarness;

    private Access $access;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDeploy();
        $this->access = new Access($this->container);
        $this->users['custom'] = (int) $this->container['userModel']->create(['username' => 'custom']);
        $this->container['projectUserRoleModel']->addUser($this->project, $this->users['custom'], 'release-operator');
    }

    /** @dataProvider requestRoles */
    public function testRequestAndCancelRequireProjectMembership(string $user, ?string $reason): void
    {
        $taskId = (int) $this->container['taskCreationModel']->create(['title' => 'Deploy', 'project_id' => $this->project]);
        $targetId = $this->createTarget($this->project);

        $this->assertSame($reason, $this->access->canRequest($this->users[$user], $taskId, $targetId));
        $this->assertSame($reason, $this->access->canCancel($this->users[$user], ['project_id' => $this->project]));
    }

    public static function requestRoles(): array
    {
        return [
            'member' => ['member', null],
            'manager' => ['manager', null],
            'admin' => ['admin', null],
            'custom role' => ['custom', null],
            'viewer' => ['viewer', 'role'],
            'outsider' => ['outsider', 'project'],
        ];
    }

    public function testRequestRequiresATargetInTheTasksProject(): void
    {
        $taskId = (int) $this->container['taskCreationModel']->create(['title' => 'Deploy', 'project_id' => $this->project]);
        $targetId = $this->createTarget($this->otherProject);
        $manager = $this->users['manager'];

        $this->assertSame('target', $this->access->canRequest($manager, $taskId, $targetId));
        $this->assertSame('target', $this->access->canRequest($manager, $taskId, 0));
    }

    public function testMissingTaskIsDeniedWithProjectReason(): void
    {
        $targetId = $this->createTarget($this->project);

        $this->assertSame('project', $this->access->canRequest($this->users['admin'], 0, $targetId));
    }

    /** @dataProvider approvalRoles */
    public function testApprovalRequiresADifferentHumanManager(string $user, string $requester, ?string $reason): void
    {
        $request = ['project_id' => $this->project, 'requested_by' => $this->users[$requester]];

        $this->assertSame($reason, $this->access->canApprove($this->users[$user], $request));
    }

    public static function approvalRoles(): array
    {
        return [
            'manager' => ['manager', 'member', null],
            'admin' => ['admin', 'member', null],
            'requester' => ['manager', 'manager', 'self_approval'],
            'agent admin' => ['bot', 'member', 'agent'],
            'member' => ['member', 'manager', 'role'],
            'custom role' => ['custom', 'member', 'role'],
            'outsider' => ['outsider', 'member', 'project'],
        ];
    }

    public function testAgentCheckCanReportNoAgentWithoutDenyingApproval(): void
    {
        $this->container['deployAgentCheck'] = new AgentCheck($this->container, '\No\Such\AgentTable');
        $request = ['project_id' => $this->project, 'requested_by' => $this->users['member']];

        $this->assertNull($this->access->canApprove($this->users['bot'], $request));
    }

    public function testAgentWithProjectManagerRoleCannotApprove(): void
    {
        $bot = $this->users['bot'];
        $this->assertTrue($this->container['userModel']->update(['id' => $bot, 'role' => Role::APP_USER]));
        $this->assertTrue($this->container['projectUserRoleModel']->addUser($this->project, $bot, Role::PROJECT_MANAGER));
        $request = ['project_id' => $this->project, 'requested_by' => $this->users['member']];

        $this->assertSame('agent', $this->access->canApprove($bot, $request));
    }

    public function testOnlyRequesterCanWithdraw(): void
    {
        $request = ['requested_by' => (string) $this->users['member']];

        $this->assertNull($this->access->canWithdraw($this->users['member'], $request));
        $this->assertSame('own_request_only', $this->access->canWithdraw($this->users['admin'], $request));
    }

    private function createTarget(int $projectId): int
    {
        $db = $this->container['db'];
        $connection = $db->table('deploy_connections')->persist([
            'name' => 'Dokploy',
            'backend' => 'dokploy',
            'base_url' => 'https://deploy.example.test',
            'vault_ref' => 'vault://1/key',
            'created_by' => $this->users['admin'],
            'created_at' => ($this->container['deployClock'])(),
        ]);

        return $db->table('deploy_targets')->persist([
            'project_id' => $projectId,
            'connection_id' => $connection,
            'service_kind' => 'application',
            'service_id' => 'service-1',
            'environment_id' => 'environment-1',
            'remote_project_id' => 'project-1',
            'label' => 'Deploy',
            'created_by' => $this->users['admin'],
            'created_at' => ($this->container['deployClock'])(),
        ]);
    }
}
