<?php
/**
 * Player session: register / login / logout / me / pin / limits.
 *
 * POST { action: ..., ... }    — except action=me, which may be GET.
 */
require_once __DIR__ . '/_bootstrap.php';

$in     = gameInput();
$action = $in['action'] ?? ($_GET['action'] ?? 'me');

// ── Who am I ────────────────────────────────────────────────────────────
if ($action === 'me') {
    $p = Player::current();
    gameOut([
        'success'    => true,
        'signed_in'  => (bool)$p,
        'player'     => $p ? Player::publicProfile($p) : null,
        'csrf_token' => Player::csrfToken(),
    ]);
}

gameRequirePost();

switch ($action) {

    // ── Register ────────────────────────────────────────────────────────
    case 'register': {
        $res = Player::register(
            (string)($in['msisdn'] ?? ''),
            (string)($in['pin'] ?? ''),
            (string)($in['date_of_birth'] ?? ''),
            (string)($in['display_name'] ?? '')
        );
        if (!$res['success']) {
            gameFail($res['message'], $res['error'] ?? 'register_failed', 422);
        }
        $p = Player::current();
        gameOut([
            'success'    => true,
            'message'    => $res['message'],
            'player'     => $p ? Player::publicProfile($p) : null,
            'csrf_token' => Player::csrfToken(),
        ]);
    }

    // ── Login ───────────────────────────────────────────────────────────
    case 'login': {
        $res = Player::login((string)($in['msisdn'] ?? ''), (string)($in['pin'] ?? ''));
        if (!$res['success']) {
            $status = ($res['error'] ?? '') === Player::E_LOCKED ? 429 : 401;
            gameFail($res['message'], $res['error'] ?? 'login_failed', $status);
        }
        $p = Player::current();
        gameOut([
            'success'    => true,
            'message'    => $res['message'],
            'player'     => $p ? Player::publicProfile($p) : null,
            'csrf_token' => Player::csrfToken(),
        ]);
    }

    case 'logout': {
        Player::logout();
        gameOut(['success' => true, 'message' => 'Signed out.']);
    }

    // ── Change PIN ──────────────────────────────────────────────────────
    case 'change_pin': {
        $p   = gamePlayer();
        $res = Player::changePin(
            (int)$p['id'],
            (string)($in['old_pin'] ?? ''),
            (string)($in['new_pin'] ?? '')
        );
        if (!$res['success']) gameFail($res['message'], 'pin_change_failed', 422);
        gameOut(['success' => true, 'message' => $res['message']]);
    }

    // ── Responsible gambling ────────────────────────────────────────────
    case 'self_exclude': {
        $p    = gamePlayer();
        $days = (int)($in['days'] ?? 0);
        if ($days < 1) gameFail('Choose how many days to exclude yourself for.', 'bad_days', 422);

        // An open round would otherwise sit unsettled with the stake taken.
        $open = Database::fetchOne(
            "SELECT id FROM game_rounds WHERE player_id = ? AND status = 'open' LIMIT 1",
            [(int)$p['id']]
        );
        if ($open) gameFail('Finish your round in progress first.', 'round_open', 409);

        $res = Player::selfExclude((int)$p['id'], $days);
        gameOut(['success' => true, 'message' => $res['message'], 'until' => $res['until']]);
    }

    case 'set_deposit_cap': {
        $p   = gamePlayer();
        $res = Player::setDepositCap((int)$p['id'], (int)($in['cap_cents'] ?? 0));
        gameOut([
            'success'   => true,
            'message'   => $res['message'],
            'effective' => $res['effective'],
            'cap_cents' => $res['cap_cents'],
        ]);
    }
}

gameFail('Unknown action.', 'unknown_action', 400);
