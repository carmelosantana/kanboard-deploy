<?php

namespace Kanboard\Plugin\Deploy\Model;

use PicoDb\SQLException;
use Pimple\Container;
use RuntimeException;

class TaskNotes
{
    public function __construct(private readonly Container $container)
    {
    }

    public function approvalUrl(int $requestId): string
    {
        return $this->container['configModel']->get('application_url')
            .'?controller=DeployApprovalController&action=show&plugin=Deploy&request_id='.$requestId;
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

    public function approved(int $taskId, int $actorId, int $id, string $username): void
    {
        $this->write($taskId, $actorId, "Deploy: request $id approved by $username");
    }

    public function ended(int $taskId, int $actorId, int $id, string $status, ?string $runId): void
    {
        $suffix = '';
        if ($runId !== null) {
            // Older records can contain backticks. Use a delimiter longer than any run of them in the ID.
            $backticks = substr_count($runId, '`');
            $delimiter = str_repeat('`', $backticks + 1);
            $padding = $backticks === 0 ? '' : ' ';
            $suffix = ", Dokploy run $delimiter$padding$runId$padding$delimiter";
        }
        $this->write($taskId, $actorId, "Deploy: request $id $status$suffix");
    }

    private function write(int $taskId, int $actorId, string $message): void
    {
        $tasks = $this->container['taskFinderModel'];
        if (! $tasks->exists($taskId)) {
            return;
        }

        try {
            $saved = $this->container['commentModel']->create([
                'task_id' => $taskId,
                'user_id' => $actorId,
                'comment' => str_replace(["\r", "\n"], ' ', $message),
            ]);
        } catch (SQLException $e) {
            if (! $tasks->exists($taskId)) {
                return;
            }
            throw $e;
        }
        if ($saved === false && $tasks->exists($taskId)) {
            throw new RuntimeException('task_note_write_failed');
        }
    }
}
