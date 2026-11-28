<?php
declare(strict_types=1);
require_once __DIR__.'/transaction_void_v701.php';
/** v6.14 controlled cancellation decisions. Only final approval may change a record. */
function rs8_cancel_catalog(): array {
    $catalog=[
        'receiving'=>['table'=>'receivings','page'=>'receiving','label'=>'Receiving / Item Receipt'],
        'outbound'=>['table'=>'outbounds','page'=>'releasing','label'=>'Release / Delivery Receipt'],
        'return'=>['table'=>'return_cases','page'=>'returns','label'=>'Return / Failed Delivery'],
        'audit'=>['table'=>'audits','page'=>'audit','label'=>'Audit / Physical Count'],
        'adjustment'=>['table'=>'inventory_adjustments','page'=>'adjustment','label'=>'Short / Over Adjustment'],
    ];
    if(rs8_void_schema_ready())$catalog['transfer']=['table'=>'transfers','page'=>'transfer','label'=>'Stock Transfer'];
    return $catalog;
}
function rs8_require_supervisor_upgrade(): void {
    if(!rs8_supervisor_schema_ready())throw new RuntimeException('Ask Admin to run the v6.14 Warehouse Supervisor upgrade in System Maintenance before requesting or approving cancellations.');
}
function rs8_cancel_location(string $kind,int $id): int {
    $cat=rs8_cancel_catalog();
    if(!isset($cat[$kind]))throw new RuntimeException('Unsupported cancellation record type.');
    $loc=entity_location_id($cat[$kind]['table'],$id);
    if(!$loc)throw new RuntimeException('Assign a verified warehouse to the document before submitting cancellation.');
    assert_location_visible($loc);
    if($kind==='transfer')assert_location_visible((int)scalar('SELECT b.location_id FROM transfers t JOIN bins b ON b.id=t.to_bin_id WHERE t.id=?',[$id]));
    return $loc;
}
/** Check state under a record lock; no stock movement or form value is trusted. */
function rs8_cancel_lock_and_validate(string $kind,int $id,string $operation='legacy'): array {
    $cat=rs8_cancel_catalog();
    if(!isset($cat[$kind]))throw new RuntimeException('Invalid cancellation category.');
    $row=one('SELECT * FROM '.$cat[$kind]['table'].' WHERE id=? FOR UPDATE',[$id]) ?? throw new RuntimeException('Transaction no longer exists.');
    if($operation==='stock_void'){rs8_void_validate_posted($kind,$row);return $row;}
    if($operation!=='legacy'||$kind==='transfer')throw new RuntimeException('Invalid cancellation operation.');
    if($kind==='receiving') {
        if(!in_array($row['status'],['expected','counted'],true))throw new RuntimeException('Posted receipts require the stock void and reversal request.');
        if(!$row['location_id'])throw new RuntimeException('Assign the receiving warehouse first.');
    } elseif($kind==='outbound') {
        if($row['status']==='cancelled' || (int)$row['dr_voided'])throw new RuntimeException('Delivery request was already cancelled or voided.');
    } elseif($kind==='return') {
        if(!in_array($row['status'],['requested','authorized','in_transit'],true))throw new RuntimeException('Posted returns require the stock void request. Physically received but unposted returns must be reconciled and posted first.');
    } elseif($kind==='audit') {
        if(!rs8_audit_controls_schema_ready()||!rs8_audit_is_cancellable((string)$row['status']))throw new RuntimeException('Approved or closed audits require the stock void and reversal request.');
        if((int)scalar("SELECT COUNT(*) FROM stock_movements WHERE source_type='audit' AND source_id=? AND movement_type='audit_adjust'",[$id])!==0)throw new RuntimeException('Cannot cancel a count with posted audit adjustments.');
    } elseif($kind==='adjustment') {
        if(!in_array($row['status'],['draft','pending_approval'],true))throw new RuntimeException('Posted adjustments require the stock void and reversal request; closed requests cannot be cancelled.');
    }
    return $row;
}
/** Call ONLY inside tx() and after supervisor/admin authorization and scope validation. */
function rs8_cancel_apply(string $kind,int $id,string $reason,string $operation='legacy',int $requestId=0): void {
    if(strlen(trim($reason))<8 || strlen($reason)>500)throw new RuntimeException('A cancellation reason of 8–500 characters is required.');
    $row=rs8_cancel_lock_and_validate($kind,$id,$operation);
    if($operation==='stock_void'){rs8_void_apply($kind,$row,$reason,$requestId);return;}
    if($kind==='receiving') {
        q("UPDATE receivings SET status='cancelled' WHERE id=?",[$id]);
        audit_event('receiving_cancelled','receiving',$id,'Approved unposted cancellation; no stock movement. Reason: '.$reason);
    } elseif($kind==='outbound') {
        if(in_array($row['status'],['requested','approved','picking','checked'],true)) {
            q("UPDATE outbounds SET status='cancelled',dr_void_reason=?,dr_voided_by=?,dr_voided_at=NOW() WHERE id=?",[$reason,u_id(),$id]);
            audit_event('request_cancelled','outbound',$id,'Approved cancellation; unshipped reservation released. '.$reason);
        } else {
            q('UPDATE outbounds SET dr_voided=1,dr_void_reason=?,dr_voided_by=?,dr_voided_at=NOW() WHERE id=?',[$reason,u_id(),$id]);
            audit_event('dr_void_after_dispatch','outbound',$id,'Approved DR void; physical stock NOT returned. '.$reason);
        }
    } elseif($kind==='return') {
        q("UPDATE return_cases SET status='cancelled',claim_notes=CONCAT(COALESCE(claim_notes,''),'\\nCancelled: ',?) WHERE id=?",[$reason,$id]);
        audit_event('return_cancelled','return',$id,$reason.'; no stock movement');
    } elseif($kind==='audit') {
        q("UPDATE audits SET status='cancelled',cancel_reason=?,cancelled_by=?,cancelled_at=NOW() WHERE id=? AND status IN ('counting','investigating','pending_approval')",[$reason,u_id(),$id]);
        audit_event('audit_cancelled','audit',$id,$reason.'; no stock movement');
    } elseif($kind==='adjustment') {
        q("UPDATE inventory_adjustments SET status='cancelled',active_key=NULL,cancel_reason=?,cancelled_by=?,cancelled_at=NOW() WHERE id=?",[$reason,u_id(),$id]);
        audit_event('adjustment_cancelled','adjustment',$id,$reason.'; no stock movement');
    }
}
function action_cancellation_request(): void {
    require_role('admin','warehouse_supervisor','admin_officer');rs8_require_supervisor_upgrade();
    $kind=req('record_type',24);$id=valid_id($_POST['id']??null);
    $reason=req('cancel_reason',500);if(strlen($reason)<8)throw new RuntimeException('Explain the cancellation in at least eight characters.');
    $operation=(string)($_POST['cancel_operation']??'legacy');
    if(!in_array($operation,['legacy','stock_void'],true))throw new RuntimeException('Invalid cancellation operation.');
    if($operation==='stock_void' && ($_POST['confirm_stock_void']??'')!=='yes')throw new RuntimeException('Verify physical stock and confirm the exact reversal first.');
    $location=rs8_cancel_location($kind,$id);
    tx(function()use($kind,$id,$reason,$location,$operation){
        $row=rs8_cancel_lock_and_validate($kind,$id,$operation);
        if($operation==='stock_void')rs8_void_plan($kind,$row);
        if(rs8_cancel_location($kind,$id)!==$location)throw new RuntimeException('Warehouse changed while requesting cancellation. Reload and resubmit.');
        $key=$kind.':'.$id;
        if(one('SELECT id FROM cancellation_requests WHERE active_key=?',[$key]))throw new RuntimeException('A cancellation request is already awaiting Supervisor or Admin approval.');
        if(rs8_void_schema_ready())q("INSERT INTO cancellation_requests(record_type,record_id,location_id,reason,status,active_key,requested_by,operation,requested_status) VALUES(?,?,?,?,'pending',?,?,?,?)",[$kind,$id,$location,$reason,$key,u_id(),$operation,rs8_void_status($kind,$row)]);
        else q("INSERT INTO cancellation_requests(record_type,record_id,location_id,reason,status,active_key,requested_by) VALUES(?,?,?,?,'pending',?,?)",[$kind,$id,$location,$reason,$key,u_id()]);
        audit_event('cancellation_requested',$kind,$id,'Pending Supervisor OR Admin review ('.$operation.'); warehouse #'.$location.'; '.$reason);
    });
    flash('success','Cancellation request submitted for Warehouse Supervisor OR Admin review. Admin can review all warehouses, even those without an assigned Supervisor.');
    jump(url(rs8_cancel_catalog()[$kind]['page'],['id'=>$id]));
}
function action_cancellation_review(): void {
    require_role('admin','warehouse_supervisor');rs8_require_supervisor_upgrade();
    $id=valid_id($_POST['id']??null);$decision=req('decision',16);
    if(!in_array($decision,['approve','reject'],true))throw new RuntimeException('Choose Approve or Reject.');
    $note=req('review_note',500);if(strlen($note)<8)throw new RuntimeException('Explain your decision in at least eight characters.');
    tx(function()use($id,$decision,$note){
        $item=one('SELECT * FROM cancellation_requests WHERE id=? FOR UPDATE',[$id])??throw new RuntimeException('Review request not found.');
        // Server-side approval authorization; never trust the dropdown filter or posted warehouse.
        assert_location_visible((int)$item['location_id']);
        if($item['status']!=='pending')throw new RuntimeException('This request has already been reviewed.');
        $ownRequest=(int)$item['requested_by']===u_id();
        $operation=(string)($item['operation']??'legacy');
        $adminOwnReceiving=$ownRequest && is_role('admin') && $item['record_type']==='receiving' && $operation!=='stock_void';
        if($ownRequest && !$adminOwnReceiving)throw new RuntimeException('Separation of duties: only Admin may review their own unposted receiving cancellation. Supervisor self-review is not permitted.');
        if($adminOwnReceiving) {
            if(($_POST['admin_self_review']??'')!=='yes')throw new RuntimeException('Confirm the Admin self-review exception before approving or rejecting your own receiving cancellation.');
            if(strlen(trim($note))<20)throw new RuntimeException('Admin self-review requires at least 20 characters explaining the independent checks or supporting evidence.');
        }

        if(rs8_cancel_location((string)$item['record_type'],(int)$item['record_id'])!==(int)$item['location_id'])throw new RuntimeException('The document warehouse changed since this approval was requested. Escalate to Admin.');
        if($decision==='approve'){
            $row=rs8_cancel_lock_and_validate((string)$item['record_type'],(int)$item['record_id'],$operation);
            if(!empty($item['requested_status']) && rs8_void_status((string)$item['record_type'],$row)!==$item['requested_status'])throw new RuntimeException('Transaction status changed after request. Reject it and submit a fresh request.');
            if($operation==='stock_void' && ($_POST['confirm_stock_void_review']??'')!=='yes')throw new RuntimeException('Independently verify physical quantities and confirm the stock reversal.');
            rs8_cancel_apply((string)$item['record_type'],(int)$item['record_id'],(string)$item['reason'],$operation,$id);
        }
        q("UPDATE cancellation_requests SET status=?,active_key=NULL,reviewed_by=?,review_note=?,reviewed_at=NOW() WHERE id=?",[$decision==='approve'?'approved':'rejected',u_id(),$note,$id]);
        audit_event('cancellation_'.$decision,(string)$item['record_type'],(int)$item['record_id'],'Cancellation request #'.$id.' reviewed by Supervisor/Admin'.($adminOwnReceiving?' (ADMIN SELF-REVIEW EXCEPTION)':'').'; '.$note);
        if($adminOwnReceiving)audit_event('cancellation_admin_self_review','receiving',(int)$item['record_id'],'Admin self-review decision '.$decision.' for cancellation #'.$id.'; '.$note);
    });
    flash('success',$decision==='approve'?'Approved and applied. Verified stock reversals are recorded in the ledger; a document-only void does not restore stock.':'Cancellation rejected. Original transaction remains unchanged.');
    jump(url('approvals'));
}
function rs8_cancel_form(string $kind,int $id,string $label='Submit cancellation for approval'): string {
    if(!can_transact())return '';
    if(!rs8_supervisor_schema_ready())return '<p class="alert warning">Cancellation approval workflow requires the v6.14 Database Upgrade (Admin only).</p>';
    $pending=one("SELECT id,reason,requested_by FROM cancellation_requests WHERE record_type=? AND record_id=? AND status='pending' LIMIT 1",[$kind,$id]);
    if($pending){
        $link=can_supervise() ? ' <a class="btn secondary small-btn" href="'.h(url('approvals',['cancellation'=>(int)$pending['id']])).'#cancellation-request-'.(int)$pending['id'].'">Review cancellation request &rarr;</a>' : ' <a class="table-link" href="'.h(url('approvals',['cancellation'=>(int)$pending['id']])).'#cancellation-request-'.(int)$pending['id'].'">View request status &rarr;</a>';
        return '<div class="alert warning rs8-pending-cancellation"><strong>Cancellation request #'.(int)$pending['id'].' is pending.</strong> The document is unchanged until an authorized decision.'.$link.'</div>';
    }
    $s=form_open('cancellation_request','stack-form');
    $s.='<input type="hidden" name="record_type" value="'.h($kind).'"><input type="hidden" name="id" value="'.$id.'">';
    $s.='<label class="field"><span>Reason for Supervisor / Admin review</span><textarea name="cancel_reason" required minlength="8" maxlength="500" rows="3" placeholder="Explain why this unposted record must be cancelled, or why this dispatched DR must be voided."></textarea></label>';
    $s.='<p class="note">Request only; stock and document status do not change. An assigned Warehouse Supervisor OR an Admin from any warehouse may approve. Admin can also review warehouses without a Supervisor; own unposted Receiving requests require explicit audit confirmation.</p>';
    return $s.'<button class="btn danger" type="submit">'.h($label).'</button></form>';
}
