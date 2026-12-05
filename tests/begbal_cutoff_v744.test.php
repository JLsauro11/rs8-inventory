<?php
declare(strict_types=1);
require __DIR__.'/../app/begbal_cutoff_v744.php';
function ok744(bool $condition,string $label):void{if(!$condition)throw new RuntimeException($label);}
function rejects744(callable $fn):void{try{$fn();}catch(RuntimeException $e){return;}throw new RuntimeException('Expected rejection');}
$batch=['id'=>14,'location_id'=>3,'document_date'=>null];
$lines=[
 ['id'=>1,'product_id'=>10,'excel_row'=>2,'good_qty'=>100,'packaging_qty'=>2,'damaged_qty'=>1,'document_date'=>null],
 ['id'=>2,'product_id'=>11,'excel_row'=>3,'good_qty'=>0,'packaging_qty'=>0,'damaged_qty'=>0,'document_date'=>null],
];
$moves=[];
foreach(['available'=>100,'for_packaging'=>2,'damaged'=>1] as $kind=>$qty)$moves[]=['source_id'=>14,'source_line_id'=>1,'product_id'=>10,'qty_change'=>$qty,'type'=>$kind,'location_id'=>3,'document_date'=>null];
rs8_v744_validate_original($batch,$lines,$moves);
$changed=$lines;$changed[1]['document_date']='2026-11-02';
rejects744(fn()=>rs8_v744_validate_original($batch,$changed,$moves));
$changed=$moves;$changed[0]['document_date']='2026-10-31';
rejects744(fn()=>rs8_v744_validate_original($batch,$lines,$changed));
$changed=$moves;$changed[0]['qty_change']=99;
rejects744(fn()=>rs8_v744_validate_original($batch,$lines,$changed));
$changed=$moves;$changed[0]['source_line_id']=2;
rejects744(fn()=>rs8_v744_validate_original($batch,$lines,$changed));
$changed=$moves;$changed[0]['location_id']=4;
rejects744(fn()=>rs8_v744_validate_original($batch,$lines,$changed));
ok744(rs8_v744_line_fingerprint($lines)===hash('sha256',"1|10|2|100|2|1\n2|11|3|0|0|0"),'Exact stable line fingerprint');
$ledger=[['id'=>1,'product_id'=>10,'bin_id'=>7,'qty_change'=>100],['id'=>2,'product_id'=>10,'bin_id'=>7,'qty_change'=>-10]];
$stock=[['product_id'=>10,'bin_id'=>7,'qty'=>90]];
rs8_v744_validate_running_balances($ledger,$stock);
rejects744(fn()=>rs8_v744_validate_running_balances(array_reverse($ledger),$stock));
rejects744(fn()=>rs8_v744_validate_running_balances($ledger,[['product_id'=>10,'bin_id'=>7,'qty'=>91]]));
echo "PASS: cutoff fingerprint, zero opening, conflicts, source scope, chronological and final balance validation.\n";
