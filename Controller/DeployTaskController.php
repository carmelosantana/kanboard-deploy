<?php

namespace Kanboard\Plugin\Deploy\Controller;

use Closure;
use JsonRPC\Exception\ResponseException;
use Kanboard\Core\Base;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\Deploy\Model\Access;
use Kanboard\Plugin\Deploy\Model\DeployProcedureModel;

final class DeployTaskController extends BaseDeployController
{
    private const SECTION_REFRESH_LIMIT = 5;
    private const LOG_LINES = 100;

    // The task hook already supplies the task. Use the template helper's Kanboard context.
    public static function sectionData(?Base $context = null, array $task = []): array
    {
        if ($context === null) {
            throw new AccessForbiddenException();
        }

        // Extend the existing request table render with log panels.
        $context->template->setTemplateOverride('Deploy:task/requests', 'Deploy:task/log');

        return (new self($context->container))->loadSection($task);
    }

    public function run(): void
    {
        $this->requirePost();
        $task = $this->getTask();
        $this->requireMember($task);

        $targetId = filter_var($this->request->getRawValue('target_id'), FILTER_VALIDATE_INT);
        $redeploy = match ($this->request->getRawValue('redeploy')) {
            null, '0' => false,
            '1' => true,
            default => null,
        };

        $this->writeAndRedirect((int) $task['id'], fn (DeployProcedureModel $procedure): array =>
            $procedure->run((int) $task['id'], $targetId, $redeploy),
        );
    }

    public function env(): void
    {
        $post = $this->request->isPost();
        if ($post) {
            $this->checkCSRFForm();
        } elseif ($this->request->getMethod() !== 'GET') {
            throw new AccessForbiddenException();
        }

        $task = $this->getTask();
        $taskId = (int) $task['id'];
        $targetId = $this->request->getIntegerParam('target_id');
        $access = new Access($this->container);
        if ($access->canRequest((int) $this->userSession->getId(), $taskId, $targetId) !== null) {
            throw new AccessForbiddenException();
        }
        $target = $this->deployTargets->getForProject((int) $task['project_id'], $targetId);
        if ($target === null) {
            throw new AccessForbiddenException();
        }

        $procedure = new DeployProcedureModel($this->container);
        $names = $unset = [];
        $error = null;
        if ($post) {
            $names = $this->request->getRawValue('set_name') ?? [];
            $unset = $this->request->getRawValue('unset') ?? [];
            try {
                $set = $this->envSet($names, $this->request->getRawValue('set_value') ?? []);
                $this->flashWriteResult($taskId, $procedure->env($taskId, $targetId, $set, $unset));
            } catch (ResponseException $exception) {
                $error = $exception;
            }

            if ($error?->getCode() !== -32602) {
                if ($error !== null) {
                    $this->flashProcedureError($error);
                }
                $this->redirectToTask($taskId);
                return;
            }
        }

        $keys = [];
        try {
            $keys = $procedure->envKeys($targetId);
        } catch (ResponseException $exception) {
            $error ??= $exception;
        }
        if ($error !== null) {
            $this->flashProcedureError($error);
        }

        $names = array_values(array_filter((array) $names, static fn (mixed $name): bool => is_string($name) && $name !== ''));
        $this->response->html($this->helper->layout->app('Deploy:task/env', [
            'title' => t('Change env'),
            'taskId' => $taskId,
            'targetId' => $targetId,
            'targetLabel' => $target['label'],
            'protected' => (bool) $target['protected'],
            'keys' => $keys,
            'setNames' => array_pad($names, 3, ''),
            'unsetNames' => array_filter((array) $unset, 'is_string'),
        ]));
    }

