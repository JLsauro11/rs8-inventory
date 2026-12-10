<?php
$resume=null;
if(isset($_GET['resume_draft'])){
    $resume=rs8_intake_ready(valid_id($_GET['resume_draft']),'outbound');
}
$replacementContext=rs8_replacement_form_context('outbound',(bool)$resume);
?>
<?php if($resume):?>
<div class="alert warning">Resuming approved Product Request #<?=(int)$resume['draft']['id']?>. The uploaded source and all scanned lines are retained. Re-verify quantities and assigned warehouse before creating the transaction. Admin or designated Supervisor verified entry dispatches immediately; Admin Officer entries remain pending approval.</div>
<script id="rs8-intake-resume" type="application/json"><?=json_encode(['direction'=>'outbound','id'=>(int)$resume['draft']['id'],'warehouse'=>(int)$resume['draft']['location_id'],'form'=>$resume['form'],'document'=>['type'=>$resume['draft']['document_type'],'ref'=>$resume['draft']['document_ref'],'ocr'=>$resume['draft']['ocr_text']],'lines'=>array_map(static fn($l)=>['sourceName'=>$l['source_name'],'productId'=>(int)$l['resolved_product_id'],'qty'=>$l['source_qty'],'unit'=>$l['unit'],'factor'=>$l['pcs_per_box'],'extractedFactor'=>$l['pcs_per_box']],$resume['lines'])],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_HEX_APOS|JSON_THROW_ON_ERROR)?></script>
<?php endif;?>
<?php
// Use the original verified invoice/packing-slip reference, not the generated REQ/DR/IF.
// Manual and historical releases fall back to their saved request reference.
$officialRefSql=rs8_packaging_schema_ready()
    ?"COALESCE(NULLIF((SELECT rd.document_ref FROM receipt_documents rd WHERE rd.direction='outbound' AND rd.record_id=o.id ORDER BY rd.id DESC LIMIT 1),''),o.request_ref)"
    :'o.request_ref';
