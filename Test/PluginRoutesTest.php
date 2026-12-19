<?php

namespace Kanboard\Plugin\Deploy\Test;

use Kanboard\Core\Security\AccessMap;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Deploy\Controller\BaseDeployController;
use Kanboard\Plugin\Deploy\Model\DeployProcedureModel;
use PhpToken;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionProperty;

final class PluginRoutesTest extends DeployPageTestCase
{
    public function testDeployControllerNamesHaveDeployPrefix(): void
    {
        $accessMaps = ['applicationAccessMap', 'projectAccessMap'];
        foreach ($accessMaps as $service) {
            // Start with empty maps to isolate Deploy's registrations from core rules.
            $this->container[$service] = new AccessMap();
        }
        $this->bootPage();

        $routes = (new ReflectionProperty($this->container['route'], 'urls'))->getValue($this->container['route']);
        foreach (array_keys($routes['Deploy']) as $controller) {
            $this->assertStringStartsWith('Deploy', $controller, 'Deploy route controller');
        }

        $rules = new ReflectionProperty(AccessMap::class, 'map');
        foreach ($accessMaps as $service) {
            foreach (array_keys($rules->getValue($this->container[$service])) as $controller) {
                // Kanboard lowercases controller names in the access maps.
                $this->assertStringStartsWith('deploy', $controller, $service);
            }
        }

        foreach (glob(__DIR__.'/../Controller/*.php') as $file) {
            if (basename($file) === 'BaseDeployController.php') {
                continue;
            }

            $tokens = array_values(array_filter(
                PhpToken::tokenize(file_get_contents($file), TOKEN_PARSE),
                static fn (PhpToken $token): bool => ! $token->isIgnorable(),
            ));
            $classes = [];
            foreach ($tokens as $index => $token) {
                $name = $tokens[$index + 1] ?? null;
                if ($token->is(T_CLASS) && $name?->is(T_STRING)) {
                    $classes[] = $name->text;
                }
            }
            $this->assertNotEmpty($classes, basename($file).' must declare a class');
            foreach ($classes as $class) {
                $this->assertStringStartsWith('Deploy', $class, basename($file));
            }
        }
    }

    /** @dataProvider routes */
    public function testRoutesAndAccessMaps(string $path, string $controller, string $action, string $appRole, ?string $projectRole = null): void
    {
        $this->bootPage('/'.$path);
        $router = $this->container['router'];
        $router->dispatch();
        $this->assertSame(['Deploy', $controller, $action], [$router->getPlugin(), $router->getController(), $router->getAction()]);

        $app = $this->container['applicationAccessMap'];
        // Use a different default so a missing explicit rule cannot pass this assertion.
        $app->setDefaultRole(Role::APP_PUBLIC);
        $this->assertSame($app->getRoleHierarchy($appRole), $app->getRoles($controller, $action));
        if ($projectRole !== null) {
            $project = $this->container['projectAccessMap'];
            $project->setDefaultRole($projectRole === Role::PROJECT_MANAGER ? Role::PROJECT_VIEWER : Role::PROJECT_MANAGER);
            $this->assertSame($project->getRoleHierarchy($projectRole), $project->getRoles($controller, $action));
        }
    }

    public static function routes(): iterable
    {
        yield ['deploy/settings', 'DeploySettingsController', 'index', Role::APP_ADMIN];
        yield ['deploy/settings/connections/save', 'DeploySettingsController', 'save', Role::APP_ADMIN];
        foreach (['check', 'share', 'unshare', 'remove'] as $action) {
            yield ['deploy/settings/connections/3/'.$action, 'DeploySettingsController', $action, Role::APP_ADMIN];
        }
        foreach (['index' => '', 'add' => '/add', 'remove' => '/2/remove', 'protect' => '/2/protect'] as $action => $suffix) {
            yield ['deploy/project/1/targets'.$suffix, 'DeployTargetController', $action, Role::APP_USER, Role::PROJECT_MANAGER];
        }
        yield ['deploy/task/1/run', 'DeployTaskController', 'run', Role::APP_USER, Role::PROJECT_MEMBER];
        yield ['deploy/task/1/env/2', 'DeployTaskController', 'env', Role::APP_USER, Role::PROJECT_MEMBER];
        foreach (['cancel', 'withdraw', 'log'] as $action) {
            yield ['deploy/requests/1/'.$action, 'DeployTaskController', $action, Role::APP_USER,
                $action === 'log' ? Role::PROJECT_VIEWER : Role::PROJECT_MEMBER];
        }
        foreach (['show', 'approve', 'diff'] as $action) {
            yield ['?controller=DeployApprovalController&action='.$action.'&plugin=Deploy&request_id=1',
                'DeployApprovalController', $action, Role::APP_USER];
        }
    }

