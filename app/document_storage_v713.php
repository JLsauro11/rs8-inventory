<?php
declare(strict_types=1);

/** Read-only file checks. Never create storage while opening a source. */
function rs8_source_inspect(string $directory,string $name,?string $sha=null,?int $size=null,?string $mime=null,?string $root=null,bool $verify=true,bool $keepStream=false): array {
    $root=$root??dirname(__DIR__).'/storage';
    $patterns=['uploads'=>'/^[A-Za-z0-9][A-Za-z0-9_.-]{0,180}\.(?:pdf|jpe?g|png|webp)$/iD','opening_imports'=>'/^opening-[a-f0-9]{32}\.xlsx$/D','product_imports'=>'/^products-[a-f0-9]{32}\.xlsx$/D'];
    $result=static fn(string $state)=>['state'=>$state,'stream'=>null,'size'=>null];
    if(!isset($patterns[$directory])||!preg_match($patterns[$directory],$name)||($sha!==null&&!preg_match('/^[a-f0-9]{64}$/D',$sha))||($size!==null&&$size<1))return $result('invalid_metadata');
    $folder=$root.'/'.$directory;$path=$folder.'/'.$name;
    clearstatcache(true,$path);
    foreach([$root,$folder,$path] as $entry)if(is_link($entry))return $result('unsafe_path');
    if((file_exists($root)&&!is_dir($root))||(file_exists($folder)&&!is_dir($folder)))return $result('unsafe_path');
    if((is_dir($root)&&!is_readable($root))||(is_dir($folder)&&!is_readable($folder)))return $result('unreadable');
    if(!file_exists($path))return $result('missing');
    if(!is_file($path))return $result('unsafe_path');
    $stream=@fopen($path,'rb');
    if($stream===false)return $result('unreadable');
    $retain=false;
    try{
        if(!flock($stream,LOCK_SH))return $result('unreadable');
        $stat=fstat($stream);$actual=$stat===false?0:(int)$stat['size'];
        if($actual<1||($size!==null&&$actual!==$size))return $result('size_mismatch');
        if($verify&&$sha!==null){
            $ctx=hash_init('sha256');
            if(hash_update_stream($ctx,$stream)!==$actual||!hash_equals($sha,hash_final($ctx)))return $result('checksum_mismatch');
            if(!rewind($stream))return $result('unreadable');
        }
        if($verify&&$mime!==null&&$directory==='uploads'){
            $head=fread($stream,min(8192,$actual));
            if($head===false||!rewind($stream))return $result('unreadable');
            if(!in_array($mime,['application/pdf','image/jpeg','image/png','image/webp'],true)||(new finfo(FILEINFO_MIME_TYPE))->buffer($head)!==$mime)return $result('type_mismatch');
        }
        $retain=$keepStream;
        return ['state'=>'ready','stream'=>$keepStream?$stream:null,'size'=>$actual];
    }finally{if(!$retain)fclose($stream);}
}

/** Only restore the exact original bytes to a missing path, without replacing any file. */
function rs8_source_restore_exact(string $directory,string $name,string $sha,?int $size,?string $mime,string $bytes,?string $root=null): void {
    if(!preg_match('/^[a-f0-9]{64}$/D',$sha)||strlen($bytes)<1||($size!==null&&strlen($bytes)!==$size)||!hash_equals($sha,hash('sha256',$bytes)))throw new RuntimeException('The selected file is not the exact original upload. Choose the original file or its unchanged backup.');
    if($mime!==null&&$directory==='uploads'&&(new finfo(FILEINFO_MIME_TYPE))->buffer(substr($bytes,0,8192))!==$mime)throw new RuntimeException('The original document type does not match.');
    if(rs8_source_inspect($directory,$name,$sha,$size,$mime,$root)['state']!=='missing')throw new RuntimeException('Restoration is allowed only for a missing file. Existing files will not be overwritten.');
    $folder=$root===null?rs8_private_storage_dir($directory):$root.'/'.$directory;
    if(!is_dir($folder)||is_link($folder))throw new RuntimeException('Private storage folder is not available. Check permissions.');
    $path=$folder.'/'.$name;
    $out=@fopen($path,'x+b');
    if($out===false)throw new RuntimeException('Could not create the missing file. Check storage permissions or reload if it was already restored.');
    $done=false;
    try{
        if(!flock($out,LOCK_EX))throw new RuntimeException('Could not lock the restored file.');
        $written=0;$length=strlen($bytes);
        while($written<$length){$n=fwrite($out,substr($bytes,$written));if($n===false||$n===0)throw new RuntimeException('Could not write the full original document.');$written+=$n;}
        if(!fflush($out)||!rewind($out))throw new RuntimeException('Could not verify the restored file.');
        $ctx=hash_init('sha256');
        if(hash_update_stream($ctx,$out)!==$length||!hash_equals($sha,hash_final($ctx)))throw new RuntimeException('Restored document failed checksum verification.');
        @chmod($path,0640);$done=true;
    }finally{fclose($out);if(!$done)@unlink($path);}
}
