<?php

namespace Kanboard\Plugin\Deploy\Backend\Dokploy;

use InvalidArgumentException;
use Kanboard\Plugin\Deploy\Backend\BackendException;
use Kanboard\Plugin\Deploy\Backend\BackendInterface;
use Kanboard\Plugin\Deploy\Backend\CheckResult;
use Kanboard\Plugin\Deploy\Backend\Run;
use Kanboard\Plugin\Deploy\Backend\Tree;

final class DokployBackend implements BackendInterface
{
    private ?array $projects = null;

    public function __construct(private readonly DokployClient $client)
    {
    }

    public function check(): CheckResult
    {
        $rawVersion = $this->client->get('settings.getDokployVersion');
        $version = is_string($rawVersion) && preg_match('/\Av?([0-9]+\.[0-9]+\.[0-9]+)\z/', $rawVersion, $matches)
            ? $matches[1]
            : null;

        $role = self::requiredString($this->client->get('user.get'), 'role');
        if (!in_array($role, ['owner', 'admin', 'member'], true)) {
            throw new BackendException('bad_response');
        }

        return new CheckResult($version, $role, count($this->projects()));
    }

    public function tree(): Tree
    {
        $entries = [];
        foreach ($this->projects() as $project) {
            $projectFields = [
                'remote_project_id' => $project['projectId'],
                'project_name' => self::requiredString($project, 'name'),
            ];
            $this->appendServices($entries, $projectFields, $project);

            foreach (self::responseList($project['environments'] ?? []) as $environment) {
                $environmentFields = [
                    'environment_id' => self::requiredString($environment, 'environmentId'),
                    'environment_name' => self::requiredString($environment, 'name'),
                ];
                $this->appendServices($entries, $projectFields + $environmentFields, $environment);
            }
        }

        return new Tree($entries);
    }

    public function deploy(array $target, string $token): void
    {
        $this->submit($target, 'deploy', $token);
    }

    public function redeploy(array $target, string $token): void
    {
        $this->submit($target, 'redeploy', $token);
    }

    public function findRun(array $target, string $token): ?Run
    {
        return $this->matchRun($target, 'title', $token);
    }

    public function run(string $id): ?Run
    {
        // The deployment history endpoints are scoped to a service.
        foreach ($this->tree()->entries as $target) {
            $run = $this->matchRun($target, 'deploymentId', $id);
            if ($run !== null) {
                return $run;
            }
        }

        return null;
    }

    public function log(string $runId, int $tail = 100): string
    {
        if ($tail < 1 || $tail > 1000) {
            throw new InvalidArgumentException('Log tail must be between 1 and 1000');
        }

        $log = $this->client->get('deployment.readLogs', ['deploymentId' => $runId, 'tail' => $tail]);
        if (!is_string($log)) {
            throw new BackendException('bad_response');
        }

        return $log;
    }

    private function projects(): array
    {
        if ($this->projects !== null) {
            return $this->projects;
        }

        $projects = self::responseList($this->client->get('project.all'));
        foreach ($projects as $project) {
            self::requiredString($project, 'projectId');
        }

        return $this->projects = $projects;
    }

    private function appendServices(array &$entries, array $fields, array $scope): void
    {
        foreach (['applications' => 'application', 'compose' => 'compose'] as $collection => $kind) {
            foreach (self::responseList($scope[$collection] ?? []) as $service) {
                $id = self::requiredString($service, $kind.'Id');
                $service['name'] ??= $service['appName'] ?? null;
                $entries[] = $fields + [
                    'environment_id' => self::optionalString($service['environmentId'] ?? $scope['environmentId'] ?? null) ?? '',
                    'environment_name' => self::optionalString($service['environmentName'] ?? $scope['environmentName'] ?? null) ?? '',
                    'service_kind' => $kind,
                    'service_id' => $id,
                    'service_name' => self::requiredString($service, 'name'),
                    'status' => self::optionalString($service[$kind.'Status'] ?? $service['status'] ?? null),
                ];
            }
        }
    }

    private function submit(array $target, string $action, string $token): void
    {
        $kind = self::targetKind($target);
        $this->client->post($kind.'.'.$action, [$kind.'Id' => $target['service_id'], 'title' => $token]);
    }

    private function matchRun(array $target, string $field, string $value): ?Run
    {
        $kind = self::targetKind($target);
        $procedure = $kind === 'application' ? 'deployment.all' : 'deployment.allByCompose';
        $rows = self::responseList($this->client->get($procedure, [$kind.'Id' => $target['service_id']]));

        foreach ($rows as $row) {
            $id = self::requiredString($row, 'deploymentId');
            $title = self::optionalString($row['title'] ?? null);
            if (($field === 'title' ? $title : $id) !== $value) {
                continue;
            }

            $status = self::requiredString($row, 'status');

            return new Run(
                $id,
                $title,
                in_array($status, ['running', 'done', 'error', 'cancelled'], true) ? $status : 'unknown',
                self::requiredString($row, 'createdAt'),
                self::optionalString($row['startedAt'] ?? null),
                self::optionalString($row['finishedAt'] ?? null),
            );
        }

        return null;
    }

    private static function targetKind(array $target): string
    {
        $kind = $target['service_kind'] ?? null;
        $id = $target['service_id'] ?? null;
        if (!in_array($kind, ['application', 'compose'], true) || !is_string($id) || $id === '') {
            throw new InvalidArgumentException('Invalid deploy target');
        }

        return $kind;
    }

    private static function responseList(#[\SensitiveParameter] mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new BackendException('bad_response');
        }

        return $value;
    }

    private static function requiredString(#[\SensitiveParameter] mixed $record, string $field): string
    {
        $value = is_array($record) ? ($record[$field] ?? null) : null;
        if (!is_string($value) || $value === '') {
            throw new BackendException('bad_response');
        }

        return $value;
    }

    private static function optionalString(#[\SensitiveParameter] mixed $value): ?string
    {
        if ($value !== null && !is_string($value)) {
            throw new BackendException('bad_response');
        }

        return $value;
    }
}
