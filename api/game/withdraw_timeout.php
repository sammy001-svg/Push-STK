<?php
/**
 * M-Pesa B2C queue timeout.
 *
 * A timeout means Daraja never processed the request, so the cash never
 * left. The hold is released and the withdrawal is marked failed — but
 * only from 'processing', so a result callback that lands first always
 * wins and a paid withdrawal is never reopened.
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
error_log('GAME B2C timeout: ' . substr((string)$raw, 0, 2000));

if (!GameTill::callerAllowed()) ack('ignored');

$body = json_decode((string)$raw, true);
$conversationId = (string)(
    $body['Result']['ConversationID']
    ?? $body['ConversationID']
    ?? ''
);
if ($conversationId === '') ack('no ConversationID');

$wd = Database::fetchOne(
    "SELECT id, player_id, amount_cents, status FROM game_withdrawals
      WHERE b2c_conversation_id = ?",
    [$conversationId]
);
if (!$wd) ack('unknown withdrawal');

$wid = (int)$wd['id'];
$pid = (int)$wd['player_id'];
$amt = (int)$wd['amount_cents'];

if ($wd['status'] !== 'processing') ack('not in flight');

Database::beginTransaction();
try {
    $claimed = Database::query(
        "UPDATE game_withdrawals
            SET status = 'failed',
                result_desc = 'M-Pesa queue timed out; nothing was sent.',
                raw_result = ?, completed_at = NOW()
          WHERE id = ? AND status = 'processing'",
        [$raw, $wid]
    )->rowCount();

    if ($claimed === 1) {
        Wallet::unlock($pid, $amt);
    }
    Database::commit();
} catch (Throwable $e) {
    Database::rollback();
    error_log("GAME B2C timeout handling {$wid}: " . $e->getMessage());
    ack('deferred');
}

Player::event($pid, 'withdraw_timeout', "withdrawal={$wid}");
ack('released');
