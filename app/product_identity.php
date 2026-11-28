<?php
declare(strict_types=1);
/**
 * v6.6 — user-visible product identity is the Item Description.
 * products.id remains the immutable relational key; the legacy SKU remains
 * INTERNAL for foreign keys, historical references and integrations.
 * name_identity is a UNIQUE SHA-256 fingerprint for active/non-removed items.
 */
function rs8_clean_item_description(string $name): string {
    if (!preg_match('//u', $name)) throw new RuntimeException('Item Description must contain valid UTF-8 text.');
    if (class_exists('Normalizer')) $name=Normalizer::normalize($name, Normalizer::FORM_KC) ?: $name;
    if (preg_match('/\p{C}/u', $name)) throw new RuntimeException('Item Description contains hidden or control characters. Remove them and retry.');
    $name=trim(preg_replace('/[\s\p{Z}]+/u', ' ', $name) ?? $name);
    if ($name==='' || strlen($name)>240 || !preg_match('/[\pL\pN]/u', $name)) {
        throw new RuntimeException('Item Description is required (max 240 bytes) and must contain letters or numbers.');
    }
    // Prevent uploaded descriptions being evaluated as spreadsheet formulas
    // when a user exports/reopens inventory CSV and Excel files.
    if (preg_match('/^[=+@-]/u', $name)) {
        throw new RuntimeException('Item Description cannot begin with =, +, - or @ (spreadsheet formula safety).');
    }
    return $name;
}
function rs8_name_match_key(string $name): string {
    if (class_exists('Normalizer')) $name=Normalizer::normalize($name, Normalizer::FORM_KC) ?: $name;
    $name=function_exists('mb_convert_case') ? mb_convert_case($name,MB_CASE_FOLD,'UTF-8') : (function_exists('mb_strtolower') ? mb_strtolower($name,'UTF-8') : strtolower($name));
    // Punctuation/spacing differences are NOT different products. Keep all
    // letters and numbers to distinguish product size, quantity and variants.
    $name=preg_replace('/[^\pL\pN]+/u', ' ', $name) ?? $name;
    return trim(preg_replace('/ +/', ' ', $name) ?? $name);
}
function rs8_name_identity(string $name): string { return hash('sha256', rs8_name_match_key($name)); }
function rs8_catalog_name_schema_ready(): bool {
    try {
        $column=(int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='products' AND COLUMN_NAME='name_identity'");
        $index=(int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='products' AND INDEX_NAME='ux_products_name_identity' AND NON_UNIQUE=0");
        if ($column!==1 || $index!==1) return false;
        return (int)scalar('SELECT COUNT(*) FROM products WHERE deleted_at IS NULL AND name_identity IS NULL')===0;
    } catch (Throwable) { return false; }
}
function rs8_require_catalog_name_schema(): void {
    if (!rs8_catalog_name_schema_ready()) {
        throw new RuntimeException('Admin must run System Maintenance (v6.6) to enable unique Item Description validation before adding products or importing new inventory. Existing names may still be corrected by Admin. Back up MySQL first.');
    }
}
function rs8_catalog_name_candidates(): array {
    return all('SELECT id,name,is_active FROM products WHERE '.rs8_product_visible_sql('products').' ORDER BY id');
}
function rs8_name_bucket(string $name): string {
    $key=rs8_name_match_key($name);
    return substr($key,0,3).'|'.rs8_numeric_signature($key);
}
function rs8_numeric_signature(string $key): string {
    preg_match_all('/\d+/u', $key, $m);
    return implode('|', $m[0]);
}
function rs8_named_variant(string $key): string {
    $tokens=explode(' ', $key);
    $last=end($tokens);
    // These suffixes represent ACTUAL different products even when one letter
    // apart (e.g. Shirt Giveaway (L) versus (M) versus (S)).
    $known=['xxs','xs','s','m','l','xl','xxl','xxxl','2xl','3xl','4xl',
        'small','medium','large','red','blue','green','black','white',
        'pink','yellow','orange','purple','gray','grey','brown'];
    return in_array($last,$known,true) ? $last : '';
}
/** Different printed variants are different SKUs, even when the name is only a
 * character apart. Read the entire description, not just its final word: the
 * variant frequently precedes "(2025)" or "Race And Touring Use". */
function rs8_variant_tokens_differ(string $a, string $b): bool {
    $ta=explode(' ',rs8_name_match_key($a));
    $tb=explode(' ',rs8_name_match_key($b));
    if(count($ta)!==count($tb)) return false;
    $changed=[];
    foreach($ta as $i=>$token) if($token!==$tb[$i]) $changed[]=[$token,$tb[$i]];
    if(count($changed)!==1) return false;
    [$left,$right]=$changed[0];
    $variants=[
        ['f','r','front','rear','left','right','lh','rh'],
        ['xxs','xs','s','m','l','xl','xxl','xxxl','xxxxl','2xl','3xl','4xl','5xl','small','medium','large'],
        ['black','white','red','blue','green','yellow','orange','purple','pink','gray','grey','silver','gold','brown','clear'],
        // Vehicle model families are true product variants, not spelling errors.
        ['adv','pcx','nmax','aerox','mio','click','raider','burgman','beat','wave','sniper','smash','fazzio','skydrive','xrm','tmx','supra','scoopy','genio'],
    ];
    foreach($variants as $group) {
        if(in_array($left,$group,true) && in_array($right,$group,true)) return true;
    }
    return false;
}
/** Only suspiciously close spellings are blocked; distinct variants stay separate. */
function rs8_names_look_alike(string $a, string $b): bool {
    $a=rs8_name_match_key($a);$b=rs8_name_match_key($b);
    if ($a===$b) return true;
    if (rs8_numeric_signature($a)!==rs8_numeric_signature($b)) return false;
    if (rs8_variant_tokens_differ($a,$b)) return false;
    $variantA=rs8_named_variant($a);$variantB=rs8_named_variant($b);
    if($variantA!=='' && $variantB!=='' && $variantA!==$variantB) return false;
    $la=strlen($a);$lb=strlen($b);$short=min($la,$lb);
    if ($short<15 || abs($la-$lb)>4 || substr($a,0,3)!==substr($b,0,3)) return false;
    // For a longer description, a few extra letters are likely typos,
    // but do not flag all products of the same brand/category.
    $distance=levenshtein($a,$b);
    return $distance>0 && $distance<=min(4,max(2,(int)floor($short/12)));
}
/** Returns name and problem, or null. ALL active and archived (not deleted) items count. */
function rs8_name_conflict(string $name, array $candidates, int $except=0, bool $allowExact=false): ?array {
    $key=rs8_name_match_key($name);
    if ($key==='') return ['type'=>'invalid','name'=>$name];
    foreach ($candidates as $candidate) {
        if (!is_array($candidate) || (int)($candidate['id']??0)===$except) continue;
        $other=(string)$candidate['name'];
        if (rs8_name_match_key($other)===$key) {
            if ($allowExact) continue;
            return ['type'=>(int)($candidate['is_active']??1)===0?'archived':'duplicate','name'=>$other];
        }
    }
    foreach ($candidates as $candidate) {
        if (!is_array($candidate) || (int)($candidate['id']??0)===$except) continue;
        if (rs8_names_look_alike($name,(string)$candidate['name'])) {
            return ['type'=>'possible_duplicate','name'=>(string)$candidate['name']];
        }
    }
    return null;
}
function rs8_conflict_message(array $conflict, string $name): string {
    $other=$conflict['name']??'';
    return match($conflict['type']) {
        'archived' => 'Item Description "'.$name.'" already exists as archived product "'.$other.'". Reactivate or edit it; do not create a duplicate.',
        'possible_duplicate' => 'Possible duplicate Item Description: "'.$name.'" is very similar to "'.$other.'". Check the spelling or Edit the existing product before proceeding.',
        'invalid' => 'Invalid Item Description. Enter a real product name.',
        default => 'Duplicate Item Description: "'.$other.'" already exists. Use that product instead of registering another.',
    };
}
