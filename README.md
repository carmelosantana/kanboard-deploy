# Deploy

A Kanboard plugin for managing deployments to Dokploy. The P0 backend can check a connection, list its Dokploy services, and store deployment targets for Kanboard projects that share the connection.

Status: pre-release, not listed

## Requirements

- Kanboard 1.2.47 or newer and PHP 8.4 or newer.
- Vault 1.1.0 or newer with Server sharing enabled.
- Foreman 1.0.0 or newer.
- Dokploy 0.30.0 or newer.

## Manual setup

These steps describe the full owner setup. The Deploy settings page is planned for P2, and the seal key is used by the request workflow planned for P1.

1. Install Vault, set `VAULT_SERVER_KEY_FILE` to a path outside `DATA_DIR`, and enable Server sharing in **Settings → Vault**.
2. Install Foreman and add its crontab line, such as `* * * * * cd /var/www/app && php cli foreman:run` with your Kanboard path. On setups that support it, you can use Foreman's page-visit fallback.
3. In Dokploy, create a dedicated member user and grant it access only to the services this connection will deploy. Create an API key as that user with a high rate limit or no limit. **A Dokploy API key allows 10 requests per day by default.** Grant access to each new service when you map it.
4. Store the key in the Vault entry's `password` field and share that field with Server for consumer `Deploy`. The connection uses the reference `vault://<entry_id>/password`.
5. Set `DEPLOY_SEAL_KEY_FILE` to a path outside `DATA_DIR`.
6. In **Settings → Deploy**, add the connection, share it with the Kanboard projects that need it, and mark production targets as `protected`. Review the shares and target protection when adding a service.
7. Rotate the Dokploy key when needed. Create a new key and update the password in the same Vault entry so the reference stays the same.

## Check a connection

From the Kanboard installation directory, run the following with the ID of an existing Deploy connection.

```sh
php cli deploy:check <connection_id>
```

A successful check prints the Dokploy version, the API user's role, and the available services grouped by project and environment. A failed check prints a status code and exits nonzero.
