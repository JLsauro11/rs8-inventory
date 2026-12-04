<?php
$stockFixContext=rs8_stock_resolution_v696_context();
if($stockFixContext)echo rs8_stock_resolution_v696_panel($stockFixContext,'adjustments');
?>
<?php
$ready=rs8_adjustments_schema_ready();
if (!$ready): ?>
<section class="card"><div class="card-head"><h3>Inventory Adjustment setup</h3><span class="tag">ADMIN UPGRADE</span></div>
<p>This module records Short (Inventory OUT) and Over (Inventory IN) requests with independent approval. No stock quantity is changed until approval.</p>
<?php if(is_role('admin')): ?><a class="btn primary" href="index.php?page=system_maintenance&amp;tab=upgrades">Run / Verify v6.7 Database Upgrade &rarr;</a><?php else: ?><p class="alert warning">Ask your Administrator to enable the Inventory Adjustment database upgrade.</p><?php endif; ?></section>
<?php return; endif;
$rows=all("SELECT a.*,p.name AS product_name,p.unit,b.code AS bin_code,b.type AS bin_type,l.code AS location_code,u.full_name AS requester,(SELECT COUNT(*) FROM attachments e WHERE e.record_type='adjustment' AND e.record_id=a.id) AS evidence_count,(SELECT MAX(e.id) FROM attachments e WHERE e.record_type='adjustment' AND e.record_id=a.id) AS evidence_id FROM inventory_adjustments a JOIN products p ON p.id=a.product_id JOIN bins b ON b.id=a.bin_id JOIN locations l ON l.id=a.location_id JOIN users u ON u.id=a.created_by WHERE ".scope_condition('a.location_id')." ORDER BY a.id DESC");
$open=0;$posted=0;$rejected=0;foreach($rows as $r){if(in_array($r['status'],['draft','pending_approval'],true))$open++;if($r['status']==='posted')$posted++;if(in_array($r['status'],['rejected','cancelled'],true))$rejected++;}
$canCreate=is_role('admin','warehouse_supervisor','admin_officer');
$datesReady=rs8_adjustment_dates_schema_ready();
$documentReady=rs8_adjustment_document_schema_ready();
$preselected=[];$rawBatch=$_GET['batch_ids']??'';
if(is_string($rawBatch)&&strlen($rawBatch)<=600&&preg_match('/^\d+(?:,\d+){0,49}$/D',$rawBatch))$preselected=array_map('intval',explode(',',$rawBatch));
$canBatchApprove=can_supervise();
$canDirectPost=is_role('admin');
$allBins=all('SELECT b.id,b.location_id,b.code,b.type,l.name AS warehouse FROM bins b JOIN locations l ON l.id=b.location_id WHERE b.is_active=1 AND l.is_active=1 AND '.scope_condition('b.location_id').' ORDER BY l.name,b.type,b.code');
$stockSnapshots=all('SELECT s.product_id,s.bin_id,s.qty FROM stock_balances s JOIN bins b ON b.id=s.bin_id WHERE '.scope_condition('b.location_id'));
$stockMap=[];foreach($stockSnapshots as $s)$stockMap[(int)$s['product_id'].':'.(int)$s['bin_id']]=(int)$s['qty'];
?>
<div class="stats-grid rs8-adjustment-stats" style="grid-template-columns:repeat(3,minmax(0,1fr))">
  <div class="stat-card"><div class="stat-label">Draft / Pending</div><div class="stat-num"><?=number_format($open)?></div><div class="stat-sub">No stock posted yet</div></div>
  <div class="stat-card"><div class="stat-label">Posted adjustments</div><div class="stat-num"><?=number_format($posted)?></div><div class="stat-sub">Approved ledger movements</div></div>
  <div class="stat-card"><div class="stat-label">Cancelled / Rejected</div><div class="stat-num"><?=number_format($rejected)?></div><div class="stat-sub">Retained for traceability</div></div>
