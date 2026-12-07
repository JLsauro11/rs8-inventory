<?php
declare(strict_types=1);
/** RS8 v6.69: scoped, filter-aware, atomic downloads and portable Excel archives.
 * Report cells remain data (inline text / numeric), never spreadsheet formulas.
 */
require_once __DIR__.'/report_ledger_v672.php';
require_once __DIR__.'/historical_stock_v757.php';
function rs8_export_parameter_id(array $input,string $key): int {
    $raw=$input[$key]??0;
    if(!is_scalar($raw))return 0;
    $number=filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    return $number===false?0:(int)$number;
}
/** Search text is always data, never interpolated into SQL. */
function rs8_export_search(array $input): string {
    $search=$input['search']??'';
    return is_scalar($search)?substr(trim((string)$search),0,180):'';
}
/** Filter the already-permission-scoped rows so visible status/search choices are preserved. */
function rs8_export_matches_search(array $row,string $needle): bool {
    if($needle==='')return true;
    return stripos(implode(' ',array_map(static fn($value)=>(string)$value,$row)),$needle)!==false;
}
function rs8_export_warehouse_scope(): string {
    if(admin_all_locations())return 'All authorized warehouses';
    return implode(', ',array_column(all('SELECT name FROM locations WHERE '.scope_condition('id').' ORDER BY name'),'name'))?:'No authorized warehouse';
}
function rs8_export_spec(string $type,array $input): array {
    if(!in_array($type,['stocks','ledger'],true))throw new RuntimeException('Invalid report type.');
    $window=rs8_filter_window($input);
    $product=rs8_export_parameter_id($input,'product_id');
    $search=rs8_export_search($input);
    $params=[];
    $scope=rs8_export_warehouse_scope();
    if($type==='stocks'){
        $historic=in_array($window['mode'],['asof','range'],true);
        $binScope=scope_condition('b.location_id');
        $reserveScope=scope_condition('rb.location_id');
        $filtered=$product?' AND p.id='.(int)$product:'';
        if(!$historic){
            $sql="SELECT p.id,p.name,p.reorder_level,p.is_active,
               COALESCE(SUM(CASE WHEN b.type='available' AND {$binScope} THEN s.qty ELSE 0 END),0) AS sellable,
               COALESCE(SUM(CASE WHEN b.type='for_packaging' AND {$binScope} THEN s.qty ELSE 0 END),0) AS packaging_qty,
               COALESCE(SUM(CASE WHEN b.type='damaged' AND {$binScope} THEN s.qty ELSE 0 END),0) AS damaged_qty,
               (SELECT COALESCE(SUM(ol.qty_requested),0) FROM outbound_lines ol JOIN outbounds o ON o.id=ol.outbound_id JOIN bins rb ON rb.id=ol.bin_id WHERE ol.product_id=p.id AND o.status IN ('approved','picking','checked') AND {$reserveScope}) AS reserved
               FROM products p LEFT JOIN stock_balances s ON s.product_id=p.id LEFT JOIN bins b ON b.id=s.bin_id
               WHERE (".rs8_product_visible_sql('p').") AND (".(admin_all_locations()?'1=1':"EXISTS(SELECT 1 FROM stock_balances sx JOIN bins bx ON bx.id=sx.bin_id WHERE sx.product_id=p.id AND ".scope_condition('bx.location_id').")").") {$filtered}
               GROUP BY p.id ORDER BY p.name";
        }else{
            $historySpec=rs8_historical_stock_spec($window,$product);
            $sql=$historySpec['sql'];$params=$historySpec['params'];
        }
        $cols=[
            ['Item Description','text',58],['Sellable PCS','number',18],['Reserved PCS','number',16],
            ['Available to release PCS','number',23],['For Packaging PCS','number',20],['Damaged PCS','number',17],
            ['Reorder level PCS','number',22],['Stock status','text',20],['Warehouse scope','text',32]
        ];
        $isRange=$historic&&$window['mode']==='range';
        if($isRange)array_push($cols,['Period opening PCS','number',21],['Period stock IN PCS','number',21],['Period stock OUT PCS','number',21],['Period closing PCS','number',21]);
        $mode=$historic?($window['mode']==='range'?'Range '.$window['from'].' to '.$window['to']:'As of '.$window['to']):'Current live stock';
        if($historic)$mode.=' | Corrected Document Date basis; later fully reversed pairs excluded retrospectively; unknown dates use posting date. Period totals include all bins.';
        $title=$historic?'Corrected Historical Stock Report':'Current Stock Report';
        $get=static function(array $r)use($scope,$historic,$isRange): array {
            $sellable=(int)$r['sellable'];$reserve=(int)$r['reserved'];$net=$sellable-$reserve;
            // Match Current Stocks' displayed status even in historical mode.
            $status=!(int)$r['is_active']?'Inactive':($net<1?'Out of stock':($net<=(int)$r['reorder_level']?'Low stock':'Healthy'));
            $row=[(string)$r['name'],$sellable,$historic?'':$reserve,$historic?'':$net,(int)$r['packaging_qty'],(int)$r['damaged_qty'],(int)$r['reorder_level'],$status,$scope];
            if($isRange)array_push($row,...rs8_historical_period_row($r));
            return $row;
        };
        $allowedStatuses=['healthy'=>'Healthy','low_stock'=>'Low stock','out_of_stock'=>'Out of stock','inactive'=>'Inactive'];
        $status=(string)($input['stock_status']??'');
        $filteredStatus=$allowedStatuses[$status]??'';
        $matches=static fn(array $row):bool=>(!$filteredStatus||strcasecmp((string)$row[7],$filteredStatus)===0)
            &&($search===''||stripos((string)$row[0],$search)!==false);
        $context=$mode.($filteredStatus!==''?' | Status: '.$filteredStatus:'').($search!==''?' | Search: '.$search:'');
        return ['sql'=>$sql,'params'=>$params,'columns'=>$cols,'transform'=>$get,'row_filter'=>$matches,'title'=>$title,'scope'=>$scope,'period'=>$context,'basename'=>'rs8_stock_report'];
    }
    $excludedMovementIds=rs8_history_neutralized_ids();
    $parts=[scope_condition('l.id')];
    if($product){$parts[]='m.product_id=?';$params[]=$product;}
    $warehouse=rs8_export_parameter_id($input,'warehouse_id');
    if($warehouse){
        $allowed=array_map('intval',array_column(warehouse_options(),'id'));
        if(in_array($warehouse,$allowed,true)){$parts[]='l.id=?';$params[]=$warehouse;}
    }
    $types=['receipt','dispatch','return_restock','return_packaging','return_damaged','audit_adjust','transfer_in','transfer_out','opening_balance','opening_reversal','adjust_short','adjust_over','void_reversal','cancelled'];
    $movementType=(string)($input['movement_type']??'');
    if(in_array($movementType,$types,true))rs8_history_add_movement_filter($parts,$params,$movementType);
    $sourceModule=rs8_history_source_module_filter($input);
    rs8_history_add_source_module_filter($parts,$params,$sourceModule);
    $binType=rs8_ledger_bin_type($input);
    if($binType!==''){$parts[]='b.type=?';$params[]=$binType;}
    $binId=rs8_export_parameter_id($input,'bin_id');
    if($binId){$parts[]='m.bin_id=?';$params[]=$binId;}
    $documentDateSql=rs8_ledger_document_date_sql('m');
    $hasDocumentDateSql=rs8_ledger_has_document_date_sql('m');
    if(in_array($window['mode'],['asof','range'],true)){$parts[]=$documentDateSql.' < ?';$params[]=rs8_history_end_date($window);}
    if($window['mode']==='range'){$parts[]=$documentDateSql.' >= ?';$params[]=$window['from'];}
    $search=rs8_ledger_search_text($input);
    rs8_ledger_add_search($parts,$params,$search,true,$excludedMovementIds);
    $referenceSql=rs8_ledger_official_reference_sql('m');
    $balanceSql=rs8_history_balance_sql(rs8_ledger_final_bin_balance_sql('m',$excludedMovementIds));
    $itemBalanceSql=rs8_history_balance_sql(rs8_ledger_final_item_balance_sql('m','b',$excludedMovementIds));
    $sourceStatusSql=rs8_history_source_status_sql();
    $sourceModuleSql=rs8_history_source_module_sql();
    $originalRefSql=rs8_ledger_official_reference_sql('m',true);
    $effectiveQtySql=rs8_history_effective_qty_sql($excludedMovementIds);
    $postedBinBalanceSql=rs8_history_balance_sql(rs8_ledger_final_bin_balance_sql('m'));
    $postedItemBalanceSql=rs8_history_balance_sql(rs8_ledger_final_item_balance_sql('m','b'));
    $sql='SELECT '.$documentDateSql.' AS ledger_document_date,'.$hasDocumentDateSql.' AS has_document_date,m.created_at,m.movement_type,m.id AS movement_id,m.source_type,m.source_id,m.reference_no,'.$referenceSql.' AS official_ref,p.name,l.code AS warehouse,b.code AS bin,b.type AS bin_condition,m.qty_change,'.$effectiveQtySql.' AS effective_qty,'.$postedBinBalanceSql.' AS posted_bin_balance,'.$postedItemBalanceSql.' AS posted_item_balance,'.$balanceSql.' AS final_bin_balance,'.$itemBalanceSql.' AS final_item_balance,u.full_name,m.notes,m.history_is_event,'.$sourceStatusSql.' AS source_status,'.$originalRefSql.' AS original_ref,'.$sourceModuleSql.' AS source_module'
         .rs8_history_from_sql().' WHERE '.implode(' AND ',$parts).' ORDER BY '.rs8_history_order_sql();
    $cols=[['Document Date','text',28],['Posted Date / Time','text',25],['Movement','text',22],['Original invoice / source ref','text',34],['Item Description','text',52],['Warehouse','text',19],['Storage bin','text',20],['Condition','text',17],['Effective qty change PCS','number',21],['Corrected warehouse balance PCS','number',28],['Corrected bin balance PCS','number',23],['Posted by','text',30],['Notes','text',58],['Movement ID','text',20],['Source type','text',22],['Source record ID','text',20],['Ledger reference / VOID','text',30],['Original posted qty PCS','number',21],['Uncorrected warehouse ledger balance PCS','number',28],['Uncorrected bin ledger balance PCS','number',23],['Source Module','text',35]];
    $period=$window['mode']==='range'?($window['from'].' through '.$window['to']):($window['mode']==='asof'?'Through '.$window['to']:'All movement and cancellation records');
    return ['sql'=>$sql,'params'=>$params,'columns'=>$cols,'transform'=>static fn(array $r):array=>[
        (string)$r['ledger_document_date'].(!empty($r['history_is_event'])?' (cancellation date)':(in_array($r['movement_type'],['void_reversal','opening_reversal'],true)?' (reversal date)':((int)$r['has_document_date']?'':' (posting fallback)'))),(string)$r['created_at'],rs8_history_movement_label($r),(string)$r['original_ref'],(string)($r['name']??'Document only'),
        (string)$r['warehouse'],((string)$r['bin_condition']==='hold'?'Archived legacy bin':(string)$r['bin']),($r['bin_condition']===null?'':((string)$r['bin_condition']==='hold'?'Archived legacy':rs8_bin_condition_label((string)$r['bin_condition']))),(int)$r['effective_qty'],!empty($r['history_is_event'])?null:(int)$r['final_item_balance'],!empty($r['history_is_event'])?null:(int)$r['final_bin_balance'],(string)$r['full_name'],(!empty($r['history_is_event'])?'Audit event #'.$r['movement_id'].'; no stock movement. ':'').(string)($r['notes']??''),!empty($r['history_is_event'])?'':(string)$r['movement_id'],(string)$r['source_type'],(string)$r['source_id'],(string)$r['reference_no'],(int)$r['qty_change'],!empty($r['history_is_event'])?null:(int)$r['posted_item_balance'],!empty($r['history_is_event'])?null:(int)$r['posted_bin_balance'],(string)($r['source_module']??'Other / unknown')
    ],'row_filter'=>static fn(array $row):bool=>true,
    'title'=>'Movement History','scope'=>$scope,'period'=>$period.' | '.rs8_history_description().($sourceModule!==''?' | Source Module: '.$sourceModule:'').($search!==''?' | Search: '.$search:''),'basename'=>'rs8_movement_history'];
}
function rs8_export_report_rows(array $spec): Generator {
    // No silent 10,000-row cut-off: all matching, authorized movements are exported.
    $statement=db()->prepare($spec['sql']);
    $statement->execute($spec['params']);
    try {while(($row=$statement->fetch(PDO::FETCH_ASSOC))!==false){
        $data=($spec['transform'])($row);
        if(isset($spec['row_filter'])&&!($spec['row_filter'])($data))continue;
        yield $data;
    }}
    finally {$statement->closeCursor();}
}
/** Hostinger PHP configurations may restrict the system temp directory.
 * Fall back only to the app's .htaccess-protected storage directory, never to
 * a public URL or a user supplied path. Each export still writes atomically.
 */
