<?php
/**
 * M-Pesa B2C result callback — the only place a withdrawal is debited.
 *
 * On success: debit the balance and release the hold (one ledger entry,
 * keyed on the withdrawal id, so a retry cannot debit twice).
 * On failure: release the hold and leave the money spendable.
 *
 * Answers 200 always, so Daraja stops retrying.
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/game.php';
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/Wallet.php';
require_once __DIR__ . '/../../includes/Player.php';
require_once __DIR__ . '/../../includes/GameTill.php';

header('Content-Type: application/json');

function ack(string $note = 'ok'): never {
    echo json_encode(['ResultCode' => 0, 'ResultDesc' => $note]);
    exit;
}

$raw = file_get_contents('php://input');
error_log('GAME B2C result: ' . substr((string)$raw, 0, 2000));

if (!GameTill::callerAllowed()) {
    error_log('GAME B2C result: rejected source ' . ($_SERVER['REMOTE_ADDR'] ?? '?'));
    ack('ignored');
}

$body   = json_decode((string)$raw, true);
$result = $body['Result'] ?? null;
if (!is_array($result)) ack('unrecognised payload');

$conversationId = (string)($result['ConversationID'] ?? '');
$resultCode     = isset($result['ResultCode']) ? (int)$result['ResultCode'] : -1;
$resultDesc     = mb_substr((string)($result['ResultDesc'] ?? ''), 0, 255);
$transactionId  = (string)($result['TransactionID'] ?? '');

if ($conversationId === '') ack('no ConversationID');

$wd = Database::fetchOne(
    "SELECT * FROM game_withdrawals WHERE b2c_conversation_id = ?", [$conversationId]
);
if (!$wd) {
    // Account-balance queries share this ResultURL and have no withdrawal.
    error_log("GAME B2C result: no withdrawal for conversation {$conversationId}");
    ack('unknown withdrawal');
}

$wid    = (int)$wd['id'];
$pid    = (int)$wd['player_id'];
$amount = (int)$wd['amount_cents'];
$fee    = (int)$wd['fee_cents'];

// Terminal already — replay.
if (in_array($wd['status'], ['paid', 'failed', 'rejected'], true)) ack('already processed');

// ── Failure: give the money back to the spendable balance ───────────────
if ($resultCode !== 0) {
    Database::beginTransaction();
    try {
        $claimed = Database::query(
            "UPDATE game_withdrawals
                SET status = 'failed', result_code = ?, result_desc = ?,
                    raw_result = ?, completed_at = NOW()
              WHERE id = ? AND status IN ('processing','approved')",
            [$resultCode, $resultDesc, $raw, $wid]
        )->rowCount();

        if ($claimed === 1) {
            Wallet::unlock($pid, $amount);
        }
        Database::commit();
    } catch (Throwable $e) {
        Database::rollback();
        error_log("GAME B2C failure handling for {$wid}: " . $e->getMessage());
        ack('deferred');
    }
    Player::event($pid, 'withdraw_failed', "withdrawal={$wid} code={$resultCode}");
    ack('released');
}

// ── Success ─────────────────────────────────────────────────────────────
// Prefer the receipt M-Pesa reports; fall back to the transaction id.
$receipt = (string)(GameTill::resultParam($result, 'TransactionReceipt') ?? '');
if ($receipt === '') $receipt = $transactionId;
if ($receipt === '') $receipt = 'B2C' . $wid;

Database::beginTransaction();
try {
    $claimed = Database::query(
        "UPDATE game_withdrawals
            SET status = 'paid', mpesa_receipt = ?, result_code = ?, result_desc = ?,
                raw_result = ?, completed_at = NOW()
          WHERE id = ? AND status IN ('processing','approved')",
        [$receipt, $resultCode, $resultDesc, $raw, $wid]
    )->rowCount();

    if ($claimed === 0) {
        Database::rollback();
        ack('already processed');
    }

    // Debits the balance and releases the hold in one entry.
    Wallet::settleWithdrawal($pid, $amount, $fee, $wid, $receipt);
    Database::commit();

} catch (PDOException $e) {
    Database::rollback();
    if ((int)($e->errorInfo[1] ?? 0) === 1062) {
        error_log("GAME B2C duplicate receipt {$receipt} on withdrawal {$wid}");
        ack('duplicate receipt');
    }
    error_log("GAME B2C settle {$wid} failed: " . $e->getMessage());
    ack('deferred');
} catch (Throwable $e) {
    Database::rollback();
    error_log("GAME B2C settle {$wid} failed: " . $e->getMessage());
    ack('deferred');
}

Player::event($pid, 'withdraw_paid', "withdrawal={$wid} receipt={$receipt} amount={$amount}");
ack('paid');
