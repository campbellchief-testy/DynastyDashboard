<?php
declare(strict_types=1);

// Run from the Plesk checkout as the subscription user.
if (PHP_SAPI !== 'cli') exit;
umask(0077);
require __DIR__.'/deployment_settings.php';
require __DIR__.'/agent_setup.php';

function ensureDir(string $path, int $mode=0700): void
{
    if (is_link($path)) throw new RuntimeException("Refusing symlink: $path");
    if (!is_dir($path) && (!mkdir($path, $mode) || !chmod($path, $mode))) {
        throw new RuntimeException("Could not create $path");
    }
}

function initialiseConfig(string $source, string $path): void
{
    if (is_file($path)) return;
    if (!stream_isatty(STDIN)) throw new RuntimeException("Run the first deploy interactively or create $path from app/config.example.json");
    $config=json_decode(file_get_contents("$source/app/config.example.json"),true,32,JSON_THROW_ON_ERROR);
    fwrite(STDERR,'Sleeper username: ');
    $config['username']=trim((string)fgets(STDIN));
    $config['rss_catalog']=false;
    fwrite(STDERR,'Enable the 38 RSS feeds for private display? [y/N] ');
    $config['rss_catalog']=strtolower(trim((string)fgets(STDIN)))==='y';
    if (!function_exists('exec')) throw new RuntimeException('Set up config.json manually. Cannot hide terminal input.');
    exec('stty -echo',$output,$status);
    if ($status!==0) throw new RuntimeException('Cannot hide password input');
    try {
        fwrite(STDERR,'New dashboard admin password: ');
        $password=rtrim((string)fgets(STDIN),"\r\n");
        fwrite(STDERR,"\nConfirm password: ");
        $confirm=rtrim((string)fgets(STDIN),"\r\n");
    } finally {
        exec('stty echo');
        fwrite(STDERR,"\n");
    }
    if (!$config['username'] || $password==='' || $password!==$confirm) {
        throw new RuntimeException('Missing username or passwords did not match.');
    }
    $config['admin']=password_hash($password,PASSWORD_DEFAULT);
    $json=json_encode($config,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
    if (file_put_contents("$path.tmp",$json)!==strlen($json) || !rename("$path.tmp",$path)) {
        throw new RuntimeException('Could not save private configuration.');
    }
}

function checkFileSyntax(string $file): void
{
    $process=proc_open([PHP_BINARY,'-l',$file],[1=>['file','/dev/null','w']],$pipes);
    if (!$process || proc_close($process)!==0) throw new RuntimeException("PHP lint failed for $file");
}

// Plesk can run the FPM pool and own httpdocs under different accounts.
// Never use the public directory's owner to choose who receives private data.
function subscriptionUid(string $user): int
{
    if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_.-]*$/D',$user)) {
        throw new RuntimeException('Set DASHBOARD_FPM_USER to the verified PHP-FPM pool username.');
    }
    $process=proc_open(['/usr/bin/id','-u',$user],[1=>['pipe','w']],$pipes);
    if (!$process) throw new RuntimeException('Cannot resolve the PHP-FPM account.');
    $uid=trim(stream_get_contents($pipes[1]));
    fclose($pipes[1]);
    if (proc_close($process)!==0 || !ctype_digit($uid) || (int)$uid===0) {
        throw new RuntimeException('A valid non-root PHP-FPM account is required.');
    }
    return (int)$uid;
}

function runAsSubscriptionUser(string $root, array $flags): void
{
    if (PHP_OS_FAMILY!=='Linux' || dirname($root)!=='/var/www/vhosts') return;
    $procUid=function_exists('posix_geteuid') ? posix_geteuid() : fileowner('/proc/self');
    if ($procUid===false) throw new RuntimeException('Cannot determine deployment UID.');
    $user=getenv('DASHBOARD_FPM_USER') ?: '';
    if ($procUid!==0 && $user==='') {
        echo "Non-root deployment. Run as root with DASHBOARD_FPM_USER to install system cron.\n";
        return;
    }
    $uid=subscriptionUid($user);
    if ($procUid===$uid) return;
    if ($procUid!==0) throw new RuntimeException("Run deployment as $user.");
    $runuser='/usr/sbin/runuser';
    if (!is_executable($runuser)) throw new RuntimeException("Run deployment as $user.");
    $home="$root/private/dynasty-dashboard";
    if (is_link("$root/private") || is_link($home)) throw new RuntimeException('Refusing symlinked private directories.');
    if (!is_dir($home)) {
        ensureDir("$root/private",0755);
        ensureDir($home);
    }
    // Only the app's own private data and managed launcher directory can
    // need ownership repair. Never recursively change the entire vhost.
    $owner=fileowner($home);
    if ($owner!==$uid) {
        if ($owner!==0 && $owner!==fileowner("$root/httpdocs")) {
            throw new RuntimeException('Unexpected dashboard owner. Verify ownership before migrating.');
        }
        $repair=proc_open(['/usr/bin/chown','-hR','--from='.$owner,(string)$uid,'--',$home],[],$pipes);
        if (!$repair || proc_close($repair)!==0) throw new RuntimeException('Private ownership repair failed.');
    }
    $target="$root/httpdocs/dashboard";
    if (is_dir($target) && is_file("$target/.dynasty-release") && fileowner($target)!==$uid && !lchown($target,$uid)) {
        throw new RuntimeException('Cannot transfer managed dashboard folder.');
    }
    $cmd=[$runuser,'-u',$user,'--',PHP_BINARY,__FILE__];
    foreach (['--adopt','--set-openai-key','--enable-chat','--skip-python','--rebuild-python','--enable-agents','--disable-agents'] as $flag) {
        if (in_array($flag,$flags,true)) $cmd[]=$flag;
    }
    $cron=!in_array('--skip-cron',$flags,true);
    if ($cron) dashboardSchedule($root,$user,PHP_BINARY);
    echo "Deploying as $user using ".PHP_BINARY."\n";
    $child=proc_open($cmd,[STDIN,STDOUT,STDERR],$pipes,dirname(__DIR__),['PATH'=>'/usr/bin:/bin','DASHBOARD_FPM_USER'=>$user,'DASHBOARD_PYTHON'=>getenv('DASHBOARD_PYTHON') ?: '']);
    if (!$child) throw new RuntimeException('Could not switch to the subscription user.');
    if (proc_close($child)!==0) exit(1);
    if ($cron) {
        try {
            installDashboardSchedule('/etc/cron.d',$root,$user,PHP_BINARY,in_array('--adopt-cron',$flags,true));
        } catch (Throwable $e) {
            fwrite(STDERR,"Site deployed, cron update failed: ".$e->getMessage()."\n");
            exit(1);
        }
    }
    exit(0);
}

