<?php
declare(strict_types=1);

function download(string $url, int $limit=8000000, array $headers=[], ?array &$validators=null, bool $rss=false, ?int &$code=null): string
{
    $curl = curl_init($url);
    $body = '';
    curl_setopt_array($curl, [
        CURLOPT_HTTPHEADER=>$headers,
        CURLOPT_HEADERFUNCTION=>static function ($ch,$line) use (&$validators) {
            if (preg_match('/^(etag|last-modified): *([^\r\n]+)/i',$line,$m)) $validators[strtolower($m[1])]=trim($m[2]);
            return strlen($line);
        },
        CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_CONNECTTIMEOUT=>8, CURLOPT_TIMEOUT=>60,
        CURLOPT_ENCODING=>'', CURLOPT_USERAGENT=>'DynastyDashboard/1.0',
        CURLOPT_WRITEFUNCTION=>static function ($ch, $chunk) use (&$body,$limit) {
            if (strlen($body)+strlen($chunk)>$limit) return 0;
            $body .= $chunk;
            return strlen($chunk);
        },
    ]);
    $success=curl_exec($curl);
    $code=curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
    if ($success && $headers && $code===304) return '';
    // Some RSS endpoints respond asynchronously. Only the RSS parser can validate that body.
    if (!$success || ($code!==200 && !($rss && $code===202))) {
        $reason=$success ? "HTTP $code" : 'cURL '.curl_errno($curl).' ('.curl_strerror(curl_errno($curl)).')';
        throw new RuntimeException('Download failed for '.parse_url($url,PHP_URL_HOST).' '.$reason);
    }
    return $body;
}

function sleeper(string $route): array
{
    return json_decode(download('https://api.sleeper.app/v1/'.$route, 100000000), true, 64, JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);
}

function playerDirectory(): array
{
    $cache=config()['dir'].'/sleeper_players_cache.json';
    if (is_file($cache) && filemtime($cache)>time()-86400) {
        return json_decode(file_get_contents($cache),true,64,JSON_THROW_ON_ERROR);
    }
    $raw=download('https://api.sleeper.app/v1/players/nfl',100000000);
    $players=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
    if ($players && file_put_contents($cache.'.tmp',$raw)===strlen($raw)) rename($cache.'.tmp',$cache);
    return $players;
}

