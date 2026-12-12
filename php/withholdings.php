<?php
declare(strict_types=1);
require_once __DIR__.'/fiscal-numbers.php';
require_once __DIR__.'/payments-repository.php';

/*
 * Retenciones de IVA e ISLR e IGTF.
 * Una retención es un comprobante sobre una factura registrada:
 *  - de proveedor: la practica la empresa como agente de retención y le asigna el número;
 *  - de cliente: la practica el cliente y se registra el número de su comprobante.
 * El importe retenido se aplica a la factura con un pago interno de la cuenta «Retenciones de IVA/ISLR»
 * (account_type 'withholding'). Ese pago no genera movimientos de caja y solo se anula desde la retención.
 */

const WITHHOLDING_DEFAULTS=['vat_agent'=>0,'vat_rate'=>'75.00','vat_next'=>1,'islr_agent'=>0,'islr_next'=>1,'igtf_enabled'=>0,'igtf_rate'=>'3.00'];
const WITHHOLDING_VAT_RATES=['75.00'=>'75 %','100.00'=>'100 %'];
const WITHHOLDING_LOCAL_CURRENCY='VES';

function withholdingKinds(): array { return ['vat'=>'IVA','islr'=>'ISLR']; }

function withholdingReady(PDO $db): bool
{
    static $ready=null;
    if($ready===null){
        try{$ready=(bool)$db->query("SHOW TABLES LIKE 'accounting_withholdings'")->fetch()&&(bool)$db->query("SHOW COLUMNS FROM accounting_payments LIKE 'igtf_amount'")->fetch();}
        catch(Throwable){$ready=false;}
    }
    return $ready;
}

function withholdingSettings(PDO $db): array
{
    return fiscalSettings($db)+WITHHOLDING_DEFAULTS;
}

/** Lee y valida la configuración de retenciones e IGTF. Devuelve [datos, errores]. */
function withholdingReadSettings(array $input): array
{
    $errors=[];
    $flag=static fn(string $k)=>!empty($input[$k])?1:0;
    $vatRate=is_string($input['vat_rate']??null)&&isset(WITHHOLDING_VAT_RATES[$input['vat_rate']])?$input['vat_rate']:null;
    if($vatRate===null)$errors[]='Selecciona el porcentaje de retención de IVA: 75 % o 100 %.';
    $next=[];
    foreach(['vat_next'=>'IVA','islr_next'=>'ISLR'] as $key=>$label){
        $value=filter_var($input[$key]??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>99999999]]);
        if($value===false)$errors[]='El próximo comprobante de '.$label.' debe ser un entero entre 1 y 99.999.999.';
        $next[$key]=$value===false?1:$value;
    }
    $igtf=salesDecimal(is_string($input['igtf_rate']??null)?$input['igtf_rate']:'',3,2);
    if($igtf===null||bccomp($igtf,'0',2)<=0||bccomp($igtf,'100',2)>0)$errors[]='El porcentaje del IGTF debe ser mayor que 0 y hasta 100.';
    return [['vat_agent'=>$flag('vat_agent'),'vat_rate'=>$vatRate??'75.00','islr_agent'=>$flag('islr_agent'),'igtf_enabled'=>$flag('igtf_enabled'),'igtf_rate'=>$igtf??'3.00']+$next,$errors];
}

