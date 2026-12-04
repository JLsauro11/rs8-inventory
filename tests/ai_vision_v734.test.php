<?php
declare(strict_types=1);
$dir=sys_get_temp_dir().'/rs8-ai-test-'.bin2hex(random_bytes(8));mkdir($dir,0700);
function cfg(string $key,mixed $default=null):mixed{return $key==='install_key'?'local-test-secret-not-for-deployment-123456':$default;}
function rs8_private_storage_dir(string $name):string{global $dir;return $dir;}
function rs8_receipt_assert_reference_type(string $type,string $ref):void{
    $pattern=match($type){'packing_slip'=>'/^IF[0-9]{4,9}$/D','invoice'=>'/^INV-(?:RDSPD|RS8)-[0-9]{4,12}$/D',default=>null};
    if($pattern===null||!preg_match($pattern,$ref))throw new RuntimeException('invalid ref');
}
require dirname(__DIR__).'/app/ai_vision_v734.php';
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException('Failed: '.$label);}
function rejects(callable $fn):void{try{$fn();}catch(RuntimeException $e){return;}throw new RuntimeException('Expected rejection');}
try{
 check(array_keys(rs8_ai_models())===['gemini-3.5-flash-lite','gemini-3.1-flash-lite','gemini-3.6-flash','gemini-3-flash-preview','gemini-3.8-flash','qwen/qwen3.8-27b'],'Gemini-first production priority');
 $promotedIds=['gemini-3.6-flash','gemini-3-flash-preview'];
 $removedIds=['gemini-2.5-flash-lite','gemini-4-hydrogen'];
 foreach($removedIds as $id){
   check(!isset(rs8_ai_models()[$id]),'retired model not allowed');
   rejects(fn()=>rs8_ai_test($id));
   rejects(fn()=>rs8_ai_extract(['model'=>$id],[]));
 }
 // Old saved health and usage must not resurrect a retired model.
 rs8_ai_state(static function(array &$s)use($removedIds):void{
   foreach($removedIds as $id){$s['health'][$id]='API responded';$s['health_verified'][$id]=true;$s['events'][$id]=[['id'=>'historical-test','time'=>time(),'tokens'=>12,'reported'=>true]];}
 });
 foreach($removedIds as $id){
   check(!in_array($id,array_column(rs8_ai_status()['models'],'id'),true),'retired model hidden despite saved history');
 }
 check(rs8_ai_state(static fn(array &$s):bool=>isset($s['events']['gemini-4-hydrogen'][0]),false),'retired model history preserved');
 foreach($promotedIds as $id){
   check(empty(rs8_ai_models()[$id]['trial_only']),'promoted candidate is automatic');
   rejects(fn()=>rs8_ai_extract(['model'=>$id,'trial_model'=>'yes'],[]));
 }
 // Validate the exact REST generation configuration, including unchanged
 // production scan parameters and the retained candidates.
 check(rs8_ai_gemini_config('gemini-3.6-flash',4096,true)['thinkingConfig']===['thinkingLevel'=>'MINIMAL'],'3.6 minimal test thinking');
 check(rs8_ai_gemini_config('gemini-3-flash-preview',4096,true)['thinkingConfig']===['thinkingLevel'=>'MINIMAL'],'3 flash minimal test thinking');
 check(rs8_ai_gemini_config('gemini-3.6-flash',16000)===['responseMimeType'=>'application/json','maxOutputTokens'=>16000],'production extraction unchanged');
 check(!isset(rs8_ai_gemini_config('gemini-3.5-flash-lite',128,true)['thinkingConfig']),'existing primary test unchanged');
 $secret='mock-key-for-regression-123456';
 $sealed=rs8_ai_seal($secret);check($sealed!==$secret&&rs8_ai_unseal($sealed)===$secret,'credential encryption');
 rs8_ai_save_settings(['approved'=>'yes','gemini_enabled'=>'yes','gemini_key'=>$secret]);
 check(!str_contains(file_get_contents($dir.'/state.json'),$secret),'no plaintext in state');
 check(!str_contains(json_encode(rs8_ai_status()),$secret),'no secret in status');
 $p1=['page'=>1,'kind'=>'items','document_type'=>'packing_slip','reference'=>'IF005227','printed_page'=>1,'printed_total'=>2,'text'=>"Packing Slip\nIF005227\nItem Shipped Units\nExample Part A 110 pc\n1 of 2",'row_count'=>1,'rows'=>[['name'=>'Example Part A','qty'=>110,'unit'=>'pcs','factor'=>1]]];
 $p2=['page'=>2,'kind'=>'header_only','document_type'=>'packing_slip','reference'=>'IF005227','printed_page'=>2,'printed_total'=>2,'text'=>"Packing Slip\nIF005227\n2 of 2",'row_count'=>0,'rows'=>[]];
 $pages=rs8_ai_validate_pages(['pages'=>[$p1,$p2]],1,2,2,'upload');$result=rs8_ai_merge($pages,2,'upload');
 check($result['row_count']===1&&$result['page_count']===2&&$result['rows'][0]['qty']===110,'all page coverage and first product');
 // Decorated invoice numbers from photographed or uploaded originals
 // normalize only the printed marker, not the family or any digits.
 $invoiceMarker=['page'=>1,'kind'=>'items','document_type'=>'invoice','reference'=>'#INV-RDSPD-000123','printed_page'=>1,'printed_total'=>1,'text'=>"#INV-RDSPD-000123\nBill To\nExample Customer\nQuantity Item Unit Price Amount\n1 Example Part A\n1 of 1",'row_count'=>1,'rows'=>[['name'=>'Example Part A','qty'=>1,'unit'=>'pcs','factor'=>1]]];
 foreach(['upload','camera'] as $source){
   $inv=rs8_ai_merge(rs8_ai_validate_pages(['pages'=>[$invoiceMarker]],1,1,1,$source),1,$source);
   check($inv['reference']==='INV-RDSPD-000123'&&$inv['text']===$invoiceMarker['text']&&$inv['row_count']===1,'normalize invoice marker without changing source or quantity');
 }
 check(rs8_ai_document_reference('# INV-RS8-000123','invoice','INV - RS8 - 000123')==='INV-RS8-000123','spacing and RS8 family preserved');
 check(rs8_ai_document_reference('#INV-RDSPD-000123','printed_delivery','#INV-RDSPD-000123')==='INV-RDSPD-000123','printed delivery marker');
 foreach(['##INV-RDSPD-000123','#INV-RDSPD-123','#INV-OTHER-000123','#INV-RDSPD-00O123','#INV-RDSPD-000123 extra','#INV-RDSPD-000123-45','#'] as $wrong)
   rejects(fn()=>rs8_ai_document_reference($wrong,'invoice',$wrong));
 rejects(fn()=>rs8_ai_document_reference('#INV-RS8-000123','printed_delivery','#INV-RS8-000123'));
 rejects(fn()=>rs8_ai_document_reference('#INV-RDSPD-000123','invoice','#INV-RDSPD-0001234'));
 rejects(fn()=>rs8_ai_document_reference('#INV-RDSPD-000123','invoice','#INV-RDSPD-000124'));
 rejects(fn()=>rs8_ai_document_reference('#INV-RDSPD-000123','invoice','NOTINV-RDSPD-000123'));
 // A single image is one physical attachment regardless of its
 // printed original numbering. Keep a review requirement, not a PDF error.
 $firstOnly=$invoiceMarker;$firstOnly['printed_total']=2;$firstOnly['text']=str_replace('1 of 1','1 of 2',$firstOnly['text']);
 foreach(['upload','camera'] as $source){
   $imageResult=rs8_ai_merge(rs8_ai_validate_pages(['pages'=>[$firstOnly]],1,1,1,$source,true),1,$source);
   check($imageResult['page_count']===1&&$imageResult['row_count']===1&&$imageResult['reference']==='INV-RDSPD-000123'&&$imageResult['image_page_review']===['page'=>1,'total'=>2]&&$imageResult['needs_review']===0,'single image scans without a false count-review flag');
   rejects(fn()=>rs8_ai_validate_pages(['pages'=>[$firstOnly]],1,1,1,$source)); // same data as a truncated PDF
 }
 $missingMeta=$firstOnly;$missingMeta['printed_page']=$missingMeta['printed_total']=null;
 $imageText=rs8_ai_merge(rs8_ai_validate_pages(['pages'=>[$missingMeta]],1,1,1,'upload',true),1,'upload');
 check($imageText['image_page_review']===['page'=>1,'total'=>2],'text footer supplies original page metadata');
 rejects(fn()=>rs8_ai_validate_pages(['pages'=>[$missingMeta]],1,1,1,'upload'));
 $later=$firstOnly;$later['printed_page']=2;$later['text']=str_replace('1 of 2','2 of 2',$later['text']);
 $laterResult=rs8_ai_merge(rs8_ai_validate_pages(['pages'=>[$later]],1,1,1,'camera',true),1,'camera');
 check($laterResult['image_page_review']===['page'=>2,'total'=>2]&&$laterResult['rows'][0]['page']===1,'printed page 2 retains physical attachment index 1');
 $badMarker=$later;$badMarker['printed_page']=3;rejects(fn()=>rs8_ai_validate_pages(['pages'=>[$badMarker]],1,1,1,'camera',true));
 $badMarker=$firstOnly;$badMarker['text']=str_replace('1 of 2','2 of 2',$badMarker['text']);rejects(fn()=>rs8_ai_validate_pages(['pages'=>[$badMarker]],1,1,1,'upload',true));
 rejects(fn()=>rs8_ai_validate_pages(['pages'=>[$firstOnly]],1,1,2,'upload',true));
 $single=rs8_ai_merge(rs8_ai_validate_pages(['pages'=>[$invoiceMarker]],1,1,1,'upload',true),1,'upload');
 check(empty($single['image_page_review']),'ordinary single page image needs no extra review');
 $packingImage=rs8_ai_merge(rs8_ai_validate_pages(['pages'=>[$p1]],1,1,1,'upload',true),1,'upload');
 check($packingImage['image_page_review']===['page'=>1,'total'=>2],'packing slip image gets the same review guard');
 $second=['page'=>2,'kind'=>'summary_only','document_type'=>'invoice','reference'=>'INV-RDSPD-000123','printed_page'=>2,'printed_total'=>2,'text'=>"#INV-RDSPD-000123\nGrand Total 100\n2 of 2",'row_count'=>0,'rows'=>[]];
 $twoPages=rs8_ai_merge(rs8_ai_validate_pages(['pages'=>[$firstOnly,$second]],1,2,2,'upload'),2,'upload');
 check($twoPages['reference']==='INV-RDSPD-000123'&&$twoPages['page_count']===2&&$twoPages['row_count']===1,'complete invoice accepted across both pages');
 $wrongSecond=$second;$wrongSecond['reference']='INV-RDSPD-000124';$wrongSecond['text']=str_replace('000123','000124',$wrongSecond['text']);
 rejects(fn()=>rs8_ai_merge(rs8_ai_validate_pages(['pages'=>[$firstOnly,$wrongSecond]],1,2,2,'upload'),2,'upload'));
 // A real header-only page mislabeled by the model as summary_only.
 $header=$p2;$header['kind']='summary_only';
 $header['text']="Packing Slip\nIF005227\nRS8 Moto Corp\nTO-RS8-000478\n11/12/2026\n2 of 2";
 $p1full=$p1;$p1full['text']="Packing Slip\nIF005227\nRS8 Moto Corp\nTO-RS8-000478\n11/12/2026\nItem Shipped Units\nExample Part A 110 pc\n1 of 2";
 $corrected=rs8_ai_merge(rs8_ai_validate_pages(['pages'=>[$p1full,$header]],1,2,2,'upload'),2,'upload');
 check($corrected['reclassified_header_pages']===[2]&&$corrected['page_counts']===[1,0]&&$corrected['row_count']===1,'mislabeled summary remains zero-row continuation');
 $unknown=$header;$unknown['document_type']='unknown';$unknown['printed_page']=$unknown['printed_total']=null;
 $correctedUnknown=rs8_ai_merge(rs8_ai_validate_pages(['pages'=>[$p1full,$unknown]],1,2,2,'upload'),2,'upload');
 check($correctedUnknown['reclassified_header_pages']===[2],'visible footer recovers omitted metadata');
 foreach(["\nItem Shipped Units","\nGrand Total 999","\nQuantity 110","\nInvoice"] as $extra){
   $invalid=$header;$invalid['text'].=$extra;rejects(fn()=>rs8_ai_validate_pages(['pages'=>[$p1full,$invalid]],1,2,2,'upload'));
 }
 $invalid=$header;$invalid['rows']=$p1['rows'];$invalid['row_count']=1;rejects(fn()=>rs8_ai_validate_pages(['pages'=>[$p1full,$invalid]],1,2,2,'upload'));
 $invalid=$header;$invalid['printed_page']=1;rejects(fn()=>rs8_ai_validate_pages(['pages'=>[$p1full,$invalid]],1,2,2,'upload'));
 $invalid=$header;$invalid['reference']='IF005228';$invalid['text']=str_replace('IF005227','IF005228',$invalid['text']);
 rejects(fn()=>rs8_ai_merge(rs8_ai_validate_pages(['pages'=>[$p1full,$invalid]],1,2,2,'upload'),2,'upload'));
 $invalid=$header;$invalid['kind']='unknown';rejects(fn()=>rs8_ai_validate_pages(['pages'=>[$p1full,$invalid]],1,2,2,'upload'));
 $invalid=$header;$invalid['printed_page']=$invalid['printed_total']=null;$invalid['text']=str_replace('2 of 2','',$invalid['text']);
 rejects(fn()=>rs8_ai_validate_pages(['pages'=>[$p1full,$invalid]],1,2,2,'upload'));
 $invalid=$header;$invalid['document_type']='invoice';$invalid['reference']='INV-RS8-123456';$invalid['text']="Sales Invoice\nINV-RS8-123456\nGrand Total 100\n2 of 2";
 $validInvoiceSummary=rs8_ai_validate_pages(['pages'=>[$invalid]],2,1,2,'upload');
 check($validInvoiceSummary[0]['kind']==='summary_only'&&!$validInvoiceSummary[0]['reclassified_header'],'invoice summaries unchanged');

 rejects(fn()=>rs8_ai_validate_pages(['pages'=>[$p1]],1,2,2,'upload'));
 $bad=$p1;$bad['row_count']=2;
 $mismatch=rs8_ai_merge(rs8_ai_validate_pages(['pages'=>[$bad,$p2]],1,2,2,'upload'),2,'upload');
 check($mismatch['row_count']===1&&$mismatch['needs_review']>0&&$mismatch['count_mismatches']===[['page'=>1,'declared'=>2,'extracted'=>1]],'disagreement retains rows, count and page');
 $bad=$p1;$bad['rows']=[];rejects(fn()=>rs8_ai_validate_pages(['pages'=>[$bad,$p2]],1,2,2,'upload'));
 $bad=$p1;$bad['row_count']=251;rejects(fn()=>rs8_ai_validate_pages(['pages'=>[$bad,$p2]],1,2,2,'upload'));
 $bad=$p2;$bad['row_count']=1;rejects(fn()=>rs8_ai_validate_pages(['pages'=>[$p1,$bad]],1,2,2,'upload'));
 // Explicit equivalent unit aliases must survive the actual server parser.
 foreach(['pc','PC','pcs','PCS.',' piece ','PIECES','pc.'] as $alias){
   $v=$p1;$v['rows'][0]['unit']=$alias;$v['rows'][0]['factor']='1';
   $r=rs8_ai_merge(rs8_ai_validate_pages(['pages'=>[$v,$p2]],1,2,2,'upload'),2,'upload');
   check($r['rows'][0]['unit']==='pcs'&&$r['rows'][0]['factor']===1&&$r['needs_review']===0,'pcs alias '.$alias);
 }
 foreach(['BOX','Boxes','bx.'] as $alias){
   $v=$p1;$v['rows'][0]['unit']=$alias;$v['rows'][0]['factor']='12';
   $r=rs8_ai_merge(rs8_ai_validate_pages(['pages'=>[$v,$p2]],1,2,2,'upload'),2,'upload');
   check($r['rows'][0]['unit']==='box'&&$r['rows'][0]['factor']===12&&$r['needs_review']===0,'box alias '.$alias);
 }
 foreach(['SET','PAIR','PACK','carton','pc/box','12 pcs',null,['pc']] as $alias){
   $v=$p1;$v['rows'][0]['unit']=$alias;$v['rows'][0]['factor']=12;
   $r=rs8_ai_merge(rs8_ai_validate_pages(['pages'=>[$v,$p2]],1,2,2,'upload'),2,'upload');
   check($r['rows'][0]['unit']===''&&$r['rows'][0]['factor']===null&&$r['rows'][0]['unit_needs_review']&&$r['needs_review']>0,'unknown unit must stay unassigned');
 }
 check(rs8_ai_unit('','invoice')===['unit'=>'','unit_needs_review'=>false],'invoice no printed unit retains category suggestion');
 check(rs8_ai_unit('SET','invoice')===['unit'=>'','unit_needs_review'=>true],'explicit unknown invoice unit requires manual selection');
 $bad=$p1;$bad['rows'][0]['qty']='110';$v=rs8_ai_validate_pages(['pages'=>[$bad,$p2]],1,2,2,'upload');
 check($v[0]['rows'][0]['qty']===110,'exact integer string');
 foreach(['1,19','110.5','1e2','-110','110 PCS',0,-1,1.5,1000000000] as $invalid){
   $bad=$p1;$bad['rows'][0]['qty']=$invalid;rejects(fn()=>rs8_ai_validate_pages(['pages'=>[$bad,$p2]],1,2,2,'upload'));
 }
 // Screenshot-derived simulated AI response: ten physical rows, pc as printed.
 // These are test fixtures only, never used by production extraction.
 $sample=$p1;$sample['printed_total']=1;$sample['text']="Packing Slip\nIF005227\nTO-RS8-000478\n11/12/2026\nItem Shipped Units";
 $names=['1000rpm Beat Fi','1200rpm Beat Fi','1200rpm Pcx/Adv','1000rpm Mio','1500rpm Mio','1000rpm N-Max / Aerox / M3','1200rpm N-Max / Aerox / M3','1500rpm N-Max / Aerox / M3','1800rpm N-Max / Aerox / M3','1200rpm Xmax'];
 $quantities=[110,110,'1,190',550,550,'1,656','1,430','1,430',220,33];
 $sample['rows']=[];
 foreach($names as $i=>$name){
   $name='Rs8 Center Spring '.$name;$sample['text'].="\n".$name.' '.$quantities[$i]." pc\n".$name;
   $sample['rows'][]=['name'=>$name,'qty'=>$quantities[$i],'unit'=>'pc','factor'=>'1'];
 }
 $sample['row_count']=count($sample['rows']);$sample['text'].="\n1 of 1";
 $decoded=rs8_ai_merge(rs8_ai_validate_pages(['pages'=>[$sample]],1,1,1,'upload'),1,'upload');
 check($decoded['row_count']===10&&array_sum(array_column($decoded['rows'],'qty'))===7279&&$decoded['needs_review']===0&&$decoded['rows'][0]['qty']===110,'IF005227 simulated PC units, all ten rows and exact quantity');
 foreach($decoded['rows'] as $row)check($row['unit']==='pcs'&&$row['factor']===1,'no box multiplication');
 rs8_ai_cache_put(hash('sha256','review-unit'),'upload',$r);
 check(rs8_ai_cache_get(hash('sha256','review-unit'),'upload',2)===null,'unknown-unit result must not be cached');
 $bad=$p2;$bad['printed_page']=1;rejects(fn()=>rs8_ai_validate_pages(['pages'=>[$p1,$bad]],1,2,2,'upload'));
 $bad=$p2;$bad['kind']='unknown';rejects(fn()=>rs8_ai_validate_pages(['pages'=>[$p1,$bad]],1,2,2,'upload'));
 $mixed=$pages;$mixed[1]['reference']='IF005228';rejects(fn()=>rs8_ai_merge($mixed,2,'upload'));
 $file=$dir.'/test-original';file_put_contents($file,'original');$sha=hash_file('sha256',$file);
 $_SESSION=[];$_POST=['receipt_ocr_snapshot'=>$result['text']];
 $_POST['receipt_ai_proof_id']=rs8_ai_grant_proof($sha,'upload',$result);rs8_ai_assert_proof($file,'packing_slip');
 $cleanId=$_POST['receipt_ai_proof_id'];
 $_POST['receipt_ocr_snapshot']=$imageResult['text'];
 $_POST['receipt_ai_proof_id']=rs8_ai_grant_proof($sha,'camera',$imageResult);
 rejects(fn()=>rs8_ai_assert_proof($file,'invoice'));
 // A clean image count uses only the existing final all-items/pages confirmation.
 $_POST['receipt_document_line_count']='1';
 $_POST['receipt_pages_verified']='yes';rs8_ai_assert_proof($file,'invoice');
 // A real discrepancy on an image must still require a manual recount,
 // and cannot use the PDF count bypass.
 $imageConflict=$firstOnly;$imageConflict['row_count']=2;
 $imageMismatch=rs8_ai_merge(rs8_ai_validate_pages(['pages'=>[$imageConflict]],1,1,1,'camera',true),1,'camera');
 check($imageMismatch['needs_review']>0&&count($imageMismatch['count_mismatches'])===1,'actual image count discrepancy retained');
 $_POST['receipt_ai_proof_id']=rs8_ai_grant_proof($sha,'camera',$imageMismatch);
 $_POST['receipt_ai_pdf_count_verified']='1';
 rejects(fn()=>rs8_ai_assert_proof($file,'invoice'));
 $_POST['receipt_ai_count_verified']='yes';unset($_POST['receipt_pages_verified']);
 rejects(fn()=>rs8_ai_assert_proof($file,'invoice'));
 $_POST['receipt_pages_verified']='yes';rs8_ai_assert_proof($file,'invoice');
 unset($_POST['receipt_ai_count_verified'],$_POST['receipt_pages_verified'],$_POST['receipt_ai_pdf_count_verified'],$_POST['receipt_document_line_count']);
 rs8_ai_cache_put($sha,'camera',$imageResult);
 check(rs8_ai_cache_get($sha,'camera',1)===null,'image review is not cached as complete');
 $_POST['receipt_ocr_snapshot']=$result['text'];$_POST['receipt_ai_proof_id']=$cleanId;
 $_POST['receipt_ocr_snapshot']=$corrected['text'];
 $_POST['receipt_ai_proof_id']=rs8_ai_grant_proof($sha,'upload',$corrected,true);
 rejects(fn()=>rs8_ai_assert_proof($file,'packing_slip'));
 $_POST['receipt_pages_verified']='yes';rs8_ai_assert_proof($file,'packing_slip');
 unset($_POST['receipt_pages_verified']);$_POST['receipt_ocr_snapshot']=$result['text'];$_POST['receipt_ai_proof_id']=$cleanId;
 $_POST['receipt_ai_proof_id']=rs8_ai_grant_proof($sha,'upload',$mismatch);
 rejects(fn()=>rs8_ai_assert_proof($file,'packing_slip'));
 $_POST['receipt_ai_count_verified']='yes';rs8_ai_assert_proof($file,'packing_slip');
 unset($_POST['receipt_ai_count_verified']);
 // PDF-only path: same authenticated original, extraction count and final
 // page/count confirmation. A photo proof or different count cannot use it.
 $_POST['receipt_ai_pdf_count_verified']='1';
 $_POST['receipt_document_line_count']='1';
 $_POST['receipt_pages_verified']='yes';
 rejects(fn()=>rs8_ai_assert_proof($file,'packing_slip'));
 $_POST['receipt_ai_proof_id']=rs8_ai_grant_proof($sha,'upload',$mismatch,true);
 rs8_ai_assert_proof($file,'packing_slip');
 $_POST['receipt_document_line_count']='2';rejects(fn()=>rs8_ai_assert_proof($file,'packing_slip'));
 $_POST['receipt_document_line_count']='1';unset($_POST['receipt_pages_verified']);rejects(fn()=>rs8_ai_assert_proof($file,'packing_slip'));
 $_POST['receipt_pages_verified']='yes';$_POST['receipt_ai_pdf_count_verified']='2';rejects(fn()=>rs8_ai_assert_proof($file,'packing_slip'));
 unset($_POST['receipt_ai_pdf_count_verified'],$_POST['receipt_document_line_count'],$_POST['receipt_pages_verified']);
 $_POST['receipt_ai_proof_id']=$cleanId;
 rs8_ai_assert_proof($file,'packing_slip');
 rs8_ai_cache_put($sha,'upload',$mismatch);check(rs8_ai_cache_get($sha,'upload',2)===null,'uncertain result not cached');
 $_POST['receipt_ocr_snapshot'].=' altered';rejects(fn()=>rs8_ai_assert_proof($file,'packing_slip'));
 $_POST['receipt_ocr_snapshot']=$result['text'];file_put_contents($file,'other');rejects(fn()=>rs8_ai_assert_proof($file,'packing_slip'));
 rs8_ai_cache_put($sha,'upload',$result);check(rs8_ai_cache_get($sha,'upload',2)===$result,'identical-file cache');
 check(rs8_ai_cache_get($sha,'upload',1)===null,'cache cannot ignore page count');
 // Only reported tokens count in the RS8 usage display, including old state.
 $groq='qwen/qwen3.8-27b';$now=1700000000;
 check(str_contains(rs8_ai_prompt(2,1,2,'upload'),'"page":2'),'single-page continuation example uses actual index');
 check(str_contains(rs8_ai_incomplete_message('length'),'output token limit reached'),'Groq finish length diagnostic');
 check(str_contains(rs8_ai_incomplete_message('MAX_TOKENS'),'output token limit reached'),'Gemini finish length diagnostic');
 check(!str_contains(rs8_ai_incomplete_message('private arbitrary provider content'),'private'),'unknown finish reason is not exposed');
 $quotaFixture=['events'=>[$groq=>[['time'=>$now-45,'tokens'=>7896,'reported'=>false],['time'=>$now-10,'tokens'=>256,'reported'=>true]]]];
 $quotaUsage=rs8_ai_usage($quotaFixture,$groq,$now);
 check($quotaUsage['tokens_minute']===256&&$quotaUsage['unreported_minute']===1,'estimated legacy reservations excluded');
 check(rs8_ai_duration_seconds('2m59.56s')===180&&rs8_ai_duration_seconds('7.66s')===8&&rs8_ai_duration_seconds('5s bad')===0,'provider reset parsing');
 $headers=['x-ratelimit-limit-requests'=>'1234','x-ratelimit-remaining-requests'=>'123','x-ratelimit-reset-requests'=>'2m59.56s','x-ratelimit-limit-tokens'=>'9000','x-ratelimit-remaining-tokens'=>'0','x-ratelimit-reset-tokens'=>'7.66s'];
 $providerQuota=rs8_ai_groq_quota($headers,$now);
 check($providerQuota['rpd']['limit']===1234&&$providerQuota['tpm']['limit']===9000,'headers map to RPD and TPM only');
 $wait=rs8_ai_quota_wait($providerQuota,$now);
 check($wait['minute']&&$wait['retry_after']===8,'actual provider exhausted tokens');
 check(rs8_ai_quota_wait($providerQuota,$now+8)===null,'provider reset expires');
 check(rs8_ai_quota_wait(rs8_ai_groq_quota(['x-ratelimit-limit-tokens'=>'8000','x-ratelimit-remaining-tokens'=>'1','x-ratelimit-reset-tokens'=>'10s'],$now),$now)===null,'positive remaining not blocked by guessed request size');
 $shown=rs8_ai_display_limits(['provider_quota'=>[$groq=>$providerQuota],'dashboard_limits'=>[$groq=>['rpm'=>40,'tpm'=>7000]]],$groq);
 check($shown['rpm']===40&&$shown['tpm']===9000&&$shown['rpd']===1234&&$shown['limit_sources']['tpm']==='Provider header','provider header overrides dashboard/reference');
 if(extension_loaded('curl')){
   $model='gemini-3.5-flash-lite';
   $badModel='gemini-3.8-flash';
   $statusRow=static fn(string $id):array=>array_column(rs8_ai_status()['models'],null,'id')[$id];
   rs8_ai_call($promotedIds[0],[],'test',1,true,static fn()=>['http'=>200,'retry'=>0,'tokens'=>42,'text'=>'{"ok":true}','complete'=>true]);
   check($statusRow($promotedIds[0])['ready']&&empty($statusRow($promotedIds[0])['trial_only']),'promoted model ready');
   check(rs8_ai_status()['available'],'promoted model alone enables auto scanning');
   // A regular scan reservation no longer needs the connection-test bypass.
   [$ticket,$key,$generation]=rs8_ai_reserve($promotedIds[0],0,false);
   rs8_ai_finish($promotedIds[0],$ticket,12,200,0,$generation);
   check($statusRow($promotedIds[0])['ready'],'normal scan reservation allowed');
   $success=static fn()=>['http'=>200,'retry'=>0,'tokens'=>42,'text'=>'{"ok":true}','complete'=>true];
   $testCap=0;$testFlag=false;
   rejects(static function()use($promotedIds,&$testCap,&$testFlag):void{rs8_ai_call($promotedIds[1],[],'test',1,true,static function($id,$key,$media,$prompt,$cap,$test)use(&$testCap,&$testFlag):array{
       $testCap=$cap;$testFlag=$test;
       return ['http'=>200,'retry'=>0,'tokens'=>12,'text'=>'','complete'=>false,'finish_reason'=>'MAX_TOKENS'];
   });});
   check($testCap===4096&&$testFlag,'higher output cap only for candidate connection test');
   check($statusRow($promotedIds[1])['last_result']==='Test output limit'&&!$statusRow($promotedIds[1])['ready']&&$statusRow($promotedIds[1])['test_ready'],'test truncation is not a rate limit');
   rs8_ai_call($promotedIds[1],[],'test',1,true,$success);
   check($statusRow($promotedIds[1])['ready'],'candidate test can recover without cooldown');
   rejects(fn()=>rs8_ai_call($promotedIds[0],[],'test',1,true,static fn()=>['http'=>404,'retry'=>0,'tokens'=>null,'text'=>'','complete'=>false]));
   check($statusRow($promotedIds[0])['last_result']==='API error 404'&&$statusRow($promotedIds[0])['retry_after']>0,'model access error distinct from quota');
   rejects(fn()=>rs8_ai_call($promotedIds[1],[],'test',1,true,static fn()=>['http'=>503,'retry'=>0,'tokens'=>null,'text'=>'','complete'=>false]));
   check($statusRow($promotedIds[1])['last_result']==='API error 503'&&$statusRow($promotedIds[1])['retry_after']>0,'provider overload distinct from quota');
   check(!rs8_ai_status()['available'],'failed promoted models do not enable automatic scanning');
   check(!$statusRow($badModel)['ready']&&$statusRow($badModel)['test_ready'],'untested model skipped but test enabled');
   rejects(fn()=>rs8_ai_reserve($badModel,1000));
   rs8_ai_call($badModel,[],'test',1,true,$success);
   check($statusRow($badModel)['ready'],'successful test enables model');
   // Simulate the screenshot: an actual network failure remains blocked even
   // after cooldown expiry. Other healthy models must not be affected.
   rejects(fn()=>rs8_ai_call($badModel,[],'extract',1,false,static fn()=>['http'=>0,'retry'=>0,'tokens'=>null,'text'=>'','complete'=>false]));
   check(!$statusRow($badModel)['ready']&&$statusRow($badModel)['last_result']==='Network error','network failure quarantined');
   rs8_ai_state(static function(array &$s)use($badModel):void{$s['cooldown'][$badModel]=time()-1;});
   check(!$statusRow($badModel)['ready']&&$statusRow($badModel)['test_ready'],'cooldown expires without restoring health');
   $called=false;
   try{rs8_ai_call($badModel,[],'extract',1,false,static function()use(&$called){$called=true;throw new LogicException('unexpected request');});}
   catch(RS8AIError $e){check($e->allowFailover,'health guard permits safe auto skip');}
   check(!$called,'no provider dispatch for quarantined model');
   rs8_ai_call($badModel,[],'test',1,true,static fn()=>['http'=>200,'retry'=>0,'tokens'=>5,'text'=>'{"ok":false}','complete'=>true]);
   check(!$statusRow($badModel)['ready'],'HTTP 200 with failed JSON test does not restore model');
   rs8_ai_call($badModel,[],'test',1,true,$success);
   check($statusRow($badModel)['ready'],'successful JSON retest restores model');
   $value=rs8_ai_call($model,[],'test',1,true,static fn()=>['http'=>200,'retry'=>0,'tokens'=>42,'text'=>'{"ok":true}','complete'=>true]);
   check($value['ok']===true,'mock response');
   check(rs8_ai_status()['models'][0]['usage']['tokens_day']===42,'reported usage');
   // A valid transport response can still fail extraction. It must not
   // authorize a second provider attempt.
   $invoke=static function(int $http,bool $complete,string $text,int $retry=0)use($model):RS8AIError{
     try{rs8_ai_call($model,[],'test',1,true,static fn()=>['http'=>$http,'retry'=>$retry,'tokens'=>null,'text'=>$text,'complete'=>$complete]);}
     catch(RS8AIError $e){return $e;}
     throw new RuntimeException('Expected failed request');
   };
   $invalid=$invoke(200,false,'');
   check($invalid->kind==='incomplete'&&!$invalid->allowFailover,'incomplete response stops');
   $invalid=$invoke(200,true,'not JSON');
   check(!$invalid->allowFailover,'invalid JSON stops');
   $limited=$invoke(429,false,'',30);
   check($limited->kind==='unavailable'&&$limited->allowFailover&&$limited->retryAfter===30,'quota failover authorized');
   check(rs8_ai_status()['models'][0]['ready']===false,'429 cooldown');
   rs8_ai_state(static function(array &$s)use($model):void{$s['cooldown'][$model]=time()-1;});
   check(!$statusRow($model)['ready'],'rate limit cannot restore an unverified model');
   rs8_ai_call($model,[],'test',1,true,$success);
   rejects(fn()=>rs8_ai_call($model,[],'extract',1,false,static fn()=>['http'=>429,'retry'=>30,'tokens'=>null,'text'=>'','complete'=>false]));
   rs8_ai_state(static function(array &$s)use($model):void{$s['cooldown'][$model]=time()-1;});
   check($statusRow($model)['ready'],'known healthy model can resume after quota cooldown');
   check($statusRow($badModel)['ready'],'health is isolated per model');
   $failed503=false;
   try{rs8_ai_call($badModel,[],'extract',1,false,static fn()=>['http'=>503,'retry'=>0,'tokens'=>null,'text'=>'','complete'=>false]);}
   catch(RS8AIError $e){$failed503=true;check($e->allowFailover&&$e->retryAfter===300,'definite provider rejection reports five-minute cooldown');}
   check($failed503&&!$statusRow($badModel)['ready']&&$statusRow($badModel)['retry_after']>0,'503 cooldown visible');
   rs8_ai_state(static function(array &$s)use($badModel):void{$s['cooldown'][$badModel]=time()-1;});
   check(!$statusRow($badModel)['ready']&&$statusRow($badModel)['test_ready']&&$statusRow($badModel)['recovery_due'],'expired overload eligible for auto retest, not extraction');
   rs8_ai_state(static function(array &$s)use($promotedIds):void{$s['cooldown'][$promotedIds[1]]=time()+3600;});
   $probes=0;
   $busyProbe=static function($id,$key,$media,$prompt,$max,$test)use(&$probes,$badModel):array{
       ++$probes;check($id===$badModel&&$media===[]&&$test===true,'recovery uses only tiny connection probe');
       check(!rs8_ai_status()['models'][4]['recovery_due'],'atomic lease suppresses duplicate probes');
       rs8_ai_recover(static fn()=>throw new LogicException('duplicate probe'));
       return ['http'=>503,'retry'=>0,'tokens'=>null,'text'=>'','complete'=>false];
   };
   rs8_ai_recover($busyProbe);
   check($probes===1&&$statusRow($badModel)['retry_after']>=599&&$statusRow($badModel)['retry_after']<=600,'second busy response backoff ten minutes');
   rs8_ai_recover($busyProbe);
   check($probes===1,'no premature probe');
   rs8_ai_state(static function(array &$s)use($badModel):void{$s['cooldown'][$badModel]=time()-1;});
   rs8_ai_recover($busyProbe);
   check($probes===2&&$statusRow($badModel)['retry_after']>=899&&$statusRow($badModel)['retry_after']<=900,'third busy response backoff fifteen minutes');
   rs8_ai_state(static function(array &$s)use($badModel):void{$s['cooldown'][$badModel]=time()-1;});
   rs8_ai_recover(static fn()=>['http'=>429,'retry'=>1200,'tokens'=>null,'text'=>'','complete'=>false]);
   check($statusRow($badModel)['recovery_pending']&&!$statusRow($badModel)['ready']&&$statusRow($badModel)['retry_after']>=1199,'honor longer provider quota wait during recovery');
   rs8_ai_state(static function(array &$s)use($badModel):void{$s['cooldown'][$badModel]=time()-1;});
   rs8_ai_recover($success);
   check($statusRow($badModel)['ready']&&!$statusRow($badModel)['recovery_pending'],'successful automatic JSON test restores model');
   check(rs8_ai_state(static fn(array &$s):bool=>empty($s['connection_tests'])&&empty($s['recovery_failures'][$badModel]),false),'successful recovery releases lease and clears backoff');
   check(!$statusRow($promotedIds[0])['recovery_due'],'404 not automatically retried');
   rs8_ai_state(static function(array &$s)use($badModel):void{$s['health'][$badModel]='API error 503';$s['health_verified'][$badModel]=false;$s['cooldown'][$badModel]=time()-1;unset($s['recovery_failures'][$badModel]);});
   check($statusRow($badModel)['recovery_due'],'legacy overload is recoverable');
   rs8_ai_recover($success);
   check($statusRow($badModel)['ready'],'legacy recovery succeeds');
   rs8_ai_save_settings(['approved'=>'yes','gemini_enabled'=>'yes','groq_enabled'=>'yes','groq_key'=>$secret]);
   rs8_ai_call($groq,[],'test',1,true,static fn()=>['http'=>200,'retry'=>0,'tokens'=>256,'text'=>'{"ok":true}','complete'=>true]);
   $sent=0;
   $mock=static function()use(&$sent):array{$sent++;return ['http'=>200,'retry'=>0,'tokens'=>1000,'text'=>'{"pages":[]}','complete'=>true];};
   rs8_ai_call($groq,[[]],'extract',1,false,$mock);
   check($sent===1,'256 prior actual tokens do not reject single-page request');
   check($statusRow($groq)['usage']['tokens_minute']===1256,'usage from provider only');
   $outputCap=0;
   try{
       rs8_ai_call($groq,[[]],'extract',1,false,static function($id,$key,$media,$prompt,$maxOutput)use(&$outputCap):array{
           $outputCap=$maxOutput;
           return ['http'=>200,'retry'=>0,'tokens'=>3500,'text'=>'{"pages":[','complete'=>false,'finish_reason'=>'length'];
       });
       throw new LogicException('Truncated JSON must never be accepted');
   }catch(RS8AIError $e){
       check($e->kind==='incomplete'&&!$e->allowFailover&&str_contains($e->getMessage(),'output token limit reached'),'output truncation stays fail closed');
   }
   check($outputCap===4096&&$statusRow($groq)['health_verified'],'larger per-page output ceiling does not quarantine responding Groq');
   // Even large historic estimates and reference caps cannot manufacture a block.
   rs8_ai_state(static function(array &$s)use($groq):void{$s['events'][$groq][]=['time'=>time(),'tokens'=>999999,'reported'=>false];});
   rs8_ai_call($groq,[[]],'extract',1,false,$mock);
   check($sent===2&&$statusRow($groq)['usage']['unreported_minute']===1,'legacy estimate does not block');
   // A real Groq zero-remaining header with a future reset does block.
   rs8_ai_state(static function(array &$s)use($groq,$headers):void{$s['provider_quota'][$groq]=rs8_ai_groq_quota($headers,time());});
   try{rs8_ai_call($groq,[[]],'extract',1,false,$mock);throw new LogicException('Expected provider quota rejection');}
   catch(RS8AIError $e){check($e->providerMinuteQuota&&$e->allowFailover&&$e->retryAfter>0,'real provider reset guard');}
   check($sent===2&&$statusRow($groq)['health_verified'],'no provider call or health quarantine on actual header guard');
   rs8_ai_state(static function(array &$s)use($groq):void{$s['provider_quota'][$groq]['tpm']['reset_at']=time()-1;});
   rs8_ai_call($groq,[[]],'extract',1,false,$mock);
   check($sent===3,'provider reset allows new scan');
   rs8_ai_save_settings(['approved'=>'yes','gemini_enabled'=>'yes','groq_enabled'=>'yes','quota_limits'=>[$model=>['rpm'=>'12','rpd'=>'345','tpm'=>'234567','tpd'=>'']]]);
   check($statusRow($model)['rpm']===12&&$statusRow($model)['limit_sources']['rpm']==='Admin dashboard','exact dashboard limits can be recorded');
   check($statusRow($groq)['tpm']===9000&&$statusRow($groq)['limit_sources']['tpm']==='Provider header','header limits persist');
 }
 echo "AI Vision PHP regressions passed.\n";
}finally{foreach(glob($dir.'/*')?:[] as $file)unlink($file);rmdir($dir);}
