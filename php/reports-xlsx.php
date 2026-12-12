<?php
declare(strict_types=1);

/*
 * Libro de Excel mínimo (una hoja) con ZipArchive: encabezado del reporte,
 * fila de títulos, datos con números reales y fila de totales.
 */
function reportXlsxColumn(int $index): string
{
    $name='';for($index++;$index>0;$index=intdiv($index-1,26))$name=chr(65+($index-1)%26).$name;return $name;
}
function reportXlsxCell(int $column,int $row,mixed $value,int $style=0): string
{
    $ref=reportXlsxColumn($column).$row;$s=$style?' s="'.$style.'"':'';
    if(is_float($value)||is_int($value))return '<c r="'.$ref.'"'.$s.'><v>'.(is_float($value)?rtrim(rtrim(sprintf('%.6F',$value),'0'),'.'):$value).'</v></c>';
    $text=(string)($value??'');if($text==='')return $style?'<c r="'.$ref.'"'.$s.'/>':'';
    $text=preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]/u','',$text)??'';
    return '<c r="'.$ref.'"'.$s.' t="inlineStr"><is><t xml:space="preserve">'.htmlspecialchars($text,ENT_XML1|ENT_QUOTES,'UTF-8').'</t></is></c>';
}
/**
 * Estilos: 1 título, 2 encabezado de columna, 3 número 2 decimales,
 * 4 total (texto), 5 total (número), 6 subtítulo gris.
 */
function reportXlsx(string $title,array $header,array $labels,array $types,array $rows,array $footer,bool $hasTotals): string
{
    $sheetRows=[];$line=1;
    foreach($header as $i=>$cells){$xml='';foreach($cells as $c=>$value)$xml.=reportXlsxCell($c,$line,$value,$i<2?1:6);$sheetRows[]='<row r="'.$line.'">'.$xml.'</row>';$line++;}
    $line++;$headerLine=$line;
    $xml='';foreach($labels as $c=>$label)$xml.=reportXlsxCell($c,$line,$label,2);$sheetRows[]='<row r="'.$line.'">'.$xml.'</row>';$line++;
    $last=count($rows)-1;
    foreach($rows as $r=>$cells) {
        $total=$hasTotals&&$r===$last;$xml='';
        foreach($cells as $c=>$value){$number=is_float($value)||is_int($value);$style=$total?($number?5:4):($number&&in_array($types[$c]??'',['number','money'],true)?3:0);$xml.=reportXlsxCell($c,$line,$value,$style);}
        $sheetRows[]='<row r="'.$line.'">'.$xml.'</row>';$line++;
    }
    if($footer){$line++;foreach($footer as $cells){$xml='';foreach($cells as $c=>$value)$xml.=reportXlsxCell($c,$line,$value,6);$sheetRows[]='<row r="'.$line.'">'.$xml.'</row>';$line++;}}
    $widths='';foreach($labels as $c=>$label){$width=max(12,min(60,mb_strlen((string)$label)+4));foreach(array_slice($rows,0,300) as $cells)$width=max($width,min(60,mb_strlen(is_float($cells[$c]??null)?number_format($cells[$c],2):(string)($cells[$c]??''))+2));$widths.='<col min="'.($c+1).'" max="'.($c+1).'" width="'.$width.'" customWidth="1"/>';}
    $lastColumn=reportXlsxColumn(max(0,count($labels)-1));
    $sheet='<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        .'<sheetViews><sheetView workbookViewId="0"><pane ySplit="'.$headerLine.'" topLeftCell="A'.($headerLine+1).'" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
        .($widths?'<cols>'.$widths.'</cols>':'').'<sheetData>'.implode('',$sheetRows).'</sheetData>'
        .($labels&&$rows?'<autoFilter ref="A'.$headerLine.':'.$lastColumn.($headerLine+count($rows)-($hasTotals?1:0)).'"/>':'')
        .'</worksheet>';
    $styles='<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        .'<numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0.00"/></numFmts>'
        .'<fonts count="4"><font><sz val="10"/><name val="Calibri"/></font><font><b/><sz val="12"/><name val="Calibri"/></font><font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font><font><sz val="9"/><color rgb="FF596579"/><name val="Calibri"/></font></fonts>'
        .'<fills count="4"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF1F5F7A"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFE8F1F5"/></patternFill></fill></fills>'
        .'<borders count="1"><border/></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        .'<cellXfs count="7"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" applyFont="1"/>'
        .'<xf numFmtId="0" fontId="2" fillId="2" borderId="0" applyFont="1" applyFill="1"/><xf numFmtId="164" fontId="0" fillId="0" borderId="0" applyNumberFormat="1"/>'
        .'<xf numFmtId="0" fontId="1" fillId="3" borderId="0" applyFont="1" applyFill="1"/><xf numFmtId="164" fontId="1" fillId="3" borderId="0" applyFont="1" applyFill="1" applyNumberFormat="1"/>'
        .'<xf numFmtId="0" fontId="3" fillId="0" borderId="0" applyFont="1"/></cellXfs></styleSheet>';
    $name=mb_substr(preg_replace('/[\[\]\*\?\/\\\\:]/u',' ',$title)??'Reporte',0,31);
    $files=[
        '[Content_Types].xml'=>'<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
        '_rels/.rels'=>'<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
        'xl/workbook.xml'=>'<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="'.htmlspecialchars($name,ENT_XML1|ENT_QUOTES,'UTF-8').'" sheetId="1" r:id="rId1"/></sheets>'.($labels&&$rows?'<definedNames><definedName name="_xlnm._FilterDatabase" localSheetId="0" hidden="1">\''.str_replace("'","''",htmlspecialchars($name,ENT_XML1,'UTF-8')).'\'!$A$'.$headerLine.':$'.$lastColumn.'$'.($headerLine+count($rows)-($hasTotals?1:0)).'</definedName></definedNames>':'').'</workbook>',
        'xl/_rels/workbook.xml.rels'=>'<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
        'xl/styles.xml'=>$styles,'xl/worksheets/sheet1.xml'=>$sheet,
    ];
    $path=tempnam(sys_get_temp_dir(),'rpt');$zip=new ZipArchive();
    if($zip->open($path,ZipArchive::OVERWRITE)!==true)throw new RuntimeException('No se pudo crear el archivo de Excel.');
    foreach($files as $file=>$content)$zip->addFromString($file,$content);
    $zip->close();$content=(string)file_get_contents($path);@unlink($path);return $content;
}
