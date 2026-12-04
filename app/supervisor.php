<?php
declare(strict_types=1);
require_once __DIR__.'/transaction_void_v701.php';
require_once __DIR__.'/unposted_cancellation_v714.php';
/** Admin-only approval queue and posted voids; assigned Supervisors may cancel unposted receipts/releases on the original record. */
function rs8_can_review_cancellation(): bool { return is_role('admin'); }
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
/** Call ONLY inside tx(). Recheck scope, locked state and role before applying. */
function rs8_cancel_apply(string $kind,int $id,string $reason,string $operation='legacy',int $requestId=0,array $resolution=[]): void {
    require_role('admin','warehouse_supervisor');
    if(strlen(trim($reason))<8 || strlen($reason)>500)throw new RuntimeException('A cancellation reason of 8–500 characters is required.');
    $row=rs8_cancel_lock_and_validate($kind,$id,$operation);
    rs8_cancel_location($kind,$id);
    if(!is_role('admin')&&!rs8_supervisor_direct_cancel_allowed($kind,$row,$operation))throw new RuntimeException('Only Admin can approve a posted void or other controlled cancellation.');
    if($operation==='stock_void'){rs8_void_apply($kind,$row,$reason,$requestId,$resolution);return;}
    if(($kind==='receiving'&&in_array($row['status'],['expected','counted'],true))||($kind==='outbound'&&in_array($row['status'],['requested','approved','picking','checked'],true)))rs8_assert_unposted_cancel($kind,$row,$operation);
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
    if($kind==='adjustment')throw new RuntimeException('Use the Inventory Adjustment batch cancellation action.');
    $reason=req('cancel_reason',500);if(strlen($reason)<8)throw new RuntimeException('Explain the cancellation in at least eight characters.');
    $operation=(string)($_POST['cancel_operation']??'legacy');
    if(!in_array($operation,['legacy','stock_void'],true))throw new RuntimeException('Invalid cancellation operation.');
    if($operation==='stock_void' && ($_POST['confirm_stock_void']??'')!=='yes')throw new RuntimeException('Review the supporting documents and confirm the correct void resolution first.');
    $location=rs8_cancel_location($kind,$id);
    $direct=($_POST['cancel_direct']??'')==='yes';
    $expected=$_POST['cancel_expected_status']??null;
    if($expected!==null&&(!is_string($expected)||strlen($expected)>24))throw new RuntimeException('Invalid original document status. Reload and retry.');
    if($direct&&$expected===null)throw new RuntimeException('Reload the document before direct cancellation.');
    $autoApprove=tx(function()use($kind,$id,$reason,$location,$operation,$direct,$expected){
        $row=rs8_cancel_lock_and_validate($kind,$id,$operation);
        if($expected!==null&&(string)$row['status']!==$expected)throw new RuntimeException('Document status changed. Reload the original record before cancelling.');
        if(rs8_cancel_location($kind,$id)!==$location)throw new RuntimeException('Warehouse changed while requesting cancellation. Reload and resubmit.');
        $supervisorDirect=rs8_supervisor_direct_cancel_allowed($kind,$row,$operation);
        if($direct){
            if(!is_role('admin')&&!$supervisorDirect)throw new RuntimeException('Direct cancellation is not authorized for this document.');
            rs8_assert_unposted_cancel($kind,$row,$operation);
        }
        $autoApprove=rs8_can_review_cancellation()||$supervisorDirect;
        if($supervisorDirect)rs8_assert_unposted_cancel($kind,$row,$operation);
        if($operation==='stock_void')rs8_void_plan($kind,$row);
        $key=$kind.':'.$id;
        $pending=one("SELECT * FROM cancellation_requests WHERE record_type=? AND record_id=? AND status='pending' FOR UPDATE",[$kind,$id]);
        if($pending){
            if(!$supervisorDirect||!$direct||!rs8_unposted_pending_reusable($pending,$kind,$row))throw new RuntimeException('An existing cancellation request needs Admin review in Supervisor Approvals.');
            // Retain the original requester/reason; the Supervisor decision is separate.
            $requestId=(int)$pending['id'];
            rs8_cancel_apply($kind,$id,$reason,$operation,$requestId);
            q("UPDATE cancellation_requests SET status='approved',active_key=NULL,reviewed_by=?,review_note=?,reviewed_at=NOW() WHERE id=? AND status='pending'",[u_id(),$reason,$requestId]);
            audit_event('cancellation_approve',$kind,$id,'Existing request #'.$requestId.' approved by assigned Supervisor before posting. '.$reason);
            return true;
        }
        if(one('SELECT id FROM cancellation_requests WHERE active_key=?',[$key]))throw new RuntimeException('A cancellation request already exists. Admin must resolve it in Supervisor Approvals.');
        if(rs8_void_schema_ready())q("INSERT INTO cancellation_requests(record_type,record_id,location_id,reason,status,active_key,requested_by,operation,requested_status) VALUES(?,?,?,?,'pending',?,?,?,?)",[$kind,$id,$location,$reason,$key,u_id(),$operation,rs8_void_status($kind,$row)]);
        else q("INSERT INTO cancellation_requests(record_type,record_id,location_id,reason,status,active_key,requested_by) VALUES(?,?,?,?,'pending',?,?)",[$kind,$id,$location,$reason,$key,u_id()]);
        $requestId=(int)db()->lastInsertId();
        if($requestId<1)throw new RuntimeException('Could not identify the cancellation request.');
        $actor=$supervisorDirect?'Assigned Supervisor':'Admin';
        audit_event('cancellation_requested',$kind,$id,($autoApprove?$actor.' submission (automatic approval requested)':'Pending Admin review').' ('.$operation.'); warehouse #'.$location.'; '.$reason);
        if($autoApprove){
            $resolution=$operation==='stock_void'?$_POST:[];
            rs8_cancel_apply($kind,$id,$reason,$operation,$requestId,$resolution);
            $note='Automatically approved by '.$actor.' at submission.'.($supervisorDirect?' Unposted cancellation; no physical stock movement.':'');
            if($operation==='stock_void')$note=rs8_void_resolution_note(rs8_void_resolution_mode($resolution),$note);
            q("UPDATE cancellation_requests SET status='approved',active_key=NULL,reviewed_by=?,review_note=?,reviewed_at=NOW() WHERE id=?",[u_id(),$note,$requestId]);
            audit_event('cancellation_approve',$kind,$id,'Cancellation request #'.$requestId.' automatically approved by '.$actor.' (requester and reviewer).');
        }
        return $autoApprove;
    });
    flash('success',$autoApprove?'Cancellation / void approved and applied. Original records and stock history are retained.':'Cancellation request submitted for Admin approval.');
    jump(url(rs8_cancel_catalog()[$kind]['page'],['id'=>$id]));
}
function action_cancellation_review(): void {
    require_role('admin');rs8_require_supervisor_upgrade();
    $id=valid_id($_POST['id']??null);$decision=req('decision',16);
    if(!in_array($decision,['approve','reject'],true))throw new RuntimeException('Choose Approve or Reject.');
    $note=req('review_note',500);if(strlen($note)<8)throw new RuntimeException('Explain your decision in at least eight characters.');
    tx(function()use($id,$decision,$note){
        $item=one('SELECT * FROM cancellation_requests WHERE id=? FOR UPDATE',[$id])??throw new RuntimeException('Review request not found.');
        // Server-side approval authorization; never trust the dropdown filter or posted warehouse.
        assert_location_visible((int)$item['location_id']);
        if($item['status']!=='pending')throw new RuntimeException('This request has already been reviewed.');
        if(function_exists('rs8_adjustment_is_group_request')&&rs8_adjustment_is_group_request($item)){
            rs8_adjustment_review_group_cancel_locked($item,$decision,$note,$_POST);return;
        }
        $ownRequest=(int)$item['requested_by']===u_id();
        $operation=(string)($item['operation']??'legacy');
        // Existing pending requests, including an Admin's own request, remain reviewable.
        if(rs8_cancel_location((string)$item['record_type'],(int)$item['record_id'])!==(int)$item['location_id'])throw new RuntimeException('The document warehouse changed since this approval was requested. Escalate to Admin.');
        if($decision==='approve'){
            $row=rs8_cancel_lock_and_validate((string)$item['record_type'],(int)$item['record_id'],$operation);
            if(!empty($item['requested_status']) && rs8_void_status((string)$item['record_type'],$row)!==$item['requested_status'])throw new RuntimeException('Transaction status changed after request. Reject it and submit a fresh request.');
            if($operation==='stock_void' && ($_POST['confirm_stock_void_review']??'')!=='yes')throw new RuntimeException('Review the supporting documents and confirm the correct void resolution.');
            $resolution=$operation==='stock_void'?$_POST:[];
            rs8_cancel_apply((string)$item['record_type'],(int)$item['record_id'],(string)$item['reason'],$operation,$id,$resolution);
            if($operation==='stock_void')$note=rs8_void_resolution_note(rs8_void_resolution_mode($resolution),$note);
        }
        q("UPDATE cancellation_requests SET status=?,active_key=NULL,reviewed_by=?,review_note=?,reviewed_at=NOW() WHERE id=?",[$decision==='approve'?'approved':'rejected',u_id(),$note,$id]);
        audit_event('cancellation_'.$decision,(string)$item['record_type'],(int)$item['record_id'],'Cancellation request #'.$id.' reviewed by Admin'.($ownRequest?' (ADMIN OWN REQUEST)':'').'; '.$note);
    });
    flash('success',$decision==='approve'?'Approved and applied. The selected resolution and any stock movements are recorded; record-only and DR-only voids do not change stock.':'Cancellation rejected. Original transaction remains unchanged.');
    jump(url('approvals').'#cancellation-requests');
}
function rs8_cancel_form(string $kind,int $id,string $label='Submit cancellation for approval',?array $document=null): string {
    if(!can_transact())return '';
    if(!rs8_supervisor_schema_ready())return '<p class="alert warning">Cancellation approval workflow requires the v6.14 Database Upgrade (Admin only).</p>';
    if($document===null&&in_array($kind,['receiving','outbound'],true)){
        $table=$kind==='receiving'?'receivings':'outbounds';
        $document=one('SELECT * FROM '.$table.' WHERE id=?',[$id]);
    }
    $unposted=$document!==null&&rs8_unposted_cancel_state($kind,$document);
    $supervisorDirect=$document!==null&&rs8_supervisor_direct_cancel_allowed($kind,$document);
    $direct=$unposted&&(is_role('admin')||$supervisorDirect);
    $pending=one("SELECT * FROM cancellation_requests WHERE record_type=? AND record_id=? AND status='pending' LIMIT 1",[$kind,$id]);
    if($pending&&!($supervisorDirect&&rs8_unposted_pending_reusable($pending,$kind,$document))){
        $link=rs8_can_review_cancellation() ? ' <a class="btn secondary small-btn" href="'.h(url('approvals',['cancellation'=>(int)$pending['id']])).'#cancellation-request-'.(int)$pending['id'].'">Review cancellation request &rarr;</a>' : ' <a class="table-link" href="'.h(url('approvals',['cancellation'=>(int)$pending['id']])).'#cancellation-request-'.(int)$pending['id'].'">View request status &rarr;</a>';
        return '<div class="alert warning rs8-pending-cancellation"><strong>Cancellation request #'.(int)$pending['id'].' is pending.</strong> The document is unchanged until an authorized decision.'.$link.'</div>';
    }
    $s=form_open('cancellation_request',$unposted?'stack-form rs8-unposted-cancel-form':'stack-form');
    if($direct)$s=str_replace('<form ','<form data-confirm="Cancel this unposted document? Confirm that physical goods are correctly accounted for and no dispatch or receipt posting needs reversal. This document cannot be approved afterwards." ',$s);
    if($pending)$s.='<p class="note">Resolve existing cancellation request #'.(int)$pending['id'].' directly. The original requester and reason are retained.</p>';
    $s.='<input type="hidden" name="record_type" value="'.h($kind).'"><input type="hidden" name="id" value="'.$id.'">';
    if($document!==null)$s.='<input type="hidden" name="cancel_expected_status" value="'.h($document['status']).'">';
    if($direct)$s.='<input type="hidden" name="cancel_direct" value="yes">';
    $s.='<label class="field"><span>'.($unposted?'Reason for cancellation (required)':'Reason for cancellation / void (required)').'</span><textarea name="cancel_reason" required minlength="8" maxlength="500" rows="2" placeholder="Enter cancellation reason..."></textarea>'.($unposted?'':'<small class="rs8-cancel-reason-help">Enter at least 8 characters to enable the action.</small>').'</label>';
    $admin=rs8_can_review_cancellation();
    $s.='<p class="note">'.($direct?($kind==='outbound'?'No stock deduction. Reservations are released; return any picked goods to their correct bins.':'No stock addition. Ensure received goods are correctly accounted for.'):($admin?'Admin submission is approved and applied immediately after validation. A dispatched DR-only void does not restore stock.':'Request only; stock and document status do not change until an Admin approves.')).'</p>';
    return $s.'<p class="rs8-void-form-message" data-void-form-message role="status" aria-live="polite" data-state="waiting">'.($unposted?'Enter at least 8 characters to enable cancellation.':'Enter a reason (at least 8 characters) to continue.').'</p><button class="btn danger" type="submit" data-cancel-submit disabled>'.h($direct?'Cancel document':($admin?'Approve and cancel / void now':$label)).'</button></form>';
}


/** Compact, independent form placed beside the current approval controls. */
function rs8_unposted_cancel_panel(string $kind,array $document): string {
    if(!can_transact()||!rs8_unposted_cancel_state($kind,$document))return '';
    $direct=is_role('admin')||rs8_supervisor_direct_cancel_allowed($kind,$document);
    return '<section class="rs8-unposted-cancel" aria-label="Cancellation"><div class="rs8-decision-panel-head"><h4>Cancellation</h4><span>'.($direct?'Before stock posting':'Admin review required').'</span></div>'.rs8_cancel_form($kind,(int)$document['id'],'Submit cancellation request',$document).'</section>';
}
