<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/auth-server.php';
require_once dirname(__DIR__).'/php/commercial-tutorials.php';
function tutorialCheck(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
function tutorialReject(callable $work):void{try{$work();}catch(InvalidArgumentException){return;}throw new RuntimeException('Invalid tutorial input accepted.');}
function tutorialHttp(array $server,string $path,string $cookie,?array $post=null,array $headers=[],bool $head=false):array{
    $curl=curl_init($server['url'].$path);$responseHeaders=[];curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_COOKIEFILE=>$cookie,CURLOPT_COOKIEJAR=>$cookie,CURLOPT_TIMEOUT=>20,CURLOPT_HTTPHEADER=>$headers,CURLOPT_HEADERFUNCTION=>static function($curl,$line)use(&$responseHeaders){$responseHeaders[]=$line;return strlen($line);}]);
    if($post!==null)curl_setopt($curl,CURLOPT_POSTFIELDS,$post);if($head)curl_setopt($curl,CURLOPT_NOBODY,true);$body=curl_exec($curl);$code=curl_getinfo($curl,CURLINFO_RESPONSE_CODE);$error=curl_error($curl);curl_close($curl);if($body===false)throw new RuntimeException($error);return [$code,$body,$responseHeaders];
}
$server=startAuthTestServer();$cookies=[];$files=[];
try{
    $db=$server['db'];$m=require dirname(__DIR__).'/php/migrations/versioned/20261127222824_administracion_comercial_independiente.php';$m($db);
    $migration=require dirname(__DIR__).'/php/migrations/versioned/20261130120355_videos_tutoriales_portal.php';$migration($db);$migration($db);
    $password=bin2hex(random_bytes(16));$setup=prepareFirstAdministrator($db);$owner=createFirstAdministrator($db,['name'=>'Tutorial owner','login'=>'tutorial.owner','password'=>$password,'password_confirmation'=>$password],hash('sha256',$setup));
    $token=commercialAdminIssueSetup($db);$admin=commercialAdminActivate($db,['name'=>'Tutorial admin','email'=>'tutorial.admin@example.test','password'=>$password,'password_confirmation'=>$password],hash('sha256',$token));$adminId=(int)$admin['id'];
    $registration=['full_name'=>'Tutorial client','business_name'=>'Tutorial business','email'=>'tutorial.client@example.test','phone'=>'04121234567','password'=>$password,'password_confirmation'=>$password,'consent'=>'1','website'=>''];
    $client=commercialPortalRegister($db,$registration,'tutorial-client');$other=commercialPortalRegister($db,array_replace($registration,['email'=>'tutorial.other@example.test']),'tutorial-other');
    foreach(['admin','client','other','guest'] as $key)$cookies[$key]=tempnam(sys_get_temp_dir(),'tutorial-cookie-');
    [, $html]=authTestRequest($server,'/admin-comercial.php',$cookies['admin']);authTestRequest($server,'/admin-comercial.php',$cookies['admin'],['csrf'=>authTestToken($html),'action'=>'login','email'=>'tutorial.admin@example.test','password'=>$password]);
    foreach(['client'=>'tutorial.client@example.test','other'=>'tutorial.other@example.test'] as $key=>$email){[, $html]=authTestRequest($server,'/portal-demo.php',$cookies[$key]);authTestRequest($server,'/portal-demo.php',$cookies[$key],['csrf'=>authTestToken($html),'action'=>'login','email'=>$email,'password'=>$password]);}
    tutorialCheck(authTestRequest($server,'/tutoriales.php',$cookies['guest'])[0]===303,'Guest can browse tutorials.');
    tutorialCheck(authTestRequest($server,'/tutoriales.php?side=admin',$cookies['client'])[0]===303,'Client reached tutorial administration.');
    tutorialCheck(authTestRequest($server,'/tutoriales.php',$cookies['client'],['title'=>'forged'])[0]===403,'Client modified a tutorial.');
    [, $html]=authTestRequest($server,'/portal-demo.php',$cookies['client']);tutorialCheck(!str_contains($html,'href="/project/tutoriales.php"'),'Client sees an empty gated library without a demo.');
    $sectionInput=['title'=>'Ventas','description'=>'Proceso de venta','requires_demo'=>'0','active'=>'1','sort_order'=>'1'];
    $freeSection=tutorialSave($db,$adminId,'section',null,$sectionInput);
    $gatedSection=tutorialSave($db,$adminId,'section',null,array_replace($sectionInput,['title'=>'Inventario exclusivo','requires_demo'=>'1']));
    $videoInput=['title'=>'Venta inicial','description'=>'Tutorial de ejemplo','requires_demo'=>'0','active'=>'1','sort_order'=>'0','section_id'=>(string)$freeSection,'source'=>'link','link_url'=>'https://youtu.be/dQw4w9WgXcQ'];
    $freeVideo=tutorialSave($db,$adminId,'video',null,$videoInput);
    $gatedVideo=tutorialSave($db,$adminId,'video',null,array_replace($videoInput,['title'=>'Video requiere demo','requires_demo'=>'1']));
    $inheritedVideo=tutorialSave($db,$adminId,'video',null,array_replace($videoInput,['title'=>'Heredar restricción de sección','section_id'=>(string)$gatedSection]));
    tutorialReject(fn()=>tutorialExternalVideo('javascript:alert(1)'));tutorialReject(fn()=>tutorialExternalVideo('https://youtube.com.evil.test/watch?v=dQw4w9WgXcQ'));tutorialReject(fn()=>tutorialExternalVideo('https://youtube.com/watch?v[]=dQw4w9WgXcQ'));
    tutorialCheck(tutorialExternalVideo('https://vimeo.com/12345678')['source_type']==='vimeo','Vimeo URL invalid.');
    [, $html]=authTestRequest($server,'/portal-demo.php',$cookies['client']);tutorialCheck(str_contains($html,'tutoriales.php'),'Available tutorials do not appear in Mi espacio.');
    [$code,$html]=authTestRequest($server,'/tutoriales.php?section='.$freeSection,$cookies['client']);tutorialCheck($code===200&&str_contains($html,'Venta inicial')&&!str_contains($html,'Video requiere demo'),'Free section leaks a gated video.');
    tutorialCheck(authTestRequest($server,'/tutoriales.php?video='.$freeVideo,$cookies['client'])[0]===200,'Free tutorial unavailable.');
    foreach([$gatedVideo,$inheritedVideo] as $vid)tutorialCheck(authTestRequest($server,'/tutoriales.php?video='.$vid,$cookies['client'])[0]===404,'Gated video bypassed library visibility.');
    tutorialCheck(authTestRequest($server,'/tutoriales.php?section='.$gatedSection,$cookies['client'])[0]===404,'Gated section visible without active demo.');
    [, $form]=authTestRequest($server,'/tutoriales.php?side=admin&form=section',$cookies['admin']);
    tutorialCheck(authTestRequest($server,'/tutoriales.php?side=admin&form=section',$cookies['admin'],$sectionInput+['csrf'=>'bad'])[0]===403,'Tutorial save lacks CSRF.');
    $stale=$sectionInput+['version'=>'0'];tutorialReject(fn()=>tutorialSave($db,$adminId,'section',$freeSection,$stale));
    $fixture=tempnam(sys_get_temp_dir(),'tutorial-video-');$files[]=$fixture;$bytes=hex2bin('00000018667479706d703432000000006d70343269736f6d').str_repeat('v',200);file_put_contents($fixture,$bytes);
    [, $form]=authTestRequest($server,'/tutoriales.php?side=admin&form=video&section='.$freeSection,$cookies['admin']);$csrf=authTestToken($form);
    $uploadPost=array_replace($videoInput,['csrf'=>$csrf,'title'=>'Archivo privado','source'=>'upload','requires_demo'=>'1','video_file'=>new CURLFile($fixture,'video/mp4','tutorial.mp4')]);
    [$code,$html]=tutorialHttp($server,'/tutoriales.php?side=admin&form=video&section='.$freeSection,$cookies['admin'],$uploadPost);tutorialCheck($code===303,'Upload failed: '.strip_tags($html));
    $uploadId=(int)$db->query("SELECT id FROM commercial_tutorial_videos WHERE title='Archivo privado'")->fetchColumn();tutorialCheck($uploadId>0,'Uploaded video not persisted.');
    tutorialCheck(tutorialHttp($server,'/video-tutorial.php?id='.$uploadId,$cookies['guest'])[0]===401,'Anonymous video download allowed.');
    tutorialCheck(tutorialHttp($server,'/video-tutorial.php?id='.$uploadId,$cookies['client'])[0]===404,'Direct file bypassed demo restriction.');
    file_put_contents($fixture,'<?php echo "not a video";');$badPost=$uploadPost;$badPost['video_file']=new CURLFile($fixture,'video/mp4','fake.mp4');
    tutorialCheck(tutorialHttp($server,'/tutoriales.php?side=admin&form=video&section='.$freeSection,$cookies['admin'],$badPost)[0]===422,'Fake video MIME accepted.');
    $request=commercialSaveDemo($db,['full_name'=>'Tutorial client','business_name'=>'Tutorial business','email'=>$registration['email'],'phone'=>$registration['phone'],'city'=>'','requirements'=>'','sector'=>'retail','company_count'=>'1','user_count'=>'1-3','plan_key'=>'essential','contact_method'=>'email','setup_preference'=>'admin'],bin2hex(random_bytes(32)),'tutorial-request',(int)$client['id']);
    commercialUpdateDemo($db,['id'=>$request,'version'=>1,'status'=>'approved','internal_notes'=>''],$adminId);$version=(int)$db->query('SELECT version FROM commercial_demo_requests WHERE id='.$request)->fetchColumn();
    $environment=commercialPrepareEnvironment($db,$request,$version,['organization_name'=>'Tutorial org','company_name'=>'Tutorial company','user_name'=>'Tutorial ERP','login'=>'tutorial.erp','password'=>$password,'password_confirmation'=>$password,'duration_days'=>'7','company_limit'=>'1','user_limit'=>'3','modules'=>['ajustes']],$adminId);
    tutorialCheck(!tutorialClientHasActiveDemo($db,(int)$client['id']),'Approval/preparation prematurely enables tutorials.');
    $db->prepare("UPDATE platform_licenses SET state='active',starts_on=?,ends_on=? WHERE organization_id=?")->execute([platformToday(),(new DateTimeImmutable(platformToday()))->modify('+6 days')->format('Y-m-d'),$environment['organization_id']]);
    tutorialCheck(tutorialClientHasActiveDemo($db,(int)$client['id']),'Active demo not recognized.');
    foreach([$gatedVideo,$inheritedVideo] as $vid)tutorialCheck(authTestRequest($server,'/tutoriales.php?video='.$vid,$cookies['client'])[0]===200,'Active demo cannot view gated tutorial.');
    tutorialCheck(authTestRequest($server,'/tutoriales.php?video='.$gatedVideo,$cookies['other'])[0]===404,'Another account inherited demo access.');
    [$code,$data,$headers]=tutorialHttp($server,'/video-tutorial.php?id='.$uploadId,$cookies['client'],null,['Range: bytes=0-7']);tutorialCheck($code===206&&$data===substr($bytes,0,8)&&str_contains(implode('',$headers),'Content-Range: bytes 0-7/'),'Range playback failed.');
    [$code,$data]=tutorialHttp($server,'/video-tutorial.php?id='.$uploadId,$cookies['client'],null,['Range: bytes=-4']);tutorialCheck($code===206&&$data===substr($bytes,-4),'Suffix range failed.');
    tutorialCheck(tutorialHttp($server,'/video-tutorial.php?id='.$uploadId,$cookies['client'],null,['Range: bytes=999999-'])[0]===416,'Invalid range accepted.');
    [$code,$data]=tutorialHttp($server,'/video-tutorial.php?id='.$uploadId,$cookies['client'],null,[],true);tutorialCheck($code===200&&$data==='','HEAD video response failed.');
    $db->prepare("UPDATE platform_licenses SET starts_on='2019-01-01',ends_on='2020-01-01' WHERE organization_id=?")->execute([$environment['organization_id']]);
    tutorialCheck(tutorialHttp($server,'/video-tutorial.php?id='.$uploadId,$cookies['client'],null,['Range: bytes=0-7'])[0]===404,'Expiry did not revoke direct video playback.');
    tutorialCheck(authTestRequest($server,'/tutoriales.php?video='.$freeVideo,$cookies['client'])[0]===200,'Expiry incorrectly hides ungated tutorials.');
    $db->prepare("UPDATE platform_licenses SET starts_on=?,ends_on=? WHERE organization_id=?")->execute([platformToday(),(new DateTimeImmutable(platformToday()))->modify('+6 days')->format('Y-m-d'),$environment['organization_id']]);
    $current=$db->query('SELECT * FROM commercial_tutorial_sections WHERE id='.$freeSection)->fetch();tutorialSave($db,$adminId,'section',$freeSection,array_replace($sectionInput,['active'=>'0','version'=>(string)$current['version']]));
    tutorialCheck(tutorialHttp($server,'/video-tutorial.php?id='.$uploadId,$cookies['client'])[0]===404,'Archived section still serves files.');
    $current=$db->query('SELECT * FROM commercial_tutorial_sections WHERE id='.$freeSection)->fetch();tutorialSave($db,$adminId,'section',$freeSection,array_replace($sectionInput,['version'=>(string)$current['version']]));
    $before=$db->query('SELECT * FROM commercial_tutorial_videos ORDER BY id')->fetchAll();$migration($db);$migration($db);tutorialCheck($before===$db->query('SELECT * FROM commercial_tutorial_videos ORDER BY id')->fetchAll(),'Repeated tutorial migration changed videos.');
    echo "PASS: tutorial sections/videos, role isolation, publication, inherited demo rules, MIME checks, private upload/range/HEAD, expiry revocation and repeat migration\n";
    if(in_array('--browser',$argv,true)){
        $env=getenv();$env['NEXO_TEST_BASE_URL']=$server['url'];$env['NEXO_TEST_LOGIN']='tutorial.admin@example.test';$env['NEXO_TEST_PASSWORD']=$password;$env['NEXO_TEST_CLIENT_LOGIN']=$registration['email'];$env['NEXO_TEST_TUTORIAL_FILE']=$fixture;
        $process=proc_open(['node',__DIR__.'/commercial-tutorials-ui.js'],[0=>['pipe','r'],1=>STDOUT,2=>STDERR],$pipes,dirname(__DIR__),$env,['bypass_shell'=>true,'create_new_console'=>false]);fclose($pipes[0]);tutorialCheck(proc_close($process)===0,'Tutorial browser checks failed.');
    }
}finally{foreach($cookies as $cookie)if(is_file($cookie))unlink($cookie);foreach($files as $file)if(is_file($file))unlink($file);stopAuthTestServer($server);}
