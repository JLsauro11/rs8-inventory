<?php
declare(strict_types=1);
function check742(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);}
$GLOBALS['batches']=[['id'=>12,'doc_no'=>'OPEN-000012','location_id'=>3,'document_date'=>null],['id'=>13,'doc_no'=>'OPEN-000013','location_id'=>3,'document_date'=>null]];
$GLOBALS['writes']=[];$GLOBALS['audit']=[];$GLOBALS['conflict']=0;
function scalar(string $sql,array $args=[]):int{
    if(str_contains($sql,'INFORMATION_SCHEMA'))return str_contains($sql,'STATISTICS')?1:2;
    return $GLOBALS['conflict'];
}
function require_role(string ...$roles):void{check742($roles===['admin'],'Admin only');}
function in_visible_location(int $id):bool{return $id===3;}
function assert_location_visible(int $id):void{check742($id===3,'Warehouse scope');}
function valid_id(mixed $value):int{if(!ctype_digit((string)$value)||(int)$value<1)throw new RuntimeException('Invalid ID');return (int)$value;}
function tx(callable $fn):mixed{return $fn();}
function all(string $sql,array $args=[]):array{return array_values(array_filter($GLOBALS['batches'],fn($b)=>in_array($b['id'],$args,true)));}
class Result742{function __construct(private int $count){}function rowCount():int{return $this->count;}}
function q(string $sql,array $args=[]):Result742{$GLOBALS['writes'][]=[$sql,$args];return new Result742(count($args)-1);}
function audit_event(string $action,string $entity,int $id,string $details):void{$GLOBALS['audit'][]=[$action,$entity,$id,$details];}
require __DIR__.'/../app/document_dates_v741.php';
function rejects742(callable $fn):void{try{$fn();}catch(RuntimeException $e){return;}throw new RuntimeException('Expected rejection');}
rejects742(fn()=>rs8_assign_existing_opening_dates([12],2,'2026-11-30','count'));
rejects742(fn()=>rs8_assign_existing_opening_dates([12],3,'2026-02-30','count'));
rejects742(fn()=>rs8_assign_existing_opening_dates([99],3,'2026-11-30','count'));
$GLOBALS['batches'][1]['location_id']=4;
rejects742(fn()=>rs8_assign_existing_opening_dates([12,13],3,'2026-11-30','count'));
$GLOBALS['batches'][1]['location_id']=3;$GLOBALS['batches'][1]['document_date']='2026-11-29';
rejects742(fn()=>rs8_assign_existing_opening_dates([12,13],3,'2026-11-30','count'));
$GLOBALS['batches'][1]['document_date']=null;$GLOBALS['conflict']=1;
rejects742(fn()=>rs8_assign_existing_opening_dates([12,13],3,'2026-11-30','count'));
check742(count($GLOBALS['writes'])===0,'Rejected requests cannot write');
$GLOBALS['conflict']=0;
check742(rs8_assign_existing_opening_dates([12,13,12],3,'2026-11-30','signed count sheet')===2,'Assign both selected batches');
check742(count($GLOBALS['writes'])===2,'Only two date metadata updates');
check742(str_contains($GLOBALS['writes'][0][0],'UPDATE opening_balances SET document_date=?'),'Opening document update');
check742(str_contains($GLOBALS['writes'][1][0],"source_type='opening_balance' AND movement_type='opening_balance'"),'Only original opening movements');
check742(!str_contains(implode(' ',array_column($GLOBALS['writes'],0)),'stock_balances'),'Never update physical balances');
check742(count($GLOBALS['audit'])===2,'Audit each batch');
echo "PASS: existing beginning balance metadata assignment, scope, conflict and overwrite protection.\n";
