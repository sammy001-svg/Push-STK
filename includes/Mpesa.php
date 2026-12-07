<?php
require_once __DIR__ . '/../config/mpesa.php';

/**
 * M-Pesa Daraja API – STK Push (Lipa Na M-Pesa Online)
 */
class Mpesa {

    private string $consumerKey;
    private string $consumerSecret;
    private string $shortcode;
    private string $passkey;
    private string $callbackUrl;
    private string $env;
    private string $baseUrl;

    public function __construct(array $config = []) {
        $this->consumerKey    = $config['consumer_key']    ?? $this->getSetting('mpesa_consumer_key')    ?? MPESA_CONSUMER_KEY;
        $this->consumerSecret = $config['consumer_secret'] ?? $this->getSetting('mpesa_consumer_secret') ?? MPESA_CONSUMER_SECRET;
        $this->shortcode      = $config['shortcode']       ?? $this->getSetting('mpesa_shortcode')       ?? MPESA_SHORTCODE;
        $this->passkey        = $config['passkey']         ?? $this->getSetting('mpesa_passkey')         ?? MPESA_PASSKEY;
        $this->callbackUrl    = $config['callback_url']    ?? $this->getSetting('mpesa_callback_url')    ?? MPESA_CALLBACK_URL;
        $this->env            = $config['env']             ?? $this->getSetting('mpesa_env')             ?? MPESA_ENV;
        $this->baseUrl        = $this->env === 'production' ? MPESA_PRODUCTION_URL : MPESA_SANDBOX_URL;
    }

    // -------------------------------------------------------
    // Public API
    // -------------------------------------------------------

    public function stkPush(string $phone, float $amount, string $accountRef, string $description = 'Payment'): array {
        $token = $this->getAccessToken();
        if (!$token) {
            return ['success' => false, 'message' => 'Failed to get M-Pesa access token. Check Consumer Key/Secret in Settings.'];
        }

        $ch = $this->buildStkPushHandle($phone, $amount, $accountRef, $description, $token);
        if ($ch === false) {
            return ['success' => false, 'message' => 'Failed to initialise M-Pesa request.'];
        }
        $raw      = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $curlErr  = curl_error($ch);

        return self::parseStkPushResponse($raw === false ? null : $raw, $httpCode, $curlErr);
    }

