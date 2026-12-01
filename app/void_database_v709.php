<?php
declare(strict_types=1);

/** Label database failures without exposing database names, raw SQL or credentials in the UI. */
function rs8_void_db_step_v709(string $step,string $kind,int $id,callable $check,int $product=0,int $bin=0): mixed {
    try{return $check();}
    catch(PDOException $e){
        $state=(string)($e->errorInfo[0]??$e->getCode());
        if(!preg_match('/^[A-Z0-9]{5}$/D',$state))$state='unknown';
        $driver=(string)($e->errorInfo[1]??'');
        $code=$state.(preg_match('/^[0-9]{1,6}$/D',$driver)?'/'.$driver:'');
        $detail=substr(str_replace(["\r","\n"],' ',$e->getMessage()),0,1000);
        error_log('RS8 stock void v7.09 ['.$step.'] source='.$kind.' #'.$id.' product='.$product.' bin='.$bin.' SQLSTATE='.$code.' '.$detail);
        throw new RuntimeException('Database validation failed during '.$step.' (SQLSTATE '.$code.'). No stock changes applied. Reload the preview; if it persists, report this code to Admin.',0,$e);
    }
}

/** Compare typed timestamps directly; do not mix source-type parameters with SQL booleans or subqueries. */
function rs8_void_later_audits_v709(string $kind,int $id,int $product,int $bin,int $last): array {
    if($last<1)throw new RuntimeException('Original posting movement is missing. Stock void blocked.');
    $postedAt=rs8_void_db_step_v709('original posting date',$kind,$id,
        static fn()=>scalar('SELECT created_at FROM stock_movements WHERE id=?',[$last]),$product,$bin);
    if(!is_string($postedAt)||!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,6})?$/D',$postedAt)||str_starts_with($postedAt,'0000-'))throw new RuntimeException('Original posting date is missing or invalid. Stock void blocked.');
    // Same-second or undated approved counts are conservatively reviewed. Never ignore a failed audit lookup.
    $exclude=$kind==='audit'?$id:0;
    return rs8_void_db_step_v709('later physical audits',$kind,$id,static fn()=>all(
        "SELECT a.id,a.audit_no,a.approved_at,al.counted_qty FROM audits a JOIN audit_lines al ON al.audit_id=a.id WHERE a.bin_id=? AND al.product_id=? AND a.status IN ('approved','closed') AND al.counted_qty=al.system_qty AND (a.approved_at>=? OR a.approved_at IS NULL) AND a.id<>? ORDER BY a.approved_at,a.id",
        [$bin,$product,$postedAt,$exclude]),$product,$bin);
}
