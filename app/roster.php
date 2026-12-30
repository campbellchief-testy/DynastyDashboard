<?php
declare(strict_types=1);

function readAgentData(string $file): array
{
    $path=(getenv('DASHBOARD_DATA_DIR') ?: dirname(__DIR__)).'/'.$file;
    if (!is_file($path) || !is_readable($path)) return [];
    $data=json_decode((string)file_get_contents($path),true);
    return is_array($data) ? $data : [];
}

function rosterReview(string $league,array $team): array
{
    if (!ctype_digit($league)) return [];
    $snapshot=readAgentData("league_snapshots/$league.json");
    $review=$snapshot['review']??[];
    if (!$review || ($review['username']??null)!==config()['username'] ||
        (string)($snapshot['league']['id']??'')!==$league ||
        (string)($snapshot['league']['season']??'')!==(string)$team['season']) return [];
    $roster=array_column($snapshot['roster']??[],'id');
    if (array_diff($team['players'],$roster) || array_diff($roster,$team['players'])) {
        return ['source'=>'changed'];
    }
    return $review;
}

// Use the same threshold rule as the Python agent, including for old numeric tiers.
function roundTier(float $value,array $chart): ?string
{
    if ($value<=0 || !$chart) return null;
    foreach ($chart as $tier) {
        if ($value>=$tier['min_value']) return $tier['label'];
    }
    return 'Waiver / Deep Stash';
}

function priceLabel(?array $price): string
{
    $tier=$price['tier']??null;
    if (!$tier || is_numeric($tier) || ($price['value']??0)<=0) return 'Unpriced';
    if ($tier==='Waiver / Deep Stash') $tier=$price['floor']??'Below pick range';
    elseif ($tier==='Elite') $tier='1.01 or more';
    return $tier.(($price['source']??'')==='fantasypros_estimate'?' est.':'');
}

function directoryValues(): array
{
    $path=(getenv('DASHBOARD_DATA_DIR') ?: dirname(__DIR__)).'/player_directory.json';
    if (!is_file($path) || filemtime($path)<time()-14*86400) return [];
    $directory=readAgentData('player_directory.json');
    $formats=readAgentData('trade_values.json')['formats']??[];
    foreach ($formats as $fmt=>$data) {
        $chart=$data['tier_chart']??[];
        if (!$chart) continue;
        $floor='Below '.lcfirst(end($chart)['label']);
        foreach ($directory as &$player) {
            if (!isset($player['values'][$fmt])) continue;
            $price=&$player['values'][$fmt];
            $price['tier']=roundTier((float)$price['value'],$chart);
            if ($price['tier']==='Waiver / Deep Stash') $price['floor']=$floor;
            unset($price);
        }
        unset($player);
    }
    return $directory;
}

function rosterLabel(array $team,int|string $rid): string
{
    if (!empty($team['teamNames'][$rid])) return $team['teamNames'][$rid];
    foreach ($team['leagueBoard']['groups']??[] as $group) {
        foreach ($group['rows'] as $row) {
            if ((string)$row['id']===(string)$rid && !empty($row['name'])) return $row['name'];
        }
    }
    return "Roster #$rid";
}

// Conservative shortlist. No transactions are submitted to Sleeper.
function shortlist(array $team,array $directory): array
{
    if (!$team['dynasty'] || !$directory) return [];
    $format=$team['format'];
    $depth=$bench=$targets=[];
    $protected=array_merge($team['starters'],$team['reserve'],$team['taxi']);
    foreach ($team['rosters'] as $rid=>$ids) {
        foreach ($ids as $id) {
            $player=$directory[$id]??null;
            $pos=$player['position']??'';
            if (!in_array($pos,['QB','RB','WR','TE'])) continue;
            $mine=$rid==$team['mine'];
            if ($mine && !in_array($id,$team['reserve']) && !in_array($id,$team['taxi'])) {
                $depth[$pos]=($depth[$pos]??0)+1;
            }
            $price=$player['values'][$format]??[];
            if (($price['value']??0)<=0 || ($price['source']??'unranked')==='unranked') continue;
            $card=['id'=>(string)$id,'name'=>$player['name'],'position'=>$pos,'roster'=>$rid]+$price;
            if (!$mine) $targets[]=$card;
            elseif (!in_array($id,$protected)) $bench[]=$card;
        }
    }
    $needs=['QB'=>$format==='sf'?2:1,'RB'=>2,'WR'=>2,'TE'=>1];
    $slots=array_count_values($team['positions']);
    foreach ($needs as $pos=>$n) $needs[$pos]=max($n,$slots[$pos]??0);
    $surplus=fn($pos)=>($depth[$pos]??0)-$needs[$pos];
    $bench=array_filter($bench,fn($p)=>$surplus($p['position'])>=2);
    usort($bench,fn($a,$b)=>$a['value']<=>$b['value']);
    $ideas=[];
    foreach ($bench as $p) {
        if ($p['source']==='rosteraudit' && preg_match('/waiver|deep stash/i',$p['tier']??'')) {
            $ideas['drop']=$p;
            break;
        }
    }
    $best=INF;
    foreach ($bench as $sell) {
        if ($sell===($ideas['drop']??null)) continue;
        foreach ($targets as $buy) {
            $gap=abs($buy['value']/$sell['value']-1);
            if ($gap>0.15 || $surplus($buy['position'])>=$surplus($sell['position'])) continue;
            $score=$surplus($buy['position'])+$gap;
            if ($score<$best) {
                $best=$score;
                $ideas['shop']=$sell;
                $ideas['target']=$buy;
            }
        }
    }
    if (isset($ideas['target'])) {
        $ideas['target']['team_name']=rosterLabel($team,$ideas['target']['roster']);
    }
    return $ideas;
}

function tradeLink(string $pid,string $format,string $team): string
{
    return 'trade_calculator.php?'.http_build_query(['player'=>$pid,'format'=>$format,'team'=>$team]);
}

// One indexed lookup per league, shared by the overview and team page.
function rosterPlayers(array $team,array $directory): array
{
    $ids=$team['players']??[];
    if (!$ids) return [];
    $marks=implode(',',array_fill(0,count($ids),'?'));
    $rows=[];
    foreach (query("SELECT * FROM players WHERE id IN ($marks)",array_values($ids)) as $row) {
        $rows[$row['id']]=$row;
    }
    $players=[];
    foreach ($ids as $pid) {
        $p=$rows[$pid]??['name'=>"Player $pid",'team'=>'','pos'=>'','status'=>''];
        $p['id']=(string)$pid;
        $p['starter']=in_array($pid,$team['starters']??[]);
        $p['value']=!empty($team['dynasty']) ? ($directory[$pid]['values'][$team['format']]??null) : null;
        $p['role']=in_array($pid,$team['reserve']??[])?'IR':(in_array($pid,$team['taxi']??[])?'Taxi':($p['starter']?'Starter':'Bench'));
        $players[]=$p;
    }
    return $players;
}
