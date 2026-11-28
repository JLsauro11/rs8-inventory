<?php
declare(strict_types=1);

/** v7.07: use documented prechecked/checked receiving and release postings. */
function rs8_void_source_verified(string $kind,array $row): bool {
    return match($kind){
        'receiving'=>(int)($row['counted_by']??0)>0&&(int)($row['posted_by']??0)>0&&($row['status']??'')==='posted',
        'outbound'=>(int)($row['dispatched_by']??0)>0&&in_array($row['status']??'',['dispatched','delivered'],true)&&
            ((int)($row['checked_by']??0)>0||(($row['workflow_mode']??'')==='prechecked'&&(int)($row['approved_by']??0)>0)),
        default=>false,
    };
}
/** An independently approved receiving/release void is not evidence that this document was corrected. */
function rs8_void_line_requires_count(array $line,string $mode='reverse',bool $recountAll=false): bool {
    if($mode==='record_only'||$recountAll||!empty($line['source_requires_count'])||!empty($line['later_audits']))return true;
    foreach($line['later'] as $m){
        if(empty($line['verified_source'])||($m['movement_type']??'')!=='void_reversal'||(int)($m['independent_void']??0)!==1)return true;
    }
    return false;
}
function rs8_void_verification_basis(array $line,?int $actual): string {
    if($actual!==null)return 'physical_count';
    return !empty($line['verified_source'])?'existing_verified_transaction':'ledger_review';
}
