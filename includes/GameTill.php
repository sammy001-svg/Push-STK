<?php
require_once __DIR__ . '/Mpesa.php';
require_once __DIR__ . '/../config/game.php';

/**
 * The game's own M-Pesa till — deliberately separate from the campaign
 * shortcode. Player float and campaign float never share credentials, a
 * token cache or a callback URL.
 *
 * Deposits  : C2B via STK push (Lipa Na M-Pesa Online).
 * Withdrawals: B2C payment request.
 *
 * If the game till is not configured this class refuses to act rather
 * than quietly falling back to the campaign till, which would mix player
 * money into campaign settlement.
 */
final class GameTill {

    public const E_NOT_CONFIGURED = 'game_till_not_configured';

    private static ?Mpesa $stk = null;

    // ── Shared credential handling ──────────────────────────────────────

    public static function configured(): bool {
        return game_till_configured();
    }

    /** Mpesa client bound to the GAME till, for STK push. */
    private static function stkClient(): Mpesa {
        if (!self::configured()) throw new RuntimeException(self::E_NOT_CONFIGURED);
        if (self::$stk === null) {
            self::$stk = new Mpesa([
                'consumer_key'    => game_till('consumer_key'),
                'consumer_secret' => game_till('consumer_secret'),
                'shortcode'       => game_till('shortcode'),
                'passkey'         => game_till('passkey'),
                'callback_url'    => GAME_C2B_CALLBACK_URL,
                'env'             => game_till('env') ?: 'production',
            ]);
        }
        return self::$stk;
    }

    private static function baseUrl(): string {
        return (game_till('env') ?: 'production') === 'production'
            ? MPESA_PRODUCTION_URL : MPESA_SANDBOX_URL;
    }

    private static function isProduction(): bool {
        return (game_till('env') ?: 'production') === 'production';
    }

    // ── Deposits (C2B / STK push) ───────────────────────────────────────

    /**
     * Prompt the player's handset for a deposit.
     *
     * $amountCents must be whole shillings — M-Pesa cannot move cents.
     * Returns the parsed Daraja response; the deposit is NOT money until
     * the callback arrives at api/game/deposit_callback.php.
     */
    public static function requestDeposit(string $msisdn, int $amountCents, string $accountRef): array {
        if ($amountCents % 100 !== 0) {
            return ['success' => false, 'message' => 'Deposits must be whole shillings.'];
        }
        if ($amountCents < GAME_MIN_DEPOSIT_CENTS || $amountCents > GAME_MAX_DEPOSIT_CENTS) {
            return ['success' => false, 'message' => sprintf(
                'Deposit must be between KSh %s and KSh %s.',
                number_format(GAME_MIN_DEPOSIT_CENTS / 100),
                number_format(GAME_MAX_DEPOSIT_CENTS / 100)
            )];
        }
        if (!Mpesa::isValidPhone($msisdn)) {
            return ['success' => false, 'message' => 'That is not a valid Kenyan number.'];
        }

        try {
            return self::stkClient()->stkPush(
                $msisdn,
                $amountCents / 100,
                $accountRef,
                GAME_NAME . ' deposit'
            );
        } catch (RuntimeException $e) {
            return ['success' => false, 'message' => 'The game till is not set up yet.'];
        }
    }

    // ── Withdrawals (B2C) ───────────────────────────────────────────────

    /**
     * Send winnings to a player's M-Pesa.
     *
     * Needs an initiator name and a pre-computed SecurityCredential —
     * base64(RSA-encrypt(initiator password, Safaricom public cert)) —
     * generated once from the cert Safaricom issues with the B2C shortcode
     * and stored in config/env.php. It is not derivable from the passkey.
     *
     * Returns ['success'=>bool, 'conversation_id'=>?string, ...]. A success
     * here means Daraja ACCEPTED the request, not that cash has landed;
     * that is confirmed at api/game/withdraw_result.php.
     */
    public static function sendWithdrawal(string $msisdn, int $amountCents,
                                          string $remarks, string $occasion = ''): array {
        if (!self::configured()) {
            return ['success' => false, 'message' => 'The game till is not set up yet.'];
        }
        $initiator = game_till('initiator');
        $credential = game_till('security_cred');
        if ($initiator === '' || $credential === '') {
            return ['success' => false,
                    'message' => 'B2C is not set up: initiator name or security credential missing.'];
        }
        if ($amountCents % 100 !== 0) {
            return ['success' => false, 'message' => 'Withdrawals must be whole shillings.'];
        }
        if ($amountCents <= 0) {
            return ['success' => false, 'message' => 'Nothing to send.'];
        }

        $token = self::stkClient()->getAccessToken();
        if (!$token) {
            return ['success' => false, 'message' => 'Could not authenticate with M-Pesa.'];
        }

        $payload = [
            'InitiatorName'      => $initiator,
            'SecurityCredential' => $credential,
            'CommandID'          => 'BusinessPayment',
            'Amount'             => (int)($amountCents / 100),
            'PartyA'             => game_till('shortcode'),
            'PartyB'             => Mpesa::formatPhone($msisdn),
            'Remarks'            => mb_substr($remarks, 0, 100),
            'QueueTimeOutURL'    => GAME_B2C_TIMEOUT_URL,
            'ResultURL'          => GAME_B2C_RESULT_URL,
            'Occasion'           => mb_substr($occasion !== '' ? $occasion : 'Winnings', 0, 100),
        ];

        $res = self::post('/mpesa/b2c/v1/paymentrequest', $payload, $token);

        if ($res === null) {
            return ['success' => false, 'message' => 'M-Pesa did not respond. Try again shortly.',
                    'retryable' => true];
        }
        // ResponseCode '0' is the accepted case; anything else is a rejection.
        if ((string)($res['ResponseCode'] ?? '') === '0') {
            return [
                'success'                 => true,
                'conversation_id'         => $res['ConversationID'] ?? null,
                'originator_id'           => $res['OriginatorConversationID'] ?? null,
                'message'                 => $res['ResponseDescription'] ?? 'Accepted.',
                'raw'                     => $res,
            ];
        }
        return [
            'success' => false,
            'message' => $res['errorMessage'] ?? ($res['ResponseDescription'] ?? 'M-Pesa rejected the payment.'),
            'code'    => $res['errorCode'] ?? ($res['ResponseCode'] ?? null),
            'raw'     => $res,
        ];
    }

