<?php
declare(strict_types=1);
$root=dirname(__DIR__);
$layout=file_get_contents($root.'/app/layout.php');
$helper=file_get_contents($root.'/assets/product_import_alert_v686.js');
$preview=file_get_contents($root.'/assets/product_import_review_v680.js');
$commit=file_get_contents($root.'/assets/product_import_keep_open_v684.js');
function verify686(bool $ok,string $description):void {if(!$ok)throw new RuntimeException('FAIL '.$description);echo 'PASS '.$description."\n";}
verify686(str_contains($layout,'assets/product_import_alert_v686.js?v=6.86'),'v6.86 alert script is deployed');
verify686(strpos($layout,'assets/product_import_alert_v686.js')<strpos($layout,'assets/product_import_keep_open_v684.js'),'Helper loads before both import handlers');
verify686(str_contains($helper,'RS8EntryFeedback.error') && str_contains($helper,'forceNested: !!dialog?.open'),'Validation uses nested SweetAlert-styled feedback without replacing the upload');
verify686(str_contains($helper,"form.addEventListener('invalid'"),'Native required-field errors also use the new feedback');
verify686(str_contains($preview,'alertError(text,warehouseSelect)'),'Missing warehouse uses popup');
verify686(str_contains($preview,"setMessage('');") && str_contains($preview,'else void alertError(errorText'),'Other preview errors use popup rather than inline banners');
verify686(str_contains($commit,'void alertError(reason,form.querySelector'),'Final server validation uses popup');
verify686(str_contains($commit,'void alertError(message,field || entry)'),'Duplicate row errors use popup and retain correction highlight');
verify686(!str_contains($helper,'window.alert('),'No browser alert fallback');
echo "PASS v6.86 non-destructive importer alert contract.\n";