$rows=all('SELECT o.*,u.full_name,l.name AS warehouse_name,'.$officialRefSql.' AS official_reference FROM outbounds o JOIN users u ON u.id=o.created_by LEFT JOIN locations l ON l.id=o.location_id WHERE '.scope_document_condition('o.location_id').' ORDER BY o.id DESC');
$prods=product_options();$sellableBins=bin_options('available');
?>
<div class="rs8-v659-journey" aria-label="New releasing workflow"><div class="rs8-v659-journey-step"><span class="rs8-v659-step-num">1</span><div><strong>Physical pick &amp; check</strong><small>Goods and exceptions verified before encoding</small></div></div><span class="rs8-v659-journey-arrow">→</span><div class="rs8-v659-journey-step"><span class="rs8-v659-step-num">2</span><div><strong>Record / Upload</strong><small>Good for dispatch; For Packaging / Damage stay separate condition storaged</small></div></div><span class="rs8-v659-journey-arrow">→</span><div class="rs8-v659-journey-step"><span class="rs8-v659-step-num">3</span><div><strong>Approve &amp; hand over</strong><small>Admin / Supervisor authorizes stock change, then POD</small></div></div></div>
<div class="grid-2 rs8-document-page rs8-v659-list">
  <section class="card" data-rs8-help-anchor="release-checkpoints"><div class="card-head"><div><h3>Releasing requests & dispatch records</h3><p>Admin/Supervisor checked entries dispatch immediately; Admin Officer requests await approval</p></div><span class="tag">OUTBOUND</span></div><?=rs8_document_table_filters('rs8-outbound',array_merge(['requested'=>'Requested','approved'=>'Approved','picking'=>'Picking','checked'=>'Checked','dispatched'=>'Dispatched','delivered'=>'Delivered','cancelled'=>'Cancelled'],rs8_filter_options($rows,'status')),rs8_document_warehouse_filter_options($rows),'Search request, official reference, customer or DR...',['created'=>'Created date'])?><div class="table-wrap"><table id="rs8-outbound" class="rs8-list-table rs8-document-ledger"><thead><tr><th>Request / DR</th><th>Official reference</th><th>Customer Name</th><th>Warehouse</th><th>Status</th><th>Created</th><th class="actions-head">Open</th></tr></thead><tbody><?php foreach($rows as $r):?><tr data-filter-status="<?=h($r['status'])?>" data-filter-warehouse="<?=h($r['warehouse_name']??'')?>" data-filter-date-created="<?=h(substr((string)$r['created_at'],0,10))?>"><td><strong><?=h($r['doc_no'])?></strong><div class="ref-line">DR <?=h($r['dr_ref']?:'Pending')?> · <?=h($r['fulfillment_ref']?:'IF pending')?></div><?php if($r['dr_voided']):?><div class="ref-line negative"><b><?=$r['status']==='cancelled'?'VOIDED — STOCK REVERSED':'DR VOIDED — NO STOCK RETURN'?></b></div><?php endif;?></td><td><strong><?=h(trim((string)($r['official_reference']??''))?:'—')?></strong></td><td><?=h($r['customer'])?></td><td><?=h($r['warehouse_name']??'Legacy / unassigned')?></td><td><?=($r['workflow_mode']??'legacy')==='prechecked'&&$r['status']==='requested'?'<span class="tag">Awaiting approval</span>':badge($r['status'])?></td><td><?=fmt_date($r['created_at'])?></td><td class="actions-cell"><div class="rs8-row-actions"><a class="btn light small-btn" href="<?=h(url('releasing',['id'=>(int)$r['id']]))?>">Open &rarr;</a></div></td></tr><?php endforeach;?><?php if(!$rows):?><tr><td colspan="7" class="empty">No releasing requests yet.</td></tr><?php endif;?></tbody></table></div></section>
  <div><?php if(!rs8_prechecked_schema_ready()):?><section class="card"><div class="alert warning">v6.59 migration pending: Admin must complete <b>System Maintenance → Database Upgrades</b>. Historical releasing documents remain available.</div></section><?php endif;?><?php if(rs8_prechecked_schema_ready() && is_role('admin','warehouse_supervisor','admin_officer')):?>
    <section class="card rs8-inline-action-card" data-rs8-inline-action="outbound_create">
      <div class="card-head"><h3>New release — prechecked</h3><span class="tag"><?=is_role('admin','warehouse_supervisor')?'DIRECT DISPATCH':'SUBMIT FOR APPROVAL'?></span></div>
      <p class="note rs8-release-note">Physical picking and quality checking are already complete. Admin/Supervisor checked entries dispatch immediately; Admin Officer entries need approval. Only Good stock ships; For Packaging / Damage stock is separate condition storaged.</p>
      <?php if(!$prods||!$sellableBins):?><div class="alert warning">Create products and an Available storage bin before submitting.</div><?php endif;?>
      <?=form_open('outbound_create','stack-form')?>
      <?php if($resume):?><input type="hidden" name="receipt_draft_id" value="<?=(int)$resume['draft']['id']?>"><?php endif;?>
      <?php if($replacementContext):?>
        <input type="hidden" name="replacement_context_id" value="<?=(int)$replacementContext['id']?>">
        <?=rs8_replacement_form_summary($replacementContext)?>
        <?=rs8_replacement_warehouse_html($replacementContext)?>
      <?php else:?><?=location_input_html('location_id',null,true)?><?php endif;?>
      <script type="application/json" data-rs8-quality-bin-map><?=json_encode(rs8_prechecked_quality_bin_map(),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_HEX_APOS|JSON_THROW_ON_ERROR)?></script>
      <script type="application/json" data-rs8-good-bin-map><?=json_encode(rs8_prechecked_good_bin_map(),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_HEX_APOS|JSON_THROW_ON_ERROR)?></script>
      <div class="rs8-receiving-entry rs8-releasing-entry" data-rs8-releasing-entry data-rs8-replacement-mode="<?=h($replacementContext['mode']??'')?>">
        <input type="hidden" name="outbound_input_mode" value="<?=h($replacementContext['mode']??'upload')?>" data-rs8-release-mode>
        <div class="rs8-receiving-mode-tabs" role="tablist" aria-label="Releasing request entry method">
          <button type="button" role="tab" aria-selected="<?=($replacementContext['mode']??'upload')==='upload'?'true':'false'?>" aria-controls="rs8-release-upload" data-rs8-release-tab="upload" <?=($replacementContext['mode']??'upload')==='manual'?'disabled':''?>>&#8593; Upload Invoice / Packing Slip</button>
          <button type="button" role="tab" aria-selected="<?=($replacementContext['mode']??'upload')==='manual'?'true':'false'?>" aria-controls="rs8-release-manual" data-rs8-release-tab="manual" <?=($replacementContext['mode']??'manual')==='upload'?'disabled':''?>>&#9998; Single Manual Input</button>
        </div>
        <p class="rs8-mode-lock-hint" data-rs8-release-lock-message hidden></p>
        <section class="rs8-receiving-panel" data-rs8-release-panel="upload" id="rs8-release-upload" role="tabpanel" <?=($replacementContext['mode']??'upload')==='manual'?'hidden':''?>>
          <p class="rs8-v659-upload-hint">Review each scanned product and its Good / For Packaging / Damage PCS once, just like Receiving. The warehouse's MAIN (or sole Available) bin is assigned automatically to this scanned release; check that physically picked items came from that bin. Use Single Manual Input if a different source bin was used. Insufficient stock will block posting.</p>
          <label class="field rs8-party-field"><span>Customer Name (from Ship To)</span><input type="text" name="customer" value="<?=h($replacementContext['party']??'')?>" maxlength="180" data-rs8-customer-upload required readonly placeholder="Auto-detected after scanning"></label>
          <p class="rs8-party-hint" data-rs8-customer-hint role="status">Customer Name will come from the first line under Ship To.</p>
          <?=rs8_receipt_widget('outbound',(int)($resume['form']['replacement_record_id']??(($replacementContext['mode']??'')==='upload'?$replacementContext['id']:0)))?>
          <!-- OCR quality allocations and automatically validated source bins are POSTed
               invisibly; manual entry alone retains a per-line pick-bin selector. -->
          <div id="outbound-lines" data-rs8-upload-verified-lines hidden aria-hidden="true"></div>
          <label class="field"><span>Notes (optional)</span><textarea name="notes" rows="2" placeholder="Priority or logistics instructions..."></textarea></label>
          <p class="rs8-submit-readiness" data-rs8-release-readiness role="status"></p>
          <div class="rs8-entry-actions">
            <?php if(!$resume):?><button class="btn light rs8-reset-entry" type="button" data-rs8-release-reset>↻ Reset Entry</button><?php endif;?>
            <button type="submit" class="btn primary rs8-release-submit" disabled aria-disabled="true"><?=is_role('admin','warehouse_supervisor')?'Confirm verified release &amp; dispatch &#8594;':'Submit checked release for approval &#8594;'?></button>
          </div>
        </section>
        <section class="rs8-receiving-panel" data-rs8-release-panel="manual" id="rs8-release-manual" role="tabpanel" <?=($replacementContext['mode']??'upload')==='manual'?'':'hidden'?>>
          <h4 class="rs8-entry-heading">Single Manual Input</h4>
          <label class="field rs8-party-field"><span>Customer Name <span class="rs8-required" aria-hidden="true">*</span></span><input type="text" name="customer" value="<?=h($replacementContext['party']??'')?>" maxlength="180" required disabled placeholder="Customer or delivery recipient"></label>
          <label class="field"><span>Document / PO / DR Reference <span class="rs8-required" aria-hidden="true">*</span></span><input type="text" name="manual_ref" value="<?=h(($replacementContext['mode']??'')==='manual'?$replacementContext['reference']:'')?>" <?=($replacementContext['mode']??'')==='manual'?'readonly':''?> maxlength="120" placeholder="Enter official document, PO or DR reference" autocomplete="off" required disabled></label>
          <?php if(($replacementContext['mode']??'')==='manual'):?><input type="hidden" name="manual_replace_confirmed" value="yes" disabled><?php elseif(is_role('admin','admin_officer')&&!$replacementContext):?><p class="note rs8-replacement-entry-hint">Replacing a cancelled manual document? Open its original transaction and choose Create corrected replacement.</p><?php endif;?>
          <div class="section-label">Physically checked products / pick bins (PCS)</div>
          <p class="note">Good items are dispatchable from Available stock. Select For Packaging / Damage to separate condition storage physically checked exceptions instead of shipping them.</p>
          <div id="outbound-manual-lines"><div class="item-line">
            <label class="field"><span>Item Description</span><?=select_html('product_id[]',$prods)?></label>
            <?=field('Qty (PCS)','qty[]','number','',true,'min="1" step="1"')?>
            <label class="field"><span>Pick from (available)</span><?=select_bin_html('bin_id[]','available')?></label><?=rs8_prechecked_quality_controls('outbound')?>
            <button type="button" class="btn light small-btn rs8-manual-remove-line" data-remove-line aria-label="Remove product line">Remove line</button>
          </div></div><?=rs8_prechecked_line_summary_html()?>
          <button type="button" class="btn ghost" data-add-line="outbound-manual-lines" data-template="outbound-manual-line-template">+ Add item line</button>
          <label class="opening-attestation rs8-manual-attestation"><input type="checkbox" name="release_manual_verified" value="yes" data-rs8-release-manual-confirm><span>I physically verified the products, PCS, pick bins, conditions, and document reference.</span></label>
          <label class="field"><span>Notes (optional)</span><textarea name="notes" rows="2" placeholder="Priority or logistics instructions..." disabled></textarea></label>
          <p class="rs8-submit-readiness" data-rs8-release-readiness role="status"></p>
          <div class="rs8-entry-actions">
            <?php if(!$resume):?><button class="btn light rs8-reset-entry" type="button" data-rs8-release-reset disabled>↻ Reset Entry</button><?php endif;?>
            <button type="submit" class="btn primary rs8-release-submit" disabled aria-disabled="true"><?=is_role('admin','warehouse_supervisor')?'Confirm verified release &amp; dispatch &#8594;':'Submit checked release for approval &#8594;'?></button>
          </div>
        </section>
        <template id="outbound-line-template"><div class="item-line rs8-release-line">
          <label class="field"><span>Item Description</span><?=select_html('product_id[]',$prods)?></label>
          <?=field('Qty (PCS)','qty[]','number','',true,'min="1" step="1"')?>
          <label class="field"><span>Pick from (available)</span><?=select_bin_html('bin_id[]','available')?></label><?=rs8_prechecked_quality_controls('outbound')?>
          <button type="button" class="line-remove" data-remove-line aria-label="Remove product line">&times;</button>
        </div></template>
        <template id="outbound-manual-line-template"><div class="item-line rs8-release-line">
          <label class="field"><span>Item Description</span><?=select_html('product_id[]',$prods)?></label>
          <?=field('Qty (PCS)','qty[]','number','',true,'min="1" step="1"')?>
          <label class="field"><span>Pick from (available)</span><?=select_bin_html('bin_id[]','available')?></label><?=rs8_prechecked_quality_controls('outbound')?>
          <button type="button" class="btn light small-btn rs8-manual-remove-line" data-remove-line aria-label="Remove product line">Remove line</button>
        </div></template>
      </div></form>
    </section><?php endif;?>
    <section class="card" data-rs8-info-for="release-checkpoints"><h3>Releasing approval controls</h3><div class="workflow-steps"><span>Picked &amp; checked</span><b>→</b><span>Submit / confirm handover</span><b>→</b><span>Auto-dispatch or approval</span><b>→</b><span>POD</span></div><p class="note">Only Good quantities are shipped and deducted. Quality exceptions transfer to For Packaging / Damage bins without leaving the warehouse. Legacy requests preserve the existing multi-step process.</p></section>
  </div>
</div>
