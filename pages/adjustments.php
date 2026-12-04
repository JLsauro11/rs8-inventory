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
$rows=all("SELECT a.*,p.name AS product_name,p.unit,b.code AS bin_code,b.type AS bin_type,l.code AS location_code,u.full_name AS requester FROM inventory_adjustments a JOIN products p ON p.id=a.product_id JOIN bins b ON b.id=a.bin_id JOIN locations l ON l.id=a.location_id JOIN users u ON u.id=a.created_by WHERE ".scope_condition('a.location_id')." ORDER BY a.id DESC");
$canCreate=is_role('admin','warehouse_supervisor');
$batchReady=rs8_adjustment_batch_schema_ready();
$groups=rs8_adjustment_group_records($rows);
$open=0;$posted=0;$rejected=0;foreach($groups as $group){$status=$group[0]['status'];if(in_array($status,['draft','pending_approval'],true))$open++;elseif($status==='posted')$posted++;elseif(in_array($status,['rejected','cancelled'],true))$rejected++;}
$datesReady=rs8_adjustment_dates_schema_ready();
$documentReady=rs8_adjustment_document_schema_ready();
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
<section class="card"><div class="card-head"><div><h3>Short / Over adjustment records</h3><p>One record per adjustment batch. Admin posts immediately; Supervisor submissions await Admin approval.</p></div><span class="tag">STOCK CONTROL</span></div>
<?=rs8_table_filters('rs8-adjustment-table',[
 ['key'=>'status','label'=>'Status','values'=>rs8_filter_options($rows,'status')],
 ['key'=>'kind','label'=>'Type','values'=>['short'=>'Short / OUT','over'=>'Over / IN','mixed'=>'Short & Over']],
 ['key'=>'warehouse','label'=>'Warehouse','values'=>rs8_filter_options($rows,'location_code')]
],'Search Item Description, Document #, reference, requester...',['creation'=>'Creation Date','document'=>'Document Date','created'=>'Recorded in system'],true)?>
<?php if($batchReady&&$canCreate):?>
<form action="index.php" method="post" id="rs8-adjustment-batch-form" class="rs8-adjustment-batch-form stack-form" data-admin="<?=$canDirectPost?'1':'0'?>">
<?=csrf().here_field()?><input type="hidden" name="action" value="adjustment_batch">
<div class="rs8-adjustment-batch-head"><strong>Batch actions</strong><span data-adjust-batch-count>0 selected</span><button type="button" class="btn light small-btn" data-adjust-batch-clear>Clear selection</button></div>
<div class="rs8-adjustment-batch-controls" data-adjust-batch-controls hidden><label class="field"><span>Action</span><select name="batch_operation" required data-rs8-no-search><option value="">Select action</option><?php if($canDirectPost):?><option value="direct_post">Post existing draft</option><option value="approve">Approve &amp; post batch</option><option value="group_legacy">Group existing records</option><?php else:?><option value="submit">Submit existing draft for approval</option><?php endif;?><option value="cancel"><?=$canDirectPost?'Cancel batch':'Request cancellation'?></option></select></label><button type="submit" class="btn primary" data-adjust-batch-submit disabled>Apply to selected</button></div>
<div class="rs8-adjustment-batch-evidence" data-adjust-batch-note hidden><label class="rs8-adjustment-checkbox"><input type="checkbox" name="confirm_batch_review" value="yes" disabled><span data-adjust-batch-confirm-label>I verified all selected counts.</span></label></div>
<p class="note" data-adjust-batch-message role="status" aria-live="polite">Select one batch to process or cancel.</p>
</form>
<?php endif;?>
<div class="table-wrap"><table class="rs8-list-table" id="rs8-adjustment-table"><thead><tr><th class="bulk-select-head">Select</th><th class="rs8-adjustment-ref-head">Reference / Date</th><th>Item Description / Bin</th><th class="rs8-adjustment-type-head">Type</th><th class="rs8-adjustment-variance-head">Variance</th><th class="rs8-adjustment-status-head">Status</th><th class="actions-head">Actions</th></tr></thead><tbody>
<?php foreach($groups as $anchor=>$group):
$r=$group[0];$short=0;$over=0;$minus=0;$plus=0;
foreach($group as $line){$delta=(int)$line['qty_change'];if($delta<0){$short++;$minus+=$delta;}else{$over++;$plus+=$delta;}}
$kind=$short&&$over?'mixed':($short?'short':'over');$grouped=!empty($r['batch_id']);$pending=$batchReady?rs8_adjustment_group_pending($group):null;
$ref=$grouped?docno('BATCH',(int)$anchor):$r['doc_no'];
?>
<tr data-filter-status="<?=h($r['status'])?>" data-filter-kind="<?=h($kind)?>" data-filter-warehouse="<?=h($r['location_code'])?>" data-filter-date-creation="<?=h($r['creation_date']??'')?>" data-filter-date-document="<?=h($r['document_date']??'')?>" data-filter-date-created="<?=h(substr((string)$r['created_at'],0,10))?>">
<td class="bulk-select-cell"><?php if($batchReady&&!$pending&&in_array($r['status'],['draft','pending_approval','posted'],true)):?><input type="checkbox" form="rs8-adjustment-batch-form" name="batch_ids[]" value="<?=(int)$anchor?>" aria-label="Select <?=h($ref)?>" data-adjust-batch-item data-location="<?=(int)$r['location_id']?>" data-bin="<?=(int)$r['bin_id']?>" data-status="<?=h($r['status'])?>" data-grouped="<?=$grouped?'1':'0'?>" data-document="<?=h($r['document_number']??'')?>" data-own="<?=((int)$r['created_by']===u_id()?'1':'0')?>"><?php else:?>—<?php endif;?></td>
<td><b><?=h($ref)?></b><div class="ref-line">Document #: <?=h($r['document_number']??'—')?></div><div class="ref-line">Document: <?=h(rs8_adjustment_date_label($r['document_date']??null))?></div><div class="ref-line">Creation: <?=h(rs8_adjustment_date_label($r['creation_date']??null))?></div><?php if(!$grouped):?><div class="ref-line">Legacy record</div><?php endif;?></td>
<td><b><?=count($group)===1?h($r['product_name']):count($group).' items'?></b><?php if(count($group)>1):?><div class="ref-line"><?=h(implode(' · ',array_column($group,'product_name')))?></div><?php endif;?><div class="ref-line"><?=h($r['location_code'].' / '.$r['bin_code'].' · '.$r['requester'])?></div></td>
<td><div class="rs8-adjustment-type-stack"><?php if($short):?><?=badge('short')?><?php endif;?><?php if($over):?><?=badge('over')?><?php endif;?></div></td>
<td><div class="rs8-adjustment-variance-stack"><?php if($minus):?><div class="num negative"><?=number_format($minus)?> PCS</div><?php endif;?><?php if($plus):?><div class="num positive">+<?=number_format($plus)?> PCS</div><?php endif;?></div></td>
<td class="rs8-adjustment-status-cell"><?=badge($r['status'])?><?php if($pending):?><div class="ref-line">Cancellation pending</div><?php endif;?></td>
<td class="actions-cell"><a class="btn light small-btn rs8-adjustment-open" href="<?=h(url('adjustment',['id'=>(int)$anchor]))?>">Open &rarr;</a></td></tr>
<?php endforeach;?>
<?php if(!$groups):?><tr><td colspan="7" class="empty">No adjustment batches yet.</td></tr><?php endif;?></tbody></table></div>
</section>
<div>
<?php if($canCreate&&(!$datesReady||!$documentReady||!$batchReady)):?>
<section class="card"><div class="card-head"><h3>New Inventory Adjustment</h3><span class="tag">UPGRADE REQUIRED</span></div><p class="alert warning">Install Inventory Adjustment Batches (v7.26) and any preceding pending upgrades. Existing adjustments remain available.</p><?php if(is_role('admin')):?><a class="btn primary" href="index.php?page=system_maintenance&amp;tab=upgrades">Open Database Upgrades &rarr;</a><?php endif;?></section>
<?php elseif($canCreate):?>
<section class="card rs8-inline-action-card rs8-adjustment-create" data-rs8-inline-action="adjustment_create"><div class="card-head"><div><h3>New Inventory Adjustment</h3><p>Select a warehouse, bin and multiple products. Enter each verified physical count.</p></div><span class="tag">SHORT / OVER</span></div>
<?=form_open('adjustment_create','stack-form rs8-adjustment-form')?><div class="rs8-adjustment-form-grid">
<?=location_input_html('location_id',$stockFixContext?(int)$stockFixContext['record']['location_id']:null)?><label class="field"><span>Storage Bin / Condition</span><select name="bin_id" data-adjust-bin required><option value="">Select warehouse first</option><?php foreach($allBins as $b):?><option value="<?=(int)$b['id']?>" data-location-id="<?=(int)$b['location_id']?>" <?= $stockFixContext && (int)$b['id']===(int)$stockFixContext['bin_id']?'selected':'' ?>><?=h($b['warehouse'].' / '.$b['code'].' ['.strtoupper($b['type']).']')?></option><?php endforeach;?></select></label>
<?=field('Document Date','document_date','date','',true,'min="1000-01-01" max="9999-12-31"')?>
<?=field('Creation Date','creation_date','date',date('Y-m-d'),true,'min="1000-01-01" max="9999-12-31"')?>
</div>
<p class="note rs8-adjustment-date-note">Both dates apply to every selected item. The actual system creation and posting times are recorded automatically.</p>
<?=field('Document # (optional)','document_number','text','',false,'maxlength="100" placeholder="Enter document number" autocomplete="off"')?>
<p class="note">All selected items share one batch and Document #. Individual ADJ references remain in Movement History.</p>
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
<p class="alert warning rs8-adjustment-error" data-adjust-error role="alert" hidden></p>
<button type="submit" class="btn primary" data-adjust-create <?=$canDirectPost?'data-adjust-admin="1"':''?> disabled><?=$canDirectPost?'Create &amp; Post':'Submit for Admin approval'?> &rarr;</button>
<p class="note"><?=$canDirectPost?'All items post together after confirmation.':'All items are submitted as one batch. Stock changes only after Admin approval.'?></p>
</form></section>
<?php endif;?>
<section class="card" data-rs8-info-for="adjustment-rules"><div class="card-head"><h3>Adjustment controls</h3><span class="tag">AUDITED</span></div><p class="note">Short deducts physical stock. Over adds stock. A discrepancy is NOT the same as a transfer to Damaged or a missing Receiving/Dispatch record.</p><ul class="checklist"><li>One open request per product and bin.</li><li>Admin posts directly. Supervisor requests require Admin approval.</li><li>Cancel a batch as one transaction. Posted cancellations reverse stock and retain history.</li><li>Approval rechecks current stock, reservations and active audits.</li><li>Only posted requests create stock movements.</li></ul></section>
</div></div>
<script type="application/json" id="rs8-adjustment-products"><?=json_encode(['options'=>product_options(),'initial'=>$stockFixContext?(int)$stockFixContext['product_id']:null],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?></script>
<script type="application/json" id="rs8-adjustment-snapshots"><?=json_encode($stockMap,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?></script>
