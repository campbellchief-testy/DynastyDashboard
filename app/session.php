<?php
declare(strict_types=1);

function dashboardSession(): void
{
    session_name('dynasty');
    session_start([
        'cookie_httponly'=>true,
        'cookie_secure'=>PHP_SAPI!=='cli-server',
        'cookie_path'=>defined('DASHBOARD_MOUNT') ? DASHBOARD_MOUNT : '/',
        'cookie_samesite'=>'Strict',
        'use_strict_mode'=>true,
    ]);
    if (isset($_SESSION['active']) && time()-$_SESSION['active']>3600) $_SESSION=[];
    if (!empty($_SESSION['role'])) $_SESSION['active']=time();
}
