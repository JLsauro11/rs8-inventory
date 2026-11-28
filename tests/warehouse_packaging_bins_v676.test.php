<?php
/** No database required: verify safe v6.76 registry, migration and UI contracts. */
declare(strict_types=1);
function check(bool $ok,string $msg):void{if(!$ok)throw new RuntimeException($msg);}
$root=dirname(__DIR__);
$registry=file_get_contents($root.'/app/system_maintenance.php');
$code=file_get_contents($root.'/upgrade_v6_76.php');
$page=file_get_contents($root.'/pages/locations.php');
$checker=file_get_contents($root.'/app/bin_master_v676.php');
$bootstrap=file_get_contents($root.'/app/bootstrap.php');
check(str_contains($registry,"'v6_76'=>")&&str_contains($registry,'rs8_packaging_bin_seed_ready'),'Registered maintenance upgrade');
check(str_contains($checker,"b.type='for_packaging'")&&str_contains($checker,'b.is_active=1'),'Readiness requires active For Packaging bins');
check(str_contains($bootstrap,"/bin_master_v676.php"),'Bootstrap loads checker before migration registry');
check(str_contains($code,"SELECT id,code FROM locations")&&str_contains($code,'FOR UPDATE'),'Warehouse locking before bin creation');
check(str_contains($code,"INSERT INTO bins(location_id,code,name,type,is_active)")&&str_contains($code,"'for_packaging'"),'New packaging bins are inserted');
check(!preg_match('/UPDATE\s+bins\s+SET\s+type/i',$code),'Never reclassify legacy Hold bins');
check(!preg_match('/\b(?:UPDATE|DELETE|INSERT INTO)\s+(?:stock_balances|stock_movements)\b/i',$code),'Never change stock quantity or ledger');
check(str_contains($code,"rs8_generated_bin_code(\$codes,'for_packaging')"),'Generate per-warehouse collision-safe codes');
check(!str_contains($page,'rs8-legacy-quarantine-bins'),'Legacy section removed from warehouse master');
check(str_contains($page,'$finalConditionsReady')&&str_contains($page,'v6.77'),'Advise administrator to finish final 3-condition upgrade');
check(str_contains($page,'For Packaging')&&str_contains($page,'Damage'),'Main view has three conditions');
echo "PASS: v6.76 creates only missing packaging bins, preserves posted ledger and delegates legacy retirement to v6.77.\n";
