<?php
/**
 * Public game parameters — GET, no auth.
 *
 * This is the page's single source of truth for stakes, prizes and odds,
 * so the number a player sees always comes from the same place the engine
 * plays by. Nothing here is hardcoded in the front end.
 */
require_once __DIR__ . '/_bootstrap.php';

$p     = GameMath::params();
$tiers = [];

foreach (game_tiers() as $t) {
    $prize = (int)$t['prize_cents'];
    $wht   = GameMath::whtOnWinnings($prize);
    $tiers[] = [
        'id'               => $t['id'],
        'stake_cents'      => (int)$t['stake_cents'],
        'prize_cents'      => $prize,
        'wht_cents'        => $wht,
        // What actually reaches the player's wallet. Advertising the gross
        // prize without this would be a false number.
        'net_prize_cents'  => $prize - $wht,
        'odds_one_in'      => $p['odds_one_in'],
    ];
}

gameOut([
    'success' => true,
    'game'    => [
        'name'       => GAME_NAME,
        'operator'   => GAME_OPERATOR,
        'licence_no' => GAME_LICENCE_NO,
        'min_age'    => GAME_MIN_AGE,
        'currency'   => 'KES',
    ],
    'draw' => [
        'range_min'   => GAME_MIN,
        'range_max'   => GAME_MAX,
        'span'        => $p['span'],
        'tolerance'   => $p['tolerance'],
        'zone_width'  => 2 * $p['tolerance'] + 1,
        'draws'       => $p['draws'],
        'need_hits'   => $p['need_hits'],
        'p_per_draw'  => round($p['p_per_draw'], 8),
        'p_win'       => round($p['p_win'], 10),
        'odds_one_in' => $p['odds_one_in'],
        'rtp_percent' => round($p['rtp'] * 100, 3),
    ],
    'tiers' => $tiers,
    'money' => [
        'min_deposit_cents'    => GAME_MIN_DEPOSIT_CENTS,
        'max_deposit_cents'    => GAME_MAX_DEPOSIT_CENTS,
        'min_withdrawal_cents' => GAME_MIN_WITHDRAWAL_CENTS,
        'wht_rate'             => GAME_WHT_RATE,
        'deposits_enabled'     => game_till_configured(),
    ],
    // Stated plainly so the page can show it rather than imply skill.
    'fairness' => [
        'model'   => 'server-side RNG, committed before the draw and revealed after',
        'verify'  => 'api/game/round.php?action=verify&round_id=N',
        'note'    => 'The counter animation reveals the result. Tapping does not influence it.',
    ],
    'csrf_token' => Player::csrfToken(),
]);
