<?php if ($chat): ?>
<details class="panel" id="chat" <?=(isset($_GET['chat']) || !empty($_SESSION['chat'][$id]) || isset($_SESSION['chatError']))?'open':''?>><summary>Ask about this roster</summary>
<p>Questions, recent chat, roster, picks, prices and matched headlines are sent to OpenAI. API charges apply.</p>
<?php foreach ($_SESSION['chat'][$id]??[] as $msg): ?>
<strong><?=$msg['role']==='user'?'You':'Adviser'?></strong><p class="answer"><?=h($msg['content'])?></p>
<?php endforeach ?>
<?php if (isset($_SESSION['chatError'])): ?><p role="alert"><?=h($_SESSION['chatError'])?></p><?php unset($_SESSION['chatError']); endif ?>
<form method="post"><?=token()?><input type="hidden" name="team" value="<?=h($id)?>">
<textarea aria-label="Roster question" name="question" maxlength="1200" placeholder="Who could I trade for a starting RB?"></textarea>
<button name="ask">Ask adviser</button> <button class="quiet" name="clear">Clear chat</button></form></details>
<?php endif ?>
