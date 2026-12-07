<?php
/**
 * Withdrawal review queue.
 *
 * Withdrawals at or above GAME_WITHDRAWAL_REVIEW_CENTS land here with the
 * player's funds already held. Until somebody acts, that money is frozen —
 * so this page is on the critical path for a player getting paid.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/game.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/GameAdmin.php';

Auth::start();
Auth::requireRole('super_admin', 'admin');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = $_POST['action'] ?? '';
    $wid    = (int)($_POST['withdrawal_id'] ?? 0);
    $note   = trim((string)($_POST['note'] ?? ''));

    if ($wid > 0 && in_array($action, ['approve', 'reject'], true)) {
        try {
            $res = $action === 'approve'
                 ? GameAdmin::approveWithdrawal($wid, Auth::userId(), $note)
                 : GameAdmin::rejectWithdrawal($wid, Auth::userId(), $note);
            flash($res['success'] ? 'success' : 'error', $res['message']);
        } catch (Throwable $e) {
            error_log('withdrawal review failed: ' . $e->getMessage());
            flash('error', 'That did not complete. Nothing was sent — check the row and try again.');
        }
    }
    redirect(APP_URL . '/gameops/withdrawals.php');
}

$queue  = GameAdmin::reviewQueue();
$recent = GameAdmin::recentWithdrawals(30);
$stuck  = GameAdmin::stuckWithdrawals();

$pageTitle    = 'Withdrawals';
$pageSubtitle = 'Game &rsaquo; Withdrawals';
require __DIR__ . '/../templates/header.php';

$ksh = fn(int $c) => number_format($c / 100, 2);
?>

<div class="page-header">
  <div style="display:flex;align-items:flex-start;justify-content:space-between;flex-wrap:wrap;gap:12px">
    <div>
      <h1><i class="fas fa-money-bill-transfer" style="color:var(--secondary);margin-right:8px"></i>Withdrawals</h1>
      <p><?= count($queue) ?> awaiting review &mdash; the player's money is frozen until you act</p>
    </div>
    <a href="<?= APP_URL ?>/gameops/index.php" class="btn btn-light"><i class="fas fa-arrow-left"></i> Game ops</a>
  </div>
</div>

<?php if (!game_till_configured()): ?>
  <div class="alert alert-warning">
    <i class="fas fa-triangle-exclamation"></i>
    <span>The game till is not configured, so Approve cannot send anything. You can still decline,
      which releases the hold.</span>
  </div>
<?php endif; ?>

<?php foreach ($stuck as $w): ?>
  <div class="alert alert-danger">
    <i class="fas fa-circle-exclamation"></i>
    <span><strong>Withdrawal #<?= (int)$w['id'] ?></strong> (<?= $ksh((int)$w['amount_cents']) ?>
      to <?= e((string)$w['msisdn']) ?>) was approved but M-Pesa never answered.
      <strong>Check the till statement before doing anything else</strong> &mdash; it may already have
      been paid, and sending again would pay twice.</span>
  </div>
<?php endforeach; ?>

<!-- ─── Review queue ──────────────────────────────────────── -->
<div class="card mb-3">
  <div class="card-header">
    <div class="card-title"><i class="fas fa-hourglass-half"></i> Awaiting review</div>
    <div style="font-size:13px;color:var(--text-muted)">
      Threshold: <?= $ksh(GAME_WITHDRAWAL_REVIEW_CENTS) ?> and above
    </div>
  </div>

  <?php if (!$queue): ?>
    <div class="empty-state">
      <div class="empty-icon"><i class="fas fa-check-circle"></i></div>
      <h3>Nothing waiting</h3>
      <p>Large withdrawals will appear here for a second pair of eyes.</p>
    </div>
  <?php else: ?>
    <div class="card-body" style="padding:0">
      <?php foreach ($queue as $w):
        $dep   = (int)$w['deposited_cents'];
        $won   = (int)$w['won_cents'];
        $amt   = (int)$w['amount_cents'];
        // A player withdrawing far more than they deposited has won — fine,
        // but worth seeing next to the decision.
        $ratio = $dep > 0 ? $amt / $dep : null;
      ?>
        <div style="border-bottom:1px solid var(--border);padding:18px 22px">
          <div style="display:flex;flex-wrap:wrap;gap:16px;align-items:flex-start">
            <div style="flex:1;min-width:220px">
              <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:8px">
                <span style="font-family:monospace;font-size:20px;font-weight:700"><?= $ksh($amt) ?></span>
                <span class="badge badge-warning">#<?= (int)$w['id'] ?></span>
                <?php if ($w['kyc_status'] === 'verified'): ?>
                  <span class="badge badge-success">ID verified</span>
                <?php else: ?>
                  <span class="badge badge-danger">KYC <?= e((string)$w['kyc_status']) ?></span>
                <?php endif; ?>
              </div>
              <div style="font-size:13px;color:var(--text-muted);line-height:1.8">
                <?= e((string)($w['display_name'] ?: 'No name')) ?> &middot;
                <span style="font-family:monospace"><?= e((string)$w['msisdn']) ?></span><br/>
                Joined <?= date('d M Y', strtotime((string)$w['joined_at'])) ?> &middot;
                deposited <?= $ksh($dep) ?> &middot; won <?= $ksh($won) ?><br/>
                Balance <?= $ksh((int)$w['balance_cents']) ?>
                (<?= $ksh((int)$w['locked_cents']) ?> held) &middot;
                requested <?= timeAgo((string)$w['created_at']) ?>
                <?php if ($ratio !== null && $ratio > 5): ?>
                  <br/><span style="color:var(--warning)">
                    <i class="fas fa-circle-info"></i>
                    Withdrawing <?= number_format($ratio, 1) ?>&times; what they deposited
                  </span>
                <?php endif; ?>
                <?php if ($w['kyc_status'] !== 'verified'): ?>
                  <br/><span style="color:var(--danger)">
                    <i class="fas fa-triangle-exclamation"></i>
                    Identity not verified &mdash; verify on the
                    <a href="<?= APP_URL ?>/gameops/players.php?q=<?= urlencode((string)$w['msisdn']) ?>">player page</a>
                    before paying out
                  </span>
                <?php endif; ?>
              </div>
            </div>

            <form method="POST" action="" style="min-width:260px;flex:1">
              <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>"/>
              <input type="hidden" name="withdrawal_id" value="<?= (int)$w['id'] ?>"/>
              <div class="form-group" style="margin-bottom:10px">
                <label class="form-label" style="font-size:11px">Note (required to decline)</label>
                <input type="text" name="note" class="form-control" maxlength="255"
                       placeholder="What you checked, or why not"/>
              </div>
              <div style="display:flex;gap:8px">
                <!-- Each button carries its own action, so no JS is involved
                     in deciding which one was pressed. -->
                <button type="submit" name="action" value="approve"
                        class="btn btn-success btn-sm" style="flex:1"
                        <?= game_till_configured() ? '' : 'disabled' ?>
                        onclick="return confirm('Send <?= $ksh($amt) ?> to <?= e((string)$w['msisdn']) ?>?\n\nThis moves real money and cannot be recalled.')">
                  <i class="fas fa-paper-plane"></i> Approve &amp; send
                </button>
                <button type="submit" name="action" value="reject"
                        class="btn btn-danger btn-sm" style="flex:1">
                  <i class="fas fa-ban"></i> Decline
                </button>
              </div>
            </form>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>

<!-- ─── History ───────────────────────────────────────────── -->
<div class="card">
  <div class="card-header"><div class="card-title"><i class="fas fa-clock-rotate-left"></i> Recent withdrawals</div></div>
  <div class="table-wrapper">
    <table class="table">
      <thead>
        <tr><th>#</th><th>Player</th><th style="text-align:right">Amount</th><th>Status</th>
            <th>Receipt</th><th>Reviewed by</th><th>When</th></tr>
      </thead>
      <tbody>
      <?php if (!$recent): ?>
        <tr><td colspan="7" style="color:var(--text-muted)">No withdrawals yet.</td></tr>
      <?php else: foreach ($recent as $r):
        $badge = match ($r['status']) {
            'paid'       => 'badge-success',
            'failed', 'rejected' => 'badge-danger',
            'processing', 'approved' => 'badge-info',
            'review'     => 'badge-warning',
            default      => 'badge-secondary',
        }; ?>
        <tr>
          <td style="font-family:monospace;font-size:12px"><?= (int)$r['id'] ?></td>
          <td style="font-family:monospace;font-size:12px"><?= e((string)$r['msisdn']) ?></td>
          <td style="text-align:right;font-family:monospace"><?= $ksh((int)$r['amount_cents']) ?></td>
          <td><span class="badge <?= $badge ?>"><?= e(ucfirst((string)$r['status'])) ?></span></td>
          <td style="font-family:monospace;font-size:11px;color:var(--text-muted)">
            <?= e((string)($r['mpesa_receipt'] ?: '—')) ?>
          </td>
          <td style="font-size:12px;color:var(--text-muted)"><?= e((string)($r['reviewer'] ?: '—')) ?></td>
          <td style="font-size:12px;color:var(--text-muted)"><?= timeAgo((string)$r['created_at']) ?></td>
        </tr>
      <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php require __DIR__ . '/../templates/footer.php'; ?>
