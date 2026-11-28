<?php
declare(strict_types=1);
require __DIR__.'/app/bootstrap.php';
needs_auth();
require_role('admin');
if (!opening_schema_ready()) {http_response_code(503);exit('Run database upgrade first.');}
try {
    $id=valid_id($_GET['id']??null);
    $b=one('SELECT * FROM opening_balances WHERE id=?',[$id]);
    if (!$b) throw new RuntimeException('Not found.');
    assert_location_visible((int)$b['location_id']);
    if (!preg_match('/^opening-[a-f0-9]{32}\.xlsx$/D',(string)$b['stored_file'])) throw new RuntimeException('Invalid stored filename.');
    $path=__DIR__.'/storage/opening_imports/'.$b['stored_file'];
    if (!is_file($path) || !hash_equals($b['source_sha256'],hash_file('sha256',$path))) throw new RuntimeException('Archived original XLSX is unavailable or failed checksum.');
    $name=substr(preg_replace('/[\r\n"\\\\]/','_',basename($b['source_filename'])),0,180);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="'.$name.'"');
    header('Content-Length: '.filesize($path));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    readfile($path);
} catch (Throwable $e) {http_response_code(404);exit('Opening balance evidence is unavailable for this account.');}
