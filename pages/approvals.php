<?php
$ready=rs8_supervisor_schema_ready();
if(!$ready):?>
<section class="card"><h3>Supervisor approval desk needs the v6.14 database upgrade</h3><p>For security, the four-role approval workflow does not run until the Admin explicitly completes System Maintenance → Database Upgrades → v6.14. Existing transactions and stock quantities are unchanged.</p><?php if(is_role('admin')):?><a href="<?=h(url('system_maintenance',['tab'=>'upgrades']))?>" class="btn primary">Open Database Upgrades →</a><?php endif;?></section>
<?php return; endif;
$canApprove=can_supervise();
$canCancelApprove=rs8_can_review_cancellation();
require_once __DIR__.'/../app/cancellation_queue_v703.php';
$catalog=rs8_cancel_catalog();
$cq=rs8_cq_load($_GET,$catalog);
$changes=$cq['rows'];
$cf=$cq['filters'];
$pendingChangeCount=$cq['counts']['pending'];
$adj=is_role('admin','warehouse_supervisor')?rs8_adjustment_group_records(all("SELECT a.*,u.full_name AS requester,p.name AS product_name,l.name AS warehouse FROM inventory_adjustments a JOIN users u ON u.id=a.created_by JOIN products p ON p.id=a.product_id JOIN locations l ON l.id=a.location_id WHERE a.status='pending_approval' AND ".approval_scope_condition('a.location_id')." ORDER BY a.created_at")):[];
$audits=all("SELECT a.id,a.audit_no,a.created_by,a.counted_by,a.created_at,l.name AS warehouse,b.code AS bin_code FROM audits a JOIN bins b ON b.id=a.bin_id JOIN locations l ON l.id=b.location_id WHERE a.status='pending_approval' AND ".approval_scope_condition('b.location_id')." ORDER BY a.created_at");
$precheckedReady=rs8_prechecked_schema_ready();
$pendingPrecheckedReceive=$precheckedReady?all("SELECT r.id,r.doc_no,r.expected_ref,r.created_by,r.created_at,l.name AS warehouse,u.full_name AS submitter FROM receivings r JOIN locations l ON l.id=r.location_id JOIN users u ON u.id=r.created_by WHERE r.status='counted' AND NOT EXISTS(SELECT 1 FROM cancellation_requests c WHERE c.record_type='receiving' AND c.record_id=r.id AND c.status='pending') AND ".approval_scope_condition('r.location_id')." ORDER BY r.created_at ASC"):[];
$pendingPrecheckedRelease=$precheckedReady?all("SELECT o.id,o.doc_no,o.request_ref,o.created_by,o.created_at,l.name AS warehouse,u.full_name AS submitter FROM outbounds o JOIN locations l ON l.id=o.location_id JOIN users u ON u.id=o.created_by WHERE o.status='requested' AND NOT EXISTS(SELECT 1 FROM cancellation_requests c WHERE c.record_type='outbound' AND c.record_id=o.id AND c.status='pending') AND ".approval_scope_condition('o.location_id')." ORDER BY o.created_at ASC"):[];