</div>
<div class="grid-2 rs8-adjustment-grid">
<section class="card"><div class="card-head"><div><h3>Short / Over adjustment records</h3><p>Drafts do not change stock until independently approved or directly posted by an Admin.</p></div><span class="tag">STOCK CONTROL</span></div>
<?=rs8_table_filters('rs8-adjustment-table',[
 ['key'=>'status','label'=>'Status','values'=>rs8_filter_options($rows,'status')],
 ['key'=>'kind','label'=>'Type','values'=>['short'=>'Short / OUT','over'=>'Over / IN']],
 ['key'=>'warehouse','label'=>'Warehouse','values'=>rs8_filter_options($rows,'location_code')]
],'Search Item Description, Document #, reference, requester...',['creation'=>'Creation Date','document'=>'Document Date','created'=>'Recorded in system'],true)?>
<?php if($canCreate):?>
<form action="index.php" method="post" enctype="multipart/form-data" id="rs8-adjustment-batch-form" class="rs8-adjustment-batch-form stack-form">
<?=csrf().here_field()?><input type="hidden" name="action" value="adjustment_batch">
<div class="rs8-adjustment-batch-head"><strong>Batch actions</strong><span data-adjust-batch-count>0 selected</span><button type="button" class="btn light small-btn" data-adjust-batch-clear>Clear selection</button></div>
<div class="rs8-adjustment-batch-controls" data-adjust-batch-controls hidden><label class="field"><span>Action</span><select name="batch_operation" required data-rs8-no-search><option value="">Select action</option><option value="evidence">Attach shared evidence</option><?php if(!$canDirectPost):?><option value="submit">Submit selected for approval</option><?php endif;?><?php if($canBatchApprove):?><option value="approve">Approve &amp; post selected</option><?php endif;?><?php if($canDirectPost):?><option value="direct_post">Direct post selected drafts</option><?php endif;?></select></label><button type="submit" class="btn primary" data-adjust-batch-submit disabled>Apply to selected</button></div>
<div class="rs8-adjustment-batch-evidence" data-adjust-batch-evidence hidden><label class="field"><span>Physical count sheet (PDF / image)</span><input type="file" name="proof" accept="application/pdf,image/jpeg,image/png,image/webp" disabled></label><label class="rs8-adjustment-checkbox"><input type="checkbox" name="confirm_batch_evidence" value="yes" disabled><span>This evidence covers every selected product and its verified count.</span></label></div>
<div class="rs8-adjustment-batch-evidence" data-adjust-batch-note hidden><label class="field"><span>Approval note (optional)</span><textarea name="approval_note" maxlength="500" rows="2" disabled></textarea></label><label class="rs8-adjustment-checkbox"><input type="checkbox" name="confirm_batch_review" value="yes" disabled><span>I reviewed every selected actual count, discrepancy reason and supporting document.</span></label></div>
<p class="note" data-adjust-batch-message role="status" aria-live="polite">Select draft or pending records from the same warehouse and bin (up to 50).</p>
</form>
<?php endif;?>
<div class="table-wrap"><table class="rs8-list-table" id="rs8-adjustment-table"><thead><tr><?php if($canCreate):?><th class="bulk-select-head">Select</th><?php endif;?><th>Reference / Date</th><th>Item Description / Bin</th><th>Type</th><th>Variance</th><th>Status</th><th>Actions</th></tr></thead><tbody>
<?php foreach($rows as $r):?><tr data-filter-status="<?=h($r['status'])?>" data-filter-kind="<?=h($r['adjustment_type'])?>" data-filter-warehouse="<?=h($r['location_code'])?>" data-filter-date-creation="<?=h($r['creation_date']??'')?>" data-filter-date-document="<?=h($r['document_date']??'')?>" data-filter-date-created="<?=h(substr((string)$r['created_at'],0,10))?>"><?php if($canCreate):?><td class="bulk-select-cell"><?php if(in_array($r['status'],['draft','pending_approval'],true)):?><input type="checkbox" form="rs8-adjustment-batch-form" name="batch_ids[]" value="<?=(int)$r['id']?>" aria-label="Select <?=h($r['doc_no'])?>" data-adjust-batch-item data-reference="<?=h($r['doc_no'])?>" data-location="<?=(int)$r['location_id']?>" data-bin="<?=(int)$r['bin_id']?>" data-status="<?=h($r['status'])?>" data-evidence="<?=(int)$r['evidence_count']?>" data-own="<?=((int)$r['created_by']===u_id()?'1':'0')?>" <?=in_array((int)$r['id'],$preselected,true)?'checked':''?>><?php else:?>—<?php endif;?></td><?php endif;?><td><b><?=h($r['doc_no'])?></b><div class="ref-line">Document #: <?=h($r['document_number']??'—')?></div><div class="ref-line">Document: <?=h(rs8_adjustment_date_label($r['document_date']??null))?></div><div class="ref-line">Creation: <?=h(rs8_adjustment_date_label($r['creation_date']??null))?></div><?php if(empty($r['document_date'])||empty($r['creation_date'])):?><div class="ref-line">Recorded: <?=fmt_date($r['created_at'])?></div><?php endif;?></td><td><b><?=h($r['product_name'])?></b><div class="ref-line"><?=h($r['location_code'].' / '.$r['bin_code'].' · '.$r['requester'])?></div></td><td><?=badge($r['adjustment_type'])?></td><td class="num <?=((int)$r['qty_change']<0?'negative':'positive')?>"><?=((int)$r['qty_change']>0?'+':'').number_format((int)$r['qty_change'])?> PCS<div class="ref-line"><?=number_format((int)$r['system_qty'])?> → <?=number_format((int)$r['actual_qty'])?> PCS</div></td><td><?=badge($r['status'])?><?php if(in_array($r['status'],['draft','pending_approval'],true)):?><div class="ref-line"><?=(int)$r['evidence_count']?> evidence file(s)<?php if(!empty($r['evidence_id'])):?> · <a class="table-link" target="_blank" rel="noopener" href="download.php?id=<?=(int)$r['evidence_id']?>&amp;view=1">View latest</a><?php endif;?></div><?php endif;?></td><td class="actions-cell"><a class="btn light small-btn" href="<?=h(url('adjustment',['id'=>(int)$r['id']]))?>">Open &rarr;</a></td></tr><?php endforeach;?>
<?php if(!$rows):?><tr><td colspan="<?=$canCreate?7:6?>" class="empty">No adjustment requests yet. Create a Short / Over request after a verified physical count.</td></tr><?php endif;?></tbody></table></div>
</section>
<div>
<?php if($canCreate&&(!$datesReady||!$documentReady)):?>
<section class="card"><div class="card-head"><h3>New Inventory Adjustment</h3><span class="tag">UPGRADE REQUIRED</span></div><p class="alert warning">Install the required Inventory Adjustment database upgrades (v7.17 Dates and v7.21 Document #) before creating new drafts. Existing adjustments remain available.</p><?php if(is_role('admin')):?><a class="btn primary" href="index.php?page=system_maintenance&amp;tab=upgrades">Open Database Upgrades &rarr;</a><?php endif;?></section>
<?php elseif($canCreate):?>
<section class="card rs8-inline-action-card rs8-adjustment-create" data-rs8-inline-action="adjustment_create"><div class="card-head"><div><h3>New Inventory Adjustment</h3><p>Select a warehouse, bin and multiple products. Enter each verified physical count.</p></div><span class="tag">SHORT / OVER</span></div>
<?=form_open('adjustment_create','stack-form rs8-adjustment-form')?><div class="rs8-adjustment-form-grid">
<?=location_input_html('location_id',$stockFixContext?(int)$stockFixContext['record']['location_id']:null)?><label class="field"><span>Storage Bin / Condition</span><select name="bin_id" data-adjust-bin required><option value="">Select warehouse first</option><?php foreach($allBins as $b):?><option value="<?=(int)$b['id']?>" data-location-id="<?=(int)$b['location_id']?>" <?= $stockFixContext && (int)$b['id']===(int)$stockFixContext['bin_id']?'selected':'' ?>><?=h($b['warehouse'].' / '.$b['code'].' ['.strtoupper($b['type']).']')?></option><?php endforeach;?></select></label>
<?=field('Document Date','document_date','date','',true,'min="1000-01-01" max="9999-12-31"')?>
<?=field('Creation Date','creation_date','date',date('Y-m-d'),true,'min="1000-01-01" max="9999-12-31"')?>
</div>
<p class="note rs8-adjustment-date-note">Both dates apply to every selected item. The actual system creation and posting times are recorded automatically.</p>
<?=field('Document # (optional)','document_number','text','',false,'maxlength="100" placeholder="Enter document number" autocomplete="off"')?>
<p class="note">The same Document # applies to every selected item. Each adjustment keeps its own system-generated ADJ reference.</p>
<input type="hidden" name="adjustment_mode" value="batch">
<div class="rs8-adjustment-picker">
  <label id="rs8-adjust-items-label" class="rs8-adjustment-label">Item Description</label>
  <button type="button" class="rs8-adjustment-picker-trigger" aria-labelledby="rs8-adjust-items-label rs8-adjust-items-value" aria-expanded="false" aria-controls="rs8-adjust-items-panel" data-adjust-picker><span id="rs8-adjust-items-value">Select items...</span></button>
  <div class="rs8-adjustment-picker-panel" id="rs8-adjust-items-panel" data-adjust-picker-panel hidden>
    <label class="field"><span class="sr-only">Search items</span><input type="search" data-adjust-search placeholder="Search item description..." autocomplete="off"></label>
    <div data-adjust-options class="rs8-adjustment-picker-options" role="group" aria-label="Available products"></div>
    <div class="rs8-adjustment-picker-footer"><small data-adjust-search-status role="status"></small><button type="button" class="btn secondary small-btn" data-adjust-picker-done>Done</button></div>
  </div>
</div>
<div class="rs8-adjustment-items" data-adjust-items aria-label="Selected products"></div>
<div class="rs8-adjustment-preview" data-adjust-preview role="status" aria-live="polite"><strong>0 items selected</strong><span>Select items and enter each actual physical count.</span></div>
<noscript><p class="alert warning">JavaScript is required to select and verify multiple adjustment items.</p></noscript>
<label class="field"><span>Reason / discrepancy investigation (all selected items)</span><textarea name="reason" maxlength="500" minlength="10" required placeholder="E.g. physical count found 5 fewer units; checked receiving and dispatch references."></textarea></label>
<label class="rs8-adjustment-checkbox"><input type="checkbox" name="confirm_count" value="yes" required><span>I physically verified every selected item's actual count in the selected warehouse/bin.</span></label>
<label class="field"><span>Supporting Document <?= $canDirectPost?'(required for direct posting)':'(optional for draft)'?></span><input type="file" name="proof" data-adjust-create-proof accept="application/pdf,image/jpeg,image/png,image/webp"><small class="muted">PDF, JPG, PNG or WEBP · max 10 MB. One file covers all selected items.</small></label>
<p class="alert warning rs8-adjustment-error" data-adjust-error role="alert" hidden></p>
<div class="rs8-adjustment-create-actions">
<button type="submit" name="adjustment_operation" value="draft" class="btn <?= $canDirectPost?'secondary':'primary'?>" data-adjust-create disabled>Create Draft(s)</button>
<?php if($canDirectPost):?><button type="submit" name="adjustment_operation" value="direct_post" class="btn primary" data-adjust-direct-post disabled>Create &amp; Post &rarr;</button><?php endif;?>
</div>
<p class="note"><?= $canDirectPost?'Drafts leave stock unchanged. Create &amp; Post immediately updates Current Stocks and Movement History after verification.':'Drafts leave stock unchanged until independently approved.'?></p>
</form></section>
<?php endif;?>
<section class="card" data-rs8-info-for="adjustment-rules"><div class="card-head"><h3>Adjustment controls</h3><span class="tag">AUDITED</span></div><p class="note">Short deducts physical stock. Over adds stock. A discrepancy is NOT the same as a transfer to Damaged or a missing Receiving/Dispatch record.</p><ul class="checklist"><li>One open request per product and bin.</li><li>Attach evidence before submitting.</li><li>Independent approval cannot be performed by the requester. Admin may explicitly direct-post a verified Draft.</li><li>Approval rechecks current stock, reservations and active audits.</li><li>Only posted requests create stock movements.</li></ul></section>
</div></div>
<script type="application/json" id="rs8-adjustment-products"><?=json_encode(['options'=>product_options(),'initial'=>$stockFixContext?(int)$stockFixContext['product_id']:null],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?></script>
<script type="application/json" id="rs8-adjustment-snapshots"><?=json_encode($stockMap,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?></script>
