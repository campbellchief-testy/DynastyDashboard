<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
define('DASHBOARD_MOUNT','/dashboard/');
function config(): array { return ['username'=>'123']; }
function snapshot(string $name): array { return ['account'=>['login'=>'123','id'=>'123','name'=>'owner']]; }
require __DIR__.'/../app/session.php';
dashboardSession();
$id=session_id();
$_SESSION=['role'=>'admin','predictions_identity'=>['sleeper_user_id'=>'other'],'predictions_league'=>['league_id'=>'stale']];
require __DIR__.'/../web/predictions/includes/bootstrap.php';
if ($_SESSION['predictions_identity']['sleeper_user_id']!=='123' || isset($_SESSION['predictions_league']) ||
    session_id()!==$id || session_name()!=='dynasty') throw new RuntimeException('Wrong session or account');
$token=predictions_csrf_token();
session_write_close();
dashboardSession();
if (!predictions_verify_csrf($token) || predictions_verify_csrf('other')) throw new RuntimeException('Invalid CSRF check');
session_destroy();
echo "Shared Predictions session tests passed.\n";
