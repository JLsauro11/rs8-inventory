<?php
declare(strict_types=1);
/** Run: php tests/receipt_invoice_families_v655.test.php */
require_once __DIR__.'/../app/receipt_v611.php';
$valid=[
 ['invoice','INV-RS8-99667141631'],
 ['invoice','INV-RDSPD-003041'],
 ['invoice','INV-RS8-00001234'],
 ['packing_slip','IF004991'],
];
$invalid=[
 ['invoice','INV-OTHER-004422'],
 ['invoice','INV-RS8-123'],
 ['invoice','INV-RS8-1234567890123'],
 ['invoice','INV-RS8-123A45'],
 ['invoice','INV-SR8-003041'],
 ['invoice','IF004991'],
 ['packing_slip','INV-RS8-99667141631'],
 ['packing_slip','INV-RDSPD-003041'],
 ['packing_slip','TO-RDSPD-000301'],
 ['other','INV-RS8-99667141631'],
];
$count=0;
foreach($valid as [$type,$ref]){
    rs8_receipt_assert_reference_type($type,$ref);
    $count++;
    echo "PASS $type $ref\n";
}
foreach($invalid as [$type,$ref]){
    $rejected=false;
    try { rs8_receipt_assert_reference_type($type,$ref); }
    catch(RuntimeException $e){$rejected=true;}
    if(!$rejected){fwrite(STDERR,"FAIL should reject $type $ref\n");exit(1);}
    $count++;
    echo "PASS reject $type $ref\n";
}
echo "Completed $count PHP reference validation tests\n";
