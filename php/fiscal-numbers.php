<?php
declare(strict_types=1);

/*
 * Datos fiscales de facturas.
 * Número de control: se asigna a facturas y notas de crédito de clientes al registrarlas, con la serie
 * y el próximo número de Contabilidad → Configuración → Numeración fiscal. Nunca se reasigna.
 * Facturas de proveedor: número, número de control y fecha del documento recibido.
 */

const FISCAL_DEFAULTS=['control_prefix'=>'00-','control_next'=>1,'control_digits'=>8,'version'=>0];

function fiscalTablesReady(PDO $db): bool
{
    static $ready=null;
    if($ready===null){
        try{$ready=(bool)$db->query("SHOW COLUMNS FROM accounting_invoices LIKE 'control_number'")->fetch();}
        catch(Throwable){$ready=false;}
    }
    return $ready;
}

function fiscalCompanyId(PDO $db): int
{
    return $db instanceof CompanyConnection?$db->activeCompanyId():1;
}

function fiscalSettings(PDO $db,?int $company=null): array
{
    $company??=fiscalCompanyId($db);
    $q=$db->prepare('SELECT * FROM accounting_fiscal_settings WHERE company_id=?');$q->execute([$company]);
    return ($q->fetch()?:[])+FISCAL_DEFAULTS;
}

function fiscalFormatControl(string $prefix,int $number,int $digits): string
{
    return $prefix.str_pad((string)$number,$digits,'0',STR_PAD_LEFT);
}

/** Lee y valida la numeración enviada desde Configuración. Devuelve [datos, errores]. */
function fiscalReadSettings(array $input): array
{
    $errors=[];
    $prefix=is_string($input['control_prefix']??null)?trim($input['control_prefix']):'';
    if(!preg_match('/^[A-Za-z0-9-]{0,10}$/',$prefix))$errors[]='La serie admite hasta 10 letras, números o guiones.';
    $digits=filter_var($input['control_digits']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>4,'max_range'=>12]]);
    if($digits===false)$errors[]='La cantidad de dígitos debe estar entre 4 y 12.';
    $next=filter_var($input['control_next']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if($next===false)$errors[]='El próximo número debe ser un entero mayor o igual a 1.';
    elseif($digits!==false&&strlen((string)$next)>$digits)$errors[]='El próximo número tiene más dígitos de los configurados.';
    return [['control_prefix'=>$prefix,'control_digits'=>$digits===false?8:$digits,'control_next'=>$next===false?1:$next],$errors];
}

function fiscalSaveSettings(PDO $db,array $data,int $version): void
{
    $company=fiscalCompanyId($db);
    $db->beginTransaction();
    try{
        $q=$db->prepare('SELECT * FROM accounting_fiscal_settings WHERE company_id=? FOR UPDATE');$q->execute([$company]);$current=$q->fetch();
        if((int)($current['version']??0)!==$version)throw new InvalidArgumentException('La numeración cambió en otra ventana. Recarga antes de continuar.');
        $used=$db->prepare("SELECT COUNT(*) FROM accounting_invoices WHERE company_id=? AND control_number=?");
        $used->execute([$company,fiscalFormatControl($data['control_prefix'],$data['control_next'],$data['control_digits'])]);
        if($used->fetchColumn())throw new InvalidArgumentException('Ese número de control ya fue asignado. Indica un próximo número libre.');
        if($current)$db->prepare('UPDATE accounting_fiscal_settings SET control_prefix=?,control_next=?,control_digits=?,version=version+1 WHERE company_id=?')
            ->execute([$data['control_prefix'],$data['control_next'],$data['control_digits'],$company]);
        else $db->prepare('INSERT INTO accounting_fiscal_settings(company_id,control_prefix,control_next,control_digits) VALUES(?,?,?,?)')
            ->execute([$company,$data['control_prefix'],$data['control_next'],$data['control_digits']]);
        $db->commit();
    }catch(Throwable $e){$db->rollBack();throw $e;}
}

