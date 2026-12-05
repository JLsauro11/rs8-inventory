<?php
declare(strict_types=1);
function scope_condition(string $col):string{return $col.' IN (3)';}
function scalar(string $sql,array $params=[]):int{return str_contains($sql,'STATISTICS')?1:2;}
function admin_all_locations():bool{return true;}
function warehouse_options():array{return [['id'=>3,'name'=>'OPC']];}
function rs8_filter_window(array $in):array{return ['mode'=>'all','to'=>'','from'=>'','end_exclusive'=>''];}
$GLOBALS['rows']=[];$GLOBALS['queries']=[];
function all(string $sql,array $params=[]):array{$GLOBALS['queries'][]=$sql;return $GLOBALS['rows'];}
require __DIR__.'/../app/reports_v668.php';
function check755(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
function row755(int $id,string $source,int $doc,int $p,int $bin,string $type,int $qty):array{
 return ['id'=>$id,'source_type'=>$source,'source_id'=>$doc,'product_id'=>$p,'bin_id'=>$bin,'movement_type'=>$type,'qty_change'=>$qty,'reference_no'=>'DOC-'.$doc,'created_at'=>'2026-11-28 16:53:34'];
}
$rows=[
 row755(1,'receiving',19,1554,7,'receipt',12000),row755(2,'receiving',19,1554,7,'void_reversal',-12000),
 row755(3,'receiving',20,1554,7,'receipt',120),row755(4,'receiving',20,1554,7,'void_reversal',-120),
 row755(5,'receiving',21,1554,7,'receipt',1200),row755(6,'receiving',21,1554,7,'void_reversal',-1200),
 row755(7,'outbound',19,1554,7,'dispatch',-50),row755(8,'outbound',19,1554,7,'void_reversal',50),
 row755(9,'receiving',22,1554,7,'receipt',100),row755(10,'receiving',22,1554,7,'void_reversal',-70),
 row755(11,'receiving',19,1554,8,'receipt',20),row755(12,'receiving',19,1555,7,'receipt',40),
 row755(13,'receiving',23,1554,7,'receipt',40),row755(14,'receiving',23,1554,7,'receipt',60),row755(15,'receiving',23,1554,7,'void_reversal',-100),
 row755(16,'receiving',24,1554,7,'void_reversal',-30),row755(17,'receiving',24,1554,7,'receipt',30),
 row755(18,'receiving',25,1554,7,'receipt',50),row755(19,'receiving',25,1554,7,'void_reversal',-50)
];
$rows[]=$rows[count($rows)-1]; // duplicate rows are ambiguous and not excluded
$GLOBALS['rows']=$rows;
$ids=rs8_history_effective_excluded_ids($rows);
check755($ids===[1,2,3,4,5,6,7,8,13,14,15],'Only complete zero-net groups after all original postings');
check755(rs8_history_view([])==='effective'&&rs8_history_view(['history_view'=>'full'])==='full','Default and full');
check755(rs8_history_view(['history_view'=>'effective','movement_type'=>'cancelled'])==='full','Cancellation filter keeps audit visible');
check755(rs8_history_view(['movement_type'=>'void_reversal'])==='full','Reversal filter opens full audit');
$full=rs8_export_spec('ledger',['history_view'=>'full']);
check755(!$GLOBALS['queries'],'Full view has no extra query');
$effective=rs8_export_spec('ledger',['history_view'=>'effective','search'=>'9638']);
check755(count($GLOBALS['queries'])===1,'Single candidate read');
check755(str_contains($GLOBALS['queries'][0],'sb.location_id IN (3)')&&str_contains($GLOBALS['queries'][0],"r.status='cancelled'")&&str_contains($GLOBALS['queries'][0],"o.status='cancelled'"),'Scope and actual cancelled status');
check755(str_contains($effective['sql'],'m.history_is_event=0'),'Exclude only non-stock projections and verified pairs');
check755(str_contains($effective['sql'],'m.id NOT IN (1,2,3,4,5,6,7,8,13,14,15)'),'Rows filtered before pagination');
check755(substr_count($effective['sql'],'prior.id NOT IN (1,2,3,4,5,6,7,8,13,14,15)')>=4,'Balances and numeric search use same exclusion');
check755(!str_contains($full['sql'],'NOT IN (1,2,3')&&!str_contains($full['sql'],'m.history_is_event=0'),'Unchanged full trail');
check755($effective['params']===['9638'],'Search parameter unchanged');
check755($effective['title']==='Corrected Stock History'&&$full['title']==='Full Audit Trail','Export view clearly labelled');
// Example from the reviewed user screenshot, ordered by Document Date.
$deltas=[12000,120,1200,9806,36,-24,-12,-120,-12,-24,-12,-120,-12000,-1200];
$cancelled=[0,1,2,11,12,13];$balance=0;$corrected=[];
foreach($deltas as $i=>$qty){if(in_array($i,$cancelled,true))continue;$balance+=$qty;$corrected[]=$balance;}
check755($corrected===[9806,9842,9818,9806,9686,9674,9650,9638]&&$balance===array_sum($deltas),'Corrected example and equal all-time ending balance');
echo "PASS: corrected view, exact matched groups, chronological guard, scope, query consistency and example balance.\n";
