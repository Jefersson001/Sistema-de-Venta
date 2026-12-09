<?php
declare(strict_types=1);

/**
 * Producción, etapa 2.
 * - Kits: listas de tipo 'kit' para productos consumibles (platos). Al validar su entrega se
 *   consumen los ingredientes con una operación 'production' enlazada a la entrega
 *   (inventory_operations.kit_origin_id). Lo que falta se registra en production_kit_shortages.
 * - Merma y subproductos: cantidad realmente producida, subproductos en la lista y en la orden
 *   con su parte del costo.
 * - Reservas y producción parcial: la orden confirmada reserva sus componentes en una operación
 *   lista (consume_operation_id); producir una parte crea una orden por el resto (backorder_of_id).
 * Solo agrega columnas, tablas y permisos: el código anterior sigue funcionando.
 */
return static function (PDO $db): void {
    require_once dirname(__DIR__,2).'/company-schema.php';
    require_once dirname(__DIR__,2).'/access-schema.php';

    $column=static function(string $table,string $name,string $definition) use ($db): void {
        if(!$db->query("SHOW COLUMNS FROM `$table` LIKE '$name'")->fetch())$db->exec("ALTER TABLE `$table` ADD `$name` $definition");
    };
    $foreign=static function(string $table,string $name,string $definition) use ($db): void {
        $q=$db->prepare('SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME=? AND CONSTRAINT_NAME=?');$q->execute([$table,$name]);
        if(!$q->fetchColumn())$db->exec("ALTER TABLE `$table` ADD CONSTRAINT `$name` $definition");
    };

    $column('production_boms','bom_type',"ENUM('normal','kit') NOT NULL DEFAULT 'normal' AFTER product_id");
    $column('production_orders','produced_quantity','DECIMAL(11,2) NULL AFTER quantity');
    $column('production_orders','backorder_of_id','INT UNSIGNED NULL');
    $column('production_orders','consume_operation_id','INT UNSIGNED NULL');
    $foreign('production_orders','production_orders_backorder_fk','FOREIGN KEY(backorder_of_id) REFERENCES production_orders(id)');
    $foreign('production_orders','production_orders_consume_fk','FOREIGN KEY(consume_operation_id) REFERENCES inventory_operations(id)');
    $column('inventory_operations','kit_origin_id','INT UNSIGNED NULL');
    $foreign('inventory_operations','inventory_operations_kit_origin_fk','FOREIGN KEY(kit_origin_id) REFERENCES inventory_operations(id)');

    $db->exec("CREATE TABLE IF NOT EXISTS production_bom_byproducts(
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        bom_id INT UNSIGNED NOT NULL,
        position INT UNSIGNED NOT NULL DEFAULT 0,
        product_id INT UNSIGNED NOT NULL,
        quantity DECIMAL(11,2) NOT NULL,
        cost_share DECIMAL(5,2) NOT NULL DEFAULT 0,
        KEY production_bom_byproduct(bom_id,position),
        FOREIGN KEY(bom_id) REFERENCES production_boms(id) ON DELETE CASCADE,
        FOREIGN KEY(product_id) REFERENCES inventory_products(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS production_order_byproducts(
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        order_id INT UNSIGNED NOT NULL,
        position INT UNSIGNED NOT NULL DEFAULT 0,
        product_id INT UNSIGNED NOT NULL,
        quantity DECIMAL(11,2) NOT NULL,
        produced_quantity DECIMAL(11,2) NULL,
        cost_share DECIMAL(5,2) NOT NULL DEFAULT 0,
        unit_cost DECIMAL(12,2) NULL,
        KEY production_order_byproduct(order_id,position),
        FOREIGN KEY(order_id) REFERENCES production_orders(id) ON DELETE CASCADE,
        FOREIGN KEY(product_id) REFERENCES inventory_products(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS production_kit_shortages(
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        operation_id INT UNSIGNED NOT NULL,
        kit_product_id INT UNSIGNED NOT NULL,
        product_id INT UNSIGNED NOT NULL,
        location_id INT UNSIGNED NOT NULL,
        quantity DECIMAL(11,2) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        resolved_at DATETIME NULL,
        resolved_by INT UNSIGNED NULL,
        KEY production_kit_shortage_open(resolved_at,id),
        FOREIGN KEY(operation_id) REFERENCES inventory_operations(id),
        FOREIGN KEY(kit_product_id) REFERENCES inventory_products(id),
        FOREIGN KEY(product_id) REFERENCES inventory_products(id),
        FOREIGN KEY(location_id) REFERENCES inventory_locations(id),
        FOREIGN KEY(resolved_by) REFERENCES auth_users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Rebuild every tenant trigger so the new references also enforce company ownership.
    foreach(['production_bom_byproducts','production_order_byproducts','production_kit_shortages','production_boms','production_orders','inventory_operations'] as $table)registerCompanyTable($db,$table);

    syncAccessPermissionCatalog($db);
    $grant=$db->prepare("INSERT IGNORE INTO access_group_permissions(group_id,permission_code,record_scope) VALUES(?,'produccion.orders.reserve','all')");
    foreach($db->query("SELECT id FROM access_groups WHERE system_key='administrator'")->fetchAll(PDO::FETCH_COLUMN) as $group)$grant->execute([$group]);
};
