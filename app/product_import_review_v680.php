<?php
declare(strict_types=1);
/**
 * v6.80: read-only, row-specific similarity review before a bulk import.
 * This does NOT weaken the UNIQUE(name_identity) catalog constraint: exact
 * normalized identities cannot be approved as distinct. A reviewed skip is
 * explicit and audited in the final import; all accepted rows remain atomic.
 */
function rs8_import_review_issues(array $parsed, int $warehouse): array {
    $catalog=all('SELECT id,name,sku,is_active FROM products WHERE '.rs8_product_visible_sql('products').' ORDER BY id');
    $exact=[];$buckets=[];$stockIds=[];
    foreach($catalog as $entry) {
        $key=rs8_name_match_key((string)$entry['name']);
        $exact[$key]??=$entry;
        $buckets[rs8_name_bucket((string)$entry['name'])][]=$entry;
    }
    foreach($parsed['rows']??[] as $row) {
        if($warehouse<1 || !empty($row['packaging_only']))continue;
        $name=rs8_clean_item_description((string)($row['name']??''));
        $found=$exact[rs8_name_match_key($name)]??null;
        if($found && (int)$found['is_active']===1)$stockIds[(int)$found['id']]=(int)$found['id'];
    }
    $stocked=$warehouse>0 && $stockIds ? rs8_products_with_stock_activity(array_values($stockIds),$warehouse):[];
    $seenExact=[];$seenBuckets=[];$issues=[];
    // Display data is for read-only comparison. The original XLSX stays the
    // source of truth and its SHA-256 is bound to the review signature.
    $stockPreview=static function(array $r):array {
        return ['good'=>(int)($r['good']??0), 'for_packaging'=>(int)($r['for_packaging']??0),
            'damaged'=>(int)($r['damaged']??0), 'beginning'=>(int)($r['beginning_balance']??0),
            'category'=>(string)($r['category']??''), 'pcs_per_box'=>$r['pcs_per_box']??null,
            'metadata_only'=>!empty($r['packaging_only'])];
    };
    foreach($parsed['rows']??[] as $row) {
        $line=(int)($row['excel_row']??0);
        $name=rs8_clean_item_description((string)($row['name']??''));
        $key=rs8_name_match_key($name);
        $bucket=rs8_name_bucket($name);
        $matched=$exact[$key]??null;
        $issue=null;
        if(isset($seenExact[$key])) {
            $prior=$seenExact[$key];
            $issue=['kind'=>'same_workbook','source'=>'Excel row '.$prior['row'],'other'=>$prior['name'],'distinct_allowed'=>false,'other_row'=>$prior['row'], 'other_values'=>$stockPreview($prior['original'])];
        } elseif($matched && (int)$matched['is_active']===0) {
            $issue=['kind'=>'archived_catalog','source'=>'Archived Product Master','other'=>(string)$matched['name'],'distinct_allowed'=>false];
        } elseif($matched && $warehouse>0 && empty($row['packaging_only']) && isset($stocked[(int)$matched['id']])) {
            $issue=['kind'=>'stock_recorded','source'=>'Existing Product Master / same warehouse','other'=>(string)$matched['name'],'distinct_allowed'=>false];
        } else {
            foreach($seenBuckets[$bucket]??[] as $prior) {
                if(rs8_names_look_alike($name,$prior['name'])) {
                    $issue=['kind'=>'similar_workbook','source'=>'Excel row '.$prior['row'],'other'=>$prior['name'],'distinct_allowed'=>empty($row['packaging_only']),'other_row'=>$prior['row'],'other_values'=>$stockPreview($prior['original'])];
                    break;
                }
            }
            if(!$issue && !$matched) {
                foreach($buckets[$bucket]??[] as $prior) {
                    if(rs8_names_look_alike($name,(string)$prior['name'])) {
                        $issue=['kind'=>'similar_catalog','source'=>'Product Master','other'=>(string)$prior['name'],'distinct_allowed'=>empty($row['packaging_only'])];
                        break;
                    }
                }
            }
        }
        if($issue) $issues[$line]=['row'=>$line,'name'=>$name,'values'=>$stockPreview($row)]+$issue;
        $seenExact[$key]??=['row'=>$line,'name'=>$name,'original'=>$row];
        $seenBuckets[$bucket][]=['row'=>$line,'name'=>$name,'original'=>$row];
    }
    ksort($issues,SORT_NUMERIC);
    return $issues;
}
function rs8_import_review_signature(string $fileHash, int $warehouse, array $issues, int $expires,?string $documentDate=null): string {
    $secret=$_SESSION['rs8_import_review_secret']??=bin2hex(random_bytes(32));
    $canonical=[];
    foreach($issues as $issue) $canonical[]=[(int)$issue['row'],(string)$issue['name'],(string)$issue['kind'],(string)$issue['source'],(string)$issue['other'],(bool)$issue['distinct_allowed']];
    $digest=hash('sha256',json_encode($canonical,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_SLASHES));
    return hash_hmac('sha256',implode('|',[$fileHash,u_id(),$warehouse,$expires,$digest,$documentDate??'']),$secret);
}
function rs8_import_review_approved(array $parsed,int $warehouse,string $fileHash): array {
    $issues=rs8_import_review_issues($parsed,$warehouse);
    $documentDate=$warehouse>0?rs8_opening_document_date($_POST['document_date']??null):null;
    $decisions=$_POST['review_decisions']??[];
    if(!is_array($decisions) || count($decisions)>5000) throw new RuntimeException('Invalid duplicate review. Validate the Excel file again.');
    if(!$issues) {
        if($decisions) throw new RuntimeException('The duplicate review is outdated. Validate the file again.');
        return [];
    }
    $expires=(int)($_POST['review_expires']??0);
    $given=(string)($_POST['review_signature']??'');
    if($expires<time() || $expires>time()+900 || !preg_match('/^[a-f0-9]{64}$/D',$given)
        || !hash_equals(rs8_import_review_signature($fileHash,$warehouse,$issues,$expires,$documentDate),$given)) {
        throw new RuntimeException('Duplicate review is required or has expired. Reopen Bulk Upload Excel and select Validate & Review before importing. Nothing was saved.');
    }
    if(count($decisions)!==count($issues))throw new RuntimeException('Review every possible duplicate before importing; no stock was posted.');
    $accepted=[];
    foreach($issues as $line=>$issue) {
        $choice=$decisions[(string)$line]??null;
        if(!in_array($choice,['distinct','skip','rename'],true)
            || ($choice==='distinct' && !$issue['distinct_allowed'])
            || ($choice==='rename' && $issue['kind']!=='same_workbook')) {
            throw new RuntimeException('Row '.$line.' requires a valid duplicate decision. Exact duplicates cannot be approved as distinct without a unique Item Description. Skip the row or verify a distinct name.');
        }
        $accepted[$line]=$choice;
    }
    foreach($decisions as $line=>$choice) if(!array_key_exists((int)$line,$issues)) {
        throw new RuntimeException('The duplicate review contains an unknown Excel row. Validate again.');
    }
    return $accepted;
}

