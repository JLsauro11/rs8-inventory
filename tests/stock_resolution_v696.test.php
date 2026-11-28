<?php
declare(strict_types=1);
// Isolated regression for authorized Fix Stock context + navigation. No database writes.
$allowed=true;$role='admin';$docStatus='requested';
function h(mixed $v): string { return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8'); }
function url(string $page,array $more=[]): string { return 'index.php?'.http_build_query(['page'=>$page]+$more); }
function is_role(string ...$roles): bool {global $role;return in_array($role,$roles,true);}
function in_visible_location(int $id): bool {global $allowed;return $allowed && $id===2;}
function one(string $sql,array $params=[]): ?array {global $docStatus;
    if($params!==[8,984,10])return null;
    return ['id'=>8,'status'=>$docStatus,'location_id'=>2,'dispatched_at'=>null,'dr_voided'=>0,'product_name'=>'RS8 Clutch Spring 1000rpm','source_warehouse'=>'BULACAN_WH1','source_bin'=>'MAIN','source_type'=>'available'];
}
function all(string $sql,array $params=[]): array {
    if($params!==[8])return [];
    return [['product_id'=>984,'bin_id'=>10,'needed'=>80,'on_hand'=>0,'reserved'=>0]];
}
function verify(bool $condition,string $what): void {if(!$condition){fwrite(STDERR,"FAIL: $what\n");exit(1);}}
require __DIR__.'/../app/release_availability_v694.php';
require __DIR__.'/../app/stock_resolution_workflow_v696.php';
$_GET=['product_id'=>'984','resolve_release_id'=>'8','resolve_bin_id'=>'10'];
$ctx=rs8_stock_resolution_v696_context();verify($ctx!==null,'authorized context loaded');
verify((int)$ctx['stock']['shortage']===80,'actual source-bin shortage recognized');
foreach(['inventory'=>'bin','receivings'=>'receiving','adjustments'=>'adjustment'] as $page=>$step){
    $html=rs8_stock_resolution_v696_panel($ctx,$page);
    verify(str_contains($html,'Fix stock for Releasing #8'),"same guide displayed on $page");
    verify(substr_count($html,'aria-current="step"')===1,"exactly one active step on $page");
    verify(str_contains($html,'data-rs8-stock-step="'.$step.'"') ,"active step rendered on $page");
    verify(str_contains($html,'80 PCS short'),"shortage still displayed on $page");
    verify(str_contains($html,'resolve_release_id=8') && str_contains($html,'resolve_bin_id=10') && str_contains($html,'product_id=984'),"deep links retain all context on $page");
    verify(!str_contains($html,'Remove unavailable item'),'no removal action');
}
$html=rs8_stock_resolution_v696_panel($ctx,'inventory');
verify(str_contains(html_entity_decode($html),'page=receivings&product_id=984&resolve_release_id=8&resolve_bin_id=10'),'receiving deep link');
verify(str_contains(html_entity_decode($html),'page=adjustments&product_id=984&resolve_release_id=8&resolve_bin_id=10'),'adjustment deep link');
verify(str_contains($html,'data-open-modal-action="transfer_create"'),'same-page transfer modal action');
$html=rs8_stock_resolution_v696_panel($ctx,'adjustments');
verify(str_contains(html_entity_decode($html),'resolve_action=transfer'),'cross-page transfer deep link');
$allowed=false;$role='warehouse_supervisor';verify(rs8_stock_resolution_v696_context()===null,'unauthorized location has no panel');
$allowed=true;$_GET['resolve_bin_id']='11';verify(rs8_stock_resolution_v696_context()===null,'fabricated source bin refused');
$_GET['resolve_bin_id']='10';$docStatus='dispatched';$ctx=rs8_stock_resolution_v696_context();verify(!$ctx['pending'] && $ctx['stock']===null,'dispatched request read only');
verify(!str_contains(rs8_stock_resolution_v696_panel($ctx,'receivings'),'data-rs8-stock-step="transfer"'),'no transfer guidance for dispatched release');
echo "PASS v6.96: 3-page context, active navigation, stock shortage, permissions, pending-only actions.\n";
