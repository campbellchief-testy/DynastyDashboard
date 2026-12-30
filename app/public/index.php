<?php
declare(strict_types=1);
ini_set('display_errors','0');
require_once dirname(__DIR__).'/core.php';
require dirname(__DIR__).'/roster.php';
require dirname(__DIR__).'/chat.php';
if (!defined('DASHBOARD_MOUNT') && isset($_GET['theme'])) {
    header('Content-Type: text/css');
    readfile(dirname(__DIR__,2).'/web/predictions/assets/predictions.css');
    exit;
}
header("Content-Security-Policy: default-src 'self'; style-src 'self' https://fonts.googleapis.com; font-src 'self' https://fonts.gstatic.com; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
// Cover every HTML response, including the optional generated report and admin logs.
ob_start('redactKey');
require_once dirname(__DIR__).'/navigation.php';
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
$analysis=$role && isset($_GET['report']);
$reportTeam='';
if ($role && ($analysis || isset($_GET['report-body'])) && is_string($_GET['team']??null)
    && ctype_digit($_GET['team']) && isset(snapshot('teams')['teams'][$_GET['team']])) {
    $reportTeam=$_GET['team'];
    if ($analysis) $_SESSION['dashboard_team']=$reportTeam;
}
if (isset($_GET['report-body'])) {
    // Only the isolated document receives the generated HTML. Keep session
    // controls, POST forms and dashboard scripts outside its sandbox.
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox; frame-ancestors 'self'; base-uri 'none'; form-action 'none'");
    if (!$role || !is_file($report)) {
        http_response_code($role?404:403);
        exit('Analysis unavailable. Return to the dashboard.');
    }
    $html=(string)file_get_contents($report);
    // Expand the matching league before the browser follows the frame fragment.
    // Keep the generated file unchanged and the report sandbox script-free.
    if ($reportTeam!=='') {
        $target='<details class="league-details" id="league-'.$reportTeam.'"';
        if (str_contains($html,$target)) {
            $html=preg_replace('/(<details class="league-details" id="league-[0-9]+") open>/', '$1>', $html)??$html;
            $html=str_replace($target.'>', $target.' open>', $html);
        } else {
            $html=str_replace('<body>','<body><p role="status">This league is missing from the latest report. Showing all leagues.</p>',$html);
        }
    }
    echo str_replace('</head>', '<style>.site-header .brand-title,.site-header .calc-link{display:none}.site-header{border-bottom:0}.site-header .header-meta{gap:10px}</style></head>', $html);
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
        $focus=(string)($_POST['focus']??'');
        if ($focus!=='') {
            if (!in_array($focus,array_map('strval',$team['players']),true)) { http_response_code(404); exit; }
            $question='Review roster player ID '.$focus.' in this league. In under 100 words, explain his role, alternatives on this roster and a concrete decision. Use pick equivalents for value.';
            $history=[];
        }
        if (isset($_POST['clear'])) unset($_SESSION['chat'][$id]);
        elseif (!$question || strlen($question)>1200) $_SESSION['chatError']='Enter a question up to 1,200 bytes.';
        elseif (($_SESSION['lastAsk']??0)>time()-10) $_SESSION['chatError']='Wait ten seconds between questions.';
        else {
            $_SESSION['lastAsk']=time();
            try {
                $answer=ask(chatInput($team,$history,$question,directoryValues(),$focus));
                if ($focus!=='') {
                    $_SESSION['reviews'][$id][$focus]=['answer'=>$answer,'time'=>time(),'players'=>$team['players']];
                } else {
                    $history[]=['role'=>'user','content'=>$question];
                    $history[]=['role'=>'assistant','content'=>$answer];
                    $_SESSION['chat'][$id]=array_slice($history,-8);
                }
            } catch (Throwable $e) {
                $_SESSION['chatError']='No answer received. Check the API key, model and quota.';
            }
        }
        if ($focus!=='') {
            if (isset($_SESSION['chatError'])) {
                $_SESSION['reviewError']=$_SESSION['chatError'];
                unset($_SESSION['chatError']);
            }
            home('?team='.urlencode($id).'&player='.urlencode($focus).'#player-'.rawurlencode($focus));
        }
        $anchor=isset($_SESSION['chatError'])?'chat-error':(isset($_POST['clear'])?'chat':'latest-answer');
        home('?team='.urlencode($id).'&chat#'.$anchor);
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
                    home('?overview');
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
<title><?=$analysis?'Analysis':(isset($_GET['overview'])?'League overview':'Team dashboard')?> · Dynasty HQ</title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@400;600;700;800&amp;family=Inter:wght@400;500;600;700&amp;display=swap">
<link rel="stylesheet" href="<?=defined('DASHBOARD_MOUNT')?'predictions/assets/predictions.css':'?theme'?>">
<link rel="stylesheet" href="style.css?v=8">
<?php if ($chat && !$analysis): ?><script defer src="adviser.js?v=1"></script><?php endif ?>
<link rel="stylesheet" href="navigation.css?v=1">
<body<?=$analysis?' class="analysis-page"':''?>>
<?php
$active=$analysis?'Analysis':(isset($_GET['admin']) && $role==='admin'?'Admin':(isset($_GET['overview'])?'Overview':'Teams'));
if ($role && $active==='Teams') {
    $data=snapshot('teams');
    $teams=$data['teams']??[];
    $id=is_string($_GET['team']??null)?$_GET['team']:(string)array_key_first($teams);
    $team=$teams[$id]??null;
    if ($team) {
        $_SESSION['dashboard_team']=$id;
        $reportTeam=$id;
    }
}
dashboardHeader($active,analysisTeam:$reportTeam);
if ($analysis && is_file($report)): ?>
<?php $reportUrl='?report-body'.($reportTeam!==''?'&team='.$reportTeam.'#league-'.$reportTeam:''); ?>
<iframe class="analysis-report" title="League analysis report" sandbox src="<?=h($reportUrl)?>"></iframe>
</body></html>
<?php exit; endif ?>

<main class="main">
<?php if (!$role): ?>
<form class="login login-panel panel stack-form" method="post"><?=token()?><small>Private access</small><h1>Welcome back</h1>
<label>Password<input name="password" type="password" autocomplete="current-password" required autofocus></label>
<p role="alert"><?=h($error)?></p><button>Open dashboard →</button></form>
<?php elseif ($analysis): ?>
<h1>Analysis</h1><p>No report yet. Run Roster analysis in Admin to generate one.</p>
<?php elseif (isset($_GET['admin']) && $role==='admin'): ?>
<small>Administration</small><h1>Refresh data</h1>
<p>Jobs run on the next worker tick. Reload to check progress. Times in UTC.</p>
<form class="actions" method="post"><?=token()?><?php foreach (tasks() as $task=>$title): ?>
<button name="task" value="<?=h($task)?>"><?=h($title)?></button><?php endforeach ?></form>
<h2>Python agents</h2>
<p>Environment <?=empty($cfg['analysis'])?'not configured':'configured'?> · Scheduled runs <?=empty($cfg['agent_schedule'])?'off':'every four hours'?> · OpenAI key <?=chatKey()!==''?'configured':'missing'?></p>
<?php $weekly=snapshot('weekly'); ?>
<h2>Roster chat</h2>
<p><?=$chat?'Enabled · Open a team and select Roster chat.':(empty($cfg['chat'])?'Disabled · Deploy with --enable-chat.':'Unavailable · OpenAI key missing.')?></p>
<h2>Weekly predictions</h2>
<p><?=empty($weekly)?'Waiting for first sync':h($weekly['season'].' · '.$weekly['phase'].' · Week '.$weekly['week'].' · '.($weekly['lock_at']??$weekly['note']??'No active window').' · '.$weekly['pending'].' pending')?> · <?=count(predictionNews())?> players with eligible reports</p>
<h2>News sources</h2>
<p>Pause a feed to stop collecting and using its stories. Permissions are managed in private configuration.</p>
<?php $paused=snapshot('paused_sources'); $status=snapshot('news')['status']??[]; if (!$cfg['sources']): ?>No sources approved.<?php endif ?>
<?php foreach ($cfg['sources'] as $label=>$source): $s=$status[$label]??[]; ?>
<div class="row"><strong><?=h($label)?></strong><?=h($s['error']??$s['notice']??(isset($s['items'])?'Ready':'Waiting'))?> · <?=h($s['items']??0)?> entries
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
<?php elseif ($active==='Overview'): require dirname(__DIR__).'/overview.php'; ?>
<?php else:
$news=['items'=>newsForUse('Display')];
$times=query('SELECT kind,updated FROM snapshots')->fetchAll(PDO::FETCH_KEY_PAIR);
?>
<?php if (!$team): ?><h1>Team dashboard</h1><p>No team loaded. Run a team refresh or select Teams.</p>
<?php else:
$directory=directoryValues();
$review=rosterReview($id,$team);
$selected=(string)($_GET['player']??'');
$depth=[];
$ideas=shortlist($team,$directory);
$history=snapshot('pick_history')[$id]['events']??[];
$players=rosterPlayers($team,$directory);
foreach ($players as $p) $depth[$p['pos']][]=$p['name'];
usort($players,fn($a,$b)=>[$b['starter'],$a['pos'],$a['name']] <=> [$a['starter'],$b['pos'],$b['name']]);
$names=array_column($players,'name');
$stories=$other=$mentions=[];
foreach ($news['items']??[] as $item) {

    if (isset($item['player_id']) ? in_array($item['player_id'],$team['players']) : in_array($item['player_name'],$names,true)) {
        $stories[$item['url']]=$item;
        $mentions[$item['player_id']??$item['player_name']]??=$item;
    } else $other[$item['url']]=$item;
}
?>
<section class="hero team-heading">
<div><p class="eyebrow"><?=h($data['year'])?> · <?=$data['off']?'Offseason':'Season'?> · <?=h($team['rules']??($team['dynasty']?'Dynasty':'Redraft'))?> · <?=$team['format']==='sf'?'Superflex':'1QB'?></p>
<h1><?=h($team['name'])?></h1>
<?php if ($chat): ?><a class="pill" href="?team=<?=rawurlencode($id)?>&amp;chat#chat">Roster chat ↗</a><?php endif ?>
</div>
<form class="switcher" method="get"><label for="league">Switch league · <?=count($teams)?></label>
<div><select id="league" name="team"><?php foreach ($teams as $key=>$entry): ?>
<option value="<?=h($key)?>" <?=$id===(string)$key?'selected':''?>><?=h($entry['name'])?></option>
<?php endforeach ?></select><button>Go</button></div></form></section>
<?php if ($chat) require dirname(__DIR__).'/chat_panel.php'; ?>
<?php if (!$data['off']): ?>
<section class="statline">
<div><small>Record · W–L–T</small><strong><?=h($team['record'])?></strong></div>
<div><small>Roster</small><strong><?=count($players)?></strong></div>
<div><small>Starters</small><strong><?=count(array_filter($players,fn($p)=>$p['starter']))?></strong></div>
<div><small>Team stories</small><strong><?=count($stories)?></strong></div>
</section>
<?php if ($board=$team['leagueBoard']??[]): ?>
<details class="panel standings">
<summary><span><small><?=h($board['clock'])?> · Standings · <?=h($board['summary'])?></small><strong><?=h($board['next'])?></strong></span><span class="count-pill">League details</span></summary>
<p>By win percentage, then points for. Ties count as half a win. <?= $board['spots']?(int)$board['spots'].' playoff places.':''?> Sleeper sets the bracket.</p>
<div class="division-grid">
<?php foreach ($board['groups'] as $group): ?>
<div><h3><?=h($group['name'])?></h3><table><thead><tr><th>#</th><th>Team</th><th>W–L–T</th><th>PF</th><th>PA</th></tr></thead><tbody>
<?php foreach ($group['rows'] as $row): $own=$row['id']==$team['mine']; ?>
<tr class="<?=$own?'owned':''?>"><td><?=$row['rank']?></td><th scope="row"><?=h($row['name'])?><?=$own?' · You':''?></th><td><?=h($row['record'])?></td><td><?=number_format($row['pf'],2)?></td><td><?=number_format($row['pa'],2)?></td></tr>
<?php endforeach ?></tbody></table></div>
<?php endforeach ?></div>
<?php foreach (['fixtures'=>'League matchups','bracket'=>'Playoff bracket'] as $section=>$heading): if (!$board[$section]) continue; ?>
<h3><?=$heading?></h3><div class="fixture-grid">
<?php foreach ($board[$section] as $match): ?>
<article class="<?=$match['mine']?'owned':''?>"><small><?=h($match['title'])?></small><strong><?=h($match['a'])?> vs <?=h($match['b'])?></strong><?=h($match['result'])?></article>
<?php endforeach ?></div><?php endforeach ?>
</details>
<?php endif ?>
<?php endif ?>
<?php require dirname(__DIR__).'/draft.php'; ?>
<div class="grid">
<section class="panel squad"><div class="section-heading"><h2>Roster</h2><span class="count-pill"><?=count($players)?> players</span></div>
<p class="panel-copy">Select a player for their roster fit<?=$team['dynasty']?', pick value and trade options':''?>.</p>
<?php if (!empty($review['overview'])): ?>
<div class="outlook"><small><?=!empty($review['generated_at'])?'AI outlook':'Roster update'?> · <?=gmdate('M j, H:i',strtotime($review['generated_at']??$review['checked_at']))?> UTC</small>
<?php if ($review['source']==='stale_cache_after_error'): ?><p>Refresh failed. Showing an older review.</p><?php endif ?>
<?=h($review['overview'])?></div>
<?php elseif (($review['source']??'')==='changed'): ?><p>Roster changed. Refresh roster analysis for updated recommendations.</p><?php endif ?>
<?php $group=null; foreach ($players as $p):
$pid=$p['id'];
$story=$mentions[$pid]??$mentions[$p['name']]??null;
$action=$review['actions'][$pid]??null;
$personal=$_SESSION['reviews'][$id][$pid]??null;
if (($personal['players']??null)!==$team['players']) $personal=null;
if ($group!==$p['starter']): $group=$p['starter']; ?>
<div class="category"><small><?=$group?'Starters':'Reserves'?></small><?php if ($team['dynasty']): ?><small>Pick equivalent</small><?php endif ?></div>
<?php endif ?>
<details class="athlete" id="player-<?=h($pid)?>" <?=$selected===$pid?'open':''?>>
<summary>
<span class="position-tag pos-<?=h($p['pos'])?>"><?=h($p['pos'])?></span>
<span class="athlete-name"><strong><?=h($p['name'])?></strong><span><?=h(implode(' · ',array_filter([$p['team'],$p['role'],$p['status']])))?></span></span>
<?php if ($action): ?><span class="signal <?=h($action['trend'])?>"><?=h($action['trend'])?></span><?php elseif ($story): ?><span class="signal">News</span><?php endif ?>
<?php if ($team['dynasty']): ?><span class="round"><?=h(priceLabel($p['value']))?></span><?php endif ?>
</summary>
<div class="scout">
<small><?=h($team['name'])?> · <?=h($p['role'])?></small>
<?php if ($action): ?><h3><?=h($action['recommendation'])?></h3>
<p><?=h($action['summary'])?></p>
<small>AI review · <?=h($action['confidence'])?> confidence · <?=gmdate('M j, H:i',strtotime($review['generated_at']??$review['checked_at']))?> UTC</small>
<?php elseif (!$personal): ?><p><?=match($review['source']??'') {
    'model','cache','quiet'=>'No individual action flagged in the latest roster review.',
    'error_fallback','stale_cache_after_error'=>'The latest AI review was unavailable.',
    default=>'No current review. Run Roster analysis in Admin to update this team.',
}?></p><?php endif ?>
<?php if ($personal): ?><small>Personal review · <?=gmdate('M j, H:i',$personal['time'])?> UTC</small><div class="adviser-copy"><?=adviserHtml($personal['answer'])?></div><?php endif ?>
<?php if ($selected===$pid && isset($_SESSION['reviewError'])): ?><p role="alert"><?=h($_SESSION['reviewError'])?></p><?php unset($_SESSION['reviewError']); endif ?>
<p><b><?=h($p['pos'])?> depth</b> · <?=h(implode(', ',array_diff($depth[$p['pos']],[$p['name']])) ?: 'No other player at this position')?></p>
<?php if (isset($review['contracts'][$pid])): ?><p><?=h($review['contracts'][$pid])?> · Over The Cap</p><?php endif ?>
<?php if ($story): ?><a class="story" href="<?=h($story['url'])?>"><?=h($story['headline'])?> ↗</a><?php endif ?>
<div class="actions">
<?php if ($team['dynasty'] && defined('DASHBOARD_MOUNT') && isset($directory[$pid])): ?>
<a class="pill" href="<?=h(tradeLink($pid,$team['format'],$id))?>">Explore trade ↗</a><?php endif ?>
<?php if ($chat): ?><form method="post" data-adviser="Reviewing this player"><?=token()?><input type="hidden" name="team" value="<?=h($id)?>">
<button name="focus" value="<?=h($pid)?>"><?=$personal?'Refresh':'Get'?> AI review</button></form><?php endif ?>
</div>
<?php if ($chat): ?><p class="fine">AI reviews send this roster and approved news to OpenAI. API charges apply.</p><?php endif ?>
</div></details>
<?php endforeach ?>
<p class="fine">Teams updated <?=gmdate('M j, H:i',$times['teams'])?> UTC · News <?=isset($times['news'])?gmdate('M j, H:i',$times['news']).' UTC':'pending'?></p>
</section>
<aside><?php require dirname(__DIR__).'/panels.php'; ?><section class="panel"><small>Last 7 days · ranked by relevance and age</small><?php foreach (['Team news'=>$stories,'Around the NFL'=>array_diff_key($other,$stories)] as $heading=>$feed): ?>
<h2><?=$heading?></h2><?php if (!$feed): ?><p>No matching stories in the last seven days.</p><?php endif ?>
<?php foreach (array_slice($feed,0,10) as $item): ?>
<a class="story" href="<?=h($item['url'])?>"><small><?=h($item['source'])?> · <?=h(storyAge($item))?></small><?=h($item['headline'])?> ↗</a>
<?php endforeach; endforeach ?></section></aside></div>
<?php endif; endif ?></main><footer class="site-footer">Values by <a href="https://rosteraudit.com">RosterAudit.com</a></footer></body></html>
