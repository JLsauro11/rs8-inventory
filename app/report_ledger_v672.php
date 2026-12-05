<?php
declare(strict_types=1);
require_once __DIR__.'/document_dates_v741.php';
/** Display original scanned invoice/packing slip references without rewriting the immutable movement ledger.
 * For legacy/manual movements, a stored operational reference is used only when no scanned document is attached.
 */
function rs8_ledger_official_reference_sql(string $m='m'): string {
    return "CASE WHEN {$m}.movement_type='void_reversal' THEN {$m}.reference_no ELSE COALESCE(NULLIF((SELECT rd.document_ref FROM receipt_documents rd WHERE rd.record_id={$m}.source_id AND rd.direction=CASE WHEN {$m}.source_type='receiving' THEN 'receiving' WHEN {$m}.source_type='outbound' THEN 'outbound' ELSE '' END ORDER BY rd.id DESC LIMIT 1),''),".
        "NULLIF(CASE WHEN {$m}.source_type='receiving' THEN (SELECT r.expected_ref FROM receivings r WHERE r.id={$m}.source_id LIMIT 1) ".
        "WHEN {$m}.source_type='outbound' THEN (SELECT o.request_ref FROM outbounds o WHERE o.id={$m}.source_id LIMIT 1) ELSE NULL END,''),{$m}.reference_no) END";
}
/** Missing original dates are visibly identified, never represented as verified. */
function rs8_ledger_document_date_sql(string $m='m'): string {
    return rs8_document_dates_schema_ready()?"COALESCE({$m}.document_date,DATE({$m}.created_at))":"DATE({$m}.created_at)";
}
function rs8_ledger_has_document_date_sql(string $m='m'): string {
    return rs8_document_dates_schema_ready()?"({$m}.document_date IS NOT NULL)":"0";
}
function rs8_ledger_opening_priority_sql(string $m='m'): string {
    return "CASE WHEN {$m}.movement_type='opening_balance' THEN 0 ELSE 1 END";
}
function rs8_ledger_order_sql(string $m='m'): string {
    return rs8_ledger_document_date_sql($m).' ASC,'.rs8_ledger_opening_priority_sql($m)." ASC,{$m}.created_at ASC,{$m}.id ASC";
}
function rs8_ledger_through_sql(string $prior,string $m): string {
    $tuple=static fn(string $a):string=>'('.rs8_ledger_document_date_sql($a).','.rs8_ledger_opening_priority_sql($a).",{$a}.created_at,{$a}.id)";
    return $tuple($prior).' <= '.$tuple($m);
}

/** A running physical balance for the SAME product and SAME physical bin at the precise posted movement.
 * Keeps immutable history: never substitutes today's balance for an older posting.
 */
function rs8_ledger_final_bin_balance_sql(string $m='m'): string {
    return "(SELECT COALESCE(SUM(prior.qty_change),0) FROM stock_movements prior ".
        "WHERE prior.product_id={$m}.product_id AND prior.bin_id={$m}.bin_id AND ".
        rs8_ledger_through_sql('prior',$m).')';
}
/** Historical per-product, per-warehouse balance after this precise posting.
 * Includes the warehouse's inventory bins, including any historical archived storage; do not confuse this with today's
 * current stock or a single-bin balance. Sort ties by immutable movement id.
 */
function rs8_ledger_final_item_balance_sql(string $m='m',string $b='b'): string {
    return "(SELECT COALESCE(SUM(prior.qty_change),0) FROM stock_movements prior " .
        "JOIN bins prior_bin ON prior_bin.id=prior.bin_id WHERE prior.product_id={$m}.product_id " .
        "AND prior_bin.location_id={$b}.location_id AND " .
        rs8_ledger_through_sql('prior',$m).')';
}
function rs8_ledger_bin_type(array $input): string {
    $v=$input['bin_type']??'';
    return is_string($v) && in_array($v,['available','for_packaging','damaged'],true)?$v:'';
}
function rs8_ledger_page_size(array $input): int {
    $raw=$input['rows']??50;
    $n=filter_var($raw,FILTER_VALIDATE_INT);
    return in_array($n,[50,100,200],true)?(int)$n:50;
}
/** v6.99: shared, literal full-ledger search. Use the same SQL predicate before COUNT, LIMIT and export. */
function rs8_ledger_search_text(array $input): string {
    $v=$input['search']??'';
    if(!is_string($v))return '';
    $v=trim($v);
    return function_exists('mb_substr')?mb_substr($v,0,180,'UTF-8'):substr($v,0,180);
}
function rs8_ledger_add_search(array &$parts,array &$params,string $search): void {
    if($search==='')return;
    $ref=rs8_ledger_official_reference_sql('m');
    $fields=["p.name","p.sku",$ref,"m.reference_no","CONCAT('Movement #',m.id)","CONCAT(m.source_type,' #',m.source_id)","REPLACE(m.movement_type,'_',' ')","m.movement_type",
        "CASE m.movement_type WHEN 'receipt' THEN 'Receiving' WHEN 'dispatch' THEN 'Releasing' WHEN 'opening_balance' THEN 'Beginning Balance' WHEN 'return_hold' THEN 'Archived legacy' WHEN 'return_restock' THEN 'Return Good' WHEN 'return_packaging' THEN 'Return For Packaging' WHEN 'return_damaged' THEN 'Return Damage' ELSE '' END",
        "l.code","l.name","b.code","CASE WHEN b.type='hold' THEN 'Archived legacy bin' WHEN b.type='available' THEN 'Good' WHEN b.type='for_packaging' THEN 'For Packaging' WHEN b.type='damaged' THEN 'Damage' ELSE b.type END",
        "CONCAT(l.code,' / ',CASE WHEN b.type='hold' THEN 'Archived legacy bin' ELSE b.code END)","u.full_name",rs8_ledger_document_date_sql('m'),"m.created_at","DATE_FORMAT(m.created_at,'%b %d, %Y · %h:%i %p')","m.qty_change","FORMAT(m.qty_change,0)","CONCAT(IF(m.qty_change>0,'+',''),FORMAT(m.qty_change,0))","m.notes"];
    // Running balances are more expensive; only search them for numeric needles.
    if(preg_match('/^[+\-]?[0-9,]+$/D',$search)){
        $item=rs8_ledger_final_item_balance_sql('m','b');$bin=rs8_ledger_final_bin_balance_sql('m');
        array_push($fields,$item,$bin,"FORMAT($item,0)","FORMAT($bin,0)");
    }
    $parts[]="LOCATE(LOWER(?),LOWER(CONCAT_WS(' ',".implode(',',$fields)."))) > 0";
    $params[]=$search;
}
?>
