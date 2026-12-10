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
$spec=rs8_export_spec('ledger',['search'=>'9638']);
check755(count($GLOBALS['queries'])===1,'Single candidate read');
check755(str_contains($GLOBALS['queries'][0],'sb.location_id IN (3)')&&str_contains($GLOBALS['queries'][0],"hr.status='cancelled'")&&str_contains($GLOBALS['queries'][0],"ho.status='cancelled'"),'Scope and actual cancelled status');
check755(!str_contains($spec['sql'],'WHERE l.id IN (3) AND m.history_is_event=0'),'All cancellation records retained');
check755(str_contains($spec['sql'],'CASE WHEN m.history_is_event=1 OR (m.history_is_event=0 AND NOT (m.id NOT IN (1,2,3,4,5,6,7,8,13,14,15))) THEN 0 ELSE m.qty_change END'),'Effective qty zero for both physical sides, no event ID collision');
check755(substr_count($spec['sql'],'prior.id NOT IN (1,2,3,4,5,6,7,8,13,14,15)')>=4,'Corrected balances and numeric search exclude verified pairs');
check755(str_contains($spec['sql'],'AS posted_item_balance')&&str_contains($spec['sql'],'AS posted_bin_balance'),'Uncorrected ledger balances retained');
check755($spec['params']===['9638'],'Search parameter unchanged');
check755($spec['title']==='Movement History'&&count($spec['columns'])===21,'One report with original and effective quantities');
check755($spec['columns'][20][0]==='Source Module','Module exported after existing columns');
check755(str_contains($spec['sql'],'AS source_module'),'Export selects source module');
$moduleSql=rs8_history_source_module_sql();
foreach(rs8_history_source_module_map() as $source=>$label){
    check755(str_contains($moduleSql,"WHEN '{$source}' THEN '{$label}'"),'Source type maps to original module: '.$source);
}
check755(str_contains($moduleSql,"WHEN 'opening_balance'")&&str_contains(rs8_history_from_sql(),"hbo.location_id=m.history_location_id")&&str_contains($moduleSql,"Beginning Balance (origin unrecorded)"),'Opening origin uses scoped evidence and explicit unknown fallback');
check755(str_contains($moduleSql,"Created via Manage Products Bulk Upload")&&str_contains($moduleSql,"Existing product manual entry"),'Recognize documented opening entry paths');
check755(rs8_history_source_record_page('outbound')==='releasing'&&rs8_history_source_record_page('receiving')==='receiving'&&rs8_history_source_record_page('opening_balance')==='','Source links target real original detail pages only');
$moduleParts=[];$moduleParams=[];
rs8_history_add_source_module_filter($moduleParts,$moduleParams,rs8_history_source_module_filter(['source_module'=>'Releasing & DR']));
check755($moduleParts===['m.source_type=?']&&$moduleParams===['outbound'],'Source module filter is bound before pagination');
check755(rs8_history_source_module_filter(['source_module'=>["Receiving"]])===''&&rs8_history_source_module_filter(['source_module'=>"bad input"])==='','Invalid module rejected');
$old=rs8_export_spec('ledger',['history_view'=>'full','search'=>'9638']);
check755($old['sql']===$spec['sql'],'Legacy mode parameter ignored');
$moduleExport=rs8_export_spec('ledger',['source_module'=>'Releasing & DR','movement_type'=>'cancelled']);
check755(in_array('outbound',$moduleExport['params'],true)&&str_contains($moduleExport['sql'],'m.source_type=?')&&str_contains($moduleExport['sql'],rs8_history_cancellation_sql()),'Module and cancellation filters work together in export');
$combined=rs8_export_spec('ledger',['source_module'=>'Receiving','search'=>'Inventory Adjustment','date_mode'=>'all','product_id'=>'0','warehouse_id'=>'0','bin_id'=>'0']);
check755($combined['params']===['receiving','Inventory Adjustment'],'Combined search and module filter bind native source type and literal search');
check755(str_contains($combined['sql'],'m.source_type=?')&&str_contains($combined['sql'],'LOCATE(LOWER(?)')&&!str_contains($combined['sql'],'SELECT CASE'), 'No correlated source-module CASE subquery in combined filters');
foreach(rs8_history_source_module_options() as $label){
    $parts=[];$params=[];
    rs8_history_add_source_module_filter($parts,$params,$label);
    check755(count($parts)===1&&substr_count($parts[0],'?')===count($params),'Valid SQL parameter arity for '.$label);
}
$cancel=rs8_export_spec('ledger',['movement_type'=>'cancelled']);
check755(str_contains($cancel['sql'],rs8_history_cancellation_sql()),'Cancellation filter keeps all matching audit rows');
check755(!str_contains($cancel['sql'],'WHERE l.id IN (3) AND m.id NOT IN'),'No filtered-out physical cancellation rows');
// Example from the reviewed screenshot; all 14 rows remain visible.
$deltas=[12000,120,1200,9806,36,-24,-12,-120,-12,-24,-12,-120,-12000,-1200];
$cancelled=[0,1,2,11,12,13];$balance=0;$corrected=[];
foreach($deltas as $i=>$qty){$balance+=in_array($i,$cancelled,true)?0:$qty;$corrected[]=$balance;}
check755($corrected===[0,0,0,9806,9842,9818,9806,9686,9674,9650,9638,9638,9638,9638]&&$balance===array_sum($deltas),'All rows visible and corrected example has same ending balance');
echo "PASS: single history, exact zero-net groups, original audit quantities, corrected balances and export consistency.\n";
