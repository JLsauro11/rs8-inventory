<?php
declare(strict_types=1);

/** RS8 v5.3: unified, validated XLSX imports (opening inventory and product catalog). */
function opening_schema_ready(): bool {
    try {
        $tables=(int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('opening_balances','opening_balance_lines')");
        $row=one("SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='stock_movements' AND COLUMN_NAME='movement_type'");
        return $tables===2 && $row && str_contains((string)$row['COLUMN_TYPE'],"'opening_balance'");
    } catch (Throwable) { return false; }
}

function opening_normalize_name(string $name): string {
    // One canonical Item Description comparison across manual forms and Excel.
    return rs8_name_match_key($name);
}
function opening_sku_for_name(string $name): string {
    return 'OB-'.strtoupper(substr(hash('sha256',opening_normalize_name($name)),0,14));
}
function opening_existing_product_index(?array $catalogRows=null): array {
    $byName=[]; $bySku=[];
    // Reuse the Product Master snapshot already loaded for typo detection.
    $catalogRows??=all('SELECT id,sku,name,unit,is_active FROM products WHERE '.rs8_product_visible_sql('products'));
    foreach($catalogRows as $product) {
        $key=opening_normalize_name($product['name']);
        if (array_key_exists($key,$byName)) $byName[$key]['ambiguous']=true;
        else $byName[$key]=$product;
        $bySku[strtoupper($product['sku'])]=$product;
    }
    return [$byName,$bySku];
}
function opening_map_products(array $rows): array {
    [$names,$skus]=opening_existing_product_index();
    foreach($rows as &$r) {
        $nameKey=opening_normalize_name($r['name']);
        $p=$names[$nameKey]??null;
        if ($p) {
            if (!empty($p['ambiguous'])) throw new RuntimeException('Product Master has duplicate matching descriptions for '.$r['name'].'. Resolve before importing.');
            if (!(int)$p['is_active']) throw new RuntimeException('Archived item in Product Master: '.$r['name'].'. Reactivate it first.');
            $r['product_id']=(int)$p['id'];
            $r['sku']=$p['sku'];
            $r['unit']=$p['unit'];
            $r['existing']=true;
        } else {
            $sku=opening_sku_for_name($r['name']);
            if (isset($skus[$sku])) throw new RuntimeException('Generated SKU conflict for '.$r['name'].'. Create the product manually in Product Master first.');
            $r['product_id']=null;
            $r['sku']=$sku;
            $r['unit']=$r['unit']??'pcs';
            $r['existing']=false;
        }
    }
    unset($r);
    return $rows;
}

function opening_xml(string $raw,string $part): SimpleXMLElement {
    $xml=simplexml_load_string($raw,'SimpleXMLElement',LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    if (!$xml) throw new RuntimeException('Invalid XML inside Excel workbook ('.$part.'). Please download a fresh system template.');
    $xml->registerXPathNamespace('x','http://schemas.openxmlformats.org/spreadsheetml/2006/main');
    return $xml;
}
/**
 * Always register the OpenXML namespace on the EXACT SimpleXML node being queried.
 * Namespace registration on $sheet is NOT inherited by $row, $c or shared-string $si
 * objects. Without this, row/cell xpath() can fail silently, leaving empty headers
 * and producing a false "Wrong Excel headings" error for a correct XLSX file.
 */
function opening_xpath(SimpleXMLElement $node, string $expression): array {
    if (!$node->registerXPathNamespace('x','http://schemas.openxmlformats.org/spreadsheetml/2006/main')) {
        throw new RuntimeException('Excel XML namespace registration failed.');
    }
    $matches=$node->xpath($expression);
    if ($matches===false) {
        throw new RuntimeException('Excel worksheet XML cannot be read ('.$expression.'). Save a new copy as .xlsx and retry.');
    }
    return $matches;
}
/** Accepts real .xlsx packages. Prefers the named Inventory Upload sheet. */
function bulk_read_excel_rows(string $file): array {
    if (!class_exists('ZipArchive') || !function_exists('simplexml_load_string')) {
        throw new RuntimeException('PHP extensions zip and SimpleXML are required. Enable both in Hostinger PHP Configuration.');
    }
    $zip=new ZipArchive();
    if ($zip->open($file)!==true) throw new RuntimeException('Invalid XLSX workbook. Download and use the template supplied by the system.');
    try {
        if ($zip->numFiles>500) throw new RuntimeException('The Excel file has too many internal entries.');
        $total=0;
        for($i=0;$i<$zip->numFiles;$i++) {
            $stat=$zip->statIndex($i);
            $partName=str_replace('\\','/',(string)($stat['name']??''));
            if (preg_match('~^(?:xl/(?:vbaProject\.bin|activeX/|embeddings/|externalLinks/)|customXml/)~i',$partName)) {
                throw new RuntimeException('Macros, external links, or embedded executable/linked components are not permitted in opening stock Excel. Use the official template.');
            }
            $total+=(int)($stat['size']??0);
            if ($total>30*1024*1024) throw new RuntimeException('Excel workbook expands beyond the 30 MB safe processing limit.');
        }
        $bookRaw=$zip->getFromName('xl/workbook.xml');
        $relsRaw=$zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($bookRaw===false || $relsRaw===false) throw new RuntimeException('This XLSX does not have a valid workbook definition.');
        $book=opening_xml($bookRaw,'workbook');
        $sheets=opening_xpath($book,'//x:sheets/x:sheet');
        if (!$sheets) throw new RuntimeException('Workbook has no worksheets.');
        // Templates may have a separate Read Me worksheet; use Inventory Upload when present.
        // Old BWH1 workbooks are still supported by falling back to the first sheet.
        $selectedSheet=$sheets[0];
        foreach($sheets as $candidate) {
            if (strcasecmp(trim((string)$candidate['name']),'Inventory Upload')===0) {
                $selectedSheet=$candidate;
                break;
            }
        }
        $rid=(string)$selectedSheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
        if ($rid==='') throw new RuntimeException('Workbook is missing its worksheet reference.');
        $rels=simplexml_load_string($relsRaw,'SimpleXMLElement',LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if (!$rels) throw new RuntimeException('Invalid Excel worksheet relationships.');
        $target='';
        foreach($rels->children('http://schemas.openxmlformats.org/package/2006/relationships')->Relationship as $rel) {
            if ((string)$rel['Id']===$rid) {
                if ((string)$rel['TargetMode']==='External') throw new RuntimeException('External worksheets are not allowed.');
                $target=(string)$rel['Target']; break;
            }
        }
        // Some SimpleXML versions expose default namespace elements directly.
        if ($target==='') foreach($rels->Relationship as $rel) {
            if ((string)$rel['Id']===$rid) { $target=(string)$rel['Target']; break; }
        }
        $part=ltrim(str_replace('\\','/',$target),'/');
        if ($part!=='' && !str_starts_with($part,'xl/')) $part='xl/'.$part;
        if (!str_starts_with($part,'xl/worksheets/') || str_contains($part,'..')) throw new RuntimeException('Invalid worksheet reference.');
        $sheetRaw=$zip->getFromName($part);
        if ($sheetRaw===false) throw new RuntimeException('The first worksheet cannot be found.');
        $shared=[];
        $sharedRaw=$zip->getFromName('xl/sharedStrings.xml');
        if ($sharedRaw!==false) {
            $sx=opening_xml($sharedRaw,'sharedStrings');
            foreach(opening_xpath($sx,'//x:si') as $si) {
                $parts=opening_xpath($si,'./x:t | ./x:r/x:t');
                $text=''; foreach($parts as $p) $text.=(string)$p;
                $shared[]=$text;
                if(count($shared)>30000) throw new RuntimeException('Workbook has excessive shared strings.');
            }
        }
        $sheet=opening_xml($sheetRaw,'worksheet');
        $sheetRows=[];
        $all=opening_xpath($sheet,'//x:sheetData/x:row');
        if (!$all) throw new RuntimeException('The first worksheet is empty.');
        if (count($all)>5001) throw new RuntimeException('Maximum 5,000 Excel rows including the header. Split large loads by warehouse.');
        foreach($all as $row) {
            $number=(int)$row['r'];
            if ($number<1 || $number>10000) throw new RuntimeException('Invalid row number in XLSX.');
            $values=[];
            foreach(opening_xpath($row,'./x:c') as $c) {
                $ref=(string)$c['r'];
                if (!preg_match('/^([A-Z]+)\d+$/D',$ref,$m)) continue;
                $col=$m[1]; $type=(string)$c['t'];
                if (opening_xpath($c,'./x:f')) throw new RuntimeException('Formulas are not allowed in the upload worksheet ('.$ref.'). Paste values instead.');
                if ($type==='e' || $type==='b') throw new RuntimeException('Invalid Excel value at '.$ref.'.');
                if ($type==='inlineStr') {
                    $text=''; foreach(opening_xpath($c,'./x:is//x:t') as $t) $text.=(string)$t;
                    $value=$text;
                } else {
                    $node=opening_xpath($c,'./x:v');
                    $raw=$node?(string)$node[0]:'';
                    if ($type==='s') {
                        if(!ctype_digit($raw) || !array_key_exists((int)$raw,$shared)) throw new RuntimeException('Invalid Excel shared string at '.$ref.'.');
                        $value=$shared[(int)$raw];
                    } else $value=$raw;
                }
                if (trim($value)!=='') $values[$col]=$value;
            }
            if ($values) $sheetRows[$number]=$values;
        }
        return $sheetRows;
    } finally { $zip->close(); }
}

/**
 * v6.79 official eight-column Product + Starting Stock workbook:
 * A Item Description, B Good, C For Packaging, D Damage, E Reorder,
 * F Beginning Balance, G PCS per Box, H Category (Oils or Parts).
 * Physical stock quantities are ALWAYS individual PCS. Category changes
 * suggest document units later and never change saved stock quantities.
 * A row with all B:F blank updates only catalog metadata of an EXISTING item.
 * The old six/five/three-column formats and two-column packaging list remain
 * readable for archived inventory evidence; new products require a Category.
 */
function opening_parse_excel(string $file, bool $deferDuplicateReview=false): array {
    $sheetRows=bulk_read_excel_rows($file);
    if (!$sheetRows) throw new RuntimeException('No Excel values were read. Save the workbook as .xlsx and retry.');
    $header=$sheetRows[1]??[];
    $eightHeaders=['A'=>'Item Description','B'=>'Quantity - Good','C'=>'Quantity - For Packaging',
        'D'=>'Quantity - Dmg','E'=>'Reorder Level','F'=>'Beginning Balance','G'=>'PCS per Box','H'=>'Category'];
    $official=['A'=>'Item Description','B'=>'Quantity - Good','C'=>'Quantity - Dmg',
        'D'=>'Reorder Level','E'=>'Beginning Balance'];
    $old=['A'=>'Item Description','B'=>'Quantity - Good','C'=>'Quantity - Dmg'];
    $matches=static function(array $cols) use($header): bool {
        foreach($cols as $col=>$label) if(trim((string)($header[$col]??''))!==$label)return false;
        return true;
    };
    $eight=$matches($eightHeaders);
    $six=$matches($official) && in_array(trim((string)($header['F']??'')),['PCS per Box','Qty per Box'],true);
    $five=$matches($official) && trim((string)($header['F']??''))==='';
    $two=trim((string)($header['A']??''))==='Item Description' &&
        in_array(trim((string)($header['B']??'')),['Qty per Box','PCS per Box'],true);
    $legacy=!$eight&&!$six&&!$five&&!$two&&$matches($old);
    if(!$eight&&!$six&&!$five&&!$two&&!$legacy){
        $found=[];
        foreach(['A','B','C','D','E','F','G','H'] as $col)
            $found[]=$col.'='.json_encode(substr(trim((string)($header[$col]??'')),0,60),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        throw new RuntimeException('Excel headings do not match the official eight-column template: '.implode(' | ',$found).'. Download a fresh RS8 template.');
    }
    $allowed=$eight?['A','B','C','D','E','F','G','H']:($six?['A','B','C','D','E','F']:($five?['A','B','C','D','E']:($two?['A','B']:['A','B','C'])));
    foreach($sheetRows as $number=>$values)foreach($values as $col=>$value)
        if(!in_array($col,$allowed,true))throw new RuntimeException('Unexpected value at '.$col.$number.' outside the recognized import format.');

    $rows=[];$errors=[];$seen=[];$goodTotal=0;$packagingTotal=0;$badTotal=0;$beginningTotal=0;$mappedTotal=0;
    foreach($sheetRows as $number=>$cells){
        if($number===1)continue;
        $name=trim(preg_replace('/\s+/u',' ',(string)($cells['A']??''))??(string)($cells['A']??''));
        $stock=$eight?[
            'Good'=>trim((string)($cells['B']??'')),
            'For Packaging'=>trim((string)($cells['C']??'')),
            'Damaged'=>trim((string)($cells['D']??'')),
            'Reorder Level'=>trim((string)($cells['E']??'')),
            'Beginning Balance'=>trim((string)($cells['F']??''))
        ]:[
            'Good'=>trim((string)($cells['B']??'')),
            'Damaged'=>trim((string)($cells['C']??'')),
            'Reorder Level'=>trim((string)($cells['D']??'')),
            'Beginning Balance'=>trim((string)($cells['E']??''))
        ];
        $boxRaw=trim((string)($cells[$two?'B':($eight?'G':'F')]??''));
        $catRaw=trim((string)($eight?($cells['H']??''):''));
        if($name==='' && !array_filter($stock,static fn($v)=>$v!=='') && $boxRaw==='' && $catRaw==='')continue;
        try{$name=rs8_clean_item_description($name);}catch(RuntimeException $e){$errors[]='Row '.$number.': '.$e->getMessage();continue;}
        $key=opening_normalize_name($name);
        // The direct bulk upload verifies exact duplicates side-by-side before
        // posting; other/legacy imports keep their strict duplicate rejection.
        if(isset($seen[$key]) && !$deferDuplicateReview){
            $errors[]='Row '.$number.': duplicate Item Description (row '.$seen[$key].').';continue;
        }
        $seen[$key]??=$number;
        $category=null;
        if($eight){
            $category=strtolower($catRaw);
            if(!in_array($category,['oils','parts'],true)){
                $errors[]='Row '.$number.': Category must be Oils or Parts. Do not leave it blank.';continue;
            }
        }
        $box=null;
        if($two||$six||$eight){
            if(preg_match('/^[1-9][0-9]{0,4}\.0+$/D',$boxRaw))$boxRaw=explode('.',$boxRaw)[0];
            if($boxRaw!==''){
                if(!preg_match('/^[1-9][0-9]{0,4}$/D',$boxRaw)){
                    $errors[]='Row '.$number.': PCS per Box must be a whole number from 1 to 99999, without commas.';continue;
                }
                $box=(int)$boxRaw;
            }
        }
        $emptyStock=$eight ? count(array_filter($stock,static fn($v)=>$v!==''))===0 :
            (($six||$five)&&count(array_filter($stock,static fn($v)=>$v!==''))===0);
        $metadataOnly=$two || (($six||$eight) && $emptyStock);
        if($metadataOnly){
            if(!$eight && $box===null){$errors[]='Row '.$number.': PCS per Box is required for packaging-only legacy rows.';continue;}
            if($box!==null)$mappedTotal++;
            $rows[]=['excel_row'=>$number,'name'=>$name,'good'=>0,'for_packaging'=>0,'damaged'=>0,
                'reorder_level'=>null,'beginning_balance'=>0,'pcs_per_box'=>$box,
                'category'=>$category,'packaging_only'=>true];
            continue;
        }
        $raw=['Good'=>$stock['Good'],'Damaged'=>$stock['Damaged']];
        if($eight)$raw['For Packaging']=$stock['For Packaging'];
        if($eight||$six||$five){$raw['Reorder Level']=$stock['Reorder Level'];$raw['Beginning Balance']=$stock['Beginning Balance'];}
        $nums=[];
        foreach($raw as $label=>$value){
            if(preg_match('/^\d+\.0+$/D',$value))$value=explode('.',$value)[0];
            if($value===''||!preg_match('/^\d{1,9}$/D',$value))
                $errors[]='Row '.$number.': '.$label.' must be an integer 0-999999999 (no blanks, negatives, commas or formulas).';
            else $nums[$label]=(int)$value;
        }
        if(count($nums)!==count($raw))continue;
        $packaging=$nums['For Packaging']??0;
        $begin=$nums['Good']+$packaging+$nums['Damaged'];
        if(($eight||$six||$five)&&$nums['Beginning Balance']!==$begin){
            $errors[]='Row '.$number.': Beginning Balance must equal Good + For Packaging + Damage ('.$nums['Good'].' + '.$packaging.' + '.$nums['Damaged'].' = '.$begin.'). Do not count Beginning Balance twice.';continue;
        }
        if($begin>999999999){$errors[]='Row '.$number.': combined beginning balance exceeds 999999999.';continue;}
        $goodTotal+=$nums['Good'];$packagingTotal+=$packaging;$badTotal+=$nums['Damaged'];$beginningTotal+=$begin;
        if($box!==null)$mappedTotal++;
        $rows[]=['excel_row'=>$number,'name'=>$name,'good'=>$nums['Good'],
            'for_packaging'=>$packaging,'damaged'=>$nums['Damaged'],
            'reorder_level'=>($eight||$six||$five)?$nums['Reorder Level']:null,
            'beginning_balance'=>$begin,'pcs_per_box'=>$box,'category'=>$category,'packaging_only'=>false];
    }
    if(!$rows&&!$errors)throw new RuntimeException('No inventory rows. Complete the official eight-column workbook.');
    if(count($errors)>100)$errors=array_merge(array_slice($errors,0,100),['Additional errors omitted.']);
    return ['rows'=>$rows,'errors'=>$errors,'total_good'=>$goodTotal,'total_for_packaging'=>$packagingTotal,
        'total_damaged'=>$badTotal,'total_beginning'=>$beginningTotal,'packaging_count'=>$mappedTotal,
        'format'=>$eight?'eight_column':($six?'six_column':($five?'five_column':($two?'packaging_only_2col':'legacy_bwh1')))];
}

/** Product-only format has its own columns; it never posts inventory. */
function catalog_parse_excel(string $file): array {
    $sheetRows=bulk_read_excel_rows($file);
    $head=$sheetRows[1]??[];
    // Original BWH1 file can also be used to REGISTER products, but its Good/Damaged
    // columns are informational here. Stock must be posted later in Current Stocks.
    if (trim((string)($head['A']??''))==='Item Description'
        && trim((string)($head['B']??''))==='Quantity - Good'
        && trim((string)($head['C']??''))==='Quantity - Dmg') {
        $legacy=opening_parse_excel($file);
        $mapped=opening_map_products($legacy['rows']);
        $productRows=[];
        foreach($mapped as $r) {
            $productRows[]=['excel_row'=>$r['excel_row'],'sku'=>$r['sku'],'name'=>$r['name'],
                'unit'=>$r['unit'],'reorder_level'=>5,'existing'=>$r['existing'],
                'product_id'=>$r['product_id'],'reference_good'=>$r['good'],'reference_damaged'=>$r['damaged']];
        }
        return ['rows'=>$productRows,'errors'=>$legacy['errors'],
                'total_good'=>$legacy['total_good'],'total_damaged'=>$legacy['total_damaged'],
                'format'=>'legacy'];
    }
    $expected=['A'=>'SKU','B'=>'Item Description','C'=>'UOM','D'=>'Reorder Level'];
    foreach($expected as $col=>$label) {
        if (trim((string)($head[$col]??''))!==$label) {
            throw new RuntimeException('Wrong product template header '.$col.'1. Expected "'.$label.'". Use RS8 Product Master template.');
        }
    }
    foreach($sheetRows as $number=>$r) {
        foreach($r as $col=>$v) if (!in_array($col,['A','B','C','D'],true)) {
            throw new RuntimeException('Unexpected data in '.$col.$number.'. Product template accepts only 4 columns.');
        }
    }
    $out=[]; $errors=[]; $seenSku=[]; $seenName=[];
    foreach($sheetRows as $number=>$r) {
        if ($number===1) continue;
        $sku=strtoupper(trim((string)($r['A']??'')));
        $name=trim(preg_replace('/\s+/u',' ',(string)($r['B']??''))??(string)($r['B']??''));
        $unit=trim((string)($r['C']??''));
        $reorder=trim((string)($r['D']??''));
        if ($sku==='' && $name==='' && $unit==='' && $reorder==='') continue;
        if (!preg_match('/^[A-Z0-9._-]{1,80}$/D',$sku)) $errors[]='Row '.$number.': SKU is required (1-80 letters/numbers/dot/underscore/hyphen, no spaces).';
        if ($name==='' || strlen($name)>240 || preg_match('/[\x00-\x1F\x7F]/',$name)) $errors[]='Row '.$number.': Item Description is required (max 240 bytes).';
        if (!preg_match('~^[\pL\pN ._/-]{1,24}$~u',$unit)) $errors[]='Row '.$number.': Invalid UOM (1-24 letters/numbers/space/dot/slash/hyphen).';
        if (!preg_match('/^\d{1,9}$/D',$reorder)) $errors[]='Row '.$number.': Reorder Level is required (0-999999999).';
        $key=opening_normalize_name($name);
        if ($sku!=='' && isset($seenSku[$sku])) $errors[]='Row '.$number.': Duplicate SKU; see row '.$seenSku[$sku].'.';
        if ($key!=='' && isset($seenName[$key])) $errors[]='Row '.$number.': Duplicate item description; see row '.$seenName[$key].'.';
        if ($sku!=='') $seenSku[$sku]=$number;
        if ($key!=='') $seenName[$key]=$number;
        if (strlen($sku)>80 || strlen($name)>240 || strlen($unit)>24 || !preg_match('/^\d{1,9}$/D',$reorder)) continue;
        if (!preg_match('/^[A-Z0-9._-]{1,80}$/D',$sku) || $name==='' || !preg_match('~^[\pL\pN ._/-]{1,24}$~u',$unit)) continue;
        $out[]=['excel_row'=>$number,'sku'=>$sku,'name'=>$name,'unit'=>$unit,'reorder_level'=>(int)$reorder];
    }
    if (!$out && !$errors) throw new RuntimeException('Product Master Excel has no item rows.');
    if (count($errors)>100) $errors=array_merge(array_slice($errors,0,100),['Additional errors omitted.']);
    return ['rows'=>$out,'errors'=>$errors,'total_good'=>0,'total_damaged'=>0,'format'=>'catalog'];
}

/** Matched existing SKUs are skipped, never silently overwritten. */
function catalog_map_products(array $rows): array {
    [$names,$skus]=opening_existing_product_index();
    foreach($rows as &$r) {
        $sku=strtoupper($r['sku']);
        $key=opening_normalize_name($r['name']);
        $existing=$skus[$sku]??null;
        $matchName=$names[$key]??null;
        if ($existing) {
            if (!(int)$existing['is_active']) throw new RuntimeException('Archived SKU '.$sku.'. Reactivate before importing.');
            if (opening_normalize_name($existing['name'])!==$key || opening_normalize_name($existing['unit'])!==opening_normalize_name($r['unit'])) {
                throw new RuntimeException('SKU '.$sku.' exists with a different description or UOM. Edit Product Master or correct Excel before importing.');
            }
            $r['existing']=true;
            $r['product_id']=(int)$existing['id'];
            // Existing reorder levels are kept. Bulk upload never changes live master records.
        } else {
            if ($matchName) throw new RuntimeException('Description "'.$r['name'].'" exists under another SKU ('.$matchName['sku'].'). Correct Excel before importing.');
            $r['existing']=false;
            $r['product_id']=null;
        }
    }
    unset($r);
    return $rows;
}

function bulk_schema_ready(): bool {
    if (!opening_schema_ready()) return false;
    try {
        return (int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('product_bulk_imports','product_bulk_import_lines')")===2;
    } catch(Throwable) { return false; }
}

function opening_warehouse_has_activity(int $locationId): bool {
    if ((int)scalar('SELECT COUNT(*) FROM opening_balances WHERE location_id=?',[$locationId])>0) return true;
    if ((int)scalar('SELECT COUNT(*) FROM stock_movements m JOIN bins b ON b.id=m.bin_id WHERE b.location_id=?',[$locationId])>0) return true;
    if ((int)scalar('SELECT COUNT(*) FROM stock_balances s JOIN bins b ON b.id=s.bin_id WHERE b.location_id=? AND s.qty<>0',[$locationId])>0) return true;
    if ((int)scalar("SELECT COUNT(*) FROM outbounds WHERE location_id=? AND status IN ('approved','picking','checked')",[$locationId])>0) return true;
    return false;
}
function opening_active_bins(int $locationId,string $type): array {
    return all('SELECT id,code,name FROM bins WHERE location_id=? AND type=? AND is_active=1 ORDER BY CASE WHEN code=? THEN 0 ELSE 1 END,code',[$locationId,$type,$type==='available'?'MAIN':'DAMAGED']);
}
function opening_preview_clear(): void {
    $old=$_SESSION['opening_preview']['stored_file']??null;
    if (is_string($old) && preg_match('/^opening-preview-[a-f0-9]{32}\.xlsx$/D',$old)) {
        @unlink(dirname(__DIR__).'/storage/opening_imports/'.$old);
    }
    unset($_SESSION['opening_preview']);
}

/** Remove abandoned previews; never remove the permanent opening-*.xlsx proof files. */
function opening_prune_old_previews(): void {
    $dir=dirname(__DIR__).'/storage/opening_imports';
    foreach (glob($dir.'/opening-preview-*.xlsx') ?: [] as $file) {
        if (!is_file($file) || !preg_match('/^opening-preview-[a-f0-9]{32}\.xlsx$/D',basename($file))) continue;
        if ((int)filemtime($file)<time()-7200) @unlink($file);
    }
}
