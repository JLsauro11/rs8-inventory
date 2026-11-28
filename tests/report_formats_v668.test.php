<?php
declare(strict_types=1);
require_once __DIR__.'/../app/reports_v668.php';
function check(bool $yes,string $message):void { if(!$yes)throw new RuntimeException($message); }
check(rs8_export_excel_column(0)==='A','A column');
check(rs8_export_excel_column(25)==='Z','Z column');
check(rs8_export_excel_column(26)==='AA','AA column');
check(rs8_export_excel_column(701)==='ZZ','ZZ column');
check(rs8_export_safe_csv_cell('=SUM(1,2)')==="'=SUM(1,2)",'CSV formula neutralization');
check(rs8_export_safe_csv_cell('+cmd')==="'+cmd",'CSV + prefix');
check(rs8_export_safe_csv_cell('@LOOKUP')==="'@LOOKUP",'CSV @ prefix');
check(rs8_export_safe_csv_cell('-999')==='-999','Signed stock quantities remain numeric');
check(rs8_export_safe_csv_cell('  =HYPERLINK()')==="'  =HYPERLINK()",'Spaces before formula');
check(rs8_export_xml('<RS8 & "inventory">')==='&lt;RS8 &amp; &quot;inventory&quot;&gt;','XML escaping');
check(rs8_export_parameter_id(['product_id'=>'12'],'product_id')===12,'Product filter');
check(rs8_export_parameter_id(['product_id'=>'abc'],'product_id')===0,'Reject malformed integer filters');
echo "PASS: v6.68 CSV safety, XML escaping, XLSX columns, and filter helpers.\n";
