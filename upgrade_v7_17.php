<?php
declare(strict_types=1);
/** Additive metadata-only migration; never update historical values or stock. */
require_once __DIR__.'/app/bootstrap.php';
header('Cache-Control: private, no-store');
needs_auth();require_role('admin');rs8_maintenance_gate_upgrade_direct();
$messages=[];$errors=[];
try {
    guard_csrf();
    if(req('upgrade_action',40)!=='v717_confirm'||($_POST['backup_complete']??'')!=='yes')throw new RuntimeException('Confirm verified database and storage backups.');
    if(!rs8_adjustments_schema_ready()||!rs8_replacement_schema_ready())throw new RuntimeException('Complete the preceding database upgrades first.');
    if(!rs8_adjustment_dates_schema_ready()){
        $existing=all("SELECT COLUMN_NAME,DATA_TYPE,IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='inventory_adjustments' AND COLUMN_NAME IN ('document_date','creation_date')");
        $missing=['document_date'=>true,'creation_date'=>true];
        foreach($existing as $column){
            if($column['DATA_TYPE']!=='date'||$column['IS_NULLABLE']!=='YES')throw new RuntimeException('Unexpected adjustment date schema. No upgrade performed.');
            unset($missing[$column['COLUMN_NAME']]);
        }
        $parts=[];foreach(array_keys($missing) as $name)$parts[]='ADD COLUMN '.$name.' DATE NULL DEFAULT NULL';
        if($parts)db()->exec('ALTER TABLE inventory_adjustments '.implode(', ',$parts));
    }
    if(!rs8_adjustment_dates_schema_ready())throw new RuntimeException('Adjustment date schema verification failed.');
    $messages[]='Adjustment date fields are ready. Existing timestamps, stock and historical records were preserved.';
}catch(Throwable $e){error_log('RS8 v7.17 migration: '.$e->getMessage());$errors[]=$e instanceof PDOException?'Database upgrade failed; check MySQL logs and backup before retrying.':$e->getMessage();}
$ready=rs8_adjustment_dates_schema_ready();
