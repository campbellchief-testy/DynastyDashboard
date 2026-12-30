<?php
declare(strict_types=1);

function leagueFormat(array $league): string
{
    $type=match ((int)($league['settings']['type']??0)) {2=>'Dynasty',1=>'Keeper',default=>'Redraft'};
    $rec=(float)($league['scoring_settings']['rec']??0);
    $score=match ($rec) {0.0=>'Standard',0.5=>'Half-PPR',1.0=>'PPR',default=>"$rec PPR"};
    $slots=$league['roster_positions']??[];
    $idp=array_intersect($slots,['IDP_FLEX','DL','DE','DT','LB','DB','CB','S','ILB','OLB','EDGE','FS','SS']);
    return "$type · $score".($idp?' · IDP':'');
}

function bracketStage(array $game,int $last,bool $lower): string
{
    $place=(int)($game['p']??0);
    $round=(int)$game['r'];
    if ($lower) return 'Lower bracket · '.($place===1?'Final':"Round $round");
    return match (true) {
        $place===1=>'Championship', $place===3=>'Third place', $place===5=>'Fifth place',
        $place>0=>"Place $place", $last-$round===1=>'Semifinal', $last-$round===2=>'Quarterfinal',
        default=>"Playoffs · Round $round"
    };
}

function leagueRosterNames(array $rosters,array $users): array
{
    $owners=$names=[];
    foreach ($users as $user) {
        $owners[$user['user_id']]=trim($user['metadata']['team_name']??'')
            ?: trim($user['display_name']??'') ?: trim($user['username']??'');
    }
    foreach ($rosters as $roster) {
        $rid=(int)$roster['roster_id'];
        $names[$rid]=($owners[$roster['owner_id']??'']??'') ?: "Roster #$rid";
    }
    return $names;
}

