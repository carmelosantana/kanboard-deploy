# Changelog

## Unreleased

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
