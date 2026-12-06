<?php
declare(strict_types=1);

/**
 * Ajustes de inventario (conteo físico).
 * - Ubicación virtual «Pérdidas de inventario» por empresa (location_type 'inventory').
 * - Documento de ajuste con sus líneas de conteo.
 * - Las diferencias se registran como operaciones 'adjustment' realizadas, enlazadas al ajuste.
 * Solo agrega valores de ENUM, columnas y tablas: el código anterior sigue funcionando.
 */
return static function (PDO $db): void {
    require_once dirname(__DIR__,2).'/company-schema.php';
    require_once dirname(__DIR__,2).'/access-schema.php';

    $enum=static function(string $table,string $column,string $value,string $definition) use ($db): void {
        $q=$db->prepare('SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
        $q->execute([$table,$column]);$type=(string)$q->fetchColumn();
        if($type!==''&&!str_contains($type,"'".$value."'"))$db->exec("ALTER TABLE `$table` MODIFY `$column` $definition");
    };
    $enum('inventory_locations','location_type','inventory',"ENUM('internal','customer','supplier','inventory') NOT NULL DEFAULT 'internal'");
    $enum('inventory_operations','operation_type','adjustment',"ENUM('delivery','receipt','internal','adjustment') NOT NULL");
    $enum('inventory_lot_moves','reason','adjustment',"ENUM('initial','movement','adjustment') NOT NULL");

    $db->exec("CREATE TABLE IF NOT EXISTS inventory_adjustments(
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(32) NULL,
        location_id INT UNSIGNED NOT NULL,
        adjustment_date DATE NOT NULL,
        reason VARCHAR(160) NOT NULL DEFAULT '',
        notes TEXT NOT NULL,
        status ENUM('draft','done','cancel') NOT NULL DEFAULT 'draft',
        version INT UNSIGNED NOT NULL DEFAULT 1,
        applied_at DATETIME NULL,
        UNIQUE KEY name(name),
        KEY adjustment_status(status,adjustment_date),
        FOREIGN KEY(location_id) REFERENCES inventory_locations(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS inventory_adjustment_lines(
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        adjustment_id INT UNSIGNED NOT NULL,
        position INT UNSIGNED NOT NULL DEFAULT 0,
        product_id INT UNSIGNED NOT NULL,
        lot_id INT UNSIGNED NULL,
        lot_name VARCHAR(100) COLLATE utf8mb4_bin NULL,
        expiration_date DATE NULL,
        theoretical_quantity DECIMAL(17,2) NOT NULL DEFAULT 0,
        counted_quantity DECIMAL(11,2) NULL,
        difference DECIMAL(17,2) NULL,
        KEY adjustment_line(adjustment_id,position),
        FOREIGN KEY(adjustment_id) REFERENCES inventory_adjustments(id) ON DELETE CASCADE,
        FOREIGN KEY(product_id) REFERENCES inventory_products(id),
        FOREIGN KEY(lot_id) REFERENCES inventory_lots(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    registerCompanyTable($db,'inventory_adjustments');
    registerCompanyTable($db,'inventory_adjustment_lines');

    if(!$db->query("SHOW COLUMNS FROM inventory_operations LIKE 'adjustment_id'")->fetch())
        $db->exec('ALTER TABLE inventory_operations ADD adjustment_id INT UNSIGNED NULL');
    if(!$db->query("SHOW INDEX FROM inventory_operations WHERE Key_name='inventory_operations_adjustment_id'")->fetch())
        $db->exec('ALTER TABLE inventory_operations ADD INDEX inventory_operations_adjustment_id(adjustment_id)');
    $q=$db->prepare("SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='inventory_operations' AND CONSTRAINT_NAME='inventory_operations_adjustment_fk'");$q->execute();
    if(!$q->fetchColumn())$db->exec('ALTER TABLE inventory_operations ADD CONSTRAINT inventory_operations_adjustment_fk FOREIGN KEY(adjustment_id) REFERENCES inventory_adjustments(id)');
    // Rebuild every tenant trigger so the new references also enforce company ownership.
    registerCompanyTable($db,'inventory_operations');

    // One virtual loss location per company, created in that company's context.
    $previous=$db->query('SELECT @nexo_company_id')->fetchColumn();
    try{
        foreach($db->query('SELECT id FROM business_company ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) as $company){
            $db->exec('SET @nexo_company_id='.(int)$company);
            $find=$db->prepare("SELECT 1 FROM inventory_locations WHERE company_id=? AND system_key='inventory_loss'");$find->execute([$company]);
            if(!$find->fetchColumn())$db->prepare("INSERT INTO inventory_locations(name,location_type,system_key,company_id) VALUES('Pérdidas de inventario','inventory','inventory_loss',?)")->execute([$company]);
        }
    }finally{
        $db->exec('SET @nexo_company_id='.($previous===null||$previous===false?'NULL':(int)$previous));
    }

    syncAccessPermissionCatalog($db);
    $grant=$db->prepare("INSERT IGNORE INTO access_group_permissions(group_id,permission_code,record_scope) VALUES(?,?,'all')");
    foreach($db->query("SELECT id,system_key FROM access_groups WHERE system_key IN ('administrator','inventory','readonly')")->fetchAll() as $group)
        foreach($group['system_key']==='readonly'?['read']:['read','create','edit','validate','cancel'] as $action)$grant->execute([$group['id'],'inventario.adjustments.'.$action]);
};
