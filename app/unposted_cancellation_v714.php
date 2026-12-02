<?php
declare(strict_types=1);

/** Only pre-posting Receiving/Releasing states qualify; never DR-only or stock void. */
function rs8_unposted_cancel_state(string $kind,array $row,string $operation='legacy'): bool {
    if($operation!=='legacy'||(int)($row['location_id']??0)<1)return false;
    $status=(string)($row['status']??'');
    if($kind==='receiving')return in_array($status,['expected','counted'],true)&&empty($row['posted_at'])&&empty($row['posted_by']);
    if($kind==='outbound')return in_array($status,['requested','approved','picking','checked'],true)&&empty($row['dispatched_at'])&&empty($row['dispatched_by'])&&empty($row['delivered_at'])&&empty($row['dr_voided'])&&empty($row['fulfillment_ref']);
    return false;
}
function rs8_supervisor_direct_cancel_allowed(string $kind,array $row,string $operation='legacy'): bool {
    return is_role('warehouse_supervisor')&&rs8_unposted_cancel_state($kind,$row,$operation)&&in_array((int)$row['location_id'],assigned_location_ids(),true);
}
/** Run within the same transaction after the original document is locked. */
function rs8_assert_unposted_cancel(string $kind,array $row,string $operation='legacy'): void {
    if(!rs8_unposted_cancel_state($kind,$row,$operation))throw new RuntimeException('This document is no longer eligible for direct unposted cancellation. Reload the record. Posted voids require Admin approval.');
    assert_location_visible((int)$row['location_id']);
    if((int)scalar('SELECT COUNT(*) FROM stock_movements WHERE source_type=? AND source_id=?',[$kind,(int)$row['id']])!==0)throw new RuntimeException('This document already has stock movements. Direct cancellation is blocked; ask Admin to reconcile the posting.');
}
function rs8_unposted_pending_reusable(array $pending,string $kind,array $row): bool {
    return ($pending['status']??'')==='pending'&&($pending['operation']??'legacy')==='legacy'
        &&($pending['record_type']??'')===$kind&&(int)($pending['record_id']??0)===(int)$row['id']
        &&(int)($pending['location_id']??0)===(int)$row['location_id']
        &&(empty($pending['requested_status'])||$pending['requested_status']===$row['status'])
        &&rs8_unposted_cancel_state($kind,$row);
}
