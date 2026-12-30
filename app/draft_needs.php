<?php
declare(strict_types=1);

// Rank positional depth, not individual prospects. Flexible slots add demand
// without counting the same player as a starter at several positions.
function draftNeeds(array $team,array $players,array $directory=[]): array
{
    $slots=array_count_values($team['positions']);
    $rec=(float)($team['scoring']['rec']??0);
    $sf=$team['format']==='sf';
    $receivers=$rec>=1;
    $profiles=[
        'QB'=>[$sf?2:1,'a quarterback with a clear starting job'],
        'RB'=>[$receivers?1:2,$receivers?'a receiving back with a path to carries':'a back with goal-line work'],
        'WR'=>[$receivers?2:1,$receivers?'a receiver who can earn steady targets':'a receiver with touchdown upside'],
        'TE'=>[1,($team['scoring']['bonus_rec_te']??0)>0?'a pass-catching tight end for the TE premium':'a tight end who runs routes regularly'],
    ];
    if (($team['type']??($team['dynasty']?2:0))===0) {
        // Redraft rosters reset. Do not carry a current depth gap into the new draft.
        $order=$receivers?['WR','RB']:['RB','WR'];
        if ($sf) array_unshift($order,'QB');
        $out=[];
        foreach ($order as $pos) {
            if (empty($slots[$pos]) && !($pos==='QB' && $sf) && empty($slots['FLEX'])) continue;
            $out[]=['pos'=>$pos,'why'=>'Redraft resets your roster. '.($pos==='QB'?'Secure a starter for the extra QB slot.':"This league awards $rec points per reception."),'target'=>$profiles[$pos][1]];
        }
        return $out;
    }
    if (!$players || !array_filter($players,fn($p)=>!empty($p['pos']))) return [];
    $groups=['DL'=>['DL','DE','DT','EDGE'],'LB'=>['LB','ILB','OLB'],'DB'=>['DB','S','CB','SS','FS']];
    foreach ($groups as $pos=>$aliases) {
        $profiles[$pos]=[0,match ($pos) {'DL'=>'a high-snap pass rusher','LB'=>'an every-down linebacker',default=>'a defensive back with reliable tackle volume'}];
    }
    $needs=[];
    $market=[];
    foreach ($team['rosters']??[] as $rid=>$ids) {
        foreach ($ids as $pid) {
            $p=$directory[$pid]??[];
            $value=$p['values'][$team['format']]['value']??0;
            if ($value>0) $market[$p['position']??''][$rid][]=(float)$value;
        }
    }
    foreach ($profiles as $pos=>[$weight,$target]) {
        $aliases=$groups[$pos]??[$pos];
        $required=array_sum(array_intersect_key($slots,array_flip($aliases)));
        if ($pos==='QB') $required+=$slots['SUPER_FLEX']??0;
        $flex=isset($groups[$pos])?($slots['IDP_FLEX']??0):0;
        if (in_array($pos,['RB','WR','TE'])) $flex+=$slots['FLEX']??0;
        if (in_array($pos,['RB','WR'])) $flex+=$slots['WRRB_FLEX']??0;
        if (in_array($pos,['TE','WR'])) $flex+=$slots['REC_FLEX']??0;
        if (!$required && !$flex) continue;
        $depth=$stash=$low=0;
        foreach ($players as $player) {
            if (!in_array($player['pos'],$aliases,true)) continue;
            if (in_array($player['role'],['IR','Taxi'],true)) { $stash++; continue; }
            $depth++;
            if (($player['value']['tier']??'')==='Waiver / Deep Stash') $low++;
        }
        $goal=$required+1+(int)ceil($flex/3);
        $score=max(-0.25,($goal-$depth)/$goal)+0.12*$weight+0.25*$low/max(1,$depth);
        if ($depth<$required) $score+=1;
        if ($pos==='QB') $score+=$sf?0.3:-0.45;
        if ($pos==='TE') $score+=($team['scoring']['bonus_rec_te']??0)>0?0.2:-0.3;
        if (isset($groups[$pos])) $score-=0.55;
        $label=$pos==='QB' && $sf?'QB / Superflex':'fixed';
        $why="$depth active for $required $label ".($required===1?'slot':'slots');
        if ($flex) $why.=" and $flex shared flex";
        if ($stash) $why.=". $stash on IR or taxi";
        if ($low) $why.=". $low at waiver value";
        $why.='.';
        // Compare each roster's best starting group, using the same format and
        // only positions where most teams have a full set of prices.
        $totals=[];
        foreach ($market[$pos]??[] as $rid=>$prices) {
            if (!$required || count($prices)<$required) continue;
            rsort($prices,SORT_NUMERIC);
            $totals[$rid]=array_sum(array_slice($prices,0,$required));
        }
        if (isset($totals[$team['mine']]) && count($totals)>=max(4,count($team['rosters'])*0.75)) {
            $mine=$totals[$team['mine']];
            $rank=1+count(array_filter($totals,fn($v)=>$v>$mine));
            $score+=($rank-1)/(count($totals)-1)-0.5;
            $why.=" Top $pos group ranks #$rank of ".count($totals)." by trade value.";
        }
        $needs[]=compact('pos','why','target','score');
    }
    usort($needs,fn($a,$b)=>$b['score']<=>$a['score']);
    if ($needs && $needs[0]['score']<=0) {
        array_unshift($needs,['pos'=>'Best value','why'=>'Your lineup has depth across the key positions. Avoid forcing a fit.',
            'target'=>'the best prospect available or trade down for an extra pick']);
    }
    return $needs;
}

// Count remaining selections, including replacements acquired for a traded pick.
// Missing boards and partial syncs cannot establish that a round is empty.
function earlyPicks(array $team): array
{
    $boards=$team['boards']??[];
    $draft=$team['draft']??[];
    $year=$draft['year']??($boards[0]['year']??null);
    $known=$boards && empty($draft['note']);
    $projected=false;
    $rounds=[];
    foreach ([1,2] as $round) {
        $rounds[$round]=['count'=>0,'acquired'=>0,'slots'=>[],'traded'=>false];
    }
    foreach ($boards as $board) {
        $projected=$projected || !empty($board['projected']);
        foreach ($board['picks'] as $pick) {
            $r=(int)$pick['round'];
            if (!isset($rounds[$r])) continue;
            $rounds[$r]['count']++;
            if (!($pick['own']??(($pick['from']??'Own')==='Own'))) $rounds[$r]['acquired']++;
            if (!empty($pick['slot'])) $rounds[$r]['slots'][]=sprintf('%d.%02d',$r,$pick['slot']);
        }
    }
    foreach ($draft['changes']??[] as $change) {
        if ($change['year']==$year && !$change['incoming'] && isset($rounds[$change['round']])) {
            $rounds[$change['round']]['traded']=true;
        }
    }
    return compact('year','known','projected','rounds');
}
