<?php
declare(strict_types=1);

return static function (PDO $db): void {
    // Global onboarding metadata follows a commercial request, not an operational company table.
    $db->exec("CREATE TABLE IF NOT EXISTS commercial_demo_setup (
        request_id BIGINT UNSIGNED PRIMARY KEY,mode VARCHAR(12) NOT NULL DEFAULT 'unselected',
        version INT UNSIGNED NOT NULL DEFAULT 1,updated_by BIGINT UNSIGNED NOT NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        CONSTRAINT demo_setup_environment FOREIGN KEY(request_id) REFERENCES commercial_demo_environments(request_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS commercial_demo_setup_steps (
        request_id BIGINT UNSIGNED NOT NULL,step_key VARCHAR(30) NOT NULL,summary_json TEXT NOT NULL,
        updated_by BIGINT UNSIGNED NOT NULL,updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY(request_id,step_key),CONSTRAINT demo_setup_step_environment FOREIGN KEY(request_id) REFERENCES commercial_demo_environments(request_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
};
