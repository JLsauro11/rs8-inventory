<?php
declare(strict_types=1);
require_once __DIR__.'/document_dates_v741.php';

function lock_stock(int $product,int $bin): int {
    q('INSERT INTO stock_balances (product_id,bin_id,qty) VALUES (?,?,0) ON DUPLICATE KEY UPDATE qty=qty',[$product,$bin]);
    $row = one('SELECT qty FROM stock_balances WHERE product_id=? AND bin_id=? FOR UPDATE',[$product,$bin]);
    return (int)($row['qty'] ?? 0);
}
function reservation(int $product,int $bin,int $exclude=0): int {
    $sql="SELECT COALESCE(SUM(l.qty_requested),0) FROM outbound_lines l JOIN outbounds o ON o.id=l.outbound_id WHERE l.product_id=? AND l.bin_id=? AND o.status IN ('approved','picking','checked')";
    $args=[$product,$bin];
    if ($exclude>0) { $sql.=' AND o.id<>?'; $args[]=$exclude; }
    return (int)scalar($sql,$args);
}
function available_to_promise(int $product,int $bin): int {
    return (int)scalar('SELECT COALESCE(qty,0) FROM stock_balances WHERE product_id=? AND bin_id=?',[$product,$bin]) - reservation($product,$bin);
}
function assert_active_product(int $id): array {
    return one('SELECT * FROM products WHERE id=? AND is_active=1 AND '.rs8_product_visible_sql('products'),[$id]) ?? throw new RuntimeException('Product missing/inactive.');
}
function assert_bin(int $id,?string $type=null): array {
    $sql='SELECT b.*,l.name AS location_name FROM bins b JOIN locations l ON l.id=b.location_id WHERE b.id=? AND b.is_active=1 AND l.is_active=1';
    $b=one($sql,[$id]) ?? throw new RuntimeException('Storage bin missing/inactive.');
    assert_location_visible((int)$b['location_id']);
    if ($type && $b['type']!==$type) throw new RuntimeException('Invalid bin condition. A '.rs8_bin_condition_label($type).' bin is required.');
    return $b;
}
function move_stock(int $product,int $bin,int $change,string $type,string $source,int $sourceId,?int $lineId,string $ref,string $note='',int $excludeReservation=0): void {
    if ($change===0) return;
    $old=lock_stock($product,$bin);
    $new=$old+$change;
    if ($new<0) throw new RuntimeException('Insufficient physical stock in storage bin (product #'.$product.').');
    $b=assert_bin($bin);
    if ($change<0 && $b['type']==='available') {
        $reserved=reservation($product,$bin,$excludeReservation);
        if ($new<$reserved) throw new RuntimeException('Stock already reserved for other approved releasing requests.');
    }
    q('UPDATE stock_balances SET qty=? WHERE product_id=? AND bin_id=?',[$new,$product,$bin]);
    $values=[$product,$bin,$change,$type,$source,$sourceId,$lineId,$ref,substr($note,0,500),u_id()];
    if(rs8_document_dates_schema_ready()) {
        $values[]=rs8_movement_source_document_date($source,$sourceId,$type);
        q('INSERT INTO stock_movements (product_id,bin_id,qty_change,movement_type,source_type,source_id,source_line_id,reference_no,notes,created_by,document_date) VALUES (?,?,?,?,?,?,?,?,?,?,?)',$values);
    }else{
        q('INSERT INTO stock_movements (product_id,bin_id,qty_change,movement_type,source_type,source_id,source_line_id,reference_no,notes,created_by) VALUES (?,?,?,?,?,?,?,?,?,?)',$values);
    }
}
function completed_return_qty(int $outboundLineId): int {
    return (int)scalar("SELECT COALESCE(SUM(rl.qty_received),0) FROM return_lines rl JOIN return_cases r ON r.id=rl.return_id WHERE rl.outbound_line_id=? AND r.status='posted'",[$outboundLineId]);
}
function bin_label(int $bin): string {
    $x=one('SELECT CONCAT(l.code," / ",b.code) AS label FROM bins b JOIN locations l ON l.id=b.location_id WHERE b.id=?',[$bin]);
    return (string)($x['label']??'#'.$bin);
}
