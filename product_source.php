<?php
declare(strict_types=1);
require __DIR__.'/app/bootstrap.php';
needs_auth();
require_role('admin');
if (!bulk_schema_ready()) {http_response_code(503);exit('Bulk Upload database upgrade is incomplete.');}
try {
    $id=valid_id($_GET['id']??null);
    $r=one('SELECT source_filename,stored_file,source_sha256 FROM product_bulk_imports WHERE id=?',[$id]);
    if (!$r) throw new RuntimeException('Not found.');
    if (!preg_match('/^products-[a-f0-9]{32}\.xlsx$/D',(string)$r['stored_file'])) throw new RuntimeException('Invalid archived filename.');
    $path=__DIR__.'/storage/product_imports/'.$r['stored_file'];
    if (!is_file($path) || !hash_equals((string)$r['source_sha256'],hash_file('sha256',$path))) throw new RuntimeException('Source proof checksum mismatch.');
    $source=substr(preg_replace('/[\r\n"\\\\]/','_',basename((string)$r['source_filename'])),0,180);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="'.$source.'"');
    header('Content-Length: '.filesize($path));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    readfile($path);
} catch(Throwable $e) {
    http_response_code(404);
    exit('Source workbook is unavailable for this account.');
}
