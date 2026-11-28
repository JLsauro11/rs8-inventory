<?php
declare(strict_types=1);
require __DIR__.'/app/bootstrap.php';
header('Cache-Control: private, no-store');
needs_auth();
require_role('admin');
rs8_maintenance_gate_upgrade_direct();

/** Return an existing column's metadata, null if the column is absent. */
function delete_upgrade_column(string $column): ?array {
    return one("SELECT COLUMN_NAME,IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='product_bulk_import_lines' AND COLUMN_NAME=?",[$column]);
}
/** Return the real FK name rather than assuming a previous install used the standard name. */
function delete_upgrade_fk(): ?string {
    $row=one("SELECT CONSTRAINT_NAME FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='product_bulk_import_lines' AND COLUMN_NAME='product_id' AND REFERENCED_TABLE_NAME='products' LIMIT 1");
    return $row ? (string)$row['CONSTRAINT_NAME'] : null;
}
function delete_upgrade_add_fk(): void {
    if (delete_upgrade_fk()!==null) return;
    db()->exec('ALTER TABLE product_bulk_import_lines ADD CONSTRAINT fk_pbulk_line_product FOREIGN KEY (product_id) REFERENCES products(id)');
}

$notes=[]; $errors=[];
if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
    try {
        guard_csrf();
        if (req('upgrade_action',40)!=='run_v5_5') throw new RuntimeException('Unknown migration request.');
        if (!bulk_schema_ready() || !initial_stock_schema_ready()) {
            throw new RuntimeException('Finish the existing warehouse / product-import database upgrades through v5.4 first.');
        }
        // DDL in MySQL/MariaDB commits automatically. Do not replace the entire table,
        // and do not modify any warehouse movement or inventory records. Take a backup first.
        foreach (['sku_snapshot'=>'VARCHAR(80)','name_snapshot'=>'VARCHAR(240)','unit_snapshot'=>'VARCHAR(24)'] as $column=>$sqlType) {
            if (delete_upgrade_column($column)===null) {
                db()->exec('ALTER TABLE product_bulk_import_lines ADD COLUMN `'.$column.'` '.$sqlType." NOT NULL DEFAULT ''");
                $notes[]='Added catalog history snapshot field: '.$column.'.';
            }
        }
        // Preserve catalog text for batches imported prior to v5.5.
        db()->exec("UPDATE product_bulk_import_lines il JOIN products p ON p.id=il.product_id
          SET il.sku_snapshot=IF(il.sku_snapshot='',p.sku,il.sku_snapshot),
              il.name_snapshot=IF(il.name_snapshot='',p.name,il.name_snapshot),
              il.unit_snapshot=IF(il.unit_snapshot='',p.unit,il.unit_snapshot)
          WHERE il.sku_snapshot='' OR il.name_snapshot='' OR il.unit_snapshot=''");
        $notes[]='Existing Product Excel history labels are retained in snapshot fields.';

        $productId=delete_upgrade_column('product_id');
        if ($productId===null) throw new RuntimeException('Product import relation column is missing.');
        if ($productId['IS_NULLABLE']!=='YES') {
            // MySQL usually forbids changing a FK column definition with the FK in place.
            // Drop only THIS FK, alter nullability, then recreate the same protection.
            $fk=delete_upgrade_fk();
            if ($fk!==null) db()->exec('ALTER TABLE product_bulk_import_lines DROP FOREIGN KEY `'.str_replace('`','``',$fk).'`');
            try {
                db()->exec('ALTER TABLE product_bulk_import_lines MODIFY COLUMN product_id INT UNSIGNED NULL');
            } catch(Throwable $e) {
                try { delete_upgrade_add_fk(); } catch(Throwable $restore) {
                    error_log('RS8 v5.5 failed to restore import-product FK: '.$restore->getMessage());
                }
                throw $e;
            }
            $notes[]='Product import records can now retain history after an unused SKU is deleted.';
        }
        delete_upgrade_add_fk();
        if (!product_delete_schema_ready()) throw new RuntimeException('Migration did not finish; check database table structure and foreign-key permissions.');
        audit_event('migration_v5_5_completed','product_bulk_import',0,'Safe Product Master deletion enabled; import batch details remain available');
        $notes[]='Database verified. Safe Delete Product is enabled for Admin.';
    } catch(Throwable $e) {
        error_log('RS8 Inventory v5.5 migration: '.$e);
        $errors[]=$e instanceof PDOException ? 'Migration could not complete. Check database backup, MySQL ALTER privileges and server error log; rerun after fixing the issue.' : $e->getMessage();
    }
}
$ready=product_delete_schema_ready();
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>RS8 Inventory v5.5 Update</title><link rel="stylesheet" href="assets/app.css?v=5.5"></head>
<body class="login-body"><main class="login-wrap"><div class="login-brand"><img src="assets/rs8-wordmark-light.png" alt="RS8"><span>ADMIN DATABASE UPGRADE</span></div><section class="login-panel">
<div class="eyebrow">RS8 INVENTORY / v5.5</div><h1>Safe Delete Product</h1>
<p>Enables deletion of unused catalog products without destroying the original Excel import history. Products with any stock, receiving, outbound, audit, transfer or movement record cannot be deleted; use Archive instead.</p>
<?php foreach($errors as $error):?><div class="alert error"><?=h($error)?></div><?php endforeach;?>
<?php foreach($notes as $note):?><div class="alert success"><?=h($note)?></div><?php endforeach;?>
<?php if($ready):?><div class="alert success"><strong>Ready:</strong> the Manage Products Delete button is enabled.</div><?php else:?><div class="alert warning">Required: BACK UP the existing inventory database before migration. Do not upload blank config.php over your live Hostinger site. Finish v5, v5.2, v5.3 and v5.4 upgrades first.</div><?php endif;?>
<form method="post" action="upgrade_v5_5.php" class="stack-form"><?=csrf()?><input type="hidden" name="upgrade_action" value="run_v5_5"><button type="submit" class="btn primary">Run / Verify v5.5 Database Upgrade</button></form>
<p><a class="btn secondary" href="<?=h(url('products'))?>">&larr; Back to Manage Products</a></p>
<p class="note">Keep the MySQL backups privately. Disable public migration scripts after completing the upgrade.</p>
</section></main></body></html>
