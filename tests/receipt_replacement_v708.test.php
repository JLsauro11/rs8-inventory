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
echo "PASS: replacement ID and historical identity guard.\n";
