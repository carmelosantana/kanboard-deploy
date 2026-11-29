<?php

namespace Kanboard\Plugin\Deploy\Controller;

use DomainException;
use JsonRPC\Exception\ResponseException;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\Deploy\Model\Access;
use Kanboard\Plugin\Deploy\Model\DeployProcedureModel;
use Kanboard\Plugin\Deploy\Model\EnvDiff;

final class DeployApprovalController extends BaseDeployController
{
    public function show(): void
    {
        $this->setApprovalHeaders();
        if ($this->request->getMethod() !== 'GET') {
            throw new AccessForbiddenException();
        }

        $this->renderApproval(...$this->approvalContext());
    }

    public function diff(): void
    {
        $this->setApprovalHeaders();
        [$request, $denial] = $this->requirePost($this->approvalContext(...));
        $this->renderApproval($request, $denial, true);
    }

    public function approve(): void
    {
        $this->setApprovalHeaders();
        [$request, $denial] = $this->requirePost($this->approvalContext(...));
        if ($denial !== null) {
            $this->renderApproval($request, $denial);
            return;
        }

        $requestId = (int) $request['id'];
        $password = $this->request->getRawValue('password') ?? '';
        $otp = $this->request->getRawValue('otp');
        if (!is_string($password) || ($otp !== null && !is_string($otp))) {
            $this->flash->failure($this->reasonMessage(-32602, null));
            $this->renderApproval($request, $denial);
            return;
        }

        try {
            $result = $this->deployApprovals->approve($requestId, (int) $this->userSession->getId(), $password, $otp);
        } catch (DomainException $exception) {
            $this->flash->failure($this->reasonMessage($exception->getCode(), $exception->getMessage()));
            $this->renderApproval(...$this->approvalContext());
            return;
        }

        $this->flash->success(t('Deploy request %s is %s.', $requestId, $result['status']));
        $this->response->redirect($this->helper->url->to('TaskViewController', 'show', [
            'task_id' => (int) $request['task_id'],
        ], 'deploy'));
    }

    private function setApprovalHeaders(): void
    {
        $this->response
            ->withHeader('Cache-Control', 'no-store')
            ->withXframe()
            ->withContentSecurityPolicy(['frame-ancestors' => "'none'"] + $this->container['cspRules']);
    }

    /** @return array{?array, ?string} */
    private function approvalContext(): array
    {
        $request = $this->deployRequests->getById($this->request->getIntegerParam('request_id'));
        $userId = (int) $this->userSession->getId();
        $denial = $request === null ? 'project' : (new Access($this->container))->canApprove($userId, $request);

        return [$request, $denial];
    }

    private function renderApproval(
        #[\SensitiveParameter] ?array $request,
        ?string $denial,
        bool $preview = false,
    ): void {
        $requestId = (int) ($request['id'] ?? 0);
        $status = $request['status'] ?? null;
        if ($status === 'pending_approval' && (int) $request['expires_at'] <= ($this->container['deployClock'])()) {
            $status = 'expired';
        }

        $pending = $status === 'pending_approval';
        $title = match (true) {
            $denial === 'project' => t('Deploy approval'),
            $pending => t('Approve deploy request %s', $requestId),
            default => t('Request %s is %s', $requestId, $status),
        };
        $page = [
            'title' => $title,
            'requestId' => $requestId,
            'refusal' => $denial === null ? null : $this->reasonMessage(-32001, $denial),
            'canApprove' => false,
            'needsOtp' => false,
            'showPasswordHint' => false,
            'details' => null,
        ];

        if ($denial === null) {
            $target = $this->deployTargets->getForProject((int) $request['project_id'], (int) $request['target_id']);
            $requester = $this->userModel->getById((int) $request['requested_by']);
            $page['details'] = [
                'taskId' => (int) $request['task_id'],
                'target' => $target['label'] ?? '#'.$request['target_id'],
                'service' => $target === null ? null : $target['service_kind'].' '.$target['service_id'],
                'action' => $request['action'],
                'requester' => $requester['username'] ?? '#'.$request['requested_by'],
                'createdAt' => (int) $request['created_at'],
                'expiresAt' => $request['expires_at'] === null ? null : (int) $request['expires_at'],
                'showDiff' => $pending && $request['action'] === 'env',
            ];
            if ($pending) {
                $user = $this->userModel->getById((int) $this->userSession->getId());
                $page['canApprove'] = !empty($user['password']);
                $page['needsOtp'] = !empty($user['twofactor_activated']);
                $page['showPasswordHint'] = !$page['canApprove'];
            }
            if ($page['details']['showDiff']) {
                $envKeys = json_decode($request['env_keys'] ?? '[]', true);
                $page['details']['operations'] = is_array($envKeys)
                    ? array_map(static fn (array $change): string => $change['op'], $envKeys)
                    : [];
                $page['details']['preview'] = $preview;
                $page['details']['diff'] = $preview && is_array($envKeys) ? $this->readMaskedDiff($requestId, $envKeys) : null;
            }
        }

        $this->response->html($this->helper->layout->app('Deploy:approval/show', $page), $denial === 'project' ? 403 : 200);
    }

    /** @return list<string>|null */
    private function readMaskedDiff(int $requestId, #[\SensitiveParameter] array $envKeys): ?array
    {
        try {
            return EnvDiff::maskedKeys((new DeployProcedureModel($this->container))->currentEnv($requestId), $envKeys);
        } catch (ResponseException) {
            return null;
        }
    }
}
