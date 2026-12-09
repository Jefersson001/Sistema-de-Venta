<?php
declare(strict_types=1);
require_once __DIR__.'/commercial-onboarding.php';

function demoActivationRecord(PDO $db,int $request): ?array
{
    if(!$db->query("SHOW TABLES LIKE 'commercial_demo_activations'")->fetch())return null;
    $q=$db->prepare("SELECT a.*,COALESCE(p.full_name,u.name) AS activated_by_name,
        IF(a.activated_by_portal_account_id IS NULL,'admin','client') AS activated_by_side
        FROM commercial_demo_activations a
        LEFT JOIN commercial_admin_accounts u ON u.id=a.activated_by
        LEFT JOIN commercial_portal_accounts p ON p.id=a.activated_by_portal_account_id
        WHERE a.request_id=?");$q->execute([$request]);return $q->fetch()?:null;
}
function demoActivationReview(PDO $db,array $env,bool $lock=false): array
{
    $id=(int)$env['request_id'];$company=(int)$env['company_id'];$org=(int)$env['organization_id'];
    if($lock){
        // Keep native configuration edits from changing the checked rows before activation commits.
        foreach(['business_company','accounting_currencies','accounting_currency_settings','accounting_currency_rates','accounting_payment_accounts','accounting_payment_methods','accounting_payment_terms','inventory_warehouses','inventory_locations','inventory_categories','restaurant_areas','restaurant_tables'] as $table){$q=$db->prepare("SELECT id FROM `$table` WHERE ".($table==='business_company'?'id':'company_id').'=? FOR UPDATE');$q->execute([$company]);$q->fetchAll();}
        $q=$db->prepare('SELECT id FROM auth_users WHERE id=? FOR UPDATE');$q->execute([$env['user_id']]);$q->fetchAll();
        $q=$db->prepare('SELECT company_id FROM company_user_access WHERE user_id=? FOR UPDATE');$q->execute([$env['user_id']]);$q->fetchAll();
        $q=$db->prepare('SELECT g.id FROM access_groups g JOIN auth_user_groups ug ON ug.group_id=g.id WHERE ug.user_id=? FOR UPDATE');$q->execute([$env['user_id']]);$q->fetchAll();
        $q=$db->prepare('SELECT p.group_id FROM access_group_permissions p JOIN auth_user_groups ug ON ug.group_id=p.group_id WHERE ug.user_id=? FOR UPDATE');$q->execute([$env['user_id']]);$q->fetchAll();
    }
    $data=demoSetupData($db,$env);$state=demoSetupState($db,$id);$license=platformLicense($db,$org);$usage=platformUsage($db,$org);
    $q=$db->prepare('SELECT r.status,a.active FROM commercial_demo_requests r LEFT JOIN commercial_portal_accounts a ON a.id=r.portal_account_id WHERE r.id=?');$q->execute([$id]);$request=$q->fetch();
    $user=loadAuthUser($db,(int)$env['user_id']);$q=$db->prepare('SELECT company_id FROM company_user_access WHERE user_id=? ORDER BY company_id');$q->execute([$env['user_id']]);$assigned=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
    $manual=$state['mode']==='manual';
    $checks=[];$add=static function(string $key,string $label,bool $ok,string $step='',bool $blocking=true)use(&$checks):void{$checks[]=['key'=>$key,'label'=>$label,'ok'=>$ok,'step'=>$step,'blocking'=>$blocking];};
    $add('approved','Solicitud aprobada y cuenta del portal activa',(bool)($request&&$request['status']==='approved'&&$request['active']));
    $add('license','Licencia de demostración pendiente de activación',$license['license_type']==='demo'&&$license['state']==='pending');
    $add('mode','Modalidad de configuración seleccionada',in_array($state['mode'],['guided','manual'],true));
    if(!$manual)foreach(demoSetupSteps($env) as $key=>$definition)$add('step_'.$key,'Revisión completada: '.$definition['name'],isset($state['steps'][$key]),$key);
    $business=$data['business_company'][0]??[];$validCompany=false;try{validateBusinessCompany($business);$validCompany=(int)($business['organization_id']??0)===$org;}catch(InvalidArgumentException){}
    $add('company','Datos de empresa válidos y asociados a la organización',$validCompany,'empresa');
    $add('user','Administrador inicial activo y perteneciente a la organización',(bool)($user&&$user['active']&&$user['administrator']&&empty($user['platform_owner'])&&(int)$user['organization_id']===$org),'accesos');
    $add('assignment','Usuario autorizado en la empresa inicial',in_array($company,$assigned,true),'accesos');
    $q=$db->prepare('SELECT id FROM business_company WHERE organization_id=?');$q->execute([$org]);$owned=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
    $add('isolation','Sin accesos asignados a empresas de otras organizaciones',!array_diff($assigned,$owned),'accesos');
    $q=$db->prepare('SELECT COUNT(*) FROM auth_user_groups ug JOIN access_groups g ON g.id=ug.group_id WHERE ug.user_id=? AND g.organization_id NOT IN (0,?)');$q->execute([$env['user_id'],$org]);
    $add('group_isolation','Grupos del usuario pertenecientes al sistema o a su organización',(int)$q->fetchColumn()===0,'accesos');
    $add('limits','Empresas y usuarios dentro de los límites de licencia',$usage['companies']<=(int)$license['company_limit']&&$usage['users']<=(int)$license['user_limit'],'accesos');
    $permissions=$user?resolveAccessGroupPermissions($db,$user['group_ids']):[];
    $resources=['dashboard'=>'dashboard.business','contactos'=>'contactos.contacts','inventario'=>'inventario.products','produccion'=>'produccion.orders','ventas'=>'ventas.orders','compras'=>'compras.orders','contabilidad'=>'contabilidad.customer_invoices','restaurante'=>'restaurante.accounts','venta_directa'=>'venta_directa.sales','compra_directa'=>'compra_directa.purchases','ajustes'=>'ajustes.company'];
    $modules=json_decode($license['modules_json'],true,512,JSON_THROW_ON_ERROR);
    foreach($modules as $module)if(isset($resources[$module]))$add('permission_'.$module,'Permiso de acceso: '.(accessModules()[$module]??$module),accessPermissionAllows($permissions,$resources[$module].'.read'),'accesos');
    $rate=null;
    if(!$manual){
        $settings=$data['accounting_currency_settings'][0]??[];$codes=array_column(array_filter($data['accounting_currencies'],static fn($c)=>$c['active']),'code');
        $pair=isset($settings['primary_code'],$settings['alternate_code'])&&$settings['primary_code']!==$settings['alternate_code']&&in_array($settings['primary_code'],$codes,true)&&in_array($settings['alternate_code'],$codes,true);
        $add('currencies','Moneda principal y alterna activas y distintas',$pair,'monedas');
        if($pair)try{$rate=currencyRateSnapshot($db,$settings['primary_code'],$settings['alternate_code'],platformToday(),$company);}catch(InvalidArgumentException){}
        $add('rate','Tasa de cambio disponible para la fecha de activación',(bool)($rate&&bccomp($rate['rate'],'0',2)>0),'monedas');
        $steps=demoSetupSteps($env);
        if(isset($steps['inventario'])){
            $warehouses=array_column($data['inventory_warehouses'],'id');$internal=array_filter($data['inventory_locations'],static fn($l)=>$l['location_type']==='internal'&&in_array($l['warehouse_id'],$warehouses));
            $add('warehouse','Almacén con ubicación interna válida',(bool)$internal,'inventario');
            foreach(['default_customer'=>'Ubicación externa de clientes','default_supplier'=>'Ubicación externa de proveedores'] as $key=>$label)$add($key,$label,(bool)array_filter($data['inventory_locations'],static fn($l)=>$l['system_key']===$key),'inventario');
            $add('categories','Categorías de producto registradas',(bool)$data['inventory_categories'],'inventario',false);
        }
        if(isset($steps['tesoreria'])){
            $add('accounts','Caja o banco con moneda activa',(bool)array_filter($data['accounting_payment_accounts'],static fn($a)=>$a['currency_code']===null||in_array($a['currency_code'],$codes,true)),'tesoreria');
            $add('methods','Métodos de pago disponibles',(bool)$data['accounting_payment_methods'],'tesoreria');
            $add('terms','Términos de pago disponibles',(bool)$data['accounting_payment_terms'],isset($steps['ventas'])?'ventas':'tesoreria');
        }
        if(isset($steps['restaurante'])){$areas=array_column(array_filter($data['restaurant_areas'],static fn($a)=>$a['active']),'id');$add('tables','Área activa con al menos una mesa activa',(bool)array_filter($data['restaurant_tables'],static fn($t)=>$t['active']&&in_array($t['area_id'],$areas)),'restaurante');}
        if(isset($steps['venta_directa']))$add('sellers','Configurar los vendedores, sus usuarios y almacenes antes de operar ventas directas',false,'venta_directa',false);
    }
    $blocking=array_values(array_filter($checks,static fn($c)=>!$c['ok']&&$c['blocking']));$warnings=array_values(array_filter($checks,static fn($c)=>!$c['ok']&&!$c['blocking']));
    // Snapshot binds the confirmation to the actual catalogs, access and date just reviewed.
    $fingerprint=hash('sha256',json_encode([$data,$state,$license,$usage,$request,$user,$permissions,$assigned,$rate,platformToday()],JSON_THROW_ON_ERROR));
    return ['ready'=>!$blocking,'checks'=>$checks,'blocking'=>$blocking,'warnings'=>$warnings,'fingerprint'=>$fingerprint];
}
function demoActivate(PDO $db,int $request,int $admin,array $input,?int $portalClient=null): array
{
    $db->beginTransaction();try{
        authLockState($db);$q=$db->prepare("SELECT * FROM commercial_demo_requests WHERE id=? AND status='approved' FOR UPDATE");$q->execute([$request]);$r=$q->fetch();if(!$r)throw new InvalidArgumentException('La solicitud debe estar aprobada.',409);
        $assignment=demoSetupAssignment($db,$request);$assignee=$assignment['configured_by']??(in_array($r['setup_preference']??null,['admin','client'],true)?$r['setup_preference']:'admin');
        if($portalClient===null){
            $q=$db->prepare('SELECT id FROM commercial_admin_accounts WHERE id=? AND active=1 FOR UPDATE');$q->execute([$admin]);if(!$q->fetchColumn())throw new InvalidArgumentException('Administración comercial no autorizada.',403);
            if($assignee==='client')throw new InvalidArgumentException('El cliente debe validar y activar su propia demostración.',403);
        }else{
            $q=$db->prepare('SELECT id FROM commercial_portal_accounts WHERE id=? AND active=1 FOR UPDATE');$q->execute([$portalClient]);
            if(!$q->fetchColumn()||(int)$r['portal_account_id']!==$portalClient||$assignee!=='client'||(demoSetupState($db,$request)['mode']??'')!=='guided')
                throw new InvalidArgumentException('No tienes permiso para activar esta demostración.',403);
        }
        $env=commercialEnvironment($db,$request);if(!$env)throw new InvalidArgumentException('Primero prepara el ambiente.',409);
        $license=platformLicense($db,(int)$env['organization_id'],true);
        // A repeated POST must never restart or extend a demo, even after renewal/expiry.
        if($existing=demoActivationRecord($db,$request)){$db->commit();return $existing;}
        if($license['state']!=='pending')throw new InvalidArgumentException('La licencia ya no está pendiente de activación.',409);
        if((int)($input['license_version']??0)!==(int)$license['version'])throw new InvalidArgumentException('La licencia cambió. Revisa nuevamente antes de activar.',409);
        $review=demoActivationReview($db,$env,true);
        if(!$review['ready'])throw new InvalidArgumentException('Hay requisitos pendientes. Corrígelos antes de activar la demo.',409);
        if(!is_string($input['fingerprint']??null)||!hash_equals($review['fingerprint'],$input['fingerprint']))throw new InvalidArgumentException('La configuración cambió después de revisarla. Recarga la validación final.',409);
        if(($input['confirm_activation']??null)!=='1')throw new InvalidArgumentException('Confirma la activación de la demostración.');
        if($review['warnings']&&($input['accept_warnings']??null)!=='1')throw new InvalidArgumentException('Revisa y acepta las advertencias antes de activar.');
        $days=(int)$license['duration_days'];if($days<1)throw new InvalidArgumentException('La duración aprobada para esta demo no es válida.',409);
        if(array_key_exists('duration_days',$input)){
            $submittedDays=filter_var($input['duration_days'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if($submittedDays===false)throw new InvalidArgumentException('La duración aprobada para esta demo no es válida.',409);
            if($submittedDays!==$days)throw new InvalidArgumentException('La duración de esta demo quedó definida al preparar el ambiente y no se puede cambiar.',409);
        }
        $start=platformToday();$end=(new DateTimeImmutable($start,new DateTimeZone('America/Caracas')))->modify('+'.($days-1).' days')->format('Y-m-d');
        $db->prepare("UPDATE platform_licenses SET state='active',starts_on=?,ends_on=?,duration_days=?,version=version+1 WHERE organization_id=?")->execute([$start,$end,$days,$env['organization_id']]);
        $db->prepare('INSERT INTO commercial_demo_activations(request_id,organization_id,activated_by,activated_by_portal_account_id,duration_days,starts_on,ends_on,validation_json) VALUES(?,?,?,?,?,?,?,?)')
            ->execute([$request,$env['organization_id'],$portalClient===null?$admin:null,$portalClient,$days,$start,$end,json_encode($review,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
        $snapshot=platformLicense($db,(int)$env['organization_id']);$snapshot['demo_request_id']=$request;
        if($portalClient===null){$snapshot['activation_actor_side']='admin';$snapshot['commercial_admin_id']=$admin;}
        else{$snapshot['activation_actor_side']='client';$snapshot['commercial_portal_account_id']=$portalClient;}
        $db->prepare("INSERT INTO platform_license_history(organization_id,actor_id,event,snapshot_json) VALUES(?,NULL,'demo_activated',?)")->execute([$env['organization_id'],json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
        $db->prepare('UPDATE commercial_demo_requests SET version=version+1,updated_at=?,last_admin_activity=? WHERE id=?')->execute([commercialNow(),commercialNow(),$request]);
        $message='Tu demostración está activa desde '.$start.' hasta '.$end.'. Ya puedes acceder al sistema desde esta solicitud con las credenciales que te entregó administración.';
        $db->prepare("INSERT INTO commercial_demo_events(request_id,status,message) VALUES(?,'approved',?)")->execute([$request,$message]);commercialChatSystemEvent($db,(int)$db->lastInsertId(),'demo_active',$portalClient===null?'client':'admin','demo-active');
        $mail=commercialPlatformMail($db);if($mail['enabled'])commercialMailQueue($db,'demo-activated:'.$request,$r['email'],'Konta · Tu demostración está activa',"Hola, ".$r['full_name'].".\n\n".$message."\n\n".$mail['public_url'].'/portal-demo.php?request='.$request);
        $result=demoActivationRecord($db,$request);$db->commit();return $result;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
