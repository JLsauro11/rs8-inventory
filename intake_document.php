<?php
declare(strict_types=1);
require __DIR__.'/app/bootstrap.php';
needs_auth();
$id=valid_id($_GET['id']??null);
$d=rs8_intake_draft($id);
$file=(string)$d['document_stored'];
if(!preg_match('/^intake_[a-f0-9]{48}\.(?:pdf|jpg|png|webp)$/D',$file)){http_response_code(404);exit;}
$path=__DIR__.'/storage/uploads/'.$file;
if(!is_file($path)||!hash_equals((string)$d['document_sha'],hash_file('sha256',$path))){http_response_code(404);exit('Source document not available.');}
$types=['application/pdf','image/jpeg','image/png','image/webp'];
if(!in_array($d['document_mime'],$types,true)){http_response_code(415);exit;}
header('Content-Type: '.$d['document_mime']);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
header('Content-Security-Policy: sandbox');
header('Content-Disposition: inline; filename="source-document.'.pathinfo($file,PATHINFO_EXTENSION).'"');
header('Content-Length: '.filesize($path));
readfile($path);
