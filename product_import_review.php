<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
try {
    require __DIR__.'/app/bootstrap.php';
    if($_SERVER['REQUEST_METHOD']!=='POST')throw new RuntimeException('Use Validate & Review in Manage Products.');
    needs_auth(); require_role('admin'); guard_csrf();
    rs8_require_catalog_name_schema();rs8_require_packaging();
    if(!rs8_product_category_schema_ready())throw new RuntimeException('Run database upgrade v6.79 first.');
    $file=$_FILES['inventory_file']??null;
    if(!$file || ($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK || is_array($file['error']??null)
        || !is_uploaded_file((string)($file['tmp_name']??'')) || (int)($file['size']??0)>5242880
        || (int)($file['size']??0)<1 || strtolower(pathinfo((string)($file['name']??''),PATHINFO_EXTENSION))!=='xlsx') {
        throw new RuntimeException('Choose a valid .xlsx file up to 5 MB.');
    }
    $parsed=opening_parse_excel((string)$file['tmp_name'], true);
    if(!empty($parsed['errors']))rs8_batch_errors($parsed['errors']);
    $hasStock=(bool)array_filter($parsed['rows'],static fn($row)=>empty($row['packaging_only']));
    $warehouse=$hasStock?scoped_location_from_post():0;
    $documentDate=$hasStock?rs8_opening_document_date($_POST['document_date']??null):null;
    $issues=rs8_import_review_issues($parsed,$warehouse);
    // Simulate the most permissive legitimate decisions for a read-only dry run.
    // This also catches missing Category, saved packaging conflicts and already-
    // posted stock before the user spends time reviewing duplicate candidates.
    $choices=[];
    foreach($issues as $row=>$issue)$choices[$row]=$issue['distinct_allowed']?'distinct':'skip';
    rs8_validate_bwh1_rows($parsed,$warehouse,$choices);
    $expires=time()+900;
    $signature=rs8_import_review_signature(hash_file('sha256',(string)$file['tmp_name']),$warehouse,$issues,$expires,$documentDate);
    echo json_encode(['ok'=>true,'issues'=>array_values($issues),'signature'=>$signature,'expires'=>$expires,
        'rows'=>count($parsed['rows']),'warehouse'=>$warehouse],JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_SLASHES);
} catch(Throwable $e) {
    http_response_code(422);
    error_log('RS8 import review failure: '.get_class($e));
    $message=$e instanceof PDOException?'Database validation failed. Ask Admin to check the server logs.':$e->getMessage();
    echo json_encode(['ok'=>false,'message'=>$message,'field'=>str_starts_with($message,'Please select a warehouse')?'location_id':null],JSON_INVALID_UTF8_SUBSTITUTE);
}
