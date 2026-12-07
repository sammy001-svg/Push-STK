<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/Wallet.php';
require_once __DIR__ . '/GameMath.php';
require_once __DIR__ . '/GameTill.php';
require_once __DIR__ . '/Player.php';
require_once __DIR__ . '/../config/game.php';

/**
 * Operator-side actions for the game: withdrawal review, KYC, player
 * status, and the solvency figures staff need to run it.
 *
 * All money logic lives here rather than in the pages, so the same rules
 * apply however it is called and so it can be tested without HTTP.
 */
final class GameAdmin {

    /** An 'approved' withdrawal with no conversation id after this long needs a human. */
    private const STUCK_AFTER_MINUTES = 10;

    // ── Withdrawal review ───────────────────────────────────────────────

    /**
     * Release a reviewed withdrawal to M-Pesa.
     *
     * The row is claimed with `WHERE status='review'` before anything is
     * sent, so two staff clicking Approve at the same moment cannot both
     * fire a B2C payment. The network call happens outside the
     * transaction — holding a row lock open across a remote request is how
     * you end up with a lock timeout mid-payment.
     */
    public static function approveWithdrawal(int $wid, int $adminId, string $note = ''): array {
        $wd = Database::fetchOne("SELECT * FROM game_withdrawals WHERE id = ?", [$wid]);
        if (!$wd)                        return ['success' => false, 'message' => 'No such withdrawal.'];
        if ($wd['status'] !== 'review')  return ['success' => false, 'message' => 'That withdrawal is not awaiting review (it is ' . $wd['status'] . ').'];
        if (!GameTill::configured())     return ['success' => false, 'message' => 'The game till is not configured, so nothing can be sent.'];

        $pid    = (int)$wd['player_id'];
        $amount = (int)$wd['amount_cents'];

        // Claim it. Losing this race means somebody else already acted.
        $claimed = Database::query(
            "UPDATE game_withdrawals
                SET status = 'approved', reviewed_by = ?, reviewed_at = NOW(), review_note = ?
              WHERE id = ? AND status = 'review'",
            [$adminId ?: null, mb_substr($note, 0, 255), $wid]
        )->rowCount();

        if ($claimed === 0) {
            return ['success' => false, 'message' => 'Somebody else just handled that withdrawal.'];
        }

        logActivity($adminId, 'game_withdrawal_approve', 'game',
            "withdrawal={$wid} player={$pid} amount={$amount}");

        $res = GameTill::sendWithdrawal(
            (string)$wd['msisdn'], $amount,
            GAME_NAME . ' withdrawal #' . $wid, 'Withdrawal'
        );

        if (empty($res['success'])) {
            // Daraja refused it. Release the hold so the player keeps the money.
            Database::beginTransaction();
            try {
                $f = Database::query(
                    "UPDATE game_withdrawals
                        SET status = 'failed', result_desc = ?, completed_at = NOW()
                      WHERE id = ? AND status = 'approved'",
                    [mb_substr((string)$res['message'], 0, 255), $wid]
                )->rowCount();
                if ($f === 1) Wallet::unlock($pid, $amount);
                Database::commit();
            } catch (Throwable $e) {
                Database::rollback();
                error_log("approveWithdrawal unlock {$wid}: " . $e->getMessage());
            }
            // The approve was already logged; without this the audit trail
            // shows a send with no outcome.
            logActivity($adminId, 'game_withdrawal_send_failed', 'game',
                "withdrawal={$wid} player={$pid} amount={$amount} reason="
                . mb_substr((string)$res['message'], 0, 160));
            Player::event($pid, 'withdraw_failed', "withdrawal={$wid} admin={$adminId}");
            return ['success' => false, 'message' => 'M-Pesa refused it: ' . $res['message']
                                                   . ' The hold has been released.'];
        }

        Database::query(
            "UPDATE game_withdrawals
                SET status = 'processing', b2c_conversation_id = ?, b2c_originator_id = ?
              WHERE id = ? AND status = 'approved'",
            [$res['conversation_id'] ?? null, $res['originator_id'] ?? null, $wid]
        );

        return ['success' => true,
                'message' => 'Sent to M-Pesa. It will confirm on the result callback.'];
    }

