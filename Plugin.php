<?php

namespace Kanboard\Plugin\Deploy;

use Kanboard\Core\Plugin\Base;
use Kanboard\Core\Http\Router;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Deploy\Api\DeployProcedure;
use Kanboard\Plugin\Deploy\Backend\BackendRegistry;
use Kanboard\Plugin\Deploy\Backend\Http\StreamTransport;
use Kanboard\Plugin\Deploy\Console\CheckCommand;
use Kanboard\Plugin\Deploy\Model\AgentCheck;
use Kanboard\Plugin\Deploy\Model\ConnectionModel;
use Kanboard\Plugin\Deploy\Model\EventLog;
use Kanboard\Plugin\Deploy\Model\HeldKeys;
use Kanboard\Plugin\Deploy\Model\KeySource;
use Kanboard\Plugin\Deploy\Model\McpDeploy;
use Kanboard\Plugin\Deploy\Model\RequestModel;
use Kanboard\Plugin\Deploy\Model\SealKeyFile;
use Kanboard\Plugin\Deploy\Model\Sealer;
use Kanboard\Plugin\Deploy\Model\SetupChecks;
use Kanboard\Plugin\Deploy\Model\TargetModel;
use Kanboard\Plugin\Deploy\Service\ApprovalService;
use Kanboard\Plugin\Deploy\Service\Follower;
use Kanboard\Plugin\Deploy\Service\RequestService;

class Plugin extends Base
{
    public function initialize(): void
    {
        if (! isset($this->container['deployClock'])) {
            $this->container['deployClock'] = $this->container->protect(static fn (): int => time());
        }
        if (! isset($this->container['deployAgentCheck'])) {
            $this->container['deployAgentCheck'] = static fn ($container): AgentCheck => new AgentCheck($container);
        }
        if (! isset($this->container['deployBackends'])) {
            $this->container['deployBackends'] = static fn (): BackendRegistry => new BackendRegistry();
        }
        if (! isset($this->container['deployFollowTransport'])) {
            $this->container['deployFollowTransport'] = $this->container->protect(
                static fn (array $connection): StreamTransport =>
                    new StreamTransport(in_array($connection['allow_private'] ?? false, [true, 1, '1'], true)),
            );
        }
        if (! isset($this->container['deployKeySource'])) {
            $this->container['deployKeySource'] = static fn ($container): KeySource => new KeySource($container);
        }
        if (! isset($this->container['deployHeldKeys'])) {
            $this->container['deployHeldKeys'] = static fn ($container): HeldKeys => new HeldKeys($container);
        }
        if (! isset($this->container['deployConnections'])) {
            $this->container['deployConnections'] = static fn ($container): ConnectionModel => new ConnectionModel($container);
        }
        if (! isset($this->container['deployTargets'])) {
            $this->container['deployTargets'] = static fn ($container): TargetModel => new TargetModel($container);
        }
        if (! isset($this->container['deployRequests'])) {
            $this->container['deployRequests'] = static fn ($container): RequestModel => new RequestModel($container);
        }
        if (! isset($this->container['deployEvents'])) {
            $this->container['deployEvents'] = static fn ($container): EventLog => new EventLog($container);
        }
        if (! isset($this->container['deploySealer'])) {
            $this->container['deploySealer'] = static fn (): Sealer => new Sealer(new SealKeyFile());
        }
        if (! isset($this->container['deployRequestService'])) {
            $this->container['deployRequestService'] = static fn ($container): RequestService => new RequestService($container);
        }
        if (! isset($this->container['deployApprovals'])) {
            $this->container['deployApprovals'] = static fn ($container): ApprovalService => new ApprovalService($container);
        }
        $this->hook->on('foreman:jobs', fn (): array => [[
            'id' => 'deploy.follow',
            'plugin' => 'Deploy',
            'interval' => 60,
            'budget' => 20,
            'run' => fn (int $deadline, string $trigger): array => (new Follower($this->container))->run($deadline, $trigger),
        ]]);
        if (isset($this->container['api'])) {
            $this->api->getProcedureHandler()->withObject(new DeployProcedure($this->container));
        }
        if (isset($this->container['cli'])) {
            $this->container['cli']->add(new CheckCommand($this->container));
        }
        $this->hook->on('kit:modules', static fn (string $controller, ?string $plugin): array =>
            $controller === 'DeploySettingsController' && $plugin === 'Deploy' ? ['settings'] : []
        );
        $this->registerPages();
    }

    /** McpServer asks before it lists the tools. Without a connection there is nothing to deploy. */
    public function isMcpProviderEnabled(): bool
    {
        return $this->container['deployConnections']->anyExists();
    }

    /** @return array<string, \Closure> The local handlers named in mcp-tools.json. */
    public function getMcpHandlers(): array
    {
        return (new McpDeploy($this->container))->handlers();
    }

