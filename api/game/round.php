<?php
/**
 * Playing a round: commit -> draw x3 -> settle, plus verify.
 *
 * The outcome is fixed by commit(), before any draw is shown. `draw` only
 * reads what is already stored, so the order or timing of these calls
 * cannot change the result — which is exactly why this is safe to expose.
 */
require_once __DIR__ . '/_bootstrap.php';

$in     = gameInput();
$action = $in['action'] ?? ($_GET['action'] ?? '');

// ── Verify (public: anyone may audit a settled round) ───────────────────
if ($action === 'verify') {
    $roundId = (int)($in['round_id'] ?? ($_GET['round_id'] ?? 0));
    if ($roundId <= 0) gameFail('Which round?', 'bad_round', 422);

    $v = GameEngine::verify($roundId);
    $r = Database::fetchOne(
        "SELECT id, nonce, client_seed, server_seed, server_seed_hash, tolerance,
                range_min, range_max, odds_one_in, rtp_bp, hits, won, status, settled_at
           FROM game_rounds WHERE id = ?",
        [$roundId]
    );
    gameOut([
        'success'      => true,
        'verified'     => $v['ok'],
        'reason'       => $v['reason'],
        'round'        => $r ?: null,
        'recomputed'   => $v['expected'] ?? null,
        'stored'       => $v['stored'] ?? null,
        'how'          => 'target_i = HMAC-SHA256(server_seed, "<client_seed>:<nonce>:<i>:target"), '
                        . 'first 52 bits mod (span - 2*tolerance), plus range_min + tolerance. '
                        . 'landed_i uses ":landed" and mod span. Hit when |landed - target| <= tolerance.',
    ]);
}

$player = gamePlayer();
$pid    = (int)$player['id'];

// ── Current open round, for resuming after a reload ─────────────────────
if ($action === 'current') {
    $r = Database::fetchOne(
        "SELECT id, tier_id, stake_cents, prize_cents, tolerance, range_min, range_max,
                odds_one_in, server_seed_hash, client_seed, nonce, created_at
           FROM game_rounds
          WHERE player_id = ? AND status = 'open'
          ORDER BY id DESC LIMIT 1",
        [$pid]
    );
    if (!$r) gameOut(['success' => true, 'open' => false]);

    // How many draws the player has already been shown.
    $seen = (int)(Database::fetchOne(
        "SELECT COUNT(*) AS c FROM game_events
          WHERE player_id = ? AND event = 'round_draw' AND detail LIKE ?",
        [$pid, 'round=' . (int)$r['id'] . ' %']
    )['c'] ?? 0);

    gameOut([
        'success'   => true,
        'open'      => true,
        'round'     => $r,
        'draws_seen'=> min($seen, GAME_DRAWS),
        'draws'     => GAME_DRAWS,
        'need_hits' => GAME_NEED_HITS,
    ]);
}

// History: a read of the player's own rounds, so GET is fine.
if ($action === 'history') {
    $limit  = max(1, min(50, (int)($in['limit']  ?? ($_GET['limit']  ?? 20))));
    $offset = max(0,         (int)($in['offset'] ?? ($_GET['offset'] ?? 0)));
    gameOut([
        'success' => true,
        'rounds'  => Database::fetchAll(
            "SELECT id, tier_id, stake_cents, prize_cents, hits, won,
                    wht_cents, net_payout_cents, odds_one_in, status,
                    server_seed_hash, server_seed, nonce, client_seed, tolerance,
                    created_at, settled_at
               FROM game_rounds
              WHERE player_id = ? AND status <> 'open'
              ORDER BY id DESC
              LIMIT {$limit} OFFSET {$offset}",
            [$pid]
        ),
    ]);
}

gameRequirePost();

switch ($action) {

    // ── Commit: take the stake, fix the outcome ─────────────────────────
    case 'commit': {
        gameThrottle($pid, 'round_commit', 30);

        $tierId = (int)($in['tier_id'] ?? 0);
        try {
            $r = GameEngine::commit($pid, $tierId, (string)($in['client_seed'] ?? ''));
        } catch (RuntimeException $e) {
            $code   = $e->getMessage();
            $status = in_array($code, [GameEngine::E_FUNDS, GameEngine::E_OPEN_ROUND], true) ? 409 : 403;
            gameFail(gameEngineMessage($code), $code, $status);
        }
        gameOut(['success' => true, 'round' => $r]);
    }

    // ── Draw: reveal one already-decided draw ───────────────────────────
    case 'draw': {
        $roundId = (int)($in['round_id'] ?? 0);
        $index   = (int)($in['index'] ?? 0);
        if ($index < 0 || $index >= GAME_DRAWS) {
            gameFail('That draw does not exist.', 'bad_index', 422);
        }
        try {
            $d = GameEngine::peek($pid, $roundId, $index);
        } catch (Throwable $e) {
            gameFail(gameEngineMessage($e->getMessage()), $e->getMessage(), 409);
        }
        Player::event($pid, 'round_draw', "round={$roundId} i={$index} hit=" . ($d['hit'] ? 1 : 0));
        gameOut(['success' => true, 'draw' => $d]);
    }

    // ── Settle: pay out, reveal the seed, close ──────────────────────────
    case 'settle': {
        $roundId = (int)($in['round_id'] ?? 0);
        try {
            $res = GameEngine::settle($pid, $roundId);
        } catch (Throwable $e) {
            gameFail(gameEngineMessage($e->getMessage()), $e->getMessage(), 409);
        }
        gameOut(['success' => true, 'result' => $res]);
    }

}

gameFail('Unknown action.', 'unknown_action', 400);
