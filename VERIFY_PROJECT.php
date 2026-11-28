<?php
/** RS8 project integrity & hosting checks. Run with: php VERIFY_PROJECT.php */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = __DIR__;
$manifestFile = $root . '/PROJECT_MANIFEST.json';
if (!is_file($manifestFile)) { fwrite(STDERR, "ERROR: PROJECT_MANIFEST.json is missing.\n"); exit(2); }
$manifest = json_decode((string) file_get_contents($manifestFile), true);
if (!is_array($manifest) || !is_array($manifest['files'] ?? null)) { fwrite(STDERR, "ERROR: Invalid manifest.\n"); exit(2); }
$failures = [];
foreach ($manifest['files'] as $rel => $expected) {
    if (!is_string($rel) || !preg_match('~^[a-zA-Z0-9_.\-/\[\]]+$~D', $rel) || str_contains($rel, '..')) {
        $failures[] = "Invalid manifest path"; continue;
    }
    $abs = $root . '/' . $rel;
    if (!is_file($abs)) { $failures[] = "Missing: $rel"; continue; }
    if (!hash_equals($expected, (string) hash_file('sha256', $abs))) $failures[] = "Modified: $rel";
}
echo "RS8 Inventory {$manifest['version']} - file integrity\n";
foreach ($failures as $problem) echo "  ERROR: $problem\n";
echo '  Checked: ' . count($manifest['files']) . " packaged files\n";
echo '  Source files: ' . (count($failures) ? 'NEED ATTENTION' : 'PASS') . "\n";
echo "Hosting readiness\n";
echo '  PHP version: ' . PHP_VERSION . (PHP_VERSION_ID >= 80100 ? ' [OK]' : ' [8.1+ required]') . "\n";
$extensions = ['pdo_mysql' => extension_loaded('pdo_mysql'), 'zip' => extension_loaded('zip'), 'SimpleXML' => extension_loaded('SimpleXML'), 'fileinfo' => extension_loaded('fileinfo')];
foreach ($extensions as $name => $ready) echo '  Extension ' . $name . ': ' . ($ready ? 'OK' : 'MISSING - enable in Hostinger') . "\n";
$configFile = $root . '/config.php';
if (!is_file($configFile)) {
    echo "  config.php: MISSING - on existing site, ensure the live config.php was retained\n";
} else {
    $config = require $configFile;
    $db = is_array($config) ? ($config['db'] ?? null) : null;
    $hasDb = is_array($db) && !empty($db['name']) && !empty($db['user']) && !empty($db['pass'])
        && !preg_match('/^(?:YOUR_|REPLACE_WITH_)/', (string)$db['name'])
        && !preg_match('/^(?:YOUR_|REPLACE_WITH_)/', (string)$db['user'])
        && !preg_match('/^(?:YOUR_|REPLACE_WITH_)/', (string)$db['pass']);
    $key = is_array($config) ? (string)($config['install_key'] ?? '') : '';
    $hasKey = strlen($key) >= 32 && !preg_match('/^(?:YOUR_|CHANGE_TO_|REPLACE_WITH_)/', $key);
    echo '  config.php: ' . ($hasDb ? 'database fields present' : 'DB details need configuration') . "\n";
    echo '  install_key: ' . ($hasKey ? 'configured' : 'not yet configured') . "\n";
}
$storage = $root . '/storage';
echo '  storage: ' . (is_dir($storage) && is_writable($storage) ? 'writable' : 'NOT WRITABLE') . "\n";
if ($failures || PHP_VERSION_ID < 80100) exit(1);
echo "Source verification finished. Run against a real MySQL database before production.\n";
