<?php
declare(strict_types=1);

// Only generated, fixed-route launchers in httpdocs include this file.
ini_set('display_errors','0');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
define('DASHBOARD_MOUNT','/dashboard/');
$private=dirname(__DIR__,3);
$checkout=dirname($private,2).'/dashboard';
putenv('DYNASTY_HOME='.$private);
require_once __DIR__.'/core.php';
putenv('DASHBOARD_DATA_DIR='.(config()['agent_data']??$checkout));
putenv('DASHBOARD_AUTH_DIR='.$checkout);
putenv('PREDICTIONS_DB_PATH='.$private.'/dashboard.sqlite');

if ($route==='index.php') {
    require __DIR__.'/public/index.php';
    exit;
}
require __DIR__.'/session.php';
dashboardSession();
if (!in_array($_SESSION['role']??'', ['viewer','admin'],true)) {
    header('Location: '.DASHBOARD_MOUNT,true,303);
    exit;
}
// Predictions shares the authenticated dashboard session, including across POSTs.
if (!str_starts_with($route,'predictions/')) session_write_close();
require __DIR__.'/chat.php';
ob_start('redactKey');
require dirname(__DIR__).'/web/'.$route;
