<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/helpers.php';
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
$_SERVER['REQUEST_URI'] = '/index.php?page=releasing&id=4';
function check(bool $condition, string $label): void {
    if (!$condition) throw new RuntimeException('FAIL: '.$label);
    echo "PASS: $label\n";
}
$precheckedRelease=form_open('outbound_approve','stack-form',false);
$legacyRelease=form_open('outbound_approve','inline-form');
$precheckedReceiving=form_open('receiving_post','stack-form');
check(!str_contains($precheckedRelease,'data-confirm='), 'Prechecked Releasing does not add a generic confirmation');
check(str_contains($legacyRelease,'data-confirm='), 'Legacy Releasing retains one generic reserve confirmation');
check(!str_contains($precheckedReceiving,'data-confirm='), 'Receiving continues using its dedicated confirmation');
check(str_contains($precheckedRelease,'name="csrf"') && str_contains($precheckedRelease,'name="action" value="outbound_approve"'), 'CSRF and action unchanged');
check(str_contains($legacyRelease,'action="index.php"'), 'Legacy form posts to the same endpoint');
check(str_contains(form_open('outbound_deliver','inline-form'),'data-confirm='), 'Other high-impact approvals retain their safeguards');
echo "PASS: prechecked and legacy approval server form contracts.\n";
