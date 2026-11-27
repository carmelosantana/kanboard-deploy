# Changelog

## Unreleased

### P0 backend

- Added the plugin skeleton and SQLite, MariaDB, and PostgreSQL schema for connections, project shares, and targets.
- Added the Dokploy backend adapter with request safety checks and service discovery.
- Added Vault-backed API key access, connection health checks, and target selection from shared connections.
- Added `php cli deploy:check <connection_id>` to check a connection and list its services.
- Planned P0 verification includes an opt-in live test that deploys a whoami app on local Dokploy.
