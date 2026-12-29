<?php
declare(strict_types=1);

// The Python agent uses the same permissions, pause state and ranking as PHP.
if (PHP_SAPI!=='cli') exit;
require __DIR__.'/core.php';
$news=snapshot('news');
if (!$news) throw new RuntimeException('Refresh local news first');
echo json_encode(['items'=>newsForUse('Roster AI'),'status'=>$news['status']],JSON_THROW_ON_ERROR);
