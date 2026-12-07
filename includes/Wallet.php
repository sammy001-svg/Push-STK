<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/../config/game.php';

/**
 * Player wallet, backed by an append-only double-entry ledger.
 *
 * Rules this class enforces, because a gaming regulator will ask:
 *   1. game_ledger is append-only. Nothing is updated or deleted; a
 *      mistake is corrected by posting its reverse.
 *   2. Every entry's legs sum to exactly zero, checked before the write.
 *   3. Every write carries an idempotency key. A replayed M-Pesa callback
 *      or a double-tapped button collides on a unique index instead of
 *      moving money twice.
 *   4. game_wallets is a cache. The ledger is the truth. reconcile()
 *      rebuilds the cache and drift() reports any disagreement.
 *
 * All amounts are integer cents.
 *
 * ── SIGN CONVENTION (read this before adding a movement) ──────────────
 *
 * Every leg is signed so that POSITIVE means "this account's holder is
 * owed more", and every entry sums to zero. The point of this choice is
 * that a player's balance is a plain sum with no negation anywhere:
 *
 *     SELECT SUM(amount_cents) WHERE account='player_cash' AND player_id=?
 *
 * Per account, a POSITIVE leg means:
 *   player_cash    the player has more money
 *   player_locked  more of their money is held for a withdrawal
 *   tax_excise     more excise is owed to KRA
 *   tax_wht        more withholding tax is owed to KRA
 *   house_stakes   the house earned stake revenue
 *   house_payouts  (rare) a prize was clawed back
 *   mpesa_float    cash LEFT the till
 *   house_adjust   the house gained (a fee, a write-off)
 *
 * So mpesa_float runs negative while the till holds player cash. That is
 * correct here: the till's money is not the house's. v_game_trial_balance
 * presents it with natural labels for anyone reading a report.
 */
final class Wallet {

    /** Thrown when a debit would overdraw a player. */
    public const E_INSUFFICIENT = 'insufficient_funds';

    // ── Reads ───────────────────────────────────────────────────────────

    public static function balance(int $playerId): int {
        $row = Database::fetchOne(
            "SELECT balance_cents FROM game_wallets WHERE player_id = ?", [$playerId]
        );
        return (int)($row['balance_cents'] ?? 0);
    }

    public static function locked(int $playerId): int {
        $row = Database::fetchOne(
            "SELECT locked_cents FROM game_wallets WHERE player_id = ?", [$playerId]
        );
        return (int)($row['locked_cents'] ?? 0);
    }

    /** Spendable: balance less anything held for a pending withdrawal. */
    public static function available(int $playerId): int {
        $row = Database::fetchOne(
            "SELECT balance_cents, locked_cents FROM game_wallets WHERE player_id = ?", [$playerId]
        );
        if (!$row) return 0;
        return max(0, (int)$row['balance_cents'] - (int)$row['locked_cents']);
    }

    /** Authoritative balance, straight from the ledger. */
    public static function ledgerBalance(int $playerId): int {
        return (int)(Database::fetchOne(
            "SELECT COALESCE(SUM(amount_cents),0) AS v
               FROM game_ledger WHERE account = 'player_cash' AND player_id = ?",
            [$playerId]
        )['v'] ?? 0);
    }

    public static function ensureWallet(int $playerId): void {
        Database::query(
            "INSERT INTO game_wallets (player_id, balance_cents) VALUES (?, 0)
             ON DUPLICATE KEY UPDATE player_id = player_id",
            [$playerId]
        );
    }

    // ── Core posting primitive ──────────────────────────────────────────

