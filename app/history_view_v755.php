<?php
declare(strict_types=1);

/** v7.56: one complete movement list with retrospectively corrected balances. */
/** A single source/status contract for reporting only. Optional schema
 * checks preserve access on installations that have not enabled adjustments
 * or stock voids yet. No changes to transaction permissions or posting. */
function rs8_history_adjustments_ready(): bool {
    static $ready=null;
    return $ready??=(!function_exists('rs8_adjustments_schema_ready')||rs8_adjustments_schema_ready());
}
function rs8_history_transfer_voids_ready(): bool {
    static $ready=null;
    return $ready??=(!function_exists('rs8_void_schema_ready')||rs8_void_schema_ready());
}
function rs8_history_source_joins_sql(string $m,string $location): string {
    $sql=" LEFT JOIN receivings hr ON {$m}.source_type='receiving' AND hr.id={$m}.source_id AND hr.location_id={$location}
    LEFT JOIN outbounds ho ON {$m}.source_type='outbound' AND ho.id={$m}.source_id AND ho.location_id={$location}
    LEFT JOIN return_cases hc ON {$m}.source_type='return' AND hc.id={$m}.source_id
    LEFT JOIN outbounds hco ON hco.id=hc.outbound_id AND hco.location_id={$location}
    LEFT JOIN audits ha ON {$m}.source_type='audit' AND ha.id={$m}.source_id AND ha.bin_id={$m}.bin_id
    LEFT JOIN bins hab ON hab.id=ha.bin_id AND hab.location_id={$location}
    LEFT JOIN transfers ht ON {$m}.source_type='transfer' AND ht.id={$m}.source_id AND ht.product_id={$m}.product_id
        AND {$m}.bin_id IN (ht.from_bin_id,ht.to_bin_id)";
    if(rs8_history_adjustments_ready())$sql.=" LEFT JOIN inventory_adjustments hj ON {$m}.source_type='adjustment' AND hj.id={$m}.source_id
        AND hj.location_id={$location} AND hj.product_id={$m}.product_id AND hj.bin_id={$m}.bin_id";
    return $sql;
}
function rs8_history_transfer_cancelled_sql(): string {
    if(!rs8_history_transfer_voids_ready())return '0=1';
    return "(ht.id IS NOT NULL AND EXISTS(SELECT 1 FROM cancellation_requests hv
        WHERE hv.record_type='transfer' AND hv.record_id=ht.id AND hv.status='approved' AND hv.operation='stock_void'))";
}
function rs8_history_cancelled_source_sql(): string {
    $parts=["hr.status='cancelled'","ho.status='cancelled'","(hco.id IS NOT NULL AND hc.status='cancelled')",
        "(hab.id IS NOT NULL AND ha.status='cancelled')",rs8_history_transfer_cancelled_sql()];
    if(rs8_history_adjustments_ready())$parts[]="hj.status='cancelled'";
    return '('.implode(' OR ',$parts).')';
}
/** All actual rows of scoped cancelled source documents are considered.
 * Keep unexpected movement types in the candidate set so a malformed group
 * fails closed. Only exact, direct, later offsetting pairs are neutralized. */
function rs8_history_effective_candidates_sql(): string {
    return "SELECT sm.id,sm.source_type,sm.source_id,sm.product_id,sm.bin_id,sm.movement_type,sm.qty_change,sm.reference_no,sm.created_at
        FROM stock_movements sm JOIN bins sb ON sb.id=sm.bin_id".
        rs8_history_source_joins_sql('sm','sb.location_id').
        " WHERE ".scope_condition('sb.location_id')." AND ".rs8_history_cancelled_source_sql()." ORDER BY sm.id";
}
/** Shared physical-history predicate for both screen and exports. */
function rs8_history_physical_scope_sql(string $m,string $bin,array $neutralized): string {
    return scope_condition($bin.'.location_id').' AND '.rs8_history_exclusion_sql($m,$neutralized);
}

