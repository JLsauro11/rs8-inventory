<?php
declare(strict_types=1);
/**
 * v6.95 - Pending release stock preview and mandatory source-bin stock resolution.
 * A shortage NEVER authorizes deleting a verified release item. Stock must first
 * be physically transferred, properly received, or corrected by a verified and
 * approved inventory adjustment. Approval/dispatch rechecks balances under lock.
 */
function rs8_release_stock_key(int $productId, int $binId): string {
    return $productId.'|'.$binId;
}

/** Pure PCS calculation, shared by display and the removal authorization. */
function rs8_release_stock_result(int $required, int $physical, int $reserved): array {
    $required=max(0,$required);
    $physical=max(0,$physical);
    $reserved=max(0,$reserved);
    $available=max(0,$physical-$reserved);
    $shortage=max(0,$required-$available);
    return [
        'needed'=>$required,'on_hand'=>$physical,'reserved'=>$reserved,
        'available'=>$available,'shortage'=>$shortage,
        'remaining'=>max(0,$available-$required),
        'state'=>$available===0?'none':($shortage>0?'short':'ready'),
    ];
}

/**
 * One stock query per distinct (product, source bin) in the request, not per
 * displayed line.  The reservation rule exactly matches reservation() in
 * inventory.php; a pending request does not reserve its own stock.  Aggregate
 * all repeated lines first to avoid falsely marking them individually ready.
 */
function rs8_release_stock_preview(int $outboundId): array {
    $rows=all("SELECT grouped.product_id,grouped.bin_id,grouped.needed,
                       COALESCE(stock.qty,0) AS on_hand,
                       COALESCE((
                           SELECT SUM(reserved_line.qty_requested)
                           FROM outbound_lines reserved_line
                           JOIN outbounds reserved_doc ON reserved_doc.id=reserved_line.outbound_id
                           WHERE reserved_line.product_id=grouped.product_id
                             AND reserved_line.bin_id=grouped.bin_id
                             AND reserved_doc.status IN ('approved','picking','checked')
                       ),0) AS reserved
                FROM (
                    SELECT product_id,bin_id,SUM(qty_requested) AS needed
                    FROM outbound_lines WHERE outbound_id=? GROUP BY product_id,bin_id
                ) grouped
                LEFT JOIN stock_balances stock
                  ON stock.product_id=grouped.product_id AND stock.bin_id=grouped.bin_id
                ORDER BY grouped.product_id,grouped.bin_id",[$outboundId]);
    $byGroup=[];
    foreach($rows as $row) {
        $key=rs8_release_stock_key((int)$row['product_id'],(int)$row['bin_id']);
        $byGroup[$key]=rs8_release_stock_result(
            (int)$row['needed'],(int)$row['on_hand'],(int)$row['reserved']);
    }
    return $byGroup;
}

/** Is it safe to edit this request, without changing any posted movement? */
function rs8_release_pending_editable(array $document): bool {
    return ($document['status']??'')==='requested'
        && empty($document['dr_voided'])
        && empty($document['dispatched_at']);
}

/** Read-only table cells for pending release details. */
function rs8_release_stock_cells_html(array $line, array $preview): string {
    $key=rs8_release_stock_key((int)$line['product_id'],(int)$line['bin_id']);
    $s=$preview[$key]??null;
    if(!$s)return '<td class="num">—</td><td><span class="pill warning">Check stock</span></td>';
    $state=(string)$s['state'];
    $label=$state==='none'?'No available stock':($state==='short'?'Insufficient stock':'Ready to release');
    $badge=$state==='ready'?'success':($state==='short'?'warning':'danger');
    $explanation=$state==='ready'
        ?number_format((int)$s['remaining']).' PCS remain after these line(s)'
        :number_format((int)$s['shortage']).' PCS shortage';
    return '<td class="rs8-release-stock-number"><strong>'.number_format((int)$s['available']).' PCS</strong>'
      .'<small>On hand '.number_format((int)$s['on_hand']).' · Reserved '.number_format((int)$s['reserved']).'</small></td>'
      .'<td class="rs8-release-stock-status"><span class="pill '.$badge.'">'.h($label).'</span>'
      .'<small>'.h($explanation).'</small>'
      .'<small>Needed from this bin: '.number_format((int)$s['needed']).' PCS</small></td>';
}

/**
 * A shortage requires a stock correction, NOT deleting the source document line.
 * Navigation is read-only: it never posts inventory or changes the request.
 * The target Current Stocks view re-verifies the reference, location and group.
 */
function rs8_release_resolve_button_html(int $outboundId,array $line,array $preview,bool $canManage): string {
    $cell='<td class="rs8-release-stock-action">';
    $key=rs8_release_stock_key((int)$line['product_id'],(int)$line['bin_id']);
    $stock=$preview[$key]??null;
    if($stock===null) {
        return $cell.'<span class="rs8-release-stock-note">Stock check unavailable. Refresh before approval.</span></td>';
    }
    if((int)$stock['shortage']===0) return $cell.'<span class="rs8-release-stock-ok">Ready</span></td>';
    $link=url('inventory',[
        'product_id'=>(int)$line['product_id'],
        'resolve_release_id'=>$outboundId,
        'resolve_bin_id'=>(int)$line['bin_id'],
    ]).'#rs8-stock-resolution';
    $short=number_format((int)$stock['shortage']);
    $title='Fix '.$short.' PCS shortage in source bin before release';
    $result=$cell.'<a class="btn secondary small-btn rs8-release-fix-stock" href="'.h($link).'" title="'.h($title).'">Fix stock &rarr;</a>';
    $result.='<small class="rs8-release-stock-note">'.($canManage
        ?$short.' PCS must be available in this bin before approval.'
        :'Ask the assigned Admin Officer / Warehouse Supervisor to resolve the '.$short.' PCS shortage.').'</small>';
    return $result.'</td>';
}
