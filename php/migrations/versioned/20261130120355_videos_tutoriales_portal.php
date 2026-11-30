<?php
declare(strict_types=1);

return static function (PDO $db): void {
    // Global portal training library, deliberately independent of operational companies.
    $db->exec("CREATE TABLE IF NOT EXISTS commercial_tutorial_sections (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, title VARCHAR(160) NOT NULL,
        description TEXT NOT NULL, requires_demo TINYINT UNSIGNED NOT NULL DEFAULT 1,
        active TINYINT UNSIGNED NOT NULL DEFAULT 1, sort_order INT UNSIGNED NOT NULL DEFAULT 0,
        version INT UNSIGNED NOT NULL DEFAULT 1, updated_by BIGINT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS commercial_tutorial_videos (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, section_id BIGINT UNSIGNED NOT NULL,
        title VARCHAR(160) NOT NULL, description TEXT NOT NULL,
        requires_demo TINYINT UNSIGNED NOT NULL DEFAULT 1, active TINYINT UNSIGNED NOT NULL DEFAULT 1,
        sort_order INT UNSIGNED NOT NULL DEFAULT 0, source_type VARCHAR(12) NOT NULL,
        external_id VARCHAR(32) NULL, file_key CHAR(64) NULL, original_name VARCHAR(255) NULL,
        mime_type VARCHAR(64) NULL, byte_size BIGINT UNSIGNED NULL,
        version INT UNSIGNED NOT NULL DEFAULT 1, updated_by BIGINT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY tutorial_section_order(section_id,sort_order,id),
        CONSTRAINT tutorial_video_section FOREIGN KEY(section_id) REFERENCES commercial_tutorial_sections(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
};
