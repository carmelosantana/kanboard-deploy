<?php

namespace Kanboard\Plugin\Deploy\Test;

use KanboardTests\units\Base;
use PDOException;

final class SchemaTest extends Base
{
    use DeployHarness;

    private int $connection;
    private int $target;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDeploy();

        $db = $this->container['db'];
        $this->connection = (int) $db->table('deploy_connections')->persist([
            'name' => 'Local Dokploy',
            'backend' => 'dokploy',
            'base_url' => 'https://deploy.example.test',
            'vault_ref' => 'vault://1/key',
            'created_by' => $this->users['admin'],
            'created_at' => 1764000000,
        ]);
        $db->table('deploy_connection_projects')->insert([
            'connection_id' => $this->connection,
            'project_id' => $this->project,
        ]);
        $this->target = (int) $db->table('deploy_targets')->persist([
            'project_id' => $this->project,
            'connection_id' => $this->connection,
            'service_kind' => 'application',
            'service_id' => 'service-1',
            'environment_id' => 'environment-1',
            'remote_project_id' => 'remote-project-1',
            'label' => 'Web service',
            'created_by' => $this->users['manager'],
            'created_at' => 1764000000,
        ]);
    }

    public function testRowsAndDefaults(): void
    {
        $db = $this->container['db'];
        $connection = $db->table('deploy_connections')->eq('id', $this->connection)->findOne();
        $this->assertEquals([
            'id' => $this->connection,
            'name' => 'Local Dokploy',
            'backend' => 'dokploy',
            'base_url' => 'https://deploy.example.test',
            'allow_private' => 0,
            'vault_ref' => 'vault://1/key',
            'backend_version' => null,
            'key_role' => null,
            'last_check_at' => null,
            'last_check_status' => null,
            'created_by' => $this->users['admin'],
            'created_at' => 1764000000,
        ], $connection);
        $this->assertContains($connection['allow_private'], [0, '0']);

        $this->assertEquals([
            'connection_id' => $this->connection,
            'project_id' => $this->project,
        ], $db->table('deploy_connection_projects')->eq('connection_id', $this->connection)->findOne());

        $target = $db->table('deploy_targets')->eq('id', $this->target)->findOne();
        $this->assertEquals([
            'id' => $this->target,
            'project_id' => $this->project,
            'connection_id' => $this->connection,
            'service_kind' => 'application',
            'service_id' => 'service-1',
            'environment_id' => 'environment-1',
            'remote_project_id' => 'remote-project-1',
            'label' => 'Web service',
            'protected' => 0,
            'created_by' => $this->users['manager'],
            'created_at' => 1764000000,
        ], $target);
        $this->assertContains($target['protected'], [0, '0']);
    }

    public function testDuplicateTargetThrows(): void
    {
        $pdo = $this->container['db']->getConnection();
        $statement = $pdo->prepare('INSERT INTO deploy_targets
            (project_id, connection_id, service_kind, service_id, environment_id, remote_project_id, label, created_by, created_at)
            SELECT project_id, connection_id, service_kind, service_id, environment_id, remote_project_id, label, created_by, created_at
            FROM deploy_targets WHERE id = ?');

        $this->expectException(PDOException::class);
        $this->expectExceptionCode(DB_DRIVER === 'postgres' ? '23505' : '23000');
        $statement->execute([$this->target]);
    }

    public function testDeletingProjectCascadesToSharesAndTargets(): void
    {
        $db = $this->container['db'];
        $this->assertTrue($db->table('projects')->eq('id', $this->project)->remove());
        $this->assertSame(0, $db->table('deploy_connection_projects')->eq('project_id', $this->project)->count());
        $this->assertSame(0, $db->table('deploy_targets')->eq('project_id', $this->project)->count());
    }

    public function testDeletingConnectionCascadesToSharesAndTargets(): void
    {
        $db = $this->container['db'];
        $this->assertTrue($db->table('deploy_connections')->eq('id', $this->connection)->remove());
        $this->assertSame(0, $db->table('deploy_connection_projects')->eq('connection_id', $this->connection)->count());
        $this->assertSame(0, $db->table('deploy_targets')->eq('connection_id', $this->connection)->count());
    }
}
