<?php
declare(strict_types=1);
require_once __DIR__.'/document_dates_v741.php';
require_once __DIR__.'/history_view_v755.php';
/** Display original scanned invoice/packing slip references without rewriting the immutable movement ledger.
 * For legacy/manual movements, a stored operational reference is used only when no scanned document is attached.
 */
function rs8_ledger_official_reference_sql(string $m='m',bool $originalForVoid=false): string {
    $adjustment=rs8_history_adjustments_ready()?"WHEN {$m}.source_type='adjustment' THEN (SELECT j.doc_no FROM inventory_adjustments j WHERE j.id={$m}.source_id LIMIT 1) ":"";
    $original="COALESCE(NULLIF((SELECT rd.document_ref FROM receipt_documents rd WHERE rd.record_id={$m}.source_id AND rd.direction=CASE WHEN {$m}.source_type='receiving' THEN 'receiving' WHEN {$m}.source_type='outbound' THEN 'outbound' ELSE '' END ORDER BY rd.id DESC LIMIT 1),''),".
        "NULLIF(CASE WHEN {$m}.source_type='receiving' THEN (SELECT r.expected_ref FROM receivings r WHERE r.id={$m}.source_id LIMIT 1) ".
        "WHEN {$m}.source_type='outbound' THEN (SELECT o.request_ref FROM outbounds o WHERE o.id={$m}.source_id LIMIT 1) ".
        "WHEN {$m}.source_type='return' THEN (SELECT COALESCE(NULLIF(c.item_receipt_ref,''),c.doc_no) FROM return_cases c WHERE c.id={$m}.source_id LIMIT 1) ".
        "WHEN {$m}.source_type='audit' THEN (SELECT a.audit_no FROM audits a WHERE a.id={$m}.source_id LIMIT 1) ".
        "WHEN {$m}.source_type='transfer' THEN (SELECT t.transfer_no FROM transfers t WHERE t.id={$m}.source_id LIMIT 1) ".
        "WHEN {$m}.source_type='product_delete' THEN (SELECT ob.doc_no FROM opening_balance_lines bl JOIN opening_balances ob ON ob.id=bl.opening_balance_id WHERE bl.id={$m}.source_line_id AND bl.product_id={$m}.product_id LIMIT 1) ".
        $adjustment."ELSE NULL END,''),{$m}.reference_no)";
    return $originalForVoid?$original:"CASE WHEN {$m}.movement_type IN ('void_reversal','opening_reversal') THEN {$m}.reference_no ELSE {$original} END";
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
function rs8_ledger_final_bin_balance_sql(string $m='m',array $excludedIds=[]): string {
    return "(SELECT COALESCE(SUM(prior.qty_change),0) FROM stock_movements prior ".
        "WHERE prior.product_id={$m}.product_id AND prior.bin_id={$m}.bin_id AND ".
        rs8_ledger_through_sql('prior',$m).($excludedIds?' AND '.rs8_history_exclusion_sql('prior',$excludedIds):'').')';
}
/** Historical per-product, per-warehouse balance after this precise posting.
 * Includes the warehouse's inventory bins, including any historical archived storage; do not confuse this with today's
 * current stock or a single-bin balance. Sort ties by immutable movement id.
 */
function rs8_ledger_final_item_balance_sql(string $m='m',string $b='b',array $excludedIds=[]): string {
    return "(SELECT COALESCE(SUM(prior.qty_change),0) FROM stock_movements prior " .
        "JOIN bins prior_bin ON prior_bin.id=prior.bin_id WHERE prior.product_id={$m}.product_id " .
        "AND prior_bin.location_id={$b}.location_id AND " .
        rs8_ledger_through_sql('prior',$m).($excludedIds?' AND '.rs8_history_exclusion_sql('prior',$excludedIds):'').')';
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

/** Project actual audit events from the other four transaction types.
 * No synthetic physical movements. The original document and bin determine
 * authorization; transfers expose only the authorized endpoint(s).
 * Stock void events with no physical reversal (e.g. a zero-variance count)
 * remain visible without claiming that an unverified posting was offset. */
function rs8_history_other_events_sql(): string {
    $returnScope=scope_condition('ro.location_id');
    $auditScope=scope_condition('ab.location_id');
    $adjustmentScope=scope_condition('j.location_id');
    $transferScope=scope_condition('tb.location_id');
    $eventType="CASE a.action WHEN 'transaction_record_voided' THEN 'record_void'
        WHEN 'transaction_stock_voided' THEN 'void_without_movement' ELSE 'cancelled' END";
    $noReverse="(a.action='transaction_stock_voided' AND NOT EXISTS(SELECT 1 FROM stock_movements vm WHERE vm.source_type=a.entity_type AND vm.source_id=a.entity_id AND vm.movement_type='void_reversal'))";
    $sql=" UNION ALL
        SELECT a.id,ol.product_id,rb.id,0,{$eventType},'return',rc.id,rl.id,
            COALESCE(NULLIF(rc.item_receipt_ref,''),NULLIF(rc.doc_no,''),CONCAT('Return #',rc.id)),
            a.details,a.user_id,a.created_at,DATE(a.created_at),1,COALESCE(rl.id,0),a.action,ro.location_id
        FROM activity_log a JOIN return_cases rc ON a.entity_type='return' AND a.entity_id=rc.id
        JOIN outbounds ro ON ro.id=rc.outbound_id
        LEFT JOIN return_lines rl ON rl.return_id=rc.id
        LEFT JOIN outbound_lines ol ON ol.id=rl.outbound_line_id AND ol.outbound_id=ro.id
        LEFT JOIN bins rb ON rb.id=rl.bin_id AND rb.location_id=ro.location_id
        WHERE (a.action IN ('return_cancelled','transaction_record_voided') OR {$noReverse}) AND {$returnScope}
        UNION ALL
        SELECT a.id,al.product_id,ab.id,0,{$eventType},'audit',au.id,al.id,
            COALESCE(NULLIF(au.audit_no,''),CONCAT('Audit #',au.id)),a.details,a.user_id,a.created_at,DATE(a.created_at),
            1,COALESCE(al.id,0),a.action,ab.location_id
        FROM activity_log a JOIN audits au ON a.entity_type='audit' AND a.entity_id=au.id
        JOIN bins ab ON ab.id=au.bin_id LEFT JOIN audit_lines al ON al.audit_id=au.id
        WHERE (a.action IN ('audit_cancelled','transaction_record_voided') OR {$noReverse}) AND {$auditScope}";
    if(rs8_history_adjustments_ready())$sql.=" UNION ALL
        SELECT a.id,j.product_id,jb.id,0,{$eventType},'adjustment',j.id,NULL,
            COALESCE(NULLIF(j.doc_no,''),CONCAT('Adjustment #',j.id)),a.details,a.user_id,a.created_at,DATE(a.created_at),
            1,0,a.action,j.location_id
        FROM activity_log a JOIN inventory_adjustments j ON a.entity_type='adjustment' AND a.entity_id=j.id
        LEFT JOIN bins jb ON jb.id=j.bin_id AND jb.location_id=j.location_id
        WHERE (a.action IN ('adjustment_cancelled','transaction_record_voided') OR {$noReverse}) AND {$adjustmentScope}";
    $sql.=" UNION ALL
        SELECT a.id,t.product_id,tb.id,0,{$eventType},'transfer',t.id,NULL,
            COALESCE(NULLIF(t.transfer_no,''),CONCAT('Transfer #',t.id)),a.details,a.user_id,a.created_at,DATE(a.created_at),
            1,tb.id,a.action,tb.location_id
        FROM activity_log a JOIN transfers t ON a.entity_type='transfer' AND a.entity_id=t.id
        JOIN bins tb ON tb.id IN (t.from_bin_id,t.to_bin_id)
        WHERE (a.action='transaction_record_voided' OR {$noReverse}) AND {$transferScope}";
    return $sql;
}

/** v7.52: read-only movement history. Never insert zero movements into the
 * physical ledger. Each unposted/record-only/document-only cancellation is
 * projected from its real audit event and original document lines. A stock
 * reversal is already a physical movement and must not be duplicated. */
function rs8_history_from_sql(): string {
    $date=rs8_document_dates_schema_ready()?'sm.document_date':'NULL';
    $scope=scope_condition('sb.location_id');
    $receivingScope=scope_condition('r.location_id');
    $outboundScope=scope_condition('o.location_id');
    $otherEvents=rs8_history_other_events_sql();
    return " FROM (
        SELECT sm.id,sm.product_id,sm.bin_id,sm.qty_change,sm.movement_type,sm.source_type,sm.source_id,
            sm.source_line_id,sm.reference_no,sm.notes,sm.created_by,sm.created_at,{$date} AS document_date,
            0 AS history_is_event,0 AS history_line_id,'' AS history_event_type,sb.location_id AS history_location_id
        FROM stock_movements sm JOIN bins sb ON sb.id=sm.bin_id WHERE {$scope}
        UNION ALL
        SELECT a.id,rl.product_id,rb.id,0,
            CASE WHEN a.action='transaction_record_voided' THEN 'record_void' WHEN a.action='transaction_stock_voided' THEN 'void_without_movement' ELSE 'cancelled' END,
            'receiving',r.id,rl.id,COALESCE(NULLIF(r.doc_no,''),r.expected_ref),a.details,a.user_id,a.created_at,DATE(a.created_at),
            1,COALESCE(rl.id,0),a.action,r.location_id
        FROM activity_log a JOIN receivings r ON a.entity_type='receiving' AND a.entity_id=r.id
        LEFT JOIN receiving_lines rl ON rl.receiving_id=r.id
        LEFT JOIN bins rb ON rb.id=rl.bin_id AND rb.location_id=r.location_id
        WHERE (a.action IN ('receiving_cancelled','transaction_record_voided') OR (a.action='transaction_stock_voided' AND NOT EXISTS(SELECT 1 FROM stock_movements vr WHERE vr.source_type='receiving' AND vr.source_id=r.id AND vr.movement_type='void_reversal'))) AND {$receivingScope}
        UNION ALL
        SELECT a.id,ol.product_id,ob.id,0,
            CASE WHEN a.action='transaction_record_voided' THEN 'record_void' WHEN a.action='dr_void_after_dispatch' THEN 'document_void' WHEN a.action='transaction_stock_voided' THEN 'void_without_movement' ELSE 'cancelled' END,
            'outbound',o.id,ol.id,COALESCE(NULLIF(o.doc_no,''),NULLIF(o.request_ref,''),CONCAT('Outbound #',o.id)),a.details,a.user_id,a.created_at,DATE(a.created_at),
            1,COALESCE(ol.id,0),a.action,o.location_id
        FROM activity_log a JOIN outbounds o ON a.entity_type='outbound' AND a.entity_id=o.id
        LEFT JOIN outbound_lines ol ON ol.outbound_id=o.id
        LEFT JOIN bins ob ON ob.id=ol.bin_id AND ob.location_id=o.location_id
        WHERE (a.action IN ('request_cancelled','transaction_record_voided','dr_void_after_dispatch') OR (a.action='transaction_stock_voided' AND NOT EXISTS(SELECT 1 FROM stock_movements vo WHERE vo.source_type='outbound' AND vo.source_id=o.id AND vo.movement_type='void_reversal'))) AND {$outboundScope}
        {$otherEvents}
    ) m
    LEFT JOIN products p ON p.id=m.product_id
    LEFT JOIN bins b ON b.id=m.bin_id AND b.location_id=m.history_location_id
    JOIN locations l ON l.id=m.history_location_id
    JOIN users u ON u.id=m.created_by
    LEFT JOIN opening_balances hbo ON m.source_type='opening_balance' AND hbo.id=m.source_id AND hbo.location_id=m.history_location_id
    ".rs8_history_source_joins_sql('m','l.id');
}
function rs8_history_source_status_sql(): string {
    return "CASE WHEN ".rs8_history_cancelled_source_sql()." OR ".rs8_history_opening_removed_sql()." THEN 'cancelled'
        WHEN ho.dr_voided=1 THEN 'document_void' ELSE '' END";
}
function rs8_history_cancellation_sql(): string {
    return "(m.history_is_event=1 OR m.movement_type IN ('void_reversal','opening_reversal') OR ".rs8_history_cancelled_source_sql()." OR ".rs8_history_opening_removed_sql()." OR ho.dr_voided=1)";
}
function rs8_history_add_movement_filter(array &$parts,array &$params,string $type): void {
    if($type==='cancelled'){$parts[]=rs8_history_cancellation_sql();}
    elseif($type!==''){$parts[]='m.movement_type=?';$params[]=$type;}
}
function rs8_history_balance_sql(string $balance): string {
    return 'CASE WHEN m.history_is_event=1 THEN NULL ELSE '.$balance.' END';
}
function rs8_history_order_sql(): string {
    return rs8_ledger_order_sql('m').',m.history_is_event ASC,m.history_line_id ASC';
}
/** Retain genuine quantity changes and distinguish cancellations from voids
 * that affect only the document, not the physical stock. */

/** Display the originating module, not the movement direction or later void action.
 * Historical opening balances share one source type; only use recorded evidence
 * to distinguish their entry screens. Never guess an origin for legacy batches.
 */
function rs8_history_source_module_map(): array {
    return [
        'receiving'=>'Receiving',
        'outbound'=>'Releasing & DR',
        'return'=>'Returns & Failed',
        'audit'=>'Audit & Count',
        'adjustment'=>'Inventory Adjustment',
        'transfer'=>'Current Stocks',
        'product_delete'=>'Manage Products',
    ];
}
function rs8_history_source_module_options(): array {
    return array_values(array_unique(array_merge(
        array_values(rs8_history_source_module_map()),
        ['Manage Products','Current Stocks','Beginning Balance (origin unrecorded)','Other / unknown']
    )));
}
/** The scoped opening batch is joined once in the history FROM clause.
 * Numeric origin codes avoid comparing display text or a correlated subquery
 * against bound filter parameters on MySQL/MariaDB.
 */
function rs8_history_opening_origin_sql(): string {
    return "(CASE
        WHEN (hbo.source_filename='Single-product entry' AND hbo.notes LIKE 'Product Master single-product opening stock;%')
          OR (hbo.source_filename='Existing product manual entry' AND hbo.notes LIKE 'Existing Product / first warehouse count;%')
          OR hbo.notes LIKE 'Created via Manage Products Bulk Upload %' THEN 1
        WHEN hbo.source_filename='Manual entry' THEN 2
        ELSE 0 END)";
}
function rs8_history_source_module_sql(): string {
    $cases='';
    foreach(rs8_history_source_module_map() as $source=>$label){
        $cases.=" WHEN '{$source}' THEN '{$label}'";
    }
    $origin=rs8_history_opening_origin_sql();
    return "(CASE m.source_type{$cases} WHEN 'opening_balance' THEN CASE {$origin}
        WHEN 1 THEN 'Manage Products' WHEN 2 THEN 'Current Stocks'
        ELSE 'Beginning Balance (origin unrecorded)' END ELSE 'Other / unknown' END)";
}
function rs8_history_source_module_filter(array $input): string {
    $value=$input['source_module']??'';
    return is_string($value)&&in_array($value,rs8_history_source_module_options(),true)?$value:'';
}
function rs8_history_add_source_module_filter(array &$parts,array &$params,string $module): void {
    if($module==='' || !in_array($module,rs8_history_source_module_options(),true))return;
    $source=array_search($module,rs8_history_source_module_map(),true);
    $origin=rs8_history_opening_origin_sql();
    if($module==='Manage Products'||$module==='Current Stocks'){
        $code=$module==='Manage Products'?1:2;
        $parts[]="(m.source_type=? OR (m.source_type='opening_balance' AND {$origin}={$code}))";
        $params[]=$source;
    }elseif($module==='Beginning Balance (origin unrecorded)'){
        $parts[]="(m.source_type='opening_balance' AND {$origin}=0)";
    }elseif($module==='Other / unknown'){
        $known=array_merge(array_keys(rs8_history_source_module_map()),['opening_balance']);
        $parts[]="(m.source_type IS NULL OR m.source_type NOT IN (".implode(',',array_fill(0,count($known),'?'))."))";
        array_push($params,...$known);
    }elseif($source!==false){
        $parts[]='m.source_type=?';
        $params[]=$source;
    }
}
/** Use existing authorized document-detail routes, including for void/reversal rows.
 * Opening records and unknown legacy sources have no dedicated detail route.
 */
