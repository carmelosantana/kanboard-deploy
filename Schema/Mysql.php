<?php

namespace Kanboard\Plugin\Deploy\Schema;

const VERSION = 1;

function version_1($pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS deploy_connections (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL,
        backend VARCHAR(20) NOT NULL,
        base_url VARCHAR(255) NOT NULL,
        allow_private TINYINT NOT NULL DEFAULT 0,
        vault_ref VARCHAR(160) NOT NULL,
        backend_version VARCHAR(64) NULL,
        key_role VARCHAR(20) NULL,
        last_check_at BIGINT NULL,
        last_check_status VARCHAR(20) NULL,
        created_by INT NOT NULL,
        created_at BIGINT NOT NULL
    ) ENGINE=InnoDB CHARSET=utf8mb4');

    $pdo->exec('CREATE TABLE IF NOT EXISTS deploy_connection_projects (
        connection_id INT NOT NULL,
        project_id INT NOT NULL,
        PRIMARY KEY (connection_id, project_id),
        INDEX deploy_connection_projects_project_idx (project_id),
        FOREIGN KEY (connection_id) REFERENCES deploy_connections(id) ON DELETE CASCADE,
        FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8mb4');

    $pdo->exec('CREATE TABLE IF NOT EXISTS deploy_targets (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        project_id INT NOT NULL,
        connection_id INT NOT NULL,
        service_kind VARCHAR(20) NOT NULL,
        service_id VARCHAR(64) NOT NULL,
        environment_id VARCHAR(64) NOT NULL,
        remote_project_id VARCHAR(64) NOT NULL,
        label VARCHAR(100) NOT NULL,
        protected TINYINT NOT NULL DEFAULT 0,
        created_by INT NOT NULL,
        created_at BIGINT NOT NULL,
        UNIQUE INDEX deploy_targets_service_idx (project_id, connection_id, service_id, environment_id),
        INDEX deploy_targets_connection_idx (connection_id),
        FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
        FOREIGN KEY (connection_id) REFERENCES deploy_connections(id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8mb4');
}
