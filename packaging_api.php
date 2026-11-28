<?php
declare(strict_types=1);
require __DIR__.'/app/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
try {
 if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new RuntimeException('POST required.');
 needs_auth();guard_csrf();require_role('admin');rs8_require_packaging();rs8_acquire_write_lock();
 if(($_POST['action']??'')!=='packaging_quick_add')throw new RuntimeException('Invalid action.');
 $id=valid_id($_POST['id']??null);$pcs=rs8_packaging_qty($_POST['pcs_per_box']??null,false);
 $current=one('SELECT pcs_per_box FROM products WHERE id=? AND deleted_at IS NULL',[$id]);
 if(!$current)throw new RuntimeException('Product is not available.');
 if($current['pcs_per_box']!==null && (int)$current['pcs_per_box']!==$pcs)throw new RuntimeException('Existing mapping differs. Edit Product Master to change it explicitly.');
 rs8_packaging_update($id,$pcs);
 echo json_encode(['ok'=>true,'message'=>'Packaging Mapping saved for future transactions.'],JSON_THROW_ON_ERROR);
} catch(Throwable $e) {
 http_response_code($e instanceof RuntimeException && str_contains($e->getMessage(),'permission')?403:422);
 echo json_encode(['ok'=>false,'message'=>$e->getMessage()],JSON_INVALID_UTF8_SUBSTITUTE);
}
