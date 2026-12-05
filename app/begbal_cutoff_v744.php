<?php
declare(strict_types=1);

/** One-time legacy cutoff authorized by Admin in System Maintenance.
 * The original count date was not recorded; 2026-11-01 is a designated
 * inventory cutoff, NOT a claim that a physical count happened that day.
 * Do not apply this date to newly registered items or other warehouses. */
const RS8_V744_CUTOFF = '2026-11-01';
const RS8_V744_LINE_HASH = '0b2e032b2aeeca082975caead545ea5ccd73863eca9dc20721667fafd40d0235';

function rs8_v744_target(bool $lock=false): ?array {
    return one("SELECT id,doc_no,location_id,row_count,total_good,total_packaging,total_damaged,document_date
        FROM opening_balances WHERE doc_no=? AND reference_label=?".($lock?' FOR UPDATE':''),
        ['OPEN-000014','OPC-IMPORT-20261118-56019AD4']);
}
function rs8_v744_line_fingerprint(array $lines): string {
    $rows=[];
    foreach($lines as $line){
        $values=[];
        foreach(['id','product_id','excel_row','good_qty','packaging_qty','damaged_qty'] as $key)$values[]=(string)(int)$line[$key];
        $rows[]=implode('|',$values);
    }
    return hash('sha256',implode("\n",$rows));
}
/** No matching legacy batch on a fresh installation: migration not applicable.
 * The audit marker is written only in the same transaction as the verified
 * backfill. Never rerun this operation on subsequent new opening documents. */
function rs8_legacy_begbal_cutoff_ready(): bool {
    if(!rs8_opening_item_dates_schema_ready())return false;
    $batch=rs8_v744_target();
    if(!$batch)return true;
    $id=(int)$batch['id'];
    return (bool)scalar("SELECT 1 FROM activity_log WHERE action='opening_cutoff_v744' AND entity_type='opening_balance' AND entity_id=? LIMIT 1",[$id]);
}

/** Validate original condition quantities and exact movement linkage. This also
 * supports zero-count original item lines, which have no stock movement. */
function rs8_v744_validate_original(array $batch,array $lines,array $moves): void {
    $id=(int)$batch['id'];$location=(int)$batch['location_id'];
    if($batch['document_date']!==null && $batch['document_date']!==RS8_V744_CUTOFF)
        throw new RuntimeException('The original opening batch has a different Document Date. No dates were changed.');
    $expected=[];$actual=[];
    foreach($lines as $line){
        $lineId=(int)$line['id'];
        if($line['document_date']!==null && $line['document_date']!==RS8_V744_CUTOFF)
            throw new RuntimeException('An original BEGBAL item already has a different Document Date. Resolve the conflict before running this upgrade.');
        $expected[$lineId]=['product_id'=>(int)$line['product_id'],'available'=>(int)$line['good_qty'],
            'for_packaging'=>(int)$line['packaging_qty'],'damaged'=>(int)$line['damaged_qty']];
        $actual[$lineId]=['available'=>0,'for_packaging'=>0,'damaged'=>0];
    }
    foreach($moves as $move){
        $lineId=(int)$move['source_line_id'];$kind=(string)$move['type'];
        if(!isset($expected[$lineId],$actual[$lineId][$kind]) ||
           (int)$move['source_id']!==$id || (int)$move['location_id']!==$location ||
           (int)$move['product_id']!==$expected[$lineId]['product_id'] || (int)$move['qty_change']<=0 ||
           ($move['document_date']!==null && $move['document_date']!==RS8_V744_CUTOFF))
            throw new RuntimeException('Original BEGBAL movement links or dates do not match. No dates were changed.');
        $actual[$lineId][$kind]+=(int)$move['qty_change'];
    }
    foreach($expected as $lineId=>$line){
        unset($line['product_id']);
        if($line!==$actual[$lineId])throw new RuntimeException('An original item count does not reconcile with its opening movements. No dates were changed.');
    }
}
/** Rows are already sorted by the proposed document-date ledger order. Confirm
 * no negative historical bin or warehouse-item balance, and reconcile the final
 * movements against the live stock balance rows. No quantities are written. */
function rs8_v744_validate_running_balances(array $rows,array $stocks): void {
    $byBin=[];$byProduct=[];
    foreach($rows as $r){
        $product=(int)$r['product_id'];$key=$product.':'.(int)$r['bin_id'];$delta=(int)$r['qty_change'];
        $byBin[$key]=($byBin[$key]??0)+$delta;
        $byProduct[$product]=($byProduct[$product]??0)+$delta;
        if($byBin[$key]<0 || $byProduct[$product]<0)
            throw new RuntimeException('November 1 would create a negative historical balance for product #'.$product.' at movement #'.(int)$r['id'].'. No dates were changed.');
    }
    $physical=[];
    foreach($stocks as $r)$physical[(int)$r['product_id'].':'.(int)$r['bin_id']]=(int)$r['qty'];
    foreach(array_unique(array_merge(array_keys($byBin),array_keys($physical))) as $key){
        if(($byBin[$key]??0)!==($physical[$key]??0))
            throw new RuntimeException('Current physical stock does not reconcile with the ledger for product/bin '.$key.'. No dates were changed.');
    }
}

