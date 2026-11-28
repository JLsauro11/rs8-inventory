<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/release_availability_v694.php';
function h(string $s):string{return htmlspecialchars($s,ENT_QUOTES,'UTF-8');}
function url(string $page,array $params=[]):string{return 'index.php?'.http_build_query(['page'=>$page]+$params);}
$short=['id'=>21,'product_id'=>100,'bin_id'=>7,'name'=>'RS8 Pulley A','qty_requested'=>33];
$ready=['id'=>22,'product_id'=>101,'bin_id'=>7,'name'=>'RS8 Pulley B','qty_requested'=>33];
$preview=['100|7'=>rs8_release_stock_result(33,0,0), '101|7'=>rs8_release_stock_result(33,50,5)];
$cols=['Verified product','Checked PCS','Available PCS','Stock check','Condition','Source Available bin','Quality destination','Shipped PCS','Actions'];
echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head><body>';
echo '<main class="main-content"><section class="card rs8-v659-review" data-rs8-review-section="outbound" data-rs8-stock-short-groups="1">';
echo '<div class="rs8-release-stock-summary has-shortage"><strong>1 item needs stock correction</strong></div>';
echo '<div class="table-wrap"><table class="rs8-v659-review-table" id="rs8-release-stock-review"><thead><tr>';
foreach($cols as $col)echo '<th>'.h($col).'</th>';
echo '</tr></thead><tbody>';
foreach([$short,$ready] as $line){
    echo '<tr data-rs8-review-condition="good"><td>'.h($line['name']).'</td><td>'.(int)$line['qty_requested'].'</td>';
    echo rs8_release_stock_cells_html($line,$preview);
    echo '<td>Good</td><td>BULACAN_WH1 / MAIN</td><td>&mdash;</td><td>0</td>';
    echo rs8_release_resolve_button_html(8,$line,$preview,true);
    echo '</tr>';
}
echo '</tbody></table></div><div class="rs8-v659-decision"><form data-rs8-approval-form="outbound" action="#">';
echo '<label><input type="checkbox" name="confirm_prechecked">I have checked</label>';
echo '<button type="submit" disabled>Approve &amp; dispatch</button></form></div></section></main></body></html>';
