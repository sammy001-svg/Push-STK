<?php
/**
 * Numba Rush — player app.
 *
 * Server-rendered shell: tiers, odds, RTP and licence all come from
 * GameMath and config/game.php, so this page can never advertise numbers
 * the engine does not play by. JavaScript drives the session and the
 * draws through api/game/*.php; it never decides an outcome.
 *
 * Layout is mobile-first — a fixed app tab bar at the bottom, bottom
 * sheets for anything modal — and widens to a two-column desktop shell
 * at 960px. One stylesheet, no framework, no build step.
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
$lowTier    = $tiers[0] ?? null;
$topTier    = $tiers[count($tiers) - 1] ?? null;

/** cents → "1,234" (no decimals; every figure here is whole shillings) */
function k(int $cents): string { return number_format($cents / 100); }
function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8"/>
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"/>
<meta name="theme-color" content="#06171C"/>
<meta name="description" content="<?= h(GAME_NAME) ?> — pick a stake, three sealed draws, land two of three. Odds 1 in <?= number_format($P['odds_one_in']) ?>. <?= GAME_MIN_AGE ?>+ only."/>
<title><?= h(GAME_NAME) ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com"/>
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin/>
<link href="https://fonts.googleapis.com/css2?family=Archivo:wght@400;500;600;700&amp;family=Archivo+Black&amp;family=Chivo+Mono:wght@400;700&amp;display=swap" rel="stylesheet"/>
<style>
/* ═══════════════════════════════════════════════════════════
   Tokens. Dark teal ink with market-bright accents; one
   visual world, single theme by choice.
   ═══════════════════════════════════════════════════════════ */
:root{
  color-scheme: dark;
  --ink:#06171C; --ink-2:#0C2630; --ink-3:#17404D; --ink-4:#20525F;
  --paper:#F2FBF9; --paper-dim:#8CB2B8;
  --coral:#FF5A4E; --marigold:#FFC231; --lilac:#B98BFF; --jade:#27E39A;
  --font-display:'Archivo Black','Arial Black',Impact,sans-serif;
  --font-body:'Archivo',system-ui,-apple-system,sans-serif;
  --font-mono:'Chivo Mono',ui-monospace,monospace;
  --gut:16px; --r:16px; --r-sm:11px;
  --tabh:62px;
  --safe-b:env(safe-area-inset-bottom,0px);
}
*,*::before,*::after{box-sizing:border-box}
html{-webkit-text-size-adjust:100%}
body{
  margin:0;min-height:100%;background:var(--ink);color:var(--paper);
  font-family:var(--font-body);font-size:16px;line-height:1.45;
  -webkit-font-smoothing:antialiased;overflow-x:hidden;
  -webkit-tap-highlight-color:transparent;
}
body::before{
  content:"";position:fixed;inset:0;z-index:0;pointer-events:none;
  background:
    radial-gradient(58% 38% at 12% 0%,rgba(185,139,255,.17),transparent 70%),
    radial-gradient(48% 34% at 92% 6%,rgba(255,90,78,.14),transparent 70%),
    radial-gradient(70% 45% at 50% 100%,rgba(39,227,154,.08),transparent 70%);
}
button{font:inherit;color:inherit;cursor:pointer;background:none;border:none}
input,select{font:inherit}
:focus-visible{outline:3px solid var(--marigold);outline-offset:2px}
a{color:var(--jade)}
[hidden]{display:none !important}
.sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}

/* ═══ shell ════════════════════════════════════════════════ */
.band{
  position:relative;z-index:2;background:var(--marigold);color:#1A1205;
  font-size:10.5px;font-weight:700;letter-spacing:.05em;text-transform:uppercase;
  text-align:center;padding:6px 14px;padding-top:calc(6px + env(safe-area-inset-top,0px));
}
.shell{
  position:relative;z-index:1;width:100%;max-width:520px;margin:0 auto;
  padding-bottom:calc(var(--tabh) + var(--safe-b) + 18px);
}

/* ═══ top bar: who you are, what you have ══════════════════ */
.topbar{display:flex;align-items:center;gap:11px;padding:12px var(--gut) 10px}
.mark{font-family:var(--font-display);font-size:17px;letter-spacing:-.02em;line-height:1}
.mark em{color:var(--coral);font-style:normal}

.who{display:flex;align-items:center;gap:10px;min-width:0;margin-right:auto}
.avatar{
  width:38px;height:38px;flex:none;border-radius:50%;display:grid;place-items:center;
  font-family:var(--font-display);font-size:14px;letter-spacing:-.02em;color:#06171C;
  background:linear-gradient(140deg,var(--marigold),var(--coral));
}
.who .t{min-width:0}
.who .hi{font-size:10px;font-weight:700;letter-spacing:.09em;text-transform:uppercase;color:var(--paper-dim);line-height:1.3}
.who .nm{font-size:14px;font-weight:600;line-height:1.25;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}

/* The balance is a button: tapping it is how you reach money. */
.balbtn{
  display:flex;align-items:center;gap:9px;flex:none;
  background:var(--ink-2);border:1px solid var(--ink-3);border-radius:999px;
  padding:7px 13px;transition:border-color .15s,transform .1s;
}
.balbtn:active{transform:scale(.97)}
.balbtn.flash{border-color:var(--jade)}
.balbtn .l{text-align:right}
.balbtn .k{display:block;font-size:9px;font-weight:700;letter-spacing:.09em;text-transform:uppercase;color:var(--paper-dim);line-height:1.2}
.balbtn .v{display:block;font-family:var(--font-mono);font-weight:700;font-size:15px;line-height:1.15;color:var(--marigold);font-variant-numeric:tabular-nums}
.balbtn .c{font-size:11px;color:var(--paper-dim)}
.iconbtn{
  background:var(--ink-2);border:1px solid var(--ink-3);border-radius:999px;
  width:38px;height:38px;flex:none;display:grid;place-items:center;font-size:15px;
}

/* Once signed in, the phone header belongs to the player: the wordmark
   steps aside for the avatar and balance, and comes back on desktop. */
body.in .mark{display:none}
/* Desktop tabs live in the header; the bottom bar is for phones. */
.navdesk{display:none}

