<?php

require_once 'tests/units/Base.php';

use KanboardTests\units\Base;
use const Kanboard\Plugin\Deploy\Schema\VERSION;

final class SchemaReplayTest extends Base
{
    public function testRerunningEveryVersionOnAMigratedSchemaIsANoOp(): void
    {
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        $db = $this->container['db'];
        $pdo = $db->getConnection();
        $migrate = static function () use ($pdo): void {
            for ($version = 1; $version <= VERSION; $version++) {
                ('Kanboard\Plugin\Deploy\Schema\version_'.$version)($pdo);
            }
        };
        $migrate();
        $pdo->exec("INSERT INTO deploy_requests (task_id, project_id, target_id, action, requested_by, via, status, created_at)
            VALUES (10, 20, 1, 'deploy', 1, 'web', 'done', 123)");

        // A second first request can start at version zero before the first one commits.
        $migrate();

        $this->assertSame(123, (int) $pdo->query('SELECT created_at FROM deploy_requests')->fetchColumn());
    }
}
