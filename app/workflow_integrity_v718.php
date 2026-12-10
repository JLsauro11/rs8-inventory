<?php
declare(strict_types=1);

/** v7.18: use the existing operational write lock, immutable ledger and audit log.
 * No stock, existing dates, attachments or historical approval records are rewritten. */
function rs8_v718_ref_key(string $ref): string {
    return str_replace(' ','',rs8_name_match_key($ref));
}
function rs8_v718_assert_reference(string $kind,int $warehouse,string $ref,?string $sha=null,int $ownRecord=0,int $ownDraft=0,int $replacement=0,bool $manual=false): int {
    [$table,$field]=match($kind){'receiving'=>['receivings','expected_ref'],'outbound'=>['outbounds','request_ref'],default=>throw new RuntimeException('Invalid document direction.')};
    assert_location_visible($warehouse);
    $key=rs8_v718_ref_key($ref);
    if($key==='')throw new RuntimeException('Enter a valid document reference containing letters or numbers.');
    if(!rs8_packaging_schema_ready()||!rs8_intake_schema_ready()||!rs8_replacement_schema_ready())throw new RuntimeException('Complete the receipt and Product Verification database upgrades before creating a transaction.');
    foreach(all("SELECT id,document_ref,document_sha FROM product_intake_drafts WHERE direction=? AND location_id=? AND status NOT IN ('completed','cancelled')",[$kind,$warehouse]) as $draft){
        if((int)$draft['id']===$ownDraft)continue;
        if(rs8_v718_ref_key((string)$draft['document_ref'])===$key||($sha!==null&&hash_equals((string)$draft['document_sha'],$sha)))throw new RuntimeException('This document already has an active Product Verification request. Resume or resolve that request instead.');
    }
    // Include manual and historical transactions; the scan-specific revision chain
    // is independently validated by rs8_replacement_candidate at commit time.
    $matches=[];
    foreach(all("SELECT * FROM $table WHERE location_id=? AND id<>? AND $field IS NOT NULL ORDER BY id",[$warehouse,$ownRecord]) as $row){
        if(rs8_v718_ref_key((string)$row[$field])===$key)$matches[]=$row;
    }
    $manualOriginal=0;
    foreach($matches as $row){
        $id=(int)$row['id'];
        $scan=one('SELECT id,active_slot FROM receipt_documents WHERE direction=? AND location_id=? AND record_id=? LIMIT 1',[$kind,$warehouse,$id]);
        if(!$manual&&$replacement>0&&$row['status']==='cancelled'&&$scan&&($id===$replacement||$scan['active_slot']===null))continue;
        // Admin Officers must use a specific, server-validated original; retain the legacy confirmation path for Admin only.
        if($manual&&$row['status']==='cancelled'&&!$scan&&(($replacement>0&&is_role('admin','admin_officer'))||($replacement===0&&is_role('admin')&&($_POST['manual_replace_confirmed']??'')==='yes'))){
            if(one("SELECT id FROM cancellation_requests WHERE record_type=? AND record_id=? AND status='pending'",[$kind,$id]))throw new RuntimeException('Resolve the pending cancellation first.');
            $posted=($kind==='receiving'?!empty($row['posted_at']):!empty($row['dispatched_at']))||one('SELECT id FROM stock_movements WHERE source_type=? AND source_id=? LIMIT 1',[$kind,$id]);
            $c=one("SELECT * FROM cancellation_requests WHERE record_type=? AND record_id=? AND status='approved' AND operation=? ORDER BY id DESC LIMIT 1",[$kind,$id,$posted?'stock_void':'legacy']);
            if(!$c)throw new RuntimeException('The cancelled manual transaction lacks an approved cancellation. Contact Admin.');
            if($posted)rs8_v708_verify_approved_void($c,$row);
            $manualOriginal=$id;continue;
        }
        throw new RuntimeException('Document reference already exists in this warehouse and direction ('.$row['doc_no'].'). Open the existing record or use an authorized corrected replacement.');
    }
    // Manual input cannot bypass a historical scanned identity even if its
    // transaction reference was imported differently in an older version.
    if($manual){
        foreach(all('SELECT document_ref FROM receipt_documents WHERE direction=? AND location_id=?',[$kind,$warehouse]) as $scan){
            if(rs8_v718_ref_key((string)$scan['document_ref'])===$key)throw new RuntimeException('This reference belongs to a scanned document. Use the controlled scanned replacement workflow.');
        }
    }
    if($manual&&$replacement>0&&$manualOriginal!==$replacement)throw new RuntimeException('Choose the latest eligible cancelled manual original for this reference.');
    if($manual&&($_POST['manual_replace_confirmed']??'')==='yes'&&!$manualOriginal)throw new RuntimeException('No approved cancelled manual document with this reference was found. Clear the replacement confirmation for a new document.');
    return $manualOriginal;
}

