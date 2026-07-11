<?php
/**
 * Pre-launch validation for a campaign.
 * Checks PayHero credentials, callback URL, connectivity, and recipient count.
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
    jsonResponse(['success' => false, 'message' => 'Unauthorized'], 401);
}

$campaignId = (int)($_GET['campaign_id'] ?? 0);
$issues     = [];
$canLaunch  = true;

// ── 1. Campaign has pending recipients ───────────────────────
if ($campaignId) {
    $pending = Database::count(
        "SELECT COUNT(*) FROM campaign_recipients WHERE campaign_id = ? AND status = 'pending'",
        [$campaignId]
    );
    if ($pending === 0) {
        $issues[]  = [
            'type'  => 'error',
            'title' => 'No pending recipients',
            'msg'   => 'This campaign has no pending recipients to send to.',
            'fix'   => 'Use the Recovery Centre to retry failed recipients, or create a new campaign.',
        ];
        $canLaunch = false;
    }
}

// ── 2. PayHero credentials present ───────────────────────────
$username  = getSetting('payhero_username',   PAYHERO_USERNAME);
$password  = getSetting('payhero_password',   PAYHERO_PASSWORD);
$channelId = (int)getSetting('payhero_channel_id', (string)PAYHERO_CHANNEL_ID);

if (empty($username) || empty($password) || $channelId === 0) {
    $issues[]  = [
        'type'  => 'error',
        'title' => 'PayHero credentials missing',
        'msg'   => 'API Username, Password, or Channel ID is not set.',
        'fix'   => 'Go to Settings → PayHero and enter your credentials from app.payhero.co.ke.',
    ];
    $canLaunch = false;
}

// ── 3. Callback URL must be HTTPS ────────────────────────────
$callbackUrl = getSetting('payhero_callback_url', PAYHERO_CALLBACK_URL);

if (!str_starts_with($callbackUrl, 'https://')) {
    $issues[]  = [
        'type'  => 'error',
        'title' => 'Callback URL is not HTTPS',
        'msg'   => 'PayHero requires an HTTPS callback URL. Current: ' . ($callbackUrl ?: '(not set)'),
        'fix'   => 'Set a public HTTPS URL in Settings → PayHero → Callback URL.',
    ];
    $canLaunch = false;
}

// ── 4. Test PayHero API reachability ─────────────────────────
if (!empty($username) && !empty($password)) {
    try {
        $payhero = new PayHero([
            'username'   => $username,
            'password'   => $password,
            'channel_id' => $channelId,
        ]);
        if (!$payhero->testConnection()) {
            $issues[]  = [
                'type'  => 'error',
                'title' => 'Cannot connect to PayHero',
                'msg'   => 'API credentials appear to be invalid (received 401).',
                'fix'   => 'Verify your Username and Password at app.payhero.co.ke → Settings → API.',
            ];
            $canLaunch = false;
        }
    } catch (Throwable $e) {
        $issues[]  = [
            'type'  => 'error',
            'title' => 'PayHero connection error',
            'msg'   => $e->getMessage(),
            'fix'   => 'Check your internet connection and PayHero credentials in Settings.',
        ];
        $canLaunch = false;
    }
}

jsonResponse([
    'success'    => $canLaunch,
    'can_launch' => $canLaunch,
    'issues'     => $issues,
    'env'        => 'production',
]);
