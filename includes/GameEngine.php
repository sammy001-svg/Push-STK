<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/Wallet.php';
require_once __DIR__ . '/GameMath.php';
require_once __DIR__ . '/../config/game.php';

/**
 * Numba Rush round engine.
 *
 * The outcome is decided by the SERVER, from a seed committed before the
 * player sees anything, and is fixed the moment the stake is taken. The
 * counter animation in the browser reveals that outcome; it does not
 * influence it, and no client input reaches this calculation.
 *
 * Provably fair:
 *   - commit(): stores a random 32-byte server seed, returns only
 *     sha256(seed) plus the nonce and the client seed.
 *   - reveal(): returns the seed, so the player can recompute every
 *     target and landed value with verify() and check the hit themselves.
 *
 * Derivation, per draw i (0-based):
 *   t_i = HMAC-SHA256(seed, "<client>:<nonce>:<i>:target")
 *   l_i = HMAC-SHA256(seed, "<client>:<nonce>:<i>:landed")
 *   target = MIN + tol + (first 52 bits of t_i mod (SPAN - 2*tol))
 *   landed = MIN +       (first 52 bits of l_i mod SPAN)
 *
 * 52 bits keeps the arithmetic exact in JavaScript (< 2^53) so a player
 * can verify in a browser. Modulo bias is bounded by SPAN / 2^52,
 * about 4.4e-13 — far below any detectable effect.
 */
final class GameEngine {

    public const E_TILL        = 'till_not_configured';
    public const E_TIER        = 'unknown_tier';
    public const E_FUNDS       = 'insufficient_funds';
    public const E_BLOCKED     = 'player_blocked';
    public const E_UNVERIFIED  = 'age_not_verified';
    public const E_OPEN_ROUND  = 'round_already_open';
    public const E_NOT_OPEN    = 'round_not_open';

    // ── Eligibility ─────────────────────────────────────────────────────

    /**
     * Everything that must be true before a player may stake.
     * Returns [] when the player may play, else a list of reasons.
     */
    public static function blockers(array $player): array {
        $out = [];
        if (($player['status'] ?? '') !== 'active')        $out[] = self::E_BLOCKED;
        if (empty($player['age_verified_at']))             $out[] = self::E_UNVERIFIED;
        if (!empty($player['self_excluded_until'])
            && strtotime($player['self_excluded_until']) > time()) {
            $out[] = 'self_excluded';
        }
        return $out;
    }

    // ── Commit: take the stake and fix the outcome ──────────────────────

