<?php

use Kanboard\Plugin\Deploy\Api\DeployProcedure;
use Kanboard\Plugin\Deploy\Plugin;
use KanboardTests\units\Base;

/** Checks mcp-tools.json against the code behind it and the suite's MCP description rules. */
class McpContractTest extends Base
{
    /** Each action and the plain words that name it in the tool description. */
    private const TOOLS = [
        'deploy_read' => [
            'targets' => ['handler', 'listTargets', 'deploy targets'],
            'requests' => ['handler', 'listRequests', 'requests'],
            'request' => ['procedure', 'deployRequestGet', "request's status"],
            'log' => ['procedure', 'deployLogRead', 'log'],
            'env_keys' => ['procedure', 'deployEnvKeys', 'env var names'],
            'connections' => ['handler', 'listConnections', 'shared connections'],
            'services' => ['handler', 'listServices', 'services'],
        ],
        'deploy_write' => [
            'run' => ['procedure', 'deployRun', 'run a deploy or redeploy'],
            'cancel' => ['procedure', 'deployCancel', 'cancel'],
            'withdraw' => ['procedure', 'deployWithdraw', 'withdraw'],
            'add_target' => ['handler', 'addTarget', 'add a target'],
        ],
        'deploy_env' => [
            'change' => ['handler', 'changeEnv', 'change env vars'],
        ],
    ];

    /** Release zips leave docs/ out, so a manifest there never reaches an installed plugin. */
    public function testManifestShipsInThePluginRoot(): void
    {
        $this->assertFileExists(__DIR__.'/../mcp-tools.json');
        $this->assertFileDoesNotExist(__DIR__.'/../docs/mcp-tools.json');
    }

