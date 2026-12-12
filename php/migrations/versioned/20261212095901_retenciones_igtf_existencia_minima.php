<?php
declare(strict_types=1);

/**
 * Fase 6 de Reportes: retenciones de IVA e ISLR, IGTF y existencia mínima.
 * - accounting_fiscal_settings: agente de retención de IVA e ISLR, porcentaje de IVA por defecto,
 *   próximos números de comprobante e IGTF (activo y porcentaje).
 * - accounting_islr_concepts: conceptos de retención de ISLR con su porcentaje y sustraendo.
 * - accounting_withholdings: comprobantes de retención emitidos (proveedores) o recibidos (clientes).
 *   Cada uno se aplica a su factura con un pago interno de la cuenta «Retenciones», que no mueve caja.
 * - accounting_payment_accounts.account_type admite 'withholding' para esa cuenta interna.
 * - accounting_payments.igtf_amount / igtf_rate: IGTF cobrado o pagado junto con un pago en divisas.
 * - inventory_products.min_quantity: existencia mínima para el reporte de productos bajo mínimo.
 * Solo agrega columnas, tablas y un valor de ENUM: el código anterior los ignora.
 */
return static function (PDO $db): void {
    require_once dirname(__DIR__,2).'/company-schema.php';
    $column=static function(string $table,string $name,string $definition)use($db):void{
        if($db->query("SHOW TABLES LIKE '$table'")->fetch()&&!$db->query("SHOW COLUMNS FROM $table LIKE '$name'")->fetch())$db->exec("ALTER TABLE $table ADD $name $definition");
    };
    foreach([
        'vat_agent'=>'TINYINT(1) NOT NULL DEFAULT 0',
        'vat_rate'=>'DECIMAL(5,2) NOT NULL DEFAULT 75.00',
        'vat_next'=>'BIGINT UNSIGNED NOT NULL DEFAULT 1',
        'islr_agent'=>'TINYINT(1) NOT NULL DEFAULT 0',
        'islr_next'=>'BIGINT UNSIGNED NOT NULL DEFAULT 1',
        'igtf_enabled'=>'TINYINT(1) NOT NULL DEFAULT 0',
        'igtf_rate'=>'DECIMAL(5,2) NOT NULL DEFAULT 3.00',
    ] as $name=>$definition)$column('accounting_fiscal_settings',$name,$definition);

    if($db->query("SHOW TABLES LIKE 'accounting_payment_accounts'")->fetch()){
        $type=$db->query("SHOW COLUMNS FROM accounting_payment_accounts LIKE 'account_type'")->fetch();
        if($type&&!str_contains((string)$type['Type'],'withholding'))
            $db->exec("ALTER TABLE accounting_payment_accounts MODIFY account_type ENUM('cash','bank','withholding') NOT NULL");
    }
    $column('accounting_payments','igtf_amount','DECIMAL(18,2) NULL');
    $column('accounting_payments','igtf_rate','DECIMAL(5,2) NULL');
    $column('inventory_products','min_quantity','DECIMAL(12,2) NULL');

    $db->exec("CREATE TABLE IF NOT EXISTS accounting_islr_concepts (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        code VARCHAR(10) NOT NULL DEFAULT '',
        name VARCHAR(160) NOT NULL,
        rate DECIMAL(5,2) NOT NULL,
        subtrahend DECIMAL(18,2) NOT NULL DEFAULT 0.00,
        active TINYINT(1) NOT NULL DEFAULT 1,
        version INT UNSIGNED NOT NULL DEFAULT 1
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    registerCompanyTable($db,'accounting_islr_concepts');
    if(!$db->query("SHOW INDEX FROM accounting_islr_concepts WHERE Key_name='islr_concept_name'")->fetch())
        $db->exec('ALTER TABLE accounting_islr_concepts ADD UNIQUE KEY islr_concept_name(company_id,name)');

    $db->exec("CREATE TABLE IF NOT EXISTS accounting_withholdings (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        kind ENUM('vat','islr') NOT NULL,
        invoice_type ENUM('customer','supplier') NOT NULL,
        invoice_id INT UNSIGNED NOT NULL,
        payment_id INT UNSIGNED NULL,
        contact_id INT UNSIGNED NOT NULL,
        number VARCHAR(40) NOT NULL,
        withholding_date DATE NOT NULL,
        currency_code CHAR(3) NOT NULL,
        base_amount DECIMAL(18,2) NOT NULL DEFAULT 0.00,
        tax_amount DECIMAL(18,2) NOT NULL DEFAULT 0.00,
        rate DECIMAL(5,2) NOT NULL,
        subtrahend DECIMAL(18,2) NOT NULL DEFAULT 0.00,
        amount DECIMAL(18,2) NOT NULL,
        concept_id INT UNSIGNED NULL,
        concept_name VARCHAR(160) NULL,
        status ENUM('posted','cancel') NOT NULL DEFAULT 'posted',
        cancel_reason VARCHAR(255) NULL,
        version INT UNSIGNED NOT NULL DEFAULT 1,
        KEY withholding_invoice(invoice_id,kind,status),
        KEY withholding_date(withholding_date),
        KEY withholding_payment(payment_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    registerCompanyTable($db,'accounting_withholdings');
    if(!$db->query("SHOW INDEX FROM accounting_withholdings WHERE Key_name='withholding_number'")->fetch())
        $db->exec('ALTER TABLE accounting_withholdings ADD UNIQUE KEY withholding_number(company_id,kind,invoice_type,contact_id,number)');
};
