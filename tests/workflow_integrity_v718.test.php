<?php
declare(strict_types=1);
require __DIR__.'/../app/workflow_integrity_v718.php';
function rs8_name_match_key(string $s): string{return strtolower(trim(preg_replace('/[^a-z0-9]+/i',' ',$s)));}
function scalar(string $sql,array $args=[]): mixed {return $GLOBALS['lastMovement']??0;}
function one(string $sql,array $args=[]): ?array {
    if(str_contains($sql,'count_snapshot_v718'))return $GLOBALS['marker']??null;
    if(str_contains($sql,'created_at>='))return $GLOBALS['legacyChanged']?['id'=>123]:null;
    if(str_contains($sql,'FROM audits'))return $GLOBALS['activeAudit']?['id'=>4]:null;
    return null;
}
function all(string $sql,array $args=[]): array {return [];}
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
