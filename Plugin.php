<?php

namespace Kanboard\Plugin\Deploy;

use Kanboard\Core\Plugin\Base;
use Kanboard\Plugin\Deploy\Api\DeployProcedure;
use Kanboard\Plugin\Deploy\Backend\BackendRegistry;
use Kanboard\Plugin\Deploy\Backend\Http\StreamTransport;
use Kanboard\Plugin\Deploy\Console\CheckCommand;
use Kanboard\Plugin\Deploy\Model\AgentCheck;
use Kanboard\Plugin\Deploy\Model\ConnectionModel;
use Kanboard\Plugin\Deploy\Model\EventLog;
use Kanboard\Plugin\Deploy\Model\KeySource;
use Kanboard\Plugin\Deploy\Model\RequestModel;
use Kanboard\Plugin\Deploy\Model\SealKeyFile;
use Kanboard\Plugin\Deploy\Model\Sealer;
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
        return '0.1.0';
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
