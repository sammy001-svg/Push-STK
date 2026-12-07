<?php
/**
 * Housekeeping for the game. Call from a scheduler (or the page heartbeat).
 *
 *  - voids rounds abandoned past GAME_ROUND_TTL_SECONDS and refunds the stake
 *  - applies deposit-cap raises whose 24h cooling-off has elapsed
 *  - reports withdrawals that were approved but never answered by M-Pesa
 *  - reports ledger imbalance / wallet drift, which must always be empty
 *
 * This endpoint refunds stakes, so it writes money movements. It is gated
 * on GAME_CRON_TOKEN, and with no token configured it answers only to
 * localhost — never silently open.
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/game.php';
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/Wallet.php';
require_once __DIR__ . '/../../includes/GameEngine.php';
require_once __DIR__ . '/../../includes/Player.php';
require_once __DIR__ . '/../../includes/GameAdmin.php';

header('Content-Type: application/json');

// ── Gate ────────────────────────────────────────────────────────────────
$token  = game_cron_token();
$given  = (string)($_GET['token'] ?? $_SERVER['HTTP_X_CRON_TOKEN'] ?? '');
$remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
$local  = in_array($remote, ['127.0.0.1', '::1', ''], true) || PHP_SAPI === 'cli';

$allowed = $token !== ''
    ? hash_equals($token, $given)   // constant-time: the token is a secret
    : $local;

if (!$allowed) {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'message' => $token === ''
            ? 'Set GAME_CRON_TOKEN in config/env.php and pass it as ?token=.'
            : 'Bad token.',
    ]);
    exit;
}

// ── Work ────────────────────────────────────────────────────────────────
$voided = GameEngine::voidStale(200);

// Cap raises are also applied lazily when a player loads their profile.
// Doing it here too means a raise lands on schedule for somebody who has
// not opened the app since requesting it.
$capsApplied = 0;
foreach (Database::fetchAll(
    "SELECT setting_key FROM settings WHERE setting_key LIKE 'pending_cap_%' LIMIT 500"
) as $row) {
    $pid = (int)substr((string)$row['setting_key'], strlen('pending_cap_'));
    if ($pid <= 0) continue;
    $before = Database::fetchOne(
        "SELECT daily_deposit_cap_cents FROM game_players WHERE id = ?", [$pid]
    );
    Player::applyPendingCap($pid);
    $after = Database::fetchOne(
        "SELECT daily_deposit_cap_cents FROM game_players WHERE id = ?", [$pid]
    );
    if ($before && $after
        && (int)$before['daily_deposit_cap_cents'] !== (int)$after['daily_deposit_cap_cents']) {
        $capsApplied++;
    }
}

// Approved but unanswered B2C. NEVER retried automatically — the first
// request may well have reached Safaricom, and sending again would pay
// the player twice. A human checks the till statement and decides.
$stuck = GameAdmin::stuckWithdrawals();

$imbalances = Wallet::imbalances(10);
$drift      = Wallet::drift(10);

// These are not "warnings" — a non-empty list here means player balances
// cannot be trusted, so make it loud in the log as well as the response.
if ($imbalances || $drift) {
    error_log(sprintf('GAME LEDGER ALARM: %d unbalanced entries, %d drifted wallets',
        count($imbalances), count($drift)));
}
if ($stuck) {
    error_log(sprintf('GAME WITHDRAWAL ALARM: %d approved withdrawals with no M-Pesa response '
        . '(ids: %s) — check the till statement before resending',
        count($stuck), implode(',', array_column($stuck, 'id'))));
}

echo json_encode([
    'success'            => true,
    'rounds_voided'      => $voided,
    'deposit_caps_applied' => $capsApplied,
    'ledger_healthy'     => !$imbalances && !$drift,
    'imbalanced_entries' => $imbalances,
    'drifted_wallets'    => $drift,
    'stuck_withdrawals'  => array_map(fn(array $w) => [
        'id'           => (int)$w['id'],
        'msisdn'       => $w['msisdn'],
        'amount_cents' => (int)$w['amount_cents'],
        'approved_at'  => $w['reviewed_at'] ?? $w['created_at'] ?? null,
    ], $stuck),
], JSON_UNESCAPED_SLASHES);
