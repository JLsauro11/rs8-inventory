<?php
declare(strict_types=1);
// Polling must not prolong the user's idle session.
define('RS8_BACKGROUND_POLL',true);
require __DIR__.'/app/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: private, no-store');
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'){http_response_code(405);echo '{"ok":false}';exit;}
try {
    if(!me()){http_response_code(401);echo '{"ok":false}';exit;}
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    if(!rs8_notifications_schema_ready()){echo json_encode(['ok'=>true,'ready'=>false,'unread'=>0,'items'=>[]]);exit;}
    $unread=array_values(array_filter(rs8_notifications_feed(),static fn($n)=>!$n['read']));
    echo json_encode(['ok'=>true,'ready'=>true,'unread'=>count($unread),'items'=>array_map(static fn($n)=>['key'=>$n['key'],'title'=>$n['title']],$unread)],JSON_INVALID_UTF8_SUBSTITUTE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR);
} catch(Throwable $e){error_log('RS8 notification poll: '.get_class($e).': '.$e->getMessage());http_response_code(503);echo '{"ok":false}';}
