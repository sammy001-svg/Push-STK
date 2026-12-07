<?php
/**
 * Game operations dashboard.
 *
 * Staff-facing, under the existing admin shell. Separate from /game/,
 * which is the player page: different auth, different session.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/game.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/GameAdmin.php';

Auth::start();
Auth::requireRole('super_admin', 'admin');

$ov     = GameAdmin::overview();
$sol    = GameAdmin::solvency();
$alarms = GameAdmin::alarms();
$daily  = Database::fetchAll("SELECT * FROM v_game_daily_position ORDER BY day DESC LIMIT 14");
$trial  = Database::fetchAll("SELECT * FROM v_game_trial_balance ORDER BY account");

$pageTitle    = 'Game Operations';
$pageSubtitle = 'Manage &rsaquo; ' . e(GAME_NAME);
require __DIR__ . '/../templates/header.php';

$ksh = fn(int $c) => 'KSh ' . number_format($c / 100, 2);
?>

<div class="page-header">
  <div style="display:flex;align-items:flex-start;justify-content:space-between;flex-wrap:wrap;gap:12px">
    <div>
      <h1><i class="fas fa-dice" style="color:var(--secondary);margin-right:8px"></i><?= e(GAME_NAME) ?></h1>
      <p>
        <?= number_format($ov['params']['odds_one_in']) ?>-to-1 odds &middot;
        <?= number_format($ov['params']['rtp'] * 100, 2) ?>% designed RTP &middot;
        zone &plusmn;<?= (int)$ov['params']['tolerance'] ?>
        <?php if (GAME_LICENCE_NO !== ''): ?>&middot; <?= e(GAME_LICENCE_NO) ?><?php endif; ?>
      </p>
    </div>
    <div style="display:flex;gap:10px;flex-wrap:wrap">
      <a href="<?= APP_URL ?>/gameops/withdrawals.php" class="btn btn-outline-primary">
        <i class="fas fa-money-bill-transfer"></i> Withdrawals
        <?php if ($ov['reviews_waiting'] > 0): ?>
          <span class="badge badge-warning" style="margin-left:6px"><?= $ov['reviews_waiting'] ?></span>
        <?php endif; ?>
      </a>
      <a href="<?= APP_URL ?>/gameops/players.php" class="btn btn-outline-primary">
        <i class="fas fa-user-shield"></i> Players
        <?php if ($ov['kyc_pending'] > 0): ?>
          <span class="badge badge-secondary" style="margin-left:6px"><?= $ov['kyc_pending'] ?></span>
        <?php endif; ?>
      </a>
    </div>
  </div>
</div>

<?php if (!game_till_configured()): ?>
  <div class="alert alert-warning">
    <i class="fas fa-triangle-exclamation"></i>
    <span>The game till has no Daraja credentials, so deposits and withdrawals are both off.
      Set <code>GAME_TILL_*</code> in <code>config/env.php</code>.</span>
  </div>
<?php endif; ?>

<?php foreach ($alarms as $a): ?>
  <div class="alert alert-<?= $a['level'] === 'critical' ? 'danger' : 'warning' ?>">
    <i class="fas fa-<?= $a['level'] === 'critical' ? 'circle-exclamation' : 'triangle-exclamation' ?>"></i>
    <span><?= e($a['text']) ?></span>
  </div>
<?php endforeach; ?>

<!-- ─── Solvency: the number that matters ─────────────────── -->
<div class="card mb-3">
  <div class="card-header">
    <div class="card-title"><i class="fas fa-scale-balanced"></i> Can we pay everyone today?</div>
    <?php if ($sol['solvent']): ?>
      <span class="badge badge-success">Covered</span>
    <?php else: ?>
      <span class="badge badge-danger">Short</span>
    <?php endif; ?>
  </div>
  <div class="card-body" style="padding:20px 22px">
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:18px">
      <div>
        <div style="font-size:11px;letter-spacing:.07em;text-transform:uppercase;color:var(--text-muted)">Cash at till</div>
        <div style="font-family:monospace;font-size:20px;font-weight:700"><?= $ksh($sol['cash_held_cents']) ?></div>
      </div>
      <div>
        <div style="font-size:11px;letter-spacing:.07em;text-transform:uppercase;color:var(--text-muted)">Owed to players</div>
        <div style="font-family:monospace;font-size:20px;font-weight:700"><?= $ksh($sol['owed_players_cents']) ?></div>
      </div>
      <div>
        <div style="font-size:11px;letter-spacing:.07em;text-transform:uppercase;color:var(--text-muted)">Tax withheld</div>
        <div style="font-family:monospace;font-size:20px;font-weight:700"><?= $ksh($sol['owed_tax_cents']) ?></div>
      </div>
      <div>
        <div style="font-size:11px;letter-spacing:.07em;text-transform:uppercase;color:var(--text-muted)">Headroom</div>
        <div style="font-family:monospace;font-size:20px;font-weight:700;color:<?= $sol['solvent'] ? 'var(--success)' : 'var(--danger)' ?>">
          <?= $ksh($sol['headroom_cents']) ?>
        </div>
      </div>
    </div>
    <p style="font-size:12.5px;color:var(--text-muted);margin:16px 0 0;line-height:1.6">
      Headroom is cash at the till less what is owed to players and KRA. It is the house's own
      money. Withheld tax is not yours to spend &mdash; it is counted as a liability here on purpose.
      <?= $ksh($sol['locked_cents']) ?> of player balances is currently held against
      withdrawals in flight.
    </p>
  </div>
</div>

<!-- ─── Counters ──────────────────────────────────────────── -->
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:14px;margin-bottom:22px">
  <?php
  $actual = $ov['actual_rtp'];
  $tiles = [
      ['Plays settled',    number_format($ov['plays']),            'fa-dice-five',   ''],
      ['Staked',           $ksh($ov['staked_cents']),              'fa-coins',       ''],
      ['Prizes paid',      $ksh($ov['prizes_cents']) . ' (' . number_format($ov['wins']) . ')', 'fa-trophy', ''],
      ['RTP to date',      $actual === null ? '—' : number_format($actual * 100, 2) . '%',
                           'fa-chart-line',
                           $actual === null ? '' : ($actual > $ov['designed_rtp'] * 1.5 ? 'danger' : '')],
      ['Today',            number_format($ov['today_plays']) . ' plays · ' . $ksh($ov['today_staked']), 'fa-calendar-day', ''],
      ['Players',          number_format($ov['players_active']) . ' of ' . number_format($ov['players']), 'fa-users', ''],
      ['Awaiting review',  number_format($ov['reviews_waiting']),  'fa-hourglass-half',
                           $ov['reviews_waiting'] > 0 ? 'warning' : ''],
      ['Self-excluded',    number_format($ov['self_excluded']),    'fa-hand',        ''],
  ];
  foreach ($tiles as [$label, $value, $icon, $tone]): ?>
    <div class="card" style="margin:0">
      <div class="card-body" style="padding:16px 18px">
        <div style="display:flex;align-items:center;gap:8px;margin-bottom:6px">
          <i class="fas <?= $icon ?>" style="color:var(--text-muted);font-size:12px"></i>
          <span style="font-size:11px;letter-spacing:.07em;text-transform:uppercase;color:var(--text-muted)"><?= e($label) ?></span>
        </div>
        <div style="font-family:monospace;font-size:17px;font-weight:700;<?= $tone === 'danger' ? 'color:var(--danger)' : ($tone === 'warning' ? 'color:var(--warning)' : '') ?>">
          <?= e($value) ?>
        </div>
      </div>
    </div>
  <?php endforeach; ?>
</div>

<?php if ($ov['plays'] > 0 && $ov['plays'] < 20000): ?>
  <div class="alert alert-info">
    <i class="fas fa-circle-info"></i>
    <span>RTP to date is not meaningful yet. At 1 in <?= number_format($ov['params']['odds_one_in']) ?>,
      a single win swings it hard until you are past roughly 20,000 plays. Judge the
      designed <?= number_format($ov['designed_rtp'] * 100, 2) ?>% against volume, not against
      the first few hundred rounds.</span>
  </div>
<?php endif; ?>

<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px">

  <!-- ─── Trial balance ─────────────────────────────────── -->
  <div class="card">
    <div class="card-header"><div class="card-title"><i class="fas fa-book"></i> Trial balance</div></div>
    <div class="table-wrapper">
      <table class="table">
        <thead><tr><th>Account</th><th style="text-align:right">Balance</th><th>Reads as</th></tr></thead>
        <tbody>
        <?php if (!$trial): ?>
          <tr><td colspan="3" style="color:var(--text-muted)">No ledger entries yet.</td></tr>
        <?php else: $sum = 0; foreach ($trial as $t): $sum += (int)$t['balance_cents']; ?>
          <tr>
            <td style="font-family:monospace;font-size:12px"><?= e($t['account']) ?></td>
            <td style="text-align:right;font-family:monospace"><?= number_format((int)$t['balance_cents'] / 100, 2) ?></td>
            <td style="font-size:12px;color:var(--text-muted)"><?= e((string)$t['reads_as']) ?></td>
          </tr>
        <?php endforeach; ?>
          <tr style="border-top:2px solid var(--border);font-weight:700">
            <td>Total</td>
            <td style="text-align:right;font-family:monospace;color:<?= $sum === 0 ? 'var(--success)' : 'var(--danger)' ?>">
              <?= number_format($sum / 100, 2) ?>
            </td>
            <td style="font-size:12px;color:var(--text-muted)"><?= $sum === 0 ? 'balances' : 'DOES NOT BALANCE' ?></td>
          </tr>
        <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>

  <!-- ─── Daily position ────────────────────────────────── -->
  <div class="card">
    <div class="card-header"><div class="card-title"><i class="fas fa-calendar-days"></i> Last 14 days</div></div>
    <div class="table-wrapper">
      <table class="table">
        <thead><tr><th>Day</th><th style="text-align:right">Staked</th><th style="text-align:right">Prizes</th><th style="text-align:right">GGR</th></tr></thead>
        <tbody>
        <?php if (!$daily): ?>
          <tr><td colspan="4" style="color:var(--text-muted)">No activity yet.</td></tr>
        <?php else: foreach ($daily as $d):
          $st = (int)$d['stakes_cents']; $ex = (int)$d['excise_cents'];
          $pz = (int)$d['prizes_cents']; $ggr = $st - $pz; ?>
          <tr>
            <td style="font-size:12px"><?= e((string)$d['day']) ?></td>
            <td style="text-align:right;font-family:monospace;font-size:12px"><?= number_format($st / 100) ?></td>
            <td style="text-align:right;font-family:monospace;font-size:12px"><?= number_format($pz / 100) ?></td>
            <td style="text-align:right;font-family:monospace;font-size:12px;color:<?= $ggr >= 0 ? 'var(--success)' : 'var(--danger)' ?>">
              <?= number_format($ggr / 100) ?>
            </td>
          </tr>
        <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
    <div class="card-footer" style="font-size:12px;color:var(--text-muted)">
      Staked is net of excise, which is split out at the moment of the stake.
    </div>
  </div>
</div>

<?php require __DIR__ . '/../templates/footer.php'; ?>
