<?php

use Kanboard\Plugin\Deploy\Api\DeployProcedure;
use KanboardTests\units\Base;

class McpContractTest extends Base
{
    /** Release zips leave docs/ out, so a manifest there never reaches an installed plugin. */
    public function testManifestShipsInThePluginRoot(): void
    {
        $this->assertFileExists(__DIR__.'/../mcp-tools.json');
        $this->assertFileDoesNotExist(__DIR__.'/../docs/mcp-tools.json');
    }

    public function testManifestMatchesDeployProcedures(): void
    {
        $path = __DIR__.'/../mcp-tools.json';
        $this->assertFileExists($path);
        $json = file_get_contents($path);
        foreach (['vault://', 'API_KEY', 'http'] as $forbidden) {
            $this->assertStringNotContainsStringIgnoringCase($forbidden, $json);
        }

        $manifest = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        $metadata = json_decode(file_get_contents(__DIR__.'/../plugin.json'), false, 512, JSON_THROW_ON_ERROR);
        $this->assertIsObject($manifest);
        $this->assertSame('Deploy', $manifest->plugin);
        $this->assertSame($metadata->version, $manifest->version);

        $expectedTools = [
            'deploy_read' => [
                'description' => 'Read Deploy targets, requests, one request (its status refreshes at most every 15 seconds), a request\'s log, or a target\'s env key names. Env values are never returned.',
                'annotations' => ['readOnlyHint' => true],
                'actions' => [
                    'targets' => 'deployTargetList',
                    'requests' => 'deployRequestList',
                    'request' => 'deployRequestGet',
                    'log' => 'deployLogRead',
                    'env_keys' => 'deployEnvKeys',
                ],
            ],
            'deploy_write' => [
                'description' => 'Deploy or redeploy a target, change its env vars, cancel a run, or withdraw your own pending request. On a protected target the call returns status pending_approval with an approve_url: a human project manager or admin approves it in Kanboard, and an agent can never approve. Env values you send are never returned.',
                'annotations' => ['destructiveHint' => false, 'idempotentHint' => false],
                'actions' => [
                    'run' => 'deployRun',
                    'env' => 'deployEnvChange',
                    'cancel' => 'deployCancel',
                    'withdraw' => 'deployWithdraw',
                ],
            ],
        ];

        $errorCodes = $this->assertErrorMap($manifest->errors);
        $this->assertIsArray($manifest->tools);
        $this->assertSameListItems(array_keys($expectedTools), array_column($manifest->tools, 'name'));

        $procedure = new ReflectionClass(DeployProcedure::class);
        $mappedMethods = [];
        foreach ($manifest->tools as $tool) {
            $this->assertIsObject($tool);
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9_.-]{1,128}$/D', $tool->name);
            $this->assertFalse(property_exists($tool, 'profiles'), $tool->name);
            $this->assertNonDestructive($tool);
            $expectedTool = $expectedTools[$tool->name];
            $this->assertSame($expectedTool['description'], $tool->description);
            $this->assertIsObject($tool->annotations);
            $annotations = get_object_vars($tool->annotations);
            ksort($annotations);
            $this->assertSame($expectedTool['annotations'], $annotations);

            $this->assertIsArray($tool->actions);
            $this->assertSameListItems(array_keys($expectedTool['actions']), array_column($tool->actions, 'name'));
            foreach ($tool->actions as $action) {
                $this->assertIsObject($action);
                $this->assertNonDestructive($action);
                // Match the provider's action name check across snake_case and camelCase.
                $actionName = preg_replace('/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', '_', $action->name);
                $this->assertDoesNotMatchRegularExpression('/(?:^|_)(?:delete|remove|purge|clear|destroy|drop)(?:$|_)/i', $actionName);
                $this->assertDoesNotMatchRegularExpression('/^(?:delete|remove)/i', $action->procedure);
                $this->assertSame($expectedTool['actions'][$action->name], $action->procedure);
                $this->assertSame($errorCodes, $action->errors);
                foreach ($action->errors as $code) {
                    $this->assertObjectHasProperty((string) $code, $manifest->errors);
                }
                $this->assertParametersMatch($procedure->getMethod($action->procedure), $action->params);
                $mappedMethods[] = $action->procedure;
            }
        }

        $publicMethods = [];
        foreach ($procedure->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (!$method->isConstructor()) {
                $publicMethods[] = $method->getName();
            }
        }
        $this->assertSameListItems($publicMethods, $mappedMethods);
    }

    private function assertNonDestructive(object $declaration): void
    {
        $this->assertFalse(property_exists($declaration, 'destructive'), $declaration->name);
        $this->assertFalse($declaration->destructiveHint ?? false, $declaration->name);
        $this->assertFalse($declaration->annotations->destructiveHint ?? false, $declaration->name);
    }

    private function assertParametersMatch(ReflectionMethod $method, mixed $params): void
    {
        $this->assertIsObject($params);
        $required = [];
        $optional = [];
        foreach ($method->getParameters() as $parameter) {
            if ($parameter->isDefaultValueAvailable()) {
                $optional[] = $parameter->getName();
            } else {
                $required[] = $parameter->getName();
            }
        }

        $this->assertSameListItems($required, $params->required, $method->getName().' required params');
        $this->assertSameListItems($optional, $params->optional, $method->getName().' optional params');
        $this->assertSame([], array_intersect($params->required, $params->optional));
        $this->assertNotContains('action', [...$params->required, ...$params->optional]);
    }

    private function assertErrorMap(mixed $errors): array
    {
        $expected = [
            -32001 => ['data' => ['reason'], 'message' => 'not_permitted'],
            -32002 => ['data' => ['reason'], 'message' => 'backend_unavailable'],
            -32003 => ['data' => ['reason'], 'message' => 'conflict'],
            -32602 => ['data' => [], 'message' => 'invalid_params'],
        ];

        $this->assertIsObject($errors);
        $this->assertSameListItems(array_keys($expected), array_keys(get_object_vars($errors)));
        foreach ($expected as $code => $expectedError) {
            $this->assertIsObject($errors->{$code});
            $error = get_object_vars($errors->{$code});
            ksort($error);
            $this->assertSame($expectedError, $error);
        }

        return array_keys($expected);
    }

    private function assertSameListItems(array $expected, mixed $actual, string $message = ''): void
    {
        $this->assertIsArray($actual, $message);
        sort($expected, SORT_STRING);
        sort($actual, SORT_STRING);
        $this->assertSame($expected, $actual, $message);
    }
}
