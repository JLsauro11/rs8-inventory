<?php
declare(strict_types=1);
require_once __DIR__.'/../app/receipt_replacement_v708.php';
function check708r(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}
function blocked708r(callable $fn): void {try{$fn();}catch(RuntimeException $e){return;}throw new RuntimeException('Expected rejection');}
check708r(rs8_replacement_requested('19')===19&&rs8_replacement_requested('')===0,'Replacement ID parsing');
blocked708r(fn()=>rs8_replacement_requested('0'));blocked708r(fn()=>rs8_replacement_requested('1.5'));blocked708r(fn()=>rs8_replacement_requested(['19']));
$GLOBALS['duplicate']=false;
function one(string $sql,array $args=[]): ?array {return $GLOBALS['duplicate']?['id'=>1]:null;}
check708r(rs8_replacement_candidate('receiving',1,'ref','sha',0)===null,'No previous identity permits ordinary upload');
$GLOBALS['duplicate']=true;
blocked708r(fn()=>rs8_replacement_candidate('receiving',1,'ref','sha',0));
// UI regression: one clear primary action immediately after the document summary.
$replacementSource=file_get_contents(__DIR__.'/../app/receipt_replacement_v708.php');
check708r(str_contains($replacementSource,'card rs8-replacement-action'),'Replacement has a dedicated action card');
check708r(str_contains($replacementSource,'btn primary rs8-replacement-btn'),'Replacement is a primary action');
foreach(['receiving'=>'receiving','releasing'=>'outbound'] as $page=>$direction){
    $view=file_get_contents(__DIR__.'/../pages/'.$page.'.php');
    $hook="rs8_replacement_link('".$direction."',";
    $pos=strpos($view,$hook);
    check708r(substr_count($view,$hook)===1&&$pos!==false&&$pos<strpos($view,"upload_slot("),'One replacement action before supporting documents');
}
$style=file_get_contents(__DIR__.'/../assets/layout_spacing_v713.css');
check708r(str_contains($style,'margin-block:20px')&&str_contains($style,'min-height:46px'),'Replacement action spacing and tap target');
echo "PASS: replacement ID, historical identity guard and prominent replacement action.\n";

// Both forms carry the server-verified original ID outside their mode panels.
foreach(['receivings','releasings'] as $page){
    $view=file_get_contents(__DIR__.'/../pages/'.$page.'.php');
    check708r(str_contains($view,'replacement_context_id')&&str_contains($view,'rs8_replacement_warehouse_html')&&str_contains($view,'data-rs8-replacement-mode'),'Dedicated form retains immutable context');
}
