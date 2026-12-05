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

/** Set missing dates on original opening documents, not on current stock.
 * One verified physical-count date per batch, restricted to one visible warehouse.
 * Existing dates cannot be overwritten here. The original posting times and
 * quantities remain immutable, including any later receipts and reversals. */
function rs8_assign_existing_opening_dates(array $rawIds,int $warehouse,string $date,string $evidence): int {
    require_role('admin');
    $date=rs8_opening_document_date($date);
    if($warehouse<1 || !in_visible_location($warehouse))throw new RuntimeException('Select a visible warehouse before assigning dates.');
    assert_location_visible($warehouse);
    $evidence=trim($evidence);
    if($evidence===''||strlen($evidence)>200)throw new RuntimeException('Enter the verified physical-count reference or supporting evidence (max 200 characters).');
    if(!$rawIds||count($rawIds)>900)throw new RuntimeException('Select 1 to 900 original beginning balance batches.');
    $ids=[];
    foreach($rawIds as $raw){
        if(!is_int($raw)&&!is_string($raw))throw new RuntimeException('Invalid opening balance selection.');
        $ids[]=valid_id($raw);
    }
    $ids=array_values(array_unique($ids));sort($ids,SORT_NUMERIC);
    $marks=implode(',',array_fill(0,count($ids),'?'));
    return tx(function()use($ids,$marks,$warehouse,$date,$evidence){
        $batches=all("SELECT id,doc_no,location_id,document_date FROM opening_balances WHERE id IN ($marks) ORDER BY id FOR UPDATE",$ids);
        if(count($batches)!==count($ids))throw new RuntimeException('One or more opening balance batches were not found. Reload Manage Products.');
        foreach($batches as $batch){
            if((int)$batch['location_id']!==$warehouse)throw new RuntimeException('All selected opening balances must belong to the same warehouse. Nothing changed.');
            if($batch['document_date']!==null)throw new RuntimeException('An opening balance already has a Document Date. Reload Manage Products; existing dates cannot be overwritten.');
        }
        $conflicts=(int)scalar("SELECT COUNT(*) FROM stock_movements m
            JOIN bins b ON b.id=m.bin_id
            LEFT JOIN opening_balance_lines bl ON bl.id=m.source_line_id AND bl.opening_balance_id=m.source_id AND bl.product_id=m.product_id
            WHERE m.source_type='opening_balance' AND m.movement_type='opening_balance' AND m.source_id IN ($marks)
            AND (b.location_id<>? OR bl.id IS NULL OR (m.document_date IS NOT NULL AND m.document_date<>?))",
            array_merge($ids,[$warehouse,$date]));
        if($conflicts)throw new RuntimeException('Original opening movement evidence is inconsistent. Ask Admin to reconcile the affected batches; nothing changed.');
        $updated=q("UPDATE opening_balances SET document_date=? WHERE id IN ($marks) AND document_date IS NULL",array_merge([$date],$ids))->rowCount();
        if($updated!==count($ids))throw new RuntimeException('Opening balance dates changed during review. Reload and retry.');
        q("UPDATE stock_movements SET document_date=? WHERE source_type='opening_balance' AND movement_type='opening_balance' AND source_id IN ($marks) AND document_date IS NULL",array_merge([$date],$ids));
        foreach($batches as $batch){
            audit_event('opening_document_date_assigned','opening_balance',(int)$batch['id'],
                'Original '.($batch['doc_no']??'').' / Warehouse '.$warehouse.' / Document Date: previously unset -> '.$date.' / Evidence: '.$evidence.' / Date metadata only; quantities and posting times unchanged.');
        }
        return $updated;
    });
}
