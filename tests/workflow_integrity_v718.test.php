<?php
declare(strict_types=1);
require __DIR__.'/../app/workflow_integrity_v718.php';
function rs8_name_match_key(string $s): string{return strtolower(trim(preg_replace('/[^a-z0-9]+/i',' ',$s)));}
function scalar(string $sql,array $args=[]): mixed {return $GLOBALS['lastMovement']??0;}
function one(string $sql,array $args=[]): ?array {
    if(str_contains($sql,'count_snapshot_v718'))return $GLOBALS['marker']??null;
    if(str_contains($sql,'created_at>='))return $GLOBALS['legacyChanged']?['id'=>123]:null;
    if(str_contains($sql,'FROM audits'))return ($GLOBALS['activeAudit']??false)?['id'=>4]:null;
    if(str_contains($sql,'SELECT sha256 FROM receipt_documents'))return $GLOBALS['source']??null;
    if(str_contains($sql,'FROM attachments'))return $GLOBALS['podFile']??null;
    if(str_contains($sql,'SELECT id,active_slot FROM receipt_documents'))return $GLOBALS['scanRecord']??null;
    if(str_contains($sql,"status='pending'"))return $GLOBALS['pendingCancel']??null;
    if(str_contains($sql,"status='approved'"))return $GLOBALS['approvedCancel']??null;
    return null;
}
function all(string $sql,array $args=[]): array {
    if(str_contains($sql,'FROM product_intake_drafts'))return $GLOBALS['drafts']??[];
    if(str_contains($sql,'FROM receivings')||str_contains($sql,'FROM outbounds'))return $GLOBALS['records']??[];
    if(str_contains($sql,'FROM attachments'))return $GLOBALS['files']??[];
    if(str_contains($sql,'pod_evidence_attached_v718'))return $GLOBALS['pods']??[];
    return [];
}
function assert_location_visible(int $id): void {}
function is_role(string ...$roles): bool{return in_array('admin',$roles,true);}
function rs8_packaging_schema_ready(): bool{return true;}
function rs8_intake_schema_ready(): bool{return true;}
function rs8_replacement_schema_ready(): bool{return true;}
function rs8_source_inspect(string $dir,string $name,?string $sha=null,?int $size=null,?string $mime=null): array{return ['state'=>$name==='readable.pdf'?'ready':'missing'];}
function check(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);echo "PASS $message\n";}
check(rs8_v718_ref_key(' INV-RDSPD-003256 ')==rs8_v718_ref_key('inv rdspd 003256'),'reference normalization');
check(rs8_v718_ref_key('IF0001')!==rs8_v718_ref_key('IF0002'),'distinct official reference');
$GLOBALS['marker']=['details'=>'movement=12'];$GLOBALS['lastMovement']=12;
check(rs8_v718_snapshot_current('adjustment',['id'=>1],2,3),'unchanged movement snapshot');
$GLOBALS['lastMovement']=14;
check(!rs8_v718_snapshot_current('adjustment',['id'=>1],2,3),'same quantity with later movement is stale');
$GLOBALS['marker']=null;$GLOBALS['legacyChanged']=false;
check(rs8_v718_snapshot_current('audit',['id'=>2,'created_at'=>'2026-12-02 12:00:00'],2),'legacy unchanged snapshot');
$GLOBALS['legacyChanged']=true;
check(!rs8_v718_snapshot_current('audit',['id'=>2,'created_at'=>'2026-12-02 12:00:00'],2),'legacy changed snapshot');
$GLOBALS['activeAudit']=true;$blocked=false;
try{rs8_v718_assert_single_audit(2);}catch(RuntimeException $e){$blocked=true;}
check($blocked,'duplicate active audit blocked');
$GLOBALS['lastMovement']=4;
check(rs8_v718_return_remaining(1,10,2)===6,'received and posted return quantity deducted');
$GLOBALS['lastMovement']=15;
check(rs8_v718_return_remaining(1,10,2)===0,'returnable stock cannot be negative');
check(rs8_v718_pod_id(1)===0,'no explicit POD marker means delivery blocked');

