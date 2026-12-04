<?php
declare(strict_types=1);

/** Read and authorize the exact database record before resolving any file name. */
function rs8_source_metadata(string $kind,int $id): array {
    $xlsx='application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    if($kind==='intake'){
        $d=rs8_intake_draft($id);
        $name=(string)$d['document_stored'];
        if(!preg_match('/^intake_[a-f0-9]{48}\.(?:pdf|jpg|png|webp)$/D',$name))$name='';
        return ['directory'=>'uploads','name'=>$name,'display'=>$d['document_name'],'sha'=>(string)$d['document_sha'],'size'=>(int)$d['document_size'],'mime'=>$d['document_mime'],'back'=>url('product_requests',['id'=>$id]),'endpoint'=>'intake_document.php?id='.$id,'inline'=>true];
    }
    if($kind==='attachment'){
        $d=one('SELECT * FROM attachments WHERE id=?',[$id])??throw new RuntimeException('Document not found.');
        $tables=['receiving'=>'receivings','outbound'=>'outbounds','return'=>'return_cases','audit'=>'audits','adjustment'=>'inventory_adjustments'];
        $pages=['receiving'=>'receiving','outbound'=>'releasing','return'=>'returns','audit'=>'audit','adjustment'=>'adjustment'];
        $type=(string)$d['record_type'];
        if(!isset($tables[$type]))throw new RuntimeException('Invalid attachment type.');
        if($type==='adjustment')require_role('admin','warehouse_supervisor');
        assert_entity_visible($tables[$type],(int)$d['record_id']);
        // A completed intake draft explicitly identifies its original attachment.
        // Never guess which other attachment belongs to a receipt hash.
        $sha=null;
        if(in_array($type,['receiving','outbound'],true)&&preg_match('/^intake_[a-f0-9]{48}\.(?:pdf|jpg|png|webp)$/D',(string)$d['stored_name'])&&rs8_intake_schema_ready()){
            $original=one('SELECT document_sha,document_size,document_mime FROM product_intake_drafts WHERE direction=? AND completed_record_id=? AND document_stored=? AND status=? LIMIT 1',[$type,(int)$d['record_id'],$d['stored_name'],'completed']);
            if($original){
                if((int)$original['document_size']!==(int)$d['byte_size']||$original['document_mime']!==$d['mime_type'])throw new RuntimeException('Attachment metadata does not match its original draft.');
                $sha=(string)$original['document_sha'];
            }
        }
        if($sha===null&&in_array($type,['receiving','outbound'],true)&&rs8_packaging_schema_ready())$sha=rs8_v718_receipt_attachment_sha($d);
        return ['directory'=>'uploads','name'=>$d['stored_name'],'display'=>$d['original_name'],'sha'=>$sha,'size'=>(int)$d['byte_size'],'mime'=>$d['mime_type'],'back'=>url($pages[$type],['id'=>(int)$d['record_id']]),'endpoint'=>'download.php?id='.$id,'inline'=>false];
    }
    require_role('admin');
    if($kind==='opening'){
        if(!opening_schema_ready())throw new RuntimeException('Opening source unavailable.');
        $d=one('SELECT * FROM opening_balances WHERE id=?',[$id])??throw new RuntimeException('Document not found.');
        assert_location_visible((int)$d['location_id']);
        $directory='opening_imports';$endpoint='opening_source.php';
    }elseif($kind==='product'){
        if(!bulk_schema_ready())throw new RuntimeException('Product source unavailable.');
        $d=one('SELECT source_filename,stored_file,source_sha256 FROM product_bulk_imports WHERE id=?',[$id])??throw new RuntimeException('Document not found.');
        $directory='product_imports';$endpoint='product_source.php';
    }else throw new RuntimeException('Invalid source type.');
    return ['directory'=>$directory,'name'=>$d['stored_file'],'display'=>$d['source_filename'],'sha'=>(string)$d['source_sha256'],'size'=>null,'mime'=>$xlsx,'back'=>url('products'),'endpoint'=>$endpoint.'?id='.$id,'inline'=>false];
}
function rs8_source_state_label(string $state): string {
    return ['ready'=>'Available','missing'=>'Original file missing from private storage','unreadable'=>'File or storage permissions prevent reading','size_mismatch'=>'File size differs from the saved original','checksum_mismatch'=>'File checksum differs from the saved original','type_mismatch'=>'File format does not match the saved original','invalid_metadata'=>'Stored document metadata is invalid','unsafe_path'=>'Unsafe private storage path'][$state]??'Document unavailable';
}
function rs8_source_notice(?array $m,string $state,string $error=''): never {
    http_response_code($state==='missing'||$m===null?404:409);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
    $back=$m['back']??url('dashboard');
    $admin=is_role('admin');
    ?>
    <!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Document source | RS8 Inventory</title><style>
    *{box-sizing:border-box}body{margin:0;background:#f4f6f9;color:#1f3044;font:15px/1.6 system-ui,sans-serif}main{max-width:680px;margin:48px auto;padding:24px}section{padding:24px;border:1px solid #dce3ec;border-radius:14px;background:#fff}h1{font-size:23px;margin:12px 0}p{margin:12px 0;overflow-wrap:anywhere}.muted{color:#596b80}.status{background:#fff7e9;border:1px solid #ecd7b1;padding:12px;border-radius:8px}.actions{display:flex;flex-wrap:wrap;gap:12px;margin-top:20px}a,button{font:inherit;font-weight:650;text-decoration:none;border-radius:8px;min-height:44px;padding:10px 14px;border:1px solid #cbd5e1;background:#fff;color:#26374c;cursor:pointer}button{background:#c6283e;color:#fff;border-color:#c6283e}form{border-top:1px solid #dce3ec;padding-top:16px;margin-top:20px;display:grid;gap:12px}input[type=file]{max-width:100%;width:100%;padding:10px;border:1px solid #ccd6e0;border-radius:8px}code{overflow-wrap:anywhere}.error{color:#a32636}@media(max-width:520px){main{margin:12px auto;padding:12px}section{padding:16px}.actions>a,button{width:100%;text-align:center}}
    </style></head><body><main><section><strong>RS8 / DOCUMENT SOURCE</strong><h1>Source document unavailable</h1>
    <p class="status" role="status"><?=h(rs8_source_state_label($state))?></p>
    <?php if($m!==null):?>
    <p><strong><?=h($m['display'])?></strong></p><p class="muted">The saved record is still available. Do not create another transaction to recover its original file.</p>
    <?php if($admin&&$state==='missing'):?><p>Restore the unchanged file from your private storage backup to <code><?=h('storage/'.$m['directory'].'/'.$m['name'])?></code>.</p><?php endif;?>
    <?php if($admin&&$state==='missing'&&is_string($m['sha'])&&preg_match('/^[a-f0-9]{64}$/D',$m['sha'])):?>
    <form method="post" enctype="multipart/form-data" action="<?=h($m['endpoint'])?>"><?=csrf()?><input type="hidden" name="restore_original" value="yes"><label for="original">Restore exact original file</label><p class="muted">Only the original bytes matching the saved SHA-256 are accepted. No record, quantity or approval is changed.</p><input id="original" type="file" name="original" accept="<?=$m['directory']==='uploads'?'application/pdf,image/jpeg,image/png,image/webp':'.xlsx'?>" required><button type="submit">Restore original document</button></form>
    <?php elseif($state==='missing'):?><p>Ask Admin to restore the original from the storage backup. Files without a saved checksum cannot be replaced through this screen.</p>
    <?php else:?><p>Ask Admin to review the stored file, permissions and original backup. Existing files will not be overwritten.</p><?php endif;?>
    <?php endif;?>
    <?php if($error!==''):?><p class="error" role="alert"><?=h($error)?></p><?php endif;?>
    <div class="actions"><a href="<?=h($back)?>">&larr; Back to record</a><?php if($m!==null):?><a href="<?=h($m['endpoint'].($m['directory']==='uploads'?'&view=1':''))?>">Retry opening source</a><?php endif;?></div></section></main></body></html>
    <?php exit;
}
function rs8_source_dispatch(string $kind): never {
    needs_auth();
    try{$id=valid_id($_GET['id']??null);$m=rs8_source_metadata($kind,$id);}
    catch(Throwable $e){error_log('RS8 document source lookup ['.$kind.']: '.get_class($e));rs8_source_notice(null,'unavailable');}
    if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
        try{
            require_role('admin');guard_csrf();rs8_acquire_write_lock();
            if(($_POST['restore_original']??'')!=='yes')throw new RuntimeException('Invalid restoration action.');
            $m=rs8_source_metadata($kind,$id);
            if(!is_string($m['sha'])||!preg_match('/^[a-f0-9]{64}$/D',$m['sha']))throw new RuntimeException('No original checksum is available. Restore this file from the private storage backup instead.');
            $f=$_FILES['original']??null;
            if(!is_array($f)||($f['error']??null)!==UPLOAD_ERR_OK||!is_string($f['tmp_name']??null)||!is_uploaded_file($f['tmp_name']))throw new RuntimeException('Select the original file. Check the PHP upload limit.');
            $size=filesize($f['tmp_name']);
            if($size===false||$size<1||$size>10485760)throw new RuntimeException('Restoration upload must be 10 MB or less. Use the original storage backup for larger files.');
            $bytes=file_get_contents($f['tmp_name']);
            if($bytes===false)throw new RuntimeException('Cannot read the selected original file.');
            rs8_source_restore_exact($m['directory'],$m['name'],$m['sha'],$m['size'],$m['mime'],$bytes);
            try{audit_event('source_document_restored_v713',$kind,$id,'Exact original SHA-256 restored to private storage. No stock changes.');}
            catch(Throwable $e){error_log('RS8 source restored; audit event failed ['.$kind.' #'.$id.']: '.get_class($e));}
            header('Location: '.$m['endpoint'].($m['directory']==='uploads'?'&view=1':''),true,303);exit;
        }catch(Throwable $e){
            $state=rs8_source_inspect($m['directory'],$m['name'],$m['sha'],$m['size'],$m['mime'])['state'];
            if($state==='ready'){header('Location: '.$m['endpoint'],true,303);exit;}
            rs8_source_notice($m,$state,$e instanceof RuntimeException&&!($e instanceof PDOException)?$e->getMessage():'Restoration failed. Contact Admin to review the server log.');
        }
    }
    $allowed=['application/pdf','image/jpeg','image/png','image/webp','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];
    if(!in_array($m['mime'],$allowed,true))rs8_source_notice($m,'type_mismatch');
    $check=rs8_source_inspect($m['directory'],$m['name'],$m['sha'],$m['size'],$m['mime'],null,true,true);
    if($check['state']!=='ready'){
        error_log('RS8 source unavailable ['.$kind.' #'.$id.'] '.$check['state']);
        rs8_source_notice($m,$check['state']);
    }
    $name=preg_replace('/[^A-Za-z0-9._ -]/','_',basename((string)$m['display']))?:'source-document';
    $inline=$m['directory']==='uploads'&&($_GET['download']??'')!=='1'&&($m['inline']||($_GET['view']??'')==='1');
    header('Content-Type: '.$m['mime']);
    header('Content-Disposition: '.($inline?'inline':'attachment').'; filename="'.substr($name,0,180).'"');
    header('Content-Length: '.$check['size']);
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: frame-ancestors 'none'; base-uri 'none'");
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    fpassthru($check['stream']);fclose($check['stream']);exit;
}