function rs8_export_temp_file(string $prefix): string {
    $dirs=array_unique([sys_get_temp_dir(),dirname(__DIR__).'/storage']);
    foreach($dirs as $dir){
        if(!is_dir($dir)||!is_writable($dir))continue;
        $path=@tempnam($dir,$prefix);
        if($path!==false)return $path;
    }
    throw new RuntimeException('No writable private temporary directory for reports.');
}
function rs8_export_safe_csv_cell(mixed $value): string {
    $str=str_replace(["\0","\r"],['',' '],(string)($value??''));
    if(preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/D',$str))return $str;
    return preg_match('/^[\s]*[=+@\-\t\r]/u',$str)?"'".$str:$str;
}
function rs8_export_csv(array $spec): never {
    // Build completely BEFORE sending headers: a failed DB query must never
    // download a partial CSV disguised as a successful inventory export.
    $temp=rs8_export_temp_file('rs8-csv-');
    if($temp===false)throw new RuntimeException('CSV temporary directory is unavailable.');
    $stream=fopen($temp,'wb');
    if(!$stream){@unlink($temp);throw new RuntimeException('Cannot create CSV report.');}
    try {
        if(fwrite($stream,"\xEF\xBB\xBF")===false || fputcsv($stream,array_column($spec['columns'],0),',','"','')===false)
            throw new RuntimeException('Could not write CSV header.');
        foreach(rs8_export_report_rows($spec) as $row){
            if(fputcsv($stream,array_map('rs8_export_safe_csv_cell',$row),',','"','')===false)
                throw new RuntimeException('Could not write a CSV data row.');
        }
    }catch(Throwable $error){fclose($stream);@unlink($temp);throw $error;}
    fclose($stream);
    $filename=$spec['basename'].'_'.date('Ymd_His').'.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="'.$filename.'"');
    header('Content-Length: '.filesize($temp));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    readfile($temp);@unlink($temp);exit;
}
function rs8_export_xml(mixed $value): string {
    // UTF-8 XML 1.0 disallows control chars, even inside escaped cell text.
    $text=preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/','',(string)($value??''));
    return htmlspecialchars($text,ENT_XML1|ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
}
function rs8_export_excel_column(int $index): string {
    $name='';for($index++;$index>0;$index=intdiv($index-1,26))$name=chr(65+(($index-1)%26)).$name;
    return $name;
}
/** Small, portable ZIP (stored entries) for hosting without the PHP ZIP extension.
 * XLSX is a ZIP container. Files are streamed: even a large XML worksheet is
 * never loaded into PHP memory. ZIP32 limits are explicitly checked. */
function rs8_export_portable_zip(string $archive,array $contentFiles,?string $sheetFile=null): void {
    $files=$contentFiles;
    if($sheetFile!==null)$files['xl/worksheets/sheet1.xml']=['file'=>$sheetFile];
    $output=fopen($archive,'wb');
    if(!$output)throw new RuntimeException('Cannot create Excel ZIP file.');
    $write=static function(string $bytes)use($output):void {
        $position=0;$size=strlen($bytes);
        while($position<$size){$count=fwrite($output,substr($bytes,$position));
            if($count===false||$count===0)throw new RuntimeException('Excel ZIP write failed.');
            $position+=$count;
        }
    };
    // ZIP date fields must contain a real calendar date. v6.73 wrote zero for
    // month/day on every entry (1980-00-00), which is not a valid DOS date.
    $stamp=getdate();
    $year=max(1980,min(2107,(int)$stamp['year']));
    $month=max(1,min(12,(int)$stamp['mon']));
    $day=max(1,min(31,(int)$stamp['mday']));
    $dosDate=(($year-1980)<<9)|($month<<5)|$day;
    $dosTime=(((int)$stamp['hours']&31)<<11)|(((int)$stamp['minutes']&63)<<5)|intdiv((int)$stamp['seconds']&63,2);
    $central='';$entries=0;
    try {
        foreach($files as $name=>$data){
            if(!is_string($name)||!preg_match('~^[A-Za-z0-9_./\[\]-]+$~D',$name)||str_contains($name,'..'))
                throw new RuntimeException('Invalid Excel archive member name.');
            $isFile=is_array($data)&&isset($data['file']);
            $source=$isFile?(string)$data['file']:'';
            if($isFile&&!is_file($source))throw new RuntimeException('Excel temporary worksheet is missing.');
            $size=$isFile?filesize($source):strlen((string)$data);
            if($size===false||$size>4294967295)throw new RuntimeException('Excel ZIP32 file limit exceeded; use CSV.');
            $crc=$isFile?hexdec(hash_file('crc32b',$source)):crc32((string)$data);
            $offset=ftell($output);
            if($offset===false||$offset>4294967295)throw new RuntimeException('Excel ZIP32 size limit exceeded; use CSV.');
            $write(pack('VvvvvvVVVvv',0x04034b50,20,0,0,$dosTime,$dosDate,$crc,$size,$size,strlen($name),0).$name);
            if($isFile){$sourceStream=fopen($source,'rb');
                if(!$sourceStream)throw new RuntimeException('Cannot read Excel worksheet.');
                try{$copied=stream_copy_to_stream($sourceStream,$output);}
                finally{fclose($sourceStream);}
                if($copied!==$size)throw new RuntimeException('Excel worksheet was not fully written.');
            }else{$write((string)$data);}
            $central.=pack('VvvvvvvVVVvvvvvVV',0x02014b50,20,20,0,0,$dosTime,$dosDate,$crc,$size,$size,strlen($name),0,0,0,0,0,$offset).$name;
            $entries++;
        }
        $start=ftell($output);
        if($start===false||$start>4294967295||strlen($central)>4294967295||$entries>65535)
            throw new RuntimeException('Excel ZIP32 archive limit reached; use CSV.');
        $write($central);
        $write(pack('VvvvvVVv',0x06054b50,0,0,$entries,$entries,strlen($central),$start,0));
    }finally{fclose($output);}
}

/** Full filtered print view, generated on the server rather than printing only
 * the 50/100/200 rows visible in a paged browser table.
 */
function rs8_export_print(array $spec): never {
    $path=rs8_export_temp_file('rs8-print-');
    $out=fopen($path,'wb');
    if(!$out){@unlink($path);throw new RuntimeException('Cannot create print report.');}
    $html=static fn(mixed $v):string=>htmlspecialchars((string)($v??''),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $write=static function(string $s)use($out):void {if(fwrite($out,$s)===false)throw new RuntimeException('Print report write failed.');};
    try {
        $title=$html($spec['title']);
        $write('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.$title.' · RS8 Inventory</title>');
        $write('<style>body{margin:24px;color:#20314d;font:13px system-ui,Arial,sans-serif}h1{font-size:22px;margin:6px 0 3px}.brand{color:#b42334;font-weight:800;letter-spacing:1.5px;font-size:11px}.meta{color:#617086;margin:8px 0 20px}.controls{margin-bottom:17px}.controls button{padding:9px 15px;background:#ac2635;color:#fff;border:0;border-radius:7px;cursor:pointer;font-weight:700}table{width:100%;border-collapse:collapse;table-layout:auto}th{background:#24364f;color:#fff;text-align:left}td,th{border-bottom:1px solid #dfe5ee;padding:7px 8px;vertical-align:top;overflow-wrap:anywhere}tbody tr:nth-child(even){background:#f4f6fa}.foot{color:#63728a;margin-top:16px;font-size:11px}@page{size:A4 landscape;margin:10mm}@media print{body{margin:0;font-size:8pt}.controls{display:none}h1{font-size:16pt}thead{display:table-header-group}tr{break-inside:avoid}td,th{padding:4px 5px}table{width:100%}}</style></head><body>');
        $write('<div class="brand">RS8 MOTO CORP / INVENTORY CONTROL</div><h1>'.$title.'</h1><p class="meta">'.$html($spec['scope']).' · '.$html($spec['period']).' · Generated '.date('Y-m-d H:i:s').' PHT · Full matching report (not limited by selected page size)</p>');
        $write('<div class="controls"><button onclick="window.print()">Print all matching rows</button></div><table><thead><tr>');
        foreach($spec['columns'] as $c)$write('<th>'.$html($c[0]).'</th>');
        $write('</tr></thead><tbody>');
        $count=0;
        foreach(rs8_export_report_rows($spec) as $row){
            $write('<tr>');
            foreach($row as $value)$write('<td>'.$html($value).'</td>');
            $write('</tr>');$count++;
        }
        if(!$count)$write('<tr><td colspan="'.count($spec['columns']).'">No matching records</td></tr>');
        $write('</tbody></table><div class="foot">'.number_format($count).' matching records. RS8 Inventory · Internal warehouse use.</div></body></html>');
    }catch(Throwable $error){fclose($out);@unlink($path);throw $error;}
    fclose($out);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    readfile($path);@unlink($path);exit;
}

/**
 * v6.74 Excel report writer.
 *
 * Uses workbook/relationship/style/theme parts authored with openpyxl instead
 * of home-built Office Open XML. Sheet data remains streamed to temp files.
 * The ZIP fallback writes valid DOS timestamps on all members.
 * This does not depend on Python or Composer on Hostinger.
 */
function rs8_export_xlsx(array $spec): never {
    $count=count($spec['columns']);
    if($count<1||$count>16384)throw new RuntimeException('Invalid Excel report column count.');
    $last=rs8_export_excel_column($count-1);
    $rowFile=rs8_export_temp_file('rs8-rows-');
    $sheetFile=rs8_export_temp_file('rs8-sheet-');
    $archive=rs8_export_temp_file('rs8-report-');
    $body=fopen($rowFile,'wb');
    if(!$body){@unlink($rowFile);@unlink($sheetFile);@unlink($archive);throw new RuntimeException('Cannot create Excel report rows.');}
    $rowNo=6;
    $stringCell=static fn(string $col,int $row,mixed $value,int $style):string=>
        '<c r="'.$col.$row.'" s="'.$style.'" t="inlineStr"><is><t xml:space="preserve">'.rs8_export_xml($value).'</t></is></c>';
    $writeBody=static function(string $data)use($body):void {
        $size=strlen($data);$offset=0;
        while($offset<$size){$n=fwrite($body,substr($data,$offset));
            if($n===false||$n===0)throw new RuntimeException('Excel report row write failed.');
            $offset+=$n;
        }
    };
    try {
        foreach(rs8_export_report_rows($spec) as $row){
            if($rowNo>=1048576)throw new RuntimeException('Excel worksheet row limit reached. Download CSV instead.');
            ++$rowNo;
            $textStyle=$rowNo%2?5:6;
            $numberStyle=$rowNo%2?7:8;
            $writeBody('<row r="'.$rowNo.'" ht="20" customHeight="1">');
            foreach($spec['columns'] as $index=>$col){
                $value=$row[$index]??'';
                if($value===''||$value===null)continue;
                $letter=rs8_export_excel_column($index);
                if($col[1]==='number'&&is_numeric($value)){
                    $number=(int)$value;
                    $writeBody('<c r="'.$letter.$rowNo.'" s="'.$numberStyle.'" t="n"><v>'.$number.'</v></c>');
                }else $writeBody($stringCell($letter,$rowNo,$value,$textStyle));
            }
            $writeBody('</row>');
        }
        if($rowNo===6){$rowNo=7;$writeBody('<row r="7">'.$stringCell('A',7,'No matching records',3).'</row>');}
    }catch(Throwable $error){fclose($body);@unlink($rowFile);@unlink($sheetFile);@unlink($archive);throw $error;}
    fclose($body);
    $worksheet=fopen($sheetFile,'wb');
    if(!$worksheet){@unlink($rowFile);@unlink($sheetFile);@unlink($archive);throw new RuntimeException('Cannot create Excel worksheet.');}
    $writeSheet=static function(string $str)use($worksheet):void {
        $size=strlen($str);$offset=0;
        while($offset<$size){$n=fwrite($worksheet,substr($str,$offset));
            if($n===false||$n===0)throw new RuntimeException('Excel worksheet write failed.');
            $offset+=$n;
        }
    };
    try {
        $writeSheet('<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
          .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
          .'<sheetPr><outlinePr summaryBelow="1" summaryRight="1"/><pageSetUpPr fitToPage="1"/></sheetPr>'
          .'<dimension ref="A1:'.$last.$rowNo.'"/>'
          .'<sheetViews><sheetView showGridLines="0" workbookViewId="0">'
          .'<pane ySplit="6" topLeftCell="A7" activePane="bottomLeft" state="frozen"/>'
          .'<selection pane="bottomLeft" activeCell="A7" sqref="A7"/>'
          .'</sheetView></sheetViews><sheetFormatPr baseColWidth="8" defaultRowHeight="19"/><cols>');
        foreach($spec['columns'] as $i=>$col){
            $width=max(13,min(65,(int)$col[2]));
            $writeSheet('<col width="'.$width.'" customWidth="1" min="'.($i+1).'" max="'.($i+1).'"/>');
        }
        $writeSheet('</cols><sheetData>');
        $rowHeadings=[
            [1,'RS8 MOTO CORP  /  INVENTORY CONTROL',1,25],
            [2,(string)$spec['title'],2,31],
            [3,(string)$spec['scope'].'   |   '.(string)$spec['period'],3,23],
            [4,'Generated '.date('Y-m-d H:i:s').' (Asia/Manila)  ·  Authorized inventory records',3,23]
        ];
        foreach($rowHeadings as [$r,$label,$style,$height]){
            $writeSheet('<row r="'.$r.'" ht="'.$height.'" customHeight="1">');
            $writeSheet($stringCell('A',$r,$label,$style));
            if($r===1){
                for($c=1;$c<$count;$c++)$writeSheet('<c r="'.rs8_export_excel_column($c).'1" s="1"/>');
            }
            $writeSheet('</row>');
        }
        $writeSheet('<row r="5" ht="12" customHeight="1"/><row r="6" ht="33" customHeight="1">');
        foreach($spec['columns'] as $i=>$col)$writeSheet($stringCell(rs8_export_excel_column($i),6,$col[0],4));
        $writeSheet('</row>');
        $reader=fopen($rowFile,'rb');
        if(!$reader)throw new RuntimeException('Excel row stream is missing.');
        try {if(stream_copy_to_stream($reader,$worksheet)===false)throw new RuntimeException('Excel row stream copy failed.');}
        finally {fclose($reader);}
        // The following elements are in the ISO 29500 CT_Worksheet order.
        $writeSheet('</sheetData><autoFilter ref="A6:'.$last.$rowNo.'"/>'
          .'<mergeCells count="4"><mergeCell ref="A1:'.$last.'1"/><mergeCell ref="A2:'.$last.'2"/>'
          .'<mergeCell ref="A3:'.$last.'3"/><mergeCell ref="A4:'.$last.'4"/></mergeCells>'
          .'<printOptions horizontalCentered="1"/>'
          .'<pageMargins left="0.25" right="0.25" top="0.6" bottom="0.55" header="0.3" footer="0.25"/>'
          .'<pageSetup orientation="landscape" paperSize="9" fitToWidth="1"/>'
          .'<headerFooter><oddFooter>&amp;LRS8 Inventory - Internal warehouse use&amp;RPage &amp;P of &amp;N</oddFooter></headerFooter>'
          .'</worksheet>');
    }catch(Throwable $error){fclose($worksheet);@unlink($rowFile);@unlink($sheetFile);@unlink($archive);throw $error;}
    fclose($worksheet);@unlink($rowFile);
    $parts=__DIR__.'/report_excel_parts_v674';
    $names=[
        '[Content_Types].xml','_rels/.rels','docProps/app.xml','docProps/core.xml',
        'xl/workbook.xml','xl/_rels/workbook.xml.rels','xl/styles.xml','xl/theme/theme1.xml'
    ];
    $fileMap=[];
    try {
        foreach($names as $name){
            $data=@file_get_contents($parts.'/'.$name);
            if($data===false)throw new RuntimeException('Excel workbook template part missing: '.$name);
            $fileMap[$name]=$data;
        }
        $sheetName=$spec['title']==='Physical Stock Movement Ledger'?'Movement Ledger':'Stock Report';
        $wb=(string)$fileMap['xl/workbook.xml'];
        $beforeName='name="RS8 Report"';
        $beforeRange="'RS8 Report'!\$A\$6:\$L\$7";
        $afterRange="'".$sheetName."'!\$A\$6:\$".$last.'$'.$rowNo;
        if(!str_contains($wb,$beforeName)||!str_contains($wb,$beforeRange))
            throw new RuntimeException('Excel workbook template is incompatible.');
        $wb=str_replace([$beforeName,$beforeRange],['name="'.rs8_export_xml($sheetName).'"',$afterRange],$wb);
        $fileMap['xl/workbook.xml']=$wb;
        if(class_exists('ZipArchive')){
            $zip=new ZipArchive();
            if($zip->open($archive,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true)
                throw new RuntimeException('Cannot create Excel ZIP container.');
            foreach($fileMap as $name=>$xml){
                if(!$zip->addFromString($name,$xml))throw new RuntimeException('Excel workbook part write failed.');
                if(method_exists($zip,'setMtimeName'))$zip->setMtimeName($name,time());
            }
            if(!$zip->addFile($sheetFile,'xl/worksheets/sheet1.xml'))throw new RuntimeException('Excel worksheet entry failed.');
            if(method_exists($zip,'setMtimeName'))$zip->setMtimeName('xl/worksheets/sheet1.xml',time());
            if(!$zip->close())throw new RuntimeException('Excel ZIP container could not be finalized.');
        }else{
            rs8_export_portable_zip($archive,$fileMap,$sheetFile);
        }
    }catch(Throwable $error){@unlink($sheetFile);@unlink($archive);throw $error;}
    @unlink($sheetFile);
    $size=filesize($archive);
    if($size===false||$size<100)throw new RuntimeException('Excel report package was not completed.');
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="'.$spec['basename'].'_'.date('Ymd_His').'.xlsx"');
    header('Content-Length: '.$size);
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    readfile($archive);@unlink($archive);exit;
}
