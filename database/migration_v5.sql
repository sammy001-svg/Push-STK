-- ============================================================
-- Migration v5 — repair recipients falsely marked successful
--
-- Safaricom sometimes sends STK callbacks with ResultCode 0 but an
-- error ResultDesc (e.g. "Error, the user has a bad debt contract.")
-- and no MpesaReceiptNumber. A genuine payment always includes a
-- receipt, so any row marked success without one is a failure.
-- api/callback.php now enforces this; this migration corrects rows
-- recorded before the fix and recomputes campaign counters.
-- ============================================================

UPDATE campaign_recipients
   SET status = 'failed'
 WHERE status = 'success'
   AND (mpesa_receipt IS NULL OR mpesa_receipt = '');

UPDATE transactions
   SET status = 'failed'
 WHERE status = 'success'
   AND (mpesa_receipt IS NULL OR mpesa_receipt = '');

-- Recompute per-campaign counters from the corrected recipient rows
UPDATE campaigns c
LEFT JOIN (
    SELECT campaign_id,
           SUM(status IN ('sent','success','failed','timeout','cancelled')) AS sent_count,
           SUM(status = 'success')                                          AS success_count,
           SUM(status IN ('failed','timeout','cancelled'))                  AS failed_count,
           SUM(status = 'cancelled')                                        AS cancelled_count,
           SUM(status IN ('pending','processing','sent'))                   AS pending_count
    FROM campaign_recipients
    GROUP BY campaign_id
) r ON r.campaign_id = c.id
SET c.sent_count      = COALESCE(r.sent_count, 0),
    c.success_count   = COALESCE(r.success_count, 0),
    c.failed_count    = COALESCE(r.failed_count, 0),
    c.cancelled_count = COALESCE(r.cancelled_count, 0),
    c.pending_count   = COALESCE(r.pending_count, 0);
