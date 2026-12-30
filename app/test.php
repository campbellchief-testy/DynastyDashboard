<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') exit;
if (($argv[1]??'')==='mock') {
    while ($line=fgets(STDIN)) {
        $msg=json_decode($line,true);
        if (!isset($msg['id'])) continue;
        $item=['headline'=>'Test Player&#39;s return to practice','url'=>'https://news.example/test','published_at'=>gmdate('c')];
        $result=$msg['id']===1 ? ['protocolVersion'=>'2025-06-18'] : ['structuredContent'=>['items'=>[
            $item,$item,['url'=>'https://evil.example/']+$item,['published_at'=>'2020-01-01']+$item,
        ]]];
        echo json_encode(['jsonrpc'=>'2.0','id'=>$msg['id'],'result'=>$result])."\n";
    }
    exit;
}
require __DIR__.'/core.php';
require __DIR__.'/sleeper.php';
require __DIR__.'/roster.php';
require __DIR__.'/news.php';
require __DIR__.'/chat.php';

function check(bool $ok,string $label): void
{
    if (!$ok) throw new RuntimeException($label);
    echo "PASS $label\n";
}
$dir=sys_get_temp_dir().'/dynasty-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
putenv("DYNASTY_HOME=$dir");
file_put_contents("$dir/config.json",json_encode(['username'=>'demo','chat'=>true,
    'admin'=>password_hash('admin-test',PASSWORD_DEFAULT),'viewer'=>password_hash('viewer-test',PASSWORD_DEFAULT),
    'sources'=>['Offline'=>['type'=>'mcp','command'=>['relative'],'hosts'=>['news.example']],'Mock'=>['ai_allowed'=>true,'chat_allowed'=>true,'predictions_allowed'=>true,'kind'=>'team','type'=>'mcp','command'=>[PHP_BINARY,__FILE__,'mock'],'hosts'=>['news.example'],'tool'=>'nfl']]]));
$year=(int)gmdate('Y');
$phase='regular';
$trades=[['season'=>$year,'round'=>1,'roster_id'=>1,'owner_id'=>2],['season'=>$year,'round'=>2,'roster_id'=>2,'owner_id'=>1]];
$get=function($route) use (&$phase,&$trades,$year) {
    return match ($route) {
        'user/demo'=>['user_id'=>'101'],
        'state/nfl'=>['season'=>$year,'season_type'=>$phase],
        "user/101/leagues/nfl/$year"=>[['league_id'=>'77','settings'=>['type'=>2],'name'=>'North <League>','roster_positions'=>['QB','WR','SUPER_FLEX']]],
        'user/101/leagues/nfl/'.($year-1)=>[],
        'league/77/rosters'=>[['roster_id'=>1,'owner_id'=>'101','settings'=>['wins'=>9,'losses'=>4],'players'=>[1,2,3,4,5],'starters'=>[1,2],'taxi'=>[5]],
            ['roster_id'=>2,'owner_id'=>'102','players'=>[6]]],
        'league/77/users'=>[['user_id'=>'102','display_name'=>'Manager','metadata'=>['team_name'=>'North & South']]],
        'league/77/traded_picks'=>$trades,
        'league/77/drafts'=>[['season'=>$year,'status'=>'pre_draft','type'=>'snake','settings'=>['teams'=>2,'rounds'=>2],
            'slot_to_roster_id'=>[1=>1,2=>2]]],
    };
};
updateTeams($get);
$team=snapshot('teams')['teams'][77];
check($team['record']==='9–4–0' && !$team['boards'] && count($team['moves'])===2,'season record and moves');
$phase='off';
updateTeams($get);
$team=snapshot('teams')['teams'][77];
check(array_column($team['boards'][0]['picks'],'slot')===[1,2] && count(snapshot('pick_history')[77]['events'])===2,'snake reversal and ownership');
$trades=[];
updateTeams($get);
check(count(snapshot('pick_history')[77]['events'])===4,'movement history survives refresh');
$players=$directory=[];
foreach ([1,2,3,4,5,6] as $id) {
    $name=$id===1?'Test Player':"Player $id";
    $players[$id]=['full_name'=>$name,'position'=>$id===6?'RB':'WR','team'=>'BAL'];
    $directory[$id]=['name'=>$name,'position'=>$players[$id]['position'],'values'=>['sf'=>[
        'value'=>$id===3?1:100,'tier'=>$id===3?'Waiver':'Mid 1st','source'=>'rosteraudit']]];
}
updatePlayers($players);
$ideas=shortlist($team,$directory);
check($ideas['target']['team_name']==='North & South' && $ideas['target']['roster']===2,'offseason target uses the league team name');
$inSeason=array_replace($team,['teamNames'=>[], 'leagueBoard'=>['groups'=>[['rows'=>[['id'=>2,'name'=>'Western Stars']]]]]]);
check(shortlist($inSeason,$directory)['target']['team_name']==='Western Stars','target matches standings for this league');
check(leagueRosterNames([['roster_id'=>2,'owner_id'=>'102']],[['user_id'=>'102','display_name'=>'Manager']])[2]==='Manager'
    && rosterLabel([],2)==='Roster #2','manager and unnamed roster fallbacks');
