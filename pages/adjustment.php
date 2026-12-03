<?php
rs8_require_adjustments();
$id=valid_id($_GET['id']??null);
$a=rs8_adjustment_visible($id);
$record=one('SELECT p.name,p.unit,b.code AS bin_code,b.type AS bin_type,l.name AS location_name,l.code AS location_code,uc.full_name AS requester,ur.full_name AS reviewer FROM inventory_adjustments a JOIN products p ON p.id=a.product_id JOIN bins b ON b.id=a.bin_id JOIN locations l ON l.id=a.location_id JOIN users uc ON uc.id=a.created_by LEFT JOIN users ur ON ur.id=a.reviewed_by WHERE a.id=?',[$id]) ?? throw new RuntimeException('Adjustment details missing.');
$canEdit=can_transact() && in_array($a['status'],['draft','pending_approval'],true) && ((int)$a['created_by']===u_id() || is_role('admin','warehouse_supervisor','admin_officer'));
$canReview=$a['status']==='pending_approval' && can_supervise() && (int)$a['created_by']!==u_id();
$files=entity_attachments('adjustment',$id);
$canDirectPost=is_role('admin')&&$a['status']==='draft';
?>
<div class="rs8-adjustment-topbar"><a href="<?=h(url('adjustments'))?>" class="btn secondary">&larr; All Adjustments</a><div><?=badge($a['status'])?></div></div>
<div class="stats-grid rs8-adjustment-stats" style="grid-template-columns:repeat(3,minmax(0,1fr))">
<div class="stat-card"><div class="stat-label">System stock at request</div><div class="stat-num"><?=number_format((int)$a['system_qty'])?></div><div class="stat-sub">PCS · <?=h($record['bin_type'])?></div></div>
<div class="stat-card"><div class="stat-label">Actual counted</div><div class="stat-num"><?=number_format((int)$a['actual_qty'])?></div><div class="stat-sub">Verified physical count</div></div>
<div class="stat-card"><div class="stat-label"><?=((int)$a['qty_change']<0?'Short / OUT':'Over / IN')?> change</div><div class="stat-num <?=((int)$a['qty_change']<0?'negative':'positive')?>"><?=((int)$a['qty_change']>0?'+':'').number_format((int)$a['qty_change'])?></div><div class="stat-sub">PCS · <?=h($a['status']==='posted'?'Posted':(!empty($a['posted_at'])?'Original posting reversed':'Not yet posted'))?></div></div>
</div>
<div class="grid-2 rs8-adjustment-grid">
<section class="card"><div class="card-head"><div><h3><?=h($a['doc_no'])?> — <?=h($record['name'])?></h3><p>Warehouse count discrepancy and approval evidence</p></div><span class="tag">SHORT / OVER</span></div>
<div class="rs8-adjustment-facts">
<div><small>Warehouse</small><b><?=h($record['location_name'])?></b></div><div><small>Bin / Condition</small><b><?=h($record['bin_code'].' / '.strtoupper($record['bin_type']))?></b></div>
<div><small>Requested by</small><b><?=h($record['requester'])?></b></div><div><small>Recorded in system</small><b><?=fmt_date($a['created_at'])?></b></div>
<div><small>Document #</small><b><?=h($a['document_number']??'—')?></b></div>
<div><small>Document Date</small><b><?=h(rs8_adjustment_date_label($a['document_date']??null))?></b></div><div><small>Creation Date</small><b><?=h(rs8_adjustment_date_label($a['creation_date']??null))?></b></div>
<div><small>Submitted</small><b><?=fmt_date($a['submitted_at'])?></b></div><div><small>Posted / reviewed by</small><b><?=h($record['reviewer']??'Not yet reviewed')?></b></div>
</div><?php if(empty($a['document_date'])||empty($a['creation_date'])):?><p class="note">Manual dates were not recorded for this legacy adjustment.</p><?php endif;?><div class="rs8-adjustment-reason"><strong>Investigation / reason</strong><p><?=nl2br(h($a['reason']))?></p></div>
<?php if($a['review_note']):?><div class="rs8-adjustment-reason"><strong>Reviewer notes</strong><p><?=nl2br(h($a['review_note']))?></p></div><?php endif;?>
<?php if($a['cancel_reason']):?><div class="rs8-adjustment-reason"><strong>Cancellation reason</strong><p><?=nl2br(h($a['cancel_reason']))?></p></div><?php endif;?>
<div class="alert warning">Only <strong>Posted</strong> status changes Current Stocks. Changes to system stock after the count will BLOCK approval; recount rather than approving a stale request.</div>
</section>
<div>
<section class="card"><div class="card-head"><h3>Actions &amp; approval</h3><span class="tag">CONTROLLED</span></div>
<?php if($a['status']==='draft' && $canEdit):?>
<?=form_open('adjustment_submit','stack-form')?><input type="hidden" name="id" value="<?=$id?>"><p class="note">Upload at least one physical count sheet/photo, then submit. No stock will be added or deducted.</p><button type="submit" class="btn primary">Submit for approval &rarr;</button></form>
<?php if($canDirectPost):?>
<form action="index.php" method="post" class="stack-form" data-confirm="Directly POST this verified adjustment as Admin? Current Stocks and Movement History will update immediately.">
<?=csrf().here_field()?><input type="hidden" name="action" value="adjustment_batch"><input type="hidden" name="batch_operation" value="direct_post"><input type="hidden" name="batch_ids[]" value="<?=$id?>">
<label class="rs8-adjustment-checkbox"><input type="checkbox" name="confirm_batch_review" value="yes" required><span>I reviewed the actual count, reason and supporting document.</span></label>
<button type="submit" class="btn primary" <?=empty($files)?'disabled':''?>>Direct Post Adjustment &rarr;</button>
<?php if(empty($files)):?><p class="note">Upload a supporting document first.</p><?php endif;?>
</form>
<?php endif;?>
<?php elseif($a['status']==='pending_approval'):?><p class="note">Awaiting an independent Warehouse Supervisor/Admin. No inventory movement has been posted.</p><?php else:?><p class="note">This record is <?=h(nice_status($a['status']))?>. Retained as a permanent audit trail; cannot be edited or deleted.</p><?php endif;?>
<?php if($canReview):?>
<div class="rs8-adjustment-action-group">
<?=form_open('adjustment_approve','stack-form')?><input type="hidden" name="id" value="<?=$id?>"><label class="field"><span>Approval note (optional)</span><textarea name="approval_note" maxlength="500" placeholder="Verified evidence, quantity and reason."></textarea></label><button type="submit" class="btn primary">Approve &amp; Post Stock &rarr;</button></form>
<?=form_open('adjustment_reject','stack-form')?><input type="hidden" name="id" value="<?=$id?>"><label class="field"><span>Rejection reason</span><textarea name="review_note" required minlength="8" maxlength="500" placeholder="Why is this count / document invalid?"></textarea></label><button type="submit" class="btn danger">Reject request</button></form>
</div>
<?php endif;?>
<?php if($canEdit):?>
<details class="rs8-adjustment-cancel"><summary>Request cancellation of this unposted adjustment</summary><?=rs8_cancel_form('adjustment',$id,'Submit cancellation request →')?></details>
<?php endif;?>
</section>
<?=upload_slot('adjustment',$id)?>
<?php if($a['status']==='posted'):?><section class="card"><h3>Movement history</h3><p class="note">Posted once as a signed Stock Ledger entry; never silently overwrites a quantity.</p><a href="<?=h(url('activity'))?>" class="btn secondary">View Movement History &rarr;</a></section><?php endif;?>
</div></div>

<?php if($a['status']==='posted'&&can_transact()):?><section class="danger-zone"><h3>Void posted inventory adjustment</h3><?=rs8_stock_void_form('adjustment',$id)?></section><?php endif;?>
<?=rs8_cancellation_history('adjustment',$id)?>
