<?php
declare(strict_types=1);
function check681(bool $ok,string $name): void {if(!$ok)throw new RuntimeException('FAIL '.$name);echo 'PASS '.$name."\n";}
function u_id():int{return 17;}
require __DIR__.'/../app/product_identity.php';
require __DIR__.'/../app/product_manual_review_v681.php';
$catalog=[
 ['id'=>4,'name'=>'Rs8 Disc Pad Sbp Series Raider Fi (F) Race And Touring Use','is_active'=>1],
 ['id'=>5,'name'=>'Rs8 Max Protector Premium 250ml','is_active'=>1],
 ['id'=>6,'name'=>'Rs8 Hidden Product Legacy 10','is_active'=>0],
];
$_SESSION=[];$_POST=[];
$fields=rs8_manual_review_fields('Rs8 Disc Pad Sbp Series Raider Fi (R) Race And Touring Use','parts',null,3,5,12,2,0,'Count Nov 14');
check681(rs8_manual_review_issue($fields['name'],$catalog)===null,'front/rear variant should be distinct without review');
$fields=rs8_manual_review_fields('Rs8 Max Protector Premum 250ml','oils',12,3,5,12,2,0,'Physical verification');
$issue=rs8_manual_review_issue($fields['name'],$catalog);
check681($issue!==null && $issue['kind']==='possible_duplicate' && $issue['distinct_allowed'] && $issue['product_id']===5,'similar name prompts review with actual Product Master match');
$expires=time()+480;
$_POST=['manual_review_expires'=>(string)$expires,'manual_review_signature'=>rs8_manual_review_signature($fields,$issue,$expires),'manual_review_choice'=>'distinct'];
check681(rs8_manual_review_authorize($fields,$catalog)===$issue,'signed distinct decision accepted for unchanged proposed stock');
$_POST['manual_review_choice']='duplicate';
try {rs8_manual_review_authorize($fields,$catalog);check681(false,'duplicate choice cannot save');}
catch(RuntimeException $e){check681(str_contains($e->getMessage(),'Select Distinct'),'duplicate choice does not create a product');}
$_POST['manual_review_choice']='distinct';
$changed=$fields;$changed['document_date']='2026-11-30';
try {rs8_manual_review_authorize($changed,$catalog);check681(false,'document date tamper');}
catch(RuntimeException $e){check681(str_contains($e->getMessage(),'missing, expired, or changed'),'altered document date invalidates signed decision');}
$changed=$fields;$changed['for_packaging']=9;
try {rs8_manual_review_authorize($changed,$catalog);check681(false,'tamper cannot save');}
catch(RuntimeException $e){check681(str_contains($e->getMessage(),'missing, expired, or changed'),'altered stock invalidates signed decision');}
$changed=$fields;$changed['category']='parts';
try {rs8_manual_review_authorize($changed,$catalog);check681(false,'category tamper');}
catch(RuntimeException $e){check681(str_contains($e->getMessage(),'missing, expired, or changed'),'altered category invalidates signed decision');}
$changed=$fields;$changed['location_id']=4;
try {rs8_manual_review_authorize($changed,$catalog);check681(false,'warehouse tamper');}
catch(RuntimeException $e){check681(str_contains($e->getMessage(),'missing, expired, or changed'),'altered warehouse invalidates signed decision');}
$changed=$fields;$changed['name']='Rs8 Max Protector Premium 250ml';
try {rs8_manual_review_authorize($changed,$catalog);check681(false,'exact identity');}
catch(RuntimeException $e){check681(str_contains($e->getMessage(),'missing, expired, or changed'),'switching to exact match invalidates preview');}
$exactFields=rs8_manual_review_fields('Rs8 Max Protector Premium 250ml','oils',12,3,5,12,2,0,'x');
$exact=rs8_manual_review_issue($exactFields['name'],$catalog);
check681($exact['kind']==='duplicate' && !$exact['distinct_allowed'],'exact same name cannot be approved as distinct');
$_POST=['manual_review_expires'=>(string)$expires,'manual_review_signature'=>rs8_manual_review_signature($exactFields,$exact,$expires),'manual_review_choice'=>'distinct'];
try {rs8_manual_review_authorize($exactFields,$catalog);check681(false,'exact bypass');}
catch(RuntimeException $e){check681(str_contains($e->getMessage(),'already exists'),'signed exact duplicate cannot be approved');}
$archived=rs8_manual_review_issue('Rs8 Hidden Product Legacy 10',$catalog);
check681($archived['kind']==='archived' && !$archived['distinct_allowed'],'archived product cannot be recreated');
$unmatched=rs8_manual_review_fields('Rs8 Brand New Product 9000','parts',null,0,5,0,0,0,'');
$_POST=['manual_review_expires'=>(string)$expires,'manual_review_signature'=>rs8_manual_review_signature($unmatched,null,$expires),'manual_review_choice'=>'no_conflict'];
check681(rs8_manual_review_authorize($unmatched,$catalog)===null,'signed no-match new manual product accepted');
$late=time()-1;
$_POST=['manual_review_expires'=>(string)$late,'manual_review_signature'=>rs8_manual_review_signature($unmatched,null,$late),'manual_review_choice'=>'no_conflict'];
try {rs8_manual_review_authorize($unmatched,$catalog);check681(false,'expired bypass');}
catch(RuntimeException $e){check681(str_contains($e->getMessage(),'missing, expired, or changed'),'expired signature rejected');}
$source=file_get_contents(__DIR__.'/../app/actions.php');
check681(str_contains($source,'$manualIssue=rs8_manual_review_authorize($fields,rs8_catalog_name_candidates());'),'signed manual check runs within stock transaction');
check681(str_contains($source,"audit_event('product_manual_duplicate_verified'"),'distinct review audited');
