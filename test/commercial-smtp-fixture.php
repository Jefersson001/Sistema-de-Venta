<?php
function startCommercialSmtpFixture(): array {
    $dir=sys_get_temp_dir().'/konta-commercial-smtp-'.bin2hex(random_bytes(6));mkdir($dir,0700);
    $conf=$dir.'/openssl.cnf';file_put_contents($conf,"[req]\ndistinguished_name=dn\nx509_extensions=v3\nprompt=no\n[dn]\nCN=localhost\n[v3]\nsubjectAltName=DNS:localhost,IP:127.0.0.1\nbasicConstraints=critical,CA:TRUE\nkeyUsage=digitalSignature,keyEncipherment,keyCertSign\n");
    $key=openssl_pkey_new(['private_key_bits'=>2048,'config'=>$conf]);$csr=openssl_csr_new(['commonName'=>'localhost'],$key,['config'=>$conf]);$cert=openssl_csr_sign($csr,null,$key,1,['config'=>$conf,'x509_extensions'=>'v3']);openssl_pkey_export($key,$private,null,['config'=>$conf]);openssl_x509_export($cert,$public);file_put_contents($dir.'/key.pem',$private);file_put_contents($dir.'/cert.pem',$public);
    $prior=getenv('NEXO_SMTP_CA_FILE');putenv('NEXO_SMTP_CA_FILE='.$dir.'/cert.pem');
    $process=proc_open(['node',__DIR__.'/mail-smtp-server.js',$dir.'/cert.pem',$dir.'/key.pem',$dir.'/port',$dir.'/outbox',$dir.'/mode'],[0=>['pipe','r'],1=>['file',$dir.'/server.log','a'],2=>['file',$dir.'/server.log','a']],$pipes,dirname(__DIR__),null,['bypass_shell'=>true,'create_new_console'=>false]);fclose($pipes[0]);
    for($n=0;!is_file($dir.'/port')&&$n<100;$n++)usleep(100000);
    if(!is_file($dir.'/port'))throw new RuntimeException('Local commercial SMTP fixture did not start.');
    return ['dir'=>$dir,'port'=>(int)file_get_contents($dir.'/port'),'process'=>$process,'prior'=>$prior];
}
function stopCommercialSmtpFixture(array $fixture): void {
    if(is_resource($fixture['process'])){proc_terminate($fixture['process']);proc_close($fixture['process']);}
    putenv($fixture['prior']===false?'NEXO_SMTP_CA_FILE':'NEXO_SMTP_CA_FILE='.$fixture['prior']);
    foreach(glob($fixture['dir'].'/*') as $file)if(is_file($file))unlink($file);rmdir($fixture['dir']);
}
