<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/auth-server.php';
require_once dirname(__DIR__).'/php/company-repository.php';

function riCheck(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}
function riText(string $html): string {return html_entity_decode(preg_replace('/\s+/u',' ',strip_tags(preg_replace('/<(script|style)\b.*?<\/\1>/is','',$html)??''))??'',ENT_QUOTES|ENT_HTML5,'UTF-8');}
/** Texto de una fila de la tabla del reporte que contiene $needle. */
function riRow(string $html,string $needle): ?string
{
    if(!preg_match_all('/<tr>(.*?)<\/tr>/s',$html,$rows))return null;
    foreach($rows[1] as $row){$text=riText(str_replace('</td>','</td> | ',$row));if(str_contains($text,$needle))return $text;}
    return null;
}

$s=startAuthTestServer();$cookies=[];
try {
    $db=$s['db'];
    $migration=require dirname(__DIR__).'/php/migrations/versioned/20261211121441_transferencias_entre_empresas.php';$migration($db);
    if(!$db->query('SELECT id FROM business_company WHERE id=1')->fetchColumn()){$db->exec("INSERT INTO business_company(id,name) VALUES(1,'Empresa inicial de prueba')");companySeedDefaults($db,1);}
    $password=bin2hex(random_bytes(12));$login='reportes.'.bin2hex(random_bytes(4));$setup=prepareFirstAdministrator($db);
    $actor=createFirstAdministrator($db,['name'=>'Reportes','login'=>$login,'password'=>$password,'password_confirmation'=>$password],hash('sha256',$setup));
    $db->prepare('UPDATE auth_users SET must_change_password=0 WHERE id=?')->execute([$actor]);
    $second=createBusinessCompany($db,['name'=>'Sucursal Reportes'],$actor);
    $db->prepare('INSERT IGNORE INTO company_user_access(user_id,company_id) VALUES(?,?)')->execute([$actor,1]);
    $tag=bin2hex(random_bytes(3));$today=new DateTimeImmutable('now',new DateTimeZone('America/Caracas'));
    $day=static fn(int $offset): string=>$today->modify(($offset>=0?'+':'').$offset.' days')->format('Y-m-d');

    $db->exec('SET @nexo_company_id=1');
    $warehouse=static function(string $name)use($db): array {
        $db->prepare('INSERT INTO inventory_warehouses(name) VALUES(?)')->execute([$name]);$id=(int)$db->lastInsertId();
        $db->prepare("INSERT INTO inventory_locations(name,warehouse_id,location_type) VALUES('Existencias',?,'internal')")->execute([$id]);return [$id,(int)$db->lastInsertId()];
    };
    [$centralWarehouse,$central]=$warehouse('Central '.$tag);[,$store]=$warehouse('Tienda '.$tag);
    $supplier=(int)$db->query("SELECT id FROM inventory_locations WHERE system_key='default_supplier' AND company_id=1")->fetchColumn();
    $customer=(int)$db->query("SELECT id FROM inventory_locations WHERE system_key='default_customer' AND company_id=1")->fetchColumn();
    riCheck($supplier>0&&$customer>0,'Faltan las ubicaciones de proveedores y clientes.');
    $db->prepare('INSERT INTO inventory_categories(name) VALUES(?)')->execute(['Bebidas '.$tag]);$category=(int)$db->lastInsertId();
    $product=static function(string $name,string $cost,string $currency='USD',?int $category=null,string $tracking='none')use($db): int {
        $db->prepare("INSERT INTO inventory_products(name,sale_price,cost_price,product_type,tracking_mode,currency_code,category_id) VALUES(?,5,?,'goods',?,?,?)")->execute([$name,$cost,$tracking,$currency,$category]);return (int)$db->lastInsertId();
    };
    $juice=$product('Jugo '.$tag,'2.50','USD',$category);$sugar=$product('Azúcar '.$tag,'10.00','VES');$cheese=$product('Queso '.$tag,'4.00','USD',null,'lot');
    // Operaciones validadas con sus movimientos en fechas conocidas.
    $move=static function(string $type,int $from,int $to,int $product,string $qty,string $date)use($db): int {
        static $n=0;$n++;
        $db->prepare("INSERT INTO inventory_operations(name,operation_type,status,source_location_id,destination_location_id,scheduled_date) VALUES(?,?,'done',?,?,?)")->execute(['RPT/'.$n.'/'.bin2hex(random_bytes(2)),$type,$from,$to,$date]);$op=(int)$db->lastInsertId();
        $db->prepare('INSERT INTO inventory_operation_lines(operation_id,product_id,quantity,demand) VALUES(?,?,?,?)')->execute([$op,$product,$qty,$qty]);$line=(int)$db->lastInsertId();
        $db->prepare('INSERT INTO inventory_stock_moves(operation_id,line_id,product_id,location_id,quantity,created_at) VALUES(?,?,?,?,?,?)')->execute([$op,$line,$product,$from,'-'.$qty,$date.' 10:00:00']);
        $db->prepare('INSERT INTO inventory_stock_moves(operation_id,line_id,product_id,location_id,quantity,created_at) VALUES(?,?,?,?,?,?)')->execute([$op,$line,$product,$to,$qty,$date.' 10:00:00']);
        $GLOBALS['ri_dates'][$line]=$date.' 10:00:00';
        return $op;
    };
    $move('receipt',$supplier,$central,$juice,'10.00',$day(-40));
    $delivery=$move('delivery',$central,$customer,$juice,'3.00',$day(-20));
    $move('internal',$central,$store,$juice,'2.00',$day(-5));
    // Los triggers fechan los movimientos al crearlos; en la base aislada se llevan al pasado.
    riCheck((bool)preg_match('/^nexo_auth_test_[a-f0-9]{16}$/D',(string)$db->query('SELECT DATABASE()')->fetchColumn()),'El ajuste de fechas requiere una base aislada.');
    $db->exec('DROP TRIGGER IF EXISTS mc_inventory_stock_moves_update');
    try {foreach($GLOBALS['ri_dates'] as $line=>$date)$db->prepare('UPDATE inventory_stock_moves SET created_at=? WHERE line_id=?')->execute([$date,$line]);}
    finally {require_once dirname(__DIR__).'/php/company-schema.php';installCompanyTriggers($db,'inventory_stock_moves',companyTables());}
    $stock=static function(int $product,int $location,string $qty)use($db): void {$db->prepare('INSERT INTO inventory_stock(product_id,location_id,quantity) VALUES(?,?,?)')->execute([$product,$location,$qty]);};
    $stock($juice,$central,'5.00');$stock($juice,$store,'2.00');$stock($sugar,$central,'4.00');$stock($cheese,$central,'3.00');
    $lot=static function(string $name,?string $expires,string $qty)use($db,$cheese,$central): void {
        $db->prepare("INSERT INTO inventory_lots(product_id,name,tracking_mode,expiration_date) VALUES(?,?,'lot',?)")->execute([$cheese,$name,$expires]);
        $db->prepare('INSERT INTO inventory_lot_stock(lot_id,product_id,location_id,quantity) VALUES(?,?,?,?)')->execute([(int)$db->lastInsertId(),$cheese,$central,$qty]);
    };
    $lot('VENCIDO-'.$tag,$day(-3),'1.00');$lot('PRONTO-'.$tag,$day(10),'1.00');$lot('LEJANO-'.$tag,$day(200),'1.00');
    $db->prepare("INSERT INTO inventory_adjustments(name,location_id,adjustment_date,reason,status,applied_at) VALUES(?,?,?,?,'done',?)")->execute(['AJ/'.$tag,$central,$day(-4),'Conteo mensual',$day(-4).' 09:00:00']);$adjustment=(int)$db->lastInsertId();
    $db->prepare('INSERT INTO inventory_adjustment_lines(adjustment_id,position,product_id,theoretical_quantity,counted_quantity,difference) VALUES(?,1,?,6,5,-1)')->execute([$adjustment,$juice]);
    $db->prepare('INSERT INTO inventory_adjustment_lines(adjustment_id,position,product_id,theoretical_quantity,counted_quantity,difference) VALUES(?,2,?,4,4,0)')->execute([$adjustment,$sugar]);
    // Datos de otra empresa: nunca deben aparecer en los reportes de la empresa 1.
    $db->exec('SET @nexo_company_id='.$second);
    $db->prepare('INSERT INTO inventory_warehouses(name) VALUES(?)')->execute(['Ajeno '.$tag]);$foreignWarehouse=(int)$db->lastInsertId();
    $db->prepare("INSERT INTO inventory_locations(name,warehouse_id,location_type) VALUES('Existencias',?,'internal')")->execute([$foreignWarehouse]);$foreignLocation=(int)$db->lastInsertId();
    $foreign=$product('Producto ajeno '.$tag,'1.00');$stock($foreign,$foreignLocation,'9.00');
    $db->exec('SET @nexo_company_id=1');

    $cookie=$cookies[]=tempnam(sys_get_temp_dir(),'reports-');
    [, $html]=authTestRequest($s,'/login.php',$cookie);riCheck(authTestRequest($s,'/login.php',$cookie,['csrf'=>authTestToken($html),'login'=>$login,'password'=>$password])[0]===303,'No inició sesión.');
    $base='/modules/inventario/reportes.php';
    $run=static function(string $report,array $filters,string $format='html',?string $who=null)use($s,&$cookie,$base): array {
        return authTestRequest($s,$base.'?'.http_build_query(['report'=>$report,'run'=>'1','format'=>$format]+$filters),$who??$cookie);
    };

    // 1. Pestaña y catálogo.
    [$code,$html]=authTestRequest($s,$base,$cookie);
    riCheck($code===200,'La pestaña Reportes no abre: '.$code);
    riCheck(preg_match('/<a class="module-navigation-link module-navigation-active" href="reportes.php" aria-current="page">Reportes<\/a>/',$html)===1,'La pestaña Reportes no aparece activa en el menú.');
    foreach(['Existencias por almacén','Valorización del inventario','Kardex por producto','Historial de movimientos','Ajustes de inventario','Transferencias entre empresas','Lotes por vencer','Productos sin movimiento'] as $title)
        riCheck(str_contains($html,'>'.$title.'</span>'),'Falta la tarjeta «'.$title.'».');
    riCheck(substr_count($html,'<dialog class="contact-sheet invoice-wizard report-dialog"')===9,'Cada reporte necesita su ventana de filtros.');
    riCheck(str_contains($html,'name="format" value="pdf" formtarget="_blank"')&&str_contains($html,'name="format" value="xlsx"'),'La ventana no ofrece PDF y Excel.');
    riCheck(!str_contains($html,'Informes <span'),'El menú antiguo «Informes» sigue visible.');
    [, $html]=authTestRequest($s,$base.'?report=kardex',$cookie);
    riCheck(str_contains($html,'id="report-dialog-kardex" aria-labelledby="report-dialog-kardex-title" data-report-reopen'),'El enlace directo no abre la ventana del reporte.');

    // 2. Existencias actuales y a una fecha de corte.
    [$code,$html]=$run('stock',['cutoff'=>$day(0),'group'=>'location']);
    riCheck($code===200,'Existencias no se generó: '.$code);
    $row=riRow($html,'Jugo '.$tag);riCheck($row!==null&&str_contains($row,'Existencias / Central '.$tag)&&str_contains($row,'5,00'),'Existencias no muestra el jugo en Central: '.$row);
    riCheck(riRow($html,'Azúcar '.$tag)!==null,'Existencias no muestra el azúcar.');
    riCheck(!str_contains($html,'Producto ajeno '.$tag),'Existencias muestra productos de otra empresa.');
    riCheck(str_contains($html,'Reservado')&&str_contains($html,'<th scope="row">Total</th>'),'Existencias de hoy necesita reservado y total.');
    [, $html]=$run('stock',['cutoff'=>$day(-10),'group'=>'location','location'=>'w'.$centralWarehouse]);
    $row=riRow($html,'Jugo '.$tag);riCheck($row!==null&&str_contains($row,'7,00'),'La existencia al corte no se reconstruyó con los movimientos: '.$row);
    riCheck(riRow($html,'Tienda '.$tag)===null&&!str_contains($html,'>Reservado</th>'),'El corte anterior no debe mostrar la tienda ni reservas.');
    [, $html]=$run('stock',['cutoff'=>$day(0),'group'=>'product','product_id'=>(string)$juice]);
    $row=riRow($html,'Jugo '.$tag);riCheck($row!==null&&str_contains($row,'7,00'),'El total por producto no suma las ubicaciones: '.$row);
    [$code,$html]=$run('stock',['cutoff'=>$day(3),'group'=>'location']);
    riCheck($code===200&&str_contains($html,'La fecha de corte no puede ser futura.')&&str_contains($html,'data-report-reopen'),'Una fecha futura debe volver a la ventana con el error.');

    // 3. Valorización: cantidad por costo, totales por moneda.
    [, $html]=$run('valuation',['cutoff'=>$day(0),'group'=>'product']);
    $row=riRow($html,'Jugo '.$tag);riCheck($row!==null&&str_contains($row,'17,50')&&str_contains($row,'2,50'),'La valorización del jugo no es 7 × 2,50: '.$row);
    riCheck(str_contains(riText($html),'Valor total USD')&&str_contains(riText($html),'Valor total VES'),'La valorización necesita un total por moneda.');
    [, $html]=$run('valuation',['cutoff'=>$day(0),'group'=>'category','category_id'=>(string)$category]);
    $row=riRow($html,'Bebidas '.$tag);riCheck($row!==null&&str_contains($row,'17,50'),'La valorización por categoría no suma: '.$row);

    // 4. Kardex con saldo inicial, entradas, salidas y saldo final.
    [, $html]=$run('kardex',['product_id'=>(string)$juice,'from'=>$day(-30),'to'=>$day(0),'location'=>'']);
    $text=riText($html);
    riCheck(str_contains((string)riRow($html,'Saldo inicial'),'10,00'),'El kardex no calcula el saldo inicial.');
    $row=riRow($html,'Entrega');riCheck($row!==null&&str_contains($row,'3,00')&&str_contains($row,'7,00'),'El kardex no registra la entrega: '.$row);
    $row=riRow($html,'Traslado interno');riCheck($row!==null&&substr_count($row,'2,00')===2,'El traslado debe aparecer como entrada y salida: '.$row);
    riCheck(preg_match('/Saldo final\s*7,00/u',$text)===1,'El kardex no informa el saldo final.');
    [, $html]=$run('kardex',['product_id'=>(string)$juice,'from'=>$day(-30),'to'=>$day(0),'location'=>'l'.$store]);
    riCheck(preg_match('/Saldo inicial\s*0,00/u',riText($html))===1&&preg_match('/Saldo final\s*2,00/u',riText($html))===1,'El kardex por ubicación no filtra la tienda.');
    [$code,$html]=$run('kardex',['from'=>$day(-30),'to'=>$day(0)]);
    riCheck(str_contains($html,'Selecciona un producto.')&&str_contains($html,'id="report-dialog-kardex" aria-labelledby="report-dialog-kardex-title" data-report-reopen'),'El kardex sin producto debe pedirlo en la ventana.');
    [, $html]=$run('kardex',['product_id'=>(string)$juice,'from'=>$day(0),'to'=>$day(-5)]);
    riCheck(str_contains($html,'La fecha inicial no puede ser posterior a la final.'),'Un rango invertido debe rechazarse.');

    // 5. Historial filtrado por tipo.
    [, $html]=$run('movements',['from'=>$day(-60),'to'=>$day(0),'kind'=>'delivery']);
    riCheck(str_contains($html,'>Entrega<')&&!str_contains($html,'>Recepción<')&&!str_contains($html,'>Traslado interno<'),'El historial no filtra por tipo de movimiento.');

    // 6. Ajustes con su valor.
    [, $html]=$run('adjustments',['from'=>$day(-30),'to'=>$day(0),'only_differences'=>'1']);
    $row=riRow($html,'Jugo '.$tag);riCheck($row!==null&&str_contains($row,'Conteo mensual')&&str_contains($row,'-1,00')&&str_contains($row,'-2,50'),'El ajuste no muestra la pérdida valorizada: '.$row);
    riCheck(riRow($html,'Azúcar '.$tag)===null,'«Solo líneas con diferencia» debe ocultar las líneas sin cambio.');
    [, $html]=$run('adjustments',['from'=>$day(-30),'to'=>$day(0)]);
    riCheck(riRow($html,'Azúcar '.$tag)!==null,'Sin marcar la casilla deben verse todas las líneas.');

    // 7. Lotes por vencer.
    [, $html]=$run('lots',['state'=>'expiring','days'=>'30']);
    riCheck(str_contains((string)riRow($html,'VENCIDO-'.$tag),'Vencido')&&str_contains((string)riRow($html,'PRONTO-'.$tag),'Por vencer')&&riRow($html,'LEJANO-'.$tag)===null,'Lotes por vencer no clasifica los vencimientos.');
    [, $html]=$run('lots',['state'=>'expired','days'=>'30']);
    riCheck(riRow($html,'VENCIDO-'.$tag)!==null&&riRow($html,'PRONTO-'.$tag)===null,'«Solo vencidos» muestra lotes vigentes.');

    // 8. Productos sin movimiento.
    [, $html]=$run('idle',['days'=>'30','only_stock'=>'1']);
    riCheck(riRow($html,'Azúcar '.$tag)!==null&&riRow($html,'Jugo '.$tag)===null,'Sin movimiento debe incluir el azúcar y excluir el jugo movido hace 5 días.');
    [, $html]=$run('idle',['days'=>'3','only_stock'=>'1']);
    riCheck(riRow($html,'Jugo '.$tag)!==null,'El jugo lleva 5 días sin moverse.');

    // 9. Transferencias entre empresas sin datos.
    [$code,$html]=$run('intercompany',['from'=>$day(-30),'to'=>$day(0),'direction'=>'all']);
    riCheck($code===200&&str_contains($html,'No hay datos que coincidan'),'Transferencias entre empresas sin datos debe avisarlo.');

    // 10. Excel y PDF.
    [$code,$body,,$headers]=$run('stock',['cutoff'=>$day(0),'group'=>'location'],'xlsx');
    riCheck($code===200&&str_starts_with($body,'PK')&&preg_grep('/^Content-Type: application\/vnd\.openxmlformats-officedocument\.spreadsheetml\.sheet/i',$headers),'Excel no se descargó.');
    riCheck((bool)preg_grep('/^Content-Disposition: attachment; filename="existencias-por-almacen-\d{4}-\d{2}-\d{2}\.xlsx"/i',$headers),'Excel necesita un nombre de archivo descriptivo.');
    $file=tempnam(sys_get_temp_dir(),'xlsx');file_put_contents($file,$body);$zip=new ZipArchive();riCheck($zip->open($file)===true,'El Excel no es un archivo válido.');
    $sheet=(string)$zip->getFromName('xl/worksheets/sheet1.xml');$zip->close();@unlink($file);
    $xml=new DOMDocument();riCheck($xml->loadXML($sheet),'La hoja de Excel no es XML válido.');
    riCheck(str_contains($sheet,'Existencias por almacén')&&str_contains($sheet,'Jugo '.$tag)&&str_contains($sheet,'<v>5</v>'),'El Excel no contiene el reporte con números reales.');
    [$code,$body,,$headers]=$run('kardex',['product_id'=>(string)$juice,'from'=>$day(-30),'to'=>$day(0),'location'=>''],'pdf');
    riCheck($code===200&&str_starts_with($body,'%PDF')&&preg_grep('/^Content-Type: application\/pdf/i',$headers),'El PDF del kardex no se generó.');

    // 11. Permisos: el grupo Inventario no ve costos ni lotes.
    $limited='inventario.'.bin2hex(random_bytes(4));
    $limitedId=saveAuthUser($db,['name'=>'Inventario','login'=>$limited,'email'=>'','active'=>'1','groups'=>[(int)$db->query("SELECT id FROM access_groups WHERE system_key='inventory'")->fetchColumn()],'password'=>$password,'password_confirmation'=>$password],null,null,$actor,bin2hex(random_bytes(32)));
    $db->prepare('UPDATE auth_users SET must_change_password=0 WHERE id=?')->execute([$limitedId]);
    $db->prepare('INSERT IGNORE INTO company_user_access(user_id,company_id) VALUES(?,1)')->execute([$limitedId]);
    $other=$cookies[]=tempnam(sys_get_temp_dir(),'reports-limited-');
    [, $html]=authTestRequest($s,'/login.php',$other);authTestRequest($s,'/login.php',$other,['csrf'=>authTestToken($html),'login'=>$limited,'password'=>$password]);
    [$code,$html]=authTestRequest($s,$base,$other);
    riCheck($code===200&&str_contains($html,'>Existencias por almacén</span>')&&!str_contains($html,'>Valorización del inventario</span>')&&!str_contains($html,'>Lotes por vencer</span>'),'El grupo Inventario ve reportes sin permiso.');
    riCheck($run('valuation',['cutoff'=>$day(0),'group'=>'product'],'html',$other)[0]===403,'La valorización debe rechazarse sin permiso de costos.');
    riCheck($run('lots',['state'=>'all','days'=>'30'],'xlsx',$other)[0]===403,'Lotes debe rechazarse sin permiso de lotes.');
    [, $html]=$run('adjustments',['from'=>$day(-30),'to'=>$day(0),'only_differences'=>'1'],'html',$other);
    riCheck(riRow($html,'Jugo '.$tag)!==null&&!str_contains($html,'Valor de la diferencia'),'Ajustes no debe mostrar valores sin permiso de costos.');

    // 12. Varias empresas seleccionadas: columna Empresa y datos de ambas.
    [, $html]=authTestRequest($s,'/modules/inventario/index.php',$cookie);
    $switch=authTestRequest($s,'/empresas.php',$cookie,['csrf'=>authTestToken($html),'companies'=>[1,$second],'active_company'=>1,'next'=>'/project'.$base]);
    riCheck($switch[0]===303&&str_contains((string)$switch[2],'/modules/inventario/reportes.php'),'Cambiar de empresa debe volver a Reportes: '.$switch[0].' '.$switch[2]);
    [, $html]=$run('stock',['cutoff'=>$day(0),'group'=>'location']);
    riCheck(str_contains($html,'<th scope="col" class="">Empresa</th>')&&str_contains((string)riRow($html,'Producto ajeno '.$tag),'Sucursal Reportes'),'Con dos empresas el reporte debe sumar ambas e indicar la empresa.');

    echo "PASS reports-inventory\n";
} finally {
    foreach($cookies as $cookie)@unlink($cookie);
    stopAuthTestServer($s);
}
