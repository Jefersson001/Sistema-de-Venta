<?php
declare(strict_types=1);

/**
 * Producto consumible: mercancía que se compra, recibe y entrega, pero sin control
 * de disponibilidad (no reserva, puede quedar en negativo y no se cuenta en ajustes).
 * Solo agrega una columna con valor 0: los productos existentes siguen siendo almacenables.
 */
return static function (PDO $db): void {
    if(!$db->query("SHOW COLUMNS FROM inventory_products LIKE 'consumable'")->fetch())
        $db->exec('ALTER TABLE inventory_products ADD consumable TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER product_type');
};
