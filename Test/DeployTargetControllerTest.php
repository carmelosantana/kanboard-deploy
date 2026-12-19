<?php

namespace Kanboard\Plugin\Deploy\Test;

use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Deploy\Backend\BackendRegistry;
use Kanboard\Plugin\Deploy\Model\Access;

require_once __DIR__.'/DeployHarness.php';
require_once __DIR__.'/DeployPageTestCase.php';
require_once __DIR__.'/FakeTransport.php';

final class DeployTargetControllerTest extends DeployPageTestCase
{
    protected FakeTransport $transport;
    protected int $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPage();
        $this->transport = new FakeTransport();
        $this->container['deployBackends'] = new BackendRegistry($this->transport);
        $this->connection = $this->connection('Shared <Dokploy>', $this->projectId());
    }

    public function testIndexUsesOnlyStoredTargetsAndConnectionStatuses(): void
    {
        $id = $this->target();
        $this->container['deployTargets']->setProtected($id, true, $this->adminId());
        $old = $this->connection('Old server', $this->projectId(), '/old');
        $owner = $this->connection('Owner key', $this->projectId(), '/owner');
        $this->connection('Unshared connection', $this->otherProjectId(), '/private');
        $this->saveCheckStatus($this->connection, 'ok');
        $this->saveCheckStatus($old, 'version_too_old');
        $this->saveCheckStatus($owner, 'warn_owner_key');
        $before = $this->container['deployConnections']->forProject($this->projectId());
        $this->transport->requests = [];

        [$status, $body] = $this->page();
        $this->assertSame(200, $status);
        $this->assertSame([], $this->transport->requests);
        $this->assertSame($before, $this->container['deployConnections']->forProject($this->projectId()));
        $document = new \DOMDocument();
        $document->loadHTML($body, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $row = $xpath->query('//tr[td[contains(., "Site <primary>")]]')->item(0);
        $this->assertNotNull($row);
        foreach (['Site <primary>', 'application', 'Protected'] as $text) {
            $this->assertStringContainsString($text, $row->textContent);
        }
        $this->assertStringContainsString('Shared &lt;Dokploy&gt;', $body);
        $this->assertStringContainsString('Dokploy is older than 0.30.0.', $body);
        $this->assertStringContainsString('The key belongs to a Dokploy owner or admin. Use a member key.', $body);
        $this->assertStringNotContainsString('version_too_old', $body);
        $this->assertStringNotContainsString('Unshared connection', $body);
        $this->assertStringNotContainsString($this->path($id.'/protect'), $body);
        $this->assertStringNotContainsString($this->path('add'), $body);
        $load = $xpath->query('//form[@method="post" and @action="'.$this->path('services/'.$this->connection).'"]')->item(0);
        $this->assertNotNull($load);
        $this->assertStringContainsString('Load services', $load->textContent);
        $this->assertSame(1, $xpath->query('.//input[@name="csrf_token"]', $load)->length);
        $this->assertSame(0, $xpath->query('../p', $load)->length);
    }

    public function testServicesLoadsOnlyTheSelectedTreeWithoutChangingCheckStatus(): void
    {
        $this->target();
        $other = $this->connection('Other shared connection', $this->projectId(), '/other');
        $this->saveCheckStatus($this->connection, 'ok');
        $this->saveCheckStatus($other, 'version_too_old');
        $before = $this->container['deployConnections']->forProject($this->projectId());
        $this->transport->requests = [];
        $projects = json_decode(file_get_contents(__DIR__.'/fixtures/dokploy/project.all.json'), true);
        $projects[0]['environments'][0]['name'] = 'Production <east>';
        $projects[0]['environments'][0]['applications'][0]['name'] = 'Whoami <web> test-key-0123456789abcdef';
        $this->transport->replies['/api/project.all'] = $projects;
        $this->container['deployKeySource'] = $keySource = new class {
            public array $reads = [];

            public function key(string $ref, string $jobRef): string
            {
                $this->reads[] = [$ref, $jobRef];
                return 'test-key-0123456789abcdef';
            }
        };

        [$status, $body] = $this->page('services/'.$this->connection, []);
        $this->assertSame(200, $status);
        $this->assertSame([['GET', '/api/project.all', []]], $this->transport->requests);
        $this->assertSame([['vault://42/api-key', 'deploy:target']], $keySource->reads);
        $this->assertSame($before, $this->container['deployConnections']->forProject($this->projectId()));
        $this->assertStringContainsString('Whoami &lt;web&gt; [redacted]', $body);
        $this->assertStringContainsString('Production &lt;east&gt;', $body);
        $this->assertStringNotContainsString('<web>', $body);
        $this->assertSame(1, substr_count($body, 'action="'.$this->path('add').'"'));
        $this->assertStringContainsString('Workers', $body);
    }

    public function testServicesFlashesBackendFailureWithoutChangingCheckStatus(): void
    {
        $this->saveCheckStatus($this->connection, 'ok');
        $before = $this->container['deployConnections']->getById($this->connection);
        $this->transport->replies['/api/project.all'] = 'invalid response';

        [$status, $body] = $this->page('services/'.$this->connection, []);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Dokploy didn&#039;t respond as expected (bad_response).', $body);
        $this->assertStringNotContainsString($this->path('add'), $body);
        $this->assertSame($before, $this->container['deployConnections']->getById($this->connection));
    }

    public function testServicesRejectsConnectionsSharedWithAnotherProject(): void
    {
        $unshared = $this->connection('Other project connection', $this->otherProjectId());
        $this->assertSame(404, $this->page('services/'.$unshared, [])[0]);
        $this->assertSame([], $this->transport->requests);
    }

    public function testGroupRolesControlAccessToTargets(): void
    {
        foreach (['manager' => Role::PROJECT_MANAGER, 'member' => Role::PROJECT_MEMBER] as $name => $role) {
            $id = (int) $this->container['userModel']->getByUsername($name)['id'];
            $group = $this->container['groupModel']->create($name);
            $this->assertTrue($this->container['projectUserRoleModel']->removeUser($this->projectId(), $id));
            $this->assertTrue($this->container['groupMemberModel']->addUser($group, $id));
            $this->assertTrue($this->container['projectGroupRoleModel']->addGroup($this->projectId(), $group, $role));
        }

        $access = new Access($this->container);
        $this->assertSame('project', $access->canManageTargets(
            (int) $this->container['userModel']->getByUsername('outsider')['id'], $this->projectId(),
        ));
        $this->assertSame(200, $this->page('', null, 'manager')[0]);
        $this->assertSame(403, $this->page('', null, 'member')[0]);
    }

    public function testManagerCanAddUsingTheRenderedPicker(): void
    {
        [$status, $body] = $this->page('services/'.$this->connection, []);
        $this->assertSame(200, $status);
        $document = new \DOMDocument();
        $document->loadHTML($body, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $form = $xpath->query('//form[@action="'.$this->path('add').'"]')->item(0);
        $this->assertNotNull($form);
        $this->assertSame('post', $form->getAttribute('method'));
        $option = $xpath->query('.//option[contains(., "Whoami")]', $form)->item(0);
        $this->assertNotNull($option);
        $fields = ['label' => 'Web target', 'selection' => $option->getAttribute('value'), 'protected' => '1'];
        foreach ($xpath->query('.//input[@type="hidden"]', $form) as $input) {
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }

        $this->assertRedirect($this->page('add', $fields));
        [$target] = $this->targets();
        $this->assertEquals($this->connection, $target['connection_id']);
        $this->assertSame('application', $target['service_kind']);
        $this->assertSame('app-1', $target['service_id']);
        $this->assertSame('env-1', $target['environment_id']);
        $this->assertSame('Web target', $target['label']);
        $this->assertSame(0, (int) $target['protected']);
    }

    /** @dataProvider addErrors */
    public function testAddErrorsFlashWithoutCreatingATarget(string $reason, string $message): void
    {
        $form = $this->form();
        switch ($reason) {
            case 'connection_not_shared':
                $form['connection_id'] = (string) $this->connection('Other connection', $this->otherProjectId());
                break;
            case 'service_not_found':
                $form['selection'] = '["application","missing","env-1"]';
                break;
            case 'target_exists':
                $this->target();
                break;
            case 'insert_failed':
                $this->target();
                $this->container['db']->getConnection()->exec(
                    'CREATE UNIQUE INDEX test_unique_target_label ON deploy_targets (label)',
                );
                $form['selection'] = '["compose","compose-1","env-1"]';
                $form['label'] = 'Site <primary>';
                break;
            case 'invalid_params':
                $form['selection'] = 'null';
                break;
        }
        $before = $this->targets();

        $this->assertRedirect($this->page('add', $form));
        [, $body] = $this->page();
        $this->assertStringContainsString($message, $body);
        $this->assertSame($before, $this->targets());
    }

    public static function addErrors(): iterable
    {
        yield 'unshared' => ['connection_not_shared', 'That connection isn&#039;t shared with this project.'];
        yield 'missing service' => ['service_not_found', 'That service wasn&#039;t found in Dokploy.'];
        yield 'duplicate' => ['target_exists', 'That service is already a target in this project.'];
        yield 'insert error' => ['insert_failed', 'The target couldn&#039;t be saved. Try again.'];
        yield 'invalid form' => ['invalid_params', 'Check the form and try again.'];
    }

    public function testManagerCanRemoveIdleTargetAndGetsFrozenFlashForBusyTarget(): void
    {
        $id = $this->target();
        $taskId = $this->container['taskCreationModel']->create(['title' => 'Deploy', 'project_id' => $this->projectId()]);
        $this->assertTrue($this->container['db']->table('deploy_requests')->insert([
            'task_id' => $taskId,
            'project_id' => $this->projectId(),
            'target_id' => $id,
            'action' => 'deploy',
            'requested_by' => $this->adminId(),
            'via' => 'web',
            'status' => 'queued',
            'created_at' => 1764000000,
        ]));

        $this->assertRedirect($this->page($id.'/remove', []));
        $this->assertEquals([$id], array_column($this->targets(), 'id'));
        [, $body] = $this->page();
        $this->assertStringContainsString('This target has requests in progress. Wait for them to finish, or cancel them.', $body);

        $this->container['db']->table('deploy_requests')->eq('target_id', $id)->update(['status' => 'done']);
        $this->assertRedirect($this->page($id.'/remove', []));
        $this->assertSame([], $this->targets());
    }

    public function testManagerCannotClearProtectionByRemovingAndAddingTheTargetAgain(): void
    {
        $id = $this->target();
        $this->container['deployTargets']->setProtected($id, true, $this->adminId());

        $this->assertRedirect($this->page($id.'/remove', []));
        [, $body] = $this->page();
        $this->assertStringContainsString('Only an administrator can remove a protected target.', $body);
        $this->assertStringNotContainsString($this->path($id.'/remove'), $body);
        $this->assertRedirect($this->page('add', $this->form()));

        $this->assertEquals([[$id, 1]], array_map(static fn (array $t): array => [$t['id'], $t['protected']], $this->targets()));

        [, $body] = $this->page('', null, 'admin');
        $this->assertStringContainsString($this->path($id.'/remove'), $body);
        $this->assertRedirect($this->page($id.'/remove', [], 'admin'));
        $this->assertSame([], $this->targets());
    }

    public function testAServiceProtectedInOneProjectIsProtectedWhenAnotherProjectAddsIt(): void
    {
        $id = $this->target();
        $this->container['deployTargets']->setProtected($id, true, $this->adminId());
        // A second connection can point at the same server.
        $this->connection = $this->connection('Same server', $this->otherProjectId());

        $this->container['deployTargets']->add(
            $this->otherProjectId(), $this->connection, 'application', 'app-1', 'env-1', 'Copy', $this->adminId(),
        );
        $this->container['deployTargets']->add(
            $this->otherProjectId(), $this->connection, 'compose', 'compose-1', 'env-1', 'Workers', $this->adminId(),
        );

        $this->assertEquals(['Copy' => 1, 'Workers' => 0], array_column($this->targets($this->otherProjectId()), 'protected', 'label'));
    }

    public function testRemoveAndProtectRefuseAnotherProjectsTarget(): void
    {
        $projectId = $this->otherProjectId();
        $this->container['deployConnections']->share($this->connection, $projectId);
        $id = $this->target($projectId);
        $before = $this->targets($projectId);

        $this->assertSame(404, $this->page($id.'/remove', [])[0]);
        $this->assertSame(404, $this->page($id.'/protect', ['protected' => '1'], 'admin')[0]);
        $this->assertSame($before, $this->targets($projectId));
    }

    public function testOnlyAdminSeesAndCanUseProtectionToggle(): void
    {
        $id = $this->target();
        $action = $id.'/protect';
        [, $adminPage] = $this->page('', null, 'admin');
        $this->assertStringContainsString('method="post" action="'.$this->path($action).'"', $adminPage);

        $this->assertRedirect($this->page($action, ['protected' => '1']));
        [, $managerPage] = $this->page();
        $this->assertStringContainsString("Your project role can&#039;t do this.", $managerPage);
        $this->assertStringNotContainsString($this->path($action), $managerPage);
        $this->assertSame(0, (int) $this->targets()[0]['protected']);

        foreach (['1', '0'] as $flag) {
            $this->assertRedirect($this->page($action, ['protected' => $flag], 'admin'));
            $this->assertSame((int) $flag, (int) $this->targets()[0]['protected']);
        }
    }

    /** @dataProvider deniedActions */
    public function testRolesAreDeniedEvenWithRelaxedRouteMap(string $role, string $action): void
    {
        $id = $this->target();
        $before = $this->targets();
        $this->transport->requests = [];
        $post = match ($action) {
            'index' => null,
            'add' => ['label' => 'New'] + $this->form(),
            default => ['protected' => '1'],
        };
        $suffix = match ($action) {
            'index' => '',
            'add' => 'add',
            'services' => 'services/'.$this->connection,
            default => $id.'/'.$action,
        };
        $this->assertSame(403, $this->page($suffix, $post, $role)[0]);

        $this->container['projectAccessMap']->add('DeployTargetController', $action, Role::PROJECT_VIEWER);
        $this->assertSame(403, $this->page($suffix, $post, $role)[0]);
        $this->assertSame($before, $this->targets());
        $this->assertSame([], $this->transport->requests);
    }

    public static function deniedActions(): iterable
    {
        foreach (['viewer', 'member'] as $role) {
            foreach (['index', 'add', 'remove', 'protect', 'services'] as $action) {
                yield "$role $action" => [$role, $action];
            }
        }
    }

    /** @dataProvider invalidWrites */
    public function testWritesRequirePostAndCsrf(string $action, string $method): void
    {
        $id = $this->target();
        $before = $this->targets();
        $this->transport->requests = [];
        $fields = $action === 'add'
            ? ['selection' => '["compose","compose-1","env-1"]', 'label' => 'Workers'] + $this->form()
            : ['protected' => '1'];
        $post = $method === 'GET' ? null : $fields + ['csrf_token' => $method === 'missing token' ? null : 'wrong'];
        $suffix = match ($action) {
            'add' => 'add',
            'services' => 'services/'.$this->connection,
            default => $id.'/'.$action,
        };

        $this->assertSame(403, $this->page($suffix, $post, 'admin')[0]);
        $this->assertSame($before, $this->targets());
        $this->assertSame([], $this->transport->requests);
    }

    public static function invalidWrites(): iterable
    {
        foreach (['add', 'remove', 'protect', 'services'] as $action) {
            foreach (['GET', 'missing token', 'wrong token'] as $method) {
                yield "$action $method" => [$action, $method];
            }
        }
    }

    private function saveCheckStatus(int $id, string $status): void
    {
        $this->container['db']->table('deploy_connections')->eq('id', $id)->update([
            'last_check_status' => $status,
            'last_check_at' => 1763999999,
        ]);
    }

    private function adminId(): int
    {
        return (int) $this->container['userModel']->getByUsername('admin')['id'];
    }

    private function otherProjectId(): int
    {
        return (int) $this->container['db']->table('projects')->eq('name', 'Other')->findOne()['id'];
    }

    private function connection(string $name, int $projectId, string $basePath = ''): int
    {
        $model = $this->container['deployConnections'];
        $id = $model->create([
            'name' => $name,
            'base_url' => 'https://deploy.example.test'.$basePath,
            'vault_ref' => 'vault://42/api-key',
        ], $this->adminId());
        $model->share($id, $projectId);

        return $id;
    }

    private function target(?int $projectId = null): int
    {
        return $this->container['deployTargets']->add(
            $projectId ?? $this->projectId(), $this->connection, 'application', 'app-1', 'env-1', 'Site <primary>', $this->adminId(),
        );
    }

    private function targets(?int $projectId = null): array
    {
        return $this->container['deployTargets']->forProject($projectId ?? $this->projectId());
    }

    private function form(): array
    {
        return [
            'connection_id' => (string) $this->connection,
            'selection' => '["application","app-1","env-1"]',
            'label' => 'Web',
        ];
    }

    private function path(string $suffix = ''): string
    {
        return '/deploy/project/'.$this->projectId().'/targets'.($suffix === '' ? '' : '/'.$suffix);
    }

    private function page(string $suffix = '', ?array $post = null, string $user = 'manager'): array
    {
        $response = $this->dispatch($this->path($suffix), $user, $post);
        foreach (['test-key-0123456789abcdef', 'vault://42/api-key'] as $secret) {
            $this->assertStringNotContainsString($secret, $response[1]);
        }

        return $response;
    }

    private function assertRedirect(array $response): void
    {
        $this->assertSame(302, $response[0]);
        $this->assertSame($this->path(), parse_url($response[2], PHP_URL_PATH));
    }
}
