<?php

namespace Kanboard\Plugin\Deploy\Schema;

const VERSION = 3;

function version_1($pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS deploy_connections (
        id SERIAL PRIMARY KEY,
        name VARCHAR(100) NOT NULL,
        backend VARCHAR(20) NOT NULL,
        base_url VARCHAR(255) NOT NULL,
        allow_private SMALLINT NOT NULL DEFAULT 0,
        vault_ref VARCHAR(160) NOT NULL,
        backend_version VARCHAR(64) NULL,
        key_role VARCHAR(20) NULL,
        last_check_at BIGINT NULL,
        last_check_status VARCHAR(20) NULL,
        created_by INTEGER NOT NULL,
        created_at BIGINT NOT NULL
    )');

    $pdo->exec('CREATE TABLE IF NOT EXISTS deploy_connection_projects (
        connection_id INTEGER NOT NULL REFERENCES deploy_connections(id) ON DELETE CASCADE,
        project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
        PRIMARY KEY (connection_id, project_id)
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS deploy_connection_projects_project_idx ON deploy_connection_projects(project_id)');

    $pdo->exec('CREATE TABLE IF NOT EXISTS deploy_targets (
        id SERIAL PRIMARY KEY,
        project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
        connection_id INTEGER NOT NULL REFERENCES deploy_connections(id) ON DELETE CASCADE,
        service_kind VARCHAR(20) NOT NULL,
        service_id VARCHAR(64) NOT NULL,
        environment_id VARCHAR(64) NOT NULL,
        remote_project_id VARCHAR(64) NOT NULL,
        label VARCHAR(100) NOT NULL,
        protected SMALLINT NOT NULL DEFAULT 0,
        created_by INTEGER NOT NULL,
        created_at BIGINT NOT NULL
    )');
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS deploy_targets_service_idx ON deploy_targets(project_id, connection_id, service_id, environment_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS deploy_targets_connection_idx ON deploy_targets(connection_id)');
}

function version_2($pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS deploy_requests (
        id SERIAL PRIMARY KEY,
        task_id INTEGER NOT NULL,
        project_id INTEGER NOT NULL,
        target_id INTEGER NOT NULL,
        action VARCHAR(20) NOT NULL,
        requested_by INTEGER NOT NULL,
        via VARCHAR(20) NOT NULL,
        status VARCHAR(20) NOT NULL,
        title_token VARCHAR(64) NULL,
        remote_deployment_id VARCHAR(64) NULL,
        env_keys TEXT NULL,
        env_base_hash CHAR(64) NULL,
        sealed_values BYTEA NULL,
        approved_by INTEGER NULL,
        approved_at BIGINT NULL,
        expires_at BIGINT NULL,
        created_at BIGINT NOT NULL,
        started_at BIGINT NULL,
        finished_at BIGINT NULL,
        error_code VARCHAR(32) NULL,
        log_tail TEXT NULL,
        refreshed_at BIGINT NULL,
        FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE,
        FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS deploy_requests_target_status_idx ON deploy_requests(target_id, status)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS deploy_requests_task_idx ON deploy_requests(task_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS deploy_requests_status_expiry_idx ON deploy_requests(status, expires_at)');

    $pdo->exec('CREATE TABLE IF NOT EXISTS deploy_events (
        id SERIAL PRIMARY KEY,
        request_id INTEGER NOT NULL,
        at BIGINT NOT NULL,
        actor_id INTEGER NULL,
        event VARCHAR(32) NOT NULL,
        data TEXT NOT NULL,
        FOREIGN KEY (request_id) REFERENCES deploy_requests(id) ON DELETE CASCADE
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS deploy_events_request_idx ON deploy_events(request_id)');
}

function version_3($pdo): void
{
    if (has_column($pdo, 'deploy_requests', 'scrub_values')) {
        return;
    }

    $constraints = $pdo->query("SELECT DISTINCT tc.constraint_name
        FROM information_schema.table_constraints tc
        JOIN information_schema.key_column_usage kcu
          ON kcu.constraint_catalog = tc.constraint_catalog AND kcu.constraint_schema = tc.constraint_schema
         AND kcu.constraint_name = tc.constraint_name AND kcu.table_catalog = tc.table_catalog
         AND kcu.table_schema = tc.table_schema AND kcu.table_name = tc.table_name
        WHERE tc.table_schema = current_schema() AND tc.table_name = 'deploy_requests'
          AND tc.constraint_type = 'FOREIGN KEY' AND kcu.column_name IN ('task_id', 'project_id')")
        ->fetchAll(\PDO::FETCH_COLUMN);

    $pdo->exec('ALTER TABLE deploy_requests ADD COLUMN scrub_values BYTEA NULL');
    foreach ($constraints as $name) {
        $pdo->exec('ALTER TABLE deploy_requests DROP CONSTRAINT "'.str_replace('"', '""', $name).'"');
    }
}

function has_column($pdo, string $table, string $column): bool
{
    $st = $pdo->prepare('SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?');
    $st->execute([$table, $column]);

    return $st->fetchColumn() !== false;
}
