<?php
declare(strict_types=1);
require_once __DIR__.'/report_ledger_v672.php';

/** Same physical movement scope, verified date and neutralized IDs as
 * Movement History. The current stock table remains the source for LIVE
 * balances. A historical report is retrospective, not what was known then. */
function rs8_historical_stock_spec(array $window,int $product=0,?array $neutralized=null): array {
    $neutralized??=rs8_history_neutralized_ids();
    $end=(string)$window['end_exclusive'];
    $date=rs8_ledger_document_date_sql('m');
    $scope=rs8_history_physical_scope_sql('m','b',$neutralized);
    $extra=$product>0?' AND p.id='.$product:'';
    $params=[];
    $periodFields='';$periodSelect='';
    if(($window['mode']??'')==='range'){
        $from=(string)$window['from'];
        $periodFields=",SUM(CASE WHEN {$date} < ? THEN m.qty_change ELSE 0 END) AS period_opening,
            SUM(CASE WHEN {$date} >= ? AND m.qty_change>0 THEN m.qty_change ELSE 0 END) AS period_incoming,
            SUM(CASE WHEN {$date} >= ? AND m.qty_change<0 THEN -m.qty_change ELSE 0 END) AS period_outgoing,
            SUM(m.qty_change) AS period_closing,COUNT(*) AS period_movement_count";
        // Condition aggregation retains all bins, including legacy archived
        // bins in total period reconciliation, never in sellable stock.
        $periodSelect=",COALESCE(SUM(mv.period_opening),0) AS period_opening,
            COALESCE(SUM(mv.period_incoming),0) AS period_incoming,
            COALESCE(SUM(mv.period_outgoing),0) AS period_outgoing,
            COALESCE(SUM(mv.period_closing),0) AS period_closing,
            COALESCE(SUM(mv.period_movement_count),0) AS period_movement_count";
        $params=[$from,$from,$from];
    }
    $params[]=$end;
    $visibility='1=1';
    if(!admin_all_locations()){
        // A product with only reversed history can still be shown as zero.
        // Its existence, however, must be established in the visible scope.
        $visibility="EXISTS(SELECT 1 FROM stock_movements mm JOIN bins bx ON bx.id=mm.bin_id
            WHERE mm.product_id=p.id AND ".rs8_ledger_document_date_sql('mm')." < ? AND ".scope_condition('bx.location_id').")";
        $params[]=$end;
    }
    $sql="SELECT p.*,COALESCE(SUM(IF(mv.type='available',mv.amount,0)),0) AS sellable,
        COALESCE(SUM(IF(mv.type='for_packaging',mv.amount,0)),0) AS packaging_qty,
        COALESCE(SUM(IF(mv.type='damaged',mv.amount,0)),0) AS damaged_qty,0 AS reserved{$periodSelect}
        FROM products p LEFT JOIN (SELECT m.product_id,b.type,SUM(m.qty_change) AS amount{$periodFields}
            FROM stock_movements m JOIN bins b ON b.id=m.bin_id WHERE {$date} < ? AND {$scope}
            GROUP BY m.product_id,b.type) mv ON mv.product_id=p.id
        WHERE (".rs8_product_visible_sql('p').") AND ({$visibility}) {$extra} GROUP BY p.id ORDER BY p.name";
    return ['sql'=>$sql,'params'=>$params,'neutralized'=>$neutralized];
}
function rs8_historical_bin_spec(array $window,int $product,array $neutralized): array {
    $date=rs8_ledger_document_date_sql('m');
    $scope=rs8_history_physical_scope_sql('m','b',$neutralized);
    $extra=$product>0?' AND p.id='.$product:'';
    return ['sql'=>"SELECT p.sku,p.name,l.code AS location,b.id AS bin_id,b.code AS bin,b.type,p.unit,SUM(m.qty_change) AS qty
        FROM stock_movements m JOIN products p ON p.id=m.product_id JOIN bins b ON b.id=m.bin_id JOIN locations l ON l.id=b.location_id
        WHERE {$date} < ? AND ".rs8_product_visible_sql('p')." AND {$scope} {$extra}
        GROUP BY m.product_id,m.bin_id HAVING qty<>0 ORDER BY l.code,b.code,p.name",
        'params'=>[(string)$window['end_exclusive']]];
}
function rs8_historical_period_row(array $row): array {
    return [(int)$row['period_opening'],(int)$row['period_incoming'],(int)$row['period_outgoing'],(int)$row['period_closing']];
}