function withholdingSaveSettings(PDO $db,array $data,int $version): void
{
    $company=fiscalCompanyId($db);
    $db->beginTransaction();
    try{
        $db->prepare('INSERT IGNORE INTO accounting_fiscal_settings(company_id) VALUES(?)')->execute([$company]);
        $q=$db->prepare('SELECT * FROM accounting_fiscal_settings WHERE company_id=? FOR UPDATE');$q->execute([$company]);$current=$q->fetch();
        if((int)$current['version']!==$version&&!($version===0&&(int)$current['version']===1))throw new InvalidArgumentException('La configuración cambió en otra ventana. Recarga antes de continuar.');
        foreach(['vat'=>'vat_next','islr'=>'islr_next'] as $kind=>$key){
            $q=$db->prepare("SELECT COUNT(*) FROM accounting_withholdings WHERE company_id=? AND kind=? AND invoice_type='supplier' AND number LIKE ?");
            $q->execute([$company,$kind,'%'.str_pad((string)$data[$key],8,'0',STR_PAD_LEFT)]);
            if($q->fetchColumn()&&(int)$current[$key]!==(int)$data[$key])throw new InvalidArgumentException('El próximo comprobante de '.withholdingKinds()[$kind].' ya fue usado. Indica un número libre.');
        }
        $db->prepare('UPDATE accounting_fiscal_settings SET vat_agent=?,vat_rate=?,vat_next=?,islr_agent=?,islr_next=?,igtf_enabled=?,igtf_rate=?,version=version+1 WHERE company_id=?')
            ->execute([$data['vat_agent'],$data['vat_rate'],$data['vat_next'],$data['islr_agent'],$data['islr_next'],$data['igtf_enabled'],$data['igtf_rate'],$company]);
        $db->commit();
    }catch(Throwable $e){$db->rollBack();throw $e;}
}

/** Formato SENIAT: año y mes del comprobante seguidos de una secuencia de 8 dígitos. */
function withholdingFormatNumber(string $date,int $sequence): string
{
    return substr($date,0,4).substr($date,5,2).str_pad((string)$sequence,8,'0',STR_PAD_LEFT);
}

/** Conceptos de ISLR de la empresa. La primera consulta siembra los conceptos más usados. */
function islrConcepts(PDO $db,bool $activeOnly=false): array
{
    $company=fiscalCompanyId($db);
    $q=$db->prepare('SELECT COUNT(*) FROM accounting_islr_concepts WHERE company_id=?');$q->execute([$company]);
    if(!(int)$q->fetchColumn()){
        $insert=$db->prepare('INSERT IGNORE INTO accounting_islr_concepts(company_id,code,name,rate,subtrahend) VALUES(?,?,?,?,?)');
        foreach([['002','Honorarios profesionales (persona jurídica)','5.00'],['055','Servicios (persona jurídica)','2.00'],['053','Servicios (persona natural residente)','1.00'],
            ['057','Fletes y transporte (persona jurídica)','3.00'],['058','Arrendamiento de inmuebles (persona jurídica)','5.00'],['071','Publicidad y propaganda (persona jurídica)','5.00']] as [$code,$name,$rate])
            $insert->execute([$company,$code,$name,$rate,'0.00']);
    }
    $q=$db->prepare('SELECT * FROM accounting_islr_concepts WHERE company_id=?'.($activeOnly?' AND active=1':'').' ORDER BY code,name');$q->execute([$company]);
    return $q->fetchAll();
}

function islrConceptSave(PDO $db,array $input,?int $id): void
{
    $name=is_string($input['name']??null)?trim($input['name']):'';
    $code=is_string($input['code']??null)?trim($input['code']):'';
    $rate=salesDecimal(is_string($input['rate']??null)?$input['rate']:'',3,2);
    $subtrahend=salesDecimal(is_string($input['subtrahend']??null)&&trim($input['subtrahend'])!==''?$input['subtrahend']:'0',16,2);
    if($name===''||mb_strlen($name)>160)throw new InvalidArgumentException('Indica el nombre del concepto (hasta 160 caracteres).');
    if(mb_strlen($code)>10)throw new InvalidArgumentException('El código admite hasta 10 caracteres.');
    if($rate===null||bccomp($rate,'0',2)<=0||bccomp($rate,'100',2)>0)throw new InvalidArgumentException('El porcentaje debe ser mayor que 0 y hasta 100.');
    if($subtrahend===null)throw new InvalidArgumentException('El sustraendo debe ser un importe válido.');
    $company=fiscalCompanyId($db);
    try{
        if($id){$q=$db->prepare('UPDATE accounting_islr_concepts SET code=?,name=?,rate=?,subtrahend=?,active=?,version=version+1 WHERE id=? AND company_id=?');$q->execute([$code,$name,$rate,$subtrahend,empty($input['active'])?0:1,$id,$company]);if(!$q->rowCount())throw new InvalidArgumentException('El concepto no existe.');}
        else $db->prepare('INSERT INTO accounting_islr_concepts(company_id,code,name,rate,subtrahend) VALUES(?,?,?,?,?)')->execute([$company,$code,$name,$rate,$subtrahend]);
    }catch(PDOException $e){if(($e->errorInfo[1]??null)===1062)throw new InvalidArgumentException('Ya existe un concepto con ese nombre.');throw $e;}
}

