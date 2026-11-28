<?php
declare(strict_types=1);
require __DIR__.'/app/bootstrap.php';
header('Cache-Control: no-store');
needs_auth();
require_role('admin');
rs8_maintenance_gate_upgrade_direct();
$results=[]; $errors=[];
if ($_SERVER['REQUEST_METHOD']==='POST') {
    try {
        guard_csrf();
        if (req('upgrade_action',40)!=='run_location_upgrade') throw new RuntimeException('Invalid upgrade request.');
        // DDL is autocommitted by MySQL. Each statement is separately re-runnable.
        // A failed run can safely be retried after fixing database privileges.
        $pdo=db();
        $pdo->exec("CREATE TABLE IF NOT EXISTS user_locations (
            user_id INT UNSIGNED NOT NULL,
            location_id INT UNSIGNED NOT NULL,
            assigned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY(user_id,location_id),
            CONSTRAINT fk_user_locations_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
            CONSTRAINT fk_user_locations_location FOREIGN KEY(location_id) REFERENCES locations(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $results[]='User-to-warehouse assignment table available.';
        foreach(['receivings','outbounds'] as $table) {
            $found=(int)scalar('SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?',[$table,'location_id']);
            if (!$found) {
                $pdo->exec('ALTER TABLE '.$table.' ADD COLUMN location_id INT UNSIGNED NULL');
                $results[]='Added '.$table.'.location_id (historical rows preserved).';
            }
            $index=(int)scalar('SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=?',[$table,'idx_'.$table.'_location']);
            if (!$index) $pdo->exec('ALTER TABLE '.$table.' ADD INDEX idx_'.$table.'_location (location_id)');
        }
        // Only unambiguous historic documents may be backfilled. Null/mixed
        // rows remain Admin-only in All Locations until manually reconciled.
        $pdo->exec("UPDATE receivings r SET location_id=(SELECT MIN(b.location_id) FROM receiving_lines x JOIN bins b ON b.id=x.bin_id WHERE x.receiving_id=r.id) WHERE r.location_id IS NULL AND (SELECT COUNT(DISTINCT b.location_id) FROM receiving_lines x JOIN bins b ON b.id=x.bin_id WHERE x.receiving_id=r.id)=1");
        $results[]='Mapped uniquely identifiable existing receiving documents.';
        $pdo->exec("UPDATE outbounds o SET location_id=(SELECT MIN(b.location_id) FROM outbound_lines x JOIN bins b ON b.id=x.bin_id WHERE x.outbound_id=o.id) WHERE o.location_id IS NULL AND (SELECT COUNT(DISTINCT b.location_id) FROM outbound_lines x JOIN bins b ON b.id=x.bin_id WHERE x.outbound_id=o.id)=1");
        $results[]='Mapped uniquely identifiable existing releasing documents.';
        $five=[
           ['OPC','Warehouse OPC'],
           ['BULACAN_WH1','Bulacan Warehouse 1'],
           ['BULACAN_WH2','Bulacan Warehouse 2'],
           ['CALOOCAN_WH1','Caloocan Warehouse 1'],
           ['CALOOCAN_WH2','Caloocan Warehouse 2'],
        ];
        $insertLoc=$pdo->prepare('INSERT IGNORE INTO locations(code,name,is_active) VALUES(?,?,1)');
        $findLoc=$pdo->prepare('SELECT id FROM locations WHERE code=?');
        $createBin=$pdo->prepare('INSERT IGNORE INTO bins(location_id,code,name,type) VALUES (?,?,?,?)');
        foreach($five as [$code,$name]) {
            $insertLoc->execute([$code,$name]);
            $findLoc->execute([$code]); $locationId=(int)$findLoc->fetchColumn();
            // Do not re-create retired storage when the latest three-condition schema is installed.
            $newType=(string)scalar("SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bins' AND COLUMN_NAME='type' LIMIT 1");
            $useFinalTypes=(!str_contains($newType, "'hold'"));
            $defaults=$useFinalTypes
                ? [['MAIN','Main Stock','available'],['PACK-0001','For Packaging Area','for_packaging'],['DAMAGED','Damaged / Non-sellable','damaged']]
                : [['MAIN','Main Stock','available'],['HOLD','Legacy quality storage','hold'],['DAMAGED','Damaged / Non-sellable','damaged']];
            foreach($defaults as $item) {
                $createBin->execute([$locationId,...$item]);
            }
        }
        $results[]='Five requested warehouses and compatible storage defaults ensured.';
        $legacy=(int)scalar('SELECT COUNT(*) FROM receivings WHERE location_id IS NULL')+(int)scalar('SELECT COUNT(*) FROM outbounds WHERE location_id IS NULL');
        $results[]=$legacy.' legacy document(s) still require warehouse verification; Admin All Locations only.';
        $results[]='No stock_balance quantity or stock_movement row was changed.';
        audit_event('migration_v5_completed','location',0,'Five warehouses + access scoping; unmapped documents='.$legacy);
    } catch(Throwable $e) {
        error_log('RS8 inventory warehouse migration failure: '.$e);
        $errors[]=$e instanceof PDOException?'Database upgrade was unable to complete. Check ALTER/CREATE privileges in Hostinger and the PHP error log.':$e->getMessage();
    }
}
$ready=warehouse_schema_ready();
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Warehouse Access Upgrade · RS8</title><link rel="stylesheet" href="assets/app.css?v=5.0"></head><body class="login-body"><div class="login-wrap"><div class="login-brand"><img src="assets/rs8-wordmark-light.png" alt="RS8"><span>SECURE DATABASE UPGRADE</span></div><div class="login-panel"><div class="eyebrow">RS8 INVENTORY V5.0</div><h1>Warehouse access upgrade</h1><p>Administrator-only, repeatable upgrade. Back up your MySQL database first. Existing stock, movement history, and login accounts are preserved.</p>
<?php foreach($errors as $msg):?><div class="alert error"><?=h($msg)?></div><?php endforeach;?>
<?php foreach($results as $msg):?><div class="alert success"><?=h($msg)?></div><?php endforeach;?>
<?php if($ready):?><div class="alert success">Warehouse access schema is ready. Assign warehouses to every non-admin account from Users & Access.</div><p><a class="btn primary" href="index.php?page=users">Open Users & Access →</a></p><?php else:?><div class="alert warning">Location permissions are not ready yet. Back up your database, then run this one-time migration.</div><?php endif;?>
<form method="post" action="upgrade_v5.php" class="stack-form"><?=csrf()?><input type="hidden" name="upgrade_action" value="run_location_upgrade"><button type="submit" class="btn primary">Run / verify warehouse upgrade →</button></form>
<p class="note">After successful verification, remove or disable <code>upgrade_v5.php</code> in public_html.</p></div></div></body></html>
