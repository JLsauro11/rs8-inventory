<?php
$id=valid_id($_GET['id']??null);$r=require_exists('receivings',$id);
$lines=all('SELECT x.*,p.sku,p.name,p.unit,b.code AS bin_code,b.type AS bin_type,l.code AS location_code FROM receiving_lines x JOIN products p ON p.id=x.product_id LEFT JOIN bins b ON b.id=x.bin_id LEFT JOIN locations l ON l.id=b.location_id WHERE x.receiving_id=? ORDER BY x.id',[$id]);
$prechecked=($r['workflow_mode']??'legacy')==='prechecked';
$steps=$prechecked?['counted','posted']:['expected','counted','posted'];$ix=array_search($r['status'],$steps,true);
$cancelPanel=rs8_unposted_cancel_panel('receiving',$r);
?>
<?php
$pendingReceivingCancellation=null;
if(can_supervise() && rs8_supervisor_schema_ready()) {
    $pendingReceivingCancellation=one("SELECT id FROM cancellation_requests WHERE record_type='receiving' AND record_id=? AND status='pending' ORDER BY id DESC LIMIT 1",[$id]);
}
?>
<div class="page-actions"><a class="btn secondary" href="<?=h(url('receivings'))?>">← Back to Receiving</a><button class="btn light" onclick="window.print()">⎙ Print record</button><?php if($pendingReceivingCancellation):?><a class="btn primary" href="<?=h(url('approvals',['cancellation'=>(int)$pendingReceivingCancellation['id']]))?>#cancellation-request-<?=(int)$pendingReceivingCancellation['id']?>"><?=is_role('admin')?'Review':'View'?> pending cancellation #<?=(int)$pendingReceivingCancellation['id']?> →</a><?php endif;?></div>
<section class="card"><div class="document-head"><div><div class="doc-number"><?=h($r['doc_no'])?></div><div class="ref-line">Document / PO / DR Reference <b><?=h($r['expected_ref'])?></b></div></div><div><?=badge($r['status'])?></div></div>
  <div class="stepper"><?php foreach($steps as $n=>$step):?><div class="step <?=$ix!==false&&$n<$ix?'past':($n===$ix?'current':'' )?>"><?=h($prechecked?($step==='counted'?'Checked / Awaiting approval':'Approved / Posted'):nice_status($step))?></div><?php if($n<count($steps)-1):?><span class="step-arrow">→</span><?php endif;?><?php endforeach;?></div>
  <div class="meta-grid"><div class="meta-item"><small>Warehouse</small><b><?=h($r['location_id']?(one('SELECT name FROM locations WHERE id=?',[(int)$r['location_id']])['name']??'—'):'Unassigned legacy document')?></b></div><?php if(trim((string)$r['supplier'])!==''):?><div class="meta-item"><small>Supplier Name</small><b><?=h($r['supplier'])?></b></div><?php endif;?><div class="meta-item"><small>Document Date</small><b><?=h($r['expected_date']??'—')?></b></div><div class="meta-item"><small>Internal Item Receipt</small><b><?=(!empty($r['posted_at'])?h(docno('IR',$id)):'Pending posting')?></b></div></div>
  <?php if($r['notes']):?><div class="info-panel">Expected notes: <?=h($r['notes'])?></div><?php endif;?>
