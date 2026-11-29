<?php

namespace Kanboard\Plugin\Deploy\Test;

use KanboardTests\units\Base;
use PDO;
use PDOException;
use const Kanboard\Plugin\Deploy\Schema\VERSION;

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

    public function testRequestAndEventColumns(): void
    {
        $this->assertSame(3, VERSION);
        $requests = $this->columns('deploy_requests');
        $this->assertEqualsCanonicalizing([
            'id', 'task_id', 'project_id', 'target_id', 'action', 'requested_by', 'via', 'status',
            'title_token', 'remote_deployment_id', 'env_keys', 'env_base_hash', 'sealed_values',
            'approved_by', 'approved_at', 'expires_at', 'created_at', 'started_at', 'finished_at',
            'error_code', 'log_tail', 'refreshed_at', 'scrub_values',
        ], array_keys($requests));
        $this->assertSame(match (DB_DRIVER) {
            'mysql' => 'MEDIUMBLOB',
            'postgres' => 'BYTEA',
            default => 'BLOB',
        }, $requests['sealed_values']);
        $this->assertSame($requests['sealed_values'], $requests['scrub_values']);
        $this->assertSame(DB_DRIVER === 'mysql' ? 'MEDIUMTEXT' : 'TEXT', $requests['log_tail']);

        $events = $this->columns('deploy_events');
        $this->assertEqualsCanonicalizing(['id', 'request_id', 'at', 'actor_id', 'event', 'data'], array_keys($events));
        $this->assertSame('TEXT', $events['data']);
    }

    public function testRequestIndexes(): void
    {
        $pdo = $this->container['db']->getConnection();
        $indexes = match (DB_DRIVER) {
            'mysql' => $pdo->query("SELECT GROUP_CONCAT(column_name ORDER BY seq_in_index)
                FROM information_schema.statistics WHERE table_schema = DATABASE()
                AND table_name = 'deploy_requests' GROUP BY index_name")->fetchAll(PDO::FETCH_COLUMN),
            'postgres' => $pdo->query("SELECT string_agg(a.attname, ',' ORDER BY k.ordinality)
                FROM pg_index i CROSS JOIN LATERAL unnest(i.indkey) WITH ORDINALITY AS k(attnum, ordinality)
                JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = k.attnum
                WHERE i.indrelid = 'deploy_requests'::regclass GROUP BY i.indexrelid")->fetchAll(PDO::FETCH_COLUMN),
            default => $pdo->query("SELECT group_concat(name) FROM (
                SELECT i.name AS idx, c.name FROM pragma_index_list('deploy_requests') i
                JOIN pragma_index_info(i.name) c ORDER BY i.name, c.seqno
            ) GROUP BY idx")->fetchAll(PDO::FETCH_COLUMN),
        };
        foreach (['target_id,status', 'task_id', 'status,expires_at'] as $index) {
            $this->assertContains($index, $indexes);
        }
    }

    public function testRequestsHaveNoForeignKeyToTargets(): void
    {
        $pdo = $this->container['db']->getConnection();
        $foreignKey = match (DB_DRIVER) {
            'mysql' => $pdo->query("SELECT 1 FROM information_schema.referential_constraints
                WHERE constraint_schema = DATABASE() AND table_name = 'deploy_requests'
                AND referenced_table_name = 'deploy_targets'")->fetchColumn(),
            'postgres' => $pdo->query("SELECT 1 FROM pg_constraint
                WHERE conrelid = 'deploy_requests'::regclass AND confrelid = 'deploy_targets'::regclass")->fetchColumn(),
            default => $pdo->query("SELECT 1 FROM pragma_foreign_key_list('deploy_requests')
                WHERE \"table\" = 'deploy_targets'")->fetchColumn(),
        };
        $this->assertFalse($foreignKey);
    }

    public function testTaskDeletionPreservesRequestsAndEvents(): void
    {
        $db = $this->container['db'];
        [$task, $request] = $this->insertRequestWithEvent();
        $this->assertTrue($this->container['taskModel']->remove($task));
        $this->assertSame(1, $db->table('deploy_requests')->eq('id', $request)->count());
        $this->assertSame(1, $db->table('deploy_events')->eq('request_id', $request)->count());
    }

    public function testProjectDeletionPreservesRequestsAndEventsAfterTaskMoves(): void
    {
        $db = $this->container['db'];
        [$task, $request] = $this->insertRequestWithEvent();
        $this->assertTrue($this->container['taskProjectMoveModel']->moveToProject($task, $this->otherProject));
        $this->assertTrue($db->table('projects')->eq('id', $this->project)->remove());
        $this->assertSame(1, $db->table('tasks')->eq('id', $task)->eq('project_id', $this->otherProject)->count());
        $this->assertSame(0, $db->table('deploy_targets')->eq('id', $this->target)->count());
        $this->assertSame(1, $db->table('deploy_requests')->eq('id', $request)->count());
        $this->assertSame(1, $db->table('deploy_events')->eq('request_id', $request)->count());
    }

    public function testDeletingProjectWithItsOwnRequestAlsoDeletesTheTarget(): void
    {
        $db = $this->container['db'];
        [$task, $request] = $this->insertRequestWithEvent();
        $this->assertTrue($db->table('projects')->eq('id', $this->project)->remove());
        $this->assertSame(0, $db->table('tasks')->eq('id', $task)->count());
        $this->assertSame(0, $db->table('deploy_targets')->eq('id', $this->target)->count());
        $this->assertSame(1, $db->table('deploy_requests')->eq('id', $request)->count());
        $this->assertSame(1, $db->table('deploy_events')->eq('request_id', $request)->count());
    }

    public function testSqliteUpgradePreservesExistingAuditRowsAndEventCascade(): void
    {
        if (DB_DRIVER !== 'sqlite') {
            $this->markTestSkipped('SQLite migration test');
        }

        $pdo = $this->container['db']->getConnection();
        $pdo->exec('DROP TABLE deploy_events');
        $pdo->exec('DROP TABLE deploy_requests');
        \Kanboard\Plugin\Deploy\Schema\version_2($pdo);
        [, $request] = $this->insertRequestWithEvent();
        $pdo->beginTransaction();
        \Kanboard\Plugin\Deploy\Schema\version_3($pdo);
        $pdo->commit();

        $db = $this->container['db'];
        $this->assertSame(1, $db->table('deploy_requests')->eq('id', $request)->count());
        $this->assertSame(1, $db->table('deploy_events')->eq('request_id', $request)->count());
        $this->assertTrue($db->table('deploy_requests')->eq('id', $request)->remove());
        $this->assertSame(0, $db->table('deploy_events')->eq('request_id', $request)->count());
    }

    public function testPostgresUpgradeDropsRenamedTaskAndProjectForeignKeys(): void
    {
        if (DB_DRIVER !== 'postgres') {
            $this->markTestSkipped('Postgres migration test');
        }

        $pdo = $this->container['db']->getConnection();
        $pdo->exec('DROP TABLE deploy_events');
        $pdo->exec('DROP TABLE deploy_requests');
        \Kanboard\Plugin\Deploy\Schema\version_2($pdo);
        $pdo->exec('ALTER TABLE deploy_requests RENAME CONSTRAINT deploy_requests_task_id_fkey TO "custom task key"');
        $pdo->exec('ALTER TABLE deploy_requests RENAME CONSTRAINT deploy_requests_project_id_fkey TO "custom project key"');
        [, $request] = $this->insertRequestWithEvent();
        \Kanboard\Plugin\Deploy\Schema\version_3($pdo);

        $db = $this->container['db'];
        $this->assertTrue($db->table('projects')->eq('id', $this->project)->remove());
        $this->assertSame(1, $db->table('deploy_requests')->eq('id', $request)->count());
        $this->assertSame(1, $db->table('deploy_events')->eq('request_id', $request)->count());
    }

    private function columns(string $table): array
    {
        $pdo = $this->container['db']->getConnection();
        $sql = match (DB_DRIVER) {
            'mysql' => "SELECT column_name, UPPER(data_type) FROM information_schema.columns
                WHERE table_schema = DATABASE() AND table_name = '$table'",
            'postgres' => "SELECT column_name, UPPER(data_type) FROM information_schema.columns
                WHERE table_schema = current_schema() AND table_name = '$table'",
            default => "SELECT name, UPPER(type) FROM pragma_table_info('$table')",
        };

        return $pdo->query($sql)->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    private function insertRequestWithEvent(): array
    {
        $db = $this->container['db'];
        $task = (int) $this->container['taskCreationModel']->create(['title' => 'Deploy', 'project_id' => $this->project]);
        $request = (int) $db->table('deploy_requests')->persist([
            'task_id' => $task,
            'project_id' => $this->project,
            'target_id' => $this->target,
            'action' => 'deploy',
            'requested_by' => $this->users['member'],
            'via' => 'api',
            'status' => 'approved',
            'created_at' => 1764000000,
        ]);
        $this->assertTrue($db->table('deploy_events')->insert([
            'request_id' => $request,
            'at' => 1764000000,
            'actor_id' => null,
            'event' => 'requested',
            'data' => '{}',
        ]));

        return [$task, $request];
    }
}
