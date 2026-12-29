<?php
declare(strict_types=1);

function directoryValues(): array
{
    $path=(getenv('DASHBOARD_DATA_DIR') ?: dirname(__DIR__)).'/player_directory.json';
    if (!is_file($path) || filemtime($path)<time()-14*86400) return [];
    return json_decode(file_get_contents($path),true) ?: [];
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
    return $ideas;
}
