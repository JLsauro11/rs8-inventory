<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/adjustments.php';
function ck(bool $ok,string $message): void {if(!$ok)throw new RuntimeException('FAIL: '.$message);echo 'PASS: '.$message.PHP_EOL;}
function reject(callable $fn,string $message): void {try{$fn();}catch(RuntimeException $e){ck(true,$message);return;}throw new RuntimeException('FAIL: '.$message);}
function require_role(string ...$roles): void {if(!in_array($GLOBALS['role'],$roles,true))throw new RuntimeException('Access denied');}
function u_id(): int {return 9;}
function assert_location_visible(int $id): void {if($id!==7)throw new RuntimeException('Scope denied');}
function rs8_block_pending_cancellation(string $type,int $id): void {if($GLOBALS['cancel'])throw new RuntimeException('Pending cancellation');}
function assert_active_product(int $id): array {return ['id'=>$id];}
function assert_bin(int $id): array {return ['id'=>$id,'location_id'=>7,'type'=>'available'];}
function rs8_v718_require_evidence(string $type,int $id,string $message): void {if(!$GLOBALS['evidence'])throw new RuntimeException($message);}
function rs8_v718_require_snapshot(string $type,array $row,int $bin,int $product): void {if(!$GLOBALS['fresh'])throw new RuntimeException('Stale snapshot');}
function lock_stock(int $p,int $b): int {return $GLOBALS['qty'];}
function one(string $sql,array $params=[]): ?array {
    if(str_contains($sql,'SELECT * FROM inventory_adjustments'))return $GLOBALS['row'];
    if(str_contains($sql,'FROM stock_movements')&&$GLOBALS['movement'])return ['id'=>1];
    if(str_contains($sql,'FROM audits')&&$GLOBALS['audit'])return ['id'=>1];
    return null;
}
function q(string $sql,array $params=[]): void {
    if(str_contains($sql,"SET status='posted'")){
        $GLOBALS['row']['status']='posted';
        $GLOBALS['reviewer']=$params[0];
    }
}
function move_stock(int $product,int $bin,int $delta,string $type,string $source,int $id,?int $lineId,string $ref,string $note): void {
    if($GLOBALS['qty']+$delta<$GLOBALS['reserved'])throw new RuntimeException('Reserved stock');
    $GLOBALS['qty']+=$delta;$GLOBALS['movement']=true;$GLOBALS['moves'][]=[$delta,$type,$ref,$note];
}
function audit_event(string $action,string $type,int $id,string $details): void {$GLOBALS['events'][]=$details;}
function fixture(string $status='draft',int $creator=9,int $actual=12): void {
    $GLOBALS['row']=['id'=>42,'status'=>$status,'created_by'=>$creator,'location_id'=>7,'bin_id'=>2,'product_id'=>100,'system_qty'=>20,'actual_qty'=>$actual,'adjustment_type'=>$actual>20?'over':'short','qty_change'=>$actual-20,'doc_no'=>'ADJ-000042','reason'=>'Verified count','document_number'=>'IA-42'];
    $GLOBALS['role']='admin';$GLOBALS['qty']=20;$GLOBALS['reserved']=0;$GLOBALS['moves']=[];$GLOBALS['events']=[];$GLOBALS['movement']=false;$GLOBALS['evidence']=true;$GLOBALS['fresh']=true;$GLOBALS['cancel']=false;$GLOBALS['audit']=false;
}
fixture();rs8_adjustment_approve_locked(42,'',true);
ck($GLOBALS['row']['status']==='posted'&&$GLOBALS['qty']===12&&$GLOBALS['reviewer']===9,'Admin direct posts own verified Draft');
ck(count($GLOBALS['moves'])===1&&$GLOBALS['moves'][0][0]===-8&&$GLOBALS['moves'][0][1]==='adjust_short','Short movement exactly once');
ck(str_contains($GLOBALS['events'][0],'Admin direct posting'),'Audit identifies direct posting');
reject(fn()=>rs8_adjustment_approve_locked(42,'',true),'Already posted cannot be posted again');
fixture('draft',9,25);rs8_adjustment_approve_locked(42,'',true);
ck($GLOBALS['qty']===25&&$GLOBALS['moves'][0][1]==='adjust_over','Over movement adds stock');
foreach(['warehouse_supervisor','admin_officer','viewer'] as $role){
    fixture();$GLOBALS['role']=$role;reject(fn()=>rs8_adjustment_approve_locked(42,'',true),'Reject direct post by '.$role);
    ck(!$GLOBALS['moves'],'No unauthorized movement');
}
fixture('pending_approval');reject(fn()=>rs8_adjustment_approve_locked(42,'',true),'Pending cannot bypass independent approval');
reject(fn()=>rs8_adjustment_approve_locked(42,''),'Independent self-approval still blocked');
fixture('pending_approval',8);$GLOBALS['role']='warehouse_supervisor';reject(fn()=>rs8_adjustment_approve_locked(42,'Reviewed'),'Supervisor cannot approve adjustments');$GLOBALS['role']='admin';rs8_adjustment_approve_locked(42,'Reviewed');
ck($GLOBALS['row']['status']==='posted'&&str_contains($GLOBALS['events'][0],'independently approved'),'Admin independently approves Supervisor submission');
fixture();$GLOBALS['evidence']=false;rs8_adjustment_approve_locked(42,'',true);ck($GLOBALS['row']['status']==='posted','Evidence no longer required');
foreach(['fresh'=>false,'cancel'=>true,'audit'=>true,'movement'=>true,'reserved'=>15,'qty'=>19] as $key=>$value){
    fixture();$GLOBALS[$key]=$value;reject(fn()=>rs8_adjustment_approve_locked(42,'',true),'Reject unsafe direct post: '.$key);
    ck(!$GLOBALS['moves']&&$GLOBALS['row']['status']==='draft','No movement or status change on failed validation');
}
echo "All direct posting fixture tests passed.\n";