/** Cuenta interna donde se registran las retenciones. Se crea la primera vez que se usa. */
function withholdingAccount(PDO $db,string $kind): int
{
    $company=fiscalCompanyId($db);$key='withholding_'.$kind;
    $q=$db->prepare('SELECT id FROM accounting_payment_accounts WHERE company_id=? AND system_key=?');$q->execute([$company,$key]);
    if($id=$q->fetchColumn())return (int)$id;
    $name='Retenciones de '.withholdingKinds()[$kind];
    $q=$db->prepare('SELECT COUNT(*) FROM accounting_payment_accounts WHERE company_id=? AND name=?');$q->execute([$company,$name]);if($q->fetchColumn())$name.=' (sistema)';
    $db->prepare("INSERT INTO accounting_payment_accounts(company_id,name,account_type,currency_code,system_key) VALUES(?,?,'withholding',NULL,?)")->execute([$company,$name,$key]);
    return (int)$db->lastInsertId();
}

/** Concepto de caja de sistema (IGTF). Se crea la primera vez que se usa. */
function withholdingCashConcept(PDO $db,string $key,string $name,string $direction): int
{
    $company=fiscalCompanyId($db);
    $q=$db->prepare('SELECT id FROM accounting_cash_concepts WHERE company_id=? AND system_key=?');$q->execute([$company,$key]);
    if($id=$q->fetchColumn())return (int)$id;
    $q=$db->prepare('SELECT COUNT(*) FROM accounting_cash_concepts WHERE company_id=? AND name=?');$q->execute([$company,$name]);if($q->fetchColumn())$name.=' (sistema)';
    $db->prepare('INSERT INTO accounting_cash_concepts(company_id,name,direction,active,system_key) VALUES(?,?,?,1,?)')->execute([$company,$name,$direction,$key]);
    return (int)$db->lastInsertId();
}

/** Indica si el pago es el pago interno de una retención. */
function withholdingPaymentKind(PDO $db,int $paymentId): ?string
{
    if(!withholdingReady($db))return null;
    $q=$db->prepare('SELECT kind FROM accounting_withholdings WHERE payment_id=?');$q->execute([$paymentId]);
    return ($kind=$q->fetchColumn())?(string)$kind:null;
}

function withholdingGuardPayment(PDO $db,int $paymentId): void
{
    if($kind=withholdingPaymentKind($db,$paymentId))throw new InvalidArgumentException('Este movimiento corresponde a una retención de '.withholdingKinds()[$kind].'. Anúlala desde la sección Retenciones de su factura.');
}

function withholdingsForInvoice(PDO $db,int $invoiceId): array
{
    if(!withholdingReady($db))return [];
    $q=$db->prepare('SELECT * FROM accounting_withholdings WHERE invoice_id=? ORDER BY withholding_date,id');$q->execute([$invoiceId]);return $q->fetchAll();
}

