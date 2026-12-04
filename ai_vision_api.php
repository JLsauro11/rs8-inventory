<?php
declare(strict_types=1);
require __DIR__.'/app/bootstrap.php';
require_once __DIR__.'/app/ai_vision_v734.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
try {
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new RS8AIError('POST required.');
    if(!me()){http_response_code(401);echo json_encode(['ok'=>false,'message'=>'Session expired. Sign in again.']);exit;}
    guard_csrf();
    if(!can_transact())throw new RS8AIError('Access denied.','permission');
    $action=$_POST['action']??'';
    if($action==='status')$result=rs8_ai_status();
    elseif($action==='recover'){
        // Authenticated transaction access and CSRF checked above.
        if(function_exists('set_time_limit'))@set_time_limit(60);
        $result=rs8_ai_recover();
    }
    elseif($action==='extract'){
        // On shared hosting each browser request processes at most one provider
        // batch; the client switches automatically only for explicit quota or provider unavailability.
        if(function_exists('set_time_limit'))@set_time_limit(60);
        $result=rs8_ai_extract($_POST,$_FILES);
    }elseif($action==='settings'||$action==='test'||$action==='clear_cache'){
        if(!is_role('admin'))throw new RS8AIError('Admin access required.','permission');
        if($action==='settings'){
            $account=one('SELECT password_hash FROM users WHERE id=? AND role=? AND is_active=1',[(int)me()['id'],'admin']);
            if(!is_string($_POST['admin_password']??null)||strlen($_POST['admin_password'])>256||!$account||!password_verify($_POST['admin_password'],(string)$account['password_hash']))throw new RS8AIError('Current Admin password is incorrect.','permission');
            $result=rs8_ai_save_settings($_POST);
        }elseif($action==='clear_cache'){
            foreach(glob(rs8_ai_dir().'/cache_*.json')?:[] as $file)if(is_file($file))@unlink($file);
            $result=rs8_ai_status();
        }else{
            $id=$_POST['model']??'';
            if(!is_string($id)||!isset(rs8_ai_models()[$id]))throw new RS8AIError('Unknown AI model.');
            if(function_exists('set_time_limit'))@set_time_limit(60);
            rs8_ai_test($id);$result=rs8_ai_status();
        }
    }else throw new RS8AIError('Invalid AI action.');
    echo json_encode(['ok'=>true]+$result,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
}catch(RS8AIError $e){
    http_response_code($e->kind==='permission'?403:($e->kind==='unavailable'?503:422));
    echo json_encode(['ok'=>false,'message'=>$e->getMessage(),'kind'=>$e->kind,'retry_after'=>$e->retryAfter,'allow_failover'=>$e->allowFailover,'provider_minute_quota'=>$e->providerMinuteQuota],JSON_INVALID_UTF8_SUBSTITUTE);
}catch(Throwable $e){
    // Do not log request payloads, raw provider responses, keys or document text.
    error_log('RS8 AI Vision request failed: '.get_class($e));
    http_response_code(422);echo json_encode(['ok'=>false,'message'=>'AI Vision request could not be completed. Check your session, file, storage permissions and provider configuration.','kind'=>'setup']);
}
