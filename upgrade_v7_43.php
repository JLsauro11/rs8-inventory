<?php
declare(strict_types=1);
require_once __DIR__.'/app/bootstrap.php';
header('Cache-Control: private, no-store');
needs_auth();require_role('admin');rs8_maintenance_gate_upgrade_direct();
$messages=[];$errors=[];
try{
    guard_csrf();
    if(req('upgrade_action',40)!=='v743_confirm'||($_POST['backup_complete']??'')!=='yes')throw new RuntimeException('Confirm verified database and storage backups.');
    if(!rs8_document_dates_schema_ready())throw new RuntimeException('Complete v7.41 first.');
    $col=one("SELECT DATA_TYPE,IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='opening_balance_lines' AND COLUMN_NAME='document_date'");
    if($col&&($col['DATA_TYPE']!=='date'||$col['IS_NULLABLE']!=='YES'))throw new RuntimeException('Unexpected item document date column.');
    if(!$col)db()->exec('ALTER TABLE opening_balance_lines ADD COLUMN document_date DATE NULL DEFAULT NULL');
    // A verified batch date remains the inherited default. No date is guessed.
    // No existing row, quantity, posting timestamp or movement is rewritten by migration.
    if(!rs8_opening_item_dates_schema_ready(true))throw new RuntimeException('Per-item date schema verification failed.');
    $messages[]='Independent Beginning Balance item dates are ready. All existing quantities and posting timestamps were preserved.';
}catch(Throwable $e){error_log('RS8 v7.43 migration: '.$e->getMessage());$errors[]=$e instanceof PDOException?'Database upgrade failed. Check MySQL logs and verified backups before retrying.':$e->getMessage();}
$ready=rs8_opening_item_dates_schema_ready(true);