    private function envSet(mixed $names, #[\SensitiveParameter] mixed $values): ?array
    {
        if (!is_array($names) || !array_is_list($names) || !is_array($values)
            || !array_is_list($values) || count($names) !== count($values)) {
            return null;
        }

        $set = [];
        foreach ($names as $index => $name) {
            $value = $values[$index];
            if ($name === '' && $value === '') {
                continue;
            }
            if (!is_string($name) || array_key_exists($name, $set)) {
                return null;
            }
            $set[$name] = $value;
        }

        return $set;
    }

    public function cancel(): void
    {
        $this->changeRequest('cancel');
    }

    public function withdraw(): void
    {
        $this->changeRequest('withdraw');
    }

    public function log(): void
    {
        $this->response
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff');
        $requestId = $this->request->getIntegerParam('request_id');
        if ($this->request->getMethod() !== 'GET' || $requestId <= 0) {
            throw new AccessForbiddenException();
        }

        try {
            $tail = (new DeployProcedureModel($this->container))->log($requestId, self::LOG_LINES);
        } catch (ResponseException $exception) {
            $code = $exception->getCode();
            if ($code === -32001) {
                throw new AccessForbiddenException();
            }
            $reason = $exception->getData()['reason'] ?? null;
            $this->response->text($this->reasonMessage($code, $reason), $code === -32002 ? 503 : 500);
            return;
        }

        // Read the recorded status without competing with the live log for the shared refresh gate.
        $request = $this->db->table('deploy_requests')->columns('status')->eq('id', $requestId)->findOne();
        if ($request === null) {
            throw new AccessForbiddenException();
        }
        $this->response->withHeader('X-Deploy-Status', $request['status'])->text($tail);
    }

    private function loadSection(array $task): array
    {
        $taskId = (int) $task['id'];
        $projectId = (int) $task['project_id'];
        $userId = (int) $this->userSession->getId();
        $access = new Access($this->container);
        if ($userId <= 0 || ($denial = $access->canCancel($userId, $task)) === 'project') {
            return [];
        }

        $procedure = new DeployProcedureModel($this->container);
        try {
            $targets = $procedure->targets($projectId);
            $requests = $procedure->requests(null, $taskId, null, 20);
        } catch (ResponseException) {
            return [];
        }

        $canWrite = $denial === null;
        $showSetup = $targets === [] && $access->canManageTargets($userId, $projectId) === null;
        $showTargets = $canWrite && $targets !== [];
        if ($requests === [] && ! $showTargets && ! $showSetup) {
            return [];
        }

        $pendingRequestId = $canWrite ? (int) $this->flash->getMessage('deploy_pending_'.$taskId) : 0;
        $requestIds = array_column($requests, 'id');
        if ($pendingRequestId > 0) {
            $requestIds[] = $pendingRequestId;
        }
        // Procedure summaries omit expires_at. Read the deadline without following pending approvals.
        $expiredIds = $requestIds === [] ? [] : $this->db->table('deploy_requests')
            ->eq('task_id', $taskId)
            ->eq('project_id', $projectId)
            ->in('id', $requestIds)
            ->in('status', ['pending_approval', 'expired'])
            ->lte('expires_at', ($this->container['deployClock'])())
            ->findAllByColumn('id');
        $expired = array_fill_keys($expiredIds, true);

        $refreshes = 0;
        $logPanels = [];
        foreach ($requests as &$request) {
            if ($refreshes < self::SECTION_REFRESH_LIMIT && in_array($request['status'], ['queued', 'running'], true)) {
                ++$refreshes;
                try {
                    $request = $procedure->request($request['id']);
                } catch (ResponseException $exception) {
                    $this->logger->warning($exception::class);
                }
            }

            if (isset($expired[$request['id']])) {
                $request['status'] = 'expired';
            }
            if (in_array($request['status'], ['queued', 'running'], true)) {
                $logPanels[] = ['id' => $request['id'], 'status' => $request['status'], 'tail' => ''];
            } elseif (in_array($request['status'], ['done', 'error', 'cancelled'], true)) {
                try {
                    $tail = $procedure->log($request['id'], self::LOG_LINES);
                    if ($tail !== '') {
                        $logPanels[] = ['id' => $request['id'], 'status' => null, 'tail' => $tail];
                    }
                } catch (ResponseException $exception) {
                    $this->logger->warning($exception::class);
                }
            }
            $request['can_withdraw'] = $canWrite && $request['status'] === 'pending_approval'
                && $access->canWithdraw($userId, $request) === null;
        }
        unset($request);

        $userIds = array_unique(array_filter([
            ...array_column($requests, 'requested_by'),
            ...array_column($requests, 'approved_by'),
        ]));
        $users = $userIds === [] ? [] : $this->db->table('users')->columns('id', 'username')->in('id', $userIds)->findAll();

        return [
            'targets' => $targets,
            'targetLabels' => array_column($targets, 'label', 'id'),
            'requests' => $requests,
            'logPanels' => $logPanels,
            'usernames' => array_column($users, 'username', 'id'),
            'canWrite' => $canWrite,
            'showSetup' => $showSetup,
            'showTargets' => $showTargets,
            'pendingRequestId' => isset($expired[$pendingRequestId]) ? 0 : $pendingRequestId,
        ];
    }

    private function requirePost(): void
    {
        if (! $this->request->isPost()) {
            throw new AccessForbiddenException();
        }
        $this->checkCSRFForm();
    }

    private function requireMember(array $scope): void
    {
        if ((new Access($this->container))->canCancel((int) $this->userSession->getId(), $scope) !== null) {
            throw new AccessForbiddenException();
        }
    }

    private function changeRequest(string $action): void
    {
        $this->requirePost();
        $requestId = $this->request->getIntegerParam('request_id');
        $request = $this->db->table('deploy_requests')->columns('task_id', 'project_id')->eq('id', $requestId)->findOne();
        if ($request === null) {
            throw new AccessForbiddenException();
        }
        $this->requireMember($request);

        $taskId = (int) $request['task_id'];
        if ((int) $this->taskFinderModel->getProjectId($taskId) !== (int) $request['project_id']) {
            throw new AccessForbiddenException();
        }

        $this->writeAndRedirect($taskId, fn (DeployProcedureModel $procedure): array => $procedure->$action($requestId));
    }

    private function writeAndRedirect(int $taskId, Closure $write): void
    {
        try {
            $this->flashWriteResult($taskId, $write(new DeployProcedureModel($this->container)));
        } catch (ResponseException $exception) {
            $this->flashProcedureError($exception);
        }

        $this->redirectToTask($taskId);
    }

    private function flashWriteResult(int $taskId, array $result): void
    {
        if ($result['status'] === 'pending_approval') {
            $this->flash->setMessage('deploy_pending_'.$taskId, $result['request_id']);
        } else {
            $this->flash->success(t('Deploy request %s is %s.', $result['request_id'], $result['status']));
        }
    }

    private function redirectToTask(int $taskId): void
    {
        $this->response->redirect($this->helper->url->to('TaskViewController', 'show', ['task_id' => $taskId], 'deploy'));
    }
}
