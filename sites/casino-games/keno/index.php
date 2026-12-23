<?php
declare(strict_types=1);
/* =====================================================================
   Keno for EVOTE coins (real) + optional practice chips
   provably fair (HMAC-SHA256 seed stream, checkable in the wallet), per-site bankroll, admin at ?admin
   Needs evote-games.php and casino-common.php in the same folder.
   ===================================================================== */
const EG_GAME              = 'keno';
const EG_TITLE             = 'Keno';
const EVOTE_URL            = 'http://127.0.0.1/evote/index.php';   // server-side URL of the EVOTE index.php
const EG_DATA_DIR          = __DIR__ . '/keno-data';            // best: a folder outside the web root
const EG_CHIP_M            = 100;     // milli-weight per chip: 100 = 1 chip is 0.1 EVOTE weight
const EG_PRACTICE          = true;    // practice chips (free faucet, play money, never cashable): true / false
const EG_PRACTICE_START    = 1000;    // practice chips a new player starts with
const EG_PRACTICE_CLAIM    = 500;     // practice chips per faucet claim (in the wallet)
const EG_PRACTICE_COOLDOWN = 600;     // seconds between faucet claims
const EG_RETURN_IDLE_DAYS  = 30;      // real balances idle this many days go back to the player's deposit address (0 = off; cron: php index.php return-idle)
require __DIR__ . '/casino-common.php';
/* ---------------- keno: pick 1-10 of 40, 10 are drawn ---------------- */
function comb($n, $k) {
    if ($k < 0 || $k > $n) return 0;
    if ($k == 0 || $k == $n) return 1;
    $res = 1;
    for ($i = 1; $i <= $k; $i++) $res = $res * ($n - $i + 1) / $i;
    return $res;
}
const KENO_RTP = 0.99;        // return to player for every pick count (0.99 = 1% house edge)
const KENO_CAP = 10000.0;     // highest multiplier
function keno_table($picks) {  // pay table for 1-10 picks: [caught => multiplier]; catching fewer than the table pays nothing
    static $memo = [];
    $n = (int)$picks;
    if ($n < 1 || $n > 10) return [];
    if (isset($memo[$n])) return $memo[$n];
    $P = [];
    for ($c = 0; $c <= $n; $c++) $P[$c] = (comb(10, $c) * comb(30, $n - $c)) / comb(40, $n);
    // lowest paying catch = the lowest at which every paying catch still returns at least 1x;
    // each paying catch gets an equal share of the 99% return, catches above the cap pay the cap and the rest is shared out again
    for ($t = 1; $t <= $n; $t++) {
        $capped = [];
        while (true) {
            $free = []; $left = KENO_RTP;
            for ($c = $t; $c <= $n; $c++) { if (isset($capped[$c])) $left -= $P[$c] * KENO_CAP; else $free[] = $c; }
            $share = $left / count($free); $more = false;
            foreach ($free as $c) if ($share / $P[$c] > KENO_CAP) { $capped[$c] = true; $more = true; }
            if (!$more) break;
        }
        $m = [];
        for ($c = $t; $c <= $n; $c++) $m[$c] = isset($capped[$c]) ? KENO_CAP : floor($share / $P[$c] * 100 + 1e-9) / 100;
        if (min($m) >= 1) return $memo[$n] = $m;
    }
    return $memo[$n] = [$n => KENO_CAP];
}
function calculate_keno_mult($picks, $caught) {   // multiplier for one round (0 = lose)
    return keno_table($picks)[(int)$caught] ?? 0;
}

