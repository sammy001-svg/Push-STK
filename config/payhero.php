<?php
/**
 * PayHero API Configuration
 * Get credentials at: https://app.payhero.co.ke → Settings → API
 */

// PayHero API credentials
define('PAYHERO_USERNAME',    '');   // API Username from PayHero dashboard
define('PAYHERO_PASSWORD',    '');   // API Password from PayHero dashboard
define('PAYHERO_CHANNEL_ID',  0);    // Channel ID from PayHero dashboard

// Callback URL — must be publicly accessible HTTPS
define('PAYHERO_CALLBACK_URL', APP_URL . '/api/callback.php');

// PayHero API base URL (always production — no separate sandbox)
define('PAYHERO_API_URL', 'https://backend.payhero.co.ke/api/v2');

// Bulk processing settings
define('BATCH_SIZE',   5);    // STK pushes per batch
define('BATCH_DELAY',  1200); // ms between batches (client-side polling)
define('MAX_RETRIES',  2);    // Retry failed pushes
define('STK_TIMEOUT',  180);  // Seconds before marking sent-but-no-callback as failed
