<?php
declare(strict_types=1);

function dashboardSchedule(string $root, string $user, string $php): string
{
    // These values are interpolated into system cron syntax, not a PHP shell command.
    if (!preg_match('~^/var/www/vhosts/[a-zA-Z0-9][a-zA-Z0-9.-]*$~D',$root) ||
        !preg_match('~^/[a-zA-Z0-9_./+-]+$~D',$php) ||
        !preg_match('/^[a-zA-Z_][a-zA-Z0-9_.-]*$/D',$user) || $user==='root') {
        throw new RuntimeException('Invalid cron host, PHP path or subscription user.');
    }
    $lines=[
        "# Managed by DynastyDashboard for $root/dashboard",
        'SHELL=/bin/sh',
        'PATH=/usr/local/bin:/usr/bin:/bin',
        "DYNASTY_HOME=$root/private/dynasty-dashboard",
        "DASHBOARD_DATA_DIR=$root/dashboard",
        '',
    ];
    foreach (['players'=>'20 3 * * *','teams'=>'10 * * * *','news'=>'0,30 * * * *','worker'=>'1-59/2 * * * *','scheduled'=>'40 */4 * * *'] as $job=>$time) {
        $lines[]=$time.' '.$user.' cd "$DASHBOARD_DATA_DIR" && '.$php.' -d memory_limit=512M app/run.php '.
            $job.' >> "$DYNASTY_HOME/'.$job.'.log" 2>&1';
    }
    return implode("\n",$lines)."\n";
}

function writeDeploymentFile(string $path, string $contents, int $mode): void
{
    if (is_link($path)) throw new RuntimeException("Refusing symlink: $path");
    $tmp=dirname($path).'/.dynasty-'.bin2hex(random_bytes(12));
    $fp=fopen($tmp,'xb');
    if (!$fp) throw new RuntimeException("Cannot create temporary file for $path");
    try {
        if (fwrite($fp,$contents)!==strlen($contents) || !fflush($fp) || !chmod($tmp,$mode) || !rename($tmp,$path)) {
            throw new RuntimeException("Cannot install $path");
        }
    } finally {
        fclose($fp);
        if (is_file($tmp)) unlink($tmp);
    }
}

function installDashboardSchedule(string $directory, string $root, string $user, string $php, bool $adopt): void
{
    $path=$directory.'/dynasty-dashboard';
    $contents=dashboardSchedule($root,$user,$php);
    if (!is_dir($directory) || is_link($directory) || is_link($path)) {
        throw new RuntimeException("Check the cron directory and file: $path");
    }
    if (file_exists($path)) {
        if (!is_file($path)) throw new RuntimeException("Expected a regular file at $path");
        $old=file_get_contents($path);
        if ($old===false) throw new RuntimeException("Cannot read $path");
        if ($old===$contents && (fileperms($path)&0777)===0644 && fileowner($path)===fileowner($directory)) {
            echo "Cron already current: $path\n";
            return;
        }
        if (!str_starts_with($old,explode("\n",$contents,2)[0]."\n")) {
            if (!$adopt) throw new RuntimeException("Unmanaged $path. Review it and use --adopt-cron to back it up and replace it.");
            $backup=$directory.'/.dynasty-backup-'.bin2hex(random_bytes(6));
            writeDeploymentFile($backup,$old,0600);
            echo "Prior cron file backed up at $backup\n";
        }
    }
    writeDeploymentFile($path,$contents,0644);
    echo "Installed $path for $user (players, teams, news, worker, scheduled)\n";
}

function promptOpenAiKey(string $home): void
{
    if (!stream_isatty(STDIN) || !function_exists('exec')) {
        throw new RuntimeException('Use --set-openai-key from an interactive SSH terminal.');
    }
    exec('stty -echo',$output,$status);
    if ($status!==0) throw new RuntimeException('Unable to hide terminal input');
    try {
        fwrite(STDERR,'OpenAI API key (hidden): ');
        $key=trim((string)fgets(STDIN));
    } finally {
        exec('stty echo');
        fwrite(STDERR,"\n");
    }
    if (!preg_match('/^sk-[A-Za-z0-9_-]{16,}$/D',$key)) {
        throw new RuntimeException('Invalid OpenAI key format. Existing key was not changed.');
    }
    writeDeploymentFile("$home/openai.key",$key."\n",0600);
    echo "Private OpenAI key saved. No API call made.\n";
}
