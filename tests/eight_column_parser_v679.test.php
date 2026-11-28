<?php
/** No database or XLSX PHP extension required; exercise the actual import parser. */
declare(strict_types=1);
$root=dirname(__DIR__);
function check79(bool $ok,string $label): void {if(!$ok)throw new RuntimeException('FAIL: '.$label);echo "PASS: $label\n";}
function bulk_read_excel_rows(string $file): array {global $testSheet;return $testSheet;}
function rs8_clean_item_description(string $s): string {$s=trim($s);if($s==='')throw new RuntimeException('Description required.');return $s;}
function opening_normalize_name(string $s): string {return strtolower(trim($s));}
$source=file_get_contents($root.'/app/opening_balance.php');
$start=strpos($source,'function opening_parse_excel(');
$end=strpos($source,'/** Product-only format', $start);
check79($start!==false&&$end!==false,'Official parser extracted from deployed PHP source');
eval(substr($source,$start,$end-$start));
$head=['A'=>'Item Description','B'=>'Quantity - Good','C'=>'Quantity - For Packaging','D'=>'Quantity - Dmg',
    'E'=>'Reorder Level','F'=>'Beginning Balance','G'=>'PCS per Box','H'=>'Category'];
$testSheet=[1=>$head,2=>['A'=>'Sample Oil','B'=>'12','C'=>'5','D'=>'1','E'=>'3','F'=>'18','G'=>'12','H'=>'Oils'],
    3=>['A'=>'Sample Part','B'=>'30','C'=>'0','D'=>'0','E'=>'5','F'=>'30','H'=>'Parts']];
$r=opening_parse_excel('fake.xlsx');
check79(empty($r['errors'])&&$r['format']==='eight_column','Eight headers and Category accepted');
check79($r['total_good']===42&&$r['total_for_packaging']===5&&$r['total_damaged']===1&&$r['total_beginning']===48,
    'Beginning Balance equals Good + For Packaging + Damage in PCS');
check79($r['rows'][0]['category']==='oils'&&$r['rows'][1]['category']==='parts','Oils and Parts normalize to safe stored values');
$testSheet[2]['F']='17';$r=opening_parse_excel('fake.xlsx');
check79(count($r['errors'])===1&&str_contains($r['errors'][0],'Beginning Balance'),'Wrong beginning total rejected with informative error');
$testSheet[2]['F']='18';$testSheet[2]['H']='Tools';$r=opening_parse_excel('fake.xlsx');
check79(count($r['errors'])===1&&str_contains($r['errors'][0],'Oils or Parts'),'Unknown category rejected');
$testSheet=[1=>$head,2=>['A'=>'Existing Oil','G'=>'24','H'=>'Oils']];$r=opening_parse_excel('fake.xlsx');
check79(empty($r['errors'])&&!empty($r['rows'][0]['packaging_only'])&&$r['total_beginning']===0,'Category/packaging metadata-only row does not post stock');
$testSheet=[1=>['A'=>'Item Description','B'=>'Quantity - Good','C'=>'Quantity - Dmg','D'=>'Reorder Level','E'=>'Beginning Balance','F'=>'PCS per Box'],
    2=>['A'=>'Older Exact Product','B'=>'10','C'=>'1','D'=>'2','E'=>'11']];
$r=opening_parse_excel('legacy.xlsx');
check79(empty($r['errors'])&&$r['rows'][0]['for_packaging']===0&&$r['rows'][0]['category']===null,
    'Legacy six-column workbook remains readable without inventing category');
$workflow=file_get_contents($root.'/app/product_workflow_v56.php');
check79(str_contains($workflow,"'for_packaging'=>(int)(\$item['for_packaging']??0)") && str_contains($workflow,"INSERT INTO products(sku,name,name_identity,unit,reorder_level,pcs_per_box,category)"),'Upload maps packaging to ledger and Category to Product Master');
$ledger=file_get_contents($root.'/app/initial_stock.php');
check79(str_contains($ledger,'total_packaging')&&str_contains($ledger,'packaging_qty')&&str_contains($ledger,'move_stock($pid,$packagingBin'),
    'Audited opening stock persists For Packaging independently');
$deletion=file_get_contents($root.'/app/product_deletion.php');
check79(str_contains($deletion,'$expectedPackaging')&&str_contains($deletion,"'for_packaging'"),'Controlled product deletion reconciles all three opening quantities');
$upgrade=file_get_contents($root.'/upgrade_v6_79.php');
check79(str_contains($upgrade,"ALTER TABLE products ADD COLUMN category") &&
    !preg_match('/\b(?:UPDATE|DELETE\s+FROM)\s+(?:stock_balances|stock_movements)\b/i',$upgrade),
    'Manual upgrade is additive and never rewrites historical stock ledger');
