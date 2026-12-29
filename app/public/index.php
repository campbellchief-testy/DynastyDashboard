<?php
declare(strict_types=1);
ini_set('display_errors','0');
require_once dirname(__DIR__).'/core.php';
require dirname(__DIR__).'/roster.php';
require dirname(__DIR__).'/chat.php';
header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
// Cover every HTML response, including the optional generated report and admin logs.
ob_start('redactKey');
require dirname(__DIR__).'/session.php';
dashboardSession();
function h(mixed $v): string { return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function token(): string { return '<input type="hidden" name="csrf" value="'.h($_SESSION['csrf']).'">'; }
function home(string $where='./'): never { header('Location: '.$where,true,303); exit; }
$cfg=config();
$_SESSION['csrf']??=bin2hex(random_bytes(32));
$role=$_SESSION['role']??'';
$error='';
$chat=$role && !empty($cfg['chat']) && chatKey()!=='';
$report=$cfg['dir'].'/report.html';
if ($role && isset($_GET['report']) && is_file($report)) {
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox; frame-ancestors 'none'; base-uri 'none'; form-action 'none'");
    readfile($report);
    exit;
}
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!hash_equals($_SESSION['csrf'],(string)($_POST['csrf']??''))) { http_response_code(403); exit; }
    if (isset($_POST['logout'])) { session_destroy(); home(); }
    if ($chat && isset($_POST['team'])) {
        $id=(string)$_POST['team'];
        $team=snapshot('teams')['teams'][$id]??null;
        if (!$team) { http_response_code(404); exit; }
        $history=$_SESSION['chat'][$id]??[];
        $question=redactKey(trim((string)($_POST['question']??'')));
        if (isset($_POST['clear'])) unset($_SESSION['chat'][$id]);
        elseif (!$question || strlen($question)>1200) $_SESSION['chatError']='Enter a question up to 1,200 bytes.';
        elseif (($_SESSION['lastAsk']??0)>time()-10) $_SESSION['chatError']='Wait ten seconds between questions.';
        else {
            $_SESSION['lastAsk']=time();
            try {
                $answer=ask(chatInput($team,$history,$question,directoryValues()));
                $history[]=['role'=>'user','content'=>$question];
                $history[]=['role'=>'assistant','content'=>$answer];
                $_SESSION['chat'][$id]=array_slice($history,-8);
            } catch (Throwable $e) {
                $_SESSION['chatError']='No answer received. Check the API key, model and quota.';
            }
        }
        home('?team='.urlencode($id).'#chat');
    }
    if (isset($_POST['password'])) {
        $ip=$_SERVER['REMOTE_ADDR'];
        query('DELETE FROM failures WHERE at<?',[time()-600]);
        if (query('SELECT count(*) FROM failures WHERE ip=?',[$ip])->fetchColumn()>=8) {
            http_response_code(429);
            $error='Too many attempts. Try again in ten minutes.';
        } else {
            foreach (['admin','viewer'] as $key) {
                if (password_verify($_POST['password'],$cfg[$key]??'')) {
                    session_regenerate_id(true);
                    $_SESSION=['active'=>time(),'role'=>$key,'csrf'=>bin2hex(random_bytes(32))];
                    home();
                }
            }
            query('INSERT INTO failures VALUES(?,?)',[$ip,time()]);
            $error='Password incorrect.';
        }
    } elseif ($role==='admin' && isset($_POST['source'],$cfg['sources'][$_POST['source']])) {
        $paused=snapshot('paused_sources');
        $paused[$_POST['source']]=($_POST['pause']??'')==='1';
        saveSnapshot('paused_sources',$paused);
        home('?admin');
    } elseif ($role==='admin' && isset(tasks()[$_POST['task']??''])) {
        query("INSERT OR IGNORE INTO jobs(task,state,created) VALUES(?,'queued',?)",[$_POST['task'],time()]);
        home('?admin');
    } else { http_response_code(403); exit; }
}
?>
<!doctype html>
<html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Dynasty Dashboard</title><link rel="stylesheet" href="style.css">
<body><header><nav><a class="brand" href="./"><b>DD</b> Dynasty Dashboard</a>
<?php if ($role): ?><a href="./">Teams</a>
<?php if (defined('DASHBOARD_MOUNT')): ?><a href="trade_calculator.php">Trade calculator</a><a href="predictions/">Predictions</a><?php endif ?>
<?php if (is_file($report)): ?><a href="?report">Analysis</a><?php endif ?>
<?php if ($role==='admin'): ?><a href="?admin">Admin</a><?php endif ?>
<form method="post"><?=token()?><button class="quiet" name="logout">Sign out</button></form><?php endif ?></nav></header>
<main>
<?php if (!$role): ?>
<form class="login panel" method="post"><?=token()?><small>Private access</small><h1>Welcome back</h1>
<label>Password<input name="password" type="password" autocomplete="current-password" required autofocus></label>
<p role="alert"><?=h($error)?></p><button>Open dashboard →</button></form>
<?php elseif (isset($_GET['admin']) && $role==='admin'): ?>
<small>Administration</small><h1>Refresh data</h1>
<p>Jobs run on the next worker tick. Reload to check progress. Times in UTC.</p>
<form class="actions" method="post"><?=token()?><?php foreach (tasks() as $task=>$title): ?>
<button name="task" value="<?=h($task)?>"><?=h($title)?></button><?php endforeach ?></form>
<h2>Python agents</h2>
<p>Environment <?=empty($cfg['analysis'])?'not configured':'configured'?> · Scheduled runs <?=empty($cfg['agent_schedule'])?'off':'every four hours'?> · OpenAI key <?=chatKey()!==''?'configured':'missing'?></p>
<?php if (empty($cfg['predictions'])): ?><p>Weekly predictions are paused. Set the season, week and lock time in private configuration.</p><?php endif ?>
<?php if (!empty($cfg['predictions'])): ?>
<h2>Prediction window</h2>
<p><?=h($cfg['predictions']['season']??'')?> · Week <?=h($cfg['predictions']['week']??'')?> · Lock <?=h($cfg['predictions']['lock_at']??'unset')?> · <?=count(predictionNews())?> players with eligible reports across the NFL</p>
<?php endif ?>
<h2>News sources</h2>
<p>Pause a feed to stop collecting and using its stories. Permissions are managed in private configuration.</p>
<?php $paused=snapshot('paused_sources'); $status=snapshot('news')['status']??[]; if (!$cfg['sources']): ?>No sources approved.<?php endif ?>
<?php foreach ($cfg['sources'] as $label=>$source): $s=$status[$label]??[]; ?>
<div class="row"><strong><?=h($label)?></strong><?=h($s['error']??(isset($s['items'])?'Ready':'Waiting'))?> · <?=h($s['items']??0)?> entries
<span><?=h(implode(' · ',array_filter(['Display','Roster AI','Chat','Predictions'],fn($use)=>sourceAllows($source,$use))))?></span>
<?php if (($source['enabled']??true)===true): ?>
<form method="post"><?=token()?><input type="hidden" name="source" value="<?=h($label)?>">
<button name="pause" value="<?=empty($paused[$label])?'1':'0'?>"><?=empty($paused[$label])?'Pause':'Resume'?></button></form>
<?php else: ?>Disabled<?php endif ?></div>
<?php endforeach ?>
<h2>Job history</h2>
<?php foreach (query('SELECT * FROM jobs ORDER BY id DESC LIMIT 30') as $job): ?>
<div class="row"><span><?=gmdate('M j H:i',$job['created'])?></span><strong><?=h($job['task'])?></strong>
<b><?=h($job['state'])?></b><?=h($job['detail'])?></div>
<?php endforeach ?>
<?php else:
$data=snapshot('teams');
$teams=$data['teams']??[];
$id=(string)($_GET['team']??array_key_first($teams));
$team=$teams[$id]??null;
$news=['items'=>newsForUse('Display')];
$times=query('SELECT kind,updated FROM snapshots')->fetchAll(PDO::FETCH_KEY_PAIR);
?>
<?php if (!$team): ?><h1>Team dashboard</h1><p>No team loaded. Run a team refresh or select Teams.</p>
<?php else:
$directory=directoryValues();
$ideas=shortlist($team,$directory);
$history=snapshot('pick_history')[$id]['events']??[];
$players=[];
foreach ($team['players'] as $pid) {
    $p=query('SELECT * FROM players WHERE id=?',[$pid])->fetch() ?: ['name'=>"Player $pid",'team'=>'','pos'=>'','status'=>''];
    $p['starter']=in_array($pid,$team['starters']);
    $p['value']=$team['dynasty'] ? ($directory[$pid]['values'][$team['format']]??null) : null;
    $p['role']=in_array($pid,$team['reserve'])?'IR':(in_array($pid,$team['taxi'])?'Taxi':($p['starter']?'Starter':'Bench'));
    $players[]=$p;
}
usort($players,fn($a,$b)=>[$b['starter'],$a['pos'],$a['name']] <=> [$a['starter'],$b['pos'],$b['name']]);
$names=array_column($players,'name');
$stories=$other=$mentions=[];
foreach ($news['items']??[] as $item) {

    if (isset($item['player_id']) ? in_array($item['player_id'],$team['players']) : in_array($item['player_name'],$names,true)) {
        $stories[$item['url']]=$item;
        $mentions[$item['player_name']]??=$item;
    } else $other[$item['url']]=$item;
}
?>
<small><?=h($data['year'])?> · <?=$data['off']?'Offseason':'Season'?> · <?=count($teams)?> leagues</small>
<h1><?=h($team['name'])?></h1>
<div class="actions"><?php foreach ($teams as $key=>$entry): ?>
<a class="pill <?=$id==(string)$key?'active':''?>" href="?team=<?=urlencode((string)$key)?>"><?=h($entry['name'])?></a>
<?php endforeach ?></div>
<section class="hero">
<?php if (!$data['off']): ?><div><small>Record · W–L–T</small><strong><?=h($team['record'])?></strong></div>
<div><small>Roster</small><strong><?=count($players)?></strong></div><div><small>Team stories</small><strong><?=count($stories)?></strong></div>
<?php elseif (!$team['boards']): ?>No upcoming draft published for <?=h($data['year'])?>.
<?php else: foreach ($team['boards'] as $board): ?>
<div><small><?=h($board['title'])?></small><div class="actions">
<?php if (!$board['picks']): ?>No picks held.<?php endif ?>
<?php foreach ($board['picks'] as $pick): ?><div class="pick"><b><?=h($pick['slot']?sprintf('%d.%02d',$pick['round'],$pick['slot']):'R'.$pick['round'].' · TBD')?></b><?=h($pick['from'])?></div><?php endforeach ?>
</div></div><?php endforeach; endif ?></section>
<p>Teams updated <?=gmdate('M j, H:i',$times['teams'])?> UTC · News <?=isset($times['news'])?gmdate('M j, H:i',$times['news']).' UTC':'pending'?></p>
<?php require dirname(__DIR__).'/panels.php'; ?>
<div class="grid"><section class="panel"><h2>Roster</h2>
<?php foreach ($players as $p): $story=$mentions[$p['name']]??null; ?>
<div class="row"><b><?=h($p['pos'])?></b><strong><?=h($p['name'])?></strong>
<span><?=h($p['team'])?> · <?=h($p['role'])?></span><?=h($p['status'])?>
<?php if (($p['value']['value']??0)>0): ?><span><?=h($p['value']['tier'])?> · <?=h($p['value']['value'])?><?=$p['value']['source']==='rosteraudit'?'':' est.'?></span><?php endif ?>
<?php if ($story): ?><a href="<?=h($story['url'])?>">News ↗</a><?php endif ?></div>
<?php endforeach ?></section>
<aside class="panel"><small>Last 7 days · ranked by relevance and age</small><?php foreach (['Team news'=>$stories,'Around the NFL'=>array_diff_key($other,$stories)] as $heading=>$feed): ?>
<h2><?=$heading?></h2><?php if (!$feed): ?><p>No matching stories in the last seven days.</p><?php endif ?>
<?php foreach (array_slice($feed,0,10) as $item): ?>
<a class="story" href="<?=h($item['url'])?>"><small><?=h($item['source'])?> · <?=h(storyAge($item))?></small><?=h($item['headline'])?> ↗</a>
<?php endforeach; endforeach ?></aside></div>
<?php endif; endif ?></main><footer class="site-footer">Values by <a href="https://rosteraudit.com">RosterAudit.com</a></footer></body></html>
