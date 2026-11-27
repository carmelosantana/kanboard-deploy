<?php

namespace Kanboard\Plugin\Deploy;

use Kanboard\Core\Plugin\Base;
use Kanboard\Plugin\Deploy\Backend\BackendRegistry;

class Plugin extends Base
{
    public function initialize(): void
    {
        if (! isset($this->container['deployClock'])) {
            $this->container['deployClock'] = $this->container->protect(static fn (): int => time());
        }
        if (! isset($this->container['deployBackends'])) {
            $this->container['deployBackends'] = static fn (): BackendRegistry => new BackendRegistry();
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
