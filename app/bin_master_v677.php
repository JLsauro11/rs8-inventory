<?php
/** v6.77: three active inventory conditions, without rewriting immutable legacy records. */
declare(strict_types=1);
function rs8_three_conditions_schema_ready(): bool {
    try {
        if (!rs8_bin_packaging_schema_ready() || !rs8_packaging_bin_seed_ready()) return false;
        $cols=[
            'outbound_lines'=>['quality_disposition', "'for_packaging'"],
            'return_lines'=>['disposition', "'for_packaging'"],
            'stock_movements'=>['movement_type', "'return_packaging'"],
        ];
        foreach ($cols as $table=>$meta) {
            $type=scalar("SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='".$table."' AND COLUMN_NAME='".$meta[0]."' LIMIT 1");
            if (!is_string($type) || !str_contains($type,$meta[1])) return false;
        }
        return (int)scalar("SELECT COUNT(*) FROM bins WHERE type='hold' AND is_active=1")===0
            && (int)scalar("SELECT COUNT(*) FROM stock_balances s JOIN bins b ON b.id=s.bin_id WHERE b.type='hold' AND s.qty<>0")===0;
    } catch(Throwable $e) {
        error_log('Three-condition schema check: '.get_class($e));
        return false;
    }
}
function rs8_three_conditions_require_ready(): void {
    if (!rs8_three_conditions_schema_ready()) {
        throw new RuntimeException('Run System Maintenance > Database Upgrades > v6.77 Final Three Storage Conditions before posting new verified transactions. Existing stock was not modified.');
    }
}
