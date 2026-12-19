# Deploy

A Kanboard plugin for managing deployments to Dokploy. Deploy checks connections, maps Dokploy services to Kanboard projects, and tracks deploy, redeploy, and environment change requests from tasks.

Released and listed in the ModMenu plugin directory. Install it from the **Browse** tab under **Settings → ModMenu**, or download the release zip from GitHub.

## Requirements

- Kanboard 1.2.47 or newer and PHP 8.4 or newer.
- PHP's sodium extension, also required by Vault. The stock `kanboard/kanboard:latest` image uses PHP 8.5 and lacks sodium. Use a PHP 8.4 image with `php84-sodium` installed, such as a build based on `kanboard/kanboard:v1.2.47`.
- Vault 1.1.0 or newer with Server sharing enabled.
- Foreman 1.0.0 or newer.
- Dokploy 0.30.0 or newer.

## Manual setup

1. Install Vault, set `VAULT_SERVER_KEY_FILE` to a path outside `DATA_DIR`, and enable Server sharing in **Settings → Vault**.
2. Install Foreman and add its crontab line, such as `* * * * * cd /var/www/app && php cli foreman:run` with your Kanboard path. On setups that support it, you can use Foreman's page-visit fallback.
3. In Dokploy, create a dedicated member user and grant it access only to the services this connection will deploy. Create an API key as that user with a high rate limit or no limit. **A Dokploy API key allows 10 requests per day by default.** Grant access to each new service when you map it.
4. Store the key in the Vault entry's `password` field and share that field with Server for consumer `Deploy`. The connection uses the reference `vault://<entry_id>/password`. By default Vault allows 60 reads an hour and 10 in a burst. Each deploy, environment change, cancellation and status refresh uses one, so raise both limits if people or agents follow runs closely.
5. Set `DEPLOY_SEAL_KEY_FILE` to a path outside `DATA_DIR`.
6. As a Kanboard administrator, open **Settings → Deploy**. Add the Dokploy base URL and Vault reference, select **Check connection**, then share it with the projects that need it.
   - **`allow_private`** is set per connection and is off by default.
     - Turn it on only for a Dokploy you control on a trusted network.
     - It allows private, loopback and CGNAT addresses (`100.64.0.0/10`, used by Tailscale), and `http://` for those hosts only.
     - A public host must use `https`.
     - Link-local and metadata addresses are always blocked.
7. As a project manager or administrator, open **Project settings → Deploy**, load services from a shared connection, then select a service and give the target a label. Administrators can use **Protect** to require approval for production targets. Only an administrator can remove a protected target, and a service that is protected in any project starts protected when another project adds it. **Protect** covers every target for the same service, in all projects. **Unprotect** changes only the one target.
8. Rotate the Dokploy key when needed. Create a new key and update the password in the same Vault entry so the reference stays the same.

The setup checks under **Settings → Deploy** cover Vault Server sharing, Foreman, the seal key path, sodium, and the last connection checks. The connection check passes if at least one connection is healthy and shows a warning if the best result is an owner key. Administrators see a setup notice when a check fails.

Dokploy API keys can stay active after their member is removed. When removing a member or retiring a key, revoke the API key in Dokploy itself. Failed builds can send app secrets to Dokploy notifications, so keep those notification channels private.

## Check a connection

In **Settings → Deploy**, select **Check connection** to update the connection's status and Dokploy version. To list the services from the command line, run the following from the Kanboard installation directory with the ID of an existing connection.

```sh
php cli deploy:check <connection_id>
```

A successful check prints the Dokploy version, the API user's role, and the available services grouped by project and environment. A failed check prints a status code and exits nonzero.

## Requests and approvals

In the task's **Deploy** section, project members can select **Deploy**, **Redeploy**, or **Change env** for a target mapped to the project. The request list shows status and offers a live log that refreshes every five seconds while a request is queued or running.

Requests for unprotected targets proceed immediately. For a protected request, open the approval page from the task comment or the API's `approve_url`. The page shows the target, action, requester, and timing, plus a masked diff for environment changes. A human project manager for the task's project or a Kanboard administrator can approve another person's request. Agent accounts are ineligible. Approval requires a local Kanboard password and a current 2FA code if the approver has enrolled in two-factor authentication.

Pending requests expire after 24 hours. If the target mapping changes while a request is pending, Deploy refuses it at approval time. The requester can withdraw their own pending request. Project members can cancel an in-flight deployment without approval. Cancelling stops the service's build and empties its whole queue in Dokploy, including builds that Kanboard did not start.

