<?php
/**
 * v6.76: initialize dedicated For Packaging bins in approved active warehouses.
 * Never repurpose existing HOLD/quarantine bins: their stock and immutable
 * historical stock-movement references must remain unchanged.
 */
declare(strict_types=1);
function rs8_packaging_bin_seed_ready(): bool {
    if (!rs8_bin_packaging_schema_ready()) return false;
    $scope=approved_warehouse_code_sql();
    $warehouses=(int)scalar("SELECT COUNT(*) FROM locations WHERE code IN ($scope) AND is_active=1");
    if ($warehouses<1) return false;
    $missing=(int)scalar("SELECT COUNT(*) FROM locations l WHERE l.code IN ($scope) AND l.is_active=1 AND NOT EXISTS (SELECT 1 FROM bins b WHERE b.location_id=l.id AND b.type='for_packaging' AND b.is_active=1)");
    return $missing===0;
}