</section>
<?=rs8_replacement_link('receiving',$r)?>
<?php if(!$r['location_id'] && is_role('admin') && admin_all_locations()): ?>
<section class="card"><h3>Assign warehouse to legacy receiving document</h3><p class="note">This older document was created without a warehouse reference. Verify the original receiving paperwork before assigning a warehouse. Stock is not moved.</p><?=form_open('legacy_receiving_assign','stack-form')?><input type="hidden" name="id" value="<?=$id?>"><?=location_input_html()?><button class="btn primary">Assign verified warehouse →</button></form></section>
<?php endif; ?>
<?php if($prechecked):?>
<?php
$byCondition=['available'=>0,'for_packaging'=>0,'damaged'=>0];
foreach($lines as $line){
    $binType=(string)($line['bin_type']??'available');
    if(array_key_exists($binType,$byCondition))$byCondition[$binType]+=(int)$line['counted_qty'];
}
?>
<section class="card rs8-v659-review" data-rs8-review-section="receiving">
  <div class="card-head"><div><div class="eyebrow">PHYSICAL INSPECTION COMPLETED</div><h3>Checked stock · posting review</h3><p>Quantity and bin assignments were captured when the document was created. No second physical count is needed.</p></div><span class="tag"><?=h($r['status']==='cancelled'?'CANCELLED / VOIDED':($r['status']==='posted'?'APPROVED / POSTED':'AWAITING APPROVAL'))?></span></div>
  <div class="rs8-v659-metrics" role="group" aria-label="Receiving condition totals"><div><span>Good → Available</span><strong><?=number_format($byCondition['available'])?></strong><small>PCS for MAIN / Available bin</small></div><div><span>For Packaging</span><strong><?=number_format($byCondition['for_packaging'])?></strong><small>PCS to packaging bin</small></div><div><span>Damaged</span><strong><?=number_format($byCondition['damaged'])?></strong><small>PCS to damage storage</small></div></div>
  <div class="rs8-v659-filter" role="group" aria-label="Filter checked products"><button type="button" class="rs8-v659-filter-btn is-active" data-rs8-condition-filter="all" aria-pressed="true">All lines</button><button type="button" class="rs8-v659-filter-btn" data-rs8-condition-filter="available" aria-pressed="false">Good</button><button type="button" class="rs8-v659-filter-btn" data-rs8-condition-filter="for_packaging" aria-pressed="false">For Packaging</button><button type="button" class="rs8-v659-filter-btn" data-rs8-condition-filter="damaged" aria-pressed="false">Damaged</button></div>
  <div class="table-wrap"><table class="rs8-v659-review-table"><thead><tr><th>Verified product</th><th>Checked PCS</th><th>Condition</th><th>Assigned destination bin</th><th>Quality note</th></tr></thead><tbody>
  <?php foreach($lines as $line):$condition=(string)($line['bin_type']??'available');?><tr data-rs8-review-condition="<?=h($condition)?>"><td><b><?=h($line['name'])?></b></td><td class="num"><strong><?=number_format((int)$line['counted_qty'])?></strong></td><td><span class="rs8-v659-condition is-<?=h($condition)?>"><?=h($condition==='available'?'Good':($condition==='for_packaging'?'For Packaging':($condition==='damaged'?'Damage':'Archived')))?></span></td><td><?=h(($line['location_code']??'?').' / '.($line['bin_code']??'?'))?></td><td><?=h($line['variance_note']?:'—')?></td></tr><?php endforeach;?></tbody></table></div>
  <?php if($r['status']==='counted'):?>
  <div class="rs8-v659-decision rs8-pending-decision"><div class="rs8-pending-decision-intro"><h4>Review decision</h4><p>Review the verified receipt before posting or cancelling.</p></div>
  <?php if($pendingReceivingCancellation):?><div class="rs8-v659-awaiting">Approval is paused while a cancellation request is pending. Resolve the cancellation first.</div><?php elseif(can_supervise() && (is_role('admin') || in_visible_location((int)$r['location_id']))):?>
    <?=str_replace('<form ', '<form data-rs8-approval-form="receiving" ', form_open('receiving_post','stack-form rs8-pending-approve',false,false))?><input type="hidden" name="id" value="<?=$id?>"><div class="rs8-decision-panel-head"><h4>Approve receiving</h4><span>Stock IN</span></div>
<div class="rs8-approval-summary"><div class="rs8-approval-summary-head"><span class="rs8-approval-info-icon" aria-hidden="true">i</span><strong>Posting summary</strong></div><div class="rs8-approval-summary-qty"><strong><?=number_format(array_sum($byCondition))?> PCS</strong><span>to be received</span></div><p>Verified stock is added to the assigned condition bins. The Item Receipt and stock movements are recorded on approval.</p></div>
<div class="rs8-approval-action-row"><label class="rs8-v659-confirm"><input type="checkbox" name="confirm_prechecked" value="yes" required><span>I confirm the verified quantities, conditions and destination bins are correct. I authorize posting.</span></label><button type="submit" class="btn primary" disabled>Approve &amp; post</button></div></form>
  <?php else:?><div class="rs8-v659-awaiting">Admin Officer entries require an Admin or assigned Warehouse Supervisor to approve. Admin and assigned Supervisors may approve existing pending entries, including their own.</div><?php endif;?><?=$cancelPanel?></div>
  <?php else:?><div class="rs8-v659-complete">Original verified conditions, any stock movements and scanned attachments remain retained for audit. See cancellation history for any reversal.</div><?php endif;?>
