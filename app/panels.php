<?php if ($team['moves'] || !empty($history)): ?>
<details class="panel"><summary>Pick trades · <?=count($team['moves'])?> current</summary>
<?php foreach ($team['moves'] as $key=>$move): ?>
<div class="row"><strong><?=h($key)?></strong><?=h($move)?></div>
<?php endforeach ?>
<h2>Observed changes</h2>
<?php foreach (array_reverse($history) as [$date,$key,$move]): ?>
<div class="row"><span><?=gmdate('Y-m-d',$date)?></span><?=h($key)?> · <?=h($move)?></div>
<?php endforeach ?></details>
<?php endif ?>
<?php if ($team['dynasty']): ?>
<section class="panel"><small>Dynasty · <?=h(strtoupper($team['format']))?></small><h2>Roster decisions</h2>
<?php if (!$directory): ?><p>Refresh trade values for a current shortlist.</p>
<?php elseif (!$ideas): ?><p>No bench cuts or close value matches meet the depth criteria.</p><?php endif ?>
<?php foreach ($ideas as $kind=>$card): ?>
<div class="row"><b><?=['drop'=>'Consider dropping','shop'=>'Shop','target'=>'Target'][$kind]?></b>
<strong><?=h($card['name'])?> · <?=h($card['position'])?></strong>
<?=$kind==='target'?'Roster '.h($card['roster']):''?>
<span><?=h(priceLabel($card))?></span>
<?php if (defined('DASHBOARD_MOUNT')): ?><a href="<?=h(tradeLink($card['id'],$team['format'],$id))?>">Explore trade ↗</a><?php endif ?></div>
<?php endforeach ?>
<?php if (isset($ideas['shop'])): ?><p>Trade bench depth for a thinner position. Start near the listed values and check the latest news before offering.</p><?php endif ?>
<?php if (isset($ideas['drop'])): ?><p>Only cut this waiver-tier reserve if you need space and have a better replacement.</p><?php endif ?>
</section>
<?php endif ?>
<?php if ($chat): ?>
<details class="panel" id="chat" <?=(!empty($_SESSION['chat'][$id]) || isset($_SESSION['chatError']))?'open':''?>><summary>Ask about this roster</summary>
<p>Questions, recent chat, roster, picks, prices and matched headlines are sent to OpenAI. API charges apply.</p>
<?php foreach ($_SESSION['chat'][$id]??[] as $msg): ?>
<strong><?=$msg['role']==='user'?'You':'Adviser'?></strong><p class="answer"><?=h($msg['content'])?></p>
<?php endforeach ?>
<?php if (isset($_SESSION['chatError'])): ?><p role="alert"><?=h($_SESSION['chatError'])?></p><?php unset($_SESSION['chatError']); endif ?>
<form method="post"><?=token()?><input type="hidden" name="team" value="<?=h($id)?>">
<textarea aria-label="Roster question" name="question" maxlength="1200" placeholder="Who could I trade for a starting RB?"></textarea>
<button name="ask">Ask adviser</button> <button class="quiet" name="clear">Clear chat</button></form></details>
<?php endif ?>
