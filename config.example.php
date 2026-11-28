<?php
// Copy to config.php and configure privately. Never commit live credentials.
return [
    'app_name' => 'RS8 Inventory Control',
    'timezone' => 'Asia/Manila',
    'db' => [
        'host' => 'localhost',
        'port' => '3306',
        'name' => 'YOUR_FULL_HOSTINGER_DB_NAME',
        'user' => 'YOUR_FULL_HOSTINGER_DB_USER',
        'pass' => 'YOUR_PRIVATE_DATABASE_PASSWORD',
    ],
    'install_key' => 'CHANGE_TO_A_LONG_RANDOM_PRIVATE_VALUE',
    'max_upload_bytes' => 10 * 1024 * 1024,
];
