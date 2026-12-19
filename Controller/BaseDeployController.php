<?php

namespace Kanboard\Plugin\Deploy\Controller;

use JsonRPC\Exception\ResponseException;
use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;

abstract class BaseDeployController extends BaseController
{
    public const REASON_MESSAGES = [
        'role' => "Your project role can't do this.",
        'project' => "You don't have access to this project.",
        'target' => "That target isn't available in this project.",
        'self_approval' => "You can't approve your own request.",
        'agent' => "Agent accounts can't approve deploys.",
        'own_request_only' => 'Only the requester can withdraw this request.',
        'step_up' => 'Password or 2FA code not accepted.',
        'jsonrpc_app' => 'This action needs a signed-in user.',
        'pending_limit' => 'You have too many requests waiting for approval on this target.',
        'in_flight' => 'A deploy is already running on this target.',
        'stale_env' => 'The environment changed in Dokploy since this request. Make a new request.',
        'expired' => 'This request has expired.',
        'wrong_state' => "This request can't do that in its current state.",
        'mapping_changed' => 'The target changed since this request, so it was refused.',
        'connection_not_shared' => "That connection isn't shared with this project.",
        'service_not_found' => "That service wasn't found in Dokploy.",
        'target_exists' => 'That service is already a target in this project.',
        'insert_failed' => "The target couldn't be saved. Try again.",
        'warn_owner_key' => 'The key belongs to a Dokploy owner or admin. Use a member key.',
        'target_busy' => 'This target has requests in progress. Wait for them to finish, or cancel them.',
        'protected_target' => 'Only an administrator can remove a protected target.',
        'key_unavailable' => "The Dokploy key isn't available from Vault.",
        'version_too_old' => 'Dokploy is older than 0.30.0.',
        'seal_error' => "The sealed values couldn't be opened, so the request failed.",
        'invalid_params' => 'Check the form and try again.',
        'unauthorized' => "Dokploy didn't respond as expected (unauthorized).",
        'rate_limited' => "Dokploy didn't respond as expected (rate_limited).",
        'redirect_refused' => "Dokploy didn't respond as expected (redirect_refused).",
        'http_error' => "Dokploy didn't respond as expected (http_error).",
        'timeout' => "Dokploy didn't respond as expected (timeout).",
        'unreachable' => "Dokploy didn't respond as expected (unreachable).",
        'bad_response' => "Dokploy didn't respond as expected (bad_response).",
        'insecure_url' => "Dokploy didn't respond as expected (insecure_url).",
        'version_unknown' => "Dokploy didn't respond as expected (version_unknown).",
    ];

    public function reasonMessage(int $code, ?string $reason): string
    {
        if ($reason === null && $code === -32602) {
            $reason = 'invalid_params';
        }
        if (isset(self::REASON_MESSAGES[$reason])) {
            return self::REASON_MESSAGES[$reason];
        }

        $this->logger->warning('unknown_reason');
        return 'Something went wrong.';
    }

    protected function requirePost(callable $access): mixed
    {
        if (!$this->request->isPost()) {
            throw new AccessForbiddenException();
        }
        $this->checkCSRFForm();

        return $access();
    }

    protected function notFound(): void
    {
        $this->response->html($this->helper->layout->app('app/notfound', ['title' => t('Page not found')]), 404);
    }

    protected function flashProcedureError(ResponseException $exception): void
    {
        $data = $exception->getData();
        $reason = is_array($data) ? ($data['reason'] ?? null) : null;
        $this->flash->failure($this->reasonMessage($exception->getCode(), is_string($reason) ? $reason : null));
    }
}
