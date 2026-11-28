<?php
declare(strict_types=1);
require __DIR__.'/app/bootstrap.php';
needs_auth();
require_once __DIR__.'/app/reports_v668.php';
$type=(string)($_GET['type']??'');
$format=(string)($_GET['format']??'csv');
if(!in_array($type,['stocks','ledger'],true)||!in_array($format,['csv','xlsx','print'],true)){
    http_response_code(400);exit('Invalid report type or format.');
}
try {
    $spec=rs8_export_spec($type,$_GET);
    if($format==='xlsx')rs8_export_xlsx($spec);
    if($format==='print')rs8_export_print($spec);
    rs8_export_csv($spec);
}catch(Throwable $e){
    // Keep SQL details and server paths out of the browser; support can find
    // the exact exception using this short ID in the Hostinger PHP error log.
    try {$errorRef=strtoupper(bin2hex(random_bytes(4)));} catch(Throwable $ignored) {$errorRef='EXPORT';}
    error_log('RS8 EXPORT ['.$errorRef.'] '.get_class($e).': '.$e->getMessage());
    if(!headers_sent())http_response_code(500);
    exit('Report export failed (reference '.$errorRef.'). Please share this reference with Admin to check the PHP error log.');
}
