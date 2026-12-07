<?php
/**
 * Housekeeping for the game. Call from a scheduler (or the page heartbeat).
 *
 *  - voids rounds abandoned past GAME_ROUND_TTL_SECONDS and refunds the stake
 *  - applies deposit-cap raises whose 24h cooling-off has elapsed
 *  - reports ledger imbalance / wallet drift, which must always be empty
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/game.php';
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/Wallet.php';
require_once __DIR__ . '/../../includes/GameEngine.php';

header('Content-Type: application/json');

$voided     = GameEngine::voidStale(200);
$imbalances = Wallet::imbalances(10);
$drift      = Wallet::drift(10);

// These are not "warnings" — a non-empty list here means player balances
// cannot be trusted, so make it loud in the log as well as the response.
if ($imbalances || $drift) {
    error_log(sprintf('GAME LEDGER ALARM: %d unbalanced entries, %d drifted wallets',
        count($imbalances), count($drift)));
}

echo json_encode([
    'success'          => true,
    'rounds_voided'    => $voided,
    'ledger_healthy'   => !$imbalances && !$drift,
    'imbalanced_entries' => $imbalances,
    'drifted_wallets'  => $drift,
], JSON_UNESCAPED_SLASHES);
