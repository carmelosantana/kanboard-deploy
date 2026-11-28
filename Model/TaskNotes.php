<?php

namespace Kanboard\Plugin\Deploy\Model;

use Kanboard\Model\CommentModel;
use Pimple\Container;
use RuntimeException;

final class TaskNotes
{
    public function __construct(private readonly Container $container)
    {
    }

    public function approvalUrl(int $requestId): string
    {
        return $this->container['configModel']->get('application_url')
            .'?controller=ApprovalController&action=show&plugin=Deploy&request_id='.$requestId;
    }

    public function requested(int $taskId, int $actorId, int $id, string $action, string $label): void
    {
        $username = $this->container['userModel']->getById($actorId)['username'];
        $this->write($taskId, $actorId, "Deploy: $action of $label requested by $username (request $id)");
    }

    public function gated(int $taskId, int $actorId, int $id, string $url): void
    {
        $this->write($taskId, $actorId, "Deploy: request $id needs approval from a project manager: $url");
    }

    public function ended(int $taskId, int $actorId, int $id, string $status, ?string $runId): void
    {
        $suffix = $runId === null ? '' : ", Dokploy run $runId";
        $this->write($taskId, $actorId, "Deploy: request $id $status$suffix");
    }

    private function write(int $taskId, int $actorId, string $message): void
    {
        $now = ($this->container['deployClock'])();
        // Persist with the same clock and transaction as the corresponding request event.
        $saved = $this->container['db']->table(CommentModel::TABLE)->persist([
            'task_id' => $taskId,
            'user_id' => $actorId,
            'comment' => str_replace(["\r", "\n"], ' ', $message),
            'date_creation' => $now,
            'date_modification' => $now,
        ]);
        if ($saved === false) {
            throw new RuntimeException('task_note_write_failed');
        }
    }
}