    public function testManifestMatchesThePlugin(): void
    {
        $manifest = self::manifest();
        $metadata = json_decode(file_get_contents(__DIR__.'/../plugin.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Deploy', $manifest['plugin']);
        $this->assertSame($metadata['version'], $manifest['version']);
        $this->assertSame([
            -32001 => ['message' => 'not_permitted', 'data' => ['reason']],
            -32002 => ['message' => 'backend_unavailable', 'data' => ['reason']],
            -32003 => ['message' => 'conflict', 'data' => ['reason']],
            -32602 => ['message' => 'invalid_params', 'data' => []],
        ], $manifest['errors']);

        $tools = $handlers = [];
        $procedures = new ReflectionClass(DeployProcedure::class);
        foreach ($manifest['tools'] as $tool) {
            foreach ($tool['actions'] as $action) {
                $kind = isset($action['handler']) ? 'handler' : 'procedure';
                $tools[$tool['name']][$action['name']] = [$kind, $action[$kind]];
                if ($kind === 'handler') {
                    $handlers[] = $action['handler'];
                    $this->assertSame([], $action['errors']);
                    continue;
                }
                $this->assertSame(array_keys($manifest['errors']), $action['errors']);
                $this->assertParametersMatch($procedures->getMethod($action['procedure']), $action['params']);
            }
        }
        $this->assertSame(array_map(static fn (array $actions): array => array_map(
            static fn (array $action): array => array_slice($action, 0, 2), $actions,
        ), self::TOOLS), $tools);

        $offered = (new Plugin($this->container))->getMcpHandlers();
        $this->assertEqualsCanonicalizing($handlers, array_keys($offered));
        $this->assertContainsOnlyInstancesOf(Closure::class, $offered);
    }

    public function testOnlyTheEnvToolIsDestructiveAndNoToolTakesReadTokens(): void
    {
        $tools = array_column(self::manifest()['tools'], null, 'name');
        $this->assertSame(['readOnlyHint' => true], $tools['deploy_read']['annotations']);
        $this->assertSame(['destructiveHint' => false, 'idempotentHint' => false], $tools['deploy_write']['annotations']);
        $this->assertSame(['destructiveHint' => true, 'idempotentHint' => false], $tools['deploy_env']['annotations']);
        $this->assertSame(['deploy_env' => 'target_id'], array_column($tools, 'confirm', 'name'));
        foreach ($tools as $name => $tool) {
            // request and log write rows and comments, and every key read writes a Vault audit row.
            $this->assertArrayNotHasKey('readTokens', $tool, $name);
            $this->assertArrayNotHasKey('profiles', $tool, $name);
        }
    }

    /** No action approves or unprotects, and no argument reaches a connection's URL, key or Vault reference. */
    public function testNoToolApprovesUnprotectsOrTouchesAConnection(): void
    {
        $actions = $arguments = [];
        foreach (self::manifest()['tools'] as $tool) {
            foreach ($tool['actions'] as $action) {
                $actions[] = $action['name'].' '.($action['handler'] ?? $action['procedure']);
            }
            $arguments = [...$arguments, ...array_keys($tool['argumentSchemas'])];
        }
        $this->assertDoesNotMatchRegularExpression('/approv|protect|share|preview|diff|remove|delete|password|checkConnection/i', implode("\n", $actions));
        $this->assertEqualsCanonicalizing([
            'project_id', 'task_id', 'request_id', 'target_id', 'connection_id', 'status', 'tail', 'limit', 'offset', 'before_id',
            'redeploy', 'service_kind', 'service_id', 'environment_id', 'label', 'set', 'unset',
        ], array_values(array_unique($arguments)));
        foreach (['vault', 'API_KEY', 'http', 'base_url'] as $forbidden) {
            $this->assertStringNotContainsStringIgnoringCase($forbidden, file_get_contents(__DIR__.'/../mcp-tools.json'));
        }
    }

    public function testTextFollowsTheDescriptionRules(): void
    {
        foreach (self::manifest()['tools'] as $tool) {
            $name = $tool['name'];
            $this->assertMatchesRegularExpression('/\Adeploy_[a-z]+\z/', $name);
            $this->assertLessThanOrEqual(32, strlen($name));
            $this->assertMatchesRegularExpression('/\ADeploy [a-z ]{1,57}\z/', $tool['title']);

            $description = $tool['description'];
            $sentences = preg_split('/(?<=\.) /', $description);
            $this->assertGreaterThanOrEqual(200, strlen($description), $name);
            $this->assertLessThanOrEqual(600, strlen($description), $name);
            $this->assertGreaterThanOrEqual(2, count($sentences), $name);
            $this->assertLessThanOrEqual(5, count($sentences), $name);
            $this->assertLessThan(250, strlen($sentences[0]), $name);
            $this->assertStringStartsWith('Deploy plugin: ', $description);
            $this->assertStringNotContainsString("\u{2014}", $description);
            $this->assertLessThanOrEqual(8, count($tool['actions']));
            foreach (self::TOOLS[$name] as [, , $words]) {
                $this->assertStringContainsString($words, $description, $name);
            }

            $used = [];
            foreach ($tool['actions'] as $action) {
                foreach (['required', 'optional'] as $need) {
                    foreach ($action['params'][$need] as $argument) {
                        $used[$argument][] = $action['name']." ($need)";
                    }
                }
            }
            $this->assertEqualsCanonicalizing(array_keys($used), array_keys($tool['argumentSchemas']), $name);
            $properties = ['action' => ['type' => 'string', 'enum' => array_column($tool['actions'], 'name'), 'description' => 'Action to run']];
            foreach ($tool['argumentSchemas'] as $argument => $schema) {
                $this->assertLessThanOrEqual(160, strlen($schema['description'] ?? ''), "$name $argument");
                // McpServer appends this text to every argument.
                $schema['description'] = trim(($schema['description'] ?? '').' Used by '.implode(', ', $used[$argument]).'.');
                $properties[$argument] = $schema;
            }
            $published = ['type' => 'object', 'properties' => $properties, 'required' => ['action', 'confirm']];
            $this->assertLessThan(4800, strlen(json_encode($published)), $name);
        }
    }

    private static function manifest(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../mcp-tools.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    private function assertParametersMatch(ReflectionMethod $method, array $params): void
    {
        $required = $optional = [];
        foreach ($method->getParameters() as $parameter) {
            if ($parameter->isDefaultValueAvailable()) {
                $optional[] = $parameter->getName();
            } else {
                $required[] = $parameter->getName();
            }
        }
        $this->assertEqualsCanonicalizing($required, $params['required'], $method->getName());
        $this->assertEqualsCanonicalizing($optional, $params['optional'], $method->getName());
    }
}
