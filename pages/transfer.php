<?php
$id=valid_id($_GET['id']??null);$t=require_exists('transfers',$id);
assert_location_visible((int)scalar('SELECT location_id FROM bins WHERE id=?',[(int)$t['to_bin_id']]));
$status=rs8_void_transfer_status($id);
$product=one('SELECT name FROM products WHERE id=?',[(int)$t['product_id']]);
?>
<div class="page-actions"><a class="btn secondary" href="<?=h(url('transfers'))?>">&larr; Transfer history</a></div>
<section class="card"><div class="document-head"><div><div class="doc-number"><?=h($t['transfer_no'])?></div><div class="ref-line"><?=fmt_date($t['created_at'])?></div></div><?=badge($status==='cancelled'?'voided':'posted')?></div>
<div class="meta-grid"><div class="meta-item"><small>Product</small><b><?=h($product['name']??'—')?></b></div><div class="meta-item"><small>From</small><b><?=h(bin_label((int)$t['from_bin_id']))?></b></div><div class="meta-item"><small>To</small><b><?=h(bin_label((int)$t['to_bin_id']))?></b></div><div class="meta-item"><small>Original quantity</small><b><?=number_format((int)$t['qty'])?> PCS</b></div></div><div class="info-panel"><?=h($t['reason'])?></div></section>
<?php if($status==='posted'&&can_transact()):?><section class="danger-zone"><h3>Void posted transfer</h3><?=rs8_stock_void_form('transfer',$id)?></section><?php endif;?>
<?=rs8_cancellation_history('transfer',$id)?>
