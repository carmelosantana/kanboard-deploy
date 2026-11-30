<?php

namespace Kanboard\Plugin\Deploy\Model;

use Kanboard\Core\Security\Role;
use Pimple\Container;

final class Access
{
    public function __construct(private readonly Container $container)
    {
    }

    public function isAppAdmin(int $userId): bool
    {
        $user = $this->container['userModel']->getById($userId);
        return ($user['role'] ?? null) === Role::APP_ADMIN;
    }

    public function canReadProject(int $userId, int $projectId): bool
    {
        return $this->projectRole($userId, $projectId) !== ''
            && !empty($this->container['projectModel']->getById($projectId));
    }

    public function canManageTargets(int $userId, int $projectId): ?string
    {
        return match ($this->projectRole($userId, $projectId)) {
            Role::PROJECT_MANAGER => null,
            '' => 'project',
            default => 'role',
        };
    }

    public function canRequest(int $userId, int $taskId, int $targetId): ?string
    {
        $task = $this->container['taskFinderModel']->getById($taskId);
        if (empty($task)) {
            // Without a task, there is no project scope for the request.
            return 'project';
        }

        $projectId = (int) $task['project_id'];
        $denial = $this->memberDenial($userId, $projectId);
        if ($denial !== null) {
            return $denial;
        }

        $targetInProject = $this->container['db']->table('deploy_targets')
            ->eq('id', $targetId)
            ->eq('project_id', $projectId)
            ->exists();

        return $targetInProject ? null : 'target';
    }

    public function canApprove(int $userId, array $request): ?string
    {
        if ($userId === (int) $request['requested_by']) {
            return 'self_approval';
        }

        $role = $this->projectRole($userId, (int) $request['project_id']);
        if ($role !== Role::PROJECT_MANAGER) {
            return $role === '' ? 'project' : 'role';
        }

        return $this->container['deployAgentCheck']->isAgent($userId) ? 'agent' : null;
    }

    public function canWithdraw(int $userId, array $request): ?string
    {
        return $userId === (int) $request['requested_by'] ? null : 'own_request_only';
    }

    public function canCancel(int $userId, array $request): ?string
    {
        return $this->memberDenial($userId, (int) $request['project_id']);
    }

    private function memberDenial(int $userId, int $projectId): ?string
    {
        return match ($this->projectRole($userId, $projectId)) {
            '' => 'project',
            Role::PROJECT_VIEWER => 'role',
            default => null,
        };
    }

    private function projectRole(int $userId, int $projectId): string
    {
        if ($this->isAppAdmin($userId)) {
            return Role::PROJECT_MANAGER;
        }

        return $this->container['projectUserRoleModel']->getUserRole($projectId, $userId);
    }
}
