<?php

namespace Kanboard\Plugin\Deploy\Schema;

const VERSION = 3;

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

function version_2($pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS deploy_requests (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        task_id INT NOT NULL,
        project_id INT NOT NULL,
        target_id INT NOT NULL,
        action VARCHAR(20) NOT NULL,
        requested_by INT NOT NULL,
        via VARCHAR(20) NOT NULL,
        status VARCHAR(20) NOT NULL,
        title_token VARCHAR(64) NULL,
        remote_deployment_id VARCHAR(64) NULL,
        env_keys TEXT NULL,
        env_base_hash CHAR(64) NULL,
        sealed_values MEDIUMBLOB NULL,
        approved_by INT NULL,
        approved_at BIGINT NULL,
        expires_at BIGINT NULL,
        created_at BIGINT NOT NULL,
        started_at BIGINT NULL,
        finished_at BIGINT NULL,
        error_code VARCHAR(32) NULL,
        log_tail MEDIUMTEXT NULL,
        refreshed_at BIGINT NULL,
        INDEX deploy_requests_target_status_idx (target_id, status),
        INDEX deploy_requests_task_idx (task_id),
        INDEX deploy_requests_status_expiry_idx (status, expires_at),
        FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE,
        FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8mb4');

    $pdo->exec('CREATE TABLE IF NOT EXISTS deploy_events (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        request_id INT NOT NULL,
        at BIGINT NOT NULL,
        actor_id INT NULL,
        event VARCHAR(32) NOT NULL,
        data TEXT NOT NULL,
        FOREIGN KEY (request_id) REFERENCES deploy_requests(id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8mb4');
}

function version_3($pdo): void
{
    if (has_column($pdo, 'deploy_requests', 'scrub_values')) {
        return;
    }

    $constraints = $pdo->query("SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'deploy_requests'
        AND COLUMN_NAME IN ('task_id', 'project_id') AND REFERENCED_TABLE_NAME IS NOT NULL")
        ->fetchAll(\PDO::FETCH_COLUMN);

    $changes = ['ADD COLUMN scrub_values MEDIUMBLOB NULL'];
    foreach ($constraints as $name) {
        $changes[] = 'DROP FOREIGN KEY `'.str_replace('`', '``', $name).'`';
    }
    $pdo->exec('ALTER TABLE deploy_requests '.implode(', ', $changes));
}

function has_column($pdo, string $table, string $column): bool
{
    $st = $pdo->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $st->execute([$table, $column]);

    return $st->fetchColumn() !== false;
}
