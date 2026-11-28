<?php
declare(strict_types=1);
$root=dirname(__DIR__);
$command=[PHP_BINARY,__DIR__.'/keep_open_v684_ajax_case.php'];
$proc=proc_open($command,[1=>['pipe','w'],2=>['pipe','w']],$pipes,$root);
if(!is_resource($proc))throw new RuntimeException('Cannot start isolated JSON response fixture.');
$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);
fclose($pipes[1]);fclose($pipes[2]);$code=proc_close($proc);
if($code!==0)throw new RuntimeException('Server-side error JSON failed: '.$err);
$data=json_decode((string)$out,true,512,JSON_THROW_ON_ERROR);
if($data['ok']!==false || $data['row']!==536 || !str_contains($data['message'],'Excel row 2'))throw new RuntimeException('Row-specific errors must be returned as JSON without redirect.');
$actions=file_get_contents($root.'/app/actions.php');
$workflow=file_get_contents($root.'/app/product_workflow_v56.php');
$client=file_get_contents($root.'/assets/product_import_keep_open_v684.js');
$layout=file_get_contents($root.'/app/layout.php');
$checks=[
 'server error response'=>str_contains($actions,"rs8_bulk_import_json_response(['ok'=>false"),
 'success after stock transaction'=>str_contains($workflow,'rs8_bulk_import_json_response([\'ok\'=>true'),
 'client intercepts final submit'=>str_contains($client,"if (form.dataset.reviewReady !== '1') return;"),
 'client uses unshadowed form action'=>str_contains($client,"form.getAttribute('action')"),
 'client keeps row errors inline'=>str_contains($client,'rs8-review-inline-error'),
 'client navigates only on server ACK'=>str_contains($client,'window.location.assign(destination)'),
 'client guards modal cancel during commit'=>str_contains($client,"dialog.addEventListener('cancel'"),
 'script loaded before original review handler'=>strpos($layout,'assets/product_import_keep_open_v684.js')<strpos($layout,'assets/product_import_review_v680.js'),
];
foreach($checks as $name=>$ok){if(!$ok)throw new RuntimeException('FAIL '.$name);echo 'PASS '.$name."\n";}
echo "PASS authenticated POST error preserves row 536 as structured JSON\n";
