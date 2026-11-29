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
        $recordStepUp = null;
        $requestService = $this->container['deployRequestService'];
        $approve = function (?array $target) use (
            $requests, $requestService, $requestId, $approverId, $password, $otp,
            &$approvalNote, &$executionNotes, &$recordStepUp,
        ): array|Throwable {
            $request = $requests->getById($requestId, forUpdate: true);
            if ($request === null) {
                throw new DomainException('wrong_state', self::CONFLICT);
            }
            unset($request['sealed_values'], $request['scrub_values']);
            $denial = $this->access->canApprove($approverId, $request);
            if ($denial !== null) {
                throw new DomainException($denial, self::NOT_PERMITTED);
            }
            if ($request['status'] !== 'pending_approval') {
                throw new DomainException($request['status'] === 'expired' ? 'expired' : 'wrong_state', self::CONFLICT);
            }

            $now = ($this->container['deployClock'])();
            $taskId = (int) $request['task_id'];
            // Expire or refuse a lapsed request before asking for step-up.
            $end = match (true) {
                (int) $request['expires_at'] <= $now => ['expired', 'expired'],
                !$requestService->mappingMatches($requestId, $target) => ['refused', 'mapping_changed'],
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
            $locking = $this->container['userLockingModel'];
            if (empty($user) || $locking->isLocked($user['username'])) {
                throw new DomainException('step_up', self::NOT_PERMITTED);
            }
            $username = $user['username'];
            if (!$this->validStepUp($user, $password, $otp)) {
                $recordStepUp = function () use ($locking, $username): void {
                    $locking->incrementFailedLogin($username);
                    if ($locking->getFailedLogin($username) >= BRUTEFORCE_LOCKDOWN) {
                        $locking->lock($username, BRUTEFORCE_LOCKDOWN_DURATION);
                    }
                };
                throw new DomainException('step_up', self::NOT_PERMITTED);
            }
            $recordStepUp = fn () => $locking->resetFailedLogin($username);

            $this->transition($requestId, 'approved', $approverId, ['approved_by' => $approverId, 'approved_at' => $now]);
            $username = str_replace(["\r", "\n"], ' ', $username);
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
                return $requestService->execute($requestId, $approverId, $executionNotes);
            } catch (Throwable $e) {
                // A deferred note indicates that execute recorded a terminal state.
                if ($executionNotes === null) {
                    throw $e;
                }

                return $e;
            }
        };

        try {
            $result = $this->container['deployTargets']->withLock($targetId, $approve);
        } finally {
            // Keep the step-up result even if the approval transaction rolls back.
            $recordStepUp?->__invoke();
        }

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

    private function validStepUp(
        #[\SensitiveParameter] array $user,
        #[\SensitiveParameter] string $password,
        #[\SensitiveParameter] ?string $otp,
    ): bool {
        $hash = $user['password'] ?? '';
        if ($hash === '' || !password_verify($password, $hash)) {
            return false;
        }
        if (empty($user['twofactor_activated'])) {
            return true;
        }

        $secret = $user['twofactor_secret'] ?? '';
        if ($otp === null || preg_match('/\A[0-9]{6}\z/', $otp) !== 1
            || preg_match('/\A[A-Z2-7]{2,}=*\z/i', $secret) !== 1) {
            return false;
        }

        $auth = new TotpAuth($this->container);
        $auth->setSecret($secret);
        $auth->setCode($otp);
        return $auth->authenticate();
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
