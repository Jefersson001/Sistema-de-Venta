<?php
declare(strict_types=1);

return static function (PDO $db): void {
    // Global request metadata: a preference is not a grant to configure an ERP company.
    if(!$db->query("SHOW COLUMNS FROM commercial_demo_requests LIKE 'setup_preference'")->fetch())
        $db->exec('ALTER TABLE commercial_demo_requests ADD COLUMN setup_preference VARCHAR(12) NULL DEFAULT NULL');
};