    public function testMemberCannotOpenSettings(): void
    {
        $this->bootPage('/deploy/settings');
        [$status] = $this->dispatch('/deploy/settings', 'member');
        $this->assertSame(403, $status);
    }

    public function testViewerCannotPostTaskRun(): void
    {
        $this->bootPage();
        $task = $this->container['taskCreationModel']->create(['title' => 'Deploy', 'project_id' => $this->projectId()]);
        [$status] = $this->dispatch('/deploy/task/'.$task.'/run', 'viewer', []);
        $this->assertSame(403, $status);
    }

    /** @dataProvider assetPages */
    public function testAssetsFollowTheRequest(string $uri, bool $expected): void
    {
        $this->bootPage($uri);
        $this->container['router']->dispatch();
        foreach (['css', 'js'] as $type) {
            $asset = 'plugins/Deploy/Assets/'.$type.'/deploy.'.$type;
            $tags = $this->container['helper']->hook->asset($type, 'template:layout:'.$type);
            if ($expected) {
                $this->assertStringContainsString($asset, $tags);
            } else {
                $this->assertStringNotContainsString($asset, $tags);
            }
        }
    }

    public static function assetPages(): iterable
    {
        yield ['/deploy/project/1/targets/2/protect', true];
        yield ['/?controller=DeployApprovalController&action=show&plugin=Deploy&request_id=1', true];
        yield ['/?controller=TaskViewController&action=show&task_id=1', true];
        yield ['/?controller=TaskViewController&action=readonly&task_id=1', false];
        yield ['/?controller=TaskViewController&action=show&plugin=Elsewhere', false];
        yield ['/?controller=DashboardController&action=show&plugin=Deploy', false];
        yield ['/deploy/unknown', false];
        yield ['/?controller=DashboardController&action=show', false];
    }

    /** @dataProvider reasons */
    public function testFrozenReasonMessages(int $code, ?string $reason, string $message): void
    {
        $controller = new class ($this->container) extends BaseDeployController {};
        $this->assertSame($message, $controller->reasonMessage($code, $reason));
    }

    public function testUnknownReasonLogsOnlyTheReasonCode(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with('unknown_reason', []);
        $this->container['logger'] = $logger;
        $controller = new class ($this->container) extends BaseDeployController {};
        $reason = '<x>';

        $message = $controller->reasonMessage(-32002, $reason);

        $this->assertStringNotContainsString($reason, $message);
        $this->assertSame('Something went wrong.', $message);
    }

    public static function reasons(): iterable
    {
        $messages = [
            'role' => "Your project role can't do this.",
            'project' => "You don't have access to this project.",
            'target' => "That target isn't available in this project.",
            'self_approval' => "You can't approve your own request.",
            'agent' => "Agent accounts can't approve deploys.",
            'own_request_only' => 'Only the requester can withdraw this request.',
            'step_up' => 'Password or 2FA code not accepted.',
            'jsonrpc_app' => 'This action needs a signed-in user.',
            'pending_limit' => 'You have too many requests waiting for approval on this target.',
            'in_flight' => 'A deploy is already running on this target.',
            'stale_env' => 'The environment changed in Dokploy since this request. Make a new request.',
            'expired' => 'This request has expired.',
            'wrong_state' => "This request can't do that in its current state.",
            'mapping_changed' => 'The target changed since this request, so it was refused.',
            'key_unavailable' => "The Dokploy key isn't available from Vault.",
            'version_too_old' => 'Dokploy is older than 0.30.0.',
            'seal_error' => "The sealed values couldn't be opened, so the request failed.",
        ];
        foreach (['unauthorized', 'rate_limited', 'redirect_refused', 'http_error', 'timeout', 'unreachable',
            'bad_response', 'insecure_url', 'version_unknown'] as $reason) {
            $messages[$reason] = "Dokploy didn't respond as expected (".$reason.').';
        }

        $reasons = (new ReflectionClass(DeployProcedureModel::class))->getConstant('REASONS');
        foreach ($reasons as $code => $names) {
            foreach ($names as $reason) {
                yield $reason => [$code, $reason, $messages[$reason]];
            }
        }
        yield [-32002, 'version_unknown', $messages['version_unknown']];
        yield [-32003, 'target_busy', 'This target has requests in progress. Wait for them to finish, or cancel them.'];
        yield [0, 'protected_target', 'Only an administrator can remove a protected target.'];
        yield [-32602, 'invalid_params', 'Check the form and try again.'];
        yield [-32602, null, 'Check the form and try again.'];
        yield [-32002, 'unknown_reason', 'Something went wrong.'];
    }
}
