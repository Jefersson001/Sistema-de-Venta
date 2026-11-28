<?php
declare(strict_types=1);

return static function (PDO $db): void {
    // Commercial platform data is global and deliberately not company-scoped.
    $columns=$db->query('SHOW COLUMNS FROM commercial_demo_requests')->fetchAll(PDO::FETCH_COLUMN);
    if(!in_array('updated_at',$columns,true))$db->exec('ALTER TABLE commercial_demo_requests ADD COLUMN updated_at DATETIME NULL');
    if(!in_array('rejection_reason',$columns,true))$db->exec('ALTER TABLE commercial_demo_requests ADD COLUMN rejection_reason TEXT NULL');
    $db->exec('UPDATE commercial_demo_requests d SET updated_at=COALESCE((SELECT MAX(created_at) FROM commercial_demo_events WHERE request_id=d.id),d.created_at) WHERE updated_at IS NULL');
    $columns=$db->query('SHOW COLUMNS FROM commercial_portal_accounts')->fetchAll(PDO::FETCH_COLUMN);
    if(!in_array('profile_version',$columns,true))$db->exec('ALTER TABLE commercial_portal_accounts ADD COLUMN profile_version INT UNSIGNED NOT NULL DEFAULT 1');
    $db->exec("CREATE TABLE IF NOT EXISTS commercial_platform_settings (
        id TINYINT UNSIGNED PRIMARY KEY,version INT UNSIGNED NOT NULL DEFAULT 1,
        enabled TINYINT NOT NULL DEFAULT 0,smtp_host VARCHAR(253) NOT NULL DEFAULT 'smtp.gmail.com',smtp_port INT NOT NULL DEFAULT 587,
        encryption VARCHAR(12) NOT NULL DEFAULT 'starttls',smtp_user VARCHAR(254) NOT NULL DEFAULT '',password_cipher TEXT NULL,
        from_email VARCHAR(254) NOT NULL DEFAULT '',from_name VARCHAR(160) NOT NULL DEFAULT 'Equipo Konta',public_url VARCHAR(500) NOT NULL DEFAULT ''
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec('INSERT IGNORE INTO commercial_platform_settings(id) VALUES(1)');
    $db->exec("CREATE TABLE IF NOT EXISTS commercial_password_resets (
        token_hash CHAR(64) PRIMARY KEY,account_type VARCHAR(12) NOT NULL,account_id BIGINT UNSIGNED NOT NULL,
        auth_version INT UNSIGNED NOT NULL,expires_at DATETIME NOT NULL,used_at DATETIME NULL,
        KEY commercial_reset_account(account_type,account_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS commercial_mail_outbox (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,dedupe_key VARCHAR(100) NOT NULL,recipient VARCHAR(254) NOT NULL,
        subject VARCHAR(180) NOT NULL,body_cipher MEDIUMTEXT NOT NULL,created_at DATETIME NOT NULL,
        attempts INT UNSIGNED NOT NULL DEFAULT 0,next_attempt_at DATETIME NULL,locked_until DATETIME NULL,sent_at DATETIME NULL,
        last_error VARCHAR(160) NULL,UNIQUE KEY commercial_mail_dedupe(dedupe_key),KEY commercial_mail_pending(sent_at,next_attempt_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Implementar cambios idempotentes: MySQL puede haber confirmado DDL antes de un fallo.
    // Para nuevas tablas de empresa, terminar con registerCompanyTable($db, 'nombre_tabla').
    // Una vez aplicada, conservar esta migración sin editarla; agregar otra para cambios nuevos.
};
