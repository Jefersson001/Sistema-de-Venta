<?php
declare(strict_types=1);

/**
 * Módulo Producción (etapa 1): listas de materiales y órdenes de producción.
 * - Listas de materiales: producto terminado, cantidad que rinde y componentes.
 * - Órdenes de producción: Borrador → Confirmada → Terminada (o Cancelada).
 * - Al terminar, el consumo y el producto terminado se registran como operaciones
 *   'production' realizadas contra la ubicación virtual «Producción» de cada empresa.
 * - Permisos del módulo para Administrador (todo) y Solo consulta (consultar), y el
 *   módulo habilitado en las licencias internas.
 * Solo agrega valores de ENUM, columnas, tablas y datos: el código anterior sigue funcionando.
 */
return static function (PDO $db): void {
    require_once dirname(__DIR__,2).'/company-schema.php';
    require_once dirname(__DIR__,2).'/access-schema.php';

    $enum=static function(string $table,string $column,string $value,string $definition) use ($db): void {
        $q=$db->prepare('SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
        $q->execute([$table,$column]);$type=(string)$q->fetchColumn();
        if($type!==''&&!str_contains($type,"'".$value."'"))$db->exec("ALTER TABLE `$table` MODIFY `$column` $definition");
    };
    $enum('inventory_operations','operation_type','production',"ENUM('delivery','receipt','internal','adjustment','production') NOT NULL");

    $db->exec("CREATE TABLE IF NOT EXISTS production_boms(
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        product_id INT UNSIGNED NOT NULL,
        reference VARCHAR(64) NOT NULL DEFAULT '',
        quantity DECIMAL(11,2) NOT NULL DEFAULT 1,
        notes TEXT NOT NULL,
        active TINYINT(1) NOT NULL DEFAULT 1,
        version INT UNSIGNED NOT NULL DEFAULT 1,
        KEY production_bom_product(product_id,active),
        FOREIGN KEY(product_id) REFERENCES inventory_products(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS production_bom_lines(
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        bom_id INT UNSIGNED NOT NULL,
        position INT UNSIGNED NOT NULL DEFAULT 0,
        product_id INT UNSIGNED NOT NULL,
        quantity DECIMAL(11,2) NOT NULL,
        KEY production_bom_line(bom_id,position),
        FOREIGN KEY(bom_id) REFERENCES production_boms(id) ON DELETE CASCADE,
        FOREIGN KEY(product_id) REFERENCES inventory_products(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS production_orders(
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(32) NULL,
        bom_id INT UNSIGNED NULL,
        product_id INT UNSIGNED NOT NULL,
        quantity DECIMAL(11,2) NOT NULL,
        status ENUM('draft','confirmed','done','cancel') NOT NULL DEFAULT 'draft',
        scheduled_date DATE NOT NULL,
        component_location_id INT UNSIGNED NOT NULL,
        finished_location_id INT UNSIGNED NOT NULL,
        lot_name VARCHAR(100) COLLATE utf8mb4_bin NULL,
        expiration_date DATE NULL,
        lot_id INT UNSIGNED NULL,
        notes TEXT NOT NULL,
        total_cost DECIMAL(14,2) NULL,
        unit_cost DECIMAL(12,2) NULL,
        version INT UNSIGNED NOT NULL DEFAULT 1,
        confirmed_at DATETIME NULL,
        done_at DATETIME NULL,
        UNIQUE KEY name(name),
        KEY production_order_status(status,scheduled_date),
        FOREIGN KEY(bom_id) REFERENCES production_boms(id),
        FOREIGN KEY(product_id) REFERENCES inventory_products(id),
        FOREIGN KEY(component_location_id) REFERENCES inventory_locations(id),
        FOREIGN KEY(finished_location_id) REFERENCES inventory_locations(id),
        FOREIGN KEY(lot_id) REFERENCES inventory_lots(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS production_order_lines(
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        order_id INT UNSIGNED NOT NULL,
        position INT UNSIGNED NOT NULL DEFAULT 0,
        product_id INT UNSIGNED NOT NULL,
        quantity DECIMAL(11,2) NOT NULL,
        consumed_quantity DECIMAL(11,2) NULL,
        unit_cost DECIMAL(12,2) NULL,
        KEY production_order_line(order_id,position),
        FOREIGN KEY(order_id) REFERENCES production_orders(id) ON DELETE CASCADE,
        FOREIGN KEY(product_id) REFERENCES inventory_products(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    foreach(['production_boms','production_bom_lines','production_orders','production_order_lines'] as $table)registerCompanyTable($db,$table);

    if(!$db->query("SHOW COLUMNS FROM inventory_operations LIKE 'production_order_id'")->fetch())
        $db->exec('ALTER TABLE inventory_operations ADD production_order_id INT UNSIGNED NULL');
    if(!$db->query("SHOW INDEX FROM inventory_operations WHERE Key_name='inventory_operations_production_order_id'")->fetch())
        $db->exec('ALTER TABLE inventory_operations ADD INDEX inventory_operations_production_order_id(production_order_id)');
    $q=$db->prepare("SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='inventory_operations' AND CONSTRAINT_NAME='inventory_operations_production_fk'");$q->execute();
    if(!$q->fetchColumn())$db->exec('ALTER TABLE inventory_operations ADD CONSTRAINT inventory_operations_production_fk FOREIGN KEY(production_order_id) REFERENCES production_orders(id)');
    // Rebuild every tenant trigger so the new references also enforce company ownership.
    registerCompanyTable($db,'inventory_operations');

    // One virtual production location per company, created in that company's context.
    $previous=$db->query('SELECT @nexo_company_id')->fetchColumn();
    try{
        foreach($db->query('SELECT id FROM business_company ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) as $company){
            $db->exec('SET @nexo_company_id='.(int)$company);
            $find=$db->prepare("SELECT 1 FROM inventory_locations WHERE company_id=? AND system_key='production'");$find->execute([$company]);
            if(!$find->fetchColumn())$db->prepare("INSERT INTO inventory_locations(name,location_type,system_key,company_id) VALUES('Producción','inventory','production',?)")->execute([$company]);
        }
    }finally{
        $db->exec('SET @nexo_company_id='.($previous===null||$previous===false?'NULL':(int)$previous));
    }

    syncAccessPermissionCatalog($db);
    $grant=$db->prepare("INSERT IGNORE INTO access_group_permissions(group_id,permission_code,record_scope) VALUES(?,?,'all')");
    $actions=['boms'=>['read','create','edit','archive'],'orders'=>['read','create','edit','confirm','validate','cancel']];
    foreach($db->query("SELECT id,system_key FROM access_groups WHERE system_key IN ('administrator','readonly')")->fetchAll() as $group)
        foreach($actions as $resource=>$list)foreach($group['system_key']==='readonly'?['read']:$list as $action)$grant->execute([$group['id'],'produccion.'.$resource.'.'.$action]);

    // Internal licenses include every module; commercial and demo licenses are edited by the platform owner.
    if($db->query("SHOW TABLES LIKE 'platform_licenses'")->fetch()){
        $update=$db->prepare('UPDATE platform_licenses SET modules_json=? WHERE organization_id=?');
        foreach($db->query("SELECT organization_id,modules_json FROM platform_licenses WHERE license_type='internal'")->fetchAll() as $license){
            $modules=json_decode((string)$license['modules_json'],true);
            if(!is_array($modules)||in_array('produccion',$modules,true))continue;
            $modules[]='produccion';$update->execute([json_encode(array_values($modules),JSON_THROW_ON_ERROR),$license['organization_id']]);
        }
    }
};
