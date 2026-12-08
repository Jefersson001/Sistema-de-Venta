<?php
declare(strict_types=1);

/*
 * Códigos de barras propios y su dibujo para etiquetas.
 * - Los códigos internos son EAN-13 con prefijo 20 (rango GS1 reservado al uso interno de cada
 *   negocio), así nunca coinciden con un código de fábrica.
 * - El dibujo es SVG, sin librerías: EAN-13/EAN-8 para esos formatos (UPC-A como EAN-13 con un 0
 *   delante) y Code 128 B para cualquier otro código.
 */

const INVENTORY_INTERNAL_BARCODE_PREFIX='20';

function ean13CheckDigit(string $first12): string
{
    if(!preg_match('/^\d{12}$/D',$first12))throw new InvalidArgumentException('El código EAN-13 requiere 12 dígitos antes del dígito de control.');
    $sum=0;
    for($i=0;$i<12;$i++)$sum+=(int)$first12[$i]*($i%2===0?1:3);
    return (string)((10-$sum%10)%10);
}

function eanValid(string $code): bool
{
    if(!preg_match('/^(\d{8}|\d{13})$/D',$code))return false;
    $digits=strrev(substr($code,0,-1));$sum=0;
    for($i=0,$n=strlen($digits);$i<$n;$i++)$sum+=(int)$digits[$i]*($i%2===0?3:1);
    return (string)((10-$sum%10)%10)===substr($code,-1);
}

/** Next free internal code of the active company. */
function inventoryGenerateBarcode(PDO $db): string
{
    $prefix=INVENTORY_INTERNAL_BARCODE_PREFIX;
    $q=$db->prepare("SELECT MAX(SUBSTRING(barcode,3,10)) FROM inventory_products WHERE barcode LIKE ? AND CHAR_LENGTH(barcode)=13 AND company_id=COALESCE(@nexo_company_id,1)");
    $q->execute([$prefix.'%']);$next=(int)($q->fetchColumn()?:0);
    $exists=$db->prepare('SELECT 1 FROM inventory_products WHERE barcode=? AND company_id=COALESCE(@nexo_company_id,1)');
    for($attempt=0;$attempt<50;$attempt++){
        $next++;
        if($next>9999999999)throw new InvalidArgumentException('Se agotaron los códigos internos de esta empresa.');
        $body=$prefix.str_pad((string)$next,10,'0',STR_PAD_LEFT);$code=$body.ean13CheckDigit($body);
        $exists->execute([$code]);if(!$exists->fetchColumn())return $code;
    }
    throw new RuntimeException('No se encontró un código interno libre.');
}

/** Gives an internal code to the listed sellable products that have none. Returns how many got one. */
function inventoryAssignBarcodes(PDO $db,?array $productIds=null): int
{
    $own=!$db->inTransaction();if($own)$db->beginTransaction();
    try{
        $sql="SELECT p.id FROM inventory_products p WHERE (p.barcode IS NULL OR p.barcode='') AND p.product_type='goods' AND p.company_id=COALESCE(@nexo_company_id,1) AND ".inventoryConcreteCondition('p');
        $params=[];
        if($productIds!==null){
            $ids=array_values(array_unique(array_filter(array_map('inventoryId',$productIds))));
            if(!$ids){if($own)$db->commit();return 0;}
            $sql.=' AND p.id IN ('.implode(',',array_fill(0,count($ids),'?')).')';$params=$ids;
        }
        $q=$db->prepare($sql.' ORDER BY p.id FOR UPDATE');$q->execute($params);
        $update=$db->prepare("UPDATE inventory_products SET barcode=? WHERE id=? AND (barcode IS NULL OR barcode='')");$count=0;
        foreach($q->fetchAll(PDO::FETCH_COLUMN) as $id){$update->execute([inventoryGenerateBarcode($db),$id]);$count+=$update->rowCount();}
        if($own)$db->commit();return $count;
    }catch(Throwable $e){if($own&&$db->inTransaction())$db->rollBack();throw $e;}
}

