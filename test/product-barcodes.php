<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/auth-server.php';
require_once dirname(__DIR__).'/php/inventory-repository.php';
require_once dirname(__DIR__).'/php/product-barcodes.php';
function barcodeAssert(bool $value,string $message):void{if(!$value)throw new RuntimeException($message);}
echo "RUN check digits and drawings\n";
barcodeAssert(ean13CheckDigit('590123412345')==='7'&&ean13CheckDigit('200000000001')==='5','Wrong EAN-13 check digit.');
barcodeAssert(eanValid('5901234123457')&&eanValid('96385074')&&!eanValid('5901234123458'),'EAN validation failed.');
barcodeAssert(strlen(eanModules('5901234123457'))===95&&strlen(eanModules('96385074'))===67&&eanModules('036000291452')===eanModules('0036000291452'),'EAN drawing has the wrong width or UPC-A is not drawn as EAN-13.');
barcodeAssert(eanModules('7590000000017')===null,'An invalid EAN was drawn as EAN.');
foreach(CODE128_PATTERNS as $i=>$pattern)barcodeAssert(array_sum(str_split($pattern))===($i===106?13:11),'Code 128 pattern '.$i.' is malformed.');
// Code 128 B: start(11) + 11 per character + check(11) + stop(13).
barcodeAssert(strlen(code128Modules('ABC-123'))===11+7*11+11+13,'Code 128 drawing has the wrong width.');
[$svg,$type]=barcodeSvg('5901234123457');barcodeAssert($type==='ean13'&&str_starts_with($svg,'<svg')&&substr_count($svg,'<rect')>20,'EAN-13 SVG not produced.');
[$svg,$type]=barcodeSvg('<x>&"');barcodeAssert($type==='code128'&&!str_contains($svg,'<x>'),'Code 128 SVG does not escape the label.');

