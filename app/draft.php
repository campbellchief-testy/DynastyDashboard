<?php
declare(strict_types=1);
require_once __DIR__.'/draft_needs.php';
$draft=$team['draft']??[];
$draftYear=$draft['year']??($data['off']?$data['year']:$data['year']+1);
$needs=draftNeeds($team,$players,$directory);
$teamNames=[];
foreach ($team['leagueBoard']['groups']??[] as $group) {
    foreach ($group['rows'] as $standing) $teamNames[$standing['id']]=$standing['name'];
}
$rosterName=fn($rid)=>$teamNames[$rid]??"roster #$rid";
$changes=$draft['changes']??[];
$boards=$team['boards']??[];
?>
<section class="panel draft" id="draft">
<div class="section-heading"><h2><?=h($draftYear)?> draft capital</h2>
<span class="count-pill"><?=h($team['rules']??'Draft plan')?></span></div>
<?php if (!$draft): ?><p>Refresh Teams and picks in Admin to update draft ownership.</p>
<?php elseif ($draft['note']): ?><p><?=h($draft['note'])?></p><?php endif ?>
<?php foreach ($boards as $board): ?>
<small><?=h($board['title'])?> · <?=count($board['picks'])?> held</small>
<div class="actions">
<?php if (!$board['picks']): ?><p>No remaining picks.</p><?php endif ?>
<?php foreach ($board['picks'] as $pick): $own=$pick['own']??($pick['from']==='Own'); ?>
<div class="pick <?=$own?'':'acquired'?>"><b><?=h($pick['slot']?sprintf('%d.%02d',$pick['round'],$pick['slot']):'R'.$pick['round'].' · TBD')?></b>
<?=h(isset($pick['origin']) && !$own?'Via '.$rosterName($pick['origin']):$pick['from'])?></div>
<?php endforeach ?></div>
<?php endforeach ?>
<?php if ($changes): ?>
<?php foreach (array_unique(array_column($changes,'year')) as $changeYear): ?>
<div class="draft-moves"><small><?=(int)$changeYear?> trades</small>
<?php foreach ($changes as $move): if ($move['year']!==$changeYear) continue; ?>
<span class="<?=$move['incoming']?'received':'sent'?>"><?=h('R'.$move['round'])?> · <?=h(($move['incoming']?'Received · originally ':'Traded away · now with ').$rosterName($move['roster']))?></span>
<?php endforeach ?></div>
<?php endforeach ?>
<?php elseif ($draft): ?><p class="fine">No future pick trades listed.</p><?php endif ?>
<?php if ($team['moves'] || $history): ?>
<details><summary>Pick trades and history</summary>
<?php foreach ($team['moves'] as $key=>$move): ?>
<div class="row"><strong><?=h($key)?></strong><?=h($move)?></div>
<?php endforeach ?>
<h3>Observed changes</h3>
<?php foreach (array_reverse($history) as [$date,$key,$move]): ?>
<div class="row"><span><?=gmdate('Y-m-d',$date)?></span><?=h($key)?> · <?=h($move)?></div>
<?php endforeach ?></details>
<?php endif ?>
<div class="draft-plan">
<?php $early=earlyPicks($team);
foreach ($early['rounds'] as $round=>$selection):
    $count=$selection['count'];
    $known=$early['known'];
    $need=$needs[$round-1]??null;
    $projected=$early['projected'];
    $held=$known?($count===0?'No pick held':($count===1?'1 pick':"$count picks")):'Ownership pending';
    if ($projected) $held.=' · projected';
?>
<article><small>Round <?=$round?> · <?=h($held)?></small>
<?php if ($need): ?>
<h3><?=h($need['pos'])?> · <?=($known && !$count)?'Without a pick':($round===1?'First priority':'Depth priority')?></h3>
<p><?=h($need['why'])?> <?php if ($need['pos']==='Best value'): ?><?=($known && !$count)?'Keep your other picks unless a clear bargain emerges.':'Take the best prospect available or trade down for an extra pick.'?><?php else: ?><?=($known && !$count)?'Use trades or waivers to find':($count>1?'Use one pick on':'Look for')?> <?=h($need['target'])?>.<?php endif ?></p>
<?php else: ?><p><?=!$needs?'Refresh the player directory to assess roster depth.':'Take the best available value or consider trading down.'?></p><?php endif ?>
</article>
<?php endforeach ?>
</div>
<p class="fine">Depth estimates use lineup slots, scoring and available player values. Projected picks assume the same draft length next year. TBD means the slot is unknown.</p>
<?php if ($chat): ?><form method="post" data-adviser="Building your draft plan"><?=token()?><input type="hidden" name="team" value="<?=h($id)?>">
<button class="quiet" name="question" value="Give me a short next-season draft plan for rounds one and two. Use my actual picks, trades, scoring and roster depth. If I lack a pick, suggest an alternative. Distinguish projected ownership and avoid guessing slots or prospects.">Ask AI for a draft plan ↗</button> <span class="fine">API charges apply</span></form><?php endif ?>
</section>
