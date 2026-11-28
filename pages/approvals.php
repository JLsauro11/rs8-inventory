<?php
$ready=rs8_supervisor_schema_ready();
if(!$ready):?>
<section class="card"><h3>Supervisor approval desk needs the v6.14 database upgrade</h3><p>For security, the four-role approval workflow does not run until the Admin explicitly completes System Maintenance → Database Upgrades → v6.14. Existing transactions and stock quantities are unchanged.</p><?php if(is_role('admin')):?><a href="<?=h(url('system_maintenance',['tab'=>'upgrades']))?>" class="btn primary">Open Database Upgrades →</a><?php endif;?></section>
<?php return; endif;
$canApprove=can_supervise();
$changes=all("SELECT c.*,u.full_name AS requester,l.name AS warehouse,reviewer.full_name AS reviewer_name FROM cancellation_requests c JOIN users u ON u.id=c.requested_by JOIN locations l ON l.id=c.location_id LEFT JOIN users reviewer ON reviewer.id=c.reviewed_by WHERE ".approval_scope_condition('c.location_id')." AND (c.record_type<>'transfer' OR EXISTS(SELECT 1 FROM transfers t JOIN bins dest ON dest.id=t.to_bin_id WHERE t.id=c.record_id AND ".approval_scope_condition('dest.location_id').")) ORDER BY (c.status='pending') DESC,c.id DESC");
$pendingChanges=array_filter($changes,static fn($c)=>$c['status']==='pending');
$adj=all("SELECT a.id,a.doc_no,a.qty_change,a.adjustment_type,a.created_by,a.created_at,u.full_name AS requester,p.name AS product_name,l.name AS warehouse FROM inventory_adjustments a JOIN users u ON u.id=a.created_by JOIN products p ON p.id=a.product_id JOIN locations l ON l.id=a.location_id WHERE a.status='pending_approval' AND ".approval_scope_condition('a.location_id')." ORDER BY a.created_at");
$audits=all("SELECT a.id,a.audit_no,a.created_by,a.counted_by,a.created_at,l.name AS warehouse,b.code AS bin_code FROM audits a JOIN bins b ON b.id=a.bin_id JOIN locations l ON l.id=b.location_id WHERE a.status='pending_approval' AND ".approval_scope_condition('b.location_id')." ORDER BY a.created_at");
$catalog=rs8_cancel_catalog();
$precheckedReady=rs8_prechecked_schema_ready();
$pendingPrecheckedReceive=$precheckedReady?all("SELECT r.id,r.doc_no,r.expected_ref,r.created_by,r.created_at,l.name AS warehouse,u.full_name AS submitter FROM receivings r JOIN locations l ON l.id=r.location_id JOIN users u ON u.id=r.created_by WHERE r.workflow_mode='prechecked' AND r.status='counted' AND ".approval_scope_condition('r.location_id')." ORDER BY r.created_at ASC"):[];
$pendingPrecheckedRelease=$precheckedReady?all("SELECT o.id,o.doc_no,o.request_ref,o.created_by,o.created_at,l.name AS warehouse,u.full_name AS submitter FROM outbounds o JOIN locations l ON l.id=o.location_id JOIN users u ON u.id=o.created_by WHERE o.workflow_mode='prechecked' AND o.status='requested' AND ".approval_scope_condition('o.location_id')." ORDER BY o.created_at ASC"):[];

