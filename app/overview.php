<?php
declare(strict_types=1);

require_once __DIR__.'/draft_needs.php';

// Render only the authenticated Teams snapshot. Never call Sleeper from this page.
$data=snapshot('teams');
$teams=$data['teams']??[];
$updated=query("SELECT updated FROM snapshots WHERE kind='teams'")->fetchColumn();
$off=!empty($data['off']);
$totals=[0,0,0];
$leaders=$firsts=$scheduled=0;
$needsRefresh=false;
$directory=$teams?directoryValues():[];
$plans=$draftTotals=$priorities=[];
$pending=0;
foreach ($teams as $id=>$entry) {
    $early=earlyPicks($entry);
    $needs=isset($entry['positions'],$entry['dynasty'],$entry['format'])
        ? array_slice(draftNeeds($entry,rosterPlayers($entry,$directory),$directory),0,2) : [];
    $plans[$id]=[$early,$needs];
    if ($early['known']) {
        $year=$early['year']??'Next draft';
        $draftTotals[$year]??=[1=>0,2=>0,'leagues'=>0,'projected'=>0];
        $draftTotals[$year]['leagues']++;
        $draftTotals[$year]['projected']+=(int)$early['projected'];
        foreach ($early['rounds'] as $round=>$selection) $draftTotals[$year][$round]+=$selection['count'];
    } else $pending++;
    foreach ($needs as $need) {
        $pos=$need['pos'];
        if ($pos!=='Best value') $priorities[$pos]=($priorities[$pos]??0)+1;
    }
    $board=$entry['leagueBoard']??[];
    $needsRefresh=$needsRefresh || !isset($board['standing']);
    $leaders+=(int)(($board['standing']['rank']??0)===1);
    $firsts+=(int)(($board['standing']['overall']??0)===1);
    $scheduled+=(int)!empty($board['fixture']);
    foreach (explode('–',$entry['record']??'') as $i=>$n) $totals[$i]+=(int)$n;
}
arsort($priorities);
ksort($draftTotals);
uasort($teams,static function($a,$b) {
    // Put confirmed championship fixtures first, then order by league name.
    $final=static fn($team)=>($team['leagueBoard']['status']??'')==='Championship';
    return ($final($b)<=>$final($a)) ?: strnatcasecmp($a['name'],$b['name']);
});
$week=(int)($data['state']['week']??0);
$phase=$off?'Offseason':(($data['state']['season_type']??'')==='regular' && $week?"NFL Week $week":'');
?>
<section class="hero team-heading">
<div><p class="eyebrow"><?=h($data['year']??'')?> <?=h($phase)?> · <?=count($teams)?> leagues</p>
<h1>League overview</h1></div>
<?php if ($updated): ?><small>Updated <?=gmdate('M j, H:i',(int)$updated)?> UTC</small><?php endif ?>
</section>
<?php if (!$teams): ?><p>Run Teams and picks in Admin to load your leagues.</p>
<?php else: ?>
<?php if (!$off): ?>
<section class="statline">
<div><small>Combined W–L–T</small><strong><?=implode('–',$totals)?></strong></div>
<div><small>Division leads</small><strong><?=$needsRefresh?'—':$leaders?></strong></div>
<div><small>League leads</small><strong><?=$needsRefresh?'—':$firsts?></strong></div>
<div><small>Confirmed fixtures</small><strong><?=$needsRefresh?'—':$scheduled?></strong></div>
</section>
<?php if ($needsRefresh): ?><p>Refresh Teams and picks in Admin to populate missing standings and fixtures.</p><?php endif ?>
<?php endif ?>
<section class="panel draft-summary" aria-label="Draft summary">
<div><small>Early picks</small>
<?php foreach ($draftTotals as $year=>$counts): ?>
<div><strong><?=h($year)?></strong> · <?=$counts[1]?> <?=$counts[1]===1?'first':'firsts'?> · <?=$counts[2]?> <?=$counts[2]===1?'second':'seconds'?>
<span>Across <?=$counts['leagues']?> <?=$counts['leagues']===1?'league':'leagues'?> · <?=$counts['projected']?> projected</span></div>
<?php endforeach ?>
<?php if ($pending): ?><span>Ownership pending in <?=$pending?> <?= $pending===1?'league':'leagues'?> · excluded from totals</span><?php endif ?>
</div>
<div><small>Most common needs · teams</small>
<?php if (!$priorities): ?><span>No positional needs ranked yet</span><?php endif ?>
<?php foreach (array_slice($priorities,0,3,true) as $pos=>$frequency): ?>
<b><?=h($pos)?> <strong><?=$frequency?></strong></b>
<?php endforeach ?></div>
</section>
<section class="panel overview">
<table aria-label="My leagues">
<thead><tr><th>League</th><th>W–L–T</th><th>Division</th><th>Overall</th><th>Playoff status</th><th>Next fixture</th><th>Early picks</th><th>Top needs</th></tr></thead>
<tbody>
<?php foreach ($teams as $id=>$entry):
    [$early,$needs]=$plans[$id];
    $board=$entry['leagueBoard']??[];
    $standing=$board['standing']??[];
    $fixture=$board['fixture']??null;
    $status=$off?'Offseason':($board['status']??'Pending');
    $closed=$off || in_array($status,['Season complete','Champion','Runner-up'],true) || str_starts_with($status,'Finished #');