/** Exclude entire zero-net groups only, not just the original receipt, and
 * only if all original postings precede the linked physical reversal(s).
 * Group by the exact source type, document, product and bin. Partial,
 * record-only and document-only cancellations stay in the physical view. */
function rs8_history_effective_excluded_ids(array $rows): array {
    $summaries=rs8_history_build_void_summaries($rows);
    $groups=[];
    foreach($rows as $row){
        $key=rs8_history_void_group_key($row);
        if($key===''||empty($summaries[$key]['fully_reversed']))continue;
        $id=(int)$row['id'];$type=(string)$row['movement_type'];
        if($id<1)continue;
        if(!isset($groups[$key]))$groups[$key]=['ids'=>[],'last_original'=>0,'first_reversal'=>PHP_INT_MAX,'valid'=>true];
        $group=&$groups[$key];
        if(isset($group['ids'][$id]))$group['valid']=false;
        $group['ids'][$id]=$id;
        $qty=(int)$row['qty_change'];
        if($type==='void_reversal'){
            $group['first_reversal']=min($group['first_reversal'],$id);
            if($qty===0||($qty<=>0)===($summaries[$key]['original_qty']<=>0))$group['valid']=false;
        }elseif(rs8_history_void_original_type((string)$row['source_type'],$type)){
            $group['last_original']=max($group['last_original'],$id);
            $direction=rs8_history_original_direction((string)$row['source_type'],$type);
            if($qty===0||($direction!==0&&($qty<=>0)!==$direction))$group['valid']=false;
        }else $group['valid']=false;
        unset($group);
    }
    $ids=[];
    foreach($groups as $key=>$group){
        if(!$group['valid']||$group['last_original']<1||$group['first_reversal']<=$group['last_original']||
           count($group['ids'])!==$summaries[$key]['original_count']+$summaries[$key]['reversal_count'])continue;
        foreach($group['ids'] as $id)$ids[$id]=$id;
    }
    sort($ids,SORT_NUMERIC);
    return $ids;
}
/** Product removal has a distinct source_type and records the original
 * opening movement ID in its immutable reversal note. Do not match by
 * quantity alone: require a complete one-to-one link in each visible product. */
