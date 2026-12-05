<?php
declare(strict_types=1);
function scalar(string $sql,array $args=[]):int{return str_contains($sql,'STATISTICS')?1:2;}
function one(string $sql,array $args=[]):?array{
    if(str_contains($sql,'opening_balances'))return ['document_date'=>'2026-11-30'];
    if(str_contains($sql,'receivings'))return ['workflow_mode'=>'prechecked','expected_date'=>'2026-12-01'];
    if(str_contains($sql,'receipt_documents'))return ['review_json'=>'[{"verified_document_date":"2026-12-02"}]'];
    return null;
}
require __DIR__.'/../app/report_ledger_v672.php';
function expect741(bool $result,string $msg):void{if(!$result)throw new RuntimeException($msg);}
expect741(rs8_valid_document_date('2024-02-29')==='2024-02-29','leap date');
expect741(rs8_valid_document_date('2026-02-29')===null,'reject invalid day');
expect741(rs8_valid_document_date('')===null,'reject blank date');
expect741(rs8_movement_source_document_date('opening_balance',1,'opening_balance')==='2026-11-30','opening date');
expect741(rs8_movement_source_document_date('receiving',1,'receipt')==='2026-12-01','verified receiving date');
expect741(rs8_movement_source_document_date('outbound',1,'dispatch')==='2026-12-02','verified release date');
expect741(rs8_movement_source_document_date('receiving',1,'void_reversal')===null,'void gets posting-date fallback');
expect741(rs8_movement_source_document_date('return',1,'return_restock')===null,'unknown date remains unknown');
expect741(str_contains(rs8_ledger_order_sql(),'COALESCE(m.document_date,DATE(m.created_at)) ASC'),'document date order');
expect741(str_contains(rs8_ledger_through_sql('prior','m'),'prior.created_at,prior.id) <= ('),'stable same-order running balances');
echo "PASS: date validation, source date, reversal, fallback and ledger order.\n";