?>
<section class="card rs8-approval-hero"><div class="card-head"><div><div class="eyebrow">INVENTORY GOVERNANCE</div><h3>Supervisor approval desk</h3><p>Admin/Supervisor prechecked Receiving and Releasing entries post directly after verification. Admin Officers need Admin/assigned Supervisor approval; prior pending prechecked records may also be self-approved. Audit and adjustment posting retain their existing review rules. Assigned Supervisors may directly cancel unposted Receiving/Releasing documents. Posted voids and other queued decisions remain Admin-only.</p><p class="note"><?=is_role('admin')?'Admin view: all warehouse requests, regardless of the Inventory Location filter.':'Your approval queue is limited to your assigned warehouse(s).'?></p></div><span class="tag">CONTROLLED</span></div>
<div class="rs8-approval-counts"><?php if($precheckedReady):?><div><strong><?=count($pendingPrecheckedReceive)+count($pendingPrecheckedRelease)?></strong><span>Prechecked inventory documents pending</span></div><?php endif;?><div><strong><?=count($adj)?></strong><span>Adjustments awaiting review</span></div><div><strong><?=count($audits)?></strong><span>Audit counts awaiting review</span></div><div><strong><?=$pendingChangeCount?></strong><span>Cancellation requests</span></div></div>
<div class="rs8-approval-jump"><a class="btn secondary" href="#cancellation-requests">View cancellation requests (<?=$pendingChangeCount?> pending) &darr;</a></div>
<?php if(!$canApprove):?><p class="alert warning">Read-only approval monitoring. Admin Officers may submit requests. Cancellation and void requests require Admin approval; other sensitive postings retain their existing Supervisor/Admin rules.</p><?php endif;?></section>
<?php if($precheckedReady):?>
<section class="card rs8-v659-review" id="prechecked-approvals" data-rs8-card-list="rs8-v659-approval-queue" data-rs8-record-count="<?=count($pendingPrecheckedReceive)+count($pendingPrecheckedRelease)?>" data-rs8-default-collapsed="true"><div class="card-head"><div><div class="eyebrow">PHYSICALLY VERIFIED / PENDING STOCK MOVEMENT</div><h3>Receiving &amp; Releasing approvals</h3><p>Physical check is already completed. Review product conditions and inventory effects in the original document. Admin/Supervisor creations post automatically. Admin Officer entries and earlier pending documents need approval by an Admin or assigned Supervisor. Self-approval is allowed for these prechecked documents.</p></div><span class="tag"><?=count($pendingPrecheckedReceive)+count($pendingPrecheckedRelease)?> PENDING</span></div>
<div class="rs8-v659-approval-queue">
<?php foreach($pendingPrecheckedReceive as $item):?><article class="rs8-v659-queue-item"><div><strong><?=h($item['doc_no'])?> · Receiving</strong><small><?=h($item['warehouse'])?> · <?=h($item['submitter'])?></small><small>Stock IN after approval · <?=h($item['expected_ref'])?></small></div><a class="btn secondary small-btn" href="<?=h(url('receiving',['id'=>(int)$item['id']]))?>"><?= $canApprove?'Review & approve':'View pending'?> →</a></article><?php endforeach;?>
<?php foreach($pendingPrecheckedRelease as $item):?><article class="rs8-v659-queue-item"><div><strong><?=h($item['doc_no'])?> · Releasing</strong><small><?=h($item['warehouse'])?> · <?=h($item['submitter'])?></small><small>Stock OUT / quality transfer on approved handover · <?=h($item['request_ref']?:'No document reference')?></small></div><a class="btn secondary small-btn" href="<?=h(url('releasing',['id'=>(int)$item['id']]))?>"><?= $canApprove?'Review & approve':'View pending'?> →</a></article><?php endforeach;?>
<?php if(!$pendingPrecheckedReceive&&!$pendingPrecheckedRelease):?><p class="empty">No inventory documents are waiting for approval.</p><?php endif;?></div></section>
<?php endif;?>
<section class="card rs8-cancellation-queue" id="cancellation-requests" data-rs8-card-list="rs8-cancellation-list" data-rs8-record-count="<?=$cq['total']?>"><div class="card-head"><div><h3>Transaction cancellation / DR void approvals</h3><p>Admin-only queue decisions. Assigned Supervisors can cancel eligible unposted receipts/releases on the original document. Posted stock voids reverse verified postings; DR-only voids leave stock unchanged.</p></div><span class="tag"><?=$pendingChangeCount?> PENDING</span></div>
<?php if(!$cf['cancellation']):?>
<nav class="rs8-cq-status-tabs" aria-label="Cancellation status"><?php foreach([''=>'All','pending'=>'Pending','approved'=>'Approved','rejected'=>'Rejected'] as $v=>$label):?><a href="<?=h(rs8_cq_link($cf,['cq_status'=>$v,'cq_page'=>1,'cancellation'=>0]))?>" class="<?=$cf['cq_status']===$v?'is-active':''?>" <?=$cf['cq_status']===$v?'aria-current="page"':''?>><span><?=h($label)?></span><strong><?=number_format($v===''?array_sum($cq['counts']):$cq['counts'][$v])?></strong></a><?php endforeach;?></nav>
<form action="index.php#cancellation-requests" method="get" class="rs8-cq-filters" role="search" aria-label="Filter cancellation requests">
    <input type="hidden" name="page" value="approvals">
    <label class="field rs8-cq-search"><span>Search requests</span><input type="search" name="cq_search" maxlength="160" placeholder="Request ID, document reference, person, reason..." value="<?=h($cf['cq_search'])?>"></label>
    <div class="rs8-cq-quick-filters"><label class="field"><span>Status</span><select name="cq_status">
            <option value="">All statuses</option><?php foreach(['pending'=>'Pending','approved'=>'Approved','rejected'=>'Rejected'] as $v=>$label):?><option value="<?=h($v)?>" <?=$cf['cq_status']===$v?'selected':''?>><?=h($label)?> (<?=number_format($cq['counts'][$v])?>)</option><?php endforeach;?>
        </select></label>
        <div class="rs8-cq-filter-actions"><button type="submit" class="btn primary">Apply filters</button><a class="btn secondary" href="<?=h(url('approvals').'#cancellation-requests')?>">Clear</a></div></div>
    <details class="rs8-cq-advanced" <?=($cf['cq_type']!==''||$cf['cq_warehouse']||$cf['cq_operation']!==''||$cf['cq_from']!==''||$cf['cq_to']!==''||$cf['cq_basis']!=='submitted'||$cf['cq_sort']!=='pending'||$cf['cq_size']!==10)?'open':''?>><summary>More filters</summary><div class="rs8-cq-filter-grid">
        <label class="field"><span>Transaction type</span><select name="cq_type"><option value="">All transaction types</option><?php foreach($catalog as $v=>$cat):?><option value="<?=h($v)?>" <?=$cf['cq_type']===$v?'selected':''?>><?=h($cat['label'])?></option><?php endforeach;?></select></label>
        <label class="field"><span>Warehouse</span><select name="cq_warehouse"><option value="0">All authorized warehouses</option><?php foreach($cq['warehouses'] as $v=>$label):?><option value="<?=(int)$v?>" <?=$cf['cq_warehouse']===(int)$v?'selected':''?>><?=h($label)?></option><?php endforeach;?></select></label>
        <?php if($cq['void_ready']):?><label class="field"><span>Request action</span><select name="cq_operation"><option value="">All actions</option><option value="stock_void" <?=$cf['cq_operation']==='stock_void'?'selected':''?>>Stock void / reversal</option><option value="legacy" <?=$cf['cq_operation']==='legacy'?'selected':''?>>Cancellation / document void</option></select></label><?php endif;?>
        <label class="field"><span>Date basis</span><select name="cq_basis"><option value="submitted" <?=$cf['cq_basis']==='submitted'?'selected':''?>>Submitted date</option><option value="reviewed" <?=$cf['cq_basis']==='reviewed'?'selected':''?>>Review date</option></select></label>
        <label class="field"><span>From date</span><input type="date" name="cq_from" value="<?=h($cf['cq_from'])?>"></label>
        <label class="field"><span>To date</span><input type="date" name="cq_to" value="<?=h($cf['cq_to'])?>"></label>
        <label class="field"><span>Sort by</span><select name="cq_sort"><option value="pending" <?=$cf['cq_sort']==='pending'?'selected':''?>>Pending first / newest</option><option value="newest" <?=$cf['cq_sort']==='newest'?'selected':''?>>Newest first</option><option value="oldest" <?=$cf['cq_sort']==='oldest'?'selected':''?>>Oldest first</option></select></label>
    </div>
    <div class="rs8-cq-filter-footer">
        <label class="field rs8-cq-page-size"><span>Requests per page</span><select name="cq_size"><?php foreach([10,25,50] as $size):?><option value="<?=$size?>" <?=$cf['cq_size']===$size?'selected':''?>><?=$size?></option><?php endforeach;?></select></label>
        <button type="submit" class="btn secondary">Apply advanced filters</button>
    </div></details>
