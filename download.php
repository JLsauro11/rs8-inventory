<?php
declare(strict_types=1);
require __DIR__.'/app/bootstrap.php';
needs_auth();
try {
    $id=valid_id($_GET['id']??null);
    $file=one('SELECT * FROM attachments WHERE id=?',[$id]);
    if (!$file) {http_response_code(404);exit('Document not found.');}
    $table=['receiving'=>'receivings','outbound'=>'outbounds','return'=>'return_cases','audit'=>'audits','adjustment'=>'inventory_adjustments'][$file['record_type']]??null;
    if (!$table) throw new RuntimeException('Invalid attachment type.');
    assert_entity_visible($table,(int)$file['record_id']);
    $path=__DIR__.'/storage/uploads/'.basename($file['stored_name']);
    if (!is_file($path)) {http_response_code(404);exit('Stored file missing.');}
    $filename=preg_replace('/[\r\n"\\]/','_',basename($file['original_name']));
    header('Content-Type: '.$file['mime_type']);
    header('Content-Disposition: attachment; filename="'.$filename.'"');
    header('Content-Length: '.filesize($path));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    readfile($path);
} catch(Throwable $e) {http_response_code(404);exit('Document not available for this account.');}