function rejects(callable $fn,string $label): void {$blocked=false;try{$fn();}catch(RuntimeException){$blocked=true;}check($blocked,$label);}
$GLOBALS['drafts']=[['id'=>7,'document_ref'=>'IF004991','document_sha'=>str_repeat('b',64)]];
rejects(fn()=>rs8_v718_assert_reference('receiving',1,'if-004991',null,0,0,0,true),'manual reference conflicts with pending draft');
rejects(fn()=>rs8_v718_assert_reference('receiving',1,'IF004992',str_repeat('b',64)),'identical file conflicts with pending draft');
check(rs8_v718_assert_reference('receiving',1,'IF004991',str_repeat('b',64),0,7)===0,'approved draft may resume itself');
$GLOBALS['drafts']=[];$GLOBALS['records']=[['id'=>4,'status'=>'posted','expected_ref'=>'IF004991','doc_no'=>'INB-000004']];
rejects(fn()=>rs8_v718_assert_reference('receiving',1,'if004991',null,0,0,0,true),'manual duplicate existing transaction blocked');
rejects(fn()=>rs8_v718_require_unique_posting('receiving',['id'=>5,'location_id'=>1,'expected_ref'=>'IF004991']),'existing duplicate pending posting blocked');
$GLOBALS['records']=[];check(rs8_v718_assert_reference('receiving',1,'IF004992')===0,'new unique reference accepted');
$GLOBALS['records']=[['id'=>4,'status'=>'cancelled','expected_ref'=>'IF004991','doc_no'=>'INB-000004']];
$GLOBALS['approvedCancel']=['id'=>7];
check(rs8_v718_assert_reference('receiving',1,'IF004991',null,0,0,4,true)===4,'explicit cancelled manual replacement accepted');
rejects(fn()=>rs8_v718_assert_reference('receiving',1,'IF004991',null,0,0,9,true),'different replacement ID rejected');
rejects(fn()=>rs8_v718_assert_reference('receiving',1,'IF004992',null,0,0,4,true),'different manual reference rejected');
$GLOBALS['pendingCancel']=['id'=>8];
rejects(fn()=>rs8_v718_assert_reference('receiving',1,'IF004991',null,0,0,4,true),'pending cancellation blocks replacement');
$GLOBALS['pendingCancel']=null;$GLOBALS['scanRecord']=['id'=>2,'active_slot'=>1];
rejects(fn()=>rs8_v718_assert_reference('receiving',1,'IF004991',null,0,0,4,true),'explicit manual mode cannot bypass scanned identity');
$GLOBALS['scanRecord']=null;$GLOBALS['approvedCancel']=null;$GLOBALS['records']=[];
$GLOBALS['files']=[['stored_name'=>'missing.pdf','byte_size'=>1,'mime_type'=>'application/pdf']];
rejects(fn()=>rs8_v718_require_evidence('adjustment',1,'missing'),'database attachment without physical file rejected');
$GLOBALS['files'][]=['stored_name'=>'readable.pdf','byte_size'=>1,'mime_type'=>'application/pdf'];
rs8_v718_require_evidence('adjustment',1,'missing');check(true,'readable evidence accepted');
$hash=str_repeat('c',64);
$GLOBALS['pods']=[['details'=>'attachment=99; sha='.$hash]];
$GLOBALS['podFile']=['stored_name'=>'readable.pdf','byte_size'=>1,'mime_type'=>'application/pdf'];
$GLOBALS['source']=['sha256'=>$hash];check(rs8_v718_pod_id(1)===0,'original invoice hash cannot qualify as POD');
$GLOBALS['source']=['sha256'=>str_repeat('d',64)];check(rs8_v718_pod_id(1)===99,'explicit readable POD accepted');
$GLOBALS['podFile']['stored_name']='missing.pdf';check(rs8_v718_pod_id(1)===0,'missing POD rejected');
