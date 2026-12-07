<?php
/**
 * Wallet: balance, statement, deposit prompt, withdrawal request.
 *
 * Money only ever enters the ledger from deposit_callback.php and only
 * ever leaves it from withdraw_result.php. Nothing in this file credits a
 * player — it asks M-Pesa to move cash and records the intent.
 */
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../includes/GameTill.php';

$in     = gameInput();
$action = $in['action'] ?? ($_GET['action'] ?? 'balance');
$player = gamePlayer();
$pid    = (int)$player['id'];

// ── Reads ───────────────────────────────────────────────────────────────
if ($action === 'balance') {
    gameOut(['success' => true, 'player' => Player::publicProfile($player)]);
}

if ($action === 'statement') {
    $limit  = max(1, min(100, (int)($_GET['limit'] ?? ($in['limit'] ?? 30))));
    $offset = max(0, (int)($_GET['offset'] ?? ($in['offset'] ?? 0)));
    gameOut([
        'success' => true,
        'rows'    => Wallet::statement($pid, $limit, $offset),
        'balance_cents' => Wallet::balance($pid),
    ]);
}

if ($action === 'deposit_status') {
    $id = (int)($_GET['deposit_id'] ?? ($in['deposit_id'] ?? 0));
    $d  = Database::fetchOne(
        "SELECT id, amount_cents, status, mpesa_receipt, result_desc, created_at, completed_at
           FROM game_deposits WHERE id = ? AND player_id = ?",
        [$id, $pid]
    );
    if (!$d) gameFail('We cannot find that deposit.', 'not_found', 404);
    gameOut(['success' => true, 'deposit' => $d, 'balance_cents' => Wallet::balance($pid)]);
}

if ($action === 'withdrawals') {
    gameOut([
        'success' => true,
        'rows' => Database::fetchAll(
            "SELECT id, amount_cents, net_cents, status, mpesa_receipt, result_desc,
                    created_at, completed_at
               FROM game_withdrawals WHERE player_id = ?
              ORDER BY id DESC LIMIT 20",
            [$pid]
        ),
    ]);
}

gameRequirePost();

