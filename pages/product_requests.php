<?php
$ready=rs8_intake_schema_ready();
$selectedId=(int)($_GET['id']??0);
?>
<div class="page-actions"><a href="<?=h(url('receivings'))?>" class="btn secondary">Receiving</a><a href="<?=h(url('releasings'))?>" class="btn secondary">Releasing</a></div>
<?php if(!$ready): ?>
<section class="card"><div class="alert warning">New Product Verification requires the v6.15 Database Upgrade. Admin: go to System Maintenance &gt; Database Upgrades. No stock changes have been made.</div></section>
<?php else: ?>
<?php
$myScope=is_role('admin') ? approval_scope_condition('d.location_id') : (is_role('warehouse_supervisor') ? scope_condition('d.location_id') : scope_condition('d.location_id').' AND d.created_by='.(int)u_id());
$requests=all('SELECT d.id,d.location_id,d.direction,d.status,d.document_type,d.document_ref,d.created_at,d.created_by,l.name AS warehouse,u.full_name AS requester,u.role AS requester_role,(SELECT COUNT(*) FROM product_intake_lines li WHERE li.draft_id=d.id AND li.status IN (\'pending_supervisor\',\'pending_admin\',\'rejected\')) AS unresolved FROM product_intake_drafts d JOIN locations l ON l.id=d.location_id JOIN users u ON u.id=d.created_by WHERE '.$myScope.' ORDER BY (d.status IN (\'pending_supervisor\',\'pending_admin\',\'needs_revision\')) DESC, d.id DESC');
foreach($requests as &$requestRow)$requestRow['display_status']=rs8_intake_reviewer_display_status($requestRow['status'],(int)$requestRow['location_id'],(string)$requestRow['requester_role']);
unset($requestRow);
?>
<section class="card"><div class="card-head"><div><h3>Pending product verification</h3><p>Admin Officer requests can be finalized by either the assigned Warehouse Supervisor or an Admin (first authorized decision wins). With no assigned Supervisor, they go directly to Admin. Other requester roles keep their existing review controls. No stock moves during verification.</p></div><span class="tag">PRODUCT MASTER CONTROL</span></div>
<?=rs8_table_filters('rs8-intake-list',[['key'=>'status','label'=>'Status','values'=>rs8_filter_options($requests,'display_status')],['key'=>'warehouse','label'=>'Warehouse','values'=>rs8_filter_options($requests,'warehouse')]],'Find document number, warehouse or requester...')?><div class="table-wrap"><table id="rs8-intake-list"><thead><tr><th>Draft</th><th>Reference</th><th>Warehouse</th><th>Requester</th><th>Unresolved</th><th>Status</th><th>Action</th></tr></thead><tbody>
<?php foreach($requests as $d): ?><tr data-filter-status="<?=h($d['display_status'])?>" data-filter-warehouse="<?=h($d['warehouse'])?>"><td><strong>#<?=(int)$d['id']?></strong><div class="ref-line"><?=h($d['direction']==='receiving'?'Receiving':'Releasing')?></div></td><td><?=h($d['document_ref']?:'Reference needs verification')?></td><td><?=h($d['warehouse'])?></td><td><?=h($d['requester'])?></td><td><?=(int)$d['unresolved']?></td><td><?=badge($d['display_status'])?></td><td><a class="btn light small-btn" href="<?=h(url('product_requests',['id'=>(int)$d['id']]))?>">Review / Open &rarr;</a></td></tr><?php endforeach;?>
<?php if(!$requests): ?><tr><td colspan="7" class="empty">No pending product requests. Scan a document in Receiving or Releasing and request a product when a line is unrecognized.</td></tr><?php endif;?></tbody></table></div></section>
<?php if($selectedId>0):
$d=rs8_intake_draft($selectedId);
$lines=all('SELECT li.*,pm.name AS resolved_name FROM product_intake_lines li LEFT JOIN products pm ON pm.id=li.resolved_product_id WHERE li.draft_id=? ORDER BY li.line_no',[$selectedId]);
$masterOpts=product_options();
$requesterData=one('SELECT role FROM users WHERE id=?',[(int)$d['created_by']]);
$requesterRole=(string)($requesterData['role']??'');
$hasAssignedSupervisor=rs8_intake_has_supervisor((int)$d['location_id']);
$draftOpen=!in_array($d['status'],['cancelled','completed'],true);
$canSup=$draftOpen&&can_supervise()&&(int)$d['created_by']!==u_id();
$canAdm=$draftOpen&&is_role('admin');
$canResume=$d['status']==='ready'&&((int)$d['created_by']===u_id()||is_role('admin'))&&can_transact();
?>
<section class="card rs8-intake-detail" id="product-request-detail">
 <div class="card-head"><div><h3>Product request #<?=(int)$d['id']?></h3><p><?=h($d['direction']==='receiving'?'Receiving':'Releasing')?> &middot; <?=h($d['document_ref']?:'Official reference pending')?></p></div><?=badge(rs8_intake_reviewer_display_status($d['status'],(int)$d['location_id'],$requesterRole))?></div>
 <div class="rs8-intake-steps"><span>1 &middot; OCR / item review</span><?php if($requesterRole==='admin_officer'):?><span>2 &middot; <?= $hasAssignedSupervisor ? 'Supervisor OR Admin final verification' : 'Direct Admin verification' ?></span><span>3 &middot; Resume transaction</span><?php elseif($hasAssignedSupervisor):?><span>2 &middot; Supervisor / Admin review</span><span>3 &middot; Admin registration if needed</span><span>4 &middot; Resume transaction</span><?php else:?><span>2 &middot; Direct Admin review</span><span>3 &middot; Resume transaction</span><?php endif;?></div>
 <?php if(!$hasAssignedSupervisor && in_array($d['status'],['pending_supervisor','pending_admin'],true)):?><div class="info-panel"><strong>Direct Admin approval:</strong> No active Warehouse Supervisor is assigned to this warehouse. Admin can review the saved request now; no new scan or supervisor assignment is needed. If the original requester is also the Admin reviewer, an explicit audited exception is required.</div><?php endif;?>
 <div class="info-panel">The source document, original scanned item names and draft details are retained. Approval only creates/matches a product; it does not receive, reserve or release any physical stock. The original requester must still verify quantities and complete normal warehouse checkpoints.</div>
 <div class="action-row"><a href="<?=h('intake_document.php?id='.(int)$d['id'])?>" target="_blank" rel="noopener" class="btn secondary">View uploaded source</a><?php if($canResume): ?><a class="btn primary" href="<?=h(url($d['direction']==='receiving'?'receivings':'releasings',['resume_draft'=>(int)$d['id']]))?>">Resume saved <?=h($d['direction']==='receiving'?'Receiving':'Releasing')?> &rarr;</a><?php endif;?></div>
 <?php if($d['status']==='needs_revision'): ?><p class="alert warning">At least one line was rejected. The original requester can revise the proposed product name below, then resubmit the same saved draft. It will go to Admin directly if no Supervisor is assigned.</p><?php endif;?>
 <?php if($draftOpen&&can_transact()&&((int)$d['created_by']===u_id()||can_supervise())):?><div class="danger-zone"><h3>Cancel saved product verification draft</h3><p class="note">This does not change stock or delete approved product master records.</p><?=form_open('product_intake_cancel','stack-form')?><input type="hidden" name="id" value="<?=(int)$d['id']?>"><label class="field"><span>Reason</span><textarea name="cancel_reason" required minlength="8" maxlength="500" rows="2"></textarea></label><button class="btn danger" type="submit">Cancel draft</button></form></div><?php endif;?>
 <div class="rs8-intake-list">
 <?php foreach($lines as $line): ?>
 <article class="rs8-intake-line">
  <div class="rs8-intake-line-top"><div><span class="rs8-intake-step-label">DOCUMENT ITEM <?=(int)$line['line_no']?></span><h4><?=h($line['source_name'])?></h4><?php if($line['proposed_name']!==$line['source_name']):?><small>Proposed catalog name: <?=h($line['proposed_name'])?></small><?php endif;?></div><?=badge(rs8_intake_reviewer_display_status($line['status'],(int)$d['location_id'],$requesterRole))?></div>
  <div class="rs8-intake-attributes"><div><small>Shipped / Invoice Qty</small><strong><?=h($line['source_qty']??'Not recognized')?></strong></div><div><small>Document Unit</small><strong><?=h(strtoupper($line['unit']??'Unverified'))?></strong></div><div><small>PCS / Box</small><strong><?=h($line['pcs_per_box']??'Unverified')?></strong></div><div><small>Resolved Product</small><strong><?=h($line['resolved_name']??'Unrecognized Product')?></strong></div></div>
  <?php if($line['supervisor_note']):?><p class="note">Supervisor: <?=h($line['supervisor_note'])?></p><?php endif;?><?php if($line['admin_note']):?><p class="note">Admin: <?=h($line['admin_note'])?></p><?php endif;?>
  <?php
      $canSupervisorFinal=$draftOpen&&rs8_intake_supervisor_can_finalize($d,$line,$requesterRole);
      $canFinalApprove=$canAdm||$canSupervisorFinal;
  ?>
  <?php if($line['status']==='pending_supervisor'&&$canSup&&!is_role('admin')&&!$canSupervisorFinal): ?>
  <?=form_open('product_intake_supervisor','rs8-intake-review-form')?><input type="hidden" name="line_id" value="<?=(int)$line['id']?>"><input type="hidden" name="draft_id" value="<?=(int)$d['id']?>">
    <label class="field"><span>Match existing product (when same item has a different name)</span><?=select_html('resolved_product_id',$masterOpts,null,'Find product in Manage Products',false)?></label>
    <label class="field"><span>Supervisor note / reason</span><textarea name="review_note" rows="2" maxlength="500" placeholder="Evidence for match, endorsement or rejection"></textarea></label>
    <div class="rs8-intake-actions"><button class="btn secondary" name="decision" value="match">Match existing</button><button class="btn primary" name="decision" value="endorse">Endorse new product to Admin &rarr;</button><button class="btn light" name="decision" value="reject">Request correction</button></div>
  </form>
  <?php endif;?>
  <?php if(in_array($line['status'],['pending_supervisor','pending_admin'],true)&&$canFinalApprove):
      $adminDirect=$line['status']==='pending_supervisor';
      $adminReplacing=$canAdm&&$adminDirect&&$hasAssignedSupervisor&&$requesterRole!=='admin_officer';
      $adminOwnRequest=$canAdm&&(int)$d['created_by']===u_id();
      $adminSameAsSupervisor=$canAdm&&$line['supervisor_by']!==null&&(int)$line['supervisor_by']===u_id();
      $adminExceptionRequired=$adminReplacing||$adminOwnRequest||$adminSameAsSupervisor;
      $officerVerification=$requesterRole==='admin_officer';
  ?>
   <div class="info-panel"><strong><?= $canSupervisorFinal ? 'Supervisor final verification — Admin Officer request' : ($officerVerification ? 'Admin final verification — alternative approver' : ($adminDirect ? ($hasAssignedSupervisor ? 'Admin acting instead of Supervisor' : 'Direct Admin review — no Supervisor assigned') : 'Admin Product Master verification')) ?></strong>
   <p class="note">The first authorized <?= $officerVerification ? 'Supervisor or Admin' : 'reviewer' ?> can match an existing product or register a verified new one. New products start at zero physical stock; they do not create a Receiving or Releasing stock movement.</p></div>
   <?=form_open('product_intake_approver','rs8-intake-review-form')?><input type="hidden" name="line_id" value="<?=(int)$line['id']?>"><input type="hidden" name="draft_id" value="<?=(int)$d['id']?>">
   <div class="rs8-intake-fields"><label class="field"><span>Verified Item Description</span><input name="approved_name" maxlength="240" required value="<?=h($line['proposed_name'])?>"></label><label class="field"><span>Internal SKU (optional; auto if blank)</span><input name="sku" maxlength="80" placeholder="Auto-generated if blank"></label><label class="field"><span>PCS per Box (if applicable)</span><input name="pcs_per_box" type="number" min="1" max="99999" step="1" value="<?=h($line['pcs_per_box'])?>"></label><label class="field"><span>Reorder threshold (PCS)</span><input name="reorder_level" type="number" min="0" step="1" value="0"></label></div>
   <label class="field"><span>New Product Category (required only for Create; Oils suggest BOX, Parts suggest PCS)</span><select name="category"><option value="">Select Oils or Parts for new products</option><option value="oils">Oils</option><option value="parts">Parts</option></select></label>
   <label class="field"><span>Already in Product Master? Match instead of duplicating.</span><?=select_html('resolved_product_id',$masterOpts,null,'Match an existing Item Description',false)?></label>
   <label class="field"><span>Verification note <?= $officerVerification ? '(required, 12+ characters)' : ($adminExceptionRequired ? '(20+ characters)' : '/ rejection reason') ?></span><textarea name="review_note" rows="3" maxlength="500" <?= $officerVerification||$adminExceptionRequired ? 'required minlength="'.($adminExceptionRequired?'20':'12').'"' : '' ?> placeholder="Source document checks, selected product or reason for correction"></textarea></label>
   <?php if($officerVerification): ?>
   <label class="rs8-self-approval-check"><input type="checkbox" name="review_source_verified" value="yes" required><span>I checked the original document, invoice reference, Item Description, and quantity. I understand that this approval registers/matches a product only and does not move stock.</span></label>
   <?php endif;?>
   <?php if($adminExceptionRequired): ?>
   <div class="alert warning"><strong>Admin approval exception — audit required.</strong> <?= $adminOwnRequest ? 'You created this request. ' : '' ?><?= $adminSameAsSupervisor ? 'You also completed an earlier Supervisor stage. ' : '' ?><?= $adminReplacing ? 'You are substituting for the assigned Supervisor. ' : '' ?>Write the approval reason and acknowledge this audited exception.</div>
   <label class="rs8-self-approval-check"><input type="checkbox" name="admin_review_exception" value="yes" required><span>I acknowledge that this Admin approval exception and my rationale will be recorded in the audit log.</span></label>
   <?php endif;?>
   <div class="rs8-intake-actions"><button class="btn secondary" name="decision" value="match">Match existing</button><button class="btn primary" name="decision" value="create">Approve &amp; register zero-stock product</button><button class="btn light" name="decision" value="reject">Reject / request correction</button></div>
   </form>
  <?php endif;?>
  <?php if($draftOpen&&in_array($line['status'],['pending_supervisor','pending_admin'],true)&&!$canFinalApprove&&!($line['status']==='pending_supervisor'&&$canSup&&!is_role('admin'))): ?><p class="note">Pending an assigned Supervisor or Admin verification. Admin Officers cannot approve their own request; a Supervisor can only approve within their assigned warehouse.</p><?php endif;?>
  <?php if($draftOpen&&$line['status']==='rejected'&&(int)$d['created_by']===u_id()): ?>
   <?=form_open('product_intake_revise','rs8-intake-review-form')?><input type="hidden" name="line_id" value="<?=(int)$line['id']?>"><input type="hidden" name="draft_id" value="<?=(int)$d['id']?>"><div class="rs8-intake-fields"><label class="field"><span>Corrected proposed product name</span><input name="proposed_name" maxlength="240" required value="<?=h($line['proposed_name'])?>"></label><label class="field"><span>Verified Shipped / Invoice Qty</span><input type="number" min="1" step="1" name="source_qty" value="<?=h($line['source_qty'])?>" placeholder="Leave blank if unreadable"></label><label class="field"><span>Source unit</span><select name="unit"><option value="">Unverified</option><option value="box" <?=$line['unit']==='box'?'selected':''?>>BOX</option><option value="pcs" <?=$line['unit']==='pcs'?'selected':''?>>PCS</option></select></label><label class="field"><span>Verified PCS per Box</span><input type="number" min="1" max="99999" step="1" name="pcs_per_box" value="<?=h($line['pcs_per_box'])?>"></label></div><button class="btn primary">Resubmit corrected item for review</button></form>
  <?php endif;?>
 </article>
 <?php endforeach;?></div>
 <?php if($canResume): ?><div class="rs8-intake-ready"><strong>All products resolved.</strong> Your document and initial form values remain saved. Resume to verify Shipped quantities, BOX/PCS, product matches and pick bins; saving the request itself does not post stock. <a class="btn primary" href="<?=h(url($d['direction']==='receiving'?'receivings':'releasings',['resume_draft'=>(int)$d['id']]))?>">Resume original transaction &rarr;</a></div><?php endif;?>
</section>
<?php endif; ?>
<?php endif; ?>
