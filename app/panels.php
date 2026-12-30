<?php if ($team['dynasty']): ?>
<section class="panel"><small>Dynasty · <?=h(strtoupper($team['format']))?></small><h2>Roster decisions</h2>
<?php if (!$directory): ?><p>Refresh trade values for a current shortlist.</p>
<?php elseif (!$ideas): ?><p>No bench cuts or close value matches meet the depth criteria.</p><?php endif ?>
<?php foreach ($ideas as $kind=>$card): ?>
<div class="row"><b><?=['drop'=>'Consider dropping','shop'=>'Shop','target'=>'Target'][$kind]?></b>
<strong><?=h($card['name'])?> · <?=h($card['position'])?></strong>
<?php if ($kind==='target'): ?><span>From <?=h($card['team_name'])?></span><?php endif ?>
<span><?=h(priceLabel($card))?></span>
<?php if (defined('DASHBOARD_MOUNT')): ?><a href="<?=h(tradeLink($card['id'],$team['format'],$id))?>">Explore trade ↗</a><?php endif ?></div>
<?php endforeach ?>
<?php if (isset($ideas['shop'])): ?><p>Trade bench depth for a thinner position. Start near the listed values and check the latest news before offering.</p><?php endif ?>
<?php if (isset($ideas['drop'])): ?><p>Only cut this waiver-tier reserve if you need space and have a better replacement.</p><?php endif ?>
</section>
<?php endif ?>
