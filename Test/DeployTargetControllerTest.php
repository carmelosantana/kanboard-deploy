<?php

namespace Kanboard\Plugin\Deploy\Test;

use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Deploy\Backend\BackendRegistry;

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

    public function testIndexListsTargetsAndOffersOnlyHealthySharedTrees(): void
    {
        $id = $this->target();
        $this->container['deployTargets']->setProtected($id, true, $this->adminId());
        $this->connection('Old server', $this->projectId(), '/old');
        $this->connection('Unshared connection', $this->otherProjectId(), '/private');

        $projects = json_decode(file_get_contents(__DIR__.'/fixtures/dokploy/project.all.json'), true);
        $projects[0]['environments'][0]['name'] = 'Production <east>';
        $projects[0]['environments'][0]['applications'][0]['name'] = 'Whoami <web> test-key-0123456789abcdef';
        $this->transport->replies['/api/project.all'] = $projects;
        $this->transport->replies['/old/api/settings.getDokployVersion'] = '0.29.9';

        [$status, $body] = $this->page();
        $this->assertSame(200, $status);
        $document = new \DOMDocument();
        $document->loadHTML($body, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $row = $xpath->query('//tr[td[contains(., "Site <primary>")]]')->item(0);
        $this->assertNotNull($row);
        foreach (['Site <primary>', 'application', 'Whoami <web> [redacted]', 'Production <east>', 'Protected'] as $text) {
            $this->assertStringContainsString($text, $row->textContent);
        }
        $this->assertStringNotContainsString('<web>', $body);
        $this->assertStringContainsString('Shared &lt;Dokploy&gt;', $body);
        $this->assertStringContainsString('Old server', $body);
        $this->assertStringContainsString('version_too_old', $body);
        $this->assertStringNotContainsString('Unshared connection', $body);
        $this->assertStringNotContainsString($this->path($id.'/protect'), $body);
        $form = $xpath->query('//form[@action="'.$this->path('add').'"]')->item(0);
        $this->assertNotNull($form);
        $this->assertSame(1, $xpath->query('//form[@action="'.$this->path('add').'"]')->length);
        $this->assertStringContainsString('Workers', $form->textContent);
        $this->assertContains(['GET', '/api/settings.getDokployVersion', []], $this->transport->requests);
        $this->assertContains(['GET', '/old/api/settings.getDokployVersion', []], $this->transport->requests);
    }

    public function testManagerCanAddUsingTheRenderedPicker(): void
    {
        [$status, $body] = $this->page();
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
        yield 'unshared' => ['connection_not_shared', 'That connection is not shared with this project.'];
        yield 'missing service' => ['service_not_found', 'That service is no longer available on this connection.'];
        yield 'duplicate' => ['target_exists', 'This service is already a target in this project.'];
        yield 'insert error' => ['insert_failed', 'The target could not be added. Try again.'];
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
            foreach (['index', 'add', 'remove', 'protect'] as $action) {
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
        $suffix = $action === 'add' ? 'add' : $id.'/'.$action;

        $this->assertSame(403, $this->page($suffix, $post, 'admin')[0]);
        $this->assertSame($before, $this->targets());
        $this->assertSame([], $this->transport->requests);
    }

    public static function invalidWrites(): iterable
    {
        foreach (['add', 'remove', 'protect'] as $action) {
            foreach (['GET', 'missing token', 'wrong token'] as $method) {
                yield "$action $method" => [$action, $method];
            }
        }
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
