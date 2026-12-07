<?php
/**
 * Numba Rush — player landing page and game.
 *
 * Server-rendered shell: tiers, odds and licence come from GameMath and
 * config/game.php so the page can never advertise numbers the engine does
 * not play by. JavaScript handles the session and the draws through
 * api/game/*.php; it never decides an outcome.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/game.php';
require_once __DIR__ . '/../includes/GameMath.php';

$P     = GameMath::params();
$tiers = [];
foreach (game_tiers() as $t) {
    $prize = (int)$t['prize_cents'];
    $wht   = GameMath::whtOnWinnings($prize);
    $tiers[] = $t + ['wht_cents' => $wht, 'net_cents' => $prize - $wht];
}
$depositsOn = game_till_configured();
$apiBase    = APP_URL . '/api/game';

/** cents → "1,234" (no decimals; every figure here is whole shillings) */
function k(int $cents): string { return number_format($cents / 100); }
function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8"/>
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"/>
<title><?= h(GAME_NAME) ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com"/>
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin/>
<link href="https://fonts.googleapis.com/css2?family=Archivo:wght@400;500;600;700&family=Archivo+Black&family=Chivo+Mono:wght@400;700&display=swap" rel="stylesheet"/>
<style>
/* ===========================================================
   Palette and type carried over from the demo so the real game
   looks like the same product. Dark teal ink, market-bright
   accents, one visual world, single theme by choice.
   =========================================================== */
:root{
  color-scheme: dark;
  --ink:#06171C; --ink-2:#0C2630; --ink-3:#17404D; --ink-4:#20525F;
  --paper:#F2FBF9; --paper-dim:#8CB2B8;
  --coral:#FF5A4E; --marigold:#FFC231; --lilac:#B98BFF; --jade:#27E39A;
  --font-display:'Archivo Black','Arial Black',Impact,sans-serif;
  --font-body:'Archivo',system-ui,-apple-system,sans-serif;
  --font-mono:'Chivo Mono',ui-monospace,monospace;
  --gut:18px; --r:16px;
}
*,*::before,*::after{box-sizing:border-box}
html,body{height:100%}
body{
  margin:0;background:var(--ink);color:var(--paper);
  font-family:var(--font-body);font-size:16px;line-height:1.45;
  -webkit-font-smoothing:antialiased;overflow-x:hidden;
}
body::before{
  content:"";position:fixed;inset:0;z-index:0;pointer-events:none;
  background:
    radial-gradient(60% 40% at 15% 0%,rgba(185,139,255,.18),transparent 70%),
    radial-gradient(50% 35% at 90% 8%,rgba(255,90,78,.15),transparent 70%),
    radial-gradient(70% 45% at 50% 100%,rgba(39,227,154,.09),transparent 70%);
}
button{font:inherit;color:inherit;cursor:pointer}
input,select{font:inherit}
:focus-visible{outline:3px solid var(--marigold);outline-offset:2px}
a{color:var(--jade)}

.app{position:relative;z-index:1;display:flex;flex-direction:column;min-height:100%;max-width:560px;margin:0 auto}

/* ── chrome ───────────────────────────────────────────────── */
.band{
  background:var(--marigold);color:#1A1205;font-size:11px;font-weight:700;
  letter-spacing:.05em;text-transform:uppercase;text-align:center;padding:6px 14px;
  padding-top:calc(6px + env(safe-area-inset-top));
}
.bar{display:flex;align-items:center;gap:10px;padding:13px var(--gut) 10px}
.mark{font-family:var(--font-display);font-size:18px;letter-spacing:-.02em;line-height:1;margin-right:auto}
.mark em{color:var(--coral);font-style:normal}
.chip{display:flex;align-items:baseline;gap:6px;background:var(--ink-2);border:1px solid var(--ink-3);border-radius:999px;padding:6px 12px}
.chip .k{font-size:9.5px;font-weight:700;letter-spacing:.08em;color:var(--paper-dim);text-transform:uppercase}
.chip .v{font-family:var(--font-mono);font-weight:700;font-size:14px;font-variant-numeric:tabular-nums;color:var(--marigold)}
.iconbtn{background:var(--ink-2);border:1px solid var(--ink-3);border-radius:999px;width:36px;height:36px;display:grid;place-items:center;padding:0;flex:none;font-size:14px}

/* ── screens ──────────────────────────────────────────────── */
.screen{display:none;flex:1 1 auto;flex-direction:column;padding-bottom:calc(26px + env(safe-area-inset-bottom))}
.screen.on{display:flex}

/* ── hero ─────────────────────────────────────────────────── */
.hero{padding:8px var(--gut) 20px}
.hero h1{font-family:var(--font-display);font-size:clamp(34px,11.5vw,54px);line-height:.93;letter-spacing:-.03em;margin:0 0 12px;text-wrap:balance}
.hero h1 span{background:linear-gradient(96deg,var(--coral),var(--marigold) 55%,var(--lilac));-webkit-background-clip:text;background-clip:text;color:transparent}
.hero p{margin:0 0 16px;color:var(--paper-dim);font-size:15px;max-width:44ch}
.steps{display:flex;gap:8px;list-style:none;margin:0;padding:0}
.steps li{flex:1;background:var(--ink-2);border:1px solid var(--ink-3);border-radius:12px;padding:10px;font-size:12px;line-height:1.3}
.steps b{display:block;font-family:var(--font-mono);font-size:10.5px;color:var(--lilac);margin-bottom:3px}

/* ── sections ─────────────────────────────────────────────── */
.sec{display:flex;align-items:baseline;gap:10px;padding:18px var(--gut) 10px}
.sec h2{font-family:var(--font-display);font-size:14px;letter-spacing:.01em;margin:0;text-transform:uppercase}
.sec small{margin-left:auto;color:var(--paper-dim);font-size:11.5px;font-family:var(--font-mono)}

.grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:9px;padding:0 var(--gut)}
@media(min-width:430px){.grid{grid-template-columns:repeat(3,minmax(0,1fr))}}
.tier{
  text-align:left;background:var(--ink-2);border:1px solid var(--ink-3);border-radius:var(--r);
  padding:12px;display:flex;flex-direction:column;gap:2px;transition:transform .12s,border-color .12s;
}
.tier:active{transform:scale(.975)}
.tier:disabled{opacity:.45}
.tier.sel{border-color:var(--marigold)}
.tier .n{font-family:var(--font-mono);font-size:10px;font-weight:700;letter-spacing:.09em;text-transform:uppercase;color:var(--lilac)}
.tier .prize{font-family:var(--font-display);font-size:clamp(18px,5.8vw,22px);line-height:1;letter-spacing:-.025em;color:var(--marigold);font-variant-numeric:tabular-nums}
.tier .net{font-size:10px;color:var(--jade);font-family:var(--font-mono);margin-top:2px}
.tier .meta{display:flex;gap:8px;margin-top:8px;padding-top:7px;border-top:1px solid var(--ink-3);font-size:10.5px;color:var(--paper-dim)}
.tier .meta span{display:flex;flex-direction:column}
.tier .meta b{font-family:var(--font-mono);font-size:11.5px;color:var(--paper);font-variant-numeric:tabular-nums}

/* ── cards / forms ────────────────────────────────────────── */
.card{margin:0 var(--gut);background:var(--ink-2);border:1px solid var(--ink-3);border-radius:var(--r);padding:16px}
.card + .card{margin-top:10px}
.card h3{font-family:var(--font-display);font-size:13px;text-transform:uppercase;letter-spacing:.02em;margin:0 0 12px}
.field{margin-bottom:12px}
.field label{display:block;font-size:11px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:var(--paper-dim);margin-bottom:5px}
.field input,.field select{
  width:100%;background:var(--ink);border:1px solid var(--ink-3);border-radius:11px;
  padding:13px 14px;color:var(--paper);font-size:16px;
}
.field input:focus,.field select:focus{border-color:var(--marigold);outline:none}
.field .hint{font-size:11.5px;color:var(--paper-dim);margin-top:5px}

