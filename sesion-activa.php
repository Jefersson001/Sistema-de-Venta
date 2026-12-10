<?php
declare(strict_types=1);
// Aviso de página abierta: mantiene reservada la sesión única sin contar como actividad del usuario.
require_once __DIR__.'/php/auth.php';
authPrivacyHeaders();header('Content-Type: application/json; charset=utf-8');
if($_SERVER['REQUEST_METHOD']!=='POST'){header('Allow: POST');http_response_code(405);echo '{"active":false}';exit;}
try{$active=authTouchSession();}
catch(Throwable $exception){error_log('Aviso de sesión: '.$exception->getMessage());http_response_code(503);echo '{"active":false}';exit;}
if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
http_response_code($active?200:401);echo json_encode(['active'=>$active]);