/** Calcula la retención sin guardarla. Devuelve los datos del comprobante. */
function withholdingCalculate(PDO $db,array $invoice,array $input,array $settings): array
{
    $kind=$input['kind']??'';
    if(!isset(withholdingKinds()[$kind]))throw new InvalidArgumentException('Selecciona el tipo de retención: IVA o ISLR.');
    if($invoice['status']!=='posted'||$invoice['document_type']!=='invoice'||$invoice['payment_state']==='reversed')throw new InvalidArgumentException('Solo se retiene sobre facturas registradas y no revertidas.');
    $supplier=$invoice['invoice_type']==='supplier';
    if($supplier&&empty($settings[$kind.'_agent']))throw new InvalidArgumentException('La empresa no está configurada como agente de retención de '.withholdingKinds()[$kind].'. Actívalo en Contabilidad → Configuración → Retenciones e IGTF.');
    $date=$input['withholding_date']??'';$parsed=is_string($date)?DateTimeImmutable::createFromFormat('!Y-m-d',$date):false;
    if(!$parsed||$parsed->format('Y-m-d')!==$date)throw new InvalidArgumentException('Selecciona una fecha válida para la retención.');
    if($date<$invoice['invoice_date'])throw new InvalidArgumentException('La retención no puede ser anterior a la factura.');
    $data=['kind'=>$kind,'withholding_date'=>$date,'concept_id'=>null,'concept_name'=>null,'subtrahend'=>'0.00','tax_amount'=>$invoice['tax_amount'],'base_amount'=>$invoice['base_amount']];
    if($kind==='vat'){
        $rate=is_string($input['rate']??null)&&isset(WITHHOLDING_VAT_RATES[$input['rate']])?$input['rate']:null;
        if($rate===null)throw new InvalidArgumentException('Selecciona el porcentaje de retención de IVA: 75 % o 100 %.');
        if(bccomp($invoice['tax_amount'],'0',2)<=0)throw new InvalidArgumentException('La factura no tiene IVA que retener.');
        $data['rate']=$rate;$data['amount']=decimalRound(bcdiv(bcmul($invoice['tax_amount'],$rate,6),'100',6));
    }else{
        $concept=salesId($input['concept_id']??null);
        $q=$db->prepare('SELECT * FROM accounting_islr_concepts WHERE id=? AND active=1');$q->execute([$concept]);$c=$q->fetch();
        if(!$c)throw new InvalidArgumentException('Selecciona un concepto de ISLR activo.');
        $base=isset($input['base_amount'])&&$input['base_amount']!==''?salesDecimal($input['base_amount'],16,2):$invoice['base_amount'];
        if($base===null||bccomp($base,'0',2)<=0||bccomp($base,$invoice['base_amount'],2)>0)throw new InvalidArgumentException('La base de la retención debe ser positiva y no mayor que la base imponible de la factura.');
        $subtrahend=$c['subtrahend'];
        if(bccomp($subtrahend,'0',2)>0&&$invoice['currency_code']!==WITHHOLDING_LOCAL_CURRENCY){
            try{$subtrahend=accountingConvert($subtrahend,WITHHOLDING_LOCAL_CURRENCY,$invoice['currency_code'],['primary_code'=>$invoice['currency_primary_code'],'alternate_code'=>$invoice['currency_alternate_code'],'exchange_rate'=>$invoice['exchange_rate']]);}
            catch(InvalidArgumentException){throw new InvalidArgumentException('La factura no tiene tasa para convertir el sustraendo en Bs.');}
        }
        $amount=bcsub(decimalRound(bcdiv(bcmul($base,$c['rate'],6),'100',6)),$subtrahend,2);
        $data=['base_amount'=>$base,'rate'=>$c['rate'],'subtrahend'=>$subtrahend,'concept_id'=>(int)$c['id'],'concept_name'=>trim(($c['code']?$c['code'].' · ':'').$c['name']),'amount'=>$amount]+$data;
    }
    if(bccomp($data['amount'],'0',2)<=0)throw new InvalidArgumentException('El importe retenido resulta en cero o negativo.');
    if(!$supplier){
        $number=is_string($input['number']??null)?trim($input['number']):'';
        if($number===''||mb_strlen($number)>40)throw new InvalidArgumentException('Indica el número del comprobante que entregó el cliente (hasta 40 caracteres).');
        $data['number']=$number;
    }
    return $data;
}

