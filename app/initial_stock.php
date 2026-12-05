<?php
declare(strict_types=1);
require_once __DIR__.'/document_dates_v741.php';
/**
 * RS8 v5.4: Beginning balances are inventory transactions, not Product Master imports.
 * A SKU can be initialized once per warehouse before it has any movement there.
 * Historic v5.2/v5.3 opening batches and ledger entries remain intact.
 */
function initial_stock_schema_ready(): bool {
    if (!bulk_schema_ready()) return false;
    try {
        $unique=one("SELECT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='opening_balances' AND INDEX_NAME='uq_beginning_warehouse'");
        $lookup=one("SELECT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='opening_balances' AND INDEX_NAME='idx_beginning_warehouse'");
        return !$unique && (bool)$lookup;
    } catch(Throwable) { return false; }
}
function stock_product_has_activity(int $productId,int $locationId): bool {
    if (one('SELECT bl.id FROM opening_balance_lines bl JOIN opening_balances ob ON ob.id=bl.opening_balance_id WHERE bl.product_id=? AND ob.location_id=? LIMIT 1',[$productId,$locationId])) return true;
    if (one('SELECT m.id FROM stock_movements m JOIN bins b ON b.id=m.bin_id WHERE m.product_id=? AND b.location_id=? LIMIT 1',[$productId,$locationId])) return true;
    if (one('SELECT s.product_id FROM stock_balances s JOIN bins b ON b.id=s.bin_id WHERE s.product_id=? AND b.location_id=? AND s.qty<>0 LIMIT 1',[$productId,$locationId])) return true;
    if (one("SELECT ol.id FROM outbound_lines ol JOIN outbounds o ON o.id=ol.outbound_id WHERE ol.product_id=? AND o.location_id=? AND o.status IN ('approved','picking','checked','dispatched','delivered') LIMIT 1",[$productId,$locationId])) return true;
    if (one("SELECT rl.id FROM receiving_lines rl JOIN receivings r ON r.id=rl.receiving_id WHERE rl.product_id=? AND r.location_id=? AND r.status='posted' LIMIT 1",[$productId,$locationId])) return true;
    // Even an audit of zero units or an outbound/return transfer is historical activity.
    if (one('SELECT al.id FROM audit_lines al JOIN audits a ON a.id=al.audit_id JOIN bins b ON b.id=a.bin_id WHERE al.product_id=? AND b.location_id=? LIMIT 1',[$productId,$locationId])) return true;
    if (one('SELECT t.id FROM transfers t JOIN bins src ON src.id=t.from_bin_id JOIN bins dst ON dst.id=t.to_bin_id WHERE t.product_id=? AND (src.location_id=? OR dst.location_id=?) LIMIT 1',[$productId,$locationId,$locationId])) return true;
    return false;
}
/**
 * v6.9: Return product IDs with existing warehouse activity using a bounded set
 * of indexed queries rather than seven SELECTs for EVERY Excel row. This is a
 * read-only preflight: stock_post_opening_batch() still locks products/balances
 * and repeats the check in the transaction before ANY ledger entry is written.
 *
 * Chunking keeps prepared-statement parameter counts and server memory bounded.
 * Draft/pending adjustments also block initialization until resolved.
 * No schema upgrade or cache is required (no stale stock decisions).
 */