    /** Decline a withdrawal and give the player their money back. */
    public static function rejectWithdrawal(int $wid, int $adminId, string $note): array {
        if (trim($note) === '') {
            return ['success' => false, 'message' => 'Give a reason — the player is told what it says.'];
        }
        $wd = Database::fetchOne("SELECT * FROM game_withdrawals WHERE id = ?", [$wid]);
        if (!$wd) return ['success' => false, 'message' => 'No such withdrawal.'];
        if (!in_array($wd['status'], ['review', 'requested'], true)) {
            return ['success' => false, 'message' => 'Only a withdrawal awaiting review can be declined.'];
        }

        $pid    = (int)$wd['player_id'];
        $amount = (int)$wd['amount_cents'];

        Database::beginTransaction();
        try {
            $claimed = Database::query(
                "UPDATE game_withdrawals
                    SET status = 'rejected', reviewed_by = ?, reviewed_at = NOW(),
                        review_note = ?, result_desc = ?, completed_at = NOW()
                  WHERE id = ? AND status IN ('review','requested')",
                [$adminId ?: null, mb_substr($note, 0, 255), mb_substr($note, 0, 255), $wid]
            )->rowCount();

            if ($claimed === 0) {
                Database::rollback();
                return ['success' => false, 'message' => 'Somebody else just handled that withdrawal.'];
            }
            Wallet::unlock($pid, $amount);
            Database::commit();
        } catch (Throwable $e) {
            Database::rollback();
            throw $e;
        }

        logActivity($adminId, 'game_withdrawal_reject', 'game',
            "withdrawal={$wid} player={$pid} amount={$amount} reason={$note}");
        Player::event($pid, 'withdraw_rejected', "withdrawal={$wid}");

        return ['success' => true, 'message' => 'Declined. The money is back in the player\'s balance.'];
    }

    /**
     * Withdrawals that were approved but never got a conversation id — the
     * process died between claiming the row and M-Pesa answering.
     *
     * These are reported, never retried automatically: the first request
     * may have reached Safaricom even though we lost the reply, and a blind
     * retry could pay twice.
     */
    public static function stuckWithdrawals(): array {
        return Database::fetchAll(
            "SELECT w.*, p.msisdn
               FROM game_withdrawals w
               JOIN game_players p ON p.id = w.player_id
              WHERE w.status = 'approved'
                AND w.b2c_conversation_id IS NULL
                AND w.reviewed_at < DATE_SUB(NOW(), INTERVAL ? MINUTE)
              ORDER BY w.id ASC",
            [self::STUCK_AFTER_MINUTES]
        );
    }

    // ── KYC and player status ───────────────────────────────────────────

    /**
     * Record the outcome of an identity check. Manual by design: a small
     * operator verifies the ID against the M-Pesa registered name, and
     * whoever did it is written to the audit log.
     */
    public static function setKyc(int $playerId, string $status, string $reference, int $adminId): array {
        if (!in_array($status, ['none', 'pending', 'verified', 'rejected'], true)) {
            return ['success' => false, 'message' => 'Unknown KYC status.'];
        }
        if ($status === 'verified' && trim($reference) === '') {
            return ['success' => false, 'message' => 'Record the ID number you checked against.'];
        }
        $p = Database::fetchOne("SELECT id FROM game_players WHERE id = ?", [$playerId]);
        if (!$p) return ['success' => false, 'message' => 'No such player.'];

        Database::query(
            "UPDATE game_players SET kyc_status = ?, kyc_reference = ? WHERE id = ?",
            [$status, mb_substr(trim($reference), 0, 80) ?: null, $playerId]
        );
        logActivity($adminId, 'game_kyc_' . $status, 'game', "player={$playerId} ref={$reference}");
        Player::event($playerId, 'kyc_' . $status, "by_admin={$adminId}");

        return ['success' => true, 'message' => 'Identity check recorded as ' . $status . '.'];
    }