</form>
<?php endif;?>
<?php if($cf['cancellation']):?><div class="rs8-cq-focused"><span>Opened request #<?=$cf['cancellation']?> directly.</span><a class="table-link" href="<?=h(url('approvals').'#cancellation-requests')?>">Back to all requests &rarr;</a></div><?php endif;?>
<div class="rs8-cq-count" role="status"><strong>Showing <?=number_format($cq['first'])?>–<?=number_format($cq['last'])?> of <?=number_format($cq['total'])?> matching requests</strong><span><?=number_format(array_sum($cq['counts']))?> total · <?=number_format($pendingChangeCount)?> pending</span></div>
<div class="rs8-cancellation-list">
<?php foreach($changes as $c):
    $isPending=$c['status']==='pending';
    $stockVoid=($c['operation']??'legacy')==='stock_void';
    $reviewable=$isPending&&$canCancelApprove;
    $focused=(int)$cf['cancellation']===(int)$c['id'];
    $groupReview=$reviewable&&rs8_adjustment_is_group_request($c);
    $showReview=$reviewable&&$focused&&!$groupReview;
?>
<article class="rs8-cancellation-row rs8-cq-compact<?=$showReview?' rs8-cancel-reviewable rs8-void-focused-review':''?>" id="cancellation-request-<?=(int)$c['id']?>">
    <div class="rs8-cancellation-main">
      <div class="rs8-cq-card-top">
        <div class="rs8-cq-card-ident">
          <div class="rs8-cancellation-title"><strong><?=h($catalog[$c['record_type']]['label']??$c['record_type'])?> #<?=(int)$c['record_id']?></strong><?=badge($c['status'])?><span class="pill neutral"><?=h($stockVoid?(rs8_void_record_only($c)?'Record-only void':'Stock reversal'):'Cancellation / DR-only void')?></span></div>
          <div class="rs8-cancel-meta"><span>Request #<?=(int)$c['id']?></span><span><?=h($c['warehouse'])?></span><span><?=h($c['requester'])?></span><span><?=fmt_date($c['created_at'])?></span></div>
          <?php if(!empty($c['source_refs'])):?><div class="rs8-cq-refs"><?=h($c['source_refs'])?></div><?php endif;?>
        </div>
        <div class="rs8-cq-card-actions">
          <a href="<?=h(url($catalog[$c['record_type']]['page'],['id'=>(int)$c['record_id']]))?>" class="btn secondary rs8-cancel-open">Original record</a>
          <?php if($groupReview):?><a class="btn primary" href="<?=h(url('adjustment',['id'=>(int)$c['record_id']]))?>#batch-cancellation">Review adjustment batch &rarr;</a><?php elseif($reviewable&&!$focused):?><a class="btn primary" href="<?=h(url('approvals',['cancellation'=>(int)$c['id']]))?>#cancellation-request-<?=(int)$c['id']?>">Review request &rarr;</a><?php elseif(!$focused):?><a class="btn secondary" href="<?=h(url('approvals',['cancellation'=>(int)$c['id']]))?>#cancellation-request-<?=(int)$c['id']?>">Details</a><?php endif;?>
        </div>
      </div>
      <details class="rs8-cq-request-details" <?=$focused?'open':''?>><summary><span>Reason &amp; decision</span><?php if(!$focused):?><small><?=h(preg_replace('/\s+/u',' ',(string)$c['reason'])??(string)$c['reason'])?></small><?php endif;?></summary>
        <div class="rs8-cancel-reason"><small>Cancellation reason</small><p><?=nl2br(h($c['reason']))?></p></div>
        <?php if($c['review_note']):?><div class="rs8-cancel-result"><small>Decision by <?=h($c['reviewer_name']??'—')?> · <?=fmt_date($c['reviewed_at']??null)?></small><p><?=nl2br(h($c['review_note']))?></p></div><?php endif;?>
        <?php if($stockVoid&&$c['status']==='approved'):?><p class="note"><?=h(docno('VOID',(int)$c['id']))?> · <?=rs8_void_record_only($c)?'Stock unchanged (existing correction)':'Compensating ledger movements'?></p><?php endif;?>
        <?php if($isPending&&!$reviewable):?><p class="note">Awaiting Admin review.</p><?php endif;?>
      </details>
    </div>
    <?php if($showReview):?>
    <div class="rs8-cancel-review-panel">
        <div class="rs8-cancel-panel-heading"><h4>Review decision</h4><small>One decision per request</small></div>
        <?=str_replace('<form ', '<form data-confirm="Submit this review decision? The selected action will be recorded in the audit trail." ', form_open('cancellation_review','stack-form rs8-cancel-review-form'))?>
            <input type="hidden" name="id" value="<?=(int)$c['id']?>">
            <label class="field"><span>Reason for decision (required)</span><textarea name="review_note" minlength="8" maxlength="<?=$stockVoid?450:500?>" required rows="3" placeholder="Enter the reason for approval or rejection and any supporting reference."></textarea><small class="rs8-cancel-reason-help">Enter at least 8 characters. Approval stays disabled until a reason is provided.</small></label>
            <?php if($stockVoid):?>
                <?=rs8_void_preview_form((string)$c['record_type'],(int)$c['record_id'])?>
                <label class="rs8-self-approval-check rs8-review-check"><input type="checkbox" name="confirm_stock_void_review" value="yes" data-rs8-void-review-check><span><b>Required to approve:</b> I verified the erroneous posting and supporting records, checked for prior corrections and confirmed the selected stock effect.</span></label>
            <?php endif;?>
            <p class="rs8-void-form-message" data-void-form-message role="status" aria-live="polite" data-state="waiting">Enter a reason (at least 8 characters) to enable approval.</p>
            <div class="rs8-review-buttons">
                <button class="btn danger" type="submit" name="decision" value="reject">Reject request</button>
                <button class="btn primary" type="submit" name="decision" value="approve" data-rs8-review-approve disabled><?=$stockVoid?'Approve selected resolution':'Approve cancellation'?></button>
            </div>
        </form>
    </div>
    <?php endif;?>
