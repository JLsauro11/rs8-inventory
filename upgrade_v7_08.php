<?php
declare(strict_types=1);
require_once __DIR__.'/app/bootstrap.php';
header('Cache-Control: private, no-store');
needs_auth();require_role('admin');rs8_maintenance_gate_upgrade_direct();
$messages=[];$errors=[];
try{
    guard_csrf();
    if(req('upgrade_action',40)!=='v708_confirm'||($_POST['backup_complete']??'')!=='yes')throw new RuntimeException('Confirm verified database and storage backups.');
    if(!rs8_v701_schema_ready()||!rs8_packaging_schema_ready())throw new RuntimeException('Complete preceding database upgrades.');
    if(!rs8_replacement_schema_ready()){
        $legacy=(int)scalar("SELECT COUNT(DISTINCT INDEX_NAME) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='receipt_documents' AND NON_UNIQUE=0 AND INDEX_NAME IN ('uq_receipt_ref','uq_receipt_file')");
        $columns=(int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='receipt_documents' AND COLUMN_NAME IN ('active_slot','supersedes_id')");
        if($legacy!==2||$columns!==0)throw new RuntimeException('Unexpected receipt schema. No upgrade performed; inspect indexes before retrying.');
        // One ALTER: never release uniqueness without installing replacement uniqueness.
        db()->exec("ALTER TABLE receipt_documents ADD COLUMN active_slot TINYINT UNSIGNED NULL DEFAULT 1, ADD COLUMN supersedes_id INT UNSIGNED NULL DEFAULT NULL,
            DROP INDEX uq_receipt_ref, DROP INDEX uq_receipt_file,
            ADD UNIQUE KEY uq_receipt_active_ref(direction,location_id,document_ref_key,active_slot),
            ADD UNIQUE KEY uq_receipt_active_file(direction,location_id,sha256,active_slot),
            ADD UNIQUE KEY uq_receipt_supersedes(supersedes_id)");
    }
    if(!rs8_replacement_schema_ready())throw new RuntimeException('Receipt replacement schema verification failed.');
    $messages[]='Receipt revision metadata installed. Original documents, balances and movement history are preserved.';
}catch(Throwable $e){error_log('RS8 v7.08 migration: '.$e->getMessage());$errors[]=$e instanceof PDOException?'Database upgrade failed; check backup and MySQL logs before retrying.':$e->getMessage();}
$ready=rs8_replacement_schema_ready();
