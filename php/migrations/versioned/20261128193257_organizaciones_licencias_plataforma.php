<?php
declare(strict_types=1);

return static function (PDO $db): void {
    // Platform identities and contracts span companies; intentionally not company tables.
    $db->exec("CREATE TABLE IF NOT EXISTS platform_organizations (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,name VARCHAR(160) NOT NULL,
        companies_created INT UNSIGNED NOT NULL DEFAULT 0,created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS platform_licenses (
        organization_id BIGINT UNSIGNED PRIMARY KEY,version INT UNSIGNED NOT NULL DEFAULT 1,
        license_type VARCHAR(20) NOT NULL DEFAULT 'demo',state VARCHAR(20) NOT NULL DEFAULT 'pending',
        starts_on DATE NULL,ends_on DATE NULL,duration_days INT UNSIGNED NOT NULL DEFAULT 15,
        company_limit INT UNSIGNED NOT NULL DEFAULT 1,user_limit INT UNSIGNED NOT NULL DEFAULT 3,
        modules_json TEXT NOT NULL,updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        CONSTRAINT platform_license_org FOREIGN KEY(organization_id) REFERENCES platform_organizations(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS platform_license_history (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,organization_id BIGINT UNSIGNED NOT NULL,
        actor_id BIGINT UNSIGNED NULL,event VARCHAR(30) NOT NULL,snapshot_json LONGTEXT NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,KEY platform_history_org(organization_id,id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    foreach(['business_company','auth_users','access_groups'] as $table) {
        if(!$db->query("SHOW COLUMNS FROM `$table` LIKE 'organization_id'")->fetch())
            $db->exec("ALTER TABLE `$table` ADD organization_id BIGINT UNSIGNED NOT NULL DEFAULT 1, ADD KEY platform_organization(organization_id)");
    }
    if(!$db->query("SHOW COLUMNS FROM auth_users LIKE 'platform_owner'")->fetch())
        $db->exec('ALTER TABLE auth_users ADD platform_owner TINYINT NOT NULL DEFAULT 0');
    $db->exec("INSERT IGNORE INTO platform_organizations(id,name) VALUES(1,'Organización de pruebas')");
    $db->exec('UPDATE platform_organizations SET companies_created=GREATEST(companies_created,(SELECT COUNT(*) FROM business_company WHERE organization_id=1)) WHERE id=1');
    $modules=['dashboard','contactos','ventas','venta_directa','compras','compra_directa','inventario','contabilidad','restaurante','ajustes'];
    $db->prepare("INSERT IGNORE INTO platform_licenses(organization_id,license_type,state,company_limit,user_limit,modules_json) VALUES(1,'internal','active',100000,100000,?)")
        ->execute([json_encode($modules)]);
    $db->exec('UPDATE access_groups SET organization_id=0 WHERE system_key IS NOT NULL');
    $indexes=[];foreach($db->query('SHOW INDEX FROM access_groups')->fetchAll(PDO::FETCH_ASSOC) as $index){
        if((int)$index['Non_unique']===0)$indexes[$index['Key_name']][(int)$index['Seq_in_index']]=$index['Column_name'];
    }
    foreach($indexes as $name=>$columns)if(array_values($columns)===['name']){
        if(!preg_match('/^[a-zA-Z0-9_]+$/D',$name))throw new RuntimeException('Índice de grupos no válido.');
        $db->exec("ALTER TABLE access_groups DROP INDEX `$name`");
        unset($indexes[$name]);
    }
    if(!isset($indexes['platform_group_name']))$db->exec('ALTER TABLE access_groups ADD UNIQUE KEY platform_group_name(organization_id,name)');
    // Exactly one existing active administrator becomes owner; other administrators remain tenants.
    if(!(int)$db->query('SELECT COUNT(*) FROM auth_users WHERE platform_owner=1')->fetchColumn()) {
        $owner=$db->query("SELECT MIN(u.id) FROM auth_users u JOIN auth_user_groups ug ON ug.user_id=u.id JOIN access_groups g ON g.id=ug.group_id WHERE u.active=1 AND g.system_key='administrator' AND g.active=1")->fetchColumn();
        if($owner)$db->prepare('UPDATE auth_users SET platform_owner=1 WHERE id=?')->execute([$owner]);
    }
};
