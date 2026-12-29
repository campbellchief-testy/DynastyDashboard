<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') exit;
require __DIR__.'/core.php';
require __DIR__.'/sleeper.php';
require __DIR__.'/news.php';

require __DIR__.'/roster.php';

function analysis(bool $values=false): string
{
    $home=config()['dir'];
    if (!$values && !directoryValues()) {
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
    $proc=proc_open([config()['analysis'],...$command],[
        ['file','/dev/null','r'],['file',"$home/analysis.log",'a'],['redirect',1]],
        $pipes,dirname(__DIR__),['DYNASTY_HOME'=>$home,'SLEEPER_USERNAME'=>config()['username'],
            'DASHBOARD_OUTPUT_PATH'=>"$home/report.html"]+getenv());
    if (!is_resource($proc) || proc_close($proc)!==0) throw new RuntimeException('See private analysis.log');
    return $values ? 'Trade values refreshed' : 'Analysis generated';
}

function runJob(int $id,string $task): bool
{
    query("UPDATE jobs SET state='running' WHERE id=?",[$id]);
    $ok=true;
    $detail=[];
    $steps=[$task];
    if ($task==='all') {
        $steps=['teams','news'];
        $last=query("SELECT updated FROM snapshots WHERE kind='directory'")->fetchColumn();
        if (!$last || $last<=time()-86400) array_unshift($steps,'players');
        if (isset(tasks()['analysis'])) $steps[]='analysis';
    }
    foreach ($steps as $step) {
        try {
            $detail[]=match ($step) {
                'players'=>updatePlayers(playerDirectory()),
                'teams'=>updateTeams(),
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
if ($task!=='worker' && !isset(tasks()[$task])) {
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
