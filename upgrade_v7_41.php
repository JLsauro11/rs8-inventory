<?php
declare(strict_types=1);
require_once __DIR__.'/app/bootstrap.php';
header('Cache-Control: private, no-store');
needs_auth();require_role('admin');rs8_maintenance_gate_upgrade_direct();
$messages=[];$errors=[];
try{
    guard_csrf();
    if(req('upgrade_action',40)!=='v741_confirm'||($_POST['backup_complete']??'')!=='yes')throw new RuntimeException('Confirm verified database and storage backups.');
    foreach(['opening_balances','stock_movements'] as $table){
        $col=one("SELECT DATA_TYPE,IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME='document_date'",[$table]);
        if($col&&($col['DATA_TYPE']!=='date'||$col['IS_NULLABLE']!=='YES'))throw new RuntimeException('Unexpected document date column. Contact Admin.');
        if(!$col)db()->exec('ALTER TABLE '.$table.' ADD COLUMN document_date DATE NULL DEFAULT NULL');
    }
    // Source dates are copied only where there is positive evidence. No old
    // count dates are guessed and no quantity, movement ID or posting time is changed.
    // The completion index is created LAST so interrupted migrations remain retryable.
    db()->exec("UPDATE stock_movements m JOIN opening_balances ob ON ob.id=m.source_id SET m.document_date=ob.document_date WHERE m.source_type='opening_balance' AND m.movement_type='opening_balance' AND m.document_date IS NULL AND ob.document_date IS NOT NULL");
    db()->exec("UPDATE stock_movements m JOIN receivings r ON r.id=m.source_id SET m.document_date=r.expected_date WHERE m.source_type='receiving' AND m.movement_type<>'void_reversal' AND m.document_date IS NULL AND r.workflow_mode='prechecked' AND r.expected_date IS NOT NULL AND r.expected_date>'1000-01-01'");
    db()->exec("UPDATE stock_movements m JOIN inventory_adjustments a ON a.id=m.source_id SET m.document_date=a.document_date WHERE m.source_type='adjustment' AND m.movement_type<>'void_reversal' AND m.document_date IS NULL AND a.document_date IS NOT NULL AND a.document_date>'1000-01-01'");
    // Process verified scanned dates in bounded batches, not untrusted JSON in SQL.
    $last=0;
    do{
        $docs=all("SELECT id,direction,record_id,review_json FROM receipt_documents WHERE id>? ORDER BY id LIMIT 200",[$last]);
        foreach($docs as $doc){
            $last=(int)$doc['id'];$date=rs8_reviewed_document_date($doc);
            if($date!==null && in_array($doc['direction'],['receiving','outbound'],true)){
                q("UPDATE stock_movements SET document_date=? WHERE source_type=? AND source_id=? AND movement_type<>'void_reversal' AND document_date IS NULL",[$date,$doc['direction'],(int)$doc['record_id']]);
            }
        }
    }while(count($docs)===200);
    $index=one("SELECT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='stock_movements' AND INDEX_NAME='idx_move_document_date' LIMIT 1");
    if(!$index)db()->exec('ALTER TABLE stock_movements ADD INDEX idx_move_document_date (document_date,created_at,id)');
    if(!rs8_document_dates_schema_ready(true))throw new RuntimeException('Document date schema verification failed.');
    $messages[]='Document date metadata is ready. Stock quantities, original references and posting timestamps were preserved.';
}catch(Throwable $e){error_log('RS8 v7.41 migration: '.$e->getMessage());$errors[]=$e instanceof PDOException?'Database upgrade failed. Check MySQL logs and verified backups before retrying.':$e->getMessage();}
$ready=rs8_document_dates_schema_ready(true);
