<?php
require_once __DIR__ . '/../config/game.php';

/**
 * Pure functions for the game's odds, return-to-player and tax.
 *
 * Everything here is deterministic and side-effect free so it can be
 * unit-tested and handed to an auditor. No database, no randomness.
 *
 * The draw: a counter covers GAME_MIN..GAME_MAX inclusive. Each draw has a
 * target T and a landed value L, both uniform over that range. The draw is
 * a hit when |L - T| <= tolerance. A play is GAME_DRAWS draws and wins on
 * GAME_NEED_HITS or more hits.
 */
final class GameMath {

    /** Distinct values the counter can land on. */
    public static function span(): int {
        return GAME_MAX - GAME_MIN + 1;
    }

    /**
     * Probability one draw lands in the zone.
     *
     * The target is always drawn at least `tol` from each end of the range,
     * so the winning zone is always exactly 2*tol+1 values wide — that is
     * what keeps this exact rather than an approximation near the edges.
     */
    public static function pPerDraw(int $tol): float {
        $w = 2 * $tol + 1;
        return min(1.0, $w / self::span());
    }

    /** Probability of at least GAME_NEED_HITS hits out of GAME_DRAWS. */
    public static function pWin(int $tol): float {
        $p = self::pPerDraw($tol);
        $n = GAME_DRAWS;
        $k = GAME_NEED_HITS;
        $total = 0.0;
        for ($i = $k; $i <= $n; $i++) {
            $total += self::choose($n, $i) * ($p ** $i) * ((1 - $p) ** ($n - $i));
        }
        return $total;
    }

    /** "1 in N" as players see it. */
    public static function oddsOneIn(int $tol): int {
        $p = self::pWin($tol);
        return $p > 0 ? (int)round(1 / $p) : PHP_INT_MAX;
    }

    /** Return to player for a prize that is $mult times the stake. */
    public static function rtp(int $tol, int $mult): float {
        return $mult * self::pWin($tol);
    }

    /**
     * Widest zone whose RTP does not exceed $targetRtp.
     *
     * Deliberately not "closest to target": overshooting the RTP is the
     * expensive direction, so this stays on the safe side of the number.
     */
    public static function solveTolerance(float $targetRtp, int $mult): int {
        $best = 1;
        $max  = intdiv(self::span() - 1, 2);
        for ($t = 1; $t <= $max; $t++) {
            if (self::rtp($t, $mult) <= $targetRtp) $best = $t; else break;
        }
        return $best;
    }

    /**
     * The live parameters, derived once from config. Snapshot these onto
     * every round so an audit can see what was advertised at play time.
     */
    public static function params(): array {
        static $p = null;
        if ($p !== null) return $p;

        $tol = self::solveTolerance(GAME_TARGET_RTP, GAME_PRIZE_MULT);
        return $p = [
            'tolerance'  => $tol,
            'span'       => self::span(),
            'p_per_draw' => self::pPerDraw($tol),
            'p_win'      => self::pWin($tol),
            'odds_one_in'=> self::oddsOneIn($tol),
            'rtp'        => self::rtp($tol, GAME_PRIZE_MULT),
            'multiplier' => GAME_PRIZE_MULT,
            'draws'      => GAME_DRAWS,
            'need_hits'  => GAME_NEED_HITS,
        ];
    }

    // ── Tax ─────────────────────────────────────────────────────────────
    // Rates come from config and are illustrative defaults; these
    // functions only apply whatever rate is configured.

    /** Excise duty on the amount staked. Rounded up — never under-remit. */
    public static function exciseOnStake(int $stakeCents, ?float $rate = null): int {
        return (int)ceil($stakeCents * ($rate ?? GAME_EXCISE_RATE));
    }

    /** Withholding tax on winnings. Rounded up. */
    public static function whtOnWinnings(int $prizeCents, ?float $rate = null): int {
        return (int)ceil($prizeCents * ($rate ?? GAME_WHT_RATE));
    }

    /** What the player actually receives after WHT is withheld. */
    public static function netPayout(int $prizeCents, ?float $rate = null): int {
        return $prizeCents - self::whtOnWinnings($prizeCents, $rate);
    }

    /**
     * Operator position on a single settled play, in cents.
     * $paidPrizeCents is 0 on a losing play.
     */
    public static function operatorPosition(int $stakeCents, int $paidPrizeCents): array {
        $excise = self::exciseOnStake($stakeCents);
        $ggr    = $stakeCents - $excise - $paidPrizeCents;
        $gaming = $ggr > 0 ? (int)ceil($ggr * GAME_GAMING_TAX) : 0;
        return [
            'stake_cents'      => $stakeCents,
            'excise_cents'     => $excise,
            'prize_cents'      => $paidPrizeCents,
            'ggr_cents'        => $ggr,
            'gaming_tax_cents' => $gaming,
            'net_cents'        => $ggr - $gaming,
        ];
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private static function choose(int $n, int $k): float {
        if ($k < 0 || $k > $n) return 0.0;
        $k = min($k, $n - $k);
        $r = 1.0;
        for ($i = 1; $i <= $k; $i++) $r = $r * ($n - $k + $i) / $i;
        return $r;
    }

    /** KSh string from cents, for display. */
    public static function ksh(int $cents): string {
        return number_format($cents / 100, 2);
    }
}
