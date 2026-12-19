<?php

namespace Kanboard\Plugin\Deploy\Test;

use DomainException;
use InvalidArgumentException;
use Kanboard\Plugin\Deploy\Backend\BackendRegistry;
use KanboardTests\units\Base;

require_once __DIR__.'/DeployHarness.php';
require_once __DIR__.'/FakeTransport.php';

final class TargetModelTest extends Base
{
    use DeployHarness;

    private int $connection;
    private FakeTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDeploy();
        $this->transport = new FakeTransport();
        $this->container['deployBackends'] = new BackendRegistry($this->transport);

        $connections = $this->container['deployConnections'];
        $this->connection = $connections->create([
            'name' => 'Dokploy',
            'base_url' => 'https://deploy.example.test',
            'vault_ref' => 'vault://42/api-key',
        ], $this->users['admin']);
        $connections->share($this->connection, $this->project);
    }

    public function testAddStoresTargetFromTreeAndDefaultsToUnprotected(): void
    {
        $targets = $this->container['deployTargets'];
        $label = str_repeat('é', 100);
        $id = $targets->add(
            $this->project, $this->connection, 'application', 'app-1', 'env-1', '  '.$label.'  ', $this->users['manager'],
        );
        $this->assertGreaterThan(0, $id);
        $this->assertSame([['GET', '/api/project.all', []]], $this->transport->requests);

        [$target] = $targets->forProject($this->project);
        $this->assertSame($id, (int) $target['id']);
        $this->assertSame($this->project, (int) $target['project_id']);
        $this->assertSame($this->connection, (int) $target['connection_id']);
        $this->assertSame('application', $target['service_kind']);
        $this->assertSame('app-1', $target['service_id']);
        $this->assertSame('env-1', $target['environment_id']);
        $this->assertSame('project-1', $target['remote_project_id']);
        $this->assertSame($label, $target['label']);
        $this->assertSame(0, (int) $target['protected']);
        $this->assertSame($this->users['manager'], (int) $target['created_by']);
        $this->assertSame(1764000000, (int) $target['created_at']);
    }

    public function testAddCanCreateAProtectedTarget(): void
    {
        $targets = $this->container['deployTargets'];
        $targets->add($this->project, $this->connection, 'application', 'app-1', 'env-1', 'W', $this->users['manager'], true);

        $this->assertSame(1, (int) $targets->forProject($this->project)[0]['protected']);
    }

    public function testAddUsesTargetJobRefToReadKey(): void
    {
        $source = new class($this->container['deployKeySource']) {
            public array $reads = [];

            public function __construct(private object $source)
            {
            }

            public function key(string $ref, string $jobRef): string
            {
                $this->reads[] = [$ref, $jobRef];
                return $this->source->key($ref, $jobRef);
            }
        };
        $this->container['deployKeySource'] = $source;

        $this->addApplication();

        $this->assertSame([['vault://42/api-key', 'deploy:target']], $source->reads);
    }

    public function testAddRejectsConnectionSharedOnlyWithAnotherProject(): void
    {
        $targets = $this->container['deployTargets'];
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('connection_not_shared');

        try {
            $targets->add($this->otherProject, $this->connection, 'application', 'app-1', 'env-1', 'Web', $this->users['outsider']);
        } finally {
            $this->assertSame([], $this->transport->requests);
            $this->assertSame([], $targets->forProject($this->otherProject));
        }
    }

    /** @dataProvider missingServices */
    public function testAddRejectsSelectionOutsideTree(string $kind, string $service, string $environment): void
    {
        $targets = $this->container['deployTargets'];
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('service_not_found');

        try {
            $targets->add($this->project, $this->connection, $kind, $service, $environment, 'Web', $this->users['manager']);
        } finally {
            $this->assertSame([], $targets->forProject($this->project));
        }
    }

    public static function missingServices(): array
    {
        return [
            'wrong kind' => ['compose', 'app-1', 'env-1'],
            'wrong service' => ['application', 'missing', 'env-1'],
            'wrong environment' => ['application', 'app-1', 'env-other'],
        ];
    }

    /** @dataProvider invalidLabels */
    public function testAddRejectsInvalidLabel(string $label): void
    {
        $targets = $this->container['deployTargets'];
        $this->expectException(InvalidArgumentException::class);

        try {
            $targets->add($this->project, $this->connection, 'application', 'app-1', 'env-1', $label, $this->users['manager']);
        } finally {
            $this->assertSame([], $targets->forProject($this->project));
        }
    }

    public static function invalidLabels(): array
    {
        return [[''], ['  '], [str_repeat('é', 101)]];
    }

    public function testProtectionCanBeSetAndClearedByAppAdmin(): void
    {
        $targets = $this->container['deployTargets'];
        $id = $this->addApplication();

        $targets->setProtected($id, true, $this->users['admin']);
        $this->assertSame(1, (int) $targets->forProject($this->project)[0]['protected']);

        $targets->setProtected($id, false, $this->users['admin']);
        $this->assertSame(0, (int) $targets->forProject($this->project)[0]['protected']);
    }

    /** A copy of the service in another project, or through another connection, would deploy without the approval. */
    public function testProtectingAServiceProtectsEveryTargetThatMapsIt(): void
    {
        $targets = $this->container['deployTargets'];
        $connections = $this->container['deployConnections'];
        $second = $connections->create([
            'name' => 'Same server again',
            'base_url' => 'https://deploy.example.test',
            'vault_ref' => 'vault://42/api-key',
        ], $this->users['admin']);
        $connections->share($second, $this->otherProject);
        $mine = $this->addApplication();
        $copy = $targets->add($this->otherProject, $second, 'application', 'app-1', 'env-1', 'Copy', $this->users['outsider']);
        $unrelated = $targets->add($this->project, $this->connection, 'compose', 'compose-1', 'env-1', 'Workers', $this->users['manager']);
        $protected = fn (): array => array_map('intval', $this->container['db']->table('deploy_targets')->eq('protected', 1)->asc('id')->findAllByColumn('id'));

        $targets->setProtected($mine, true, $this->users['admin']);
        $this->assertSame([$mine, $copy], $protected());

        // Taking protection off is one decision about one target.
        $targets->setProtected($copy, false, $this->users['admin']);
        $this->assertSame([$mine], $protected());
        $this->assertNotContains($unrelated, $protected());
    }

    public function testProjectManagerCannotProtectTarget(): void
    {
        $targets = $this->container['deployTargets'];
        $id = $this->addApplication();
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('admin_only');

        try {
            $targets->setProtected($id, true, $this->users['manager']);
        } finally {
            $this->assertSame(0, (int) $targets->forProject($this->project)[0]['protected']);
        }
    }

    public function testListIsScopedToProjectAndRemoveDeletesOnlyOneTarget(): void
    {
        $targets = $this->container['deployTargets'];
        $id = $this->addApplication();
        $compose = $targets->add($this->project, $this->connection, 'compose', 'compose-1', 'env-1', 'Workers', $this->users['manager']);
        $this->container['deployConnections']->share($this->connection, $this->otherProject);
        $other = $targets->add($this->otherProject, $this->connection, 'application', 'app-1', 'env-1', 'Other', $this->users['outsider']);

        $this->assertEqualsCanonicalizing([$id, $compose], array_column($targets->forProject($this->project), 'id'));
        $this->assertEquals([$other], array_column($targets->forProject($this->otherProject), 'id'));

        $targets->remove($id, $this->users['manager']);

        $this->assertEquals([$compose], array_column($targets->forProject($this->project), 'id'));
        $this->assertEquals([$other], array_column($targets->forProject($this->otherProject), 'id'));
    }

    public function testDuplicateTargetIsRejected(): void
    {
        $targets = $this->container['deployTargets'];
        $id = $this->addApplication();
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('target_exists');

        try {
            $this->addApplication();
        } finally {
            $this->assertEquals([$id], array_column($targets->forProject($this->project), 'id'));
        }
    }

    public function testAddReportsNonUniqueInsertFailure(): void
    {
        $targets = $this->container['deployTargets'];
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('insert_failed');

        try {
            $targets->add($this->project, $this->connection, 'application', 'app-1', 'env-1', 'Web', null);
        } finally {
            $this->assertSame([], $targets->forProject($this->project));
        }
    }

    private function addApplication(): int
    {
        return $this->container['deployTargets']->add($this->project, $this->connection, 'application', 'app-1', 'env-1', 'W', $this->users['manager']);
    }
}
