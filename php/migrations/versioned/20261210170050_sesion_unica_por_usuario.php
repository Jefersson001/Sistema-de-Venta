<?php
declare(strict_types=1);

/**
 * Sesión única por usuario.
 * - auth_users.single_session (1 por defecto): el usuario no puede iniciar sesión en otro
 *   dispositivo mientras tenga una sesión activa. Los usuarios existentes quedan con la
 *   restricción activada; el administrador puede desactivarla por usuario.
 * - Columnas de la sesión activa: huella del token, versión de acceso con la que se abrió,
 *   inicio, última actividad, dirección IP y navegador.
 * Solo agrega columnas: el código anterior las ignora y sigue funcionando.
 */
return static function (PDO $db): void {
    if(!$db->query("SHOW TABLES LIKE 'auth_users'")->fetch())return;
    $columns=[
        'single_session'=>'TINYINT(1) NOT NULL DEFAULT 1',
        'session_token_hash'=>'CHAR(64) NULL',
        'session_auth_version'=>'INT UNSIGNED NULL',
        'session_started'=>'BIGINT UNSIGNED NULL',
        'session_seen'=>'BIGINT UNSIGNED NULL',
        'session_ip'=>'VARCHAR(45) NULL',
        'session_agent'=>'VARCHAR(255) NULL',
    ];
    foreach($columns as $name=>$definition)
        if(!$db->query("SHOW COLUMNS FROM auth_users LIKE '$name'")->fetch())$db->exec("ALTER TABLE auth_users ADD $name $definition");
};
