<?php
// List and detail are mutually exclusive. Preserve existing product_requests?id= links.
$ready=rs8_intake_schema_ready();
$detailRequested=array_key_exists('id',$_GET);
if($detailRequested):
?>
<div class="page-actions rs8-intake-page-actions"><a href="<?=h(url('product_requests'))?>" class="btn secondary">&larr; Back to Product Verification</a></div>
<?php else:?>
<div class="page-actions"><a href="<?=h(url('receivings'))?>" class="btn secondary">Receiving</a><a href="<?=h(url('releasings'))?>" class="btn secondary">Releasing</a></div>
<?php endif;?>
<?php if(!$ready):?>
<section class="card"><div class="alert warning">New Product Verification requires the v6.15 Database Upgrade. Admin: go to System Maintenance &gt; Database Upgrades. No stock changes have been made.</div></section>
<?php elseif($detailRequested):
    try{
        $selectedId=valid_id($_GET['id']);
        $d=rs8_intake_draft($selectedId);
    }catch(InvalidArgumentException $e){
        $d=null;
    }catch(RuntimeException $e){
        // Expected missing/unauthorized requests get a safe, navigable empty state.
        // Unexpected database/application failures still use the global error handler.
        if($e instanceof PDOException||($e->getMessage()!=='Product request draft was not found.'&&!str_starts_with($e->getMessage(),'Access denied:')))throw $e;
        $d=null;
    }
    if(!$d):
?>
<section class="card"><div class="empty"><strong>Product request unavailable</strong><p>This request does not exist, has an invalid reference, or is outside your authorized access.</p></div></section>
<?php else:
    require __DIR__.'/product_request_detail.php';
    endif;?>
<?php else:?>
<?php
$myScope=is_role('admin') ? approval_scope_condition('d.location_id') : (is_role('warehouse_supervisor') ? scope_condition('d.location_id') : scope_condition('d.location_id').' AND d.created_by='.(int)u_id());
$requests=all('SELECT d.id,d.location_id,d.direction,d.status,d.document_type,d.document_ref,d.created_at,d.created_by,l.name AS warehouse,u.full_name AS requester,u.role AS requester_role,(SELECT COUNT(*) FROM product_intake_lines li WHERE li.draft_id=d.id AND li.status IN (\'pending_supervisor\',\'pending_admin\',\'rejected\')) AS unresolved FROM product_intake_drafts d JOIN locations l ON l.id=d.location_id JOIN users u ON u.id=d.created_by WHERE '.$myScope.' ORDER BY (d.status IN (\'pending_supervisor\',\'pending_admin\',\'needs_revision\')) DESC, d.id DESC');
foreach($requests as &$requestRow)$requestRow['display_status']=rs8_intake_reviewer_display_status($requestRow['status'],(int)$requestRow['location_id'],(string)$requestRow['requester_role']);
unset($requestRow);
?>
<section class="card"><div class="card-head"><div><h3>Product verification requests</h3><p>Admin Officer requests can be finalized by either the assigned Warehouse Supervisor or an Admin (first authorized decision wins). With no assigned Supervisor, they go directly to Admin. Other requester roles keep their existing review controls. No stock moves during verification.</p></div><span class="tag">PRODUCT MASTER CONTROL</span></div>
<?=rs8_table_filters('rs8-intake-list',[['key'=>'status','label'=>'Status','values'=>rs8_filter_options($requests,'display_status')],['key'=>'warehouse','label'=>'Warehouse','values'=>rs8_filter_options($requests,'warehouse')]],'Find document number, warehouse or requester...')?><div class="table-wrap"><table id="rs8-intake-list"><thead><tr><th>Draft</th><th>Reference</th><th>Warehouse</th><th>Requester</th><th>Unresolved</th><th>Status</th><th>Action</th></tr></thead><tbody>
<?php foreach($requests as $d): ?><tr data-filter-status="<?=h($d['display_status'])?>" data-filter-warehouse="<?=h($d['warehouse'])?>"><td><strong>#<?=(int)$d['id']?></strong><div class="ref-line"><?=h($d['direction']==='receiving'?'Receiving':'Releasing')?></div></td><td><?=h($d['document_ref']?:'Reference needs verification')?></td><td><?=h($d['warehouse'])?></td><td><?=h($d['requester'])?></td><td><?=(int)$d['unresolved']?></td><td><?=badge($d['display_status'])?></td><td><a class="btn light small-btn" href="<?=h(url('product_requests',['id'=>(int)$d['id']]))?>">Review / Open &rarr;</a></td></tr><?php endforeach;?>
<?php if(!$requests): ?><tr><td colspan="7" class="empty">No pending product requests. Scan a document in Receiving or Releasing and request a product when a line is unrecognized.</td></tr><?php endif;?></tbody></table></div></section>
<?php endif; ?>
