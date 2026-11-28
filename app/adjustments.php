<?php
declare(strict_types=1);
/** RS8 v6.7: single-product Short / Over requests with independent approval. */
function rs8_adjustments_schema_ready(): bool {
    try {
        $tables=(int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='inventory_adjustments'");
        $movement=(string)scalar("SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='stock_movements' AND COLUMN_NAME='movement_type'");
        $files=(string)scalar("SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='attachments' AND COLUMN_NAME='record_type'");
        $cols=(int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='inventory_adjustments' AND COLUMN_NAME IN ('location_id','bin_id','product_id','qty_change','status','active_key')");
        $unique=(int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='inventory_adjustments' AND INDEX_NAME='ux_adjustment_active'");
        return $tables===1 && $cols===6 && $unique>=1 && str_contains($movement,"'adjust_short'") && str_contains($movement,"'adjust_over'") && str_contains($files,"'adjustment'");
    } catch(Throwable $e) { return false; }
}
function rs8_require_adjustments(): void {
    if (!rs8_adjustments_schema_ready()) throw new RuntimeException('Inventory Adjustment is not enabled yet. Ask Admin to run System Maintenance (v6.7) after backing up the database.');
}
/** Server-authoritative direction: NEVER accept the adjustment type from the browser. */
function rs8_adjustment_kind_from_counts(int $current,int $actual): string {
    if ($current<0 || $actual<0 || $actual>999999999) throw new RuntimeException('Invalid non-negative whole-number count.');
    $delta=$actual-$current;
    if ($delta===0) throw new RuntimeException('Actual count matches system stock. No inventory adjustment is necessary.');
    return $delta>0?'over':'short';
}
/** Verify historical stored type on approval; a forged or conflicting type cannot post stock. */
function rs8_adjustment_variance(int $current,int $actual,string $kind): int {
    if (!in_array($kind,['short','over'],true)) throw new RuntimeException('Invalid inventory adjustment direction.');
    $expected=rs8_adjustment_kind_from_counts($current,$actual);
    if ($kind!==$expected) throw new RuntimeException('Saved adjustment direction conflicts with the physical count. No stock posted.');
    return $actual-$current;
}
function rs8_adjustment_audit_block(int $bin): void {
    // Bin-wide audit snapshot must not conflict with an individual adjustment.
    if (one("SELECT id FROM audits WHERE bin_id=? AND status IN ('counting','investigating','pending_approval','approved') LIMIT 1",[$bin])) {
        throw new RuntimeException('This bin has an active physical audit. Finish or cancel that count first; do not post a second correction for the same stock.');
    }
}
function rs8_adjustment_visible(int $id,bool $lock=false): array {
    $row=one('SELECT * FROM inventory_adjustments WHERE id=?'.($lock?' FOR UPDATE':''),[$id]);
    if (!$row) throw new RuntimeException('Adjustment record was not found.');
    assert_location_visible((int)$row['location_id']);
    return $row;
}
function action_adjustment_create(): void {
    require_role('admin','warehouse_supervisor','admin_officer');
    rs8_require_adjustments();
    $location=scoped_location_from_post();
    $bin=valid_id($_POST['bin_id']??null);
    $product=valid_id($_POST['product_id']??null);
    $actual=count_qty($_POST['actual_qty']??null,true);
    $reason=req('reason',500);
    if (strlen($reason)<10) throw new RuntimeException('Explain the physical discrepancy in at least 10 characters.');
    if (($_POST['confirm_count']??'')!=='yes') throw new RuntimeException('Confirm that the actual quantity was physically counted in the selected bin.');
    $id=tx(function()use($location,$bin,$product,$actual,$reason) {
        $binRow=assert_bin($bin);assert_active_product($product);
        one('SELECT id FROM bins WHERE id=? FOR UPDATE',[$bin]);
        if ((int)$binRow['location_id']!==$location) throw new RuntimeException('Selected bin does not belong to the selected warehouse.');
        rs8_adjustment_audit_block($bin);
        $current=lock_stock($product,$bin);
        $kind=rs8_adjustment_kind_from_counts($current,$actual);
        $delta=rs8_adjustment_variance($current,$actual,$kind);
        if ($delta<0 && $binRow['type']==='available' && $actual<reservation($product,$bin)) {
            throw new RuntimeException('SHORT would reduce available stock below quantities reserved for approved releases.');
        }
        // Database UNIQUE(active_key) prevents concurrent duplicate draft / pending requests.
        $key=$product.':'.$bin;
        if (one("SELECT id FROM inventory_adjustments WHERE active_key=? LIMIT 1",[$key])) throw new RuntimeException('An open adjustment already exists for this product and bin. Complete or cancel it first.');
        q("INSERT INTO inventory_adjustments(location_id,bin_id,product_id,adjustment_type,system_qty,actual_qty,qty_change,reason,active_key,status,created_by) VALUES (?,?,?,?,?,?,?,?,?,'draft',?)",
            [$location,$bin,$product,$kind,$current,$actual,$delta,$reason,$key,u_id()]);
        $id=(int)db()->lastInsertId();
        $ref=docno('ADJ',$id);
        q('UPDATE inventory_adjustments SET doc_no=? WHERE id=?',[$ref,$id]);
        audit_event('adjustment_drafted','adjustment',$id,$ref.' / '.strtoupper($kind).' / '.($delta>0?'+':'').$delta.' (NO stock posted)');
        return $id;
    });
    flash('success','Adjustment '.docno('ADJ',$id).' saved as Draft. Upload physical count evidence, then submit for independent approval. Stock is unchanged.');
    jump(url('adjustment',['id'=>$id]));
}
function action_adjustment_submit(): void {
    require_role('admin','warehouse_supervisor','admin_officer');rs8_require_adjustments();
    $id=valid_id($_POST['id']??null);
    tx(function()use($id){
        $a=rs8_adjustment_visible($id,true);
        if ($a['status']!=='draft') throw new RuntimeException('Only a Draft adjustment may be submitted.');
        if ((int)$a['created_by']!==u_id() && !is_role('admin','warehouse_supervisor','admin_officer')) throw new RuntimeException('Only the requester or a Warehouse Supervisor/Admin can submit this Draft.');
        if ((int)scalar("SELECT COUNT(*) FROM attachments WHERE record_type='adjustment' AND record_id=?",[$id])<1) {
            throw new RuntimeException('Upload a physical-count sheet or photo before requesting approval.');
        }
        one('SELECT id FROM bins WHERE id=? FOR UPDATE',[(int)$a['bin_id']]);
        rs8_adjustment_audit_block((int)$a['bin_id']);
        $now=lock_stock((int)$a['product_id'],(int)$a['bin_id']);
        if ($now!==(int)$a['system_qty']) throw new RuntimeException('Warehouse quantity changed after this Draft was created. Cancel and create a new adjustment with a fresh count.');
        q("UPDATE inventory_adjustments SET status='pending_approval',submitted_at=NOW() WHERE id=?",[$id]);
        audit_event('adjustment_submitted','adjustment',$id,'Evidence attached; pending independent approval. No stock change.');
    });
    flash('success','Adjustment submitted for independent approval. Inventory stock remains unchanged.');
    jump(url('adjustment',['id'=>$id]));
}
function action_adjustment_approve(): void {
    require_role('admin','warehouse_supervisor');rs8_require_adjustments();
    $id=valid_id($_POST['id']??null);$note=opt('approval_note',500);
    tx(function()use($id,$note){
        $a=rs8_adjustment_visible($id,true);
        if ($a['status']!=='pending_approval') throw new RuntimeException('This adjustment is not pending approval. It may already be posted, cancelled, or rejected.');
        if ((int)$a['created_by']===u_id()) throw new RuntimeException('Independent approval required: the requester cannot approve their own adjustment.');
        assert_active_product((int)$a['product_id']);
        if ((int)scalar("SELECT COUNT(*) FROM attachments WHERE record_type='adjustment' AND record_id=?",[$id])<1) throw new RuntimeException('Supporting physical count evidence is required.');
        one('SELECT id FROM bins WHERE id=? FOR UPDATE',[(int)$a['bin_id']]);
        rs8_adjustment_audit_block((int)$a['bin_id']);
        $actualCurrent=lock_stock((int)$a['product_id'],(int)$a['bin_id']);
        if ($actualCurrent!==(int)$a['system_qty']) throw new RuntimeException('Stock has changed since the physical count. Adjustment NOT posted. Reject this request and create a fresh verified count.');
        // Re-evaluate direction, bounds and reserved stock in the same DB transaction.
        $delta=rs8_adjustment_variance($actualCurrent,(int)$a['actual_qty'],(string)$a['adjustment_type']);
        if ($delta!==(int)$a['qty_change']) throw new RuntimeException('Saved variance does not match this request. No stock posted.');
        $movement=$delta<0?'adjust_short':'adjust_over';
        move_stock((int)$a['product_id'],(int)$a['bin_id'],$delta,$movement,'adjustment',$id,null,(string)$a['doc_no'],(string)$a['reason'].' | approval: '.$note);
        q("UPDATE inventory_adjustments SET status='posted',active_key=NULL,reviewed_by=?,review_note=?,reviewed_at=NOW(),posted_at=NOW() WHERE id=?",[u_id(),$note,$id]);
        audit_event('adjustment_posted','adjustment',$id,$a['doc_no'].' / '.strtoupper($a['adjustment_type']).' / '.($delta>0?'+':'').$delta.'; independently approved');
    });
    flash('success','Approved: adjustment posted to Current Stocks and the Movement History ledger exactly once.');
    jump(url('adjustment',['id'=>$id]));
}
function action_adjustment_reject(): void {
    require_role('admin','warehouse_supervisor');rs8_require_adjustments();
    $id=valid_id($_POST['id']??null);$note=req('review_note',500);
    if (strlen($note)<8) throw new RuntimeException('Please explain the rejection (at least 8 characters).');
    tx(function()use($id,$note){
        $a=rs8_adjustment_visible($id,true);
        if ($a['status']!=='pending_approval') throw new RuntimeException('Only Pending Approval adjustments can be rejected.');
        if ((int)$a['created_by']===u_id()) throw new RuntimeException('Requester must use Cancel; another Warehouse Supervisor/Admin must review a pending request.');
        q("UPDATE inventory_adjustments SET status='rejected',active_key=NULL,reviewed_by=?,review_note=?,reviewed_at=NOW() WHERE id=?",[u_id(),$note,$id]);
        audit_event('adjustment_rejected','adjustment',$id,$note.'; no stock change');
    });
    flash('success','Request rejected. No stock was changed.');
    jump(url('adjustment',['id'=>$id]));
}
function action_adjustment_cancel(): void {
    require_role('admin');rs8_require_adjustments();
    $id=valid_id($_POST['id']??null);$reason=req('cancel_reason',500);
    rs8_adjustment_visible($id);
    tx(fn()=>rs8_cancel_apply('adjustment',$id,$reason));
    flash('success','Admin cancellation recorded. No stock was changed.');
    jump(url('adjustment',['id'=>$id]));
}
