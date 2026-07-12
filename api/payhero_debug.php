<?php
/**
 * PayHero diagnostic — DELETE THIS FILE once integration is confirmed working.
 * Modes:
 *   ?phone=07XX&amount=1              — test with manual values
 *   ?recipient_id=123                 — test with actual campaign recipient data (no API call, just shows payload)
 *   ?recipient_id=123&send=1          — test with actual data AND fires real STK push
 *   ?campaign_id=5&inspect=1          — show first 5 recipients payload without sending
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/payhero.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/PayHero.php';

header('Content-Type: application/json');
Auth::start();
if (!Auth::isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['error' => 'Login required']);
    exit;
}

$rows = Database::fetchAll("SELECT setting_key, setting_value FROM settings");
$cfg  = [];
foreach ($rows as $r) $cfg[$r['setting_key']] = $r['setting_value'];

$username    = $cfg['payhero_username']    ?? PAYHERO_USERNAME;
$password    = $cfg['payhero_password']    ?? PAYHERO_PASSWORD;
$channelId   = (int)($cfg['payhero_channel_id'] ?? PAYHERO_CHANNEL_ID);
$callbackUrl = $cfg['payhero_callback_url'] ?? PAYHERO_CALLBACK_URL;

// ── Mode: inspect campaign recipients ────────────────────────
if ($campaignId = (int)($_GET['campaign_id'] ?? 0)) {
    $recipients = Database::fetchAll("
        SELECT cr.id, cr.phone, cr.amount, cr.status, c.account_number, camp.account_ref
        FROM campaign_recipients cr
        LEFT JOIN customers c ON c.id = cr.customer_id
        LEFT JOIN campaigns camp ON camp.id = cr.campaign_id
        WHERE cr.campaign_id = ?
        LIMIT 10
    ", [$campaignId]);

    $payloads = [];
    foreach ($recipients as $rec) {
        $accountRef = $rec['account_ref'] ?: '';
        if (!empty($rec['account_number'])) $accountRef = $rec['account_number'];
        if (empty($accountRef)) $accountRef = 'CR-' . $rec['id'];
        $safeRef = preg_replace('/[^a-zA-Z0-9\-_]/', '-', $accountRef);
        $safeRef = substr($safeRef ?: 'REF', 0, 64);

        $payloads[] = [
            'recipient_id'       => $rec['id'],
            'status'             => $rec['status'],
            'raw_account_number' => $rec['account_number'],
            'raw_account_ref'    => $rec['account_ref'],
            'ref_raw'            => $accountRef,
            'ref_sanitized'      => $safeRef,
            'payload_would_send' => [
                'amount'             => (int)ceil((float)$rec['amount']),
                'phone_number'       => PayHero::formatPhone($rec['phone']),
                'channel_id'         => $channelId,
                'provider'           => 'm-pesa',
                'external_reference' => $safeRef,
                'callback_url'       => $callbackUrl,
            ],
        ];
    }
    echo json_encode(['mode' => 'inspect', 'recipients' => $payloads], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

// ── Mode: test with specific recipient ───────────────────────
if ($recipientId = (int)($_GET['recipient_id'] ?? 0)) {
    $rec = Database::fetchOne("
        SELECT cr.id, cr.phone, cr.amount, c.account_number, camp.account_ref
        FROM campaign_recipients cr
        LEFT JOIN customers c ON c.id = cr.customer_id
        LEFT JOIN campaigns camp ON camp.id = cr.campaign_id
        WHERE cr.id = ?
    ", [$recipientId]);

    if (!$rec) {
        echo json_encode(['error' => 'Recipient not found']);
        exit;
    }

    $accountRef = $rec['account_ref'] ?: '';
    if (!empty($rec['account_number'])) $accountRef = $rec['account_number'];
    if (empty($accountRef)) $accountRef = 'CR-' . $rec['id'];
    $rawRef  = $accountRef;
    $safeRef = preg_replace('/[^a-zA-Z0-9\-_]/', '-', $accountRef);
    $safeRef = substr($safeRef ?: 'REF', 0, 64);

    $phone  = $rec['phone'];
    $amount = (int)ceil((float)$rec['amount']);

    $payload = [
        'amount'             => $amount,
        'phone_number'       => PayHero::formatPhone($phone),
        'channel_id'         => $channelId,
        'provider'           => 'm-pesa',
        'external_reference' => $safeRef,
        'callback_url'       => $callbackUrl,
    ];

    if (!($_GET['send'] ?? false)) {
        echo json_encode([
            'mode'            => 'inspect_recipient',
            'recipient_id'    => $recipientId,
            'ref_raw'         => $rawRef,
            'ref_sanitized'   => $safeRef,
            'payload'         => $payload,
            'note'            => 'Add &send=1 to actually fire this STK push',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        exit;
    }

    // Actually send
    $ch = curl_init(PAYHERO_API_URL . '/payments');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_HTTPHEADER     => [
            'Authorization: Basic ' . base64_encode($username . ':' . $password),
            'Content-Type: application/json',
        ],
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 30,
    ]);
    $raw      = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    echo json_encode([
        'mode'            => 'send_recipient',
        'recipient_id'    => $recipientId,
        'ref_raw'         => $rawRef,
        'ref_sanitized'   => $safeRef,
        'http_code'       => $httpCode,
        'curl_error'      => $curlErr ?: null,
        'request_payload' => $payload,
        'raw_response'    => $raw,
        'parsed_response' => json_decode($raw, true),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

// ── Mode: manual phone/amount ─────────────────────────────────
$phone  = trim($_GET['phone']  ?? '');
$amount = max(1, (int)($_GET['amount'] ?? 1));
if (!$phone) {
    echo json_encode(['error' => 'Usage: ?phone=07XX&amount=1  OR  ?campaign_id=5  OR  ?recipient_id=123&send=1']);
    exit;
}

$formatted = PayHero::formatPhone($phone);
$rawRef    = trim($_GET['ref'] ?? '');
$rawRef    = $rawRef ?: ('DEBUG-' . time());
$safeRef   = preg_replace('/[^a-zA-Z0-9\-_]/', '-', $rawRef);
$safeRef   = substr($safeRef ?: 'REF', 0, 64);

$payload = [
    'amount'             => $amount,
    'phone_number'       => $formatted,
    'channel_id'         => $channelId,
    'provider'           => 'm-pesa',
    'external_reference' => $safeRef,
    'callback_url'       => $callbackUrl,
];

$ch = curl_init(PAYHERO_API_URL . '/payments');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => json_encode($payload),
    CURLOPT_HTTPHEADER     => [
        'Authorization: Basic ' . base64_encode($username . ':' . $password),
        'Content-Type: application/json',
    ],
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT        => 30,
]);

$raw      = curl_exec($ch);
$httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curlErr  = curl_error($ch);

echo json_encode([
    'http_code'        => $httpCode,
    'curl_error'       => $curlErr ?: null,
    'ref_raw'          => $rawRef,
    'ref_sanitized'    => $safeRef,
    'request_payload'  => $payload,
    'raw_response'     => $raw,
    'parsed_response'  => json_decode($raw, true),
    'our_result'       => PayHero::parseStkPushResponse($raw === false ? '' : $raw, $httpCode, $curlErr),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