/** Pre-existing pending documents must also be checked before their first
 * stock posting. Ignore cancelled history; never permit two live documents. */
function rs8_v718_require_unique_posting(string $kind,array $row): void {
    [$table,$field]=match($kind){'receiving'=>['receivings','expected_ref'],'outbound'=>['outbounds','request_ref'],default=>throw new RuntimeException('Invalid document direction.')};
    $key=rs8_v718_ref_key((string)($row[$field]??''));
    if($key==='')return; // historical documents may lack an external reference
    foreach(all("SELECT id,doc_no,$field FROM $table WHERE location_id=? AND id<>? AND status<>'cancelled' AND $field IS NOT NULL",[(int)$row['location_id'],(int)$row['id']]) as $other){
        if(rs8_v718_ref_key((string)$other[$field])===$key)throw new RuntimeException('Another active transaction has the same document reference ('.$other['doc_no'].'). Resolve the duplicate before posting. No stock changed.');
    }
    foreach(all("SELECT id,document_ref FROM product_intake_drafts WHERE direction=? AND location_id=? AND status NOT IN ('completed','cancelled')",[$kind,(int)$row['location_id']]) as $draft){
        if(rs8_v718_ref_key((string)$draft['document_ref'])===$key)throw new RuntimeException('An active Product Verification request has the same reference. Resolve it before posting. No stock changed.');
    }
}

function rs8_v718_snapshot_id(int $bin,int $product=0): int {
    $sql='SELECT COALESCE(MAX(id),0) FROM stock_movements WHERE bin_id=?';$args=[$bin];
    if($product>0){$sql.=' AND product_id=?';$args[]=$product;}
    return (int)scalar($sql,$args);
}
function rs8_v718_save_snapshot(string $kind,int $id,int $bin,int $product=0): void {
    audit_event('count_snapshot_v718',$kind,$id,'movement='.rs8_v718_snapshot_id($bin,$product));
}
function rs8_v718_snapshot_current(string $kind,array $row,int $bin,int $product=0): bool {
    $marker=one("SELECT details FROM activity_log WHERE action='count_snapshot_v718' AND entity_type=? AND entity_id=? ORDER BY id DESC LIMIT 1",[$kind,(int)$row['id']]);
    if($marker){
        if(!preg_match('/^movement=(\d+)$/D',(string)$marker['details'],$m))return false;
        return (int)$m[1]===rs8_v718_snapshot_id($bin,$product);
    }
    // Older open records have no movement-ID snapshot. Same-second movements
    // are conservatively considered stale; do not invent a historical snapshot.
    $date=(string)($row['created_at']??'');
    if(!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$date))return false;
    $sql='SELECT id FROM stock_movements WHERE bin_id=? AND created_at>=?';$args=[$bin,$date];
    if($product>0){$sql.=' AND product_id=?';$args[]=$product;}
    return !one($sql.' LIMIT 1',$args);
}
function rs8_v718_require_snapshot(string $kind,array $row,int $bin,int $product=0): void {
    if(!rs8_v718_snapshot_current($kind,$row,$bin,$product))throw new RuntimeException('Stock movements occurred after the count snapshot. Cancel this stale request and start a fresh physical count. No stock changed.');
}
function rs8_v718_assert_single_audit(int $bin,int $exclude=0): void {
    if(one("SELECT id FROM audits WHERE bin_id=? AND id<>? AND status IN ('counting','investigating','pending_approval','approved') LIMIT 1",[$bin,$exclude]))throw new RuntimeException('An active audit already exists for this storage bin. Complete or cancel it before starting or approving another audit.');
}
function rs8_v718_attachment_ready(array $a,?string $sha=null): bool {
    return rs8_source_inspect('uploads',(string)$a['stored_name'],$sha,(int)$a['byte_size'],(string)$a['mime_type'])['state']==='ready';
}
function rs8_v718_require_evidence(string $kind,int $id,string $message): void {
    foreach(all('SELECT * FROM attachments WHERE record_type=? AND record_id=? ORDER BY id DESC',[$kind,$id]) as $a){
        if(rs8_v718_attachment_ready($a))return;
    }
    throw new RuntimeException($message);
}
/** A new scan is explicitly associated with its attachment; older scans may be
 * identified only by an exact checksum, not merely their filenames or position. */
