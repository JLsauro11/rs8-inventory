<?php
declare(strict_types=1);
// Exercise the actual replacement authorization functions with a small simulated warehouse/receipt database.
require_once __DIR__.'/../app/receipt_replacement_v708.php';
require_once __DIR__.'/../app/workflow_integrity_v718.php';

function checkReplacement(bool $condition,string $message): void {
    if(!$condition)throw new RuntimeException($message);
    echo "PASS ".$message.PHP_EOL;
}
function rejectReplacement(callable $fn,string $message): void {
    try{$fn();}catch(RuntimeException $e){checkReplacement(true,$message);return;}
    throw new RuntimeException('Expected rejection: '.$message);
}
function is_role(string ...$roles): bool {return in_array($GLOBALS['role'],$roles,true);}
function require_role(string ...$roles): void {
    if(!is_role(...$roles))throw new RuntimeException('Permission denied');
}
function approved_warehouse_id(int $id): bool {return in_array($id,[1,2],true);}
function assert_location_visible(int $id): void {
    if(!is_role('admin')&&$id!==1)throw new RuntimeException('Unassigned warehouse');
}
function warehouse_options(): array {return [['id'=>1,'name'=>'Warehouse OPC'],['id'=>2,'name'=>'Other warehouse']];}
function rs8_packaging_schema_ready(): bool {return true;}
function rs8_intake_schema_ready(): bool {return true;}
function rs8_name_match_key(string $v): string {return strtolower(trim($v));}
function rs8_valid_document_date(string $date): bool {return $date==='2026-11-12';}
function rs8_receipt_recorded_date(int $id): string {return '2026-11-12';}
function h(string $v): string {return htmlspecialchars($v,ENT_QUOTES,'UTF-8');}
function url(string $page,array $query=[]): string {return 'index.php?page='.$page.'&'.http_build_query($query);}
function scalar(string $sql,array $args=[]): int {return 2;}
function one(string $sql,array $args=[]): ?array {
    if(str_contains($sql,'FROM receivings')||str_contains($sql,'FROM outbounds')){
        foreach($GLOBALS['records'] as $r){
            if($r['id']===(int)$args[0]&&(!isset($args[1])||$r['location_id']===(int)$args[1]))return $r;
        }
        return null;
    }
    if(str_contains($sql,'FROM receipt_documents')){
        $s=$GLOBALS['scan'];
        if(!$s||$s['direction']!==($args[0]??null)||$s['location_id']!==($args[1]??null)||$s['record_id']!==($args[2]??null))return null;
        if(str_contains($sql,'active_slot=1')&&$s['active_slot']!==1)return null;
        return $s;
    }
    if(str_contains($sql,'FROM cancellation_requests')){
        if(str_contains($sql,"status='pending'"))return $GLOBALS['pending']?['id'=>9]:null;
        if(str_contains($sql,"status='approved'"))return $GLOBALS['approved']?['id'=>8]:null;
    }
    return null;
}
function all(string $sql,array $args=[]): array {
    if(str_contains($sql,'INFORMATION_SCHEMA.STATISTICS'))return [
        ['INDEX_NAME'=>'uq_receipt_active_ref','cols'=>'direction,location_id,document_ref_key,active_slot'],
        ['INDEX_NAME'=>'uq_receipt_active_file','cols'=>'direction,location_id,sha256,active_slot'],
        ['INDEX_NAME'=>'uq_receipt_supersedes','cols'=>'supersedes_id'],
    ];
    if(str_contains($sql,'FROM receivings')||str_contains($sql,'FROM outbounds')){
        return array_values(array_filter($GLOBALS['records'],fn($r)=>$r['location_id']===(int)$args[0]&&$r['id']!==(int)$args[1]));
    }
    if(str_contains($sql,'FROM receipt_documents')){
        $s=$GLOBALS['scan'];
        return $s&&$s['direction']===($args[0]??null)&&$s['location_id']===($args[1]??null)?[$s]:[];
    }
    return [];
}
foreach(['receiving'=>'receivings','outbound'=>'releasings'] as $direction=>$page){
    $GLOBALS['role']='admin_officer';
    $GLOBALS['scan']=null;
    $GLOBALS['approved']=true;
    $GLOBALS['pending']=false;
    $original=['id'=>27,'location_id'=>1,'status'=>'cancelled','doc_no'=>'DOC-27','expected_ref'=>'IF005251','request_ref'=>'IF005251','supplier'=>'Supplier','customer'=>'Customer','expected_date'=>'2026-11-12'];
    $GLOBALS['records']=[$original];
    $_POST=[];
    checkReplacement(str_contains(rs8_replacement_link($direction,$original),'page='.$page.'&amp;replace_record=27'),"$direction Admin Officer gets replacement action");
    $ctx=rs8_replacement_context($direction,27);
    checkReplacement($ctx['mode']==='manual'&&$ctx['reference']==='IF005251'&&$ctx['warehouse_id']===1,"$direction Admin Officer manual context");
    $_POST=['replacement_context_id'=>'27','manual_replace_confirmed'=>'yes'];
    $target=rs8_replacement_assert_context($direction,1,'manual','IF005251',null);
    checkReplacement($target===27&&rs8_v718_assert_reference($direction,1,'IF005251',null,0,0,$target,true)===27,"$direction Admin Officer manual submission");
    rejectReplacement(fn()=>rs8_replacement_assert_context($direction,1,'manual','WRONG',null),"$direction wrong official reference blocked");
    rejectReplacement(fn()=>rs8_replacement_assert_context($direction,2,'manual','IF005251',null),"$direction changed warehouse blocked");
    rejectReplacement(fn()=>rs8_v718_assert_reference($direction,1,'IF005251',null,0,0,0,true),"$direction bare manual confirmation blocked for Officer");
    $GLOBALS['records'][]=array_replace($original,['id'=>28,'status'=>'counted','doc_no'=>'DOC-28']);
    rejectReplacement(fn()=>rs8_replacement_context($direction,27),"$direction duplicate live record blocked");
    $GLOBALS['records']=[$original];
    $GLOBALS['approved']=false;
    rejectReplacement(fn()=>rs8_replacement_context($direction,27),"$direction unapproved cancellation blocked");
    $GLOBALS['approved']=true;
    $GLOBALS['pending']=true;
    rejectReplacement(fn()=>rs8_replacement_context($direction,27),"$direction pending cancellation blocked");
    $GLOBALS['pending']=false;
    $GLOBALS['records']=[array_replace($original,['location_id'=>2])];
    rejectReplacement(fn()=>rs8_replacement_context($direction,27),"$direction unassigned warehouse blocked");
    checkReplacement(rs8_replacement_link($direction,$GLOBALS['records'][0])==='',"$direction unassigned warehouse hides action");
    $GLOBALS['records']=[$original];
    $GLOBALS['scan']=['id'=>10,'record_id'=>27,'direction'=>$direction,'location_id'=>1,'document_ref'=>'IF005251','document_ref_key'=>'ref-key','sha256'=>'original-sha','active_slot'=>1,'supersedes_id'=>null];
    $_POST=['replacement_context_id'=>'27'];
    checkReplacement(rs8_replacement_context($direction,27)['mode']==='upload',"$direction Admin Officer upload context");
    checkReplacement(rs8_replacement_assert_context($direction,1,'upload','IF005251',['replacement_record_id'=>27])===0,"$direction linked scanned submission context");
    checkReplacement(rs8_replacement_candidate($direction,1,'ref-key','original-sha',27,true)['id']===10,"$direction Admin Officer scanned replacement commit guard");
    rejectReplacement(fn()=>rs8_replacement_candidate($direction,1,'other-ref','other-sha',27),"$direction unrelated scan blocked");
    rejectReplacement(fn()=>rs8_replacement_assert_context($direction,1,'manual','IF005251',null),"$direction original entry mode cannot be switched");
    rejectReplacement(fn()=>rs8_replacement_assert_context($direction,1,'upload','IF005251',['replacement_record_id'=>28]),"$direction mismatched scan link blocked");
    $GLOBALS['scan']['active_slot']=null;
    rejectReplacement(fn()=>rs8_replacement_context($direction,27),"$direction already replaced scan blocked");
    $GLOBALS['scan']['active_slot']=1;
    $GLOBALS['records']=[array_replace($original,['status'=>'dispatched'])];
    rejectReplacement(fn()=>rs8_replacement_context($direction,27),"$direction non-cancelled or DR-only void cannot be replaced");
    $GLOBALS['records']=[$original];
    foreach(['viewer','warehouse_supervisor'] as $role){
        $GLOBALS['role']=$role;
        checkReplacement(rs8_replacement_link($direction,$original)==='',"$direction $role has no replacement action");
        rejectReplacement(fn()=>rs8_replacement_context($direction,27),"$direction $role cannot open replacement context");
        rejectReplacement(fn()=>rs8_replacement_candidate($direction,1,'ref-key','original-sha',27),"$direction $role cannot submit replacement scan");
    }
    $GLOBALS['role']='admin';
    checkReplacement(rs8_replacement_context($direction,27)['mode']==='upload',"$direction Admin still has upload access");
    $GLOBALS['scan']=null;
    checkReplacement(rs8_replacement_context($direction,27)['mode']==='manual',"$direction Admin still has manual access");
}
$widget=file_get_contents(__DIR__.'/../app/receipt_v611.php');
checkReplacement(str_contains($widget,"if(is_role('admin','admin_officer')&&rs8_replacement_schema_ready()):")&&str_contains($widget,'name="replacement_record_id"'), 'Upload form retains replacement ID for Admin Officer');
$posting=file_get_contents(__DIR__.'/../app/prechecked_v659.php');
checkReplacement(str_contains($posting,"if(!is_role('admin','warehouse_supervisor'))return false;"),'Admin Officer still cannot auto-post');
echo "PASS corrected replacement role regression".PHP_EOL;
