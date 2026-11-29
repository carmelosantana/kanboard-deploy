<?php

namespace Kanboard\Plugin\Deploy\Controller;

use DomainException;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\Deploy\Model\Access;
use Kanboard\Plugin\Deploy\Model\EnvDiff;
use Throwable;

final class DeployApprovalController extends BaseDeployController
{
    public function show(): void
    {
        $this->setApprovalHeaders();
        if ($this->request->getMethod() !== 'GET') {
            throw new AccessForbiddenException();
        }

        $this->renderApproval($this->getDeployRequest());
    }

    public function approve(): void
    {
        $this->setApprovalHeaders();
        if (!$this->request->isPost()) {
            throw new AccessForbiddenException();
        }
        $this->checkCSRFForm();

        $request = $this->getDeployRequest();
        $userId = (int) $this->userSession->getId();
        if ($request === null || (new Access($this->container))->canApprove($userId, $request) !== null) {
            $this->renderApproval($request);
            return;
        }

        $requestId = (int) $request['id'];
        $password = $this->request->getRawValue('password') ?? '';
        $otp = $this->request->getRawValue('otp');
        if (!is_string($password) || ($otp !== null && !is_string($otp))) {
            $this->flash->failure($this->reasonMessage(-32602, null));
            $this->renderApproval($request);
            return;
        }

        try {
            $result = $this->deployApprovals->approve($requestId, $userId, $password, $otp);
        } catch (DomainException $exception) {
            $this->flash->failure($this->reasonMessage($exception->getCode(), $exception->getMessage()));
            $this->renderApproval($this->getDeployRequest());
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

    private function getDeployRequest(): ?array
    {
        return $this->deployRequests->getById($this->request->getIntegerParam('request_id'));
    }

    private function renderApproval(#[\SensitiveParameter] ?array $request): void
    {
        $userId = (int) $this->userSession->getId();
        $denial = $request === null ? 'project' : (new Access($this->container))->canApprove($userId, $request);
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
                $user = $this->userModel->getById($userId);
                $page['canApprove'] = !empty($user['password']);
                $page['needsOtp'] = !empty($user['twofactor_activated']);
                $page['showPasswordHint'] = !$page['canApprove'];
            }
            if ($page['details']['showDiff']) {
                $page['details']['diff'] = $this->readMaskedDiff($target, $request['env_keys']);
            }
        }

        $this->response->html($this->helper->layout->app('Deploy:approval/show', $page), $denial === 'project' ? 403 : 200);
    }

    /** @return list<string>|null */
    private function readMaskedDiff(?array $target, #[\SensitiveParameter] ?string $envKeys): ?array
    {
        if ($target === null) {
            return null;
        }

        try {
            $connection = $this->deployConnections->getById((int) $target['connection_id']);
            if ($connection === null || $connection['last_check_status'] === 'version_too_old') {
                return null;
            }

            $key = $this->deployKeySource->key($connection['vault_ref'], 'deploy:target');
            $backend = $this->deployBackends->get($connection['backend'], $connection, $key);
            return EnvDiff::maskedKeys($backend->env($target), json_decode($envKeys ?? '[]', true, flags: JSON_THROW_ON_ERROR));
        } catch (Throwable $exception) {
            $this->logger->warning($exception::class);
            return null;
        }
    }
}
