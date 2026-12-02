<?php
declare(strict_types=1);
require_once __DIR__.'/../app/unposted_cancellation_v714.php';
function check714(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}
function blocked714(callable $fn): void {try{$fn();}catch(RuntimeException $e){return;}throw new LogicException('Expected cancellation rejection');}
$GLOBALS['role']='warehouse_supervisor';$GLOBALS['assigned']=[1];$GLOBALS['movements']=0;
function is_role(string ...$roles): bool {return in_array($GLOBALS['role'],$roles,true);}
function assigned_location_ids(): array {return $GLOBALS['assigned'];}
function assert_location_visible(int $id): void {if(!in_array($id,$GLOBALS['assigned'],true))throw new RuntimeException('Warehouse not assigned');}
function scalar(string $sql,array $args=[]): int {check714($sql==='SELECT COUNT(*) FROM stock_movements WHERE source_type=? AND source_id=?'&&$args[1]===7,'Correct ledger source');return $GLOBALS['movements'];}
$r=['id'=>7,'location_id'=>1,'status'=>'counted','posted_at'=>null,'posted_by'=>null];
$o=['id'=>7,'location_id'=>1,'status'=>'requested','dispatched_at'=>null,'dispatched_by'=>null,'delivered_at'=>null,'dr_voided'=>0,'fulfillment_ref'=>null];
foreach(['expected','counted','posted','cancelled'] as $status){$x=array_replace($r,['status'=>$status]);check714(rs8_supervisor_direct_cancel_allowed('receiving',$x)===in_array($status,['expected','counted'],true),'Receiving '.$status);}
foreach(['requested','approved','picking','checked','dispatched','delivered','cancelled'] as $status){$x=array_replace($o,['status'=>$status]);check714(rs8_supervisor_direct_cancel_allowed('outbound',$x)===in_array($status,['requested','approved','picking','checked'],true),'Outbound '.$status);}
foreach(['admin','admin_officer','viewer'] as $role){$GLOBALS['role']=$role;check714(!rs8_supervisor_direct_cancel_allowed('receiving',$r),'Supervisor exception limited to its role');}
$GLOBALS['role']='warehouse_supervisor';
check714(!rs8_supervisor_direct_cancel_allowed('receiving',array_replace($r,['location_id'=>2])),'Cross-warehouse direct cancel denied');
check714(!rs8_supervisor_direct_cancel_allowed('receiving',$r,'stock_void')&&!rs8_supervisor_direct_cancel_allowed('audit',$r),'No posted void or other module expansion');
foreach(['posted_at'=>'2026-12-02','posted_by'=>4] as $key=>$value)blocked714(fn()=>rs8_assert_unposted_cancel('receiving',array_replace($r,[$key=>$value])));
foreach(['dispatched_at'=>'2026-12-02','dispatched_by'=>4,'delivered_at'=>'2026-12-02','dr_voided'=>1,'fulfillment_ref'=>'IF-1'] as $key=>$value)blocked714(fn()=>rs8_assert_unposted_cancel('outbound',array_replace($o,[$key=>$value])));
rs8_assert_unposted_cancel('receiving',$r);rs8_assert_unposted_cancel('outbound',$o);
$GLOBALS['movements']=1;blocked714(fn()=>rs8_assert_unposted_cancel('outbound',$o));$GLOBALS['movements']=0;
blocked714(fn()=>rs8_assert_unposted_cancel('outbound',array_replace($o,['status'=>'dispatched'])));
blocked714(fn()=>rs8_assert_unposted_cancel('outbound',array_replace($o,['location_id'=>2])));
$p=['id'=>9,'record_type'=>'outbound','record_id'=>7,'location_id'=>1,'status'=>'pending','operation'=>'legacy','requested_status'=>'requested'];
check714(rs8_unposted_pending_reusable($p,'outbound',$o),'Compatible existing pending request reused');
foreach(['status'=>'approved','operation'=>'stock_void','record_id'=>8,'record_type'=>'receiving','location_id'=>2,'requested_status'=>'checked'] as $key=>$value)check714(!rs8_unposted_pending_reusable(array_replace($p,[$key=>$value]),'outbound',$o),'Incompatible pending '.$key);
echo "PASS: unposted state, role, warehouse, ledger, stale dispatch and pending request guards.\n";
