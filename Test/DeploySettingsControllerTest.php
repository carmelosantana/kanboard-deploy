<?php

namespace Kanboard\Plugin\Deploy\Test;

use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Deploy\Backend\BackendException;
use Kanboard\Plugin\Deploy\Backend\BackendRegistry;
use Kanboard\Plugin\Deploy\Backend\CheckResult;
use Kanboard\Plugin\Deploy\Backend\Http\Transport;

require_once __DIR__.'/DeployHarness.php';
require_once __DIR__.'/DeployPageTestCase.php';
require_once __DIR__.'/FakeTransport.php';

final class DeploySettingsControllerTest extends DeployPageTestCase
{
    private const PATH = '/deploy/settings';
    private const KEY = 'test-key-0123456789abcdef';
    private const VAULT_SECRET = 'literal-vault-secret-fixture';
    private const INPUT = [
        'name' => 'Local <Dokploy>',
        'base_url' => 'http://127.0.0.1:3300',
        'vault_ref' => 'vault://42/password',
        'allow_private' => '1',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPage(self::PATH);
        $this->container['vaultSecrets'] = new class (self::VAULT_SECRET) {
            public function __construct(private readonly string $secret)
            {
            }

            public function read(string $consumer, string $ref, string $jobRef): string
            {
                return $this->secret;
            }
        };
    }

    public function testIndexListsConnectionSharesAndSetup(): void
    {
        $id = $this->connection();
        $this->container['projectModel']->update(['id' => $this->projectId(), 'name' => 'Web <team>']);
        $this->container['deployConnections']->share($id, $this->projectId());
        $this->container['deployConnections']->recordCheck($id, 'ok', new CheckResult('0.31.4', 'member', 1));

        [$status, $body] = $this->page(self::PATH);
        $this->assertSame(200, $status);
        foreach ([
            'Local &lt;Dokploy&gt;', self::INPUT['base_url'], '0.31.4',
            'Web &lt;team&gt;', 'Allow private addresses</dt>', '<dd>Yes</dd>',
            'Setup guide', 'member user', 'grant it access', '10 requests a day', 'VAULT_SERVER_KEY_FILE',
            'Server', 'consumer', 'password', 'protected', 'Rotate',
            self::PATH.'/connections/'.$id.'/unshare',
        ] as $literal) {
            $this->assertStringContainsString($literal, $body);
        }
        foreach (['Vault with Server sharing', 'Foreman', 'DEPLOY_SEAL_KEY_FILE', 'Sodium', 'Connections'] as $check) {
            $this->assertMatchesRegularExpression('~<li data-state="(?:ok|warn|fail)">\s*<span>'.$check.'</span>\s*<span>(?:OK|Warning|Failed)</span>\s*</li>~', $body);
        }
        $this->assertStringNotContainsString('Local <Dokploy>', $body);
        $this->assertStringNotContainsString('Web <team>', $body);
    }

    public function testConnectionWarningUsesFrozenLabel(): void
    {
        $id = $this->connection();
        $this->container['deployConnections']->recordCheck($id, 'warn_owner_key', null);

        [, $body] = $this->page(self::PATH);
        $this->assertStringContainsString(
            'The key belongs to a Dokploy owner or admin. Use a member key.',
            $body,
        );
        $this->assertStringNotContainsString('>warn_owner_key<', $body);
    }

    public function testSaveCreatesConnectionThroughTheModel(): void
    {
        $this->assertRedirect($this->page(self::PATH.'/connections/save', self::INPUT));
        $row = $this->container['db']->table('deploy_connections')->findOne();
        foreach (self::INPUT as $field => $value) {
            $this->assertSame($value, (string) $row[$field]);
        }
        $this->assertSame($this->adminId(), (int) $row['created_by']);
        $this->assertSame(1764000000, (int) $row['created_at']);
    }

    public function testInvalidSaveRendersFormWithoutEchoingInputThatCouldContainCredentials(): void
    {
        [$status, $body] = $this->page(self::PATH.'/connections/save', [
            'vault_ref' => self::VAULT_SECRET,
            'base_url' => 'https://user:'.self::KEY.'@deploy.example.test',
        ] + self::INPUT);

        $this->assertSame(200, $status);
        $this->assertStringContainsString('Check the form and try again.', $body);
        $this->assertStringContainsString('name="vault_ref"', $body);
        $this->assertSame(0, $this->container['db']->table('deploy_connections')->count());
    }

