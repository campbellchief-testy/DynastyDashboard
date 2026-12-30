<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require __DIR__.'/../app/sleeper.php';
require __DIR__.'/../app/roster.php';
require __DIR__.'/../app/draft_needs.php';
function verifyDraft(bool $ok): void {
    if (!$ok) throw new RuntimeException('Draft check failed at '.debug_backtrace()[0]['line']);
}
$league=['league_id'=>'77','settings'=>['draft_rounds'=>3,'type'=>2]];
$rosters=[['roster_id'=>1,'owner_id'=>'100'],['roster_id'=>2,'owner_id'=>'200']];
$trades=[
    ['season'=>'2027','round'=>1,'roster_id'=>1,'owner_id'=>2],
    ['season'=>'2027','round'=>2,'roster_id'=>2,'owner_id'=>1],
    ['season'=>'2026','round'=>1,'roster_id'=>2,'owner_id'=>1],
    ['season'=>'2028','round'=>3,'roster_id'=>1,'owner_id'=>2],
];
$empty=fn($path)=>[];
$plan=upcomingDraft($league,$rosters,$trades,1,2027,$empty);
$board=$plan['boards'][0];
verifyDraft($board['projected'] && array_column($board['picks'],'round')===[2,2,3]);
verifyDraft(array_column($board['picks'],'own')===[true,false,true]);
verifyDraft(array_column($plan['changes'],'year')===[2027,2027,2028]);
$redraft=upcomingDraft(['league_id'=>'88','settings'=>['type'=>0]],$rosters,[],1,2027,$empty);
verifyDraft(!$redraft['boards'] && str_contains($redraft['note'],'2027'));
$live=fn($path)=>match($path) {
    'league/77/drafts'=>[['draft_id'=>'D','season'=>'2027','status'=>'drafting','settings'=>['rounds'=>3],
        'slot_to_roster_id'=>[1=>1,2=>2],'type'=>'snake']],
    'draft/D/traded_picks'=>[['round'=>3,'roster_id'=>1,'owner_id'=>2]],
    'draft/D/picks'=>[['round'=>2,'draft_slot'=>2]],
};
$remaining=upcomingDraft($league,$rosters,$trades,1,2027,$live);
verifyDraft(array_column($remaining['boards'][0]['picks'],'slot')===[2]);
$failure=upcomingDraft($league,$rosters,$trades,1,2027,fn($path)=>throw new RuntimeException());
verifyDraft(!$failure['boards'] && $failure['note'] && count($failure['changes'])===3);
$team=['positions'=>['QB','SUPER_FLEX','WR','WR'],'dynasty'=>true,'format'=>'sf','boards'=>[$board],
    'draft'=>array_diff_key($plan,['boards'=>true]),'moves'=>[],'rules'=>'Dynasty','mine'=>1,'rosters'=>[]];
$players=[['pos'=>'QB','role'=>'Starter'],['pos'=>'QB','role'=>'Taxi'],['pos'=>'WR','role'=>'Starter'],['pos'=>'WR','role'=>'Starter']];
verifyDraft(draftNeeds($team,$players)[0]['pos']==='QB');
verifyDraft(draftNeeds(['type'=>0,'format'=>'1qb','scoring'=>['rec'=>1]]+$team,[])[0]['pos']==='WR');
$history=$directory=[];
$chat=false;
$data=['off'=>false,'year'=>2026];
function h($text): string { return htmlspecialchars((string)$text); }
ob_start();
require __DIR__.'/../app/draft.php';
$html=ob_get_clean();
verifyDraft(str_contains($html,'No pick held') && str_contains($html,'2 picks') && str_contains($html,'Use trades or waivers'));
echo "Draft plan tests passed.\n";
