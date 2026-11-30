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

    public function runById(array $target, string $id): ?Run
    {
        return $this->matchRun($target, 'deploymentId', $id);
    }

    public function cancel(array $target, ?string $runId): void
    {
        $kind = self::targetKind($target);
        $body = [$kind.'Id' => $target['service_id']];
        $this->client->post($kind.'.cleanQueues', $body);
        $this->client->post($kind.'.killBuild', $body);

        if ($runId === null || $this->runById($target, $runId)?->status !== 'running') {
            return;
        }

        try {
            $this->client->post('deployment.killProcess', ['deploymentId' => $runId]);
        } catch (BackendException $exception) {
            // Dokploy returns HTTP 400 if the process has already stopped.
            if ($exception->reason() !== 'http_error' || $exception->status() !== 400) {
                throw $exception;
            }
        }
    }

    public function env(array $target): string
    {
        $kind = self::targetKind($target);
        $response = $this->client->get($kind.'.one', [$kind.'Id' => $target['service_id']]);
        if (!is_array($response) || !array_key_exists('env', $response)) {
            throw new BackendException('bad_response');
        }

        return self::optionalString($response['env']) ?? '';
    }

    public function setEnv(array $target, #[\SensitiveParameter] string $env): void
    {
        $kind = self::targetKind($target);
        $body = [$kind.'Id' => $target['service_id'], 'env' => $env];
        if ($kind === 'application') {
            $body += ['buildArgs' => null, 'buildSecrets' => null, 'createEnvFile' => true];
        }

        $this->client->post($kind.'.saveEnvironment', $body);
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
            if (preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $id) !== 1) {
                throw new BackendException('bad_response');
            }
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
