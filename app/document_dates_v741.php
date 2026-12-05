<?php
declare(strict_types=1);

/** The original source date and the immutable posting timestamp are different facts. */
function rs8_document_dates_schema_ready(bool $refresh=false): bool {
    static $ready=null;
    if(!$refresh && $ready!==null)return $ready;
    try {
        $columns=(int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('opening_balances','stock_movements') AND COLUMN_NAME='document_date' AND DATA_TYPE='date' AND IS_NULLABLE='YES'");
        $index=(int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='stock_movements' AND INDEX_NAME='idx_move_document_date' AND COLUMN_NAME='document_date' AND SEQ_IN_INDEX=1");
        return $ready=$columns===2 && $index===1;
    } catch(Throwable $e) {return $ready=false;}
}
function rs8_valid_document_date(mixed $raw): ?string {
    if(!is_string($raw)||!preg_match('/^([1-9]\d{3})-(\d{2})-(\d{2})$/D',$raw,$m)||!checkdate((int)$m[2],(int)$m[3],(int)$m[1]))return null;
    return $raw;
}
function rs8_opening_document_date(mixed $raw): string {
    if(!rs8_document_dates_schema_ready())throw new RuntimeException('Run System Maintenance database upgrade v7.41 (Document Dates) before posting beginning stock.');
    $date=rs8_valid_document_date($raw);
    if($date===null || $date>date('Y-m-d'))throw new RuntimeException('Enter a valid Beginning Balance Document Date, not later than today.');
    return $date;
}
function rs8_reviewed_document_date(?array $row): ?string {
    $review=json_decode((string)($row['review_json']??''),true);
    return rs8_valid_document_date($review[0]['verified_document_date']??null);
}
/** Capture known original source date once, at posting. A reversal is a new
 * event, so never backdate it to the original transaction. Unknown legacy
 * dates remain NULL; the ledger explicitly labels their posting-date fallback. */
function rs8_movement_source_document_date(string $source,int $sourceId,string $type): ?string {
    if(in_array($type,['void_reversal','opening_reversal'],true))return null;
    if($source==='opening_balance'){
        $row=one('SELECT document_date FROM opening_balances WHERE id=?',[$sourceId]);
        return rs8_valid_document_date($row['document_date']??null);
    }
    if($source==='receiving'){
        $row=one('SELECT expected_date,workflow_mode FROM receivings WHERE id=?',[$sourceId]);
        if(($row['workflow_mode']??'')==='prechecked' && ($date=rs8_valid_document_date($row['expected_date']??null)))return $date;
        // In the legacy workflow expected_date meant a planned arrival, not necessarily a document date.
    }
    if(in_array($source,['receiving','outbound'],true)){
        return rs8_reviewed_document_date(one('SELECT review_json FROM receipt_documents WHERE direction=? AND record_id=? ORDER BY id DESC LIMIT 1',[$source,$sourceId]));
    }
    if($source==='adjustment' && function_exists('rs8_adjustment_dates_schema_ready') && rs8_adjustment_dates_schema_ready()){
        $row=one('SELECT document_date FROM inventory_adjustments WHERE id=?',[$sourceId]);
        return rs8_valid_document_date($row['document_date']??null);
    }
    return null;
}

/** v7.43: every original count line has its own date; an existing verified
 * batch date is an inherited default, never a replacement for a line date. */
function rs8_opening_item_dates_schema_ready(bool $refresh=false): bool {
    static $ready=null;
    if(!$refresh && $ready!==null)return $ready;
    try {
        return $ready=rs8_document_dates_schema_ready($refresh) &&
            (int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='opening_balance_lines' AND COLUMN_NAME='document_date' AND DATA_TYPE='date' AND IS_NULLABLE='YES'")===1;
    }catch(Throwable $e){return $ready=false;}
}
function rs8_assign_opening_item_date(int $productId,int $lineId,int $locationId,string $date): void {
    require_role('admin');
    if(!rs8_opening_item_dates_schema_ready())throw new RuntimeException('Run database upgrade v7.43 first.');
    $date=rs8_opening_document_date($date);
    if(!in_visible_location($locationId))throw new RuntimeException('The opening warehouse is outside your selected scope.');
    assert_location_visible($locationId);
    tx(function()use($productId,$lineId,$locationId,$date){
        $line=one("SELECT bl.*,ob.location_id,ob.doc_no,ob.document_date AS batch_document_date
            FROM opening_balance_lines bl JOIN opening_balances ob ON ob.id=bl.opening_balance_id
            JOIN products p ON p.id=bl.product_id
            WHERE bl.id=? AND bl.product_id=? AND ob.location_id=? AND p.deleted_at IS NULL FOR UPDATE",[$lineId,$productId,$locationId]);
        if(!$line)throw new RuntimeException('Original beginning balance item not found in this warehouse.');
        if($line['document_date']!==null || $line['batch_document_date']!==null)
            throw new RuntimeException('This item already has a verified Document Date. Existing dates cannot be overwritten here.');
        $batchId=(int)$line['opening_balance_id'];
        $moves=all("SELECT m.id,m.product_id,m.source_id,m.source_line_id,m.qty_change,m.document_date,b.location_id,b.type
            FROM stock_movements m JOIN bins b ON b.id=m.bin_id
            WHERE m.source_type='opening_balance' AND m.movement_type='opening_balance'
            AND (m.source_line_id=? OR (m.source_id=? AND m.product_id=?))
            ORDER BY m.id FOR UPDATE",[$lineId,$batchId,$productId]);
        $totals=['available'=>0,'for_packaging'=>0,'damaged'=>0];
        foreach($moves as $m){
            if((int)$m['product_id']!==$productId || (int)$m['source_id']!==$batchId ||
               (int)$m['source_line_id']!==$lineId || (int)$m['location_id']!==$locationId ||
               !isset($totals[$m['type']]) || (int)$m['qty_change']<=0 ||
               ($m['document_date']!==null && $m['document_date']!==$date))
                throw new RuntimeException('Original opening movements do not match the selected item. No date was changed.');
            $totals[$m['type']]+=(int)$m['qty_change'];
        }
        if($totals!==['available'=>(int)$line['good_qty'],'for_packaging'=>(int)$line['packaging_qty'],'damaged'=>(int)$line['damaged_qty']])
            throw new RuntimeException('The original beginning quantities do not reconcile with the movement history. Nothing changed.');
        if(q('UPDATE opening_balance_lines SET document_date=? WHERE id=? AND document_date IS NULL',[$date,$lineId])->rowCount()!==1)
            throw new RuntimeException('The item date was changed during review. Refresh and retry.');
        q("UPDATE stock_movements SET document_date=? WHERE source_type='opening_balance' AND movement_type='opening_balance'
            AND source_id=? AND source_line_id=? AND product_id=? AND document_date IS NULL",[$date,$batchId,$lineId,$productId]);
        audit_event('opening_item_document_date_assigned','product',$productId,
            'Opening '.$line['doc_no'].' / line '.$lineId.' / warehouse '.$locationId.' / original count date: unset -> '.$date.' / no quantity or posting timestamp changed');
    });
}