$s=startAuthTestServer();$cookie=null;
try{
    $db=$s['db'];
    echo "RUN internal codes\n";
    $base=['sale_enabled'=>'1','purchase_enabled'=>'1','sale_price'=>'10','cost_price'=>'4','currency_code'=>'USD','product_type'=>'goods'];
    $save=static function(array $input)use($db,$base):int{[$data,$errors]=validateInventoryProduct($input+$base);if($errors)throw new InvalidArgumentException(implode(' ',$errors));return saveInventoryProduct($db,$data,null);};
    $code=static function(int $id)use($db):?string{$q=$db->prepare('SELECT barcode FROM inventory_products WHERE id=?');$q->execute([$id]);$v=$q->fetchColumn();return $v===false?null:$v;};
    $factory=$save(['name'=>'Barcode factory QA','barcode'=>'5901234123457']);
    $plain=$save(['name'=>'Barcode plain QA']);$second=$save(['name'=>'Barcode second QA']);
    $service=$save(['name'=>'Barcode service QA','product_type'=>'service']);
    $first=inventoryGenerateBarcode($db);
    barcodeAssert(preg_match('/^20\d{11}$/',$first)===1&&eanValid($first),'The internal code is not a valid EAN-13 starting with 20: '.$first);
    barcodeAssert(inventoryAssignBarcodes($db,[$plain,$factory,$service])===1,'Assigning touched products that already had a code, or services.');
    barcodeAssert($code($factory)==='5901234123457'&&$code($service)===null&&$code($plain)===$first,'Assignment changed a factory code or gave a service a code.');
    barcodeAssert(inventoryAssignBarcodes($db,[$plain])===0,'Assigning twice changed the code.');
    $next=inventoryGenerateBarcode($db);barcodeAssert($next!==$first&&eanValid($next),'The next internal code repeats or is invalid.');
    barcodeAssert(inventoryAssignBarcodes($db)>=1&&$code($second)!==null&&$code($second)!==$first,'Generating for all products missing a code failed.');

    echo "RUN HTTP pages\n";
    $password=bin2hex(random_bytes(12));$login='barcode.'.bin2hex(random_bytes(4));$setup=prepareFirstAdministrator($db);createFirstAdministrator($db,['name'=>'Barcode QA','login'=>$login,'password'=>$password,'password_confirmation'=>$password],hash('sha256',$setup));
    $cookie=tempnam(sys_get_temp_dir(),'barcode-cookie-');[, $html]=authTestRequest($s,'/login.php',$cookie);authTestRequest($s,'/login.php',$cookie,['csrf'=>authTestToken($html),'login'=>$login,'password'=>$password]);
    // Product form: «Generar código y guardar».
    $fresh=$save(['name'=>'Barcode form QA']);
    [$code200,$form]=authTestRequest($s,'/modules/inventario/index.php?id='.$fresh,$cookie);
    barcodeAssert($code200===200&&str_contains($form,'data-generate-barcode'),'The product form does not offer generating a code.');
    preg_match('/name="product_revision" value="([a-f0-9]+)"/',$form,$revision);
    [$status,,$location]=authTestRequest($s,'/modules/inventario/index.php?id='.$fresh,$cookie,['csrf'=>authTestToken($form),'product_revision'=>$revision[1]??'','action'=>'save_product','generate_barcode'=>'1','name'=>'Barcode form QA','sale_enabled'=>'1','purchase_enabled'=>'1','sale_price'=>'10','cost_price'=>'4','product_type'=>'goods','invoice_policy'=>'delivered','currency_code'=>'USD','commission_type'=>'none','barcode'=>'']);
    barcodeAssert($status===303&&preg_match('/^20\d{11}$/',(string)$code($fresh))===1,'Generating a code from the product form failed ('.$status.').');
    barcodeAssert(str_contains((string)$location,'index.php?id='.$fresh),'Generating a code left the product form: '.$location);
    [, $form]=authTestRequest($s,'/modules/inventario/index.php?id='.$fresh,$cookie);
    barcodeAssert(!str_contains($form,'data-generate-barcode')&&str_contains($form,'Imprimir código de barras')&&str_contains($form,'etiquetas.php?ids%5B0%5D='.$fresh),'A product with a code still offers generating, or its gear menu does not print its barcode.');
    // Product list: selection and the two gear actions.
    [$status,$list]=authTestRequest($s,'/modules/inventario/index.php?q=Barcode',$cookie);
    barcodeAssert($status===200&&str_contains($list,'data-record-select')&&substr_count($list,'data-record-selection=')===2&&str_contains($list,'Imprimir etiquetas')&&str_contains($list,'Generar códigos de barras'),'The product list does not offer selecting products with label actions.');
    // A template counts as its variants.
    $template=$save(['name'=>'Barcode template QA']);$variant=$save(['name'=>'Barcode template QA / Red']);
    $db->prepare('UPDATE inventory_products SET parent_product_id=? WHERE id=?')->execute([$template,$variant]);
    // «Generar códigos de barras»: confirmation, then only products without a code.
    $db->prepare("UPDATE inventory_products SET barcode=NULL WHERE id=?")->execute([$second]);
    $source='/project/modules/inventario/index.php?q=Barcode';
    $selection=['ids'=>[$second,$factory,$service,$template],'source'=>$source];
    [$status,$confirm]=authTestRequest($s,'/modules/inventario/etiquetas.php?'.http_build_query(['action'=>'generate']+$selection),$cookie);
    barcodeAssert($status===200&&str_contains($confirm,'Generar 2 códigos')&&str_contains($confirm,'Barcode second QA')&&str_contains($confirm,'Barcode template QA / Red')&&str_contains($confirm,'1 producto ya tiene código')&&str_contains($confirm,'1 servicio se omite'),'The generation confirmation is wrong ('.$status.'): '.mb_substr(strip_tags($confirm),0,400));
    barcodeAssert($code($second)===null,'Opening the confirmation already generated codes.');
    [$status]=authTestRequest($s,'/modules/inventario/etiquetas.php',$cookie,['csrf'=>'bad','action'=>'generate_barcodes']+$selection);
    barcodeAssert($status===403&&$code($second)===null,'Generating codes without a valid form token was accepted.');
    [$status,,$location]=authTestRequest($s,'/modules/inventario/etiquetas.php',$cookie,['csrf'=>authTestToken($confirm),'action'=>'generate_barcodes']+$selection);
    barcodeAssert($status===303&&$code($second)!==null&&$code($variant)!==null&&$code($template)===null&&$code($factory)==='5901234123457'&&$code($service)===null,'Generating from the selection failed or touched products with a code ('.$status.').');
    barcodeAssert(str_ends_with((string)$location,'index.php?q=Barcode'),'Generating codes did not return to the list: '.$location);
    [, $list]=authTestRequest($s,'/modules/inventario/index.php?q=Barcode',$cookie);
    barcodeAssert(str_contains($list,'Se generaron 2 códigos'),'The list does not report the generated codes.');
    // «Imprimir etiquetas»: only products with a code, the rest reported.
    $query=http_build_query(['ids'=>[$factory,$second,$service],'format'=>'thermal','price'=>'1','copies'=>'2','source'=>$source]);
    [$status,$print]=authTestRequest($s,'/modules/inventario/etiquetas.php?'.$query,$cookie);
    barcodeAssert($status===200&&substr_count($print,'<article class="label">')===4&&str_contains($print,'5901234123457')&&str_contains($print,'10.00 USD')&&str_contains($print,'size:50mm 25mm'),'The thermal print view is wrong.');
    barcodeAssert(str_contains($print,'Sin código de barras, no se imprimen: Barcode service QA')&&str_contains($print,'href="index.php?q=Barcode"'),'Products without a code are not reported, or «Volver» loses the list.');
    [$status,$print]=authTestRequest($s,'/modules/inventario/etiquetas.php?'.http_build_query(['ids'=>[$factory],'format'=>'a4']),$cookie);
    barcodeAssert($status===200&&substr_count($print,'<article class="label">')===1&&str_contains($print,'labels-a4')&&!str_contains($print,'label-price'),'The A4 print view ignores the format or the hidden price.');
    [$status]=authTestRequest($s,'/modules/inventario/etiquetas.php?'.http_build_query(['ids'=>[$factory],'copies'=>'101']),$cookie);
    barcodeAssert($status===422,'More than 100 copies were accepted.');
    [$status,,$location]=authTestRequest($s,'/modules/inventario/etiquetas.php?source='.rawurlencode('https://evil.example/x'),$cookie);
    barcodeAssert($status===303&&str_ends_with((string)$location,'/modules/inventario/index.php'),'Opening labels without a selection does not return to the product list: '.$location);
    echo "PASS: product barcodes: EAN-13/EAN-8/UPC-A and Code 128 drawings, internal codes with prefix 20, no changes to factory codes or services, product form and list gear actions, generation confirmation, CSRF, templates as variants, thermal and A4 print views, missing codes and copies limit.\n";
}finally{if($cookie&&is_file($cookie))unlink($cookie);stopAuthTestServer($s);}
