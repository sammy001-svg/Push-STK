<?php
/**
 * M-Pesa Daraja defaults for the campaign (bulk STK) till.
 *
 * NO SECRETS IN THIS FILE. It is tracked in git, and anything written
 * here is public the moment the repository is.
 *
 * Credentials come from one of two places, both outside git:
 *   1. config/env.php  — a define() per value, gitignored
 *   2. the settings table — editable at Settings in the admin UI
 *
 * The runtime prefers the settings table and falls back to whatever
 * env.php defined (see Mpesa::__construct, BulkDispatcher::runBatch and
 * api/launch_check.php). The constants below exist only so those
 * fallbacks resolve to something; empty means "not configured", and the
 * API call then fails with a clear message rather than sending with a
 * half-set credential.
 *
 * Get credentials at https://developer.safaricom.co.ke
 */

// ── Credentials: env.php wins, otherwise empty ───────────────
// Each is guarded, so config/env.php (loaded first by database.php) sets
// the real value and these are skipped.
if (!defined('MPESA_ENV'))             define('MPESA_ENV',             'sandbox');
if (!defined('MPESA_CONSUMER_KEY'))    define('MPESA_CONSUMER_KEY',    '');
if (!defined('MPESA_CONSUMER_SECRET')) define('MPESA_CONSUMER_SECRET', '');
if (!defined('MPESA_SHORTCODE'))       define('MPESA_SHORTCODE',       '');
if (!defined('MPESA_PASSKEY'))         define('MPESA_PASSKEY',         '');

/** True when a campaign STK push could actually be sent. */
function mpesa_configured(): bool {
    foreach ([MPESA_CONSUMER_KEY, MPESA_CONSUMER_SECRET, MPESA_SHORTCODE, MPESA_PASSKEY] as $v) {
        if (trim((string)$v) === '') return false;
    }
    return true;
}

// ── Callback URLs — must be publicly reachable over HTTPS ────
if (!defined('MPESA_CALLBACK_URL')) define('MPESA_CALLBACK_URL', APP_URL . '/api/callback.php');
if (!defined('MPESA_TIMEOUT_URL'))  define('MPESA_TIMEOUT_URL',  APP_URL . '/api/timeout.php');

// ── Bulk processing settings ─────────────────────────────────
if (!defined('BATCH_SIZE'))  define('BATCH_SIZE',   20);   // STK pushes per batch (parallel, max 50)
if (!defined('BATCH_DELAY')) define('BATCH_DELAY',  250);  // ms pause between batches (client-side)
if (!defined('MAX_RETRIES')) define('MAX_RETRIES',  2);    // retry failed pushes
if (!defined('STK_TIMEOUT')) define('STK_TIMEOUT',  180);  // seconds to wait for a callback

// ── Daraja base URLs ────────────────────────────────────────
if (!defined('MPESA_SANDBOX_URL'))    define('MPESA_SANDBOX_URL',    'https://sandbox.safaricom.co.ke');
if (!defined('MPESA_PRODUCTION_URL')) define('MPESA_PRODUCTION_URL', 'https://api.safaricom.co.ke');
