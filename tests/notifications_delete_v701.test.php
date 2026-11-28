<?php
declare(strict_types=1);
require __DIR__.'/../app/notifications_v699.php';
$a=str_repeat('a',64);$b=str_repeat('b',64);$foreign=str_repeat('c',64);
$feed=[['key'=>$a],['key'=>$b]];
if(rs8_notification_selected_keys($feed,[$a=>true,$foreign=>true])!==[$a])throw new RuntimeException('Foreign key must not be selectable');
if(rs8_notification_selected_keys($feed,[$b=>true,$a=>true])!==[$a,$b])throw new RuntimeException('Bulk selection must remain scoped');
if(rs8_notification_selected_keys($feed,[])!==[])throw new RuntimeException('Empty selection must be empty');
if(rs8_notification_selected_keys($feed,[],true)!==[$a,$b])throw new RuntimeException('Mark all must use only the feed');
echo "PASS: scoped single and multiple notification selection.\n";
