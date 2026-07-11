<?php
/**
 * PayHero diagnostic — fires ONE real STK push and returns the full raw response.
 * DELETE THIS FILE once the integration is working.
 * Access: /api/payhero_debug.php?phone=07XXXXXXXX&amount=1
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

$phone  = trim($_GET['phone']  ?? '');
$amount = max(1, (int)($_GET['amount'] ?? 1));

if (!$phone) {
    echo json_encode(['error' => 'Pass ?phone=07XXXXXXXX&amount=1']);
    exit;
}

$formatted = PayHero::formatPhone($phone);
$ref       = trim($_GET['ref'] ?? '');
$rawRef    = $ref ?: ('DEBUG-' . time());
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
    CURLOPT_VERBOSE        => false,
]);

$raw      = curl_exec($ch);
$httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curlErr  = curl_error($ch);
curl_close($ch);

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