/** Module pattern ("1" bar, "0" space) of an EAN-13/EAN-8 code, or null when the code is not one. */
function eanModules(string $code): ?string
{
    if(preg_match('/^\d{12}$/D',$code)&&eanValid('0'.$code))$code='0'.$code;
    if(!eanValid($code))return null;
    $l=['0001101','0011001','0010011','0111101','0100011','0110001','0101111','0111011','0110111','0001011'];
    $g=['0100111','0110011','0011011','0100001','0011101','0111001','0000101','0010001','0001001','0010111'];
    $r=array_map(static fn($p)=>strtr($p,'01','10'),$l);
    if(strlen($code)===8){
        $bits='101';for($i=0;$i<4;$i++)$bits.=$l[(int)$code[$i]];$bits.='01010';for($i=4;$i<8;$i++)$bits.=$r[(int)$code[$i]];return $bits.'101';
    }
    $parity=['LLLLLL','LLGLGG','LLGGLG','LLGGGL','LGLLGG','LGGLLG','LGGGLL','LGLGLG','LGLGGL','LGGLGL'][(int)$code[0]];
    $bits='101';for($i=1;$i<=6;$i++)$bits.=($parity[$i-1]==='L'?$l:$g)[(int)$code[$i]];
    $bits.='01010';for($i=7;$i<=12;$i++)$bits.=$r[(int)$code[$i]];return $bits.'101';
}

const CODE128_PATTERNS=['212222','222122','222221','121223','121322','131222','122213','122312','132212','221213','221312','231212','112232','122132','122231','113222','123122','123221','223211','221132','221231','213212','223112','312131','311222','321122','321221','312212','322112','322211','212123','212321','232121','111323','131123','131321','112313','132113','132311','211313','231113','231311','112133','112331','132131','113123','113321','133121','313121','211331','231131','213113','213311','213131','311123','311321','331121','312113','312311','332111','314111','221411','431111','111224','111422','121124','121421','141122','141221','112214','112412','122114','122411','142112','142211','241211','221114','413111','241112','134111','111242','121142','121241','114212','124112','124211','411212','421112','421211','212141','214121','412121','111143','111341','131141','114113','114311','411113','411311','113141','114131','311141','411131','211412','211214','211232','2331112'];

/** Module pattern of a Code 128 (set B) symbol, for printable ASCII codes. */
function code128Modules(string $code): string
{
    if(!preg_match('/^[ -~]{1,80}$/D',$code))throw new InvalidArgumentException('El código no se puede dibujar como Code 128.');
    $values=[104];foreach(str_split($code) as $char)$values[]=ord($char)-32;
    $sum=104;foreach(array_slice($values,1) as $i=>$value)$sum+=($i+1)*$value;
    $values[]=$sum%103;$values[]=106;
    $bits='';
    foreach($values as $value){$bar=true;foreach(str_split(CODE128_PATTERNS[$value]) as $width){$bits.=str_repeat($bar?'1':'0',(int)$width);$bar=!$bar;}}
    return $bits;
}

/** SVG drawing of the code, scaled by CSS. Returns [svg, symbology]. */
function barcodeSvg(string $code): array
{
    $modules=eanModules($code);$type=$modules===null?'code128':(strlen($modules)===67?'ean8':'ean13');
    $modules??=code128Modules($code);
    $quiet=$type==='code128'?10:($type==='ean8'?7:9);$width=strlen($modules)+2*$quiet;$rects='';
    // Consecutive bar modules become one rectangle.
    preg_match_all('/1+/',$modules,$runs,PREG_OFFSET_CAPTURE);
    foreach($runs[0] as [$run,$offset])$rects.='<rect x="'.($offset+$quiet).'" y="0" width="'.strlen($run).'" height="50"/>';
    $label=htmlspecialchars($code,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    return ['<svg class="label-barcode" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$width.' 50" preserveAspectRatio="none" role="img" aria-label="Código de barras '.$label.'" shape-rendering="crispEdges">'.$rects.'</svg>',$type];
}
