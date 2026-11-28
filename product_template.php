<?php
declare(strict_types=1);
require __DIR__.'/app/bootstrap.php';
needs_auth();
require_role('admin');
$path=__DIR__.'/assets/templates/RS8_Product_Master_Template.xlsx';
if (!is_file($path)) {http_response_code(404);exit('Product template is missing.');}
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="RS8_Inventory_8_Column_Upload_Template.xlsx"');
header('Content-Length: '.filesize($path));
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
readfile($path);
