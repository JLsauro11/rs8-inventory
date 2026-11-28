<?php
declare(strict_types=1);
require __DIR__.'/../app/transaction_void_v701.php';
function check(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}
function row(int $p,int $b,int $q,string $t): array{return ['product_id'=>$p,'bin_id'=>$b,'qty_change'=>$q,'movement_type'=>$t];}
function blocked(callable $fn): void {try{$fn();}catch(RuntimeException $e){return;}throw new RuntimeException('Unsafe movement was accepted');}
check(rs8_void_group_movements('receiving',[row(1,2,5,'receipt'),row(1,2,4,'receipt')])===[['product_id'=>1,'bin_id'=>2,'qty_change'=>-9]],'Receipt removes exact originally posted amount.');
check(rs8_void_group_movements('outbound',[row(1,2,-8,'dispatch'),row(1,2,-3,'transfer_out'),row(1,3,3,'transfer_in')])===[['product_id'=>1,'bin_id'=>2,'qty_change'=>11],['product_id'=>1,'bin_id'=>3,'qty_change'=>-3]],'Release reverses dispatch and quality transfer.');
check(rs8_void_group_movements('transfer',[row(4,5,-10,'transfer_out'),row(4,6,10,'transfer_in')])===[['product_id'=>4,'bin_id'=>5,'qty_change'=>10],['product_id'=>4,'bin_id'=>6,'qty_change'=>-10]],'Transfer reverses both ends.');
check(rs8_void_group_movements('return',[row(4,6,10,'return_packaging')])[0]['qty_change']===-10,'Return stock reversed.');
check(rs8_void_group_movements('audit',[row(1,2,-7,'audit_adjust')])[0]['qty_change']===7,'Negative audit adjustment restored.');
check(rs8_void_group_movements('adjustment',[row(1,2,7,'adjust_over')])[0]['qty_change']===-7,'Positive adjustment reversed.');
check(rs8_void_group_movements('audit',[])===[],'Zero-variance audit has no reversal.');
blocked(fn()=>rs8_void_group_movements('receiving',[row(1,2,5,'void_reversal')]));
blocked(fn()=>rs8_void_group_movements('outbound',[row(1,2,5,'dispatch')]));
blocked(fn()=>rs8_void_group_movements('return',[row(1,0,5,'return_restock')]));
echo "PASS: reversal aggregation and unsafe movement safeguards.\n";
