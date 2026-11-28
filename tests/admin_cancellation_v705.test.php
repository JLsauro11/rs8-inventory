<?php
declare(strict_types=1);
// Isolated role predicate and policy wiring checks; run with PHP CLI.
function is_role(string ...$roles): bool {return in_array($GLOBALS['test_role'],$roles,true);}
require_once __DIR__.'/../app/supervisor.php';
function check705(bool $condition,string $message): void {if(!$condition)throw new RuntimeException($message);}
foreach(['admin'=>true,'warehouse_supervisor'=>false,'admin_officer'=>false,'viewer'=>false] as $role=>$expected){
    $GLOBALS['test_role']=$role;
    check705(rs8_can_review_cancellation()===$expected,'Wrong cancellation review permission: '.$role);
}
$source=file_get_contents(__DIR__.'/../app/supervisor.php');
$review=substr($source,strpos($source,'function action_cancellation_review()'));
$review=substr($review,0,strpos($review,'function rs8_cancel_form('));
check705(str_contains($review,"require_role('admin');"),'Review endpoint must enforce Admin role.');
$submit=substr($source,strpos($source,'function action_cancellation_request()'),strpos($source,'function action_cancellation_review()')-strpos($source,'function action_cancellation_request()'));
check705(str_contains($submit,'if($autoApprove)')&&str_contains($submit,'rs8_cancel_apply($kind,$id,$reason,$operation,$requestId,$resolution)')&&str_contains($submit,"status='approved',active_key=NULL"),'Auto approval must apply and close the request.');
$void=file_get_contents(__DIR__.'/../app/transaction_void_v701.php');
$reconciliation=file_get_contents(__DIR__.'/../app/void_reconciliation_v706.php');
check705(str_contains($void,"!is_role('admin')")&&str_contains($reconciliation,"'audit_adjust','adjust_short','adjust_over','opening_reversal','void_reversal'"),'Admin-only stock void and later-correction reconciliation must remain.');
echo "PASS: Admin-only role and cancellation wiring checks. Live transaction and rollback require database integration tests.\n";