function rs8_history_source_record_page(string $source): string {
    return match($source){
        'receiving'=>'receiving',
        'outbound'=>'releasing',
        'return'=>'returns',
        'audit'=>'audit',
        'adjustment'=>'adjustment',
        'transfer'=>'transfer',
        default=>'',
    };
}

function rs8_history_movement_label(array $row): string {
    $type=(string)$row['movement_type'];
    if($type==='cancelled')return 'Cancelled (unposted)';
    if($type==='record_void')return 'Record-only void';
    if($type==='void_without_movement')return 'Stock void (no linked reversal)';
    if($type==='document_void')return 'Document void (stock retained)';
    if($type==='void_reversal')return 'Stock void reversal';
    if($type==='opening_reversal')return 'Opening reversal';
    $label=$type==='return_hold'?'Archived legacy return':$type;
    if(($row['source_status']??'')==='cancelled')return $label.' (cancelled source)';
    if(($row['source_status']??'')==='document_void')return $label.' (DR voided)';
    return $label;
}


/** v7.53: a stock void compensates the whole source/product/bin group, not
 * necessarily one original movement line. Summaries are annotations only. */
function rs8_history_void_group_key(array $row): string {
    $source=(string)($row['source_type']??'');
    $id=(int)($row['source_id']??0);$product=(int)($row['product_id']??0);$bin=(int)($row['bin_id']??0);
    if(!in_array($source,['receiving','outbound','return','audit','adjustment','transfer'],true)||$id<1||$product<1||$bin<1)return '';
    return $source.':'.$id.':'.$product.':'.$bin;
}
function rs8_history_original_direction(string $source,string $type): ?int {
    $types=match($source){
        'receiving'=>['receipt'=>1],
        'outbound'=>['dispatch'=>-1,'transfer_out'=>-1,'transfer_in'=>1],
        'return'=>['return_restock'=>1,'return_packaging'=>1,'return_damaged'=>1,'return_hold'=>1],
        'audit'=>['audit_adjust'=>0],
        'adjustment'=>['adjust_short'=>-1,'adjust_over'=>1],
        'transfer'=>['transfer_out'=>-1,'transfer_in'=>1],
        default=>[],
    };
    return $types[$type]??null;
}
function rs8_history_void_original_type(string $source,string $type): bool {
    return rs8_history_original_direction($source,$type)!==null;
}
function rs8_history_cancelled_original_key(array $row): string {
    if(!empty($row['history_is_event'])||($row['source_status']??'')!=='cancelled'||
        !rs8_history_void_original_type((string)($row['source_type']??''),(string)($row['movement_type']??'')))return '';
    return rs8_history_void_group_key($row);
}
/** Aggregate the real physical postings; never infer a reversal from status.
 * Multiple original lines can share a single compensating bin movement. */
