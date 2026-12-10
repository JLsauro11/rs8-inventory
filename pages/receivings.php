<?php
$stockFixContext=rs8_stock_resolution_v696_context();
if($stockFixContext)echo rs8_stock_resolution_v696_panel($stockFixContext,'receivings');
?>
<?php
$resume=null;
if(isset($_GET['resume_draft'])){
    $resume=rs8_intake_ready(valid_id($_GET['resume_draft']),'receiving');
}
$replacementContext=rs8_replacement_form_context('receiving',(bool)$resume||(bool)$stockFixContext);
?>
<?php if($resume):?>
<div class="alert warning">Resuming approved Product Request #<?=(int)$resume['draft']['id']?>. The uploaded source and all scanned lines are retained. Re-verify quantities and assigned warehouse before creating the transaction. For Admin or assigned Supervisor, a fully verified entry posts immediately; Admin Officer submissions wait for approval.</div>
<script id="rs8-intake-resume" type="application/json"><?=json_encode(['direction'=>'receiving','id'=>(int)$resume['draft']['id'],'warehouse'=>(int)$resume['draft']['location_id'],'form'=>$resume['form'],'document'=>['type'=>$resume['draft']['document_type'],'ref'=>$resume['draft']['document_ref'],'ocr'=>$resume['draft']['ocr_text']],'lines'=>array_map(static fn($l)=>['sourceName'=>$l['source_name'],'productId'=>(int)$l['resolved_product_id'],'qty'=>$l['source_qty'],'unit'=>$l['unit'],'factor'=>$l['pcs_per_box'],'extractedFactor'=>$l['pcs_per_box']],$resume['lines'])],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_HEX_APOS|JSON_THROW_ON_ERROR)?></script>
<?php endif;?>
<?php $rows=all('SELECT r.*,u.full_name,l.name AS warehouse_name FROM receivings r JOIN users u ON u.id=r.created_by LEFT JOIN locations l ON l.id=r.location_id WHERE '.scope_document_condition('r.location_id').' ORDER BY r.id DESC');$prodopts=product_options(); ?>
<div class="rs8-v659-journey" aria-label="New receiving workflow"><div class="rs8-v659-journey-step"><span class="rs8-v659-step-num">1</span><div><strong>Physical check completed</strong><small>Verify items, PCS &amp; condition before encoding</small></div></div><span class="rs8-v659-journey-arrow">→</span><div class="rs8-v659-journey-step"><span class="rs8-v659-step-num">2</span><div><strong>Record / Upload</strong><small>Good automatically to Available MAIN; exceptions to For Packaging / Damage</small></div></div><span class="rs8-v659-journey-arrow">→</span><div class="rs8-v659-journey-step"><span class="rs8-v659-step-num">3</span><div><strong>Auto-post or approval</strong><small>Admin / Supervisor posts directly; Admin Officer waits for review</small></div></div></div>
<div class="grid-2 rs8-document-page rs8-v659-list">
  <section class="card" data-rs8-help-anchor="receiving-checkpoints"><div class="card-head"><div><h3>Expected deliveries & receipts</h3><p>Inbound documents are tracked from plan to physical stock posting</p></div><span class="tag">INBOUND</span></div><?=rs8_document_table_filters('rs8-inbound',array_merge(['expected'=>'Expected','counted'=>'Counted','posted'=>'Posted','cancelled'=>'Cancelled'],rs8_filter_options($rows,'status')),rs8_document_warehouse_filter_options($rows),'Search document or reference...',['created'=>'Created date','document'=>'Document date'])?><div class="table-wrap"><table id="rs8-inbound" class="rs8-list-table rs8-document-ledger"><thead><tr><th>Document</th><th>Official reference</th><th>Supplier Name</th><th>Document date</th><th>Warehouse</th><th>Status</th><th>Created</th><th class="actions-head">Open</th></tr></thead><tbody><?php foreach($rows as $r):?><tr data-filter-status="<?=h($r['status'])?>" data-filter-warehouse="<?=h($r['warehouse_name']??'')?>" data-filter-date-created="<?=h(substr((string)$r['created_at'],0,10))?>" data-filter-date-document="<?=h((string)($r['expected_date']??''))?>"><td><strong><?=h($r['doc_no'])?></strong><?php if(!empty($r['posted_at'])):?><div class="ref-line"><?=h(docno('IR',(int)$r['id']))?></div><?php endif;?></td><td><strong><?=h($r['expected_ref'])?></strong></td><td><?=h(trim((string)$r['supplier'])?:'—')?></td><td><?=!empty($r['expected_date'])?h(fmt_date($r['expected_date'])):'—'?></td><td><?=h($r['warehouse_name']??'Legacy / unassigned')?></td><td><?=($r['workflow_mode']??'legacy')==='prechecked'&&$r['status']==='counted'?'<span class="tag">Awaiting approval</span>':badge($r['status'])?></td><td><?=fmt_date($r['created_at'])?></td><td class="actions-cell"><div class="rs8-row-actions"><a class="btn light small-btn" href="<?=h(url('receiving',['id'=>(int)$r['id']]))?>">Open &rarr;</a></div></td></tr><?php endforeach;?><?php if(!$rows):?><tr><td colspan="8" class="empty">No inbound documents created yet.</td></tr><?php endif;?></tbody></table></div></section>
  <div><?php if(!rs8_prechecked_schema_ready()):?><section class="card"><div class="alert warning">v6.59 migration pending: Admin must run <b>System Maintenance → Database Upgrades</b> before creating new prechecked documents. Historical documents can still be opened.</div></section><?php endif;?><?php if(rs8_prechecked_schema_ready() && is_role('admin','warehouse_supervisor','admin_officer')):?>
    <section class="card rs8-inline-action-card" data-rs8-inline-action="receiving_create"><div class="card-head"><h3>New receiving — prechecked</h3><span class="tag"><?=is_role('admin','warehouse_supervisor')?'DIRECT POSTING':'SUBMIT FOR APPROVAL'?></span></div><p class="rs8-v659-entry-intro">Physical count is already completed. Admin/assigned Supervisor entries post to stock immediately after verification; Admin Officer entries require approval.</p>
    
    <?php if(!$prodopts):?><div class="alert warning">Create products in <a class="table-link" href="<?=h(url('products'))?>">Product Master</a> first.</div><?php endif;?>
    <?=form_open('receiving_create','stack-form')?>
    <?php if($resume):?><input type="hidden" name="receipt_draft_id" value="<?=(int)$resume['draft']['id']?>"><?php endif;?>
    <?php if($replacementContext):?>
        <input type="hidden" name="replacement_context_id" value="<?=(int)$replacementContext['id']?>">
        <?=rs8_replacement_form_summary($replacementContext)?>
        <?=rs8_replacement_warehouse_html($replacementContext)?>
      <?php else:?><?=location_input_html('location_id',$stockFixContext?(int)$stockFixContext['record']['location_id']:null,true)?><?php endif;?>
      <script type="application/json" data-rs8-quality-bin-map><?=json_encode(rs8_prechecked_quality_bin_map(),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_HEX_APOS|JSON_THROW_ON_ERROR)?></script>
    <script type="application/json" data-rs8-good-bin-map><?=json_encode(rs8_prechecked_good_bin_map(),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_HEX_APOS|JSON_THROW_ON_ERROR)?></script>
    <div class="rs8-receiving-entry" data-rs8-receiving-entry data-rs8-replacement-mode="<?=h($replacementContext['mode']??'')?>">
      <input type="hidden" name="receiving_input_mode" value="<?=h($replacementContext['mode']??'upload')?>" data-rs8-receiving-mode>
      <div class="rs8-receiving-mode-tabs" role="tablist" aria-label="Receiving entry method">
        <button type="button" role="tab" aria-selected="<?=($replacementContext['mode']??'upload')==='upload'?'true':'false'?>" aria-controls="rs8-receive-upload-panel" data-rs8-mode-tab="upload" <?=($replacementContext['mode']??'upload')==='manual'?'disabled':''?>>&#8593; Upload Invoice / Packing Slip</button>
        <button type="button" role="tab" aria-selected="<?=($replacementContext['mode']??'upload')==='manual'?'true':'false'?>" aria-controls="rs8-receive-manual-panel" data-rs8-mode-tab="manual" <?=($replacementContext['mode']??'manual')==='upload'?'disabled':''?>>&#9998; Single Manual Input</button>
      </div>
      <p class="rs8-mode-lock-hint" data-rs8-mode-lock-message role="status" hidden></p>
      <section class="rs8-receiving-panel" id="rs8-receive-upload-panel" role="tabpanel" data-rs8-receiving-panel="upload" <?=($replacementContext['mode']??'upload')==='manual'?'hidden':''?>>
        <label class="field rs8-party-field"><span>Supplier Name <span class="rs8-required" aria-hidden="true">*</span></span><input type="text" name="supplier" value="<?=h($replacementContext['party']??'')?>" maxlength="180" autocomplete="organization" required placeholder="Where are the delivered items from?"></label>
        <?=rs8_receipt_widget('receiving',(int)($resume['form']['replacement_record_id']??(($replacementContext['mode']??'')==='upload'?$replacementContext['id']:0)))?>
        <!-- OCR review above is the ONLY visible per-product quality check.
             The verified Good/For Packaging/Damage stock lines below are internal form
             fields required by the existing server-side receipt/approval checks;
             never expose this duplicate list to the operator. -->
        <div id="receiving-upload-lines" data-rs8-upload-verified-lines hidden aria-hidden="true"></div>
        <label class="field"><span>Notes (optional)</span><textarea name="notes" rows="2" placeholder="Instructions or document remarks..."></textarea></label>
        <div class="rs8-upload-lines-feedback" data-rs8-upload-lines-feedback hidden>Verified product lines prepared.</div>
        <p class="rs8-submit-readiness" data-rs8-submit-readiness role="status"></p>
        <div class="rs8-entry-actions">
          <?php if(!$resume):?><button type="button" class="btn light rs8-reset-entry" data-rs8-reset-entry>↻ Reset Entry</button><?php endif;?>
          <button type="submit" class="btn primary rs8-receiving-submit" disabled aria-disabled="true"><?=is_role('admin','warehouse_supervisor')?'Post verified receiving &#8594;':'Submit checked receiving for approval &#8594;'?></button>
        </div>
      </section>
      <section class="rs8-receiving-panel" id="rs8-receive-manual-panel" role="tabpanel" data-rs8-receiving-panel="manual" <?=($replacementContext['mode']??'upload')==='manual'?'':'hidden'?>>
        <h4 class="rs8-entry-heading">Single Manual Input</h4>
        <label class="field rs8-party-field"><span>Supplier Name <span class="rs8-required" aria-hidden="true">*</span></span><input type="text" name="supplier" value="<?=h($replacementContext['party']??'')?>" maxlength="180" required disabled placeholder="Where are the delivered items from?"></label>
        <div class="rs8-receiving-manual-grid">
          <label class="field"><span>Document / PO / DR Reference</span><input name="manual_ref" value="<?=h(($replacementContext['mode']??'')==='manual'?$replacementContext['reference']:'')?>" <?=($replacementContext['mode']??'')==='manual'?'readonly':''?> type="text" maxlength="120" placeholder="Enter official reference" required disabled></label>
          <?php if(($replacementContext['mode']??'')==='manual'):?><input type="hidden" name="manual_replace_confirmed" value="yes" disabled><?php elseif(is_role('admin','admin_officer')&&!$replacementContext):?><p class="note rs8-replacement-entry-hint">Replacing a cancelled manual document? Open its original transaction and choose Create corrected replacement.</p><?php endif;?>
          <label class="field"><span>Document Date</span><input name="manual_document_date" type="date" value="<?=h($replacementContext['date']??'')?>" required disabled></label>
        </div>
        <label class="field"><span>Notes (optional)</span><textarea name="manual_notes" rows="2" placeholder="Optional remarks" disabled></textarea></label>
        <div class="section-label">Physically checked item lines (verified PCS)</div>
        <p class="note">Enter the physically received PCS. Good is automatically assigned to the unique Available / MAIN bin; tap For Packaging or Damage only for exceptions; the system auto-assigns the matching warehouse bin. Split a product into separate lines when conditions differ. Admin/assigned Supervisor posts immediately; Admin Officer requires approval.</p>
        <div id="receiving-lines"><div class="item-line receiving-line"><label class="field"><span>Item Description</span><?=select_html('product_id[]',$prodopts)?></label><?=field('Checked qty (PCS)','qty[]','number','',true,'min="1" step="1"')?><?=rs8_prechecked_quality_controls('receiving')?><button class="btn light small-btn rs8-manual-remove-line" type="button" data-remove-line aria-label="Remove product line">Remove line</button></div></div><?=rs8_prechecked_line_summary_html()?>
        <button class="btn ghost" type="button" data-add-line="receiving-lines" data-template="receiving-line-template">+ Add product line</button>
        <label class="opening-attestation rs8-manual-attestation"><input name="manual_verified" value="yes" type="checkbox" data-rs8-manual-confirm disabled><span>I physically checked these items, quantities, conditions, destination bins and document details.</span></label>
        <p class="rs8-submit-readiness" data-rs8-submit-readiness role="status"></p>
        <div class="rs8-entry-actions">
          <?php if(!$resume):?><button type="button" class="btn light rs8-reset-entry" data-rs8-reset-entry disabled>↻ Reset Entry</button><?php endif;?>
          <button type="submit" class="btn primary rs8-receiving-submit" disabled aria-disabled="true"><?=is_role('admin','warehouse_supervisor')?'Post verified receiving &#8594;':'Submit checked receiving for approval &#8594;'?></button>
        </div>
      </section>
      <template id="receiving-line-template"><div class="item-line receiving-line"><label class="field"><span>Item Description</span><?=select_html('product_id[]',$prodopts)?></label><?=field('Checked qty (PCS)','qty[]','number','',true,'min="1" step="1"')?><?=rs8_prechecked_quality_controls('receiving')?><button class="btn light small-btn rs8-manual-remove-line" type="button" data-remove-line aria-label="Remove product line">Remove line</button></div></template>
    </div></form>
    </section><?php endif; ?>
    <section class="card" data-rs8-info-for="receiving-checkpoints"><h3>Receiving approval controls</h3><div class="workflow-steps"><span>Physically checked</span><b>→</b><span>Record &amp; verify</span><b>→</b><span>Admin/Supervisor auto-post; Admin Officer approval</span><b>→</b><span>Item Receipt posted</span></div><p class="note">GOOD → Available MAIN. FOR PACKAGING / DAMAGED → exact separate condition storage bin. Prechecked documents skip duplicate counting; older records keep their existing steps.</p></section>
  </div>
</div>
