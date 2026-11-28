<?php
declare(strict_types=1);
require __DIR__.'/app/bootstrap.php';
// Never expose the first-time installer during normal browsing or from old bookmarks.
// An administrator must explicitly opt into first-time installation and know install_key.
if (($_GET['install'] ?? '') !== '1') jump(url('login'));
if (installed()) jump(url('login'));
$err=''; $ok=false;
if (file_exists(__DIR__.'/storage/setup.lock')) {
    if (installed()) { header('Location: index.php',true,303); exit; }
    http_response_code(503);
    exit('RS8 Inventory is already installed, but database connection or data is missing. Check config.php and restore your database backup; do not re-run setup.');
}
if ($_SERVER['REQUEST_METHOD']==='POST') {
    try {
        guard_csrf();
        $enteredKey=req('install_key',128);
        $realKey=(string)cfg('install_key','');
        if (strlen($realKey)<32 || !hash_equals($realKey,$enteredKey)) throw new RuntimeException('Invalid setup access key. Copy it from config.php (install_key).');
        $name=req('full_name',160); $user=req('username',80); $password=req('password',256);
        if (strlen($password)<6) throw new RuntimeException('Admin password must have at least 6 characters.');
        if (!hash_equals($password,req('confirm_password',256))) throw new RuntimeException('Password confirmation does not match.');
        $c=cfg('db');
        if (!preg_match('/^[A-Za-z0-9_]+$/D',$c['name'])) throw new RuntimeException('Invalid DB name in config.php.');
        // Hostinger does not allow application accounts to create databases.
        // Create the database and user in hPanel first, then connect directly.
        $pdo=new PDO(
            'mysql:host='.$c['host'].';port='.($c['port']??3306).';dbname='.$c['name'].';charset=utf8mb4',
            $c['user'],$c['pass'],
            [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
             PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
             PDO::ATTR_EMULATE_PREPARES=>false]
        );

        // Installer uses a separate PDO connection, so apply PHT here as well.
        rs8_apply_mysql_timezone($pdo);
        $statements=preg_split('/;\s*(?:\n|$)/',file_get_contents(__DIR__.'/schema.sql'));
        foreach($statements as $stmt) if (trim($stmt)!=='') $pdo->exec($stmt);
        if ((int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn()>0) throw new RuntimeException('Users already exist; installer disabled for existing databases.');
        $pdo->beginTransaction();
        try {
            $s=$pdo->prepare('INSERT INTO users(full_name,username,password_hash,role) VALUES (?,?,?,?)');
            $s->execute([$name,$user,password_hash($password,PASSWORD_DEFAULT),'admin']);
            $locs=[['OPC','Warehouse OPC'],['BULACAN_WH1','Bulacan Warehouse 1'],['BULACAN_WH2','Bulacan Warehouse 2'],['CALOOCAN_WH1','Caloocan Warehouse 1'],['CALOOCAN_WH2','Caloocan Warehouse 2']];
            foreach($locs as [$code,$title]) {
                $pdo->prepare('INSERT IGNORE INTO locations(code,name) VALUES (?,?)')->execute([$code,$title]);
                $get=$pdo->prepare('SELECT id FROM locations WHERE code=?');$get->execute([$code]);
                $loc=(int)$get->fetchColumn();
                foreach([['MAIN','Main Stock','available'],['PACK-0001','For Packaging Area','for_packaging'],['DAMAGED','Damaged / Non-sellable','damaged']] as [$bin,$label,$type]) {
                    $pdo->prepare('INSERT IGNORE INTO bins(location_id,code,name,type) VALUES(?,?,?,?)')->execute([$loc,$bin,$label,$type]);
                }
            }
            $pdo->commit();
        } catch(Throwable $e){ if($pdo->inTransaction())$pdo->rollBack();throw $e; }
        rs8_private_storage_dir('uploads');
        if (file_put_contents(__DIR__.'/storage/setup.lock','Initialized '.date(DATE_ATOM))===false) throw new RuntimeException('Database installed but storage/setup.lock could not be written. Fix directory permissions.');
        flash('success','Inventory Control installed. Sign in using the admin account.');
        jump(url('login'));
    } catch(Throwable $e) { $err=$e instanceof PDOException?'Database setup failed. Check database name, account privileges, and MySQL service.':$e->getMessage(); }
}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Setup · RS8 Inventory</title><link rel="icon" href="assets/favicon.ico?v=2"><link rel="stylesheet" href="assets/app.css"><link rel="stylesheet" href="assets/forms_v631.css?v=6.31"></head><body class="login-body"><div class="login-wrap"><div class="login-brand"><img src="assets/rs8-wordmark-light.png?v=2" alt="RS8 Moto Corp"><span>FIRST-TIME SETUP</span></div><div class="login-panel"><div class="eyebrow">DATABASE & ADMINISTRATOR</div><h1>Install Inventory Control</h1><p>1. Create your database in Hostinger hPanel. 2. Enter its full credentials in <code>config.php</code>. 3. Copy the installation key from <code>config.php</code> and create your administrator.</p><div class="alert warning">Install locally first or secure the public site before setting up. The first account receives full administrator rights.</div><?php if($err):?><div class="alert error"><?=h($err)?></div><?php endif;?><form action="setup.php?install=1" method="post" class="stack-form"><?=csrf()?><?=field('Setup access key (from config.php)','install_key')?><?=field('Admin full name','full_name')?><?=field('Admin username','username')?><?=field('Password (minimum 6 characters)','password','password','',true,'minlength="6" autocomplete="new-password"')?><?=field('Confirm password','confirm_password','password','',true,'minlength="6" autocomplete="new-password"') ?><button class="btn primary block">Install and create administrator →</button></form></div></div><script src="assets/password_toggle_v631.js?v=6.31" defer></script></body></html>