    /**
     * Suspend or reinstate a player.
     *
     * Suspending blocks staking but never touches the balance — a player
     * under investigation still owns their money.
     */
    public static function setPlayerStatus(int $playerId, string $status, int $adminId, string $note = ''): array {
        if (!in_array($status, ['active', 'suspended', 'closed'], true)) {
            return ['success' => false, 'message' => 'Unknown player status.'];
        }
        $open = Database::fetchOne(
            "SELECT id FROM game_rounds WHERE player_id = ? AND status = 'open' LIMIT 1", [$playerId]
        );
        if ($open && $status !== 'active') {
            return ['success' => false,
                    'message' => 'That player has a round in progress. Let it settle or void it first.'];
        }
        Database::query("UPDATE game_players SET status = ? WHERE id = ?", [$status, $playerId]);
        logActivity($adminId, 'game_player_' . $status, 'game', "player={$playerId} note={$note}");
        Player::event($playerId, 'status_' . $status, "by_admin={$adminId}");

        return ['success' => true, 'message' => 'Player is now ' . $status . '.'];
    }

    /**
     * Credit or debit a player by hand.
     *
     * Two legitimate uses: correcting something that went wrong, and
     * funding an account before the M-Pesa till is live. Both are real
     * money as far as the player is concerned, so this is super-admin
     * only, demands a written reason, and is written to the audit log
     * and to the player's own event history.
     *
     * A credit does NOT add cash to the till. The house is promising its
     * own money, so headroom on the dashboard falls by the same amount.
     */
    public const MAX_ADJUSTMENT_CENTS = 50000000;   // 500,000 per entry

    public static function adjustBalance(int $playerId, int $amountCents,
                                         string $reason, int $adminId): array {
        $reason = trim($reason);
        if ($reason === '') {
            return ['success' => false, 'message' => 'Write down why. This one is not optional.'];
        }
        if ($amountCents === 0) {
            return ['success' => false, 'message' => 'Enter an amount to add or take back.'];
        }
        if (abs($amountCents) > self::MAX_ADJUSTMENT_CENTS) {
            return ['success' => false,
                    'message' => 'Single adjustments are capped at KSh '
                               . number_format(self::MAX_ADJUSTMENT_CENTS / 100)
                               . '. Split it, or fix the cap in GameAdmin.'];
        }

        $p = Database::fetchOne("SELECT id, msisdn FROM game_players WHERE id = ?", [$playerId]);
        if (!$p) return ['success' => false, 'message' => 'No such player.'];

        // Taking money back must not push the balance below zero, and must
        // not reach into funds already held for a withdrawal in flight.
        if ($amountCents < 0) {
            $spare = Wallet::available($playerId);
            if ($spare < -$amountCents) {
                return ['success' => false,
                        'message' => 'They only have ' . number_format($spare / 100, 2)
                                   . ' not already held. Reduce the amount.'];
            }
        }

        Database::beginTransaction();
        try {
            $entry = Wallet::adjust(
                $playerId, $amountCents,
                'adjust:' . $playerId . ':' . $adminId . ':' . bin2hex(random_bytes(8)),
                ($amountCents > 0 ? 'Credit' : 'Debit') . ' by admin ' . $adminId . ': ' . $reason
            );
            Database::commit();
        } catch (Throwable $e) {
            Database::rollback();
            error_log("adjustBalance {$playerId}: " . $e->getMessage());
            return ['success' => false, 'message' => 'That did not post. Nothing was changed.'];
        }

        logActivity($adminId, 'game_balance_adjusted', 'game',
            "player={$playerId} amount={$amountCents} reason=" . mb_substr($reason, 0, 160));
        Player::event($playerId, $amountCents > 0 ? 'credited' : 'debited',
            "amount={$amountCents} by_admin={$adminId}");

        return ['success' => true,
                'message' => ($amountCents > 0 ? 'Credited ' : 'Took back ')
                           . number_format(abs($amountCents) / 100, 2)
                           . '. New balance ' . number_format(Wallet::balance($playerId) / 100, 2)
                           . '. House money, not till cash.'];
    }

