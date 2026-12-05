<?php
declare(strict_types=1);
function expect743(bool $ok,string $msg):void{if(!$ok)throw new RuntimeException($msg);}
function scalar(string $sql,array $args=[]):int{return str_contains($sql,'TABLE_NAME IN')?2:1;}
function require_role(string ...$roles):void{expect743($roles===['admin'],'Admin only');}
function in_visible_location(int $id):bool{return $id===3;}
function assert_location_visible(int $id):void{expect743($id===3,'Location');}
function tx(callable $fn):mixed{return $fn();}
$GLOBALS['line']=['id'=>1368,'product_id'=>1370,'opening_balance_id'=>14,'location_id'=>3,'doc_no'=>'OPEN-000014','document_date'=>null,'batch_document_date'=>null,'good_qty'=>1154,'packaging_qty'=>0,'damaged_qty'=>0];
$GLOBALS['moves']=[['id'=>1,'product_id'=>1370,'source_id'=>14,'source_line_id'=>1368,'location_id'=>3,'type'=>'available','qty_change'=>1154,'document_date'=>null]];
$GLOBALS['writes']=[];$GLOBALS['audits']=[];
function one(string $sql,array $args=[]):?array{return $args===[1368,1370,3]?$GLOBALS['line']:null;}
function all(string $sql,array $args=[]):array{return $GLOBALS['moves'];}
class DateResult743{function rowCount():int{return 1;}}
function q(string $sql,array $args=[]):DateResult743{$GLOBALS['writes'][]=[$sql,$args];return new DateResult743();}
function audit_event(string $action,string $entity,int $id,string $details):void{$GLOBALS['audits'][]=[$action,$entity,$id,$details];}
require __DIR__.'/../app/document_dates_v741.php';
function rejects743(callable $fn):void{try{$fn();}catch(RuntimeException $e){return;}throw new RuntimeException('Expected rejection');}
rejects743(fn()=>rs8_assign_opening_item_date(1370,1368,4,'2026-11-15'));
rejects743(fn()=>rs8_assign_opening_item_date(1371,1368,3,'2026-11-15'));
$GLOBALS['line']['document_date']='2026-11-14';
rejects743(fn()=>rs8_assign_opening_item_date(1370,1368,3,'2026-11-15'));
$GLOBALS['line']['document_date']=null;$GLOBALS['moves'][0]['qty_change']=1144;
rejects743(fn()=>rs8_assign_opening_item_date(1370,1368,3,'2026-11-15'));
expect743(!$GLOBALS['writes'],'No writes for rejected item or mismatch');
$GLOBALS['moves'][0]['qty_change']=1154;
rs8_assign_opening_item_date(1370,1368,3,'2026-11-15');
expect743(count($GLOBALS['writes'])===2,'Only two metadata updates');
expect743($GLOBALS['writes'][0][1]===['2026-11-15',1368],'Specific original count line only');
expect743($GLOBALS['writes'][1][1]===['2026-11-15',14,1368,1370],'Specific item movements only');
expect743(!str_contains(implode(' ',array_column($GLOBALS['writes'],0)),'stock_balances'),'Never update stock quantity');
expect743(count($GLOBALS['audits'])===1,'Audit');
$GLOBALS['line']['good_qty']=0;$GLOBALS['moves']=[];$GLOBALS['writes']=[];
rs8_assign_opening_item_date(1370,1368,3,'2026-11-15');
expect743(count($GLOBALS['writes'])===2,'Zero-count item retains its own date');
echo "PASS: item dates, warehouse scope, exact opening count, zero-count items, no quantity edits.\n";
