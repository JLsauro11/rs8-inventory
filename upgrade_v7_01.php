<?php
/** v7.01: additive transaction reversal and personal notification dismissal metadata. */
declare(strict_types=1);
require_once __DIR__.'/app/bootstrap.php';
header('Cache-Control: private, no-store');
needs_auth();require_role('admin');rs8_maintenance_gate_upgrade_direct();
$messages=[];$errors=[];
try{
    guard_csrf();
    if(req('upgrade_action',40)!=='v701_confirm'||($_POST['backup_complete']??'')!=='yes')throw new RuntimeException('Confirm the full database and document backup first.');
    if(!rs8_notifications_schema_ready()||!rs8_supervisor_schema_ready()||!rs8_three_conditions_schema_ready())throw new RuntimeException('Complete the preceding database upgrades first.');
    // Append ENUM values without removing historical values or changing ordinal positions.
    $enums=[['stock_movements','movement_type','void_reversal'],['cancellation_requests','record_type','transfer']];
    foreach($enums as [$table,$column,$value]){
        $type=(string)scalar('SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?',[$table,$column]);
        if(!preg_match("/^enum\\('[a-z_]+'(?:,'[a-z_]+')*\\)$/iD",$type))throw new RuntimeException('Unexpected legacy enum; migration stopped without touching inventory.');
        if(!str_contains($type,"'".$value."'"))db()->exec('ALTER TABLE '.$table.' MODIFY COLUMN '.$column.' '.substr($type,0,-1).",'".$value."') NOT NULL");
    }
    $columns=[
        ['cancellation_requests','operation',"ENUM('legacy','stock_void') NOT NULL DEFAULT 'legacy'"],
        ['cancellation_requests','requested_status','VARCHAR(24) NULL DEFAULT NULL'],
        ['notification_reads','dismissed_at','DATETIME NULL DEFAULT NULL'],
    ];
    foreach($columns as [$table,$column,$definition]){
        if(!(int)scalar('SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?',[$table,$column]))db()->exec('ALTER TABLE '.$table.' ADD COLUMN '.$column.' '.$definition);
    }
    if(!rs8_v701_schema_ready())throw new RuntimeException('v7.01 schema verification failed; review logs and retry after resolving the issue.');
    $messages[]='v7.01 installed. No stock, original movement, or historical timestamp was changed by the upgrade.';
}catch(Throwable $e){error_log('RS8 v7.01 migration: '.$e->getMessage());$errors[]=$e instanceof PDOException?'Database upgrade failed; verify backup and MySQL logs before retrying.':$e->getMessage();}
$ready=rs8_v701_schema_ready();
