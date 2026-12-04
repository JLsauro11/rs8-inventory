<?php
$binScope=scope_condition('b.location_id');
$rbScope=scope_condition('rb.location_id');
$receivingScope=scope_document_condition('r.location_id');
$outboundScope=scope_document_condition('o.location_id');
$returnScope=scope_document_condition('o.location_id');
$auditScope=scope_condition('b.location_id');
$skuCount=(int)scalar("SELECT COUNT(DISTINCT p.id) FROM products p JOIN stock_balances s ON s.product_id=p.id JOIN bins b ON b.id=s.bin_id WHERE p.is_active=1 AND s.qty>0 AND {$binScope}");
$totals=one("SELECT COALESCE(SUM(CASE WHEN b.type='available' THEN s.qty ELSE 0 END),0) AS ready,
 COALESCE(SUM(CASE WHEN b.type='for_packaging' THEN s.qty ELSE 0 END),0) AS packaging,
 COALESCE(SUM(CASE WHEN b.type='damaged' THEN s.qty ELSE 0 END),0) AS damaged FROM stock_balances s JOIN bins b ON b.id=s.bin_id WHERE {$binScope}");
$pending=(int)scalar("SELECT COUNT(*) FROM receivings r WHERE r.status IN ('expected','counted') AND {$receivingScope}")
  +(int)scalar("SELECT COUNT(*) FROM outbounds o WHERE o.status IN ('requested','approved','picking','checked') AND {$outboundScope}")
  +(int)scalar("SELECT COUNT(*) FROM return_cases r JOIN outbounds o ON o.id=r.outbound_id WHERE r.status NOT IN ('posted','cancelled') AND {$returnScope}")
  +(int)scalar("SELECT COUNT(*) FROM audits a JOIN bins b ON b.id=a.bin_id WHERE a.status='pending_approval' AND {$auditScope}");
if (is_role('admin','warehouse_supervisor')&&rs8_adjustments_schema_ready()) {
    $adjustAnchor=rs8_adjustment_batch_schema_ready()?" AND (a.batch_id IS NULL OR a.id=a.batch_id)":"";
    $pending+=(int)scalar("SELECT COUNT(*) FROM inventory_adjustments a WHERE a.status IN ('draft','pending_approval') AND ".scope_condition('a.location_id').$adjustAnchor);
}
$reserved=(int)scalar("SELECT COALESCE(SUM(ol.qty_requested),0) FROM outbound_lines ol JOIN outbounds o ON o.id=ol.outbound_id JOIN bins rb ON rb.id=ol.bin_id WHERE o.status IN ('approved','picking','checked') AND {$rbScope}");
$low=all("SELECT * FROM (SELECT p.id,p.sku,p.name,p.reorder_level,
 (SELECT COALESCE(SUM(s.qty),0) FROM stock_balances s JOIN bins b ON b.id=s.bin_id WHERE s.product_id=p.id AND b.type='available' AND {$binScope}) AS onhand,
 (SELECT COALESCE(SUM(ol.qty_requested),0) FROM outbound_lines ol JOIN outbounds o ON o.id=ol.outbound_id JOIN bins rb ON rb.id=ol.bin_id WHERE ol.product_id=p.id AND o.status IN ('approved','picking','checked') AND {$rbScope}) AS reserved
 FROM products p WHERE p.is_active=1 AND ".(admin_all_locations()?'1=1':"EXISTS(SELECT 1 FROM stock_balances sx JOIN bins bx ON bx.id=sx.bin_id WHERE sx.product_id=p.id AND ".scope_condition('bx.location_id').")").") a WHERE a.onhand-a.reserved<=a.reorder_level ORDER BY (a.onhand-a.reserved),a.name LIMIT 12");
$voided=all("SELECT o.id,o.doc_no,o.dr_ref,o.customer,
 (SELECT COALESCE(SUM(ol.qty_shipped),0) FROM outbound_lines ol WHERE ol.outbound_id=o.id) AS shipped,
 (SELECT COALESCE(SUM(rl.qty_received),0) FROM return_lines rl JOIN return_cases r ON r.id=rl.return_id JOIN outbound_lines ol ON ol.id=rl.outbound_line_id WHERE ol.outbound_id=o.id AND r.status='posted') AS returned
 FROM outbounds o WHERE o.dr_voided=1 AND o.status IN ('dispatched','delivered') AND {$outboundScope} ORDER BY o.dr_voided_at DESC");
$voided=array_values(array_filter($voided,static fn($o)=>(int)$o['shipped']>(int)$o['returned']));
$recent=all("SELECT m.*,p.sku,p.name,b.code AS bin_code,l.code AS loc_code,u.full_name FROM stock_movements m JOIN products p ON p.id=m.product_id JOIN bins b ON b.id=m.bin_id JOIN locations l ON l.id=b.location_id JOIN users u ON u.id=m.created_by WHERE {$binScope} ORDER BY m.id DESC LIMIT 8");
$queue=all("SELECT 'receiving' AS typ,r.id,r.doc_no,r.status,r.created_at FROM receivings r WHERE r.status IN ('expected','counted') AND {$receivingScope}
 UNION ALL SELECT 'releasing',o.id,o.doc_no,o.status,o.created_at FROM outbounds o WHERE o.status IN ('requested','approved','picking','checked') AND {$outboundScope}
 UNION ALL SELECT 'returns',r.id,r.doc_no,r.status,r.created_at FROM return_cases r JOIN outbounds o ON o.id=r.outbound_id WHERE r.status NOT IN ('posted','cancelled') AND {$returnScope}
 UNION ALL SELECT 'audit',a.id,a.audit_no,a.status,a.created_at FROM audits a JOIN bins b ON b.id=a.bin_id WHERE a.status IN ('investigating','pending_approval') AND {$auditScope} ORDER BY created_at DESC LIMIT 10");
if (is_role('admin','warehouse_supervisor')&&rs8_adjustments_schema_ready()) {
    $adjustQueue=all("SELECT 'adjustment' AS typ,a.id,a.doc_no,a.status,a.created_at FROM inventory_adjustments a WHERE a.status='pending_approval' AND ".scope_condition('a.location_id').$adjustAnchor." ORDER BY a.id DESC LIMIT 10");
    $queue=array_merge($queue,$adjustQueue);
    usort($queue,static fn($a,$b)=>strcmp((string)$b['created_at'],(string)$a['created_at']));
    $queue=array_slice($queue,0,10);
}
?>
<div class="stats-grid">
  <div class="stat-card"><div class="stat-label">Products with stock in selection</div><div class="stat-icon">▦</div><div class="stat-num"><?=number_format($skuCount)?></div><div class="stat-sub">Products physically present in selected warehouse(s)</div></div>
  <div class="stat-card"><div class="stat-label">Sellable physical stock</div><div class="stat-icon">◈</div><div class="stat-num"><?=number_format((int)$totals['ready'])?></div><div class="stat-sub"><?=number_format($reserved)?> units reserved by approved requests</div></div>
  <div class="stat-card"><div class="stat-label">Processing &amp; non-sellable inventory</div><div class="stat-icon">◧</div><div class="stat-num"><?=number_format((int)$totals['damaged']+(int)$totals['packaging'])?></div><div class="stat-sub"><?=number_format((int)$totals['packaging'])?> for packaging · <?=number_format((int)$totals['damaged'])?> damage</div></div>
  <div class="stat-card attention"><div class="stat-label">Open workflow records</div><div class="stat-icon">◷</div><div class="stat-num"><?=number_format($pending)?></div><div class="stat-sub">Counts, dispatches, returns and approvals</div></div>
</div>
<?php if(is_role('admin','warehouse_supervisor','admin_officer')):?><div class="page-actions"><a class="btn primary" href="<?=h(url('receivings'))?>">+ New Expected Delivery</a><a class="btn secondary" href="<?=h(url('releasings'))?>">+ New Release Request</a><a class="btn secondary" href="<?=h(url('audits'))?>">+ Start Cycle Count</a><?php if(is_role('admin','warehouse_supervisor')):?><a class="btn secondary" href="<?=h(url('adjustments'))?>">+ Short / Over Adjustment</a><?php endif;?></div><?php endif;?>
<div class="grid-2">
  <section class="card"><div class="card-head"><div><h3>Action required</h3><p>Records waiting at a controlled workflow stage</p></div><span class="tag">LIVE QUEUE</span></div>
    <?php if (!$queue):?><div class="empty"><strong>All caught up</strong>No open transactions in the workflow queue.</div><?php endif;?>
    <?php foreach($queue as $row):?><div class="list-pill"><div><b><?=h($row['doc_no'])?></b><div class="ref-line"><?=h(nice_status($row['typ']))?> · <?=fmt_date($row['created_at'])?></div></div><div class="legend"><?=badge($row['status'])?><?=open_link($row['typ'],(int)$row['id'])?></div></div><?php endforeach;?>
  </section>
  <section class="card"><div class="card-head"><div><h3>Low & out of stock</h3><p>Sellable on hand minus reserved quantities</p></div><a href="<?=h(url('inventory'))?>" class="table-link">Inventory →</a></div>
    <?php if(!$low):?><div class="empty"><strong>No alert items</strong>Every active product is above its configured reorder level.</div><?php endif;?>
    <?php foreach($low as $r): $net=(int)$r['onhand']-(int)$r['reserved'];?><div class="list-pill"><div><b><?=h($r['name'])?></b></div><div class="align-right"><b class="<?=($net<1?'negative':'')?>"><?=number_format($net)?> left</b><div class="ref-line">Reorder at <?=number_format((int)$r['reorder_level'])?></div></div></div><?php endforeach;?>
  </section>
</div>
<?php if($voided):?><section class="card"><div class="card-head"><div><h3>Voided DRs with outstanding physical units</h3><p>Dispatched stock remains out of inventory until actual physical return is posted.</p></div><span class="pill danger">RETURN FOLLOW-UP</span></div>
<?=rs8_table_filters('rs8-voided-dr',[],'Search voided DR or customer...')?>
<div class="table-wrap"><table id="rs8-voided-dr"><thead><tr><th>Request / DR</th><th>Customer</th><th>Dispatched</th><th>Verified returns</th><th>Not physically returned</th><th class="actions-head">Actions</th></tr></thead><tbody><?php foreach($voided as $v):$pendingQty=(int)$v['shipped']-(int)$v['returned'];?><tr><td><b><?=h($v['doc_no'])?></b><div class="ref-line">DR <?=h($v['dr_ref'])?></div></td><td><?=h($v['customer'])?></td><td class="num"><?=number_format((int)$v['shipped'])?></td><td class="num"><?=number_format((int)$v['returned'])?></td><td class="num negative"><?=number_format($pendingQty)?></td><td class="actions-cell"><div class="rs8-row-actions"><?=open_link('releasing',(int)$v['id'],'Review')?></div></td></tr><?php endforeach;?></tbody></table></div></section><?php endif;?>
<section class="card" data-rs8-help-anchor="dashboard-control"><div class="card-head"><div><h3>Latest verified stock movements</h3><p>Only posted physical receipts, dispatches, returns, transfers or audit adjustments affect on-hand</p></div><a class="btn light small-btn" href="<?=h(url('activity'))?>">All history →</a></div>
  <form class="rs8-table-filters rs8-global-search" method="get" action="index.php" role="search" aria-label="Search all Movement History"><input type="hidden" name="page" value="activity"><input type="search" name="search" placeholder="Search all Movement History, not just this preview..." aria-label="Search all Movement History" maxlength="180"><button class="btn primary" type="submit">Search all history</button></form>
<div class="table-wrap"><table id="rs8-recent-movements"><thead><tr><th>When</th><th>Document</th><th>Item Description</th><th>Storage</th><th>Movement</th><th>Qty</th></tr></thead><tbody><?php foreach($recent as $m):?><tr data-filter-type="<?=h($m['movement_type'])?>"><td class="nowrap"><?=fmt_date($m['created_at'])?></td><td class="mono"><?=h($m['reference_no'])?></td><td><strong><?=h($m['name'])?></strong></td><td><?=h($m['loc_code'].' / '.(strtoupper((string)$m['bin_code'])==='HOLD'?'Archived legacy bin':$m['bin_code']))?></td><td><?=badge($m['movement_type'])?></td><td class="num <?=((int)$m['qty_change']>=0?'positive':'negative')?>"><?=((int)$m['qty_change']>0?'+':'').number_format((int)$m['qty_change'])?></td></tr><?php endforeach;?><?php if(!$recent):?><tr><td colspan="6" class="empty">No posted physical stock movements yet.</td></tr><?php endif;?></tbody></table></div>
</section>
<div class="info-panel" data-rs8-info-for="dashboard-control" data-rs8-help-title="Control reminder"><strong>Control reminder:</strong> A DR-only void after dispatch never restores on-hand automatically. Approved stock voids are handled separately. Use a tracked physical return, complete receiving and inspection, upload evidence, then post the return Item Receipt.</div>
