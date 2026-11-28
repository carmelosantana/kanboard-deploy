<?php

namespace Kanboard\Plugin\Deploy\Api;

use Kanboard\Plugin\Deploy\Model\DeployProcedureModel;
use Pimple\Container;

final class DeployProcedure
{
    private readonly DeployProcedureModel $model;

    public function __construct(Container $container)
    {
        $this->model = new DeployProcedureModel($container);
    }

    public function deployTargetList($project_id): array
    {
        return $this->model->targets($project_id);
    }

    public function deployRequestList($project_id = null, $task_id = null, $status = null, $limit = 100): array
    {
        return $this->model->requests($project_id, $task_id, $status, $limit);
    }

    public function deployRequestGet($request_id): array
    {
        return $this->model->request($request_id);
    }

    public function deployLogRead($request_id, $tail = 100): string
    {
        return $this->model->log($request_id, $tail);
    }

    public function deployEnvKeys($target_id): array
    {
        return $this->model->envKeys($target_id);
    }

    public function deployRun($task_id, $target_id, $redeploy = false): array
    {
        return $this->model->run($task_id, $target_id, $redeploy);
    }

    public function deployEnvChange($task_id, $target_id, #[\SensitiveParameter] $set, $unset): array
    {
        return $this->model->env($task_id, $target_id, $set, $unset);
    }

    public function deployCancel($request_id): array
    {
        return $this->model->cancel($request_id);
    }

    public function deployWithdraw($request_id): array
    {
        return $this->model->withdraw($request_id);
    }
}
