<?php

namespace Kanboard\Plugin\Deploy\Test;

use Kanboard\Plugin\Deploy\Plugin;
use KanboardTests\units\Base;

final class PluginVersionTest extends Base
{
    public function testVersionAndDependencies(): void
    {
        $plugin = new Plugin($this->container);
        $metadata = json_decode(file_get_contents(__DIR__.'/../plugin.json'), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('1.0.0', $plugin->getPluginVersion());
        $this->assertSame($plugin->getPluginVersion(), $metadata['version']);
        $this->assertSame([
            ['plugin' => 'Vault', 'min_version' => '1.1.0', 'reason' => 'holds the Dokploy API key'],
            ['plugin' => 'Foreman', 'min_version' => '1.0.0', 'reason' => 'follows running deploys'],
        ], $metadata['requires']);
        $this->assertSame([
            ['plugin' => 'Agents', 'min_version' => '0.5.0', 'reason' => 'agent identities never approve'],
            ['plugin' => 'Harbor', 'min_version' => '2.0.0', 'reason' => 'tokens and theme'],
            ['plugin' => 'McpServer', 'min_version' => '0.1.0', 'reason' => 'MCP tools for agents'],
        ], $metadata['recommends']);
    }

    public function testInitializeRegistersTheClock(): void
    {
        $before = time();

        (new Plugin($this->container))->initialize();
        $now = ($this->container['deployClock'])();

        $this->assertGreaterThanOrEqual($before, $now);
        $this->assertLessThanOrEqual(time(), $now);
    }

    public function testInitializeKeepsTheConfiguredClock(): void
    {
        $clock = static fn (): int => 1764000000;
        $this->container['deployClock'] = $this->container->protect($clock);

        (new Plugin($this->container))->initialize();

        $this->assertSame($clock, $this->container['deployClock']);
    }
}
