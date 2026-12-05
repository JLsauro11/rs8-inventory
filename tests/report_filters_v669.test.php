<?php
declare(strict_types=1);
/** v6.69 report filters, stock status parity and source-bin-free export. */
function all(string $sql,array $params=[]):array{return [];}
function scalar(string $sql,array $params=[]):int{return str_contains($sql,'STATISTICS')?1:2;}
function admin_all_locations(): bool {return true;}
function scope_condition(string $field):string {return '1=1';}
function rs8_product_visible_sql(string $alias):string {return '1=1';}
function rs8_filter_window(array $input):array {
    return ['mode'=>in_array(($input['date_mode']??'live'),['range','asof'],true)?$input['date_mode']:'live',
        'from'=>'2026-10-01','to'=>'2026-11-05','end_exclusive'=>'2026-11-06 00:00:00'];
}
function warehouse_options():array{return [['id'=>1],['id'=>2]];}
require __DIR__.'/../app/reports_v668.php';
function ensure(bool $true,string $message):void{if(!$true)throw new RuntimeException($message);}
$spec=rs8_export_spec('stocks',['search'=>'Nano','stock_status'=>'low_stock']);
$low=($spec['transform'])(['name'=>'Nanomoly 60ml','sellable'=>2,'reserved'=>0,'packaging_qty'=>0,'hold_qty'=>0,'damaged_qty'=>0,'reorder_level'=>10,'is_active'=>1]);
$healthy=($spec['transform'])(['name'=>'Nanomoly 60ml','sellable'=>25,'reserved'=>0,'packaging_qty'=>0,'hold_qty'=>0,'damaged_qty'=>0,'reorder_level'=>10,'is_active'=>1]);
ensure($low[7]==='Low stock','Low stock status matches UI');
ensure($spec['row_filter']($low),'Filtered inventory contains matching low-stock product');
ensure(!$spec['row_filter']($healthy),'Filtered inventory omits healthy product');
ensure(!$spec['row_filter'](array_replace($low,[0=>'Different product'])),'Search filters item names');
$historic=rs8_export_spec('stocks',['date_mode'=>'asof']);
$historyRow=($historic['transform'])(['name'=>'Stationery','sellable'=>0,'reserved'=>0,'packaging_qty'=>0,'hold_qty'=>0,'damaged_qty'=>0,'reorder_level'=>5,'is_active'=>1]);
ensure($historyRow[7]==='Out of stock','Historical status follows the Current Stocks table');
$ledger=rs8_export_spec('ledger',['warehouse_id'=>'2','search'=>'Scooter','movement_type'=>'dispatch']);
ensure(in_array(2,$ledger['params'],true),'Selected warehouse included in ledger query');
ensure(in_array('dispatch',$ledger['params'],true),'Selected movement filter included');
ensure(in_array('Scooter',$ledger['params'],true) && str_contains($ledger['sql'],'LOCATE(LOWER(?)'),'Ledger search is a bound SQL filter before fetching rows');
ensure($ledger['row_filter'](['2026-11-05','dispatch','REQ-1','Other',2]),'No secondary PHP row filter can contradict the SQL predicate');
ensure(rs8_export_safe_csv_cell('=HYPERLINK("danger")')==="'=HYPERLINK(\"danger\")",'Formula injection neutralized');
ensure(rs8_export_safe_csv_cell('-31550')==='-31550','Negative movement stays numeric');
echo "PASS: v6.69 CSV/XLSX filters, stock-status parity, access scope parameters and formula safety.\n";
