<?php
declare(strict_types=1);
/** Repeatable, additive ADMIN-ONLY schema upgrade: no stock is posted or deleted. */
require __DIR__.'/app/bootstrap.php';
header('Cache-Control: private, no-store');
needs_auth();require_role('admin');
rs8_maintenance_gate_upgrade_direct();
$done=[];$errors=[];
/** Keep every existing ENUM member in its current order; append only new values. */
function rs8_extend_enum(string $table,string $column,array $extra): bool {
    $allowed=['stock_movements'=>['movement_type'],'attachments'=>['record_type']];
    if (!in_array($column,$allowed[$table]??[],true)) throw new RuntimeException('Invalid schema migration target.');
    $old=(string)scalar('SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?',[$table,$column]);
    if (!preg_match('/^enum\(/i',$old)) throw new RuntimeException('Unexpected '.$table.' column type; verify previous migrations.');
    preg_match_all("/'([a-z_0-9]+)'/i",$old,$matches);
    $values=$matches[1];
    if (!$values || count(array_unique($values))!==count($values)) throw new RuntimeException('Unexpected database ENUM definition.');
    $next=$values;
    foreach($extra as $value){
        if(!preg_match('/^[a-z_]+$/D',$value)) throw new RuntimeException('Unsafe ENUM value.');
        if(!in_array($value,$next,true))$next[]=$value;
    }
    if($next===$values)return false;
    $quoted=array_map(static fn($v)=>"'".$v."'",$next);
    db()->exec('ALTER TABLE `'.$table.'` MODIFY `'.$column.'` ENUM('.implode(',',$quoted).') NOT NULL');
    return true;
}
if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
    try {
        guard_csrf();
        if(req('upgrade_action',30)!=='run_v6_7') throw new RuntimeException('Invalid database upgrade request.');
        if(!warehouse_schema_ready() || !rs8_catalog_name_schema_ready() || !rs8_audit_controls_schema_ready()) {
            throw new RuntimeException('Complete previous RS8 upgrades through v6.6 first. No database changes were made.');
        }
        if(rs8_extend_enum('stock_movements','movement_type',['adjust_short','adjust_over']))$done[]='Enabled Short/Over movement types without changing existing movement values.';
        if(rs8_extend_enum('attachments','record_type',['adjustment']))$done[]='Enabled physical-count evidence on adjustment requests.';
        $ddl='CREATE TABLE IF NOT EXISTS inventory_adjustments (
          id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          doc_no VARCHAR(40) NULL UNIQUE,
          location_id INT UNSIGNED NOT NULL, bin_id INT UNSIGNED NOT NULL, product_id INT UNSIGNED NOT NULL,
          adjustment_type ENUM(\'short\',\'over\') NOT NULL,
          system_qty INT UNSIGNED NOT NULL, actual_qty INT UNSIGNED NOT NULL, qty_change INT NOT NULL,
          reason VARCHAR(500) NOT NULL,
          status ENUM(\'draft\',\'pending_approval\',\'posted\',\'rejected\',\'cancelled\') NOT NULL DEFAULT \'draft\',
          active_key VARCHAR(80) NULL,
          created_by INT UNSIGNED NOT NULL, submitted_at DATETIME NULL,
          reviewed_by INT UNSIGNED NULL, review_note VARCHAR(500) NULL, reviewed_at DATETIME NULL,
          posted_at DATETIME NULL, cancel_reason VARCHAR(500) NULL, cancelled_by INT UNSIGNED NULL, cancelled_at DATETIME NULL,
          created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          UNIQUE KEY ux_adjustment_active(active_key),
          KEY idx_adjustment_location_status(location_id,status,created_at),
          KEY idx_adjustment_product_bin(product_id,bin_id),
          CONSTRAINT fk_adj_location FOREIGN KEY (location_id) REFERENCES locations(id),
          CONSTRAINT fk_adj_bin FOREIGN KEY (bin_id) REFERENCES bins(id),
          CONSTRAINT fk_adj_product FOREIGN KEY (product_id) REFERENCES products(id),
          CONSTRAINT fk_adj_creator FOREIGN KEY (created_by) REFERENCES users(id),
          CONSTRAINT fk_adj_reviewer FOREIGN KEY (reviewed_by) REFERENCES users(id),
          CONSTRAINT fk_adj_canceller FOREIGN KEY (cancelled_by) REFERENCES users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        db()->exec($ddl);
        $done[]='Created/verified the audited Inventory Adjustments table and database-level active-request uniqueness.';
        if (!rs8_adjustments_schema_ready()) throw new RuntimeException('Upgrade verification incomplete. Check database privileges and schema.');
        audit_event('migration_v6_7_completed','adjustment',0,'Inventory Adjustment workflow activated; no stock balances changed');
        $done[]='Verified: existing products, documents and stock balances are untouched.';
    } catch(Throwable $e) {
        error_log('RS8 v6.7 upgrade error: '.$e);
        $errors[]=$e instanceof PDOException?'MySQL migration was not completed. Check ALTER/CREATE permissions and PHP error logs. Run the upgrade again after checking your backup.':$e->getMessage();
    }
}
$ready=rs8_adjustments_schema_ready();
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>RS8 v6.7 Adjustment Upgrade</title><link rel="stylesheet" href="assets/app.css?v=6.7"></head><body class="login-body"><main class="login-wrap"><div class="login-brand"><img src="assets/rs8-wordmark-light.png" alt="RS8"><span>ADMIN DATABASE UPGRADE</span></div><section class="login-panel"><div class="eyebrow">RS8 INVENTORY / v6.7</div><h1>Short / Over Inventory Adjustment</h1><p>Adds independently approved discrepancy requests, secured supporting evidence, and two signed stock movement types. This does not delete or change any existing stock quantities.</p>
<?php foreach($errors as $msg):?><div class="alert error"><?=h($msg)?></div><?php endforeach;?>
<?php foreach($done as $msg):?><div class="alert success"><?=h($msg)?></div><?php endforeach;?>
<?php if($ready):?><div class="alert success"><strong>Ready:</strong> Inventory Adjustment schema verified. All stock posting remains subject to approval.</div><?php else:?><div class="alert warning">Back up the website and MySQL database, then complete any pending earlier migrations before clicking Run.</div><?php endif;?>
<form action="upgrade_v6_7.php" method="post" class="stack-form"><?=csrf()?><input type="hidden" name="upgrade_action" value="run_v6_7"><button class="btn primary" type="submit">Run / Verify v6.7 Upgrade</button></form><p><a href="<?=h(url('adjustments'))?>" class="btn secondary">&larr; Back to Inventory Adjustment</a></p><p class="note">Do not run setup.php on an existing warehouse database.</p></section></main></body></html>
