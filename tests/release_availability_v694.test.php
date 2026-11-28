<?php
declare(strict_types=1);
/** Regression v6.95: stock preview retained; delete-on-shortage permanently retired. */
require_once dirname(__DIR__).'/app/release_availability_v694.php';
$lines=[
 ['id'=>21,'product_id'=>100,'bin_id'=>7,'qty_requested'=>33,'name'=>'RS8 Pulley A'],
 ['id'=>22,'product_id'=>101,'bin_id'=>7,'qty_requested'=>12,'name'=>'RS8 Pulley B'],
 ['id'=>23,'product_id'=>101,'bin_id'=>7,'qty_requested'=>12,'name'=>'RS8 Pulley B'],
];
$physical=['100|7'=>0,'101|7'=>30];
$reserved=['100|7'=>0,'101|7'=>10];
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException('FAIL '.$label);echo "PASS: $label\n";}
function all(string $sql,array $args=[]):array{
    global $lines,$physical,$reserved;
    if(!str_contains($sql,'SELECT grouped.product_id'))throw new RuntimeException('Unexpected read '.$sql);
    $groups=[];
    foreach($lines as $line){$key=rs8_release_stock_key($line['product_id'],$line['bin_id']);$groups[$key]=($groups[$key]??0)+$line['qty_requested'];}
    $out=[];
    foreach($groups as $key=>$qty){[$pid,$bid]=array_map('intval',explode('|',$key));$out[]=['product_id'=>$pid,'bin_id'=>$bid,'needed'=>$qty,'on_hand'=>$physical[$key]??0,'reserved'=>$reserved[$key]??0];}
    return $out;
}
function h(string $v):string{return htmlspecialchars($v,ENT_QUOTES,'UTF-8');}
function url(string $page,array $params=[]):string{return 'index.php?'.http_build_query(['page'=>$page]+$params);}
check(rs8_release_stock_result(80,100,40)['shortage']===20,'Available PCS subtracts reservations');
check(rs8_release_stock_result(80,100,40)['available']===60,'Physical 100 minus reserved 40');
check(rs8_release_stock_result(20,0,0)['state']==='none','Zero stock is unavailable');
check(rs8_release_stock_result(20,40,5)['remaining']===15,'Net remaining PCS is correct');
check(rs8_release_stock_result(20,5,10)['available']===0,'Negative free stock displayed as zero');
$preview=rs8_release_stock_preview(8);
check($preview['100|7']['shortage']===33 && $preview['100|7']['state']==='none','Zero-stock line requires 33 PCS');
check($preview['101|7']['needed']===24 && $preview['101|7']['available']===20,'Two product/bin lines aggregate 24 with 20 available');
check($preview['101|7']['shortage']===4,'Combined shortage is 4 PCS');
check(str_contains(rs8_release_stock_cells_html($lines[0],$preview),'No available stock'),'Read-only cell marks no stock');
$action=rs8_release_resolve_button_html(8,$lines[0],$preview,true);
check(str_contains($action,'Fix stock'),'Shortage provides Fix stock navigation');
check(str_contains($action,'product_id=100'),'Fix stock targets exact item');
check(str_contains($action,'resolve_release_id=8'),'Fix stock retains pending release context');
check(str_contains($action,'resolve_bin_id=7'),'Fix stock targets exact source bin');
check(str_contains($action,'33 PCS'),'Action shows specific shortage');
check(!str_contains($action,'<form')&&!str_contains($action,'Remove unavailable'),'No delete form or remove button');
check(str_contains(rs8_release_resolve_button_html(8,$lines[0],$preview,false),'Ask the assigned'),'Non-manager sees guidance');
$physical['100|7']=34;$preview=rs8_release_stock_preview(8);
check($preview['100|7']['shortage']===0,'Stock correction makes line ready');
check(!str_contains(rs8_release_resolve_button_html(8,$lines[0],$preview,true),'Fix stock'),'Ready line has no fix action');
check(!rs8_release_pending_editable(['status'=>'dispatched','dispatched_at'=>'2026-11-17 09:00:00']),'Dispatched release is not pending');
check(!rs8_release_pending_editable(['status'=>'approved','dispatched_at'=>null]),'Reserved request is not editable');
check(!rs8_release_pending_editable(['status'=>'requested','dr_voided'=>1]),'Voided request not pending');
check(rs8_release_pending_editable(['status'=>'requested','dr_voided'=>0,'dispatched_at'=>null]),'Unposted request is pending');
$mod=file_get_contents(dirname(__DIR__).'/app/release_availability_v694.php');
$actions=file_get_contents(dirname(__DIR__).'/app/actions.php');
$scope=file_get_contents(dirname(__DIR__).'/app/scope.php');
$page=file_get_contents(dirname(__DIR__).'/pages/releasing.php');
check(!str_contains($mod,'DELETE FROM outbound_lines'),'Stock shortage cannot delete any line in module');
check(!str_contains($actions,"'outbound_remove_unavailable'=>"),'Legacy delete POST is not registered');
check(!str_contains($scope,"'outbound_remove_unavailable'=>"),'Legacy delete is not scope-routed');
check(!str_contains($page,'rs8_release_remove_button_html'),'No old remove action in either release type');
check(substr_count($page,'rs8_release_resolve_button_html')===2,'Both prechecked and legacy use fix-stock action');
check(!str_contains($page,'Remove the unavailable items'),'No misleading removal advice');
check(!is_file(dirname(__DIR__).'/assets/release_availability_v694.js'),'Delete confirmation script retired');
check(substr_count($page,'$releaseShortGroups>0?\'disabled')>=1,'Shortage blocks legacy approval');
echo "PASS v6.95: live group stock, non-destructive fix-stock route, and no legacy deletion.\n";