    /** Current till float, for the operator dashboard and payout headroom checks. */
    public static function balanceEnquiry(): array {
        if (!self::configured()) {
            return ['success' => false, 'message' => 'The game till is not set up yet.'];
        }
        $initiator  = game_till('initiator');
        $credential = game_till('security_cred');
        if ($initiator === '' || $credential === '') {
            return ['success' => false, 'message' => 'Initiator credentials missing.'];
        }
        $token = self::stkClient()->getAccessToken();
        if (!$token) return ['success' => false, 'message' => 'Could not authenticate with M-Pesa.'];

        $res = self::post('/mpesa/accountbalance/v1/query', [
            'Initiator'          => $initiator,
            'SecurityCredential' => $credential,
            'CommandID'          => 'AccountBalance',
            'PartyA'             => game_till('shortcode'),
            'IdentifierType'     => '4',
            'Remarks'            => 'Float check',
            'QueueTimeOutURL'    => GAME_B2C_TIMEOUT_URL,
            'ResultURL'          => GAME_B2C_RESULT_URL,
        ], $token);

        return $res === null
            ? ['success' => false, 'message' => 'No response from M-Pesa.']
            : ['success' => (string)($res['ResponseCode'] ?? '') === '0', 'raw' => $res];
    }

    // ── Callback helpers ────────────────────────────────────────────────

    /**
     * Pull a named value out of a B2C ResultParameters block.
     * Safaricom nests these as [{Key,Value},...] and the order is not fixed.
     */
    public static function resultParam(array $result, string $key): string|int|float|null {
        $items = $result['ResultParameters']['ResultParameter'] ?? [];
        if (isset($items['Key'])) $items = [$items];     // single-item case
        foreach ($items as $p) {
            if (($p['Key'] ?? '') === $key) return $p['Value'] ?? null;
        }
        return null;
    }

    /**
     * Whether a callback may be trusted to come from Safaricom.
     *
     * Daraja does not sign callbacks, so the real defences are: this
     * allowlist, and the fact that every handler must match the payload to
     * a record we already created. Set GAME_CALLBACK_IPS in env.php to the
     * ranges Safaricom gives you; empty means "accept any source", which
     * is only acceptable while testing.
     */
    public static function callerAllowed(?string $ip = null): bool {
        $allow = defined('GAME_CALLBACK_IPS') ? (string)GAME_CALLBACK_IPS : '';
        if (trim($allow) === '') return true;

        $ip = $ip ?: ($_SERVER['REMOTE_ADDR'] ?? '');
        if ($ip === '') return false;

        foreach (preg_split('/[\s,]+/', trim($allow)) as $cidr) {
            if ($cidr === '') continue;
            if (self::ipInCidr($ip, $cidr)) return true;
        }
        return false;
    }

    private static function ipInCidr(string $ip, string $cidr): bool {
        if (!str_contains($cidr, '/')) return $ip === $cidr;
        [$net, $bits] = explode('/', $cidr, 2);
        $ipL  = ip2long($ip);
        $netL = ip2long($net);
        if ($ipL === false || $netL === false) return false;
        $bits = (int)$bits;
        if ($bits < 0 || $bits > 32) return false;
        $mask = $bits === 0 ? 0 : (-1 << (32 - $bits)) & 0xFFFFFFFF;
        return ($ipL & $mask) === ($netL & $mask);
    }

    // ── internals ───────────────────────────────────────────────────────

    private static function post(string $path, array $payload, string $token): ?array {
        $ch = curl_init(self::baseUrl() . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload),
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $token,
                'Content-Type: application/json',
            ],
            CURLOPT_SSL_VERIFYPEER => self::isProduction(),
            CURLOPT_SSL_VERIFYHOST => self::isProduction() ? 2 : 0,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 20,
        ]);
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);

        if ($err !== '') {
            error_log("GameTill cURL {$path}: {$err}");
            return null;
        }
        $decoded = json_decode((string)$raw, true);
        return is_array($decoded) ? $decoded : null;
    }
}
