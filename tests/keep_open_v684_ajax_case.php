<?php
declare(strict_types=1);
// Isolated error-path fixture. guard_csrf() deliberately throws before any DB
// operation, proving that do_post() returns JSON for reviewed bulk imports.
$_POST=['action'=>'product_bulk_direct'];
$_SERVER['REQUEST_METHOD']='POST';
$_SERVER['HTTP_ACCEPT']='application/json';
$_SERVER['HTTP_X_RS8_BULK_AJAX']='1';
function guard_csrf():void {
    throw new RuntimeException('Row 536: proposed name is too similar to Excel row 2.');
}
require dirname(__DIR__).'/app/product_import_review_v680.php';
require dirname(__DIR__).'/app/actions.php';
do_post();
