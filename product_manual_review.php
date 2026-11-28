<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
try {
    require __DIR__.'/app/bootstrap.php';
    if($_SERVER['REQUEST_METHOD']!=='POST')throw new RuntimeException('Use Validate & Review in Add Product & Beginning Stock.');
    needs_auth();require_role('admin');guard_csrf();
    if(!initial_stock_schema_ready())throw new RuntimeException('Run the required beginning-stock database upgrades first.');
    rs8_require_catalog_name_schema();rs8_require_packaging();
    if(!rs8_product_category_schema_ready())throw new RuntimeException('Run the v6.79 Product Category database upgrade first.');
    $fields=rs8_manual_review_fields_from_post();
    $issue=rs8_manual_review_issue($fields['name'],rs8_catalog_name_candidates());
    $expires=time()+600;
    echo json_encode([
        'ok'=>true,'issue'=>$issue,'signature'=>rs8_manual_review_signature($fields,$issue,$expires),
        'expires'=>$expires,
        'message'=>$issue?'Review the possible duplicate before saving. No stock has been posted.':'No duplicate found. The verified entry can be submitted.',
    ],JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
} catch(Throwable $e) {
    http_response_code(422);
    error_log('RS8 manual product review failure: '.get_class($e));
    echo json_encode(['ok'=>false,'message'=>$e instanceof PDOException?'Database validation failed. Ask Admin to check the server logs.':$e->getMessage()],JSON_INVALID_UTF8_SUBSTITUTE);
}
