<?php
declare(strict_types=1);
require_once __DIR__.'/../app/transaction_void_v701.php';
function check707r(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}
function blocked707r(callable $fn,string $message): void {try{$fn();}catch(RuntimeException $e){return;}throw new RuntimeException($message);}
$line=['product_id'=>1,'bin_id'=>2,'qty_change'=>-12000,'stock'=>23006,'reserved'=>0,'latest'=>1474,'verified_source'=>true,'source_requires_count'=>false,'name'=>'Oil 1L','bin_label'=>'OPC / MAIN','later'=>[['id'=>1474,'qty_change'=>-120,'movement_type'=>'void_reversal','source_type'=>'receiving','source_id'=>23,'correction_active'=>0,'claimed'=>0,'independent_void'=>1]]];
$line2=array_replace($line,['product_id'=>2,'qty_change'=>-19560,'stock'=>34628,'name'=>'Oil 800ml']);
$r=rs8_void_reconcile([$line,$line2],['void_mode'=>'reverse']);
check707r($r['results'][0]['target']===11006&&$r['results'][1]['target']===15068,'Receiving #19 example');
check707r($r['results'][0]['actual']===null&&$r['results'][0]['basis']==='existing_verified_transaction','No fabricated physical count');
blocked707r(fn()=>rs8_void_reconcile([$line],['void_recount_all'=>'yes']),'Explicit recount needs actual quantity');
blocked707r(fn()=>rs8_void_reconcile([array_replace($line,['reserved'=>12000])],[]),'Reservations protected');
blocked707r(fn()=>rs8_void_reconcile([array_replace($line,['stock'=>100])],[]),'Negative stock blocked');
$ambiguous=$line;$ambiguous['later'][0]['independent_void']=0;
blocked707r(fn()=>rs8_void_reconcile([$ambiguous,$line2],[]),'Unresolved correction requires count');
$r=rs8_void_reconcile([$ambiguous,$line2],['void_count'=>['p1_b2'=>'11006']]);
check707r($r['results'][0]['basis']==='physical_count'&&$r['results'][1]['actual']===null,'Only flagged line counted');
blocked707r(fn()=>rs8_void_reconcile([$line],['void_count'=>['p1_b2'=>'23006']]),'Supplied contradictory count cannot be ignored');
blocked707r(fn()=>rs8_void_reconcile([$line],['void_mode'=>'record_only','confirm_record_only'=>'yes','void_count'=>['p1_b2'=>'23006'],'void_evidence'=>['p1_b2'=>'1474']]),'Independent reversal cannot justify record-only');
check707r(rs8_void_snapshot_token('receiving',19,[$line])!==rs8_void_snapshot_token('receiving',19,[$ambiguous]),'Independent approval classification binds preview');
echo "PASS: v7.07 receiving example, conditional count, evidence and stock safeguards.\n";
