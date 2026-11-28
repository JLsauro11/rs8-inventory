<?php
declare(strict_types=1);
function all(string $sql,array $args=[]): array {
    $known=[11=>12,12=>null,13=>6];$rows=[];
    foreach($args as $id){if(array_key_exists((int)$id,$known))$rows[]=['id'=>(int)$id,'pcs_per_box'=>$known[(int)$id]];}
    return $rows;
}
function posted_lines(string $name): array {return $GLOBALS['posted'][$name]??[];}
function valid_id(mixed $x): int {if(!is_scalar($x)||!preg_match('/^[1-9][0-9]*$/D',(string)$x))throw new RuntimeException('Invalid product ID');return (int)$x;}
function count_qty(mixed $x): int {if(!is_scalar($x)||!preg_match('/^[1-9][0-9]*$/D',(string)$x)|| (int)$x>999999999)throw new RuntimeException('Quantity must be positive integer');return (int)$x;}
function rs8_packaging_qty(mixed $x,bool $opt): int {if(!is_scalar($x)||!preg_match('/^[1-9][0-9]*$/D',(string)$x)|| (int)$x>99999)throw new RuntimeException('Invalid PCS mapping');return (int)$x;}
require __DIR__.'/../app/receipt_v611.php';
function check(bool $ok,string $message): void {if(!$ok)throw new RuntimeException('FAIL: '.$message);}
function rejected(callable $fn,string $part,string $description=""): void {try{$fn();}catch(Throwable $e){check(stripos($e->getMessage(),$part)!==false,'Unexpected failure '.$e->getMessage().' expected '.$part);return;}throw new RuntimeException('Expected rejection: '.$part);}
function audit(int $src,int $pid,int $quantity,string $unit,int $factor,int $allocation,string $condition): array {
    return ['product_id'=>$pid,'source_line'=>$src,'source_qty'=>$quantity,'unit'=>$unit,'pcs_per_box'=>$factor,
      'source_total_pcs'=>$quantity*$factor,'allocated_pcs'=>$allocation,'total_pcs'=>$allocation,'condition'=>$condition];
}
// Original source has 2 printed products. #1 is 20 BOX x 12 = 240 PCS,
// allocated as 228 Good, 10 For Packaging, 2 Damage; #2 is 25 PCS Good.
$source=[
 audit(1,11,20,'box',12,228,'good'),
 audit(1,11,20,'box',12,10,'for_packaging'),
 audit(1,11,20,'box',12,2,'damaged'),
 audit(2,12,25,'pcs',1,25,'good'),
];
$products=[11,11,11,12];$qty=[228,10,2,25];
$GLOBALS['posted']['condition']=['good','for_packaging','damaged','good'];
$result=rs8_receipt_validate_lines($products,$qty,json_encode($source,JSON_THROW_ON_ERROR),'invoice');
check(count($result)===4,'Source expands to four inventory lines');
check(rs8_receipt_review_source_count($result)===2,'Document still counts exactly two product rows');
check(array_sum(array_column($result,'total_pcs'))===265,'All verified PCS are conserved');
check(rs8_receipt_source_product_ids($products,json_encode($source,JSON_THROW_ON_ERROR))===[11,12],'Approved draft products remain the original rows');
$_POST['receipt_document_line_count']='2';check(rs8_receipt_verify_document_line_count(rs8_receipt_review_source_count($result))===2,'No false extra document row');
$_POST['receipt_document_line_count']='4';rejected(fn()=>rs8_receipt_verify_document_line_count(rs8_receipt_review_source_count($result)),'2','Document counter blocks inflated line count');
$_POST['receipt_document_line_count']='2';
$changed=$source;$changed[1]['allocated_pcs']=11;
rejected(fn()=>rs8_receipt_validate_lines($products,$qty,json_encode($changed),'invoice'),'allocation','Tampered allocation qty');
$changed=$source;$changed[1]['source_qty']=21;
rejected(fn()=>rs8_receipt_validate_lines($products,$qty,json_encode($changed),'invoice'),'allocation','Tampered source PCS');
$changed=$source;$changed[1]['total_pcs']=99;
rejected(fn()=>rs8_receipt_validate_lines($products,$qty,json_encode($changed),'invoice'),'allocation','Tampered posted value');
$changed=$source;$changed[2]['condition']='for_packaging';
rejected(fn()=>rs8_receipt_validate_lines($products,$qty,json_encode($changed),'invoice'),'condition','Condition changed after source verification');
$changed=$source; $changed[0]['source_line']=2; $changed[3]['source_line']=3;
rejected(fn()=>rs8_receipt_validate_lines($products,$qty,json_encode($changed),'invoice'),'missing PCS','Original invoice row conflict');
$missing=array_slice($source,1);$missingProducts=array_slice($products,1);$missingQty=array_slice($qty,1);
$GLOBALS['posted']['condition']=['for_packaging','damaged','good'];
rejected(fn()=>rs8_receipt_validate_lines($missingProducts,$missingQty,json_encode($missing),'invoice'),'missing PCS','Missing Good allocation must be detected');
$GLOBALS['posted']['condition']=['good','for_packaging','damaged','good'];
$exceed=$source;$exceed[0]['allocated_pcs']=229;$exceed[0]['total_pcs']=229;$exceedQty=$qty;$exceedQty[0]=229;
rejected(fn()=>rs8_receipt_validate_lines($products,$exceedQty,json_encode($exceed),'invoice'),'exceeds','Over 240 PCS must be rejected');
$dup=$source;$dup[1]['condition']='good';
$GLOBALS['posted']['condition']=['good','good','damaged','good'];
rejected(fn()=>rs8_receipt_validate_lines($products,$qty,json_encode($dup),'invoice'),'duplicate','Duplicate quality condition on same source row');
$GLOBALS['posted']['condition']=['good','for_packaging','damaged','good'];
$legacy=[['product_id'=>11,'source_qty'=>20,'unit'=>'box','pcs_per_box'=>12,'total_pcs'=>240],['product_id'=>12,'source_qty'=>25,'unit'=>'pcs','pcs_per_box'=>1,'total_pcs'=>25]];
check(count(rs8_receipt_validate_lines([11,12],[240,25],json_encode($legacy),'invoice'))===2,'v6.60 and older unsplit audit remains supported');
check(rs8_receipt_review_source_count($legacy)===2,'Legacy count unchanged');
echo "PASS: v6.61 source quantity conservation, 3-way condition splits, invoice count, draft mapping, tamper rejection, legacy compatibility.\n";
