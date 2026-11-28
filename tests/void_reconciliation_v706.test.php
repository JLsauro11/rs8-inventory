<?php
declare(strict_types=1);
require_once __DIR__.'/../app/transaction_void_v701.php';
function check706(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}
function blocked706(callable $fn,string $message): void {try{$fn();}catch(RuntimeException $e){return;}throw new RuntimeException($message);}
function correction706(int $id,int $qty,string $type='void_reversal',int $active=0,int $claimed=0): array {
    return ['id'=>$id,'qty_change'=>$qty,'movement_type'=>$type,'source_type'=>$type==='void_reversal'?'receiving':'adjustment','source_id'=>2,'correction_active'=>$active,'claimed'=>$claimed];
}
function line706(array $later=[],int $stock=23006,int $delta=-1200,int $reserved=0,int $pid=1): array {
    return ['product_id'=>$pid,'bin_id'=>2,'qty_change'=>$delta,'stock'=>$stock,'reserved'=>$reserved,'latest'=>1474,'later'=>$later,'name'=>'Oil','bin_label'=>'OPC / MAIN'];
}
$line=line706([correction706(1474,-120)]);
$r=rs8_void_reconcile([$line],['void_mode'=>'reverse','void_count'=>['p1_b2'=>'21806']]);
check706($r['results'][0]['target']===21806,'Different document reversal must be allowed with verified projected balance.');
blocked706(fn()=>rs8_void_reconcile([$line],['void_mode'=>'reverse','void_count'=>['p1_b2'=>'23006']]),'Do not deduct twice.');
blocked706(fn()=>rs8_void_reconcile([$line],[]),'Missing physical count must block a conflict.');
blocked706(fn()=>rs8_void_reconcile([$line],['void_mode'=>'record_only','confirm_record_only'=>'yes','void_count'=>['p1_b2'=>'23006'],'void_evidence'=>['p1_b2'=>'1474']]),'Another document reversal is not record-only evidence.');
$corrected=line706([correction706(1475,-700,'adjust_short',1),correction706(1476,-500,'adjust_short',1)]);
$record=rs8_void_reconcile([$corrected],['void_mode'=>'record_only','confirm_record_only'=>'yes','void_count'=>['p1_b2'=>'23006'],'void_evidence'=>['p1_b2'=>'1475, 1476']]);
check706($record['results'][0]['target']===23006&&$record['mode']==='record_only'&&$record['results'][0]['evidence']===[1475,1476],'Exact independent corrections support unchanged stock.');
blocked706(fn()=>rs8_void_reconcile([$corrected],['void_mode'=>'record_only','void_count'=>['p1_b2'=>'23006'],'void_evidence'=>['p1_b2'=>'1475,1476']]),'Record-only needs explicit confirmation.');
blocked706(fn()=>rs8_void_reconcile([$corrected],['void_mode'=>'record_only','confirm_record_only'=>'yes','void_count'=>['p1_b2'=>'23006'],'void_evidence'=>['p1_b2'=>'1475']]),'Partial evidence must fail.');
blocked706(fn()=>rs8_void_reconcile([line706([correction706(1475,-1200,'adjust_short',1,1)])],['void_mode'=>'record_only','confirm_record_only'=>'yes','void_count'=>['p1_b2'=>'23006'],'void_evidence'=>['p1_b2'=>'1475']]),'Previously claimed evidence must fail.');
check706(count(rs8_void_reconcile([$line,line706([],5000,-100,0,3)],['void_mode'=>'reverse','void_count'=>['p1_b2'=>'21806']])['results'])===2,'Only affected unresolved lines require a recount.');
blocked706(fn()=>rs8_void_reconcile([line706([],100,-120)],[]),'Negative stock must fail.');
blocked706(fn()=>rs8_void_reconcile([line706([],150,-120,40)],[]),'Reserved stock must be protected.');
check706(rs8_void_reconcile([line706([],1000,-120)],[])['results'][0]['target']===880,'No conflict preserves standard reversal.');
check706(rs8_void_snapshot_token('receiving',21,[$line])!==rs8_void_snapshot_token('receiving',21,[line706([correction706(1474,-120)],23007)]),'Stock change invalidates preview.');
check706(rs8_void_snapshot_token('receiving',21,[$line])!==rs8_void_snapshot_token('receiving',22,[$line]),'Preview must bind the original document.');
check706(rs8_void_record_only(['status'=>'approved','review_note'=>rs8_void_resolution_note('record_only','Verified')]),'Record-only history label.');
echo "PASS: different-document void, exact record-only evidence, physical count, stale preview, duplicate evidence and stock protections.\n";