function updatePlayers(array $players): string
{
    if (!$players) throw new RuntimeException('Empty player directory');
    db()->beginTransaction();
    try {
        db()->exec('DELETE FROM players');
        $insert = db()->prepare('INSERT INTO players VALUES(?,?,?,?,?)');
        foreach ($players as $id=>$p) {
            $name = $p['full_name'] ?? trim(($p['first_name']??'').' '.($p['last_name']??''));
            $insert->execute([$id,$name ?: $id,$p['position']??'', $p['team']??'FA',$p['injury_status']??'']);
        }
        saveSnapshot('directory',['count'=>count($players)]);
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
    return count($players).' players';
}

function draftBoard(array $rosters, array $drafts, array $trades, int $mine, int $year): array
{
    $owners = array_column($rosters,'roster_id','owner_id');
    $origins = array_column($rosters,'roster_id');
    $boards = [];
    foreach ($drafts as $draft) {
        if ((int)$draft['season']!==$year || $draft['status']==='complete') continue;
        $settings = $draft['settings'];
        $used=[];
        foreach ($draft['selections']??[] as $selection) {
            $slot=$selection['draft_slot']??null;
            if (!$slot || empty($selection['round'])) throw new RuntimeException('Draft slot unavailable');
            $used[$selection['round']][$slot]=true;
        }
        $slots = $draft['slot_to_roster_id'] ?? [];
        if (!$slots) {
            foreach ($draft['draft_order']??[] as $user=>$slot) {
                if (isset($owners[$user])) $slots[$slot]=$owners[$user];
            }
        }
        $size = (int)($settings['teams']??count($origins));
        $type = $draft['type'];
        $picks = [];
        $rounds = (int)($settings['rounds']??0);
        if (!$rounds) throw new RuntimeException('Draft rounds unavailable');
        for ($round=1; $round<=$rounds; $round++) {
            foreach ($origins as $origin) {
                $owner = $origin;
                foreach ($trades as $t) {
                    if ($t['season']==$year && $t['round']==$round && $t['roster_id']==$origin) $owner=$t['owner_id'];
                }
                if ($owner!=$mine) continue;
                $slot = array_search($origin,$slots);
                if ($used && !$slot) throw new RuntimeException('Draft order unavailable');
                if ($slot && isset($used[$round][$slot])) continue;
                $number = null;
                if ($slot && $slot<=$size && in_array($type,['snake','linear'],true)) {
                    $reverse = $type==='snake' && $round%2===0;
                    $reversal = (int)($settings['reversal_round']??0);
                    if ($type==='snake' && $reversal && $round >= $reversal) $reverse = !$reverse;
                    $number = $reverse ? $size+1-$slot : (int)$slot;
                }
                $picks[] = ['round'=>$round,'slot'=>$number,'origin'=>$origin,'own'=>$origin==$mine,'from'=>$origin==$mine?'Own':'Via roster '.$origin];
            }
        }
        usort($picks,fn($a,$b)=>[$a['round'],$a['slot']] <=> [$b['round'],$b['slot']]);
        $label = match ((int)($settings['player_type']??0)) {1=>'Rookie',2=>'Veteran',default=>'Main'};
        $boards[] = ['title'=>"$year $label · $type",'year'=>$year,'rounds'=>$rounds,'picks'=>$picks];
    }
    return $boards;
}

// A season without a published order can have known trades but no confirmed slots.
function upcomingDraft(array $league,array $rosters,array $trades,int $mine,int $year,callable $get): array
{
    $id=$league['league_id'];
    $dynasty=($league['settings']['type']??0)==2;
    $boards=[];
    $note='';
    try {
        $drafts=$get("league/$id/drafts");
        $forYear=static fn($year)=>array_filter($drafts,fn($d)=>(int)$d['season']===$year);
        $open=static fn($d)=>!in_array($d['status'],['complete','cancelled','canceled'],true);
        $published=$forYear($year);
        if ($published && !array_filter($published,$open)) {
            $year++;
            $published=$forYear($year);
        }
        foreach (array_filter($published,$open) as $draft) {
            if (!in_array($draft['type'],['linear','snake'],true)) {
                $note='Custom or auction draft. Check available selections in Sleeper.';
                continue;
            }
            $ownership=$trades;
            if (!empty($draft['draft_id'])) {
                $path='draft/'.$draft['draft_id'];
                // Draft-specific changes take precedence, including multiple drafts in one season.
                $specific=$get("$path/traded_picks");
                foreach ($specific as $i=>$change) $specific[$i]['season']??=$year;
                $ownership=count($published)>1 ? $specific : array_merge($trades,$specific);
                if (!in_array($draft['status'],['pre_draft','pending'],true)) {
                    $draft['selections']=$get("$path/picks");
                }
            }
            $boards=array_merge($boards,draftBoard($rosters,[$draft],$ownership,$mine,$year));
        }
        $rounds=(int)($league['settings']['draft_rounds']??0);
        if (!$published && $dynasty && $rounds>0) {
            $projected=['season'=>$year,'status'=>'pending','type'=>'order pending',
                'settings'=>['rounds'=>$rounds,'player_type'=>1]];
            $boards=draftBoard($rosters,[$projected],$trades,$mine,$year);
            $boards[0]['title'].=' · projected';
            $boards[0]['projected']=true;
        }
        if (!$published && !$boards) $note="No $year draft published yet.";
    } catch (RuntimeException|JsonException|TypeError $e) {
        $note='Draft details unavailable. Check Sleeper before trading.';
    }
    $changes=[];
    foreach ($trades as $t) {
        if ((int)$t['season']<$year || $t['owner_id']==$t['roster_id']) continue;
        if ($t['owner_id']!=$mine && $t['roster_id']!=$mine) continue;
        $incoming=$t['owner_id']==$mine;
        $changes[]=['year'=>(int)$t['season'],'round'=>(int)$t['round'],'incoming'=>$incoming,
            'roster'=>$incoming?$t['roster_id']:$t['owner_id']];
    }
    usort($changes,fn($a,$b)=>[$a['year'],$a['round']]<=>[$b['year'],$b['round']]);
    return compact('year','boards','note','changes');
}

function offseason(array $state, int $now): bool
{
    $phase = $state['season_type']??'';
    if ($phase==='regular') return false;
    if (in_array($phase,['off','offseason','pre'],true)) return true;
    $final = config()['super_bowl_final'][$state['season']]??null;
    return $final && strtotime($final)!==false && $now>=strtotime($final);
}

require_once __DIR__.'/fixtures.php';

function updateTeams(?callable $get=null): string
{
    $get ??= 'sleeper';
    $login=trim((string)config()['username']);
    $profile=$get('user/'.rawurlencode($login));
    $user=(string)($profile['user_id']??'');
    $account=['login'=>$login,'id'=>$user,'name'=>$profile['username']??$login];
    if (!$user || ($login!==$user && isset($profile['username']) && strcasecmp($login,$profile['username'])!==0)) throw new RuntimeException('Sleeper user unavailable');
    $state = $get('state/nfl');
    if (empty($state['season'])) throw new RuntimeException('NFL state unavailable');
    $off = offseason($state,time());
    $season = (int)$state['season'];
    $year = $off ? (int)gmdate('Y') : $season;
    $teams = [];
    $previous = [];
    $history=snapshot('pick_history');
    foreach (array_unique([$year,$off?$year-1:$season]) as $y) {
        foreach ($get("user/$user/leagues/nfl/$y") as $league) {
            $id = $league['league_id'];
            if (isset($previous[$id])) continue;
            $previous[$league['previous_league_id']??''] = true;
            $rosters = $get("league/$id/rosters");
            foreach ($rosters as $r) {
                if (($r['owner_id']??null)!=$user) continue;
                $record = $r['settings'];
                $trades = $get("league/$id/traded_picks");
                $mine=$r['roster_id'];
                $moves=[];
                foreach ($trades as $t) {
                    $origin=$t['roster_id'];
                    $owner=$t['owner_id'];
                    if ($origin==$owner || ($origin!=$mine && $owner!=$mine)) continue;
                    $key=$t['season'].' R'.$t['round'].' · origin '.$origin;
                    $moves[$key]=$owner==$mine ? (isset($t['previous_owner_id'])?'Received from roster '.$t['previous_owner_id']:'Received') : "Traded away · now roster $owner";
                }
                $prior=$league['previous_league_id']??null;
                if (!isset($history[$id]) && $prior && isset($history[$prior])) $history[$id]=$history[$prior];
                $last=$history[$id]['current']??[];
                foreach ($moves as $key=>$move) {
                    if (($last[$key]??null)!==$move) $history[$id]['events'][]=[time(),$key,$move];
                }
                foreach (array_diff_key($last,$moves) as $key=>$move) {
                    $history[$id]['events'][]=[time(),$key,'No longer listed'];
                }
                $history[$id]['current']=$moves;
                $positions=$league['roster_positions']??[];
                $format=in_array('SUPER_FLEX',$positions) || count(array_keys($positions,'QB'))>=2 ? 'sf':'1qb';
                $dynasty=($league['settings']['type']??0)==2;
                $byRoster=[];
                foreach ($rosters as $other) $byRoster[$other['roster_id']]=$other['players']??[];
                $draft=upcomingDraft($league,$rosters,$trades,(int)$mine,$off?$year:$season+1,$get);
                $boards=$draft['boards'];
                unset($draft['boards']);
                // Standings already include the names during the season.
                $leagueBoard=[];
                $teamNames=[];
                if (!$off && (isset($state['week']) || isset($league['status']))) {
                    $leagueBoard=leagueBoard($league,$rosters,$state,(int)$mine,$get);
                } else {
                    try { $teamNames=leagueRosterNames($rosters,$get("league/$id/users")); }
                    catch (RuntimeException|JsonException|TypeError $e) { /* Keep the team even if names are unavailable. */ }
                }
                $teams[$id] = compact('leagueBoard','teamNames','mine','format','positions','dynasty','moves','draft') + [
                    'type'=>(int)($league['settings']['type']??0),'rules'=>leagueFormat($league),'scoring'=>$league['scoring_settings']??[],
                    'rosters'=>$byRoster,'reserve'=>$r['reserve']??[],'taxi'=>$r['taxi']??[],
                    'name'=>$league['name'],'season'=>$y,'record'=>implode('–',[
                    $record['wins']??0,$record['losses']??0,$record['ties']??0]),
                    'players'=>$r['players']??[],'starters'=>$r['starters']??[],'boards'=>$boards];
            }
        }
    }
    if (!$teams) throw new RuntimeException('No owned teams found');
    db()->beginTransaction();
    saveSnapshot('pick_history',$history);
    saveSnapshot('teams',compact('teams','off','year','account','state'));
    db()->commit();
    return count($teams).' teams';
}
