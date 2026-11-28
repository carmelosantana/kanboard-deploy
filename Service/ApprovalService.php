<?php

namespace Kanboard\Plugin\Deploy\Service;

use DomainException;
use Kanboard\Auth\TotpAuth;
use Kanboard\Plugin\Deploy\Model\Access;
use Kanboard\Plugin\Deploy\Model\TaskNotes;
use LogicException;
use Pimple\Container;
use Throwable;

final class ApprovalService
{
    private const NOT_PERMITTED = -32001;
    private const CONFLICT = -32003;

    private readonly Access $access;
    private readonly TaskNotes $notes;

    public function __construct(private readonly Container $container)
    {
        $this->access = new Access($container);
        $this->notes = new TaskNotes($container);
    }

    public function approve(
        int $requestId,
        int $approverId,
        #[\SensitiveParameter] string $password,
        #[\SensitiveParameter] ?string $otp = null,
    ): array {
        // The target lock must own the transaction so it can roll back a failed approval.
        if ($this->container['db']->getConnection()->inTransaction()) {
            throw new LogicException('approval_transaction_active');
        }

        $requests = $this->container['deployRequests'];
        $targetId = $requests->getById($requestId)['target_id'] ?? null;
        if ($targetId === null) {
            throw new DomainException('wrong_state', self::CONFLICT);
        }

        $approvalNote = $executionNotes = null;
        $result = $this->container['deployTargets']->withLock($targetId, function (?array $target) use (
            $requests, $requestId, $approverId, $password, $otp, &$approvalNote, &$executionNotes,
        ): array|Throwable {
            $request = $requests->getById($requestId, forUpdate: true);
            if ($request === null) {
                throw new DomainException('wrong_state', self::CONFLICT);
            }
            unset($request['sealed_values']);
            $denial = $this->access->canApprove($approverId, $request);
            if ($denial !== null) {
                throw new DomainException($denial, self::NOT_PERMITTED);
            }
            if ($request['status'] !== 'pending_approval') {
                throw new DomainException($request['status'] === 'expired' ? 'expired' : 'wrong_state', self::CONFLICT);
            }

            $now = ($this->container['deployClock'])();
            $taskId = (int) $request['task_id'];
            $end = match (true) {
                (int) $request['expires_at'] <= $now => ['expired', 'expired'],
                !$this->mappingMatches($requestId, $target) => ['refused', 'mapping_changed'],
                default => null,
            };
            if ($end !== null) {
                [$status, $reason] = $end;
                $this->transition($requestId, $status, $approverId, ['finished_at' => $now]);
                $approvalNote = fn () => $this->notes->ended($taskId, $approverId, $requestId, $status, null);

                // Commit the terminal state before reporting the conflict.
                return new DomainException($reason, self::CONFLICT);
            }

            $user = $this->container['userModel']->getById($approverId);
            $this->verifyStepUp($user, $password, $otp);
            $this->transition($requestId, 'approved', $approverId, ['approved_by' => $approverId, 'approved_at' => $now]);
            $username = str_replace(["\r", "\n"], ' ', $user['username']);
            $approvalNote = function () use ($taskId, $approverId, $requestId, $username): void {
                $saved = $this->container['commentModel']->create([
                    'task_id' => $taskId,
                    'user_id' => $approverId,
                    'comment' => "Deploy: request $requestId approved by $username",
                ]);
                if ($saved === false) {
                    $this->container['logger']->warning('task_note_write_failed');
                }
            };

            try {
                return $this->container['deployRequestService']->execute($requestId, $approverId, $executionNotes);
            } catch (Throwable $e) {
                // A deferred note indicates that execute recorded a terminal state.
                if ($executionNotes === null) {
                    throw $e;
                }

                return $e;
            }
        });

        try {
            $approvalNote();
        } catch (Throwable) {
            $this->container['logger']->warning('task_note_write_failed');
        }
        $executionNotes?->__invoke();

        if ($result instanceof Throwable) {
            throw $result;
        }

        return $result;
    }

    private function mappingMatches(int $requestId, ?array $target): bool
    {
        if ($target === null) {
            return false;
        }

        foreach ($this->container['deployEvents']->forRequest($requestId) as $event) {
            if ($event['event'] === 'requested') {
                $snapshot = json_decode($event['data'], true)['target'] ?? [];
                return ($snapshot['service_id'] ?? null) === $target['service_id']
                    && ($snapshot['environment_id'] ?? null) === $target['environment_id']
                    && ($snapshot['protected'] ?? null) === (bool) $target['protected'];
            }
        }

        return false;
    }

    private function verifyStepUp(
        #[\SensitiveParameter] array $user,
        #[\SensitiveParameter] string $password,
        #[\SensitiveParameter] ?string $otp,
    ): void {
        $hash = $user['password'] ?? '';
        if ($hash === '' || !password_verify($password, $hash)) {
            throw new DomainException('step_up', self::NOT_PERMITTED);
        }
        if (empty($user['twofactor_activated'])) {
            return;
        }

        $secret = $user['twofactor_secret'] ?? '';
        if ($otp === null || preg_match('/\A[0-9]{6}\z/', $otp) !== 1
            || preg_match('/\A[A-Z2-7]{2,}=*\z/i', $secret) !== 1) {
            throw new DomainException('step_up', self::NOT_PERMITTED);
        }

        $auth = new TotpAuth($this->container);
        $auth->setSecret($secret);
        $auth->setCode($otp);
        if (!$auth->authenticate()) {
            throw new DomainException('step_up', self::NOT_PERMITTED);
        }
    }

    private function transition(int $id, string $status, int $actorId, array $fields): void
    {
        try {
            $this->container['deployRequests']->transition($id, $status, $actorId, $fields);
        } catch (LogicException $e) {
            if ($e->getMessage() !== 'stale_status') {
                throw $e;
            }

            throw new DomainException('wrong_state', self::CONFLICT);
        }
    }
}
