<?php
declare(strict_types=1);
function check80(bool $pass,string $name):void { if(!$pass)throw new RuntimeException('FAIL '.$name);echo 'PASS '.$name."\n"; }
$GLOBALS['catalog80']=[];
function all(string $sql,array $args=[]):array {return $GLOBALS['catalog80'];}
function rs8_product_visible_sql(string $table):string {return '1=1';}
function rs8_products_with_stock_activity(array $ids,int $warehouse):array {return $GLOBALS['stocked80']??[];}
function u_id():int {return 12;}
function opening_existing_product_index(array $rows):array {
 $index=[];
 foreach($rows as $row)$index[rs8_name_match_key($row['name'])]=$row;
 return [$index,[]];
}
require __DIR__.'/../app/product_identity.php';
require __DIR__.'/../app/product_workflow_v56.php';
require __DIR__.'/../app/product_import_review_v680.php';
$variants=[
 ['Rs8 Disc Pad Sbp Series Raider Fi (F) Race And Touring Use','Rs8 Disc Pad Sbp Series Raider Fi (R) Race And Touring Use'],
 ['Rs8 Longsleeve Xl (2025)','Rs8 Longsleeve Xxl (2025)'],
 ['Rs8 Steel Torque Drive Assembly Pcx 160 (Black)','Rs8 Steel Torque Drive Assembly Pcx 160 (Red)'],
 ['Rs8 T-Shirt Xl (2025)','Rs8 T-Shirt Xs (2025)']
];
foreach($variants as $pair)check80(!rs8_names_look_alike($pair[0],$pair[1]),'Distinct variants are not false duplicates: '.$pair[1]);
check80(rs8_names_look_alike('Rs8 Max Protector Premium 250ml','Rs8 Max Protector Premum 250ml'),'Real near-typo still flagged');
check80(rs8_names_look_alike('Rs8 Product-Test 250ml','Rs8 Product Test 250ml'),'Exact normalized identity still duplicates');
function testRows80(array $names):array {
 return ['errors'=>[],'rows'=>array_map(static fn($name,$i)=>['excel_row'=>$i+2,'name'=>$name,'category'=>'parts','pcs_per_box'=>null,'packaging_only'=>false,'reorder_level'=>0,'good'=>3,'for_packaging'=>0,'damaged'=>0],$names,array_keys($names))];
}
$parsed=testRows80(['Rs8 Max Protector Premium 250ml','Rs8 Max Protector Premum 250ml']);
$issues=rs8_import_review_issues($parsed,0);
check80(count($issues)===1 && ($issues[3]['kind']??'')==='similar_workbook' && $issues[3]['distinct_allowed'],'Typo prompts explicit Distinct / Skip review');
try {rs8_validate_bwh1_rows($parsed,0);check80(false,'Unreviewed similarity must fail');}
catch(RuntimeException $e) {check80(str_contains($e->getMessage(),'Excel rejected'),'Unreviewed similarity rejected atomically');}
$validated=rs8_validate_bwh1_rows($parsed,0,[3=>'distinct']);
check80(count($validated)===2,'Reviewed distinct spelling preserves both rows');
$validated=rs8_validate_bwh1_rows($parsed,0,[3=>'skip']);
check80(count($validated)===1,'Reviewed duplicate is skipped, other product continues');
$parsed=testRows80(['Product Box 12 PCS','Product-Box 12 PCS']);
$issues=rs8_import_review_issues($parsed,0);
check80(($issues[3]['kind']??'')==='same_workbook' && !$issues[3]['distinct_allowed'],'Same identity cannot be overridden as Distinct');
$validated=rs8_validate_bwh1_rows($parsed,0,[3=>'skip']);
check80(count($validated)===1,'Exact duplicate can be skipped safely');
$GLOBALS['catalog80']=[['id'=>7,'name'=>'Rs8 Motor Part A 120ml','sku'=>'RS8-7','is_active'=>1,'unit'=>'pcs','pcs_per_box'=>null,'category'=>'parts']];
$parsed=testRows80(['Rs8 Motor Part A 120ml']);
$GLOBALS['stocked80']=[7=>true];
$issues=rs8_import_review_issues($parsed,3);
check80(($issues[2]['kind']??'')==='stock_recorded' && !$issues[2]['distinct_allowed'],'Previously posted warehouse stock requires skip, never re-post');
$_SESSION=['rs8_import_review_secret'=>bin2hex(random_bytes(32))];$_POST=[];
$fileHash=str_repeat('a',64);$expires=time()+300;
$_POST['review_expires']=(string)$expires;
$_POST['review_signature']=rs8_import_review_signature($fileHash,3,$issues,$expires);
$_POST['review_decisions']=['2'=>'skip'];
check80(rs8_import_review_approved($parsed,3,$fileHash)===[2=>'skip'],'Signed review is accepted for identical uploaded workbook');
$_POST['review_decisions']=['2'=>'distinct'];
try {rs8_import_review_approved($parsed,3,$fileHash);check80(false,'Forbidden exact stock override must fail');}
catch(RuntimeException $e){check80(str_contains($e->getMessage(),'Exact duplicates cannot'),'Unposted duplicate stock bypass rejected');}
$_POST['review_decisions']=['2'=>'skip'];
try {rs8_import_review_approved($parsed,3,str_repeat('b',64));check80(false,'Different file cannot reuse signature');}
catch(RuntimeException $e){check80(str_contains($e->getMessage(),'required or has expired'),'Signed review is bound to file content');}
