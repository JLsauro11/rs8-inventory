<?php
declare(strict_types=1);

/** Effective history is a retrospective analytical view, never an as-posted
 * audit report. Requesting cancellation-specific filters always opens full history. */
function rs8_history_view(array $input): string {
    if(in_array($input['movement_type']??'', ['cancelled','void_reversal'],true))return 'full';
    return ($input['history_view']??'')==='full'?'full':'effective';
}
/** Fetch only actual physical rows of cancelled Receiving/Releasing documents.
 * Exact warehouse ownership is checked; no record-only evidence is inferred. */
function rs8_history_effective_candidates_sql(): string {
    return "SELECT sm.id,sm.source_type,sm.source_id,sm.product_id,sm.bin_id,sm.movement_type,sm.qty_change,sm.reference_no,sm.created_at
        FROM stock_movements sm JOIN bins sb ON sb.id=sm.bin_id
        LEFT JOIN receivings r ON sm.source_type='receiving' AND r.id=sm.source_id AND r.location_id=sb.location_id
        LEFT JOIN outbounds o ON sm.source_type='outbound' AND o.id=sm.source_id AND o.location_id=sb.location_id
        WHERE ".scope_condition('sb.location_id')."
        AND ((sm.source_type='receiving' AND r.status='cancelled' AND sm.movement_type IN ('receipt','void_reversal'))
          OR (sm.source_type='outbound' AND o.status='cancelled' AND sm.movement_type IN ('dispatch','transfer_out','transfer_in','void_reversal')))
        ORDER BY sm.id";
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
        if($type==='void_reversal')$group['first_reversal']=min($group['first_reversal'],$id);
        elseif(rs8_history_void_original_type((string)$row['source_type'],$type))$group['last_original']=max($group['last_original'],$id);
        else $group['valid']=false;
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
function rs8_history_effective_ids(string $view): array {
    return $view==='effective'?rs8_history_effective_excluded_ids(all(rs8_history_effective_candidates_sql())):[];
}
/** IDs are derived from the authorized physical ledger, never request input. */
function rs8_history_exclusion_sql(string $alias,array $ids): string {
    $safe=array_values(array_filter(array_map('intval',$ids),static fn(int $id):bool=>$id>0));
    return $safe?$alias.'.id NOT IN ('.implode(',',$safe).')':'1=1';
}
function rs8_history_add_view_filter(array &$parts,string $view,array $ids): void {
    if($view!=='effective')return;
    $parts[]='m.history_is_event=0';
    if($ids)$parts[]=rs8_history_exclusion_sql('m',$ids);
}
function rs8_history_view_description(string $view): string {
    return $view==='effective'
      ?'Corrected history by Document Date. Fully reversed pairs and non-stock events are excluded, including later reversals of past postings. Use Full Audit Trail for original records.'
      :'Original postings, cancellations and reversals in Document Date order; all-time cancellation annotations do not change historical balances.';
}
