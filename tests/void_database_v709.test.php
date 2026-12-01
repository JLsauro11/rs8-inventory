<?php
declare(strict_types=1);
require_once __DIR__.'/../app/void_database_v709.php';
function check709(bool $ok,string $msg): void {if(!$ok)throw new RuntimeException($msg);}
function scalar(string $sql,array $args=[]): mixed {
    check709($sql==='SELECT created_at FROM stock_movements WHERE id=?'&&$args===[1474],'Correct posting lookup');
    return $GLOBALS['postedAt'];
}
function all(string $sql,array $args=[]): array {
    $GLOBALS['auditArgs']=$args;
    check709(substr_count($sql,'?')===count($args),'Prepared parameter count');
    check709(str_contains($sql,'al.counted_qty=al.system_qty')&&str_contains($sql,'a.approved_at IS NULL')&&str_contains($sql,'a.id<>?'),'Conservative audit filters');
    if($GLOBALS['failQuery']){$e=new PDOException('SQL failure contains PRIVATE_DB_NAME');$e->errorInfo=['42S22',1054,'Unknown column'];throw $e;}
    return $GLOBALS['audits'];
}
$GLOBALS['postedAt']='2026-10-21 08:00:00';$GLOBALS['failQuery']=false;$GLOBALS['audits']=[];
check709(rs8_void_later_audits_v709('receiving',21,1,2,1474)===[],'No later audit');
check709($GLOBALS['auditArgs']===[2,1,'2026-10-21 08:00:00',0],'Receiving query excludes no real audit');
$GLOBALS['audits']=[['id'=>7,'audit_no'=>'AUD-000007','approved_at'=>null,'counted_qty'=>0]];
check709(rs8_void_later_audits_v709('audit',6,1,2,1474)===$GLOBALS['audits'],'Later or undated count retained');
check709($GLOBALS['auditArgs'][3]===6,'Exclude only source audit');
$GLOBALS['failQuery']=true;
try{rs8_void_later_audits_v709('receiving',21,1,2,1474);throw new LogicException('Database failure must block approval');}catch(RuntimeException $e){check709(str_contains($e->getMessage(),'later physical audits')&&str_contains($e->getMessage(),'42S22/1054')&&!str_contains($e->getMessage(),'PRIVATE_DB_NAME')&&$e->getPrevious() instanceof PDOException,'Safe diagnostics');}
$GLOBALS['failQuery']=false;$GLOBALS['postedAt']=false;
try{rs8_void_later_audits_v709('receiving',21,1,2,1474);throw new LogicException('Missing source date must block');}catch(RuntimeException $e){check709(str_contains($e->getMessage(),'posting date is missing'),'Missing date is not ignored');}
try{rs8_void_later_audits_v709('receiving',21,1,2,0);throw new LogicException('Missing original movement must block');}catch(RuntimeException $e){check709(str_contains($e->getMessage(),'movement is missing'),'Missing movement is not ignored');}
echo "PASS: v7.09 audit lookup, parameter binding, source exclusion and fail-closed diagnostics.\n";
