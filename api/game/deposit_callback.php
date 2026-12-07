<?php
/**
 * M-Pesa C2B callback for the GAME till — the only place a player balance
 * is credited.
 *
 * Safaricom retries callbacks, so this must be safe to run many times with
 * the same payload. Three independent guards:
 *   1. game_deposits.mpesa_receipt is UNIQUE — the same receipt cannot be
 *      recorded twice.
 *   2. The deposit row is claimed with `WHERE status = 'pending'`, so two
 *      concurrent callbacks cannot both proceed.
 *   3. Wallet::creditDeposit() keys its ledger entry on the receipt, so
 *      even a bug above cannot post the money twice.
 *
 * Always answers 200 with ResultCode 0. A non-200 makes Daraja retry
 * forever, including for payloads we have deliberately rejected.
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/game.php';
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/Wallet.php';
require_once __DIR__ . '/../../includes/Player.php';
require_once __DIR__ . '/../../includes/GameTill.php';

header('Content-Type: application/json');

/** Acknowledge and stop. */
function ack(string $note = 'ok'): never {
    echo json_encode(['ResultCode' => 0, 'ResultDesc' => $note]);
    exit;
}

$raw = file_get_contents('php://input');
error_log('GAME C2B callback: ' . substr((string)$raw, 0, 2000));

if (!GameTill::callerAllowed()) {
    error_log('GAME C2B callback: rejected source ' . ($_SERVER['REMOTE_ADDR'] ?? '?'));
    ack('ignored');
}

$body = json_decode((string)$raw, true);
$stk  = $body['Body']['stkCallback'] ?? null;
if (!is_array($stk)) ack('unrecognised payload');

$checkoutId = (string)($stk['CheckoutRequestID'] ?? '');
$resultCode = isset($stk['ResultCode']) ? (int)$stk['ResultCode'] : -1;
$resultDesc = mb_substr((string)($stk['ResultDesc'] ?? ''), 0, 255);

if ($checkoutId === '') ack('no CheckoutRequestID');

// Match to a deposit we created. An unmatched callback is not our money.
$dep = Database::fetchOne(
    "SELECT * FROM game_deposits WHERE checkout_request_id = ?", [$checkoutId]
);
if (!$dep) {
    error_log("GAME C2B callback: no deposit for checkout {$checkoutId}");
    ack('unknown deposit');
}

$depositId = (int)$dep['id'];
$playerId  = (int)$dep['player_id'];

// Already dealt with — replay.
if ($dep['status'] !== 'pending') ack('already processed');

// ── Failure / cancellation ──────────────────────────────────────────────
if ($resultCode !== 0) {
    // 1032 is the user cancelling at the PIN prompt; it is not an error.
    $status = $resultCode === 1032 ? 'cancelled' : 'failed';
    Database::query(
        "UPDATE game_deposits
            SET status = ?, result_code = ?, result_desc = ?, raw_callback = ?, completed_at = NOW()
          WHERE id = ? AND status = 'pending'",
        [$status, $resultCode, $resultDesc, $raw, $depositId]
    );
    Player::event($playerId, 'deposit_' . $status, "deposit={$depositId} code={$resultCode}");
    ack('recorded');
}

// ── Success: pull the figures M-Pesa reports ────────────────────────────
$items   = $stk['CallbackMetadata']['Item'] ?? [];
$meta    = [];
foreach ($items as $it) {
    if (isset($it['Name'])) $meta[$it['Name']] = $it['Value'] ?? null;
}
$receipt = (string)($meta['MpesaReceiptNumber'] ?? '');
$paidKsh = (float)($meta['Amount'] ?? 0);

if ($receipt === '' || $paidKsh <= 0) {
    error_log("GAME C2B callback: success with no receipt/amount, deposit {$depositId}");
    ack('incomplete success payload');
}

// Credit what M-Pesa says it actually received — that is the real cash. A
// difference from what we asked for is logged, never silently accepted.
$paidCents = (int)round($paidKsh * 100);
if ($paidCents !== (int)$dep['amount_cents']) {
    error_log(sprintf(
        'GAME C2B amount mismatch: deposit %d requested %d, received %d, receipt %s',
        $depositId, (int)$dep['amount_cents'], $paidCents, $receipt
    ));
    Player::event($playerId, 'deposit_amount_mismatch',
        "deposit={$depositId} asked={$dep['amount_cents']} got={$paidCents}");
}

Database::beginTransaction();
try {
    // Claim the row. Loser of a race updates 0 rows and does nothing.
    $claimed = Database::query(
        "UPDATE game_deposits
            SET status = 'success', amount_cents = ?, mpesa_receipt = ?,
                result_code = ?, result_desc = ?, raw_callback = ?, completed_at = NOW()
          WHERE id = ? AND status = 'pending'",
        [$paidCents, $receipt, $resultCode, $resultDesc, $raw, $depositId]
    )->rowCount();

    if ($claimed === 0) {
        Database::rollback();
        ack('already processed');
    }

    Wallet::creditDeposit($playerId, $paidCents, $depositId, $receipt);
    Database::commit();

} catch (PDOException $e) {
    Database::rollback();
    // 1062 on uq_receipt: this receipt is already banked under another row.
    if ((int)($e->errorInfo[1] ?? 0) === 1062) {
        error_log("GAME C2B duplicate receipt {$receipt} on deposit {$depositId}");
        ack('duplicate receipt');
    }
    error_log('GAME C2B callback failed: ' . $e->getMessage());
    ack('deferred');
} catch (Throwable $e) {
    Database::rollback();
    error_log('GAME C2B callback failed: ' . $e->getMessage());
    ack('deferred');
}

Player::event($playerId, 'deposit_success',
    "deposit={$depositId} receipt={$receipt} amount={$paidCents}");
ack('credited');
