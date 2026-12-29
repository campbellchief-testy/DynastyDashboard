<?php
declare(strict_types=1);

// Render only the authenticated Teams snapshot. Never call Sleeper from this page.
$data=snapshot('teams');
$teams=$data['teams']??[];
$updated=query("SELECT updated FROM snapshots WHERE kind='teams'")->fetchColumn();
$off=!empty($data['off']);
$totals=[0,0,0];
$leaders=$firsts=$scheduled=0;
$needsRefresh=false;
foreach ($teams as $entry) {
    $board=$entry['leagueBoard']??[];
    $needsRefresh=$needsRefresh || !isset($board['standing']);
    $leaders+=(int)(($board['standing']['rank']??0)===1);
    $firsts+=(int)(($board['standing']['overall']??0)===1);
    $scheduled+=(int)!empty($board['fixture']);
    foreach (explode('–',$entry['record']??'') as $i=>$n) $totals[$i]+=(int)$n;
}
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
<section class="panel overview">
<table aria-label="My leagues">
<thead><tr><th>League</th><th>W–L–T</th><th>Division</th><th>Overall</th><th>Playoff status</th><th>Next fixture</th></tr></thead>
<tbody>
<?php foreach ($teams as $id=>$entry):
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
</tr>
<?php endforeach ?>
</tbody></table></section>
<p class="fine">Ranks use win percentage, then points for. Ties for first count as leads. Playoff rounds follow Sleeper’s bracket. Open a league for its full standings and matchups.</p>
<?php endif ?>
