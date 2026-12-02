<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/prechecked_v659.php';
require_once dirname(__DIR__).'/app/workflow_integrity_v718.php';
require_once dirname(__DIR__).'/app/product_identity.php';
function rs8_three_conditions_require_ready(): void {}
$me=8;$account='admin';$assigned=[3];$stock=[1=>20,2=>0];$released=[];$queries=[];$events=[];
$doc=['id'=>4,'workflow_mode'=>'prechecked','status'=>'requested','location_id'=>3,'created_by'=>5];
$rows=[
 ['id'=>11,'outbound_id'=>4,'product_id'=>22,'bin_id'=>1,'qty_requested'=>10,'quality_disposition'=>'good','quarantine_bin_id'=>null,'quality_note'=>''],
 ['id'=>12,'outbound_id'=>4,'product_id'=>22,'bin_id'=>1,'qty_requested'=>3,'quality_disposition'=>'for_packaging','quarantine_bin_id'=>2,'quality_note'=>'Inspect seals'],
];
$_POST=['confirm_prechecked'=>'yes','approval_dr_ref'=>''];
function tx(callable $callback): mixed {global $stock,$doc,$released,$rows,$events; $before=[$stock,$doc,$released,$rows,$events];try{return $callback();}catch(Throwable $e){[$stock,$doc,$released,$rows,$events]=$before;throw $e;}}
function one(string $sql,array $args=[]): ?array {global $doc;if(str_contains($sql,'SELECT * FROM outbounds'))return $doc;if(str_contains($sql,'dr_ref=?'))return null;return null;}
function all(string $sql,array $args=[]): array {global $rows;if(str_contains($sql,'FROM outbound_lines'))return $rows;return [];}
function require_role(string ...$roles): void {global $account;if(!in_array($account,$roles,true))throw new RuntimeException('role denied');}
function is_role(string ...$roles): bool {global $account;return in_array($account,$roles,true);}
function assert_location_visible(int $location): void {global $account,$assigned;if($account!=='admin'&&!in_array($location,$assigned,true))throw new RuntimeException('warehouse not assigned');}
function u_id(): int{global $me;return $me;}
function docno(string $type,int $id): string{return $type.'-000004';}
function valid_id(mixed $id): int {if(!ctype_digit((string)$id)|| (int)$id<1)throw new RuntimeException('invalid id');return (int)$id;}
function assert_bin(int $id,?string $type=null): array {$bins=[1=>['id'=>1,'type'=>'available','location_id'=>3],2=>['id'=>2,'type'=>'for_packaging','location_id'=>3]];$bin=$bins[$id]??throw new RuntimeException('invalid bin');if($type && $bin['type']!==$type)throw new RuntimeException('wrong bin');assert_location_visible($bin['location_id']);return $bin;}
function lock_stock(int $product,int $bin): int{global $stock;return $stock[$bin];}
function reservation(int $product,int $bin,int $exclude=0): int{return 1;}
function bin_label(int $bin): string{return 'BLW1 / '.(string)$bin;}
function move_stock(int $product,int $bin,int $change,string $type,string $source,int $sourceId,?int $lineId,string $ref,string $note='',int $exclude=0): void {global $stock,$released;$stock[$bin]+=$change;if($stock[$bin]<0)throw new RuntimeException('negative stock');$released[]=[$bin,$change,$type,$source,$sourceId,$lineId];}
function q(string $sql,array $args=[]): void {global $doc,$rows,$queries;$queries[]=[$sql,$args];if(str_contains($sql,'UPDATE outbound_lines SET qty_shipped')){foreach($rows as &$row)if($row['id']===(int)end($args))$row['qty_shipped']=count($args)>1?(int)$args[0]:0;unset($row);}if(str_contains($sql,'UPDATE outbounds SET status=')){$doc['status']='dispatched';$doc['dr_ref']=$args[0];$doc['approved_by']=$args[2];}}
function audit_event(string $event,string $kind,int $id,string $notes=''): void {global $events;$events[]=$event;}
function check(bool $v,string $label): void {if(!$v)throw new RuntimeException('FAIL: '.$label);echo "PASS: $label\n";}
rs8_prechecked_approve_outbound(4);
check($doc['status']==='dispatched','Approver dispatches a pending prechecked release');
check($stock[1]===7 && $stock[2]===3,'GOOD 10 dispatched and For Packaging 3 separated from 20 on hand');
check(count($released)===3 && $released[0][2]==='dispatch' && $released[1][2]==='transfer_out' && $released[2][2]==='transfer_in','Ledger contains dispatch and paired quality transfers');
check($rows[0]['qty_shipped']===10 && $rows[1]['qty_shipped']===0,'Only GOOD PCS are marked shipped');
$doc['status']='requested';$doc['created_by']=8;$stock=[1=>20,2=>0];$released=[];
rs8_prechecked_approve_outbound(4);
check($doc['status']==='dispatched' && $stock[1]===7,'Admin may approve own historical pending release after affirmative review');
$doc['status']='requested';$stock=[1=>20,2=>0];$released=[];unset($_POST['confirm_prechecked']);
tx(static fn()=>rs8_prechecked_dispatch_outbound_locked(4,true));
check($doc['status']==='dispatched' && $stock[1]===7 && in_array('prechecked_release_auto_dispatched',$events,true),'Admin auto-dispatches an own release inside create transaction');
$doc['status']='requested';$doc['created_by']=5;$stock=[1=>20,2=>0];$released=[];$thrown=false;
try{tx(static fn()=>rs8_prechecked_dispatch_outbound_locked(4,true));}catch(RuntimeException $e){$thrown=str_contains($e->getMessage(),'created');}
check($thrown&&$stock[1]===20&&!$released,'Auto-post forbids approving a record created by someone else');
$doc['created_by']=8;$account='warehouse_supervisor';$assigned=[7];$thrown=false;
try{tx(static fn()=>rs8_prechecked_dispatch_outbound_locked(4,true));}catch(RuntimeException $e){$thrown=str_contains($e->getMessage(),'warehouse not assigned');}
check($thrown&&$stock[1]===20,'Supervisor blocked outside their designated warehouse');
$assigned=[3];$account='admin_officer';
check(!rs8_prechecked_auto_post_allowed(3),'Admin Officer must not auto-post');
$thrown=false;try{tx(static fn()=>rs8_prechecked_dispatch_outbound_locked(4,true));}catch(RuntimeException $e){$thrown=str_contains($e->getMessage(),'role denied');}
check($thrown&&$stock[1]===20,'Admin Officer cannot force auto-dispatch');
$account='warehouse_supervisor';$doc['created_by']=8;check(rs8_prechecked_auto_post_allowed(3),'Assigned Supervisor can auto-dispatch');
$stock=[1=>11,2=>0];$released=[];$thrown=false;
try{tx(static fn()=>rs8_prechecked_dispatch_outbound_locked(4,true));}catch(RuntimeException $e){$thrown=str_contains($e->getMessage(),'Insufficient');}
check($thrown&&$stock[1]===11&&!$released&&$doc['status']==='requested','Insufficient unreserved stock rolls back auto-dispatch');
