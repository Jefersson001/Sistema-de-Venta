<?php
declare(strict_types=1);
return static function(PDO $db): void {
    // Global platform configuration, independent of operational companies.
    $db->exec("CREATE TABLE IF NOT EXISTS commercial_mail_profiles (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,name VARCHAR(160) NOT NULL,
        version INT UNSIGNED NOT NULL DEFAULT 1,enabled TINYINT NOT NULL DEFAULT 0,
        smtp_host VARCHAR(253) NOT NULL,smtp_port INT NOT NULL,encryption VARCHAR(12) NOT NULL,
        smtp_user VARCHAR(254) NOT NULL,password_cipher TEXT NULL,from_email VARCHAR(254) NOT NULL,
        from_name VARCHAR(160) NOT NULL,public_url VARCHAR(500) NOT NULL,
        active_slot TINYINT GENERATED ALWAYS AS (CASE WHEN enabled<>0 THEN 1 ELSE NULL END) STORED,
        UNIQUE KEY commercial_mail_one_active(active_slot)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Stable lock also coordinates concurrent saves and idempotent migration retries.
    $db->beginTransaction();try {
        $db->query('SELECT id FROM commercial_platform_settings WHERE id=1 FOR UPDATE')->fetch();
        if(!(int)$db->query('SELECT COUNT(*) FROM commercial_mail_profiles')->fetchColumn()) {
            $db->exec("INSERT INTO commercial_mail_profiles(name,version,enabled,smtp_host,smtp_port,encryption,smtp_user,password_cipher,from_email,from_name,public_url) SELECT 'Correo principal',version,enabled,smtp_host,smtp_port,encryption,smtp_user,password_cipher,from_email,from_name,public_url FROM commercial_platform_settings WHERE id=1");
        }
        $db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
};
