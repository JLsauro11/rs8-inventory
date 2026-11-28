<?php
declare(strict_types=1);
/** v6.75: preserve historical HOLD/quarantine bins; packaging is a separate condition. */
function rs8_bin_packaging_schema_ready(): bool {
    $type=scalar("SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bins' AND COLUMN_NAME='type' LIMIT 1");
    return is_string($type) && str_contains($type,"'for_packaging'");
}
/** User-friendly labels never change the internal stock disposition or historical records. */
function rs8_bin_condition_label(string $type): string {
    return match($type) {
        'available' => 'Good',
        'for_packaging' => 'For Packaging',
        'damaged' => 'Damage',
        'hold' => 'Archived legacy storage',
        default => nice_status($type),
    };
}
function rs8_bin_condition_badge(string $type): string {
    $tone=match($type){
        'available' => 'success',
        'damaged' => 'danger',
        'for_packaging' => 'warning',
        'hold' => 'warning',
        default => 'neutral',
    };
    return '<span class="pill '.$tone.($type==='for_packaging'?' rs8-packaging-badge':'').'">'.h(rs8_bin_condition_label($type)).'</span>';
}
/** Deterministic, per-warehouse, monotonically increasing human-readable bin code.
 * Called while the parent locations row is FOR UPDATE, preventing two simultaneous
 * application requests from selecting the same code. Never reuses archived codes.
 */
function rs8_generated_bin_code(array $existingCodes,string $type): string {
    $prefix=match($type) {
        'available'=>'GOOD',
        'for_packaging'=>'PACK',
        'damaged'=>'DMG',
        default=>throw new InvalidArgumentException('Unsupported automatically generated bin condition.'),
    };
    $maximum=0;
    foreach($existingCodes as $code) {
        if(!is_string($code)) continue;
        if(preg_match('/^'.preg_quote($prefix,'/').'-(\d+)$/D',strtoupper($code),$matches)) {
            $number=(int)$matches[1];
            if($number>$maximum) $maximum=$number;
        }
    }
    if($maximum>=999999999) throw new RuntimeException('Automatic bin code sequence has reached its limit. Contact the administrator.');
    return $prefix.'-'.str_pad((string)($maximum+1),4,'0',STR_PAD_LEFT);
}
