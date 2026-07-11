<?php
require_once __DIR__ . '/../config/payhero.php';

/**
 * PayHero STK Push API
 * Docs: https://documenter.getpostman.com/view/17200769/2sA2xh3sJG
 */
class PayHero {

    private string $username;
    private string $password;
    private int    $channelId;
    private string $callbackUrl;

    public function __construct(array $config = []) {
        $this->username    = $config['username']    ?? $this->getSetting('payhero_username')    ?? PAYHERO_USERNAME;
        $this->password    = $config['password']    ?? $this->getSetting('payhero_password')    ?? PAYHERO_PASSWORD;
        $this->channelId   = (int)($config['channel_id']  ?? $this->getSetting('payhero_channel_id')  ?? PAYHERO_CHANNEL_ID);
        $this->callbackUrl = $config['callback_url'] ?? $this->getSetting('payhero_callback_url') ?? PAYHERO_CALLBACK_URL;
    }

    // -------------------------------------------------------
    // Public API
    // -------------------------------------------------------

    public function stkPush(string $phone, float $amount, string $accountRef): array {
        // PayHero rejects external_reference values containing spaces or special chars.
        $safeRef = preg_replace('/[^a-zA-Z0-9\-_]/', '-', $accountRef);
        $safeRef = substr($safeRef ?: 'REF', 0, 64);

        $payload = [
            'amount'             => (int) ceil($amount),
            'phone_number'       => self::formatPhone($phone),
            'channel_id'         => $this->channelId,
            'provider'           => 'm-pesa',
            'external_reference' => $safeRef,
            'callback_url'       => $this->callbackUrl,
        ];
        error_log('[PayHero Request] ' . json_encode($payload));

        $ch = curl_init(PAYHERO_API_URL . '/payments');
        curl_setopt_array($ch, $this->curlOptions(json_encode($payload)));
        $raw      = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);

        return self::parseStkPushResponse($raw === false ? null : $raw, $httpCode, $curlErr);
    }

    /**
     * Pre-built cURL handle for parallel multi-curl dispatch in send_bulk.php.
     * No token needed — Basic Auth is embedded in headers.
     */
    public function buildStkPushHandle(string $phone, float $amount, string $accountRef): \CurlHandle|false {
        $ch = curl_init(PAYHERO_API_URL . '/payments');
        curl_setopt_array($ch, $this->curlOptions(json_encode([
            'amount'             => (int) ceil($amount),
            'phone_number'       => self::formatPhone($phone),
            'channel_id'         => $this->channelId,
            'provider'           => 'm-pesa',
            'external_reference' => substr($accountRef, 0, 64),
            'callback_url'       => $this->callbackUrl,
        ])));
        return $ch;
    }

    /**
     * Parse the raw JSON string from a PayHero STK push response.
     * Returns the same shape as stkPush() so callers are provider-agnostic.
     */
    public static function parseStkPushResponse(?string $raw, int $httpCode = 0, string $curlError = ''): array {
        if ($curlError) {
            error_log('[PayHero] cURL error: ' . $curlError);
            return ['success' => false, 'message' => 'Network error: ' . $curlError, 'http_code' => 0];
        }
        if ($raw === null || $raw === '') {
            return ['success' => false, 'message' => 'No response from PayHero (HTTP ' . $httpCode . ').', 'http_code' => $httpCode];
        }

        $r = json_decode($raw, true);
        if (!is_array($r)) {
            error_log('[PayHero] Non-JSON response (HTTP ' . $httpCode . '): ' . substr((string)$raw, 0, 500));
            return ['success' => false, 'message' => 'PayHero returned unexpected response (HTTP ' . $httpCode . ').'];
        }

        error_log('[PayHero STK Response HTTP=' . $httpCode . '] ' . $raw);

        // PayHero returns success:true when the STK prompt was dispatched.
        // The status field value varies ("Queued", "queued", "QUEUED") — don't check it.
        if (!empty($r['success'])) {
            return [
                'success'              => true,
                'merchant_request_id'  => $r['MerchantRequestID'] ?? $r['merchant_request_id'] ?? $r['reference'] ?? '',
                'checkout_request_id'  => $r['CheckoutRequestID'] ?? $r['checkout_request_id'] ?? '',
                'response_code'        => '0',
                'response_description' => $r['StatusMessage'] ?? $r['message'] ?? 'Request queued successfully.',
                'customer_message'     => $r['StatusMessage'] ?? $r['message'] ?? 'STK prompt sent to customer.',
            ];
        }

        // PayHero uses different error field names depending on context — check all known variants.
        $errors = $r['non_field_errors'] ?? null;
        $firstError = is_array($errors) ? ($errors[0] ?? null) : null;
        $msg = $r['error_message']          // PayHero standard error field
            ?? $r['message']
            ?? $r['detail']
            ?? $firstError
            ?? $r['error']
            ?? $r['StatusMessage']
            ?? $r['ResponseDescription']
            ?? $r['errorMessage']
            ?? ($r['status'] ?? null)
            ?? 'STK push request failed.';
        if ($httpCode && $httpCode >= 400) {
            $msg = 'HTTP ' . $httpCode . ': ' . $msg;
        }
        error_log('[PayHero STK Failed HTTP=' . $httpCode . '] ' . $raw);
        return ['success' => false, 'message' => $msg, 'http_code' => $httpCode, 'raw' => $r];
    }

    /**
     * Verify credentials are valid by hitting a lightweight PayHero endpoint.
     */
    public function testConnection(): bool {
        $ch = curl_init(PAYHERO_API_URL . '/payments?per_page=1');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['Authorization: Basic ' . $this->basicAuth(), 'Content-Type: application/json'],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 10,
        ]);
        $raw  = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        unset($ch);
        // 401 = wrong credentials; anything else (200, 403, 404) means we reached the server
        return $raw !== false && $code !== 401;
    }

    // -------------------------------------------------------
    // Phone number normalizer (Kenya 254XXXXXXXXX)
    // -------------------------------------------------------

    public static function formatPhone(string $phone): string {
        $phone = preg_replace('/\D/', '', $phone);
        if (strlen($phone) === 9)                                      return '254' . $phone;
        if (strlen($phone) === 10 && $phone[0] === '0')                return '254' . substr($phone, 1);
        if (strlen($phone) === 12 && substr($phone, 0, 3) === '254')   return $phone;
        if (strlen($phone) === 13 && substr($phone, 0, 4) === '+254')  return substr($phone, 1);
        return $phone;
    }

    public static function isValidPhone(string $phone): bool {
        $f = self::formatPhone($phone);
        return (bool) preg_match('/^254[71][0-9]{8}$/', $f);
    }

    // -------------------------------------------------------
    // Internal helpers
    // -------------------------------------------------------

    private function basicAuth(): string {
        return base64_encode($this->username . ':' . $this->password);
    }

    private function curlOptions(string $body): array {
        return [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Basic ' . $this->basicAuth(),
                'Content-Type: application/json',
            ],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 15,
        ];
    }

    private function getSetting(string $key): ?string {
        try {
            require_once __DIR__ . '/db.php';
            $row = Database::fetchOne(
                "SELECT setting_value FROM settings WHERE setting_key = ? LIMIT 1",
                [$key]
            );
            return $row ? $row['setting_value'] : null;
        } catch (Throwable) {
            return null;
        }
    }
}
