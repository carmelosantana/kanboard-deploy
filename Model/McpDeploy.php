<?php

namespace Kanboard\Plugin\Deploy\Model;

use Closure;
use DomainException;
use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use JsonRPC\Exception\ResponseException;
use Kanboard\Plugin\Deploy\Backend\BackendException;
use Kanboard\Plugin\Deploy\Controller\BaseDeployController;
use Pimple\Container;

/**
 * The local handlers behind mcp-tools.json. Each one applies the rule of the page it stands in for, on every call.
 * None approves a request, and none returns or changes a connection's URL, key or Vault reference.
 */
final class McpDeploy
{
    private const DEFAULT_LIMIT = 25;
    private const MAX_LIMIT = 100;
    private const NAME_LENGTH = 200;
    /** Names a person has to enter in Kanboard, so the value never passes through a transcript. */
    private const CREDENTIAL_NAME = '/KEY|TOKEN|SECRET|PASS|PWD|CREDENTIAL|PRIVATE|DSN/i';
    /** A URL carrying a login: scheme://user@host or scheme://user:password@host. */
    private const URL_LOGIN = '~://(?:[^/?#\s]*|[^/?#\s:]*:\S*)@~';

    private readonly Access $access;
    private readonly DeployProcedureModel $procedures;

    public function __construct(private readonly Container $container)
    {
        $this->access = new Access($container);
        $this->procedures = new DeployProcedureModel($container);
    }