function rs8_history_build_void_summaries(array $rows): array {
    $groups=[];
    foreach($rows as $row){
        $key=rs8_history_void_group_key($row);
        if($key==='')continue;
        $type=(string)$row['movement_type'];
        if($type!=='void_reversal'&&!rs8_history_void_original_type((string)$row['source_type'],$type))continue;
        if(!isset($groups[$key]))$groups[$key]=['original_qty'=>0,'original_count'=>0,'reversal_qty'=>0,'reversal_count'=>0,'reversals'=>[]];
        $qty=(int)$row['qty_change'];
        if($type==='void_reversal'){
            $groups[$key]['reversal_qty']+=$qty;
            $groups[$key]['reversal_count']++;
            // Same reversal reference/date can cover several movements.
            $ref=(string)$row['reference_no'];$date=(string)$row['created_at'];
            $entryKey=$ref."\x1f".$date;
            if(!isset($groups[$key]['reversals'][$entryKey]))$groups[$key]['reversals'][$entryKey]=['reference'=>$ref,'posted_at'=>$date];
        }else{
            $groups[$key]['original_qty']+=$qty;
            $groups[$key]['original_count']++;
        }
    }
    foreach($groups as &$group){
        $group['reversals']=array_values($group['reversals']);
        $group['net_qty']=$group['original_qty']+$group['reversal_qty'];
        $group['fully_reversed']=$group['original_count']>0&&$group['reversal_count']>0&&$group['original_qty']!==0&&$group['net_qty']===0;
    }
    unset($group);
    return $groups;
}
/** One extra bounded, scoped read per page (none if no cancelled originals).
 * Fetch all linked physical rows regardless of report date/search/page filters;
 * the annotation is explicitly all-time and cannot alter the running balance. */
