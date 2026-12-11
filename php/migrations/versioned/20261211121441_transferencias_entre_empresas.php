<?php
declare(strict_types=1);

/**
 * Transferencias de inventario entre empresas.
 * - inventory_operations.intercompany_role: 'out' en la empresa que envía, 'in' en la que recibe.
 * - intercompany_company_id: la otra empresa (destino para 'out', origen para 'in').
 * - intercompany_location_id: ubicación interna elegida en la empresa de destino (solo 'out').
 * - intercompany_operation_id: el traslado enlazado de la otra empresa.
 * Las ubicaciones «Tránsito entre empresas» se crean por empresa cuando se usan por primera vez.
 * Solo agrega columnas: el código anterior las ignora y sigue funcionando.
 */
return static function (PDO $db): void {
    if(!$db->query("SHOW TABLES LIKE 'inventory_operations'")->fetch())return;
    $columns=[
        'intercompany_role'=>"ENUM('out','in') NULL",
        'intercompany_company_id'=>'INT UNSIGNED NULL',
        'intercompany_location_id'=>'INT UNSIGNED NULL',
        'intercompany_operation_id'=>'INT UNSIGNED NULL',
    ];
    foreach($columns as $name=>$definition)
        if(!$db->query("SHOW COLUMNS FROM inventory_operations LIKE '$name'")->fetch())$db->exec("ALTER TABLE inventory_operations ADD $name $definition");
    if(!$db->query("SHOW INDEX FROM inventory_operations WHERE Key_name='intercompany_operation'")->fetch())
        $db->exec('ALTER TABLE inventory_operations ADD INDEX intercompany_operation(intercompany_operation_id)');
    // The other company is a shared record: it may be referenced, but its business rows stay private.
    $fk=$db->query("SELECT 1 FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='inventory_operations' AND COLUMN_NAME='intercompany_company_id' AND REFERENCED_TABLE_NAME='business_company'")->fetch();
    if(!$fk)$db->exec('ALTER TABLE inventory_operations ADD CONSTRAINT inventory_operation_intercompany FOREIGN KEY(intercompany_company_id) REFERENCES business_company(id) ON DELETE SET NULL');
};
