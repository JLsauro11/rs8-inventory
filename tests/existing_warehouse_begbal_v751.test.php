<?php
declare(strict_types=1);
/* Exercise the actual existing-product helper against a read-only catalog and
 * a simulated shared opening routine. No production DB or credentials. */
function expect751(bool $value,string $label):void {if(!$value)throw new RuntimeException($label);}
$GLOBALS['seen']=[3=>[10=>true],4=>[],5=>[]];
$GLOBALS['saved']=[];
$GLOBALS['catalog']=['id'=>10,'sku'=>'RS8-TEST','name'=>'Test Item','unit'=>'pcs','is_active'=>1];
$GLOBALS['role']='admin';$GLOBALS['visible']=true;$GLOBALS['schema']=true;
function require_role(string ...$roles):void{if(!in_array($GLOBALS['role'],$roles,true))throw new RuntimeException('Denied');}
function initial_stock_schema_ready():bool{return $GLOBALS['schema'];}
function rs8_opening_item_dates_schema_ready():bool{return $GLOBALS['schema'];}
function rs8_require_catalog_name_schema():void{}
function valid_id(mixed $raw):int{$id=filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);if($id===false)throw new RuntimeException('Bad ID');return $id;}
function scoped_location_from_post():int{return valid_id($_POST['location_id']??null);}
function in_visible_location(int $id):bool{return $GLOBALS['visible'];}
function approved_warehouse_id(int $id):bool{return in_array($id,[3,4,5],true);}
function rs8_opening_document_date(mixed $date):string{if(!is_string($date)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)||!checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4)))throw new RuntimeException('Bad date');return $date;}
function count_qty(mixed $raw,bool $zero=false):int{if(!is_scalar($raw)||!preg_match('/^\d{1,9}$/D',(string)$raw))throw new RuntimeException('Bad quantity');return (int)$raw;}
function opt(string $name,int $max):string{return (string)($_POST[$name]??'');}
function rs8_product_visible_sql(string $alias):string{return $alias.'.deleted_at IS NULL';}
function scalar(string $sql,array $args=[]):int{return 1;}
function tx(callable $fn):mixed{return $fn();}
function one(string $sql,array $args=[]):?array{
 if(str_contains($sql,'FROM locations WHERE id=? AND is_active=1'))return approved_warehouse_id((int)$args[0])?['id'=>$args[0]]:null;
 if(str_contains($sql,'SELECT code FROM locations'))return ['code'=>'BULACAN_WH1'];
 if(str_contains($sql,'FROM products p WHERE p.id=?'))return $args[0]===$GLOBALS['catalog']['id']?$GLOBALS['catalog']:null;
 throw new RuntimeException('Unexpected query: '.$sql);
}
function opening_active_bins(int $warehouse,string $type):array{return [['id'=>$warehouse*10+($type==='available'?1:2)]];}
function rs8_products_with_stock_activity(array $ids,int $warehouse):array{return $GLOBALS['seen'][$warehouse]??[];}
function stock_post_opening_batch(int $warehouse,int $goodBin,int $badBin,string $ref,string $notes,array $rows,string $filename,string $stored,string $sha,?string $date=null):int{
 expect751($goodBin===$warehouse*10+1 && $badBin===$warehouse*10+2,'Warehouse-local bins');
 $GLOBALS['saved'][]=[$warehouse,$rows[0],$date];
 $GLOBALS['seen'][$warehouse][$rows[0]['product_id']]=true;
 return count($GLOBALS['saved']);
}
require __DIR__.'/../app/product_workflow_v56.php';
function rejects751(callable $fn):void{try{$fn();}catch(RuntimeException $e){return;}throw new RuntimeException('Expected rejection');}
$_POST=['existing_product_id'=>'10','location_id'=>'4','good'=>'500','for_packaging'=>'10','damaged'=>'2','document_date'=>'2026-11-01','confirmed'=>'yes','name'=>'FORGED NAME','category'=>'oils'];
$original=$GLOBALS['catalog'];
$_POST['location_id']='3';rejects751('rs8_post_existing_warehouse_opening_from_post');
$_POST['location_id']='4';$_POST['confirmed']='no';rejects751('rs8_post_existing_warehouse_opening_from_post');
$_POST['confirmed']='yes';$GLOBALS['role']='viewer';rejects751('rs8_post_existing_warehouse_opening_from_post');$GLOBALS['role']='admin';
$GLOBALS['visible']=false;rejects751('rs8_post_existing_warehouse_opening_from_post');$GLOBALS['visible']=true;
$GLOBALS['catalog']['is_active']=0;rejects751('rs8_post_existing_warehouse_opening_from_post');$GLOBALS['catalog']['is_active']=1;
$GLOBALS['catalog']['unit']='box';rejects751('rs8_post_existing_warehouse_opening_from_post');$GLOBALS['catalog']['unit']='pcs';
$_POST['document_date']='2026-02-30';rejects751('rs8_post_existing_warehouse_opening_from_post');$_POST['document_date']='2026-11-01';
expect751(!$GLOBALS['saved'],'Rejected entries never reach stock posting');
$result=rs8_post_existing_warehouse_opening_from_post();
expect751($result['product_id']===10 && $result['name']==='Test Item','Reuse product identity');
expect751($GLOBALS['saved'][0][0]===4 && $GLOBALS['saved'][0][1]['good']===500 && $GLOBALS['saved'][0][1]['for_packaging']===10 && $GLOBALS['saved'][0][1]['damaged']===2,'Correct warehouse and stock conditions');
expect751($GLOBALS['saved'][0][2]==='2026-11-01','Document date');
expect751($GLOBALS['catalog']===$original,'Ignore forged metadata');
rejects751('rs8_post_existing_warehouse_opening_from_post');
$_POST['location_id']='5';$_POST['good']='0';$_POST['for_packaging']='0';$_POST['damaged']='0';$_POST['document_date']='2026-11-02';
rs8_post_existing_warehouse_opening_from_post();
expect751(count($GLOBALS['saved'])===2 && $GLOBALS['saved'][1][0]===5 && $GLOBALS['saved'][1][1]['good']===0 && $GLOBALS['saved'][1][2]==='2026-11-02','Separate zero opening and date in another warehouse');
rejects751('rs8_post_existing_warehouse_opening_from_post');
echo "PASS: same identity, separate warehouse, zero count, independent date, duplicate/activity/authorization validation.\n";
