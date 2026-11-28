<?php
declare(strict_types=1);
require_once __DIR__.'/../app/transaction_void_v701.php';
require_once __DIR__.'/../app/inventory_integrity_v708.php';
function check708(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}
function blocked708(callable $fn): void {try{$fn();}catch(RuntimeException $e){return;}throw new RuntimeException('Expected rejection');}
function scalar(string $sql,array $args=[]): int {return $GLOBALS['ledger_total'];}
function bin_label(int $id): string {return 'Bin #'.$id;}
$GLOBALS['ledger_total']=1083;rs8_v708_assert_balance(1,2,1083);
blocked708(fn()=>rs8_v708_assert_balance(1,2,1084));
$GLOBALS['ledger_total']=-1;blocked708(fn()=>rs8_v708_assert_balance(1,2,-1));
$line=['verified_source'=>true,'source_requires_count'=>false,'later'=>[['movement_type'=>'void_reversal','independent_void'=>1]],'later_audits'=>[]];
check708(!rs8_void_line_requires_count($line),'Separate void can use existing verification');
$line['later_audits']=[['id'=>3,'counted_qty'=>1083]];
check708(rs8_void_line_requires_count($line),'Zero variance audit must require recount');
check708(rs8_void_has_conflicts([$line]),'Audit detected without stock movement');
echo "PASS: v7.08 ledger balance and zero-variance audits.\n";
