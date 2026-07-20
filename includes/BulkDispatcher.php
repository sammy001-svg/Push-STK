<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/mpesa.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/Mpesa.php';

/**
 * Core bulk STK dispatch engine.
 * Shared by api/send_bulk.php (browser-driven) and api/cron.php (server-driven
 * background worker). A MySQL named lock guarantees only one worker advances a
 * given campaign at a time, so both can run side by side safely.
 */
class BulkDispatcher {

    /**
     * Dispatch one batch of STK pushes for a campaign.
     * Returns a status-response array; extra keys:
     *   locked          => true when another worker holds the campaign (nothing sent)
     *   throttled       => true when M-Pesa rate-limited part of the batch
     *   batch_sent      => pushes accepted by Daraja in this batch
     *   batch_transient => temporary failures re-queued in this batch
     */
    public static function dispatchBatch(int $campaignId): array {
        $campaign = Database::fetchOne("SELECT * FROM campaigns WHERE id = ?", [$campaignId]);
        if (!$campaign) {
            return ['success' => false, 'message' => 'Campaign not found.'];
        }
        if (!in_array($campaign['status'], ['queued', 'running', 'paused', 'draft'])) {
            return ['success' => false, 'message' => 'Campaign is not in a sendable state.'];
        }

        // Cross-process guard: skip immediately if another worker owns this campaign
        $lockName = 'stk_dispatch_' . $campaignId;
        $lock     = Database::fetchOne("SELECT GET_LOCK(?, 0) AS l", [$lockName]);
        if ((int)($lock['l'] ?? 0) !== 1) {
            $resp = self::statusResponse($campaign, false, []);
            $resp['locked'] = true;
            return $resp;
        }

        try {
            return self::runBatch($campaign);
        } finally {
            Database::query("SELECT RELEASE_LOCK(?)", [$lockName]);
        }
    }

