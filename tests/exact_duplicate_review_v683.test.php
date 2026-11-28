<?php
declare(strict_types=1);
function check83(bool $ok,string $message):void {if(!$ok)throw new RuntimeException('FAIL: '.$message);echo 'PASS: '.$message."\n";}
function bulk_read_excel_rows(string $path):array {return $GLOBALS['fakeSheet83'];}
function all(string $sql,array $args=[]):array {return $GLOBALS['catalog83'];}
function rs8_product_visible_sql(string $table):string{return '1=1';}
function rs8_products_with_stock_activity(array $ids,int $warehouse):array{return [];}
function u_id():int{return 17;}
function opening_normalize_name(string $name):string{return rs8_name_match_key($name);}
function opening_existing_product_index(array $catalogRows):array {
 $mapped=[];foreach($catalogRows as $r)$mapped[rs8_name_match_key($r['name'])]=$r;
 return [$mapped,[]];
}
$root=dirname(__DIR__);
require $root.'/app/product_identity.php';
$source=file_get_contents($root.'/app/opening_balance.php');
$start=strpos($source,'function opening_parse_excel(');$end=strpos($source,'/** Product-only format',$start);
check83($start!==false&&$end!==false,'Extract parser from real application source');
eval(substr($source,$start,$end-$start));
require $root.'/app/product_workflow_v56.php';
require $root.'/app/product_import_review_v680.php';
$head=['A'=>'Item Description','B'=>'Quantity - Good','C'=>'Quantity - For Packaging','D'=>'Quantity - Dmg','E'=>'Reorder Level','F'=>'Beginning Balance','G'=>'PCS per Box','H'=>'Category'];
$GLOBALS['fakeSheet83']=[1=>$head,2=>['A'=>'Rs8 Orange Filter 100','B'=>'12','C'=>'3','D'=>'1','E'=>'1','F'=>'16','H'=>'Parts'],
    3=>['A'=>'Rs8 Blue Part 120','B'=>'6','C'=>'0','D'=>'0','E'=>'1','F'=>'6','H'=>'Parts'],
    536=>['A'=>'Rs8 Orange Filter 100','B'=>'20','C'=>'0','D'=>'0','E'=>'2','F'=>'20','H'=>'Parts']];
$GLOBALS['catalog83']=[];
$legacy=opening_parse_excel('fake.xlsx');
check83(count($legacy['errors'])===1&&str_contains($legacy['errors'][0],'row 2'),'Strict legacy parser still blocks duplicate');
$parsed=opening_parse_excel('fake.xlsx',true);
check83(count($parsed['rows'])===3&&empty($parsed['errors']),'Bulk parser retains exact duplicate for user review');
$issues=rs8_import_review_issues($parsed,3);
check83(count($issues)===1&&($issues[536]['kind']??'')==='same_workbook'&&!$issues[536]['distinct_allowed'],'Exact row 536 vs row 2 triggers verification');
check83(($issues[536]['other_row']??0)===2&&($issues[536]['other_values']['good']??-1)===12&&($issues[536]['values']['good']??-1)===20,'Preview exposes both names, rows and quantities');
try{rs8_validate_bwh1_rows($parsed,3);check83(false,'Unreviewed workbook cannot post');}
catch(RuntimeException $e){check83(str_contains($e->getMessage(),'Excel rejected'),'Server rejects unreviewed exact duplicate');}
$kept=rs8_validate_bwh1_rows($parsed,3,[536=>'skip']);
check83(count($kept)===2&&array_sum(array_column($kept,'beginning_balance'))===22,'Skip excludes all duplicate stock, retains other valid rows');
$_SESSION=[];$_POST=[];$hash=str_repeat('a',64);$expires=time()+450;
$_POST=['review_expires'=>(string)$expires,'review_signature'=>rs8_import_review_signature($hash,3,$issues,$expires),'review_decisions'=>['536'=>'skip']];
$decisions=rs8_import_review_approved($parsed,3,$hash);
check83($decisions===[536=>'skip'],'HMAC review validates the same Excel file');
$_POST['review_decisions']=['536'=>'distinct'];
try{rs8_import_review_approved($parsed,3,$hash);check83(false,'Exact match distinct tamper not blocked');}
catch(RuntimeException $e){check83(str_contains($e->getMessage(),'Exact duplicates'),'Exact duplicate cannot be approved without unique name');}
$_POST['review_decisions']=['536'=>'rename'];
$decisions=rs8_import_review_approved($parsed,3,$hash);
check83($decisions===[536=>'rename'],'Signed review accepts unique-rename choice only for same workbook');
$revised=rs8_import_review_apply_renames($parsed,$decisions,['536'=>'Rs8 Orange Filter 100 - Another Variant']);
$validated=rs8_validate_bwh1_rows($revised,3,$decisions);
check83(count($validated)===3&&$validated[2]['name']==='Rs8 Orange Filter 100 - Another Variant','Unique renamed distinct item passes full stock validation');
check83($validated[2]['original_excel_name']==='Rs8 Orange Filter 100','Original Excel product identity retained for audit');
foreach(['Rs8 Orange Filter 100','Rs8 Orange Filter 100 ','Rs8 Orange Filter 100 -'] as $test){
 try{rs8_import_review_apply_renames($parsed,$decisions,['536'=>$test]);check83(false,'Invalid rename should be rejected');}
 catch(RuntimeException $e){check83(str_contains($e->getMessage(),'Row 536'),'Ambiguous or same name cannot bypass duplicate protection');}
}
$GLOBALS['catalog83']=[['id'=>91,'name'=>'Rs8 Filter 360','sku'=>'R91','is_active'=>1,'unit'=>'pcs','category'=>'parts','pcs_per_box'=>null]];
try{rs8_import_review_apply_renames($parsed,$decisions,['536'=>'Rs8 Filter 360']);check83(false,'Existing Product Master collision should fail');}
catch(RuntimeException $e){check83(str_contains($e->getMessage(),'already exists'),'Renamed product cannot conflict with Product Master');}
$_POST['review_decisions']=['536'=>'rename'];
try{rs8_import_review_approved($parsed,3,str_repeat('b',64));check83(false,'Hash mismatch should fail');}
catch(RuntimeException $e){check83(str_contains($e->getMessage(),'required or has expired'),'Copied review cannot authorize a different file');}