function rs8_products_with_stock_activity(array $productIds,int $locationId): array {
    if ($locationId<1) throw new InvalidArgumentException('Invalid warehouse.');
    $ids=[];
    foreach ($productIds as $id) {
        $id=(int)$id;
        if ($id<1) throw new InvalidArgumentException('Invalid product in opening inventory.');
        $ids[$id]=$id;
    }
    if (!$ids) return [];
    $blocked=[];
    $adjustmentsAvailable=function_exists('rs8_adjustments_schema_ready') && rs8_adjustments_schema_ready();
    foreach (array_chunk(array_values($ids),200) as $chunk) {
        $placeholders=implode(',',array_fill(0,count($chunk),'?'));
        // Each query is scoped to the requested warehouse and uses product IDs
        // as the leading filter. DISTINCT prevents returning every movement row.
        $checks=[
            ['SELECT DISTINCT bl.product_id FROM opening_balance_lines bl JOIN opening_balances ob ON ob.id=bl.opening_balance_id WHERE bl.product_id IN ('.$placeholders.') AND ob.location_id=?', [$locationId]],
            ['SELECT DISTINCT m.product_id FROM stock_movements m JOIN bins b ON b.id=m.bin_id WHERE m.product_id IN ('.$placeholders.') AND b.location_id=?', [$locationId]],
            ['SELECT DISTINCT s.product_id FROM stock_balances s JOIN bins b ON b.id=s.bin_id WHERE s.product_id IN ('.$placeholders.') AND b.location_id=? AND s.qty<>0', [$locationId]],
            ["SELECT DISTINCT ol.product_id FROM outbound_lines ol JOIN outbounds o ON o.id=ol.outbound_id WHERE ol.product_id IN (".$placeholders.") AND o.location_id=? AND o.status IN ('approved','picking','checked','dispatched','delivered')", [$locationId]],
            ["SELECT DISTINCT rl.product_id FROM receiving_lines rl JOIN receivings r ON r.id=rl.receiving_id WHERE rl.product_id IN (".$placeholders.") AND r.location_id=? AND r.status='posted'", [$locationId]],
            ['SELECT DISTINCT al.product_id FROM audit_lines al JOIN audits a ON a.id=al.audit_id JOIN bins b ON b.id=a.bin_id WHERE al.product_id IN ('.$placeholders.') AND b.location_id=?', [$locationId]],
            ['SELECT DISTINCT t.product_id FROM transfers t JOIN bins src ON src.id=t.from_bin_id JOIN bins dst ON dst.id=t.to_bin_id WHERE t.product_id IN ('.$placeholders.') AND (src.location_id=? OR dst.location_id=?)', [$locationId,$locationId]],
        ];
        // v6.7 has the adjustments table; block even unposted corrections.
        // If the migration is pending, do not query a table that does not exist.
        if ($adjustmentsAvailable) {
            $checks[]=["SELECT DISTINCT product_id FROM inventory_adjustments WHERE product_id IN (".$placeholders.") AND location_id=? AND status IN ('draft','pending_approval','posted')",[$locationId]];
        }
        foreach ($checks as [$sql,$tail]) {
            foreach (all($sql,array_merge($chunk,$tail)) as $result) {
                $id=(int)$result['product_id'];
                $blocked[$id]=true;
            }
        }
    }
    return $blocked;
}

/** Fetch and lock all product rows in a consistent ID order before stock posting. */
function rs8_lock_opening_products(array $productIds): array {
    $ids=[];
    foreach ($productIds as $id) {
        $id=(int)$id;
        if ($id<1) throw new InvalidArgumentException('Invalid product ID for opening inventory.');
        $ids[$id]=$id;
    }
    $ids=array_values($ids);
    sort($ids,SORT_NUMERIC);
    $rows=[];
    foreach (array_chunk($ids,200) as $chunk) {
        $marks=implode(',',array_fill(0,count($chunk),'?'));
        foreach (all('SELECT id,sku,name,is_active FROM products WHERE id IN ('.$marks.') ORDER BY id FOR UPDATE',$chunk) as $product) {
            $rows[(int)$product['id']]=$product;
        }
    }
    return $rows;
}