</section>
<?php else:?>
<?php if($r['location_id'] && in_array($r['status'],['expected','counted'],true)&&is_role('admin','warehouse_supervisor','admin_officer')): ?>
<section class="card"><div class="card-head"><div><h3>Actual physical count & bin assignment</h3><p>Every line needs a verified count and its exact storage location.</p></div><span class="tag">STEP 2 / 3</span></div>
<?=form_open('receiving_count')?><input type="hidden" name="id" value="<?=$id?>"><div class="table-wrap"><table><thead><tr><th>Item</th><th>Expected</th><th>Actual count</th><th>Storage bin</th><th>Variance reason</th></tr></thead><tbody>
<?php foreach($lines as $l):?><tr><td><strong><?=h($l['name'])?></strong></td><td class="num"><?=number_format((int)$l['expected_qty'])?> PCS</td><td style="min-width:110px"><input class="table-input" type="number" min="0" step="1" name="counted[<?=$l['id']?>]" value="<?=h($l['counted_qty'])?>" required placeholder="Count"></td><td style="min-width:190px"><?=select_html('bins['.$l['id'].']',scoped_bin_options(null,$r['location_id']?(int)$r['location_id']:null),$l['bin_id']!==null?(string)$l['bin_id']:null,'Storage bin')?></td><td style="min-width:190px"><input class="table-input" name="variance_note[<?=$l['id']?>]" value="<?=h($l['variance_note'])?>" maxlength="500" placeholder="Required if discrepancy"></td></tr><?php endforeach;?></tbody></table></div>
<div class="form-grid"><label class="field"><span>Overall receiving / inspection notes</span><textarea name="count_notes" placeholder="Packaging condition, shortages, overages, serial/batch details..."><?=h($r['count_notes'])?></textarea></label></div>
<div class="action-row"><button class="btn primary">Save verified count & storage →</button></div></form><?php if($r['status']==='expected'):?><?=$cancelPanel?><?php endif;?>
</section><?php else: ?>
<section class="card"><div class="card-head"><h3>Expected vs actual receipt</h3><span class="tag">RECEIPT DETAIL</span></div><?=rs8_table_filters('rs8-receiving-detail',[],'Search item or bin...')?><div class="table-wrap"><table id="rs8-receiving-detail"><thead><tr><th>Item Description</th><th>Expected</th><th>Actual received</th><th>Variance</th><th>Storage bin</th><th>Count note</th></tr></thead><tbody><?php foreach($lines as $l): $delta=(int)$l['counted_qty']-(int)$l['expected_qty'];?><tr><td><strong><?=h($l['name'])?></strong></td><td class="num"><?=number_format((int)$l['expected_qty'])?></td><td class="num"><?=number_format((int)$l['counted_qty'])?></td><td class="num <?=$delta?'negative':''?>"><?=($delta>0?'+':'').number_format($delta)?></td><td><?=h(($l['location_code']??'?').' / '.($l['bin_code']??'?'))?></td><td><?=h($l['variance_note']?:'—')?></td></tr><?php endforeach;?></tbody></table></div></section>
<?php endif;?>
<?php if($r['status']==='counted'&&can_supervise()): ?>
<section class="card"><div class="card-head"><h3>Post internal Item Receipt</h3><span class="tag">STEP 3 / 3</span></div><div class="info-panel">This is the step that physically increases stock. Item Receipt <?=h(docno('IR',$id))?> will post the counted quantities—not the expected quantities—to the assigned bins.</div>
<?=form_open('receiving_post','inline-form')?> <input type="hidden" name="id" value="<?=$id?>"><button class="btn primary">Confirm & post actual stock →</button></form><?=$cancelPanel?></section>
<?php elseif($r['status']==='counted'&&can_transact()):?><section class="card"><p class="note">An Admin or assigned Warehouse Supervisor must approve and post this counted receipt.</p><?=$cancelPanel?></section><?php endif;?>
<?php endif; // prechecked/new vs legacy detail workflow ?>

<?=upload_slot('receiving',$id)?>

<?php if($r['status']==='posted'&&can_transact()):?><section class="danger-zone"><h3>Void posted Item Receipt</h3><?=rs8_stock_void_form('receiving',$id)?></section><?php endif;?>
<?=rs8_receipt_revision_links('receiving',$id)?>
<?=rs8_cancellation_history('receiving',$id)?>
