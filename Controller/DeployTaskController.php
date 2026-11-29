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

    // The task hook already supplies the task. Use the template helper's Kanboard context.
    public static function sectionData(?Base $context = null, array $task = []): array
    {
        if ($context === null) {
            throw new AccessForbiddenException();
        }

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

    public function cancel(): void
    {
        $this->changeRequest('cancel');
    }

    public function withdraw(): void
    {
        $this->changeRequest('withdraw');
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
            $result = $write(new DeployProcedureModel($this->container));
            if ($result['status'] === 'pending_approval') {
                $this->flash->setMessage('deploy_pending_'.$taskId, $result['request_id']);
            } else {
                $this->flash->success(t('Deploy request %s is %s.', $result['request_id'], $result['status']));
            }
        } catch (ResponseException $exception) {
            $this->flashProcedureError($exception);
        }

        $this->response->redirect($this->helper->url->to('TaskViewController', 'show', ['task_id' => $taskId], 'deploy'));
    }
}
