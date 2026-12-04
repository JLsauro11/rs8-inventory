<?php
rs8_require_adjustments();require_role('admin','warehouse_supervisor');
$id=valid_id($_GET['id']??null);$batchReady=rs8_adjustment_batch_schema_ready();
$rows=rs8_adjustment_group_rows($id);$a=$rows[0];$anchor=(int)$a['id'];$grouped=!empty($a['batch_id']);
$ref=$grouped?docno('BATCH',$anchor):$a['doc_no'];
$record=one('SELECT b.code AS bin_code,b.type AS bin_type,l.name AS location_name,u.full_name AS requester FROM inventory_adjustments a JOIN bins b ON b.id=a.bin_id JOIN locations l ON l.id=a.location_id JOIN users u ON u.id=a.created_by WHERE a.id=?',[$anchor]);
$admin=is_role('admin');$pending=$batchReady?rs8_adjustment_group_pending($rows):null;$active=in_array($a['status'],['draft','pending_approval','posted'],true);$posted=$a['status']==='posted';
$short=0;$over=0;foreach($rows as $r){if((int)$r['qty_change']<0)$short++;else $over++;}
?>
<div class="rs8-adjustment-topbar"><a href="<?=h(url('adjustments'))?>" class="btn secondary">&larr; All Adjustments</a><div><?=badge($a['status'])?></div></div>
<div class="stats-grid rs8-adjustment-stats" style="grid-template-columns:repeat(3,minmax(0,1fr))">
<div class="stat-card"><div class="stat-label">Items in batch</div><div class="stat-num"><?=count($rows)?></div></div>
<div class="stat-card"><div class="stat-label">Short / OUT</div><div class="stat-num negative"><?=$short?></div></div>
<div class="stat-card"><div class="stat-label">Over / IN</div><div class="stat-num positive"><?=$over?></div></div>
</div>
<section class="card"><div class="card-head"><div><h3><?=h($ref)?> — Adjustment batch</h3><p><?=h($record['location_name'].' / '.$record['bin_code'])?></p></div><span class="tag">SHORT / OVER</span></div>
<div class="rs8-adjustment-facts">
<div><small>Document #</small><b><?=h($a['document_number']??'—')?></b></div><div><small>Document Date</small><b><?=h(rs8_adjustment_date_label($a['document_date']??null))?></b></div>
<div><small>Creation Date</small><b><?=h(rs8_adjustment_date_label($a['creation_date']??null))?></b></div><div><small>Requested by</small><b><?=h($record['requester'])?></b></div>
<div><small>Recorded in system</small><b><?=fmt_date($a['created_at'])?></b></div><div><small>Posted at</small><b><?=fmt_date($a['posted_at'])?></b></div>
</div><div class="rs8-adjustment-reason"><strong>Reason</strong><p><?=nl2br(h($a['reason']))?></p></div>
<div class="table-wrap"><table class="rs8-list-table"><thead><tr><th>Item Description / Reference</th><th>System PCS</th><th>Actual PCS</th><th>Variance</th></tr></thead><tbody>
<?php foreach($rows as $r):$product=one('SELECT name FROM products WHERE id=?',[(int)$r['product_id']]);$delta=(int)$r['qty_change'];?>
<tr><td><b><?=h($product['name']??('Product #'.$r['product_id']))?></b><div class="ref-line"><?=h($r['doc_no'])?></div></td><td><?=number_format((int)$r['system_qty'])?></td><td><?=number_format((int)$r['actual_qty'])?></td><td class="<?=$delta<0?'negative':'positive'?>"><?=($delta>0?'+':'').number_format($delta)?> PCS</td></tr>
<?php endforeach;?></tbody></table></div>
<?php if($a['review_note']):?><p class="note">Review: <?=h($a['review_note'])?></p><?php endif;?>
<?php if($a['cancel_reason']):?><p class="note">Cancellation: <?=h($a['cancel_reason'])?></p><?php endif;?>
</section>
<?php if(!$batchReady):?><p class="alert warning">Install v7.26 Inventory Adjustment Batches to process this record.</p><?php endif;?>
<?php if($batchReady&&$admin&&!$pending&&$a['status']==='pending_approval'&&(int)$a['created_by']!==u_id()):?>
<section class="card"><div class="card-head"><h3>Admin approval</h3><span class="tag">ENTIRE BATCH</span></div><div class="grid-2">
<?=form_open('adjustment_approve','stack-form')?><input type="hidden" name="id" value="<?=$anchor?>"><label class="rs8-adjustment-checkbox"><input type="checkbox" name="confirm_batch_review" value="yes" required><span>I verified every actual count and the adjustment reason.</span></label><label class="field"><span>Approval note (optional)</span><textarea name="approval_note" maxlength="500"></textarea></label><button type="submit" class="btn primary">Approve &amp; Post Batch</button></form>
<?=form_open('adjustment_reject','stack-form')?><input type="hidden" name="id" value="<?=$anchor?>"><label class="field"><span>Rejection reason</span><textarea name="review_note" minlength="8" maxlength="500" required></textarea></label><button type="submit" class="btn danger">Reject Batch</button></form>
</div></section>
<?php elseif($a['status']==='pending_approval'):?><p class="note">Awaiting Admin approval. Stock remains unchanged.</p><?php endif;?>
<?php if($batchReady&&$active):?>
<section class="card" id="batch-cancellation"><div class="card-head"><h3>Batch cancellation</h3><span class="tag"><?=count($rows)?> ITEM(S)</span></div>
<?php if($pending):?>
<p class="alert warning">Cancellation request #<?=(int)$pending['id']?> is pending. The batch remains unchanged until Admin review.</p>
<?php if($admin&&rs8_adjustment_is_group_request($pending)):$preview=$posted?rs8_adjustment_group_void_preview($rows):['html'=>'','ready'=>true];?>
<form action="index.php" method="post" class="stack-form" data-confirm="Apply this decision to the entire adjustment batch?">
<?=csrf().here_field()?><input type="hidden" name="action" value="cancellation_review"><input type="hidden" name="id" value="<?=(int)$pending['id']?>">
<p><?=h($pending['reason'])?></p><?=$preview['html']?>
<label class="field"><span>Review reason</span><textarea name="review_note" minlength="8" maxlength="450" required></textarea></label>
<label class="rs8-adjustment-checkbox"><input type="checkbox" name="confirm_stock_void_review" value="yes"><span>I reviewed every item and the cancellation effect.</span></label>
<div class="rs8-adjustment-create-actions"><button class="btn danger" name="decision" value="reject" type="submit">Reject request</button><button class="btn primary" name="decision" value="approve" type="submit" <?=$preview['ready']?'':'disabled'?>>Approve cancellation</button></div></form>
<?php elseif($admin):?><a class="btn secondary" href="<?=h(url('approvals',['cancellation'=>(int)$pending['id']]))?>#cancellation-request-<?=(int)$pending['id']?>">Review legacy request</a><?php endif;?>
<?php else:$preview=$admin&&$posted?rs8_adjustment_group_void_preview($rows):['html'=>'','ready'=>true];?>
<form action="index.php" method="post" class="stack-form" data-confirm="<?=$admin?'Cancel the entire adjustment batch now?':'Submit a cancellation request for the entire batch?'?>">
<?=csrf().here_field()?><input type="hidden" name="action" value="adjustment_cancel"><input type="hidden" name="id" value="<?=$anchor?>"><input type="hidden" name="expected_status" value="<?=h($a['status'])?>">
<p class="note"><?=$admin?($posted?'All original stock movements will be reversed after validation; no history is deleted.':'Cancel all items without a stock movement.'):'Cancellation requires Admin approval. Stock and status remain unchanged until approved.'?></p>
<?=$preview['html']?>
<label class="field"><span>Cancellation reason</span><textarea name="cancel_reason" minlength="8" maxlength="500" required></textarea></label>
<label class="rs8-adjustment-checkbox"><input type="checkbox" name="confirm_group_cancel" value="yes" required><span>I verified the cancellation of every item in this batch<?=$posted?' and the required stock effect':''?>.</span></label>
<button class="btn danger" type="submit" <?=$preview['ready']?'':'disabled'?>><?=$admin?'Cancel batch':'Request cancellation'?></button>
</form>
<?php endif;?></section>
<?php endif;?>
<?php if($posted||!empty($a['posted_at'])):?><section class="card"><h3>Movement History</h3><p class="note">Individual ADJ references remain traceable in the immutable ledger.</p><a href="<?=h(url('activity'))?>" class="btn secondary">View Movement History &rarr;</a></section><?php endif;?>
<?php $historical=[];foreach($rows as $r)foreach(entity_attachments('adjustment',(int)$r['id']) as $f)$historical[(string)$f['stored_name']]=$f;?>
<?php if($historical):?><section class="card"><h3>Previous attachments</h3><?php foreach($historical as $f):?><div class="attachment"><strong><?=h($f['original_name'])?></strong><a class="btn light small-btn" href="download.php?id=<?=(int)$f['id']?>&amp;view=1" target="_blank" rel="noopener">View</a></div><?php endforeach;?></section><?php endif;?>
<?php foreach($rows as $r)echo rs8_cancellation_history('adjustment',(int)$r['id']);?>
