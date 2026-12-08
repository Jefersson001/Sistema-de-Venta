<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/php/auth-bootstrap.php';
require_once dirname(__DIR__,2).'/php/customer-receivables.php';
authPrivacyHeaders();
if($_SERVER['REQUEST_METHOD']!=='GET')authStop(405,'Método no admitido.',true);
$customer=accessId($_GET['customer_id']??null);if(!$customer)authStop(422,'Selecciona un cliente válido.',true);
$db=createDatabaseConnection();customerReceivablesAuthorize($db,$customer);
try{header('Content-Type: application/json; charset=utf-8');echo json_encode(customerReceivables($db,$customer,true),JSON_THROW_ON_ERROR);}
catch(Throwable $e){error_log('Saldo del cliente: '.$e->getMessage());authStop(503,'No se pudo consultar el saldo del cliente.',true);}
