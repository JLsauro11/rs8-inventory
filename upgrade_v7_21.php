<?php
declare(strict_types=1);
/** Additive metadata-only migration; never modify historical references or stock. */
require_once __DIR__.'/app/bootstrap.php';
header('Cache-Control: private, no-store');
needs_auth();require_role('admin');rs8_maintenance_gate_upgrade_direct();
$messages=[];$errors=[];
try {
    guard_csrf();
    if(req('upgrade_action',40)!=='v721_confirm'||($_POST['backup_complete']??'')!=='yes')throw new RuntimeException('Confirm verified database and storage backups.');
    if(!rs8_adjustments_schema_ready()||!rs8_adjustment_dates_schema_ready()||!rs8_replacement_schema_ready())throw new RuntimeException('Complete the preceding database upgrades first.');
    if(!rs8_adjustment_document_schema_ready()){
        $existing=one("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='inventory_adjustments' AND COLUMN_NAME='document_number'");
        if($existing)throw new RuntimeException('Unexpected adjustment Document # schema. No upgrade performed.');
        db()->exec('ALTER TABLE inventory_adjustments ADD COLUMN document_number VARCHAR(100) NULL DEFAULT NULL');
    }
    if(!rs8_adjustment_document_schema_ready())throw new RuntimeException('Adjustment Document # schema verification failed.');
    $messages[]='Document # is ready. Historical references, timestamps and stock were preserved.';
}catch(Throwable $e){error_log('RS8 v7.21 migration: '.$e->getMessage());$errors[]=$e instanceof PDOException?'Database upgrade failed; check MySQL logs and backup before retrying.':$e->getMessage();}
$ready=rs8_adjustment_document_schema_ready();
