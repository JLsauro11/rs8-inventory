<?php
declare(strict_types=1);
require __DIR__.'/app/bootstrap.php';
try {
    // The application always starts at Login. Installation is explicitly available at setup.php only.
    // An unreachable or misconfigured existing database must never be interpreted as a fresh installation.
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        require __DIR__.'/app/actions.php';
        do_post();
    }
    $page=(string)($_GET['page']??'login');
    if ($page==='system_reset') {
        $args=['tab'=>'reset'];
        foreach (['stage','result'] as $param) if(isset($_GET[$param]) && is_string($_GET[$param])) $args[$param]=$_GET[$param];
        jump(url('system_maintenance',$args));
    }
    if ($page==='login' && !empty($_SESSION['uid'])) {
        try {
            if (me()) jump(url('dashboard'));
        } catch (Throwable $e) {
            // Stale sessions must not hide the Login screen during temporary DB failures.
            unset($_SESSION['uid']);
            error_log('RS8 inventory login session check failed: '.get_class($e));
        }
    }
    // Legacy page bookmarks are read-only redirects; standalone pages are removed.
    if ($page==='bulk_upload' || $page==='opening') jump(url('products'));
    if ($page==='products' && (($_GET['tab']??'')==='bulk')) jump(url('products'));
    if ($page==='inventory' && (($_GET['tab']??'')==='beginning')) jump(url('inventory'));
    if ($page!=='login') needs_auth();
    if ($page!=='login' && $page!=='system_maintenance' && !warehouse_schema_ready()) {
        if (is_role('admin')) jump(url('system_maintenance',['tab'=>'upgrades']));
        http_response_code(503);exit('Your administrator must complete the warehouse-access database upgrade first.');
    }
    $pages=[
        'login'=>['Login','Sign in','login'],
        'dashboard'=>['Operations Overview','Live warehouse activity, stock and exceptions','dashboard'],
        'inventory'=>['Current Inventory','Stock balances, reservations, quality conditions and transfers','inventory'],
        'transfers'=>['Stock Transfers','Posted warehouse / condition transfers and void history','transfers'],
        'transfer'=>['Transfer Document','Original transfer, quantities and reversal approval','transfer'],
                'receivings'=>['Receiving','Expected deliveries, physical count and Item Receipt','receivings'],
        'receiving'=>['Receiving Document','Actual check and posted Item Receipt','receiving'],
        'releasings'=>['Releasing','Request, approve, pick, check, dispatch and POD','releasings'],
        'releasing'=>['Releasing Document','Document trail and dispatch confirmation','releasing'],
        'returnss'=>['Returns & Failed Deliveries','Return tracking, RA, inspection and disposition','returnss'],
        'returns'=>['Return Case','Physical return control and disposition','returns'],
        'audits'=>['Inventory Audits','Count, investigate, approve adjustment and close','audits'],
        'adjustments'=>['Inventory Adjustment','Request verified Short / Over corrections with independent approval','adjustments'],
        'adjustment'=>['Adjustment Request','Review physical count evidence, approval and posted movements','adjustment'],
        'approvals'=>['Supervisor Approvals','Review pending inventory changes and cancellation requests','approvals'],
        'product_requests'=>['Product Verification','Review unknown document items and resume saved warehouse transactions','product_requests'],
        'audit'=>['Audit Record','Verified physical counts and approved correction','audit'],
        'products'=>['Manage Products','Register products, verified opening stocks and Excel imports in one place','products'],
        'locations'=>['Locations & Bins','Three inventory storage conditions: Good, For Packaging and Damage','locations'],
        'users'=>['Users & Access','Role-based permissions and accounts','users'],
        'account'=>['Account Settings','Update your profile and secure your account','account'],
        'system_maintenance'=>['System Maintenance','Admin-only database upgrades, migration status and protected inventory reset','system_maintenance'],
        'ai_vision'=>['AI Vision','Gemini / Groq provider settings, connection tests and extraction usage','ai_vision'],
        'notifications'=>['Notifications','Personal workflow decisions and action items','notifications'],
        'activity'=>['Audit Trail','Immutable posted movements and recorded events','activity'],
        'guide'=>['Workflow Guide','Controls and installation behavior','guide'],
    ];
    if (!isset($pages[$page])) { http_response_code(404); $page='dashboard'; }
    [$title,$subtitle,$filename]=$pages[$page];
    if($page==='product_requests' && array_key_exists('id',$_GET)){
        $title='Product Verification Request';
        $subtitle='Review the saved document and verify its products';
    }
    if(in_array($page,['adjustments','adjustment'],true)&&!is_role('admin','warehouse_supervisor')){http_response_code(403);exit('Access denied.');}
    if (in_array($page,['users','system_maintenance','ai_vision'],true) && !is_role('admin')) { http_response_code(403); exit('Access denied.'); }
    if ($page==='login') { require __DIR__.'/pages/login.php'; exit; }
    if (in_array($page,['system_maintenance','ai_vision'],true)) header('Cache-Control: private, no-store');
    require __DIR__.'/app/layout.php';
    layout_start($title,$subtitle,$page);
    require __DIR__.'/pages/'.$filename.'.php';
    layout_end();
} catch(Throwable $e) {
    $denied=$e instanceof RuntimeException && (str_contains($e->getMessage(),'Access denied') || str_contains($e->getMessage(),'legacy document'));
    http_response_code($denied?403:500);
    error_log('RS8 inventory error: '.$e);
    echo '<!doctype html><html><meta charset="utf-8"><title>RS8 Inventory</title><body style="font:16px Arial;padding:3rem;background:#f4f6fb;color:#222">';
    echo $denied?'<h1>Warehouse access restricted</h1><p>This document is outside your assigned or selected warehouse. Return to <a href="index.php?page=inventory">Current Inventory</a>.</p>':'<h1>Unable to load Inventory Control</h1><p>Contact the system administrator to review the database connection and application logs.</p>';
    echo '</body></html>';
}
