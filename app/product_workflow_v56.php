<?php
declare(strict_types=1);
/**
 * v5.6 - A product and its verified first warehouse count are registered in one
 * operation. Every quantity still enters the immutable opening-balance ledger.
 */
function rs8_new_sku(): string {
    for ($attempt=0; $attempt<12; $attempt++) {
        $sku='RS8-'.strtoupper(bin2hex(random_bytes(7)));
        if (!one('SELECT id FROM products WHERE sku=?',[$sku])) return $sku;
    }
    throw new RuntimeException('Could not allocate a unique product code. Please retry.');
}
function rs8_product_mutex(callable $callback): mixed {
    // Serialize create/import by normalized description across ALL warehouses.
    // Product SKU has its own database UNIQUE constraint as a second safeguard.
    $lock='rs8_inventory_product_catalog_v56';
    if ((int)scalar('SELECT GET_LOCK(?,15)',[$lock])!==1) {
        throw new RuntimeException('Another product import is running. Please retry in a few seconds.');
    }
    try { return $callback(); }
    finally { scalar('SELECT RELEASE_LOCK(?)',[$lock]); }
}
function rs8_check_catalog_name(string $name, int $except=0): void {
    $name=rs8_clean_item_description($name);
    $conflict=rs8_name_conflict($name, rs8_catalog_name_candidates(), $except);
    if ($conflict) throw new RuntimeException(rs8_conflict_message($conflict, $name));
}
function rs8_initial_bins(int $location): array {
    $good=opening_active_bins($location,'available');
    $bad=opening_active_bins($location,'damaged');
    if (!$good || !$bad) throw new RuntimeException('The chosen warehouse must have active MAIN/available and DAMAGED storage bins. Configure Warehouses & Bins first.');
    return [(int)$good[0]['id'],(int)$bad[0]['id']];
}
function rs8_required_ref(int $warehouse): string {
    // Each import creates its own unique audited document/reference. The date
    // below is the IMPORT date, not a claim about when physical counting took place.
    $location=one('SELECT code FROM locations WHERE id=?',[$warehouse]);
    if (!$location) throw new RuntimeException('Choose a valid warehouse for the first physical inventory.');
    $map=['BULACAN_WH1'=>'BWH1','BULACAN_WH2'=>'BWH2',
      'CALOOCAN_WH1'=>'CWH1','CALOOCAN_WH2'=>'CWH2','WAREHOUSE_OPC'=>'OPC'];
    $code=(string)$location['code'];
    $prefix=$map[$code]??strtoupper(preg_replace('/[^A-Z0-9]/','',$code));
    if($prefix==='') $prefix='WH'.$warehouse;
    return substr($prefix,0,20).'-IMPORT-'.date('Ymd').'-'.strtoupper(bin2hex(random_bytes(4)));
}

/** Existing Product mode: post a first warehouse count against the existing
 * identity. The caller uses the normal authenticated inventory POST write
 * lock. Never create, rename or update a Product Master row here. */
