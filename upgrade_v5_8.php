<?php
declare(strict_types=1);
/** One-time, idempotent, ADMIN-only migration. Back up MySQL before running. */
require __DIR__.'/app/bootstrap.php';
header('Cache-Control: private, no-store');
needs_auth();
require_role('admin');
rs8_maintenance_gate_upgrade_direct();
$completed=[];$errors=[];
if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
    try {
        guard_csrf();
        if (req('upgrade_action',40)!=='run_v5_8') throw new RuntimeException('Invalid database migration action.');
        if (!initial_stock_schema_ready() || !product_delete_schema_ready()) {
            throw new RuntimeException('First complete the existing database upgrades through v5.5, then rerun v5.8.');
        }
        // MySQL DDL commits implicitly. NEVER drop or overwrite old stock rows.
        foreach ([
            'deleted_at'=>'DATETIME NULL DEFAULT NULL',
            'deleted_by'=>'INT UNSIGNED NULL DEFAULT NULL',
            'deleted_reference'=>'VARCHAR(80) NULL DEFAULT NULL',
        ] as $column=>$type) {
            $exists=one('SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=? LIMIT 1',['products',$column]);
            if (!$exists) {
                db()->exec('ALTER TABLE products ADD COLUMN `'.$column.'` '.$type);
                $completed[]='Added product removal audit column: '.$column;
            }
        }
        $index=one("SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='products' AND INDEX_NAME='idx_products_deleted_at' LIMIT 1");
        if (!$index) {
            db()->exec('ALTER TABLE products ADD INDEX idx_products_deleted_at (deleted_at)');
            $completed[]='Added product removal visibility index.';
        }
        $movementEnum=(string)scalar("SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='stock_movements' AND COLUMN_NAME='movement_type'");
        if (!str_contains($movementEnum,"'opening_balance'")) throw new RuntimeException('Opening-balance movement type is absent; run the v5.2 migration first.');
        if (!str_contains($movementEnum,"'opening_reversal'")) {
            // APPEND enum value, never rearrange existing enum ordinals.
            db()->exec("ALTER TABLE stock_movements MODIFY movement_type ENUM('receipt','dispatch','return_restock','return_hold','return_damaged','audit_adjust','transfer_in','transfer_out','opening_balance','opening_reversal') NOT NULL");
            $completed[]='Enabled audited, append-only opening_reversal stock movements.';
        }
        if (!product_opening_delete_schema_ready()) throw new RuntimeException('Database update is incomplete. Review MySQL ALTER privileges and retry.');
        audit_event('migration_v5_8_completed','product',0,'Added removal metadata and append-only beginning balance reversal; no prior inventory altered');
        $completed[]='Verified: product deletion with opening-stock reversal is available. No existing products or stock were changed.';
    } catch (Throwable $e) {
        error_log('RS8 Inventory v5.8 migration: '.$e);
        $errors[]=$e instanceof PDOException ? 'Database migration could not complete. Check MySQL permissions and application logs; restore the backup if needed.' : $e->getMessage();
    }
}
$ready=product_opening_delete_schema_ready();
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>RS8 Inventory v5.8 Update</title><link rel="stylesheet" href="assets/app.css?v=5.8"></head><body class="login-body"><main class="login-wrap"><div class="login-brand"><img src="assets/rs8-wordmark-light.png" alt="RS8"><span>ADMIN DATABASE UPGRADE</span></div><section class="login-panel">
<div class="eyebrow">RS8 INVENTORY / v5.8</div><h1>Safe Delete &amp; Opening Reversal</h1>
<p>Allow removal of products with Beginning Balance only, without erasing the original Excel, opening-count records, or inventory movements. Each reversal is separately posted to the movement ledger. Products with Receiving, Releasing, Transfer, Return or Audit history remain protected.</p>
<?php foreach($errors as $error):?><div class="alert error"><?=h($error)?></div><?php endforeach;?>
<?php foreach($completed as $line):?><div class="alert success"><?=h($line)?></div><?php endforeach;?>
<?php if($ready):?><div class="alert success"><strong>Ready:</strong> single Delete and Multiple Delete support opening-only products.</div><?php else:?><div class="alert warning">IMPORTANT: Back up the live MySQL database. Complete migrations through v5.5 before running this one. This migration changes table structure only, not inventory quantities.</div><?php endif;?>
<form method="post" action="upgrade_v5_8.php" class="stack-form"><?=csrf()?><input type="hidden" name="upgrade_action" value="run_v5_8"><button type="submit" class="btn primary">Run / Verify v5.8 Database Upgrade</button></form>
<p><a class="btn secondary" href="<?=h(url('products'))?>">&larr; Back to Manage Products</a></p><p class="note">Once completed, secure migration scripts from public access. Never run Setup on an already installed live database.</p>
</section></main></body></html>