?>
<tr>
<th scope="row"><a href="?team=<?=rawurlencode((string)$id)?>"><?=h($entry['name'])?> ↗</a>
<span><?=h($entry['rules']??($entry['dynasty']?'Dynasty':'Redraft'))?> · <?=($entry['format']??'')==='sf'?'Superflex':'1QB'?></span></th>
<td data-label="W–L–T"><?=h($entry['record']??'—')?></td>
<td data-label="Division"><?=h($standing['division']??($standing?'No divisions':'—'))?><?=isset($standing['rank'])?' #'.(int)$standing['rank']:''?></td>
<td data-label="Overall" class="<?=($standing['overall']??0)===1?'leader':''?>"><?=$standing?'#'.(int)$standing['overall'].' of '.(int)$standing['size']:'—'?></td>
<td data-label="Playoff status"><b class="<?=in_array($status,['Championship','Champion'],true)?'finalist':''?>"><?=h($status)?></b></td>
<td data-label="Next fixture"><?=h($fixture?'W'.$fixture['week'].' vs '.$fixture['opponent']:($closed?'—':'Awaiting matchup'))?></td>
<td data-label="Early picks" class="rounds">
<a href="?team=<?=rawurlencode((string)$id)?>#draft">
<?php if (!$early['known']): ?>Pending
<?php else: ?>
<?php foreach ($early['rounds'] as $round=>$selection):
    $count=$selection['count'];
    $got=$selection['acquired'];
    $label=$count ? ($count===1?'1 pick':"$count picks") : ($selection['traded']?'Traded':'None');
    $slotted=$count && count($selection['slots'])===$count;
    if ($slotted) $label=implode(', ',$selection['slots']);
    if ($count===1 && !$slotted) $label=$got?'Acquired':'Own';
    elseif ($got) $label.=$count===1?' · acquired':" · $got acquired";
?>
<span class="<?=$got?'received':(!$count?'sent':'')?>">R<?=$round?> · <?=h($label)?></span>
<?php endforeach ?>
<?php endif ?>
<em><?=h($early['year']??'')?><?=$early['projected']?' projected':''?></em>
</a></td>
<td data-label="Top needs" class="needs">
<?php if (!$needs): ?>Pending<?php endif ?>
<?php foreach ($needs as $need): ?><b title="<?=h($need['why'])?>"><?=h($need['pos'])?></b> <?php endforeach ?>
</td>
</tr>
<?php endforeach ?>
</tbody></table></section>
<p class="fine">Ranks use win percentage, then points for. Ties for first count as leads. Playoff rounds follow Sleeper’s bracket. Select early picks to see the full draft plan. Needs follow the first two round recommendations. Redraft priorities assume a fresh roster.</p>
<?php endif ?>
