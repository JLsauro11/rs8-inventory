<?php
require_once __DIR__.'/../app/report_ledger_v672.php';
/** v6.11 movement-ledger filters are applied in SQL BEFORE pagination (no 250-row truncation). */
$window=rs8_filter_window($_GET);
$movementProduct=filter_var($_GET['product_id']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:0;
$movementWarehouse=filter_var($_GET['warehouse_id']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:0;
$movementType=(string)($_GET['movement_type']??'');
$movementBinType=rs8_ledger_bin_type($_GET);
$movementModule=rs8_history_source_module_filter($_GET);
$movementBin=filter_var($_GET['bin_id']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:0;
$movementBins=all('SELECT b.id,b.code,b.type,l.code AS warehouse_code FROM bins b JOIN locations l ON l.id=b.location_id WHERE '.scope_condition('b.location_id')." AND b.type IN ('available','for_packaging','damaged') ORDER BY l.code,b.type,b.code");
if($movementBin && !in_array($movementBin,array_map('intval',array_column($movementBins,'id')),true))$movementBin=0;
$types=['receipt'=>'Receiving','dispatch'=>'Releasing','return_restock'=>'Return: Good','return_packaging'=>'Return: For Packaging','return_damaged'=>'Return: Damage','audit_adjust'=>'Audit Adjustment','transfer_in'=>'Transfer IN','transfer_out'=>'Transfer OUT','opening_balance'=>'Beginning Balance','opening_reversal'=>'Opening Reversal','adjust_short'=>'Adjustment: Short','adjust_over'=>'Adjustment: Over','void_reversal'=>'Stock void reversal','cancelled'=>'Cancelled / Voided'];
if(!array_key_exists($movementType,$types))$movementType='';
$excludedMovementIds=rs8_history_neutralized_ids();
$warehouses=warehouse_options();
if($movementWarehouse && !in_array($movementWarehouse,array_map('intval',array_column($warehouses,'id')),true)) $movementWarehouse=0;
$historyFrom=rs8_history_from_sql();
$visibleProducts=all('SELECT DISTINCT p.id,p.name'.$historyFrom.' WHERE p.id IS NOT NULL AND '.scope_condition('l.id').' ORDER BY p.name');
if($movementProduct && !in_array($movementProduct,array_map('intval',array_column($visibleProducts,'id')),true)) $movementProduct=0;
$where=[scope_condition('l.id')];$args=[];
$documentDateSql=rs8_ledger_document_date_sql('m');
$hasDocumentDateSql=rs8_ledger_has_document_date_sql('m');
if($movementProduct){$where[]='m.product_id=?';$args[]=$movementProduct;}
rs8_history_add_movement_filter($where,$args,$movementType);
rs8_history_add_source_module_filter($where,$args,$movementModule);
if($movementWarehouse){$where[]='l.id=?';$args[]=$movementWarehouse;}
if($movementBinType!==''){$where[]='b.type=?';$args[]=$movementBinType;}
if($movementBin){$where[]='m.bin_id=?';$args[]=$movementBin;}
if($window['mode']==='asof'||$window['mode']==='range'){$where[]=$documentDateSql.' < ?';$args[]=rs8_history_end_date($window);}
if($window['mode']==='range'){$where[]=$documentDateSql.' >= ?';$args[]=$window['from'];}
$movementSearch=rs8_ledger_search_text($_GET);
rs8_ledger_add_search($where,$args,$movementSearch,true,$excludedMovementIds);
$base=$historyFrom.' WHERE '.implode(' AND ',$where);
$total=(int)scalar('SELECT COUNT(*)'.$base,$args);
$per=rs8_ledger_page_size($_GET);$pages=max(1,(int)ceil($total/$per));$pageNo=filter_var($_GET['p']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:1;$pageNo=min($pageNo,$pages);
$referenceSql=rs8_ledger_official_reference_sql('m');
$balanceSql=rs8_history_balance_sql(rs8_ledger_final_bin_balance_sql('m',$excludedMovementIds));
$itemBalanceSql=rs8_history_balance_sql(rs8_ledger_final_item_balance_sql('m','b',$excludedMovementIds));
$originalRefSql=rs8_ledger_official_reference_sql('m',true);
$sourceStatusSql=rs8_history_source_status_sql();
$sourceModuleSql=rs8_history_source_module_sql();
$neutralizedSql=rs8_history_neutralized_sql($excludedMovementIds);
$effectiveQtySql=rs8_history_effective_qty_sql($excludedMovementIds);
$movement=$total>0?all('SELECT m.*,p.sku,p.name,b.code AS bin_code,b.type AS bin_type,l.code AS loc_code,u.full_name,'.$documentDateSql.' AS ledger_document_date,'.$hasDocumentDateSql.' AS has_document_date,'.$referenceSql.' AS official_ref,'.$originalRefSql.' AS original_ref,'.$sourceStatusSql.' AS source_status,'.$sourceModuleSql.' AS source_module,'.$neutralizedSql.' AS is_neutralized,'.$effectiveQtySql.' AS effective_qty,'.$balanceSql.' AS final_bin_balance,'.$itemBalanceSql.' AS final_item_balance'.$base.' ORDER BY '.rs8_history_order_sql().' LIMIT '.$per.' OFFSET '.(($pageNo-1)*$per),$args):[];
$voidSummaries=rs8_history_void_summaries($movement);
$rs8LedgerStart=$total>0?(($pageNo-1)*$per+1):0;
$rs8LedgerEnd=$total>0?((($pageNo-1)*$per)+count($movement)):0;
$rs8LedgerExportParams=['type'=>'ledger'];
foreach(['product_id','warehouse_id','movement_type','source_module','bin_type','bin_id','date_mode','asof','from','to','search'] as $param){if(isset($_GET[$param])&&is_scalar($_GET[$param]))$rs8LedgerExportParams[$param]=(string)$_GET[$param];}
$rs8LedgerExcel='export.php?'.http_build_query(array_merge($rs8LedgerExportParams,['format'=>'xlsx']));
$rs8LedgerCsv='export.php?'.http_build_query(array_merge($rs8LedgerExportParams,['format'=>'csv']));
$rs8LedgerPrint='export.php?'.http_build_query(array_merge($rs8LedgerExportParams,['format'=>'print']));
$onlyMine='a.user_id='.(int)u_id();
if (admin_all_locations()) $activityScope='1=1';
else {
 $adjustmentScope=rs8_adjustments_schema_ready()?"(a.entity_type='adjustment' AND EXISTS(SELECT 1 FROM inventory_adjustments x WHERE x.id=a.entity_id AND ".scope_condition('x.location_id').")) OR ":'';
 $activityScope="(
 (a.entity_type='receiving' AND EXISTS(SELECT 1 FROM receivings r WHERE r.id=a.entity_id AND ".scope_condition('r.location_id').")) OR
 (a.entity_type='outbound' AND EXISTS(SELECT 1 FROM outbounds o WHERE o.id=a.entity_id AND ".scope_condition('o.location_id').")) OR
 (a.entity_type='return' AND EXISTS(SELECT 1 FROM return_cases r JOIN outbounds o ON o.id=r.outbound_id WHERE r.id=a.entity_id AND ".scope_condition('o.location_id').")) OR
 (a.entity_type='audit' AND EXISTS(SELECT 1 FROM audits x JOIN bins b ON b.id=x.bin_id WHERE x.id=a.entity_id AND ".scope_condition('b.location_id').")) OR {$adjustmentScope}
 (a.entity_type='bin' AND EXISTS(SELECT 1 FROM bins b WHERE b.id=a.entity_id AND ".scope_condition('b.location_id').")) OR
 (a.entity_type='transfer' AND EXISTS(SELECT 1 FROM transfers t JOIN bins b ON b.id=t.from_bin_id WHERE t.id=a.entity_id AND ".scope_condition('b.location_id').")) OR
 (a.entity_type='product' AND EXISTS(SELECT 1 FROM opening_balance_lines bl JOIN opening_balances ob ON ob.id=bl.opening_balance_id WHERE bl.product_id=a.entity_id AND ".scope_condition('ob.location_id').")) OR
 (a.entity_type='location' AND ".scope_condition('a.entity_id').")
 )";
}
$eventBase=' FROM activity_log a JOIN users u ON u.id=a.user_id WHERE '.(is_role('admin')?$activityScope:"($activityScope OR ($onlyMine AND a.entity_type='user'))");
$eventSearch=rs8_ledger_search_text(['search'=>$_GET['event_search']??'']);
$eventAction=is_string($_GET['event_action']??null)?substr($_GET['event_action'],0,80):'';
$eventOptions=all('SELECT DISTINCT a.action'.$eventBase.' ORDER BY a.action');
$eventArgs=[];
if($eventSearch!==''){$eventBase.=" AND LOCATE(LOWER(?),LOWER(CONCAT_WS(' ',a.created_at,DATE_FORMAT(a.created_at,'%b %d, %Y · %h:%i %p'),u.full_name,a.action,REPLACE(a.action,'_',' '),CONCAT(a.entity_type,' #',a.entity_id),a.details)))>0";$eventArgs[]=$eventSearch;}
if($eventAction!==''){$eventBase.=' AND a.action=?';$eventArgs[]=$eventAction;}
$eventTotal=(int)scalar('SELECT COUNT(*)'.$eventBase,$eventArgs);
$eventPer=rs8_ledger_page_size(['rows'=>$_GET['event_rows']??50]);
$eventPages=max(1,(int)ceil($eventTotal/$eventPer));
$eventPage=min($eventPages,max(1,(int)filter_var($_GET['ep']??1,FILTER_VALIDATE_INT)));
$log=all('SELECT a.*,u.full_name'.$eventBase.' ORDER BY a.id DESC LIMIT '.$eventPer.' OFFSET '.(($eventPage-1)*$eventPer),$eventArgs);
$eventStart=$eventTotal?($eventPage-1)*$eventPer+1:0;$eventEnd=$eventTotal?($eventPage-1)*$eventPer+count($log):0;
function rs8_activity_params(array $exclude=[]): array {return array_filter(array_diff_key($_GET,array_fill_keys(array_merge(['page','history_view'],$exclude),true)),'is_scalar');}
function rs8_activity_hidden(array $exclude=[]): string {$out='<input type="hidden" name="page" value="activity">';foreach(rs8_activity_params($exclude) as $k=>$v)$out.='<input type="hidden" name="'.h((string)$k).'" value="'.h((string)$v).'">';return $out;}

?>
<dialog id="rs8-movement-filter" class="rs8-native-dialog rs8-custom-filter-dialog rs8-filter-wide" closedby="closerequest" aria-labelledby="rs8-movement-filter-title" aria-describedby="rs8-movement-filter-note">
 <div class="rs8-dialog-heading"><div><span class="eyebrow">MOVEMENT HISTORY / FILTERS</span><h2 id="rs8-movement-filter-title">Custom Filter</h2></div><button type="button" class="rs8-dialog-close" data-close-dialog aria-label="Close filters">&times;</button></div>
 <p class="note" id="rs8-movement-filter-note">Filter all movements by Document Date. Fully reversed pairs remain visible with zero effective quantity in the corrected balance, including later reversals of earlier postings. Missing original dates use the posting date. Search and custom filters are applied together; clear the search to view all records from the selected module.</p>
 <form method="get" action="index.php" class="rs8-filter-form rs8-custom-filter-form rs8-history-filter-grid" data-rs8-date-filter><?=rs8_activity_hidden(['p','product_id','movement_type','source_module','warehouse_id','bin_type','bin_id','date_mode','asof','from','to','history_view'])?>
 <label class="field"><span>Item / Product</span><select name="product_id"><option value="0">All products</option><?php foreach($visibleProducts as $pr):?><option value="<?=h($pr['id'])?>" <?=$movementProduct===(int)$pr['id']?'selected':''?>><?=h($pr['name'])?></option><?php endforeach;?></select></label>
 <label class="field"><span>Source Module</span><select name="source_module"><option value="">All modules</option><?php foreach(rs8_history_source_module_options() as $module):?><option value="<?=h($module)?>" <?=$movementModule===$module?'selected':''?>><?=h($module)?></option><?php endforeach;?></select></label>
 <label class="field"><span>Movement Type</span><select name="movement_type"><option value="">All movements</option><?php foreach($types as $code=>$label):?><option value="<?=h($code)?>" <?=$movementType===$code?'selected':''?>><?=h($label)?></option><?php endforeach;?></select></label>
 <label class="field"><span>Warehouse</span><select name="warehouse_id"><option value="0">All authorized warehouses</option><?php foreach($warehouses as $w):?><option value="<?=h($w['id'])?>" <?=$movementWarehouse===(int)$w['id']?'selected':''?>><?=h($w['name'])?></option><?php endforeach;?></select></label>
 <label class="field"><span>Stock condition</span><select name="bin_type"><option value="">All conditions</option><option value="available" <?=$movementBinType==='available'?'selected':''?>>Good</option><option value="for_packaging" <?=$movementBinType==='for_packaging'?'selected':''?>>For Packaging</option><option value="damaged" <?=$movementBinType==='damaged'?'selected':''?>>Damage</option></select></label>
 <label class="field"><span>Physical warehouse bin</span><select name="bin_id"><option value="0">All bins</option><?php foreach($movementBins as $b):?><option value="<?=(int)$b['id']?>" <?=$movementBin===(int)$b['id']?'selected':''?>><?=h($b['warehouse_code'].' / '.$b['code'].' ('.rs8_bin_condition_label((string)$b['type']).')')?></option><?php endforeach;?></select></label>
 <label class="field"><span>Date Filter</span><select name="date_mode" data-rs8-date-mode><option value="all" <?=in_array($window['mode'],['all','live'],true)?'selected':''?>>All Time (From Beginning)</option><option value="asof" <?=$window['mode']==='asof'?'selected':''?>>As of Date</option><option value="range" <?=$window['mode']==='range'?'selected':''?>>Date Range</option></select></label>
 <label class="field" data-rs8-mode="asof"><span>As of Date</span><input type="date" name="asof" value="<?=h($window['mode']==='asof'?$window['to']:date('Y-m-d'))?>"></label>
 <div data-rs8-mode="range" class="rs8-date-pair"><label class="field"><span>From Date</span><input type="date" name="from" value="<?=h($window['from']??date('Y-m-01'))?>"></label><label class="field"><span>To Date</span><input type="date" name="to" value="<?=h($window['to']??date('Y-m-d'))?>"></label></div>
 <div class="rs8-dialog-footer rs8-filter-actions"><a href="<?=h(url('activity'))?>" class="btn light">Clear all</a><button class="btn secondary" type="button" data-close-dialog>Cancel</button><button type="submit" class="btn primary">Apply Filter</button></div>
 </form>
</dialog>
<section class="card"><div class="card-head rs8-ledger-header rs8-report-card-head"><div><h3>Movement History</h3><p><?=number_format($total)?> matching records &middot; Document Date (oldest first) &middot; Asia/Manila</p>
 <p class="rs8-history-view-note">All transactions are shown. Fully reversed pairs count as 0 in the corrected balance, even for earlier dates.</p></div>
<div class="rs8-card-table-actions" aria-label="Movement ledger table actions">
 <button type="button" class="btn secondary rs8-filter-launch" data-open-dialog="rs8-movement-filter" aria-haspopup="dialog" aria-controls="rs8-movement-filter">&#9776; Custom Filter<?php if($movementProduct || $movementWarehouse || $movementBinType!=='' || $movementBin || $movementType!=='' || $movementModule!=='' || !in_array($window['mode'],['all','live'],true)):?> <span class="rs8-active-filters">Active</span><?php endif;?></button>
 <div class="rs8-report-actions"><details class="rs8-export-menu"><summary class="btn secondary">Export</summary><div class="rs8-export-options"><a href="<?=h($rs8LedgerExcel)?>" data-rs8-export-table="rs8-movements">Excel (.xlsx)</a><a href="<?=h($rs8LedgerCsv)?>" data-rs8-export-table="rs8-movements">CSV (.csv)</a></div></details></div>
 <a class="btn secondary rs8-print-button" href="<?=h($rs8LedgerPrint)?>" data-rs8-export-table="rs8-movements" target="_blank" rel="noopener" aria-label="Print all matching movement records">&#128424; Print</a>
</div></div>
<form method="get" class="rs8-pagination-bar rs8-ledger-row-select" action="index.php" aria-label="Movement history rows per page"><span class="rs8-page-range rs8-server-page-range" role="status" aria-live="polite" data-rs8-server-summary data-rs8-for="rs8-movements" data-rs8-total="<?=$total?>">Showing <?=number_format($rs8LedgerStart)?>-<?=number_format($rs8LedgerEnd)?> of <?=number_format($total)?></span><input type="hidden" name="page" value="activity"><?php foreach($_GET as $key=>$value):if(!is_string($key)||in_array($key,['page','p','rows','history_view'],true)||!is_scalar($value))continue;?><input type="hidden" name="<?=h($key)?>" value="<?=h((string)$value)?>"><?php endforeach;?><label>Rows per page <select name="rows" onchange="this.form.submit()"><option value="50" <?=$per===50?'selected':''?>>50</option><option value="100" <?=$per===100?'selected':''?>>100</option><option value="200" <?=$per===200?'selected':''?>>200</option></select></label></form>
<form method="get" action="index.php" class="rs8-table-filters rs8-global-search" role="search" aria-label="Search all stock movements" data-rs8-global-search>
<?=rs8_activity_hidden(['p','search'])?><label class="rs8-filter-search"><span class="sr-only">Search all stock movements</span><input type="search" name="search" value="<?=h($movementSearch)?>" maxlength="180" placeholder="Search all movements: item, SKU, module, reference, date or user..." aria-label="Search all stock movements" autocomplete="off"></label><button class="btn primary" type="submit">Search</button><a class="btn light small-btn" href="<?=h(url('activity',rs8_activity_params(['p','search'])))?>">Clear search</a><span class="rs8-filter-count"><?=number_format($total)?> matching records</span></form>
<div class="table-wrap"><table id="rs8-movements" class="rs8-list-table" data-rs8-server-paged="yes"><thead><tr><th>Document Date</th><th>Posted / Event Date &amp; Time</th><th>Source Module</th><th>Movement</th><th>Source ref</th><th>Item Description</th><th>Warehouse / Bin</th><th>Effective qty (PCS) / Corrected balance</th><th>Posted by</th></tr></thead><tbody><?php foreach($movement as $m):
$isEvent=(bool)$m['history_is_event'];$sourceStatus=$m['source_status'];
$voidKey=rs8_history_cancelled_original_key($m);
$voidSummary=$voidKey!==''?($voidSummaries[$voidKey]??null):null;
$hasReversal=$voidSummary!==null&&$voidSummary['original_count']>0&&$voidSummary['reversal_count']>0;
$neutralized=(bool)$m['is_neutralized'];
$effectiveQty=(int)$m['effective_qty'];
$sourcePage=rs8_history_source_record_page((string)$m['source_type']);
$sourceLink=$sourcePage!==''&&(int)$m['source_id']>0&&($sourcePage!=='adjustment'||is_role('admin','warehouse_supervisor'))?url($sourcePage,['id'=>(int)$m['source_id']]):'';
?><tr>
<td class="nowrap"><?=h($m['ledger_document_date'])?><?php if($isEvent):?><small class="rs8-history-final">Cancellation date</small><?php elseif(in_array($m['movement_type'],['void_reversal','opening_reversal'],true)):?><small class="rs8-history-final">Reversal date</small><?php elseif(!(int)$m['has_document_date']):?><small class="rs8-history-final">Posting-date fallback</small><?php endif;?></td>
<td class="nowrap"><?=fmt_date($m['created_at'])?></td>
<td><b><?=h($m['source_module'])?></b></td>
<td><?php if($isEvent):?><span class="pill danger"><?=h(rs8_history_movement_label($m))?></span><?php elseif(in_array($m['movement_type'],['void_reversal','opening_reversal'],true)):?><span class="pill danger"><?=h(rs8_history_movement_label($m))?></span><?php else:?><div class="rs8-movement-badges"><?=badge($m['movement_type'])?><?php if($sourceStatus!==''):?><?=badge($sourceStatus==='cancelled'?'cancelled':'voided')?><?php endif;?></div><?php endif;?></td>
<td class="mono"><?php if($sourceLink!==''):?><a href="<?=h($sourceLink)?>" title="Open original source document"><?=h($m['official_ref'])?></a><?php else:?><?=h($m['official_ref'])?><?php endif;?><?php if(in_array($m['movement_type'],['void_reversal','opening_reversal'],true) && $m['original_ref']!==$m['official_ref']):?><small class="rs8-history-final">Original: <?=h($m['original_ref'])?></small><?php endif;?><small class="rs8-history-final"><?=$isEvent?'Audit event':'Movement'?> #<?=(int)$m['id']?> · <?=h($m['source_type'])?> #<?=(int)$m['source_id']?></small>
<?php if($hasReversal):foreach($voidSummary['reversals'] as $reversal):$reversedAt=strtotime($reversal['posted_at']);?>
<small class="rs8-history-final rs8-void-reference" title="<?=h('Reversal posted: '.$reversal['posted_at'])?>"><?=h($reversal['reference'])?> &middot; <?=h($reversedAt===false?$reversal['posted_at']:date('M d, Y',$reversedAt))?></small>
<?php endforeach;endif;?>
</td>
<td><b><?=h($m['name']??'Document only')?></b></td>
<td><?=h($m['loc_code'].' / '.($m['bin_type']==='hold'?'Archived legacy bin':($m['bin_code']??'No bin')))?></td>
<td class="num rs8-effective-cell">
<?php if($isEvent):?>
<span class="rs8-effective-zero">0</span><small class="rs8-effective-balance">No stock movement</small>
<?php else:?>
<div class="rs8-effective-qty" <?php if($neutralized):?>title="Fully reversed pair: original posting and its reversal both count as zero in the corrected balance."<?php endif;?>>
  <span class="<?=$effectiveQty>0?'positive':($effectiveQty<0?'negative':'rs8-effective-zero')?>"><?=h(rs8_history_signed_qty($effectiveQty))?></span>
  <?php if($neutralized):?><small class="rs8-effective-posted">Posted: <?=h(rs8_history_signed_qty((int)$m['qty_change']))?></small><?php endif;?>
</div>
<small class="rs8-effective-balance" <?php if((int)$m['final_item_balance']<0||(int)$m['final_bin_balance']<0):?>style="color:#b42335" title="Negative corrected historical balance. Verify source dates, opening counts and physical corrections; no ledger data was changed."<?php endif;?>>Warehouse: <?=number_format((int)$m['final_item_balance'])?> &middot; Bin: <?=number_format((int)$m['final_bin_balance'])?></small>
<?php if($voidKey!==''&&!$neutralized):?><small class="rs8-effective-balance" title="This cancellation has no verified fully offsetting pair; the posted quantity still contributes to the corrected balance."><?=$hasReversal?'Not fully offset':'No linked reversal'?></small>
<?php elseif($sourceStatus==='cancelled'&&!$neutralized&&$m['movement_type']==='opening_balance'):?><small class="rs8-effective-balance">Opening reversal not verified</small>
<?php elseif($sourceStatus==='document_void'&&!$neutralized):?><small class="rs8-effective-balance">Stock retained</small><?php endif;?>
<?php endif;?></td>
<td><?=h($m['full_name'])?></td></tr><?php endforeach;?><?php if(!$movement):?><tr><td colspan="9" class="empty">No movement or cancellation records match your search and filters. <a href="<?=h(url('activity',rs8_activity_params(['p','search'])))?>">Clear search</a> or <a href="<?=h(url('activity'))?>">clear all filters</a>.</td></tr><?php endif;?></tbody></table></div>
<?php if($pages>1):?><nav class="rs8-ledger-pager" aria-label="Movement pages"><span>Page <?=$pageNo?> / <?=$pages?></span><?php if($pageNo>1):?><a class="btn secondary" href="<?=h(url('activity',array_merge(array_diff_key($_GET,['page'=>0,'p'=>0]),['p'=>$pageNo-1])))?>">← Previous</a><?php endif;?><?php if($pageNo<$pages):?><a class="btn secondary" href="<?=h(url('activity',array_merge(array_diff_key($_GET,['page'=>0,'p'=>0]),['p'=>$pageNo+1])))?>">Next →</a><?php endif;?></nav><?php endif;?>
</section>
<section class="card" id="rs8-user-action-history"><div class="card-head"><h3>User action history</h3><span class="tag">ALL AUTHORIZED EVENTS</span></div>
<p class="note">This is a separate event audit log. The filters above apply to movement and cancellation history; user account actions are shown independently for security review.</p>
<form method="get" action="index.php#rs8-user-action-history" class="rs8-pagination-bar" aria-label="User events rows per page"><?=rs8_activity_hidden(['ep','event_rows'])?><span class="rs8-page-range" role="status">Showing <?=number_format($eventStart)?>-<?=number_format($eventEnd)?> of <?=number_format($eventTotal)?></span><label>Rows per page <select name="event_rows" onchange="this.form.submit()"><?php foreach([50,100,200] as $size):?><option value="<?=$size?>" <?=$eventPer===$size?'selected':''?>><?=$size?></option><?php endforeach;?></select></label></form>
<form method="get" action="index.php#rs8-user-action-history" class="rs8-table-filters rs8-global-search" role="search" aria-label="Search all user events" data-rs8-global-search><?=rs8_activity_hidden(['ep','event_search','event_action'])?><label class="rs8-filter-search"><span class="sr-only">Search all user actions</span><input type="search" name="event_search" value="<?=h($eventSearch)?>" maxlength="180" placeholder="Search all user actions, records or details..." aria-label="Search all user actions" autocomplete="off"></label><label class="rs8-filter-select rs8-event-action-filter"><span class="sr-only">Action</span><select name="event_action" aria-label="Action" onchange="this.form.submit()"><option value="">All actions</option><?php foreach($eventOptions as $option):?><option value="<?=h($option['action'])?>" <?=$eventAction===$option['action']?'selected':''?>><?=h(nice_status($option['action']))?></option><?php endforeach;?></select></label><button class="btn primary" type="submit">Search</button><a class="btn light small-btn" href="<?=h(url('activity',rs8_activity_params(['ep','event_search','event_action'])).'#rs8-user-action-history')?>">Clear search</a><span class="rs8-filter-count"><?=number_format($eventTotal)?> matching records</span></form>
<div class="table-wrap"><table id="rs8-user-events" class="rs8-list-table" data-rs8-server-paged="yes"><thead><tr><th>When</th><th>User</th><th>Action</th><th>Record</th><th>Details</th></tr></thead><tbody><?php foreach($log as $a):?><tr data-filter-action="<?=h($a['action'])?>"><td class="nowrap"><?=fmt_date($a['created_at'])?></td><td><?=h($a['full_name'])?></td><td><?=h(nice_status($a['action']))?></td><td class="mono"><?=h($a['entity_type'].' #'.$a['entity_id'])?></td><td><?=h($a['details'])?></td></tr><?php endforeach;?><?php if(!$log):?><tr><td colspan="5" class="empty">No activity matches your search.</td></tr><?php endif;?></tbody></table></div>
<?php if($eventPages>1):?><nav class="rs8-ledger-pager" aria-label="User action pages"><span>Page <?=$eventPage?> / <?=$eventPages?></span><?php if($eventPage>1):?><a class="btn secondary" href="<?=h(url('activity',rs8_activity_params(['ep'])+['ep'=>$eventPage-1]).'#rs8-user-action-history')?>">← Previous</a><?php endif;?><?php if($eventPage<$eventPages):?><a class="btn secondary" href="<?=h(url('activity',rs8_activity_params(['ep'])+['ep'=>$eventPage+1]).'#rs8-user-action-history')?>">Next →</a><?php endif;?></nav><?php endif;?></section>