?>
<section class="card rs8-approval-hero"><div class="card-head"><div><div class="eyebrow">INVENTORY GOVERNANCE</div><h3>Supervisor approval desk</h3><p>Admin/Supervisor prechecked Receiving and Releasing entries post directly after verification. Admin Officers need Admin/assigned Supervisor approval; prior pending prechecked records may also be self-approved. Other controlled approvals, including cancellation, retain their existing separation-of-duties rules.</p><p class="note"><?=is_role('admin')?'Admin view: all warehouse requests, regardless of the Inventory Location filter.':'Your approval queue is limited to your assigned warehouse(s).'?></p></div><span class="tag">CONTROLLED</span></div>
<div class="rs8-approval-counts"><?php if($precheckedReady):?><div><strong><?=count($pendingPrecheckedReceive)+count($pendingPrecheckedRelease)?></strong><span>Prechecked inventory documents pending</span></div><?php endif;?><div><strong><?=count($adj)?></strong><span>Adjustments awaiting review</span></div><div><strong><?=count($audits)?></strong><span>Audit counts awaiting review</span></div><div><strong><?=count($pendingChanges)?></strong><span>Cancellation requests</span></div></div>
<div class="rs8-approval-jump"><a class="btn secondary" href="#cancellation-requests">View cancellation requests (<?=count($pendingChanges)?> pending) &darr;</a></div>
<?php if(!$canApprove):?><p class="alert warning">Read-only monitoring. Admin Officers may submit transaction and cancellation requests, but Supervisor/Admin approval is required before sensitive changes take effect.</p><?php endif;?></section>
<?php if($precheckedReady):?>
<section class="card rs8-v659-review" id="prechecked-approvals"><div class="card-head"><div><div class="eyebrow">PHYSICALLY VERIFIED / PENDING STOCK MOVEMENT</div><h3>Prechecked Receiving &amp; Releasing approvals</h3><p>Physical check is already completed. Review product conditions and inventory effects in the original document. Admin/Supervisor creations post automatically. Admin Officer entries and earlier pending documents need approval by an Admin or assigned Supervisor. Self-approval is allowed for these prechecked documents.</p></div><span class="tag"><?=count($pendingPrecheckedReceive)+count($pendingPrecheckedRelease)?> PENDING</span></div>
<div class="rs8-v659-approval-queue">
<?php foreach($pendingPrecheckedReceive as $item):?><article class="rs8-v659-queue-item"><div><strong><?=h($item['doc_no'])?> · Receiving</strong><small><?=h($item['warehouse'])?> · <?=h($item['submitter'])?></small><small>Stock IN after approval · <?=h($item['expected_ref'])?></small></div><a class="btn secondary small-btn" href="<?=h(url('receiving',['id'=>(int)$item['id']]))?>"><?= $canApprove?'Review & approve':'View pending'?> →</a></article><?php endforeach;?>
<?php foreach($pendingPrecheckedRelease as $item):?><article class="rs8-v659-queue-item"><div><strong><?=h($item['doc_no'])?> · Releasing</strong><small><?=h($item['warehouse'])?> · <?=h($item['submitter'])?></small><small>Stock OUT / quality transfer on approved handover · <?=h($item['request_ref']?:'No document reference')?></small></div><a class="btn secondary small-btn" href="<?=h(url('releasing',['id'=>(int)$item['id']]))?>"><?= $canApprove?'Review & approve':'View pending'?> →</a></article><?php endforeach;?>
<?php if(!$pendingPrecheckedReceive&&!$pendingPrecheckedRelease):?><p class="empty">No prechecked inventory documents are waiting for approval.</p><?php endif;?></div></section>
<?php endif;?>
<section class="card rs8-cancellation-queue" id="cancellation-requests"><div class="card-head"><div><h3>Transaction cancellation / DR void approvals</h3><p>Only one authorized Supervisor or Admin approval is needed. Admin reviews any warehouse; a Supervisor reviews assigned warehouses only. Posted stock voids require independent physical verification and create compensating ledger movements. DR-only voids do not change stock.</p></div><span class="tag"><?=count($pendingChanges)?> PENDING</span></div>
<div class="rs8-cancellation-list">
<?php foreach($changes as $c):
    $sameUser=(int)$c['requested_by']===u_id();
    $isPending=$c['status']==='pending';
    $stockVoid=($c['operation']??'legacy')==='stock_void';
    $ownAdminReceiving=$sameUser&&is_role('admin')&&$c['record_type']==='receiving'&&!$stockVoid;
    $reviewable=$isPending&&$canApprove&&(!$sameUser||$ownAdminReceiving);
