<?php
declare(strict_types=1);
require __DIR__.'/app/bootstrap.php';
needs_auth();
require_role('admin');
if (!initial_stock_schema_ready()) {http_response_code(503);exit('Run System Maintenance (v5.4) before downloading per-warehouse stock templates.');}
try {
    $locationId=valid_id($_GET['location_id']??null);
    if (!approved_warehouse_id($locationId)) throw new RuntimeException('Warehouse not available.');
    assert_location_visible($locationId);
    $warehouse=one('SELECT code FROM locations WHERE id=?',[$locationId]);
    $items=stock_initializable_products($locationId);
    $rows=[['A'=>'SKU','B'=>'Item Description','C'=>'Quantity - Good','D'=>'Quantity - Dmg']];
    foreach($items as $p) $rows[]=['A'=>$p['sku'],'B'=>$p['name'],'C'=>'','D'=>''];
    require __DIR__.'/app/xlsx_writer.php';
    rs8_excel_template_download($rows,'RS8_Beginning_Stock_'.($warehouse['code']??'Warehouse').'.xlsx');
} catch(Throwable $e) {
    error_log('RS8 beginning stock Excel generation: '.$e);
    http_response_code(400);exit('Could not create the template. Check warehouse access and PHP zip extension.');
}