function rs8_v718_receipt_attachment_sha(array $a): ?string {
    $kind=(string)$a['record_type'];$id=(int)$a['record_id'];
    if(!in_array($kind,['receiving','outbound'],true))return null;
    $doc=one('SELECT sha256 FROM receipt_documents WHERE direction=? AND record_id=? ORDER BY id DESC LIMIT 1',[$kind,$id]);
    if(!$doc)return null;
    $marker=one("SELECT details FROM activity_log WHERE action='receipt_source_attachment_v718' AND entity_type=? AND entity_id=? ORDER BY id DESC LIMIT 1",[$kind,$id]);
    if($marker)return $marker['details']==='attachment='.(int)$a['id']?(string)$doc['sha256']:null;
    return rs8_v718_attachment_ready($a,(string)$doc['sha256'])?(string)$doc['sha256']:null;
}
function rs8_v718_require_receipt_source(string $kind,int $id): void {
    $doc=one('SELECT sha256 FROM receipt_documents WHERE direction=? AND record_id=? ORDER BY id DESC LIMIT 1',[$kind,$id]);
    if(!$doc)return; // manual or legacy document with no scan
    foreach(all('SELECT * FROM attachments WHERE record_type=? AND record_id=? ORDER BY id',[$kind,$id]) as $a){
        if(rs8_v718_receipt_attachment_sha($a)!==null&&rs8_v718_attachment_ready($a,(string)$doc['sha256']))return;
    }
    throw new RuntimeException('Original scanned source is missing or does not match its saved checksum. Restore the exact original file before approving. No stock changed.');
}
function rs8_v718_require_intake_source(array $d): void {
    if(rs8_source_inspect('uploads',(string)$d['document_stored'],(string)$d['document_sha'],(int)$d['document_size'],(string)$d['document_mime'])['state']!=='ready')throw new RuntimeException('Restore the original verified source document before matching or approving products.');
}
/** Only an explicit POD upload made on a dispatched record can confirm delivery.
 * Its content is fingerprinted; a scan uploaded as the original source cannot
 * also serve as proof merely by relabeling the same bytes. */
function rs8_v718_pod_id(int $id): int {
    $source=one("SELECT sha256 FROM receipt_documents WHERE direction='outbound' AND record_id=? ORDER BY id DESC LIMIT 1",[$id]);
    foreach(all("SELECT details FROM activity_log WHERE action='pod_evidence_attached_v718' AND entity_type='outbound' AND entity_id=? ORDER BY id DESC",[$id]) as $event){
        if(!preg_match('/^attachment=(\d+); sha=([a-f0-9]{64})$/D',(string)$event['details'],$m))continue;
        if($source&&hash_equals((string)$source['sha256'],$m[2]))continue;
        $a=one("SELECT * FROM attachments WHERE id=? AND record_type='outbound' AND record_id=?",[(int)$m[1],$id]);
        if($a&&rs8_v718_attachment_ready($a,$m[2]))return (int)$m[1];
    }
    return 0;
}
function rs8_v718_return_remaining(int $line,int $shipped,int $exclude): int {
    $allocated=(int)scalar("SELECT COALESCE(SUM(rl.qty_received),0) FROM return_lines rl JOIN return_cases r ON r.id=rl.return_id WHERE rl.outbound_line_id=? AND r.id<>? AND r.status IN ('received','inspected','posted')",[$line,$exclude]);
    return max(0,$shipped-$allocated);
}