    private static function runBatch(array $campaign): array {
        $campaignId = (int)$campaign['id'];

        // Batch-fetch all settings in one query (avoids 4–6 individual DB queries)
        $cfg = getSettings(
            ['batch_size', 'mpesa_callback_url', 'mpesa_env', 'max_retries',
             'mpesa_consumer_key', 'mpesa_consumer_secret', 'mpesa_shortcode', 'mpesa_passkey'],
            [
                'batch_size'            => (string)BATCH_SIZE,
                'mpesa_callback_url'    => MPESA_CALLBACK_URL,
                'mpesa_env'             => MPESA_ENV,
                'max_retries'           => (string)MAX_RETRIES,
                'mpesa_consumer_key'    => MPESA_CONSUMER_KEY,
                'mpesa_consumer_secret' => MPESA_CONSUMER_SECRET,
                'mpesa_shortcode'       => MPESA_SHORTCODE,
                'mpesa_passkey'         => MPESA_PASSKEY,
            ]
        );
        $batchSize  = max(1, min(50, (int)$cfg['batch_size']));
        $maxRetries = (int)$cfg['max_retries'];

        // Fetch next batch of pending recipients
        $batch = Database::fetchAll("
            SELECT cr.*, c.name AS customer_name, c.account_number
            FROM campaign_recipients cr
            LEFT JOIN customers c ON c.id = cr.customer_id
            WHERE cr.campaign_id = ? AND cr.status = 'pending'
            ORDER BY cr.retry_count ASC, cr.id ASC
            LIMIT ?
        ", [$campaignId, $batchSize]);

        // No pending recipients left → check if we're truly done
        if (empty($batch)) {
            $remaining = Database::count(
                "SELECT COUNT(*) FROM campaign_recipients WHERE campaign_id = ? AND status = 'pending'",
                [$campaignId]
            );

            if ($remaining === 0) {
                // All dispatched; compute final tally
                $stats = Database::fetchOne("
                    SELECT
                        SUM(status='success')                           AS success_count,
                        SUM(status IN ('failed','timeout','cancelled')) AS failed_count,
                        COUNT(*)                                        AS total
                    FROM campaign_recipients
                    WHERE campaign_id = ?
                ", [$campaignId]);

                Database::update('campaigns', [
                    'status'        => 'completed',
                    'success_count' => (int)$stats['success_count'],
                    'failed_count'  => (int)$stats['failed_count'],
                    'sent_count'    => (int)$stats['total'],
                    'pending_count' => 0,
                    'completed_at'  => date('Y-m-d H:i:s'),
                ], 'id = ?', [$campaignId]);

                $campaign = Database::fetchOne("SELECT * FROM campaigns WHERE id = ?", [$campaignId]);
                return self::statusResponse($campaign, true, []);
            }

            // Rows are mid-claim by a concurrent worker — report progress, not done
            return self::statusResponse($campaign, false, []);
        }

        // Mark batch as 'processing' so a concurrent request won't pick the same rows
        $ids          = array_column($batch, 'id');
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        Database::query(
            "UPDATE campaign_recipients SET status='processing' WHERE id IN ({$placeholders})",
            $ids
        );

        // Ensure campaign is marked running
        if ($campaign['status'] !== 'running') {
            Database::update('campaigns', [
                'status'     => 'running',
                'started_at' => $campaign['started_at'] ?? date('Y-m-d H:i:s'),
            ], 'id = ?', [$campaignId]);
        }

        // Sanity-check: callback URL must be HTTPS in production
        $callbackUrl = $cfg['mpesa_callback_url'];
        $env         = $cfg['mpesa_env'];
        if ($env === 'production' && !str_starts_with($callbackUrl, 'https://')) {
            // Un-claim the batch before bailing
            Database::query(
                "UPDATE campaign_recipients SET status='pending' WHERE id IN ({$placeholders})",
                $ids
            );
            return [
                'success' => false,
                'message' => 'Callback URL must be HTTPS in production mode. '
                           . 'Go to Settings → M-Pesa, run ngrok and click "Auto-Detect ngrok", then save.',
            ];
        }

        // Build Mpesa instance from already-fetched credentials (no extra DB queries)
        $mpesa = new Mpesa([
            'consumer_key'    => $cfg['mpesa_consumer_key'],
            'consumer_secret' => $cfg['mpesa_consumer_secret'],
            'shortcode'       => $cfg['mpesa_shortcode'],
            'passkey'         => $cfg['mpesa_passkey'],
            'callback_url'    => $callbackUrl,
            'env'             => $env,
        ]);

        // Fetch access token once — shared across all parallel handles
        $token = $mpesa->getAccessToken();
        if (!$token) {
            Database::query(
                "UPDATE campaign_recipients SET status='pending' WHERE id IN ({$placeholders})",
                $ids
            );
            return ['success' => false, 'message' => 'Failed to get M-Pesa access token.'];
        }

        // ── Build parallel cURL handles (one per recipient) ──────────
        $mh = curl_multi_init();
        // Share connections via HTTP/2 multiplexing — one TLS handshake instead of one per push
        if (defined('CURLPIPE_MULTIPLEX')) {
            curl_multi_setopt($mh, CURLMOPT_PIPELINING, CURLPIPE_MULTIPLEX);
        }
        $handles = [];
        foreach ($batch as $i => $recipient) {
            $accountRef = $campaign['account_ref'];
            if (!empty($recipient['account_number'])) {
                $accountRef = substr($recipient['account_number'], 0, 12);
            }
            $ch = $mpesa->buildStkPushHandle(
                $recipient['phone'],
                (float)$recipient['amount'],
                $accountRef,
                $campaign['transaction_desc'],
                $token
            );
            curl_multi_add_handle($mh, $ch);
            $handles[$i] = [
                'ch'         => $ch,
                'recipient'  => $recipient,
                'accountRef' => $accountRef,
            ];
        }

        // ── Fire all STK pushes simultaneously ───────────────────────
        $active = null;
        do {
            curl_multi_exec($mh, $active);
            if ($active) curl_multi_select($mh);
        } while ($active > 0);

        // ── Process results ───────────────────────────────────────────
        $recent           = [];
        $firstError       = null;
        $batchSentOk      = 0; // successfully dispatched to Daraja
        $batchFailedFinal = 0; // permanently failed (exceeded max retries)
        $batchTransient   = 0; // temporary failures (rate limit / gateway) — re-queued for free
        $txRows           = []; // buffered rows for one multi-row INSERT into transactions
        $now              = date('Y-m-d H:i:s');
        $desc             = $campaign['transaction_desc'];

        Database::beginTransaction();
        try {
            foreach ($handles as $i => $item) {
                $raw        = curl_multi_getcontent($item['ch']);
                $httpCode   = (int) curl_getinfo($item['ch'], CURLINFO_RESPONSE_CODE);
                $curlErr    = curl_error($item['ch']);
                $result     = Mpesa::parseStkPushResponse($raw, $httpCode, $curlErr);
                $recipient  = $item['recipient'];
                $phone      = $recipient['phone'];
                $accountRef = $item['accountRef'];
                $amount     = (float)$recipient['amount'];

                curl_multi_remove_handle($mh, $item['ch']);

                if ($result['success']) {
                    $merchantId = $result['merchant_request_id'];
                    $checkoutId = $result['checkout_request_id'];

                    Database::update('campaign_recipients', [
                        'status'              => 'sent',
                        'merchant_request_id' => $merchantId,
                        'checkout_request_id' => $checkoutId,
                        'sent_at'             => $now,
                    ], 'id = ?', [$recipient['id']]);

                    $txRows[] = [
                        $campaignId, $recipient['id'], $recipient['customer_id'], $phone, $amount,
                        $accountRef, $desc, $merchantId, $checkoutId,
                        $result['response_code'] ?? '0',
                        $result['response_description'] ?? '',
                        $result['customer_message'] ?? '',
                        'pending',
                    ];

                    $recent[] = ['phone' => $phone, 'name' => $recipient['customer_name'] ?? '', 'amount' => $amount, 'status' => 'sent'];
                    $batchSentOk++;

                } else {
                    $errMsg = $result['message'] ?? 'STK push failed';
                    if ($firstError === null) $firstError = $errMsg;

                    // Temporary failure (rate limit / gateway error) — re-queue without
                    // burning a retry; the caller backs off and picks it up again.
                    if (!empty($result['transient'])) {
                        Database::update('campaign_recipients', [
                            'status'        => 'pending',
                            'error_message' => $errMsg,
                        ], 'id = ?', [$recipient['id']]);
                        $batchTransient++;
                        $recent[] = ['phone' => $phone, 'name' => $recipient['customer_name'] ?? '', 'amount' => $amount, 'status' => 'failed', 'error' => $errMsg];
                        continue;
                    }

                    $retryCount = (int)$recipient['retry_count'] + 1;

                    if ($retryCount <= $maxRetries) {
                        Database::update('campaign_recipients', [
                            'status'        => 'pending',
                            'retry_count'   => $retryCount,
                            'error_message' => $errMsg,
                        ], 'id = ?', [$recipient['id']]);
                    } else {
                        Database::update('campaign_recipients', [
                            'status'        => 'failed',
                            'result_desc'   => $errMsg,
                            'completed_at'  => $now,
                        ], 'id = ?', [$recipient['id']]);

                        $txRows[] = [
                            $campaignId, $recipient['id'], $recipient['customer_id'], $phone, $amount,
                            $accountRef, $desc, null, null, null, $errMsg, null, 'failed',
                        ];
                        $batchFailedFinal++;
                    }

                    $recent[] = ['phone' => $phone, 'name' => $recipient['customer_name'] ?? '', 'amount' => $amount, 'status' => 'failed', 'error' => $errMsg];
                }
            }

            // One multi-row INSERT for the whole batch instead of one query per recipient
            if ($txRows) {
                $rowSql = '(' . implode(',', array_fill(0, 13, '?')) . ')';
                Database::query("
                    INSERT INTO transactions
                        (campaign_id, recipient_id, customer_id, phone, amount,
                         account_ref, description, merchant_request_id, checkout_request_id,
                         response_code, response_description, customer_message, status)
                    VALUES " . implode(',', array_fill(0, count($txRows), $rowSql)),
                    array_merge(...$txRows)
                );
            }

            // ── Atomic incremental counter update (no full table scan) ───
            // "sent" recipients still count as pending until their callback arrives,
            // so only permanent failures reduce pending_count at dispatch time.
            if ($batchSentOk > 0 || $batchFailedFinal > 0) {
                Database::query("
                    UPDATE campaigns SET
                        sent_count    = sent_count + ?,
                        failed_count  = failed_count + ?,
                        pending_count = GREATEST(pending_count - ?, 0)
                    WHERE id = ?
                ", [$batchSentOk, $batchFailedFinal, $batchFailedFinal, $campaignId]);
            }

            Database::commit();
        } catch (Throwable $e) {
            Database::rollback();
            throw $e;
        }
        curl_multi_close($mh);

        // If Daraja rejected our token, drop the cache so the next batch authenticates fresh
        if ($firstError !== null && stripos($firstError, 'access token') !== false) {
            $mpesa->clearTokenCache();
        }

        // Re-read campaign row (single PK lookup, not a table scan)
        $campaign = Database::fetchOne("SELECT * FROM campaigns WHERE id = ?", [$campaignId]);
        $isDone   = (int)$campaign['pending_count'] === 0;

        $batchErrors = [];
        foreach ($recent as $r) {
            if (!empty($r['error']) && !in_array($r['error'], $batchErrors)) {
                $batchErrors[] = $r['error'];
            }
        }

        $resp = self::statusResponse($campaign, $isDone, $recent, $batchErrors, $firstError);
        $resp['throttled']       = $batchTransient > 0; // caller slows down when M-Pesa is rate-limiting
        $resp['batch_sent']      = $batchSentOk;
        $resp['batch_transient'] = $batchTransient;
        return $resp;
    }

    private static function statusResponse(array $c, bool $done, array $recent, array $errors = [], ?string $firstError = null): array {
        return [
            'success'       => true,
            'done'          => $done,
            'total'         => (int)$c['total_recipients'],
            'sent_count'    => (int)$c['sent_count'],
            'success_count' => (int)$c['success_count'],
            'failed_count'  => (int)$c['failed_count'],
            'pending_count' => (int)$c['pending_count'],
            'status'        => $c['status'],
            'recent'        => $recent,
            'errors'        => $errors,
            'first_error'   => $firstError,
        ];
    }
}
