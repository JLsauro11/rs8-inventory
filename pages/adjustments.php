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
$open=0;$posted=0;$rejected=0;foreach($rows as $r){if(in_array($r['status'],['draft','pending_approval'],true))$open++;if($r['status']==='posted')$posted++;if(in_array($r['status'],['rejected','cancelled'],true))$rejected++;}
$canCreate=is_role('admin','warehouse_supervisor','admin_officer');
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
<section class="card"><div class="card-head"><div><h3>Short / Over adjustment records</h3><p>Requests remain unchanged until an independent Warehouse Supervisor/Admin approval.</p></div><span class="tag">STOCK CONTROL</span></div>
<?=rs8_table_filters('rs8-adjustment-table',[
 ['key'=>'status','label'=>'Status','values'=>rs8_filter_options($rows,'status')],
 ['key'=>'kind','label'=>'Type','values'=>['short'=>'Short / OUT','over'=>'Over / IN']],
 ['key'=>'warehouse','label'=>'Warehouse','values'=>rs8_filter_options($rows,'location_code')]
],'Search Item Description, reference, requester...')?>
<div class="table-wrap"><table class="rs8-list-table" id="rs8-adjustment-table"><thead><tr><th>Reference / Date</th><th>Item Description / Bin</th><th>Type</th><th>Variance</th><th>Status</th><th>Actions</th></tr></thead><tbody>
<?php foreach($rows as $r):?><tr data-filter-status="<?=h($r['status'])?>" data-filter-kind="<?=h($r['adjustment_type'])?>" data-filter-warehouse="<?=h($r['location_code'])?>"><td><b><?=h($r['doc_no'])?></b><div class="ref-line"><?=fmt_date($r['created_at'])?></div></td><td><b><?=h($r['product_name'])?></b><div class="ref-line"><?=h($r['location_code'].' / '.$r['bin_code'].' · '.$r['requester'])?></div></td><td><?=badge($r['adjustment_type'])?></td><td class="num <?=((int)$r['qty_change']<0?'negative':'positive')?>"><?=((int)$r['qty_change']>0?'+':'').number_format((int)$r['qty_change'])?> PCS</td><td><?=badge($r['status'])?></td><td class="actions-cell"><a class="btn light small-btn" href="<?=h(url('adjustment',['id'=>(int)$r['id']]))?>">Open &rarr;</a></td></tr><?php endforeach;?>
<?php if(!$rows):?><tr><td colspan="6" class="empty">No adjustment requests yet. Create a Short / Over request after a verified physical count.</td></tr><?php endif;?></tbody></table></div>
</section>
<div>
<?php if($canCreate):?>
<section class="card rs8-inline-action-card rs8-adjustment-create" data-rs8-inline-action="adjustment_create"><div class="card-head"><div><h3>New Inventory Adjustment</h3><p>Select the warehouse bin and product, then enter the physical count. OVER / IN or SHORT / OUT is selected automatically.</p></div><span class="tag">STEP 1 / DRAFT</span></div>
<?=form_open('adjustment_create','stack-form rs8-adjustment-form')?><div class="rs8-adjustment-form-grid">
<?=location_input_html('location_id',$stockFixContext?(int)$stockFixContext['record']['location_id']:null)?><label class="field"><span>Storage Bin / Condition</span><select name="bin_id" data-adjust-bin required><option value="">Select warehouse first</option><?php foreach($allBins as $b):?><option value="<?=(int)$b['id']?>" data-location-id="<?=(int)$b['location_id']?>" <?= $stockFixContext && (int)$b['id']===(int)$stockFixContext['bin_id']?'selected':'' ?>><?=h($b['warehouse'].' / '.$b['code'].' ['.strtoupper($b['type']).']')?></option><?php endforeach;?></select></label>
<label class="field"><span>Item Description</span><?=select_html('product_id',product_options(),$stockFixContext?(string)$stockFixContext['product_id']:null)?></label>
<label class="field"><span>Adjustment type (automatic)</span><output class="rs8-adjustment-derived-type" data-adjust-type aria-live="polite">Calculated from actual physical count</output></label>
<label class="field"><span>System quantity (read-only)</span><input data-adjust-system type="text" readonly value="—" aria-label="Current system quantity"></label>
<?=field('Verified actual physical count','actual_qty','number','',true,'min="0" max="999999999" step="1" inputmode="numeric" data-adjust-actual')?></div>
<div class="rs8-adjustment-preview" data-adjust-preview role="status" aria-live="polite"><strong>Adjustment preview</strong><span>Select a product and storage bin to calculate the adjustment type automatically.</span></div>
<label class="field"><span>Reason / discrepancy investigation</span><textarea name="reason" maxlength="500" minlength="10" required placeholder="E.g. physical count found 5 fewer units; checked receiving and dispatch references."></textarea></label>
<label class="rs8-adjustment-checkbox"><input type="checkbox" name="confirm_count" value="yes" required><span>I physically verified this count in the selected warehouse/bin.</span></label>
<button class="btn primary">Create Draft &rarr;</button><p class="note">No stock changes here. Upload evidence in the saved request, then submit for another Warehouse Supervisor/Admin to approve.</p>
</form></section>
<?php endif;?>
<section class="card" data-rs8-info-for="adjustment-rules"><div class="card-head"><h3>Adjustment controls</h3><span class="tag">AUDITED</span></div><p class="note">Short deducts physical stock. Over adds stock. A discrepancy is NOT the same as a transfer to Damaged or a missing Receiving/Dispatch record.</p><ul class="checklist"><li>One open request per product and bin.</li><li>Attach evidence before submitting.</li><li>Requester cannot approve their own request.</li><li>Approval rechecks current stock, reservations and active audits.</li><li>Only approved requests create stock movements.</li></ul></section>
</div></div>
<script type="application/json" id="rs8-adjustment-snapshots"><?=json_encode($stockMap,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?></script>