check(array_column($ideas,'id')===['3','4','6'],'drop, shop and opponent target with taxi and starters protected');
$summary=updateNews();
check(str_contains($summary,'1/2 sources ready') && str_contains($summary,'Offline') &&
    !snapshot('news')['status']['Offline']['ok'],'one failed feed gives a warning and keeps the other sources');
saveSnapshot('paused_sources',['Mock'=>true]);
try { updateNews(); $failed=false; } catch (RuntimeException $e) { $failed=str_contains($e->getMessage(),'0/1 sources ready'); }
check($failed,'all feeds failing still fails the job');
saveSnapshot('paused_sources',[]);
updateNews();
check(count(snapshot('news')['items'])===1 && snapshot('news')['items'][0]['player_name']==='Test Player','MCP, host filtering, recency, deduplication and player matching');
$original=snapshot('news');
$story=$original['items'][0];
check($story['headline']==="Test Player's return to practice",'feed entities decoded before storage');
$cached=$story;
$cached['headline']='One day later, John Harbaugh denied cutting Cam Skattebo&#39;s carries over sideline incident';
saveSnapshot('news',['items'=>[$cached]]);
foreach (['Display','Chat','Roster AI','Predictions'] as $use) {
    $clean=newsForUse($use)[0];
    check(str_contains($clean['headline'],"Skattebo's carries") && $clean['url']===$cached['url'],"cached apostrophe and unchanged link for $use");
}
saveSnapshot('news',$original);
check(newsText('D&amp;#39;Andre &amp; &lt;b&gt;Co&lt;/b&gt;')==="D'Andre & Co" &&
    nameKey("D’Andre Swift’s carries")==='dandre swift carries','nested entities, markup and possessive names');
check($story['player_id']==='1' && count(predictionNews()[1])===1,'direct player ID match for predictions');
check(!sourceAllows([], 'Chat') && !sourceAllows(['ai_allowed'=>true], 'Predictions') &&
    !sourceAllows(['ai_allowed'=>true,'predictions_allowed'=>true,'kind'=>'rumour'],'Predictions'),'separate model permissions');
$now=time();
$older=['published_at'=>gmdate('c',$now-48*3600)]+$story;
check(abs(storyWeight($older,[],$now)/storyWeight(['published_at'=>gmdate('c',$now)]+$story,[],$now)-0.5)<0.001,'48-hour half-life');
$aged=[['published_at'=>gmdate('c',$now-8*86400)]+$story,
    ['published_at'=>gmdate('c',$now-4*86400)]+$story,$older,$story];
saveSnapshot('news',['items'=>$aged]);
check(count(newsForUse('Display'))===3 && newsForUse('Display')[0]===$story && count(newsForUse('Predictions'))===2 &&
    count(predictionNews()[1])===1,'age ordering, expiry, prediction window and duplicates');
saveSnapshot('paused_sources',['Mock'=>true]);
check(!predictionNews() && !newsForUse('Chat') && !newsForUse('Roster AI'),'pause applies before next refresh');
saveSnapshot('paused_sources',[]);
saveSnapshot('news',$original);
check(eventType('Test Player could start')==='speculation','speculation excluded');
check(articleTime('https://www.espn.com/espn/rss/nfl/news','Tue, 29 Dec 2026 16:00:00 EST',strtotime('2026-12-29 17:00 UTC'))===strtotime('2026-12-29 16:00 UTC'),'ESPN timestamp correction');
$source=json_decode(file_get_contents(__DIR__.'/feeds.json'),true)['ESPN'];
$attempts=[];
$fetch=function ($url,$headers,?array &$validators=null) use (&$attempts) {
    $attempts[]=[$url,$headers];
    if (count($attempts)===1) throw new RuntimeException('HTTP 503');
    return [['headline'=>'Recovered']];
};
$validators=['etag'=>'old'];
$notice=null;
$raw=fetchNewsFeed($source,$validators,$validators,$notice,$fetch);
check($raw[0]['headline']==='Recovered' && $validators===null &&
    $attempts[1]===['https://www.espn.co.uk/espn/rss/nfl/news',[]],'ESPN alternate feed uses no primary validators');