    /**
     * Post one balanced entry.
     *
     * $legs: [['account'=>..., 'player_id'=>?int, 'amount_cents'=>int(signed)], ...]
     *
     * Returns ['entry_uid'=>string, 'replayed'=>bool]. On a replay nothing
     * is written and the original entry_uid comes back, so callers are
     * safe to retry.
     *
     * Must be called inside a transaction the caller owns.
     */
    public static function post(array $legs, string $refType, ?int $refId,
                                string $idempotencyKey, string $memo = ''): array {
        if (count($legs) < 2) {
            throw new InvalidArgumentException('A ledger entry needs at least two legs.');
        }

        $sum = 0;
        foreach ($legs as $l) {
            if (!isset($l['account'], $l['amount_cents'])) {
                throw new InvalidArgumentException('Each leg needs account and amount_cents.');
            }
            if (!is_int($l['amount_cents'])) {
                throw new InvalidArgumentException('amount_cents must be an integer (cents).');
            }
            $sum += $l['amount_cents'];
        }
        if ($sum !== 0) {
            throw new RuntimeException("Unbalanced ledger entry: legs sum to {$sum}, must be 0.");
        }

        // Claim the key first. A duplicate throws on the primary key, which
        // is how a replay is detected without a read-then-write race.
        $uid = bin2hex(random_bytes(16));
        try {
            Database::query(
                "INSERT INTO game_ledger_keys (idempotency_key, entry_uid) VALUES (?, ?)",
                [$idempotencyKey, $uid]
            );
        } catch (PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) === 1062) {
                $prior = Database::fetchOne(
                    "SELECT entry_uid FROM game_ledger_keys WHERE idempotency_key = ?",
                    [$idempotencyKey]
                );
                return ['entry_uid' => (string)($prior['entry_uid'] ?? ''), 'replayed' => true];
            }
            throw $e;
        }

        $rows = [];
        foreach ($legs as $l) {
            $rows[] = [
                'entry_uid'    => $uid,
                'account'      => $l['account'],
                'player_id'    => $l['player_id'] ?? null,
                'amount_cents' => $l['amount_cents'],
                'ref_type'     => $refType,
                'ref_id'       => $refId,
                'memo'         => $memo !== '' ? mb_substr($memo, 0, 190) : null,
            ];
        }
        Database::bulkInsert('game_ledger', $rows);

        // Roll the cached balance forward by the player legs only.
        foreach ($legs as $l) {
            if ($l['account'] === 'player_cash' && !empty($l['player_id'])) {
                self::ensureWallet((int)$l['player_id']);
                Database::query(
                    "UPDATE game_wallets SET balance_cents = balance_cents + ? WHERE player_id = ?",
                    [$l['amount_cents'], (int)$l['player_id']]
                );
            }
        }

        return ['entry_uid' => $uid, 'replayed' => false];
    }

    // ── Money movements ─────────────────────────────────────────────────

    /**
     * Credit a confirmed M-Pesa deposit.
     * Cash arrives at the till and lands in the player's balance.
     */
    public static function creditDeposit(int $playerId, int $amountCents, int $depositId,
                                         string $receipt): array {
        if ($amountCents <= 0) throw new InvalidArgumentException('Deposit must be positive.');
        return self::post(
            [
                // Cash arrived at the till on the player's behalf, so the
                // float leg is negative: the house is holding, not earning.
                ['account' => 'mpesa_float', 'amount_cents' => -$amountCents],
                ['account' => 'player_cash', 'player_id' => $playerId, 'amount_cents' => $amountCents],
            ],
            'deposit', $depositId,
            'deposit:' . $receipt,                 // M-Pesa's receipt is the key
            'M-Pesa deposit ' . $receipt
        );
    }

    /**
     * Take a stake. Excise is split out of the stake here, so the house
     * never books tax money as its own revenue.
     */
    public static function debitStake(int $playerId, int $stakeCents, int $exciseCents,
                                      int $roundId): array {
        if ($stakeCents <= 0) throw new InvalidArgumentException('Stake must be positive.');
        if ($exciseCents < 0 || $exciseCents >= $stakeCents) {
            throw new InvalidArgumentException('Excise must be between 0 and the stake.');
        }
        if (self::available($playerId) < $stakeCents) {
            throw new RuntimeException(self::E_INSUFFICIENT);
        }
        return self::post(
            [
                ['account' => 'player_cash',  'player_id' => $playerId, 'amount_cents' => -$stakeCents],
                ['account' => 'tax_excise',   'amount_cents' => $exciseCents],
                ['account' => 'house_stakes', 'amount_cents' => $stakeCents - $exciseCents],
            ],
            'stake', $roundId,
            'stake:round:' . $roundId,
            'Stake on round ' . $roundId
        );
    }

    /**
     * Pay a prize. WHT is withheld at source — the player's balance only
     * ever rises by the net, which is what they can withdraw.
     */
    public static function creditPayout(int $playerId, int $prizeCents, int $whtCents,
                                        int $roundId): array {
        if ($prizeCents <= 0) throw new InvalidArgumentException('Prize must be positive.');
        if ($whtCents < 0 || $whtCents > $prizeCents) {
            throw new InvalidArgumentException('WHT must be between 0 and the prize.');
        }
        $net = $prizeCents - $whtCents;
        return self::post(
            [
                ['account' => 'house_payouts', 'amount_cents' => -$prizeCents],
                ['account' => 'tax_wht',       'amount_cents' => $whtCents],
                ['account' => 'player_cash',   'player_id' => $playerId, 'amount_cents' => $net],
            ],
            'payout', $roundId,
            'payout:round:' . $roundId,
            'Prize on round ' . $roundId
        );
    }

    /** Give a stake back — voided round, or a draw that never completed. */
    public static function refundStake(int $playerId, int $stakeCents, int $exciseCents,
                                       int $roundId, string $reason): array {
        return self::post(
            [
                ['account' => 'house_stakes', 'amount_cents' => -($stakeCents - $exciseCents)],
                ['account' => 'tax_excise',   'amount_cents' => -$exciseCents],
                ['account' => 'player_cash',  'player_id' => $playerId, 'amount_cents' => $stakeCents],
            ],
            'refund', $roundId,
            'refund:round:' . $roundId,
            mb_substr('Refund: ' . $reason, 0, 190)
        );
    }

    /**
     * Hold funds while a withdrawal is in flight, so the same money cannot
     * also be staked. Balance is untouched; only `locked` moves.
     */
    public static function lock(int $playerId, int $amountCents): void {
        $n = Database::query(
            "UPDATE game_wallets
                SET locked_cents = locked_cents + ?
              WHERE player_id = ?
                AND balance_cents - locked_cents >= ?",
            [$amountCents, $playerId, $amountCents]
        )->rowCount();
        if ($n === 0) throw new RuntimeException(self::E_INSUFFICIENT);
    }

    public static function unlock(int $playerId, int $amountCents): void {
        Database::query(
            "UPDATE game_wallets
                SET locked_cents = GREATEST(locked_cents - ?, 0)
              WHERE player_id = ?",
            [$amountCents, $playerId]
        );
    }

    /** Withdrawal paid: release the hold and move the cash off the books. */
    public static function settleWithdrawal(int $playerId, int $amountCents, int $feeCents,
                                            int $withdrawalId, string $receipt): array {
        $entry = self::post(
            [
                ['account' => 'player_cash', 'player_id' => $playerId, 'amount_cents' => -$amountCents],
                // Cash left the till, so the float leg is positive.
                ['account' => 'mpesa_float', 'amount_cents' => $amountCents - $feeCents],
                ['account' => 'house_adjust','amount_cents' => $feeCents],
            ],
            'withdrawal', $withdrawalId,
            'withdrawal:' . $withdrawalId,
            'Withdrawal ' . $receipt
        );
        if (!$entry['replayed']) self::unlock($playerId, $amountCents);
        return $entry;
    }

    /**
     * Operator adjustment: move money between a player and the house.
     *
     * Positive credits the player (goodwill, a correction in their favour,
     * funding a test account before the till is live); negative takes it
     * back. It does NOT put cash in the till — a credit posted here is the
     * house promising its own money, so it widens the gap the solvency
     * panel reports. That is deliberate: the figure should move.
     *
     * The key makes each adjustment unique, so a double-submitted form
     * posts once.
     */
    public static function adjust(int $playerId, int $amountCents,
                                  string $key, string $memo): array {
        if ($amountCents === 0) {
            throw new InvalidArgumentException('An adjustment of zero is not an adjustment.');
        }
        return self::post(
            [
                ['account' => 'player_cash',  'player_id' => $playerId, 'amount_cents' => $amountCents],
                // Mirror leg: the house gains what the player does not.
                ['account' => 'house_adjust', 'amount_cents' => -$amountCents],
            ],
            'adjustment', $playerId,
            $key,
            mb_substr($memo, 0, 190)
        );
    }

    // ── Reconciliation ──────────────────────────────────────────────────

    /** Rebuild one player's cached balance from the ledger. Returns the drift it fixed. */
    public static function reconcile(int $playerId): int {
        $truth  = self::ledgerBalance($playerId);
        $cached = self::balance($playerId);
        if ($truth !== $cached) {
            self::ensureWallet($playerId);
            Database::query(
                "UPDATE game_wallets SET balance_cents = ? WHERE player_id = ?",
                [$truth, $playerId]
            );
        }
        return $truth - $cached;
    }

    /** Players whose cache disagrees with the ledger. Should always be empty. */
    public static function drift(int $limit = 50): array {
        return Database::fetchAll(
            "SELECT * FROM v_game_wallet_drift ORDER BY ABS(drift_cents) DESC LIMIT ?",
            [$limit]
        );
    }

    /** Entries whose legs do not sum to zero. Should always be empty. */
    public static function imbalances(int $limit = 50): array {
        return Database::fetchAll(
            "SELECT * FROM v_game_ledger_imbalance ORDER BY posted_at DESC LIMIT ?",
            [$limit]
        );
    }

    /** Statement rows for the player's history screen. */
    public static function statement(int $playerId, int $limit = 50, int $offset = 0): array {
        return Database::fetchAll(
            "SELECT id, amount_cents, ref_type, ref_id, memo, created_at
               FROM game_ledger
              WHERE account = 'player_cash' AND player_id = ?
              ORDER BY id DESC
              LIMIT {$limit} OFFSET {$offset}",
            [$playerId]
        );
    }
}