    /**
     * Open a round. Debits the stake, derives all three draws from a fresh
     * committed seed, and stores them — but reveals nothing yet.
     *
     * Returns the commitment the player needs to verify later.
     */
    public static function commit(int $playerId, int $tierId, string $clientSeed = ''): array {
        $tier = game_tier($tierId);
        if (!$tier) throw new RuntimeException(self::E_TIER);

        $player = Database::fetchOne("SELECT * FROM game_players WHERE id = ?", [$playerId]);
        if (!$player) throw new RuntimeException(self::E_BLOCKED);
        $blockers = self::blockers($player);
        if ($blockers) throw new RuntimeException($blockers[0]);

        // One open round at a time, or a player could hold several stakes
        // in flight and cherry-pick which to settle.
        $open = Database::fetchOne(
            "SELECT id FROM game_rounds WHERE player_id = ? AND status = 'open' LIMIT 1",
            [$playerId]
        );
        if ($open) throw new RuntimeException(self::E_OPEN_ROUND);

        $p           = GameMath::params();
        $stakeCents  = (int)$tier['stake_cents'];
        $prizeCents  = (int)$tier['prize_cents'];
        $exciseCents = GameMath::exciseOnStake($stakeCents);

        if (Wallet::available($playerId) < $stakeCents) {
            throw new RuntimeException(self::E_FUNDS);
        }

        $seed       = bin2hex(random_bytes(32));
        $seedHash   = hash('sha256', $seed);
        $clientSeed = self::sanitiseClientSeed($clientSeed);

        Database::beginTransaction();
        try {
            $nonce = 1 + (int)(Database::fetchOne(
                "SELECT COALESCE(MAX(nonce),0) AS n FROM game_rounds WHERE player_id = ? FOR UPDATE",
                [$playerId]
            )['n'] ?? 0);

            $draws = self::derive($seed, $clientSeed, $nonce, $p['tolerance']);
            $hits  = 0;
            foreach ($draws as $d) if ($d['hit']) $hits++;
            $won   = $hits >= GAME_NEED_HITS;

            $roundId = Database::insert('game_rounds', [
                'player_id'        => $playerId,
                'tier_id'          => $tierId,
                'stake_cents'      => $stakeCents,
                'prize_cents'      => $prizeCents,
                'server_seed'      => null,                 // withheld until settle
                'server_seed_hash' => $seedHash,
                'client_seed'      => $clientSeed,
                'nonce'            => $nonce,
                'tolerance'        => $p['tolerance'],
                'range_min'        => GAME_MIN,
                'range_max'        => GAME_MAX,
                'odds_one_in'      => $p['odds_one_in'],
                'rtp_bp'           => (int)round($p['rtp'] * 10000),
                'draws'            => json_encode($draws),
                'hits'             => $hits,
                'won'              => $won ? 1 : 0,
                'status'           => 'open',
            ]);

            Wallet::debitStake($playerId, $stakeCents, $exciseCents, $roundId);

            // The seed is parked where the settle step can find it, but is
            // not in the round row yet, so a leaked read cannot expose it.
            Database::query(
                "INSERT INTO settings (setting_key, setting_value, setting_group)
                 VALUES (?, ?, 'game_seeds')
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)",
                ['game_seed_round_' . $roundId, $seed]
            );

            Database::commit();
        } catch (Throwable $e) {
            Database::rollback();
            throw $e;
        }

        self::event($playerId, 'round_commit', "round={$roundId} tier={$tierId}");

