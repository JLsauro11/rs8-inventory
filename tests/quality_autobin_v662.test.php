<?php
declare(strict_types=1);
function check(bool $value,string $label): void {if(!$value)throw new RuntimeException('FAIL: '.$label);echo 'PASS '.$label."\n";}
function refused(callable $fn,string $expected): void {try{$fn();}catch(Throwable $e){check(str_contains($e->getMessage(),$expected),'Rejected '.$expected);return;}throw new RuntimeException('Expected rejection: '.$expected);}
$binsByWarehouse=[
 1=>[['id'=>101,'code'=>'MAIN','type'=>'available','location_id'=>1],['id'=>102,'code'=>'PACK-0001','type'=>'for_packaging','location_id'=>1],['id'=>103,'code'=>'DAMAGED','type'=>'damaged','location_id'=>1],['id'=>104,'code'=>'PACK-OTHER','type'=>'for_packaging','location_id'=>1]],
 2=>[['id'=>201,'code'=>'AVAILABLE','type'=>'available','location_id'=>2],['id'=>202,'code'=>'PACK-CUSTOM','type'=>'for_packaging','location_id'=>2],['id'=>203,'code'=>'BROKEN','type'=>'damaged','location_id'=>2],['id'=>204,'code'=>'BROKEN-2','type'=>'damaged','location_id'=>2]],
];
function all(string $query,array $args=[]): array {return $GLOBALS['binsByWarehouse'][(int)($args[0]??0)]??[];}
function assert_bin(int $id,string $type): array {foreach($GLOBALS['binsByWarehouse'] as $bins)foreach($bins as $bin){if($bin['id']===$id && $bin['type']===$type)return $bin;}throw new RuntimeException('Bin not found or condition mismatch.');}
function warehouse_options(): array {return [['id'=>1,'name'=>'Warehouse A'],['id'=>2,'name'=>'Warehouse B']];}
function posted_lines(string $type,int $limit=250): array {$rows=$GLOBALS['posted'][$type]??[];if(count($rows)>$limit)throw new RuntimeException('Too many lines');return $rows;}
function valid_id(mixed $id): int {if(!preg_match('/^[1-9][0-9]*$/D',(string)$id))throw new RuntimeException('Invalid ID');return (int)$id;}
function h(string $input): string {return htmlspecialchars($input,ENT_QUOTES,'UTF-8');}
function scope_condition(string $column): string {return '1=1';}
function rs8_three_conditions_require_ready(): void {}
require dirname(__DIR__).'/app/prechecked_v659.php';
$bin1=$GLOBALS['binsByWarehouse'][1];$bin2=$GLOBALS['binsByWarehouse'][2];
check(rs8_prechecked_default_quality_from_rows($bin1,'for_packaging')===102,'Canonical For Packaging destination wins over additional packaging bins');
check(rs8_prechecked_default_quality_from_rows($bin1,'damaged')===103,'Canonical DAMAGED selected');
check(rs8_prechecked_default_quality_from_rows($bin2,'for_packaging')===202,'Sole custom-named For Packaging bin selected');
check(rs8_prechecked_default_quality_from_rows($bin2,'damaged')===null,'Ambiguous two Damaged bins rejected');
check(rs8_prechecked_default_quality_from_rows([['id'=>1,'code'=>'Damaged','type'=>'damaged'],['id'=>2,'code'=>'Damage','type'=>'damaged']],'damaged')===null,'Two canonical Damaged bins rejected');
$map=rs8_prechecked_quality_bin_map();
check($map['1']['for_packaging']['id']===102&&$map['1']['damaged']['id']===103,'UI mapping preserves warehouse 1 destinations');
check($map['2']['damaged']['ready']===false,'Ambiguous warehouse 2 Damage is not enabled');
$GLOBALS['posted']=['condition'=>['good','for_packaging','damaged'],'quality_bin_id'=>['','102','103'],'quality_note'=>['','QC follow-up','Broken packaging']];
$result=rs8_prechecked_posted_dispositions(3,1,true);
check(array_column($result,'bin_id')===[101,102,103],'Server routes Good/For Packaging/Damage for selected warehouse');
$GLOBALS['posted']['quality_bin_id'][1]='104';
refused(fn()=>rs8_prechecked_posted_dispositions(3,1,true),'differs from the configured automatic bin');
$GLOBALS['posted']['quality_bin_id'][1]='102';
refused(fn()=>rs8_prechecked_posted_dispositions(3,2,true),'differs from the configured automatic bin');
$GLOBALS['posted']['quality_bin_id'][1]='202';$GLOBALS['posted']['quality_bin_id'][2]='203';
refused(fn()=>rs8_prechecked_posted_dispositions(3,2,false),'missing or ambiguous');
$GLOBALS['posted']['quality_bin_id']=['','102','103'];$GLOBALS['posted']['quality_note']=['','',''];
$withoutReason=rs8_prechecked_posted_dispositions(3,1,true);
check(array_column($withoutReason,'bin_id')===[101,102,103],'Good, For Packaging, Damage submit without a free-text reason');
check(($withoutReason[1]['note']??null)==='' && ($withoutReason[2]['note']??null)==='','No operator reason is invented or required');
$ui=rs8_prechecked_quality_controls('receiving');
check(str_contains($ui,'rs8-v662-hidden-quality-select'),'Manual UI retains a hidden warehouse auto-route select');
check(str_contains($ui,'type="hidden" name="quality_note[]"'),'Manual UI posts a blank optional note for compatibility');
check(!str_contains($ui,'Why is this item') && !str_contains($ui,'Quality exception reason'),'No visible exception reason input in manual entry');
echo "PASS: v6.63 quality routing without reason; warehouse isolation, tamper checks and silent auto-bin controls.\n";
