<?php
declare(strict_types=1);

return static function (PDO $db): void {
    // Global commercial audit; spans the organization and its initial operational company.
    $db->exec("CREATE TABLE IF NOT EXISTS commercial_demo_activations (
        request_id BIGINT UNSIGNED PRIMARY KEY,organization_id BIGINT UNSIGNED NOT NULL,
        activated_by BIGINT UNSIGNED NOT NULL,duration_days INT UNSIGNED NOT NULL,
        starts_on DATE NOT NULL,ends_on DATE NOT NULL,validation_json LONGTEXT NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY demo_activation_org(organization_id),
        CONSTRAINT demo_activation_environment FOREIGN KEY(request_id) REFERENCES commercial_demo_environments(request_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
};