    /**
     * Rebuild one player's cached balance from the ledger.
     *
     * The ledger is the record; game_wallets is only a cache of it, kept
     * so the player page does not sum thousands of rows on every load. If
     * the two ever disagree the cache is what is wrong, so this overwrites
     * the cache and never the ledger. Held funds are left alone — a hold
     * belongs to a withdrawal in flight, not to the ledger.
     */
    public static function reconcilePlayer(int $playerId, int $adminId): array {
        $p = Database::fetchOne("SELECT id FROM game_players WHERE id = ?", [$playerId]);
        if (!$p) return ['success' => false, 'message' => 'No such player.'];

        // reconcile() returns the drift it corrected, not the new balance.
        $before = Wallet::balance($playerId);
        $drift  = Wallet::reconcile($playerId);
        if ($drift === 0) {
            return ['success' => true, 'message' => 'Already agreed with the ledger. Nothing changed.'];
        }
        $after = $before + $drift;

        logActivity($adminId, 'game_wallet_reconciled', 'game',
                    "player={$playerId} before={$before} after={$after} drift={$drift}");
        Player::event($playerId, 'wallet_reconciled', "before={$before} after={$after} by_admin={$adminId}");

        return ['success' => true,
                'message' => 'Cached balance rebuilt from the ledger: '
                           . number_format($before / 100, 2) . ' → ' . number_format($after / 100, 2) . '.'];
    }

    // ── Operator figures ────────────────────────────────────────────────

    /**
     * Solvency: does the cash we hold cover what we owe?
     *
     * This is the number that matters most. Player balances and withheld
     * tax are both real obligations; everything left over is the house's.
     * If `headroom_cents` goes negative you cannot pay everyone who could
     * ask today, which is a licence problem long before it is a cash one.
     */
    public static function solvency(): array {
        $byAccount = [];
        foreach (Database::fetchAll(
            "SELECT account, SUM(amount_cents) AS v FROM game_ledger GROUP BY account"
        ) as $r) {
            $byAccount[$r['account']] = (int)$r['v'];
        }

        // mpesa_float is negative while the till holds player cash.
        $cashHeld  = -($byAccount['mpesa_float'] ?? 0);
        $owedPlayers = $byAccount['player_cash'] ?? 0;
        $owedTax     = ($byAccount['tax_excise'] ?? 0) + ($byAccount['tax_wht'] ?? 0);
        $liabilities = $owedPlayers + $owedTax;

        return [
            'cash_held_cents'    => $cashHeld,
            'owed_players_cents' => $owedPlayers,
            'owed_tax_cents'     => $owedTax,
            'liabilities_cents'  => $liabilities,
            'headroom_cents'     => $cashHeld - $liabilities,
            'solvent'            => ($cashHeld - $liabilities) >= 0,
            'locked_cents'       => (int)(Database::fetchOne(
                "SELECT COALESCE(SUM(locked_cents),0) AS v FROM game_wallets")['v'] ?? 0),
            'by_account'         => $byAccount,
        ];
    }

