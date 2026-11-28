<?php
declare(strict_types=1);
function scope_condition(string $column): string {return '1=1';}
function all(string $sql,array $params=[]): array {return [];}
function h(mixed $s): string{return htmlspecialchars((string)$s,ENT_QUOTES,'UTF-8');}
require_once dirname(__DIR__).'/app/prechecked_v659.php';
function check(bool $ok,string $name): void {if(!$ok)throw new RuntimeException('FAIL: '.$name);echo "PASS: $name\n";}
foreach(['good','for_packaging','damaged'] as $condition)check(rs8_prechecked_condition($condition)===$condition,'Accepted condition '.$condition);
foreach(['available','broken','', 'good;DROP'] as $type){$caught=false;try{rs8_prechecked_condition($type);}catch(RuntimeException){$caught=true;}check($caught,'Reject unsupported condition '.json_encode($type));}
$bins=[['id'=>3,'type'=>'available','code'=>'SECONDARY'],['id'=>8,'type'=>'available','code'=>'MAIN'],['id'=>11,'type'=>'for_packaging','code'=>'PACK-0001'],['id'=>12,'type'=>'damaged','code'=>'DAMAGED']];
check(rs8_prechecked_default_from_rows($bins)===8,'MAIN is preferred good bin');
check(rs8_prechecked_default_from_rows([$bins[0],$bins[2]])===3,'Single Available bin is allowed');
check(rs8_prechecked_default_from_rows([$bins[0],['id'=>9,'type'=>'available','code'=>'OTHER']])===null,'Ambiguous two non-MAIN good bins are blocked');
check(rs8_prechecked_default_from_rows([$bins[2],$bins[3]])===null,'Missing good bin is blocked');
check(str_contains(rs8_prechecked_quality_controls('receiving'),'name="condition[]"'),'Receiving quality condition selector exists');
check(str_contains(rs8_prechecked_quality_controls('receiving'),'name="quality_bin_id[]"'),'Quality destination selector exists');
check(str_contains(rs8_prechecked_quality_controls('outbound'),'selected Available pick bin'),'Releasing has distinct healthy-stock help text');
check(str_contains(rs8_prechecked_line_summary_html(),'data-rs8-damaged-count'),'Live quality summaries exist');
