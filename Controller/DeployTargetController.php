<?php

namespace Kanboard\Plugin\Deploy\Controller;

use DomainException;
use InvalidArgumentException;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\Deploy\Backend\BackendException;
use Kanboard\Plugin\Deploy\Model\Access;
use Kanboard\Plugin\Deploy\Model\ConnectionChecker;
use Kanboard\Plugin\Deploy\Model\KeyUnavailable;

final class DeployTargetController extends BaseDeployController
{
    public function index(): void
    {
        $projectId = $this->requireProjectManager();
        $this->renderTargets($projectId, $this->deployConnections->forProject($projectId));
    }

    public function services(): void
    {
        $projectId = $this->requirePost();
        $connectionId = $this->request->getIntegerParam('connection_id');
        $connections = array_column($this->deployConnections->forProject($projectId), null, 'id');
        if (!isset($connections[$connectionId])) {
            $this->notFound();
            return;
        }

        $tree = null;
        try {
            $tree = (new ConnectionChecker($this->container))->tree($connectionId);
            if ($tree === null) {
                $this->notFound();
                return;
            }
        } catch (KeyUnavailable) {
            $this->flash->failure($this->reasonMessage(0, 'key_unavailable'));
        } catch (BackendException $e) {
            $this->flash->failure($this->reasonMessage(0, $e->reason()));
        }

        $this->renderTargets($projectId, $connections, $connectionId, $tree?->entries ?? []);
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
            $this->flash->failure($this->reasonMessage(0, $e->getMessage()));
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

    private function renderTargets(int $projectId, array $connections, ?int $loadedConnectionId = null, array $entries = []): void
    {
        $services = [];
        foreach ($entries as $entry) {
            $services[$entry['service_kind']][$entry['service_id']][$entry['environment_id']] = $entry;
        }

        $targets = $this->deployTargets->forProject($projectId);
        foreach ($targets as &$target) {
            $entry = (int) $target['connection_id'] === $loadedConnectionId
                ? ($services[$target['service_kind']][$target['service_id']][$target['environment_id']] ?? null)
                : null;
            $target['service_name'] = $entry['service_name'] ?? t('Unavailable');
            $target['environment_name'] = $entry['environment_name'] ?? ($target['environment_id'] === '' ? '' : t('Unavailable'));
        }

        $this->response->html($this->helper->layout->project('Deploy:project/targets', [
            'title' => t('Deploy'),
            'project' => $this->getProject(),
            'connections' => $connections,
            'loadedConnectionId' => $loadedConnectionId,
            'entries' => $entries,
            'targets' => $targets,
            'canProtect' => $this->isAdmin(),
            'connectionStatusMessage' => fn (?string $status): string => match ($status) {
                null => t('Unchecked'),
                'ok' => '',
                default => $this->reasonMessage(0, $status),
            },
        ]));
    }

    private function requireProjectManager(): int
    {
        $projectId = $this->request->getIntegerParam('project_id');
        $actorId = (int) $this->userSession->getId();
        if ((new Access($this->container))->canManageTargets($actorId, $projectId) !== null) {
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
            $this->notFound();
            return null;
        }

        return $id;
    }

    private function notFound(): void
    {
        $this->response->html($this->helper->layout->app('app/notfound', ['title' => t('Page not found')]), 404);
    }

    private function redirectToTargets(int $projectId): void
    {
        $this->response->redirect($this->helper->url->to('DeployTargetController', 'index', [
            'plugin' => 'Deploy', 'project_id' => $projectId,
        ]));
    }
}