function leagueBoard(array $league,array $rosters,array $state,int $mine,callable $get): array
{
    $settings=$league['settings']??[];
    $fetch=static function(string $path) use ($get,$league): array {
        try { return $get('league/'.$league['league_id'].'/'.$path)??[]; }
        catch (RuntimeException|JsonException|TypeError $e) { return []; }
    };
    $names=leagueRosterNames($rosters,$fetch('users'));
    $rows=$groups=[];
    foreach ($rosters as $r) {
        $id=(int)$r['roster_id'];
        $name=$names[$id];
        $s=$r['settings']??[];
        $w=$s['wins']??0; $l=$s['losses']??0; $t=$s['ties']??0;
        $pct=($w+0.5*$t)/max(1,$w+$l+$t);
        $record="{$w}–{$l}–{$t}";
        $pf=($s['fpts']??0)+($s['fpts_decimal']??0)/100;
        $pa=($s['fpts_against']??0)+($s['fpts_against_decimal']??0)/100;
        $div=(int)($s['division']??0);
        $rows[]=compact('id','name','pct','record','pf','pa','div');
    }
    usort($rows,fn($a,$b)=>[$b['pct'],$b['pf']]<=>[$a['pct'],$a['pf']]);
    $split=(int)($settings['divisions']??0)>1 || count(array_unique(array_column($rows,'div')))>1;
    $summary='';
    $standing=[];
    $overall=0;
    $previous=null;
    foreach ($rows as $i=>$row) {
        $d=$split?$row['div']:0;
        $division=$d ? (trim($league['metadata']["division_$d"]??'') ?: "Division $d") : ($split?'Unassigned':'League');
        $groups[$d]['name']=$division;
        $score=[$row['pct'],$row['pf']];
        if ($score!==$previous) $overall=$i+1;
        $previous=$score;
        $prior=$groups[$d]['rows']??[];
        $last=end($prior);
        $rank=$last && $last['overall']===$overall ? $last['rank'] : count($prior)+1;
        $groups[$d]['rows'][]=$row+compact('overall','rank');
        if ($row['id']===$mine) {
            $standing=['division'=>$split?$division:null,'rank'=>$split && $d?$rank:null,
                'overall'=>$overall,'size'=>count($rows)];
            $summary=($split?"$division #$rank · ":'')."League #$overall of ".count($rows);
        }
    }
    ksort($groups);
    $regular=($state['season_type']??'')==='regular';
    $week=(int)($regular?($state['week']??0):($settings['leg']??0));
    $start=(int)($settings['playoff_week_start']??0);
    $done=($league['status']??'')==='complete';
    $playoffs=($league['status']??'')==='post_season' || ($start>0 && $week>=$start && !empty($settings['playoff_teams']));
    $fixtures=$bracket=$stages=[];
    $fixture=null;
    $status=$done?'Season complete':($playoffs?'Round pending':'Regular season');
    $finish=null;
    $next=$done?'Season complete':'Awaiting matchup';
    $clock=$regular ? ($week?"NFL Week $week":'NFL week pending') : 'NFL postseason';
    if ($playoffs || $done) {
        foreach (['winners_bracket','losers_bracket'] as $key) {
            $games=$fetch($key);
            if (!$games) continue;
            $last=max(array_column($games,'r')?:[0]);
            foreach ($games as $g) {
                $stage=bracketStage($g,$last,$key==='losers_bracket');
                $a=$g['t1']??0; $b=$g['t2']??0;
                $winner=$g['w']??0;
                $label=static function($slot) use ($g,$names) {
                    $from=$g[$slot.'_from']??[];
                    return $names[$g[$slot]??0]??(isset($from['w'])?'Winner of game '.$from['w']:
                        (isset($from['l'])?'Loser of game '.$from['l']:'TBD'));
                };
                $bracket[]=['title'=>$stage.' · Game '.$g['m'],'a'=>$label('t1'),'b'=>$label('t2'),
                    'mine'=>in_array($mine,[$a,$b]),'result'=>$winner?'Won by '.($names[$winner]??$winner):''];
                if (!$winner && $a && $b) $stages[$a][$b]=$stages[$b][$a]=$stage;
                if ($stage==='Championship' && $winner) $next='Champion · '.($names[$winner]??$winner);
                if ($winner && in_array($mine,[$a,$b]) && $key==='winners_bracket' && !empty($g['p'])) {
                    $place=(int)$g['p']+($winner==$mine?0:1);
                    $finish=match ($place) {1=>'Champion',2=>'Runner-up',default=>"Finished #$place"};
                }
            }
        }
    }
    if (!$done && $week>=1 && $week<=18 && ($regular || $playoffs)) {
        $weeks=[$week];
        if ($regular && !$playoffs && $week<18 && (!$start || $week+1<$start)) $weeks[]=$week+1;
        foreach ($weeks as $wk) {
            $pairs=[];
            foreach ($fetch("matchups/$wk") as $m) {
                if (isset($m['matchup_id'])) $pairs[$m['matchup_id']][]=$m;
            }
            foreach ($pairs as $pair) {
                if (count($pair)!==2) continue;
                $a=$pair[0]['roster_id']; $b=$pair[1]['roster_id'];
                if (!isset($names[$a],$names[$b])) continue;
                $stage=$stages[$a][$b]??($playoffs?'Playoffs':'Regular season');
                if (!$regular && !isset($stages[$a][$b])) continue;
                $title="Week $wk · $stage";
                $ours=in_array($mine,[$a,$b]);
                $points=fn($m)=>$m['custom_points']??$m['points']??null;
                $result=$wk===$week && is_numeric($points($pair[0])) && is_numeric($points($pair[1]))
                    ? sprintf('%.2f – %.2f',$points($pair[0]),$points($pair[1])):'';
                if ($result==='0.00 – 0.00') $result='';
                $fixtures[]=['title'=>$title,'a'=>$names[$a],'b'=>$names[$b],'mine'=>$ours,'result'=>$result];
                if ($ours && !$fixture && !$finish) {
                    $opponent=$names[$a==$mine?$b:$a];
                    $fixture=['week'=>$wk,'opponent'=>$opponent];
                    $status=$playoffs && !isset($stages[$a][$b])?'Round pending':$stage;
                    $next="$title vs $opponent";
                }
            }
        }
    }
    if ($playoffs && $next==='Awaiting matchup') $next='Playoffs · Awaiting confirmed matchup';
    $spots=(int)($settings['playoff_teams']??0);
    $status=$finish??$status;
    return compact('standing','status','fixture','clock','groups','summary','fixtures','bracket','next','spots');
}
