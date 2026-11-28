<?php
$rows=all("SELECT t.*,p.name AS product_name,CONCAT(lf.name,' / ',fb.code) AS from_name,CONCAT(lt.name,' / ',tb.code) AS to_name FROM transfers t JOIN products p ON p.id=t.product_id JOIN bins fb ON fb.id=t.from_bin_id JOIN bins tb ON tb.id=t.to_bin_id JOIN locations lf ON lf.id=fb.location_id JOIN locations lt ON lt.id=tb.location_id WHERE ".scope_condition('fb.location_id').' AND '.approval_scope_condition('tb.location_id').' ORDER BY t.id DESC');
$states=[];
if(rs8_void_schema_ready())foreach(all("SELECT record_id,status FROM cancellation_requests WHERE record_type='transfer' AND operation='stock_void' AND status IN ('pending','approved') ORDER BY id") as $r)$states[(int)$r['record_id']]=$r['status']==='approved'?'voided':'pending';
?>
<div class="page-actions"><a class="btn secondary" href="<?=h(url('inventory'))?>">&larr; Current Inventory</a></div>
<section class="card"><div class="card-head"><div><h3>Transfer history</h3><p>Original postings remain permanent. Both warehouses must be within your authority to void a transfer.</p></div></div>
<?=rs8_table_filters('rs8-transfer-history',[['key'=>'status','label'=>'Status','values'=>['posted'=>'Posted','pending'=>'Pending void','voided'=>'Voided']]],'Search transfer, product, or storage bin...')?>
<div class="table-wrap"><table id="rs8-transfer-history" class="rs8-list-table"><thead><tr><th>Reference</th><th>Item</th><th>From</th><th>To</th><th>Qty (PCS)</th><th>Status</th><th>Date</th><th>Action</th></tr></thead><tbody>
<?php foreach($rows as $r):$status=$states[(int)$r['id']]??'posted';?><tr data-filter-status="<?=h($status)?>"><td><b><?=h($r['transfer_no'])?></b></td><td><?=h($r['product_name'])?></td><td><?=h($r['from_name'])?></td><td><?=h($r['to_name'])?></td><td><?=number_format((int)$r['qty'])?></td><td><?=badge($status)?></td><td><?=fmt_date($r['created_at'])?></td><td><?=open_link('transfer',(int)$r['id'])?></td></tr><?php endforeach;?>
<?php if(!$rows):?><tr><td colspan="8" class="empty">No authorized stock transfers.</td></tr><?php endif;?></tbody></table></div></section>
