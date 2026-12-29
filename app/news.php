<?php
declare(strict_types=1);

// One fixed tool per approved local MCP server. No model-selected tools or arguments.
function mcpNews(array $source): array
{
    if (!is_array($source['command']) || !str_starts_with($source['command'][0],'/')) {
        throw new RuntimeException('Expected an absolute MCP executable');
    }
    $process = proc_open($source['command'], [['pipe','r'],['pipe','w'],['file','/dev/null','a']], $pipes,
        config()['dir'], ['PATH'=>getenv('PATH')]+($source['env']??[]));
    if (!is_resource($process)) throw new RuntimeException('MCP launch failed');
    [$in,$out] = $pipes;
    stream_set_timeout($out,40);
    try {
        $deadline = time()+40;
        $rpc = static function (string $method, array $params, ?int $id=null) use ($in,$out,$deadline) {
            $message = ['jsonrpc'=>'2.0','method'=>$method,'params'=>(object)$params];
            if ($id!==null) $message['id']=$id;
            fwrite($in,json_encode($message,JSON_THROW_ON_ERROR)."\n");
            if ($id===null) return null;
            while (time()<$deadline) {
                $read=[$out];
                $write=$except=null;
                if (!stream_select($read,$write,$except,max(0,$deadline-time()))) break;
                $line=fgets($out,8000001);
                if ($line===false) break;
                $reply=json_decode($line,true,32,JSON_THROW_ON_ERROR);
                if (($reply['id']??null)!==$id) continue;
                if (!isset($reply['result']) || !empty($reply['result']['isError'])) throw new RuntimeException("MCP $method failed");
                return $reply['result'];
            }
            throw new RuntimeException("MCP $method timed out or closed");
        };
        $rpc('initialize',['protocolVersion'=>'2025-06-18','capabilities'=>(object)[],
            'clientInfo'=>['name'=>'DynastyDashboard','version'=>'1.0']],1);
        $rpc('notifications/initialized',[]);
        $result=$rpc('tools/call',['name'=>$source['tool'],'arguments'=>(object)($source['arguments']??[])],2);
        $data=$result['structuredContent']??json_decode($result['content'][0]['text']??'',true,32,JSON_THROW_ON_ERROR);
        return $data['items']??$data;
    } finally {
        fclose($in);
        fclose($out);
        proc_terminate($process);
        proc_close($process);
    }
}

function rssNews(string $url,array $previous=[],?array &$validators=null): ?array
{
    $headers=[];
    if (isset($previous['etag'])) $headers[]='If-None-Match: '.$previous['etag'];
    if (isset($previous['last-modified'])) $headers[]='If-Modified-Since: '.$previous['last-modified'];
    $body=download($url,8000000,$headers,$validators);
    if ($body==='' && $headers) return null;
    $xml = simplexml_load_string($body,SimpleXMLElement::class,LIBXML_NONET|LIBXML_NOCDATA);
    if (!$xml || !isset($xml->channel)) throw new RuntimeException('Expected RSS 2.0');
    $items=[];
    foreach ($xml->channel->item as $item) {
        $items[]=['headline'=>(string)$item->title,'url'=>trim((string)$item->link),'published_at'=>(string)$item->pubDate,
            'body'=>strip_tags((string)$item->description)];
    }
    return $items;
}

function nameKey(string $text): string
{
    return trim(preg_replace('/[^a-z0-9]+/', ' ', str_replace(["'",'’','.'],'',strtolower($text))));
}

function articleTime(string $url,string $published,int $now): int|false
{
    $date=strtotime(trim($published));
    // ESPN sometimes labels a UTC wall clock EST/EDT. Correct only impossible future times.
    if ($date>$now+300 && parse_url($url,PHP_URL_HOST)==='www.espn.com' &&
        preg_match('/ E[SD]T$/',trim($published))) {
        $utc=strtotime(preg_replace('/ E[SD]T$/',' UTC',trim($published)));
        if ($utc && $utc<=$now) return $utc;
    }
    return $date;
}

function eventType(string $headline): string
{
    return match (true) {
        (bool)preg_match('/\b(rumou?rs?|could|may|might|mock|speculation|odds|betting|predictions?|rankings?)\b|\?/i',$headline)=>'speculation',
        (bool)preg_match('/\b(injur\w*|out|ruled|questionable|doubtful|practice|inactive|active|returns?|concussion|surgery|IR)\b/i',$headline)=>'availability',
        (bool)preg_match('/\b(starts?|starter|snaps?|workload|role|targets?|depth chart|backfield|limited)\b/i',$headline)=>'usage',
        (bool)preg_match('/\b(traded|signed|released|waived|activated|elevated|promoted|benched)\b/i',$headline)=>'transaction',
        default=>'general',
    };
}

