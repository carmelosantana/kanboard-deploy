<?php

namespace Kanboard\Plugin\Deploy\Model;

use Pimple\Container;
use Throwable;

final class AgentCheck
{
    public function __construct(
        private readonly Container $container,
        private readonly string $agentTableClass = '\Kanboard\Plugin\Agents\Model\AgentTable',
    ) {
    }

    public function agentTableClass(): string
    {
        return $this->agentTableClass;
    }

    public function isAgent(int $userId): bool
    {
        $agentTableClass = $this->agentTableClass;
        try {
            return class_exists($agentTableClass) && (new $agentTableClass($this->container))->isAgent($userId);
        } catch (Throwable) {
            // An unavailable lookup cannot establish that the approver is human.
            return true;
        }
    }
}
