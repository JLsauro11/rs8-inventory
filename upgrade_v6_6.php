<?php
declare(strict_types=1);
/** Admin-only, repeatable, additive migration: preserves products & all stock history. */
require __DIR__.'/app/bootstrap.php';
header('Cache-Control: private, no-store');
needs_auth();require_role('admin');
rs8_maintenance_gate_upgrade_direct();
$completed=[];$errors=[];$similar=[];$duplicates=[];
try {
    if (rs8_product_soft_delete_column_ready()) {
        $catalog=rs8_catalog_name_candidates();
        $seen=[];
        foreach($catalog as $p){
            $key=rs8_name_match_key((string)$p['name']);
            if($key==='' || strlen((string)$p['name'])>240){$duplicates[]='Invalid existing product name: '.(string)$p['name'];continue;}
            if(isset($seen[$key])) $duplicates[]='"'.$seen[$key].'" and "'.$p['name'].'"';
            else $seen[$key]=(string)$p['name'];
        }
    }
} catch(Throwable $e) {$errors[]='Unable to inspect existing product names. Verify the database connection and previous upgrades.';}
if (($_SERVER['REQUEST_METHOD']??'GET')==='POST' && !$errors) {
    try {
        guard_csrf();
        if(req('upgrade_action',30)!=='run_v6_6') throw new RuntimeException('Invalid migration request.');
        if(!product_opening_delete_schema_ready()) throw new RuntimeException('Complete all earlier migrations through v5.8 before running v6.6.');
        if ($duplicates) throw new RuntimeException('Duplicate Item Descriptions already exist. Resolve them manually using safe Edit/Archive/Remove before enabling uniqueness. NO data was changed.');
        rs8_product_mutex(static function()use(&$completed){
            $catalog=rs8_catalog_name_candidates();
            $seen=[];
            foreach($catalog as $p){
                $key=rs8_name_match_key((string)$p['name']);
                if($key==='' || isset($seen[$key])) throw new RuntimeException('Conflicting existing Item Descriptions detected. Correct duplicates before migration; nothing was changed.');
                $seen[$key]=true;
            }
            $col=one("SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='products' AND COLUMN_NAME='name_identity'");
            if(!$col){
                db()->exec('ALTER TABLE products ADD COLUMN name_identity CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL');
                $completed[]='Created the internal Item Description fingerprint field.';
            }
            tx(static function() use($catalog){
                foreach($catalog as $p){
                    q('UPDATE products SET name_identity=? WHERE id=? AND deleted_at IS NULL',[rs8_name_identity((string)$p['name']),(int)$p['id']]);
                }
                q('UPDATE products SET name_identity=NULL WHERE deleted_at IS NOT NULL AND name_identity IS NOT NULL');
            });
            $idx=one("SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='products' AND INDEX_NAME='ux_products_name_identity'");
            if(!$idx){
                db()->exec('ALTER TABLE products ADD UNIQUE KEY ux_products_name_identity (name_identity)');
                $completed[]='Activated database-level unique Item Description protection.';
            }
            if(!rs8_catalog_name_schema_ready()) throw new RuntimeException('Name index is incomplete; check MySQL permissions and rerun.');
            audit_event('migration_v6_6_completed','product',0,'Unique normalized Item Description fingerprint enabled; SKU still internal; existing stock data unchanged');
            $completed[]='Verified: all existing products preserved, no stock balances or transactions modified.';
        });
    } catch(Throwable $e) {
        error_log('RS8 v6.6 migration: '.get_class($e).' '. $e->getMessage());
        $errors[]=$e instanceof PDOException?'Database upgrade failed. Verify MySQL ALTER/UPDATE privileges, backups, and error logs.':$e->getMessage();
    }
}
$ready=rs8_catalog_name_schema_ready();
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>RS8 v6.6 Item Description Validation</title><link rel="stylesheet" href="assets/app.css?v=6.6"></head><body class="login-body"><main class="login-wrap"><div class="login-brand"><img src="assets/rs8-wordmark-light.png" alt="RS8"><span>ADMIN DATABASE UPGRADE</span></div><section class="login-panel">
<div class="eyebrow">RS8 INVENTORY / v6.6</div><h1>Item Description — Duplicate Protection</h1><p>Use Item Description as the visible product name. Legacy internal product IDs/codes are kept solely to preserve stock ledger and audit relationships. This upgrade adds one unique fingerprint per non-removed product; it never deletes or merges inventory records.</p>
<?php foreach($errors as $msg):?><div class="alert error"><?=h($msg)?></div><?php endforeach;?>
<?php foreach($completed as $msg):?><div class="alert success"><?=h($msg)?></div><?php endforeach;?>
<?php if($duplicates):?><div class="alert warning"><strong>Resolve existing duplicate names first:</strong> <?php foreach(array_slice($duplicates,0,12) as $pair):?><p><?=h($pair)?></p><?php endforeach;?><?php if(count($duplicates)>12):?><p>Additional conflicts exist (<?=count($duplicates)?> total).</p><?php endif;?></div><?php endif;?>
<?php if($ready):?><div class="alert success"><strong>Ready:</strong> Duplicate-name validation and database unique index are enabled. No need to run migration again.</div><?php else:?><div class="alert warning">Back up the live MySQL database first. This changes the products table index only. Existing Item Description conflicts are NOT automatically merged or removed.</div><?php endif;?>
<form method="post" action="upgrade_v6_6.php" class="stack-form"><?=csrf()?><input type="hidden" name="upgrade_action" value="run_v6_6"><button type="submit" class="btn primary" <?=($duplicates||$errors)?'disabled':''?>>Run / Verify Item Description Upgrade</button></form>
<p><a class="btn secondary" href="<?=h(url('products'))?>">&larr; Back to Manage Products</a></p><p class="note">Secure this migration script after completing the upgrade; never rerun Setup on an existing inventory database.</p></section></main></body></html>
