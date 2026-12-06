<?php
declare(strict_types=1);

/**
 * Atributos de variantes (Talla, Color…) con sus valores, y los valores que tiene cada variante.
 * Permiten generar todas las combinaciones de un producto sin repetirlas.
 * Solo agrega tablas; las variantes existentes siguen funcionando sin atributos.
 */
return static function (PDO $db): void {
    require_once dirname(__DIR__,2).'/company-schema.php';
    $db->exec("CREATE TABLE IF NOT EXISTS inventory_attributes(
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(80) NOT NULL,
        version INT UNSIGNED NOT NULL DEFAULT 1,
        UNIQUE KEY attribute_name(name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS inventory_attribute_values(
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        attribute_id INT UNSIGNED NOT NULL,
        name VARCHAR(80) NOT NULL,
        position INT UNSIGNED NOT NULL DEFAULT 0,
        UNIQUE KEY attribute_value_name(attribute_id,name),
        FOREIGN KEY(attribute_id) REFERENCES inventory_attributes(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS inventory_variant_values(
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        product_id INT UNSIGNED NOT NULL,
        attribute_id INT UNSIGNED NOT NULL,
        value_id INT UNSIGNED NOT NULL,
        UNIQUE KEY variant_attribute(product_id,attribute_id),
        FOREIGN KEY(product_id) REFERENCES inventory_products(id) ON DELETE CASCADE,
        FOREIGN KEY(attribute_id) REFERENCES inventory_attributes(id),
        FOREIGN KEY(value_id) REFERENCES inventory_attribute_values(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    foreach(['inventory_attributes','inventory_attribute_values','inventory_variant_values'] as $table)registerCompanyTable($db,$table);
};
