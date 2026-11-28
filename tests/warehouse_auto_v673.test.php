<?php
/** Offline role test for automatic designated warehouse selection. */
declare(strict_types=1);
$role=$argv[1]??'admin_officer';
$assigned=($argv[2]??'one')==='two'?[1,2]:[1];
function is_role(string ...$roles):bool {global $role;return in_array($role,$roles,true);}
function me():array{return ['id'=>8,'full_name'=>'Test Warehouse User'];}
function u_id():int{return 8;}
function scalar(string $sql,array $args=[]):int{
 if(str_contains($sql,'INFORMATION_SCHEMA.COLUMNS'))return 2;
 if(str_contains($sql,'INFORMATION_SCHEMA.TABLES'))return 1;
 return 0;
}
function all(string $sql,array $args=[]):array{
 global $assigned;
 if(str_contains($sql,'FROM user_locations'))return array_map(static fn($id)=>['id'=>$id],$assigned);
 if(str_contains($sql,'FROM locations'))return [
  ['id'=>1,'code'=>'BULACAN_WH1','name'=>'Bulacan Warehouse 1','is_active'=>1],
  ['id'=>2,'code'=>'BULACAN_WH2','name'=>'Bulacan Warehouse 2','is_active'=>1]
 ];
 throw new RuntimeException('Unexpected query in stub.');
}
function select_html(string $name,array $options,?string $default=null,string $placeholder='',bool $required=false):string{
 $out='<select name="'.htmlspecialchars($name).'"'.($required?' required':'').'>';
 if($default===null)$out.='<option value="">Select warehouse</option>';
 foreach($options as $id=>$name)$out.='<option value="'.$id.'"'.($default===(string)$id?' selected':'').'>'.htmlspecialchars($name).'</option>';
 return $out.'</select>';
}
function one(string $sql,array $args=[]):?array{return ['id'=>$args[0]??1];}
function valid_id($raw):int{return (int)$raw;}
function h($text):string{return htmlspecialchars((string)$text);}
require __DIR__.'/../app/scope.php';
$markup=location_input_html('location_id',null,true);
if($role==='admin_officer' && count($assigned)===1){
 if(!str_contains($markup,'data-rs8-assigned-warehouse hidden'))throw new RuntimeException('Single-location officer selector is visible.');
 if(!str_contains($markup,'value="1" selected'))throw new RuntimeException('Assigned warehouse not auto-selected.');
 if(!str_contains($markup,'<select name="location_id"'))throw new RuntimeException('JS-compatible select missing.');
}else{
 if(str_contains($markup,'data-rs8-assigned-warehouse hidden'))throw new RuntimeException('Multi-location/admin/supervisor selector must remain visible.');
}
if(!str_contains($markup,'name="location_id"'))throw new RuntimeException('Warehouse field missing.');
echo "PASS: auto-warehouse $role ".count($assigned)." assignments\n";
