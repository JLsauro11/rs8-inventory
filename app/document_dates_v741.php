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
