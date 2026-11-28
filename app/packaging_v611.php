<?php
declare(strict_types=1);
/** v6.11: one immutable source list, applied only to exact, nondeleted Product Master matches. */
function rs8_packaging_schema_ready(): bool {
    try { return (int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='products' AND COLUMN_NAME='pcs_per_box'")===1
        && (int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='receipt_documents'")===1; }
    catch (Throwable) { return false; }
}
function rs8_require_packaging(): void {
    if (!rs8_packaging_schema_ready()) throw new RuntimeException('Run the Admin-only v6.11 Packaging & Receipt database upgrade before using this feature.');
}
function rs8_packaging_qty(mixed $value, bool $optional=true): ?int {
    if ($optional && ($value===null || trim((string)$value)==='')) return null;
    if (!is_string($value) && !is_int($value)) throw new RuntimeException('PCS per Box must be a whole number.');
    if (!preg_match('/^[1-9][0-9]{0,4}$/D',(string)$value)) throw new RuntimeException('PCS per Box must be a positive whole number (1 to 99999).');
    return (int)$value;
}
function rs8_packaging_seed(): array {
    $path=dirname(__DIR__).'/data/packaging_seed_v611.json';
    $v=json_decode((string)file_get_contents($path),true,512,JSON_THROW_ON_ERROR);
    if (!is_array($v) || count($v)!==22) throw new RuntimeException('Packaging seed is incomplete; upload the full release.');
    return $v;
}
function rs8_packaging_seed_report(): array {
    rs8_require_packaging();
    $products=all('SELECT id,name,pcs_per_box,deleted_at FROM products');
    $keys=[];
    foreach($products as $p) if(!$p['deleted_at'])$keys[rs8_name_match_key((string)$p['name'])][]=$p;
    $report=[];
    foreach(rs8_packaging_seed() as $r) {
        $matches=$keys[rs8_name_match_key($r['name'])]??[];
        $status=count($matches)===0?'unmatched':(count($matches)>1?'ambiguous':($matches[0]['pcs_per_box']!==null && (int)$matches[0]['pcs_per_box']!==(int)$r['pcs_per_box']?'conflict':'ready'));
        $report[]=$r+['product_id'=>count($matches)===1?(int)$matches[0]['id']:null,'current_pcs_per_box'=>count($matches)===1?$matches[0]['pcs_per_box']:null,'matched_name'=>count($matches)===1?$matches[0]['name']:null,'status'=>$status];
    }
    return $report;
}
function rs8_packaging_seed_apply(): void {
    require_role('admin');rs8_require_packaging();
    rs8_product_mutex(static function(): void {
        tx(static function(): void {
            $report=rs8_packaging_seed_report();$applied=0;
            foreach($report as $r) {
                if ($r['status']!=='ready') continue;
                q('UPDATE products SET pcs_per_box=? WHERE id=? AND pcs_per_box IS NULL AND deleted_at IS NULL',[(int)$r['pcs_per_box'],(int)$r['product_id']]);
                $applied++;
            }
            audit_event('packaging_seed_applied','product',0,'v6.11 verified 22-item source list; eligible exact name matches='.$applied.'; unmatched/conflicting rows not touched');
        });
    });
    $rows=rs8_packaging_seed_report();$notReady=array_filter($rows,static fn($x)=>in_array($x['status'],['unmatched','ambiguous','conflict'],true));
    flash('success','Packaging list reviewed. '.(count($rows)-count($notReady)).' entries matched or already agree; '.count($notReady).' need manual name/value review.');
}
function rs8_packaging_update(int $id,?int $pcs): void {
    require_role('admin');rs8_require_packaging();
    tx(static function()use($id,$pcs):void {
        $p=one('SELECT id,name,pcs_per_box FROM products WHERE id=? AND deleted_at IS NULL FOR UPDATE',[$id]);
        if (!$p) throw new RuntimeException('Product no longer exists.');
        q('UPDATE products SET pcs_per_box=? WHERE id=?',[$pcs,$id]);
        audit_event('packaging_mapping_updated','product',$id,'PCS per Box: '.($p['pcs_per_box']??'not mapped').' => '.($pcs??'not mapped'));
    });
}
function rs8_valid_filter_date(string $date): string {
    $d=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
    if(!$d || $d->format('Y-m-d')!==$date || $date<'1900-01-01' || $date>'2100-12-31') throw new RuntimeException('Choose a valid calendar date.');
    return $date;
}
function rs8_filter_window(array $input): array {
    $mode=(string)($input['date_mode']??'live');
    if(!in_array($mode,['live','all','asof','range'],true)) $mode='live';
    $from=null;$until=null;
    if($mode==='asof') $until=rs8_valid_filter_date((string)($input['asof']??''));
    if($mode==='range') {
        $from=rs8_valid_filter_date((string)($input['from']??''));
        $until=rs8_valid_filter_date((string)($input['to']??''));
        if($from>$until)throw new RuntimeException('From Date cannot be after To Date.');
    }
    return ['mode'=>$mode,'from'=>$from,'to'=>$until,'end_exclusive'=>$until?(new DateTimeImmutable($until))->modify('+1 day')->format('Y-m-d'):null];
}
