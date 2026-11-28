<?php
declare(strict_types=1);
$root=dirname(__DIR__);
require $root.'/app/helpers.php';
require $root.'/app/scope.php';
function verify685(bool $ok,string $message):void {if(!$ok)throw new RuntimeException('FAIL '.$message);echo 'PASS '.$message."\n";}
foreach ([[],['location_id'=>''],['location_id'=>null]] as $missing) {
    $_POST=$missing;
    try {scoped_location_from_post();throw new RuntimeException('Missing warehouse unexpectedly permitted');}
    catch(InvalidArgumentException $e){verify685($e->getMessage()==='Please select a warehouse before continuing.','Blank warehouse has human-readable validation');}
}
$_POST=['location_id'=>'invalid-input'];
try {scoped_location_from_post();throw new RuntimeException('Malformed warehouse unexpectedly permitted');}
catch(InvalidArgumentException $e){verify685($e->getMessage()==='Please select a valid warehouse / location.','Malformed warehouse has human-readable validation');}
foreach(['healthy'=>'success','low_stock'=>'warning','out_of_stock'=>'danger','inactive'=>'neutral'] as $status=>$class){
    $out=badge($status);
    verify685(str_contains($out,'class="pill '.$class.'"'),'Status '.strtoupper($status).' has assigned '.$class.' styling');
}
$preview=file_get_contents($root.'/product_import_review.php');
$workflow=file_get_contents($root.'/app/product_workflow_v56.php');
$client=file_get_contents($root.'/assets/product_import_review_v680.js');
$posts=file_get_contents($root.'/app/actions.php');
$page=file_get_contents($root.'/pages/products.php');
$css=file_get_contents($root.'/assets/product_import_keep_open_v684.css');
verify685(str_contains($preview,'$hasStock?scoped_location_from_post():0'),'Warehouse needed only for stock (not metadata-only) preview');
verify685(str_contains($workflow,'if ($hasStockRows) {') && str_contains($workflow,'$warehouse=scoped_location_from_post();'),'Warehouse needed only for stock posting');
verify685(str_contains($preview,"'field'=>str_starts_with(\$message,'Please select a warehouse')?'location_id':null"),'Preview server identifies missing warehouse field');
verify685(str_contains($posts,"'field'=>str_starts_with(\$friendly,'Please select a warehouse')?'location_id':null"),'Final server reports warehouse validation without closing modal');
verify685(str_contains($page,'data-import-warehouse-error'),'Upload modal contains a warehouse-specific error anchor');
verify685(str_contains($client,'showWarehouseError(errorText)') && str_contains($client,"'rs8:stock-warehouse-error'"),'Client focuses and highlights missing warehouse');
verify685(str_contains($css,'[aria-invalid="true"]'),'Invalid warehouse is visibly highlighted');
echo 'PASS: v6.85 validation and stock status contract.\n';
