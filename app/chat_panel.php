<details class="panel" id="chat" <?=(isset($_GET['chat']) || !empty($_SESSION['chat'][$id]) || isset($_SESSION['chatError']))?'open':''?>>
<summary>Ask about this roster</summary>
<div class="conversation">
<p class="fine">Questions, recent chat, roster, picks, prices and matched headlines are sent to OpenAI. API charges apply.</p>
<?php $messages=$_SESSION['chat'][$id]??[];
foreach ($messages as $index=>$msg): ?>
<?php if ($msg['role']==='user'): ?>
<article class="question"><small>You</small><p><?=h($msg['content'])?></p></article>
<?php else: ?>
<article class="adviser" <?=$index===array_key_last($messages)?'id="latest-answer"':''?>>
<small>Roster adviser</small><div class="adviser-copy"><?=adviserHtml($msg['content'])?></div>
</article>
<?php endif; endforeach ?>
<?php if (isset($_SESSION['chatError'])): ?><p role="alert" id="chat-error"><?=h($_SESSION['chatError'])?></p><?php unset($_SESSION['chatError']); endif ?>
<form method="post" data-adviser="Reviewing your roster"><?=token()?><input type="hidden" name="team" value="<?=h($id)?>">
<textarea required rows="2" aria-label="Roster question" name="question" maxlength="1200" placeholder="Who could I trade for a starting RB?"></textarea>
<div class="actions"><button name="ask">Ask adviser</button>
<button class="quiet" name="clear" formnovalidate>Clear chat</button></div>
</form>
</div>
</details>