function deploySite(array $flags): void
{
    if (PHP_VERSION_ID<80200) throw new RuntimeException('Use PHP 8.2 or newer');
    foreach (['pdo_sqlite','curl','simplexml'] as $extension) {
        if (!extension_loaded($extension)) throw new RuntimeException("Missing extension: $extension");
    }
    $source=dirname(__DIR__);
    $root=dirname($source);
    $web="$root/httpdocs";
    $target="$web/dashboard";
    $home="$root/private/dynasty-dashboard";
    if (basename($source)!=='dashboard' || !is_dir($web) || is_link($web) || is_link($target)) {
        throw new RuntimeException('Expected sibling dashboard and httpdocs directories. Symlinked destinations are refused.');
    }
    runAsSubscriptionUser($root,$flags);
    $adopt=in_array('--adopt',$flags,true);
    ensureDir("$root/private");
    ensureDir($home);
    if (!chmod($home,0700)) throw new RuntimeException('Cannot secure private directory');
    $lock=fopen("$home/deploy.lock",'c');
    if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) throw new RuntimeException('Another deploy is running');
    if (is_dir($target) && count(scandir($target))>2 && !is_file("$target/.dynasty-release") && !$adopt) {
        throw new RuntimeException("Existing unmanaged site at $target. Review it and use --adopt to archive it privately before replacing it.");
    }
    foreach (['config.json','dashboard.sqlite','dashboard.sqlite-wal','dashboard.sqlite-shm'] as $file) {
        if (is_link("$home/$file")) throw new RuntimeException("Refusing symlink: $home/$file");
    }
    if (is_file("$source/app/private/dashboard.sqlite") && !is_file("$home/dashboard.sqlite")) {
        throw new RuntimeException("Move the existing dashboard database with SQLite backup to $home/dashboard.sqlite before deploying.");
    }
    initialiseConfig($source,"$home/config.json");
    if (!chmod("$home/config.json",0600)) throw new RuntimeException('Cannot secure config.json');
    putenv("DYNASTY_HOME=$home");
    require_once "$source/app/core.php";
    $cfg=config();
    if (empty($cfg['username']) || !password_get_info($cfg['admin']??'')['algo']) {
        throw new RuntimeException("Set a Sleeper username and an admin password hash in $home/config.json");
    }

    require_once "$source/app/credentials.php";
    if (in_array('--set-openai-key',$flags,true)) promptOpenAiKey($home);
    $settings=json_decode(file_get_contents("$home/config.json"),false,32,JSON_THROW_ON_ERROR);
    $originalSettings=json_encode($settings,JSON_THROW_ON_ERROR);
    // Migrate the previous default only. Keep explicitly selected alternatives.
    if (($settings->chat_model??null)==='gpt-5-mini') $settings->chat_model='gpt-5.4-mini';
    if (($settings->agent_model??null)==='gpt-5-mini') $settings->agent_model='gpt-5.4-mini';
    if (in_array('--enable-chat',$flags,true)) {
        if (chatKey()==='') throw new RuntimeException('Set the private key with --set-openai-key before enabling chat.');
        $settings->chat=true;
        echo "Roster chat enabled for signed-in users.\n";
    }

    prepareAgents($source,$home,$settings,$flags);
    if (in_array('--enable-agents',$flags,true)) {
        if (empty($settings->analysis) || !storedOpenAiKey()) throw new RuntimeException('Scheduled agents require Python and a private OpenAI key. Use --set-openai-key.');
        $settings->agent_schedule=true;
    }
    if (in_array('--disable-agents',$flags,true)) $settings->agent_schedule=false;

    $id=gmdate('Ymd-His').'-'.bin2hex(random_bytes(4));
    ensureDir("$home/releases");
    $release="$home/releases/$id";
    ensureDir($release);
    $stage="$release/public";
    foreach (['app','app/public','web','web/includes','web/predictions','web/predictions/includes'] as $dir) {
        ensureDir("$release/$dir");
    }
    foreach (['','/assets','/predictions','/predictions/assets'] as $suffix) ensureDir($stage.$suffix,0755);

    $routes=['index.php'=>'app/public/index.php','trade_calculator.php'=>'web/trade_calculator.php'];
    foreach (['index','league','card','submit','history','leaderboard','results'] as $page) {
        $routes["predictions/$page.php"]="web/predictions/$page.php";
    }
    $files=['app/navigation.php','app/credentials.php','app/core.php','app/roster.php','app/chat.php','app/chat_panel.php','app/session.php','app/site.php',
        'app/feeds.json','app/panels.php','app/overview.php','app/draft.php','app/draft_needs.php','web/includes/trade_calculator_data.php','web/trade_calculator_lib.php'];
    foreach (['authorised_users','bootstrap','cards','csrf','database','json','predictions','projection',
              'projection_config','results_data','sleeper'] as $lib) {
        $files[]="web/predictions/includes/$lib.php";
    }
    foreach (array_merge($files,array_values($routes)) as $file) {
        if (!copy("$source/$file","$release/$file")) throw new RuntimeException("Copy failed: $file");
        if (str_ends_with($file,'.php')) checkFileSyntax("$release/$file");
    }
    foreach ($routes as $route=>$file) {
        $levels=str_starts_with($route,'predictions/') ? 3 : 2;
        $launcher="<?php\nini_set('display_errors','0');\n\$route='$route';\n".
            "require dirname(__DIR__,$levels).'/private/dynasty-dashboard/releases/$id/app/site.php';\n";
        $path="$stage/$route";
        if (file_put_contents($path,$launcher)!==strlen($launcher) || !chmod($path,0644)) {
            throw new RuntimeException("Cannot stage $route");
        }
        checkFileSyntax($path);
    }
    foreach (['style.css','navigation.css','adviser.js','assets/trade-calculator.css','assets/trade-calculator.js',
        'predictions/assets/predictions.css','predictions/assets/predictions.js'] as $asset) {
        $from=in_array($asset,['style.css','navigation.css','adviser.js'],true) ? 'app/public' : 'web';
        if (!copy("$source/$from/$asset","$stage/$asset") || !chmod("$stage/$asset",0644)) {
            throw new RuntimeException("Cannot stage $asset");
        }
    }
    if (!file_put_contents("$stage/.dynasty-release",$id)) throw new RuntimeException('Cannot mark release');
    if (stat($web)['dev']!==stat($stage)['dev']) throw new RuntimeException('Use the same filesystem for private and httpdocs');
    db();
    if (!chmod("$home/dashboard.sqlite",0600)) throw new RuntimeException('Cannot secure database');
    if ($originalSettings!==json_encode($settings,JSON_THROW_ON_ERROR)) {
        writeDeploymentFile("$home/config.json",json_encode($settings,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n",0600);
    }
    echo "Scheduled agents: ".(!empty($settings->agent_schedule)?'enabled':'off')."\n";
    if (!empty($settings->analysis)) echo "Predictions follow Sleeper and the first scheduled NFL kickoff.\n";
    $backup="$release/previous-public";
    $existing=is_dir($target);
    if ($existing && !rename($target,$backup)) throw new RuntimeException('Cannot archive the previous site');
    if (!rename($stage,$target)) {
        if ($existing && !rename($backup,$target)) throw new RuntimeException("Restore the previous site from $backup");
        throw new RuntimeException('Publish failed. Previous site retained.');
    }
    echo "Published $target/\nDatabase $home/dashboard.sqlite\nConfig $home/config.json\n";
    if ($existing) echo "Previous public files archived at $backup\n";
}

try {
    $flags=array_slice($argv,1);
    if (array_diff($flags,['--adopt','--adopt-cron','--skip-cron','--set-openai-key','--enable-chat','--rebuild-python','--skip-python','--enable-agents','--disable-agents']) ||
        (in_array('--skip-python',$flags,true) && in_array('--rebuild-python',$flags,true)) ||
        (in_array('--enable-agents',$flags,true) && in_array('--disable-agents',$flags,true)) ||
        (in_array('--skip-cron',$flags,true) && in_array('--adopt-cron',$flags,true))) {
        throw new RuntimeException('Usage: php scripts/deploy.php [--adopt] [--adopt-cron | --skip-cron] [--set-openai-key] [--enable-chat] [--rebuild-python | --skip-python] [--enable-agents | --disable-agents]');
    }
    deploySite($flags);
} catch (Throwable $error) {
    fwrite(STDERR,"Deployment stopped: ".$error->getMessage()."\n");
    exit(1);
}