$xml='<rss version="2.0"><channel><item><title>Practice report</title></item></channel></rss>';
$encoded=str_replace('Practice report','<![CDATA[Cam Skattebo&#39;s workload &amp; role]]>',$xml);
check(newsText(parseRssBody($encoded,200)[0]['headline'])==="Cam Skattebo's workload & role",'RSS CDATA entities');
check(parseRssBody($xml,202)[0]['headline']==='Practice report','HTTP 202 with RSS is parsed');
foreach (['','<html>Unavailable</html>','<rss><channel/></rss>'] as $body) {
    try { parseRssBody($body,202); $rejected=false; }
    catch (RuntimeException $e) { $rejected=str_contains($e->getMessage(),'HTTP 202'); }
    check($rejected,'HTTP 202 without RSS entries rejected');
}
try {
    fetchNewsFeed($source,[],$validators,$notice,fn($url)=>parseRssBody(
        str_contains($url,'.co.uk') ? '<html>Unavailable</html>' : '',202));
    $both=false;
} catch (RuntimeException $e) {
    $both=str_contains($e->getMessage(),'US HTTP 202 (empty body)') &&
        str_contains($e->getMessage(),'UK HTTP 202 (not RSS') && !str_contains($e->getMessage(),'Unavailable');
}
check($both && $notice===null,'both ESPN failures visible without response content');
$source['hosts']=['www.espn.com'];
$attempts=[];
try { fetchNewsFeed($source,[],$validators,$notice,$fetch); } catch (RuntimeException $e) {}
check(count($attempts)===1,'explicit ESPN host restriction prevents alternate requests');
$chart=[['label'=>'Mid 1st','min_value'=>2675],['label'=>'Late 4th','min_value'=>138]];
check(roundTier(2675,$chart)==='Mid 1st' && roundTier(19,$chart)==='Waiver / Deep Stash' &&
    priceLabel(['tier'=>'7','value'=>19])==='Unpriced','pick floors and legacy raw tier suppression');
check(tradeLink('829','1qb','77')==='trade_calculator.php?player=829&format=1qb&team=77','preselect player and league format');
putenv("DASHBOARD_DATA_DIR=$dir");
mkdir("$dir/league_snapshots");
$fixture=['league'=>['id'=>'77','season'=>$team['season']],
    'roster'=>array_map(fn($pid)=>['id'=>(string)$pid],$team['players']),
    'review'=>['username'=>'demo','actions'=>['1'=>['summary'=>'Start']]]];
file_put_contents("$dir/league_snapshots/77.json",json_encode($fixture));
check(rosterReview('77',$team)['actions']['1']['summary']==='Start' &&
    !rosterReview('78',$team) && !rosterReview('77',['season'=>2001]+$team) &&
    rosterReview('77',['players'=>[2,3,4,5,6]]+$team)['source']==='changed','reviews stay with their league, season and roster');
unlink("$dir/league_snapshots/77.json");
rmdir("$dir/league_snapshots");
putenv('OPENAI_API_KEY=sk-test-only-sentinel');
$payload=chatInput($team,[],'What changed?',$directory);
$data=json_decode(substr($payload['input'][0]['content'],11),true);
check($data['roster'][0]['id']==='1' && $data['roster'][0]['price']==='Mid 1st','AI player identity and pick labels');
check(count($data['roster'])===5 && count($data['news'])===1 && !$payload['store'] && !isset($data['rosters']),'chat scope');
check(!str_contains(json_encode($payload),chatKey()) && redactKey('test '.chatKey())==='test [redacted]','secret absent from chat body and filtered from output');
check(chatAnswer(['output'=>[['type'=>'reasoning'],['content'=>[['type'=>'output_text','text'=>'Hold']]]]])==='Hold','chat response');
if (($argv[1]??'')==='keep') echo "$dir\n";
else {
    foreach (glob("$dir/*") as $file) unlink($file);
    rmdir($dir);
}

$formatted=adviserHtml("**QB stability**\n\n### Next season\n- **Bo Nix**\n- Maye & Hurts\n\n1. Hold\n2. Shop\n\n**Bottom line** &#x20;");
check($formatted==='<p><strong>QB stability</strong></p><h3>Next season</h3><ul><li><strong>Bo Nix</strong></li><li>Maye &amp; Hurts</li></ul><ol><li>Hold</li><li>Shop</li></ol><p><strong>Bottom line</strong></p>','adviser headings, bold, lists and spacing');
check(adviserHtml('**<script>alert(1)</script>**')==='<p><strong>&lt;script&gt;alert(1)&lt;/script&gt;</strong></p>','adviser text cannot insert HTML');
