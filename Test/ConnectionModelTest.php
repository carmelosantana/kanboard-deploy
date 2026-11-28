<?php

namespace Kanboard\Plugin\Deploy\Test;

use DomainException;
use InvalidArgumentException;
use KanboardTests\units\Base;

require_once __DIR__.'/DeployHarness.php';

final class ConnectionModelTest extends Base
{
    use DeployHarness;

    private const INPUT = [
        'name' => 'Local Dokploy',
        'base_url' => 'https://deploy.example.test/dokploy///',
        'vault_ref' => 'vault://42/api-key',
        'allow_private' => false,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDeploy();
    }

    public function testCreateStoresNormalizedConnectionAndAuditFields(): void
    {
        $model = $this->container['deployConnections'];
        $id = $model->create(['name' => '  Local Dokploy  '] + self::INPUT, $this->users['admin']);
        $this->assertGreaterThan(0, $id);
        $row = $model->getById($id);

        $this->assertSame('Local Dokploy', $row['name']);
        $this->assertSame('dokploy', $row['backend']);
        $this->assertSame('https://deploy.example.test/dokploy', $row['base_url']);
        $this->assertSame('vault://42/api-key', $row['vault_ref']);
        $this->assertSame(0, (int) $row['allow_private']);
        $this->assertSame($this->users['admin'], (int) $row['created_by']);
        $this->assertSame(1764000000, (int) $row['created_at']);
    }

    public function testCreateAcceptsOneToOneHundredCharactersAndOptedInHttp(): void
    {
        $model = $this->container['deployConnections'];

        foreach (['A', str_repeat('é', 100)] as $name) {
            $id = $model->create([
                'name' => $name,
                'base_url' => 'http://127.0.0.1:3300/',
                'allow_private' => true,
            ] + self::INPUT, $this->users['admin']);
            $row = $model->getById($id);
            $this->assertSame($name, $row['name']);
            $this->assertSame('http://127.0.0.1:3300', $row['base_url']);
            $this->assertSame(1, (int) $row['allow_private']);
        }
    }

    /** @dataProvider invalidConnections */
    public function testCreateRejectsInvalidInputs(array $overrides): void
    {
        $model = $this->container['deployConnections'];
        $this->expectException(InvalidArgumentException::class);

        try {
            $model->create($overrides + self::INPUT, $this->users['admin']);
        } finally {
            $this->assertSame(0, $this->container['db']->table('deploy_connections')->count());
        }
    }

    public static function invalidConnections(): array
    {
        return [
            'empty name' => [['name' => '']],
            'blank name' => [['name' => '  ']],
            'long name' => [['name' => str_repeat('é', 101)]],
            'invalid URL' => [['base_url' => 'https://deploy.example.test:99999']],
            'missing host' => [['base_url' => 'https:deploy.example.test']],
            'credentials in URL' => [['base_url' => 'https://user:password@deploy.example.test']],
            'query in URL' => [['base_url' => 'https://deploy.example.test?query=1']],
            'fragment in URL' => [['base_url' => 'https://deploy.example.test#fragment']],
            'overlong URL' => [['base_url' => 'https://deploy.example.test/'.str_repeat('x', 255)]],
            'HTTP without opt-in' => [['base_url' => 'http://127.0.0.1:3300']],
            'other scheme' => [['base_url' => 'ftp://deploy.example.test', 'allow_private' => true]],
            'zero entry' => [['vault_ref' => 'vault://0/x']],
            'empty field' => [['vault_ref' => 'vault://42/']],
            'trailing newline' => [['vault_ref' => "vault://42/key\n"]],
        ];
    }

    public function testCreateRejectsHttpForPublicLiteralDespiteOptIn(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('insecure_url');

        $this->container['deployConnections']->create([
            'base_url' => 'http://8.8.8.8',
            'allow_private' => true,
        ] + self::INPUT, $this->users['admin']);
    }

    /** @dataProvider missingShareRecords */
    public function testShareRejectsMissingConnectionOrProject(bool $missingConnection): void
    {
        $model = $this->container['deployConnections'];
        $id = $model->create(self::INPUT, $this->users['admin']);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('not_found');

        $model->share($missingConnection ? 0 : $id, $missingConnection ? $this->project : 0);
    }

    public static function missingShareRecords(): array
    {
        return ['connection' => [true], 'project' => [false]];
    }

    public function testShareAndUnshareAreIdempotentAndScopedToTheProject(): void
    {
        $model = $this->container['deployConnections'];
        $id = $model->create(self::INPUT, $this->users['admin']);
        $otherId = $model->create(['name' => 'Other Dokploy'] + self::INPUT, $this->users['admin']);
        $this->assertSame([], $model->forProject($this->project));

        $model->share($id, $this->project);
        $model->share($id, $this->project);
        $model->share($id, $this->otherProject);
        $model->share($otherId, $this->otherProject);

        $this->assertEquals([$id], array_column($model->forProject($this->project), 'id'));
        $this->assertEqualsCanonicalizing([$id, $otherId], array_column($model->forProject($this->otherProject), 'id'));

        $model->unshare($id, $this->project);
        $model->unshare($id, $this->project);

        $this->assertSame([], $model->forProject($this->project));
        $this->assertEqualsCanonicalizing([$id, $otherId], array_column($model->forProject($this->otherProject), 'id'));
    }

    public function testRemoveCascadesToSharesAndTargets(): void
    {
        $model = $this->container['deployConnections'];
        $id = $model->create(self::INPUT, $this->users['admin']);
        $model->share($id, $this->project);
        $db = $this->container['db'];
        $this->assertTrue($db->table('deploy_targets')->insert([
            'project_id' => $this->project,
            'connection_id' => $id,
            'service_kind' => 'application',
            'service_id' => 'app-1',
            'environment_id' => 'env-1',
            'remote_project_id' => 'project-1',
            'label' => 'Web app',
            'created_by' => $this->users['manager'],
            'created_at' => 1764000000,
        ]));

        $model->remove($id);

        $this->assertNull($model->getById($id));
        $this->assertSame([], $model->forProject($this->project));
        $this->assertSame(0, $db->table('deploy_targets')->eq('connection_id', $id)->count());
    }
}