function rs8_history_opening_removals_ready(): bool {
    static $ready=null;
    return $ready??=(function_exists('product_opening_delete_schema_ready')&&product_opening_delete_schema_ready());
}
function rs8_history_opening_removed_sql(): string {
    return rs8_history_opening_removals_ready()
        ?"(p.deleted_at IS NOT NULL AND ((m.source_type='opening_balance' AND m.movement_type='opening_balance') OR (m.source_type='product_delete' AND m.movement_type='opening_reversal' AND m.source_id=m.product_id)))"
        :'0=1';
}
function rs8_history_opening_candidate_sql(): string {
    return "SELECT sm.id,sm.product_id,sm.bin_id,sm.source_type,sm.source_id,sm.source_line_id,sm.qty_change,sm.movement_type,
        sm.reference_no,sm.notes,p.deleted_reference,bl.opening_balance_id AS opening_batch_id,
        ob.location_id AS opening_location_id,sb.location_id
        FROM stock_movements sm JOIN products p ON p.id=sm.product_id
        JOIN bins sb ON sb.id=sm.bin_id
        LEFT JOIN opening_balance_lines bl ON bl.id=sm.source_line_id AND bl.product_id=sm.product_id
        LEFT JOIN opening_balances ob ON ob.id=bl.opening_balance_id
        WHERE p.deleted_at IS NOT NULL AND ".scope_condition('sb.location_id')." ORDER BY sm.id";
}
function rs8_history_opening_removal_verified_ids(array $rows): array {
    $groups=[];
    foreach($rows as $row)$groups[(int)$row['product_id']][]=$row;
    $ids=[];
    foreach($groups as $product=>$moves){
        $originals=[];$reversals=[];$valid=$product>0;
        $seen=[];
        foreach($moves as $row){
            $id=(int)$row['id'];$bin=(int)$row['bin_id'];$line=(int)$row['source_line_id'];
            $qty=(int)$row['qty_change'];$batch=(int)$row['opening_batch_id'];$loc=(int)$row['location_id'];
            if($id<1||$bin<1||$line<1||$batch<1||$loc<1||(int)$row['opening_location_id']!==$loc||isset($seen[$id])){
                $valid=false;break;
            }
            $seen[$id]=true;
            if($row['source_type']==='opening_balance'&&$row['movement_type']==='opening_balance'&&(int)$row['source_id']===$batch&&$qty>0){
                $originals[$id]=$row;
            }elseif($row['source_type']==='product_delete'&&$row['movement_type']==='opening_reversal'&&(int)$row['source_id']===$product&&$qty<0&&
                (string)$row['deleted_reference']!==''&&(string)$row['reference_no']===(string)$row['deleted_reference']&&
                preg_match('/^Controlled product removal; reverses opening stock movement #([1-9][0-9]*)\./D',(string)$row['notes'],$match)){
                $originalId=(int)$match[1];
                if(isset($reversals[$originalId])){$valid=false;break;}
                $reversals[$originalId]=$row;
            }else{$valid=false;break;}
        }
        if(!$valid||!$originals||count($originals)!==count($reversals))continue;
        foreach($originals as $id=>$row){
            $rev=$reversals[$id]??null;
            if(!$rev||(int)$rev['id']<=$id||(int)$rev['bin_id']!==(int)$row['bin_id']||
               (int)$rev['source_line_id']!==(int)$row['source_line_id']||
               (int)$rev['qty_change']!==-(int)$row['qty_change']){$valid=false;break;}
        }
        if($valid)foreach($moves as $row)$ids[]=(int)$row['id'];
    }
    sort($ids,SORT_NUMERIC);
    return $ids;
}
function rs8_history_neutralized_ids(): array {
    $ids=rs8_history_effective_excluded_ids(all(rs8_history_effective_candidates_sql()));
    if(rs8_history_opening_removals_ready())$ids=array_merge($ids,rs8_history_opening_removal_verified_ids(all(rs8_history_opening_candidate_sql())));
    $ids=array_values(array_unique($ids));sort($ids,SORT_NUMERIC);
    return $ids;
}
/** Date-only filters use the exclusive NEXT calendar date, not a timestamp
 * string; this applies identically to DATE columns and DATE() fallbacks. */
function rs8_history_end_date(array $window): string {
    return substr((string)$window['end_exclusive'],0,10);
}

/** IDs are derived from the authorized physical ledger, never request input. */
function rs8_history_exclusion_sql(string $alias,array $ids): string {
    $safe=array_values(array_filter(array_map('intval',$ids),static fn(int $id):bool=>$id>0));
    return $safe?$alias.'.id NOT IN ('.implode(',',$safe).')':'1=1';
}
/** The selected row remains visible. Only its contribution to the corrected
 * balance is neutralized; the original posted quantity is retained. Audit
 * event IDs may collide with movement IDs, so always check the event flag. */
function rs8_history_neutralized_sql(array $ids): string {
    return $ids?'(m.history_is_event=0 AND NOT ('.rs8_history_exclusion_sql('m',$ids).'))':'0';
}
function rs8_history_effective_qty_sql(array $ids): string {
    return 'CASE WHEN m.history_is_event=1 OR '.rs8_history_neutralized_sql($ids).' THEN 0 ELSE m.qty_change END';
}
function rs8_history_description(): string {
    return 'All movements and cancellations are shown in Document Date order. Corrected balances retrospectively exclude fully reversed pairs across all dates. Original posted quantities and historical ledger balances are retained in the export. Receiving, Releasing, Returns, Audit, Adjustments and Transfers use the same rules. Verified controlled opening-stock removals are also neutralized.';
}