function updateNews(): string
{
    $sources=config()['sources']??[];
    $names=[];
    $ids=[];
    foreach (query('SELECT id,name,team FROM players') as $row) {
        $name=nameKey($row['name']);
        if (str_contains($name,' ')) {
            $names[$name]=$row['name'];
            $base=preg_replace('/ (jr|sr|ii|iii|iv)$/','',$name);
            $names[$base]??=$row['name'];
            $ids[$base][$row['id']]=$row['team'];
        }
    }
    if (!$names) throw new RuntimeException('Refresh players first');
    $items=$status=[];
    $old=snapshot('news');
    $paused=snapshot('paused_sources');
    $validators=[];
    foreach ($sources as $label=>$source) {
        if (!empty($paused[$label]) || ($source['enabled']??true)!==true || ($source['storage_allowed']??true)!==true) continue;
        $retained=[];
        foreach ($old['items']??[] as $article) {
            if ($article['source']===$label && strtotime($article['published_at'])>=time()-604800 &&
                in_array(parse_url($article['url'],PHP_URL_HOST),$source['hosts']??[],true)) {
                $retained[$article['url'].'|'.$article['player_name']]=$article;
            }
        }
        $key=$source['url']??'';
        $previous=$retained ? ($old['validators'][$key]??[]) : [];
        try {
            $raw=match ($source['type']) {
                'rss'=>rssNews($source['url'],$previous,$validators[$key]),
                'mcp'=>mcpNews($source),
                default=>throw new RuntimeException('Unknown source type'),
            };
            if ($raw===null) {
                $validators[$key]=$previous;
                $items+=$retained;
                $status[$label]=['ok'=>true,'error'=>null,'items'=>count($retained)];
                continue;
            }
            $batch=[];
            foreach (array_slice($raw,0,500) as $item) {
                $url=trim($item['url']??'');
                $headline=trim(strip_tags($item['headline']??''));
                $date=articleTime($source['url']??'', $item['published_at']??'',time());
                if (!$headline || strlen($headline)>600 || !$date || $date<time()-604800 || $date>time()+300 ||
                    !filter_var($url,FILTER_VALIDATE_URL) || parse_url($url,PHP_URL_SCHEME)!=='https' ||
                    !in_array(strtolower(parse_url($url,PHP_URL_HOST)??''),$source['hosts'],true)) continue;
                $text=nameKey($headline.' '.substr($item['body']??'',0,1500));
                $matches=[];
                if (isset($names[nameKey($item['player_name']??'')])) {
                    $matches[]=$names[nameKey($item['player_name'])];
                } else {
                    $words=explode(' ',$text);
                    foreach ($words as $i=>$word) {
                        for ($n=4;$n>=2;$n--) {
                            $key=implode(' ',array_slice($words,$i,$n));
                            if (isset($names[$key])) {
                                $matches[]=$names[$key];
                                break;
                            }
                        }
                    }
                }
                foreach (array_unique($matches ?: ['']) as $name) {
                    $base=preg_replace('/ (jr|sr|ii|iii|iv)$/','',nameKey($name));
                    $candidates=$ids[$base]??[];
                    if (count($candidates)>1 && isset($source['team'])) {
                        $candidates=array_filter($candidates,fn($team)=>$team===$source['team']);
                    }
                    $pid=count($candidates)===1 ? (string)array_key_first($candidates) : null;
                    $direct=$base!=='' && str_contains(' '.nameKey($headline).' ',' '.$base.' ');
                    // Preserve an earlier ESPN correction once the labelled wall time catches up.
                    $published=gmdate('c',$date);
                    $prior=$retained[$url.'|'.$name]??null;
                    if ($prior && $prior['headline']===$headline && parse_url($url,PHP_URL_HOST)==='www.espn.com') {
                        $published=min($published,$prior['published_at']);
                    }
                    $batch[$url.'|'.$name]=['player_id'=>$pid,'direct'=>$direct,'event'=>eventType($headline),'source'=>$label,'player_name'=>$name,'headline'=>$headline,'url'=>$url,
                        'published_at'=>$published,'scraped_at'=>gmdate('c')];
                }
            }
            if (!$batch) throw new RuntimeException('No valid recent articles');
            $items += $batch + $retained;
            $status[$label]=['ok'=>true,'error'=>null,'items'=>count($batch)];
        } catch (Throwable $e) {
            $items+=$retained;
            $count=count($retained);
            unset($validators[$key]);
            $status[$label]=['ok'=>false,'error'=>$e->getMessage(),'items'=>$count];
        }
    }
    usort($items,fn($a,$b)=>[$b['published_at'],$b['url']] <=> [$a['published_at'],$a['url']]);
    saveSnapshot('news',compact('items','status','validators'));
    if (!$sources) throw new RuntimeException('No approved news sources configured');
    $failed=array_keys(array_filter($status,fn($s)=>!$s['ok']));
    if ($failed) throw new RuntimeException('Check sources: '.implode(', ',$failed));
    return count($items).' news entries';
}
