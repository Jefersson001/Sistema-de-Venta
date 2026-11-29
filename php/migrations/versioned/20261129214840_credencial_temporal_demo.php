<?php
declare(strict_types=1);

return static function (PDO $db): void {
    if(!$db->query("SHOW COLUMNS FROM commercial_demo_environments LIKE 'initial_password_cipher'")->fetch()){
        $db->exec('ALTER TABLE commercial_demo_environments ADD COLUMN initial_password_cipher VARCHAR(255) NULL');
    }
};
