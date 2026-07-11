<?php
/**
 * PayHero STK Push Callback Handler
 * PayHero POSTs the payment result here when the customer responds.
 * Must return HTTP 200 — PayHero retries on failure.
 *
 * Payload shape:
 *   { "status": "SUCCESS"|"FAILED"|"CANCELLED",
 *     "amount": 100, "phone_number": "254...",
 *     "checkout_request_id": "ws_CO_...",
 *     "merchant_request_id": "...",
 *     "provider_reference": "QHY7HKGFJL",   ← M-Pesa receipt
 *     "external_reference": "YOURREF" }
 */

error_reporting(E_ALL);
ini_set('log_errors', '1');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/db.php';

header('Content-Type: application/json');

$rawInput = file_get_contents('php://input');
error_log('[PayHero Callback] Received: ' . $rawInput);

function ack(): void {
    http_response_code(200);
    echo json_encode(['status' => 'ok']);
    exit;
}

$data = json_decode($rawInput, true);
if (empty($data) || json_last_error() !== JSON_ERROR_NONE) {
    error_log('[PayHero Callback] Invalid JSON');
    ack();
}

try {
    $checkoutReqId    = $data['checkout_request_id'] ?? null;
    $merchantReqId    = $data['merchant_request_id'] ?? null;
    $rawStatus        = strtoupper($data['status']   ?? '');
    $providerRef      = $data['provider_reference']  ?? null; // M-Pesa receipt number
    $amount           = $data['amount']               ?? null;

    if (!$checkoutReqId) ack();

    // Map PayHero status → internal status
    $status = match ($rawStatus) {
        'SUCCESS'   => 'success',
        'CANCELLED' => 'cancelled',
        default     => 'failed',
    };

    // Numeric result code for backward compat with existing DB columns
    $resultCode = match ($rawStatus) {
        'SUCCESS'   => 0,
        'CANCELLED' => 1032,
        default     => 1,
    };

    // ── Update transactions ───────────────────────────────────
    Database::query("
        UPDATE transactions
           SET result_code        = ?,
               result_description = ?,
               mpesa_receipt      = COALESCE(?, mpesa_receipt),
               status             = ?,
               raw_callback       = ?,
               completed_at       = NOW()
         WHERE checkout_request_id = ?
           AND status IN ('initiated','pending')
    ", [
        $resultCode, $rawStatus,
        $providerRef,
        $status, $rawInput,
        $checkoutReqId,
    ]);

    // ── Update campaign_recipients ────────────────────────────
    Database::query("
        UPDATE campaign_recipients
           SET status        = ?,
               result_code   = ?,
               result_desc   = ?,
               mpesa_receipt = COALESCE(?, mpesa_receipt),
               completed_at  = NOW()
         WHERE checkout_request_id = ?
           AND status IN ('sent','processing')
    ", [
        $status, $resultCode, $rawStatus,
        $providerRef,
        $checkoutReqId,
    ]);

    // ── Update campaign aggregate counters ────────────────────
    $recipient = Database::fetchOne(
        "SELECT campaign_id FROM campaign_recipients WHERE checkout_request_id = ? LIMIT 1",
        [$checkoutReqId]
    );

    if (!$recipient) {
        $tx = Database::fetchOne(
            "SELECT campaign_id FROM transactions WHERE checkout_request_id = ? LIMIT 1",
            [$checkoutReqId]
        );
        if ($tx) $recipient = $tx;
    }

    if ($recipient && $recipient['campaign_id']) {
        $cid = (int)$recipient['campaign_id'];

        if ($status === 'success') {
            Database::query(
                "UPDATE campaigns SET success_count = success_count + 1, pending_count = GREATEST(pending_count - 1, 0) WHERE id = ?",
                [$cid]
            );
        } elseif ($status === 'cancelled') {
            Database::query(
                "UPDATE campaigns SET cancelled_count = cancelled_count + 1, pending_count = GREATEST(pending_count - 1, 0) WHERE id = ?",
                [$cid]
            );
        } else {
            Database::query(
                "UPDATE campaigns SET failed_count = failed_count + 1, pending_count = GREATEST(pending_count - 1, 0) WHERE id = ?",
                [$cid]
            );
        }

        // Auto-complete campaign when nothing left in-flight
        $campaign = Database::fetchOne("SELECT status, pending_count FROM campaigns WHERE id = ?", [$cid]);
        if ($campaign && (int)$campaign['pending_count'] === 0
                      && in_array($campaign['status'], ['running', 'paused'])) {
            Database::update('campaigns', [
                'status'       => 'completed',
                'completed_at' => date('Y-m-d H:i:s'),
            ], 'id = ?', [$cid]);
        }
    }

    error_log("[PayHero Callback] Processed: checkout={$checkoutReqId} status={$status} receipt={$providerRef}");

} catch (Throwable $e) {
    error_log('[PayHero Callback Error] ' . $e->getMessage() . ' ' . $e->getTraceAsString());
}

ack();
