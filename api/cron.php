<?php
/**
 * Background Worker: Scheduled Campaign Launcher + Campaign Dispatcher + Cleanup
 *
 * Triggered by any of:
 *   1. Server cron job (recommended — campaigns keep sending with no browser open):
 *      * * * * * curl -s "https://yourdomain.com/api/cron.php?key=CRON_KEY" >/dev/null 2>&1
 *      (CRON_KEY is shown in Settings → Background Processing)
 *   2. CLI: php api/cron.php
 *   3. JS heartbeat (every 60s on any open, logged-in page).
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/mpesa.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/BulkDispatcher.php';

@ini_set('max_execution_time', '120');
@ini_set('memory_limit', '256M');
set_time_limit(120);

header('Content-Type: application/json');

// ── Authorization: CLI, secret key, or logged-in session ─────
$isCli     = php_sapi_name() === 'cli';
$cronKey   = getSetting('cron_key', '');
$viaKey    = !$isCli && $cronKey !== '' && hash_equals($cronKey, (string)($_GET['key'] ?? ''));
$viaSession = false;

if (!$isCli && !$viaKey) {
    Auth::start();
    $viaSession = Auth::isLoggedIn();
    if (!$viaSession) {
        // Unauthenticated requests (bots, scanners) get an empty response.
        echo json_encode(['launched' => [], 'checked_at' => date('Y-m-d H:i:s')]);
        exit;
    }
    session_write_close(); // don't block the user's other requests while we work
}

// Record the background heartbeat — the UI uses this to show whether campaigns
// keep sending with the browser closed. Only true cron/CLI runs count.
if ($isCli || $viaKey) {
    saveSetting('cron_last_run', date('Y-m-d H:i:s'));
}

// ── 1. Launch due scheduled campaigns ───────────────────────
$launched = [];
$due = Database::fetchAll("
    SELECT id, name, scheduled_at
    FROM campaigns
    WHERE status = 'scheduled'
      AND scheduled_at IS NOT NULL
      AND scheduled_at <= NOW()
    LIMIT 20
");

foreach ($due as $row) {
    Database::query(
        "UPDATE campaigns SET status = 'queued', started_at = NOW() WHERE id = ? AND status = 'scheduled'",
        [$row['id']]
    );
    logActivity(null, 'campaign_auto_launch', 'campaigns',
        "Scheduled campaign #{$row['id']} '{$row['name']}' auto-queued at " . date('Y-m-d H:i:s'));
    $launched[] = ['id' => $row['id'], 'name' => $row['name']];
}

// ── 2. Recover stuck 'processing' recipients ─────────────────
// Recipients left in 'processing' from an interrupted PHP request — reset to pending so they get resent.
$recoveredProcessing = 0;
$stuckProcessing = Database::fetchAll("
    SELECT id, campaign_id
    FROM campaign_recipients
    WHERE status = 'processing'
      AND sent_at IS NULL
      AND updated_at < NOW() - INTERVAL 120 SECOND
    LIMIT 200
");
if ($stuckProcessing) {
    $stuckIds = array_column($stuckProcessing, 'id');
    $phP      = implode(',', array_fill(0, count($stuckIds), '?'));
    Database::query(
        "UPDATE campaign_recipients SET status='pending' WHERE id IN ({$phP})",
        $stuckIds
    );
    $recoveredProcessing = count($stuckIds);
}

// ── 3. Mark stale 'sent' recipients as failed ────────────────
// Recipients dispatched to M-Pesa but callback never arrived after STK_TIMEOUT seconds.
// Mark as 'failed' (not 'timeout') so Recovery Centre can retry them.
$stkTimeout = (int)getSetting('stk_timeout', (string)STK_TIMEOUT);
$timedOut   = 0;

$stale = Database::fetchAll("
    SELECT cr.id, cr.campaign_id, cr.checkout_request_id
    FROM campaign_recipients cr
    WHERE cr.status = 'sent'
      AND cr.sent_at IS NOT NULL
      AND cr.sent_at < NOW() - INTERVAL ? SECOND
    LIMIT 200
", [$stkTimeout]);

if ($stale) {
    $staleIds = array_column($stale, 'id');
    $ph       = implode(',', array_fill(0, count($staleIds), '?'));
    Database::query(
        "UPDATE campaign_recipients
            SET status='failed', result_desc='No callback received — use Recovery Centre to retry', completed_at=NOW()
          WHERE id IN ({$ph})",
        $staleIds
    );

    // Mark matching transactions as failed too
    $checkoutIds = array_filter(array_column($stale, 'checkout_request_id'));
    if ($checkoutIds) {
        $ph2 = implode(',', array_fill(0, count($checkoutIds), '?'));
        Database::query(
            "UPDATE transactions SET status='failed', completed_at=NOW()
              WHERE checkout_request_id IN ({$ph2}) AND status IN ('initiated','pending')",
            $checkoutIds
        );
    }

    // Atomic incremental update per affected campaign (no full table scan)
    $campaignIds = array_unique(array_column($stale, 'campaign_id'));
    $timedCount  = array_count_values(array_column($stale, 'campaign_id'));
    foreach ($campaignIds as $cid) {
        $n = $timedCount[$cid] ?? 1;
        Database::query("
            UPDATE campaigns SET
                failed_count  = failed_count + ?,
                pending_count = GREATEST(pending_count - ?, 0)
            WHERE id = ?
        ", [$n, $n, $cid]);

        $campaign = Database::fetchOne("SELECT status, pending_count FROM campaigns WHERE id = ?", [$cid]);
        if ($campaign && (int)$campaign['pending_count'] === 0
                      && in_array($campaign['status'], ['running', 'paused'])) {
            Database::update('campaigns', [
                'status'       => 'completed',
                'completed_at' => date('Y-m-d H:i:s'),
            ], 'id = ?', [$cid]);
        }
    }

    $timedOut = count($staleIds);
}

// ── 4. Advance running campaigns (server-side background sending) ──
// Dispatch batches for queued/running campaigns until the time budget runs out.
// BulkDispatcher's per-campaign lock makes this safe alongside an open browser.
$dispatched = [];
$budget     = 45; // seconds of wall time for dispatching
$startedAt  = time();

$active = Database::fetchAll("
    SELECT id FROM campaigns
    WHERE status IN ('queued', 'running') AND pending_count > 0
    ORDER BY started_at ASC, id ASC
    LIMIT 10
");

foreach ($active as $c) {
    $cid             = (int)$c['id'];
    $transientStreak = 0;

    while (time() - $startedAt < $budget) {
        try {
            $res = BulkDispatcher::dispatchBatch($cid);
        } catch (Throwable $e) {
            error_log("[Cron Dispatch Error] campaign={$cid} " . $e->getMessage());
            break;
        }

        if (!empty($res['locked'])) break;   // a browser session is driving this campaign
        if (empty($res['success'])) {        // config error (bad callback URL, token) — skip for now
            error_log("[Cron Dispatch] campaign={$cid} halted: " . ($res['message'] ?? 'unknown'));
            break;
        }

        $dispatched[$cid] = ($dispatched[$cid] ?? 0) + (int)($res['batch_sent'] ?? 0);
        if (!empty($res['done'])) break;

        // Back off while M-Pesa rate-limits; give up on this campaign after 3
        // all-transient batches in a row (the next cron run will try again).
        if (!empty($res['throttled']) && (int)($res['batch_sent'] ?? 0) === 0) {
            if (++$transientStreak >= 3) break;
            sleep(3);
        } else {
            $transientStreak = 0;
            usleep(250000); // match the browser's batch pacing
        }
    }

    if (time() - $startedAt >= $budget) break;
}

echo json_encode([
    'launched'             => $launched,
    'recovered_processing' => $recoveredProcessing,
    'timed_out'            => $timedOut,
    'dispatched'           => $dispatched,
    'checked_at'           => date('Y-m-d H:i:s'),
]);
