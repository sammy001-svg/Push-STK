<?php
/**
 * Player administration: identity checks, suspension, and a read-only
 * view of one player's ledger.
 *
 * KYC here is manual on purpose — a small operator checks an ID against
 * the M-Pesa registered name and records who did it. Swap setKyc() for a
 * provider call when you have one; the gate and the audit trail stay.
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
    $action = $_POST['action']    ?? '';
    $pid    = (int)($_POST['player_id'] ?? 0);

    try {
        $res = match ($action) {
            'kyc'    => GameAdmin::setKyc($pid, (string)($_POST['kyc_status'] ?? ''),
                                          (string)($_POST['kyc_reference'] ?? ''), Auth::userId()),
            'status' => GameAdmin::setPlayerStatus($pid, (string)($_POST['player_status'] ?? ''),
                                                   Auth::userId(), (string)($_POST['note'] ?? '')),
            'reconcile' => GameAdmin::reconcilePlayer($pid, Auth::userId()),
            // Moving money by hand is the one action an ordinary admin
            // cannot do; it is checked here as well as in the markup.
            'adjust' => Auth::hasRole('super_admin')
                ? GameAdmin::adjustBalance(
                      $pid,
                      (int)round((float)($_POST['amount'] ?? 0) * 100)
                          * (($_POST['direction'] ?? 'credit') === 'debit' ? -1 : 1),
                      (string)($_POST['reason'] ?? ''), Auth::userId())
                : ['success' => false, 'message' => 'Only a super admin can move a balance by hand.'],
            default  => ['success' => false, 'message' => 'Unknown action.'],
        };
        flash($res['success'] ? 'success' : 'error', $res['message']);
    } catch (Throwable $e) {
        error_log('player admin action failed: ' . $e->getMessage());
        flash('error', 'That did not complete. Nothing was changed.');
    }
    redirect(APP_URL . '/gameops/players.php' . ($pid ? '?id=' . $pid : ''));
}

// Read the key once: testing $_GET['q'] and then casting $_GET['q']
// warns on every request that omits it.
$qRaw = $_GET['q'] ?? '';
$q    = trim(is_scalar($qRaw) ? (string)$qRaw : '');
$view = (int)($_GET['id'] ?? 0);

// ── One player in detail ────────────────────────────────────────────────
$player = null; $statement = []; $rounds = [];
$cashCents = $heldCents = $ledgerCents = 0;
if ($view > 0) {
    $player = Database::fetchOne("SELECT * FROM game_players WHERE id = ?", [$view]);
    if ($player) {
        // The ledger is the record; the wallet row is a cache of it. Showing
        // both side by side is the point — if they differ, say so loudly.
        $cashCents   = Wallet::balance($view);
        $heldCents   = Wallet::locked($view);
        $ledgerCents = Wallet::ledgerBalance($view);
        $statement = Wallet::statement($view, 30);
        $rounds    = Database::fetchAll(
            "SELECT id, tier_id, stake_cents, prize_cents, hits, won, status, settled_at
               FROM game_rounds WHERE player_id = ? ORDER BY id DESC LIMIT 15", [$view]
        );
    }
}

// ── List ────────────────────────────────────────────────────────────────
$where = ['1=1']; $params = [];
if ($q !== '') {
    $where[] = '(p.msisdn LIKE ? OR p.display_name LIKE ? OR p.kyc_reference LIKE ?)';
    $like = "%{$q}%";
    $params = [$like, $like, $like];
}
$whereStr = implode(' AND ', $where);
$players = Database::fetchAll("
    SELECT p.*, w.balance_cents, w.locked_cents,
           (SELECT COUNT(*) FROM game_rounds r WHERE r.player_id = p.id AND r.status='settled') AS plays
      FROM game_players p
      LEFT JOIN game_wallets w ON w.player_id = p.id
     WHERE {$whereStr}
     ORDER BY p.id DESC LIMIT 100
", $params);

$pageTitle    = 'Game Players';
$pageSubtitle = 'Game &rsaquo; Players';
require __DIR__ . '/../templates/header.php';

$ksh = fn(?int $c) => number_format((int)$c / 100, 2);
?>

<div class="page-header">
  <div style="display:flex;align-items:flex-start;justify-content:space-between;flex-wrap:wrap;gap:12px">
    <div>
      <h1><i class="fas fa-user-shield" style="color:var(--secondary);margin-right:8px"></i>Game Players</h1>
      <p><?= number_format(count($players)) ?> shown &mdash; separate from campaign customers</p>
    </div>
    <a href="<?= APP_URL ?>/gameops/index.php" class="btn btn-light"><i class="fas fa-arrow-left"></i> Game ops</a>
  </div>
</div>

<?php if ($view > 0 && !$player): ?>
  <div class="alert alert-danger"><i class="fas fa-circle-exclamation"></i><span>No player with that id.</span></div>
<?php endif; ?>

<?php if ($player): ?>
  <!-- ─── Detail ──────────────────────────────────────────── -->
  <div class="card mb-3">
    <div class="card-header">
      <div class="card-title">
        <i class="fas fa-id-card"></i>
        <?= e((string)($player['display_name'] ?: 'Player #' . $player['id'])) ?>
        <span style="font-family:monospace;font-weight:400;color:var(--text-muted);margin-left:8px">
          <?= e((string)$player['msisdn']) ?>
        </span>
      </div>
      <a href="<?= APP_URL ?>/gameops/players.php" class="btn btn-light btn-sm">Close</a>
    </div>
    <div class="card-body" style="padding:20px 22px">
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:16px;margin-bottom:20px">
        <div>
          <div style="font-size:11px;text-transform:uppercase;letter-spacing:.07em;color:var(--text-muted)">Balance</div>
          <div style="font-family:monospace;font-size:18px;font-weight:700"><?= $ksh($cashCents) ?></div>
        </div>
        <div>
          <div style="font-size:11px;text-transform:uppercase;letter-spacing:.07em;color:var(--text-muted)">Held</div>
          <div style="font-family:monospace;font-size:18px;font-weight:700"><?= $ksh($heldCents) ?></div>
        </div>
        <div>
          <div style="font-size:11px;text-transform:uppercase;letter-spacing:.07em;color:var(--text-muted)">Ledger says</div>
          <div style="font-family:monospace;font-size:18px;font-weight:700;color:<?= $ledgerCents === $cashCents ? 'var(--success)' : 'var(--danger)' ?>">
            <?= $ksh($ledgerCents) ?>
          </div>
        </div>
        <div>
          <div style="font-size:11px;text-transform:uppercase;letter-spacing:.07em;color:var(--text-muted)">Born / age check</div>
          <div style="font-size:13px">
            <?= e((string)($player['date_of_birth'] ?: '—')) ?><br/>
            <span style="color:var(--text-muted);font-size:11px">
              <?= $player['age_verified_at'] ? 'declared ' . date('d M Y', strtotime((string)$player['age_verified_at'])) : 'not recorded' ?>
            </span>
          </div>
        </div>
      </div>

      <?php if ($ledgerCents !== $cashCents): ?>
        <form method="POST" action="" class="alert alert-danger" style="margin-bottom:18px;align-items:center">
          <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>"/>
          <input type="hidden" name="action" value="reconcile"/>
          <input type="hidden" name="player_id" value="<?= (int)$player['id'] ?>"/>
          <i class="fas fa-circle-exclamation"></i>
          <span style="flex:1">The cached balance disagrees with the ledger by
            <strong><?= $ksh($ledgerCents - $cashCents) ?></strong>. The ledger is right.
            Rebuilding the cache is safe and posts no entries.</span>
          <button type="submit" class="btn btn-danger btn-sm"><i class="fas fa-rotate"></i> Rebuild cache</button>
        </form>
      <?php endif; ?>

      <?php if (!empty($player['self_excluded_until']) && strtotime((string)$player['self_excluded_until']) > time()): ?>
        <div class="alert alert-warning" style="margin-bottom:18px">
          <i class="fas fa-hand"></i>
          <span>Self-excluded until <?= e((string)$player['self_excluded_until']) ?>.
            This cannot be lifted early, including by staff. They may still withdraw.</span>
        </div>
      <?php endif; ?>

      <?php if (Auth::hasRole('super_admin')): ?>
        <!-- Manual adjustment. Deliberately plain and a little stern: it
             is the only control here that invents money. -->
        <form method="POST" action="" style="border:1px solid var(--border);border-radius:8px;padding:14px;margin-bottom:18px">
          <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>"/>
          <input type="hidden" name="action" value="adjust"/>
          <input type="hidden" name="player_id" value="<?= (int)$player['id'] ?>"/>
          <div style="font-weight:600;font-size:13px;margin-bottom:4px">
            <i class="fas fa-scale-unbalanced" style="color:var(--warning)"></i>
            Adjust balance by hand
          </div>
          <p style="font-size:11.5px;color:var(--text-muted);margin:0 0 12px;line-height:1.5">
            For corrections, goodwill, and funding an account before the M-Pesa till is live.
            A credit is the house promising its own money &mdash; it does not add cash to the till,
            so headroom on the dashboard drops by the same amount. Capped at
            <?= number_format(GameAdmin::MAX_ADJUSTMENT_CENTS / 100) ?> per entry, and logged
            against your name.
          </p>
          <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end">
            <div class="form-group" style="margin:0;flex:0 0 130px">
              <label class="form-label" style="font-size:11px">Direction</label>
              <select name="direction" class="form-select">
                <option value="credit">Add to balance</option>
                <option value="debit">Take back</option>
              </select>
            </div>
            <div class="form-group" style="margin:0;flex:0 0 130px">
              <label class="form-label" style="font-size:11px">Amount (KSh)</label>
              <input type="number" name="amount" class="form-control" min="1" step="1"
                     max="<?= (int)(GameAdmin::MAX_ADJUSTMENT_CENTS / 100) ?>" required/>
            </div>
            <div class="form-group" style="margin:0;flex:1 1 200px">
              <label class="form-label" style="font-size:11px">Reason (required)</label>
              <input type="text" name="reason" class="form-control" maxlength="200" required
                     placeholder="e.g. funding test account before till is live"/>
            </div>
            <button type="submit" class="btn btn-warning"
                    onclick="return confirm('Change this balance by hand?

This is recorded against your account and cannot be undone except by another adjustment.')">
              <i class="fas fa-check"></i> Post it
            </button>
          </div>
        </form>
      <?php endif; ?>

      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:16px">
        <!-- KYC -->
        <form method="POST" action="">
          <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>"/>
          <input type="hidden" name="action" value="kyc"/>
          <input type="hidden" name="player_id" value="<?= (int)$player['id'] ?>"/>
          <div class="form-group">
            <label class="form-label">Identity check
              <span class="badge <?= $player['kyc_status'] === 'verified' ? 'badge-success' : 'badge-secondary' ?>">
                <?= e((string)$player['kyc_status']) ?>
              </span>
            </label>
            <select name="kyc_status" class="form-select" style="margin-bottom:8px">
              <?php foreach (['none', 'pending', 'verified', 'rejected'] as $s): ?>
                <option value="<?= $s ?>" <?= $player['kyc_status'] === $s ? 'selected' : '' ?>><?= ucfirst($s) ?></option>
              <?php endforeach; ?>
            </select>
            <input type="text" name="kyc_reference" class="form-control" maxlength="80"
                   value="<?= e((string)($player['kyc_reference'] ?? '')) ?>"
                   placeholder="National ID number you checked"/>
            <div style="font-size:11.5px;color:var(--text-muted);margin-top:6px">
              Required to mark verified. Withdrawals are blocked until this is verified.
            </div>
          </div>
          <button type="submit" class="btn btn-secondary btn-sm"><i class="fas fa-check"></i> Save check</button>
        </form>

        <!-- Status -->
        <form method="POST" action="">
          <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>"/>
          <input type="hidden" name="action" value="status"/>
          <input type="hidden" name="player_id" value="<?= (int)$player['id'] ?>"/>
          <div class="form-group">
            <label class="form-label">Account status
              <span class="badge <?= $player['status'] === 'active' ? 'badge-success' : 'badge-danger' ?>">
                <?= e((string)$player['status']) ?>
              </span>
            </label>
            <select name="player_status" class="form-select" style="margin-bottom:8px">
              <?php foreach (['active', 'suspended', 'closed'] as $s): ?>
                <option value="<?= $s ?>" <?= $player['status'] === $s ? 'selected' : '' ?>><?= ucfirst($s) ?></option>
              <?php endforeach; ?>
            </select>
            <input type="text" name="note" class="form-control" maxlength="200" placeholder="Reason (goes to the audit log)"/>
            <div style="font-size:11.5px;color:var(--text-muted);margin-top:6px">
              Suspending blocks play but never touches the balance &mdash; their money stays theirs.
            </div>
          </div>
          <button type="submit" class="btn btn-outline-primary btn-sm"><i class="fas fa-user-lock"></i> Save status</button>
        </form>
      </div>
    </div>
  </div>

  <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px;margin-bottom:22px">
    <div class="card">
      <div class="card-header"><div class="card-title"><i class="fas fa-receipt"></i> Ledger</div></div>
      <div class="table-wrapper">
        <table class="table">
          <thead><tr><th>Type</th><th style="text-align:right">Amount</th><th>When</th></tr></thead>
          <tbody>
          <?php if (!$statement): ?>
            <tr><td colspan="3" style="color:var(--text-muted)">No movements.</td></tr>
          <?php else: foreach ($statement as $s): $c = (int)$s['amount_cents']; ?>
            <tr>
              <td style="font-size:12px"><?= e((string)$s['ref_type']) ?></td>
              <td style="text-align:right;font-family:monospace;color:<?= $c > 0 ? 'var(--success)' : 'inherit' ?>">
                <?= ($c > 0 ? '+' : '') . number_format($c / 100, 2) ?>
              </td>
              <td style="font-size:11.5px;color:var(--text-muted)"><?= e((string)$s['created_at']) ?></td>
            </tr>
          <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <div class="card">
      <div class="card-header"><div class="card-title"><i class="fas fa-dice-five"></i> Recent rounds</div></div>
      <div class="table-wrapper">
        <table class="table">
          <thead><tr><th>#</th><th>Tier</th><th style="text-align:right">Stake</th><th>Hits</th><th>Result</th></tr></thead>
          <tbody>
          <?php if (!$rounds): ?>
            <tr><td colspan="5" style="color:var(--text-muted)">No rounds.</td></tr>
          <?php else: foreach ($rounds as $r): ?>
            <tr>
              <td style="font-family:monospace;font-size:12px">
                <a href="<?= APP_URL ?>/api/game/round.php?action=verify&amp;round_id=<?= (int)$r['id'] ?>"
                   target="_blank" rel="noopener" title="Open the fairness proof"><?= (int)$r['id'] ?></a>
              </td>
              <td style="font-size:12px"><?= (int)$r['tier_id'] ?></td>
              <td style="text-align:right;font-family:monospace;font-size:12px"><?= $ksh((int)$r['stake_cents']) ?></td>
              <td style="font-size:12px"><?= $r['hits'] === null ? '—' : (int)$r['hits'] ?></td>
              <td>
                <?php if ($r['status'] !== 'settled'): ?>
                  <span class="badge badge-secondary"><?= e((string)$r['status']) ?></span>
                <?php elseif ($r['won']): ?>
                  <span class="badge badge-success">Won <?= $ksh((int)$r['prize_cents']) ?></span>
                <?php else: ?>
                  <span class="badge badge-secondary">No win</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
<?php endif; ?>

<!-- ─── List ──────────────────────────────────────────────── -->
<div class="card">
  <div class="card-header">
    <div class="card-title"><i class="fas fa-list"></i> All players</div>
    <form method="GET" action="" style="display:flex;gap:8px">
      <input type="text" name="q" class="form-control form-control-sm" style="max-width:200px"
             placeholder="Phone, name or ID" value="<?= e($q) ?>"/>
      <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-search"></i></button>
    </form>
  </div>
  <div class="table-wrapper">
    <table class="table">
      <thead>
        <tr><th>#</th><th>Phone</th><th>Name</th><th style="text-align:right">Balance</th>
            <th>Plays</th><th>KYC</th><th>Status</th><th></th></tr>
      </thead>
      <tbody>
      <?php if (!$players): ?>
        <tr><td colspan="8" style="color:var(--text-muted)">No players<?= $q !== '' ? ' match that search' : ' yet' ?>.</td></tr>
      <?php else: foreach ($players as $p): ?>
        <tr>
          <td style="font-family:monospace;font-size:12px"><?= (int)$p['id'] ?></td>
          <td style="font-family:monospace;font-size:12px"><?= e((string)$p['msisdn']) ?></td>
          <td style="font-size:13px"><?= e((string)($p['display_name'] ?: '—')) ?></td>
          <td style="text-align:right;font-family:monospace"><?= $ksh((int)($p['balance_cents'] ?? 0)) ?></td>
          <td style="font-size:12px;color:var(--text-muted)"><?= number_format((int)$p['plays']) ?></td>
          <td>
            <span class="badge <?= $p['kyc_status'] === 'verified' ? 'badge-success' : 'badge-secondary' ?>"
                  style="font-size:10px"><?= e((string)$p['kyc_status']) ?></span>
          </td>
          <td>
            <?php if (!empty($p['self_excluded_until']) && strtotime((string)$p['self_excluded_until']) > time()): ?>
              <span class="badge badge-warning" style="font-size:10px">Excluded</span>
            <?php else: ?>
              <span class="badge <?= $p['status'] === 'active' ? 'badge-success' : 'badge-danger' ?>"
                    style="font-size:10px"><?= e((string)$p['status']) ?></span>
            <?php endif; ?>
          </td>
          <td>
            <a href="?id=<?= (int)$p['id'] ?>" class="btn btn-outline-primary btn-sm btn-icon" title="Open">
              <i class="fas fa-chevron-right"></i>
            </a>
          </td>
        </tr>
      <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php require __DIR__ . '/../templates/footer.php'; ?>
