<?php
/**
 * Bulk STK Push Batch Processor (browser-driven fast path)
 * Called repeatedly by the frontend to send batches of STK pushes.
 * The actual dispatch logic lives in includes/BulkDispatcher.php and is shared
 * with the server-side background worker (api/cron.php).
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/BulkDispatcher.php';

// Belt-and-suspenders: ini_set() works on PHP-FPM; set_time_limit() covers mod_php.
// .user.ini (in the project root) is the correct long-term fix for PHP-FPM hosts.
@ini_set('max_execution_time', '120');
@ini_set('memory_limit', '256M');
set_time_limit(120);

header('Content-Type: application/json');

Auth::start();
if (!Auth::isLoggedIn()) {
    jsonResponse(['success' => false, 'message' => 'Unauthorized.'], 401);
}
verifyCsrf();
session_write_close(); // Release session lock before slow Daraja API calls

$input      = json_decode(file_get_contents('php://input'), true) ?? [];
$campaignId = (int)($input['campaign_id'] ?? $_POST['campaign_id'] ?? 0);

if (!$campaignId) {
    jsonResponse(['success' => false, 'message' => 'Campaign ID required.']);
}

jsonResponse(BulkDispatcher::dispatchBatch($campaignId));
