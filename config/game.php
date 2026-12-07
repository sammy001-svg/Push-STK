<?php
/**
 * Numba Rush — game configuration
 *
 * NO SECRETS IN THIS FILE. It is tracked in git.
 * The game till's Daraja credentials are read, in order, from:
 *   1. config/env.php            (gitignored — put them here)
 *   2. the `settings` table      (editable in the admin UI)
 * and the constants below only name the keys, never the values.
 *
 * Money is handled in INTEGER CENTS everywhere. Never floats — a float
 * cent is a rounding dispute with a player you will lose.
 */

if (is_file(__DIR__ . '/env.php')) {
    require_once __DIR__ . '/env.php';
}

// ── Game identity (shown to players; BCLB requires the licence on-page) ──
/**
 * Resolution order for the two display fields: environment variable,
 * then env.php constant, then the settings table (Settings -> Numba Rush),
 * then empty. The DB is consulted last and lazily, so a page that loads
 * this file without a database still works.
 */
function game_identity(string $envKey, string $settingKey): string {
    $v = getenv($envKey);
    if (is_string($v) && $v !== '') return $v;
    if (defined($envKey) && constant($envKey) !== '') return (string)constant($envKey);
    try {
        require_once __DIR__ . '/../includes/db.php';
        $row = Database::fetchOne(
            "SELECT setting_value FROM settings WHERE setting_key = ? LIMIT 1", [$settingKey]
        );
        if ($row && trim((string)($row['setting_value'] ?? '')) !== '') {
            return trim((string)$row['setting_value']);
        }
    } catch (Throwable) { /* no database yet; fall through */ }
    return '';
}

define('GAME_NAME',       'Numba Rush');
define('GAME_LICENCE_NO', game_identity('BCLB_LICENCE_NO',    'game_licence_no'));
define('GAME_OPERATOR',   game_identity('GAME_OPERATOR_NAME', 'game_operator_name'));

// ── Draw mechanics ──────────────────────────────────────────────────────
// The counter sweeps this inclusive range. 20..2000 == 1981 distinct values.
define('GAME_MIN',        20);
define('GAME_MAX',        2000);
define('GAME_DRAWS',      3);     // draws per play
define('GAME_NEED_HITS',  2);     // hits required to win

// ── Economics ───────────────────────────────────────────────────────────
// Set the RTP you intend to run; GameMath::solveTolerance() derives the
// draw-zone width that produces it, and the real resulting RTP and odds
// are what get published and snapshotted onto every round for audit.
//
// Keep headroom: excise is levied on the STAKE, so an RTP above
// (1 - excise_rate) is loss-making before you pay a single bill.
define('GAME_TARGET_RTP',   0.670);   // 67% ceiling -> engine picks the zone just under it
define('GAME_PRIZE_MULT',   2000);    // prize = stake x 2000

// ── Tax (ILLUSTRATIVE DEFAULTS — confirm current rates with KRA) ────────
// Kenyan rates move with every Finance Act. These are config, not advice.
define('GAME_EXCISE_RATE',  0.125);   // excise duty on amount staked
define('GAME_WHT_RATE',     0.20);    // withholding tax on winnings
define('GAME_GAMING_TAX',   0.15);    // gaming tax on gross gaming revenue

// ── Stake tiers (cents). prize = stake * GAME_PRIZE_MULT ────────────────
// Stakes 50–400 KSh give prizes of exactly 100,000–800,000 KSh.
function game_tiers(): array {
    static $t = null;
    if ($t !== null) return $t;
    $t = [];
    foreach ([50, 75, 100, 125, 150, 200, 250, 300, 350, 400] as $i => $ksh) {
        $t[] = [
            'id'          => $i + 1,
            'stake_cents' => $ksh * 100,
            'prize_cents' => $ksh * 100 * GAME_PRIZE_MULT,
        ];
    }
    return $t;
}

