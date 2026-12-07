<?php
/**
 * Shared setup for every player-facing endpoint.
 *
 * Players are NOT admins: this never touches Auth or the bulkstk session.
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/game.php';
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/Player.php';
require_once __DIR__ . '/../../includes/Wallet.php';
require_once __DIR__ . '/../../includes/GameMath.php';
require_once __DIR__ . '/../../includes/GameEngine.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

/** JSON body of the request, or [] for a GET. */
function gameInput(): array {
    static $in = null;
    if ($in !== null) return $in;
    $raw = file_get_contents('php://input');
    $d   = json_decode((string)$raw, true);
    return $in = is_array($d) ? $d : [];
}

function gameOut(array $data, int $status = 200): never {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}

function gameFail(string $message, string $code = 'error', int $status = 400): never {
    gameOut(['success' => false, 'error' => $code, 'message' => $message], $status);
}

/** Require a signed-in player; returns the fresh row. */
function gamePlayer(): array {
    $p = Player::current();
    if (!$p) gameFail('Sign in to continue.', 'unauthenticated', 401);
    if (($p['status'] ?? '') !== 'active') {
        gameFail('This account cannot be used right now.', 'account_blocked', 403);
    }
    return $p;
}

/** POST + valid CSRF, for anything that moves money or state. */
function gameRequirePost(): void {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        gameFail('Use POST for this action.', 'method_not_allowed', 405);
    }
    if (!Player::checkCsrf()) {
        gameFail('Your session expired. Reload and try again.', 'csrf', 419);
    }
}

/**
 * Crude per-player, per-action rate limit backed by game_events.
 * Keeps a stuck client or a script from hammering a money endpoint.
 */
function gameThrottle(int $playerId, string $action, int $maxPerMinute): void {
    $n = (int)(Database::fetchOne(
        "SELECT COUNT(*) AS c FROM game_events
          WHERE player_id = ? AND event = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 MINUTE)",
        [$playerId, $action]
    )['c'] ?? 0);
    if ($n >= $maxPerMinute) {
        gameFail('Slow down a moment, then try again.', 'rate_limited', 429);
    }
}

/** Human-friendly messages for the engine's exception codes. */
function gameEngineMessage(string $code): string {
    return [
        GameEngine::E_TILL       => 'Deposits are not available yet.',
        GameEngine::E_TIER       => 'That stake level does not exist.',
        GameEngine::E_FUNDS      => 'Not enough in your balance for that stake.',
        GameEngine::E_BLOCKED    => 'This account cannot play right now.',
        GameEngine::E_UNVERIFIED => 'Confirm your date of birth before playing.',
        GameEngine::E_OPEN_ROUND => 'Finish your round in progress first.',
        GameEngine::E_NOT_OPEN   => 'That round is already finished.',
        'self_excluded'          => 'You have self-excluded. We cannot accept a stake.',
        'round_not_found'        => 'We cannot find that round.',
    ][$code] ?? 'Something went wrong. Nothing was charged.';
}
