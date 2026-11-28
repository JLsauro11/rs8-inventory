<?php
/** Offline test: call real create/edit actions with a fake transaction+warehouse catalog. */
declare(strict_types=1);
$_POST=[];
$GLOBALS['codes']=['MAIN','HOLD','DAMAGED'];
$GLOBALS['created']=[];
$GLOBALS['updated']=[];
$GLOBALS['migration_ready']=false;
function h(string $s):string{return htmlspecialchars($s,ENT_QUOTES);}
function nice_status(string $s):string{return ucwords(str_replace('_',' ',$s));}
function scalar(string $sql,array $values=[]):string{
    if(str_contains($sql,'INFORMATION_SCHEMA.COLUMNS'))return $GLOBALS['migration_ready']?"enum('available','hold','damaged','for_packaging')":"enum('available','hold','damaged')";
    throw new RuntimeException('Unexpected scalar query');
}
class FakeBinDb{public function lastInsertId():string{return '42';}}
function db():FakeBinDb{return new FakeBinDb();}
function require_role(string ...$roles):void{}
function scoped_location_from_post():int{return (int)($_POST['location_id']??0);}
function req(string $name,int $max):string{
    $v=trim((string)($_POST[$name]??''));
    if($v===''||strlen($v)>$max)throw new RuntimeException('Invalid required field.');
    return $v;
}
function tx(callable $f):mixed{return $f();}
function one(string $sql,array $params=[]):?array{
    if(str_contains($sql,'FROM locations') && str_contains($sql,'FOR UPDATE'))return ['id'=>$params[0]];
    throw new RuntimeException('Unexpected SELECT: '.$sql);
}
function approved_warehouse_id(int $id,bool $active=true):bool{return $id===1;}
function all(string $sql,array $params=[]):array{
    if(str_contains($sql,'SELECT code FROM bins'))return array_map(static fn($c)=>['code'=>$c],$GLOBALS['codes']);
    throw new RuntimeException('Unexpected SQL query: '.$sql);
}
function q(string $sql,array $params=[]):void{
    if(str_starts_with($sql,'INSERT INTO bins')){
        $GLOBALS['codes'][]=$params[1];$GLOBALS['created'][]=$params;
        return;
    }
    if(str_starts_with($sql,'UPDATE bins SET name=?')){
        $GLOBALS['updated'][]=$params;
        return;
    }
    throw new RuntimeException('Unexpected SQL write: '.$sql);
}
function audit_event(string $event,string $entity,int $id,string $details=''):void{}
function valid_id(mixed $raw):int{return (int)$raw;}
function require_exists(string $entity,int $id):array{return ['id'=>$id,'code'=>'PACK-0001','type'=>'for_packaging'];}
require __DIR__.'/../app/bin_master_v675.php';
require __DIR__.'/../app/actions.php';
function check(bool $b,string $m):void{if(!$b)throw new RuntimeException($m);}
$_POST=['location_id'=>'1','type'=>'available','name'=>'Primary main rack','code'=>'HACKED-CODE'];
action_bin_create();
check($GLOBALS['created'][0]=== [1,'GOOD-0001','Primary main rack','available'],'Real create action must ignore manual code');
$_POST['name']='Secondary rack';action_bin_create();
check($GLOBALS['created'][1][1]==='GOOD-0002','Repeated creations must advance sequence');
$_POST=['location_id'=>'1','type'=>'for_packaging','name'=>'Packing rack'];
try{action_bin_create();throw new RuntimeException('Missing migration should block packaging');}catch(RuntimeException $e){check(str_contains($e->getMessage(),'v6.75'),'Missing migration should give actionable English error');}
check(count($GLOBALS['created'])===2,'Blocked packaging must not create any bin');
$GLOBALS['migration_ready']=true;
action_bin_create();
check($GLOBALS['created'][2][1]==='PACK-0001','Packaging must use separate sequence');
$_POST=['location_id'=>'1','type'=>'hold','name'=>'Not valid'];
try{action_bin_create();throw new RuntimeException('Legacy HOLD cannot be created from the new form');}catch(RuntimeException $e){check(str_contains($e->getMessage(),'Good'),'New form must reject HOLD in English');}
$_POST=['id'=>'42','name'=>'Updated description','code'=>'CHANGED-ILLEGALLY'];
action_bin_update();
check($GLOBALS['updated'] === [['Updated description',42]],'Edits must only update description, not ID/code/type');
echo "PASS: real PHP actions generate unique Good/Packaging codes, ignore crafted code, gate migration, prevent new HOLD and preserve immutable codes.\n";
