<?php
declare(strict_types=1);
/** Idempotent audit controls metadata migration; back up the live MySQL database first. */
require __DIR__.'/app/bootstrap.php';
header('Cache-Control: private, no-store');
needs_auth(); require_role('admin');
rs8_maintenance_gate_upgrade_direct();
$completed=[]; $errors=[];
if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
    try {
        guard_csrf();
        if (req('upgrade_action',30)!=='run_v5_9') throw new RuntimeException('Invalid upgrade action.');
        if (!warehouse_schema_ready()) throw new RuntimeException('Complete the warehouse-access migrations first.');
        $enum=(string)scalar("SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='audits' AND COLUMN_NAME='status'");
        if (!str_contains($enum,"'cancelled'")) {
            db()->exec("ALTER TABLE audits MODIFY status ENUM('counting','investigating','pending_approval','approved','closed','cancelled') NOT NULL DEFAULT 'counting'");
            $completed[]='Enabled Cancelled audit status.';
        }
        foreach (['cancel_reason'=>'VARCHAR(500) NULL','cancelled_by'=>'INT UNSIGNED NULL','cancelled_at'=>'DATETIME NULL'] as $col=>$sqlType) {
            $exists=one('SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?',['audits',$col]);
            if (!$exists) {db()->exec('ALTER TABLE audits ADD COLUMN `'.$col.'` '.$sqlType);$completed[]='Added audits.'.$col;}
        }
        $exists=one("SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='audit_lines' AND COLUMN_NAME='is_unexpected'");
        if (!$exists) {
            db()->exec('ALTER TABLE audit_lines ADD COLUMN is_unexpected TINYINT(1) NOT NULL DEFAULT 0');
            // The application originally seeded its snapshot with *positive* stock only.
            // Existing zero-snapshot lines were manually inserted before this migration.
            db()->exec("UPDATE audit_lines l JOIN audits a ON a.id=l.audit_id SET l.is_unexpected=1 WHERE l.system_qty=0 AND a.status IN ('counting','investigating','pending_approval')");
            $completed[]='Tagged manually added zero-stock audit lines; kept original snapshot lines untouched.';
        }
        if (!rs8_audit_controls_schema_ready()) throw new RuntimeException('Migration incomplete. Check the database ALTER privileges.');
        audit_event('migration_v5_9_completed','audit',0,'Audit cancellation and unexpected-row removal enabled; stock balances unchanged');
        $completed[]='Verified audit controls schema; no stock balances or operational transactions changed.';
    } catch (Throwable $e) {
        error_log('RS8 v5.9 upgrade: '.$e);
        $errors[]=$e instanceof PDOException?'Database upgrade failed. Check MySQL ALTER privileges and server logs.':$e->getMessage();
    }
}
$ready=rs8_audit_controls_schema_ready();
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>RS8 v5.9 Audit Update</title><link rel="stylesheet" href="assets/app.css?v=5.9"></head><body class="login-body"><main class="login-wrap"><div class="login-brand"><img src="assets/rs8-wordmark-light.png" alt="RS8"><span>ADMIN DATABASE UPGRADE</span></div><section class="login-panel"><div class="eyebrow">RS8 INVENTORY / v5.9</div><h1>Audit Cancel &amp; Remove Item</h1><p>Enables cancellation of unapproved audits with a reason and safe removal of accidentally added zero-stock lines. Cancelled records remain in audit history. No stock records are deleted.</p>
<?php foreach($errors as $error):?><div class="alert error"><?=h($error)?></div><?php endforeach;?><?php foreach($completed as $line):?><div class="alert success"><?=h($line)?></div><?php endforeach;?>
<?php if($ready):?><div class="alert success"><strong>Ready:</strong> v5.9 audit controls are enabled.</div><?php else:?><div class="alert warning">Back up the database first. Complete previous warehouse schema migrations if needed.</div><?php endif;?>
<form action="upgrade_v5_9.php" method="post" class="stack-form"><?=csrf()?><input type="hidden" name="upgrade_action" value="run_v5_9"><button class="btn primary" type="submit">Run / Verify v5.9 Audit Update</button></form><a class="btn secondary" href="<?=h(url('audits'))?>">&larr; Back to Audit &amp; Count</a><p class="note">After running, restrict access to database upgrade scripts. Do not run Setup on an existing database.</p></section></main></body></html>