function rs8_apply_legacy_begbal_cutoff_v744(): array {
    require_role('admin');
    if(!rs8_opening_item_dates_schema_ready())throw new RuntimeException('Complete v7.43 before this update.');
    // The maintenance POST already holds the application inventory write lock.
    // Keep the whole metadata update, validation, and audit marker atomic.
    return tx(function(){
        $batch=rs8_v744_target(true);
        if(!$batch)return ['items'=>0,'movements'=>0,'not_applicable'=>true];
        $id=(int)$batch['id'];$location=(int)$batch['location_id'];
        if((bool)scalar("SELECT 1 FROM activity_log WHERE action='opening_cutoff_v744' AND entity_type='opening_balance' AND entity_id=? LIMIT 1",[$id]))
            return ['items'=>0,'movements'=>0,'already_applied'=>true];
        // Fingerprint of immutable original count rows from the reviewed Dec 5
        // snapshot. No product names or operational dump are stored in code.
        if($id!==14 || $location!==3 || (int)$batch['row_count']!==534 ||
           [(int)$batch['total_good'],(int)$batch['total_packaging'],(int)$batch['total_damaged']]!==[160737,4369,1830])
            throw new RuntimeException('The original legacy opening batch differs from the reviewed backup. No dates were changed.');
        $lines=all('SELECT id,product_id,excel_row,good_qty,packaging_qty,damaged_qty,document_date FROM opening_balance_lines WHERE opening_balance_id=? ORDER BY id FOR UPDATE',[$id]);
        if(count($lines)!==534 || !hash_equals(RS8_V744_LINE_HASH,rs8_v744_line_fingerprint($lines)))
            throw new RuntimeException('Original item records differ from the reviewed backup. No dates were changed.');
        $moves=all("SELECT m.id,m.product_id,m.source_id,m.source_line_id,m.qty_change,m.document_date,b.location_id,b.type
            FROM stock_movements m LEFT JOIN opening_balance_lines bl ON bl.id=m.source_line_id
            LEFT JOIN bins b ON b.id=m.bin_id
            WHERE m.source_type='opening_balance' AND m.movement_type='opening_balance'
            AND (m.source_id=? OR bl.opening_balance_id=?) ORDER BY m.id FOR UPDATE",[$id,$id]);
        if(count($moves)!==333)throw new RuntimeException('Original opening movement count differs from the reviewed backup. No dates were changed.');
        rs8_v744_validate_original($batch,$lines,$moves);

        // Re-simulate against current live data; later legitimate transactions
        // are retained. Older Receiving/Releasing/adjustment dates never change.
        $ledger=all("SELECT m.id,m.product_id,m.bin_id,m.qty_change,
            CASE WHEN m.source_type='opening_balance' AND m.movement_type='opening_balance' AND m.source_id=?
                THEN ? ELSE COALESCE(m.document_date,DATE(m.created_at)) END AS cutoff_sort_date
            FROM stock_movements m JOIN bins b ON b.id=m.bin_id
            JOIN opening_balance_lines bl ON bl.product_id=m.product_id AND bl.opening_balance_id=?
            WHERE b.location_id=?
            ORDER BY cutoff_sort_date,CASE WHEN m.movement_type='opening_balance' THEN 0 ELSE 1 END,m.created_at,m.id",
            [$id,RS8_V744_CUTOFF,$id,$location]);
        $stocks=all("SELECT s.product_id,s.bin_id,s.qty FROM stock_balances s JOIN bins b ON b.id=s.bin_id
            JOIN opening_balance_lines bl ON bl.product_id=s.product_id AND bl.opening_balance_id=?
            WHERE b.location_id=?",[$id,$location]);
        rs8_v744_validate_running_balances($ledger,$stocks);

        $expectedLines=count(array_filter($lines,static fn($r)=>$r['document_date']===null));
        $expectedMoves=count(array_filter($moves,static fn($r)=>$r['document_date']===null));
        $changedLines=q('UPDATE opening_balance_lines SET document_date=? WHERE opening_balance_id=? AND document_date IS NULL',[RS8_V744_CUTOFF,$id])->rowCount();
        $changedMoves=q("UPDATE stock_movements m JOIN opening_balance_lines bl
            ON bl.id=m.source_line_id AND bl.product_id=m.product_id AND bl.opening_balance_id=m.source_id
            SET m.document_date=? WHERE bl.opening_balance_id=? AND m.source_type='opening_balance'
            AND m.movement_type='opening_balance' AND m.document_date IS NULL",[RS8_V744_CUTOFF,$id])->rowCount();
        if($changedLines!==$expectedLines || $changedMoves!==$expectedMoves)
            throw new RuntimeException('Date metadata update did not match the reviewed records. All changes were rolled back.');
        $verifiedLines=(int)scalar('SELECT COUNT(*) FROM opening_balance_lines WHERE opening_balance_id=? AND document_date=?',[$id,RS8_V744_CUTOFF]);
        $verifiedMoves=(int)scalar("SELECT COUNT(*) FROM stock_movements WHERE source_type='opening_balance' AND movement_type='opening_balance' AND source_id=? AND document_date=?",[$id,RS8_V744_CUTOFF]);
        if($verifiedLines!==534 || $verifiedMoves!==333)
            throw new RuntimeException('Final date verification failed. All changes were rolled back.');
        audit_event('opening_cutoff_v744','opening_balance',$id,
            'Admin-designated legacy BEGBAL cutoff 2026-11-01 (original physical count date unavailable). OPEN-000014 / 534 item lines / 333 original opening movements / '. $changedLines.' missing item dates and '.$changedMoves.' missing movement dates populated. Original quantities, references and posting timestamps retained; all other document dates unchanged.');
        return ['items'=>$changedLines,'movements'=>$changedMoves];
    });
}