</article>
<?php endforeach;?>
<?php if(!$changes):?><div class="empty"><strong><?=$cf['cancellation']?'Request unavailable':($cq['total']===0&&array_sum($cq['counts'])>0?'No matching requests':'No cancellation requests')?></strong><p><?=$cf['cancellation']?'This request does not exist or is outside your authorized warehouse(s).':'Try a different search or clear the filters to see available records.'?></p><a class="btn secondary" href="<?=h(url('approvals').'#cancellation-requests')?>">Show all requests</a></div><?php endif;?>
</div>
<?php if($cq['pages']>1):?><nav class="rs8-cq-pager" aria-label="Cancellation request pages">
    <?php if($cf['cq_page']>1):?><a class="btn secondary" rel="prev" href="<?=h(rs8_cq_link($cf,['cq_page'=>$cf['cq_page']-1]))?>">&larr; Previous</a><?php else:?><button class="btn secondary" type="button" disabled>&larr; Previous</button><?php endif;?>
    <span>Page <?=number_format($cf['cq_page'])?> of <?=number_format($cq['pages'])?></span>
    <?php if($cf['cq_page']<$cq['pages']):?><a class="btn secondary" rel="next" href="<?=h(rs8_cq_link($cf,['cq_page'=>$cf['cq_page']+1]))?>">Next &rarr;</a><?php else:?><button class="btn secondary" type="button" disabled>Next &rarr;</button><?php endif;?>