$mode = eg_mode();
$player = eg_player(true);
if (cg_action() === 'spin') {
    $bet = cg_bet_m($_POST['bet'] ?? '');
    $picks = json_decode((string)($_POST['picks'] ?? '[]'), true);
    if (!is_array($picks) || count($picks) < 1 || count($picks) > 10) cg_err('You must pick between 1 and 10 numbers.');
    $picks = array_values(array_unique(array_map('intval', $picks)));
    foreach ($picks as $p) if ($p < 1 || $p > 40) cg_err('Invalid number picked.');
    if ($bet < 1) cg_err('Invalid bet amount');
    $n = count($picks); $maxMult = 0;
    for ($c = 0; $c <= $n; $c++) $maxMult = max($maxMult, calculate_keno_mult($n, $c));
    try {
        $r = eg_play($mode, $bet, (int)floor($bet * $maxMult), function (EgFair $f) use ($picks, $bet) {
            $drawn = array_slice($f->shuffle(range(1, 40)), 0, 10);      // provably fair Fisher-Yates
            $caught = count(array_intersect($picks, $drawn));
            $mult = calculate_keno_mult(count($picks), $caught);
            return ['payout' => (int)floor($bet * $mult), 'result' => 'picked ' . count($picks) . ', caught ' . $caught . ' -> x' . $mult,
                    'drawn' => $drawn, 'caught' => $caught, 'mult' => $mult];
        });
    } catch (EgError $e) { cg_err(cg_mode_err($mode, $e->getMessage())); }
    cg_log($player['id'], $mode, $bet, $r['payout']);
    cg_out(['drawn' => $r['drawn'], 'caught' => $r['caught'], 'multiplier' => $r['mult'], 'win' => cg_chips($r['payout']),
            'profit' => cg_chips($r['payout'] - $bet)] + cg_after($mode, $r['nonce']));
}
$user = cg_user($mode);
function build_history_html($unused = null) { return cg_history_html(eg_mode()); }
$recent_spins = null;

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Provably Fair Keno</title>
    <style>
        body { font-family: 'Segoe UI', sans-serif; background: #0f0f13; color: #e0e0e0; display: flex; flex-direction: column; align-items: center; margin: 0; padding: 20px; }
        .container { max-width: 800px; width: 100%; background: #1a1a24; padding: 30px; border-radius: 15px; box-shadow: 0 10px 30px rgba(0,0,0,0.5); border: 1px solid #2a2a35; }
        h1 { text-align: center; color: #ffcc00; text-shadow: 0 0 10px rgba(255,204,0,0.5); margin-top: 0; }
        .header-info { display: flex; justify-content: space-between; margin-bottom: 20px; font-size: 1.1em; flex-wrap: wrap;}
        .balance { color: #00ff00; font-weight: bold; font-size: 1.3em; }
        .username { color: #00ccff; }
        
        .controls { background: #0a0a0f; padding: 20px; border-radius: 10px; border: 1px solid #333; display: flex; gap: 15px; align-items: center; justify-content: center; flex-wrap: wrap; margin-bottom: 20px;}
        .controls label { font-size: 0.9em; color: #aaa; text-transform: uppercase; letter-spacing: 1px; margin-right: -10px;}
        .controls input { padding: 12px; font-size: 1.1em; background: #1a1a24; color: white; border: 1px solid #444; border-radius: 5px; text-align: center; width: 120px; }
        
        .picks-info { font-size: 1.1em; font-weight: bold; color: #ffcc00; }
        #btn-clear { padding: 10px 18px; font-size: 0.9em; background: #2a2a35; color: #ddd; box-shadow: none; }
        .paytable { text-align: center; color: #aaa; font-size: 0.95em; margin: -5px 0 15px; min-height: 1.4em; }
        .paytable b { color: #ffcc00; }
        .message span { margin-left: 0.35em; }
        
        .keno-board {
            display: grid;
            grid-template-columns: repeat(8, 1fr);
            gap: 6px;
            width: 100%;
            max-width: 600px;
            background: #0a0a0f;
            padding: 15px;
            border-radius: 15px;
            border: 2px solid #2a2a35;
            box-sizing: border-box;
            margin: 0 auto 20px auto;
        }
        
        .tile {
            aspect-ratio: 1/1;
            background: #1a1a24;
            border: 2px solid #333;
            border-radius: 8px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.2em;
            font-weight: bold;
            cursor: pointer;
            transition: all 0.2s;
            user-select: none;
            color: #aaa;
        }
        .tile:hover:not(.selected):not(.hit):not(.miss) {
            background: #2a2a35;
            border-color: #ffcc00;
            color: #fff;
        }
        .tile.selected {
            background: linear-gradient(135deg, #0077ff, #0055cc);
            border-color: #00aaff;
            color: #fff;
            box-shadow: 0 0 10px rgba(0,170,255,0.3);
        }
        
        .tile.hit {
            background: linear-gradient(135deg, #00ff00, #008800);
            border-color: #00ff00;
            color: #fff;
            animation: pop 0.3s ease-out;
            box-shadow: 0 0 15px rgba(0,255,0,0.6);
            z-index: 5;
        }
        .tile.miss {
            background: linear-gradient(135deg, #ff4444, #880000);
            border-color: #ff4444;
            color: #fff;
            animation: pop 0.3s ease-out;
            box-shadow: 0 0 10px rgba(255,0,0,0.4);
        }
        .tile.drawn-not-selected {
            background: #333;
            border-color: #555;
            color: #888;
            animation: pop 0.3s ease-out;
        }
        
        @keyframes pop {
            0% { transform: scale(0.5); opacity: 0.5; }
            100% { transform: scale(1); opacity: 1; }
        }
        
        button { padding: 15px 30px; font-size: 1.3em; background: linear-gradient(45deg, #ff0055, #ffcc00); color: black; border: none; border-radius: 50px; cursor: pointer; font-weight: bold; box-shadow: 0 4px 15px rgba(255,0,85,0.4); transition: transform 0.1s; }
        button:active { transform: scale(0.95); }
        button:disabled { opacity: 0.4; cursor: not-allowed; background: #444; box-shadow: none; }
        
        .message { text-align: center; font-size: 1.5em; font-weight: bold; height: 50px; margin: 10px 0; display: flex; align-items: center; justify-content: center;}
        .win { color: #00ff00; text-shadow: 0 0 15px #00ff00; }
        .lose { color: #ff4444; }
        
        .pf-info { margin-top: 30px; background: #0f0f13; padding: 15px; border-radius: 8px; font-size: 0.85em; color: #888; word-break: break-all; }
        .pf-info strong { color: #ccc; }
        
        .history { margin-top: 30px; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th, td { padding: 10px; text-align: left; border-bottom: 1px solid #2a2a35; font-size: 0.9em; }
        th { color: #ffcc00; }
        .text-green { color: #00ff00; font-weight: bold; }
        .text-red { color: #ff4444; font-weight: bold; }
        
        @media (max-width: 600px) {
            .keno-board { gap: 4px; padding: 10px; }
            .tile { font-size: 1em; border-radius: 4px; }
            .controls { flex-direction: column; align-items: stretch; }
            .controls input { width: 100%; }
        }
    </style>
<?= cg_css() ?>
</head>
<body>
<?= cg_topbar($mode, eg_balance(eg_player(true), $mode)) ?>
<div class="container">
    <h1>Provably Fair Keno</h1>
    <div class="header-info">
        <span class="username">Player: <?= htmlspecialchars($user['username']) ?></span>
        <span>Balance: <span class="balance" id="balance"><?= number_format($user['balance'], 2) ?></span> chips</span>
    </div>
    
    <div class="controls">
        <label>Bet Amount</label>
        <input type="number" id="bet" value="10" min="1" step="1">
        <span class="picks-info">Picks: <span id="picks-count">0</span>/10</span>
        <button id="btn-clear" type="button" onclick="clearPicks()">CLEAR</button>
        <button id="btn-play" onclick="playGame()">PLAY</button>
    </div>
    
    <div class="message" id="message">Pick up to 10 numbers and play!</div>
    <div class="paytable" id="paytable"></div>
    
    <div class="keno-board" id="keno-board">
        <?php for($i=1; $i<=40; $i++): ?>
            <div class="tile" data-num="<?= $i ?>" onclick="toggleTile(<?= $i ?>)"><?= $i ?></div>
        <?php endfor; ?>
    </div>
    
    <div class="pf-info">
        <h3>Provably Fair Info (1% House Edge)</h3>
        <?= cg_fair_html(eg_player(true)) ?>
    </div>

    <div class="history">
        <h2>Recent Rounds</h2>
        <table>
            <thead>
                <tr><th>Player</th><th>Bet</th><th>Win</th><th>Profit</th><th>Time</th></tr>
            </thead>
            <tbody id="history-body">
                <?= build_history_html($recent_spins) ?>
            </tbody>
        </table>
    </div>
</div>

<script>
let selectedPicks = [];
const maxPicks = 10;
let isAnimating = false;
const KENO_PAYS = <?= json_encode((object)array_combine(range(1, 10), array_map('keno_table', range(1, 10)))) ?>;   // picks -> {caught: multiplier}

function clearResult() {   // remove last round's colours, show the current picks again
    document.querySelectorAll('.tile').forEach(t => {
        t.classList.remove('hit', 'miss', 'drawn-not-selected');
        t.classList.toggle('selected', selectedPicks.includes(+t.dataset.num));
    });
}
function showPays() {
    const el = document.getElementById('paytable'), pays = KENO_PAYS[selectedPicks.length];
    if (!pays) { el.innerHTML = 'Pick 1-10 numbers to see what they pay'; return; }
    el.innerHTML = 'Pays: ' + Object.keys(pays).map(c => `catch ${c} = <b>${pays[c]}x</b>`).join(' &middot; ');
}
function clearPicks() {
    if (isAnimating) return;
    selectedPicks = [];
    clearResult();
    document.getElementById('picks-count').innerText = '0';
    showPays();
}
document.addEventListener('DOMContentLoaded', showPays);

function toggleTile(num) {
    if (isAnimating) return;
    clearResult();
    const tile = document.querySelector(`.tile[data-num="${num}"]`);
    
    const idx = selectedPicks.indexOf(num);
    if (idx > -1) {
        selectedPicks.splice(idx, 1);
        tile.classList.remove('selected');
    } else {
        if (selectedPicks.length >= maxPicks) {
            alert('You can only pick up to 10 numbers!');
            return;
        }
        selectedPicks.push(num);
        tile.classList.add('selected');
    }
    document.getElementById('picks-count').innerText = selectedPicks.length;
    showPays();
}

function resetBoard() {
    selectedPicks = [];
    document.querySelectorAll('.tile').forEach(t => {
        t.classList.remove('selected', 'hit', 'miss', 'drawn-not-selected');
    });
    document.getElementById('picks-count').innerText = '0';
    document.getElementById('btn-play').disabled = false;
}

async function playGame() {
    if (isAnimating) return;
    if (selectedPicks.length < 1) {
        alert('Please pick at least 1 number!');
        return;
    }
    
    const bet = parseFloat(document.getElementById('bet').value);
    if (isNaN(bet) || bet <= 0) {
        alert('Please enter a valid bet amount.');
        return;
    }
    
    isAnimating = true;
    const btn = document.getElementById('btn-play');
    btn.disabled = true;
    document.getElementById('message').innerText = 'Drawing...';
    document.getElementById('message').className = 'message';
    
    clearResult();
    
    try {
        const formData = new FormData();
        formData.append('action', 'spin');
        formData.append('bet', bet);
        formData.append('picks', JSON.stringify(selectedPicks));
        
        const response = await fetch(window.location.href, { method: 'POST', body: formData });
        const data = await response.json();
        
        if (data.error) {
            alert(data.error);
            isAnimating = false;
            btn.disabled = false;
            return;
        }
        
        for (let i = 0; i < data.drawn.length; i++) {
            const drawnNum = data.drawn[i];
            const tile = document.querySelector(`.tile[data-num="${drawnNum}"]`);
            
            if (selectedPicks.includes(drawnNum)) {
                tile.classList.add('hit');
            } else {
                tile.classList.add('drawn-not-selected');
            }
            
            await new Promise(r => setTimeout(r, 150));
        }
        
        selectedPicks.forEach(p => {
            if (!data.drawn.includes(p)) {
                const tile = document.querySelector(`.tile[data-num="${p}"]`);
                tile.classList.remove('selected');
                tile.classList.add('miss');
            }
        });
        
        await new Promise(r => setTimeout(r, 500));
        
        const msgEl = document.getElementById('message');
        if (data.multiplier > 1) {
            msgEl.innerHTML = `Caught ${data.caught}/${selectedPicks.length}! <span class="text-green">${data.multiplier}x WIN (+${data.profit.toFixed(2)})</span>`;
        } else if (data.multiplier === 1) {
            msgEl.innerHTML = `Push. Got your bet back.`;
        } else if (data.multiplier > 0 && data.multiplier < 1) {
            msgEl.innerHTML = `Caught ${data.caught}/${selectedPicks.length} - Small Win <span class="text-green">${data.multiplier}x</span>`;
        } else {
            msgEl.innerHTML = `Caught ${data.caught}/${selectedPicks.length} - <span class="text-red">LOSE</span>`;
        }
        
        document.getElementById('balance').innerText = data.balance.toFixed(2);
        document.getElementById('history-body').innerHTML = data.history_html;
        document.getElementById('new-hash').innerText = data.new_hash;
        document.getElementById('next-nonce').innerText = data.nonce + 1;
        
    } catch (e) {
        alert('Error contacting server.');
    } finally {
        isAnimating = false;
        btn.disabled = false;
    }
}
</script>
<?= eg_panel('EVOTE WALLET', false) ?>
</body>
</html>