        return [
            'round_id'         => $roundId,
            'nonce'            => $nonce,
            'client_seed'      => $clientSeed,
            'server_seed_hash' => $seedHash,
            'tier_id'          => $tierId,
            'stake_cents'      => $stakeCents,
            'prize_cents'      => $prizeCents,
            'tolerance'        => $p['tolerance'],
            'range'            => [GAME_MIN, GAME_MAX],
            'odds_one_in'      => $p['odds_one_in'],
            'draws'            => GAME_DRAWS,
            'need_hits'        => GAME_NEED_HITS,
            'balance_cents'    => Wallet::balance($playerId),
        ];
    }

    /**
     * Reveal one draw for the animation. Reads what commit() already fixed;
     * nothing is computed here, so the order a player asks in cannot change
     * the result.
     */
    public static function peek(int $playerId, int $roundId, int $index): array {
        $r = self::ownedRound($playerId, $roundId);
        if ($r['status'] !== 'open') throw new RuntimeException(self::E_NOT_OPEN);

        $draws = json_decode((string)$r['draws'], true) ?: [];
        if (!isset($draws[$index])) throw new InvalidArgumentException('No such draw.');

        return [
            'index'     => $index,
            'target'    => (int)$draws[$index]['target'],
            'landed'    => (int)$draws[$index]['landed'],
            'delta'     => (int)$draws[$index]['delta'],
            'hit'       => (bool)$draws[$index]['hit'],
            'tolerance' => (int)$r['tolerance'],
            'remaining' => max(0, GAME_DRAWS - ($index + 1)),
        ];
    }

    // ── Settle: pay, reveal the seed, close the round ────────────────────

    /** Idempotent. Calling twice pays once. */
    public static function settle(int $playerId, int $roundId): array {
        $r = self::ownedRound($playerId, $roundId);

        if ($r['status'] === 'settled') {
            return self::receipt($r, Wallet::balance($playerId), false);
        }
        if ($r['status'] !== 'open') throw new RuntimeException(self::E_NOT_OPEN);

        $seedRow = Database::fetchOne(
            "SELECT setting_value FROM settings WHERE setting_key = ?",
            ['game_seed_round_' . $roundId]
        );
        $seed = (string)($seedRow['setting_value'] ?? '');

        $prize = (int)$r['prize_cents'];
        $won   = (bool)$r['won'];
        $wht   = $won ? GameMath::whtOnWinnings($prize) : 0;
        $net   = $won ? $prize - $wht : 0;

        Database::beginTransaction();
        try {
            // Only settle a row still open — two concurrent settles cannot
            // both pass this.
            $claimed = Database::query(
                "UPDATE game_rounds
                    SET status = 'settled', settled_at = NOW(3),
                        server_seed = ?, wht_cents = ?, net_payout_cents = ?
                  WHERE id = ? AND status = 'open'",
                [$seed !== '' ? $seed : null, $wht, $net, $roundId]
            )->rowCount();

            if ($claimed === 0) {
                Database::rollback();
                $fresh = self::ownedRound($playerId, $roundId);
                return self::receipt($fresh, Wallet::balance($playerId), false);
            }

            if ($won) {
                Wallet::creditPayout($playerId, $prize, $wht, $roundId);
            }

            Database::query("DELETE FROM settings WHERE setting_key = ?",
                ['game_seed_round_' . $roundId]);

            Database::commit();
        } catch (Throwable $e) {
            Database::rollback();
            throw $e;
        }

        self::event($playerId, $won ? 'round_won' : 'round_lost',
            "round={$roundId} hits={$r['hits']} net=" . $net);

        $r['status']           = 'settled';
        $r['server_seed']      = $seed;
        $r['wht_cents']        = $wht;
        $r['net_payout_cents'] = $net;

        return self::receipt($r, Wallet::balance($playerId), true);
    }

    /**
     * Void an open round and refund the stake — used for rounds abandoned
     * past GAME_ROUND_TTL_SECONDS. The player keeps their money.
     */
    public static function voidStale(int $limit = 100): int {
        $rows = Database::fetchAll(
            "SELECT id, player_id, stake_cents FROM game_rounds
              WHERE status = 'open'
                AND created_at < DATE_SUB(NOW(), INTERVAL ? SECOND)
              ORDER BY id ASC LIMIT {$limit}",
            [GAME_ROUND_TTL_SECONDS]
        );

        $n = 0;
        foreach ($rows as $row) {
            $rid    = (int)$row['id'];
            $pid    = (int)$row['player_id'];
            $stake  = (int)$row['stake_cents'];
            $excise = GameMath::exciseOnStake($stake);

            Database::beginTransaction();
            try {
                $claimed = Database::query(
                    "UPDATE game_rounds
                        SET status = 'voided', settled_at = NOW(3),
                            void_reason = 'abandoned past round TTL'
                      WHERE id = ? AND status = 'open'",
                    [$rid]
                )->rowCount();

                if ($claimed === 1) {
                    Wallet::refundStake($pid, $stake, $excise, $rid, 'round abandoned');
                    Database::query("DELETE FROM settings WHERE setting_key = ?",
                        ['game_seed_round_' . $rid]);
                    $n++;
                }
                Database::commit();
            } catch (Throwable $e) {
                Database::rollback();
                error_log("voidStale round {$rid}: " . $e->getMessage());
            }
        }
        return $n;
    }

    // ── Verification (what a player or auditor runs) ─────────────────────

    /**
     * Recompute a settled round from its revealed seed and confirm the
     * stored draws match. Returns ok=false if anything disagrees.
     */
    public static function verify(int $roundId): array {
        $r = Database::fetchOne("SELECT * FROM game_rounds WHERE id = ?", [$roundId]);
        if (!$r)                             return ['ok' => false, 'reason' => 'no such round'];
        if ($r['status'] !== 'settled')      return ['ok' => false, 'reason' => 'not settled yet'];
        if (empty($r['server_seed']))        return ['ok' => false, 'reason' => 'seed not revealed'];

        $seed = (string)$r['server_seed'];
        if (hash('sha256', $seed) !== $r['server_seed_hash']) {
            return ['ok' => false, 'reason' => 'seed does not match the published hash'];
        }

        $expected = self::derive($seed, (string)$r['client_seed'],
                                 (int)$r['nonce'], (int)$r['tolerance']);
        $stored   = json_decode((string)$r['draws'], true) ?: [];

        $ok = json_encode($expected) === json_encode($stored);
        return [
            'ok'       => $ok,
            'reason'   => $ok ? 'seed, hash and draws all agree' : 'recomputed draws differ from stored',
            'expected' => $expected,
            'stored'   => $stored,
        ];
    }

    // ── Derivation ───────────────────────────────────────────────────────

    /** All draws for a round. Pure: same inputs, same output, always. */
    public static function derive(string $seed, string $clientSeed, int $nonce, int $tol): array {
        $span       = GameMath::span();
        $targetSpan = $span - 2 * $tol;      // target keeps `tol` clear of both ends
        $draws      = [];

        for ($i = 0; $i < GAME_DRAWS; $i++) {
            $base   = "{$clientSeed}:{$nonce}:{$i}";
            $target = GAME_MIN + $tol + (self::bits52($seed, $base . ':target') % $targetSpan);
            $landed = GAME_MIN       + (self::bits52($seed, $base . ':landed') % $span);
            $delta  = abs($landed - $target);

            $draws[] = [
                'i'      => $i,
                'target' => $target,
                'landed' => $landed,
                'delta'  => $delta,
                'hit'    => $delta <= $tol,
            ];
        }
        return $draws;
    }

    /**
     * First 52 bits of HMAC-SHA256($seed, $msg) as an integer.
     * 52 bits so a browser can reproduce it exactly with Number.
     */
    private static function bits52(string $seed, string $msg): int {
        $hex = hash_hmac('sha256', $msg, $seed);
        return (int)hexdec(substr($hex, 0, 13));   // 13 hex chars = 52 bits
    }

    private static function sanitiseClientSeed(string $s): string {
        $s = preg_replace('/[^A-Za-z0-9_-]/', '', $s) ?? '';
        $s = substr($s, 0, 64);
        return $s !== '' ? $s : bin2hex(random_bytes(8));
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private static function ownedRound(int $playerId, int $roundId): array {
        $r = Database::fetchOne(
            "SELECT * FROM game_rounds WHERE id = ? AND player_id = ?",
            [$roundId, $playerId]
        );
        if (!$r) throw new RuntimeException('round_not_found');
        return $r;
    }

    private static function receipt(array $r, int $balance, bool $fresh): array {
        return [
            'round_id'         => (int)$r['id'],
            'status'           => $r['status'],
            'won'              => (bool)$r['won'],
            'hits'             => (int)$r['hits'],
            'need_hits'        => GAME_NEED_HITS,
            'draws'            => json_decode((string)$r['draws'], true) ?: [],
            'stake_cents'      => (int)$r['stake_cents'],
            'prize_cents'      => (int)$r['prize_cents'],
            'wht_cents'        => (int)$r['wht_cents'],
            'net_payout_cents' => (int)$r['net_payout_cents'],
            'balance_cents'    => $balance,
            // The commitment, now openable
            'server_seed'      => $r['server_seed'] ?: null,
            'server_seed_hash' => $r['server_seed_hash'],
            'client_seed'      => $r['client_seed'],
            'nonce'            => (int)$r['nonce'],
            'tolerance'        => (int)$r['tolerance'],
            'newly_settled'    => $fresh,
        ];
    }

    private static function event(?int $playerId, string $event, string $detail = ''): void {
        try {
            Database::insert('game_events', [
                'player_id'  => $playerId,
                'event'      => $event,
                'detail'     => mb_substr($detail, 0, 255),
                'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
                'user_agent' => mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255),
            ]);
        } catch (Throwable) { /* never block a round on logging */ }
    }
}
