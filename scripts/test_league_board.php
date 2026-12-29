<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require __DIR__.'/../app/fixtures.php';
function verifyBoard(bool $ok): void {
    if (!$ok) throw new RuntimeException('Failed league board assertion at '.debug_backtrace()[0]['line']);
}
$league=['league_id'=>'11','status'=>'post_season','settings'=>['divisions'=>2,'playoff_teams'=>6,'playoff_week_start'=>14,
    'type'=>2,'leg'=>17],'metadata'=>['division_1'=>'Eastern','division_2'=>'Western'],
    'scoring_settings'=>['rec'=>1],'roster_positions'=>['QB','LB']];
verifyBoard(leagueFormat($league)==='Dynasty · PPR · IDP');
verifyBoard(leagueFormat(['roster_positions'=>['DEF'],'scoring_settings'=>['rec'=>0.5]])==='Redraft · Half-PPR');
verifyBoard(leagueFormat(['settings'=>['type'=>1]])==='Keeper · Standard');
$rows=[];
foreach ([1,2,3,4] as $id) {
    $rows[]=['roster_id'=>$id,'owner_id'=>$id,'settings'=>['division'=>$id<3?1:2,
        'wins'=>5,'losses'=>4,'ties'=>1,'fpts'=>100,'fpts_decimal'=>$id]];
}
$get=fn($path)=>match($path) {
    'league/11/users'=>[['user_id'=>3,'metadata'=>['team_name'=>'West']]],
    'league/11/matchups/17'=>[['roster_id'=>1,'matchup_id'=>1],['roster_id'=>3,'matchup_id'=>1],
        ['roster_id'=>2,'matchup_id'=>null],['roster_id'=>4,'matchup_id'=>null]],
    'league/11/winners_bracket'=>[['r'=>2,'m'=>4,'t1'=>2,'t2'=>3,'w'=>3],['r'=>3,'m'=>5,'t1'=>3,'t2'=>1,'p'=>1]],
    'league/11/losers_bracket'=>[['r'=>1,'m'=>1,'t1'=>4,'t2'=>2,'p'=>1]],
    default=>[]
};
foreach ([['season_type'=>'regular','week'=>17],['season_type'=>'post','week'=>1]] as $state) {
    $b=leagueBoard($league,$rows,$state,1,$get);
    verifyBoard($b['standing']===['division'=>'Eastern','rank'=>2,'overall'=>4,'size'=>4]);
    verifyBoard($b['status']==='Championship' && $b['fixture']===['week'=>17,'opponent'=>'West']);
    verifyBoard($b['summary']==='Eastern #2 · League #4 of 4');
    verifyBoard(count($b['groups'])===2 && $b['groups'][2]['name']==='Western');
    verifyBoard($b['next']==='Week 17 · Championship vs West' && count($b['fixtures'])===1);
    verifyBoard(str_starts_with($b['bracket'][0]['title'],'Semifinal'));
    verifyBoard(str_starts_with($b['bracket'][2]['title'],'Lower bracket'));
}
$waiting=leagueBoard($league,$rows,['season_type'=>'regular','week'=>16],1,$get);
verifyBoard(!$waiting['fixtures'] && str_contains($waiting['next'],'Awaiting'));
verifyBoard($waiting['status']==='Round pending' && $waiting['fixture']===null);
$flat=leagueBoard(['league_id'=>'11'],array_map(function($row){
    unset($row['settings']['division']);
    return $row;
},$rows),['season_type'=>'regular','week'=>16],1,$get);
verifyBoard($flat['standing']['division']===null && $flat['standing']['rank']===null);
verifyBoard($flat['status']==='Regular season' && $flat['fixture']['week']===17);
$league['status']='complete';
verifyBoard(leagueBoard($league,$rows,$state,1,$get)['fixtures']===[]);
echo "League board tests passed.\n";
