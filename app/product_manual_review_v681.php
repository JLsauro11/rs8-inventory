<?php
declare(strict_types=1);
require_once __DIR__.'/document_dates_v741.php';
/**
 * v6.81: manual Add Product & Beginning Stock uses the same exact-name and
 * near-duplicate rules as the reviewed bulk importer. The read-only preview
 * signs the COMPLETE proposed opening entry and catalog match for 10 minutes.
 * No product or quantity is committed until the signed choice is rechecked
 * inside the catalog mutex and inventory transaction.
 */
function rs8_manual_review_fields_from_post(): array {
    if ((int)($_POST['id']??-1)!==0 || ($_POST['entry_mode']??'new')!=='new') throw new RuntimeException('Manual duplicate review is for new products only.');
    $name=rs8_clean_item_description(req('name',240));
    $category=rs8_valid_product_category($_POST['category']??null);
    $box=rs8_packaging_qty($_POST['pcs_per_box']??null);
    $reorder=count_qty($_POST['reorder_level']??'0',true);
    $warehouse=scoped_location_from_post();
    $good=count_qty($_POST['good']??'',true);
    $pack=count_qty($_POST['for_packaging']??'0',true);
    $damage=count_qty($_POST['damaged']??'',true);
    $notes=opt('opening_notes',500);
    $documentDate=rs8_opening_document_date($_POST['document_date']??null);
    if(($_POST['confirmed']??'')!=='yes')throw new RuntimeException('Confirm the physical stock count and selected warehouse before validating.');
    return rs8_manual_review_fields($name,$category,$box,$reorder,$warehouse,$good,$pack,$damage,$notes,$documentDate);
}
function rs8_manual_review_fields(string $name,string $category,?int $box,int $reorder,int $warehouse,int $good,int $pack,int $damage,string $notes,?string $documentDate=null): array {
    return [
        'name'=>$name,'category'=>$category,'pcs_per_box'=>$box,'reorder_level'=>$reorder,
        'location_id'=>$warehouse,'good'=>$good,'for_packaging'=>$pack,'damaged'=>$damage,
        'opening_notes'=>$notes,'document_date'=>$documentDate,
    ];
}
/** Return the current candidate with its real identity, not a browser-provided guess. */
function rs8_manual_review_issue(string $name,array $candidates): ?array {
    $conflict=rs8_name_conflict($name,$candidates);
    if(!$conflict)return null;
    $matchedId=0;
    foreach($candidates as $candidate) {
        if((string)($candidate['name']??'')===(string)$conflict['name']) {
            $matchedId=(int)($candidate['id']??0);
            break;
        }
    }
    $kind=(string)$conflict['type'];
    return [
        'kind'=>$kind,
        'other'=>(string)$conflict['name'],
        'product_id'=>$matchedId,
        'distinct_allowed'=>$kind==='possible_duplicate',
    ];
}
/** Sign the ENTIRE first-stock form and current catalog match, scoped to one admin session. */
function rs8_manual_review_signature(array $fields,?array $issue,int $expires): string {
    $secret=$_SESSION['rs8_manual_review_secret']??=bin2hex(random_bytes(32));
    $canonical=json_encode([$fields,$issue],JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    $digest=hash('sha256',$canonical);
    return hash_hmac('sha256','rs8-manual-v681|'.u_id().'|'.$expires.'|'.$digest,$secret);
}
/** Called again under the catalog mutex, after all server-side count validation. */
function rs8_manual_review_authorize(array $fields,array $candidates): ?array {
    $issue=rs8_manual_review_issue((string)$fields['name'],$candidates);
    $expires=(int)($_POST['manual_review_expires']??0);
    $signature=$_POST['manual_review_signature']??'';
    if(!is_string($signature) || !preg_match('/^[a-f0-9]{64}$/D',$signature)
       || $expires<time() || $expires>time()+600
       || !hash_equals(rs8_manual_review_signature($fields,$issue,$expires),$signature)) {
        throw new RuntimeException('Manual product verification is missing, expired, or changed. Reopen Add Product and click Validate & Review. Nothing was saved.');
    }
    $choice=$_POST['manual_review_choice']??'';
    if(!is_string($choice))throw new RuntimeException('Invalid manual duplicate decision. Nothing was saved.');
    if($issue===null) {
        if($choice!=='no_conflict')throw new RuntimeException('The product review is outdated. Revalidate before saving.');
        return null;
    }
    if($issue['kind']!=='possible_duplicate') {
        throw new RuntimeException('This Item Description already exists. Use the existing Product Master record; no new product or starting stock was saved.');
    }
    if($choice!=='distinct') {
        throw new RuntimeException('Select Distinct Product to create a new item or Duplicate to stop without saving.');
    }
    return $issue;
}
