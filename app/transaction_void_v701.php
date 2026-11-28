<?php
declare(strict_types=1);

/** Posted corrections append compensating stock movements; original postings are immutable. */
function rs8_void_schema_ready(): bool {
    try {
        return (int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='cancellation_requests' AND COLUMN_NAME IN ('operation','requested_status')")===2
            && str_contains((string)scalar("SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='cancellation_requests' AND COLUMN_NAME='record_type'"),"'transfer'")
            && str_contains((string)scalar("SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='stock_movements' AND COLUMN_NAME='movement_type'"),"'void_reversal'");
    } catch(Throwable $e){return false;}
}
function rs8_notification_dismiss_ready(): bool {
    try{return (int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='notification_reads' AND COLUMN_NAME='dismissed_at'")===1;}catch(Throwable $e){return false;}
}
function rs8_v701_schema_ready(): bool {return rs8_void_schema_ready() && rs8_notification_dismiss_ready();}
function rs8_void_transfer_status(int $id): string {
    if(!rs8_void_schema_ready())return 'posted';
    return one("SELECT id FROM cancellation_requests WHERE record_type='transfer' AND record_id=? AND operation='stock_void' AND status='approved' LIMIT 1",[$id])?'cancelled':'posted';
}
function rs8_void_status(string $kind,array $row): string {
    return $kind==='transfer'?rs8_void_transfer_status((int)$row['id']):(string)$row['status'];
}
function rs8_void_validate_posted(string $kind,array $row): void {
    if(!rs8_void_schema_ready())throw new RuntimeException('Admin must complete the v7.01 database upgrade before voiding a posted transaction.');
    $states=match($kind){
        'receiving','return','adjustment','transfer'=>['posted'],
        'outbound'=>['dispatched','delivered'],
        'audit'=>['approved','closed'],
        default=>[],
    };
    $id=(int)$row['id'];
    if(!in_array(rs8_void_status($kind,$row),$states,true))throw new RuntimeException('Only an active posted transaction may be stock-voided.');
    rs8_cancel_location($kind,$id);
    if($kind==='outbound' && one("SELECT id FROM return_cases WHERE outbound_id=? AND status<>'cancelled' LIMIT 1",[$id]))throw new RuntimeException('A non-cancelled return is linked to this release. Resolve the return first; use a fresh verified correction if goods have already been returned.');
    if(one("SELECT id FROM stock_movements WHERE source_type=? AND source_id=? AND movement_type='void_reversal' LIMIT 1",[$kind,$id]))throw new RuntimeException('Stock was already reversed for this transaction.');
}
/** Validate direction and aggregate by product/bin, optionally retaining movement type for reconciliation. */
function rs8_void_group_movements(string $kind,array $rows,bool $byType=false): array {
    $types=match($kind){
        'receiving'=>['receipt'=>1],
        'outbound'=>['dispatch'=>-1,'transfer_out'=>-1,'transfer_in'=>1],
        'return'=>['return_restock'=>1,'return_packaging'=>1,'return_damaged'=>1,'return_hold'=>1],
        'audit'=>['audit_adjust'=>0],
        'adjustment'=>['adjust_short'=>-1,'adjust_over'=>1],
        'transfer'=>['transfer_out'=>-1,'transfer_in'=>1],
        default=>throw new RuntimeException('Unsupported stock reversal.'),
    };
    $groups=[];
    foreach($rows as $m){
        $product=(int)$m['product_id'];$bin=(int)$m['bin_id'];$qty=(int)$m['qty_change'];$type=(string)$m['movement_type'];
        if($product<1||$bin<1||$qty===0||!array_key_exists($type,$types)||($types[$type]!==0&&($qty<=>0)!==$types[$type]))throw new RuntimeException('Original ledger is inconsistent or already reversed. Reconcile it before voiding.');
        $key=$product.':'.$bin.($byType?':'.$type:'');
        if(!isset($groups[$key]))$groups[$key]=['product_id'=>$product,'bin_id'=>$bin,'qty_change'=>0]+($byType?['movement_type'=>$type]:[]);
        $groups[$key]['qty_change']-=$qty;
    }
    $groups=array_filter($groups,static fn($m)=>$m['qty_change']!==0);
    ksort($groups,SORT_STRING);
    return array_values($groups);
}
/** Compare the immutable posting against the document's saved quantities. */
function rs8_void_expected_movements(string $kind,array $row): array {
    $id=(int)$row['id'];
    switch($kind){
        case 'receiving':
            $sql="SELECT product_id,bin_id,counted_qty AS qty_change,'receipt' AS movement_type FROM receiving_lines WHERE receiving_id=? AND counted_qty<>0";break;
        case 'outbound':
            $expected=all("SELECT product_id,bin_id,-CAST(qty_shipped AS SIGNED) AS qty_change,'dispatch' AS movement_type FROM outbound_lines WHERE outbound_id=? AND qty_shipped>0",[$id]);
            if(($row['workflow_mode']??'legacy')==='prechecked'){
                $expected=array_merge($expected,all("SELECT product_id,bin_id,-CAST(qty_requested AS SIGNED) AS qty_change,'transfer_out' AS movement_type FROM outbound_lines WHERE outbound_id=? AND quality_disposition<>'good'
                    UNION ALL SELECT product_id,quarantine_bin_id,qty_requested,'transfer_in' FROM outbound_lines WHERE outbound_id=? AND quality_disposition<>'good'",[$id,$id]));
            }
            return $expected;
        case 'return':
            $sql="SELECT ol.product_id,rl.bin_id,rl.qty_received AS qty_change,CASE rl.disposition WHEN 'restock' THEN 'return_restock' WHEN 'for_packaging' THEN 'return_packaging' WHEN 'damaged' THEN 'return_damaged' ELSE 'return_hold' END AS movement_type FROM return_lines rl JOIN outbound_lines ol ON ol.id=rl.outbound_line_id WHERE rl.return_id=? AND rl.qty_received>0";break;
        case 'audit':
            $sql="SELECT al.product_id,a.bin_id,CAST(al.counted_qty AS SIGNED)-al.system_qty AS qty_change,'audit_adjust' AS movement_type FROM audit_lines al JOIN audits a ON a.id=al.audit_id WHERE al.audit_id=? AND al.counted_qty<>al.system_qty";break;
        case 'adjustment':
            return [['product_id'=>(int)$row['product_id'],'bin_id'=>(int)$row['bin_id'],'qty_change'=>(int)$row['qty_change'],'movement_type'=>(int)$row['qty_change']<0?'adjust_short':'adjust_over']];
        case 'transfer':
            return [
                ['product_id'=>(int)$row['product_id'],'bin_id'=>(int)$row['from_bin_id'],'qty_change'=>-(int)$row['qty'],'movement_type'=>'transfer_out'],
                ['product_id'=>(int)$row['product_id'],'bin_id'=>(int)$row['to_bin_id'],'qty_change'=>(int)$row['qty'],'movement_type'=>'transfer_in'],
            ];
        default: throw new RuntimeException('Unsupported stock reversal.');
    }
    return all($sql,[$id]);
}
function rs8_void_plan(string $kind,array $row): array {
    $id=(int)$row['id'];rs8_void_validate_posted($kind,$row);
    $ledger=all('SELECT id,product_id,bin_id,qty_change,movement_type FROM stock_movements WHERE source_type=? AND source_id=? ORDER BY id',[$kind,$id]);
    $expected=rs8_void_expected_movements($kind,$row);
    if(rs8_void_group_movements($kind,$ledger,true)!==rs8_void_group_movements($kind,$expected,true)||(!$ledger&&!in_array($kind,['receiving','audit'],true)))throw new RuntimeException('Original ledger does not match recorded quantities. Void blocked; reconcile through a fresh physical count.');
    $plan=rs8_void_group_movements($kind,$ledger);
    $allowed=[rs8_cancel_location($kind,$id)];
    if($kind==='transfer')$allowed[]=(int)scalar('SELECT location_id FROM bins WHERE id=?',[(int)$row['to_bin_id']]);
    foreach($plan as $m){
        $bin=assert_bin($m['bin_id']);
        if(!in_array((int)$bin['location_id'],$allowed,true))throw new RuntimeException('A ledger bin belongs to an unexpected warehouse; void blocked.');
    }
    return $plan;
}
/** Only invoked inside the authorized review transaction and application write lock. */
function rs8_void_apply(string $kind,array $row,string $reason,int $requestId): void {
    if($requestId<1||!is_role('admin'))throw new RuntimeException('Admin authorization is required for stock reversal.');
    $id=(int)$row['id'];$plan=rs8_void_plan($kind,$row);
    $last=(int)scalar('SELECT COALESCE(MAX(id),0) FROM stock_movements WHERE source_type=? AND source_id=?',[$kind,$id]);
    foreach($plan as $m){
        $pid=$m['product_id'];$bin=$m['bin_id'];$delta=$m['qty_change'];
        one('SELECT id FROM bins WHERE id=? FOR UPDATE',[$bin]);
        $stock=lock_stock($pid,$bin);$b=assert_bin($bin);
        if($stock+$delta<0||($delta<0&&$b['type']==='available'&&$stock+$delta<reservation($pid,$bin)))throw new RuntimeException('Void blocked: insufficient unreserved stock in '.bin_label($bin).'. Verify physical stock and linked transactions first.');
        $exclude=$kind==='audit'?$id:0;
        if(one("SELECT id FROM audits WHERE bin_id=? AND id<>? AND status IN ('counting','investigating','pending_approval','approved') LIMIT 1",[$bin,$exclude]))throw new RuntimeException('Void blocked by an active physical audit. Complete or cancel the other count first.');
        if(rs8_adjustments_schema_ready()&&one("SELECT id FROM inventory_adjustments WHERE product_id=? AND bin_id=? AND status IN ('draft','pending_approval') LIMIT 1",[$pid,$bin]))throw new RuntimeException('Void blocked by an open stock adjustment for this item and bin.');
        $later=one("SELECT id,movement_type,reference_no,created_at FROM stock_movements WHERE product_id=? AND bin_id=? AND id>? AND movement_type IN ('audit_adjust','adjust_short','adjust_over','opening_reversal','void_reversal') ORDER BY id ASC LIMIT 1",[$pid,$bin,$last]);
        if($later){
            $product=one('SELECT sku,name FROM products WHERE id=?',[$pid]);
            $label=$product?trim((string)$product['sku'].' - '.(string)$product['name']):'Product #'.$pid;
            throw new RuntimeException('Stock void blocked: '.$label.' in '.bin_label($bin).' has a later correction ('.str_replace('_',' ',(string)$later['movement_type']).', ref '.(string)$later['reference_no'].', movement #'.(int)$later['id'].', '.(string)$later['created_at'].'). Check Movement History and reconcile the physical count. If the stock was already corrected, do not reverse it again. Reject an existing pending void if needed; use a fresh verified adjustment only if a variance remains.');
        }
    }
    $ref=docno('VOID',$requestId);
    foreach($plan as $m)move_stock($m['product_id'],$m['bin_id'],$m['qty_change'],'void_reversal',$kind,$id,null,$ref,'Original '.$kind.' #'.$id.'; approved correction: '.$reason);
    switch($kind){
        case 'receiving':q("UPDATE receivings SET status='cancelled' WHERE id=?",[$id]);break;
        case 'outbound':q("UPDATE outbounds SET status='cancelled',dr_voided=1,dr_void_reason=?,dr_voided_by=?,dr_voided_at=NOW() WHERE id=?",[$reason,u_id(),$id]);break;
        case 'return':q("UPDATE return_cases SET status='cancelled' WHERE id=?",[$id]);break;
        case 'audit':q("UPDATE audits SET status='cancelled',cancel_reason=?,cancelled_by=?,cancelled_at=NOW() WHERE id=?",[$reason,u_id(),$id]);break;
        case 'adjustment':q("UPDATE inventory_adjustments SET status='cancelled',active_key=NULL,cancel_reason=?,cancelled_by=?,cancelled_at=NOW() WHERE id=?",[$reason,u_id(),$id]);break;
        case 'transfer':break; // Approved cancellation row records terminal status.
        default:throw new RuntimeException('Invalid stock reversal.');
    }
    audit_event('transaction_stock_voided',$kind,$id,$ref.'; '.count($plan).' compensating bin movement(s); original history retained. Reason: '.$reason);
}
function rs8_stock_void_form(string $kind,int $id): string {
    if(!can_transact())return '';
    if(!rs8_void_schema_ready())return '<p class="alert warning">Posted-transaction voids require the v7.01 Database Upgrade in System Maintenance.</p>';
    $pending=one("SELECT id FROM cancellation_requests WHERE record_type=? AND record_id=? AND status='pending' LIMIT 1",[$kind,$id]);
    if($pending)return '<div class="alert warning">Cancellation / void pending Admin review. <a href="'.h(url('approvals',['cancellation'=>(int)$pending['id']])).'#cancellation-request-'.(int)$pending['id'].'">'.(is_role('admin')?'Open review':'View request status').' &rarr;</a></div>';
    $out=form_open('cancellation_request','stack-form');
    $out.='<input type="hidden" name="record_type" value="'.h($kind).'"><input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="cancel_operation" value="stock_void">';
    $out.='<p class="note">Use only for an erroneous stock posting. '.(is_role('admin')?'Admin submission approves and applies the reversal immediately after validation.':'Only an Admin can approve the reversal.').' Approval appends the opposite quantities in the original bins. Insufficient stock, reservations, active counts, later corrections and linked returns may block reversal. No original record is deleted. Do not use stock void if a dispatched shipment remains outside the warehouse.</p>';
    $out.='<label class="field"><span>Reason and verified evidence (required)</span><textarea name="cancel_reason" minlength="8" maxlength="500" rows="3" required></textarea></label>';
    $out.='<label class="rs8-self-approval-check"><input type="checkbox" name="confirm_stock_void" value="yes" required><span>I verified actual physical quantities and bins. Reversing the original posting reflects correct inventory; no separate return or adjustment has already corrected it.</span></label>';
    return $out.'<button type="submit" class="btn danger">'.(is_role('admin')?'Approve and reverse stock now':'Request stock void &amp; reversal').' &rarr;</button></form>';
}
function rs8_cancellation_history(string $kind,int $id): string {
    if(!rs8_supervisor_schema_ready())return '';
    $rows=all("SELECT c.*,u.full_name AS requester,reviewer.full_name AS reviewer FROM cancellation_requests c JOIN users u ON u.id=c.requested_by LEFT JOIN users reviewer ON reviewer.id=c.reviewed_by WHERE c.record_type=? AND c.record_id=? ORDER BY c.id DESC",[$kind,$id]);
    if(!$rows)return '';
    $html='<section class="card rs8-cancel-history"><h3>Cancellation / void history</h3>';
    foreach($rows as $r){
        $stock=($r['operation']??'legacy')==='stock_void';
        $html.='<div class="list-pill"><div><b>'.h($stock?'Stock void '.docno('VOID',(int)$r['id']):'Cancellation / document void #'.(int)$r['id']).'</b> '.badge($r['status']).'<div class="ref-line">'.h($r['requester']).' &middot; '.fmt_date($r['created_at']).'</div><p>'.nl2br(h($r['reason'])).'</p>';
        if($r['status']!=='pending')$html.='<div class="ref-line">Reviewed by '.h($r['reviewer']??'—').' &middot; '.fmt_date($r['reviewed_at']).' &middot; '.h($r['review_note']??'').'</div>';
        if($stock&&$r['status']==='approved')$html.='<p class="note">Stock void approved. Original posting and compensating entries remain in the stock ledger.</p>';
        $html.='</div></div>';
    }
    return $html.'</section>';
}
function rs8_block_pending_cancellation(string $kind,int $id): void {
    if(rs8_supervisor_schema_ready()&&one("SELECT id FROM cancellation_requests WHERE record_type=? AND record_id=? AND status='pending' LIMIT 1",[$kind,$id]))throw new RuntimeException('Cancellation / void review is pending. Resolve that request before continuing this transaction.');
}
