<?php

namespace Kanboard\Plugin\Deploy\Test;

use Kanboard\Plugin\Deploy\Model\AgentCheck;
use Kanboard\Plugin\Deploy\Plugin;
use KanboardTests\units\Base;
use Pimple\Container;
use RuntimeException;

final class AgentCheckTest extends Base
{
    use DeployHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDeploy();
    }

    public function testMissingAgentTableReportsNoAgent(): void
    {
        $check = new AgentCheck($this->container, '\No\Such\AgentTable');

        $this->assertFalse($check->isAgent(1));
    }

    public function testAgentTableReportsAgentsAndOtherUsers(): void
    {
        $check = new AgentCheck($this->container, FakeAgentTable::class);

        $this->assertTrue($check->isAgent(1));
        $this->assertFalse($check->isAgent(2));
    }

    public function testAgentTableFailureTreatsUserAsAgent(): void
    {
        $check = new AgentCheck($this->container, FailingAgentTable::class);

        $this->assertTrue($check->isAgent(1));
    }

    public function testPluginRegistersTheProductionAgentCheck(): void
    {
        unset($this->container['deployAgentCheck']);
        (new Plugin($this->container))->initialize();

        $check = $this->container['deployAgentCheck'];
        $this->assertInstanceOf(AgentCheck::class, $check);
        $this->assertSame('\Kanboard\Plugin\Agents\Model\AgentTable', $check->agentTableClass());
    }
}

final class FakeAgentTable
{
    public function __construct(Container $container)
    {
    }

    public function isAgent(int $userId): bool
    {
        return $userId === 1;
    }
}

final class FailingAgentTable
{
    public function __construct(Container $container)
    {
    }

    public function isAgent(int $userId): bool
    {
        throw new RuntimeException('agent_table_failure');
    }
}