function rs8_post_existing_warehouse_opening_from_post(): array {
    require_role('admin');
    if(!initial_stock_schema_ready() || !rs8_opening_item_dates_schema_ready())
        throw new RuntimeException('Complete the required Beginning Balance database upgrades through v7.43.');
    rs8_require_catalog_name_schema();
    $pid=valid_id($_POST['existing_product_id']??null);
    $warehouse=scoped_location_from_post();
    if(!in_visible_location($warehouse))
        throw new RuntimeException('The selected warehouse is outside your current location filter. Select All location or the correct warehouse and retry.');
    $documentDate=rs8_opening_document_date($_POST['document_date']??null);
    $good=count_qty($_POST['good']??'',true);
    $packaging=count_qty($_POST['for_packaging']??'0',true);
    $damaged=count_qty($_POST['damaged']??'',true);
    if($good+$packaging+$damaged>999999999)
        throw new RuntimeException('Combined beginning stock exceeds the allowed maximum.');
    $notes=opt('opening_notes',500);
    if(($_POST['confirmed']??'')!=='yes')
        throw new RuntimeException('Confirm the selected item, warehouse, date and physical stock quantities before saving.');
    return rs8_product_mutex(function()use($pid,$warehouse,$documentDate,$good,$packaging,$damaged,$notes){
        return tx(function()use($pid,$warehouse,$documentDate,$good,$packaging,$damaged,$notes){
            // Same lock order as bulk opening import: warehouse, product, bins.
            $location=one('SELECT id FROM locations WHERE id=? AND is_active=1 FOR UPDATE',[$warehouse]);
            if(!$location || !approved_warehouse_id($warehouse))
                throw new RuntimeException('The selected warehouse is no longer available.');
            $product=one('SELECT p.id,p.sku,p.name,p.unit,p.is_active FROM products p WHERE p.id=? AND '.rs8_product_visible_sql('p').' FOR UPDATE',[$pid]);
            if(!$product || !(int)$product['is_active'])
                throw new RuntimeException('Select an active existing product. Archived or removed products cannot be initialized.');
            if((string)$product['unit']!=='pcs')
                throw new RuntimeException('This product has a legacy non-PCS unit. Reconcile its unit before posting Beginning Balance.');
            if(isset(rs8_products_with_stock_activity([$pid],$warehouse)[$pid]))
                throw new RuntimeException('Beginning Balance or stock activity already exists for this product in the selected warehouse. Choose a different warehouse, or use Receiving or Audit & Count.');
            [$goodBin,$badBin]=rs8_initial_bins($warehouse);
            $ref=rs8_required_ref($warehouse);
            // The shared posting routine rechecks warehouse/product activity,
            // bin ownership, zero-count history and all quantities under lock.
            $openingId=stock_post_opening_batch($warehouse,$goodBin,$badBin,$ref,
                'Existing Product / first warehouse count; '.$notes,
                [['excel_row'=>0,'product_id'=>$pid,'sku'=>$product['sku'],'good'=>$good,'for_packaging'=>$packaging,'damaged'=>$damaged]],
                'Existing product manual entry','',hash('sha256','existing-single|'.$warehouse.'|'.$pid.'|'.$documentDate.'|'.$ref),$documentDate);
            return ['product_id'=>$pid,'name'=>(string)$product['name'],'opening_id'=>$openingId];
        });
    });
}