    /**
     * Build a configured cURL handle for an STK push without executing it.
     * Used by send_bulk.php for parallel multi-curl dispatch.
     */
    public function buildStkPushHandle(string $phone, float $amount, string $accountRef, string $description, string $token): \CurlHandle|false {
        $phone     = self::formatPhone($phone);
        $amount    = (int) ceil($amount);
        $timestamp = date('YmdHis');
        $password  = base64_encode($this->shortcode . $this->passkey . $timestamp);

        $ch = curl_init($this->baseUrl . '/mpesa/stkpush/v1/processrequest');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode([
                'BusinessShortCode' => $this->shortcode,
                'Password'          => $password,
                'Timestamp'         => $timestamp,
                'TransactionType'   => 'CustomerPayBillOnline',
                'Amount'            => $amount,
                'PartyA'            => $phone,
                'PartyB'            => $this->shortcode,
                'PhoneNumber'       => $phone,
                'CallBackURL'       => $this->callbackUrl,
                'AccountReference'  => substr($accountRef, 0, 12),
                'TransactionDesc'   => substr($description, 0, 13),
            ]),
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $token,
                'Content-Type: application/json',
            ],
            CURLOPT_SSL_VERIFYPEER => ($this->env === 'production'),
            CURLOPT_SSL_VERIFYHOST => ($this->env === 'production') ? 2 : 0,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 15,
        ]);
        return $ch;
    }

    /**
     * Parse the raw JSON string from a Daraja STK push response.
     * Returns the same shape as stkPush(), plus 'transient' => true when the
     * failure is temporary (rate limit, gateway error, network) and the push
     * should be re-queued without burning a retry slot.
     */
    public static function parseStkPushResponse(?string $raw, int $httpCode = 0, string $curlError = ''): array {
        if ($curlError !== '') {
            return ['success' => false, 'transient' => true,
                    'message' => 'Network error reaching M-Pesa: ' . $curlError];
        }
        if ($raw === null || $raw === '') {
            return ['success' => false, 'transient' => true,
                    'message' => 'No response from M-Pesa' . ($httpCode ? " (HTTP {$httpCode})" : '') . '.'];
        }

        $response = json_decode($raw, true);
        if (!is_array($response)) {
            error_log('[Mpesa STK] Non-JSON response (HTTP ' . $httpCode . '): ' . substr($raw, 0, 400));
            return ['success' => false,
                    'transient' => ($httpCode === 0 || $httpCode === 429 || $httpCode >= 500),
                    'message'   => 'M-Pesa returned an unexpected response (HTTP ' . $httpCode . ').'];
        }

        if (isset($response['ResponseCode']) && $response['ResponseCode'] === '0') {
            return [
                'success'              => true,
                'merchant_request_id'  => $response['MerchantRequestID'] ?? null,
                'checkout_request_id'  => $response['CheckoutRequestID'] ?? null,
                'response_code'        => $response['ResponseCode'],
                'response_description' => $response['ResponseDescription'] ?? '',
                'customer_message'     => $response['CustomerMessage'] ?? '',
            ];
        }

        // Daraja error field names vary by failure type — check every known shape.
        $errMsg = $response['errorMessage']                              // standard Daraja error body
               ?? $response['ResponseDescription']                       // accepted-but-rejected responses
               ?? $response['fault']['faultstring']                      // Apigee gateway faults (spike arrest, quota)
               ?? $response['resultDesc']
               ?? null;
        $errCode = $response['errorCode'] ?? $response['ResponseCode'] ?? null;

        if ($errMsg === null) {
            error_log('[Mpesa STK] Unrecognized error response (HTTP ' . $httpCode . '): ' . substr($raw, 0, 400));
            $errMsg = 'STK push rejected by M-Pesa' . ($httpCode ? " (HTTP {$httpCode})" : '') . '.';
        }
        $errMsg = (string)$errMsg . ($errCode ? ' [' . $errCode . ']' : '');

        // Rate limiting / temporary gateway problems — retrying later will succeed
        $transient = $httpCode === 429 || $httpCode >= 500
                  || stripos($errMsg, 'spike arrest') !== false
                  || stripos($errMsg, 'quota violation') !== false
                  || stripos($errMsg, 'server busy') !== false
                  || stripos($errMsg, 'try again') !== false;

        error_log('[Mpesa STK Failed HTTP=' . $httpCode . '] ' . substr($raw, 0, 400));
        return ['success' => false, 'transient' => $transient, 'message' => $errMsg, 'raw' => $response];
    }

    public function querySTKStatus(string $checkoutRequestId): array {
        $token     = $this->getAccessToken();
        $timestamp = date('YmdHis');
        $password  = base64_encode($this->shortcode . $this->passkey . $timestamp);

        if (!$token) {
            return ['success' => false, 'message' => 'Failed to get access token.'];
        }

        $payload = [
            'BusinessShortCode' => $this->shortcode,
            'Password'          => $password,
            'Timestamp'         => $timestamp,
            'CheckoutRequestID' => $checkoutRequestId,
        ];

        $response = $this->curlPost(
            $this->baseUrl . '/mpesa/stkpushquery/v1/query',
            $payload,
            $token
        );

        return $response ?? ['success' => false, 'message' => 'No response from M-Pesa'];
    }

    // -------------------------------------------------------
    // Phone number normalizer (Kenya 254XXXXXXXXX)
    // -------------------------------------------------------
    public static function formatPhone(string $phone): string {
        $phone = preg_replace('/\D/', '', $phone);

        if (strlen($phone) === 9) {
            return '254' . $phone;
        }
        if (strlen($phone) === 10 && substr($phone, 0, 1) === '0') {
            return '254' . substr($phone, 1);
        }
        if (strlen($phone) === 12 && substr($phone, 0, 3) === '254') {
            return $phone;
        }
        if (strlen($phone) === 13 && substr($phone, 0, 4) === '+254') {
            return substr($phone, 1);
        }
        return $phone;
    }

    public static function isValidPhone(string $phone): bool {
        $formatted = self::formatPhone($phone);
        return preg_match('/^2547[0-9]{8}$/', $formatted) || preg_match('/^2541[0-9]{8}$/', $formatted);
    }

    /** Drop the cached OAuth token so the next request fetches a fresh one. */
    public function clearTokenCache(): void {
        $cacheFile = __DIR__ . '/../storage/cache/mpesa_token_' . md5($this->consumerKey) . '.cache';
        if (file_exists($cacheFile)) @unlink($cacheFile);
    }

    // -------------------------------------------------------
    // Token generation (cached in file for 55 min)
    // -------------------------------------------------------
    public function getAccessToken(): ?string {
        // Use project storage for the cache — sys_get_temp_dir() is unreliable on shared hosting
        $cacheDir  = __DIR__ . '/../storage/cache';
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0700, true);
        }
        $cacheFile = $cacheDir . '/mpesa_token_' . md5($this->consumerKey) . '.cache';

        if (file_exists($cacheFile)) {
            $cached = json_decode(file_get_contents($cacheFile), true);
            if ($cached && isset($cached['expires_at']) && time() < $cached['expires_at']) {
                return $cached['token'];
            }
        }

        $credentials = base64_encode($this->consumerKey . ':' . $this->consumerSecret);
        $ch = curl_init($this->baseUrl . '/oauth/v1/generate?grant_type=client_credentials');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['Authorization: Basic ' . $credentials],
            CURLOPT_SSL_VERIFYPEER => ($this->env === 'production'),
            CURLOPT_SSL_VERIFYHOST => ($this->env === 'production') ? 2 : 0,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 10,
        ]);
        $response = curl_exec($ch);
        unset($ch);

        if (!$response) return null;
        $data = json_decode($response, true);
        if (!isset($data['access_token'])) return null;

        @file_put_contents($cacheFile, json_encode([
            'token'      => $data['access_token'],
            'expires_at' => time() + 3200,
        ]));

        return $data['access_token'];
    }

    // -------------------------------------------------------
    // Internal helpers
    // -------------------------------------------------------
    private function curlPost(string $url, array $payload, string $token): ?array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload),
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $token,
                'Content-Type: application/json',
            ],
            CURLOPT_SSL_VERIFYPEER => ($this->env === 'production'),
            CURLOPT_SSL_VERIFYHOST => ($this->env === 'production') ? 2 : 0,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 15,
        ]);
        $response = curl_exec($ch);
        $error    = curl_error($ch);

        if ($error) {
            error_log("Mpesa cURL error: {$error}");
            return null;
        }
        return json_decode($response, true);
    }

    /**
     * A settings row that exists but is blank means "not configured", so it
     * must return null — '' would satisfy ?? and silently beat the fallback
     * in the constructor.
     */
    private function getSetting(string $key): ?string {
        try {
            require_once __DIR__ . '/db.php';
            $row = Database::fetchOne(
                "SELECT setting_value FROM settings WHERE setting_key = ? LIMIT 1",
                [$key]
            );
            $v = $row['setting_value'] ?? null;
            return ($v === null || trim((string)$v) === '') ? null : (string)$v;
        } catch (Throwable) {
            return null;
        }
    }
}
