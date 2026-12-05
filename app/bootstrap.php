<?php
declare(strict_types=1);

$configFile = dirname(__DIR__) . '/config.php';
if (!is_file($configFile)) {
    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><title>RS8 Inventory</title><body style="font:16px Arial,sans-serif;padding:3rem;background:#f4f6fb;color:#222"><h1>Inventory configuration is missing</h1><p>Restore your original live config.php from the Hostinger file backup, or configure a private config.php for a brand new installation.</p><p>Do not run the installer against an existing inventory database.</p></body></html>';
    exit;
}
$config = require $configFile;
if (!is_array($config)) {
    http_response_code(503);
    exit('RS8 Inventory configuration is invalid. Restore the original config.php.');
}
date_default_timezone_set($config['timezone'] ?? 'Asia/Manila');
ini_set('display_errors', '0');
ini_set('log_errors', '1');
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('RS8_INVENTORY_SESSION');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}
if (isset($_SESSION['last_seen']) && time() - (int)$_SESSION['last_seen'] > 8 * 3600) {
    $_SESSION = [];
    session_regenerate_id(true);
}
if (!defined('RS8_BACKGROUND_POLL')) $_SESSION['last_seen'] = time();

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/inventory.php';

require_once __DIR__ . '/scope.php';
require_once __DIR__ . '/bin_master_v675.php';
require_once __DIR__ . '/bin_master_v676.php';
require_once __DIR__ . '/bin_master_v677.php';

require_once __DIR__.'/product_identity.php';

require_once __DIR__.'/opening_balance.php';

require_once __DIR__.'/initial_stock.php';
require_once __DIR__.'/begbal_cutoff_v744.php';

require_once __DIR__.'/product_workflow_v56.php';
require_once __DIR__.'/product_import_review_v680.php';
require_once __DIR__.'/product_manual_review_v681.php';
require_once __DIR__.'/product_category_v679.php';
require_once __DIR__.'/product_deletion.php';
require_once __DIR__.'/audit_controls.php';
require_once __DIR__.'/adjustments.php';
require_once __DIR__.'/system_reset.php';
require_once __DIR__.'/system_maintenance.php';
require_once __DIR__.'/packaging_v611.php';
require_once __DIR__.'/receipt_v611.php';
require_once __DIR__.'/ai_vision_v734.php';
require_once __DIR__.'/supervisor.php';
require_once __DIR__.'/inventory_integrity_v708.php';
require_once __DIR__.'/receipt_replacement_v708.php';
require_once __DIR__.'/product_intake.php';
require_once __DIR__.'/document_storage_v713.php';
require_once __DIR__.'/document_viewer_v713.php';
require_once __DIR__.'/workflow_integrity_v718.php';

require_once __DIR__.'/prechecked_v659.php';
require_once __DIR__.'/release_availability_v694.php';
require_once __DIR__.'/stock_resolution_workflow_v696.php';

require_once __DIR__.'/notifications_v699.php';
