<?php
$tlsProfile=['id'=>0,'version'=>0,'name'=>'Local TLS SMTP QA','smtp_host'=>'localhost','smtp_port'=>(string)$smtpFixture['port'],'encryption'=>'ssl','smtp_user'=>'smtp-user-QA','smtp_password'=>'Secret-SMTP-QA-7291','from_email'=>'portal@example.test','from_name'=>'Equipo Konta QA','public_url'=>'https://portal.example.test'];
$tlsId=commercialMailSave($db,$tlsProfile);$tlsSettings=commercialPlatformMail($db,true,$tlsId);
[, $tlsForm]=authTestRequest($server,'/administracion-portal.php?section=correo&id='.$tlsId,$cookies['admin']);
$testPost=['csrf'=>authTestToken($tlsForm),'id'=>$tlsId,'version'=>$tlsSettings['version'],'recipient'=>'sink@example.test'];
portalCheck(authTestRequest($server,'/probar-correo-portal.php',$cookies['guest'],$testPost)[0]===401,'Guest tested SMTP.');
portalCheck(authTestRequest($server,'/probar-correo-portal.php',$cookies['one'],$testPost)[0]===401,'Client tested administrative SMTP.');
portalCheck(authTestRequest($server,'/probar-correo-portal.php',$cookies['admin'],array_replace($testPost,['csrf'=>'bad']))[0]===403,'SMTP test missing CSRF.');
portalCheck(authTestRequest($server,'/probar-correo-portal.php',$cookies['admin'],array_replace($testPost,['version'=>0]))[0]===409,'SMTP test accepted stale saved settings.');
[$testCode,$testJson]=authTestRequest($server,'/probar-correo-portal.php',$cookies['admin'],$testPost);portalCheck($testCode===200&&str_contains($testJson,'acept'),'Saved SMTP test did not deliver over TLS: '.$testJson);
$captured=file($smtpFixture['dir'].'/outbox');portalCheck(count($captured)===1&&str_contains($captured[0],'sink@example.test'),'TLS sink did not receive test mail.');
portalCheck((int)commercialPlatformMail($db,false,$tlsId)['enabled']===0,'Testing inactive SMTP profile enabled it.');
foreach(['auth'=>'autenticación','recipient'=>'destinatario'] as $mode=>$expected){
    file_put_contents($smtpFixture['dir'].'/mode',$mode);
    [$code,$errorJson]=authTestRequest($server,'/probar-correo-portal.php',$cookies['admin'],$testPost);$error=json_decode($errorJson,true)['error']??'';
    portalCheck($code===502&&str_contains($error,$expected)&&!str_contains($errorJson,'Secret-SMTP-QA-7291'),'SMTP failure diagnostic is wrong or leaked credential: '.$error);
}
file_put_contents($smtpFixture['dir'].'/mode','');
$tlsProfile['id']=$tlsId;$tlsProfile['version']=$tlsSettings['version'];$tlsProfile['enabled']='1';commercialMailSave($db,$tlsProfile);
commercialMailQueue($db,'tls-local-delivery','sink@example.test','Local queue delivery','Local TLS queue body');
file_put_contents($smtpFixture['dir'].'/mode','recipient');portalCheck(commercialMailDrain($db,1)===0,'Rejected recipient marked sent.');
$job=$db->query("SELECT * FROM commercial_mail_outbox WHERE dedupe_key='tls-local-delivery'")->fetch();portalCheck(str_contains($job['last_error'],'destinatario')&&$job['sent_at']===null,'Queue lost safe SMTP diagnostic.');
file_put_contents($smtpFixture['dir'].'/mode','');$db->prepare('UPDATE commercial_mail_outbox SET next_attempt_at=NULL WHERE id=?')->execute([$job['id']]);
portalCheck(commercialMailDrain($db,1)===1&&count(file($smtpFixture['dir'].'/outbox'))===2,'Real SMTP retry did not reach local sink.');
// Invalid credentials cannot surface even through connection/crypto failures.
$invalid=$tlsSettings;$invalid['password_cipher']='broken';try{commercialDeliverMail($invalid,'sink@example.test','Failure','Body');throw new RuntimeException('Broken credential accepted.');}catch(RuntimeException $ex){portalCheck(str_contains($ex->getMessage(),'credencial cifrada'),'Credential diagnostic missing.');}
$socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);$unusedPort=(int)substr(strrchr(stream_socket_get_name($socket,false),':'),1);fclose($socket);
$unreachable=$tlsSettings;$unreachable['smtp_port']=$unusedPort;
try{commercialDeliverMail($unreachable,'sink@example.test','Connection failure','Body');throw new RuntimeException('Closed SMTP port accepted.');}catch(RuntimeException $ex){portalCheck(str_contains($ex->getMessage(),'conectar al servidor SMTP')&&!str_contains($ex->getMessage(),'Secret-SMTP'),'Connection diagnostic missing or unsafe.');}
$db->exec('UPDATE commercial_mail_profiles SET enabled=0');$db->exec('UPDATE commercial_platform_settings SET enabled=0');
echo "PASS: real local TLS SMTP connection, saved-profile test button, recipient/authentication diagnostics and durable queue retry.\n";
