<?php
declare(strict_types=1);
/**
 * RS8 v5.8 — remove incorrect catalog entries without erasing physical-stock
 * evidence. Opening Balance is reversible ONLY if nothing else ever happened
 * to that product. Both the original and reversal stay in stock_movements.
 */
function rs8_product_soft_delete_column_ready(): bool {
    static $ready=null;
    if ($ready!==null) return $ready;
    try {
        return $ready=(int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='products' AND COLUMN_NAME='deleted_at'")===1;
    } catch (Throwable) { return $ready=false; }
}
function rs8_product_visible_sql(string $alias='p'): string {
    if (!preg_match('/^[A-Za-z][A-Za-z0-9_]*$/D',$alias)) throw new LogicException('Invalid product table alias.');
    return rs8_product_soft_delete_column_ready() ? $alias.'.deleted_at IS NULL' : '1=1';
}
function product_opening_delete_schema_ready(): bool {
    static $ready=null;
    if ($ready!==null) return $ready;
    try {
        if (!product_delete_schema_ready()) return $ready=false;
        $columns=(int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='products' AND COLUMN_NAME IN ('deleted_at','deleted_by','deleted_reference')");
        $kind=(string)scalar("SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='stock_movements' AND COLUMN_NAME='movement_type'");
        return $ready=$columns===3 && str_contains($kind,"'opening_reversal'");
    } catch (Throwable) { return $ready=false; }
}

/**
 * Called with the product row locked FOR UPDATE in a MySQL transaction.
 * Fail closed if a document, non-opening ledger entry, unexplained bin balance,
 * or mismatched opening movement exists. An opening of 0/0 is still eligible.
 * This function DOES NOT change any rows.
 */
function rs8_opening_only_deletion_plan(array $product): array {
    if(!rs8_product_category_schema_ready())throw new RuntimeException('Run the v6.79 Product Category / Opening Balance database upgrade before deleting products with opening stock.');
    $id=(int)$product['id'];
    $display=(string)$product['name'];
    if (!empty($product['deleted_at'])) throw new RuntimeException('Product '.$display.' was already removed. Reload Manage Products. Nothing was deleted.');
    $relations=[
        'receiving_lines'=>'Receiving document',
        'outbound_lines'=>'Releasing / Delivery Receipt document',
        'audit_lines'=>'Inventory Audit',
        'transfers'=>'warehouse/bin Transfer',
    ];
    foreach($relations as $table=>$label) {
        if (one('SELECT 1 FROM '.$table.' WHERE product_id=? LIMIT 1',[$id])) {
            throw new RuntimeException('Cannot delete '.$display.': it already has a '.$label.'. Use Archive instead. No selected products were changed.');
        }
    }
    if (function_exists('rs8_adjustments_schema_ready') && rs8_adjustments_schema_ready() && one("SELECT id FROM inventory_adjustments WHERE product_id=? AND status IN ('draft','pending_approval') LIMIT 1",[$id])) {
        throw new RuntimeException('Cannot delete '.$display.': an open Inventory Adjustment exists. Cancel it first, then retry.');
    }
    $openingLines=all('SELECT bl.id,bl.opening_balance_id,bl.good_qty,bl.packaging_qty,bl.damaged_qty,ob.location_id FROM opening_balance_lines bl JOIN opening_balances ob ON ob.id=bl.opening_balance_id WHERE bl.product_id=? ORDER BY bl.id FOR UPDATE',[$id]);
    $lineMap=[];
    foreach($openingLines as $line) $lineMap[(int)$line['id']]=$line;
    $movements=all('SELECT m.id,m.bin_id,m.qty_change,m.movement_type,m.source_type,m.source_id,m.source_line_id,b.type AS bin_type,b.location_id FROM stock_movements m JOIN bins b ON b.id=m.bin_id WHERE m.product_id=? ORDER BY m.id FOR UPDATE',[$id]);
    $qtyByBin=[];$qtyByLine=[];
    foreach ($movements as $m) {
        if ($m['movement_type']!=='opening_balance') {
            throw new RuntimeException('Cannot delete '.$display.': a non-opening stock movement already exists ('.$m['movement_type'].'). Use Archive instead. No selected products were changed.');
        }
        $lineId=(int)$m['source_line_id'];
        $line=$lineMap[$lineId]??null;
        if ($m['source_type']!=='opening_balance' || !$line || (int)$m['source_id']!==(int)$line['opening_balance_id'] || (int)$m['location_id']!==(int)$line['location_id']) {
            throw new RuntimeException('Cannot delete '.$display.': opening ledger does not match its original count document. Request an inventory review.');
        }
        $qty=(int)$m['qty_change'];
        $type=(string)$m['bin_type'];
        if ($qty<=0 || !in_array($type,['available','for_packaging','damaged'],true)) {
            throw new RuntimeException('Cannot delete '.$display.': unexpected opening stock movement. Request an inventory review.');
        }
        $bin=(int)$m['bin_id'];
        $qtyByBin[$bin]=($qtyByBin[$bin]??0)+$qty;
        $qtyByLine[$lineId][$type]=($qtyByLine[$lineId][$type]??0)+$qty;
    }
    $good=0;$packaging=0;$damaged=0;
    foreach($openingLines as $line) {
        $lineId=(int)$line['id'];
        $expectedGood=(int)$line['good_qty'];$expectedPackaging=(int)$line['packaging_qty'];$expectedBad=(int)$line['damaged_qty'];
        if (($qtyByLine[$lineId]['available']??0)!==$expectedGood || ($qtyByLine[$lineId]['for_packaging']??0)!==$expectedPackaging || ($qtyByLine[$lineId]['damaged']??0)!==$expectedBad) {
            throw new RuntimeException('Cannot delete '.$display.': posted opening quantities do not reconcile with the stock ledger. Request an inventory review.');
        }
        $good+=$expectedGood;$packaging+=$expectedPackaging;$damaged+=$expectedBad;
    }
    // Lock EVERY balance row, including zero and HOLD bins. Nothing may be
    // hidden on another warehouse or an inactive bin.
    $balanceRows=all('SELECT bin_id,qty FROM stock_balances WHERE product_id=? ORDER BY bin_id FOR UPDATE',[$id]);
    foreach($balanceRows as $r) {
        $bin=(int)$r['bin_id'];
        if ((int)$r['qty']!==($qtyByBin[$bin]??0)) {
            throw new RuntimeException('Cannot delete '.$display.': the actual stock balance is different from its original opening stock. Reconcile inventory before deleting.');
        }
        unset($qtyByBin[$bin]);
    }
    if ($qtyByBin) throw new RuntimeException('Cannot delete '.$display.': missing warehouse stock balance. Request an inventory review.');
    return ['movements'=>$movements,'good'=>$good,'for_packaging'=>$packaging,'damaged'=>$damaged,'opening_lines'=>count($openingLines)];
}
/** Reversal stays in the append-only movement ledger; never DELETE movement rows. */
function rs8_reverse_opening_movement(int $productId,array $movement,string $reference): void {
    $bin=(int)$movement['bin_id'];$qty=(int)$movement['qty_change'];
    $onHand=lock_stock($productId,$bin);
    if ($qty<=0 || $onHand<$qty || $onHand-$qty<reservation($productId,$bin)) {
        throw new RuntimeException('Stock has changed or has active reservations. No products were deleted; refresh and reconcile inventory.');
    }
    q('UPDATE stock_balances SET qty=? WHERE product_id=? AND bin_id=?',[$onHand-$qty,$productId,$bin]);
    q('INSERT INTO stock_movements (product_id,bin_id,qty_change,movement_type,source_type,source_id,source_line_id,reference_no,notes,created_by) VALUES (?,?,?,?,?,?,?,?,?,?)',[
        $productId,$bin,-$qty,'opening_reversal','product_delete',$productId,(int)$movement['source_line_id'],$reference,
        'Controlled product removal; reverses opening stock movement #'.(int)$movement['id'].'. Original import/count evidence retained.',u_id(),
    ]);
}
/**
 * Atomic all-or-nothing single or multiple remove. Deleted products are hidden
 * from active catalog/stock screens but kept in the database for FK/audit trails.
 * NEVER physically delete stock_movements, opening lines or original XLSX files.
 */
function rs8_remove_products(array $ids,array $expectedSkus=[]): array {
    rs8_require_catalog_name_schema();
    if (!product_opening_delete_schema_ready()) throw new RuntimeException('Admin must run System Maintenance (v5.8) before deleting beginning-balance products.');
    $ids=array_values(array_unique(array_map('intval',$ids)));
    sort($ids,SORT_NUMERIC);
    if (!$ids || count($ids)>200 || min($ids)<1) throw new RuntimeException('Select 1–200 valid products to delete.');
    return rs8_product_mutex(static function() use($ids,$expectedSkus) {
        return tx(static function() use($ids,$expectedSkus) {
            $plans=[];
            // Validate EVERY selected product before posting even one reversal.
            foreach($ids as $id) {
                $p=one('SELECT * FROM products WHERE id=? AND deleted_at IS NULL FOR UPDATE',[$id]);
                if (!$p) throw new RuntimeException('A selected product no longer exists in the active catalog. Refresh before deleting; no products were changed.');
                if (isset($expectedSkus[$id]) && (string)$expectedSkus[$id]!==$p['sku']) {
                    throw new RuntimeException('Product selection is outdated. Refresh Manage Products before deleting.');
                }
                $plans[]=['product'=>$p,'plan'=>rs8_opening_only_deletion_plan($p)];
            }
            $reference='DEL-'.date('Ymd').'-'.strtoupper(bin2hex(random_bytes(5)));
            $totalGood=0;$totalPackaging=0;$totalDamaged=0;
            foreach($plans as $item) {
                $product=$item['product'];$plan=$item['plan'];$id=(int)$product['id'];
                foreach($plan['movements'] as $movement) rs8_reverse_opening_movement($id,$movement,$reference);
                q('UPDATE products SET is_active=0,name_identity=NULL,deleted_at=NOW(),deleted_by=?,deleted_reference=? WHERE id=? AND deleted_at IS NULL',[u_id(),$reference,$id]);
                $totalGood+=(int)$plan['good'];$totalPackaging+=(int)$plan['for_packaging'];$totalDamaged+=(int)$plan['damaged'];
                audit_event('product_deleted','product',$id,
                    'SKU='.$product['sku'].'; Name='.$product['name'].'; Reference='.$reference.
                    '; Reversed Good='.(int)$plan['good'].' For Packaging='.(int)$plan['for_packaging'].' Damage='.(int)$plan['damaged'].
                    '; Opening entries='.(int)$plan['opening_lines'].'; opening/import and ledger history retained');
            }
            return ['count'=>count($plans),'good'=>$totalGood,'for_packaging'=>$totalPackaging,'damaged'=>$totalDamaged,'reference'=>$reference];
        });
    });
}