function rs8_batch_errors(array $errors): never {
    $count=count($errors);
    $shown=array_slice($errors,0,7);
    throw new RuntimeException('Excel rejected: '.$count.' validation error(s). No products or stocks were saved. '.implode(' | ',$shown).($count>7?' | More errors exist; correct the Excel and retry.':''));
}
/** Validate the original BWH1 sheet, including matching and re-upload protection. */
function rs8_validate_bwh1_rows(array $parsed,int $warehouse,array $reviewDecisions=[]): array {
    if (!empty($parsed['errors'])) rs8_batch_errors($parsed['errors']);
    $catalog=all('SELECT id,sku,name,unit,is_active,pcs_per_box,category FROM products WHERE '.rs8_product_visible_sql('products'));
    [$names]=opening_existing_product_index($catalog);
    $catalogBuckets=[];
    foreach($catalog as $entry) $catalogBuckets[rs8_name_bucket((string)$entry['name'])][]=$entry;
    $rows=[]; $errors=[]; $seenRows=[]; $matchedProductIds=[];
    foreach($parsed['rows'] as $r) {
        $reviewChoice=$reviewDecisions[(int)$r['excel_row']]??null;
        if($reviewChoice==='skip')continue; // Explicit Admin choice; recorded in import audit.
        if (in_array(strtoupper(trim((string)$r['name'])),['TOTAL','GRAND TOTAL','SUBTOTAL','SUB-TOTAL'],true)) {
            $errors[]='Row '.$r['excel_row'].': a summary/total row is not a valid product.';
            continue;
        }
        try {$r['name']=rs8_clean_item_description((string)$r['name']);}
        catch(RuntimeException $e){$errors[]='Row '.$r['excel_row'].': '.$e->getMessage();continue;}
        $key=rs8_name_match_key($r['name']);
        $existing=$names[$key]??null;
        // Excel names are the ONLY matching key; ambiguous or typo-matched names
        // are rejected, NEVER silently matched to a SKU/another variant.
        $bucket=rs8_name_bucket($r['name']);
        foreach($seenRows[$bucket]??[] as $seen) {
            if(rs8_names_look_alike($r['name'],$seen['name'])){
                if(in_array($reviewChoice,['distinct','rename'],true) && $key!==rs8_name_match_key($seen['name']))continue;
                $errors[]='Row '.$r['excel_row'].': Item Description "'.$r['name'].'" may duplicate row '.$seen['excel_row'].' ("'.$seen['name'].'"). Use Validate & Review to confirm a distinct product or skip the row.';
                break;
            }
        }
        $seenRows[$bucket][]=['name'=>$r['name'],'excel_row'=>$r['excel_row']];
        if(!$existing) {
            $conflict=rs8_name_conflict($r['name'],$catalogBuckets[$bucket]??[]);
            if($conflict && !($conflict['type']==='possible_duplicate' && $reviewChoice==='distinct')){
                $errors[]='Row '.$r['excel_row'].': '.rs8_conflict_message($conflict,$r['name']);continue;
            }
        }
        if ($existing && !empty($existing['ambiguous'])) {
            $errors[]='Row '.$r['excel_row'].': multiple existing products match this description.';
            continue;
        }
        if ($existing && !(int)$existing['is_active']) {
            $errors[]='Row '.$r['excel_row'].': product is Archived. Reactivate it first.';
            continue;
        }
        if (!empty($r['packaging_only']) && !$existing) {
            $errors[]='Row '.$r['excel_row'].': packaging-only update needs an existing Product Master description. Create the product separately before setting its BOX mapping.';
            continue;
        }
        if (!$existing && ($r['category']??null)===null) {
            $errors[]='Row '.$r['excel_row'].': a new product must have Category Oils or Parts in the official eight-column workbook.';
            continue;
        }
        if ($existing && ($r['category']??null)!==null && !empty($existing['category']) && $existing['category']!==$r['category']) {
            $errors[]='Row '.$r['excel_row'].': Category differs from Product Master. Edit the product manually before importing a conflicting Category.';
            continue;
        }
        if ($existing && ($r['pcs_per_box']??null)!==null && $existing['pcs_per_box']!==null
            && (int)$existing['pcs_per_box']!==(int)$r['pcs_per_box']) {
            $errors[]='Row '.$r['excel_row'].' ('.$r['name'].'): uploaded PCS per Box '.$r['pcs_per_box'].' conflicts with saved '.(int)$existing['pcs_per_box'].'. Review and correct it in Edit Product; no automatic overwrite.';
            continue;
        }
        if ($existing && empty($r['packaging_only'])) $matchedProductIds[(int)$existing['id']]=(int)$existing['id'];
        $r['existing']=$existing!==null;
        $r['product_id']=$existing?(int)$existing['id']:null;
        $r['sku']=$existing['sku']??null;
        $rows[]=$r;
    }
    // One indexed check per source table / chunk instead of 7-8 per row.
    if ($matchedProductIds) {
        $alreadyUsed=rs8_products_with_stock_activity(array_values($matchedProductIds),$warehouse);
        foreach ($rows as $r) {
            if (empty($r['packaging_only']) && $r['product_id']!==null && isset($alreadyUsed[(int)$r['product_id']])) {
                $errors[]='Row '.$r['excel_row'].' ('.$r['name'].'): beginning inventory has already been recorded or stock activity exists in this warehouse. Do not upload it again; use Receiving or Audit & Count.';
            }
        }
    }
    if ($errors) rs8_batch_errors($errors);
    if (!$rows) throw new RuntimeException('The Excel workbook contains no importable products.');
    return $rows;
}
/** POST: one-click validated XLSX import; transaction is fully atomic. */
function action_product_bulk_direct(): never {
    require_role('admin');
    rs8_require_catalog_name_schema();
    rs8_require_packaging(); // v6.11 product PCS-per-box column must exist.
    if(!rs8_product_category_schema_ready())throw new RuntimeException('Run the v6.79 Product Category / Starting Stock database upgrade before importing the eight-column workbook.');
    if (!initial_stock_schema_ready() || !product_delete_schema_ready()) {
        throw new RuntimeException('Run database upgrades v5.2, v5.3, v5.4 and v5.5 before using combined imports.');
    }
    // Warehouse is required only if this workbook contains physical-stock rows.
    // Packaging mappings belong to the product, not to a single warehouse.
    $warehouse=0;
    $reference='';$documentDate=null;
    $defaultUnit='pcs'; // All uploaded stock quantities are PCS.
    if (!preg_match('~^[\pL\pN ._/-]{1,24}$~u',$defaultUnit)) throw new RuntimeException('Stock unit must be PCS.');
    $reorder=count_qty($_POST['reorder_level']??'0',true);
    $notes=opt('opening_notes',500);
    if (($_POST['confirmed']??'')!=='yes') throw new RuntimeException('Please confirm that you verified the warehouse and physical PCS count.');
    $f=$_FILES['inventory_file']??null;
    if (!$f || !isset($f['error']) || is_array($f['error']) || $f['error']!==UPLOAD_ERR_OK || !is_uploaded_file((string)($f['tmp_name']??''))) {
        throw new RuntimeException('Choose an RS8 eight-column stock workbook or two-column packaging mapping .xlsx file. Check PHP upload size limits.');
    }
    if ((int)$f['size']<1 || (int)$f['size']>5242880 || strtolower(pathinfo((string)$f['name'],PATHINFO_EXTENSION))!=='xlsx') {
        throw new RuntimeException('Only real .xlsx workbooks up to 5 MB are supported.');
    }
    $importStarted=microtime(true);
    $parsed=opening_parse_excel((string)$f['tmp_name'], true);
    $hasStockRows=(bool)array_filter($parsed['rows'],static fn($r)=>empty($r['packaging_only']));
    $parseSeconds=microtime(true)-$importStarted;
    if (!empty($parsed['errors'])) rs8_batch_errors($parsed['errors']);
    if ($hasStockRows) {
        $documentDate=rs8_opening_document_date($_POST['document_date']??null);
        $warehouse=scoped_location_from_post();
        $reference=rs8_required_ref($warehouse);
    }
    $dir=rs8_private_storage_dir('product_imports');
    $stockDir=$hasStockRows?rs8_private_storage_dir('opening_imports'):dirname(__DIR__).'/storage/opening_imports';
    $name=substr(preg_replace('/[\x00-\x1F\x7F]/','',basename((string)$f['name']))??'Inventory.xlsx',0,240);
    // Extra safeguard for clearly named physical-count workbooks.
    // An official blank template has no warehouse marker and is valid anywhere.
    if ($hasStockRows && preg_match('/(?:^|[^a-z0-9])(BWH[12]|CWH[12])(?:[^a-z0-9]|$)/i',$name,$marker)) {
        $codes=['BWH1'=>'BULACAN_WH1','BWH2'=>'BULACAN_WH2','CWH1'=>'CALOOCAN_WH1','CWH2'=>'CALOOCAN_WH2'];
        $selected=one('SELECT code FROM locations WHERE id=?',[$warehouse]);
        if (!$selected || $selected['code']!==$codes[strtoupper($marker[1])]) {
            throw new RuntimeException('Excel filename indicates '.$marker[1].' but you selected a different warehouse. Choose the correct location before importing.');
        }
    }

    $fileName='products-'.bin2hex(random_bytes(16)).'.xlsx';
    $stockFileName='opening-'.bin2hex(random_bytes(16)).'.xlsx';
    $path=$dir.'/'.$fileName; $stockPath=$stockDir.'/'.$stockFileName;
    if (!move_uploaded_file((string)$f['tmp_name'],$path)) throw new RuntimeException('Unable to store uploaded XLSX; check storage/product_imports permissions.');
    if ($hasStockRows && !copy($path,$stockPath)) { @unlink($path);throw new RuntimeException('Unable to archive the beginning stock evidence.'); }
    $sha=hash_file('sha256',$path);
    try {
        [$batchId,$openId,$created,$matched,$mapped,$acceptedTotals]=rs8_product_mutex(function()use($parsed,$warehouse,$reference,$defaultUnit,$reorder,$notes,$name,$fileName,$stockFileName,$sha,$hasStockRows,$documentDate){
            return tx(function()use($parsed,$warehouse,$reference,$defaultUnit,$reorder,$notes,$name,$fileName,$stockFileName,$sha,$hasStockRows,$documentDate){
                if ($hasStockRows) {
                    $locationRow=one('SELECT id FROM locations WHERE id=? AND is_active=1 FOR UPDATE',[$warehouse]);
                    if (!$locationRow) throw new RuntimeException('Selected warehouse is no longer active.');
                }
                $reviewDecisions=rs8_import_review_approved($parsed,$warehouse,$sha);
                $reviewedParsed=rs8_import_review_apply_renames($parsed,$reviewDecisions,$_POST['review_names']??[]);
                $validated=rs8_validate_bwh1_rows($reviewedParsed,$warehouse,$reviewDecisions);
                $skippedRows=[];
                foreach($reviewDecisions as $reviewRow=>$choice)if($choice==='skip')$skippedRows[]=(int)$reviewRow;
                $acceptedTotals=['good'=>0,'for_packaging'=>0,'damaged'=>0,'skipped'=>count($skippedRows)];
                foreach($validated as $row)if(empty($row['packaging_only'])){
                    $acceptedTotals['good']+=(int)$row['good'];
                    $acceptedTotals['for_packaging']+=(int)($row['for_packaging']??0);
                    $acceptedTotals['damaged']+=(int)$row['damaged'];
                }
                [$goodBin,$badBin]=$hasStockRows?rs8_initial_bins($warehouse):[0,0];
                $created=0;$matched=0;$mapped=0;
                q('INSERT INTO product_bulk_imports(source_filename,stored_file,source_sha256,row_count,created_count,matched_count,created_by) VALUES (?,?,?,?,?,?,?)',[
                    $name,$fileName,$sha,count($validated),0,0,u_id()]);
                $batch=(int)db()->lastInsertId();$doc=docno('PBULK',$batch);
                q('UPDATE product_bulk_imports SET doc_no=? WHERE id=?',[$doc,$batch]);
                $openRows=[];$importLines=[];
                foreach($validated as $item) {
                    $pid=$item['product_id'];
                    $sku=$item['sku'];$unit=$defaultUnit;
                    // Stock rows may update reorder level; packaging-only rows never do.
                    $itemReorder=$item['reorder_level']===null?$reorder:(int)$item['reorder_level'];
                    $box=$item['pcs_per_box']??null;
                    if ($pid===null) {
                        // All rows and existing catalog names were validated together
                        // inside this locked transaction; the UNIQUE hash index is a
                        // second safeguard against concurrent or external writes.
                        $sku=rs8_new_sku();
                        if(!empty($item['packaging_only'])) throw new RuntimeException('Packaging-only row cannot create a new product.');
                        q('INSERT INTO products(sku,name,name_identity,unit,reorder_level,pcs_per_box,category) VALUES (?,?,?,?,?,?,?)',[$sku,$item['name'],rs8_name_identity($item['name']),$unit,$itemReorder,$box,$item['category']]);
                        if ($box!==null) $mapped++;
                        $pid=(int)db()->lastInsertId();$created++;
                        audit_event('product_created','product',$pid,$item['name'].' imported from '.$doc);
                    } else {
                        $existing=one('SELECT sku,unit,reorder_level,pcs_per_box,category FROM products WHERE id=? FOR UPDATE',[$pid]);
                        if (!$existing) throw new RuntimeException('A matched product changed during upload; please retry.');
                        $sku=$existing['sku'];$unit=$existing['unit'];$matched++;
                        if(($item['category']??null)!==null && empty($existing['category'])){
                            q('UPDATE products SET category=? WHERE id=? AND category IS NULL',[$item['category'],$pid]);
                            audit_event('product_category_updated','product',$pid,'Eight-column Excel '.$doc.' assigned '.ucfirst($item['category']).' after exact item matching');
                        }
                        if ($box!==null) {
                            if ($existing['pcs_per_box']!==null && (int)$existing['pcs_per_box']!==(int)$box) {
                                throw new RuntimeException('Row '.$item['excel_row'].': PCS per Box changed during import. Edit the product manually.');
                            }
                            if ($existing['pcs_per_box']===null) {
                                q('UPDATE products SET pcs_per_box=? WHERE id=? AND pcs_per_box IS NULL',[$box,$pid]);
                                audit_event('packaging_mapping_updated','product',$pid,'Excel '.$doc.' set PCS per Box to '.$box);
                                $mapped++;
                            }
                        }
                        if (empty($item['packaging_only']) && $item['reorder_level']!==null && (int)$existing['reorder_level']!==$itemReorder) {
                            // Product-wide threshold, not a warehouse-specific setting.
                            q('UPDATE products SET reorder_level=? WHERE id=?',[$itemReorder,$pid]);
                            audit_event('product_reorder_updated','product',$pid,
                                'Excel '.$doc.' changed reorder '.$existing['reorder_level'].' to '.$itemReorder);
                        }
                    }
                    $importLines[]=[$batch,$pid,(int)$item['excel_row'],$item['existing']?1:0,$sku,$item['name'],$unit];
                    if(empty($item['packaging_only'])) $openRows[]=['excel_row'=>(int)$item['excel_row'],'product_id'=>(int)$pid,'good'=>(int)$item['good'],'for_packaging'=>(int)($item['for_packaging']??0),'damaged'=>(int)$item['damaged'],'sku'=>$sku];
                }
                // Audit import lines are independent of stock movement line IDs.
                // 100-row prepared inserts drastically reduce network round trips
                // while preserving every original Excel row and its product link.
                foreach(array_chunk($importLines,100) as $group) {
                    $values=[]; $marks=[];
                    foreach($group as $line) {
                        $marks[]='(?,?,?,?,?,?,?)';
                        array_push($values,...$line);
                    }
                    q('INSERT INTO product_bulk_import_lines(import_id,product_id,excel_row,was_existing,sku_snapshot,name_snapshot,unit_snapshot) VALUES '.implode(',',$marks),$values);
                }
                $open=$openRows?stock_post_opening_batch($warehouse,$goodBin,$badBin,$reference,
                    'Created via Manage Products Bulk Upload '.$doc.'; '.$notes,
                    $openRows,$name,$stockFileName,$sha,$documentDate):0;
                q('UPDATE product_bulk_imports SET created_count=?,matched_count=? WHERE id=?',[$created,$matched,$batch]);
                audit_event('product_bulk_imported','product_bulk_import',$batch,
                    $doc.' / opening '.($open?docno('OPEN',$open):'none (packaging only)').' / created '.$created.' / matched '.$matched.' / packaging mapped '.$mapped.' / duplicate review skipped rows '.count($skippedRows));
                // Audit *every* reviewed choice, not just the first 800 bytes of
                // a long error or decision list. Each entry stays within the
                // existing activity_log.details length limit.
                foreach($validated as $reviewedRow)if(isset($reviewedRow['original_excel_name'])) {
                    audit_event('product_import_distinct_name','product_bulk_import',$batch,
                        $doc.' / Excel row '.$reviewedRow['excel_row'].' original: '.$reviewedRow['original_excel_name'].' / verified distinct: '.$reviewedRow['name']);
                }
                foreach(array_chunk($reviewDecisions,35,true) as $reviewChunk){
                    $labels=[];
                    foreach($reviewChunk as $excelRow=>$choice)$labels[]=$excelRow.':'.$choice;
                    audit_event('product_import_review','product_bulk_import',$batch,$doc.' / Excel row choices '.implode(', ',$labels));
                }
                return [$batch,$open,$created,$matched,$mapped,$acceptedTotals];
            });
        });
    } catch(Throwable $e) {
        @unlink($path);@unlink($stockPath);
        throw $e;
    }
    // Non-sensitive timing diagnostics, useful when Hostinger has slow storage
    // or MySQL latency. No product names, file names or quantities are logged.
    $totalSeconds=microtime(true)-$importStarted;
    if ($totalSeconds>2.0) {
        error_log(sprintf('RS8 Excel import timing: rows=%d parse_ms=%d process_ms=%d total_ms=%d',
            count($parsed['rows']),(int)round($parseSeconds*1000),
            (int)round(($totalSeconds-$parseSeconds)*1000),(int)round($totalSeconds*1000)));
    }
    $message=$hasStockRows
        ?'Import complete: '.$created.' new + '.$matched.' existing products; '.$acceptedTotals['good'].' Good, '.$acceptedTotals['for_packaging'].' For Packaging and '.$acceptedTotals['damaged'].' Damage starting PCS posted. Skipped duplicate rows: '.$acceptedTotals['skipped'].'. Packaging mappings newly set: '.$mapped.'.'
        :'Product metadata import complete: '.$matched.' existing products matched; '.$acceptedTotals['skipped'].' duplicate rows skipped; '.$mapped.' PCS per Box mappings newly set. Category updates for previously unassigned items were audited. No stock or reorder levels were changed.';
    flash('success',$message);
    $params=['imported'=>$batchId];
    if($openId>0) $params['opening_id']=$openId;
    $destination=url('products',$params);
    // Send success only AFTER the locked transaction and all stock posting
    // have completed. The browser navigates only on this positive ACK.
    if (rs8_bulk_import_ajax_requested()) {
        rs8_bulk_import_json_response(['ok'=>true,'redirect'=>$destination,
            'message'=>$message,'import_id'=>$batchId,'opening_id'=>$openId]);
    }
    jump($destination);
}

/** Selected-product validation and all reversals are done in one transaction. */
function action_products_bulk_delete(): never {
    require_role('admin');
    $raw=$_POST['selected_ids']??null;
    if (!is_array($raw) || !$raw || count($raw)>200) throw new RuntimeException('Select between 1 and 200 products.');
    $ids=[];
    foreach($raw as $value) { $id=valid_id($value);$ids[$id]=$id; }
    $result=rs8_remove_products(array_values($ids));
    flash('success',$result['count'].' product(s) removed. Reversed '.number_format($result['good']).' Good, '.number_format($result['for_packaging']).' For Packaging and '.number_format($result['damaged']).' Damage opening units. Audit ref: '.$result['reference'].'. Original Excel/stock history retained.');
    jump(url('products'));
}
