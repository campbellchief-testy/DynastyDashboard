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
    $body=download($url,8000000,$headers,$validators,true,$code);
    if ($code===304) return null;
    if ($code===202) $validators=null;
    return parseRssBody($body,$code);
}

function parseRssBody(string $body,int $code): array
{
    if (trim($body)==='') throw new RuntimeException("HTTP $code (empty body)");
    $xml = simplexml_load_string($body,SimpleXMLElement::class,LIBXML_NONET|LIBXML_NOCDATA|LIBXML_NOERROR|LIBXML_NOWARNING);
    if (!$xml || $xml->getName()!=='rss' || !isset($xml->channel)) {
        throw new RuntimeException("HTTP $code (not RSS, ".strlen($body)." bytes)");
    }
    if ($code===202 && !isset($xml->channel->item)) throw new RuntimeException('HTTP 202 (empty feed)');
    $items=[];
    foreach ($xml->channel->item as $item) {
        $items[]=['headline'=>(string)$item->title,'url'=>trim((string)$item->link),'published_at'=>(string)$item->pubDate,
            'body'=>strip_tags((string)$item->description)];
    }
    return $items;
}

// Restrict the alternate endpoint to the two explicit ESPN catalogue hosts.
function fetchNewsFeed(array $source,array $previous,?array &$validators,?string &$notice,?callable $fetch=null): ?array
{
    $notice=null;
    $fetch??='rssNews';
    $primary='https://www.espn.com/espn/rss/nfl/news';
    if ($source['url']!==$primary || !in_array('www.espn.co.uk',$source['hosts']??[],true)) {
        return $fetch($source['url'],$previous,$validators);
    }
    try {
        $raw=$fetch($primary,$previous,$validators);
        if ($raw===[]) throw new RuntimeException('Empty feed');
        return $raw;
    } catch (RuntimeException $e) {
        // Respect refusals and rate limits. Never follow arbitrary redirects.
        if (preg_match('/HTTP 4[0-9]{2}$/',$e->getMessage())) throw $e;
        $validators=null;
        try {
            $alternate=$fetch('https://www.espn.co.uk/espn/rss/nfl/news',[]);
            if (!$alternate) throw new RuntimeException('Empty feed');
        } catch (RuntimeException $uk) {
            throw new RuntimeException('US '.$e->getMessage().' · UK '.$uk->getMessage(),0,$uk);
        }
        $notice='US '.$e->getMessage().' · using ESPN UK';
        return $alternate;
    }
}

function nameKey(string $text): string
{
    // Match possessive headlines without changing apostrophes inside names.
    $text=preg_replace("/['’]s\\b/i",'',$text);
    return trim(preg_replace('/[^a-z0-9]+/', ' ', str_replace(["'",'’','.'],'',strtolower($text))));
}

function articleTime(string $url,string $published,int $now): int|false
{
    $date=strtotime(trim($published));
    // ESPN sometimes labels a UTC wall clock EST/EDT. Correct only impossible future times.
    if ($date>$now+300 && in_array(parse_url($url,PHP_URL_HOST),['www.espn.com','www.espn.co.uk'],true) &&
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
        $notice=null;
        $previous=$retained ? ($old['validators'][$key]??[]) : [];
        try {
            $raw=match ($source['type']) {
                'rss'=>fetchNewsFeed($source,$previous,$validators[$key],$notice),
                'mcp'=>mcpNews($source),
                default=>throw new RuntimeException('Unknown source type'),
            };
            if ($raw===null) {
                $validators[$key]=$previous;
                $items+=$retained;
                $status[$label]=['ok'=>true,'error'=>null,'items'=>count($retained)];
                continue;
            }
            if ($notice) unset($validators[$key]);
            $batch=[];
            $invalid=$expired=$unapproved=0;
            foreach (array_slice($raw,0,500) as $item) {
                $url=trim($item['url']??'');
                $headline=newsText($item['headline']??'');
                $date=articleTime($source['url']??'', $item['published_at']??'',time());
                if (!$headline || strlen($headline)>600 || !$date || !filter_var($url,FILTER_VALIDATE_URL)) {
                    $invalid++;
                    continue;
                }
                if ($date<time()-604800 || $date>time()+300) {
                    $expired++;
                    continue;
                }
                if (parse_url($url,PHP_URL_SCHEME)!=='https' ||
                    !in_array(strtolower(parse_url($url,PHP_URL_HOST)??''),$source['hosts'],true)) {
                    $unapproved++;
                    continue;
                }
                $text=nameKey($headline.' '.newsText(substr($item['body']??'',0,1500)));
                $matches=[];
                if (isset($names[nameKey($item['player_name']??'')])) {
                    $matches[]=$names[nameKey($item['player_name'])];
                } else {
                    $words=explode(' ',$text);
                    foreach ($words as $i=>$word) {
                        for ($n=4;$n>=2;$n--) {
                            $phrase=implode(' ',array_slice($words,$i,$n));
                            if (isset($names[$phrase])) {
                                $matches[]=$names[$phrase];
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
                    if ($prior && $prior['headline']===$headline && in_array(parse_url($url,PHP_URL_HOST),['www.espn.com','www.espn.co.uk'],true)) {
                        $published=min($published,$prior['published_at']);
                    }
                    $batch[$url.'|'.$name]=['player_id'=>$pid,'direct'=>$direct,'event'=>eventType($headline),'source'=>$label,'player_name'=>$name,'headline'=>$headline,'url'=>$url,
                        'published_at'=>$published,'scraped_at'=>gmdate('c')];
                }
            }
            if (!$batch) throw new RuntimeException($raw
                ? "No usable articles ($expired outside date window, $unapproved unapproved links, $invalid invalid)"
                : 'Empty feed');
            $items += $batch + $retained;
            $status[$label]=['ok'=>true,'error'=>null,'items'=>count($batch),'notice'=>$notice];
        } catch (Throwable $e) {
            $items+=$retained;
            $count=count($retained);
            unset($validators[$key]);
            $reason=$e instanceof RuntimeException ? $e->getMessage() : 'Invalid source response';
            $status[$label]=['ok'=>false,'error'=>$reason,'items'=>$count];
        }
    }
    usort($items,fn($a,$b)=>[$b['published_at'],$b['url']] <=> [$a['published_at'],$a['url']]);
    saveSnapshot('news',compact('items','status','validators'));
    if (!$sources) throw new RuntimeException('No approved news sources configured');
    if (!$status) return 'No active news sources';
    $summaryNotes=$warnings=[];
    foreach ($status as $label=>$s) {
        if (!empty($s['notice'])) $summaryNotes[]=$label.' — '.$s['notice'];
        if (!$s['ok']) $warnings[]=$label.' — '.$s['error'].' ('.$s['items'].' cached)';
    }
    $ready=count($status)-count($warnings);
    $summary=count($items).' news entries · '.$ready.'/'.count($status).' sources ready';
    if ($summaryNotes) $summary.=' · '.implode(' · ',$summaryNotes);
    if ($warnings) $summary.=' · Warning · '.implode(' · ',$warnings);
    if (!$ready) throw new RuntimeException($summary);
    return $summary;
}
