<?php
declare(strict_types=1);

/** Global platform records, separate from operational company configuration. */
function platformInstalled(PDO $db): bool
{
    return (bool)$db->query("SHOW TABLES LIKE 'platform_licenses'")->fetch();
}
function platformUser(PDO $db,int $id): array
{
    $q=$db->prepare('SELECT id,organization_id,platform_owner,active FROM auth_users WHERE id=?');$q->execute([$id]);
    $u=$q->fetch();if(!$u||!$u['active'])throw new InvalidArgumentException('Usuario no autorizado.',403);return $u;
}
function platformRequireOwner(PDO $db,int $actor): array
{
    $u=platformUser($db,$actor);if(!$u['platform_owner'])throw new InvalidArgumentException('Solo el dueño de la plataforma puede modificar organizaciones y licencias.',403);return $u;
}
function platformLicense(PDO $db,int $organization,bool $lock=false): array
{
    $q=$db->prepare('SELECT l.*,o.name,o.companies_created FROM platform_licenses l JOIN platform_organizations o ON o.id=l.organization_id WHERE l.organization_id=?'.($lock?' FOR UPDATE':''));
    $q->execute([$organization]);$l=$q->fetch();if(!$l)throw new InvalidArgumentException('Esta organización no tiene una licencia configurada.',403);return $l;
}
function platformToday(): string {return (new DateTimeImmutable('now',new DateTimeZone('America/Caracas')))->format('Y-m-d');}
function platformLicenseStatus(array $license,?string $today=null): string
{
    $today??=platformToday();if($license['state']!=='active')return $license['state'];
    if($license['starts_on']&&$today<$license['starts_on'])return 'pending';
    if($license['ends_on']&&$today>$license['ends_on'])return 'expired';return 'active';
}
function platformAssertLicense(array $license): void
{
    $state=platformLicenseStatus($license);
    if($state!=='active')throw new InvalidArgumentException(match($state){
        'expired'=>'La licencia de tu organización venció. Comunícate con administración para renovarla.',
        'suspended'=>'La licencia está suspendida. Comunícate con administración.',
        default=>'La licencia todavía no está activa. Comunícate con administración.'},403);
}
function platformAssertLogin(PDO $db,array $user): void
{
    if(!platformInstalled($db)||!empty($user['platform_owner']))return;
    platformAssertLicense(platformLicense($db,(int)$user['organization_id']));
}
function platformModuleAllowed(array $license,string $module): bool
{
    return in_array($module,json_decode($license['modules_json'],true,512,JSON_THROW_ON_ERROR),true);
}
function platformUsage(PDO $db,int $org): array
{
    $q=$db->prepare('SELECT COUNT(*) FROM auth_users WHERE organization_id=? AND active=1 AND platform_owner=0');$q->execute([$org]);$users=(int)$q->fetchColumn();
    $q=$db->prepare('SELECT COUNT(*) FROM business_company WHERE organization_id=?');$q->execute([$org]);$companies=(int)$q->fetchColumn();
    $l=platformLicense($db,$org);return ['users'=>$users,'companies'=>max($companies,(int)$l['companies_created']),'current_companies'=>$companies];
}
function platformAssertTarget(PDO $db,int $actor,string $table,int $id): array
{
    if(!in_array($table,['auth_users','business_company','access_groups'],true))throw new LogicException('Destino no válido.');
    $u=platformUser($db,$actor);$q=$db->prepare("SELECT * FROM `$table` WHERE id=?");$q->execute([$id]);$r=$q->fetch();
    if(!$r||(!$u['platform_owner']&&((int)$r['organization_id']!==(int)$u['organization_id']||($table==='auth_users'&&!empty($r['platform_owner'])))))
        throw new InvalidArgumentException('El registro no pertenece a tu organización o está protegido.',403);
    return $r;
}
/** Caller holds auth_state first: all quota changes share this lock order. */
function platformCreationOrganization(PDO $db,int $actor,array $input,?int $existing=null): int
{
    $u=platformUser($db,$actor);$org=$existing??($u['platform_owner']?(int)($input['organization_id']??$u['organization_id']):(int)$u['organization_id']);
    if(!$u['platform_owner']&&$org!==(int)$u['organization_id'])throw new InvalidArgumentException('Organización no autorizada.',403);
    $l=platformLicense($db,$org,true);if(!$u['platform_owner'])platformAssertLicense($l);return $org;
}
function platformAssertQuota(PDO $db,int $org,string $kind): void
{
    $l=platformLicense($db,$org,true);$usage=platformUsage($db,$org);
    if($usage[$kind]>=(int)$l[$kind==='users'?'user_limit':'company_limit'])
        throw new InvalidArgumentException($kind==='users'?'Se alcanzó el límite de usuarios activos de la licencia.':'Se alcanzó el límite de empresas creadas de la licencia.');
}
function platformAssertCompanyUser(PDO $db,int $company,int $user): void
{
    $q=$db->prepare('SELECT 1 FROM business_company c JOIN auth_users u ON u.id=? WHERE c.id=? AND (c.organization_id=u.organization_id OR u.platform_owner=1)');$q->execute([$user,$company]);
    if(!$q->fetchColumn())throw new InvalidArgumentException('El usuario y la empresa deben pertenecer a la misma organización.',403);
}
function platformAudit(PDO $db,int $org,int $actor,string $event,array $snapshot): void
{
    $db->prepare('INSERT INTO platform_license_history(organization_id,actor_id,event,snapshot_json) VALUES(?,?,?,?)')->execute([$org,$actor,$event,json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
}
function platformSaveLicense(PDO $db,array $input,int $actor,?int $org=null): int
{
    platformRequireOwner($db,$actor);
    $name=trim((string)($input['name']??''));if($name===''||mb_strlen($name)>160)throw new InvalidArgumentException('Escribe el nombre de la organización.');
    $type=$input['license_type']??'demo';$state=$input['state']??'pending';
    if(!in_array($type,['demo','commercial','internal'],true)||!in_array($state,['pending','active','suspended'],true))throw new InvalidArgumentException('Tipo o estado de licencia no válido.');
    $data=['license_type'=>$type,'state'=>$state];
    foreach(['company_limit','user_limit','duration_days'] as $field){$v=filter_var($input[$field]??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>100000]]);if($v===false)throw new InvalidArgumentException('Los límites y la duración deben ser números enteros positivos.');$data[$field]=$v;}
    foreach(['starts_on','ends_on'] as $field){$v=$input[$field]??'';if(!is_string($v)||($v!==''&&(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$v)||!checkdate((int)substr($v,5,2),(int)substr($v,8,2),(int)substr($v,0,4)))))throw new InvalidArgumentException('Fecha de licencia no válida.');$data[$field]=$v===''?null:$v;}
    if($type!=='internal'&&$state==='active') {
        $data['starts_on']??=platformToday();
        if($type==='demo')$data['ends_on']??=(new DateTimeImmutable($data['starts_on']))->modify('+'.($data['duration_days']-1).' days')->format('Y-m-d');
        if(!$data['ends_on'])throw new InvalidArgumentException('Indica la fecha de fin de la licencia.');
    }
    if($data['ends_on']&&(!$data['starts_on']||$data['ends_on']<$data['starts_on']))throw new InvalidArgumentException('La fecha final debe ser igual o posterior al inicio.');
    $modules=$input['modules']??[];$allowed=['dashboard','contactos','ventas','venta_directa','compras','compra_directa','inventario','produccion','contabilidad','restaurante','ajustes'];
    if(!is_array($modules)||!array_is_list($modules)||array_diff($modules,$allowed))throw new InvalidArgumentException('Selecciona módulos válidos.');
    // Settings remain available for account/company administration. Other permissions still apply.
    $modules[]='ajustes';$data['modules_json']=json_encode(array_values(array_unique($modules)),JSON_THROW_ON_ERROR);
    $db->beginTransaction();try {
        authLockState($db);platformRequireOwner($db,$actor);
        if($org){$old=platformLicense($db,$org,true);if((int)$old['version']!==(int)($input['version']??0))throw new InvalidArgumentException('La licencia cambió. Recarga antes de guardar.',409);
            $usage=platformUsage($db,$org);if($usage['users']>$data['user_limit']||$usage['companies']>$data['company_limit'])throw new InvalidArgumentException('Los límites no pueden ser menores que el uso acumulado actual.');
            $db->prepare('UPDATE platform_organizations SET name=? WHERE id=?')->execute([$name,$org]);
            $set=implode(',',array_map(static fn($f)=>"$f=?",array_keys($data)));
            $db->prepare("UPDATE platform_licenses SET $set,version=version+1 WHERE organization_id=?")->execute([...array_values($data),$org]);
        }else{$db->prepare('INSERT INTO platform_organizations(name) VALUES(?)')->execute([$name]);$org=(int)$db->lastInsertId();
            $db->prepare('INSERT INTO platform_licenses(organization_id,'.implode(',',array_keys($data)).') VALUES('.implode(',',array_fill(0,count($data)+1,'?')).')')->execute([$org,...array_values($data)]);}
        platformAudit($db,$org,$actor,isset($old)?'license_updated':'organization_created',platformLicense($db,$org));$db->commit();return $org;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
