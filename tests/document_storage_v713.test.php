<?php
declare(strict_types=1);
require_once __DIR__.'/../app/document_storage_v713.php';
function check713(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}
function reject713(callable $fn): void {try{$fn();}catch(RuntimeException $e){return;}throw new LogicException('Expected rejection');}
$root=sys_get_temp_dir().'/rs8-source-test-'.bin2hex(random_bytes(8));
mkdir($root,0700);mkdir($root.'/uploads',0700);mkdir($root.'/product_imports',0700);mkdir($root.'/opening_imports',0700);
$name='intake_'.str_repeat('a',48).'.pdf';$bytes="%PDF-1.4\n% source fixture\n%%EOF\n";$sha=hash('sha256',$bytes);$size=strlen($bytes);
try{
    $check=static fn()=>rs8_source_inspect('uploads',$name,$sha,$size,'application/pdf',$root);
    check713($check()['state']==='missing','Missing document distinguished');
    reject713(fn()=>rs8_source_restore_exact('uploads',$name,$sha,$size,'application/pdf','different',$root));
    check713($check()['state']==='missing','Wrong upload did not create file');
    rs8_source_restore_exact('uploads',$name,$sha,$size,'application/pdf',$bytes,$root);
    check713($check()['state']==='ready','Exact original restored');
    reject713(fn()=>rs8_source_restore_exact('uploads',$name,$sha,$size,'application/pdf',$bytes,$root));
    $opened=rs8_source_inspect('uploads',$name,$sha,$size,'application/pdf',$root,true,true);
    check713($opened['state']==='ready'&&stream_get_contents($opened['stream'])===$bytes,'Verified stream serves original bytes');fclose($opened['stream']);
    file_put_contents($root.'/uploads/'.$name,str_repeat('x',$size));check713($check()['state']==='checksum_mismatch','Altered same-size file detected');
    file_put_contents($root.'/uploads/'.$name,'x');check713($check()['state']==='size_mismatch','Truncated file detected');
    check713(rs8_source_inspect('uploads','../'.$name,null,null,null,$root)['state']==='invalid_metadata','Traversal rejected');
    $link='link.pdf';symlink($root.'/uploads/'.$name,$root.'/uploads/'.$link);check713(rs8_source_inspect('uploads',$link,null,null,null,$root)['state']==='unsafe_path','Symlink rejected');unlink($root.'/uploads/'.$link);
    $workbook='products-'.str_repeat('b',32).'.xlsx';$bookBytes='archived fixture';$bookSha=hash('sha256',$bookBytes);
    rs8_source_restore_exact('product_imports',$workbook,$bookSha,null,null,$bookBytes,$root);
    check713(rs8_source_inspect('product_imports',$workbook,$bookSha,null,null,$root)['state']==='ready','Archived workbook exact-byte recovery');
    file_put_contents($root.'/uploads/evidence.pdf',$bytes);check713(rs8_source_inspect('uploads','evidence.pdf',null,$size,'application/pdf',$root)['state']==='ready','Legacy supporting attachment opens');
    check713(rs8_source_inspect('uploads','evidence.pdf',null,$size,'image/jpeg',$root)['state']==='type_mismatch','Unexpected MIME rejected');
    echo "PASS: missing, exact recovery, mismatch, no overwrite, verified stream, traversal, symlink, archive and attachment checks.\n";
}finally{foreach(['uploads','opening_imports','product_imports'] as $dir){foreach(glob($root.'/'.$dir.'/*')?:[] as $file)unlink($file);rmdir($root.'/'.$dir);}rmdir($root);}
