<?php
declare(strict_types=1);
require_once __DIR__.'/../app/void_policy_v707.php';
function check707(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}
$receipt=['status'=>'posted','counted_by'=>3,'posted_by'=>4];
$release=['status'=>'dispatched','workflow_mode'=>'prechecked','dispatched_by'=>4,'approved_by'=>4];
check707(rs8_void_source_verified('receiving',$receipt),'Verified receipt');
check707(rs8_void_source_verified('outbound',$release),'Verified prechecked release');
check707(rs8_void_source_verified('outbound',['status'=>'delivered','dispatched_by'=>4,'checked_by'=>3]),'Verified legacy release');
check707(!rs8_void_source_verified('receiving',['status'=>'posted','posted_by'=>4]),'Missing receipt verification');
$separate=['movement_type'=>'void_reversal','independent_void'=>1];
$ambiguous=['movement_type'=>'void_reversal','independent_void'=>0];
$adjustment=['movement_type'=>'adjust_short','independent_void'=>0];
$line=['verified_source'=>true,'source_requires_count'=>false,'later'=>[$separate]];
check707(!rs8_void_line_requires_count($line),'Separate approved void does not require recount');
check707(rs8_void_line_requires_count($line,'record_only'),'Record-only requires actual count');
check707(rs8_void_line_requires_count($line,'reverse',true),'Manual recount remains available');
check707(rs8_void_line_requires_count(array_replace($line,['later'=>[$ambiguous]])),'Unverified reversal requires count');
check707(rs8_void_line_requires_count(array_replace($line,['later'=>[$separate,$adjustment]])),'Mixed adjustment requires count');
check707(rs8_void_line_requires_count(array_replace($line,['verified_source'=>false])),'No source verification with conflict requires count');
check707(rs8_void_line_requires_count(['source_requires_count'=>true,'later'=>[]]),'Missing source verification requires count');
check707(!rs8_void_line_requires_count(['later'=>[]]),'Other ordinary no-conflict stock void retains behavior');
check707(rs8_void_verification_basis($line,null)==='existing_verified_transaction','Existing verification basis logged');
check707(rs8_void_verification_basis($line,0)==='physical_count','Zero physical count correctly logged');
echo "PASS: v7.07 source verification, independent void, conditional recount and audit basis.\n";
