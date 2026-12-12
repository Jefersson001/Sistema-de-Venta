<?php
declare(strict_types=1);
require_once __DIR__.'/connection.php';
require_once __DIR__.'/permissions.php';
require_once __DIR__.'/module-page.php';
require_once __DIR__.'/storage-repository.php';
require_once __DIR__.'/reports-xlsx.php';

/*
 * Pestaña «Reportes» común a los módulos.
 * Cada módulo registra sus reportes en reportCatalog(); cada reporte declara
 * su permiso, sus filtros y una función que devuelve columnas y filas.
 * La misma respuesta se muestra en pantalla, en PDF o en Excel.
 */
const REPORT_LIMITS=['html'=>1000,'pdf'=>2500,'xlsx'=>100000];

function reportModules(): array { return ['inventario'=>__DIR__.'/reports-inventory.php','contabilidad'=>__DIR__.'/reports-accounting.php','ventas'=>__DIR__.'/reports-sales.php','compras'=>__DIR__.'/reports-purchases.php','produccion'=>__DIR__.'/reports-production.php']; }
function reportCatalog(string $module): array
{
    $file=reportModules()[$module]??null;if(!$file)return [];
    require_once $file;$function='reportCatalog'.ucfirst($module);
    $catalog=[];foreach($function() as $report)$catalog[$report['key']]=$report+['requires'=>[],'filters'=>[],'group'=>'Reportes'];
    return $catalog;
}
function reportAllowed(array $report): bool
{
    if(!permissionHas($report['resource']))return false;
    foreach($report['requires'] as [$resource,$action])if(!permissionHas($resource,$action))return false;
    return true;
}
/** Permiso con el que se protege la página: el del reporte pedido o el primero disponible. */
function reportRouteResource(string $module,array $query): ?string
{
    $catalog=reportCatalog($module);if(!$catalog)return null;
    $key=is_string($query['report']??null)?$query['report']:'';
    if(isset($catalog[$key]))return reportAllowed($catalog[$key])?$catalog[$key]['resource']:null;
    foreach($catalog as $report)if(reportAllowed($report))return $report['resource'];
    return reset($catalog)['resource'];
}
/** Ordena filas por varias columnas de texto (orden natural, sin distinguir mayúsculas). */
function reportSort(array &$rows,array $keys): void
{
    usort($rows,static function($a,$b)use($keys){foreach($keys as $k){$c=strnatcasecmp((string)($a[$k]??''),(string)($b[$k]??''));if($c!==0)return $c;}return 0;});
}
function reportNextDay(string $date): string { return (new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d'); }
function reportEscape(mixed $value): string { return htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8'); }
function reportToday(): string { return (new DateTimeImmutable('now',new DateTimeZone('America/Caracas')))->format('Y-m-d'); }
function reportDate(mixed $value): ?string
{
    if(!is_string($value)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value))return null;
    $date=DateTimeImmutable::createFromFormat('!Y-m-d',$value);return $date&&$date->format('Y-m-d')===$value?$value:null;
}
function reportDisplayDate(?string $value): string
{
    if(!$value)return '';
    $date=substr($value,0,10);$parts=explode('-',$date);if(count($parts)!==3)return $value;
    return $parts[2].'/'.$parts[1].'/'.$parts[0].(strlen($value)>10?' '.substr($value,11,5):'');
}
function reportNumber(mixed $value,int $decimals=2): string
{
    if($value===null||$value==='')return '';
    return number_format((float)$value,$decimals,',','.');
}

/* ---------- Opciones de los filtros ---------- */

function reportOptions(PDO $db,array $report): array
{
    $types=array_column($report['filters'],'type');$options=[];
    if(in_array('location',$types,true)) {
        $storage=loadStorageRelations($db);$options['storage']=$storage;$list=[];
        foreach($storage['warehouses'] as $warehouse)$list['w'.$warehouse['id']]=$warehouse['name'].' (todo el almacén)';
        foreach($storage['locations'] as $location)if($location['location_type']==='internal')$list['l'.$location['id']]=storageLabel($storage,(int)$location['warehouse_id'],(int)$location['id']);
        asort($list,SORT_NATURAL|SORT_FLAG_CASE);$options['location']=$list;
    }
    if(in_array('category',$types,true))$options['category']=reportCategoryLabels($db);
    foreach($report['filters'] as $filter)if($filter['type']==='select')$options[$filter['name']]=($filter['source'])($db);
    if(in_array('product',$types,true)) {
        $options['product']=$db->query("SELECT id,name FROM inventory_products WHERE product_type='goods' ORDER BY name,id")->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    return $options;
}
function reportCategoryLabels(PDO $db): array
{
    $rows=$db->query('SELECT id,name,parent_id FROM inventory_categories ORDER BY name,id')->fetchAll();$byId=array_column($rows,null,'id');$labels=[];
    foreach($rows as $row){$names=[];$seen=[];$current=$row;while($current&&!isset($seen[$current['id']])){$seen[$current['id']]=true;array_unshift($names,$current['name']);$current=$byId[$current['parent_id']??0]??null;}$labels[(int)$row['id']]=implode(' / ',$names);}
    asort($labels,SORT_NATURAL|SORT_FLAG_CASE);return $labels;
}
/** Categoría elegida y todas sus subcategorías. */
function reportCategoryIds(PDO $db,int $category): array
{
    $rows=$db->query('SELECT id,parent_id FROM inventory_categories')->fetchAll();$ids=[$category];
    for($changed=true;$changed;){$changed=false;foreach($rows as $row)if(in_array((int)$row['parent_id'],$ids,true)&&!in_array((int)$row['id'],$ids,true)){$ids[]=(int)$row['id'];$changed=true;}}
    return $ids;
}
/** Ubicaciones internas incluidas en «w12» (almacén) o «l34» (ubicación y sus hijas). */
function reportLocationIds(array $storage,string $value): array
{
    $internal=array_filter($storage['locations'],static fn($l)=>$l['location_type']==='internal');
    if(str_starts_with($value,'w'))return array_values(array_map(static fn($l)=>(int)$l['id'],array_filter($internal,static fn($l)=>(int)$l['warehouse_id']===(int)substr($value,1))));
    $ids=[(int)substr($value,1)];
    for($changed=true;$changed;){$changed=false;foreach($internal as $l)if(in_array((int)$l['parent_id'],$ids,true)&&!in_array((int)$l['id'],$ids,true)){$ids[]=(int)$l['id'];$changed=true;}}
    return $ids;
}

/* ---------- Lectura y validación de filtros ---------- */

function reportFilterDefaults(array $filter): array
{
    $today=reportToday();
    return match($filter['type']){
        'date_range'=>['from'=>substr($today,0,8).'01','to'=>$today],
        'cutoff'=>['cutoff'=>$today],
        'days'=>[$filter['name']??'days'=>(string)($filter['default']??90)],
        'choice'=>[$filter['name']=>(string)($filter['default']??array_key_first($filter['options']))],
        'check'=>[$filter['name']=>!empty($filter['default'])?'1':''],
        'location'=>['location'=>''],'category'=>['category_id'=>''],'product'=>['product_id'=>''],
        'select'=>[$filter['name']=>''],
        default=>[],
    };
}
function reportReadFilters(array $report,array $input,array $options,bool $submitted): array
{
    $values=[];$errors=[];
    foreach($report['filters'] as $filter) {
        foreach(reportFilterDefaults($filter) as $name=>$default) {
            $raw=$input[$name]??null;
            if($filter['type']==='check')$values[$name]=$submitted?(($raw??'')==='1'?'1':''):$default;
            else $values[$name]=is_string($raw)?trim($raw):$default;
        }
        switch($filter['type']) {
            case 'date_range':
                $from=reportDate($values['from']);$to=reportDate($values['to']);
                if(!$from||!$to)$errors[]='Indica un rango de fechas válido.';
                elseif($from>$to)$errors[]='La fecha inicial no puede ser posterior a la final.';
                break;
            case 'cutoff':
                $cutoff=reportDate($values['cutoff']);
                if(!$cutoff)$errors[]='Indica una fecha de corte válida.';
                elseif($cutoff>reportToday())$errors[]='La fecha de corte no puede ser futura.';
                break;
            case 'location':
                if($values['location']!==''&&!isset($options['location'][$values['location']]))$errors[]='Selecciona un almacén o una ubicación válida.';
                break;
            case 'category':
                if($values['category_id']!==''&&!isset($options['category'][(int)$values['category_id']]))$errors[]='Selecciona una categoría válida.';
                break;
            case 'product':
                if($values['product_id']===''&&!empty($filter['required']))$errors[]='Selecciona un producto.';
                elseif($values['product_id']!==''&&!isset($options['product'][(int)$values['product_id']]))$errors[]='Selecciona un producto válido.';
                break;
            case 'days':
                $name=$filter['name']??'days';
                if(!preg_match('/^\d{1,4}$/D',$values[$name])||(int)$values[$name]<1)$errors[]='Indica un número de días entre 1 y 9999.';
                break;
            case 'choice':
                if(!isset($filter['options'][$values[$filter['name']]]))$errors[]='Selecciona una opción válida en «'.$filter['label'].'».';
                break;
            case 'select':
                $name=$filter['name'];$list=$options[$name]??[];
                // «first»: la primera opción es el valor inicial (p. ej. la moneda principal).
                if($values[$name]===''&&($filter['default']??'')==='first'&&$list)$values[$name]=(string)array_key_first($list);
                if($values[$name]===''){if(!empty($filter['required']))$errors[]='Selecciona '.mb_strtolower($filter['label']).'.';}
                elseif(!isset($list[$values[$name]]))$errors[]='Selecciona una opción válida en «'.$filter['label'].'».';
                break;
        }
    }
    return [$values,$errors];
}
/** Texto de los filtros aplicados para el encabezado del reporte. */
function reportFilterSummary(array $report,array $values,array $options): array
{
    $lines=[];
    foreach($report['filters'] as $filter) {
        switch($filter['type']) {
            case 'date_range':$lines[]=['Período',reportDisplayDate($values['from']).' al '.reportDisplayDate($values['to'])];break;
            case 'cutoff':$lines[]=['Fecha de corte',reportDisplayDate($values['cutoff'])];break;
            case 'location':$lines[]=['Almacén o ubicación',$values['location']===''?'Todos':$options['location'][$values['location']]];break;
            case 'category':$lines[]=['Categoría',$values['category_id']===''?'Todas':$options['category'][(int)$values['category_id']]];break;
            case 'product':$lines[]=['Producto',$values['product_id']===''?'Todos':$options['product'][(int)$values['product_id']]];break;
            case 'days':$lines[]=[$filter['label']??'Días',$values[$filter['name']??'days']];break;
            case 'choice':$lines[]=[$filter['label'],$filter['options'][$values[$filter['name']]]];break;
            case 'select':$lines[]=[$filter['label'],$values[$filter['name']]===''?($filter['all']??'Todos'):($options[$filter['name']][$values[$filter['name']]]??'')];break;
            case 'check':if($values[$filter['name']]==='1')$lines[]=[$filter['label'],'Sí'];break;
        }
    }
    return $lines;
}

/* ---------- Ejecución ---------- */

function reportCompanies(): array
{
    $context=$GLOBALS['company_context']??null;if(!$context)return [];
    $names=[];foreach($context['companies'] as $company)$names[(int)$company['id']]=$company['name']?:'Empresa '.$company['id'];
    $ids=array_map('intval',$context['read_selected']??$context['selected']??[]);
    return array_intersect_key($names,array_flip($ids));
}
function reportRun(PDO $db,array $report,array $values,array $options,string $format): array
{
    $limit=REPORT_LIMITS[$format]??REPORT_LIMITS['html'];
    $result=($report['run'])($db,$values,$options,$limit)+['rows'=>[],'notes'=>[],'summary'=>[]];
    $result['truncated']=count($result['rows'])>$limit;
    if($result['truncated'])$result['rows']=array_slice($result['rows'],0,$limit);
    $companies=reportCompanies();
    if(count($companies)>1&&$result['rows']&&array_key_exists('company_id',$result['rows'][0])) {
        array_unshift($result['columns'],['key'=>'company_name','label'=>'Empresa','type'=>'text']);
        foreach($result['rows'] as &$row)$row['company_name']=$companies[(int)$row['company_id']]??'';unset($row);
    }
    $result['totals']=[];
    foreach($result['columns'] as $column)if(!empty($column['sum'])) {
        $total='0';foreach($result['rows'] as $row)$total=bcadd($total,(string)($row[$column['key']]??'0'),4);$result['totals'][$column['key']]=$total;
    }
    return $result;
}
function reportCell(array $column,array $row,bool $raw=false): string|float|null
{
    $value=$row[$column['key']]??null;
    if($raw)return in_array($column['type'],['number','money'],true)&&$value!==null&&$value!==''?(float)$value:($column['type']==='date'||$column['type']==='datetime'?reportDisplayDate($value):($value===null?'':(string)$value));
    return match($column['type']){
        'number'=>reportNumber($value,$column['decimals']??2),'money'=>reportNumber($value,2),
        'date','datetime'=>reportDisplayDate($value),default=>(string)($value??''),
    };
}
function reportCompanyHeader(PDO $db): array
{
    $companies=reportCompanies();$active=companyActiveId();
    $q=createDatabaseConnection(true)->prepare('SELECT name,legal_name,tax_id FROM business_company WHERE id=?');$q->execute([$active]);$row=$q->fetch()?:[];
    $name=count($companies)>1?implode(' · ',$companies):($row['legal_name']??''?:($row['name']??''));
    return ['name'=>$name,'tax_id'=>count($companies)>1?'':($row['tax_id']??'')];
}

/* ---------- Página ---------- */

function renderModuleReports(string $module): void
{
    $catalog=array_filter(reportCatalog($module),'reportAllowed');
    $key=is_string($_GET['report']??null)?$_GET['report']:'';
    $format=in_array($_GET['format']??'',['pdf','xlsx'],true)?$_GET['format']:'html';
    $page=['area'=>'module_reports','module'=>$module,'catalog'=>$catalog,'report'=>null,'errors'=>[],'filters'=>[],'options'=>[],'result'=>null];
    if($key!==''&&!isset($catalog[$key])){http_response_code(404);$page['errors'][]='El reporte solicitado no existe o tu grupo no puede consultarlo.';}
    try {
        $db=createDatabaseConnection();
        $page['optionsByReport']=[];$page['defaults']=[];
        foreach($catalog as $reportKey=>$report){$page['optionsByReport'][$reportKey]=reportOptions($db,$report);$page['defaults'][$reportKey]=reportReadFilters($report,[],$page['optionsByReport'][$reportKey],false)[0];}
        if(isset($catalog[$key])&&!isset($_GET['run']))$page['open']=$key;
        elseif(isset($catalog[$key])) {
            $report=$catalog[$key];$options=$page['optionsByReport'][$key];
            [$values,$errors]=reportReadFilters($report,$_GET,$options,isset($_GET['run']));
            $page['report']=$report;$page['filters']=$values;$page['options']=$options;$page['errors']=$errors;
            if(!$errors) {
                $result=reportRun($db,$report,$values,$options,$format);
                $result['filterSummary']=reportFilterSummary($report,$values,$options);
                $result['company']=reportCompanyHeader($db);
                $result['generated']=(new DateTimeImmutable('now',new DateTimeZone('America/Caracas')))->format('Y-m-d H:i');
                $result['moduleName']=(require __DIR__.'/config/modules.php')[$module]['name']??$module;
                if($format==='xlsx')reportSendXlsx($report,$result);
                if($format==='pdf')reportSendPdf($report,$result);
                $page['result']=$result;
            } elseif($format!=='html') {http_response_code(422);}
        }
    } catch(PDOException $exception) {
        error_log('Reportes '.$module.': '.$exception->getMessage());http_response_code(503);
        $page['errors'][]='No se pudo generar el reporte. Intenta nuevamente.';$page['result']=null;
    }
    renderModulePage($module,false,$page);
}
function reportQuery(array $report,array $values,array $extra=[]): string
{
    return http_build_query(['report'=>$report['key'],'run'=>'1']+$values+$extra);
}
function reportFileName(array $report,string $extension): string
{
    $ascii=strtr($report['title'],['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ü'=>'u','ñ'=>'n','Á'=>'A','É'=>'E','Í'=>'I','Ó'=>'O','Ú'=>'U','Ü'=>'U','Ñ'=>'N']);
    $slug=strtolower(trim((string)preg_replace('/[^a-zA-Z0-9]+/','-',$ascii),'-'));
    return ($slug?:$report['key']).'-'.reportToday().'.'.$extension;
}
function reportSendXlsx(array $report,array $result): never
{
    $header=[[$result['company']['name'].($result['company']['tax_id']?' · RIF '.$result['company']['tax_id']:'')],[$report['title']]];
    foreach($result['filterSummary'] as [$label,$value])$header[]=[$label.': '.$value];
    $header[]=['Generado: '.reportDisplayDate($result['generated'])];
    $columns=$result['columns'];$rows=[];
    foreach($result['rows'] as $row){$line=[];foreach($columns as $column)$line[]=reportCell($column,$row,true);$rows[]=$line;}
    if($result['totals']){$line=[];foreach($columns as $i=>$column)$line[]=isset($result['totals'][$column['key']])?(float)$result['totals'][$column['key']]:($i===0?'Total':'');$rows[]=$line;}
    $footer=[];foreach($result['summary'] as [$label,$value])$footer[]=[$label,$value];
    foreach($result['notes'] as $note)$footer[]=[$note];
    if($result['truncated'])$footer[]=['El reporte se limitó a '.count($result['rows']).' filas. Ajusta los filtros para ver el resto.'];
    $content=reportXlsx($report['title'],$header,array_column($columns,'label'),array_map(static fn($c)=>$c['type'],$columns),$rows,$footer,(bool)$result['totals']);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="'.reportFileName($report,'xlsx').'"');
    header('Content-Length: '.strlen($content));header('Cache-Control: private, no-store');
    echo $content;exit;
}
function reportSendPdf(array $report,array $result): never
{
    require_once dirname(__DIR__).'/vendor/autoload.php';
    ob_start();require dirname(__DIR__).'/html/reports/pdf.php';$html=ob_get_clean();
    $options=new \Dompdf\Options();$options->set('isRemoteEnabled',false);$options->set('isPhpEnabled',false);$options->set('isJavascriptEnabled',false);
    $options->set('chroot',dirname(__DIR__).'/vendor/dompdf/dompdf/lib/fonts');$options->set('defaultFont','DejaVu Sans');
    $pdf=new \Dompdf\Dompdf($options);$pdf->loadHtml($html,'UTF-8');
    $pdf->setPaper('A4',count($result['columns'])>6?'landscape':'portrait');$pdf->render();
    $canvas=$pdf->getCanvas();$font=$pdf->getFontMetrics()->getFont('DejaVu Sans');
    $canvas->page_text($canvas->get_width()-110,$canvas->get_height()-28,'Página {PAGE_NUM} de {PAGE_COUNT}',$font,7,[0.4,0.45,0.5]);
    $content=$pdf->output();
    header('Content-Type: application/pdf');header('Content-Disposition: inline; filename="'.reportFileName($report,'pdf').'"');
    header('Content-Length: '.strlen($content));header('Cache-Control: private, no-store');
    echo $content;exit;
}