    private function registerPages(): void
    {
        $routes = [
            'DeploySettingsController' => [
                'index' => 'deploy/settings',
                'save' => 'deploy/settings/connections/save',
                'check' => 'deploy/settings/connections/:connection_id/check',
                'share' => 'deploy/settings/connections/:connection_id/share',
                'unshare' => 'deploy/settings/connections/:connection_id/unshare',
                'confirmRemove' => 'deploy/settings/connections/:connection_id/confirm-remove',
                'remove' => 'deploy/settings/connections/:connection_id/remove',
            ],
            'DeployTargetController' => [
                'index' => 'deploy/project/:project_id/targets',
                'add' => 'deploy/project/:project_id/targets/add',
                'services' => 'deploy/project/:project_id/targets/services/:connection_id',
                'remove' => 'deploy/project/:project_id/targets/:target_id/remove',
                'protect' => 'deploy/project/:project_id/targets/:target_id/protect',
            ],
            'DeployTaskController' => [
                'run' => 'deploy/task/:task_id/run',
                'env' => 'deploy/task/:task_id/env/:target_id',
                'cancel' => 'deploy/requests/:request_id/cancel',
                'withdraw' => 'deploy/requests/:request_id/withdraw',
                'log' => 'deploy/requests/:request_id/log',
            ],
        ];
        if (isset($this->container['route'])) {
            foreach ($routes as $controller => $actions) {
                foreach ($actions as $action => $path) {
                    $this->route->addRoute($path, $controller, $action, 'Deploy');
                }
            }
        }
        if (isset($this->container['applicationAccessMap'])) {
            foreach ($routes as $controller => $actions) {
                $role = $controller === 'DeploySettingsController' ? Role::APP_ADMIN : Role::APP_USER;
                $this->applicationAccessMap->add($controller, array_keys($actions), $role);
            }
            // Approval carries only a request_id, so project access is checked in the actions.
            $this->applicationAccessMap->add('DeployApprovalController', ['show', 'approve', 'diff'], Role::APP_USER);
        }
        if (isset($this->container['projectAccessMap'])) {
            $this->projectAccessMap->add('DeployTargetController', array_keys($routes['DeployTargetController']), Role::PROJECT_MANAGER);
            // Project authorization middleware requires a project_id or task_id. The request_id
            // routes (cancel, withdraw and log) check project access inside their actions.
            $this->projectAccessMap->add('DeployTaskController', ['run', 'env', 'cancel', 'withdraw'], Role::PROJECT_MEMBER);
            $this->projectAccessMap->add('DeployTaskController', 'log', Role::PROJECT_VIEWER);
        }

        $this->hook->on('template:config:sidebar', ['template' => 'Deploy:config/sidebar']);
        $this->hook->on('template:project:sidebar', ['template' => 'Deploy:project/sidebar']);
        $this->hook->on('template:task:show:before-subtasks', ['template' => 'Deploy:task/section']);
        // The notice is for admins, and only where they can act on it: the settings area and
        // Deploy's own project pages. The settings page itself lists every check.
        $route = $this->currentRoute();
        $deployControllers = [...array_keys($routes), 'DeployApprovalController'];
        $noticePage = $this->isNoticePage($route, $deployControllers);
        $this->hook->on('template:layout:top', [
            'template' => 'Deploy:layout/setup_notice',
            'callable' => fn (): array => [
                'deployChecks' => $noticePage && $this->userSession->isAdmin()
                    ? (new SetupChecks($this->container))->all()
                    : [],
            ],
        ]);

        if ($noticePage || $this->isDeployPage($route, $deployControllers)) {
            $this->hook->on('template:layout:css', ['template' => 'plugins/Deploy/Assets/css/deploy.css']);
        }
        if ($this->isDeployPage($route, $deployControllers)) {
            $this->hook->on('template:layout:js', ['template' => 'plugins/Deploy/Assets/js/deploy.js']);
        }
    }

    /** @return array{controller: string, action: string, plugin: string}|null */
    private function currentRoute(): ?array
    {
        if (! isset($this->container['request'], $this->container['route'], $this->container['router'])) {
            return null;
        }

        // Plugin initialization runs before Kanboard dispatches the request.
        $controller = $this->request->getStringParam('controller');
        $route = $controller === ''
            ? $this->route->findRoute($this->router->getPath())
            : [
                'controller' => $controller,
                'action' => $this->request->getStringParam('action', Router::DEFAULT_METHOD),
                'plugin' => $this->request->getStringParam('plugin'),
            ];

        return [
            'controller' => ucfirst((string) $route['controller']),
            'action' => (string) $route['action'],
            'plugin' => ucfirst((string) $route['plugin']),
        ];
    }

    private function isDeployPage(?array $route, array $deployControllers): bool
    {
        return $route !== null && (
            ($route['plugin'] === 'Deploy' && in_array($route['controller'], $deployControllers, true))
            || ($route['plugin'] === ''
                && $route['controller'] === 'TaskViewController'
                && in_array($route['action'], ['', 'show'], true))
        );
    }

    private function isNoticePage(?array $route, array $deployControllers): bool
    {
        return $route !== null && (
            ($route['plugin'] === '' && $route['controller'] === 'ConfigController')
            || ($route['plugin'] === 'Deploy'
                && $route['controller'] !== 'DeploySettingsController'
                && in_array($route['controller'], $deployControllers, true))
        );
    }

    public function getPluginName(): string
    {
        return 'Deploy';
    }

    public function getPluginDescription(): string
    {
        return 'Manage deployments from Kanboard.';
    }

    public function getPluginVersion(): string
    {
        return '1.1.0';
    }

    public function getPluginAuthor(): string
    {
        return 'Carmelo Santana';
    }

    public function getPluginHomepage(): string
    {
        return 'https://github.com/carmelosantana/kanboard-deploy';
    }

    public function getPluginLicense(): string
    {
        return 'MIT';
    }

    public function getCompatibleVersion(): string
    {
        return '>=1.2.47';
    }
}
