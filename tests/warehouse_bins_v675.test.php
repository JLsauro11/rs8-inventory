<?php
/** No live MySQL required: verify generated codes, UI semantics and non-destructive schema. */
declare(strict_types=1);
function h(string $v):string{return htmlspecialchars($v,ENT_QUOTES,'UTF-8');}
function nice_status(string $s):string{return ucwords(str_replace('_',' ',$s));}
require __DIR__.'/../app/bin_master_v675.php';
function check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
check(rs8_generated_bin_code([], 'available')==='GOOD-0001','First good code');
check(rs8_generated_bin_code([], 'for_packaging')==='PACK-0001','First packaging code');
check(rs8_generated_bin_code([], 'damaged')==='DMG-0001','First damage code');
check(rs8_generated_bin_code(['MAIN','HOLD','GOOD-0001','GOOD-0009','GOOD-0010','PACK-0003'], 'available')==='GOOD-0011','Existing codes and archived codes must not be reused');
check(rs8_generated_bin_code(['good-0099','PACK-0007','DMG-9999'], 'for_packaging')==='PACK-0008','Separate sequences by condition');
check(rs8_generated_bin_code(['DAMAGED','DAMAGE','DMG-0001'], 'damaged')==='DMG-0002','Legacy code names do not conflict');
try{rs8_generated_bin_code([],'hold');throw new RuntimeException('HOLD must not be newly generated');}catch(InvalidArgumentException $e){}
check(rs8_bin_condition_label('available')==='Good','Good label');
check(rs8_bin_condition_label('for_packaging')==='For Packaging','Packaging label');
check(rs8_bin_condition_label('damaged')==='Damage','Damage label');
check(rs8_bin_condition_label('hold')==='Archived legacy storage','Keep old bin readable only as archived history');
$root=dirname(__DIR__);
$page=file_get_contents($root.'/pages/locations.php');
check(!str_contains($page,'<th>Meaning</th>'),'No meaning column');
check(!str_contains($page,"field('Bin code'"),'No manually editable bin code on new form');
check(!str_contains($page,"field('Bin name'"),'Only description is editable');
check(str_contains($page,'data-rs8-bin-auto-code'),'Automatic code hint');
check(str_contains($page,'for_packaging') && !str_contains($page,'rs8-legacy-quarantine-bins'),'Packaging available and legacy section is removed');
$actions=file_get_contents($root.'/app/actions.php');
check(str_contains($actions,'SELECT id FROM locations WHERE id=? AND is_active=1 FOR UPDATE'),'Lock warehouse row to serialize new codes');
check(str_contains($actions,'$code=rs8_generated_bin_code($codes,$type)'),'Code is generated server side');
check(str_contains($actions,"UPDATE bins SET name=? WHERE id=?"),'Edits never change generated/legacy bin codes');
check(!str_contains($actions,'UPDATE bins SET code=?,name=?'),'Bin codes not editable via older clients');
$ddl=file_get_contents($root.'/schema.sql');
check(str_contains($ddl,"ENUM('available','for_packaging','damaged')"),'Fresh schema has exactly three active storage conditions');
$migration=file_get_contents($root.'/upgrade_v6_75.php');
check(str_contains($migration,'ALTER TABLE bins MODIFY COLUMN type')&&!str_contains($migration,'UPDATE bins SET type='),'Migration does not relabel existing bins');
$report=file_get_contents($root.'/app/reports_v668.php');
check(str_contains($report,"['For Packaging PCS','number'") && str_contains($report,'AS packaging_qty'),'Export includes packaging quantities');
$inventory=file_get_contents($root.'/pages/inventory.php');
check(str_contains($inventory,'<th>For Packaging PCS</th>'),'Inventory table displays packaging separately');
echo "PASS: automatic bin codes, no manual code edits, warehouse row locking, three supported storage conditions, and inventory/export compatibility.\n";
