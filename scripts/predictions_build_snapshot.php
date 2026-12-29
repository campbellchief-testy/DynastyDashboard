<?php

declare(strict_types=1);

// Private CLI adapter around the canonical Phase 2 PHP implementation. Keeping
// projection calculation here prevents the operator bridge from growing a
// second, subtly different Python implementation.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/web/predictions/includes/projection.php';
require dirname(__DIR__) . '/web/predictions/includes/sleeper.php';
require dirname(__DIR__) . '/web/predictions/includes/json.php';

try {
    $request = json_decode((string) stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($request)) {
        throw new RuntimeException('Snapshot request must be a JSON object.');
    }
    $dataDirectory = rtrim((string) ($request['data_directory'] ?? ''), DIRECTORY_SEPARATOR);
    $league = $request['league'] ?? null;
    $roster = $request['roster'] ?? null;
    $sleeperPlayers = $request['sleeper_players'] ?? null;
    $season = (string) ($request['season'] ?? '');
    $week = (int) ($request['week'] ?? 0);
    if ($dataDirectory === '' || !is_array($league) || !is_array($roster) || !is_array($sleeperPlayers)
        || !preg_match('/^\d{4}$/', $season) || $week < 1 || $week > 22) {
        throw new RuntimeException('Snapshot request is incomplete or invalid.');
    }
    $directory = predictions_load_json($dataDirectory . '/player_directory.json');
    $details = predictions_load_json($dataDirectory . '/player_cache.json');
    if ($directory === null || $details === null) {
        throw new RuntimeException('player_directory.json and player_cache.json must both be readable.');
    }
    $native = getenv('DYNASTY_HOME') && isset($league['recent_scores']);
    $idp = $native && array_intersect($league['roster_positions']??[],['IDP_FLEX','DL','DE','DT','LB','DB','CB','S','ILB','OLB','EDGE','FS','SS']);
    $candidates = predictions_candidate_players($roster, $sleeperPlayers, (bool)$idp);
    $lock = null;
    if (getenv('DYNASTY_HOME')) {
        require_once dirname(__DIR__) . '/app/core.php';
        $period = getenv('DASHBOARD_MARKET_PERIOD')
            ? json_decode(getenv('DASHBOARD_MARKET_PERIOD'),true,8,JSON_THROW_ON_ERROR)
            : (config()['predictions'] ?? null);
        $current = $period && (string)$period['season'] === $season && (int)$period['week'] === $week;
        $lock = $current ? ($period['lock_at'] ?? null) : null;
        $local = $lock && strtotime($lock)>time() ? predictionNews() : [];
        foreach ($candidates as $candidate) {
            $id = $candidate['player_id'];
            // Do not reintroduce old or unapproved articles through the legacy cache.
            $details[$id]['news_items'] = $local[$id] ?? [];
            $details[$id]['news_injury_status'] = null;
        }
    }
    $format = predictions_trade_value_format($league);
    $projected = predictions_project_roster($candidates, $directory, $format, $season, $week, $details);
    $players = [];
    foreach ($candidates as $candidate) {
        $playerId = (string) $candidate['player_id'];
        $projection=$projected[$playerId]??null;
        if ($native) {
            if (predictions_injury_adjustment($candidate['injury_status']??null,predictions_projection_config())===null) continue;
            $history=array_column($league['recent_scores'],$playerId);
            $position=$candidate['position'];
            // Use actual Sleeper points, including bonuses. With no history only
            // offensive players have a baseline, adjusted for reception scoring.
            if (!$projection && !$history) continue;
            $receptions=['QB'=>0,'WR'=>4,'TE'=>3,'RB'=>2];
            $rec=(float)($league['scoring_settings']['rec']??0);
            $estimate=$history ? array_sum($history)/count($history)
                : $projection['heuristic_projection']+($rec-0.5)*$receptions[$position];
            $projection??=['trade_value_percentile'=>null,'roster_role'=>$candidate['is_starter']?'starter':'bench',
                'components'=>[],'input_hash'=>'','model_version'=>'idp'];
            $projection['model_version']='sleeper-v1:'.$projection['model_version'];
            $projection['heuristic_projection']=max(0,round($estimate,2));
            $projection['components']['league_games']=count($history);
            $projection['input_hash']=hash('sha256',json_encode([$projection,$candidate,$league['scoring_settings']??[],
                $details[$playerId]['news_items']??[]],JSON_THROW_ON_ERROR));
        }
        if (!$projection) continue;
        $detail = is_array($details[$playerId] ?? null) ? $details[$playerId] : [];
        $directoryPlayer = is_array($directory[$playerId] ?? null) ? $directory[$playerId] : [];
        $players[] = array_merge($candidate, [
            'age' => $detail['age'] ?? $directoryPlayer['age'] ?? null,
            'years_exp' => $detail['years_exp'] ?? $directoryPlayer['years_exp'] ?? null,
            'fp_pos_rank' => $detail['fp_pos_rank'] ?? null,
            'trade_value' => predictions_numeric_value($directoryPlayer['values'][$format]['value'] ?? null),
            'trade_value_percentile' => $projection['trade_value_percentile'],
            'roster_designation' => $projection['roster_role'],
            'news_injury_status' => $detail['news_injury_status'] ?? null,
            'news_items' => is_array($detail['news_items'] ?? null) ? $detail['news_items'] : [],
            'heuristic_projection' => $projection['heuristic_projection'],
            'components' => $projection['components'],
            'model_version' => $projection['model_version'],
            'input_hash' => $projection['input_hash'],
        ]);
    }
    echo json_encode(($native ? ['league_scoring'=>true] : []) + ($lock ? ['lock_at'=>$lock] : []) + [
        'season' => $season,
        'week' => $week,
        'league_id' => (string) ($league['league_id'] ?? ''),
        'league_name' => (string) ($league['name'] ?? 'Sleeper league'),
        'players' => $players,
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
} catch (Throwable $exception) {
    fwrite(STDERR, 'Snapshot build failed: ' . $exception->getMessage() . "\n");
    exit(1);
}
