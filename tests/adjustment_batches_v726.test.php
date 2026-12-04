<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/adjustment_batches_v726.php';
function ck(bool $v,string $m):void {if(!$v)throw new RuntimeException($m);echo "PASS: $m\n";}
$base=['id'=>2,'batch_id'=>2,'product_id'=>10,'status'=>'draft','location_id'=>1,'bin_id'=>2,'created_by'=>4,'document_number'=>'AB-42','document_date'=>'2026-12-03','creation_date'=>'2026-12-03','reason'=>'Verified physical count'];
$next=array_replace($base,['id'=>3,'product_id'=>11]);
$legacy=array_replace($base,['id'=>4,'batch_id'=>null]);
$groups=rs8_adjustment_group_records([$next,$legacy,$base]);
ck(count($groups)===2&&count($groups[2])===2&&(int)$groups[2][0]['id']===2,'stable batch anchor and separate legacy row');
rs8_adjustment_group_validate($groups[2],2);
foreach(['product_id'=>10,'status'=>'posted','bin_id'=>3,'document_number'=>'different'] as $key=>$value){
    $rejected=false;try{rs8_adjustment_group_validate([$base,array_replace($next,[$key=>$value])],2);}catch(RuntimeException $err){$rejected=true;}
    ck($rejected,'reject inconsistent batch '.$key);
}
