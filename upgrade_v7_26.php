<?php
declare(strict_types=1);
require_once __DIR__.'/app/bootstrap.php';
header('Cache-Control: private, no-store');
needs_auth();require_role('admin');rs8_maintenance_gate_upgrade_direct();
$messages=[];$errors=[];
try{
    guard_csrf();
    if(req('upgrade_action',40)!=='v726_confirm'||($_POST['backup_complete']??'')!=='yes')throw new RuntimeException('Confirm verified database and storage backups.');
    if(!rs8_adjustments_schema_ready()||!rs8_adjustment_dates_schema_ready()||!rs8_adjustment_document_schema_ready()||!rs8_void_schema_ready())throw new RuntimeException('Complete preceding upgrades first.');
    $column=one("SELECT DATA_TYPE,COLUMN_TYPE,IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='inventory_adjustments' AND COLUMN_NAME='batch_id'");
    if($column&&($column['DATA_TYPE']!=='int'||!str_contains(strtolower($column['COLUMN_TYPE']),'unsigned')||$column['IS_NULLABLE']!=='YES'))throw new RuntimeException('Unexpected batch ID column. No upgrade performed.');
    $index=all("SELECT COLUMN_NAME,SEQ_IN_INDEX FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='inventory_adjustments' AND INDEX_NAME='idx_adjustment_batch'");
    if($index&&(count($index)!==1||$index[0]['COLUMN_NAME']!=='batch_id'||(int)$index[0]['SEQ_IN_INDEX']!==1))throw new RuntimeException('Unexpected batch index. No upgrade performed.');
    $parts=[];if(!$column)$parts[]='ADD COLUMN batch_id INT UNSIGNED NULL DEFAULT NULL';if(!$index)$parts[]='ADD INDEX idx_adjustment_batch (batch_id)';
    if($parts)db()->exec('ALTER TABLE inventory_adjustments '.implode(', ',$parts));
    if(!rs8_adjustment_batch_schema_ready())throw new RuntimeException('Batch schema verification failed.');
    $messages[]='Batch IDs are ready. Existing records, files and stock movements were preserved.';
}catch(Throwable $err){error_log('RS8 v7.26 migration: '.$err->getMessage());$errors[]=$err instanceof PDOException?'Database upgrade failed. Check MySQL logs and verified backups before retrying.':$err->getMessage();}
$ready=rs8_adjustment_batch_schema_ready();
