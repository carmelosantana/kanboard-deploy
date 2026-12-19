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

    /** A full link to a Deploy page, or null when Kanboard's Application URL is not set. */
    public function pageUrl(string $controller, string $action, array $params): ?string
    {
        $base = (string) $this->container['configModel']->get('application_url');

        return $base === '' ? null : $base.'?'.http_build_query(
            ['controller' => $controller, 'action' => $action, 'plugin' => 'Deploy'] + $params, '', '&',
        );
    }

    public function approvalUrl(int $requestId): ?string
    {
        return $this->pageUrl('DeployApprovalController', 'show', ['request_id' => $requestId]);
    }

    /** @return array{approve_url: ?string, message?: string} What a caller needs to hand the request to a person. */
    public function approval(int $requestId): array
    {
        $url = $this->approvalUrl($requestId);

        return ['approve_url' => $url] + ($url === null ? [
            'message' => "Set the Application URL in Kanboard's settings to get a link. "
                ."Until then, a person opens the request from the task's Deploy section.",
        ] : []);
    }

    public function requested(int $taskId, int $actorId, int $id, string $action, string $label): void
    {
        $username = $this->container['userModel']->getById($actorId)['username'];
        $this->write($taskId, $actorId, "Deploy: $action of $label requested by $username (request $id)");
    }

    public function gated(int $taskId, int $actorId, int $id, ?string $url): void
    {
        $this->write($taskId, $actorId, "Deploy: request $id needs approval from a project manager".($url === null ? '' : ": $url"));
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
