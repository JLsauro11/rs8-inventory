<?php
require_once __DIR__.'/../app/historical_stock_v757.php';
/** v6.11: actual live stock by default, immutable-ledger reconstruction for historical dates. */
$window=rs8_filter_window($_GET);$mode=$window['mode'];
if($mode==='all')$mode='live';
$productChoice=filter_var($_GET['product_id']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:0;
$choices=all('SELECT id,name FROM products WHERE '.rs8_product_visible_sql('products').' ORDER BY name');
$validChoice=array_column($choices,'id');
if($productChoice && !in_array($productChoice,array_map('intval',$validChoice),true))$productChoice=0;
$productExtra=$productChoice?' AND p.id='.(int)$productChoice:'';
// v6.96: shared, authorized Fix Stock context across Stocks/Receiving/Adjustment.
$stockFixContext=rs8_stock_resolution_v696_context();
$resolveContext=$stockFixContext['record']??null;
$resolveStock=$stockFixContext['stock']??null;
$resolveReleaseId=(int)($stockFixContext['release_id']??0);
$resolveBinId=(int)($stockFixContext['bin_id']??0);

$binScope=scope_condition('b.location_id');
$reservationBinScope=scope_condition('rb.location_id');
$historic=$mode==='asof'||$mode==='range';
$range=[];$products=[];$detail=[];
if(!$historic){
 $products=all("SELECT p.*,
 COALESCE(SUM(CASE WHEN b.type='available' AND {$binScope} THEN s.qty ELSE 0 END),0) AS sellable,
 COALESCE(SUM(CASE WHEN b.type='for_packaging' AND {$binScope} THEN s.qty ELSE 0 END),0) AS packaging_qty,
 COALESCE(SUM(CASE WHEN b.type='damaged' AND {$binScope} THEN s.qty ELSE 0 END),0) AS damaged_qty,
 (SELECT COALESCE(SUM(ol.qty_requested),0) FROM outbound_lines ol JOIN outbounds o ON o.id=ol.outbound_id JOIN bins rb ON rb.id=ol.bin_id WHERE ol.product_id=p.id AND o.status IN ('approved','picking','checked') AND {$reservationBinScope}) AS reserved
 FROM products p LEFT JOIN stock_balances s ON s.product_id=p.id LEFT JOIN bins b ON b.id=s.bin_id WHERE (".rs8_product_visible_sql('p').") AND (".(admin_all_locations()?'1=1':"EXISTS(SELECT 1 FROM stock_balances sx JOIN bins bx ON bx.id=sx.bin_id WHERE sx.product_id=p.id AND ".scope_condition('bx.location_id').")").") {$productExtra} GROUP BY p.id ORDER BY p.name");
 $detail=all("SELECT p.sku,p.name,l.code AS location,b.id AS bin_id,b.code AS bin,b.type,s.qty,p.unit FROM stock_balances s JOIN products p ON p.id=s.product_id JOIN bins b ON b.id=s.bin_id JOIN locations l ON l.id=b.location_id WHERE s.qty>0 AND ".rs8_product_visible_sql('p')." AND {$binScope} ".($productChoice?' AND p.id='.(int)$productChoice:'')." ORDER BY l.code,b.code,p.name");
} else {
 $spec=rs8_historical_stock_spec($window,$productChoice);
 $products=all($spec['sql'],$spec['params']);
 $bins=rs8_historical_bin_spec($window,$productChoice,$spec['neutralized']);
 $detail=all($bins['sql'],$bins['params']);
 if($mode==='range'){
    foreach($products as $product){
        if(!(int)$product['period_movement_count'])continue;
        [$opening,$incoming,$outgoing,$closing]=rs8_historical_period_row($product);
        $range[]=['name'=>$product['name'],'opening'=>$opening,'incoming'=>$incoming,'outgoing'=>$outgoing,'closing'=>$closing];
    }
 }
}
// Show the exact release source bin even when its posted balance is zero.
// This is a read-only zero row, not an artificial stock movement.
if($stockFixContext && !$historic){
    $target=$stockFixContext['record'];
    $found=false;
    foreach($detail as $binRow){
        if((int)($binRow['bin_id']??0)===(int)$stockFixContext['bin_id']){$found=true;break;}
    }
    if(!$found && $productChoice===(int)$stockFixContext['product_id']){
        $detail[]=['sku'=>'','name'=>(string)$target['product_name'],
            'bin_id'=>(int)$stockFixContext['bin_id'],
            'location'=>(string)$target['source_warehouse'],
            'bin'=>(string)$target['source_bin'],
            'type'=>(string)$target['source_type'],
            'qty'=>0,'unit'=>'pcs'];
    }
}
$rs8StockExportParams=['type'=>'stocks'];
foreach(['product_id','date_mode','asof','from','to'] as $param){if(isset($_GET[$param])&&is_scalar($_GET[$param]))$rs8StockExportParams[$param]=(string)$_GET[$param];}
$rs8StockExcel='export.php?'.http_build_query(array_merge($rs8StockExportParams,['format'=>'xlsx']));
$rs8StockCsv='export.php?'.http_build_query(array_merge($rs8StockExportParams,['format'=>'csv']));
$rs8StockPrint='export.php?'.http_build_query(array_merge($rs8StockExportParams,['format'=>'print']));
$legacyStockUnits=array_values(array_filter($products,static fn($row)=>strtolower(trim((string)($row['unit']??'pcs')))!=='pcs'));
?>
<?php if($stockFixContext):?>
<?=rs8_stock_resolution_v696_panel($stockFixContext,'inventory')?>
<?php endif;?>
<?php if($legacyStockUnits):?><div class="alert warning"><strong>Historical unit reconciliation required:</strong> <?=count($legacyStockUnits)?> selected product(s) still have a legacy non-PCS stock unit in their original records. Their physical balances were NOT silently converted. Have Admin verify/count these products before relying on the PCS-only display.</div><?php endif;?>
<dialog id="rs8-inventory-filter" class="rs8-native-dialog rs8-custom-filter-dialog" closedby="closerequest" aria-labelledby="rs8-inventory-filter-title" aria-describedby="rs8-inventory-filter-note">
  <div class="rs8-dialog-heading"><div><span class="eyebrow">CURRENT STOCKS / FILTERS</span><h2 id="rs8-inventory-filter-title">Custom Filter</h2></div><button type="button" class="rs8-dialog-close" data-close-dialog aria-label="Close filters">&times;</button></div>
  <p class="note" id="rs8-inventory-filter-note">Choose live stock or a corrected historical report by Document Date, using the same rules as Movement History. Applying a filter does not edit stock.</p>
  <form method="get" action="index.php" class="rs8-filter-form rs8-custom-filter-form" data-rs8-date-filter>
    <input type="hidden" name="page" value="inventory">
    <label class="field"><span>Item / Product</span><select name="product_id"><option value="0">All products</option><?php foreach($choices as $pr):?><option value="<?=h($pr['id'])?>" <?=$productChoice===(int)$pr['id']?'selected':''?>><?=h($pr['name'])?></option><?php endforeach;?></select></label>
    <label class="field"><span>Date Filter</span><select name="date_mode" data-rs8-date-mode><option value="live" <?=$mode==='live'?'selected':''?>>Latest Current Stocks</option><option value="asof" <?=$mode==='asof'?'selected':''?>>As of Date</option><option value="range" <?=$mode==='range'?'selected':''?>>Date Range</option></select></label>
    <label class="field" data-rs8-mode="asof"><span>As of Date</span><input type="date" name="asof" value="<?=h($window['mode']==='asof'?$window['to']:date('Y-m-d'))?>"></label>
    <div class="rs8-date-pair" data-rs8-mode="range"><label class="field"><span>From Date</span><input type="date" name="from" value="<?=h($window['from']??date('Y-m-01'))?>"></label><label class="field"><span>To Date</span><input type="date" name="to" value="<?=h($window['to']??date('Y-m-d'))?>"></label></div>
    <div class="rs8-dialog-footer rs8-filter-actions"><a class="btn light" href="<?=h(url('inventory'))?>">Clear all</a><button class="btn secondary" type="button" data-close-dialog>Cancel</button><button class="btn primary" type="submit">Apply Filter</button></div>
  </form>
</dialog>
<?php if($historic):?><div class="alert warning"><b><?=h($mode==='asof'?'Historical snapshot as of '.$window['to']:'Historical range '.$window['from'].' to '.$window['to'])?></b> · Corrected Document Date balance in authorized warehouses, matching Movement History. Fully reversed pairs are excluded retrospectively, even when reversed after the selected date. Missing document dates use posting dates. Historical reservations are unavailable; these are not as-posted historical balances.</div><?php endif;?>
<?php if($mode==='range'):?>
<section class="card"><div class="card-head"><h3>Period inventory reconciliation (PCS)</h3><p>Opening before the start date; effective stock IN / OUT during the inclusive period; closing at end date. Includes all storage conditions and transaction types, excluding verified fully reversed pairs.</p></div>
<div class="table-wrap"><table><thead><tr><th>Item Description</th><th>Opening PCS</th><th>Stock IN</th><th>Stock OUT</th><th>Closing PCS</th></tr></thead><tbody>
<?php foreach($range as $r):?><tr><td><strong><?=h($r['name'])?></strong></td><td class="num"><?=number_format((int)$r['opening'])?></td><td class="num positive">+<?=number_format((int)$r['incoming'])?></td><td class="num negative">-<?=number_format((int)$r['outgoing'])?></td><td class="num"><strong><?=number_format((int)$r['closing'])?></strong></td></tr><?php endforeach;?>
<?php if(!$range):?><tr><td colspan="5" class="empty">No posted movement data in this selected window.</td></tr><?php endif;?>
</tbody></table></div></section>
<?php endif;?>
<section class="card" data-rs8-stock-product-card data-rs8-help-anchor="inventory-rules"><div class="card-head rs8-stock-card-head rs8-report-card-head"><div><h3><?=h($historic?'Historical stock by product':'Inventory by product')?></h3><p><?=h($historic?'Physical stock quantities (PCS) as of selected cutoff. Historical reservations are unavailable.':'Available to promise = physical sellable stock − active reservations. All new counts are PCS.')?></p></div>
<div class="rs8-card-table-actions rs8-stock-card-actions" aria-label="Inventory by product table actions">
 <button type="button" class="btn secondary rs8-filter-launch" data-open-dialog="rs8-inventory-filter" aria-haspopup="dialog" aria-controls="rs8-inventory-filter">&#9776; Custom Filter<?php if($productChoice || $historic):?> <span class="rs8-active-filters">Active</span><?php endif;?></button>
 <?php if(is_role('admin','warehouse_supervisor','admin_officer')):?><button type="button" class="btn primary rs8-transfer-desktop-action" data-open-modal-action="transfer_create">&#8644; Transfer Stock</button><?php endif;?>
 <div class="rs8-report-actions"><details class="rs8-export-menu"><summary class="btn secondary">Export</summary><div class="rs8-export-options"><a href="<?=h($rs8StockExcel)?>" data-rs8-export-table="stock-table">Excel (.xlsx)</a><a href="<?=h($rs8StockCsv)?>" data-rs8-export-table="stock-table">CSV (.csv)</a></div></details></div>
 <a class="btn secondary rs8-print-button" href="<?=h($rs8StockPrint)?>" data-rs8-export-table="stock-table" target="_blank" rel="noopener" aria-label="Print all matching stock records">&#128424; Print</a>
</div></div><div class="legend rs8-stocks-card-legend"><?=rs8_bin_condition_badge('available')?><?=rs8_bin_condition_badge('for_packaging')?><?=rs8_bin_condition_badge('damaged')?></div><?=rs8_table_filters('stock-table',[
 ['key'=>'status','label'=>'Stock status','values'=>['healthy'=>'Healthy','low_stock'=>'Low Stock','out_of_stock'=>'Out of Stock','inactive'=>'Archived']]
],'Search Item Description...')?>
<div class="table-wrap"><table id="stock-table" class="rs8-list-table"><thead><tr><th>Item Description</th><th>Sellable PCS</th><th>Reserved</th><th>Available to release</th><th>For Packaging PCS</th><th>Damaged PCS</th><th>Reorder threshold</th><th>Stock status</th></tr></thead><tbody>
<?php foreach($products as $p):$net=(int)$p['sellable']-(int)$p['reserved'];$low=(int)$p['is_active'] && $net<=(int)$p['reorder_level'];$stockStatus=!(int)$p['is_active']?'inactive':($low?($net<1?'out_of_stock':'low_stock'):'healthy');?><tr data-filter-status="<?=h($stockStatus)?>"><td><strong><?=h($p['name'])?></strong></td><td class="num"><?=number_format((int)$p['sellable'])?></td><td class="num"><?=$historic?'—':number_format((int)$p['reserved'])?></td><td class="num <?=$low?'negative':'positive'?>"><?=$historic?'—':number_format($net)?></td><td class="num"><?=number_format((int)$p['packaging_qty'])?></td><td class="num"><?=number_format((int)$p['damaged_qty'])?></td><td class="num"><?=number_format((int)$p['reorder_level'])?></td><td><?=$p['is_active']?($low?badge($net<1?'out_of_stock':'low_stock'):badge('healthy')):badge('inactive')?></td></tr><?php endforeach;?>
<?php if(!$products):?><tr><td colspan="8" class="empty">No authorized products/movements in this view.</td></tr><?php endif;?></tbody></table></div></section>
<div class="grid-2"><section class="card" data-rs8-stock-bin-card><div class="card-head"><h3>Physical bin breakdown <?=h($historic?'as of date':'(live)')?></h3><span class="tag">STOCK BY BIN</span></div><?=rs8_table_filters('stock-by-bin',[
 ['key'=>'warehouse','label'=>'Warehouse','values'=>array_reduce($detail,static function($acc,$r){$acc[$r['location']]=$r['location'];return $acc;},[])],
 ['key'=>'condition','label'=>'Condition','values'=>['available'=>'Good','for_packaging'=>'For Packaging','damaged'=>'Damage']]
],'Search item, bin or warehouse...')?>
<div class="table-wrap"><table id="stock-by-bin"><thead><tr><th>Product</th><th>Location / Bin</th><th>Condition</th><th>Qty PCS</th></tr></thead><tbody><?php foreach($detail as $d):$rs8TargetStockBin=$stockFixContext && (int)($d['bin_id']??0)===(int)$stockFixContext['bin_id'];?><tr <?= $rs8TargetStockBin?'class="rs8-stock-source-highlight" data-rs8-stock-source-row':'' ?> data-filter-warehouse="<?=h($d['location'])?>" data-filter-condition="<?=h($d['type'])?>"><td><b><?=h($d['name'])?></b></td><td><?=h($d['location'].' / '.($d['type']==='hold'?'Archived legacy bin':$d['bin']))?><?php if($rs8TargetStockBin):?><small class="rs8-stock-source-hint">REQUIRED RELEASE SOURCE BIN</small><?php endif;?></td><td><?=rs8_bin_condition_badge((string)$d['type'])?></td><td class="num"><?=number_format((int)$d['qty'])?></td></tr><?php endforeach;?><?php if(!$detail):?><tr><td colspan="4" class="empty">No physically posted stock in this selection.</td></tr><?php endif;?></tbody></table></div></section>
<div>
<?php if(is_role('admin','warehouse_supervisor','admin_officer')):?><section class="card" id="rs8-transfer-panel"><div class="card-head"><h3>Approved bin / condition transfer</h3><span class="tag">ADMIN OFFICER / SUPERVISOR / ADMIN</span></div><p class="note">Actual transfers record two linked movements and do not silently edit inventory.</p>
<?=form_open('transfer_create','stack-form')?><label class="field"><span>Product</span><?=select_html('product_id',product_options(),$resolveContext?(string)$productChoice:null)?></label><label class="field"><span>From physical bin</span><?=select_html('from_bin_id',bin_options())?></label><label class="field"><span>To destination bin</span><?=select_html('to_bin_id',bin_options(),$resolveContext?(string)$resolveBinId:null)?></label><?=field('Actual transfer quantity (PCS)','qty','number','',true,'min="1" step="1"')?><label class="field"><span>Reason / evidence</span><textarea name="reason" required></textarea></label><button class="btn primary">Post controlled transfer →</button></form></section><?php endif;?>
<section class="card"><div class="card-head"><div><h3>Stock transfer history</h3><p>Review posted transfers and request a controlled stock reversal for an erroneous transfer.</p></div><a class="btn secondary" href="<?=h(url('transfers'))?>">Open transfers &rarr;</a></div></section>
<section class="card" data-rs8-info-for="inventory-rules"><h3>Stock recognition rules</h3><ul class="checklist"><li>Receipt: verified actual stock only after Item Receipt posting.</li><li>Approved releasing: reservations only, not physical deductions.</li><li>Dispatch: deducts checked and shipped stock.</li><li>For Packaging and Damage bins are tracked separately and excluded from sellable stock.</li><li>Historical filters use corrected Document Date balances, not pending documents. Live stocks and reservations are unchanged.</li></ul></section>
</div></div>