?>
<article class="rs8-cancellation-row<?=$reviewable?' rs8-cancel-reviewable':''?><?=$ownAdminReceiving?' rs8-admin-self-review':''?>" id="cancellation-request-<?=(int)$c['id']?>">
    <div class="rs8-cancellation-main">
        <div class="rs8-cancellation-title">
            <strong><?=h($catalog[$c['record_type']]['label']??$c['record_type'])?> #<?=(int)$c['record_id']?></strong>
            <?=badge($c['status'])?>
            <?=$stockVoid?'<span class="pill danger">Stock void / reversal</span>':''?>
        </div>
        <div class="rs8-cancel-meta"><span><?=h($c['warehouse'])?></span><span>Submitted by <?=h($c['requester'])?></span><span><?=fmt_date($c['created_at'])?></span></div>
        <div class="rs8-cancel-reason"><small>Cancellation reason</small><p><?=nl2br(h($c['reason']))?></p></div>
        <?php if($c['review_note']):?>
            <div class="rs8-cancel-result"><small>Decision by <?=h($c['reviewer_name']??'—')?> · <?=fmt_date($c['reviewed_at']??null)?></small><p><?=nl2br(h($c['review_note']))?></p></div>
        <?php endif;?>
        <a href="<?=h(url($catalog[$c['record_type']]['page'],['id'=>(int)$c['record_id']]))?>" class="btn secondary rs8-cancel-open">Open original record &rarr;</a>
        <?php if($isPending&&$stockVoid):?>
            <div class="rs8-cancel-notice"><strong>Stock reversal check</strong><p>Review the original posting and actual quantities. Reject the void if stock was already corrected or goods remain with the customer.</p></div>
        <?php endif;?>
        <?php if($reviewable&&$ownAdminReceiving):?>
            <div class="rs8-cancel-notice"><strong>Admin self-review exception</strong><p>Record the independent checks or evidence. This exception is separately logged.</p></div>
        <?php elseif($isPending&&!$reviewable):?>
            <div class="rs8-cancel-notice"><strong>Awaiting authorized review</strong><p><?=$sameUser?'Another authorized Supervisor/Admin must review this request.':'Only a Supervisor or Admin may approve or reject this request.'?></p></div>
        <?php endif;?>
    </div>
    <?php if($reviewable):?>
    <div class="rs8-cancel-review-panel">
        <div class="rs8-cancel-panel-heading"><h4>Review decision</h4><small>One decision per request</small></div>
        <?=str_replace('<form ', '<form data-confirm="Submit this review decision? The selected action will be recorded in the audit trail." ', form_open('cancellation_review','stack-form rs8-cancel-review-form'))?>
            <input type="hidden" name="id" value="<?=(int)$c['id']?>">
            <label class="field"><span>Review remarks (required)</span><textarea name="review_note" minlength="<?=$ownAdminReceiving?20:8?>" maxlength="500" required rows="3" placeholder="<?=$ownAdminReceiving?'Explain the independent checks and evidence (20+ characters)':'Enter approval rationale or rejection reason'?>"></textarea></label>
            <?php if($ownAdminReceiving):?>
                <label class="rs8-self-approval-check rs8-review-check"><input type="checkbox" name="admin_self_review" value="yes" required><span>I understand this Admin self-review exception will be recorded in the audit log.</span></label>
            <?php endif;?>
            <?php if($stockVoid):?>
                <label class="rs8-self-approval-check rs8-review-check"><input type="checkbox" name="confirm_stock_void_review" value="yes" data-rs8-void-review-check><span><b>Required to approve:</b> I independently verified actual stock and bins, original posting, supporting evidence and absence of duplicate correction. I authorize the exact reversal.</span></label>
            <?php endif;?>
            <div class="rs8-review-buttons">
                <button class="btn danger" type="submit" name="decision" value="reject">Reject request</button>
                <button class="btn primary" type="submit" name="decision" value="approve" data-rs8-review-approve><?=$stockVoid?'Approve stock void':'Approve cancellation'?></button>
            </div>
        </form>
    </div>
    <?php endif;?>
</article>
<?php endforeach;?><?php if(!$changes):?><p class="empty"><?=is_role('admin')?'No cancellation requests across any warehouse.':'No cancellation requests in your assigned warehouse(s).'?></p><?php endif;?></div></section>

<div class="grid-2 rs8-approval-columns"><section class="card"><div class="card-head"><h3>Inventory Adjustment approvals</h3><span class="tag">STOCK IN / OUT</span></div><div class="table-wrap"><table><thead><tr><th>Reference / Product</th><th>Variance</th><th>Requested by</th><th>Review</th></tr></thead><tbody><?php foreach($adj as $item):?><tr><td><b><?=h($item['doc_no'])?></b><div class="ref-line"><?=h($item['product_name'])?></div><div class="ref-line"><?=h($item['warehouse'])?></div></td><td class="num"><?=((int)$item['qty_change']>0?'+':'').number_format((int)$item['qty_change'])?> PCS</td><td><?=h($item['requester'])?></td><td><a class="btn light small-btn" href="<?=h(url('adjustment',['id'=>(int)$item['id']]))?>"><?=($canApprove && (int)$item['created_by']!==u_id())?'Review':'View'?> →</a></td></tr><?php endforeach;?><?php if(!$adj):?><tr><td colspan="4" class="empty">No pending adjustments.</td></tr><?php endif;?></tbody></table></div></section>
<section class="card"><div class="card-head"><h3>Audit variance approvals</h3><span class="tag">PHYSICAL COUNT</span></div><div class="table-wrap"><table><thead><tr><th>Audit / Bin</th><th>Created</th><th>Review</th></tr></thead><tbody><?php foreach($audits as $item):?><tr><td><b><?=h($item['audit_no'])?></b><div class="ref-line"><?=h($item['warehouse'].' / '.$item['bin_code'])?></div></td><td><?=fmt_date($item['created_at'])?></td><td><a class="btn light small-btn" href="<?=h(url('audit',['id'=>(int)$item['id']]))?>"><?=($canApprove && (int)$item['counted_by']!==u_id())?'Review':'View'?> →</a></td></tr><?php endforeach;?><?php if(!$audits):?><tr><td colspan="3" class="empty">No pending audits.</td></tr><?php endif;?></tbody></table></div></section></div>
