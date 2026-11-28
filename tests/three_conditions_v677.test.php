<?php
/** Offline v6.77 contract: exactly three ACTIVE conditions, and a non-destructive final migration. */
declare(strict_types=1);
$root=dirname(__DIR__);
function expect677(bool $pass,string $name):void {if(!$pass)throw new RuntimeException('FAIL: '.$name);echo "PASS: $name\n";}
function h(string $s):string{return htmlspecialchars($s,ENT_QUOTES,'UTF-8');}
function nice_status(string $s):string{return ucwords(str_replace('_',' ',$s));}
require_once $root.'/app/bin_master_v675.php';
require_once $root.'/app/prechecked_v659.php';
foreach(['good','for_packaging','damaged'] as $type)expect677(rs8_prechecked_condition($type)===$type,'Server accepts '.$type);
foreach(['hold','quarantine','', 'for_packaging\' OR 1=1'] as $type){
 $thrown=false;try{rs8_prechecked_condition($type);}catch(RuntimeException){$thrown=true;}
 expect677($thrown,'Server rejects nonfinal condition '.json_encode($type));
}
expect677(str_contains(rs8_bin_condition_badge('for_packaging'),'rs8-packaging-badge'),'For Packaging uses dedicated badge styling');
$css=file_get_contents($root.'/assets/three_conditions_v677.css');
expect677(str_contains($css,'#ffe066') && str_contains($css,'.is-for_packaging'),'Yellow packaging badges and quantity controls');
$locations=file_get_contents($root.'/pages/locations.php');
expect677(!str_contains($locations,'rs8-legacy-quarantine-bins'),'No legacy section in Warehouses & Bins');
expect677(str_contains($locations,"b.type IN ('available','for_packaging','damaged')"),'Only three inventory condition types selected in master table');
$review=file_get_contents($root.'/app/receipt_v611.php');
expect677(str_contains($review,"['for_packaging'=>'For Packaging','damaged'=>'Damage']"),'Receiving and Releasing OCR use packaging and damage quality steps');
$returns=file_get_contents($root.'/pages/returns.php');
expect677(str_contains($returns,'<option value="for_packaging">For Packaging</option>') && !str_contains($returns,'<option value="hold">'),'Return inspection uses three final conditions');
$migration=file_get_contents($root.'/upgrade_v6_77.php');
expect677(str_contains($migration,'stock_balances') && str_contains($migration,"s.qty<>0"),'Upgrade refuses bins with nonzero stock');
expect677(str_contains($migration,'outbound_lines') && str_contains($migration,'return_lines') && str_contains($migration,'audits'),'Pending operational references checked before retirement');
expect677(str_contains($migration,"UPDATE bins SET is_active=0") && !preg_match('/\b(?:INSERT INTO|UPDATE|DELETE FROM)\s+(?:stock_balances|stock_movements)\b/i',$migration),'Upgrade archives empty legacy bins without changing ledger or balances');
$actions=file_get_contents($root.'/app/actions.php');
expect677(str_contains($actions,"['restock'=>'available','for_packaging'=>'for_packaging','damaged'=>'damaged']"),'Returns use three physical destination types');
expect677(str_contains($actions,"'for_packaging'=>['for_packaging','return_packaging']"),'Packaging returns create a separate ledger movement type');
$schema=file_get_contents($root.'/schema.sql');
expect677(str_contains($schema,"type ENUM('available','for_packaging','damaged')"),'Fresh installation has only three bin types');
expect677(str_contains($schema,"disposition ENUM('restock','for_packaging','damaged')"),'Fresh installation has only three return dispositions');
$registry=file_get_contents($root.'/app/system_maintenance.php');
expect677(str_contains($registry,"'v6_77'=>") && str_contains($registry,'rs8_three_conditions_schema_ready'),'Upgrade included in System Maintenance');
$pages=['pages/receivings.php','pages/releasings.php','pages/returns.php','pages/returnss.php','pages/guide.php'];
foreach($pages as $page)expect677(!preg_match('/\b(?:Good|Restock)[^<]{0,50}\bHold\b/i',file_get_contents($root.'/'.$page)),'No legacy quality option in '.$page);
$setup=file_get_contents($root.'/setup.php');
expect677(str_contains($setup,"['PACK-0001','For Packaging Area','for_packaging']") && !str_contains($setup,"['HOLD'"),'First-time setup seeds only final three storage bins');
$index=file_get_contents($root.'/index.php');
expect677(!str_contains($index,'and legacy quarantine storage'),'Warehouse subtitle advertises only the three final types');
$helper=file_get_contents($root.'/app/helpers.php');
expect677(str_contains($helper,"\$status==='return_hold'"),'Historical return badge never shows an active discontinued condition');
$report=file_get_contents($root.'/app/reports_v668.php');
expect677(str_contains($report,"'Archived legacy return'") && str_contains($report,"'Archived legacy bin'"),'Historic exports mask discontinued labels without rewriting underlying ledger');
echo "PASS: three-condition server contract and safe migration preflight.\n";
