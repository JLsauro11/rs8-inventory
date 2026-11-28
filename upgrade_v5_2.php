<?php
declare(strict_types=1);
require __DIR__.'/app/bootstrap.php';
header('Cache-Control: no-store');
needs_auth();
require_role('admin');
rs8_maintenance_gate_upgrade_direct();
$done=[]; $errors=[];
if ($_SERVER['REQUEST_METHOD']==='POST') {
    try {
        guard_csrf();
        if (req('upgrade_action',40)!=='run_opening_upgrade') throw new RuntimeException('Invalid database upgrade request.');
        if (!warehouse_schema_ready()) throw new RuntimeException('Run upgrade_v5.php first to prepare warehouse access and default bins.');
        // MySQL DDL is non-transactional. These CREATE statements are idempotent.
        $sql=file_get_contents(__DIR__.'/schema.sql');
        if ($sql===false) throw new RuntimeException('schema.sql not found.');
        // Execute only the two v5.2 CREATE TABLE commands. Never recreate/alter other tables here.
        foreach (['opening_balances','opening_balance_lines'] as $table) {
            $pattern='/CREATE TABLE IF NOT EXISTS '.preg_quote($table,'/').'\s*\(.*?\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;/s';
            if (!preg_match($pattern,$sql,$m)) throw new RuntimeException('Missing v5.2 table definition: '.$table);
            db()->exec($m[0]);
            $done[]='Verified table '.$table.'.';
        }
        $column=one("SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='stock_movements' AND COLUMN_NAME='movement_type'");
        if (!$column) throw new RuntimeException('stock_movements table is missing. Restore your original database schema first.');
        if (!str_contains((string)$column['COLUMN_TYPE'],"'opening_balance'")) {
            db()->exec("ALTER TABLE stock_movements MODIFY movement_type ENUM('receipt','dispatch','return_restock','return_hold','return_damaged','audit_adjust','transfer_in','transfer_out','opening_balance') NOT NULL");
            $done[]='Added opening_balance ledger movement type; existing records preserved.';
        } else $done[]='Opening-balance ledger type is already enabled.';
        if (!opening_schema_ready()) throw new RuntimeException('Upgrade verification incomplete. Check MySQL privileges.');
        audit_event('migration_v5_2_completed','opening_balance',0,'Enabled XLSX warehouse beginning balance import');
    } catch (Throwable $e) {
        error_log('RS8 opening migration failed: '.$e);
        $errors[]=$e instanceof PDOException ? 'Database upgrade failed. Check CREATE / ALTER permissions and MySQL error logs.' : $e->getMessage();
    }
}
$ready=opening_schema_ready();
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>RS8 v5.2 Beginning Balance Upgrade</title><link rel="stylesheet" href="assets/app.css?v=5.2"></head><body class="login-body"><div class="login-wrap"><div class="login-brand"><img src="assets/rs8-wordmark-light.png" alt="RS8"><span>SECURE DATABASE UPGRADE</span></div><div class="login-panel"><div class="eyebrow">RS8 INVENTORY V5.2</div><h1>Bulk Beginning Balance upgrade</h1><p>Back up the existing Hostinger MySQL database before running this one-time migration. It adds two new tables and the ledger movement type. Existing products, users, balances and transactions are preserved.</p>
<?php foreach($errors as $v):?><div class="alert error"><?=h($v)?></div><?php endforeach;?>
<?php foreach($done as $v):?><div class="alert success"><?=h($v)?></div><?php endforeach;?>
<?php if ($ready):?><div class="alert success">The beginning balance database structure is ready.</div><p><a href="<?=h(url('opening'))?>" class="btn primary">Open Beginning Balance →</a></p><?php else:?><div class="alert warning">The bulk import database structure is not installed yet. Ensure v5 warehouse access is set up first.</div><?php endif;?>
<form method="post" action="upgrade_v5_2.php" class="stack-form"><?=csrf()?><input type="hidden" name="upgrade_action" value="run_opening_upgrade"><button class="btn primary" type="submit">Run / verify v5.2 migration →</button></form>
<p class="note">For security, remove/disable the public upgrade_v5_2.php script after completion. The admin download, upload and stock posting will continue to work.</p></div></div></body></html>
