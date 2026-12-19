<?php

namespace Kanboard\Plugin\Deploy\Test;

use DomainException;
use JsonException;
use KanboardTests\units\Base;
use LogicException;
use ReflectionClass;
use ReflectionMethod;

final class RequestModelTest extends Base
{
    use DeployHarness;

    private array $fields;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDeploy();

        $db = $this->container['db'];
        $connection = $db->table('deploy_connections')->persist([
            'name' => 'Dokploy',
            'backend' => 'dokploy',
            'base_url' => 'https://deploy.example.test',
            'vault_ref' => 'vault://1/key',
            'created_by' => $this->users['admin'],
            'created_at' => 1764000000,
        ]);
        $target = $db->table('deploy_targets')->persist([
            'project_id' => $this->project,
            'connection_id' => $connection,
            'service_kind' => 'application',
            'service_id' => 'service-1',
            'environment_id' => 'environment-1',
            'remote_project_id' => 'project-1',
            'label' => 'Web',
            'created_by' => $this->users['admin'],
            'created_at' => 1764000000,
        ]);
        $task = $this->container['taskCreationModel']->create(['title' => 'Deploy', 'project_id' => $this->project]);
        $this->fields = [
            'task_id' => $task,
            'project_id' => $this->project,
            'target_id' => $target,
            'action' => 'deploy',
            'requested_by' => $this->users['member'],
            'via' => 'api',
        ];
    }

    public function testCreateRecordsBothAllowedInitialStates(): void
    {
        foreach (['approved', 'pending_approval'] as $status) {
            $fields = $this->fields + ['status' => $status];
            $id = $this->container['deployRequests']->create($fields);
            $this->assertGreaterThan(0, $id);
            $row = $this->request($id);
            $this->assertEquals($fields, array_intersect_key($row, $fields));
            $this->assertEquals(1764000000, $row['created_at']);

            $events = $this->container['deployEvents']->forRequest($id);
            $this->assertCount(1, $events);
            $this->assertSame('requested', $events[0]['event']);
            $this->assertEquals($this->users['member'], $events[0]['actor_id']);
            $this->assertEquals(1764000000, $events[0]['at']);
        }
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('bad_transition');
        $this->container['deployRequests']->create($this->fields + ['status' => 'running']);
    }

    public function testTransitionTable(): void
    {
        $transitions = [
            'pending_approval' => ['approved' => 'approved', 'expired' => 'expired', 'withdrawn' => 'withdrawn', 'refused' => 'refused'],
            'approved' => ['queued' => 'submitted', 'done' => 'finished', 'error' => 'finished', 'refused' => 'refused'],
            'queued' => ['running' => 'matched', 'done' => 'finished', 'error' => 'finished', 'cancelled' => 'finished'],
            'running' => ['done' => 'finished', 'error' => 'finished', 'cancelled' => 'finished'],
            'done' => [],
            'error' => [],
            'cancelled' => [],
            'withdrawn' => [],
            'expired' => [],
            'refused' => [],
        ];
        $model = $this->container['deployRequests'];
        foreach ($transitions as $from => $allowed) {
            foreach (array_keys($transitions) as $to) {
                $id = $model->create($this->fields + ['status' => 'approved']);
                $this->container['db']->table('deploy_requests')->eq('id', $id)->update(['status' => $from]);
                $event = $allowed[$to] ?? null;
                try {
                    $model->transition($id, $to, null);
                    $this->assertNotNull($event, "$from -> $to must be rejected");
                } catch (LogicException $e) {
                    $this->assertNull($event, "$from -> $to must be accepted");
                    $this->assertSame('bad_transition', $e->getMessage());
                }
                $this->assertSame($event === null ? $from : $to, $this->request($id)['status']);
                $this->assertSame(
                    $event === null ? ['requested'] : ['requested', $event],
                    array_column($this->container['deployEvents']->forRequest($id), 'event'),
                );
            }
        }
    }

    public function testTransitionRejectsAllFieldsOutsideTheMutableList(): void
    {
        $model = $this->container['deployRequests'];
        $id = $model->create($this->fields + ['status' => 'pending_approval']);
        foreach ([
            'task_id', 'target_id', 'action', 'requested_by', 'env_keys', 'env_base_hash',
            'title_token', 'created_at', 'project_id', 'via', 'expires_at', 'id', 'status', 'unknown',
        ] as $field) {
            try {
                $model->transition($id, 'approved', $this->users['manager'], [$field => 'ignored']);
                $this->fail("Transition accepted field $field");
            } catch (LogicException $e) {
                $this->assertSame('fixed_field', $e->getMessage());
            }
        }
        $this->assertSame('pending_approval', $this->request($id)['status']);
        $this->assertCount(1, $this->container['deployEvents']->forRequest($id));
    }

    public function testTransitionPersistsMutableFieldsAndEventData(): void
    {
        $model = $this->container['deployRequests'];
        $id = $model->create($this->fields + ['status' => 'pending_approval']);
        $set = [
            'approved_by' => $this->users['manager'],
            'approved_at' => 1764000000,
            'remote_deployment_id' => 'run-1',
            'started_at' => 1764000000,
            'finished_at' => 1764000000,
            'error_code' => null,
            'log_tail' => 'Build started',
            'refreshed_at' => 1764000000,
        ];
        $binary = random_bytes(8)."\x00\xff";
        $model->transition($id, 'approved', $this->users['manager'], $set + ['sealed_values' => $binary], ['step' => 'verified']);
        $row = $this->request($id);
        $this->assertEquals($set, array_intersect_key($row, $set));
        $blob = $row['sealed_values'];
        $this->assertTrue($binary === (is_resource($blob) ? stream_get_contents($blob) : $blob));

        $event = $this->container['deployEvents']->forRequest($id)[1];
        $this->assertEquals($this->users['manager'], $event['actor_id']);
        $this->assertEquals(1764000000, $event['at']);
        $this->assertSame(['step' => 'verified'], json_decode($event['data'], true, flags: JSON_THROW_ON_ERROR));

        $model->transition($id, 'done', null, ['sealed_values' => null]);
        $this->assertNull($this->request($id)['sealed_values']);
    }

    public function testEventFailureRollsBackTransition(): void
    {
        $model = $this->container['deployRequests'];
        $id = $model->create($this->fields + ['status' => 'pending_approval']);
        try {
            $model->transition($id, 'approved', null, ['approved_at' => 1764000000], ['invalid' => INF]);
            $this->fail('Transition accepted data that cannot be encoded as JSON');
        } catch (JsonException) {
            $this->assertFalse($this->container['db']->getConnection()->inTransaction());
            $this->assertSame('pending_approval', $this->request($id)['status']);
            $this->assertNull($this->request($id)['approved_at']);
            $this->assertCount(1, $this->container['deployEvents']->forRequest($id));
        }
    }

    public function testCancellationAppendsOneCancelSentEventByTheCancellingUser(): void
    {
        $model = $this->container['deployRequests'];
        $id = $model->create($this->fields + ['status' => 'approved']);
        $model->transition($id, 'queued', null);
        $actor = $this->users['manager'];
        $model->transition($id, 'cancelled', $actor, ['finished_at' => 1764000000], [], 'cancel_sent');

        $events = $this->container['deployEvents']->forRequest($id);
        $this->assertSame(['requested', 'submitted', 'cancel_sent'], array_column($events, 'event'));
        $this->assertEquals($actor, $events[2]['actor_id']);
        $this->assertSame('cancelled', $this->request($id)['status']);
    }

    public function testTransitionRejectsUnknownEventWithoutChangingTheRequest(): void
    {
        $model = $this->container['deployRequests'];
        $id = $model->create($this->fields + ['status' => 'approved']);
        try {
            $model->transition($id, 'queued', null, [], [], 'unknown');
            $this->fail('Transition accepted an unknown event');
        } catch (LogicException $e) {
            $this->assertSame('bad_event', $e->getMessage());
        }
        $this->assertSame('approved', $this->request($id)['status']);
        $this->assertCount(1, $this->container['deployEvents']->forRequest($id));
    }

    public function testCreateAndTransitionJoinAnOuterTransaction(): void
    {
        $db = $this->container['db'];
        $pdo = $db->getConnection();
        $model = $this->container['deployRequests'];
        $pdo->beginTransaction();
        try {
            $id = $model->create($this->fields + ['status' => 'pending_approval']);
            $model->transition($id, 'approved', $this->users['manager']);
            $this->assertTrue($pdo->inTransaction());
            $this->assertSame('approved', $this->request($id)['status']);
            $this->assertCount(2, $this->container['deployEvents']->forRequest($id));
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
        $this->assertSame(0, $db->table('deploy_requests')->count());
        $this->assertSame(0, $db->table('deploy_events')->count());
    }

    /** @dataProvider targetRemovalStates */
    public function testTargetRemovalDependsOnRequestState(array $path, bool $busy): void
    {
        $model = $this->container['deployRequests'];
        $id = $model->create($this->fields + ['status' => array_shift($path)]);
        foreach ($path as $status) {
            $model->transition($id, $status, null);
        }
        $target = $this->fields['target_id'];
        if ($busy) {
            $this->assertTargetBusy($target);
            return;
        }

        $events = $this->container['deployEvents']->forRequest($id);
        $this->container['deployTargets']->remove($target, $this->users['manager']);

        $this->assertSame(0, $this->container['db']->table('deploy_targets')->eq('id', $target)->count());
        $this->assertEquals($target, $this->request($id)['target_id']);
        $this->assertSame($events, $this->container['deployEvents']->forRequest($id));
    }

    public static function targetRemovalStates(): array
    {
        return [
            'pending_approval' => [['pending_approval'], true],
            'approved' => [['approved'], true],
            'queued' => [['approved', 'queued'], true],
            'running' => [['approved', 'queued', 'running'], true],
            'done' => [['approved', 'queued', 'done'], false],
            'error' => [['approved', 'error'], false],
            'cancelled' => [['approved', 'queued', 'cancelled'], false],
            'refused' => [['pending_approval', 'refused'], false],
            'expired' => [['pending_approval', 'expired'], false],
            'withdrawn' => [['pending_approval', 'withdrawn'], false],
        ];
    }

    public function testTargetDeleteRunsInsideATransaction(): void
    {
        if (DB_DRIVER !== 'sqlite') {
            $this->markTestSkipped('Uses an SQLite trigger to observe the delete transaction');
        }
        $pdo = $this->container['db']->getConnection();
        $inTransaction = false;
        $pdoRef = \WeakReference::create($pdo);
        $pdo->sqliteCreateFunction('observe_delete_transaction', static function () use ($pdoRef, &$inTransaction): void {
            $inTransaction = $pdoRef->get()?->inTransaction();
        }, 0);
        $pdo->exec('CREATE TEMP TRIGGER observe_target_delete BEFORE DELETE ON deploy_targets
            BEGIN SELECT observe_delete_transaction(); END');
        try {
            $this->container['deployTargets']->remove($this->fields['target_id'], $this->users['manager']);
            $this->assertTrue($inTransaction);
            $this->assertFalse($pdo->inTransaction());
        } finally {
            $pdo->exec('DROP TRIGGER observe_target_delete');
        }
    }

    public function testCreateCarriesEventDataIntoTheRequestedEvent(): void
    {
        $data = ['target' => ['label' => 'Web']];
        $id = $this->container['deployRequests']->create($this->fields + ['status' => 'approved'], $data);
        $event = $this->container['deployEvents']->forRequest($id)[0];
        $this->assertSame($data, json_decode($event['data'], true));
    }

    public function testZeroAffectedRowsRaiseStaleStatusWithoutAnEvent(): void
    {
        if (DB_DRIVER !== 'sqlite') {
            $this->markTestSkipped('Uses an SQLite trigger to simulate zero affected rows');
        }
        $model = $this->container['deployRequests'];
        $id = $model->create($this->fields + ['status' => 'pending_approval']);
        $pdo = $this->container['db']->getConnection();
        $pdo->exec('CREATE TEMP TRIGGER ignore_update BEFORE UPDATE ON deploy_requests
            BEGIN SELECT RAISE(IGNORE); END');
        try {
            $model->transition($id, 'approved', null);
            $this->fail('Transition succeeded without updating the row');
        } catch (LogicException $e) {
            $this->assertSame('stale_status', $e->getMessage());
            $this->assertFalse($pdo->inTransaction());
            $this->assertSame('pending_approval', $this->request($id)['status']);
            $this->assertCount(1, $this->container['deployEvents']->forRequest($id));
        }
    }

    public function testEventLogOnlyAppendsAndReadsByRequest(): void
    {
        $model = $this->container['deployRequests'];
        $log = $this->container['deployEvents'];
        $methods = (new ReflectionClass($log))->getMethods(ReflectionMethod::IS_PUBLIC);
        $this->assertEqualsCanonicalizing(['__construct', 'append', 'forRequest'], array_column($methods, 'name'));

        $id = $model->create($this->fields + ['status' => 'pending_approval']);
        $other = $model->create($this->fields + ['status' => 'approved']);
        $log->append($id, null, 'gated', ['expires_at' => 1764086400]);
        $rows = $log->forRequest($id);
        $this->assertSame(['requested', 'gated'], array_column($rows, 'event'));
        $this->assertSame(['requested'], array_column($log->forRequest($other), 'event'));
        $this->assertNull($rows[1]['actor_id']);

        $raw = $this->container['db']->table('deploy_events')->eq('id', $rows[1]['id'])->findOne();
        $this->assertSame(['expires_at' => 1764086400], json_decode($raw['data'], true, flags: JSON_THROW_ON_ERROR));
    }

    private function assertTargetBusy(int $target): void
    {
        try {
            $this->container['deployTargets']->remove($target, $this->users['manager']);
            $this->fail('Target removal accepted a request in flight');
        } catch (DomainException $e) {
            $this->assertSame('target_busy', $e->getMessage());
        }
        $this->assertSame(1, $this->container['db']->table('deploy_targets')->eq('id', $target)->count());
    }

    private function request(int $id): array
    {
        return $this->container['db']->table('deploy_requests')->eq('id', $id)->findOne();
    }
}
