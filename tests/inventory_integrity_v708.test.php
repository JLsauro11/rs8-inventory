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
function all(string $sql,array $args=[]): array {
    if(str_contains($sql,"movement_type<>'void_reversal'"))return [['id'=>10,'product_id'=>1,'bin_id'=>2,'qty_change'=>3,'movement_type'=>'receipt']];
    if(str_contains($sql,'FROM receiving_lines'))return [['product_id'=>1,'bin_id'=>2,'qty_change'=>3,'movement_type'=>'receipt']];
    if(str_contains($sql,"movement_type='void_reversal'"))return $GLOBALS['reversed'];
    throw new RuntimeException('Unexpected fixture query');
}
function docno(string $prefix,int $id): string {return $prefix.'-'.str_pad((string)$id,6,'0',STR_PAD_LEFT);}
$c=['id'=>5,'record_type'=>'receiving','record_id'=>19,'status'=>'approved','operation'=>'stock_void','review_note'=>'Verified'];
$source=['id'=>19,'status'=>'cancelled'];
$GLOBALS['reversed']=[['product_id'=>1,'bin_id'=>2,'qty_change'=>-3,'reference_no'=>'VOID-000005']];
rs8_v708_verify_approved_void($c,$source);
$GLOBALS['reversed'][0]['qty_change']=-6;blocked708(fn()=>rs8_v708_verify_approved_void($c,$source));
$GLOBALS['reversed'][0]['qty_change']=-3;$GLOBALS['reversed'][0]['reference_no']='VOID-000002';blocked708(fn()=>rs8_v708_verify_approved_void($c,$source));
$GLOBALS['reversed'][0]['reference_no']='VOID-000005';$GLOBALS['reversed'][]=$GLOBALS['reversed'][0];blocked708(fn()=>rs8_v708_verify_approved_void($c,$source));
echo "PASS: v7.08 ledger balance, zero-variance audits and exact approved void checks.\n";
