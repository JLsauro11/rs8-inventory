<?php
declare(strict_types=1);
/** Category is metadata for suggested document units, not a change to stock UOM. */
function rs8_product_category_schema_ready(): bool {
    try {
        foreach (['products'=>['category'],'opening_balances'=>['total_packaging'],
            'opening_balance_lines'=>['packaging_qty']] as $table=>$cols){
            foreach($cols as $column){
                if((int)scalar('SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?',[$table,$column])!==1)return false;
            }
        }
        $type=(string)scalar("SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='products' AND COLUMN_NAME='category'");
        return str_contains($type,"'oils'") && str_contains($type,"'parts'");
    }catch(Throwable){return false;}
}
function rs8_valid_product_category($value,bool $required=true): ?string {
    $category=strtolower(trim((string)($value??'')));
    if($category===''&&!$required)return null;
    if(!in_array($category,['oils','parts'],true))throw new RuntimeException('Select a valid Product Category: Oils or Parts.');
    return $category;
}
