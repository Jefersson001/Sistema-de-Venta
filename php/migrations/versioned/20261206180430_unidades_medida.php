<?php
declare(strict_types=1);

/**
 * Unidades de medida, al estilo de Odoo.
 * - Catálogo por empresa con categorías (Unidades, Peso, Volumen, Longitud) y un factor
 *   respecto de la unidad de referencia de su categoría.
 * - Producto: unidad de inventario/venta y unidad de compra (misma categoría).
 * - Línea de compra: unidad y factor congelados al guardar; cantidad y precio quedan en
 *   la unidad de compra y la recepción convierte a la unidad del producto.
 * Productos y compras existentes quedan en «Unidad» con factor 1: su comportamiento no cambia.
 */
return static function (PDO $db): void {
    require_once dirname(__DIR__,2).'/company-schema.php';
    $db->exec("CREATE TABLE IF NOT EXISTS inventory_uoms(
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(60) NOT NULL,
        category VARCHAR(40) NOT NULL,
        factor DECIMAL(16,6) NOT NULL DEFAULT 1,
        active TINYINT UNSIGNED NOT NULL DEFAULT 1,
        system_key VARCHAR(32) NULL,
        version INT UNSIGNED NOT NULL DEFAULT 1,
        UNIQUE KEY uom_name(name),
        UNIQUE KEY uom_system_key(system_key),
        CHECK(factor>0)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    registerCompanyTable($db,'inventory_uoms');
    foreach(['uom_id','purchase_uom_id'] as $column){
        if(!$db->query("SHOW COLUMNS FROM inventory_products LIKE '$column'")->fetch())$db->exec("ALTER TABLE inventory_products ADD $column INT UNSIGNED NULL");
        $constraint='inventory_products_'.$column.'_fk';
        $q=$db->prepare("SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='inventory_products' AND CONSTRAINT_NAME=?");$q->execute([$constraint]);
        if(!$q->fetchColumn())$db->exec("ALTER TABLE inventory_products ADD CONSTRAINT $constraint FOREIGN KEY($column) REFERENCES inventory_uoms(id)");
    }
    if(!$db->query("SHOW COLUMNS FROM purchase_order_lines LIKE 'uom_id'")->fetch())$db->exec('ALTER TABLE purchase_order_lines ADD uom_id INT UNSIGNED NULL');
    if(!$db->query("SHOW COLUMNS FROM purchase_order_lines LIKE 'uom_factor'")->fetch())$db->exec('ALTER TABLE purchase_order_lines ADD uom_factor DECIMAL(16,6) NOT NULL DEFAULT 1');
    $q=$db->query("SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='purchase_order_lines' AND CONSTRAINT_NAME='purchase_order_lines_uom_fk'");
    if(!$q->fetchColumn())$db->exec('ALTER TABLE purchase_order_lines ADD CONSTRAINT purchase_order_lines_uom_fk FOREIGN KEY(uom_id) REFERENCES inventory_uoms(id)');
    // Rebuild tenant triggers so the new references also enforce company ownership.
    registerCompanyTable($db,'inventory_products');registerCompanyTable($db,'purchase_order_lines');

    $previous=$db->query('SELECT @nexo_company_id')->fetchColumn();
    try{
        foreach($db->query('SELECT id FROM business_company ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) as $company){
            $db->exec('SET @nexo_company_id='.(int)$company);
            $find=$db->prepare('SELECT id FROM inventory_uoms WHERE company_id=? AND (system_key=? OR name=?) ORDER BY system_key IS NULL,id LIMIT 1');
            $insert=$db->prepare('INSERT INTO inventory_uoms(name,category,factor,system_key,company_id) VALUES(?,?,?,?,?)');
            $unit=null;
            foreach([['unit','Unidad','Unidades','1'],['dozen','Docena','Unidades','12'],['kg','Kilogramo','Peso','1'],['g','Gramo','Peso','0.001'],['lb','Libra','Peso','0.453592'],
                ['l','Litro','Volumen','1'],['ml','Mililitro','Volumen','0.001'],['gal','Galón','Volumen','3.785411'],['m','Metro','Longitud','1'],['cm','Centímetro','Longitud','0.01']] as [$key,$name,$category,$factor]){
                $find->execute([$company,$key,$name]);$id=$find->fetchColumn();
                if(!$id){$insert->execute([$name,$category,$factor,$key,$company]);$id=$db->lastInsertId();}
                if($key==='unit')$unit=(int)$id;
            }
            $db->prepare('UPDATE inventory_products SET uom_id=? WHERE company_id=? AND uom_id IS NULL')->execute([$unit,$company]);
        }
    }finally{
        $db->exec('SET @nexo_company_id='.($previous===null||$previous===false?'NULL':(int)$previous));
    }
};
