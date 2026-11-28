<?php
declare(strict_types=1);
require __DIR__.'/app/bootstrap.php';
header('Cache-Control: private, no-store');
needs_auth();
require_role('admin');
rs8_maintenance_gate_upgrade_direct();
$done=[];$errors=[];
if ($_SERVER['REQUEST_METHOD']==='POST') {
    try {
        guard_csrf();
        if (req('upgrade_action',40)!=='run_v5_4') throw new RuntimeException('Unknown database migration action.');
        if (!bulk_schema_ready()) throw new RuntimeException('Run upgrade_v5_2.php and upgrade_v5_3.php first.');
        // Existing data is preserved. Remove only the former one-opening-per-WAREHOUSE
        // uniqueness rule, replacing it with a normal lookup index. Per-SKU checks
        // remain in app/initial_stock.php and the complete transaction ledger.
        // Create the replacement non-unique index FIRST. The original UNIQUE index
        // may currently serve the location_id foreign key, and MySQL otherwise
        // refuses to drop it ("needed in a foreign key constraint").
        $newIndex=one("SELECT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='opening_balances' AND INDEX_NAME='idx_beginning_warehouse' LIMIT 1");
        if (!$newIndex) {
            db()->exec('ALTER TABLE opening_balances ADD INDEX idx_beginning_warehouse (location_id)');
            $done[]='Added non-unique index for warehouse history and foreign-key support.';
        } else $done[]='Warehouse history index already present.';
        $index=one("SELECT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='opening_balances' AND INDEX_NAME='uq_beginning_warehouse' LIMIT 1");
        if ($index) {
            db()->exec('ALTER TABLE opening_balances DROP INDEX uq_beginning_warehouse');
            $done[]='Removed old one-opening-per-warehouse restriction; all existing beginning stock records preserved.';
        } else $done[]='Old unique warehouse restriction is already removed.';
        if (!initial_stock_schema_ready()) throw new RuntimeException('Migration incomplete. Check MySQL privileges.');
        audit_event('migration_v5_4_completed','opening_balance',0,'Product Master and Beginning Balance workflows separated, per-SKU opening control enabled');
    } catch(Throwable $e) {
        error_log('RS8 v5.4 migration failure: '.$e);
        $errors[]=$e instanceof PDOException?'MySQL migration failed. Verify database permissions, backup, and application error logs.':$e->getMessage();
    }
}
$ready=initial_stock_schema_ready();
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>RS8 Inventory v5.4 Update</title><link rel="stylesheet" href="assets/app.css?v=5.4"></head><body class="login-body"><div class="login-wrap"><div class="login-brand"><img src="assets/rs8-wordmark-light.png" alt="RS8"><span>ADMIN DATABASE MIGRATION</span></div><div class="login-panel"><div class="eyebrow">RS8 v5.4</div><h1>Separate Products and Beginning Balance</h1>
<p>This migration <strong>does not delete or reset</strong> Product Master records, users, stock movements, or previously posted opening balances. It only changes the warehouse-level uniqueness rule to permit opening additional new SKUs later, with per-product one-time checks.</p>
<?php foreach($errors as $err):?><div class="alert error"><?=h($err)?></div><?php endforeach;?><?php foreach($done as $msg):?><div class="alert success"><?=h($msg)?></div><?php endforeach;?>
<?php if($ready):?><div class="alert success">Database is ready for v5.4. Product imports and stock initialization are separate.</div><p><a class="btn primary" href="<?=h(url('products'))?>">Manage Products &rarr;</a> <a class="btn secondary" href="<?=h(url('inventory',['tab'=>'beginning']))?>">Set Beginning Balance &rarr;</a></p>
<?php else:?><div class="alert warning">Back up your live MySQL database before clicking Run Migration. If earlier upgrades are missing, install them in order (v5, v5.2, v5.3).</div><?php endif;?>
<form method="post" action="upgrade_v5_4.php" class="stack-form"><?=csrf()?><input type="hidden" name="upgrade_action" value="run_v5_4"><button class="btn primary" type="submit">Run / Verify v5.4 Migration</button></form>
<p class="note">For production, disable public migration scripts after completion. Normal login remains the startup screen; never rerun Setup on an installed database.</p></div></div></body></html>
