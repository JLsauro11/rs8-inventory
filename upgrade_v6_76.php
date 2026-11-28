<?php
/**
 * v6.76: populate missing For Packaging bins, never converting historical HOLD
 * or altering any quantity, ledger, transaction, or supplier document.
 */
declare(strict_types=1);
require_once __DIR__.'/app/bootstrap.php';
header('Cache-Control: private, no-store');
needs_auth();
require_role('admin');
rs8_maintenance_gate_upgrade_direct();
$messages=[];
$errors=[];
$ready=false;
if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
    try {
        guard_csrf();
        if (req('upgrade_action',40)!=='v676_confirm' || ($_POST['backup_complete']??'')!=='yes') {
            throw new RuntimeException('Verify the MySQL database and private storage backups before running this upgrade.');
        }
        if (!rs8_bin_packaging_schema_ready()) {
            throw new RuntimeException('Run the v6.75 For Packaging Storage Condition upgrade first.');
        }
        $created=tx(static function (): array {
            $added=[];
            // Lock the five approved warehouse rows in stable order. The same
            // locking pattern is used when a bin is created through the UI.
            $warehouses=all('SELECT id,code FROM locations WHERE code IN ('.approved_warehouse_code_sql().') AND is_active=1 ORDER BY id FOR UPDATE');
            if (!$warehouses) throw new RuntimeException('No active approved warehouses are available to initialize.');
            foreach ($warehouses as $warehouse) {
                $warehouseId=(int)$warehouse['id'];
                $existing=one("SELECT id FROM bins WHERE location_id=? AND type='for_packaging' AND is_active=1 LIMIT 1",[$warehouseId]);
                if ($existing) continue;
                // A previously archived PACK code is never reused.
                $codes=array_column(all('SELECT code FROM bins WHERE location_id=?',[$warehouseId]),'code');
                $code=rs8_generated_bin_code($codes,'for_packaging');
                q("INSERT INTO bins(location_id,code,name,type,is_active) VALUES (?,?,?,'for_packaging',1)",[$warehouseId,$code,'For Packaging Area']);
                $binId=(int)db()->lastInsertId();
                audit_event('packaging_bin_initialized','bin',$binId,'v6.76: '.$warehouse['code'].' / '.$code.'; zero initial balance; HOLD bins untouched');
                $added[]=$warehouse['code'].' / '.$code;
            }
            return $added;
        });
        if (!rs8_packaging_bin_seed_ready()) throw new RuntimeException('Post-upgrade verification failed: some active warehouses lack a For Packaging bin.');
        $messages[]='For Packaging bins initialized for '.count($created).' warehouse(s). Existing HOLD/quarantine bins and every inventory balance remain unchanged.';
        if ($created) $messages[]='Created: '.implode(', ',$created).'.';
    } catch (Throwable $e) {
        error_log('RS8 v6.76 upgrade '.get_class($e));
        $errors[]=$e instanceof PDOException?'For Packaging bin initialization failed. Check Hostinger MySQL logs and retry after verifying backups.':$e->getMessage();
    }
}
$ready=rs8_packaging_bin_seed_ready();
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>RS8 v6.76 Packaging Bin Initialization</title></head><body><main><h1>v6.76 - Packaging Bins</h1>
<?php foreach($messages as $m):?><p><?=h($m)?></p><?php endforeach;?>
<?php foreach($errors as $e):?><p><?=h($e)?></p><?php endforeach;?>
<?php if($ready):?><p>Verification passed. Every active approved warehouse has a For Packaging bin. No legacy HOLD bin was changed.</p><?php endif;?>
<a href="index.php?page=system_maintenance&amp;tab=upgrades">Back to System Maintenance</a></main></body></html>
