<?php
declare(strict_types=1);
/* =====================================================================
   Classic Dice - part of the EVOTE mini-casino (the original EVOTE dice game, on the shared wallet)
   Roll 0.00-99.99. You win when the roll is UNDER your target (2.00-98.00).
   A win pays bet x (100 - house edge) / target. House edge: DICE_EDGE in casino-settings.php.
   Provably fair: the roll is the wallet layer's HMAC-SHA256 draw (checkable in the wallet).
   ===================================================================== */
const CG_GAME = 'dice';
require __DIR__ . '/casino-settings.php';
require __DIR__ . '/casino-common.php';
if (!defined('DICE_EDGE')) define('DICE_EDGE', 1.0);
$mode = eg_mode();
$player = eg_player(true);
if (cg_action() === 'roll') {
    $bet = cg_bet_m($_POST['bet'] ?? '');
    $target = (int)round((float)($_POST['target'] ?? 0) * 100);              // hundredths: 200 .. 9800
    if ($target < 200 || $target > 9800) cg_err('The target must be between 2.00 and 98.00');
    if ($bet < 1) cg_err('Enter a bet');
    $edge = max(0.0, min(10.0, (float)DICE_EDGE));
    $winPay = (int)floor($bet * (100 - $edge) / ($target / 100));
    try {
        $r = eg_play($mode, $bet, $winPay, function (EgFair $f) use ($target, $winPay) {
            $roll = $f->int(10000);                                              // 0 .. 9999 = 0.00 .. 99.99
            $win = $roll < $target;
            return ['payout' => $win ? $winPay : 0, 'result' => sprintf('under %.2f, rolled %.2f', $target / 100, $roll / 100), 'roll' => $roll / 100, 'win' => $win];
        });
    } catch (EgError $e) { cg_err(cg_mode_err($mode, $e->getMessage())); }
    cg_log($player['id'], $mode, $bet, $r['payout']);
    cg_out(['roll' => $r['roll'], 'win' => $r['win'], 'payout' => cg_chips($r['payout']), 'profit' => cg_chips($r['payout'] - $bet),
            'mult' => round((100 - $edge) / ($target / 100), 4)] + cg_after($mode, $r['nonce']));
}
$user = cg_user($mode);
$edge = max(0.0, min(10.0, (float)DICE_EDGE));
?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Classic Dice · <?= htmlspecialchars(CASINO_NAME) ?></title>
<style>
body{margin:0;background:#0f0f13;color:#e0e0e0;font:15px/1.5 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;padding:16px}
.wrap{max-width:760px;margin:0 auto}.card{background:#1a1a24;border:1px solid #2a2a35;border-radius:14px;padding:18px;margin-bottom:14px}
h1{margin:4px 0 12px;font-size:24px;color:#ffcc00;text-align:center;letter-spacing:.04em}label{display:block;font-size:12px;color:#999;text-transform:uppercase;letter-spacing:.08em;margin:10px 0 4px}
input[type=number]{width:100%;box-sizing:border-box;background:#0a0a0f;border:1px solid #2a2a35;color:#fff;border-radius:8px;padding:10px;font-size:16px}
input[type=range]{width:100%;accent-color:#ffcc00}.row{display:flex;gap:12px}.row>div{flex:1}
.stats{display:flex;gap:10px;margin-top:12px}.stat{flex:1;background:#0a0a0f;border:1px solid #2a2a35;border-radius:10px;padding:8px;text-align:center}
.stat b{display:block;font-size:18px;color:#fff}.stat span{font-size:11px;color:#999;text-transform:uppercase;letter-spacing:.08em}
button.roll{width:100%;margin-top:14px;padding:14px;font-size:18px;font-weight:800;border:0;border-radius:10px;cursor:pointer;background:linear-gradient(#ffd97a,#e0a83c);color:#3a2408}
button.roll:disabled{opacity:.6}.result{font-size:64px;font-weight:900;text-align:center;margin:6px 0;font-variant-numeric:tabular-nums}
.win{color:#5fdb7a}.lose{color:#ff6b6b}.msg{text-align:center;min-height:22px}table{width:100%;border-collapse:collapse;font-size:13px}
td,th{padding:5px;border-bottom:1px solid #2a2a35;text-align:left}th{color:#999;font-weight:600}.text-green{color:#5fdb7a}.text-red{color:#ff6b6b}
.fair{font-size:12px;color:#999;word-break:break-all}.fair strong{color:#ccc}
.who{display:flex;justify-content:space-between;align-items:baseline;margin-bottom:6px;font-size:17px}.who .pl{color:#4fc3f7}.who b{color:#00e676;font-size:22px}
</style>
<?= cg_css() ?>
</head><body>
<?= cg_topbar($mode, eg_balance(eg_player(true), $mode)) ?>
<div class="wrap">
<h1>🎲 Classic Dice</h1>
<div class="card">
 <div class="who"><span class="pl">Player: <?= htmlspecialchars($user['username']) ?></span><span>Balance: <b id="bal"><?= number_format($user['balance'], 2, '.', '') ?></b> chips</span></div>
 <div class="result" id="res">--.--</div><div class="msg" id="msg">Roll under your target to win.</div>
 <div class="row"><div><label>Bet (chips)</label><input type="number" id="bet" min="0.01" step="0.01" value="1"></div>
  <div><label>Roll under</label><input type="number" id="tgt" min="2" max="98" step="0.01" value="49.50"></div></div>
 <input type="range" id="slide" min="2" max="98" step="0.01" value="49.50" style="margin-top:10px">
 <div class="stats"><div class="stat"><b id="chance">49.50%</b><span>win chance</span></div><div class="stat"><b id="mult">2.0000×</b><span>payout</span></div>
  <div class="stat"><b id="onwin">2.00</b><span>on a win</span></div><div class="stat"><b id="profit">+1.00</b><span>profit on win</span></div></div>
 <button class="roll" id="roll">ROLL</button>
 <div class="fair" style="margin-top:8px">House edge <?= htmlspecialchars((string)$edge) ?>% · a win pays bet × <?= htmlspecialchars((string)(100 - $edge)) ?> ÷ target</div>
</div>
<div class="card"><h3 style="margin:0 0 8px">Recent rolls</h3><table><thead><tr><th>Player</th><th>Bet</th><th>Paid</th><th>Profit</th><th>Time</th></tr></thead><tbody id="hist"><?= cg_history_html($mode) ?></tbody></table></div>
<div class="card fair"><?= cg_fair_html(eg_player(true)) ?></div>
</div>
<script>
const $ = id => document.getElementById(id); const EDGE = <?= json_encode($edge) ?>;
function upd(from) { let t = parseFloat(from === 'slide' ? $('slide').value : $('tgt').value); if (!(t >= 2)) t = 2; if (t > 98) t = 98;
  if (from === 'slide') $('tgt').value = t.toFixed(2); else $('slide').value = t;
  const m = (100 - EDGE) / t, b = parseFloat($('bet').value) || 0;
  $('chance').textContent = t.toFixed(2) + '%'; $('mult').textContent = m.toFixed(4) + '×'; $('onwin').textContent = (Math.floor(b * m * 100) / 100).toFixed(2); $('profit').textContent = '+' + (Math.floor(b * m * 100) / 100 - b).toFixed(2); }
$('slide').oninput = () => upd('slide'); $('tgt').oninput = () => upd('tgt'); $('bet').oninput = () => upd('tgt'); upd('tgt');
$('roll').onclick = async () => { $('roll').disabled = true;
  try { const body = new URLSearchParams({action: 'roll', bet: $('bet').value, target: $('tgt').value});
    const r = await (await fetch(window.location.href, {method: 'POST', body, credentials: 'same-origin'})).json();
    if (r.error) { $('msg').innerHTML = '<span class="lose">' + r.error.replace(/</g, '&lt;') + '</span>'; return; }
    $('res').textContent = Number(r.roll).toFixed(2); $('res').className = 'result ' + (r.win ? 'win' : 'lose');
    $('msg').innerHTML = r.win ? '<span class="win">You win ' + Number(r.payout).toFixed(2) + ' chips (+' + Number(r.profit).toFixed(2) + ')</span>' : '<span class="lose">Rolled over ' + Number($('tgt').value).toFixed(2) + ' - no win</span>';
    $('bal').textContent = Number(r.balance).toFixed(2); if ($('cg-weight')) $('cg-weight').textContent = r.balance_weight;
    $('hist').innerHTML = r.history_html; if ($('next-nonce')) $('next-nonce').textContent = r.nonce + 1;
  } catch (e) { $('msg').textContent = e.message; } finally { $('roll').disabled = false; } };
document.addEventListener('eg-changed', () => location.reload());
</script>
<?= eg_panel('EVOTE WALLET', false) ?>
</body></html>