function stock_initializable_products(int $locationId): array {
    assert_location_visible($locationId);
    return all("SELECT p.id,p.sku,p.name,p.unit FROM products p
        WHERE p.is_active=1
          AND NOT EXISTS (SELECT 1 FROM opening_balance_lines bl JOIN opening_balances ob ON ob.id=bl.opening_balance_id WHERE bl.product_id=p.id AND ob.location_id=?)
          AND NOT EXISTS (SELECT 1 FROM stock_movements m JOIN bins b ON b.id=m.bin_id WHERE m.product_id=p.id AND b.location_id=?)
          AND NOT EXISTS (SELECT 1 FROM stock_balances s JOIN bins b ON b.id=s.bin_id WHERE s.product_id=p.id AND b.location_id=? AND s.qty<>0)
          AND NOT EXISTS (SELECT 1 FROM outbound_lines ol JOIN outbounds o ON o.id=ol.outbound_id WHERE ol.product_id=p.id AND o.location_id=? AND o.status IN ('approved','picking','checked','dispatched','delivered'))
          AND NOT EXISTS (SELECT 1 FROM receiving_lines rl JOIN receivings r ON r.id=rl.receiving_id WHERE rl.product_id=p.id AND r.location_id=? AND r.status='posted')
          AND NOT EXISTS (SELECT 1 FROM audit_lines al JOIN audits a ON a.id=al.audit_id JOIN bins b ON b.id=a.bin_id WHERE al.product_id=p.id AND b.location_id=?)
          AND NOT EXISTS (SELECT 1 FROM transfers t JOIN bins src ON src.id=t.from_bin_id JOIN bins dst ON dst.id=t.to_bin_id WHERE t.product_id=p.id AND (src.location_id=? OR dst.location_id=?))
        ORDER BY p.sku LIMIT 4900",[$locationId,$locationId,$locationId,$locationId,$locationId,$locationId,$locationId,$locationId]);
}
function stock_verify_bins(int $locationId,int $goodBin,int $damagedBin): void {
    foreach ([[$goodBin,'available'],[$damagedBin,'damaged']] as [$bin,$type]) {
        $record=assert_bin($bin,$type);
        if ((int)$record['location_id']!==$locationId) throw new RuntimeException('Both stock bins must belong to the selected warehouse.');
    }
}
/** Supports official SKU-based template and existing BWH1 three-column sheet (stock ONLY, no product creation). */
function stock_parse_excel(string $path): array {
    $data=bulk_read_excel_rows($path);
    $headers=$data[1]??[];
    $skuFormat=trim((string)($headers['A']??''))==='SKU'
        && trim((string)($headers['B']??''))==='Item Description'
        && trim((string)($headers['C']??''))==='Quantity - Good'
        && trim((string)($headers['D']??''))==='Quantity - Dmg';
    $legacyFormat=trim((string)($headers['A']??''))==='Item Description'
        && trim((string)($headers['B']??''))==='Quantity - Good'
        && trim((string)($headers['C']??''))==='Quantity - Dmg';
    if (!$skuFormat && !$legacyFormat) throw new RuntimeException('Unsupported opening stock headers. Download the Beginning Balance template from Current Stocks, or use original BWH1 three-column Excel.');
    $allowed=$skuFormat?['A','B','C','D']:['A','B','C'];
    foreach($data as $number=>$cells) foreach($cells as $column=>$value) if (!in_array($column,$allowed,true)) throw new RuntimeException('Unexpected column '.$column.$number.'. Use the official template.');
    [$byName,$bySku]=opening_existing_product_index();
    $rows=[];$errors=[];$seen=[];$goodTotal=0;$damagedTotal=0;
    foreach($data as $number=>$cells) {
        if ($number===1) continue;
        $sku=$skuFormat?strtoupper(trim((string)($cells['A']??''))):'';
        $name=trim((string)($cells[$skuFormat?'B':'A']??''));
        $g=trim((string)($cells[$skuFormat?'C':'B']??''));
        $d=trim((string)($cells[$skuFormat?'D':'C']??''));
        if ($sku==='' && $name==='' && $g==='' && $d==='') continue;
        // A prefilled template can contain rows without quantities; only filled rows are posted.
        if ($skuFormat && $g==='' && $d==='') continue;
        if ($name==='') {$errors[]='Row '.$number.': Product description is required.';continue;}
        $matched=$skuFormat?($bySku[$sku]??null):($byName[opening_normalize_name($name)]??null);
        if (!$matched || !empty($matched['ambiguous']) || !(int)($matched['is_active']??0)) {
            $errors[]='Row '.$number.': Product not found/active or ambiguous: '.$name.'. Import it in Manage Products first.';continue;
        }
        if (opening_normalize_name($name)!==opening_normalize_name((string)$matched['name'])) {
            $errors[]='Row '.$number.': SKU and description do not match Product Master: '.$sku;continue;
        }
        $pid=(int)$matched['id'];
        if (isset($seen[$pid])) {$errors[]='Row '.$number.': Product already listed in row '.$seen[$pid].'.';continue;}
        $seen[$pid]=$number;
        $numbers=[];
        foreach (['Good'=>$g,'Damaged'=>$d] as $label=>$value) {
            // Blank condition is treated as zero in SKU template, not in legacy BWH1 input.
            if ($skuFormat && $value==='') $value='0';
            if (preg_match('/^\d+\.0+$/D',$value)) $value=explode('.',$value)[0];
            if (!preg_match('/^\d{1,9}$/D',$value)) {
                $errors[]='Row '.$number.': '.$label.' must be a nonnegative whole number (0-999999999).';
            } else $numbers[$label]=(int)$value;
        }
        if (count($numbers)!==2) continue;
        $rows[]=['excel_row'=>$number,'product_id'=>$pid,'sku'=>$matched['sku'],'name'=>$matched['name'],'unit'=>$matched['unit'],
                 'good'=>$numbers['Good'],'damaged'=>$numbers['Damaged']];
        $goodTotal+=$numbers['Good'];$damagedTotal+=$numbers['Damaged'];
    }
    if (!$rows && !$errors) throw new RuntimeException('No quantity rows found. Fill in Good or Damaged quantities before uploading.');
    if (count($errors)>100) $errors=array_merge(array_slice($errors,0,100),['More validation errors omitted.']);
    return ['rows'=>$rows,'errors'=>$errors,'total_good'=>$goodTotal,'total_damaged'=>$damagedTotal,'format'=>$skuFormat?'sku':'legacy'];
}
function stock_prune_old_previews(): void {
    $dir=dirname(__DIR__).'/storage/opening_imports';
    foreach(glob($dir.'/stock-preview-*.xlsx')?:[] as $file) {
        if (!is_file($file) || !preg_match('/^stock-preview-[a-f0-9]{32}\.xlsx$/D',basename($file))) continue;
        if ((int)filemtime($file)<time()-7200) @unlink($file);
    }
}
function stock_preview_clear(): void {
    $name=$_SESSION['stock_preview']['stored_file']??'';
    if(is_string($name) && preg_match('/^stock-preview-[a-f0-9]{32}\.xlsx$/D',$name)) @unlink(dirname(__DIR__).'/storage/opening_imports/'.$name);
    unset($_SESSION['stock_preview']);
}
/** Called INSIDE the open transaction. ALL products must already exist. */
function stock_post_opening_batch(int $locationId,int $goodBin,int $damagedBin,string $ref,string $notes,array $rows,string $filename,string $stored,string $sha,?string $documentDate=null): int {
    $documentDate=rs8_opening_document_date($documentDate);
    $warehouse=one('SELECT id FROM locations WHERE id=? AND is_active=1 FOR UPDATE',[$locationId]);
    if(!$warehouse || !approved_warehouse_id($locationId))throw new RuntimeException('Warehouse is unavailable.');
    stock_verify_bins($locationId,$goodBin,$damagedBin);
    if(!rs8_product_category_schema_ready())throw new RuntimeException('Run database upgrade v6.79 before posting new starting stock.');
    $ids=[];$goodTotal=0;$packagingTotal=0;$damagedTotal=0;
    foreach($rows as $r){
        $pid=(int)$r['product_id'];
        if($pid<1||isset($ids[$pid]))throw new RuntimeException('Duplicate or invalid product in starting stock batch.');
        $ids[$pid]=true;
        $good=count_qty((int)$r['good'],true);
        $packaging=count_qty((int)($r['for_packaging']??0),true);
        $bad=count_qty((int)$r['damaged'],true);
        if(max($good,$packaging,$bad)>2147483647)throw new RuntimeException('Quantity exceeds the maximum ledger value.');
        if($good+$packaging+$bad>999999999)throw new RuntimeException('Combined beginning stock exceeds the allowed maximum.');
        $goodTotal+=$good;$packagingTotal+=$packaging;$damagedTotal+=$bad;
    }
    $packagingBin=0;
    if($packagingTotal>0){
        $candidates=opening_active_bins($locationId,'for_packaging');
        if(count($candidates)!==1)throw new RuntimeException('Exactly one active For Packaging bin is required for beginning stock. Check Warehouses & Bins before importing.');
        $packagingBin=(int)$candidates[0]['id'];
        $bin=assert_bin($packagingBin,'for_packaging');
        if((int)$bin['location_id']!==$locationId)throw new RuntimeException('For Packaging bin belongs to a different warehouse.');
    }
    $locked=rs8_lock_opening_products(array_keys($ids));
    foreach($ids as $pid=>$_unused){
        $product=$locked[$pid]??null;
        if(!$product || !(int)$product['is_active'])throw new RuntimeException('Product no longer exists or is inactive: '.($product['name']??$pid));
        lock_stock((int)$pid,$goodBin);
        if($packagingBin)lock_stock((int)$pid,$packagingBin);
        lock_stock((int)$pid,$damagedBin);
    }
    $activity=rs8_products_with_stock_activity(array_keys($ids),$locationId);
    if($activity){
        $first=(int)array_key_first($activity);$product=$locked[$first]??null;
        throw new RuntimeException('Starting stock is not allowed for '.($product['name']??'product #'.$first).' in this warehouse because a stock movement already exists. Use Receiving or Audit & Count.');
    }
    q('INSERT INTO opening_balances(location_id,reference_label,source_filename,stored_file,source_sha256,notes,row_count,total_good,total_packaging,total_damaged,created_by,document_date) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',[
        $locationId,$ref,$filename,$stored,$sha,$notes,count($rows),$goodTotal,$packagingTotal,$damagedTotal,u_id(),$documentDate
    ]);
    $id=(int)db()->lastInsertId();$doc=docno('OPEN',$id);
    q('UPDATE opening_balances SET doc_no=? WHERE id=?',[$doc,$id]);
    foreach($rows as $r){
        $pid=(int)$r['product_id'];$good=(int)$r['good'];$packaging=(int)($r['for_packaging']??0);$bad=(int)$r['damaged'];
        q('INSERT INTO opening_balance_lines(opening_balance_id,product_id,excel_row,good_qty,packaging_qty,damaged_qty) VALUES (?,?,?,?,?,?)',[
            $id,$pid,(int)$r['excel_row'],$good,$packaging,$bad
        ]);
        $lineId=(int)db()->lastInsertId();
        if(rs8_opening_item_dates_schema_ready())q('UPDATE opening_balance_lines SET document_date=? WHERE id=?',[$documentDate,$lineId]);
        if($good>0)move_stock($pid,$goodBin,$good,'opening_balance','opening_balance',$id,$lineId,$doc,'Initial Good stock / '.$ref);
        if($packaging>0)move_stock($pid,$packagingBin,$packaging,'opening_balance','opening_balance',$id,$lineId,$doc,'Initial For Packaging stock / '.$ref);
        if($bad>0)move_stock($pid,$damagedBin,$bad,'opening_balance','opening_balance',$id,$lineId,$doc,'Initial Damage stock / '.$ref);
    }
    audit_event('opening_balance_posted','opening_balance',$id,'Document date '.$documentDate.' / Warehouse '.$locationId.' / '.count($rows).' products / Good '.$goodTotal.' / For Packaging '.$packagingTotal.' / Damage '.$damagedTotal.' / '.$ref);
    return $id;
}
