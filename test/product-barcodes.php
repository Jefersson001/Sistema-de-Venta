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
    barcodeAssert(!str_contains($form,'data-generate-barcode')&&str_contains($form,'etiquetas.php?product_id='.$fresh),'A product with a code still offers generating, or does not link its labels.');
    // «Imprimir etiquetas» from the product form marks that product, even outside the first 200 or the search.
    [$status,$html]=authTestRequest($s,'/modules/inventario/etiquetas.php?product_id='.$fresh.'&q=zzz-no-match',$cookie);
    barcodeAssert($status===200&&str_contains($html,'name="qty['.$fresh.']"')&&preg_match('/name="qty\['.$fresh.'\]"[^>]*value="1"/',$html)===1,'Opening labels from a product failed ('.$status.'): '.mb_substr(strip_tags($html),0,300));
    // Labels page, generation and print view.
    $db->prepare("UPDATE inventory_products SET barcode=NULL WHERE id=?")->execute([$second]);
    [$status,$html]=authTestRequest($s,'/modules/inventario/etiquetas.php?q=Barcode',$cookie);
    barcodeAssert($status===200&&str_contains($html,'Barcode factory QA')&&str_contains($html,'Sin código')&&!str_contains($html,'Barcode service QA'),'The labels page does not list goods with their code state ('.$status.').');
    [$status,,$location]=authTestRequest($s,'/modules/inventario/etiquetas.php',$cookie,['csrf'=>authTestToken($html),'action'=>'generate_barcodes','scope'=>'selected','qty'=>[$second=>'2'],'q'=>'Barcode','format'=>'a4']);
    barcodeAssert($status===303&&$code($second)!==null&&str_contains((string)$location,'format=a4'),'Generating from the labels page failed or lost the selection.');
    [$status]=authTestRequest($s,'/modules/inventario/etiquetas.php',$cookie,['csrf'=>'bad','action'=>'generate_barcodes','scope'=>'all']);
    barcodeAssert($status===403,'Generating codes without a valid form token was accepted.');
    $query=http_build_query(['print'=>'1','format'=>'thermal','price'=>'1','qty'=>[$factory=>'2',$second=>'1',$service=>'1']]);
    [$status,$print]=authTestRequest($s,'/modules/inventario/etiquetas.php?'.$query,$cookie);
    barcodeAssert($status===200&&substr_count($print,'<article class="label">')===3&&str_contains($print,'5901234123457')&&str_contains($print,'10.00 USD')&&str_contains($print,'size:50mm 25mm'),'The thermal print view is wrong.');
    barcodeAssert(str_contains($print,'Sin código, no se imprimen')&&str_contains($print,'Barcode service QA'),'Products without a code are not reported in the print view.');
    [$status,$print]=authTestRequest($s,'/modules/inventario/etiquetas.php?'.http_build_query(['print'=>'1','format'=>'a4','qty'=>[$factory=>'1']]),$cookie);
    barcodeAssert($status===200&&str_contains($print,'labels-a4')&&!str_contains($print,'label-price'),'The A4 print view ignores the format or the hidden price.');
    [$status]=authTestRequest($s,'/modules/inventario/etiquetas.php?'.http_build_query(['print'=>'1','qty'=>[$factory=>'1001']]),$cookie);
    barcodeAssert($status===422,'More than 1000 labels were accepted.');
    echo "PASS: product barcodes: EAN-13/EAN-8/UPC-A and Code 128 drawings, internal codes with prefix 20, no changes to factory codes or services, product form generation, labels page, CSRF, thermal and A4 print views, missing codes and label limit.\n";
}finally{if($cookie&&is_file($cookie))unlink($cookie);stopAuthTestServer($s);}