</nav><?php endif;?>
</section>

<div class="grid-2 rs8-approval-columns"><section class="card"><div class="card-head"><h3>Inventory Adjustment approvals</h3><span class="tag">BATCH REVIEW</span></div><div class="table-wrap"><table><thead><tr><th>Reference / Document #</th><th>Items</th><th>Requested by</th><th>Review</th></tr></thead><tbody><?php foreach($adj as $anchor=>$group):$item=$group[0];?><tr><td><b><?=h(empty($item['batch_id'])?$item['doc_no']:docno('BATCH',(int)$anchor))?></b><div class="ref-line"><?=h($item['document_number']??'—')?></div><div class="ref-line"><?=h($item['warehouse'])?></div></td><td><?=count($group)?> item(s)</td><td><?=h($item['requester'])?></td><td><a class="btn light small-btn" href="<?=h(url('adjustment',['id'=>(int)$anchor]))?>"><?=is_role('admin')?'Review batch':'View batch'?> &rarr;</a></td></tr><?php endforeach;?><?php if(!$adj):?><tr><td colspan="4" class="empty">No pending adjustment batches.</td></tr><?php endif;?></tbody></table></div></section>
<section class="card"><div class="card-head"><h3>Audit variance approvals</h3><span class="tag">PHYSICAL COUNT</span></div><div class="table-wrap"><table><thead><tr><th>Audit / Bin</th><th>Created</th><th>Review</th></tr></thead><tbody><?php foreach($audits as $item):?><tr><td><b><?=h($item['audit_no'])?></b><div class="ref-line"><?=h($item['warehouse'].' / '.$item['bin_code'])?></div></td><td><?=fmt_date($item['created_at'])?></td><td><a class="btn light small-btn" href="<?=h(url('audit',['id'=>(int)$item['id']]))?>"><?=($canApprove && (int)$item['counted_by']!==u_id())?'Review':'View'?> →</a></td></tr><?php endforeach;?><?php if(!$audits):?><tr><td colspan="3" class="empty">No pending audits.</td></tr><?php endif;?></tbody></table></div></section></div>
