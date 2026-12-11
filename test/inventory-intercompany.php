<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/auth-server.php';
require_once dirname(__DIR__).'/php/company-repository.php';

function icCheck(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}

$s=startAuthTestServer();$cookies=[];
try {
    $db=$s['db'];
    $migration=require dirname(__DIR__).'/php/migrations/versioned/20261211121441_transferencias_entre_empresas.php';$migration($db);$migration($db);
    if(!$db->query('SELECT id FROM business_company WHERE id=1')->fetchColumn()){$db->exec("INSERT INTO business_company(id,name) VALUES(1,'Empresa inicial de prueba')");companySeedDefaults($db,1);}
    $password=bin2hex(random_bytes(12));$login='intercompany.'.bin2hex(random_bytes(4));$setup=prepareFirstAdministrator($db);
    $actor=createFirstAdministrator($db,['name'=>'Transferencias','login'=>$login,'password'=>$password,'password_confirmation'=>$password],hash('sha256',$setup));
    $db->prepare('UPDATE auth_users SET must_change_password=0 WHERE id=?')->execute([$actor]);
    $second=createBusinessCompany($db,['name'=>'Sucursal Norte'],$actor);
    $db->prepare('INSERT IGNORE INTO company_user_access(user_id,company_id) VALUES(?,?)')->execute([$actor,1]);
    $tag=bin2hex(random_bytes(3));

    // Fixtures written as each company, the way the application does.
    $as=static function(int $company)use($db):void{$db->exec('SET @nexo_company_id='.$company);};
    $location=static function(string $name)use($db): int {
        $db->prepare('INSERT INTO inventory_warehouses(name) VALUES(?)')->execute([$name]);$warehouse=(int)$db->lastInsertId();
        $db->prepare("INSERT INTO inventory_locations(name,warehouse_id,location_type) VALUES('Existencias',?,'internal')")->execute([$warehouse]);return (int)$db->lastInsertId();
    };
    $product=static function(string $name,string $barcode='',string $tracking='none')use($db): int {
        $db->prepare("INSERT INTO inventory_products(name,sale_price,cost_price,product_type,barcode,tracking_mode,currency_code) VALUES(?,5,3,'goods',?,?,'USD')")->execute([$name,$barcode?:null,$tracking]);return (int)$db->lastInsertId();
    };
    $stock=static function(int $product,int $location,string $qty)use($db): void {
        $db->prepare('INSERT INTO inventory_stock(product_id,location_id,quantity) VALUES(?,?,?)')->execute([$product,$location,$qty]);
    };
    $as(1);
    $originLocation=$location('Central '.$tag);
    $coffee=$product('Café '.$tag,'779'.$tag);$milk=$product('Leche '.$tag,'','lot');$only=$product('Solo central '.$tag);
    $stock($coffee,$originLocation,'10.00');$stock($milk,$originLocation,'5.00');$stock($only,$originLocation,'3.00');
    $db->prepare("INSERT INTO inventory_lots(product_id,name,tracking_mode,expiration_date) VALUES(?,?,'lot','2027-06-30')")->execute([$milk,'L-'.$tag]);$lot=(int)$db->lastInsertId();
    $db->prepare('INSERT INTO inventory_lot_stock(lot_id,product_id,location_id,quantity) VALUES(?,?,?,5)')->execute([$lot,$milk,$originLocation]);
    $as($second);
    $targetLocation=$location('Norte '.$tag);
    // Same barcode, different name: the barcode wins. Same name: matched by name.
    $coffeeNorth=$product('Café molido norte '.$tag,'779'.$tag);$milkNorth=$product('Leche '.$tag,'','lot');
    $as(1);

    $cookie=$cookies[]=tempnam(sys_get_temp_dir(),'intercompany-');
    [, $html]=authTestRequest($s,'/login.php',$cookie);icCheck(authTestRequest($s,'/login.php',$cookie,['csrf'=>authTestToken($html),'login'=>$login,'password'=>$password])[0]===303,'No inició sesión.');
    $base='/modules/inventario/operaciones.php?type=internal';
    $op=static function(int $id)use($db): array {$q=$db->prepare('SELECT * FROM inventory_operations WHERE id=?');$q->execute([$id]);return $q->fetch();};
    $qty=static function(int $product,int $location)use($db): string {$q=$db->prepare('SELECT quantity FROM inventory_stock WHERE product_id=? AND location_id=?');$q->execute([$product,$location]);return (string)($q->fetchColumn()?:'0.00');};
    $save=static function(array $lines,?int $id=null)use($s,$cookie,$base,$originLocation,$second,$targetLocation): array {
        $path=$base.($id?'&id='.$id:'&new=1');[, $html]=authTestRequest($s,$path,$cookie);
        $post=['csrf'=>authTestToken($html),'action'=>'save_operation','version'=>'0','scheduled_date'=>'2026-12-11','source_location_id'=>(string)$originLocation,
            'destination_company_id'=>(string)$second,'destination_location_id'=>(string)$targetLocation,'notes'=>'','lines'=>$lines];
        return authTestRequest($s,$path,$cookie,$post);
    };
    $act=static function(int $id,string $action)use($s,$cookie,$base,$op): array {
        [, $html]=authTestRequest($s,$base.'&id='.$id,$cookie);
        return authTestRequest($s,$base.'&id='.$id,$cookie,['csrf'=>authTestToken($html),'action'=>$action,'version'=>(string)$op($id)['version']]);
    };

    echo "RUN el formulario ofrece la otra empresa y sus ubicaciones\n";
    [$code,$html]=authTestRequest($s,$base.'&new=1',$cookie);
    icCheck($code===200&&str_contains($html,'Empresa de destino')&&str_contains($html,'Sucursal Norte')&&str_contains($html,'data-company="'.$second.'" value="'.$targetLocation.'"'),'No aparece la empresa de destino.');

    echo "RUN un producto sin equivalente en la otra empresa se rechaza al guardar\n";
    [$code,$html]=$save([['product_id'=>(string)$only,'demand'=>'1','quantity'=>'0']]);
    icCheck($code===200&&str_contains($html,'no existe en «Sucursal Norte»'),'Se aceptó un producto sin equivalente.');

    echo "RUN guardar, confirmar, reservar y validar mueve las existencias entre empresas\n";
    [$code]=$save([['product_id'=>(string)$coffee,'demand'=>'4','quantity'=>'4'],['product_id'=>(string)$milk,'demand'=>'2','quantity'=>'2']]);
    icCheck($code===303,'No se guardó la transferencia.');
    $id=(int)$db->query("SELECT MAX(id) FROM inventory_operations WHERE intercompany_role='out'")->fetchColumn();$sent=$op($id);
    icCheck((int)$sent['intercompany_company_id']===$second&&(int)$sent['intercompany_location_id']===$targetLocation&&(int)$sent['company_id']===1,'No se guardó el destino en la otra empresa.');
    foreach(['confirm_operation','check_ready'] as $action)icCheck($act($id,$action)[0]===303,'Falló '.$action);
    icCheck($op($id)['status']==='ready','La transferencia no quedó Lista.');
    icCheck($act($id,'validate_operation')[0]===303,'No se validó la transferencia.');
    $sent=$op($id);$received=$op((int)$sent['intercompany_operation_id']);
    icCheck($sent['status']==='done'&&$received&&$received['status']==='done'&&$received['intercompany_role']==='in'&&(int)$received['company_id']===$second&&(int)$received['intercompany_operation_id']===$id,'No se creó el traslado de entrada en la otra empresa.');
    icCheck($qty($coffee,$originLocation)==='6.00'&&$qty($milk,$originLocation)==='3.00','No salió la mercancía de la empresa de origen.');
    icCheck($qty($coffeeNorth,$targetLocation)==='4.00'&&$qty($milkNorth,$targetLocation)==='2.00','No entró la mercancía en la empresa de destino.');
    $q=$db->prepare('SELECT t.name,t.expiration_date,s.quantity,t.company_id FROM inventory_lots t JOIN inventory_lot_stock s ON s.lot_id=t.id WHERE t.product_id=? AND s.location_id=?');$q->execute([$milkNorth,$targetLocation]);$copy=$q->fetch();
    icCheck($copy&&$copy['name']==='L-'.$tag&&$copy['expiration_date']==='2027-06-30'&&$copy['quantity']==='2.00'&&(int)$copy['company_id']===$second,'El lote no pasó con su nombre y vencimiento.');
    [, $html]=authTestRequest($s,$base.'&id='.$id,$cookie);
    icCheck(str_contains($html,'Transferencia a «Sucursal Norte»')&&str_contains($html,'Entrada registrada en esa empresa como '.$received['name']),'La ficha no muestra la entrada en la otra empresa.');
    [, $html]=authTestRequest($s,$base,$cookie);icCheck(str_contains($html,'Hacia «Sucursal Norte»'),'El listado no muestra la empresa de destino.');

    echo "RUN si falla la otra empresa no se mueve nada\n";
    [$code]=$save([['product_id'=>(string)$coffee,'demand'=>'1','quantity'=>'1']]);icCheck($code===303,'No se guardó la segunda transferencia.');
    $id2=(int)$db->query("SELECT MAX(id) FROM inventory_operations WHERE intercompany_role='out'")->fetchColumn();
    foreach(['confirm_operation','check_ready'] as $action)icCheck($act($id2,$action)[0]===303,'Falló '.$action);
    $as($second);$db->prepare('UPDATE inventory_products SET barcode=NULL,name=? WHERE id=?')->execute(['Renombrado '.$tag,$coffeeNorth]);$as(1);
    [$code,$html]=$act($id2,'validate_operation');
    icCheck($code===200&&str_contains($html,'no existe en «Sucursal Norte»')&&$op($id2)['status']==='ready'&&$qty($coffee,$originLocation)==='6.00','Una falla en la otra empresa dejó movimientos a medias.');

    echo "RUN un usuario sin acceso a la otra empresa no puede enviarle mercancía\n";
    $limited='limitado.'.bin2hex(random_bytes(4));
    $limitedId=saveAuthUser($db,['name'=>'Limitado','login'=>$limited,'email'=>'','active'=>'1','groups'=>[(int)$db->query("SELECT id FROM access_groups WHERE system_key='administrator'")->fetchColumn()],'password'=>$password,'password_confirmation'=>$password],null,null,$actor,bin2hex(random_bytes(32)));
    $db->prepare('UPDATE auth_users SET must_change_password=0 WHERE id=?')->execute([$limitedId]);
    // Administrators see every company of their organization; a non-administrator sees only its assigned ones.
    $group=(int)$db->query("SELECT id FROM access_groups WHERE system_key='inventory'")->fetchColumn();icCheck($group>0,'Falta el grupo Inventario.');
    $db->prepare('DELETE FROM auth_user_groups WHERE user_id=?')->execute([$limitedId]);$db->prepare('INSERT INTO auth_user_groups(user_id,group_id) VALUES(?,?)')->execute([$limitedId,$group]);
    $db->prepare('DELETE FROM company_user_access WHERE user_id=? AND company_id<>1')->execute([$limitedId]);
    $db->prepare('INSERT IGNORE INTO company_user_access(user_id,company_id) VALUES(?,1)')->execute([$limitedId]);
    $other=$cookies[]=tempnam(sys_get_temp_dir(),'intercompany-limited-');
    [, $html]=authTestRequest($s,'/login.php',$other);authTestRequest($s,'/login.php',$other,['csrf'=>authTestToken($html),'login'=>$limited,'password'=>$password]);
    [$code,$html]=authTestRequest($s,$base.'&new=1',$other);
    icCheck($code===200,'El usuario de Inventario no abrió el traslado interno.');{
        icCheck(!str_contains($html,'Empresa de destino'),'Se ofreció una empresa no autorizada.');
        [$code,$html]=authTestRequest($s,$base.'&new=1',$other,['csrf'=>authTestToken($html),'action'=>'save_operation','version'=>'0','scheduled_date'=>'2026-12-11','source_location_id'=>(string)$originLocation,
            'destination_company_id'=>(string)$second,'destination_location_id'=>(string)$targetLocation,'lines'=>[['product_id'=>(string)$coffee,'demand'=>'1','quantity'=>'0']]]);
        icCheck($code!==303&&str_contains($html,'empresa de destino autorizada'),'Se guardó una transferencia a una empresa no autorizada.');
    }

    echo "RUN la empresa de destino ve la transferencia recibida\n";
    [, $html]=authTestRequest($s,$base,$cookie);
    icCheck(authTestRequest($s,'/empresas.php',$cookie,['csrf'=>authTestToken($html),'companies'=>[$second],'active_company'=>$second])[0]===303,'No se cambió de empresa.');
    [$code,$html]=authTestRequest($s,$base.'&id='.$received['id'],$cookie);
    icCheck($code===200&&str_contains($html,'Transferencia recibida de «')&&str_contains($html,$sent['name']),'La empresa de destino no ve el origen de la transferencia.');
    [, $html]=authTestRequest($s,$base,$cookie);icCheck(str_contains($html,'Desde «'),'El listado de destino no muestra el origen.');
    echo "OK transferencias entre empresas\n";
} finally {
    foreach($cookies as $cookie)if(is_file($cookie))unlink($cookie);
    stopAuthTestServer($s);
}
