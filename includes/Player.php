<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/Mpesa.php';
require_once __DIR__ . '/Wallet.php';
require_once __DIR__ . '/../config/game.php';

/**
 * Player accounts and sessions.
 *
 * Deliberately separate from Auth (admin_users): different session cookie,
 * different table, different rules. An admin session must never grant
 * access to a player wallet, and a player session must never reach the
 * campaign tools.
 *
 * Phone verification comes free with the money: a deposit can only ever
 * arrive from the handset that approved the STK prompt, so a player whose
 * MSISDN has completed a deposit has proved they hold that line.
 */
final class Player {

    public const SESSION_NAME = 'numbarush_player';

    public const E_BAD_PHONE   = 'invalid_phone';
    public const E_BAD_PIN     = 'invalid_pin';
    public const E_UNDERAGE    = 'underage';
    public const E_EXISTS      = 'already_registered';
    public const E_NO_ACCOUNT  = 'no_such_account';
    public const E_LOCKED      = 'too_many_attempts';
    public const E_WRONG_PIN   = 'wrong_pin';
    public const E_CLOSED      = 'account_closed';

    private const MAX_FAILS       = 5;
    private const FAIL_WINDOW_MIN = 15;

    // ── Session ─────────────────────────────────────────────────────────

    public static function start(): void {
        if (session_status() !== PHP_SESSION_NONE) return;
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
        session_name(self::SESSION_NAME);
        session_set_cookie_params([
            'lifetime' => 0,                 // session cookie; players are on phones
            'path'     => '/',
            'secure'   => $https,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    public static function isLoggedIn(): bool {
        self::start();
        if (empty($_SESSION['player_id'])) return false;
        if (isset($_SESSION['player_last'])
            && (time() - (int)$_SESSION['player_last']) > SESSION_TIMEOUT) {
            self::logout();
            return false;
        }
        $_SESSION['player_last'] = time();
        return true;
    }

    public static function id(): int {
        self::start();
        return (int)($_SESSION['player_id'] ?? 0);
    }

    /** Fresh row from the database — never trust a cached copy in the session. */
    public static function current(): ?array {
        if (!self::isLoggedIn()) return null;
        return Database::fetchOne("SELECT * FROM game_players WHERE id = ?", [self::id()]);
    }

    public static function logout(): void {
        self::start();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000,
                $p['path'], $p['domain'] ?? '', (bool)$p['secure'], (bool)$p['httponly']);
        }
        session_destroy();
    }

    public static function csrfToken(): string {
        self::start();
        if (empty($_SESSION['player_csrf'])) {
            $_SESSION['player_csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['player_csrf'];
    }

    public static function checkCsrf(): bool {
        self::start();
        $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '');
        return $sent !== '' && hash_equals($_SESSION['player_csrf'] ?? '', $sent);
    }

    // ── Registration ────────────────────────────────────────────────────

    /**
     * Create an account. Age is checked here and recorded; a player with no
     * age_verified_at cannot stake (GameEngine::blockers enforces that).
     *
     * $dob is 'YYYY-MM-DD'. We store it so the 18+ claim is auditable
     * rather than a checkbox nobody can evidence later.
     */
    public static function register(string $msisdn, string $pin, string $dob,
                                    string $displayName = ''): array {
        if (!Mpesa::isValidPhone($msisdn)) {
            return ['success' => false, 'error' => self::E_BAD_PHONE,
                    'message' => 'Enter a valid Safaricom number, e.g. 0712345678.'];
        }
        $msisdn = Mpesa::formatPhone($msisdn);

        if (!self::validPin($pin)) {
            return ['success' => false, 'error' => self::E_BAD_PIN,
                    'message' => 'Your PIN must be 4 to 6 digits.'];
        }

        $age = self::ageFrom($dob);
        if ($age === null) {
            return ['success' => false, 'error' => self::E_UNDERAGE,
                    'message' => 'Enter your date of birth as YYYY-MM-DD.'];
        }
        if ($age < GAME_MIN_AGE) {
            return ['success' => false, 'error' => self::E_UNDERAGE,
                    'message' => 'You must be ' . GAME_MIN_AGE . ' or older to play.'];
        }

        $existing = Database::fetchOne("SELECT id FROM game_players WHERE msisdn = ?", [$msisdn]);
        if ($existing) {
            return ['success' => false, 'error' => self::E_EXISTS,
                    'message' => 'That number already has an account. Sign in instead.'];
        }

        Database::beginTransaction();
        try {
            $id = Database::insert('game_players', [
                'msisdn'                  => $msisdn,
                'display_name'            => $displayName !== '' ? mb_substr($displayName, 0, 80) : null,
                'pin_hash'                => password_hash($pin, PASSWORD_DEFAULT),
                'date_of_birth'           => $dob,
                'age_verified_at'         => date('Y-m-d H:i:s'),
                'daily_deposit_cap_cents' => GAME_DEFAULT_DAILY_DEPOSIT_CAP_CENTS,
                'status'                  => 'active',
            ]);
            Wallet::ensureWallet($id);
            Database::commit();
        } catch (Throwable $e) {
            Database::rollback();
            throw $e;
        }

        self::event($id, 'register', "age={$age}");
        self::bindSession($id);

        return ['success' => true, 'player_id' => $id, 'message' => 'Account created.'];
    }

    // ── Login ───────────────────────────────────────────────────────────

    public static function login(string $msisdn, string $pin): array {
        if (!Mpesa::isValidPhone($msisdn)) {
            return ['success' => false, 'error' => self::E_BAD_PHONE,
                    'message' => 'Enter a valid Safaricom number.'];
        }
        $msisdn = Mpesa::formatPhone($msisdn);
        $ip     = $_SERVER['REMOTE_ADDR'] ?? null;

        // Throttle before touching the PIN, so a locked account leaks nothing.
        if (self::recentFailures($msisdn, $ip) >= self::MAX_FAILS) {
            return ['success' => false, 'error' => self::E_LOCKED,
                    'message' => 'Too many tries. Wait ' . self::FAIL_WINDOW_MIN . ' minutes.'];
        }

        $p = Database::fetchOne("SELECT * FROM game_players WHERE msisdn = ?", [$msisdn]);

        // Same generic answer whether the account exists or the PIN is wrong.
        if (!$p || empty($p['pin_hash']) || !password_verify($pin, $p['pin_hash'])) {
            self::recordAttempt($msisdn, $ip, false);
            return ['success' => false, 'error' => self::E_WRONG_PIN,
                    'message' => 'That number and PIN do not match.'];
        }
        if (($p['status'] ?? '') === 'closed') {
            return ['success' => false, 'error' => self::E_CLOSED,
                    'message' => 'This account is closed. Contact support.'];
        }

        if (password_needs_rehash($p['pin_hash'], PASSWORD_DEFAULT)) {
            Database::query("UPDATE game_players SET pin_hash = ? WHERE id = ?",
                [password_hash($pin, PASSWORD_DEFAULT), (int)$p['id']]);
        }

        self::recordAttempt($msisdn, $ip, true);
        Wallet::ensureWallet((int)$p['id']);
        self::bindSession((int)$p['id']);
        Database::query("UPDATE game_players SET last_seen_at = NOW() WHERE id = ?", [(int)$p['id']]);
        self::event((int)$p['id'], 'login');

        return ['success' => true, 'player_id' => (int)$p['id'], 'message' => 'Signed in.'];
    }

    public static function changePin(int $playerId, string $oldPin, string $newPin): array {
        if (!self::validPin($newPin)) {
            return ['success' => false, 'message' => 'Your new PIN must be 4 to 6 digits.'];
        }
        $p = Database::fetchOne("SELECT pin_hash FROM game_players WHERE id = ?", [$playerId]);
        if (!$p || !password_verify($oldPin, (string)$p['pin_hash'])) {
            return ['success' => false, 'message' => 'Your current PIN is wrong.'];
        }
        Database::query("UPDATE game_players SET pin_hash = ? WHERE id = ?",
            [password_hash($newPin, PASSWORD_DEFAULT), $playerId]);
        self::event($playerId, 'pin_change');
        return ['success' => true, 'message' => 'PIN updated.'];
    }

    // ── Responsible gambling ────────────────────────────────────────────

    /**
     * Self-exclude for a number of days. Irreversible by the player for the
     * duration — that is the point of the control, so there is no unset here.
     */
    public static function selfExclude(int $playerId, int $days): array {
        $days = max(1, min(3650, $days));
        $until = date('Y-m-d H:i:s', strtotime("+{$days} days"));
        Database::query(
            "UPDATE game_players SET self_excluded_until = ? WHERE id = ?",
            [$until, $playerId]
        );
        self::event($playerId, 'self_exclude', "days={$days} until={$until}");
        self::logout();
        return ['success' => true, 'until' => $until,
                'message' => "You are excluded from playing until {$until}."];
    }

    /** Lower a deposit cap immediately; raising one takes effect after 24h. */
    public static function setDepositCap(int $playerId, int $capCents): array {
        $capCents = max(0, min(GAME_DEFAULT_DAILY_DEPOSIT_CAP_CENTS * 20, $capCents));
        $cur = (int)(Database::fetchOne(
            "SELECT daily_deposit_cap_cents AS c FROM game_players WHERE id = ?", [$playerId]
        )['c'] ?? 0);

        if ($capCents <= $cur) {
            Database::query("UPDATE game_players SET daily_deposit_cap_cents = ? WHERE id = ?",
                [$capCents, $playerId]);
            self::event($playerId, 'deposit_cap_lowered', (string)$capCents);
            return ['success' => true, 'effective' => 'now', 'cap_cents' => $capCents,
                    'message' => 'Your daily deposit limit is now KSh ' . number_format($capCents / 100) . '.'];
        }

        // A raise is a cooling-off decision, not an impulse one.
        Database::query(
            "INSERT INTO settings (setting_key, setting_value, setting_group)
             VALUES (?, ?, 'game_limit_raises')
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)",
            ['pending_cap_' . $playerId, json_encode([
                'cap_cents'   => $capCents,
                'effective_at'=> date('Y-m-d H:i:s', strtotime('+24 hours')),
            ])]
        );
        self::event($playerId, 'deposit_cap_raise_queued', (string)$capCents);
        return ['success' => true, 'effective' => '24h', 'cap_cents' => $cur,
                'message' => 'Raising a limit takes 24 hours. Your current limit still applies.'];
    }

    /** Apply any cap raise whose cooling-off period has elapsed. */
    public static function applyPendingCap(int $playerId): void {
        $key = 'pending_cap_' . $playerId;
        $row = Database::fetchOne("SELECT setting_value FROM settings WHERE setting_key = ?", [$key]);
        if (!$row) return;
        $d = json_decode((string)$row['setting_value'], true);
        if (!is_array($d) || empty($d['effective_at'])) return;
        if (strtotime($d['effective_at']) > time()) return;

        Database::query("UPDATE game_players SET daily_deposit_cap_cents = ? WHERE id = ?",
            [(int)$d['cap_cents'], $playerId]);
        Database::query("DELETE FROM settings WHERE setting_key = ?", [$key]);
        self::event($playerId, 'deposit_cap_raised', (string)(int)$d['cap_cents']);
    }

    /** Shillings deposited successfully since midnight, for cap checks. */
    public static function depositedToday(int $playerId): int {
        return (int)(Database::fetchOne(
            "SELECT COALESCE(SUM(amount_cents),0) AS v
               FROM game_deposits
              WHERE player_id = ? AND status = 'success' AND DATE(completed_at) = CURDATE()",
            [$playerId]
        )['v'] ?? 0);
    }

    // ── Public shape for the UI ─────────────────────────────────────────

    public static function publicProfile(array $p): array {
        self::applyPendingCap((int)$p['id']);
        $excluded = !empty($p['self_excluded_until'])
                    && strtotime($p['self_excluded_until']) > time();
        return [
            'id'                  => (int)$p['id'],
            'msisdn_masked'       => self::maskMsisdn((string)$p['msisdn']),
            'display_name'        => $p['display_name'],
            'status'              => $p['status'],
            'age_verified'        => !empty($p['age_verified_at']),
            'kyc_status'          => $p['kyc_status'],
            'self_excluded'       => $excluded,
            'self_excluded_until' => $excluded ? $p['self_excluded_until'] : null,
            'daily_cap_cents'     => (int)$p['daily_deposit_cap_cents'],
            'deposited_today_cents' => self::depositedToday((int)$p['id']),
            'balance_cents'       => Wallet::balance((int)$p['id']),
            'available_cents'     => Wallet::available((int)$p['id']),
            'locked_cents'        => Wallet::locked((int)$p['id']),
        ];
    }

    public static function maskMsisdn(string $m): string {
        return strlen($m) >= 9
            ? substr($m, 0, 6) . str_repeat('*', strlen($m) - 9) . substr($m, -3)
            : $m;
    }

    // ── internals ───────────────────────────────────────────────────────

    private static function bindSession(int $playerId): void {
        self::start();
        session_regenerate_id(true);          // no fixation across a login
        $_SESSION['player_id']   = $playerId;
        $_SESSION['player_last'] = time();
        $_SESSION['player_csrf'] = bin2hex(random_bytes(32));
    }

    private static function validPin(string $pin): bool {
        return (bool)preg_match('/^\d{4,6}$/', $pin);
    }

    private static function ageFrom(string $dob): ?int {
        $d = DateTime::createFromFormat('Y-m-d', $dob);
        if (!$d || $d->format('Y-m-d') !== $dob) return null;
        if ($d > new DateTime('today')) return null;
        return (int)$d->diff(new DateTime('today'))->y;
    }

    private static function recentFailures(string $msisdn, ?string $ip): int {
        $byPhone = (int)(Database::fetchOne(
            "SELECT COUNT(*) AS c FROM game_login_attempts
              WHERE msisdn = ? AND ok = 0 AND created_at > DATE_SUB(NOW(), INTERVAL ? MINUTE)",
            [$msisdn, self::FAIL_WINDOW_MIN]
        )['c'] ?? 0);

        if (!$ip) return $byPhone;

        // An attacker rotating numbers from one IP is throttled too, with a
        // looser threshold so a shared NAT does not lock out real players.
        $byIp = (int)(Database::fetchOne(
            "SELECT COUNT(*) AS c FROM game_login_attempts
              WHERE ip_address = ? AND ok = 0 AND created_at > DATE_SUB(NOW(), INTERVAL ? MINUTE)",
            [$ip, self::FAIL_WINDOW_MIN]
        )['c'] ?? 0);

        return max($byPhone, intdiv($byIp, 4));
    }

    private static function recordAttempt(string $msisdn, ?string $ip, bool $ok): void {
        try {
            Database::insert('game_login_attempts',
                ['msisdn' => $msisdn, 'ip_address' => $ip, 'ok' => $ok ? 1 : 0]);
        } catch (Throwable) { /* never block a login on its own audit row */ }
    }

    public static function event(?int $playerId, string $event, string $detail = ''): void {
        try {
            Database::insert('game_events', [
                'player_id'  => $playerId,
                'event'      => $event,
                'detail'     => mb_substr($detail, 0, 255),
                'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
                'user_agent' => mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255),
            ]);
        } catch (Throwable) { /* non-critical */ }
    }
}
