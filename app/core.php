<?php
declare(strict_types=1);

function config(): array
{
    static $config;
    if (!$config) {
        $dir = realpath(getenv('DYNASTY_HOME') ?: __DIR__.'/private');
        if (!$dir || str_starts_with($dir.'/', __DIR__.'/public/')) {
            throw new RuntimeException('Set up a private DYNASTY_HOME first.');
        }
        $config = ['dir'=>$dir] + json_decode(file_get_contents("$dir/config.json"), true, 32, JSON_THROW_ON_ERROR);
    }
    return $config;
}

function db(): PDO
{
    static $db;
    if (!$db) {
        $db = new PDO('sqlite:'.config()['dir'].'/dashboard.sqlite', null, null, [
            PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT=>5,
        ]);
        $db->exec("PRAGMA journal_mode=WAL;
            CREATE TABLE IF NOT EXISTS players(id TEXT PRIMARY KEY,name TEXT,pos TEXT,team TEXT,status TEXT);
            CREATE TABLE IF NOT EXISTS snapshots(kind TEXT PRIMARY KEY,payload TEXT,updated INTEGER);
            CREATE TABLE IF NOT EXISTS jobs(id INTEGER PRIMARY KEY,task TEXT,state TEXT,created INTEGER,detail TEXT);
            CREATE UNIQUE INDEX IF NOT EXISTS pending ON jobs(task) WHERE state='queued';
            CREATE TABLE IF NOT EXISTS failures(ip TEXT,at INTEGER);");
    }
    return $db;
}

function query(string $sql, array $args=[]): PDOStatement
{
    $stmt = db()->prepare($sql);
    $stmt->execute($args);
    return $stmt;
}

function snapshot(string $key): array
{
    $raw = query('SELECT payload FROM snapshots WHERE kind=?', [$key])->fetchColumn();
    return $raw ? json_decode($raw, true, 64, JSON_THROW_ON_ERROR) : [];
}

function saveSnapshot(string $key, array $data): void
{
    query('INSERT OR REPLACE INTO snapshots VALUES (?,?,?)', [$key,json_encode($data, JSON_THROW_ON_ERROR),time()]);
}

function tasks(): array
{
    $tasks = ['all'=>'Full refresh','players'=>'Player directory','teams'=>'Teams and picks','news'=>'NFL news'];
    if (!empty(config()['analysis'])) {
        $tasks['values']='Trade values';
        $tasks['analysis']='Roster analysis';
    }
    return $tasks;
}