/** Allow truly distinct products with identical labels only after Admin supplies
 * a UNIQUE item description. Validate against the entire remaining workbook and
 * the live Product Master again within the existing locked import transaction.
 * The original Excel is still archived unchanged as audit evidence.
 */
function rs8_import_review_apply_renames(array $parsed,array $choices,array $names): array {
    if(!is_array($names) || count($names)>5000)throw new RuntimeException('Invalid duplicate review names. Revalidate the Excel file.');
    $renames=[];
    foreach($choices as $line=>$choice) if($choice==='rename') {
        if(!array_key_exists((string)$line,$names) || !is_string($names[(string)$line]))
            throw new RuntimeException('Row '.$line.': enter a unique Item Description to keep this as a distinct product.');
        try{$renames[(int)$line]=rs8_clean_item_description($names[(string)$line]);}
        catch(RuntimeException $e){throw new RuntimeException('Row '.$line.': '.$e->getMessage());}
    }
    foreach($names as $line=>$value) if(!isset($renames[(int)$line]))
        throw new RuntimeException('Unexpected duplicate review name. Validate the workbook again.');
    if(!$renames)return $parsed;
    $kept=[];$newNames=[];
    foreach($parsed['rows'] as $row) {
        $line=(int)$row['excel_row'];
        if(($choices[$line]??null)==='skip') continue;
        $name=$renames[$line]??$row['name'];
        $newNames[$line]=$name;
        $kept[]=['row'=>$line,'name'=>$name];
    }
    foreach($renames as $line=>$name) {
        $key=rs8_name_match_key($name);
        foreach($kept as $other) {
            if($other['row']===$line)continue;
            if(rs8_name_match_key($other['name'])===$key || rs8_names_look_alike($name,$other['name'])) {
                throw new RuntimeException('Row '.$line.': proposed name "'.$name.'" is too similar to Excel row '.$other['row'].' ("'.$other['name'].'"). Enter a more specific size, model, or variant.');
            }
        }
    }
    $catalog=rs8_catalog_name_candidates();
    foreach($renames as $line=>$name) {
        $conflict=rs8_name_conflict($name,$catalog);
        if($conflict)throw new RuntimeException('Row '.$line.': '.rs8_conflict_message($conflict,$name).' Choose a more specific name.');
    }
    foreach($parsed['rows'] as &$row) {
        $line=(int)$row['excel_row'];
        if(isset($renames[$line])) {
            $row['original_excel_name']=$row['name'];
            $row['name']=$renames[$line];
        }
    }
    unset($row);
    return $parsed;
}

/** Only the bulk-import final save uses this JSON channel. The normal
 *  non-JavaScript form path continues to use redirect/flash handling. */
function rs8_bulk_import_ajax_requested(): bool {
    return ($_POST['action']??'')==='product_bulk_direct'
        && ($_SERVER['HTTP_X_RS8_BULK_AJAX']??'')==='1'
        && str_contains((string)($_SERVER['HTTP_ACCEPT']??''),'application/json');
}
function rs8_bulk_import_json_response(array $payload,int $status=200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_SLASHES);
    exit;
}
