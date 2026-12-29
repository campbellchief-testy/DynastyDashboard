<?php
declare(strict_types=1);

// Only the subscription user runs pip. Keep provider keys out of the build.
function prepareAgents(string $source, string $home, object $settings, array $flags): void
{
    if (in_array('--skip-python',$flags,true)) return;
    $previous=$settings->analysis ?? '';
    $force=in_array('--rebuild-python',$flags,true);
    if ($previous && !str_starts_with($previous,"$home/python/") && !$force) {
        if (!is_executable($previous)) throw new RuntimeException('Custom interpreter missing. Use --rebuild-python for a managed environment.');
        echo "Keeping custom analysis interpreter. Use --rebuild-python to switch to managed Python.\n";
        return;
    }
    $env=['HOME'=>$home,'PATH'=>'/usr/local/bin:/usr/bin:/bin','PYTHONDONTWRITEBYTECODE'=>'1'];
    $override=getenv('DASHBOARD_PYTHON');
    $candidates=$override ? [$override] : ['python3.12','python3.11','python3.13','python3'];
    $python=null;
    foreach ($candidates as $candidate) {
        $probe=proc_open([$candidate,'-I','-c','import sys, venv, ensurepip, sqlite3, ssl; sys.exit(sys.version_info < (3,11))'],
            [['file','/dev/null','r'],['file','/dev/null','w'],['file','/dev/null','w']],$pipes,$source,$env);
        if ($probe && proc_close($probe)===0) {
            $python=$candidate;
            break;
        }
    }
    if (!$python) throw new RuntimeException('Need Python 3.11+ with venv, ensurepip, SQLite and SSL. Install python3-venv for your interpreter or set DASHBOARD_PYTHON to its absolute path. Use --skip-python for a PHP-only deploy.');

    $data="$home/agent-data";
    ensureDir($data);
    if (empty($settings->agent_data)) {
        // Preserve the original market documents, including deadlines, on first setup.
        $files=['player_directory.json','trade_values.json','player_cache.json','player_store.json',
            'league_context_cache.json','league_analysis_cache.json','weekly_player_analysis.json'];
        foreach (glob("$source/prediction_markets/*/week_*/*.json") ?: [] as $path) {
            $relative=substr($path,strlen($source)+1);
            if (preg_match('~^prediction_markets/[0-9]{4}/week_[0-9]+/[a-zA-Z0-9_-]+\.json$~D',$relative)) $files[]=$relative;
        }
        foreach ($files as $file) {
            if (!is_file("$source/$file") || is_file("$data/$file")) continue;
            $dir=$data;
            foreach (explode('/',dirname($file)) as $part) {
                if ($part!=='.') ensureDir($dir.='/'.$part);
            }
            $json=file_get_contents("$source/$file");
            if ($json===false) throw new RuntimeException("Cannot migrate $file");
            writeDeploymentFile("$data/$file",$json,0600);
            touch("$data/$file",filemtime("$source/$file"));
        }
    }
    echo "Checking Python dependencies with $python ...\n";
    $proc=proc_open([$python,'-I',"$source/scripts/setup_agents.py",$home,$previous,$force?'rebuild':'reuse'],
        [['file','/dev/null','r'],['pipe','w'],STDERR],$pipes,$source,$env);
    if (!$proc) throw new RuntimeException('Cannot launch Python setup.');
    $output=stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($proc)!==0) throw new RuntimeException('Agent setup failed. Existing interpreter and public release retained.');
    $interpreter=json_decode($output,true,8,JSON_THROW_ON_ERROR)['python']??'';
    if (!str_starts_with($interpreter,"$home/python/") || !is_executable($interpreter)) {
        throw new RuntimeException('Python setup returned an invalid interpreter.');
    }
    $settings->analysis=$interpreter;
    $settings->agent_data=$data;
    echo "Python agents ready: $interpreter\n";
}
