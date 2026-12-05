<?php
declare(strict_types=1);
function scope_condition(string $column):string{return $column.' IN (3)';}
$GLOBALS['queries']=[];
$GLOBALS['movements']=[];
function all(string $sql,array $params=[]):array{
    $GLOBALS['queries'][]=[$sql,$params];
    return $GLOBALS['movements'];
}
require __DIR__.'/../app/report_ledger_v672.php';
function expect753(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);}
function m753(int $id,string $source,int $doc,int $product,int $bin,string $type,int $qty,string $ref,string $date):array{
    return ['id'=>$id,'source_type'=>$source,'source_id'=>$doc,'product_id'=>$product,'bin_id'=>$bin,'movement_type'=>$type,'qty_change'=>$qty,'reference_no'=>$ref,'created_at'=>$date];
}
$original=m753(1438,'receiving',19,1554,7,'receipt',12000,'IR-000019','2026-11-23 14:22:09');
$reversal=m753(1479,'receiving',19,1554,7,'void_reversal',-12000,'VOID-000005','2026-11-28 16:53:34');
$rows=[$original,$reversal,m753(2,'receiving',19,1555,7,'receipt',19560,'IR-000019','2026-11-23 14:22:09'),m753(3,'receiving',19,1555,7,'void_reversal',-19560,'VOID-000005','2026-11-28 16:53:34'),
    m753(4,'outbound',19,1554,7,'dispatch',-50,'DR-19','2026-11-23 15:00:00'),m753(5,'outbound',19,1554,7,'void_reversal',50,'VOID-000006','2026-11-28 17:00:00'),
    m753(6,'receiving',19,1554,8,'receipt',30,'IR-000019','2026-11-23 14:22:09'),
    m753(7,'receiving',20,1554,7,'receipt',40,'IR-000020','2026-11-24 09:00:00'),m753(8,'receiving',20,1554,7,'receipt',60,'IR-000020','2026-11-24 09:00:01'),m753(9,'receiving',20,1554,7,'void_reversal',-100,'VOID-000007','2026-11-29 09:00:00'),
    m753(10,'receiving',21,1554,7,'receipt',100,'IR-000021','2026-11-24 09:00:00'),m753(11,'receiving',21,1554,7,'void_reversal',-70,'VOID-000008','2026-11-29 09:00:00')];
$summary=rs8_history_build_void_summaries($rows);
$a=$summary['receiving:19:1554:7'];
expect753($a['fully_reversed']&&$a['original_qty']===12000&&$a['reversal_qty']===-12000&&$a['net_qty']===0,'Actual IF004869 group');
expect753($a['reversals']===[['reference'=>'VOID-000005','posted_at'=>'2026-11-28 16:53:34']],'Actual reversal reference and timestamp');
expect753($summary['receiving:19:1555:7']['reversal_qty']===-19560,'Different product separate');
expect753($summary['outbound:19:1554:7']['net_qty']===0&&$summary['outbound:19:1554:7']['reversal_qty']===50,'Releasing direction, no source ID collision');
expect753(!$summary['receiving:19:1554:8']['fully_reversed']&&$summary['receiving:19:1554:8']['reversal_count']===0,'Different bin / no direct reversal');
expect753($summary['receiving:20:1554:7']['original_count']===2&&$summary['receiving:20:1554:7']['net_qty']===0,'Multiple original rows aggregate only once');
expect753(!$summary['receiving:21:1554:7']['fully_reversed']&&$summary['receiving:21:1554:7']['net_qty']===30,'Partial reversal is not zero');
$cancelled=$original+['source_status'=>'cancelled','history_is_event'=>0];
expect753(rs8_history_cancelled_original_key($cancelled)==='receiving:19:1554:7','Cancelled original eligible');
expect753(rs8_history_cancelled_original_key($reversal+['source_status'=>'cancelled'])==='','Reversal row not annotated again');
expect753(rs8_history_cancelled_original_key($original+['source_status'=>'document_void'])==='','Document-only void not considered physical');
expect753(rs8_history_cancelled_original_key($original+['source_status'=>'cancelled','history_is_event'=>1])==='','Audit projection not physical');
expect753(rs8_history_void_summaries([$original])===[]&&count($GLOBALS['queries'])===0,'No extra query without eligible rows');
$GLOBALS['movements']=[$original,$reversal];
$result=rs8_history_void_summaries([$cancelled,$cancelled]);
expect753(count($GLOBALS['queries'])===1,'Single query per page');
expect753($GLOBALS['queries'][0][1]===['receiving',19,1554,7],'Exact deduplicated, bound group tuple');
expect753(str_contains($GLOBALS['queries'][0][0],'sb.location_id IN (3)'),'Warehouse scoped');
expect753($result['receiving:19:1554:7']['net_qty']===0,'Query result mapped');
expect753(rs8_history_signed_qty(-12000)==='-12,000'&&rs8_history_signed_qty(50)==='+50'&&rs8_history_signed_qty(0)==='0','Signed quantities');
echo "PASS: actual linked reversal, independent source/product/bin groups, partial and missing reversal, multi-line groups, one scoped query.\n";