    /** @return array<string, Closure(array): array> */
    public function handlers(): array
    {
        return array_map(
            fn (Closure $handler): Closure => fn (#[\SensitiveParameter] array $args): array => $this->explain($handler, $args),
            [
                'listTargets' => $this->targets(...),
                'listRequests' => $this->requests(...),
                'listConnections' => $this->connections(...),
                'listServices' => $this->services(...),
                'addTarget' => $this->addTarget(...),
                'changeEnv' => $this->changeEnv(...),
            ],
        );
    }

    private function targets(array $args): array
    {
        return $this->page('targets', $this->procedures->targets($args['project_id']), $args);
    }

    private function requests(array $args): array
    {
        $projectId = $args['project_id'] ?? null;
        $taskId = $args['task_id'] ?? null;
        if (($projectId === null) === ($taskId === null)) {
            throw new InvalidArgumentException('Give project_id or task_id, not both.');
        }
        $limit = $this->limit($args);
        $rows = $this->procedures->requests($projectId, $taskId, $args['status'] ?? null, $limit + 1, $args['before_id'] ?? null);
        $requests = array_slice($rows, 0, $limit);

        return ['requests' => $requests, 'next_before_id' => count($rows) > $limit ? end($requests)['id'] : null];
    }

    private function connections(array $args): array
    {
        $this->requireManager($args['project_id']);

        return $this->page('connections', array_map(static fn (array $connection): array => [
            'id' => (int) $connection['id'],
            'name' => $connection['name'],
            'last_check_status' => $connection['last_check_status'],
        ], $this->container['deployConnections']->forProject($args['project_id'])), $args);
    }

    private function services(array $args): array
    {
        $this->requireManager($args['project_id']);
        if ($this->container['deployConnections']->getForProject($args['project_id'], $args['connection_id']) === null) {
            throw new DomainException('connection_not_shared');
        }
        $entries = (new ConnectionChecker($this->container))->tree($args['connection_id'])->entries ?? [];
        $name = static fn (string $value): string => mb_substr($value, 0, self::NAME_LENGTH, 'UTF-8');

        return $this->page('services', array_map(static fn (array $entry): array => [
            'service_kind' => $entry['service_kind'],
            'service_id' => $name($entry['service_id']),
            'service_name' => $name($entry['service_name']),
            'environment_id' => $name($entry['environment_id']),
            'environment_name' => $name($entry['environment_name']),
            'project_name' => $name($entry['project_name']),
        ], $entries), $args);
    }

    private function addTarget(array $args): array
    {
        $projectId = $args['project_id'];
        $userId = $this->requireManager($projectId);
        $targetId = $this->container['deployTargets']->add(
            $projectId, $args['connection_id'], $args['service_kind'], $args['service_id'], $args['environment_id'],
            $args['label'], $userId, protected: true,
        );

        return [
            'target_id' => $targetId,
            'protected' => true,
            'targets_url' => (new TaskNotes($this->container))->pageUrl('DeployTargetController', 'index', ['project_id' => $projectId]),
        ];
    }

    private function changeEnv(#[\SensitiveParameter] array $args): array
    {
        $denial = $this->access->canRequest($this->userId(), $args['task_id'], $args['target_id']);
        if ($denial !== null) {
            throw new DomainException($denial);
        }

        $set = [];
        foreach ($args['set'] ?? [] as $entry) {
            [$name, $value] = explode('=', $entry, 2) + [1 => null];
            if ($value === null) {
                throw new InvalidArgumentException('Each entry in set must be NAME=value.');
            }
            if (preg_match(self::CREDENTIAL_NAME, $name) || preg_match(self::URL_LOGIN, $value)) {
                $this->refuseCredential($name, $args);
            }
            if (array_key_exists($name, $set)) {
                throw new InvalidArgumentException('Each name can appear only once in set.');
            }
            $set[$name] = $value;
        }
        foreach ($args['unset'] ?? [] as $name) {
            if (preg_match(self::CREDENTIAL_NAME, $name)) {
                $this->refuseCredential($name, $args);
            }
        }

        try {
            return $this->procedures->env($args['task_id'], $args['target_id'], $set, $args['unset'] ?? []);
        } catch (ResponseException $e) {
            if ($e->getCode() !== -32602) {
                throw $e;
            }
            throw new InvalidArgumentException('Names are letters, digits and underscores. Values are one line of at most 32 KB. '
                .'Give at least one name in set or unset, 100 at most, and none in both.');
        }
    }

    private function refuseCredential(string $name, #[\SensitiveParameter] array $args): never
    {
        $url = (new TaskNotes($this->container))->pageUrl('DeployTaskController', 'env', [
            'task_id' => $args['task_id'], 'target_id' => $args['target_id'],
        ]);
        throw new InvalidArgumentException(
            mb_substr($name, 0, 128, 'UTF-8').' looks like a credential, so nothing was changed. A person changes it '
            .($url === null ? 'with Change env in the Deploy section of task '.$args['task_id'].'.' : "at $url"),
        );
    }

    /** One page of a list that is already in memory. */
    private function page(string $name, array $items, array $args): array
    {
        $limit = $this->limit($args);
        $offset = $args['offset'] ?? 0;
        if ($offset < 0) {
            throw new InvalidArgumentException('offset must be 0 or more, with a limit from 1 to '.self::MAX_LIMIT.'.');
        }
        $next = $offset + $limit;

        return [$name => array_slice($items, $offset, $limit), 'next_offset' => $next < count($items) ? $next : null];
    }

    private function limit(array $args): int
    {
        $limit = $args['limit'] ?? self::DEFAULT_LIMIT;
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException('limit must be from 1 to '.self::MAX_LIMIT.'.');
        }

        return $limit;
    }

    private function userId(): int
    {
        $userId = (int) $this->container['userSession']->getId();
        if ($userId <= 0) {
            throw new AccessDeniedException();
        }

        return $userId;
    }

    private function requireManager(int $projectId): int
    {
        $userId = $this->userId();
        $denial = $this->access->canManageTargets($userId, $projectId);
        if ($denial !== null) {
            throw new DomainException($denial);
        }

        return $userId;
    }

    /** Turns the plugin's reason codes into the two exceptions whose meaning reaches an MCP caller. */
    private function explain(Closure $handler, #[\SensitiveParameter] array $args): array
    {
        try {
            return $handler($args);
        } catch (DomainException $e) {
            $reason = $e->getMessage();
        } catch (KeyUnavailable) {
            $reason = 'key_unavailable';
        } catch (BackendException $e) {
            $reason = $e->reason();
        } catch (ResponseException $e) {
            $reason = $e->getData()['reason'] ?? null;
            if ($reason === null) {
                throw $e;
            }
        }
        if (in_array($reason, ['role', 'project'], true)) {
            throw new AccessDeniedException();
        }

        throw new InvalidArgumentException($reason.': '.(BaseDeployController::REASON_MESSAGES[$reason] ?? 'The call failed.'));
    }
}
