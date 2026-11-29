<?php

namespace Kanboard\Plugin\Deploy\Controller;

use DomainException;
use InvalidArgumentException;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\Deploy\Model\Access;
use Kanboard\Plugin\Deploy\Model\ConnectionChecker;
use Kanboard\Plugin\Deploy\Model\SetupChecks;

final class DeploySettingsController extends BaseDeployController
{
    public function index(): void
    {
        $this->requireAdmin();
        $this->renderSettings();
    }

    public function save(): void
    {
        $actorId = $this->requirePost($this->requireAdmin(...));
        try {
            $this->deployConnections->create($this->request->getRawFormValues(), $actorId);
        } catch (InvalidArgumentException | DomainException) {
            $this->flash->failure($this->reasonMessage(-32602, null));
            $this->renderSettings();
            return;
        }

        $this->flash->success(t('Connection added.'));
        $this->redirectToSettings();
    }

    public function check(): void
    {
        $this->requirePost($this->requireAdmin(...));
        try {
            $status = (new ConnectionChecker($this->container))->check($this->connectionId())['status'];
            $message = match ($status) {
                'ok' => e('Connection check passed.'),
                'warn_owner_key' => e('This connection uses an owner or admin key. Use a Dokploy member key with access only to the services you deploy.'),
                'rate_limited' => $this->reasonMessage(-32002, $status).' '.e('Dokploy rate-limited the connection check (HTTP 429).'),
                default => $this->reasonMessage(-32002, $status),
            };
        } catch (InvalidArgumentException) {
            $status = null;
            $message = $this->reasonMessage(-32602, null);
        }

        $ok = $status === 'ok';
        if ($this->request->getStringParam('format') === 'json') {
            $this->response->json(['ok' => $ok, 'message' => $message]);
            return;
        }

        if ($ok) {
            $this->flash->success($message);
        } else {
            $this->flash->failure($message);
        }
        $this->redirectToSettings();
    }

    public function share(): void
    {
        $this->changeShare(true);
    }

    public function unshare(): void
    {
        $this->changeShare(false);
    }

    public function confirmRemove(): void
    {
        $this->requireAdmin();
        try {
            $connection = $this->deployConnections->getById($this->connectionId());
        } catch (InvalidArgumentException) {
            $connection = null;
        }

        if ($connection === null) {
            $this->notFound();
            return;
        }

        $this->response->html($this->template->render('Deploy:config/remove_confirm', [
            'connectionId' => (int) $connection['id'],
            'name' => $connection['name'],
        ]));
    }

    public function remove(): void
    {
        $this->requirePost($this->requireAdmin(...));
        if ($this->request->getRawValue('confirmed') !== '1') {
            throw new AccessForbiddenException();
        }

        try {
            $projects = $this->deployConnections->removeIfUnused($this->connectionId());
            if ($projects === []) {
                $this->flash->success(t('Connection removed.'));
            } else {
                $this->flash->failure(t('Remove the targets in these projects first: %s.', implode(', ', $projects)));
            }
        } catch (InvalidArgumentException) {
            $this->flash->failure($this->reasonMessage(-32602, null));
        }

        $this->redirectToSettings();
    }

    private function changeShare(bool $share): void
    {
        $this->requirePost($this->requireAdmin(...));
        try {
            $connectionId = $this->connectionId();
            $projectId = $this->positiveId($this->request->getRawValue('project_id'));
            if ($share) {
                $this->deployConnections->share($connectionId, $projectId);
                $this->flash->success(t('Connection shared.'));
            } else {
                $this->deployConnections->unshare($connectionId, $projectId);
                $this->flash->success(t('Connection unshared.'));
            }
        } catch (InvalidArgumentException | DomainException) {
            $this->flash->failure($this->reasonMessage(-32602, null));
        }

        $this->redirectToSettings();
    }

    private function requireAdmin(): int
    {
        $userId = (int) $this->userSession->getId();
        if (!(new Access($this->container))->isAppAdmin($userId)) {
            throw new AccessForbiddenException();
        }

        return $userId;
    }

    private function connectionId(): int
    {
        return $this->positiveId($this->request->getStringParam('connection_id'));
    }

    private function positiveId(mixed $value): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new InvalidArgumentException();
        }

        return $id;
    }

    private function renderSettings(): void
    {
        $this->response->html($this->helper->layout->config('Deploy:config/settings', [
            'title' => t('Deploy settings'),
            'connections' => $this->deployConnections->allForSettings(),
            'projects' => array_column($this->projectModel->getAll(), 'name', 'id'),
            'checks' => (new SetupChecks($this->container))->all(),
            'connectionStatusLabel' => fn (?string $status): string => match ($status) {
                null => e('Unchecked'),
                'ok' => e('OK'),
                default => $this->reasonMessage(-32002, $status),
            },
        ]));
    }

    private function redirectToSettings(): void
    {
        $this->response->redirect($this->helper->url->to('DeploySettingsController', 'index', ['plugin' => 'Deploy']));
    }
}