/**
 * Asigna el número de control a una factura o nota de crédito de cliente registrada.
 * Debe llamarse dentro de la transacción que la registra; no hace nada si ya tiene número.
 */
function invoiceAssignControlNumber(PDO $db,int $invoiceId): void
{
    if(!fiscalTablesReady($db))return;
    $q=$db->prepare('SELECT id,company_id,invoice_type,status,control_number FROM accounting_invoices WHERE id=? FOR UPDATE');$q->execute([$invoiceId]);$invoice=$q->fetch();
    if(!$invoice||$invoice['invoice_type']!=='customer'||$invoice['status']!=='posted'||($invoice['control_number']??'')!=='')return;
    $company=(int)$invoice['company_id'];
    $db->prepare('INSERT IGNORE INTO accounting_fiscal_settings(company_id) VALUES(?)')->execute([$company]);
    $q=$db->prepare('SELECT * FROM accounting_fiscal_settings WHERE company_id=? FOR UPDATE');$q->execute([$company]);$settings=$q->fetch();
    $used=$db->prepare('SELECT COUNT(*) FROM accounting_invoices WHERE company_id=? AND control_number=?');
    $next=max(1,(int)$settings['control_next']);
    do{$number=fiscalFormatControl((string)$settings['control_prefix'],$next,(int)$settings['control_digits']);$used->execute([$company,$number]);$taken=(bool)$used->fetchColumn();if($taken)$next++;}while($taken);
    $db->prepare('UPDATE accounting_invoices SET control_number=? WHERE id=?')->execute([$number,$invoiceId]);
    $db->prepare('UPDATE accounting_fiscal_settings SET control_next=? WHERE company_id=?')->execute([$next+1,$company]);
}

/** Lee los datos de la factura del proveedor. Devuelve [datos, errores]. */
function supplierFiscalRead(array $input): array
{
    $errors=[];$data=[];
    foreach(['supplier_invoice_number'=>'El número de factura del proveedor','supplier_control_number'=>'El número de control del proveedor'] as $field=>$label){
        $value=is_string($input[$field]??null)?trim($input[$field]):'';
        if(mb_strlen($value,'UTF-8')>40)$errors[]=$label.' admite hasta 40 caracteres.';
        $data[$field]=$value===''?null:$value;
    }
    $date=is_string($input['supplier_invoice_date']??null)?trim($input['supplier_invoice_date']):'';
    if($date===''){$data['supplier_invoice_date']=null;}
    else{
        $parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
        if(!$parsed||$parsed->format('Y-m-d')!==$date||$date<'1900-01-01'||$date>'9999-12-31'){$errors[]='Selecciona una fecha válida para la factura del proveedor.';$date=null;}
        $data['supplier_invoice_date']=$date;
    }
    return [$data,$errors];
}

/** Rechaza que el mismo proveedor tenga dos documentos activos con el mismo número. */
function supplierFiscalCheckDuplicate(PDO $db,array $invoice,array $data): void
{
    if(($data['supplier_invoice_number']??null)===null)return;
    $q=$db->prepare("SELECT name FROM accounting_invoices WHERE invoice_type='supplier' AND contact_id=? AND document_type=? AND supplier_invoice_number=? AND status<>'cancel' AND id<>? LIMIT 1");
    $q->execute([$invoice['contact_id'],$invoice['document_type'],$data['supplier_invoice_number'],$invoice['id']]);
    if($other=$q->fetchColumn())throw new InvalidArgumentException('El proveedor ya tiene el documento '.$data['supplier_invoice_number'].' registrado en '.$other.'.');
}

function supplierFiscalSave(PDO $db,int $invoiceId,array $data): void
{
    $db->prepare('UPDATE accounting_invoices SET supplier_invoice_number=?,supplier_control_number=?,supplier_invoice_date=? WHERE id=?')
        ->execute([$data['supplier_invoice_number'],$data['supplier_control_number'],$data['supplier_invoice_date'],$invoiceId]);
}
