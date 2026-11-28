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
        if (req('upgrade_action',40)!=='run_bulk_upgrade') throw new RuntimeException('Unknown migration action.');
        if (!opening_schema_ready()) throw new RuntimeException('First complete the v5.2 upgrade at upgrade_v5_2.php.');
        $sql=file_get_contents(__DIR__.'/schema.sql');
        if ($sql===false) throw new RuntimeException('Cannot read schema.sql.');
        foreach(['product_bulk_imports','product_bulk_import_lines'] as $table) {
            $pattern='/CREATE TABLE IF NOT EXISTS '.preg_quote($table,'/').'\s*\(.*?\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;/s';
            if (!preg_match($pattern,$sql,$match)) throw new RuntimeException('Missing table definition '.$table.'.');
            db()->exec($match[0]);
            $done[]='Verified '. $table;
        }
        if (!bulk_schema_ready()) throw new RuntimeException('Database check unsuccessful. Review hosting MySQL permissions.');
        audit_event('migration_v5_3_completed','product_bulk_import',0,'Unified two-template guided Bulk Upload module enabled');
    } catch(Throwable $e) {
        error_log('RS8 v5.3 migration error: '.$e);
        $errors[]=$e instanceof PDOException?'Database migration could not finish. Check MySQL privileges and server logs.':$e->getMessage();
    }
}
$ready=bulk_schema_ready();
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>RS8 v5.3 Bulk Upload Upgrade</title><link rel="stylesheet" href="assets/app.css?v=5.3"></head><body class="login-body"><div class="login-wrap"><div class="login-brand"><img src="assets/rs8-wordmark-light.png" alt="RS8"><span>ADMIN DATABASE UPGRADE</span></div><div class="login-panel"><div class="eyebrow">RS8 INVENTORY v5.3</div><h1>Unified Bulk Upload</h1><p>Back up the live files and MySQL database. This small additive upgrade creates product import audit tables. Existing opening inventories and other transactions stay unchanged.</p>
<?php foreach($errors as $e):?><div class="alert error"><?=h($e)?></div><?php endforeach;?>
<?php foreach($done as $msg):?><div class="alert success"><?=h($msg)?></div><?php endforeach;?>
<?php if(!opening_schema_ready()):?><div class="alert warning">Version 5.2 tables are missing. <a class="table-link" href="upgrade_v5_2.php">Install v5.2 first</a>.</div><?php elseif($ready):?><div class="alert success">Product Master bulk import database is ready.</div><a class="btn primary" href="<?=h(url('bulk_upload'))?>">Manage Products Bulk Upload</a><?php else:?><div class="alert warning">The new product-import history tables have not been installed.</div><?php endif;?>
<form method="post" action="upgrade_v5_3.php" class="stack-form"><?=csrf()?><input type="hidden" name="upgrade_action" value="run_bulk_upgrade"><button class="btn primary" type="submit" <?=!opening_schema_ready()?'disabled':''?>>Run / verify v5.3 upgrade</button></form>
<p class="note">After verification, remove or web-block this public upgrade script. Routine imports do not require it.</p></div></div></body></html>