/** Registra la retención y la aplica a la factura. Devuelve el id del comprobante. */
function withholdingRegister(PDO $db,int $invoiceId,?int $version,array $input): int
{
    if(!withholdingReady($db))throw new InvalidArgumentException('Falta aplicar la migración de retenciones.');
    workflowBegin($db);
    try{
        $invoices=paymentLockInvoices($db,[$invoiceId]);$invoice=$invoices[$invoiceId];
        if((int)$invoice['version']!==$version)throw new InvalidArgumentException('La factura cambió en otra ventana. Recarga antes de continuar.');
        $company=fiscalCompanyId($db);
        $db->prepare('INSERT IGNORE INTO accounting_fiscal_settings(company_id) VALUES(?)')->execute([$company]);
        $q=$db->prepare('SELECT * FROM accounting_fiscal_settings WHERE company_id=? FOR UPDATE');$q->execute([$company]);$settings=$q->fetch()+WITHHOLDING_DEFAULTS;
        $data=withholdingCalculate($db,$invoice,$input,$settings);
        $q=$db->prepare("SELECT COUNT(*) FROM accounting_withholdings WHERE invoice_id=? AND kind=? AND status='posted'");$q->execute([$invoiceId,$data['kind']]);
        if($q->fetchColumn())throw new InvalidArgumentException('La factura ya tiene una retención de '.withholdingKinds()[$data['kind']].' vigente. Anúlala antes de registrar otra.');
        if($invoice['invoice_type']==='supplier'){
            $field=$data['kind'].'_next';$sequence=(int)$settings[$field];
            do{
                $number=withholdingFormatNumber($data['withholding_date'],$sequence++);
                $q=$db->prepare("SELECT COUNT(*) FROM accounting_withholdings WHERE company_id=? AND kind=? AND invoice_type='supplier' AND number=?");$q->execute([$company,$data['kind'],$number]);
            }while($q->fetchColumn());
            $data['number']=$number;
            $db->prepare("UPDATE accounting_fiscal_settings SET $field=? WHERE company_id=?")->execute([$sequence,$company]);
        }
        $inbound=$invoice['invoice_type']==='customer';
        $payment=['partner_type'=>$invoice['invoice_type'],'direction'=>$inbound?'inbound':'outbound','contact_id'=>$invoice['contact_id'],'amount'=>$data['amount'],
            'received_amount'=>$data['amount'],'change_amount'=>'0.00','change_enabled'=>0,'currency_code'=>$invoice['currency_code'],
            'primary_code'=>$invoice['currency_primary_code'],'alternate_code'=>$invoice['currency_alternate_code'],'exchange_rate'=>$invoice['exchange_rate'],
            'exchange_rate_date'=>$invoice['exchange_rate_date']??null,'exchange_rate_source'=>$invoice['exchange_rate_source']??null,'payment_date'=>$data['withholding_date'],
            'reference'=>'Retención '.withholdingKinds()[$data['kind']].' '.$data['number'],'account_id'=>withholdingAccount($db,$data['kind']),
            'method_id'=>(int)$db->query("SELECT id FROM accounting_payment_methods WHERE system_key='manual'")->fetchColumn(),
            'concept_id'=>treasuryDefaultConcept($db,$invoice['invoice_type'],$inbound?'inbound':'outbound')];
        if(!$payment['method_id'])throw new InvalidArgumentException('Falta el medio de pago «Manual» de la empresa.');
        $paymentId=insertAccountingPayment($db,$payment,'settled');
        $q=$db->prepare('SELECT * FROM accounting_payments WHERE id=?');$q->execute([$paymentId]);
        try{paymentApplyLocked($db,$q->fetch(),$invoice,$data['amount']);}
        catch(InvalidArgumentException $e){if(str_contains($e->getMessage(),'supera'))throw new InvalidArgumentException('La retención supera el saldo pendiente de la factura.');throw $e;}
        $db->prepare('INSERT INTO accounting_withholdings(company_id,kind,invoice_type,invoice_id,payment_id,contact_id,number,withholding_date,currency_code,base_amount,tax_amount,rate,subtrahend,amount,concept_id,concept_name) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$company,$data['kind'],$invoice['invoice_type'],$invoiceId,$paymentId,$invoice['contact_id'],$data['number'],$data['withholding_date'],$invoice['currency_code'],$data['base_amount'],$data['tax_amount'],$data['rate'],$data['subtrahend'],$data['amount'],$data['concept_id'],$data['concept_name']]);
        $id=(int)$db->lastInsertId();
        paymentRecomputeInvoices($db,$invoices);
        $db->commit();return $id;
    }catch(Throwable $e){$db->rollBack();if($e instanceof PDOException&&($e->errorInfo[1]??null)===1062)throw new InvalidArgumentException('Ya existe un comprobante con ese número para este contacto.');throw $e;}
}

/** Anula la retención: quita su importe de la factura y conserva el comprobante como anulado. */
function withholdingCancel(PDO $db,int $invoiceId,?int $version,int $withholdingId,string $reason): void
{
    $reason=trim($reason);
    if($reason===''||mb_strlen($reason)>255)throw new InvalidArgumentException('Indica el motivo de la anulación (hasta 255 caracteres).');
    workflowBegin($db);
    try{
        $invoices=paymentLockInvoices($db,[$invoiceId]);$invoice=$invoices[$invoiceId];
        if((int)$invoice['version']!==$version)throw new InvalidArgumentException('La factura cambió en otra ventana. Recarga antes de continuar.');
        $q=$db->prepare('SELECT * FROM accounting_withholdings WHERE id=? AND invoice_id=? FOR UPDATE');$q->execute([$withholdingId,$invoiceId]);$w=$q->fetch();
        if(!$w||$w['status']!=='posted')throw new InvalidArgumentException('La retención no existe o ya está anulada.');
        $q=$db->prepare("SELECT COUNT(*) FROM accounting_invoice_payments l JOIN accounting_invoices c ON c.id=l.invoice_id WHERE c.reversal_of_id=? AND l.status IN('pending','settled')");$q->execute([$invoiceId]);
        if($q->fetchColumn())throw new InvalidArgumentException('Retira primero los reembolsos de las notas de crédito de esta factura.');
        $db->prepare("UPDATE accounting_invoice_payments SET status='cancel' WHERE payment_id=?")->execute([$w['payment_id']]);
        $db->prepare("UPDATE accounting_payments SET status='cancel',version=version+1 WHERE id=?")->execute([$w['payment_id']]);
        $db->prepare("UPDATE accounting_withholdings SET status='cancel',cancel_reason=?,version=version+1 WHERE id=?")->execute([$reason,$withholdingId]);
        paymentRecomputeInvoices($db,$invoices);
        $db->commit();
    }catch(Throwable $e){$db->rollBack();throw $e;}
}

/** IGTF del pago: solo si la empresa lo tiene activo, se pidió y el pago es en divisas. */
function withholdingIgtf(PDO $db,array $input,string $amount,string $currency): array
{
    if(!withholdingReady($db))return [];
    $none=['igtf_amount'=>null,'igtf_rate'=>null];
    if(empty($input['apply_igtf'])||$currency===WITHHOLDING_LOCAL_CURRENCY)return $none;
    $settings=withholdingSettings($db);
    if(empty($settings['igtf_enabled']))throw new InvalidArgumentException('El IGTF no está activo. Actívalo en Contabilidad → Configuración → Retenciones e IGTF.');
    return ['igtf_rate'=>$settings['igtf_rate'],'igtf_amount'=>decimalRound(bcdiv(bcmul($amount,$settings['igtf_rate'],6),'100',6))];
}

/** Movimiento de caja del IGTF que acompaña a un pago confirmado. */
function withholdingPostIgtf(PDO $db,array $payment): void
{
    if(empty($payment['igtf_amount'])||bccomp($payment['igtf_amount'],'0',2)<=0)return;
    $inbound=$payment['direction']==='inbound';
    $concept=withholdingCashConcept($db,$inbound?'igtf_collected':'igtf_paid',$inbound?'IGTF percibido':'IGTF pagado',$inbound?'inbound':'outbound');
    treasuryEntry($db,['account_id'=>$payment['account_id'],'currency_code'=>$payment['currency_code'],'movement_date'=>$payment['payment_date'],
        'amount'=>$inbound?$payment['igtf_amount']:bcsub('0',$payment['igtf_amount'],2),'flow_amount'=>$inbound?$payment['igtf_amount']:bcsub('0',$payment['igtf_amount'],2),
        'category'=>'payment','cash_role'=>'igtf','payment_id'=>$payment['id'],'concept_id'=>$concept,'contact_id'=>$payment['contact_id'],'method_id'=>$payment['method_id']]);
}

/** Comprobante de retención imprimible (Ctrl+P o «Imprimir»). */
function renderWithholdingVoucher(PDO $db,array $invoice,array $w): void
{
    $e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
    $company=createDatabaseConnection(true)->prepare('SELECT name,legal_name,tax_id,address FROM business_company WHERE id=?');$company->execute([fiscalCompanyId($db)]);$company=$company->fetch()?:[];
    $q=$db->prepare('SELECT c.name,c.tax_id,c.address,d.code AS document_code FROM contacts c LEFT JOIN contact_document_types d ON d.id=c.document_type_id WHERE c.id=?');$q->execute([$w['contact_id']]);$contact=$q->fetch()?:[];
    $taxId=static fn(array $r)=>($r['document_code']??'')!==''&&($r['tax_id']??'')!==''&&!preg_match('/^[A-Za-z]-?/',(string)$r['tax_id'])?$r['document_code'].'-'.$r['tax_id']:($r['tax_id']??'');
    $supplier=$w['invoice_type']==='supplier';
    $agent=$supplier?['name'=>$company['legal_name']?:($company['name']??''),'tax_id'=>$company['tax_id']??'','address'=>$company['address']??'']:['name'=>$contact['name']??'','tax_id'=>$taxId($contact),'address'=>$contact['address']??''];
    $subject=$supplier?['name'=>$contact['name']??'','tax_id'=>$taxId($contact),'address'=>$contact['address']??'']:['name'=>$company['legal_name']?:($company['name']??''),'tax_id'=>$company['tax_id']??'','address'=>$company['address']??''];
    $pair=['primary_code'=>$invoice['currency_primary_code'],'alternate_code'=>$invoice['currency_alternate_code'],'exchange_rate'=>$invoice['exchange_rate']];
    $local=static function(string $amount)use($w,$pair):?string{if($w['currency_code']===WITHHOLDING_LOCAL_CURRENCY)return null;try{return accountingConvert($amount,$w['currency_code'],WITHHOLDING_LOCAL_CURRENCY,$pair);}catch(InvalidArgumentException){return null;}};
    $money=static function(string $amount)use($w,$local,$e):string{$text=$e(moneyDisplay($amount,$w['currency_code']));$bs=$local($amount);return $bs===null?$text:$text.'<br><small>'.$e(moneyDisplay($bs,WITHHOLDING_LOCAL_CURRENCY)).'</small>';};
    $title='Comprobante de retención de '.($w['kind']==='vat'?'IVA':'ISLR');
    $document=$supplier?($invoice['supplier_invoice_number']?:$invoice['name']):$invoice['name'];
    $control=$supplier?($invoice['supplier_control_number']??''):($invoice['control_number']??'');
    $rows=$w['kind']==='vat'
        ?[['Total de la factura',$money($invoice['total_amount'])],['Base imponible',$money($w['base_amount'])],['IVA de la factura',$money($w['tax_amount'])],['Porcentaje retenido',$e(rtrim(rtrim($w['rate'],'0'),'.').' %')],['IVA retenido',$money($w['amount'])]]
        :[['Concepto',$e($w['concept_name'])],['Base de la retención',$money($w['base_amount'])],['Porcentaje',$e(rtrim(rtrim($w['rate'],'0'),'.').' %')],['Sustraendo',$money($w['subtrahend'])],['ISLR retenido',$money($w['amount'])]];
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="es"><head><meta charset="utf-8"><title>'.$e($title.' '.$w['number']).'</title><style>
body{font-family:Arial,Helvetica,sans-serif;color:#1d2733;margin:32px auto;max-width:760px;padding:0 16px}h1{font-size:20px;margin:0 0 4px}p{margin:2px 0}
.meta{display:flex;justify-content:space-between;gap:16px;border-bottom:2px solid #0e7c58;padding-bottom:12px;margin-bottom:16px}
.parties{display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:16px}.box{border:1px solid #d5dde5;border-radius:6px;padding:10px}.box h2{font-size:12px;text-transform:uppercase;color:#5b6b7c;margin:0 0 6px}
table{width:100%;border-collapse:collapse;margin-top:8px}th,td{border:1px solid #d5dde5;padding:7px 9px;text-align:left;font-size:13px}td.amount{text-align:right}small{color:#5b6b7c}
.void{color:#b42318;font-weight:bold;font-size:16px;margin:8px 0}.sign{display:grid;grid-template-columns:1fr 1fr;gap:40px;margin-top:60px}.sign div{border-top:1px solid #1d2733;padding-top:6px;text-align:center;font-size:12px}
button{margin-top:20px}@media print{button{display:none}body{margin:0}}</style></head><body>';
    echo '<div class="meta"><div><h1>'.$e($title).'</h1><p>N.º de comprobante: <strong>'.$e($w['number']).'</strong></p></div><div><p>Fecha: <strong>'.$e(date('d/m/Y',strtotime($w['withholding_date']))).'</strong></p><p>Período fiscal: <strong>'.$e(substr($w['withholding_date'],5,2).'/'.substr($w['withholding_date'],0,4)).'</strong></p></div></div>';
    if($w['status']==='cancel')echo '<p class="void">ANULADO'.($w['cancel_reason']?' · '.$e($w['cancel_reason']):'').'</p>';
    echo '<div class="parties"><div class="box"><h2>Agente de retención</h2><p><strong>'.$e($agent['name']).'</strong></p><p>RIF: '.$e($agent['tax_id']).'</p><p>'.$e($agent['address']).'</p></div>';
    echo '<div class="box"><h2>Sujeto retenido</h2><p><strong>'.$e($subject['name']).'</strong></p><p>RIF: '.$e($subject['tax_id']).'</p><p>'.$e($subject['address']).'</p></div></div>';
    echo '<table><tr><th>Factura</th><th>N.º de control</th><th>Fecha de la factura</th></tr><tr><td>'.$e($document).'</td><td>'.$e($control).'</td><td>'.$e(date('d/m/Y',strtotime($supplier&&$invoice['supplier_invoice_date']?$invoice['supplier_invoice_date']:$invoice['invoice_date']))).'</td></tr></table>';
    echo '<table>';foreach($rows as [$label,$value])echo '<tr><th>'.$e($label).'</th><td class="amount">'.$value.'</td></tr>';echo '</table>';
    if($w['currency_code']!==WITHHOLDING_LOCAL_CURRENCY&&$invoice['exchange_rate'])echo '<p><small>Importes en Bs calculados con la tasa de la factura: '.$e(moneyDisplay($invoice['exchange_rate'])).'.</small></p>';
    echo '<div class="sign"><div>Agente de retención</div><div>Recibido por el sujeto retenido</div></div><button type="button" onclick="window.print()">Imprimir</button></body></html>';
}