function game_tier(int $id): ?array {
    foreach (game_tiers() as $t) if ($t['id'] === $id) return $t;
    return null;
}

// ── Player limits / responsible gambling ────────────────────────────────
define('GAME_MIN_AGE',            18);
define('GAME_MIN_DEPOSIT_CENTS',  50 * 100);
define('GAME_MAX_DEPOSIT_CENTS',  500 * 100);
define('GAME_DEFAULT_DAILY_DEPOSIT_CAP_CENTS', 5000 * 100);
define('GAME_MIN_WITHDRAWAL_CENTS', 100 * 100);
// Withdrawals at or above this need a human to approve before B2C fires.
define('GAME_WITHDRAWAL_REVIEW_CENTS', 20000 * 100);
define('GAME_ROUND_TTL_SECONDS',  300);  // unsettled rounds past this are voided + refunded

// ── Game till (SEPARATE from the campaign shortcode) ────────────────────
// Resolution order: env.php constant -> settings table -> '' (and the
// engine refuses to take money rather than falling back to the bulk till).
function game_till(string $key): string {
    $map = [
        'consumer_key'    => ['GAME_TILL_CONSUMER_KEY',    'game_till_consumer_key'],
        'consumer_secret' => ['GAME_TILL_CONSUMER_SECRET', 'game_till_consumer_secret'],
        'shortcode'       => ['GAME_TILL_SHORTCODE',       'game_till_shortcode'],
        'passkey'         => ['GAME_TILL_PASSKEY',         'game_till_passkey'],
        'initiator'       => ['GAME_TILL_INITIATOR',       'game_till_initiator'],
        'security_cred'   => ['GAME_TILL_SECURITY_CRED',   'game_till_security_cred'],
        'env'             => ['GAME_TILL_ENV',             'game_till_env'],
    ];
    if (!isset($map[$key])) return '';
    [$const, $setting] = $map[$key];

    if (defined($const) && constant($const) !== '') return (string)constant($const);

    try {
        require_once __DIR__ . '/../includes/db.php';
        $row = Database::fetchOne(
            "SELECT setting_value FROM settings WHERE setting_key = ? LIMIT 1", [$setting]
        );
        if ($row && ($row['setting_value'] ?? '') !== '') return (string)$row['setting_value'];
    } catch (Throwable) { /* fall through */ }

    return '';
}

/**
 * Shared secret for api/game/cron.php.
 *
 * The cron endpoint voids rounds and refunds stakes, so it writes money
 * movements. Set GAME_CRON_TOKEN in config/env.php (or game_cron_token in
 * settings) and pass it as ?token=. With no token set the endpoint only
 * answers to a request from the machine it runs on, which keeps a fresh
 * install from exposing it before anybody has configured anything.
 */
function game_cron_token(): string {
    if (defined('GAME_CRON_TOKEN') && GAME_CRON_TOKEN !== '') return (string)GAME_CRON_TOKEN;
    try {
        require_once __DIR__ . '/../includes/db.php';
        $row = Database::fetchOne(
            "SELECT setting_value FROM settings WHERE setting_key = 'game_cron_token' LIMIT 1"
        );
        if ($row && ($row['setting_value'] ?? '') !== '') return (string)$row['setting_value'];
    } catch (Throwable) { /* fall through */ }
    return '';
}

function game_till_configured(): bool {
    foreach (['consumer_key', 'consumer_secret', 'shortcode', 'passkey'] as $k) {
        if (game_till($k) === '') return false;
    }
    return true;
}

// Callback endpoints — distinct paths so game money never lands in the
// campaign callback handler, and vice versa.
define('GAME_C2B_CALLBACK_URL', APP_URL . '/api/game/deposit_callback.php');
define('GAME_B2C_RESULT_URL',   APP_URL . '/api/game/withdraw_result.php');
define('GAME_B2C_TIMEOUT_URL',  APP_URL . '/api/game/withdraw_timeout.php');
