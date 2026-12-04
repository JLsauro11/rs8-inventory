<?php
declare(strict_types=1);
$dir=sys_get_temp_dir().'/rs8-ai-test-'.bin2hex(random_bytes(8));mkdir($dir,0700);
function cfg(string $key,mixed $default=null):mixed{return $key==='install_key'?'local-test-secret-not-for-deployment-123456':$default;}
function rs8_private_storage_dir(string $name):string{global $dir;return $dir;}
function rs8_receipt_assert_reference_type(string $type,string $ref):void{if($type!=='packing_slip'||!preg_match('/^IF\d{6}$/D',$ref))throw new RuntimeException('invalid ref');}
require dirname(__DIR__).'/app/ai_vision_v734.php';
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException('Failed: '.$label);}
function rejects(callable $fn):void{try{$fn();}catch(RuntimeException $e){return;}throw new RuntimeException('Expected rejection');}
try{
 check(count(rs8_ai_models())===4,'model allowlist');
 $secret='mock-key-for-regression-123456';
 $sealed=rs8_ai_seal($secret);check($sealed!==$secret&&rs8_ai_unseal($sealed)===$secret,'credential encryption');
 rs8_ai_save_settings(['approved'=>'yes','gemini_enabled'=>'yes','gemini_key'=>$secret]);
 check(!str_contains(file_get_contents($dir.'/state.json'),$secret),'no plaintext in state');
 check(!str_contains(json_encode(rs8_ai_status()),$secret),'no secret in status');
 $p1=['page'=>1,'kind'=>'items','document_type'=>'packing_slip','reference'=>'IF005227','printed_page'=>1,'printed_total'=>2,'text'=>"Packing Slip\nIF005227\nItem Shipped Units\nExample Part A 110 pc\n1 of 2",'row_count'=>1,'rows'=>[['name'=>'Example Part A','qty'=>110,'unit'=>'pcs','factor'=>1]]];
 $p2=['page'=>2,'kind'=>'header_only','document_type'=>'packing_slip','reference'=>'IF005227','printed_page'=>2,'printed_total'=>2,'text'=>"Packing Slip\nIF005227\n2 of 2",'row_count'=>0,'rows'=>[]];
 $pages=rs8_ai_validate_pages(['pages'=>[$p1,$p2]],1,2,2,'upload');$result=rs8_ai_merge($pages,2,'upload');
 check($result['row_count']===1&&$result['page_count']===2&&$result['rows'][0]['qty']===110,'all page coverage and first product');
 rejects(fn()=>rs8_ai_validate_pages(['pages'=>[$p1]],1,2,2,'upload'));
 $bad=$p1;$bad['row_count']=2;
 $mismatch=rs8_ai_merge(rs8_ai_validate_pages(['pages'=>[$bad,$p2]],1,2,2,'upload'),2,'upload');
 check($mismatch['row_count']===1&&$mismatch['needs_review']>0&&$mismatch['count_mismatches']===[['page'=>1,'declared'=>2,'extracted'=>1]],'disagreement retains rows, count and page');
 $bad=$p1;$bad['rows']=[];rejects(fn()=>rs8_ai_validate_pages(['pages'=>[$bad,$p2]],1,2,2,'upload'));
 $bad=$p1;$bad['row_count']=251;rejects(fn()=>rs8_ai_validate_pages(['pages'=>[$bad,$p2]],1,2,2,'upload'));
 $bad=$p2;$bad['row_count']=1;rejects(fn()=>rs8_ai_validate_pages(['pages'=>[$p1,$bad]],1,2,2,'upload'));
 $bad=$p1;$bad['rows'][0]['qty']='110';rejects(fn()=>rs8_ai_validate_pages(['pages'=>[$bad,$p2]],1,2,2,'upload'));
 $bad=$p2;$bad['printed_page']=1;rejects(fn()=>rs8_ai_validate_pages(['pages'=>[$p1,$bad]],1,2,2,'upload'));
 $bad=$p2;$bad['kind']='unknown';rejects(fn()=>rs8_ai_validate_pages(['pages'=>[$p1,$bad]],1,2,2,'upload'));
 $mixed=$pages;$mixed[1]['reference']='IF005228';rejects(fn()=>rs8_ai_merge($mixed,2,'upload'));
 $file=$dir.'/test-original';file_put_contents($file,'original');$sha=hash_file('sha256',$file);
 $_SESSION=[];$_POST=['receipt_ocr_snapshot'=>$result['text']];
 $_POST['receipt_ai_proof_id']=rs8_ai_grant_proof($sha,'upload',$result);rs8_ai_assert_proof($file,'packing_slip');
 $cleanId=$_POST['receipt_ai_proof_id'];
 $_POST['receipt_ai_proof_id']=rs8_ai_grant_proof($sha,'upload',$mismatch);
 rejects(fn()=>rs8_ai_assert_proof($file,'packing_slip'));
 $_POST['receipt_ai_count_verified']='yes';rs8_ai_assert_proof($file,'packing_slip');
 unset($_POST['receipt_ai_count_verified']);$_POST['receipt_ai_proof_id']=$cleanId;
 rs8_ai_assert_proof($file,'packing_slip');
 rs8_ai_cache_put($sha,'upload',$mismatch);check(rs8_ai_cache_get($sha,'upload',2)===null,'uncertain result not cached');
 $_POST['receipt_ocr_snapshot'].=' altered';rejects(fn()=>rs8_ai_assert_proof($file,'packing_slip'));
 $_POST['receipt_ocr_snapshot']=$result['text'];file_put_contents($file,'other');rejects(fn()=>rs8_ai_assert_proof($file,'packing_slip'));
 rs8_ai_cache_put($sha,'upload',$result);check(rs8_ai_cache_get($sha,'upload',2)===$result,'identical-file cache');
 check(rs8_ai_cache_get($sha,'upload',1)===null,'cache cannot ignore page count');
 if(extension_loaded('curl')){
   $model='gemini-3.5-flash-lite';
   $value=rs8_ai_call($model,[],'test',1,true,static fn()=>['http'=>200,'retry'=>0,'tokens'=>42,'text'=>'{"ok":true}','complete'=>true]);
   check($value['ok']===true,'mock response');
   check(rs8_ai_status()['models'][0]['usage']['tokens_day']===42,'reported usage');
   rejects(fn()=>rs8_ai_call($model,[],'test',1,true,static fn()=>['http'=>429,'retry'=>30,'tokens'=>null,'text'=>'','complete'=>false]));
   check(rs8_ai_status()['models'][0]['ready']===false,'429 cooldown');
 }
 echo "AI Vision PHP regressions passed.\n";
}finally{foreach(glob($dir.'/*')?:[] as $file)unlink($file);rmdir($dir);}
