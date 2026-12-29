<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') exit;
umask(0077);
require __DIR__.'/core.php';
require __DIR__.'/credentials.php';
require __DIR__.'/sleeper.php';
require __DIR__.'/news.php';

require __DIR__.'/roster.php';

if (!empty(config()['agent_data'])) {
    putenv('DASHBOARD_DATA_DIR='.config()['agent_data']);
    putenv('DASHBOARD_AUTH_DIR='.dirname(__DIR__));
    putenv('PYTHONDONTWRITEBYTECODE=1');
}

function analysis(bool $values=false): string
{
    $home=config()['dir'];
    $file=(getenv('DASHBOARD_DATA_DIR') ?: dirname(__DIR__)).'/player_directory.json';
    if (!$values && (!is_file($file) || filemtime($file)<time()-7*86400)) {
        try { analysis(true); }
        catch (Throwable $e) { error_log('Trade values unavailable, continuing without a shortlist'); }
    }
    $directory=directoryValues();
    $plans=[];
    foreach (snapshot('teams')['teams']??[] as $id=>$team) {
        $plans[$id]=shortlist($team,$directory);
    }
    if (file_put_contents("$home/plans.json",json_encode((object)$plans,JSON_THROW_ON_ERROR))===false) {
        throw new RuntimeException('Cannot save shortlist');
    }
    $command=$values ? ['-m','dynasty_dashboard.refresh_values'] : ['-m','dynasty_dashboard'];
    $started=time();
    $proc=proc_open([config()['analysis'],...$command],[
        ['file','/dev/null','r'],['file',"$home/analysis.log",'a'],['redirect',1]],
        $pipes,dirname(__DIR__),['DYNASTY_HOME'=>$home,'PREDICTIONS_PHP_BINARY'=>PHP_BINARY,'SLEEPER_USERNAME'=>config()['username'],
            'DASHBOARD_OUTPUT_PATH'=>"$home/report.html"]+agentEnvironment(!$values));
    if (!is_resource($proc) || proc_close($proc)!==0) {
        throw new RuntimeException('See private analysis.log');
    }
    if ($values) return 'Trade values refreshed';
    $health=readAgentData('health.json');
    if (strtotime($health['last_run_at']??'')<$started) return 'Report saved. AI status unknown.';
    $warning=$health['steps']['reasoning']['review_warning']??null;
    if ($warning) throw new RuntimeException('Report saved. '.$warning);
    return 'Analysis generated';
}

function weeklyPredictions(): string
{
    $config=config();
    $period=$config['predictions']??[];
    $season=(string)($period['season']??'');
    $week=(int)($period['week']??0);
    $lock=$period['lock_at']??'';
    if (!isset(tasks()['predictions']) || !preg_match('/^\d{4}$/',$season) || $week<1 || $week>22 ||
        !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(Z|[+-]\d{2}:\d{2})$/',$lock) || strtotime($lock)<=time()) {
        throw new RuntimeException('Prediction period missing, invalid or closed');
    }
    $home=$config['dir'];
    $command=[$config['analysis'],'-m','dynasty_dashboard.predictions_generate_markets',
        '--username',$config['username'],'--season',$season,'--week',(string)$week,'--all-leagues'];
    $proc=proc_open($command,[['file','/dev/null','r'],['file',"$home/predictions.log",'a'],['redirect',1]],
        $pipes,dirname(__DIR__),['DYNASTY_HOME'=>$home,'PREDICTIONS_PHP_BINARY'=>PHP_BINARY]+agentEnvironment(true));
    if (!is_resource($proc) || proc_close($proc)!==0) throw new RuntimeException('Check private predictions.log');
    return "Published $season week $week";
}

function runJob(int $id,string $task): bool
{
    query("UPDATE jobs SET state='running' WHERE id=?",[$id]);
    $ok=true;
    $detail=[];
    $steps=[$task];
    if ($task==='scheduled') {
        $steps=['analysis'];
        if (isset(tasks()['predictions']) && strtotime(config()['predictions']['lock_at']??'')>time()) $steps[]='predictions';
    }
    if ($task==='all') {
        $steps=['teams','news'];
        $last=query("SELECT updated FROM snapshots WHERE kind='directory'")->fetchColumn();
        if (!$last || $last<=time()-86400) array_unshift($steps,'players');
        if (isset(tasks()['analysis'])) {
            $steps[]=chatKey()!=='' || getenv('ANTHROPIC_API_KEY') || getenv('DASHBOARD_KEY') ? 'analysis' : 'values';
        }
        if (isset(tasks()['predictions']) && strtotime(config()['predictions']['lock_at']??'')>time()) $steps[]='predictions';
    }
    foreach ($steps as $step) {
        try {
            $detail[]=match ($step) {
                'players'=>updatePlayers(playerDirectory()),
                'teams'=>updateTeams(),
                'predictions'=>weeklyPredictions(),
                'news'=>updateNews(),
                'values','analysis'=>isset(tasks()['analysis']) ? analysis($step==='values') : throw new RuntimeException('Analysis disabled'),
            };
        } catch (Throwable $e) {
            if (db()->inTransaction()) db()->rollBack();
            $detail[]=$step.' failed: '.$e->getMessage();
            $ok=false;
        }
    }
    $message=implode(' · ',$detail);
    query('UPDATE jobs SET state=?,detail=? WHERE id=?',[$ok?'done':'error',$message,$id]);
    echo "$task: $message\n";
    return $ok;
}

$task=$argv[1]??'';
if ($task==='scheduled' && (empty(config()['agent_schedule']) || empty(config()['analysis']))) exit(0);
if (!in_array($task,['worker','scheduled'],true) && !isset(tasks()[$task])) {
    fwrite(STDERR,"Usage: php app/run.php worker|".implode('|',array_keys(tasks()))."\n");
    exit(2);
}
$lock=fopen(config()['dir'].'/worker.lock','c');
if (!flock($lock,LOCK_EX|LOCK_NB)) exit(75);
db()->exec("UPDATE jobs SET state='error',detail='Interrupted' WHERE state='running'");
$ok=true;
if ($task==='worker') {
    foreach (query("SELECT * FROM jobs WHERE state='queued' ORDER BY id")->fetchAll() as $job) {
        if (!runJob($job['id'],$job['task'])) $ok=false;
    }
} else {
    query("INSERT INTO jobs(task,state,created) VALUES(?,'running',?)",[$task,time()]);
    $ok=runJob((int)db()->lastInsertId(),$task);
}
exit($ok?0:1);
