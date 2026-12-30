<?php
declare(strict_types=1);

function config(): array
{
    static $config;
    if (!$config) {
        $vps = dirname(__DIR__,2).'/private/dynasty-dashboard';
        $default = basename(dirname(__DIR__))==='dashboard' && is_file($vps.'/config.json') ? $vps : __DIR__.'/private';
        $dir = realpath(getenv('DYNASTY_HOME') ?: $default);
        if (!$dir || str_starts_with($dir.'/', __DIR__.'/public/')) {
            throw new RuntimeException('Set up a private DYNASTY_HOME first.');
        }
        $config = ['dir'=>$dir] + json_decode(file_get_contents("$dir/config.json"), true, 32, JSON_THROW_ON_ERROR);
        if (($config['rss_catalog']??false)===true) {
            $catalog=json_decode(file_get_contents(__DIR__.'/feeds.json'),true,32,JSON_THROW_ON_ERROR);
            foreach ($catalog as $label=>$feed) {
                $config['sources'][$label]=($config['sources'][$label]??[]) + $feed + [
                    'type'=>'rss','hosts'=>[parse_url($feed['url'],PHP_URL_HOST)],
                ];
            }
        }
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
        require_once dirname(__DIR__).'/web/predictions/includes/database.php';
        $db->exec("PRAGMA foreign_keys=ON;
            PRAGMA journal_mode=WAL;
            CREATE TABLE IF NOT EXISTS players(id TEXT PRIMARY KEY,name TEXT,pos TEXT,team TEXT,status TEXT);
            CREATE TABLE IF NOT EXISTS snapshots(kind TEXT PRIMARY KEY,payload TEXT,updated INTEGER);
            CREATE TABLE IF NOT EXISTS jobs(id INTEGER PRIMARY KEY,task TEXT,state TEXT,created INTEGER,detail TEXT);
            CREATE UNIQUE INDEX IF NOT EXISTS pending ON jobs(task) WHERE state='queued';
            CREATE TABLE IF NOT EXISTS failures(ip TEXT,at INTEGER);");
        predictions_initialise_database($db);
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
        $tasks['predictions']='Sync weekly predictions';
        $tasks['settle']='Settle completed weeks';
        $tasks['values']='Trade values';
        $tasks['analysis']='Roster analysis';
    }
    return $tasks;
}

function sourceAllows(array $source, string $use): bool
{
    if (($source['enabled']??true)!==true || ($source['storage_allowed']??true)!==true) return false;
    if ($use==='Display') return ($source['display_allowed']??true)===true;
    if (($source['ai_allowed']??false)!==true) return false;
    return match ($use) {
        'Roster AI'=>true,
        'Chat'=>($source['chat_allowed']??false)===true,
        'Predictions'=>($source['predictions_allowed']??false)===true &&
            !in_array($source['kind']??'other',['rumour','analysis'],true),
        default=>false,
    };
}

// Feeds can carry HTML entities inside XML or CDATA, including a second
// layer of encoding. Return plain text. HTML views must still escape it.
function newsText(string $text): string
{
    for ($pass=0;$pass<2 && str_contains($text,'&');$pass++) {
        $decoded=html_entity_decode($text,ENT_QUOTES|ENT_HTML5|ENT_SUBSTITUTE,'UTF-8');
        if ($decoded===$text) break;
        $text=$decoded;
    }
    return trim(strip_tags($text));
}

function newsForUse(string $use): array
{
    $sources=config()['sources']??[];
    $paused=snapshot('paused_sources');
    $cutoff=time()-($use==='Predictions'?72:168)*3600;
    $now=time();
    $allowed=[];
    foreach (snapshot('news')['items']??[] as $item) {
        $label=$item['source'];
        $source=$sources[$label]??null;
        if (!$source || !empty($paused[$label]) || !sourceAllows($source,$use)) continue;
        $date=strtotime($item['published_at']);
        if (!$date || $date<$cutoff || $date>time() || parse_url($item['url'],PHP_URL_SCHEME)!=='https' ||
            !in_array(strtolower(parse_url($item['url'],PHP_URL_HOST)??''),$source['hosts']??[],true)) continue;
        // Also fix snapshots written before feed normalization was introduced.
        $item['headline']=newsText($item['headline']);
        if ($item['headline']==='') continue;
        $item['_rank']=storyWeight($item,$source,$now,$use==='Predictions');
        $allowed[]=$item;
    }
    usort($allowed,static fn($a,$b)=>[$b['_rank'],$b['published_at'],$b['url']] <=> [$a['_rank'],$a['published_at'],$a['url']]);
    foreach ($allowed as &$entry) unset($entry['_rank']);
    return $allowed;
}

// The rank is transient. Never put a ticking score in an analysis cache key.
function storyWeight(array $item, array $source, int $now, bool $weekly=false): float
{
    $age=max(0,$now-strtotime($item['published_at']))/3600;
    $weight=match ($source['kind']??'other') {
        'team'=>1.0,'national'=>0.9,'rumour'=>0.55,default=>0.75,
    };
    if (empty($item['direct'])) $weight*=0.65;
    if (($item['event']??'')==='speculation') $weight*=0.5;
    return $weight * 0.5 ** ($age/($weekly?24:48));
}

function predictionNews(): array
{
    $byPlayer=$seen=[];
    foreach (newsForUse('Predictions') as $item) {
        $id=$item['player_id']??null;
        if (!$id || empty($item['direct']) ||
            !in_array($item['event']??null,['availability','transaction','usage'],true)) continue;
        $key=strtolower(trim($item['headline']));
        if (isset($seen[$id][$key]) || count($byPlayer[$id]??[])>=3) continue;
        $seen[$id][$key]=true;
        $age=time()-strtotime($item['published_at']);
        $item['recency']=$age<86400?'last 24h':($age<172800?'24–48h':'48–72h');
        $byPlayer[$id][]=array_intersect_key($item,array_flip(['headline','source','published_at','event','recency']));
    }
    return $byPlayer;
}

function storyAge(array $item): string
{
    $age=max(0,time()-strtotime($item['published_at']));
    if ($age<60) return 'Just now';
    if ($age<3600) return intdiv($age,60).'m ago';
    if ($age<86400) return intdiv($age,3600).'h ago';
    return intdiv($age,86400).'d ago';
}
