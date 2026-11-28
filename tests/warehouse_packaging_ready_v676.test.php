<?php
/** Verify status checker as a pure function without connecting to a live database. */
declare(strict_types=1);
$GLOBALS['rs8_test_schema']=false;
$GLOBALS['rs8_test_warehouse_count']=0;
$GLOBALS['rs8_test_missing_count']=0;
function rs8_bin_packaging_schema_ready(): bool {return $GLOBALS['rs8_test_schema'];}
function approved_warehouse_code_sql():string{return "'BULACAN_WH1','OPC'";}
function scalar(string $sql):int {
    if (str_contains($sql,'NOT EXISTS'))return $GLOBALS['rs8_test_missing_count'];
    return $GLOBALS['rs8_test_warehouse_count'];
}
require __DIR__.'/../app/bin_master_v676.php';
function ensure(bool $valid,string $message):void {if(!$valid)throw new RuntimeException($message);}
ensure(!rs8_packaging_bin_seed_ready(),'v6.75 prerequisite is required');
$GLOBALS['rs8_test_schema']=true;
ensure(!rs8_packaging_bin_seed_ready(),'Zero active approved warehouses cannot count as installed');
$GLOBALS['rs8_test_warehouse_count']=5;
$GLOBALS['rs8_test_missing_count']=5;
ensure(!rs8_packaging_bin_seed_ready(),'Missing packaging bins must trigger upgrade');
$GLOBALS['rs8_test_missing_count']=1;
ensure(!rs8_packaging_bin_seed_ready(),'Any missing active packaging bin must trigger upgrade');
$GLOBALS['rs8_test_missing_count']=0;
ensure(rs8_packaging_bin_seed_ready(),'All active approved warehouses with PACK bins are ready');
echo "PASS: packaging readiness is false before v6.75 or when any warehouse lacks PACK, true only with complete coverage.\n";