    /** @dataProvider checkOutcomes */
    public function testCheckStoresStatusAndFlashesOutcome(string $outcome, string $message): void
    {
        $id = $this->connection();
        if ($outcome === 'rate_limited') {
            $transport = $this->createMock(Transport::class);
            $transport->method('get')->willThrowException(new BackendException('rate_limited', 429, self::KEY));
        } else {
            $transport = new FakeTransport();
            $transport->replies['/api/user.get'] = [
                'role' => $outcome === 'warn_owner_key' ? 'owner' : 'member',
                'apiKeys' => [['key' => self::KEY]],
            ];
        }
        $this->container['deployBackends'] = new BackendRegistry($transport);

        $this->assertRedirect($this->page($this->action($id, 'check'), []));
        [, $body] = $this->page(self::PATH);
        $this->assertStringContainsString($message, $body);

        [$status, $json, $redirect] = $this->page($this->action($id, 'check').'?format=json', []);
        $this->assertSame(200, $status);
        $this->assertNull($redirect);
        $result = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['ok', 'message'], array_keys($result));
        $this->assertSame($outcome === 'ok', $result['ok']);
        $this->assertStringContainsString($message, $result['message']);

        $row = $this->container['deployConnections']->getById($id);
        $this->assertSame($outcome, $row['last_check_status']);
        $this->assertSame(1764000000, (int) $row['last_check_at']);
    }

    public static function checkOutcomes(): iterable
    {
        yield 'success' => ['ok', 'Connection check passed.'];
        yield 'owner' => ['warn_owner_key', 'Use a Dokploy member key with access only to the services you deploy.'];
        yield 'rate limit' => ['rate_limited', 'Dokploy rate-limited the connection check (HTTP 429).'];
    }

    public function testShareAndUnshareChangeOnlyTheNamedProject(): void
    {
        $id = $this->connection();
        $other = (int) $this->container['projectModel']->create(['name' => 'Second project']);
        $model = $this->container['deployConnections'];
        $model->share($id, $other);

        $this->assertRedirect($this->page($this->action($id, 'share'), ['project_id' => (string) $this->projectId()]));
        $this->assertEquals([$id], array_column($model->forProject($this->projectId()), 'id'));
        $this->assertEquals([$id], array_column($model->forProject($other), 'id'));

        $this->assertRedirect($this->page($this->action($id, 'unshare'), ['project_id' => (string) $this->projectId()]));
        $this->assertSame([], $model->forProject($this->projectId()));
        $this->assertEquals([$id], array_column($model->forProject($other), 'id'));
    }

    public function testRemoveRequiresExplicitConfirmationInPost(): void
    {
        $id = $this->connection();
        foreach ([
            [$this->action($id, 'remove'), []],
            [$this->action($id, 'remove').'?confirmed=1', []],
            [$this->action($id, 'remove'), ['confirmed' => 'yes']],
        ] as [$uri, $post]) {
            [$status] = $this->page($uri, $post);
            $this->assertSame(403, $status);
            $this->assertNotNull($this->container['deployConnections']->getById($id));
        }
    }

    public function testConfirmRemoveRendersCoreModalWithConsequences(): void
    {
        $id = $this->connection();

        [$status, $body] = $this->page($this->action($id, 'confirmRemove'));

        $this->assertSame(200, $status);
        $this->assertStringContainsString('class="page-header"', $body);
        $this->assertStringContainsString('Local &lt;Dokploy&gt;', $body);
        $this->assertStringContainsString('Projects can no longer add targets with it.', $body);
        $this->assertStringContainsString('name="confirmed" value="1"', $body);
        $this->assertStringContainsString($this->action($id, 'remove'), $body);
        $this->assertNotNull($this->container['deployConnections']->getById($id));
    }

    public function testRemoveOnlyDeletesConnectionsWithoutTargets(): void
    {
        $busy = $this->connection();
        $free = $this->connection();
        $model = $this->container['deployConnections'];
        $model->share($busy, $this->projectId());
        $model->share($free, $this->projectId());
        $first = (int) $this->container['projectModel']->create(['name' => 'Production <web>']);
        $second = (int) $this->container['projectModel']->create(['name' => 'Production <api>']);
        foreach ([$first, $second, $first] as $index => $projectId) {
            $this->assertTrue($this->container['db']->table('deploy_targets')->insert([
                'project_id' => $projectId,
                'connection_id' => $busy,
                'service_kind' => 'application',
                'service_id' => 'app-'.$index,
                'environment_id' => 'env',
                'remote_project_id' => 'remote',
                'label' => 'Production app',
                'created_by' => $this->adminId(),
                'created_at' => 1764000000,
            ]));
        }

        $this->assertRedirect($this->page($this->action($busy, 'remove'), ['confirmed' => '1']));
        [, $body] = $this->page(self::PATH);
        $this->assertStringContainsString(
            'Remove the targets in these projects first: Production &lt;api&gt;, Production &lt;web&gt;.',
            $body,
        );
        $this->assertNotNull($model->getById($busy));
        $this->assertSame(3, $this->container['db']->table('deploy_targets')->eq('connection_id', $busy)->count());

        $this->assertRedirect($this->page($this->action($free, 'remove'), ['confirmed' => '1']));
        $this->assertNull($model->getById($free));
        $this->assertEquals([$busy], array_column($model->forProject($this->projectId()), 'id'));
    }

    public function testRemovingMissingConnectionFlashesInvalidParams(): void
    {
        $this->assertRedirect($this->page($this->action(999999, 'remove'), ['confirmed' => '1']));
        [, $body] = $this->page(self::PATH);

        $this->assertStringContainsString('Check the form and try again.', $body);
        $this->assertStringNotContainsString('Connection removed.', $body);
    }

    /** @dataProvider actions */
    public function testProjectManagerCannotUseSettingsActions(string $action): void
    {
        $id = $this->connection();
        $post = in_array($action, ['index', 'confirmRemove'], true) ? null : self::INPUT + ['project_id' => (string) $this->projectId()];
        [$status] = $this->page($this->action($id, $action), $post, 'manager');
        $this->assertSame(403, $status);
    }

    /** @dataProvider actions */
    public function testSettingsActionsRecheckAdminAccess(string $action): void
    {
        $this->container['applicationAccessMap']->add('DeploySettingsController', $action, Role::APP_USER);
        $id = $this->connection();
        if ($action === 'unshare') {
            $this->container['deployConnections']->share($id, $this->projectId());
        }
        $tables = ['deploy_connections', 'deploy_connection_projects'];
        $before = $this->snapshot($tables);
        $transport = new FakeTransport();
        $this->container['deployBackends'] = new BackendRegistry($transport);
        $post = in_array($action, ['index', 'confirmRemove'], true) ? null : self::INPUT + ['project_id' => (string) $this->projectId()];

        [$status] = $this->page($this->action($id, $action), $post, 'manager');

        $this->assertSame($before, $this->snapshot($tables));
        $this->assertSame([], $transport->requests);
        $this->assertSame(403, $status);
    }

    public static function actions(): iterable
    {
        foreach (['index', 'save', 'check', 'share', 'unshare', 'confirmRemove', 'remove'] as $action) {
            yield $action => [$action];
        }
    }

    /** @dataProvider invalidWrites */
    public function testWritesRequirePostAndCsrf(string $action, string $method): void
    {
        $id = $this->connection();
        if ($action === 'unshare') {
            $this->container['deployConnections']->share($id, $this->projectId());
        }
        $tables = ['deploy_connections', 'deploy_connection_projects'];
        $before = $this->snapshot($tables);
        $transport = new FakeTransport();
        $this->container['deployBackends'] = new BackendRegistry($transport);
        $post = $method === 'GET' ? null : self::INPUT + [
            'project_id' => (string) $this->projectId(),
            'csrf_token' => $method === 'missing token' ? null : 'invalid-token',
        ];

        [$status] = $this->page($this->action($id, $action), $post);

        $this->assertSame(403, $status);
        $this->assertSame($before, $this->snapshot($tables));
        $this->assertSame([], $transport->requests);
    }

    public static function invalidWrites(): iterable
    {
        foreach (['save', 'check', 'share', 'unshare', 'remove'] as $action) {
            foreach (['GET', 'missing token', 'wrong token'] as $method) {
                yield $action.' '.$method => [$action, $method];
            }
        }
    }

    private function adminId(): int
    {
        return (int) $this->container['userModel']->getByUsername('admin')['id'];
    }

    private function connection(): int
    {
        return $this->container['deployConnections']->create(self::INPUT, $this->adminId());
    }

    private function action(int $id, string $action): string
    {
        return match ($action) {
            'index' => self::PATH,
            'save' => self::PATH.'/connections/save',
            'confirmRemove' => self::PATH.'/connections/'.$id.'/confirm-remove',
            default => self::PATH.'/connections/'.$id.'/'.$action,
        };
    }

    private function page(string $uri, ?array $post = null, string $user = 'admin'): array
    {
        $response = $this->dispatch($uri, $user, $post);
        $this->assertStringNotContainsString(self::KEY, $response[1]);
        $this->assertStringNotContainsString(self::VAULT_SECRET, $response[1]);
        return $response;
    }

    private function assertRedirect(array $response): void
    {
        $this->assertSame(302, $response[0]);
        $this->assertSame(self::PATH, parse_url($response[2], PHP_URL_PATH));
    }

    private function snapshot(array $tables): array
    {
        return array_map(fn (string $table): array => $this->container['db']->table($table)->findAll(), $tables);
    }
}
