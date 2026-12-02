<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/prechecked_v659.php';
require_once dirname(__DIR__).'/app/workflow_integrity_v718.php';
require_once dirname(__DIR__).'/app/product_identity.php';
require_once dirname(__DIR__).'/app/actions.php';
$actor=8;$role='admin';$assigned=[3];$stock=[1=>50,2=>0,3=>0];$movements=[];$events=[];
$document=['id'=>6,'status'=>'counted','workflow_mode'=>'prechecked','location_id'=>3,'created_by'=>8];
$lines=[
 ['id'=>101,'product_id'=>22,'bin_id'=>1,'counted_qty'=>30,'expected_qty'=>30,'variance_note'=>''],
 ['id'=>102,'product_id'=>22,'bin_id'=>2,'counted_qty'=>5,'expected_qty'=>5,'variance_note'=>'Quality: hold'],
 ['id'=>103,'product_id'=>22,'bin_id'=>3,'counted_qty'=>2,'expected_qty'=>2,'variance_note'=>'Quality: damaged']
];
function is_role(string ...$r): bool{global $role;return in_array($role,$r,true);}
function require_role(string ...$r): void{if(!is_role(...$r))throw new RuntimeException('role denied');}
function assert_location_visible(int $location): void{global $role,$assigned;if($location<1||($role!=='admin'&&!in_array($location,$assigned,true)))throw new RuntimeException('warehouse not assigned');}
function u_id(): int{global $actor;return $actor;}
function one(string $sql,array $args=[]): ?array{global $document;if(str_contains($sql,'SELECT * FROM receivings'))return $document;return null;}
function all(string $sql,array $args=[]):array{global $lines;if(str_contains($sql,'FROM receiving_lines'))return $lines;return [];}
function docno(string $t,int $n):string{return "$t-$n";}
function assert_bin(int $id,?string $type=null):array{
 $bins=[1=>'available',2=>'hold',3=>'damaged'];if(!isset($bins[$id]))throw new RuntimeException('invalid bin');
 if($type && $bins[$id]!==$type)throw new RuntimeException('wrong bin type');
 assert_location_visible(3);return ['id'=>$id,'type'=>$bins[$id],'location_id'=>3];
}
function move_stock(int $product,int $bin,int $diff,string $kind,string $src,int $rid,?int $lid,string $ref,string $note='',int $exclude=0):void{
 global $stock,$movements;$stock[$bin]+=$diff;if($stock[$bin]<0)throw new RuntimeException('negative stock');$movements[]=[$bin,$diff,$kind];
}
function q(string $sql,array $params=[]):void{
 global $document;if(str_contains($sql,"UPDATE receivings SET status='posted'")){
 $document['status']='posted';$document['posted_by']=$params[0];
 }
}
function audit_event(string $ev,string $kind,int $id,string $note=''):void{global $events;$events[]=$ev;}
function tx(callable $fn):mixed{global $stock,$movements,$events,$document; $copy=[$stock,$movements,$events,$document];try{return $fn();}catch(Throwable $e){[$stock,$movements,$events,$document]=$copy;throw $e;}}
function check(bool $v,string $label):void{if(!$v)throw new RuntimeException('FAIL: '.$label);echo "PASS: $label\n";}
check(rs8_prechecked_auto_post_allowed(3),'Admin may auto-post verified Receiving');
tx(static fn()=>rs8_prechecked_post_receiving_locked(6,true));
check($document['status']==='posted' && $document['posted_by']===8,'Admin created and immediately posted Receiving');
check($stock===[1=>80,2=>5,3=>2] && count($movements)===3,'Good/Hold/Damaged amounts entered exactly once');
check(in_array('prechecked_receiving_auto_posted',$events,true),'Direct posting separately audited');
$thrown=false;try{tx(static fn()=>rs8_prechecked_post_receiving_locked(6,true));}catch(RuntimeException $e){$thrown=str_contains($e->getMessage(),'Record actual counts');}
check($thrown && count($movements)===3,'Cannot post Receiving twice');
$document['status']='counted';$stock=[1=>50,2=>0,3=>0];$movements=[];$role='warehouse_supervisor';$assigned=[7];$thrown=false;
try{tx(static fn()=>rs8_prechecked_post_receiving_locked(6,true));}catch(RuntimeException $e){$thrown=str_contains($e->getMessage(),'warehouse not assigned');}
check($thrown && !$movements,'Supervisor out-of-warehouse posting denied');
$assigned=[3];tx(static fn()=>rs8_prechecked_post_receiving_locked(6,true));
check($document['status']==='posted' && count($movements)===3,'Designated Supervisor directly posts own Receiving');
$document['status']='counted';$stock=[1=>50,2=>0,3=>0];$movements=[];$document['created_by']=20;$role='admin_officer';
check(rs8_prechecked_auto_post_allowed(3)===false,'Admin Officer entries wait for approval');
$thrown=false;try{tx(static fn()=>rs8_prechecked_post_receiving_locked(6,true));}catch(RuntimeException $e){$thrown=str_contains($e->getMessage(),'role denied');}
check($thrown&&!$movements,'Admin Officer cannot bypass approval');
$role='admin';$document['created_by']=8;$_POST=['confirm_prechecked'=>'yes'];
tx(static fn()=>rs8_prechecked_post_receiving_locked(6,false));
check($document['status']==='posted' && count($movements)===3,'Admin may manually approve own existing pending Receiving #6');
