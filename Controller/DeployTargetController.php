<?php

namespace Kanboard\Plugin\Deploy\Controller;

use DomainException;
use InvalidArgumentException;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Deploy\Backend\BackendException;
use Kanboard\Plugin\Deploy\Model\Access;
use Kanboard\Plugin\Deploy\Model\ConnectionChecker;
use Kanboard\Plugin\Deploy\Model\KeyUnavailable;

final class DeployTargetController extends BaseDeployController
{
    private const ADD_REASON_MESSAGES = [
        'connection_not_shared' => 'That connection is not shared with this project.',
        'service_not_found' => 'That service is no longer available on this connection.',
        'target_exists' => 'This service is already a target in this project.',
        'insert_failed' => 'The target could not be added. Try again.',
    ];

    public function index(): void
    {
        $projectId = $this->requireProjectManager();
        $project = $this->getProject();
        $checker = new ConnectionChecker($this->container);
        $connections = [];
        $services = [];
        foreach ($this->deployConnections->forProject($projectId) as $connection) {
            $id = (int) $connection['id'];
            try {
                $check = $checker->check($id, true);
            } catch (InvalidArgumentException) {
                // The connection was removed after the share lookup.
                continue;
            }
            $entries = $check['tree']?->entries ?? [];
            $connections[] = ['id' => $id, 'name' => $connection['name'], 'status' => $check['status'], 'entries' => $entries];
            foreach ($entries as $entry) {
                $services[$id][$entry['service_kind']][$entry['service_id']][$entry['environment_id']] = $entry;
            }
        }

        $targets = $this->deployTargets->forProject($projectId);
        foreach ($targets as &$target) {
            $entry = $services[$target['connection_id']][$target['service_kind']][$target['service_id']][$target['environment_id']] ?? null;
            $target['service_name'] = $entry['service_name'] ?? t('Unavailable');
            $target['environment_name'] = $entry['environment_name'] ?? t('Unavailable');
        }

        $this->response->html($this->helper->layout->project('Deploy:project/targets', [
            'title' => t('Deploy'),
            'project' => $project,
            'connections' => $connections,
            'targets' => $targets,
            'canProtect' => $this->isAdmin(),
        ]));
    }

    public function add(): void
    {
        $projectId = $this->requirePost();
        $connectionId = filter_var($this->request->getRawValue('connection_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $selection = $this->request->getRawValue('selection');
        $service = is_string($selection) ? json_decode($selection) : null;
        $label = $this->request->getRawValue('label');

        try {
            if ($connectionId === false || !is_array($service) || count($service) !== 3
                || count(array_filter($service, 'is_string')) !== 3 || !is_string($label)) {
                throw new InvalidArgumentException();
            }
            [$kind, $serviceId, $environmentId] = $service;
            $this->deployTargets->add(
                $projectId, $connectionId, $kind, $serviceId, $environmentId, $label, (int) $this->userSession->getId(),
            );
            $this->flash->success(t('Target added.'));
        } catch (InvalidArgumentException) {
            $this->flash->failure($this->reasonMessage(-32602, null));
        } catch (DomainException $e) {
            $reason = $e->getMessage();
            $this->flash->failure(self::ADD_REASON_MESSAGES[$reason] ?? $this->reasonMessage(0, $reason));
        } catch (KeyUnavailable) {
            $this->flash->failure($this->reasonMessage(0, 'key_unavailable'));
        } catch (BackendException $e) {
            $this->flash->failure($this->reasonMessage(0, $e->reason()));
        }

        $this->redirectToTargets($projectId);
    }

    public function remove(): void
    {
        $projectId = $this->requirePost();
        $targetId = $this->targetId($projectId);
        if ($targetId === null) {
            return;
        }
        try {
            $this->deployTargets->remove($targetId);
            $this->flash->success(t('Target removed.'));
        } catch (DomainException $e) {
            $this->flash->failure($this->reasonMessage(0, $e->getMessage()));
        }

        $this->redirectToTargets($projectId);
    }

    public function protect(): void
    {
        $projectId = $this->requirePost();
        $targetId = $this->targetId($projectId);
        if ($targetId === null) {
            return;
        }
        $protected = $this->request->getRawValue('protected');

        if (!$this->isAdmin()) {
            $this->flash->failure($this->reasonMessage(0, 'role'));
        } elseif (!in_array($protected, ['0', '1'], true)) {
            $this->flash->failure($this->reasonMessage(-32602, null));
        } else {
            try {
                $this->deployTargets->setProtected($targetId, $protected === '1', (int) $this->userSession->getId());
                $this->flash->success(t('Target protection updated.'));
            } catch (DomainException $e) {
                $reason = $e->getMessage() === 'admin_only' ? 'role' : $e->getMessage();
                $this->flash->failure($this->reasonMessage(0, $reason));
            }
        }

        $this->redirectToTargets($projectId);
    }

    private function requireProjectManager(): int
    {
        $projectId = $this->request->getIntegerParam('project_id');
        $actorId = (int) $this->userSession->getId();
        if (!$this->isAdmin() && $this->projectUserRoleModel->getUserRole($projectId, $actorId) !== Role::PROJECT_MANAGER) {
            throw new AccessForbiddenException();
        }

        return $projectId;
    }

    private function requirePost(): int
    {
        $projectId = $this->requireProjectManager();
        if (!$this->request->isPost()) {
            throw new AccessForbiddenException();
        }
        $this->checkCSRFForm();

        return $projectId;
    }

    private function isAdmin(): bool
    {
        return (new Access($this->container))->isAppAdmin((int) $this->userSession->getId());
    }

    private function targetId(int $projectId): ?int
    {
        $id = $this->request->getIntegerParam('target_id');
        if ($this->deployTargets->getForProject($projectId, $id) === null) {
            $this->response->html($this->helper->layout->app('app/notfound', ['title' => t('Page not found')]), 404);
            return null;
        }

        return $id;
    }

    private function redirectToTargets(int $projectId): void
    {
        $this->response->redirect($this->helper->url->to('DeployTargetController', 'index', [
            'plugin' => 'Deploy', 'project_id' => $projectId,
        ]));
    }
}
