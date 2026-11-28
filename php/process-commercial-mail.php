<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/commercial-account-services.php';
try{$sent=commercialMailDrain(createDatabaseConnection(true),10);if($sent||!in_array('--quiet',$argv,true))echo 'Correos entregados: '.$sent.PHP_EOL;}catch(Throwable $e){fwrite(STDERR,"No se pudo procesar el correo comercial.\n");exit(1);}
