<?php
/**
 * Environment Configuration Template
 * ────────────────────────────────────
 * 1. Copy this file to  config/env.php
 * 2. Fill in the values below for your server
 * 3. NEVER commit config/env.php  — add it to .gitignore
 *
 * On cPanel:
 *   - Create a MySQL database and user via cPanel → MySQL Databases
 *   - DB_NAME and DB_USER are usually prefixed with your cPanel username
 *     e.g.  sammy_pushstk  /  sammy_dbuser
 */

// ── Database ─────────────────────────────────────────────────
define('DB_HOST', 'localhost');
define('DB_NAME', 'cpanel_username_pushstk');   // change to your cPanel DB name
define('DB_USER', 'cpanel_username_dbuser');    // change to your cPanel DB user
define('DB_PASS', 'YourStrongPassword');

// ── Install path ─────────────────────────────────────────────
// Installed at domain root  →  define('APP_BASE_PATH', '');
// Installed in subdirectory →  define('APP_BASE_PATH', '/pushstk');
define('APP_BASE_PATH', '');

// ── App name (optional) ──────────────────────────────────────
define('APP_NAME', 'BulkSTK Pro');

// ── Campaign M-Pesa till (bulk STK) ──────────────────────────
// Credentials live here or in the admin Settings page, never in
// config/mpesa.php — that file is tracked in git.
// Leave them out and campaign sending stays off until you fill them in.
// define('MPESA_ENV',             'sandbox');   // or 'production'
// define('MPESA_CONSUMER_KEY',    '');
// define('MPESA_CONSUMER_SECRET', '');
// define('MPESA_SHORTCODE',       '');
// define('MPESA_PASSKEY',         '');

// ── Game till (Numba Rush) — SEPARATE from the campaign till ──
// Until these are set, the game's deposits and withdrawals stay off.
// They can also be entered at Settings → Numba Rush.
// define('GAME_TILL_ENV',             'sandbox');
// define('GAME_TILL_CONSUMER_KEY',    '');
// define('GAME_TILL_CONSUMER_SECRET', '');
// define('GAME_TILL_SHORTCODE',       '');
// define('GAME_TILL_PASSKEY',         '');
// define('GAME_TILL_INITIATOR',       '');   // B2C initiator username
// define('GAME_TILL_SECURITY_CRED',   '');   // base64 RSA-encrypted initiator password

// ── Game identity and housekeeping ───────────────────────────
// define('BCLB_LICENCE_NO',   '');   // shown on the player page; include the prefix
// define('GAME_OPERATOR_NAME','');
// define('GAME_CRON_TOKEN',   '');   // required by api/game/cron.php off localhost