.btn{width:100%;border:none;border-radius:13px;padding:15px;font-weight:700;font-size:15px;background:var(--ink-3);color:var(--paper)}
.btn-go{background:var(--coral);color:#2A0A07}
.btn-cash{background:var(--jade);color:#04231A}
.btn-ghost{background:transparent;border:1px solid var(--ink-3);color:var(--paper-dim)}
.btn:disabled{opacity:.5}
.btn + .btn{margin-top:9px}
.row2{display:flex;gap:9px}
.row2 .btn{margin-top:0}

.note{font-size:12.5px;color:var(--paper-dim);margin:10px var(--gut) 0;line-height:1.5}
.alert{margin:0 var(--gut) 12px;border-radius:12px;padding:12px 14px;font-size:13px;line-height:1.45}
.alert.bad{background:rgba(255,90,78,.14);color:#FFB4AE;border:1px solid rgba(255,90,78,.3)}
.alert.good{background:rgba(39,227,154,.12);color:#9BF5D0;border:1px solid rgba(39,227,154,.3)}
.alert.warn{background:rgba(255,194,49,.12);color:#FFE2A0;border:1px solid rgba(255,194,49,.3)}
.alert:empty{display:none}

/* ── draw screen ──────────────────────────────────────────── */
.playtop{display:flex;align-items:center;gap:10px;padding:4px var(--gut) 14px}
.playtop .tag{margin-left:auto;font-family:var(--font-mono);font-size:11.5px;color:var(--paper-dim)}
.playtop .tag b{color:var(--marigold)}
.dots{display:flex;gap:6px;justify-content:center;padding-bottom:16px}
.dot{width:40px;height:5px;border-radius:999px;background:var(--ink-3);transition:background .25s}
.dot.hit{background:var(--jade)}
.dot.miss{background:var(--coral)}
.dot.now{background:var(--paper)}
.tline{text-align:center;margin-bottom:4px;font-size:11px;letter-spacing:.08em;text-transform:uppercase;color:var(--paper-dim)}
.tline b{font-family:var(--font-mono);font-size:15px;color:var(--paper);letter-spacing:0;font-variant-numeric:tabular-nums}
.readout{
  font-family:var(--font-mono);font-weight:700;font-size:clamp(58px,20vw,92px);line-height:1;
  text-align:center;font-variant-numeric:tabular-nums;letter-spacing:-.04em;margin:2px 0 4px;
  transition:color .15s;
}
.readout.hit{color:var(--jade)}
.readout.miss{color:var(--coral)}
.delta{text-align:center;height:19px;margin-bottom:14px;font-family:var(--font-mono);font-size:12.5px;color:var(--paper-dim);font-variant-numeric:tabular-nums}
.track{position:relative;height:54px;background:var(--ink-2);border:1px solid var(--ink-3);border-radius:12px;overflow:hidden;margin:0 var(--gut)}
.track .zone{position:absolute;top:0;bottom:0;background:linear-gradient(180deg,rgba(39,227,154,.55),rgba(39,227,154,.2));box-shadow:0 0 16px rgba(39,227,154,.5);min-width:2px}
.track .head{position:absolute;top:-2px;bottom:-2px;left:0;width:3px;background:var(--paper);box-shadow:0 0 12px 2px rgba(242,251,249,.75);will-change:transform}
.track.done .head{background:var(--marigold);box-shadow:0 0 14px 3px rgba(255,194,49,.85)}
.ptr{position:relative;height:11px;margin:5px var(--gut) 0}
.ptr i{position:absolute;top:0;width:0;height:0;margin-left:-5px;border-left:5px solid transparent;border-right:5px solid transparent;border-top:7px solid var(--jade)}
.scale{display:flex;justify-content:space-between;font-family:var(--font-mono);font-size:9.5px;color:var(--paper-dim);margin:2px var(--gut) 0;font-variant-numeric:tabular-nums}
.act{margin-top:auto;padding:20px var(--gut) 0}
.go{
  width:100%;border:none;border-radius:var(--r);font-family:var(--font-display);font-size:20px;
  letter-spacing:.02em;text-transform:uppercase;padding:20px 16px;background:var(--coral);color:#2A0A07;
  box-shadow:0 7px 0 #B83228;transition:transform .07s,box-shadow .07s,background .18s;
}
.go:active{transform:translateY(5px);box-shadow:0 2px 0 #B83228}
.go:disabled{background:var(--ink-3);color:var(--paper-dim);box-shadow:0 7px 0 #0E2A33}
.hint{text-align:center;font-size:11.5px;color:var(--paper-dim);margin-top:10px;min-height:16px;line-height:1.4}

/* ── statement rows ───────────────────────────────────────── */
.rows{list-style:none;margin:0;padding:0;display:flex;flex-direction:column;gap:6px}
.rows li{display:flex;align-items:center;gap:10px;background:var(--ink);border-radius:10px;padding:10px 12px;font-size:12.5px}
.rows .amt{margin-left:auto;font-family:var(--font-mono);font-weight:700;font-variant-numeric:tabular-nums}
.rows .amt.pos{color:var(--jade)}
.rows .amt.neg{color:var(--paper-dim)}
.rows .when{font-family:var(--font-mono);font-size:10.5px;color:var(--paper-dim)}
.empty{text-align:center;color:var(--paper-dim);font-size:13px;padding:18px 0}

/* ── result sheet ─────────────────────────────────────────── */
.sheet{position:fixed;inset:0;z-index:60;display:none;align-items:flex-end;justify-content:center;background:rgba(3,11,14,.74);backdrop-filter:blur(5px);-webkit-backdrop-filter:blur(5px)}
.sheet.on{display:flex}
.sheet .inner{width:100%;max-width:560px;background:var(--ink-2);border-top:3px solid var(--sc,var(--jade));border-radius:20px 20px 0 0;padding:24px var(--gut) calc(20px + env(safe-area-inset-bottom));max-height:92vh;overflow-y:auto;animation:rise .25s cubic-bezier(.2,.9,.3,1) both}
@keyframes rise{from{transform:translateY(100%)}to{transform:translateY(0)}}
.sheet h3{font-family:var(--font-display);font-size:28px;line-height:1;letter-spacing:-.025em;margin:0 0 5px;color:var(--sc,var(--jade))}
.sheet .sub{color:var(--paper-dim);font-size:13.5px;margin:0 0 16px}
.sheet .big{font-family:var(--font-display);font-size:36px;line-height:1;color:var(--marigold);font-variant-numeric:tabular-nums;letter-spacing:-.03em;margin:0 0 4px}
.breakdown{list-style:none;margin:12px 0 16px;padding:0;font-size:12.5px}
.breakdown li{display:flex;justify-content:space-between;padding:7px 0;border-bottom:1px solid var(--ink-3)}
.breakdown li:last-child{border-bottom:none;font-weight:700}
.breakdown span:last-child{font-family:var(--font-mono);font-variant-numeric:tabular-nums}

/* ── fairness block ──────────────────────────────────────── */
.fair{margin:14px 0 0;background:var(--ink);border-radius:12px;padding:12px}
.fair h4{font-size:11px;letter-spacing:.07em;text-transform:uppercase;color:var(--paper-dim);margin:0 0 8px}
.fair dl{margin:0;font-family:var(--font-mono);font-size:10.5px;line-height:1.7}
.fair dt{color:var(--paper-dim)}
.fair dd{margin:0 0 6px;word-break:break-all;color:var(--paper)}

details.acc{margin:10px var(--gut) 0;background:var(--ink-2);border:1px solid var(--ink-3);border-radius:var(--r)}
details.acc summary{list-style:none;cursor:pointer;padding:14px 16px;font-size:13.5px;font-weight:600;display:flex;align-items:center;gap:8px}
details.acc summary::-webkit-details-marker{display:none}
details.acc summary::after{content:"+";margin-left:auto;font-family:var(--font-mono);color:var(--paper-dim)}
details.acc[open] summary::after{content:"\2212"}
details.acc .body{padding:0 16px 16px;font-size:12.5px;color:var(--paper-dim);line-height:1.6}
details.acc .body p{margin:0 0 8px}
details.acc code{font-family:var(--font-mono);font-size:11.5px;color:var(--jade);background:rgba(39,227,154,.09);padding:1px 5px;border-radius:5px}

footer{padding:24px var(--gut) 0;font-size:11px;color:var(--paper-dim);line-height:1.7;text-align:center}
footer strong{color:var(--paper)}
.spin{display:inline-block;width:13px;height:13px;border:2px solid rgba(255,255,255,.3);border-top-color:#fff;border-radius:50%;animation:sp .7s linear infinite;vertical-align:-2px}
@keyframes sp{to{transform:rotate(360deg)}}
@media(prefers-reduced-motion:reduce){*{animation-duration:.01ms !important;transition-duration:.01ms !important}}
</style>
</head>
<body>
<div class="app">

  <div class="band">
    <?= GAME_MIN_AGE ?>+ only &middot; play with money you can afford to lose
    <?php if (GAME_LICENCE_NO !== ''): ?>
      <?php /* The licence number carries its own prefix, so no label here. */ ?>
      &middot; <?= h(GAME_LICENCE_NO) ?>
    <?php endif; ?>
  </div>

  <div class="bar">
    <div class="mark">NUMBA<em>RUSH</em></div>
    <div class="chip" id="balchip" hidden>
      <span class="k">Balance</span><span class="v" id="bal">0</span>
    </div>
    <button class="iconbtn" id="btn-wallet" title="Wallet" hidden>&#9826;</button>
    <button class="iconbtn" id="btn-acct" title="Account" hidden>&#9881;</button>
  </div>

  <div class="alert bad" id="err"></div>
  <div class="alert good" id="ok"></div>

  <!-- ══════════ LOBBY / LANDING ══════════ -->
  <section class="screen on" id="s-lobby">
    <div class="hero" id="hero">
      <h1>Three draws.<br/><span>Two to win.</span></h1>
      <p>A number is drawn between <?= GAME_MIN ?> and <?= number_format(GAME_MAX) ?>.
         Land inside the green zone on two of your three draws and the tier pays out.
         Odds are <strong>1 in <?= number_format($P['odds_one_in']) ?></strong> &mdash; printed on every card below.</p>
      <ul class="steps">
        <li><b>01</b>Pick a stake</li>
        <li><b>02</b>Draw 3&times;</li>
        <li><b>03</b>Land 2 of 3</li>
      </ul>
    </div>

    <div id="signedout">
      <div class="card">
        <h3 id="auth-title">Sign in to play</h3>
        <div class="field">
          <label for="f-phone">M-Pesa number</label>
          <input id="f-phone" type="tel" inputmode="numeric" autocomplete="tel" placeholder="07XX XXX XXX"/>
        </div>
        <div class="field">
          <label for="f-pin">PIN</label>
          <input id="f-pin" type="password" inputmode="numeric" autocomplete="current-password" placeholder="4 to 6 digits" maxlength="6"/>
        </div>
        <div class="field" id="dob-field" hidden>
          <label for="f-dob">Date of birth</label>
          <input id="f-dob" type="date"/>
          <div class="hint">You must be <?= GAME_MIN_AGE ?> or older. We keep this on record.</div>
        </div>
        <button class="btn btn-go" id="btn-auth">Sign in</button>
        <button class="btn btn-ghost" id="btn-toggle-auth">Create an account</button>
      </div>
    </div>

    <div class="sec"><h2>Stake levels</h2><small>1 in <?= number_format($P['odds_one_in']) ?> each</small></div>
    <div class="grid" id="tiers">
      <?php foreach ($tiers as $t): ?>
        <button class="tier" data-tier="<?= (int)$t['id'] ?>" data-stake="<?= (int)$t['stake_cents'] ?>">
          <div class="n">Tier <?= (int)$t['id'] ?></div>
          <div class="prize"><?= k((int)$t['prize_cents']) ?></div>
          <div class="net">you get <?= k((int)$t['net_cents']) ?></div>
          <div class="meta">
            <span><b><?= k((int)$t['stake_cents']) ?></b>stake</span>
            <span><b>1:<?= number_format($P['odds_one_in']) ?></b>odds</span>
          </div>
        </button>
      <?php endforeach; ?>
    </div>
    <p class="note">
      Prizes are shown before tax. <?= (int)round(GAME_WHT_RATE * 100) ?>% withholding tax is
      deducted from any win, so the smaller figure is what reaches your wallet.
    </p>

    <details class="acc">
      <summary>How the draw works, and why it is fair</summary>
      <div class="body">
        <p>Before your first draw the server picks a secret seed and shows you only its
        fingerprint, <code>SHA-256(seed)</code>. All three draws are already fixed at that moment.</p>
        <p>When the round ends the seed itself is revealed. You can recompute every target and
        every landed number from it and check they match what you were shown:
        <code>HMAC-SHA256(seed, "client:nonce:i:target")</code>, first 52 bits,
        modulo the range.</p>
        <p><strong>Tapping does not influence the result.</strong> The counter animation shows
        you a number that was already decided. Tapping sooner or later changes nothing &mdash; this
        is a game of chance, not reflexes.</p>
        <p>Zone width is <code>&plusmn;<?= (int)$P['tolerance'] ?></code> of
        <?= number_format($P['span']) ?> values, which is where
        <code>1 in <?= number_format($P['odds_one_in']) ?></code> and the published
        <code><?= number_format($P['rtp'] * 100, 2) ?>%</code> return to player come from.</p>
      </div>
    </details>

    <details class="acc">
      <summary>Staying in control</summary>
      <div class="body">
        <p>Set a daily deposit limit or take a break from your account screen. Lowering a limit
        takes effect at once; raising one takes 24 hours.</p>
        <p>If gambling stops being fun, stop. Free, confidential help in Kenya:
        call the Ministry of Health helpline on <strong>719</strong>, or use self-exclusion
        on your account screen.</p>
      </div>
    </details>

    <footer>
      <?php if (GAME_OPERATOR !== ''): ?><strong><?= h(GAME_OPERATOR) ?></strong><br/><?php endif; ?>
      <?php if (GAME_LICENCE_NO !== ''): ?>Licensed by the BCLB, licence <strong><?= h(GAME_LICENCE_NO) ?></strong>.<br/><?php endif; ?>
      Strictly <?= GAME_MIN_AGE ?>+. Gambling involves risk &mdash; never stake money you need.
    </footer>
  </section>

  <!-- ══════════ DRAW ══════════ -->
  <section class="screen" id="s-play">
    <div class="playtop">
      <button class="btn btn-ghost" id="btn-quit" style="width:auto;padding:7px 14px;font-size:12.5px">&larr; Lobby</button>
      <div class="tag">Tier <span id="p-tier">1</span> &middot; <b id="p-prize">0</b></div>
    </div>
    <div class="dots" id="dots"><div class="dot now"></div><div class="dot"></div><div class="dot"></div></div>
    <div class="tline">Zone <b id="p-target">&mdash;</b> &nbsp;&plusmn;<?= (int)$P['tolerance'] ?></div>
    <div class="readout" id="read"><?= str_pad((string)GAME_MIN, 4, '0', STR_PAD_LEFT) ?></div>
    <div class="delta" id="delta"></div>
    <div class="track" id="track"><div class="zone" id="zone"></div><div class="head" id="head"></div></div>
    <div class="ptr"><i id="ptr"></i></div>
    <div class="scale"><span><?= GAME_MIN ?></span><span>500</span><span>1,000</span><span>1,500</span><span><?= number_format(GAME_MAX) ?></span></div>
    <div class="act">
      <button class="go" id="btn-draw">Draw 1</button>
      <div class="hint" id="p-hint">The result is already sealed. Your tap just reveals it.</div>
    </div>
  </section>

  <!-- ══════════ WALLET ══════════ -->
  <section class="screen" id="s-wallet">
    <div class="playtop">
      <button class="btn btn-ghost" id="btn-w-back" style="width:auto;padding:7px 14px;font-size:12.5px">&larr; Lobby</button>
      <div class="tag">Available <b id="w-avail">0</b></div>
    </div>

    <div class="card">
      <h3>Deposit</h3>
      <?php if (!$depositsOn): ?>
        <div class="alert warn" style="margin:0 0 12px">
          Deposits are not switched on yet. The game till still needs its Daraja credentials.
        </div>
      <?php endif; ?>
      <div class="field">
        <label for="f-dep">Amount (KSh)</label>
        <input id="f-dep" type="number" inputmode="numeric" min="<?= (int)(GAME_MIN_DEPOSIT_CENTS/100) ?>"
               max="<?= (int)(GAME_MAX_DEPOSIT_CENTS/100) ?>" step="1" value="<?= (int)(GAME_MIN_DEPOSIT_CENTS/100) ?>"/>
        <div class="hint">KSh <?= k(GAME_MIN_DEPOSIT_CENTS) ?> to <?= k(GAME_MAX_DEPOSIT_CENTS) ?>.
          We send an M-Pesa prompt to your number.</div>
      </div>
      <button class="btn btn-cash" id="btn-dep" <?= $depositsOn ? '' : 'disabled' ?>>Send M-Pesa prompt</button>
      <div class="hint" id="dep-status"></div>
    </div>

    <div class="card">
      <h3>Withdraw</h3>
      <div class="field">
        <label for="f-wd">Amount (KSh)</label>
        <input id="f-wd" type="number" inputmode="numeric" min="<?= (int)(GAME_MIN_WITHDRAWAL_CENTS/100) ?>" step="1"
               value="<?= (int)(GAME_MIN_WITHDRAWAL_CENTS/100) ?>"/>
        <div class="hint">Minimum KSh <?= k(GAME_MIN_WITHDRAWAL_CENTS) ?>. Paid to your registered
          M-Pesa number. Withdrawals of KSh <?= k(GAME_WITHDRAWAL_REVIEW_CENTS) ?> or more are
          checked by a person first.</div>
      </div>
      <button class="btn btn-cash" id="btn-wd">Withdraw</button>
      <div class="hint" id="wd-status"></div>
    </div>

    <div class="sec"><h2>Recent activity</h2></div>
    <div class="card"><ul class="rows" id="statement"><li class="empty">Nothing yet.</li></ul></div>
  </section>

  <!-- ══════════ ACCOUNT ══════════ -->
  <section class="screen" id="s-acct">
    <div class="playtop">
      <button class="btn btn-ghost" id="btn-a-back" style="width:auto;padding:7px 14px;font-size:12.5px">&larr; Lobby</button>
      <div class="tag" id="a-phone"></div>
    </div>

    <div class="card">
      <h3>Daily deposit limit</h3>
      <div class="field">
        <label for="f-cap">Most I can deposit per day (KSh)</label>
        <input id="f-cap" type="number" inputmode="numeric" min="0" step="100" value="0"/>
        <div class="hint" id="cap-used"></div>
      </div>
      <button class="btn" id="btn-cap">Save limit</button>
    </div>

    <div class="card">
      <h3>Change PIN</h3>
      <div class="field"><label for="f-oldpin">Current PIN</label>
        <input id="f-oldpin" type="password" inputmode="numeric" maxlength="6"/></div>
      <div class="field"><label for="f-newpin">New PIN</label>
        <input id="f-newpin" type="password" inputmode="numeric" maxlength="6"/></div>
      <button class="btn" id="btn-pin">Update PIN</button>
    </div>

    <div class="card">
      <h3>Take a break</h3>
      <p style="font-size:12.5px;color:var(--paper-dim);margin:0 0 12px">
        Self-exclusion locks your account for the period you choose. It cannot be lifted early,
        by you or by us. Any balance stays yours and can be withdrawn afterwards.
      </p>
      <div class="field">
        <label for="f-excl">Lock my account for</label>
        <select id="f-excl">
          <option value="1">24 hours</option>
          <option value="7">7 days</option>
          <option value="30">30 days</option>
          <option value="183">6 months</option>
          <option value="365">1 year</option>
        </select>
      </div>
      <button class="btn" id="btn-excl" style="background:rgba(255,90,78,.18);color:#FFB4AE">Self-exclude</button>
    </div>

    <div class="card"><button class="btn btn-ghost" id="btn-out">Sign out</button></div>
  </section>
</div>

<!-- ══════════ RESULT ══════════ -->
<div class="sheet" id="sheet" role="dialog" aria-modal="true" aria-labelledby="r-title">
  <div class="inner" id="r-inner">
    <h3 id="r-title">No win</h3>
    <p class="sub" id="r-sub"></p>
    <div class="big" id="r-big">0</div>
    <ul class="breakdown" id="r-break"></ul>
    <div class="fair">
      <h4>Verify this round yourself</h4>
      <dl>
        <dt>Seed fingerprint shown before the draws</dt><dd id="r-hash">&mdash;</dd>
        <dt>Seed revealed now</dt><dd id="r-seed">&mdash;</dd>
        <dt>Your seed &middot; round number</dt><dd id="r-nonce">&mdash;</dd>
      </dl>
      <button class="btn btn-ghost" id="btn-verify" style="margin-top:8px">Check it adds up</button>
      <div class="hint" id="r-verdict"></div>
    </div>
    <div class="row2" style="margin-top:16px">
      <button class="btn btn-ghost" id="r-lobby">Lobby</button>
      <button class="btn btn-go" id="r-again">Play again</button>
    </div>
  </div>
</div>

<script>
'use strict';

const API   = <?= json_encode($apiBase, JSON_UNESCAPED_SLASHES) ?>;
const MIN   = <?= GAME_MIN ?>, MAX = <?= GAME_MAX ?>, SPAN = <?= (int)$P['span'] ?>;
const TOL   = <?= (int)$P['tolerance'] ?>;
const DRAWS = <?= (int)$P['draws'] ?>, NEED = <?= (int)$P['need_hits'] ?>;

const $ = id => document.getElementById(id);
const money = c => Number(c / 100).toLocaleString('en-KE', {maximumFractionDigits: 0});
const pad4  = n => String(n).padStart(4, '0');

/* ── state ───────────────────────────────────────────────── */
const S = {
  csrf: '', player: null, mode: 'login',
  tier: null, round: null, index: 0, results: [], depPoll: null,
};

/* ── transport ───────────────────────────────────────────── */
async function call(file, body, method) {
  const opt = {
    method: method || (body ? 'POST' : 'GET'),
    credentials: 'same-origin',
    headers: {'X-CSRF-Token': S.csrf},
  };
  if (body) {
    opt.headers['Content-Type'] = 'application/json';
    opt.body = JSON.stringify(body);
  }
  const res  = await fetch(API + '/' + file, opt);
  let json;
  try { json = await res.json(); }
  catch (_) { throw new Error('The server sent something unexpected. Try again.'); }
  if (json.csrf_token) S.csrf = json.csrf_token;
  if (!res.ok || json.success === false) {
    const e = new Error(json.message || 'That did not work.');
    e.code = json.error; e.status = res.status;
    throw e;
  }
  return json;
}

function say(msg, good) {
  const box = good ? $('ok') : $('err');
  const other = good ? $('err') : $('ok');
  other.textContent = '';
  box.textContent = msg || '';
  if (msg) window.scrollTo({top: 0, behavior: 'smooth'});
}
const clearSay = () => { $('err').textContent = ''; $('ok').textContent = ''; };

function busy(btn, on, label) {
  if (!btn) return;
  if (on) {
    btn.dataset.was = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<span class="spin"></span> ' + (label || 'Working');
  } else {
    btn.disabled = false;
    if (btn.dataset.was) btn.innerHTML = btn.dataset.was;
  }
}

function show(id) {
  document.querySelectorAll('.screen').forEach(s => s.classList.toggle('on', s.id === id));
  window.scrollTo(0, 0);
}

/* ── session ─────────────────────────────────────────────── */
function paintPlayer(p) {
  S.player = p;
  const inGame = !!p;
  $('signedout').hidden = inGame;
  $('balchip').hidden   = !inGame;
  $('btn-wallet').hidden = !inGame;
  $('btn-acct').hidden   = !inGame;
  if (!inGame) return;

  $('bal').textContent     = money(p.balance_cents);
  $('w-avail').textContent = money(p.available_cents);
  $('a-phone').textContent = p.msisdn_masked;
  $('f-cap').value         = Math.round(p.daily_cap_cents / 100);
  $('cap-used').textContent =
    'Deposited today: KSh ' + money(p.deposited_today_cents) +
    ' of KSh ' + money(p.daily_cap_cents) + '. Lowering applies now; raising takes 24 hours.';

  document.querySelectorAll('.tier').forEach(b => {
    b.disabled = p.available_cents < Number(b.dataset.stake);
  });

  if (p.self_excluded) {
    say('Your account is self-excluded until ' + p.self_excluded_until +
        '. You can still withdraw your balance.');
  }
  if (p.kyc_status !== 'verified') {
    $('btn-wd').disabled = true;
    $('wd-status').textContent = 'Your ID needs verifying before you can withdraw.';
  }
}

async function refresh() {
  const r = await call('session.php?action=me');
  paintPlayer(r.signed_in ? r.player : null);
  return r;
}

/* ── auth ────────────────────────────────────────────────── */
$('btn-toggle-auth').addEventListener('click', () => {
  S.mode = S.mode === 'login' ? 'register' : 'login';
  const reg = S.mode === 'register';
  $('auth-title').textContent      = reg ? 'Create an account' : 'Sign in to play';
  $('btn-auth').textContent        = reg ? 'Create account' : 'Sign in';
  $('btn-toggle-auth').textContent = reg ? 'I already have an account' : 'Create an account';
  $('dob-field').hidden            = !reg;
  $('f-pin').autocomplete          = reg ? 'new-password' : 'current-password';
  clearSay();
});

$('btn-auth').addEventListener('click', async () => {
  clearSay();
  const btn = $('btn-auth');
  const body = {
    action: S.mode,
    msisdn: $('f-phone').value.trim(),
    pin:    $('f-pin').value.trim(),
  };
  if (S.mode === 'register') body.date_of_birth = $('f-dob').value;

  busy(btn, true, S.mode === 'register' ? 'Creating' : 'Signing in');
  try {
    const r = await call('session.php', body);
    paintPlayer(r.player);
    $('f-pin').value = '';
    say(r.message, true);
  } catch (e) {
    say(e.message);
  } finally { busy(btn, false); }
});

$('btn-out').addEventListener('click', async () => {
  try { await call('session.php', {action: 'logout'}); } catch (_) {}
  S.player = null;
  paintPlayer(null);
  await refresh();
  show('s-lobby');
  say('Signed out.', true);
});

/* ── navigation ──────────────────────────────────────────── */
$('btn-wallet').addEventListener('click', async () => {
  show('s-wallet'); clearSay();
  await refresh().catch(() => {});
  loadStatement();
});
$('btn-acct').addEventListener('click', async () => {
  show('s-acct'); clearSay();
  await refresh().catch(() => {});
});
$('btn-w-back').addEventListener('click', () => { show('s-lobby'); clearSay(); });
$('btn-a-back').addEventListener('click', () => { show('s-lobby'); clearSay(); });
$('btn-quit').addEventListener('click', () => {
  // Leaving mid-round is safe: the stake is refunded by cron once the
  // round passes its TTL, so nothing is silently lost.
  show('s-lobby');
  say('Round left open. If you do not finish it, the stake is refunded automatically.');
});

/* ── tiers → start a round ───────────────────────────────── */
document.querySelectorAll('.tier').forEach(b => {
  b.addEventListener('click', () => startRound(Number(b.dataset.tier)));
});

async function startRound(tierId) {
  clearSay();
  if (!S.player) { say('Sign in first.'); return; }

  try {
    const r = await call('round.php', {
      action: 'commit',
      tier_id: tierId,
      client_seed: Math.random().toString(36).slice(2, 12),
    });
    S.round   = r.round;
    S.tier    = tierId;
    S.index   = 0;
    S.results = [];

    $('p-tier').textContent  = tierId;
    $('p-prize').textContent = money(r.round.prize_cents);
    $('bal').textContent     = money(r.round.balance_cents);
    $('p-target').textContent = '—';
    $('read').textContent    = pad4(MIN);
    $('read').className      = 'readout';
    $('delta').textContent   = '';
    $('zone').style.width    = '0%';
    $('ptr').style.left      = '-99px';
    $('track').classList.remove('done');
    $('btn-draw').textContent = 'Draw 1';
    $('btn-draw').disabled   = false;
    $('p-hint').textContent  = 'All three draws are already sealed. Your tap reveals them.';
    paintDots();
    show('s-play');
  } catch (e) {
    say(e.message);
  }
}

function paintDots() {
  [...$('dots').children].forEach((d, i) => {
    d.className = 'dot' + (
      i < S.results.length ? (S.results[i].hit ? ' hit' : ' miss')
      : (i === S.results.length && S.results.length < DRAWS ? ' now' : '')
    );
  });
}

/* ── the reveal ──────────────────────────────────────────── */
/* Spins the counter and lands it exactly on the number the server already
   decided. This is presentation only — nothing here affects the outcome. */
function spinTo(landed, ms) {
  return new Promise(resolve => {
    const track = $('track').clientWidth;
    const start = MIN + Math.floor(Math.random() * SPAN);
    const laps  = 3;
    const dist  = laps * SPAN + ((landed - start + SPAN) % SPAN);
    const t0    = performance.now();

    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
      place(landed, track); resolve(); return;
    }
    (function frame(now) {
      const p = Math.min(1, (now - t0) / ms);
      const e = 1 - Math.pow(1 - p, 3);
      place(MIN + ((start - MIN + Math.round(dist * e)) % SPAN), track);
      if (p < 1) requestAnimationFrame(frame);
      else { place(landed, track); resolve(); }
    })(t0);
  });
}
function place(v, trackW) {
  $('read').textContent = pad4(v);
  $('head').style.transform = 'translateX(' + ((v - MIN) / SPAN * (trackW || 1)) + 'px)';
}

$('btn-draw').addEventListener('click', async () => {
  const btn = $('btn-draw');
  if (!S.round) return;
  btn.disabled = true;

  try {
    const r = await call('round.php', {
      action: 'draw', round_id: S.round.round_id, index: S.index,
    });
    const d = r.draw;

    // Show the zone first, so the number is landing against a visible target.
    $('p-target').textContent = d.target.toLocaleString('en-KE');
    $('zone').style.left  = ((d.target - TOL - MIN) / SPAN * 100) + '%';
    $('zone').style.width = ((2 * TOL + 1) / SPAN * 100) + '%';
    $('ptr').style.left   = ((d.target - MIN) / SPAN * 100) + '%';
    $('read').className   = 'readout';
    $('delta').textContent = '';
    $('track').classList.remove('done');

    await spinTo(d.landed, 1500);

    $('read').className = 'readout ' + (d.hit ? 'hit' : 'miss');
    $('delta').textContent = d.hit
      ? 'IN THE ZONE — ' + d.delta + ' from centre'
      : 'OUTSIDE — ' + d.delta.toLocaleString('en-KE') + ' off';
    $('track').classList.add('done');
    try { navigator.vibrate && navigator.vibrate(d.hit ? 40 : 15); } catch (_) {}

    S.results.push(d);
    S.index++;
    paintDots();

    const hits = S.results.filter(x => x.hit).length;
    const left = DRAWS - S.index;

    if (hits >= NEED || hits + left < NEED || S.index >= DRAWS) {
      btn.textContent = 'Settling…';
      setTimeout(settle, 850);
      return;
    }
    btn.textContent = 'Draw ' + (S.index + 1);
    btn.disabled = false;
    $('p-hint').textContent = hits + ' of ' + NEED + ' needed — ' + left + ' to go';
  } catch (e) {
    say(e.message);
    btn.disabled = false;
    show('s-lobby');
  }
});

/* ── settlement ──────────────────────────────────────────── */
async function settle() {
  try {
    const r   = await call('round.php', {action: 'settle', round_id: S.round.round_id});
    const res = r.result;
    const won = res.won;

    $('r-inner').style.setProperty('--sc', won ? 'var(--jade)' : 'var(--coral)');
    $('r-title').textContent = won ? 'You won' : 'No win';
    $('r-sub').textContent = won
      ? res.hits + ' of ' + DRAWS + ' landed in the zone.'
      : (res.hits === 1 ? 'One landed. Two were needed.' : 'None landed this time.');
    $('r-big').textContent = won
      ? '+ KSh ' + money(res.net_payout_cents)
      : '− KSh ' + money(res.stake_cents);
    $('r-big').style.color = won ? 'var(--marigold)' : 'var(--paper-dim)';

    $('r-break').innerHTML = won ? [
      ['Prize',  'KSh ' + money(res.prize_cents)],
      ['Withholding tax', '− KSh ' + money(res.wht_cents)],
      ['Paid to your wallet', 'KSh ' + money(res.net_payout_cents)],
    ].map(r => '<li><span>' + r[0] + '</span><span>' + r[1] + '</span></li>').join('')
      : res.draws.map((d, i) =>
          '<li><span>Draw ' + (i + 1) + ' &middot; zone ' + d.target.toLocaleString('en-KE') +
          '</span><span>' + d.landed.toLocaleString('en-KE') +
          (d.hit ? ' &#10003;' : ' (' + d.delta.toLocaleString('en-KE') + ' off)') +
          '</span></li>').join('');

    $('r-hash').textContent  = res.server_seed_hash;
    $('r-seed').textContent  = res.server_seed || 'not released';
    $('r-nonce').textContent = res.client_seed + ' · #' + res.nonce;
    $('r-verdict').textContent = '';
    $('btn-verify').dataset.round = res.round_id;

    $('bal').textContent = money(res.balance_cents);
    $('sheet').classList.add('on');

    if (won) { try { navigator.vibrate && navigator.vibrate([40,60,40,60,90]); } catch (_) {} }
    S.round = null;
    refresh().catch(() => {});
  } catch (e) {
    say(e.message);
    show('s-lobby');
  }
}

$('btn-verify').addEventListener('click', async () => {
  const btn = $('btn-verify');
  busy(btn, true, 'Checking');
  try {
    const r = await call('round.php?action=verify&round_id=' + btn.dataset.round);
    $('r-verdict').textContent = (r.verified ? '✓ ' : '✗ ') + r.reason;
    $('r-verdict').style.color = r.verified ? 'var(--jade)' : 'var(--coral)';
  } catch (e) {
    $('r-verdict').textContent = e.message;
  } finally { busy(btn, false); }
});

$('r-lobby').addEventListener('click', () => { $('sheet').classList.remove('on'); show('s-lobby'); });
$('r-again').addEventListener('click', () => {
  $('sheet').classList.remove('on');
  startRound(S.tier);
});

/* ── deposit ─────────────────────────────────────────────── */
$('btn-dep').addEventListener('click', async () => {
  const btn = $('btn-dep');
  const ksh = Math.round(Number($('f-dep').value));
  clearSay();
  if (!Number.isFinite(ksh) || ksh <= 0) { $('dep-status').textContent = 'Enter an amount.'; return; }

  busy(btn, true, 'Sending');
  $('dep-status').textContent = '';
  try {
    const r = await call('wallet.php', {action: 'deposit', amount_cents: ksh * 100});
    $('dep-status').textContent = r.message;
    pollDeposit(r.deposit_id, 0);
  } catch (e) {
    $('dep-status').textContent = e.message;
  } finally { busy(btn, false); }
});

/* M-Pesa confirms out of band, so poll until it lands or the prompt expires. */
function pollDeposit(id, tries) {
  clearTimeout(S.depPoll);
  if (tries > 30) { $('dep-status').textContent = 'No confirmation yet. Check your M-Pesa messages.'; return; }
  S.depPoll = setTimeout(async () => {
    try {
      const r = await call('wallet.php?action=deposit_status&deposit_id=' + id);
      const d = r.deposit;
      if (d.status === 'success') {
        $('dep-status').textContent = 'Received. Receipt ' + d.mpesa_receipt + '.';
        await refresh();
        loadStatement();
        return;
      }
      if (d.status === 'pending') {
        $('dep-status').textContent = 'Waiting for your M-Pesa PIN… (' + (tries + 1) + ')';
        pollDeposit(id, tries + 1);
        return;
      }
      $('dep-status').textContent = d.status === 'cancelled'
        ? 'You cancelled the prompt. Nothing was charged.'
        : (d.result_desc || 'That deposit did not go through.');
    } catch (e) {
      $('dep-status').textContent = e.message;
    }
  }, 3000);
}

/* ── withdraw ────────────────────────────────────────────── */
$('btn-wd').addEventListener('click', async () => {
  const btn = $('btn-wd');
  const ksh = Math.round(Number($('f-wd').value));
  clearSay();
  if (!Number.isFinite(ksh) || ksh <= 0) { $('wd-status').textContent = 'Enter an amount.'; return; }

  busy(btn, true, 'Sending');
  try {
    const r = await call('wallet.php', {action: 'withdraw', amount_cents: ksh * 100});
    $('wd-status').textContent = r.message;
    await refresh();
    loadStatement();
  } catch (e) {
    $('wd-status').textContent = e.message;
  } finally { busy(btn, false); }
});

/* ── statement ───────────────────────────────────────────── */
async function loadStatement() {
  try {
    const r = await call('wallet.php?action=statement&limit=25');
    const host = $('statement');
    if (!r.rows.length) { host.innerHTML = '<li class="empty">Nothing yet.</li>'; return; }
    const label = {deposit: 'Deposit', stake: 'Stake', payout: 'Prize',
                   withdrawal: 'Withdrawal', refund: 'Refund', adjustment: 'Adjustment'};
    host.innerHTML = r.rows.map(row => {
      const c = Number(row.amount_cents);
      return '<li><div><div>' + (label[row.ref_type] || row.ref_type) + '</div>' +
             '<div class="when">' + row.created_at + '</div></div>' +
             '<span class="amt ' + (c > 0 ? 'pos' : 'neg') + '">' +
             (c > 0 ? '+' : '−') + money(Math.abs(c)) + '</span></li>';
    }).join('');
  } catch (_) { /* a statement that will not load is not worth an alert */ }
}

/* ── limits, PIN, self-exclusion ─────────────────────────── */
$('btn-cap').addEventListener('click', async () => {
  const btn = $('btn-cap');
  busy(btn, true, 'Saving');
  try {
    const r = await call('session.php', {
      action: 'set_deposit_cap',
      cap_cents: Math.max(0, Math.round(Number($('f-cap').value))) * 100,
    });
    say(r.message, true);
    await refresh();
  } catch (e) { say(e.message); } finally { busy(btn, false); }
});

$('btn-pin').addEventListener('click', async () => {
  const btn = $('btn-pin');
  busy(btn, true, 'Updating');
  try {
    const r = await call('session.php', {
      action: 'change_pin',
      old_pin: $('f-oldpin').value.trim(),
      new_pin: $('f-newpin').value.trim(),
    });
    $('f-oldpin').value = ''; $('f-newpin').value = '';
    say(r.message, true);
  } catch (e) { say(e.message); } finally { busy(btn, false); }
});

$('btn-excl').addEventListener('click', async () => {
  const days = Number($('f-excl').value);
  const label = $('f-excl').selectedOptions[0].textContent;
  // No window.confirm here: it is blocked in some embeds. Two taps instead.
  const btn = $('btn-excl');
  if (btn.dataset.armed !== '1') {
    btn.dataset.armed = '1';
    btn.textContent = 'Tap again to lock for ' + label;
    setTimeout(() => { btn.dataset.armed = '0'; btn.textContent = 'Self-exclude'; }, 6000);
    return;
  }
  busy(btn, true, 'Locking');
  try {
    const r = await call('session.php', {action: 'self_exclude', days});
    S.player = null;
    paintPlayer(null);
    await refresh();
    show('s-lobby');
    say(r.message, true);
  } catch (e) { say(e.message); } finally {
    busy(btn, false);
    btn.dataset.armed = '0';
    btn.textContent = 'Self-exclude';
  }
});

/* ── boot ────────────────────────────────────────────────── */
(async function boot() {
  try {
    const r = await refresh();
    if (r.signed_in) {
      // Resume a round the player walked away from.
      const cur = await call('round.php?action=current');
      if (cur.open) {
        S.round = {round_id: cur.round.id, prize_cents: cur.round.prize_cents};
        S.tier  = Number(cur.round.tier_id);
        S.index = cur.draws_seen;
        S.results = [];
        // Re-read the draws already shown so the dots and the readout match
        // what the player left behind. peek() only reads what commit() fixed.
        for (let i = 0; i < S.index; i++) {
          try {
            const back = await call('round.php', {action: 'draw', round_id: S.round.round_id, index: i});
            S.results.push(back.draw);
          } catch (_) { break; }
        }
        if (S.results.length) {
          const last = S.results[S.results.length - 1];
          $('p-target').textContent = last.target.toLocaleString('en-KE');
          $('zone').style.left  = ((last.target - TOL - MIN) / SPAN * 100) + '%';
          $('zone').style.width = ((2 * TOL + 1) / SPAN * 100) + '%';
          $('ptr').style.left   = ((last.target - MIN) / SPAN * 100) + '%';
          $('read').textContent = pad4(last.landed);
          $('read').className   = 'readout ' + (last.hit ? 'hit' : 'miss');
          $('track').classList.add('done');
        }
        $('p-tier').textContent  = S.tier;
        $('p-prize').textContent = money(cur.round.prize_cents);
        $('btn-draw').textContent = 'Draw ' + (S.index + 1);
        $('p-hint').textContent = 'Picking up where you left off.';
        paintDots();
        show('s-play');
      }
      loadStatement();
    }
  } catch (e) {
    say('Could not reach the game server. Reload to try again.');
  }
})();
</script>
</body>
</html>