switch ($action) {

    // ── Deposit: push an STK prompt to the player's handset ─────────────
    case 'deposit': {
        if (!GameTill::configured()) {
            gameFail('Deposits are not switched on yet.', 'till_not_configured', 503);
        }
        gameThrottle($pid, 'deposit_request', 5);

        $cents = (int)round((float)($in['amount_cents'] ?? 0));
        if ($cents % 100 !== 0) {
            gameFail('Enter a whole number of shillings.', 'bad_amount', 422);
        }
        if ($cents < GAME_MIN_DEPOSIT_CENTS || $cents > GAME_MAX_DEPOSIT_CENTS) {
            gameFail(sprintf('Deposit between KSh %s and KSh %s.',
                number_format(GAME_MIN_DEPOSIT_CENTS / 100),
                number_format(GAME_MAX_DEPOSIT_CENTS / 100)), 'bad_amount', 422);
        }

        // Self-exclusion and the daily cap both bind here, before M-Pesa
        // is involved — refusing cash is much cleaner than refunding it.
        if (!empty($player['self_excluded_until'])
            && strtotime($player['self_excluded_until']) > time()) {
            gameFail('You have self-excluded. We cannot accept a deposit.', 'self_excluded', 403);
        }
        Player::applyPendingCap($pid);
        $cap  = (int)$player['daily_deposit_cap_cents'];
        $used = Player::depositedToday($pid);
        if ($cap > 0 && $used + $cents > $cap) {
            gameFail(sprintf(
                'That would pass your daily limit of KSh %s. You have KSh %s left today.',
                number_format($cap / 100), number_format(max(0, $cap - $used) / 100)
            ), 'daily_cap', 409);
        }

        // Record the intent first, so a callback always has a row to match.
        $depositId = Database::insert('game_deposits', [
            'player_id'      => $pid,
            'msisdn'         => $player['msisdn'],
            'amount_cents'   => $cents,
            'till_shortcode' => game_till('shortcode'),
            'status'         => 'pending',
        ]);

        $ref = 'NR' . str_pad((string)$depositId, 8, '0', STR_PAD_LEFT);
        $res = GameTill::requestDeposit((string)$player['msisdn'], $cents, $ref);

        if (empty($res['success'])) {
            Database::query(
                "UPDATE game_deposits SET status = 'failed', result_desc = ? WHERE id = ?",
                [mb_substr((string)($res['message'] ?? 'Request failed.'), 0, 255), $depositId]
            );
            Player::event($pid, 'deposit_request_failed', "deposit={$depositId}");
            gameFail((string)($res['message'] ?? 'M-Pesa could not start that deposit.'),
                     'stk_failed', 502);
        }

        Database::query(
            "UPDATE game_deposits
                SET checkout_request_id = ?, merchant_request_id = ?
              WHERE id = ?",
            [$res['checkout_request_id'] ?? null, $res['merchant_request_id'] ?? null, $depositId]
        );
        Player::event($pid, 'deposit_request', "deposit={$depositId} amount={$cents}");

        gameOut([
            'success'    => true,
            'deposit_id' => $depositId,
            'message'    => 'Check your phone and enter your M-Pesa PIN.',
            'poll'       => 'wallet.php?action=deposit_status&deposit_id=' . $depositId,
        ]);
    }

    // ── Withdrawal: hold the funds, then queue or review ────────────────
    case 'withdraw': {
        if (!GameTill::configured()) {
            gameFail('Withdrawals are not switched on yet.', 'till_not_configured', 503);
        }
        gameThrottle($pid, 'withdraw_request', 5);

        $cents = (int)round((float)($in['amount_cents'] ?? 0));
        if ($cents % 100 !== 0) {
            gameFail('Enter a whole number of shillings.', 'bad_amount', 422);
        }
        if ($cents < GAME_MIN_WITHDRAWAL_CENTS) {
            gameFail('The smallest withdrawal is KSh '
                . number_format(GAME_MIN_WITHDRAWAL_CENTS / 100) . '.', 'bad_amount', 422);
        }
        if (Wallet::available($pid) < $cents) {
            gameFail('That is more than your available balance.', 'insufficient_funds', 409);
        }
        // Paying out to an unverified identity is how operators lose a licence.
        if (($player['kyc_status'] ?? 'none') !== 'verified') {
            gameFail('Verify your ID before withdrawing.', 'kyc_required', 403);
        }

        $review = $cents >= GAME_WITHDRAWAL_REVIEW_CENTS;

        Database::beginTransaction();
        try {
            // Hold first: this is what stops the same money being staked
            // while the payout is in flight.
            Wallet::lock($pid, $cents);

            $wid = Database::insert('game_withdrawals', [
                'player_id'    => $pid,
                'msisdn'       => $player['msisdn'],
                'amount_cents' => $cents,
                'fee_cents'    => 0,
                'net_cents'    => $cents,
                'status'       => $review ? 'review' : 'approved',
            ]);
            Database::commit();
        } catch (Throwable $e) {
            Database::rollback();
            if ($e->getMessage() === Wallet::E_INSUFFICIENT) {
                gameFail('That is more than your available balance.', 'insufficient_funds', 409);
            }
            throw $e;
        }

        Player::event($pid, 'withdraw_request', "withdrawal={$wid} amount={$cents} review=" . (int)$review);

        if ($review) {
            gameOut([
                'success'       => true,
                'withdrawal_id' => $wid,
                'status'        => 'review',
                'message'       => 'Large withdrawals are checked by our team first. '
                                 . 'We will send it shortly.',
            ]);
        }

        // Small withdrawals go straight out.
        $res = GameTill::sendWithdrawal(
            (string)$player['msisdn'], $cents,
            GAME_NAME . ' withdrawal #' . $wid, 'Withdrawal'
        );

        if (empty($res['success'])) {
            // Release the hold — the player's money stays spendable.
            Database::beginTransaction();
            try {
                Database::query(
                    "UPDATE game_withdrawals
                        SET status = 'failed', result_desc = ?, completed_at = NOW()
                      WHERE id = ? AND status = 'approved'",
                    [mb_substr((string)$res['message'], 0, 255), $wid]
                );
                Wallet::unlock($pid, $cents);
                Database::commit();
            } catch (Throwable $e) {
                Database::rollback();
                throw $e;
            }
            gameFail((string)$res['message'], 'b2c_failed', 502);
        }

        Database::query(
            "UPDATE game_withdrawals
                SET status = 'processing', b2c_conversation_id = ?, b2c_originator_id = ?
              WHERE id = ?",
            [$res['conversation_id'] ?? null, $res['originator_id'] ?? null, $wid]
        );

        gameOut([
            'success'       => true,
            'withdrawal_id' => $wid,
            'status'        => 'processing',
            'message'       => 'Sent. Your M-Pesa should confirm within a minute.',
        ]);
    }
}

gameFail('Unknown action.', 'unknown_action', 400);