function rs8_history_void_summaries(array $visibleRows): array {
    $keys=[];
    foreach($visibleRows as $row){
        $key=rs8_history_cancelled_original_key($row);
        if($key!=='')$keys[$key]=[(string)$row['source_type'],(int)$row['source_id'],(int)$row['product_id'],(int)$row['bin_id']];
    }
    if(!$keys)return [];
    $placeholders=implode(',',array_fill(0,count($keys),'(?,?,?,?)'));
    $params=[];
    foreach($keys as $key)array_push($params,...$key);
    $rows=all("SELECT sm.id,sm.source_type,sm.source_id,sm.product_id,sm.bin_id,sm.movement_type,sm.qty_change,sm.reference_no,sm.created_at
        FROM stock_movements sm JOIN bins sb ON sb.id=sm.bin_id
        WHERE ".scope_condition('sb.location_id')."
          AND (sm.source_type,sm.source_id,sm.product_id,sm.bin_id) IN ({$placeholders})
          AND sm.movement_type IN ('receipt','dispatch','transfer_out','transfer_in','return_restock','return_packaging','return_damaged','return_hold','audit_adjust','adjust_short','adjust_over','void_reversal')
        ORDER BY sm.created_at,sm.id",$params);
    return rs8_history_build_void_summaries($rows);
}
function rs8_history_signed_qty(int $qty): string {
    return ($qty>0?'+':'').number_format($qty);
}

/** v6.99: shared, literal full-ledger search. Use the same SQL predicate before COUNT, LIMIT and export. */
function rs8_ledger_search_text(array $input): string {
    $v=$input['search']??'';
    if(!is_string($v))return '';
    $v=trim($v);
    return function_exists('mb_substr')?mb_substr($v,0,180,'UTF-8'):substr($v,0,180);
}
function rs8_ledger_add_search(array &$parts,array &$params,string $search,bool $history=false,array $excludedIds=[]): void {
    if($search==='')return;
    $ref=rs8_ledger_official_reference_sql('m');
    $fields=["p.name","p.sku",$ref,"m.reference_no","CONCAT('Movement #',m.id)","CONCAT(m.source_type,' #',m.source_id)","REPLACE(m.movement_type,'_',' ')","m.movement_type",
        "CASE m.movement_type WHEN 'receipt' THEN 'Receiving' WHEN 'dispatch' THEN 'Releasing' WHEN 'opening_balance' THEN 'Beginning Balance' WHEN 'return_hold' THEN 'Archived legacy' WHEN 'return_restock' THEN 'Return Good' WHEN 'return_packaging' THEN 'Return For Packaging' WHEN 'return_damaged' THEN 'Return Damage' ELSE '' END",
        "l.code","l.name","b.code","CASE WHEN b.type='hold' THEN 'Archived legacy bin' WHEN b.type='available' THEN 'Good' WHEN b.type='for_packaging' THEN 'For Packaging' WHEN b.type='damaged' THEN 'Damage' ELSE b.type END",
        "CONCAT(l.code,' / ',CASE WHEN b.type='hold' THEN 'Archived legacy bin' ELSE b.code END)","u.full_name",rs8_ledger_document_date_sql('m'),"m.created_at","DATE_FORMAT(m.created_at,'%b %d, %Y · %h:%i %p')","m.qty_change","FORMAT(m.qty_change,0)","CONCAT(IF(m.qty_change>0,'+',''),FORMAT(m.qty_change,0))","m.notes"];
    if($history){
        array_push($fields,rs8_history_source_module_sql(),rs8_ledger_official_reference_sql('m',true),
            "CASE WHEN ".rs8_history_cancellation_sql()." THEN 'Cancelled Cancellation Voided' ELSE '' END",
            "CASE m.movement_type WHEN 'record_void' THEN 'Record only void' WHEN 'void_without_movement' THEN 'Stock void no linked reversal' WHEN 'document_void' THEN 'Document void stock retained' WHEN 'void_reversal' THEN 'Stock void reversal' ELSE '' END",
            "CASE WHEN m.history_is_event=1 THEN CONCAT('Audit event #',m.id,' No stock movement') ELSE '' END");
    }
    if($history && $excludedIds){$effective=rs8_history_effective_qty_sql($excludedIds);array_push($fields,$effective,"FORMAT($effective,0)");}
    // Running balances are more expensive; only search them for numeric needles.
    if(preg_match('/^[+\-]?[0-9,]+$/D',$search)){
        $item=rs8_ledger_final_item_balance_sql('m','b',$excludedIds);$bin=rs8_ledger_final_bin_balance_sql('m',$excludedIds);
        if($history){$item=rs8_history_balance_sql($item);$bin=rs8_history_balance_sql($bin);}
        array_push($fields,$item,$bin,"FORMAT($item,0)","FORMAT($bin,0)");
    }
    $parts[]="LOCATE(LOWER(?),LOWER(CONCAT_WS(' ',".implode(',',$fields)."))) > 0";
    $params[]=$search;
}
?>
