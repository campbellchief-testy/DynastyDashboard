<?php
declare(strict_types=1);

function dashboardHeader(string $active, ?string $back=null, string $analysisTeam=''): void
{
    $base=defined('DASHBOARD_MOUNT') ? DASHBOARD_MOUNT : './';
    $role=$_SESSION['role']??'';
    $escape=static fn($value)=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $team=$_SESSION['dashboard_team']??'';
    $suffix=is_string($team) && ctype_digit($team)?'?team='.$team:'';
    $links=['Overview'=>$base.'?overview','Teams'=>$base.$suffix];
    if (defined('DASHBOARD_MOUNT')) {
        $links['Trade calculator']=$base.'trade_calculator.php'.$suffix;
        $links['Predictions']=$base.'predictions/';
    }
    if ($role && is_file(config()['dir'].'/report.html')) {
        $links['Analysis']=$base.'?report'.(ctype_digit($analysisTeam)?'&team='.$analysisTeam:'');
    }
    if ($role==='admin') $links['Admin']=$base.'?admin';
    ?>
<header class="site-header hq-header">
<div class="header-inner">
<a class="header-brand" href="<?=$base?>?overview"><span class="brand-title">Dynasty <span>HQ</span></span><span class="brand-sub">Team dashboard</span></a>
<?php if ($role): ?>
<nav class="header-meta" aria-label="Dashboard">
<?php foreach ($links as $label=>$url): ?>
<a href="<?=$escape($url)?>" <?=$label===$active?'aria-current="page"':''?>><?=$label?></a>
<?php endforeach ?>
<form action="<?=$base?>" method="post"><input type="hidden" name="csrf" value="<?=$escape($_SESSION['csrf'])?>"><button name="logout">Sign out</button></form>
</nav>
<?php endif ?>
</div>
<?php if ($active==='Predictions'): ?>
<nav class="hq-tools" aria-label="Predictions">
<?php foreach (['league'=>'Leagues','history'=>'History','leaderboard'=>'Leaderboard'] as $file=>$label): ?>
<a href="<?=$base?>predictions/<?=$file?>.php" <?=basename($_SERVER['SCRIPT_NAME']??'')===$file.'.php'?'aria-current="page"':''?>><?=$label?></a>
<?php endforeach ?>
</nav>
<?php elseif ($back): ?>
<nav class="hq-tools" aria-label="Return"><a href="<?=$escape($back)?>">← Back to <?=str_contains($back,'#player-')?'player':'team'?></a></nav>
<?php endif ?>
</header>
<?php
}
