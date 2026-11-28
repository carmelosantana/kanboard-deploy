<?php

namespace Kanboard\Plugin\Deploy\Schema;

const VERSION = 1;

function version_1($pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS deploy_connections (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name VARCHAR(100) NOT NULL,
        backend VARCHAR(20) NOT NULL,
        base_url VARCHAR(255) NOT NULL,
        allow_private INTEGER NOT NULL DEFAULT 0,
        vault_ref VARCHAR(160) NOT NULL,
        backend_version VARCHAR(64) NULL,
        key_role VARCHAR(20) NULL,
        last_check_at INTEGER NULL,
        last_check_status VARCHAR(20) NULL,
        created_by INTEGER NOT NULL,
        created_at INTEGER NOT NULL
    )');

    $pdo->exec('CREATE TABLE IF NOT EXISTS deploy_connection_projects (
        connection_id INTEGER NOT NULL REFERENCES deploy_connections(id) ON DELETE CASCADE,
        project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
        PRIMARY KEY (connection_id, project_id)
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS deploy_connection_projects_project_idx ON deploy_connection_projects(project_id)');

    $pdo->exec('CREATE TABLE IF NOT EXISTS deploy_targets (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
        connection_id INTEGER NOT NULL REFERENCES deploy_connections(id) ON DELETE CASCADE,
        service_kind VARCHAR(20) NOT NULL,
        service_id VARCHAR(64) NOT NULL,
        environment_id VARCHAR(64) NOT NULL,
        remote_project_id VARCHAR(64) NOT NULL,
        label VARCHAR(100) NOT NULL,
        protected INTEGER NOT NULL DEFAULT 0,
        created_by INTEGER NOT NULL,
        created_at INTEGER NOT NULL
    )');
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS deploy_targets_service_idx ON deploy_targets(project_id, connection_id, service_id, environment_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS deploy_targets_connection_idx ON deploy_targets(connection_id)');
}
