<?php
declare(strict_types=1);
function scope_condition(string $col):string{return $col.' IN (3)';}
function scalar(string $sql,array $params=[]):int{return str_contains($sql,'STATISTICS')?1:2;}
function rs8_product_visible_sql(string $alias):string{return $alias.'.deleted_at IS NULL';}
function admin_all_locations():bool{return $GLOBALS['allLocations']??true;}
function warehouse_options():array{return [['id'=>3,'name'=>'OPC']];}
function rs8_filter_window(array $in):array{return ['mode'=>$in['date_mode']??'range','from'=>'2026-11-01','to'=>'2026-11-30','end_exclusive'=>'2026-12-01 00:00:00'];}
function all(string $sql,array $params=[]):array{
    if(str_contains($sql,'SELECT name FROM locations'))return [['name'=>'OPC']];
    return $GLOBALS['candidates']??[];
}
require __DIR__.'/../app/reports_v668.php';
function check757(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);}
function row757(int $id,string $src,int $doc,int $bin,string $type,int $qty):array{
    return ['id'=>$id,'source_type'=>$src,'source_id'=>$doc,'product_id'=>100,'bin_id'=>$bin,'movement_type'=>$type,
        'qty_change'=>$qty,'reference_no'=>'REF-'.$doc,'created_at'=>'2026-11-28 16:00:00'];
}
$rows=[
    row757(1,'receiving',1,7,'receipt',20),row757(2,'receiving',1,7,'void_reversal',-20),
    row757(3,'outbound',1,7,'dispatch',-15),row757(4,'outbound',1,7,'void_reversal',15),
    row757(5,'return',1,7,'return_restock',10),row757(6,'return',1,7,'void_reversal',-10),
    row757(7,'audit',1,7,'audit_adjust',-5),row757(8,'audit',1,7,'void_reversal',5),
    row757(9,'audit',2,7,'audit_adjust',4),row757(10,'audit',2,7,'void_reversal',-4),
    row757(11,'adjustment',1,7,'adjust_short',-6),row757(12,'adjustment',1,7,'void_reversal',6),
    row757(13,'adjustment',2,7,'adjust_over',8),row757(14,'adjustment',2,7,'void_reversal',-8),
    row757(15,'transfer',1,7,'transfer_out',-12),row757(16,'transfer',1,9,'transfer_in',12),
    row757(17,'transfer',1,7,'void_reversal',12),row757(18,'transfer',1,9,'void_reversal',-12),
    row757(19,'return',2,7,'return_damaged',12),row757(20,'return',2,7,'void_reversal',-10), // partial
    row757(21,'adjustment',3,7,'adjust_short',-7), // record-only or missing reversal
    row757(22,'return',3,7,'return_restock',-10),row757(23,'return',3,7,'void_reversal',10), // invalid original sign
    row757(24,'return',4,7,'return_restock',10),row757(25,'return',4,7,'void_reversal',-11),row757(26,'return',4,7,'void_reversal',1), // invalid reversal sign
    row757(27,'return',5,7,'return_restock',10),row757(28,'return',5,7,'void_reversal',-10),row757(29,'return',5,7,'receipt',2), // unexpected original type
    row757(30,'transfer',2,7,'transfer_out',-9),row757(31,'transfer',2,9,'void_reversal',9) // wrong bin
];
$GLOBALS['candidates']=$rows;
$ids=rs8_history_effective_excluded_ids($rows);
check757($ids===range(1,18),'Exact pairs across all six source types; reject partial, wrong direction, wrong bin and unexpected types');
$raw=[];$effective=[];
foreach($rows as $row){$key=$row['product_id'].':'.$row['bin_id'];$raw[$key]=($raw[$key]??0)+$row['qty_change'];$effective[$key]=($effective[$key]??0)+(in_array($row['id'],$ids,true)?0:$row['qty_change']);}
check757($raw===$effective,'All-time quantity invariant per product/bin');
$common=['product_id'=>100,'bin_id'=>7,'source_line_id'=>15,'opening_batch_id'=>14,'opening_location_id'=>3,'location_id'=>3,'deleted_reference'=>'DEL-X'];
$orig=$common+['id'=>101,'source_type'=>'opening_balance','source_id'=>14,'qty_change'=>80,'movement_type'=>'opening_balance','reference_no'=>'OPEN-14','notes'=>''];
$rev=$common+['id'=>102,'source_type'=>'product_delete','source_id'=>100,'qty_change'=>-80,'movement_type'=>'opening_reversal','reference_no'=>'DEL-X','notes'=>'Controlled product removal; reverses opening stock movement #101. Original import/count evidence retained.'];
check757(rs8_history_opening_removal_verified_ids([$orig,$rev])===[101,102],'Exact controlled opening removal');
check757(rs8_history_opening_removal_verified_ids([$orig,array_replace($rev,['notes'=>'Controlled product removal; reverses opening stock movement #999.'])])===[],'Do not guess opening link');
check757(rs8_history_opening_removal_verified_ids([$orig,array_replace($rev,['qty_change'=>-79])])===[],'Reject partial opening removal');
check757(rs8_history_opening_removal_verified_ids([$orig,array_replace($rev,['bin_id'=>8])])===[],'Reject wrong bin opening removal');
check757(rs8_history_opening_removal_verified_ids([$orig,$rev,array_replace($orig,['id'=>103])])===[],'Reject incomplete removal');
$window=rs8_filter_window([]);
$historical=rs8_historical_stock_spec($window,100,$ids);
$bins=rs8_historical_bin_spec($window,100,$ids);
check757(str_contains($historical['sql'],'COALESCE(m.document_date,DATE(m.created_at)) < ?')&&str_contains($bins['sql'],'COALESCE(m.document_date,DATE(m.created_at)) < ?'),'Shared Document Date basis');
check757($historical['params']===['2026-11-01','2026-11-01','2026-11-01','2026-12-01']&&$bins['params']===['2026-12-01'],'Inclusive range with exclusive next calendar day');
check757(str_contains($historical['sql'],'m.id NOT IN ('.implode(',',$ids).')')&&str_contains($bins['sql'],'m.id NOT IN ('.implode(',',$ids).')'),'Same effective stock in summary and bins');
$stock=rs8_export_spec('stocks',['date_mode'=>'range','product_id'=>'100']);
check757($stock['sql']===$historical['sql']&&$stock['params']===$historical['params']&&count($stock['columns'])===13,'Screen and export use the exact same stock query and period columns');
$exportRow=($stock['transform'])(['name'=>'Item','sellable'=>90,'reserved'=>0,'packaging_qty'=>3,'damaged_qty'=>7,'reorder_level'=>0,'is_active'=>1,'period_opening'=>80,'period_incoming'=>30,'period_outgoing'=>10,'period_closing'=>100]);
check757(array_slice($exportRow,-4)===[80,30,10,100],'Period export matches screen');
$GLOBALS['allLocations']=false;
$limited=rs8_historical_stock_spec($window,100,$ids);
check757(count($limited['params'])===5&&str_contains($limited['sql'],'bx.location_id IN (3)'),'Limited users keep scoped product visibility');
$history=rs8_history_from_sql();
foreach(['r.location_id','o.location_id','ro.location_id','ab.location_id','j.location_id','tb.location_id'] as $scope)
    check757(str_contains($history,$scope.' IN (3)'),'Audit event scope '.$scope);
check757(substr_count($history,'UNION ALL')===6,'All six source event projections');
check757(str_contains(rs8_history_effective_candidates_sql(),"hv.operation='stock_void'")&&str_contains(rs8_history_effective_candidates_sql(),"hv.status='approved'"),'Transfer cancellation requires approved void');
echo "PASS: six transaction types, exact pairing, opening removals, dates, scoped historical stock and export parity.\n";
