<?php
declare(strict_types=1);

return static function (PDO $db): void {
    // Global commercial metadata, not operational company tables.
    $db->exec("CREATE TABLE IF NOT EXISTS commercial_demo_setup_assignment (
        request_id BIGINT UNSIGNED PRIMARY KEY, configured_by VARCHAR(12) NOT NULL DEFAULT 'admin',
        assigned_by BIGINT UNSIGNED NOT NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        CONSTRAINT demo_assignment_environment FOREIGN KEY(request_id) REFERENCES commercial_demo_environments(request_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS commercial_demo_setup_activity (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, request_id BIGINT UNSIGNED NOT NULL,
        actor_side VARCHAR(12) NOT NULL, actor_id BIGINT UNSIGNED NOT NULL,
        action_key VARCHAR(20) NOT NULL, step_key VARCHAR(30) NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX demo_activity_request(request_id,id),
        CONSTRAINT demo_activity_environment FOREIGN KEY(request_id) REFERENCES commercial_demo_environments(request_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
};
