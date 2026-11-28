<?php
/** v6.90: One verified scanned document date for Receiving and Releasing. */
declare(strict_types=1);
function rs8_packaging_schema_ready(): bool {return true;}
function rs8_product_category_schema_ready(): bool {return false;}
function rs8_product_visible_sql(string $alias): string {return "1=1";}
function rs8_intake_schema_ready(): bool {return true;}
function all(string $sql,array $params=[]): array {return [];}
function is_role(string ...$roles): bool {return false;}
function h(mixed $s): string {return htmlspecialchars((string)$s,ENT_QUOTES,'UTF-8');}
require dirname(__DIR__).'/app/receipt_v611.php';
$count=0;
function ck(bool $condition,string $message): void {
 global $count;
 if(!$condition)throw new RuntimeException('FAIL '.$message);
 $count++;echo 'PASS '.$message."\n";
}
function throws(callable $fn,string $description): void {
 global $count;
 try{$fn();}catch(RuntimeException $e){$count++;echo 'PASS '.$description."\n";return;}
 throw new RuntimeException('Expected rejection: '.$description);
}
foreach(['receiving','outbound'] as $direction){
 $widget=rs8_receipt_widget($direction);
 ck(str_contains($widget,'data-rs8-upload-document-date-display'),$direction.' renders document date');
 ck(str_contains($widget,'name="expected_date"'),$direction.' sends a verified document date');
 ck(str_contains($widget,'name="receipt_manual_date_confirmed"'),$direction.' can attest to a manual fallback');
 foreach(['invoice','packing_slip'] as $type){
  $_POST=['expected_date'=>'2026-10-20','receipt_date_source'=>'ocr'];
  ck(rs8_receipt_date_origin($direction,$type)==='ocr',$direction.' '.$type.' accepts valid OCR date');
  $_POST=['expected_date'=>'2026-10-20','receipt_date_source'=>'manual_document','receipt_manual_date_confirmed'=>'yes'];
  ck(rs8_receipt_date_origin($direction,$type)==='manual_document',$direction.' '.$type.' accepts attested original date');
  unset($_POST['receipt_manual_date_confirmed']);
  throws(fn()=>rs8_receipt_date_origin($direction,$type),$direction.' '.$type.' rejects unattested manual date');
  $_POST=['expected_date'=>'2026-02-30','receipt_date_source'=>'ocr'];
  throws(fn()=>rs8_receipt_date_origin($direction,$type),$direction.' '.$type.' rejects nonexistent date');
  $_POST=['expected_date'=>'','receipt_date_source'=>'ocr'];
  throws(fn()=>rs8_receipt_date_origin($direction,$type),$direction.' '.$type.' rejects missing date');
 }
}
$review=[['product_id'=>100,'source_qty'=>2,'unit'=>'pcs']];
$withDate=rs8_receipt_review_with_date($review,'2026-11-12','ocr');
ck($withDate[0]['verified_document_date']==='2026-11-12','Source review retains the verified issue date');
ck($withDate[0]['verified_document_date_source']==='ocr','Source review retains OCR origin');
ck($review[0]===['product_id'=>100,'source_qty'=>2,'unit'=>'pcs'],'Original review row is not mutated');
ck(rs8_receipt_review_with_date($review,'','ocr')===$review,'Older undated approved outbound records remain intact');
throws(fn()=>rs8_receipt_review_with_date($review,'2026-13-40','ocr'),'Invalid dates cannot enter evidence');
rs8_receipt_assert_saved_draft_identity(['direction'=>'outbound','document_ref'=>'IF004869'],['expected_date'=>'2026-10-17'],'IF004869','2026-10-17');
ck(true,'Resumed outbound draft accepts its original date');
throws(fn()=>rs8_receipt_assert_saved_draft_identity(['direction'=>'outbound','document_ref'=>'IF004869'],['expected_date'=>'2026-10-17'],'IF004869','2026-10-18'),'Resumed outbound draft rejects a changed original date');
rs8_receipt_assert_saved_draft_identity(['direction'=>'outbound','document_ref'=>'IF004869'],[],'IF004869','');
ck(true,'Older outbound draft without saved date remains usable without inventing one');
echo "Completed {$count} releasing document-date PHP assertions\n";