/* ═══ alerts ═══════════════════════════════════════════════ */
.alert{margin:0 var(--gut) 11px;border-radius:12px;padding:11px 13px;font-size:13px;line-height:1.45}
.alert.bad{background:rgba(255,90,78,.14);color:#FFB4AE;border:1px solid rgba(255,90,78,.3)}
.alert.good{background:rgba(39,227,154,.12);color:#9BF5D0;border:1px solid rgba(39,227,154,.3)}
.alert.warn{background:rgba(255,194,49,.12);color:#FFE2A0;border:1px solid rgba(255,194,49,.3)}
.alert:empty{display:none}

/* ═══ views ════════════════════════════════════════════════ */
.view{display:none}
.view.on{display:block}

/* ═══ welcome (signed out) ═════════════════════════════════ */
.hero{padding:10px var(--gut) 4px}
.hero .kicker{display:inline-block;font-family:var(--font-mono);font-size:10.5px;font-weight:700;letter-spacing:.14em;text-transform:uppercase;color:var(--lilac);margin-bottom:12px}
.hero h1{font-family:var(--font-display);font-size:clamp(36px,12vw,58px);line-height:.92;letter-spacing:-.032em;margin:0 0 13px;text-wrap:balance}
.hero h1 span{background:linear-gradient(96deg,var(--coral),var(--marigold) 55%,var(--lilac));-webkit-background-clip:text;background-clip:text;color:transparent}
.hero p{margin:0 0 18px;color:var(--paper-dim);font-size:15px;max-width:46ch}
.hero p b{color:var(--paper)}

.steps{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;list-style:none;margin:0 var(--gut) 18px;padding:0}
.steps li{background:var(--ink-2);border:1px solid var(--ink-3);border-radius:var(--r-sm);padding:11px 10px;font-size:12px;line-height:1.3}
.steps b{display:block;font-family:var(--font-mono);font-size:10px;color:var(--lilac);margin-bottom:4px;letter-spacing:.06em}

.range{margin:0 var(--gut) 18px;background:var(--ink-2);border:1px solid var(--ink-3);border-radius:var(--r);padding:15px 16px;display:flex;align-items:center;gap:14px}
.range .fig{font-family:var(--font-display);font-size:clamp(20px,6vw,26px);line-height:1;letter-spacing:-.03em;color:var(--marigold);font-variant-numeric:tabular-nums}
.range .sep{color:var(--ink-4);font-size:20px}
.range .lbl{font-size:11px;letter-spacing:.07em;text-transform:uppercase;color:var(--paper-dim);margin-top:4px}
.range .odds{margin-left:auto;text-align:right;font-family:var(--font-mono);font-size:12px;color:var(--paper-dim);line-height:1.5}
.range .odds b{display:block;color:var(--paper);font-size:14px}

/* ═══ stake bar: the section under the header ══════════════ */
.stakebar{
  display:flex;align-items:center;gap:12px;width:calc(100% - var(--gut)*2);
  margin:4px var(--gut) 14px;padding:13px 15px;text-align:left;
  background:var(--ink-2);border:1px solid var(--ink-3);border-radius:var(--r);
  transition:border-color .15s,transform .1s;
}
.stakebar:active{transform:scale(.99)}
.stakebar.empty{border-color:var(--marigold);border-style:dashed;background:rgba(255,194,49,.06)}
.stakebar .sb-i{
  width:40px;height:40px;flex:none;border-radius:var(--r-sm);display:grid;place-items:center;
  background:var(--ink);border:1px solid var(--ink-3);
  font-family:var(--font-display);font-size:15px;color:var(--marigold);
}
.stakebar.empty .sb-i{color:var(--marigold);border-color:rgba(255,194,49,.4)}
.stakebar .sb-t{min-width:0;flex:1}
.stakebar .sb-k{font-size:9.5px;font-weight:700;letter-spacing:.1em;text-transform:uppercase;color:var(--paper-dim);display:block;line-height:1.3}
.stakebar .sb-m{font-size:14.5px;font-weight:600;line-height:1.3;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.stakebar .sb-m b{font-family:var(--font-mono);color:var(--marigold);font-variant-numeric:tabular-nums}
.stakebar .sb-m i{font-style:normal;color:var(--paper-dim);font-size:13px}
.stakebar .sb-c{flex:none;font-size:11px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:var(--jade)}

/* ═══ game stage ═══════════════════════════════════════════ */
.stage{margin:0 var(--gut);background:var(--ink-2);border:1px solid var(--ink-3);border-radius:20px;padding:16px 14px 18px}
.stage.locked{opacity:.5}
.dots{display:flex;gap:6px;justify-content:center;margin-bottom:14px}
.dot{width:38px;height:5px;border-radius:999px;background:var(--ink-3);transition:background .25s}
.dot.hit{background:var(--jade)}
.dot.miss{background:var(--coral)}
.dot.now{background:var(--paper)}
.tline{text-align:center;font-size:10.5px;letter-spacing:.09em;text-transform:uppercase;color:var(--paper-dim)}
.tline b{font-family:var(--font-mono);font-size:15px;color:var(--paper);letter-spacing:0;font-variant-numeric:tabular-nums}
.readout{
  font-family:var(--font-mono);font-weight:700;font-size:clamp(56px,19vw,86px);line-height:1.02;
  text-align:center;font-variant-numeric:tabular-nums;letter-spacing:-.045em;margin:2px 0 2px;
  transition:color .15s;
}
.readout.hit{color:var(--jade)}
.readout.miss{color:var(--coral)}
.delta{text-align:center;height:18px;margin-bottom:12px;font-family:var(--font-mono);font-size:12px;color:var(--paper-dim);font-variant-numeric:tabular-nums}
.track{position:relative;height:50px;background:var(--ink);border:1px solid var(--ink-3);border-radius:12px;overflow:hidden}
.track .zone{position:absolute;top:0;bottom:0;background:linear-gradient(180deg,rgba(39,227,154,.55),rgba(39,227,154,.2));box-shadow:0 0 16px rgba(39,227,154,.5);min-width:2px}
.track .head{position:absolute;top:-2px;bottom:-2px;left:0;width:3px;background:var(--paper);box-shadow:0 0 12px 2px rgba(242,251,249,.75);will-change:transform}
.track.done .head{background:var(--marigold);box-shadow:0 0 14px 3px rgba(255,194,49,.85)}
.ptr{position:relative;height:10px;margin-top:4px}
.ptr i{position:absolute;top:0;width:0;height:0;margin-left:-5px;border-left:5px solid transparent;border-right:5px solid transparent;border-top:7px solid var(--jade)}
.scale{display:flex;justify-content:space-between;font-family:var(--font-mono);font-size:9.5px;color:var(--paper-dim);margin-top:2px;font-variant-numeric:tabular-nums}

.go{
  width:100%;margin-top:16px;border-radius:var(--r);font-family:var(--font-display);
  font-size:19px;letter-spacing:.02em;text-transform:uppercase;padding:18px 14px;
  background:var(--coral);color:#2A0A07;box-shadow:0 6px 0 #B83228;
  transition:transform .07s,box-shadow .07s,background .18s;
}
.go:active{transform:translateY(4px);box-shadow:0 2px 0 #B83228}
.go:disabled{background:var(--ink-3);color:var(--paper-dim);box-shadow:0 6px 0 #0E2A33}
.go.cash{background:var(--jade);color:#04231A;box-shadow:0 6px 0 #119963}
.go.cash:active{box-shadow:0 2px 0 #119963}
.hint{text-align:center;font-size:11.5px;color:var(--paper-dim);margin-top:10px;min-height:16px;line-height:1.4}

/* ═══ cards, fields, buttons ═══════════════════════════════ */
.sec{display:flex;align-items:baseline;gap:10px;padding:20px var(--gut) 9px}
.sec h2{font-family:var(--font-display);font-size:13.5px;letter-spacing:.01em;margin:0;text-transform:uppercase}
.sec small{margin-left:auto;color:var(--paper-dim);font-size:11.5px;font-family:var(--font-mono)}

.card{margin:0 var(--gut);background:var(--ink-2);border:1px solid var(--ink-3);border-radius:var(--r);padding:16px}
.card + .card{margin-top:10px}
.card h3{font-family:var(--font-display);font-size:12.5px;text-transform:uppercase;letter-spacing:.03em;margin:0 0 12px}
.field{margin-bottom:12px}
.field label{display:block;font-size:10.5px;font-weight:700;letter-spacing:.07em;text-transform:uppercase;color:var(--paper-dim);margin-bottom:5px}
.field input,.field select{
  width:100%;background:var(--ink);border:1px solid var(--ink-3);border-radius:var(--r-sm);
  padding:13px 14px;color:var(--paper);font-size:16px;
}
.field input:focus,.field select:focus{border-color:var(--marigold);outline:none}
.field .fhint{font-size:11.5px;color:var(--paper-dim);margin-top:5px;line-height:1.45}

.btn{width:100%;border-radius:var(--r-sm);padding:14px;font-weight:700;font-size:15px;background:var(--ink-3);color:var(--paper);transition:transform .1s,opacity .15s}
.btn:active{transform:scale(.99)}
.btn-go{background:var(--coral);color:#2A0A07}
.btn-cash{background:var(--jade);color:#04231A}
.btn-ghost{background:transparent;border:1px solid var(--ink-3);color:var(--paper-dim)}
.btn-danger{background:rgba(255,90,78,.18);color:#FFB4AE}
.btn:disabled{opacity:.45}
.btn + .btn{margin-top:9px}
.row2{display:flex;gap:9px}
.row2 .btn{margin-top:0}
.quick{display:flex;gap:7px;flex-wrap:wrap;margin-bottom:12px}
.quick button{flex:1 1 0;min-width:62px;background:var(--ink);border:1px solid var(--ink-3);border-radius:999px;padding:9px 6px;font-family:var(--font-mono);font-size:12.5px;font-weight:700;font-variant-numeric:tabular-nums}
.quick button.on{border-color:var(--marigold);color:var(--marigold)}

.note{font-size:12px;color:var(--paper-dim);margin:10px var(--gut) 0;line-height:1.55}

/* ═══ lists ════════════════════════════════════════════════ */
.rows{list-style:none;margin:0;padding:0;display:flex;flex-direction:column;gap:6px}
.rows li{display:flex;align-items:center;gap:10px;background:var(--ink);border-radius:10px;padding:10px 12px;font-size:12.5px}
.rows .amt{margin-left:auto;font-family:var(--font-mono);font-weight:700;font-variant-numeric:tabular-nums;white-space:nowrap}
.rows .amt.pos{color:var(--jade)}
.rows .amt.neg{color:var(--paper-dim)}
.rows .when{font-family:var(--font-mono);font-size:10.5px;color:var(--paper-dim)}
.pill{font-family:var(--font-mono);font-size:9.5px;font-weight:700;letter-spacing:.05em;text-transform:uppercase;border-radius:999px;padding:2px 7px;background:var(--ink-3);color:var(--paper-dim)}
.pill.ok{background:rgba(39,227,154,.16);color:#9BF5D0}
.pill.no{background:rgba(255,90,78,.16);color:#FFB4AE}
.pill.wait{background:rgba(255,194,49,.14);color:#FFE2A0}
.empty{text-align:center;color:var(--paper-dim);font-size:13px;padding:18px 0}

/* ═══ bottom tab bar (the app buttons) ═════════════════════ */
.tabbar{
  position:fixed;left:0;right:0;bottom:0;z-index:50;
  display:flex;align-items:stretch;
  background:rgba(8,32,40,.93);backdrop-filter:blur(14px);-webkit-backdrop-filter:blur(14px);
  border-top:1px solid var(--ink-3);
  padding-bottom:var(--safe-b);
}
.tabbar .in{display:flex;width:100%;max-width:520px;margin:0 auto}
.tabbar button{
  flex:1;height:var(--tabh);display:flex;flex-direction:column;align-items:center;justify-content:center;gap:3px;
  font-size:10px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;color:var(--paper-dim);
  position:relative;transition:color .15s;
}
.tabbar button .ic{font-size:19px;line-height:1}
.tabbar button.on{color:var(--marigold)}
.tabbar button.on::before{content:"";position:absolute;top:0;left:50%;transform:translateX(-50%);width:26px;height:3px;border-radius:0 0 3px 3px;background:var(--marigold)}
.tabbar .badge{
  position:absolute;top:9px;left:50%;margin-left:5px;min-width:16px;height:16px;border-radius:999px;
  background:var(--coral);color:#2A0A07;font-family:var(--font-mono);font-size:9.5px;font-weight:700;
  display:grid;place-items:center;padding:0 4px;
}

/* ═══ sheets: bottom on phones, centred on desktop ═════════ */
.sheet{position:fixed;inset:0;z-index:70;display:none;align-items:flex-end;justify-content:center;background:rgba(3,11,14,.76);backdrop-filter:blur(5px);-webkit-backdrop-filter:blur(5px)}
.sheet.on{display:flex}
.sheet .inner{
  width:100%;max-width:520px;background:var(--ink-2);border-top:3px solid var(--sc,var(--jade));
  border-radius:20px 20px 0 0;padding:20px var(--gut) calc(18px + var(--safe-b));
  max-height:92vh;overflow-y:auto;animation:rise .26s cubic-bezier(.2,.9,.3,1) both;
}
@keyframes rise{from{transform:translateY(100%)}to{transform:translateY(0)}}
.sheet .grab{width:38px;height:4px;border-radius:999px;background:var(--ink-4);margin:0 auto 14px}
.sheet h3{font-family:var(--font-display);font-size:20px;line-height:1.05;letter-spacing:-.02em;margin:0 0 4px}
.sheet .sub{color:var(--paper-dim);font-size:13px;margin:0 0 16px;line-height:1.5}
.sheet .closer{position:absolute;top:0;right:0;padding:14px}

/* result sheet specifics */
.sheet h3.big-t{font-size:28px;color:var(--sc,var(--jade))}
.sheet .big{font-family:var(--font-display);font-size:34px;line-height:1;color:var(--marigold);font-variant-numeric:tabular-nums;letter-spacing:-.03em;margin:0 0 4px}
.breakdown{list-style:none;margin:12px 0 16px;padding:0;font-size:12.5px}
.breakdown li{display:flex;justify-content:space-between;gap:12px;padding:7px 0;border-bottom:1px solid var(--ink-3)}
.breakdown li:last-child{border-bottom:none;font-weight:700}
.breakdown span:last-child{font-family:var(--font-mono);font-variant-numeric:tabular-nums;white-space:nowrap}

/* ═══ tier picker ══════════════════════════════════════════ */
.tiergrid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:9px}
@media(min-width:420px){.tiergrid{grid-template-columns:repeat(3,minmax(0,1fr))}}
.tier{
  text-align:left;background:var(--ink);border:1px solid var(--ink-3);border-radius:var(--r-sm);
  padding:11px;display:flex;flex-direction:column;gap:1px;transition:transform .12s,border-color .12s;
}
.tier:active{transform:scale(.97)}
.tier:disabled{opacity:.38}
.tier.sel{border-color:var(--marigold);background:rgba(255,194,49,.07)}
.tier .n{font-family:var(--font-mono);font-size:9.5px;font-weight:700;letter-spacing:.1em;text-transform:uppercase;color:var(--lilac)}
.tier .prize{font-family:var(--font-display);font-size:clamp(17px,5.4vw,21px);line-height:1.05;letter-spacing:-.028em;color:var(--marigold);font-variant-numeric:tabular-nums}
.tier .net{font-size:9.5px;color:var(--jade);font-family:var(--font-mono);margin-top:1px}
.tier .meta{display:flex;gap:9px;margin-top:8px;padding-top:7px;border-top:1px solid var(--ink-3);font-size:9.5px;color:var(--paper-dim)}
.tier .meta span{display:flex;flex-direction:column}
.tier .meta b{font-family:var(--font-mono);font-size:11.5px;color:var(--paper);font-variant-numeric:tabular-nums}
.tier.poor .meta b{color:var(--coral)}

/* ═══ fairness / accordions ════════════════════════════════ */
.fair{margin:14px 0 0;background:var(--ink);border-radius:12px;padding:12px}
.fair h4{font-size:10.5px;letter-spacing:.08em;text-transform:uppercase;color:var(--paper-dim);margin:0 0 8px}
.fair dl{margin:0;font-family:var(--font-mono);font-size:10.5px;line-height:1.65}
.fair dt{color:var(--paper-dim)}
.fair dd{margin:0 0 6px;word-break:break-all;color:var(--paper)}

details.acc{margin:10px var(--gut) 0;background:var(--ink-2);border:1px solid var(--ink-3);border-radius:var(--r)}
details.acc summary{list-style:none;cursor:pointer;padding:14px 16px;font-size:13.5px;font-weight:600;display:flex;align-items:center;gap:8px}
details.acc summary::-webkit-details-marker{display:none}
details.acc summary::after{content:"+";margin-left:auto;font-family:var(--font-mono);color:var(--paper-dim)}
details.acc[open] summary::after{content:"\2212"}
details.acc .body{padding:0 16px 16px;font-size:12.5px;color:var(--paper-dim);line-height:1.6}
details.acc .body p{margin:0 0 8px}
details.acc .body p:last-child{margin-bottom:0}
details.acc code{font-family:var(--font-mono);font-size:11.5px;color:var(--jade);background:rgba(39,227,154,.09);padding:1px 5px;border-radius:5px}

footer{padding:22px var(--gut) 0;font-size:11px;color:var(--paper-dim);line-height:1.75;text-align:center}
footer strong{color:var(--paper)}
.spin{display:inline-block;width:13px;height:13px;border:2px solid rgba(255,255,255,.3);border-top-color:#fff;border-radius:50%;animation:sp .7s linear infinite;vertical-align:-2px}
@keyframes sp{to{transform:rotate(360deg)}}

/* ═══════════════════════════════════════════════════════════
   Desktop. The phone layout is the real one; this widens it
   rather than replacing it — same markup, same handlers.
   ═══════════════════════════════════════════════════════════ */
@media(min-width:960px){
  :root{--gut:22px}
  body{font-size:16.5px}
  .shell{max-width:1120px;padding-bottom:36px}
  .topbar{padding:18px var(--gut) 14px;gap:16px}
  .avatar{width:42px;height:42px;font-size:15px}
  .mark{font-size:20px}

  /* Tabs move into the header; the bottom bar is phone-only. */
  .tabbar{display:none}
  .navdesk{display:flex;gap:4px;margin-left:8px}
  .navdesk button{
    display:flex;align-items:center;gap:8px;padding:9px 15px;border-radius:999px;
    font-size:13.5px;font-weight:600;color:var(--paper-dim);transition:background .15s,color .15s;
  }
  .navdesk button:hover{background:var(--ink-2);color:var(--paper)}
  .navdesk button.on{background:var(--ink-3);color:var(--paper)}
  .navdesk .ic{font-size:15px}

  /* Play view becomes two columns: stage left, choices and proof right. */
  .play-grid{display:grid;grid-template-columns:minmax(0,1fr) 352px;gap:22px;align-items:start;padding:0 var(--gut)}
  .play-grid > *{min-width:0}
  .stakebar,.stage,.card,.sec,.note,details.acc{margin-left:0;margin-right:0}
  .stakebar{width:100%}
  body.in .mark{display:block}
  .stage{padding:22px 20px 24px}
  .readout{font-size:clamp(64px,7vw,96px)}
  .track{height:58px}
  .dot{width:52px}

  /* Two-up cards on the wallet, history and account views. */
  .cols{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px;padding:0 var(--gut);align-items:start}
  .cols > .card{margin:0}
  .cols .sec{padding-left:0;padding-right:0;padding-top:0}

  /* Welcome: hero beside the sign-in card. */
  .wel-grid{display:grid;grid-template-columns:minmax(0,1.15fr) 400px;gap:34px;align-items:center;padding:16px var(--gut) 0}
  .wel-grid .hero{padding:0}
  .wel-grid .steps,.wel-grid .range,.wel-grid .card{margin-left:0;margin-right:0}
  .hero h1{font-size:clamp(44px,4.6vw,66px)}

  /* Sheets become centred dialogs. */
  .sheet{align-items:center}
  .sheet .inner{border-radius:20px;border-top-width:3px;max-width:640px;padding:24px 26px;animation:pop .2s ease-out both}
  @keyframes pop{from{opacity:0;transform:scale(.97)}to{opacity:1;transform:scale(1)}}
  .tiergrid{grid-template-columns:repeat(4,minmax(0,1fr))}
  .quick button{flex:0 0 auto;min-width:76px}
}
@media(min-width:1280px){
  .shell{max-width:1200px}
  .play-grid{grid-template-columns:minmax(0,1fr) 380px}
}
@media(prefers-reduced-motion:reduce){*{animation-duration:.01ms !important;transition-duration:.01ms !important}}
</style>
</head>
<body>

<!-- Icon sprite: four line icons, referenced by the tab bar and the
     desktop header nav so there is one copy of each. -->
<svg width="0" height="0" style="position:absolute" aria-hidden="true" focusable="false">
  <symbol id="i-play" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
    <circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="3.3"/>
  </symbol>
  <symbol id="i-wallet" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
    <rect x="3" y="6" width="18" height="13" rx="3"/><path d="M3 10h18"/><circle cx="16.5" cy="14.5" r="1.3"/>
  </symbol>
  <symbol id="i-history" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
    <circle cx="12" cy="12" r="9"/><path d="M12 7.5V12l3 2"/>
  </symbol>
  <symbol id="i-account" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
    <circle cx="12" cy="8.5" r="3.7"/><path d="M4.8 20c.9-3.6 3.8-5.6 7.2-5.6S18.3 16.4 19.2 20"/>
  </symbol>
</svg>

<div class="band">
  <?= GAME_MIN_AGE ?>+ only &middot; play with money you can afford to lose
  <?php if (GAME_LICENCE_NO !== ''): ?>
    <?php /* The licence number carries its own prefix, so no label here. */ ?>
    &middot; <?= h(GAME_LICENCE_NO) ?>
  <?php endif; ?>
</div>

<div class="shell">

  <!-- ══════════════ TOP BAR ══════════════ -->
  <header class="topbar">
    <div class="mark" id="brandmark">NUMBA<em>RUSH</em></div>

    <div class="who" id="who" hidden>
      <div class="avatar" id="av">&mdash;</div>
      <div class="t">
        <span class="hi" id="hi">Welcome back</span>
        <span class="nm" id="nm">&mdash;</span>
      </div>
    </div>

    <nav class="navdesk" id="navdesk" hidden aria-label="Sections">
      <button data-tab="play"><svg class="ic" width="15" height="15"><use href="#i-play"/></svg> Play</button>
      <button data-tab="wallet"><svg class="ic" width="15" height="15"><use href="#i-wallet"/></svg> Wallet</button>
      <button data-tab="history"><svg class="ic" width="15" height="15"><use href="#i-history"/></svg> History</button>
      <button data-tab="account"><svg class="ic" width="15" height="15"><use href="#i-account"/></svg> Account</button>
    </nav>

    <!-- Tapping the balance is how you reach money: top up or withdraw. -->
    <button class="balbtn" id="balbtn" hidden aria-haspopup="dialog">
      <span class="l">
        <span class="k">Balance</span>
        <span class="v">KSh <span id="bal">0</span></span>
      </span>
      <span class="c" aria-hidden="true">&#9662;</span>
    </button>
  </header>

  <div class="alert bad" id="err" role="alert"></div>
  <div class="alert good" id="ok" role="status"></div>

  <!-- ══════════════ WELCOME ══════════════ -->
  <section class="view on" id="v-welcome">
    <div class="wel-grid">
      <div>
        <div class="hero">
          <span class="kicker">Three draws &middot; two to win</span>
          <h1>Pick a stake.<br/><span>Beat the number.</span></h1>
          <p>A number is drawn between <?= GAME_MIN ?> and <?= number_format(GAME_MAX) ?>.
             Land inside the green zone on <b>two of your three draws</b> and your tier pays out.
             Every draw is sealed before you tap, and you can check it yourself afterwards.</p>
        </div>

        <ul class="steps">
          <li><b>01</b>Top up by M-Pesa</li>
          <li><b>02</b>Pick your stake</li>
          <li><b>03</b>Land 2 of 3</li>
        </ul>

        <div class="range">
          <div>
            <div class="fig"><?= $lowTier ? k((int)$lowTier['prize_cents']) : '0' ?></div>
            <div class="lbl">Lowest tier</div>
          </div>
          <div class="sep" aria-hidden="true">&rarr;</div>
          <div>
            <div class="fig"><?= $topTier ? k((int)$topTier['prize_cents']) : '0' ?></div>
            <div class="lbl">Top tier</div>
          </div>
          <div class="odds">
            <b>1 in <?= number_format($P['odds_one_in']) ?></b>
            <?= number_format($P['rtp'] * 100, 2) ?>% RTP
          </div>
        </div>
      </div>

      <div>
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
            <div class="fhint">You must be <?= GAME_MIN_AGE ?> or older. We keep this on record.</div>
          </div>
          <button class="btn btn-go" id="btn-auth">Sign in</button>
          <button class="btn btn-ghost" id="btn-toggle-auth">Create an account</button>
        </div>
        <p class="note">
          Stakes are taken from your <?= h(GAME_NAME) ?> balance, which you top up by M-Pesa.
          Prizes are paid before <?= (int)round(GAME_WHT_RATE * 100) ?>% withholding tax; each tier
          below shows both figures.
        </p>
      </div>
    </div>

    <div class="sec"><h2>What you can win</h2><small>1 in <?= number_format($P['odds_one_in']) ?> each</small></div>
    <div class="card">
      <div class="tiergrid" id="tiers-preview">
        <?php foreach ($tiers as $t): ?>
          <div class="tier">
            <div class="n">Tier <?= (int)$t['id'] ?></div>
            <div class="prize"><?= k((int)$t['prize_cents']) ?></div>
            <div class="net">you get <?= k((int)$t['net_cents']) ?></div>
            <div class="meta">
              <span><b><?= k((int)$t['stake_cents']) ?></b>stake</span>
              <span><b>1:<?= number_format($P['odds_one_in']) ?></b>odds</span>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </div>

    <details class="acc">
      <summary>How the draw works, and why it is fair</summary>
      <div class="body">
        <p>Before your first draw the server picks a secret seed and shows you only its
        fingerprint, <code>SHA-256(seed)</code>. All three draws are already fixed at that moment.</p>
        <p>When the round ends the seed itself is revealed. You can recompute every target and
        every landed number from it and check they match what you were shown:
        <code>HMAC-SHA256(seed, "client:nonce:i:target")</code>, first 52 bits, modulo the range.</p>
        <p><strong>Tapping does not influence the result.</strong> The counter animation shows you a
        number that was already decided. Tapping sooner or later changes nothing &mdash; this is a
        game of chance, not reflexes.</p>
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
        <p>If gambling stops being fun, stop. Free, confidential help in Kenya: call the Ministry
        of Health helpline on <strong>719</strong>, or use self-exclusion on your account screen.</p>
      </div>
    </details>

    <footer>
      <?php if (GAME_OPERATOR !== ''): ?><strong><?= h(GAME_OPERATOR) ?></strong><br/><?php endif; ?>
      <?php if (GAME_LICENCE_NO !== ''): ?>Licensed by the BCLB, licence <strong><?= h(GAME_LICENCE_NO) ?></strong>.<br/><?php endif; ?>
      Strictly <?= GAME_MIN_AGE ?>+. Gambling involves risk &mdash; never stake money you need.
    </footer>
  </section>

  <!-- ══════════════ PLAY ══════════════ -->
  <section class="view" id="v-play">
    <div class="play-grid">
      <div>
        <!-- The stake section, directly under the header. Tapping it opens
             the tier picker; it also reports what is currently selected. -->
        <button class="stakebar empty" id="stakebar" aria-haspopup="dialog">
          <span class="sb-i" id="sb-i" aria-hidden="true">?</span>
          <span class="sb-t">
            <span class="sb-k" id="sb-k">Your stake</span>
            <span class="sb-m" id="sb-m">Choose a stake level</span>
          </span>
          <span class="sb-c" id="sb-c">Pick</span>
        </button>

        <div class="stage locked" id="stage">
          <div class="dots" id="dots"><div class="dot now"></div><div class="dot"></div><div class="dot"></div></div>
          <div class="tline">Zone <b id="p-target">&mdash;</b> &nbsp;&plusmn;<?= (int)$P['tolerance'] ?></div>
          <div class="readout" id="read"><?= str_pad((string)GAME_MIN, 4, '0', STR_PAD_LEFT) ?></div>
          <div class="delta" id="delta"></div>
          <div class="track" id="track"><div class="zone" id="zone"></div><div class="head" id="head"></div></div>
          <div class="ptr"><i id="ptr"></i></div>
          <div class="scale">
            <span><?= GAME_MIN ?></span><span>500</span><span>1,000</span><span>1,500</span><span><?= number_format(GAME_MAX) ?></span>
          </div>
          <button class="go" id="btn-draw">Choose a stake</button>
          <div class="hint" id="p-hint">Pick a stake level above to begin.</div>
        </div>
      </div>

      <aside>
        <div class="card" id="stakecard">
          <h3>This round</h3>
          <ul class="breakdown" id="round-break" style="margin:0">
            <li><span>Stake</span><span id="rb-stake">&mdash;</span></li>
            <li><span>If you win</span><span id="rb-prize">&mdash;</span></li>
            <li><span>After <?= (int)round(GAME_WHT_RATE * 100) ?>% tax</span><span id="rb-net">&mdash;</span></li>
            <li><span>Chance</span><span>1 in <?= number_format($P['odds_one_in']) ?></span></li>
          </ul>
          <button class="btn btn-ghost" id="btn-change" style="margin-top:12px">Change stake</button>
        </div>

        <details class="acc">
          <summary>Is this fair?</summary>
          <div class="body">
            <p>Every draw in a round is fixed <em>before</em> you tap, and the seed that produced
            them is published when the round ends. <strong>Tapping does not influence the
            result.</strong></p>
            <p>Zone width <code>&plusmn;<?= (int)$P['tolerance'] ?></code> of
            <?= number_format($P['span']) ?> &rarr; <code>1 in <?= number_format($P['odds_one_in']) ?></code>,
            <code><?= number_format($P['rtp'] * 100, 2) ?>%</code> RTP.</p>
          </div>
        </details>

        <details class="acc">
          <summary>Staying in control</summary>
          <div class="body">
            <p>Daily deposit limits and self-exclusion are on your account screen. Help in Kenya:
            Ministry of Health helpline <strong>719</strong>.</p>
          </div>
        </details>

        <footer>
          <?php if (GAME_LICENCE_NO !== ''): ?>Licence <strong><?= h(GAME_LICENCE_NO) ?></strong> &middot; <?php endif; ?>
          <?= GAME_MIN_AGE ?>+ only
        </footer>
      </aside>
    </div>
  </section>

  <!-- ══════════════ WALLET ══════════════ -->
  <section class="view" id="v-wallet">
    <div class="sec"><h2>Wallet</h2><small>Available <span id="w-avail">0</span></small></div>
    <div class="cols">
      <div>
        <div class="card" id="card-topup">
          <h3>Top up</h3>
          <?php if (!$depositsOn): ?>
            <div class="alert warn" style="margin:0 0 12px">
              Top-ups are not switched on yet &mdash; the game till still needs its Daraja credentials.
            </div>
          <?php endif; ?>
          <div class="quick" id="dep-quick">
            <?php foreach ([50, 100, 200, 500] as $amt):
              if ($amt * 100 < GAME_MIN_DEPOSIT_CENTS || $amt * 100 > GAME_MAX_DEPOSIT_CENTS) continue; ?>
              <button type="button" data-amt="<?= $amt ?>"><?= $amt ?></button>
            <?php endforeach; ?>
          </div>
          <div class="field">
            <label for="f-dep">Amount (KSh)</label>
            <input id="f-dep" type="number" inputmode="numeric" min="<?= (int)(GAME_MIN_DEPOSIT_CENTS/100) ?>"
                   max="<?= (int)(GAME_MAX_DEPOSIT_CENTS/100) ?>" step="1" value="<?= (int)(GAME_MIN_DEPOSIT_CENTS/100) ?>"/>
            <div class="fhint">KSh <?= k(GAME_MIN_DEPOSIT_CENTS) ?> to <?= k(GAME_MAX_DEPOSIT_CENTS) ?> per top-up.
              We send an M-Pesa prompt to your number &mdash; enter your M-Pesa PIN on the handset.</div>
          </div>
          <button class="btn btn-cash" id="btn-dep" <?= $depositsOn ? '' : 'disabled' ?>>Send M-Pesa prompt</button>
          <div class="hint" id="dep-status"></div>
        </div>
      </div>

      <div>
        <div class="card" id="card-withdraw">
          <h3>Withdraw</h3>
          <div class="field">
            <label for="f-wd">Amount (KSh)</label>
            <input id="f-wd" type="number" inputmode="numeric" min="<?= (int)(GAME_MIN_WITHDRAWAL_CENTS/100) ?>" step="1"
                   value="<?= (int)(GAME_MIN_WITHDRAWAL_CENTS/100) ?>"/>
            <div class="fhint">Minimum KSh <?= k(GAME_MIN_WITHDRAWAL_CENTS) ?>, paid to your registered
              M-Pesa number. KSh <?= k(GAME_WITHDRAWAL_REVIEW_CENTS) ?> or more is checked by a person
              first, which can take a few hours.</div>
          </div>
          <button class="btn btn-cash" id="btn-wd">Withdraw</button>
          <div class="hint" id="wd-status"></div>
        </div>

        <div class="card">
          <h3>Withdrawals</h3>
          <ul class="rows" id="wd-list"><li class="empty">None yet.</li></ul>
        </div>
      </div>
    </div>
  </section>

  <!-- ══════════════ HISTORY ══════════════ -->
  <section class="view" id="v-history">
    <div class="sec"><h2>History</h2></div>
    <div class="cols">
      <div>
        <div class="sec" style="padding-top:0"><h2 style="font-size:12px">Rounds</h2></div>
        <div class="card"><ul class="rows" id="round-list"><li class="empty">No rounds yet.</li></ul></div>
      </div>
      <div>
        <div class="sec" style="padding-top:0"><h2 style="font-size:12px">Money in and out</h2></div>
        <div class="card"><ul class="rows" id="statement"><li class="empty">Nothing yet.</li></ul></div>
      </div>
    </div>
    <p class="note">Tap a round to re-check its fairness proof. Every settled round keeps its seed.</p>
  </section>

  <!-- ══════════════ ACCOUNT ══════════════ -->
  <section class="view" id="v-account">
    <div class="sec"><h2>Account</h2><small id="a-phone"></small></div>
    <div class="cols">
      <div>
        <div class="card">
          <h3>Who you are</h3>
          <ul class="breakdown" style="margin:0">
            <li><span>M-Pesa number</span><span id="a-msisdn">&mdash;</span></li>
            <li><span>ID verified</span><span id="a-kyc">&mdash;</span></li>
            <li><span>Held for withdrawals</span><span id="a-locked">&mdash;</span></li>
          </ul>
          <p class="fhint" style="margin-top:10px">Your ID must be verified before a withdrawal can
            be paid. Contact support with your ID to get that done.</p>
        </div>

        <div class="card">
          <h3>Daily deposit limit</h3>
          <div class="field">
            <label for="f-cap">Most I can deposit per day (KSh)</label>
            <input id="f-cap" type="number" inputmode="numeric" min="0" step="100" value="0"/>
            <div class="fhint" id="cap-used"></div>
          </div>
          <button class="btn" id="btn-cap">Save limit</button>
        </div>
      </div>

      <div>
        <div class="card">
          <h3>Change PIN</h3>
          <div class="field"><label for="f-oldpin">Current PIN</label>
            <input id="f-oldpin" type="password" inputmode="numeric" maxlength="6" autocomplete="current-password"/></div>
          <div class="field"><label for="f-newpin">New PIN</label>
            <input id="f-newpin" type="password" inputmode="numeric" maxlength="6" autocomplete="new-password"/></div>
          <button class="btn" id="btn-pin">Update PIN</button>
        </div>

        <div class="card">
          <h3>Take a break</h3>
          <p class="fhint" style="margin:0 0 12px">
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
          <button class="btn btn-danger" id="btn-excl">Self-exclude</button>
        </div>

        <div class="card"><button class="btn btn-ghost" id="btn-out">Sign out</button></div>
      </div>
    </div>

    <footer>
      <?php if (GAME_OPERATOR !== ''): ?><strong><?= h(GAME_OPERATOR) ?></strong><br/><?php endif; ?>
      <?php if (GAME_LICENCE_NO !== ''): ?>Licence <strong><?= h(GAME_LICENCE_NO) ?></strong>.<br/><?php endif; ?>
      Help in Kenya: Ministry of Health helpline <strong>719</strong>.
    </footer>
  </section>
</div>

<!-- ══════════════ APP BUTTONS (mobile) ══════════════ -->
<nav class="tabbar" id="tabbar" hidden aria-label="Sections">
  <div class="in">
    <button data-tab="play"><span class="ic"><svg width="20" height="20"><use href="#i-play"/></svg></span>Play</button>
    <button data-tab="wallet"><span class="ic"><svg width="20" height="20"><use href="#i-wallet"/></svg></span>Wallet</button>
    <button data-tab="history"><span class="ic"><svg width="20" height="20"><use href="#i-history"/></svg></span>History</button>
    <button data-tab="account"><span class="ic"><svg width="20" height="20"><use href="#i-account"/></svg></span>Account</button>
  </div>
</nav>

<!-- ══════════════ MONEY SHEET (tap the balance) ══════════════ -->
<div class="sheet" id="sh-money" role="dialog" aria-modal="true" aria-labelledby="m-title" hidden>
  <div class="inner" style="--sc:var(--marigold)">
    <div class="grab"></div>
    <h3 id="m-title">Your money</h3>
    <p class="sub">Top up by M-Pesa to play. Withdraw whenever your balance allows.</p>
    <ul class="breakdown">
      <li><span>Balance</span><span id="m-bal">&mdash;</span></li>
      <li><span>Available to stake</span><span id="m-avail">&mdash;</span></li>
      <li id="m-locked-row" hidden><span>Held for a withdrawal</span><span id="m-locked">&mdash;</span></li>
    </ul>
    <div class="row2">
      <button class="btn btn-cash" id="m-topup">Top up</button>
      <button class="btn btn-ghost" id="m-withdraw">Withdraw</button>
    </div>
    <button class="btn btn-ghost" id="m-close" style="margin-top:9px">Close</button>
  </div>
</div>

<!-- ══════════════ TIER PICKER ══════════════ -->
<div class="sheet" id="sh-tiers" role="dialog" aria-modal="true" aria-labelledby="t-title" hidden>
  <div class="inner" style="--sc:var(--lilac)">
    <div class="grab"></div>
    <h3 id="t-title">Choose your stake</h3>
    <p class="sub">
      The stake comes off your balance the moment the round starts. Prizes are shown before
      <?= (int)round(GAME_WHT_RATE * 100) ?>% withholding tax, with the amount that reaches your
      wallet underneath. Every tier has the same <?= number_format($P['odds_one_in']) ?>-to-1 chance.
    </p>
    <div class="alert warn" id="t-poor" style="margin:0 0 12px" hidden></div>
    <div class="tiergrid" id="tiers">
      <?php foreach ($tiers as $t): ?>
        <button class="tier" type="button"
                data-tier="<?= (int)$t['id'] ?>"
                data-stake="<?= (int)$t['stake_cents'] ?>"
                data-prize="<?= (int)$t['prize_cents'] ?>"
                data-net="<?= (int)$t['net_cents'] ?>">
          <span class="n">Tier <?= (int)$t['id'] ?></span>
          <span class="prize"><?= k((int)$t['prize_cents']) ?></span>
          <span class="net">you get <?= k((int)$t['net_cents']) ?></span>
          <span class="meta">
            <span><b><?= k((int)$t['stake_cents']) ?></b>stake</span>
            <span><b>1:<?= number_format($P['odds_one_in']) ?></b>odds</span>
          </span>
        </button>
      <?php endforeach; ?>
    </div>
    <button class="btn btn-ghost" id="t-close" style="margin-top:14px">Close</button>
  </div>
</div>

<!-- ══════════════ RESULT ══════════════ -->
<div class="sheet" id="sheet" role="dialog" aria-modal="true" aria-labelledby="r-title" hidden>
  <div class="inner" id="r-inner">
    <div class="grab"></div>
    <h3 class="big-t" id="r-title">No win</h3>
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
      <button class="btn btn-ghost" id="r-lobby">Done</button>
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
const MIN_DEP = <?= (int)GAME_MIN_DEPOSIT_CENTS ?>;

const $  = id => document.getElementById(id);
const $$ = sel => Array.from(document.querySelectorAll(sel));
const money = c => Number(c / 100).toLocaleString('en-KE', {maximumFractionDigits: 0});
const ksh   = c => 'KSh ' + money(c);
const pad4  = n => String(n).padStart(4, '0');
const num   = n => Number(n).toLocaleString('en-KE');

/* ── state ───────────────────────────────────────────────────
   phase drives the one big button, so there is never a moment
   where its label and what the tap does disagree.
     none     no stake chosen
     ready    stake chosen, no round started
     poor     stake chosen but the balance will not cover it
     drawing  round open, draws remaining
     settling waiting on the server
   ──────────────────────────────────────────────────────────── */
const S = {
  csrf: '', player: null, mode: 'login', tab: 'play', phase: 'none',
  tier: null, stake: 0, prize: 0, net: 0,
  round: null, index: 0, results: [], depPoll: null,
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
  const res = await fetch(API + '/' + file, opt);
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
  const box   = good ? $('ok') : $('err');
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

/* ── sheets ──────────────────────────────────────────────── */
function openSheet(id) {
  const s = $(id);
  s.hidden = false;
  s.classList.add('on');
  document.body.style.overflow = 'hidden';
}
function closeSheet(id) {
  const s = $(id);
  s.classList.remove('on');
  s.hidden = true;
  if (!$$('.sheet.on').length) document.body.style.overflow = '';
}
$$('.sheet').forEach(s => {
  s.addEventListener('click', e => { if (e.target === s) closeSheet(s.id); });
});
document.addEventListener('keydown', e => {
  if (e.key === 'Escape') $$('.sheet.on').forEach(s => closeSheet(s.id));
});

/* ── tabs ────────────────────────────────────────────────── */
function goTab(name) {
  S.tab = name;
  $$('.view').forEach(v => v.classList.toggle('on', v.id === 'v-' + name));
  $$('[data-tab]').forEach(b => b.classList.toggle('on', b.dataset.tab === name));
  window.scrollTo(0, 0);
  if (name === 'wallet')  { loadWithdrawals(); }
  if (name === 'history') { loadStatement(); loadRounds(); }
}
$$('[data-tab]').forEach(b => b.addEventListener('click', () => { clearSay(); goTab(b.dataset.tab); }));

/* ── session ─────────────────────────────────────────────── */
function initials(p) {
  const n = (p.display_name || '').trim();
  if (n) return n.split(/\s+/).slice(0, 2).map(w => w[0]).join('').toUpperCase();
  return (p.msisdn_masked || '').slice(-2) || 'NR';
}

function paintPlayer(p) {
  S.player = p;
  const inGame = !!p;

  document.body.classList.toggle('in', inGame);
  $('who').hidden     = !inGame;
  $('balbtn').hidden  = !inGame;
  $('navdesk').hidden = !inGame;
  $('tabbar').hidden  = !inGame;

  if (!inGame) {
    S.phase = 'none'; S.tier = null; S.round = null;
    goTab('welcome');
    return;
  }

  $('av').textContent      = initials(p);
  $('nm').textContent      = p.display_name || p.msisdn_masked;
  $('bal').textContent     = money(p.balance_cents);
  $('w-avail').textContent = money(p.available_cents);
  $('a-phone').textContent  = p.msisdn_masked;
  $('a-msisdn').textContent = p.msisdn_masked;
  $('a-kyc').textContent    = p.kyc_status === 'verified' ? 'Yes' : 'Not yet';
  $('a-locked').textContent = ksh(p.locked_cents);
  $('m-bal').textContent    = ksh(p.balance_cents);
  $('m-avail').textContent  = ksh(p.available_cents);
  $('m-locked').textContent = ksh(p.locked_cents);
  $('m-locked-row').hidden  = !Number(p.locked_cents);
  $('f-cap').value = Math.round(p.daily_cap_cents / 100);
  $('cap-used').textContent =
    'Deposited today: ' + ksh(p.deposited_today_cents) + ' of ' + ksh(p.daily_cap_cents) +
    '. Lowering applies now; raising takes 24 hours.';

  paintTierAffordability();
  paintStake();

  if (p.self_excluded) {
    say('Your account is self-excluded until ' + p.self_excluded_until +
        '. You can still withdraw your balance.');
  }
  if (p.kyc_status !== 'verified') {
    $('btn-wd').disabled = true;
    $('wd-status').textContent = 'Your ID needs verifying before you can withdraw.';
  } else {
    $('btn-wd').disabled = false;
  }
}

async function refresh() {
  const r = await call('session.php?action=me');
  paintPlayer(r.signed_in ? r.player : null);
  return r;
}

/* ── stake selection ─────────────────────────────────────── */
function avail() { return S.player ? Number(S.player.available_cents) : 0; }

function paintTierAffordability() {
  let cheapest = null;
  $$('#tiers .tier').forEach(b => {
    const stake = Number(b.dataset.stake);
    const can   = avail() >= stake;
    b.disabled  = !can;
    b.classList.toggle('poor', !can);
    b.classList.toggle('sel', S.tier === Number(b.dataset.tier));
    if (can && (cheapest === null || stake < cheapest)) cheapest = stake;
  });
  const warn = $('t-poor');
  if (cheapest === null) {
    warn.hidden = false;
    warn.textContent = 'Your balance does not cover any stake yet. Top up from ' +
                       ksh(MIN_DEP) + ' to play.';
  } else {
    warn.hidden = true;
  }
}

function paintStake() {
  const bar = $('stakebar');
  if (!S.tier) {
    bar.classList.add('empty');
    $('sb-i').textContent = '?';
    $('sb-k').textContent = 'Your stake';
    $('sb-m').textContent = 'Choose a stake level';
    $('sb-c').textContent = 'Pick';
    $('rb-stake').textContent = '—';
    $('rb-prize').textContent = '—';
    $('rb-net').textContent   = '—';
    $('stage').classList.add('locked');
    setPhase('none');
    return;
  }
  bar.classList.remove('empty');
  $('sb-i').textContent = String(S.tier);
  $('sb-k').textContent = 'Tier ' + S.tier;
  $('sb-m').innerHTML   = '<b>' + ksh(S.stake) + '</b> <i>to win</i> <b>' + money(S.prize) + '</b>';
  $('sb-c').textContent = 'Change';
  $('rb-stake').textContent = ksh(S.stake);
  $('rb-prize').textContent = ksh(S.prize);
  $('rb-net').textContent   = ksh(S.net);
  $('stage').classList.remove('locked');

  if (S.round) return;                     // mid-round: phase is managed there
  setPhase(avail() >= S.stake ? 'ready' : 'poor');
}

function selectTier(el) {
  S.tier  = Number(el.dataset.tier);
  S.stake = Number(el.dataset.stake);
  S.prize = Number(el.dataset.prize);
  S.net   = Number(el.dataset.net);
  paintTierAffordability();
  paintStake();
  closeSheet('sh-tiers');
  goTab('play');
}
$$('#tiers .tier').forEach(b => b.addEventListener('click', () => selectTier(b)));

function openTiers() {
  if (!S.player) { goTab('welcome'); $('f-phone').focus(); return; }
  if (S.round)   { say('Finish this round first.'); return; }
  paintTierAffordability();
  openSheet('sh-tiers');
}
$('stakebar').addEventListener('click', openTiers);
$('btn-change').addEventListener('click', openTiers);
$('t-close').addEventListener('click', () => closeSheet('sh-tiers'));

/* ── the one big button ──────────────────────────────────── */
function setPhase(p, label, hint) {
  S.phase = p;
  const btn = $('btn-draw');
  btn.classList.remove('cash');
  btn.disabled = false;
  switch (p) {
    case 'none':
      btn.textContent = 'Choose a stake';
      $('p-hint').textContent = 'Pick a stake level above to begin.';
      break;
    case 'poor':
      btn.textContent = 'Top up to play';
      btn.classList.add('cash');
      $('p-hint').textContent = 'Tier ' + S.tier + ' needs ' + ksh(S.stake) +
                                '. You have ' + ksh(avail()) + ' available.';
      break;
    case 'ready':
      btn.textContent = 'Stake ' + ksh(S.stake);
      $('p-hint').textContent = ksh(S.stake) + ' comes off your balance when the round starts.';
      break;
    case 'drawing':
      btn.textContent = label || ('Draw ' + (S.index + 1));
      $('p-hint').textContent = hint || 'The result is already sealed. Your tap just reveals it.';
      break;
    case 'settling':
      btn.textContent = 'Settling…';
      btn.disabled = true;
      $('p-hint').textContent = hint || '';
      break;
  }
}

$('btn-draw').addEventListener('click', () => {
  if (S.phase === 'none')    return openTiers();
  if (S.phase === 'poor')    return openMoney();
  if (S.phase === 'ready')   return startRound();
  if (S.phase === 'drawing') return drawOne();
});

/* ── round lifecycle ─────────────────────────────────────── */
function resetStage() {
  $('p-target').textContent = '—';
  $('read').textContent = pad4(MIN);
  $('read').className   = 'readout';
  $('delta').textContent = '';
  $('zone').style.width = '0%';
  $('ptr').style.left   = '-99px';
  $('head').style.transform = 'translateX(0px)';
  $('track').classList.remove('done');
}

function flashBalance() {
  $('balbtn').classList.add('flash');
  setTimeout(() => $('balbtn').classList.remove('flash'), 1000);
}

async function startRound() {
  clearSay();
  if (!S.player) { goTab('welcome'); return; }
  if (!S.tier)   { return openTiers(); }

  const btn = $('btn-draw');
  busy(btn, true, 'Starting');
  try {
    const r = await call('round.php', {
      action: 'commit',
      tier_id: S.tier,
      client_seed: Math.random().toString(36).slice(2, 12),
    });
    S.round = r.round; S.index = 0; S.results = [];
    resetStage(); paintDots();

    // Show the deduction landing: the balance is the thing that just moved.
    $('bal').textContent = money(r.round.balance_cents);
    if (S.player) {
      S.player.balance_cents   = r.round.balance_cents;
      S.player.available_cents = Math.max(0, r.round.balance_cents - Number(S.player.locked_cents));
    }
    flashBalance();

    busy(btn, false);
    setPhase('drawing', 'Draw 1', ksh(S.stake) + ' staked. All three draws are already sealed.');
  } catch (e) {
    busy(btn, false);
    say(e.message);
    await refresh().catch(() => {});
  }
}

function paintDots() {
  Array.from($('dots').children).forEach((d, i) => {
    d.className = 'dot' + (
      i < S.results.length ? (S.results[i].hit ? ' hit' : ' miss')
      : (i === S.results.length && S.results.length < DRAWS ? ' now' : '')
    );
  });
}

/* Spins the counter and lands it exactly on the number the server already
   decided. Presentation only — nothing here affects the outcome. */
function spinTo(landed, ms) {
  return new Promise(resolve => {
    const trackW = $('track').clientWidth;
    const start  = MIN + Math.floor(Math.random() * SPAN);
    const dist   = 3 * SPAN + ((landed - start + SPAN) % SPAN);
    const t0     = performance.now();

    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
      place(landed, trackW); resolve(); return;
    }
    (function frame(now) {
      const p = Math.min(1, (now - t0) / ms);
      const e = 1 - Math.pow(1 - p, 3);
      place(MIN + ((start - MIN + Math.round(dist * e)) % SPAN), trackW);
      if (p < 1) requestAnimationFrame(frame);
      else { place(landed, trackW); resolve(); }
    })(t0);
  });
}
function place(v, trackW) {
  $('read').textContent = pad4(v);
  $('head').style.transform = 'translateX(' + ((v - MIN) / SPAN * (trackW || 1)) + 'px)';
}

function paintZone(target) {
  $('p-target').textContent = num(target);
  $('zone').style.left  = ((target - TOL - MIN) / SPAN * 100) + '%';
  $('zone').style.width = ((2 * TOL + 1) / SPAN * 100) + '%';
  $('ptr').style.left   = ((target - MIN) / SPAN * 100) + '%';
}

async function drawOne() {
  const btn = $('btn-draw');
  if (!S.round) return;
  btn.disabled = true;

  try {
    const r = await call('round.php', {
      action: 'draw', round_id: S.round.round_id, index: S.index,
    });
    const d = r.draw;

    // Zone first, so the number lands against a visible target.
    paintZone(d.target);
    $('read').className = 'readout';
    $('delta').textContent = '';
    $('track').classList.remove('done');

    await spinTo(d.landed, 1500);

    $('read').className = 'readout ' + (d.hit ? 'hit' : 'miss');
    $('delta').textContent = d.hit
      ? 'IN THE ZONE — ' + d.delta + ' from centre'
      : 'OUTSIDE — ' + num(d.delta) + ' off';
    $('track').classList.add('done');
    try { navigator.vibrate && navigator.vibrate(d.hit ? 40 : 15); } catch (_) {}

    S.results.push(d);
    S.index++;
    paintDots();

    const hits = S.results.filter(x => x.hit).length;
    const left = DRAWS - S.index;

    if (hits >= NEED || hits + left < NEED || S.index >= DRAWS) {
      setPhase('settling');
      setTimeout(settle, 850);
      return;
    }
    setPhase('drawing', 'Draw ' + (S.index + 1),
             hits + ' of ' + NEED + ' needed — ' + left + ' to go');
  } catch (e) {
    say(e.message);
    S.round = null;
    paintStake();
    await refresh().catch(() => {});
  }
}

/* ── settlement ──────────────────────────────────────────── */
function fillResult(res, draws) {
  const won = !!Number(res.won);
  $('r-inner').style.setProperty('--sc', won ? 'var(--jade)' : 'var(--coral)');
  $('r-title').textContent = won ? 'You won' : 'No win';
  $('r-sub').textContent = won
    ? res.hits + ' of ' + DRAWS + ' landed in the zone.'
    : (Number(res.hits) === 1 ? 'One landed. Two were needed.' : 'None landed this time.');
  $('r-big').textContent = won
    ? '+ ' + ksh(res.net_payout_cents)
    : '− ' + ksh(res.stake_cents);
  $('r-big').style.color = won ? 'var(--marigold)' : 'var(--paper-dim)';

  const line = (a, b) => '<li><span>' + a + '</span><span>' + b + '</span></li>';
  $('r-break').innerHTML = won
    ? line('Prize', ksh(res.prize_cents)) +
      line('Withholding tax', '− ' + ksh(res.wht_cents)) +
      line('Paid to your wallet', ksh(res.net_payout_cents))
    : (draws && draws.length
        ? draws.map((d, i) => line('Draw ' + (i + 1) + ' &middot; zone ' + num(d.target),
            num(d.landed) + (d.hit ? ' &#10003;' : ' (' + num(d.delta) + ' off)'))).join('')
        : line('Stake', ksh(res.stake_cents)) +
          line('Landed in zone', res.hits + ' of ' + DRAWS));

  $('r-hash').textContent  = res.server_seed_hash || '—';
  $('r-seed').textContent  = res.server_seed || 'not released';
  $('r-nonce').textContent = (res.client_seed || '—') + ' · #' + (res.nonce || '—');
  $('r-verdict').textContent = '';
  $('btn-verify').dataset.round = res.round_id || res.id;
}

async function settle() {
  try {
    const r   = await call('round.php', {action: 'settle', round_id: S.round.round_id});
    const res = r.result;

    fillResult(res, res.draws);
    $('bal').textContent = money(res.balance_cents);
    $('r-again').textContent = 'Play again · ' + ksh(S.stake);
    openSheet('sheet');
    if (res.won) { try { navigator.vibrate && navigator.vibrate([40,60,40,60,90]); } catch (_) {} }

    S.round = null;
    await refresh().catch(() => {});
    paintStake();
    loadStatement();
    loadRounds();
  } catch (e) {
    say(e.message);
    S.round = null;
    paintStake();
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

$('r-lobby').addEventListener('click', () => {
  closeSheet('sheet');
  S.results = []; S.index = 0;
  resetStage(); paintDots();
});
$('r-again').addEventListener('click', () => {
  closeSheet('sheet');
  S.results = []; S.index = 0;
  resetStage(); paintDots(); paintStake();
  if (S.phase === 'ready') startRound();
});

/* ── money sheet ─────────────────────────────────────────── */
function openMoney() {
  if (!S.player) { goTab('welcome'); return; }
  openSheet('sh-money');
}
$('balbtn').addEventListener('click', openMoney);
$('m-close').addEventListener('click', () => closeSheet('sh-money'));
$('m-topup').addEventListener('click', () => {
  closeSheet('sh-money');
  goTab('wallet');
  $('card-topup').scrollIntoView({block: 'center', behavior: 'smooth'});
});
$('m-withdraw').addEventListener('click', () => {
  closeSheet('sh-money');
  goTab('wallet');
  $('card-withdraw').scrollIntoView({block: 'center', behavior: 'smooth'});
});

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

async function doAuth() {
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
    goTab('play');
    say(r.message, true);
    loadStatement();
  } catch (e) {
    say(e.message);
  } finally { busy(btn, false); }
}
$('btn-auth').addEventListener('click', doAuth);
$('f-pin').addEventListener('keydown', e => { if (e.key === 'Enter') doAuth(); });

$('btn-out').addEventListener('click', async () => {
  try { await call('session.php', {action: 'logout'}); } catch (_) {}
  paintPlayer(null);
  await refresh().catch(() => {});
  say('Signed out.', true);
});

/* ── deposit ─────────────────────────────────────────────── */
$$('#dep-quick button').forEach(b => b.addEventListener('click', () => {
  $('f-dep').value = b.dataset.amt;
  $$('#dep-quick button').forEach(x => x.classList.toggle('on', x === b));
}));

$('btn-dep').addEventListener('click', async () => {
  const btn = $('btn-dep');
  const amt = Math.round(Number($('f-dep').value));
  clearSay();
  if (!Number.isFinite(amt) || amt <= 0) { $('dep-status').textContent = 'Enter an amount.'; return; }

  busy(btn, true, 'Sending');
  $('dep-status').textContent = '';
  try {
    const r = await call('wallet.php', {action: 'deposit', amount_cents: amt * 100});
    $('dep-status').textContent = r.message;
    pollDeposit(r.deposit_id, 0);
  } catch (e) {
    $('dep-status').textContent = e.message;
  } finally { busy(btn, false); }
});

/* M-Pesa confirms out of band, so poll until it lands or the prompt expires. */
function pollDeposit(id, tries) {
  clearTimeout(S.depPoll);
  if (tries > 30) {
    $('dep-status').textContent = 'No confirmation yet. Check your M-Pesa messages.';
    return;
  }
  S.depPoll = setTimeout(async () => {
    try {
      const r = await call('wallet.php?action=deposit_status&deposit_id=' + id);
      const d = r.deposit;
      if (d.status === 'success') {
        $('dep-status').textContent = 'Received. Receipt ' + d.mpesa_receipt + '.';
        await refresh();
        flashBalance();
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
  const amt = Math.round(Number($('f-wd').value));
  clearSay();
  if (!Number.isFinite(amt) || amt <= 0) { $('wd-status').textContent = 'Enter an amount.'; return; }

  busy(btn, true, 'Sending');
  try {
    const r = await call('wallet.php', {action: 'withdraw', amount_cents: amt * 100});
    $('wd-status').textContent = r.message;
    await refresh();
    loadStatement();
    loadWithdrawals();
  } catch (e) {
    $('wd-status').textContent = e.message;
  } finally { busy(btn, false); }
});

/* ── lists ───────────────────────────────────────────────── */
const LABEL = {deposit: 'Top-up', stake: 'Stake', payout: 'Prize',
               withdrawal: 'Withdrawal', refund: 'Refund', adjustment: 'Adjustment'};

async function loadStatement() {
  try {
    const r = await call('wallet.php?action=statement&limit=25');
    const host = $('statement');
    if (!r.rows.length) { host.innerHTML = '<li class="empty">Nothing yet.</li>'; return; }
    host.innerHTML = r.rows.map(row => {
      const c = Number(row.amount_cents);
      return '<li><div><div>' + (LABEL[row.ref_type] || row.ref_type) + '</div>' +
             '<div class="when">' + row.created_at + '</div></div>' +
             '<span class="amt ' + (c > 0 ? 'pos' : 'neg') + '">' +
             (c > 0 ? '+' : '−') + money(Math.abs(c)) + '</span></li>';
    }).join('');
  } catch (_) { /* a list that will not load is not worth an alert */ }
}

async function loadWithdrawals() {
  try {
    const r = await call('wallet.php?action=withdrawals');
    const host = $('wd-list');
    if (!r.rows.length) { host.innerHTML = '<li class="empty">None yet.</li>'; return; }
    const pill = s => s === 'paid' ? 'ok'
                    : (s === 'failed' || s === 'rejected') ? 'no' : 'wait';
    host.innerHTML = r.rows.map(w =>
      '<li><div><div>' + ksh(w.amount_cents) + '</div>' +
      '<div class="when">' + (w.mpesa_receipt || w.created_at) + '</div></div>' +
      '<span class="pill ' + pill(w.status) + '">' + w.status + '</span></li>'
    ).join('');
  } catch (_) {}
}

async function loadRounds() {
  try {
    const r = await call('round.php?action=history&limit=20');
    const host = $('round-list');
    if (!r.rounds.length) { host.innerHTML = '<li class="empty">No rounds yet.</li>'; return; }
    host.innerHTML = r.rounds.map(x =>
      '<li data-round="' + x.id + '" style="cursor:pointer">' +
      '<div><div>Tier ' + x.tier_id + ' &middot; ' + x.hits + ' of ' + DRAWS + ' landed</div>' +
      '<div class="when">' + (x.settled_at || x.created_at) + '</div></div>' +
      '<span class="amt ' + (Number(x.won) ? 'pos' : 'neg') + '">' +
      (Number(x.won) ? '+' + money(x.net_payout_cents) : '−' + money(x.stake_cents)) +
      '</span></li>'
    ).join('');
    Array.from(host.children).forEach(li => {
      if (!li.dataset.round) return;
      li.addEventListener('click', () => {
        const row = r.rounds.find(x => String(x.id) === li.dataset.round);
        if (!row) return;
        fillResult(row, null);
        $('r-again').textContent = 'Close';
        openSheet('sheet');
      });
    });
  } catch (_) {}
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
  const btn   = $('btn-excl');
  const days  = Number($('f-excl').value);
  const label = $('f-excl').selectedOptions[0].textContent;
  // No window.confirm here: it is blocked in some embeds. Two taps instead.
  if (btn.dataset.armed !== '1') {
    btn.dataset.armed = '1';
    btn.textContent = 'Tap again to lock for ' + label;
    setTimeout(() => { btn.dataset.armed = '0'; btn.textContent = 'Self-exclude'; }, 6000);
    return;
  }
  busy(btn, true, 'Locking');
  try {
    const r = await call('session.php', {action: 'self_exclude', days});
    paintPlayer(null);
    await refresh();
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
    if (!r.signed_in) return;

    goTab('play');
    loadStatement();

    // Resume a round the player walked away from.
    const cur = await call('round.php?action=current');
    if (!cur.open) return;

    S.round = {round_id: cur.round.id, prize_cents: cur.round.prize_cents};
    S.tier  = Number(cur.round.tier_id);
    S.stake = Number(cur.round.stake_cents);
    S.prize = Number(cur.round.prize_cents);
    const el = document.querySelector('#tiers .tier[data-tier="' + S.tier + '"]');
    S.net   = el ? Number(el.dataset.net) : S.prize;
    paintStake();

    S.index   = cur.draws_seen;
    S.results = [];
    // Re-read the draws already shown so the dots and the readout match what
    // the player left behind. peek() only reads what commit() already fixed.
    for (let i = 0; i < S.index; i++) {
      try {
        const back = await call('round.php', {action: 'draw', round_id: S.round.round_id, index: i});
        S.results.push(back.draw);
      } catch (_) { break; }
    }
    if (S.results.length) {
      const last = S.results[S.results.length - 1];
      paintZone(last.target);
      $('read').textContent = pad4(last.landed);
      $('read').className   = 'readout ' + (last.hit ? 'hit' : 'miss');
      $('track').classList.add('done');
    }
    paintDots();
    setPhase('drawing', 'Draw ' + (S.index + 1), 'Picking up where you left off.');
  } catch (e) {
    say('Could not reach the game server. Reload to try again.');
  }
})();
</script>
</body>
</html>
