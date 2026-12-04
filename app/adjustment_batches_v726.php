<?php
declare(strict_types=1);
/** Stable batch anchor, immutable per-item ledger identities. */
function rs8_adjustment_batch_schema_ready(): bool {
    try {
        return (int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='inventory_adjustments' AND COLUMN_NAME='batch_id' AND DATA_TYPE='int' AND COLUMN_TYPE LIKE '%unsigned%' AND IS_NULLABLE='YES'")===1
            && (int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='inventory_adjustments' AND INDEX_NAME='idx_adjustment_batch' AND COLUMN_NAME='batch_id' AND SEQ_IN_INDEX=1")===1;
    }catch(Throwable $e){return false;}
}
function rs8_adjustment_require_batch_schema(): void {
    rs8_require_adjustments();
    if(!rs8_adjustment_batch_schema_ready())throw new RuntimeException('Install v7.26 Inventory Adjustment Batches in System Maintenance before processing adjustments.');
}
function rs8_adjustment_group_key(array $r): int {return (int)($r['batch_id']??0)?: (int)$r['id'];}
function rs8_adjustment_group_records(array $rows): array {
    $groups=[];foreach($rows as $r)$groups[rs8_adjustment_group_key($r)][]=$r;
    foreach($groups as &$group)usort($group,static fn($x,$y)=>(int)$x['id']<=>(int)$y['id']);
    unset($group);return $groups;
}
function rs8_adjustment_group_validate(array $rows,int $anchor): void {
    if(!$rows||count($rows)>50||(int)$rows[0]['id']!==$anchor)throw new RuntimeException('Invalid batch identity. Ask Admin to review the records.');
    $first=$rows[0];$products=[];
    foreach($rows as $r){
        foreach(['location_id','bin_id','created_by','status','document_date','creation_date','document_number','reason'] as $k)
            if(($r[$k]??null)!==($first[$k]??null))throw new RuntimeException('The selected batch has inconsistent records. No changes applied.');
        $pid=(int)$r['product_id'];if(isset($products[$pid]))throw new RuntimeException('Duplicate products in a batch are not permitted.');$products[$pid]=true;
    }
}
function rs8_adjustment_group_rows(int $id,bool $lock=false): array {
    $row=rs8_adjustment_visible($id,$lock);$anchor=rs8_adjustment_group_key($row);
    $rows=empty($row['batch_id'])?[$row]:all('SELECT * FROM inventory_adjustments WHERE batch_id=? ORDER BY id'.($lock?' FOR UPDATE':''),[$anchor]);
    foreach($rows as $r)assert_location_visible((int)$r['location_id']);
    rs8_adjustment_group_validate($rows,$anchor);return $rows;
}
function rs8_adjustment_group_pending(array $rows,bool $lock=false): ?array {
    if(!rs8_supervisor_schema_ready())return null;
    $ids=array_map(static fn($r)=>(int)$r['id'],$rows);
    return one("SELECT * FROM cancellation_requests WHERE record_type='adjustment' AND status='pending' AND record_id IN (".implode(',',array_fill(0,count($ids),'?')).") ORDER BY id LIMIT 1".($lock?' FOR UPDATE':''),$ids);
}
function rs8_adjustment_group_no_pending(array $rows): void {
    if(rs8_adjustment_group_pending($rows,true))throw new RuntimeException('A cancellation request is pending for this batch. Resolve it first.');
}
function rs8_adjustment_group_assign(array $ids): int {
    sort($ids,SORT_NUMERIC);$anchor=$ids[0];
    foreach($ids as $id)q('UPDATE inventory_adjustments SET batch_id=? WHERE id=? AND batch_id IS NULL',[$anchor,$id]);
    return $anchor;
}
/** Explicit legacy grouping; never infer identity based on repeated document numbers. */
function rs8_adjustment_group_legacy_locked(array $ids): int {
    require_role('admin');
    if(count($ids)<2)throw new RuntimeException('Select at least two old ungrouped records from the same original submission.');
    sort($ids,SORT_NUMERIC);$rows=[];
    foreach($ids as $id){
        $r=rs8_adjustment_visible($id,true);
        if(!empty($r['batch_id'])||!in_array($r['status'],['draft','pending_approval'],true)||empty($r['document_number']))throw new RuntimeException('Only ungrouped Draft or Pending Approval records with the same Document # can be linked.');
        if(one("SELECT id FROM stock_movements WHERE source_type='adjustment' AND source_id=? LIMIT 1",[$id]))throw new RuntimeException('A selected record has a stock movement; grouping blocked.');
        $rows[]=$r;
    }
    rs8_adjustment_group_validate($rows,$ids[0]);rs8_adjustment_group_no_pending($rows);
    $anchor=rs8_adjustment_group_assign($ids);
    audit_event('adjustment_batch_grouped','adjustment',$anchor,'Admin explicitly linked existing adjustment IDs: '.implode(',',$ids).'; no stock change.');
    return $anchor;
}
function rs8_adjustment_group_process_locked(int $id,string $operation,string $note=''): int {
    if($operation==='submit')require_role('warehouse_supervisor');
    elseif(in_array($operation,['approve','direct_post','reject'],true))require_role('admin');
    else throw new RuntimeException('Invalid batch operation.');
    $rows=rs8_adjustment_group_rows($id,true);rs8_adjustment_group_no_pending($rows);
    foreach($rows as $r){
        $rid=(int)$r['id'];
        try{
            if($operation==='submit')rs8_adjustment_submit_locked($rid);
            elseif($operation==='reject'){
                if($r['status']!=='pending_approval'||strlen(trim($note))<8)throw new RuntimeException('Pending Approval and a rejection reason of at least 8 characters are required.');
                q("UPDATE inventory_adjustments SET status='rejected',active_key=NULL,reviewed_by=?,review_note=?,reviewed_at=NOW() WHERE id=?",[u_id(),$note,$rid]);
                audit_event('adjustment_rejected','adjustment',$rid,$note.'; no stock change');
            }else rs8_adjustment_approve_locked($rid,$note,$operation==='direct_post');
        }catch(RuntimeException $err){if($err instanceof PDOException)throw $err;throw new RuntimeException($r['doc_no'].': '.$err->getMessage().' Entire batch rolled back.',0,$err);}
    }
    return count($rows);
}
/** The caller owns one DB transaction. Reuse original reversal engine for all item lines. */
function rs8_adjustment_group_apply_cancel(array $rows,string $reason,int $requestId,array $input): void {
    require_role('admin');$posted=$rows[0]['status']==='posted';
    foreach($rows as $r){
        $rid=(int)$r['id'];
        if($posted){
            $tokens=$input['batch_void_token']??null;
            if(!is_array($tokens)||!is_string($tokens[$rid]??null))throw new RuntimeException('Reload the batch and review every stock reversal preview.');
            rs8_void_apply('adjustment',$r,$reason,$requestId,['void_mode'=>'reverse','void_preview_token'=>$tokens[$rid],'void_count'=>$input['void_count']??[]]);
        }else{
            if(one("SELECT id FROM stock_movements WHERE source_type='adjustment' AND source_id=? LIMIT 1",[$rid]))throw new RuntimeException('An unposted adjustment has a ledger movement; cancellation blocked.');
            rs8_cancel_apply('adjustment',$rid,$reason,'legacy',$requestId);
        }
    }
}
function rs8_adjustment_group_cancel_locked(int $id,string $reason,array $input): array {
    require_role('admin','warehouse_supervisor');rs8_require_supervisor_upgrade();
    if(!rs8_void_schema_ready())throw new RuntimeException('Complete the stock void database upgrade first.');
    $rows=rs8_adjustment_group_rows($id,true);$first=$rows[0];$anchor=(int)$first['id'];
    if(!in_array($first['status'],['draft','pending_approval','posted'],true))throw new RuntimeException('Only active adjustment batches can be cancelled.');
    if(($input['expected_status']??null)!==$first['status'])throw new RuntimeException('Batch status changed. Reload and review the latest record.');
    if(strlen(trim($reason))<8||strlen($reason)>500||($input['confirm_group_cancel']??'')!=='yes')throw new RuntimeException('Enter a cancellation reason and confirm the entire batch.');
    rs8_adjustment_group_no_pending($rows);
    $posted=$first['status']==='posted';$operation=$posted?'stock_void':'legacy';
    foreach($rows as $r)rs8_cancel_lock_and_validate('adjustment',(int)$r['id'],$operation);
    if(empty($first['batch_id']))rs8_adjustment_group_assign([$anchor]);
    q("INSERT INTO cancellation_requests(record_type,record_id,location_id,reason,status,active_key,requested_by,operation,requested_status) VALUES('adjustment',?,?,?,'pending',?,?,?,?)",[$anchor,(int)$first['location_id'],$reason,'adjustment:'.$anchor,u_id(),$operation,$first['status']]);
    $requestId=(int)db()->lastInsertId();if($requestId<1)throw new RuntimeException('Could not identify cancellation request.');
    audit_event('cancellation_requested','adjustment',$anchor,'Batch cancellation #'.$requestId.'; '.count($rows).' item(s); '.$reason);
    $direct=is_role('admin');
    if($direct){
        rs8_adjustment_group_apply_cancel($rows,$reason,$requestId,$input);
        $note='Admin directly cancelled the entire adjustment batch.';
        if($posted)$note=rs8_void_resolution_note('reverse',$note);
        q("UPDATE cancellation_requests SET status='approved',active_key=NULL,reviewed_by=?,review_note=?,reviewed_at=NOW() WHERE id=?",[u_id(),$note,$requestId]);
        audit_event('cancellation_approve','adjustment',$anchor,'Batch cancellation #'.$requestId.' directly applied by Admin.');
    }
    return [$anchor,$direct];
}
function rs8_adjustment_is_group_request(array $request): bool {
    if(($request['record_type']??'')!=='adjustment'||!rs8_adjustment_batch_schema_ready())return false;
    $row=one('SELECT id,batch_id FROM inventory_adjustments WHERE id=?',[(int)$request['record_id']]);
    return $row&&!empty($row['batch_id'])&&(int)$row['id']===(int)$row['batch_id'];
}
function rs8_adjustment_review_group_cancel_locked(array $request,string $decision,string $note,array $input): void {
    require_role('admin');rs8_adjustment_require_batch_schema();
    $requestId=(int)$request['id'];$anchor=(int)$request['record_id'];
    $rows=rs8_adjustment_group_rows($anchor,true);$first=$rows[0];
    if($request['status']!=='pending'||(int)$first['location_id']!==(int)$request['location_id'])throw new RuntimeException('Cancellation request is no longer valid.');
    if($decision==='approve'){
        if($first['status']!==$request['requested_status']||($input['confirm_stock_void_review']??'')!=='yes')throw new RuntimeException('Confirm the current batch and its cancellation effect before approving.');
        $posted=$first['status']==='posted';
        if($request['operation']!==($posted?'stock_void':'legacy'))throw new RuntimeException('Cancellation operation conflicts with batch status.');
        foreach($rows as $r)rs8_cancel_lock_and_validate('adjustment',(int)$r['id'],(string)$request['operation']);
        rs8_adjustment_group_apply_cancel($rows,(string)$request['reason'],$requestId,$input);
        if($posted)$note=rs8_void_resolution_note('reverse',$note);
    }
    q("UPDATE cancellation_requests SET status=?,active_key=NULL,reviewed_by=?,review_note=?,reviewed_at=NOW() WHERE id=?",[$decision==='approve'?'approved':'rejected',u_id(),$note,$requestId]);
    audit_event('cancellation_'.$decision,'adjustment',$anchor,'Batch cancellation #'.$requestId.' reviewed by Admin; '.$note);
}
function rs8_adjustment_group_void_preview(array $rows): array {
    try{
        $out='<div class="table-wrap"><table class="no-card-table"><thead><tr><th>Item / Bin</th><th>Current PCS</th><th>Reversal</th><th>After reversal</th><th>Actual count (if required)</th></tr></thead><tbody>';
        foreach($rows as $r){
            $rid=(int)$r['id'];$snapshot=rs8_void_snapshot('adjustment',$r);
            foreach($snapshot['lines'] as $line){
                $delta=(int)$line['qty_change'];$target=(int)$line['stock']+$delta;$need=rs8_void_line_requires_count($line);
                $key=rs8_void_line_key((int)$line['product_id'],(int)$line['bin_id']);
                $out.='<tr><td>'.h($line['name']).'<div class="ref-line">'.h($line['bin_label']).'</div><input type="hidden" name="batch_void_token['.$rid.']" value="'.h($snapshot['token']).'"></td><td>'.number_format((int)$line['stock']).'</td><td>'.($delta>0?'+':'').number_format($delta).'</td><td>'.number_format($target).'</td><td>'.($need?'<input type="number" min="0" max="2147483647" step="1" name="void_count['.h($key).']" aria-label="Verified physical count for '.h($line['name']).'" placeholder="Actual PCS">':'Not required').'</td></tr>';
            }
        }
        return ['html'=>$out.'</tbody></table></div><p class="note">If later corrections require a physical count, enter the actual verified quantity. Stock and reservations are checked again on approval.</p>','ready'=>true];
    }catch(Throwable $err){error_log('RS8 adjustment batch reversal preview: '.$err->getMessage());return ['html'=>'<p class="alert warning">Reversal preview unavailable. Reconcile the stock ledger or reload before approving.</p>','ready'=>false];}
}
