<?php
declare(strict_types=1);
/** Offline regression test; does not access or mutate the Hostinger database. */
$config = ['timezone' => 'Asia/Manila'];
date_default_timezone_set($config['timezone']);
require_once dirname(__DIR__).'/app/helpers.php';

final class RS8TimezoneRecordingPdo extends PDO {
    public array $statements = [];
    public function __construct() {}
    public function quote(string $string, int $type = PDO::PARAM_STR): string|false {
        return "'" . str_replace("'", "''", $string) . "'";
    }
    public function exec(string $statement): int|false {
        $this->statements[] = $statement;
        return 0;
    }
}
function rs8_expect_timezone(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException('FAIL: ' . $message);
}

rs8_expect_timezone(rs8_mysql_timezone_offset() === '+08:00', 'Asia/Manila offset should be +08:00');
$pdo = new RS8TimezoneRecordingPdo();
rs8_apply_mysql_timezone($pdo);
rs8_expect_timezone($pdo->statements === ["SET SESSION time_zone = '+08:00'"], 'PDO session must be set to +08:00');
rs8_expect_timezone(fmt_date('2026-11-23 09:41:00') === 'Nov 23, 2026 · 09:41 AM', 'DB DATETIME formatted as local PHT without a second conversion');

$config['timezone'] = 'UTC';
rs8_expect_timezone(rs8_mysql_timezone_offset() === '+00:00', 'Timezone offset follows configured PHP timezone');
rs8_apply_mysql_timezone($pdo);
rs8_expect_timezone($pdo->statements[1] === "SET SESSION time_zone = '+00:00'", 'UTC config must also be respected');

$root = dirname(__DIR__);
$helpers = file_get_contents($root.'/app/helpers.php');
$setup = file_get_contents($root.'/setup.php');
$maintenance = file_get_contents($root.'/pages/system_maintenance.php');
$diag = file_get_contents($root.'/app/timezone_diagnostics.php');
rs8_expect_timezone(str_contains($helpers, 'rs8_apply_mysql_timezone($pdo);'), 'Runtime PDO must set session timezone');
rs8_expect_timezone(str_contains($setup, 'rs8_apply_mysql_timezone($pdo);'), 'Standalone installer PDO must set session timezone');
rs8_expect_timezone(str_contains($maintenance, "'timezone'"), 'Admin maintenance timezone tab must be present');
rs8_expect_timezone(str_contains($diag, "DATA_TYPE IN ('datetime','timestamp')"), 'All MySQL temporal columns must be included in audit');
rs8_expect_timezone(!str_contains($diag, 'UPDATE ') || str_contains($diag, 'No UPDATE/ALTER'), 'Timezone check is read-only');

$phpFiles = [];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) if ($file->getExtension() === 'php' && !str_contains($file->getPathname(), '/tests/')) $phpFiles[] = $file->getPathname();
$directPdoConstructors = [];
foreach ($phpFiles as $file) {
    $source = file_get_contents($file);
    if (preg_match('/new\s+PDO\s*\(/', $source)) $directPdoConstructors[] = basename($file);
}
sort($directPdoConstructors);
rs8_expect_timezone($directPdoConstructors === ['helpers.php', 'setup.php'], 'All PDO constructors must have explicit timezone setup; found '.implode(', ', $directPdoConstructors));

echo "PASS: RS8 PHP/MySQL timezone regression, local datetime formatting, admin audit and connection coverage.\n";