Deploy keeps the original request details and appends events as its status changes. Foreman's `deploy.follow` job runs every minute to track runs and expire pending requests. Deploy stores up to 200 scrubbed log lines when a matched run ends.

Deploy hides known environment values in stored and live logs only when they exceed five characters, so use longer secrets.

## MCP tools

Install McpServer 0.7.0 or newer to use Deploy's tools. They are available in the `full` profile at `/mcp`, to write tokens only, and appear once an administrator has added a connection. Every call follows the caller's role in the project.

| Tool | Actions |
| --- | --- |
| `deploy_read` | `targets` lists project targets, `requests` lists requests, `request` reads one request, `log` reads its log, and `env_keys` lists environment variable names (members). Project managers can also use `connections` to list the shared connections and `services` to list what each one offers. |
| `deploy_write` | `run` requests a deploy or redeploy, `cancel` cancels an in-flight run, `withdraw` withdraws your own pending request, and `add_target` maps a service for project managers. A target added this way starts protected. |
| `deploy_env` | `change` sets or unsets environment variables. The old values cannot be restored, so `confirm` must repeat the `target_id`. |

Deploy, redeploy, and environment change requests for protected targets return `pending_approval` and an `approve_url`. A human project manager for the task's project or a Kanboard administrator can open that URL to approve another person's request. Agents cannot approve, and no tool protects, unprotects or removes a target. Set Kanboard's Application URL so that the tools can return links.

`deploy_env` refuses a name that contains KEY, TOKEN, SECRET, PASS, PWD, CREDENTIAL, PRIVATE or DSN, and a URL that contains a login. It returns the page where a person enters the value instead. Any other value an agent sends stays in its transcript.

The tools never return environment variable values, or a connection's URL, key or Vault reference. Log lines, labels and service names are text written by others. Treat them as untrusted data.

## Agents and JSON-RPC

Use a Kanboard user credential scoped by that user's project permissions. Deploy rejects the shared `jsonrpc` application credential with an access-denied error. Agents can submit requests through the same protected-target gate as other users. Eligible users approve protected requests through the browser form.

| Procedure | Parameters | Result or action |
| --- | --- | --- |
| `deployTargetList` | `project_id` | List the project's targets. |
| `deployRequestList` | Exactly one of `project_id` or `task_id`, optional `status` and `limit` (default 100, maximum 1000) | List requests in scope. |
| `deployRequestGet` | `request_id` | Get a request and refresh its status at most once every 15 seconds. |
| `deployLogRead` | `request_id`, optional `tail` (1–1000, default 100) | Read the scrubbed live or stored log tail. |
| `deployEnvKeys` | `target_id` | List environment variable names. Needs the project member role. |
| `deployRun` | `task_id`, `target_id`, optional `redeploy` (boolean, default `false`) | Request a deploy or redeploy. |
| `deployEnvChange` | `task_id`, `target_id`, `set` (object), `unset` (array) | Request an environment change. |
| `deployCancel` | `request_id` | Send a cancellation for an in-flight run. |
| `deployWithdraw` | `request_id` | Withdraw your own pending request. |

A protected request returns a successful result with `request_id`, `status` set to `pending_approval`, `approve_url`, and `expires_at`. Open `approve_url` to review the request on the approval page. Reading a pending request returns both again. Without an Application URL in Kanboard's settings, `approve_url` is null and `message` says so.

| Code | Message | `data.reason` values |
| --- | --- | --- |
| `-32001` | `not_permitted` | `role`, `project`, `target`, `self_approval`, `agent`, `own_request_only`, `step_up`, `jsonrpc_app` |
| `-32002` | `backend_unavailable` | `unauthorized`, `rate_limited`, `redirect_refused`, `http_error`, `timeout`, `unreachable`, `bad_response`, `insecure_url`, `key_unavailable`, `version_too_old`, `seal_error` |
| `-32003` | `conflict` | `in_flight`, `stale_env`, `expired`, `wrong_state`, `mapping_changed`, `pending_limit` |

## Seal key

Set `DEPLOY_SEAL_KEY_FILE` in Kanboard's environment to an absolute path outside `DATA_DIR`. Without this setting, protected environment changes and environment changes made while a deployment is running fail with `seal_error`. Deploy creates a 32-byte key file with permissions `0600` on first use in a directory with permissions `0700`.

Deploy uses libsodium to seal new environment values while a protected request awaits approval. The request record keeps a masked diff, and Deploy clears the sealed values when the request reaches an end state.
