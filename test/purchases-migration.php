<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
require_once dirname(__DIR__).'/php/migration-runner.php';
require_once dirname(__DIR__).'/php/access-schema.php';
$db=migrationConnection();$name='nexo_purchase_test_'.bin2hex(random_bytes(8));
try{
    $db->exec('CREATE DATABASE `'.$name.'` CHARACTER SET utf8mb4');$db->exec('USE `'.$name.'`');
    installAccessGroups($db);
    $db->exec("CREATE TABLE purchase_orders(id INT PRIMARY KEY,name VARCHAR(80),total_amount DECIMAL(14,2))");
    $db->exec("INSERT INTO purchase_orders VALUES(1,'COMPRA-PREVIA',123.45)");
    foreach(['company_mail_settings','company_whatsapp_settings'] as $table){
        $db->exec("CREATE TABLE $table(company_id INT PRIMARY KEY,message_template TEXT,password_cipher TEXT)");
        $db->exec("INSERT INTO $table VALUES(1,'Mensaje previo {cliente}','credencial-previa')");
    }
    // MySQL may commit the first DDL before a failed attempt; resume safely.
    $db->exec("ALTER TABLE purchase_orders ADD supplier_reference VARCHAR(160) NOT NULL DEFAULT ''");
    $migration=require dirname(__DIR__).'/php/migrations/versioned/20261205141846_completar_gestion_compras.php';$migration($db);
    if($db->query('SELECT total_amount FROM purchase_orders WHERE id=1')->fetchColumn()!=='123.45')throw new RuntimeException('Existing purchase changed.');
    $db->exec("UPDATE purchase_orders SET supplier_reference='REF-QA',notes='Nota conservada',buyer_id=12,expected_date='2026-12-10'");
    foreach(['company_mail_settings','company_whatsapp_settings'] as $table)$db->exec("UPDATE $table SET message_template_purchase='Compra personalizada',message_template_receipt='Recepción personalizada'");
    $tables=['purchase_orders','company_mail_settings','company_whatsapp_settings'];$before=[];
    foreach($tables as $table)$before[$table]=$db->query('SELECT * FROM '.$table)->fetchAll();
    $migration($db);$migration($db);
    foreach($tables as $table)if($before[$table]!==$db->query('SELECT * FROM '.$table)->fetchAll())throw new RuntimeException('Repeated migration modified '.$table);
    echo "PASS: purchase migration resumes partial DDL, preserves prior orders, credentials and customized templates, and tolerates repeated execution.\n";
}finally{$db->exec('DROP DATABASE IF EXISTS `'.$name.'`');}
