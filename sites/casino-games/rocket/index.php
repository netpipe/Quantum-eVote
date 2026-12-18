<?php
declare(strict_types=1);
/* =====================================================================
   Rocket for EVOTE coins (real) + optional practice chips
   provably fair (HMAC-SHA256 seed stream, checkable in the wallet), per-site bankroll, admin at ?admin
   Needs evote-games.php and casino-common.php in the same folder.
   ===================================================================== */
const EG_GAME              = 'rocket';
const EG_TITLE             = 'Rocket';
const EVOTE_URL            = 'http://127.0.0.1/evote/index.php';   // server-side URL of the EVOTE index.php
const EG_DATA_DIR          = __DIR__ . '/rocket-data';            // best: a folder outside the web root
const EG_CHIP_M            = 100;     // milli-weight per chip: 100 = 1 chip is 0.1 EVOTE weight
const EG_PRACTICE          = true;    // practice chips (free faucet, play money, never cashable): true / false
const EG_PRACTICE_START    = 1000;    // practice chips a new player starts with
const EG_PRACTICE_CLAIM    = 500;     // practice chips per faucet claim (in the wallet)
const EG_PRACTICE_COOLDOWN = 600;     // seconds between faucet claims
const EG_RETURN_IDLE_DAYS  = 30;      // real balances idle this many days go back to the player's deposit address (0 = off; cron: php index.php return-idle)
require __DIR__ . '/casino-common.php';
/* ---------------- rocket (crash): up to 3 rockets, the multiplier grows e^(K t) until the crash point ---------------- */
const ROCKETS = 3;          // how many rockets a player can fly at once: 1 = single-rocket mode, 2 or 3
define('GROWTH_K', 0.15);   // multiplier = e^(K*t). MUST match JS 'K'.
define('HOUSE_EDGE', 0.01);
define('MAX_CRASH', 1000.00);
function crash_from(int $a, int $b): float {           // your formula, from 48 fair bits (two 24-bit draws)
    $r = ($a * 16777216 + $b) / 281474976710656;
    if ($r < HOUSE_EDGE) return 1.00;
    return min(floor(((1 - HOUSE_EDGE) / (1 - $r)) * 100) / 100, MAX_CRASH);
}
function current_multiplier(float $start_ms): float {   // from the SERVER's clock - the browser can't claim a later cash-out
    $elapsed = max(0, (microtime(true) * 1000 - $start_ms) / 1000.0);
    return exp(GROWTH_K * $elapsed);
}
function public_rockets(array $rockets, ?float $cm = null): array {
    $out = [];
    foreach ($rockets as $i => $r) {
        $status = $r['status']; $cash = $r['cash_mult'];
        if ($status === 'flying' && $r['auto_target'] > 0 && $cm !== null && $cm >= $r['auto_target']) { $status = 'cashed'; $cash = $r['auto_target']; }
        $out[] = ['index' => $i, 'bet' => cg_chips($r['bet']), 'auto_target' => $r['auto_target'], 'status' => $status, 'cash_mult' => $cash, 'cap' => $r['cap'] ?? false];
    }
    return $out;
}
/* crash reached: rockets whose auto target was below it cashed at that target, the rest are lost */
function finalize_crash(array $open, array $g, string $mode): void {
    $crash = $g['crash_point']; $pay = 0;
    foreach ($g['rockets'] as &$r) {
        if ($r['status'] !== 'flying') continue;
        if ($r['auto_target'] > 0 && $r['auto_target'] <= $crash) { $r['status'] = 'cashed'; $r['cash_mult'] = $r['auto_target']; $pay += (int)floor($r['bet'] * $r['auto_target']); }
        else $r['status'] = 'lost';
    }
    unset($r);
    $open['state'] = $g;
    cg_open_finish($open, $pay, 'crashed at x' . $crash, (int)$g['paid']);
    cg_out(['in_round' => false, 'crashed' => true, 'crash_point' => $crash, 'multiplier' => $crash, 'rockets' => public_rockets($g['rockets']),
            'profit' => cg_chips($pay + (int)$g['paid'] - (int)$open['stake'])] + cg_after($mode, (int)$open['nonce'] + 1));
}
$mode = eg_mode();
$player = eg_player(true);
$action = cg_action();
if ($action !== null) {
    try {
        eg_lock(function () use ($action, $mode, $player) {
            $open = cg_open_get($player['id']);
            if ($open && $open['mode'] !== $mode) cg_err('you have a round going in ' . ($open['mode'] === 'real' ? 'real EVOTE' : 'practice chips') . ' - switch back to finish it');
            if ($action === 'start') {
                if ($open) cg_err('Round already in progress');
                $in = json_decode((string)($_POST['rockets'] ?? '[]'), true);
                if (!is_array($in)) cg_err('Bad input');
                $rockets = []; $stake = 0;
                foreach ($in as $r) {
                    $bet = cg_bet_m($r['bet'] ?? 0); $auto = (float)($r['auto'] ?? 0);
                    if ($bet < 1) continue;
                    if ($auto > 0 && $auto < 1.01) $auto = 1.01;
                    if ($auto > MAX_CRASH) $auto = MAX_CRASH;
                    $rockets[] = ['bet' => $bet, 'auto_target' => round($auto, 2), 'status' => 'flying', 'cash_mult' => null];
                    $stake += $bet;
                }
                if (!$rockets) cg_err('Set at least one bet');
                if (count($rockets) > ROCKETS) cg_err(ROCKETS === 1 ? 'One rocket at a time' : 'Max ' . ROCKETS . ' rockets');
                // real EVOTE: the most the bankroll can cover. Rockets without a target of their own cash out there by themselves.
                $cap = MAX_CRASH;
                if ($mode === 'real') {
                    $bank = eg_bank();
                    $fixed = 0; $open_bets = 0;
                    foreach ($rockets as $r) { if ($r['auto_target'] > 0) $fixed += (int)floor($r['bet'] * $r['auto_target']); else $open_bets += $r['bet']; }
                    if ($open_bets > 0) $cap = min(MAX_CRASH, floor((($bank['max_profit'] + $stake - $fixed) / $open_bets) * 100) / 100);
                    if ($cap < 1.01) cg_err('this bet could win more than the bankroll allows right now - bet less or set auto cash-out targets');
                    foreach ($rockets as &$r) if ($r['auto_target'] <= 0 || $r['auto_target'] > $cap) { if ($open_bets === 0) { $r['auto_target'] = min($r['auto_target'], $cap); } else { $r['auto_target'] = $cap; $r['cap'] = true; } }
                    unset($r);
                }
                $max = 0; foreach ($rockets as $r) $max += (int)floor($r['bet'] * ($r['auto_target'] > 0 ? $r['auto_target'] : MAX_CRASH));
                [$state] = cg_open_start($mode, $stake, $max, function (EgFair $f) use ($rockets) {
                    return ['crash_point' => crash_from($f->int(16777216), $f->int(16777216)), 'start_time' => round(microtime(true) * 1000), 'rockets' => $rockets, 'paid' => 0];
                });
                cg_out(['ok' => true, 'start_time' => $state['start_time'], 'rockets' => public_rockets($rockets), 'balance' => cg_chips(cg_balance_m($mode))]
                       + ($cap < MAX_CRASH ? ['note' => 'max win: rockets without a target cash out by themselves at x' . $cap] : []));
            }
            if (!$open) cg_err($action === 'tick' ? 'No active round' : 'No active round');
            $g = $open['state'];
            $cm = current_multiplier((float)$g['start_time']);
            if ($cm >= $g['crash_point']) finalize_crash($open, $g, $mode);
            if ($action === 'tick') {
                cg_out(['in_round' => true, 'crashed' => false, 'multiplier' => $cm, 'rockets' => public_rockets($g['rockets'], $cm), 'balance' => cg_chips(cg_balance_m($mode))]);
            }
            if ($action === 'cashout') {
                $idx = (int)($_POST['index'] ?? -1);
                if (!isset($g['rockets'][$idx]) || $g['rockets'][$idx]['status'] !== 'flying') cg_err('Cannot cash out');
                $r = $g['rockets'][$idx];
                if ($r['auto_target'] > 0 && $cm >= $r['auto_target']) $cm = $r['auto_target'];      // its auto target came first
                $win = (int)floor($r['bet'] * $cm);
                $g['rockets'][$idx]['status'] = 'cashed'; $g['rockets'][$idx]['cash_mult'] = round($cm, 2);
                $reserved = (int)floor($r['bet'] * ($r['auto_target'] > 0 ? $r['auto_target'] : MAX_CRASH));
                eg_give($player['id'], $mode, $win);
                $g['paid'] += $win;
                $left = false; foreach ($g['rockets'] as $x) if ($x['status'] === 'flying') { $left = true; break; }
                if (!$left) {
                    $open['state'] = $g;
                    cg_open_finish($open, 0, 'all cashed, last at x' . round($cm, 2), (int)$g['paid']);
                    cg_out(['in_round' => false, 'crashed' => false, 'done' => true, 'crash_point' => $g['crash_point'], 'multiplier' => $cm,
                            'rockets' => public_rockets($g['rockets']), 'profit' => cg_chips((int)$g['paid'] - (int)$open['stake'])] + cg_after($mode, (int)$open['nonce'] + 1));
                }
                cg_open_save($player['id'], $g, max(0, (int)$open['max_payout'] - $reserved));
                cg_out(['in_round' => true, 'crashed' => false, 'multiplier' => $cm, 'rockets' => public_rockets($g['rockets'], $cm), 'balance' => cg_chips(cg_balance_m($mode))]);
            }
            cg_err('Unknown action');
        });
    } catch (EgError $e) { cg_err(cg_mode_err($mode, $e->getMessage())); }
}
$user = cg_user($mode);
function build_history_html($unused = null) { return cg_history_html(eg_mode()); }
$recent = null;
$open0 = cg_open_get($player['id']);
$initial_round = null;
if ($open0 && $open0['mode'] === $mode) {
    $cm0 = current_multiplier((float)$open0['state']['start_time']);
    $initial_round = ['start_time' => $open0['state']['start_time'], 'rockets' => public_rockets($open0['state']['rockets'], $cm0 < $open0['state']['crash_point'] ? $cm0 : null)];
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Provably Fair <?= ROCKETS > 1 ? ROCKETS . '-Rocket' : 'Rocket' ?> Crash</title>
<style>
    body{font-family:'Segoe UI',sans-serif;background:#0a0a12;color:#e0e0e0;display:flex;flex-direction:column;align-items:center;margin:0;padding:20px}
    .container{max-width:900px;width:100%;background:#14141f;padding:30px;border-radius:15px;box-shadow:0 10px 30px rgba(0,0,0,.6);border:1px solid #2a2a3a}
    h1{text-align:center;color:#ff6b35;text-shadow:0 0 15px rgba(255,107,53,.5);margin-top:0}
    .header-info{display:flex;justify-content:space-between;margin-bottom:20px;font-size:1.1em;flex-wrap:wrap}
    .balance{color:#00ff88;font-weight:bold;font-size:1.3em}
    .username{color:#00ccff}
    .crash-display{position:relative;background:radial-gradient(ellipse at bottom,#1a1a2e 0%,#0a0a12 100%);border-radius:15px;padding:40px 20px;text-align:center;margin-bottom:20px;border:1px solid #2a2a3a;overflow:hidden;min-height:160px}
    .crash-display::before{content:'';position:absolute;inset:0;background-image:radial-gradient(1px 1px at 20px 30px,#fff,transparent),radial-gradient(1px 1px at 60px 70px,#aaa,transparent),radial-gradient(1px 1px at 90px 40px,#fff,transparent),radial-gradient(1px 1px at 130px 80px,#888,transparent),radial-gradient(1px 1px at 160px 20px,#fff,transparent);background-size:200px 100px;opacity:.4}
    .mult-big{font-size:4em;font-weight:bold;color:#00ff88;text-shadow:0 0 25px rgba(0,255,136,.5);position:relative;transition:color .15s}
    .mult-big.crashed{color:#ff4444;text-shadow:0 0 25px rgba(255,68,68,.7)}
    .crash-msg{position:relative;font-size:1.1em;color:#888;margin-top:8px;height:24px}
    .rockets-row{display:flex;gap:15px;margin-bottom:20px;flex-wrap:wrap}<?= ROCKETS === 1 ? '.rockets-row{justify-content:center}.rocket-panel{max-width:380px}' : '' ?>
    .rocket-panel{flex:1;min-width:200px;background:#0f0f1a;border-radius:12px;padding:15px;border:1px solid #2a2a3a;display:flex;flex-direction:column;gap:8px;align-items:center}
    .ship{font-size:2.2em;transition:transform .2s;height:50px;display:flex;align-items:center}
    .fields{display:flex;gap:8px;width:100%}
    .fields label{flex:1;font-size:.75em;color:#888;display:flex;flex-direction:column;gap:3px}
    .fields input{width:100%;padding:8px;background:#1a1a28;color:#fff;border:1px solid #3a3a4a;border-radius:5px;text-align:center;box-sizing:border-box}
    .rstatus{font-size:.9em;color:#888;min-height:20px;text-align:center}
    .btn-cash{padding:10px;width:100%;font-size:1em;background:linear-gradient(45deg,#00aa55,#00ff88);color:#000;border:none;border-radius:8px;cursor:pointer;font-weight:bold}
    .btn-cash:disabled{opacity:.3;cursor:not-allowed;background:#444}
    #btn-launch{padding:16px 40px;font-size:1.3em;background:linear-gradient(45deg,#ff6b35,#ffcc00);color:#000;border:none;border-radius:50px;cursor:pointer;font-weight:bold;display:block;margin:0 auto;box-shadow:0 4px 20px rgba(255,107,53,.4)}
    #btn-launch:disabled{opacity:.4;cursor:not-allowed}
    .text-green{color:#00ff88}.text-red{color:#ff4444}
    .pf-info{margin-top:30px;background:#0a0a12;padding:15px;border-radius:8px;font-size:.85em;color:#888;word-break:break-all}
    .pf-info strong{color:#ccc}
    table{width:100%;border-collapse:collapse;margin-top:10px}
    th,td{padding:10px;text-align:left;border-bottom:1px solid #2a2a3a;font-size:.9em}
    th{color:#ff6b35}
    @media(max-width:600px){.mult-big{font-size:3em}.rockets-row{flex-direction:column}}
</style>
<?= cg_css() ?>
</head>
<body>
<?= cg_topbar($mode, eg_balance(eg_player(true), $mode)) ?>
<div class="container">
    <h1>🚀 <?= ROCKETS > 1 ? ROCKETS . '-Rocket' : 'Rocket' ?> Crash</h1>
    <div class="header-info">
        <span class="username">Player: <?= htmlspecialchars($user['username']) ?></span>
        <span>Balance: <span class="balance" id="balance"><?= number_format($user['balance'],2) ?></span> chips</span>
    </div>

    <div class="crash-display">
        <div class="mult-big" id="mult-display">1.00x</div>
        <div class="crash-msg" id="crash-msg">Set your bets and launch!</div>
    </div>

    <div class="rockets-row">
        <?php for ($i = 0; $i < ROCKETS; $i++): ?>
        <div class="rocket-panel">
            <div class="ship" id="ship-<?= $i ?>">🚀</div>
            <div class="fields">
                <label>Bet<input type="number" id="bet-<?= $i ?>" value="10" min="1" step="1"></label>
                <label>Auto @<input type="number" id="auto-<?= $i ?>" placeholder="manual" step="0.01" min="0"></label>
            </div>
            <div class="rstatus" id="status-<?= $i ?>">Ready</div>
            <button class="btn-cash" id="cash-<?= $i ?>" onclick="cashoutRocket(<?= $i ?>)" disabled>CASH OUT</button>
        </div>
        <?php endfor; ?>
    </div>

    <button id="btn-launch" onclick="launch()">🚀 LAUNCH</button>

    <div class="pf-info">
        <h3>Provably Fair (1% House Edge)</h3>
        <?= cg_fair_html(eg_player(true)) ?>
    </div>

    <div class="history">
        <h2>Recent Rounds</h2>
        <table>
            <thead><tr><th>Player</th><th>Bet</th><th>Win</th><th>Profit</th><th>Time</th></tr></thead>
            <tbody id="history-body"><?= build_history_html($recent) ?></tbody>
        </table>
    </div>
</div>

<script>
const K = 0.15; // MUST match PHP GROWTH_K
const ROCKETS_N = <?= ROCKETS ?>; // rockets on the page (ROCKETS at the top of the file)
let inRound=false, crashed=false, crashedAt=null, startTime=0;
let pollTimer=null, animId=null, busy=false;

async function post(data) {
    const fd = new FormData();
    for (const k in data) fd.append(k, data[k]);
    const r = await fetch(window.location.href, {method:'POST', body:fd});
    return await r.json();
}
function setBalance(b){ document.getElementById('balance').textContent = b.toFixed(2); }

function animate() {
    if (!inRound) return;
    let m = crashed ? crashedAt : Math.exp(K * Math.max(0,(Date.now()-startTime)/1000));
    const disp = document.getElementById('mult-display');
    disp.textContent = m.toFixed(2) + 'x';
    const progress = Math.min(1, Math.log(Math.max(1,m)) / Math.log(1000));
    for (let i=0;i<ROCKETS_N;i++) {
        const ship = document.getElementById('ship-'+i);
        if (ship.textContent === '🚀') ship.style.transform = 'translateY(' + (-progress*30) + 'px)';
    }
    animId = requestAnimationFrame(animate);
}
function startLoops(){ animId=requestAnimationFrame(animate); pollTimer=setInterval(poll,120); }
function stopLoops(){ if(animId)cancelAnimationFrame(animId); if(pollTimer)clearInterval(pollTimer); animId=null; pollTimer=null; }

async function poll() {
    if (!inRound) return;
    let resp; try { resp = await post({action:'tick'}); } catch(e){ return; }
    if (!resp) return;
    if (resp.crashed) { handleCrash(resp); return; }
    if (!resp.in_round) { resetControls(); return; }
    // sync client clock to server multiplier
    if (resp.multiplier && resp.multiplier > 1) {
        startTime = Date.now() - (Math.log(resp.multiplier)/K)*1000;
    }
    setBalance(resp.balance);
    updateRocketPanels(resp.rockets);
}

function updateRocketPanels(rockets) {
    rockets.forEach(r => {
        const i=r.index, status=document.getElementById('status-'+i),
              ship=document.getElementById('ship-'+i), cash=document.getElementById('cash-'+i);
        if (r.status==='flying') {
            ship.textContent='🚀';
            status.textContent = r.auto_target>0 ? ('Auto @ '+r.auto_target.toFixed(2)+'x') : 'Flying...';
            status.className='rstatus';
            cash.disabled = !inRound;
        } else if (r.status==='cashed') {
            ship.textContent='🚀';
            status.textContent='Cashed @ '+r.cash_mult.toFixed(2)+'x (+'+((r.bet*r.cash_mult)-r.bet).toFixed(2)+')';
            status.className='rstatus text-green';
            cash.disabled=true;
        } else {
            ship.textContent='💥';
            status.textContent='Lost';
            status.className='rstatus text-red';
            cash.disabled=true;
        }
    });
}

function handleCrash(resp) {
    crashed=true; crashedAt=resp.crash_point; inRound=false;
    stopLoops();
    const disp=document.getElementById('mult-display');
    disp.textContent=resp.crash_point.toFixed(2)+'x';
    disp.classList.add('crashed');
    const msg=document.getElementById('crash-msg');
    msg.textContent='💥 CRASHED @ '+resp.crash_point.toFixed(2)+'x — '+(resp.profit>=0?'+':'')+resp.profit.toFixed(2);
    msg.className='crash-msg '+(resp.profit>=0?'text-green':'text-red');
    setBalance(resp.balance);
    updateRocketPanels(resp.rockets);
    if(resp.history_html)document.getElementById('history-body').innerHTML=resp.history_html;
    if(resp.new_hash)document.getElementById('new-hash').textContent=resp.new_hash;
    resetControls();
}
function handleDone(resp) {
    inRound=false; stopLoops();
    const msg=document.getElementById('crash-msg');
    msg.textContent='All rockets cashed! '+(resp.profit>=0?'+':'')+resp.profit.toFixed(2);
    msg.className='crash-msg '+(resp.profit>=0?'text-green':'text-red');
    setBalance(resp.balance);
    updateRocketPanels(resp.rockets);
    if(resp.history_html)document.getElementById('history-body').innerHTML=resp.history_html;
    if(resp.new_hash)document.getElementById('new-hash').textContent=resp.new_hash;
    resetControls();
}

function setupRocketPanels(rockets) {
    for(let i=0;i<ROCKETS_N;i++){
        document.getElementById('status-'+i).textContent='—';
        document.getElementById('status-'+i).className='rstatus';
        document.getElementById('ship-'+i).textContent='🚀';
        document.getElementById('ship-'+i).style.transform='';
        document.getElementById('cash-'+i).disabled=true;
        document.getElementById('bet-'+i).disabled=true;
        document.getElementById('auto-'+i).disabled=true;
    }
    rockets.forEach(r=>{
        const i=r.index;
        document.getElementById('status-'+i).textContent = r.auto_target>0?('Auto @ '+r.auto_target.toFixed(2)+'x'):'Flying...';
        document.getElementById('cash-'+i).disabled=false;
    });
    document.getElementById('btn-launch').disabled=true;
}
function resetControls() {
    inRound=false;
    for(let i=0;i<ROCKETS_N;i++){
        document.getElementById('bet-'+i).disabled=false;
        document.getElementById('auto-'+i).disabled=false;
        document.getElementById('cash-'+i).disabled=true;
        document.getElementById('status-'+i).textContent='Ready';
        document.getElementById('status-'+i).className='rstatus';
        document.getElementById('ship-'+i).textContent='🚀';
        document.getElementById('ship-'+i).style.transform='';
    }
    document.getElementById('btn-launch').disabled=false;
}

async function launch() {
    if(busy||inRound)return;
    const rockets=[];
    for(let i=0;i<ROCKETS_N;i++){
        const bet=parseFloat(document.getElementById('bet-'+i).value)||0;
        const auto=parseFloat(document.getElementById('auto-'+i).value)||0;
        if(bet>0)rockets.push({bet:bet,auto:auto});
    }
    if(rockets.length===0){alert('Set at least one bet');return;}
    busy=true;
    const resp=await post({action:'start',rockets:JSON.stringify(rockets)});
    busy=false;
    if(resp.error){alert(resp.error);return;}
    inRound=true;crashed=false;crashedAt=null;startTime=resp.start_time;
    setBalance(resp.balance);
    const disp=document.getElementById('mult-display');
    disp.textContent='1.00x';disp.classList.remove('crashed');
    document.getElementById('crash-msg').textContent='Flying... cash out before it explodes!';
    document.getElementById('crash-msg').className='crash-msg';
    setupRocketPanels(resp.rockets);
    startLoops();
}
async function cashoutRocket(i) {
    if(busy||!inRound)return;
    busy=true;
    const resp=await post({action:'cashout',index:i});
    busy=false;
    if(resp.error)return;
    if(resp.crashed){handleCrash(resp);return;}
    if(resp.done){handleDone(resp);return;}
    setBalance(resp.balance);
    updateRocketPanels(resp.rockets);
}

<?php if ($initial_round): ?>
inRound=true; startTime=<?= $initial_round['start_time'] ?>;
setupRocketPanels(<?= json_encode($initial_round['rockets']) ?>);
document.getElementById('crash-msg').textContent='Resuming round...';
startLoops();
<?php endif; ?>
</script>
<?= eg_panel('EVOTE WALLET', false) ?>
</body>
</html>