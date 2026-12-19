# Changelog

## Unreleased

- Replaying the audit migration now preserves existing deployment requests and events.

## 1.0.2 — 2026-12-11

- The setup notice is a slim strip, readable in dark themes, shown to administrators only, on Settings and Deploy's own project pages.

## 1.0.1 — 2026-11-30

- Docs: the README no longer calls Deploy pre-release and unlisted; it is listed in the ModMenu directory.

## 1.0.0 — 2026-11-30

### P3 MCP tools

- Added `deploy_read` and `deploy_write` through McpServer.
- Deploy, redeploy, and environment change requests for protected targets return `pending_approval` with an `approve_url`. An eligible human project manager or Kanboard administrator approves the request in Kanboard. Agents cannot approve.

### Settings kit

- **Settings → Deploy** uses the suite's admin settings layout, and removing a connection now asks for confirmation.
- Harbor 2.3.0 or newer is recommended for the settings layout.

### Requirements

- Deploy requires PHP's sodium extension, as Vault does. The stock `kanboard/kanboard:latest` image uses PHP 8.5 and lacks sodium. Use a PHP 8.4 image with `php84-sodium` installed.

### P2 user interface

- Added **Settings → Deploy** for administrators to add, check, share, unshare, and remove Dokploy connections.
- Added **Project settings → Deploy** for project managers to map and remove targets from shared connections. Administrators can set or clear target protection there.
- Added the task's Deploy section with deploy and redeploy controls, an environment change form, request history, cancellation and withdrawal controls, and a live log.
- Added an approval page for protected requests, linked from task comments and the API's `approve_url`. Eligible approvers confirm their Kanboard password and enter a 2FA code if enrolled.
- Added setup checks for Vault Server sharing, Foreman, the seal key path, sodium, and connection health, with a notice for administrators when a check fails.

### P1 request path

- Added request tracking with immutable request details and an append-only event log.
- Added the protected-target gate, human approval with password and enrolled 2FA, and a 24-hour expiry for pending requests.
- Added masked environment diffs, sealed pending values, and stale environment checks.
- Added the `deploy.follow` Foreman job to track runs, expire pending requests, and store scrubbed log tails.
- Added nine JSON-RPC procedures for targets, requests, logs, environment changes, deploys, cancellation, and withdrawal.
- Hardened Dokploy transport checks and allowed CGNAT addresses only when `allow_private` is enabled.

### P0 backend

- Added the plugin skeleton and SQLite, MariaDB, and PostgreSQL schema for connections, project shares, and targets.
- Added the Dokploy backend adapter with request safety checks and service discovery.
- Added Vault-backed API key access, connection health checks, and target selection from shared connections.
- Added `php cli deploy:check <connection_id>` to check a connection and list its services.
- Planned P0 verification includes an opt-in live test that deploys a whoami app on local Dokploy.