    /** Headline counters for the operator dashboard. */
    public static function overview(): array {
        $p = GameMath::params();

        $rounds = Database::fetchOne("
            SELECT COUNT(*)                                  AS plays,
                   COALESCE(SUM(stake_cents),0)              AS staked,
                   COALESCE(SUM(won = 1),0)                  AS wins,
                   COALESCE(SUM(CASE WHEN won = 1 THEN prize_cents ELSE 0 END),0) AS prizes
              FROM game_rounds WHERE status = 'settled'
        ") ?: [];

        $today = Database::fetchOne("
            SELECT COUNT(*)                                  AS plays,
                   COALESCE(SUM(stake_cents),0)              AS staked,
                   COALESCE(SUM(CASE WHEN won = 1 THEN prize_cents ELSE 0 END),0) AS prizes
              FROM game_rounds
             WHERE status = 'settled' AND DATE(settled_at) = CURDATE()
        ") ?: [];

        $staked = (int)($rounds['staked'] ?? 0);
        $prizes = (int)($rounds['prizes'] ?? 0);

        return [
            'params'          => $p,
            'plays'           => (int)($rounds['plays'] ?? 0),
            'staked_cents'    => $staked,
            'wins'            => (int)($rounds['wins'] ?? 0),
            'prizes_cents'    => $prizes,
            // Actual RTP to date. Expect it to wander far from the designed
            // figure until the play count is in the tens of thousands.
            'actual_rtp'      => $staked > 0 ? $prizes / $staked : null,
            'designed_rtp'    => $p['rtp'],
            'today_plays'     => (int)($today['plays'] ?? 0),
            'today_staked'    => (int)($today['staked'] ?? 0),
            'today_prizes'    => (int)($today['prizes'] ?? 0),
            'players'         => (int)(Database::fetchOne("SELECT COUNT(*) v FROM game_players")['v'] ?? 0),
            'players_active'  => (int)(Database::fetchOne("SELECT COUNT(*) v FROM game_players WHERE status='active'")['v'] ?? 0),
            'kyc_pending'     => (int)(Database::fetchOne("SELECT COUNT(*) v FROM game_players WHERE kyc_status IN ('none','pending')")['v'] ?? 0),
            'self_excluded'   => (int)(Database::fetchOne("SELECT COUNT(*) v FROM game_players WHERE self_excluded_until > NOW()")['v'] ?? 0),
            'reviews_waiting' => (int)(Database::fetchOne("SELECT COUNT(*) v FROM game_withdrawals WHERE status='review'")['v'] ?? 0),
            'in_flight'       => (int)(Database::fetchOne("SELECT COUNT(*) v FROM game_withdrawals WHERE status IN ('approved','processing')")['v'] ?? 0),
            'open_rounds'     => (int)(Database::fetchOne("SELECT COUNT(*) v FROM game_rounds WHERE status='open'")['v'] ?? 0),
        ];
    }

    /** Anything that means the books cannot be trusted. Should be empty. */
    public static function alarms(): array {
        $out = [];

        foreach (Wallet::imbalances(20) as $e) {
            $out[] = ['level' => 'critical',
                      'text'  => "Ledger entry {$e['entry_uid']} does not balance (off by "
                               . GameMath::ksh((int)$e['drift_cents']) . ')'];
        }
        foreach (Wallet::drift(20) as $d) {
            $out[] = ['level' => 'critical',
                      'text'  => "Player {$d['player_id']} cached balance is off the ledger by "
                               . GameMath::ksh((int)$d['drift_cents'])];
        }
        $s = self::solvency();
        if (!$s['solvent']) {
            $out[] = ['level' => 'critical',
                      'text'  => 'Cash held does not cover what is owed — short by '
                               . GameMath::ksh(-$s['headroom_cents'])];
        }
        foreach (self::stuckWithdrawals() as $w) {
            $out[] = ['level' => 'warning',
                      'text'  => "Withdrawal #{$w['id']} was approved but M-Pesa never answered. "
                               . 'Check the till statement before retrying — it may already be paid.'];
        }
        return $out;
    }

    /** The review queue, newest first. */
    public static function reviewQueue(): array {
        return Database::fetchAll("
            SELECT w.*, p.msisdn, p.display_name, p.kyc_status, p.created_at AS joined_at,
                   (SELECT COALESCE(SUM(d.amount_cents),0) FROM game_deposits d
                     WHERE d.player_id = p.id AND d.status = 'success')      AS deposited_cents,
                   (SELECT COALESCE(SUM(r.prize_cents),0) FROM game_rounds r
                     WHERE r.player_id = p.id AND r.won = 1)                 AS won_cents,
                   wal.balance_cents, wal.locked_cents
              FROM game_withdrawals w
              JOIN game_players p   ON p.id = w.player_id
              LEFT JOIN game_wallets wal ON wal.player_id = p.id
             WHERE w.status = 'review'
             ORDER BY w.id ASC
        ");
    }

    public static function recentWithdrawals(int $limit = 25): array {
        $limit = max(1, min(200, $limit));
        return Database::fetchAll("
            SELECT w.id, w.player_id, w.msisdn, w.amount_cents, w.status,
                   w.mpesa_receipt, w.result_desc, w.created_at, w.completed_at,
                   u.name AS reviewer
              FROM game_withdrawals w
              LEFT JOIN admin_users u ON u.id = w.reviewed_by
             ORDER BY w.id DESC LIMIT {$limit}
        ");
    }
}
