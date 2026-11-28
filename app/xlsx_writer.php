<?php
declare(strict_types=1);
/** Small, dependency-free XLSX generator using the zip PHP extension already required for imports. */
function rs8_excel_template_download(array $rows,string $filename): never {
    if (!class_exists('ZipArchive')) {http_response_code(503);exit('The server must enable PHP zip extension to download XLSX templates.');}
    $escape=static fn($s)=>htmlspecialchars((string)$s,ENT_XML1|ENT_QUOTES,'UTF-8');
    $sheet='<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><dimension ref="A1:D'.max(1,count($rows)).'"/><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols><col min="1" max="1" width="25" customWidth="1"/><col min="2" max="2" width="65" customWidth="1"/><col min="3" max="4" width="21" customWidth="1"/></cols><sheetData>';
    foreach($rows as $idx=>$row) {
        $number=$idx+1;
        $sheet.='<row r="'.$number.'">';
        foreach(['A','B','C','D'] as $column) {
            $value=$row[$column]??'';
            if ($value==='' || $value===null) continue;
            $sheet.='<c r="'.$column.$number.'" s="'.($number===1?1:0).'" t="inlineStr"><is><t xml:space="preserve">'.$escape($value).'</t></is></c>';
        }
        $sheet.='</row>';
    }
    $sheet.='</sheetData><autoFilter ref="A1:D'.max(count($rows),1).'"/></worksheet>';
    $files=[
      '[Content_Types].xml'=>'<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
      '_rels/.rels'=>'<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
      'xl/workbook.xml'=>'<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Beginning Stocks" sheetId="1" r:id="rId1"/></sheets></workbook>',
      'xl/_rels/workbook.xml.rels'=>'<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
      'xl/styles.xml'=>'<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF1B2A42"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/></cellXfs></styleSheet>',
      'xl/worksheets/sheet1.xml'=>$sheet
    ];
    $tmp=tempnam(sys_get_temp_dir(),'rs8xlsx-');
    if ($tmp===false) throw new RuntimeException('Unable to prepare Excel template.');
    $zip=new ZipArchive();
    if ($zip->open($tmp,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true) { @unlink($tmp);throw new RuntimeException('Unable to create Excel template.');}
    foreach($files as $name=>$content) $zip->addFromString($name,$content);
    $zip->close();
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="'.preg_replace('/[^A-Za-z0-9_.-]/','_',$filename).'"');
    header('Content-Length: '.filesize($tmp));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    readfile($tmp);@unlink($tmp);exit;
}
