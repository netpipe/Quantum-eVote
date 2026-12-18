<?php
declare(strict_types=1);
/* =====================================================================
   Plinko for EVOTE coins (real) + optional practice chips
   provably fair (HMAC-SHA256 seed stream, checkable in the wallet), per-site bankroll, admin at ?admin
   Needs evote-games.php and casino-common.php in the same folder.
   ===================================================================== */
const EG_GAME              = 'plinko';
const EG_TITLE             = 'Plinko';
const EVOTE_URL            = 'http://127.0.0.1/evote/index.php';   // server-side URL of the EVOTE index.php
const EG_DATA_DIR          = __DIR__ . '/plinko-data';            // best: a folder outside the web root
const EG_CHIP_M            = 100;     // milli-weight per chip: 100 = 1 chip is 0.1 EVOTE weight
const EG_PRACTICE          = true;    // practice chips (free faucet, play money, never cashable): true / false
const EG_PRACTICE_START    = 1000;    // practice chips a new player starts with
const EG_PRACTICE_CLAIM    = 500;     // practice chips per faucet claim (in the wallet)
const EG_PRACTICE_COOLDOWN = 600;     // seconds between faucet claims
const EG_RETURN_IDLE_DAYS  = 30;      // real balances idle this many days go back to the player's deposit address (0 = off; cron: php index.php return-idle)
require __DIR__ . '/casino-common.php';
/* ---------------- plinko: 16 rows, the ball lands in one of 17 slots ---------------- */
$paytables = [
    'green'  => [10, 8, 6, 3, 2, 1.3, 1, 0.8, 0.5, 0.8, 1, 1.3, 2, 3, 6, 8, 10],
    'red'    => [20, 7, 5, 3, 2, 1.1, 1, 0.6, 1, 0.6, 1, 1.1, 2, 3, 5, 7, 20],
    'blue'   => [50, 8, 3, 2, 1.4, 1.2, 1.1, 1, 0.4, 1, 1.1, 1.2, 1.4, 2, 3, 8, 50],
    'yellow' => [650, 30, 7, 3, 1.5, 1.2, 1, 0.7, 0.7, 0.7, 1, 1.2, 1.5, 3, 7, 30, 650]
];
function plinko_slot(int $v): int {                 // your mapping: v in 0..65535 -> slot 0..16 (16 coin flips)
    $weights = [1, 17, 137, 697, 2517, 6885, 14893, 26333, 39203, 50643, 58651, 63019, 64839, 65399, 65519, 65535, 65536];
    $position = 0;
    while ($v >= $weights[$position]) $position++;
    return $position;
}
$mode = eg_mode();
$player = eg_player(true);
if (cg_action() === 'spin') {
    $bet = cg_bet_m($_POST['bet'] ?? '');
    $risk = (string)($_POST['risk'] ?? 'green');
    if (!isset($paytables[$risk])) $risk = 'green';
    if ($bet < 1) cg_err('Invalid bet amount');
    $table = $paytables[$risk];
    try {
        $r = eg_play($mode, $bet, (int)floor($bet * max($table)), function (EgFair $f) use ($table, $bet, $risk) {
            $pos = plinko_slot($f->int(65536));
            return ['payout' => (int)floor($bet * $table[$pos]), 'result' => "$risk slot $pos x" . $table[$pos], 'pos' => $pos, 'mult' => $table[$pos]];
        });
    } catch (EgError $e) { cg_err(cg_mode_err($mode, $e->getMessage())); }
    cg_log($player['id'], $mode, $bet, $r['payout']);
    cg_out(['position' => $r['pos'], 'multiplier' => $r['mult'], 'win' => cg_chips($r['payout']), 'profit' => cg_chips($r['payout'] - $bet)] + cg_after($mode, $r['nonce']));
}
$selected_risk = (string)($_GET['risk'] ?? 'green');
if (!isset($paytables[$selected_risk])) $selected_risk = 'green';
$current_payouts = $paytables[$selected_risk];
$user = cg_user($mode);
function build_history_html($unused = null) { return cg_history_html(eg_mode()); }
$recent_spins = null;

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Provably Fair Plinko</title>
    <style>
        body { font-family: 'Segoe UI', sans-serif; background: #0f0f13; color: #e0e0e0; display: flex; flex-direction: column; align-items: center; margin: 0; padding: 20px; }
        .container { max-width: 900px; width: 100%; background: #1a1a24; padding: 30px; border-radius: 15px; box-shadow: 0 10px 30px rgba(0,0,0,0.5); border: 1px solid #2a2a35; }
        h1 { text-align: center; color: #ffcc00; text-shadow: 0 0 10px rgba(255,204,0,0.5); margin-top: 0; }
        .header-info { display: flex; justify-content: space-between; margin-bottom: 20px; font-size: 1.1em; flex-wrap: wrap;}
        .balance { color: #00ff00; font-weight: bold; font-size: 1.3em; }
        .username { color: #00ccff; }
        
        .plinko-wrapper { width: 100%; overflow-x: auto; padding-bottom: 10px; }
        .plinko-container {
            position: relative;
            background: #0a0a0f;
            border-radius: 10px;
            padding: 20px;
            margin-bottom: 20px;
            border: 2px solid #333;
            width: 800px;
            box-sizing: border-box;
        }
        
        .peg-board { display: flex; flex-direction: column; align-items: center; padding-top: 20px; }
        .row { display: flex; justify-content: center; gap: 27px; margin-bottom: 15px; }
        .peg { width: 10px; height: 10px; background: #fff; border-radius: 50%; box-shadow: 0 0 5px rgba(255,255,255,0.5); }
        
        .slots { display: flex; justify-content: center; gap: 2px; margin-top: 15px; }
        .slot {
            width: 45px; height: 40px; display: flex; align-items: center; justify-content: center;
            font-size: 0.85em; font-weight: bold; border-radius: 5px; color: #fff; border: 1px solid #555;
            transition: all 0.2s;
        }
        .slot.ultra { background: #ffcc00; color: #000; box-shadow: 0 0 10px #ffcc00; }
        .slot.high { background: #d9534f; color: #fff; }
        .slot.mid { background: #f0ad4e; color: #000; }
        .slot.low { background: #5bc0de; color: #000; }
        .slot.min { background: #333; color: #ccc; }
        
        .slot.flash { transform: scale(1.2); box-shadow: 0 0 20px #ffcc00; border-color: #ffcc00; color: #ffcc00; z-index: 20; position: relative; }
        
        .ball {
            position: absolute; width: 20px; height: 20px;
            background: radial-gradient(circle at 30% 30%, #ffcc00, #ff8800);
            border-radius: 50%; display: none; z-index: 10; box-shadow: 0 0 10px rgba(255,204,0,0.8);
        }
        
        .controls { display: flex; flex-direction: column; gap: 15px; align-items: center; margin-bottom: 20px; }
        .control-row { display: flex; gap: 15px; align-items: center; flex-wrap: wrap; justify-content: center; }
        select, input[type="number"] { padding: 10px; font-size: 1.1em; background: #0f0f13; color: white; border: 1px solid #444; border-radius: 5px; text-align: center; }
        select { cursor: pointer; }
        button { padding: 15px 40px; font-size: 1.5em; background: linear-gradient(45deg, #ff0055, #ffcc00); color: black; border: none; border-radius: 50px; cursor: pointer; font-weight: bold; box-shadow: 0 4px 15px rgba(255,0,85,0.4); transition: transform 0.1s; }
        button:active { transform: scale(0.95); }
        button:disabled { opacity: 0.5; cursor: not-allowed; }
        
        .message { text-align: center; font-size: 1.5em; font-weight: bold; height: 40px; margin: 10px 0; }
        .win { color: #00ff00; text-shadow: 0 0 10px #00ff00; }
        .lose { color: #ff4444; }
        
        .pf-info { margin-top: 30px; background: #0f0f13; padding: 15px; border-radius: 8px; font-size: 0.85em; color: #888; word-break: break-all; }
        .pf-info strong { color: #ccc; }
        
        .history { margin-top: 30px; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th, td { padding: 10px; text-align: left; border-bottom: 1px solid #2a2a35; }
        th { color: #ffcc00; }
        .text-green { color: #00ff00; font-weight: bold; }
        .text-red { color: #ff4444; font-weight: bold; }
        
        @media (max-width: 850px) {
            .plinko-container { transform: scale(0.9); transform-origin: top center; }
        }
        @media (max-width: 768px) {
            .row { gap: 15px; margin-bottom: 8px; }
            .peg { width: 8px; height: 8px; }
            .slot { width: 24px; height: 24px; font-size: 0.6em; border-radius: 3px; }
            .ball { width: 12px; height: 12px; }
            .plinko-container { transform: scale(1); width: auto; padding: 10px; }
            .slots { gap: 1px; }
        }
    </style>
<?= cg_css() ?>
</head>
<body>
<?= cg_topbar($mode, eg_balance(eg_player(true), $mode)) ?>
<div class="container">
    <h1>Provably Fair Plinko</h1>
    <div class="header-info">
        <span class="username">Player: <?= htmlspecialchars($user['username']) ?></span>
        <span>Balance: <span class="balance" id="balance"><?= number_format($user['balance'], 2) ?></span> chips</span>
    </div>
    
    <div class="plinko-wrapper">
        <div class="plinko-container">
            <div class="peg-board">
                <?php for ($r=0; $r<16; $r++): ?>
                    <div class="row row-<?= $r ?>">
                        <?php for ($p=0; $p<=$r; $p++): ?>
                            <div class="peg" id="peg-<?= $r ?>-<?= $p ?>"></div>
                        <?php endfor; ?>
                    </div>
                <?php endfor; ?>
            </div>
            <div class="slots">
                <?php foreach ($current_payouts as $s => $mult): 
                    $class = 'min';
                    if ($mult >= 50) $class = 'ultra';
                    elseif ($mult >= 10) $class = 'high';
                    elseif ($mult >= 3) $class = 'mid';
                    elseif ($mult >= 1.5) $class = 'low';
                ?>
                    <div class="slot slot-<?= $s ?> <?= $class ?>" id="slot-<?= $s ?>"><?= $mult ?>x</div>
                <?php endforeach; ?>
            </div>
            <div class="ball" id="ball"></div>
        </div>
    </div>
    
    <div class="message" id="message">Select risk and drop the ball!</div>
    
    <div class="controls">
        <div class="control-row">
            <label>Risk:</label>
            <select id="risk-select" onchange="window.location.href='?risk=' + this.value">
                <option value="green" <?= $selected_risk == 'green' ? 'selected' : '' ?>>Green (Low)</option>
                <option value="red" <?= $selected_risk == 'red' ? 'selected' : '' ?>>Red (Medium)</option>
                <option value="blue" <?= $selected_risk == 'blue' ? 'selected' : '' ?>>Blue (Medium)</option>
                <option value="yellow" <?= $selected_risk == 'yellow' ? 'selected' : '' ?>>Yellow (High)</option>
            </select>
            
            <label>Bet:</label>
            <input type="number" id="bet" value="10" min="1" step="1">
        </div>
        <button id="btn-spin">DROP BALL</button>
    </div>
    
    <div class="pf-info">
        <h3>Provably Fair Info</h3>
        <?= cg_fair_html(eg_player(true)) ?>
    </div>

    <div class="history">
        <h2>Recent Drops</h2>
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
const btnSpin = document.getElementById('btn-spin');
const inputBet = document.getElementById('bet');
const riskSelect = document.getElementById('risk-select');
const msg = document.getElementById('message');
const balanceEl = document.getElementById('balance');
const newHashEl = document.getElementById('new-hash');
const nonceEl = document.getElementById('next-nonce');
const historyBody = document.getElementById('history-body');
const ball = document.getElementById('ball');

function generatePath(position) {
    let moves = [];
    for(let i=0; i<position; i++) moves.push('R');
    for(let i=0; i<16-position; i++) moves.push('L');
    
    // Fisher-Yates shuffle
    for(let i=moves.length-1; i>0; i--) {
        let j = Math.floor(Math.random() * (i+1));
        [moves[i], moves[j]] = [moves[j], moves[i]];
    }
    
    let pathCoords = [];
    const container = document.querySelector('.plinko-container');
    const containerRect = container.getBoundingClientRect();
    
    // Handle CSS transform scale for mobile responsiveness
    const scale = container.getBoundingClientRect().width / container.offsetWidth;
    
    function getCoord(el) {
        const rect = el.getBoundingClientRect();
        return {
            x: (rect.left - containerRect.left) / scale + (rect.width / scale)/2 - ball.offsetWidth/2,
            y: (rect.top - containerRect.top) / scale + (rect.height / scale)/2 - ball.offsetHeight/2
        };
    }
    
    pathCoords.push(getCoord(document.getElementById('peg-0-0')));
    
    let p = 0;
    for(let r=0; r<16; r++) {
        if (moves[r] === 'R') p++;
        let nextEl = (r < 15) ? document.getElementById(`peg-${r+1}-${p}`) : document.getElementById(`slot-${p}`);
        pathCoords.push(getCoord(nextEl));
    }
    
    return { path: pathCoords, finalSlot: `slot-${position}` };
}

async function animateBall(pathCoords, finalSlotId) {
    ball.style.display = 'block';
    ball.style.transition = 'none';
    ball.style.left = pathCoords[0].x + 'px';
    ball.style.top = pathCoords[0].y + 'px';
    
    const stepTime = 60; 
    
    for (let i = 1; i < pathCoords.length; i++) {
        await new Promise(resolve => setTimeout(resolve, stepTime));
        ball.style.transition = `top ${stepTime}ms ease-in, left ${stepTime}ms ease-in`;
        ball.style.left = pathCoords[i].x + 'px';
        ball.style.top = pathCoords[i].y + 'px';
    }
    
    await new Promise(resolve => setTimeout(resolve, stepTime));
    const winningSlot = document.getElementById(finalSlotId);
    winningSlot.classList.add('flash');
    
    await new Promise(resolve => setTimeout(resolve, 1500));
    ball.style.display = 'none';
    winningSlot.classList.remove('flash');
}

btnSpin.addEventListener('click', async () => {
    const bet = parseFloat(inputBet.value);
    const risk = riskSelect.value;
    
    if (isNaN(bet) || bet <= 0) {
        alert('Please enter a valid bet amount.');
        return;
    }
    
    btnSpin.disabled = true;
    msg.textContent = 'Dropping ball...';
    msg.className = 'message';
    
    try {
        const formData = new FormData();
        formData.append('action', 'spin');
        formData.append('bet', bet);
        formData.append('risk', risk);
        
        const response = await fetch(window.location.href, { method: 'POST', body: formData });
        const data = await response.json();
        
        if (data.error) {
            msg.textContent = data.error;
            msg.className = 'message text-red';
            btnSpin.disabled = false;
            return;
        }
        
        const position = parseInt(data.position, 10);
        const { path, finalSlot } = generatePath(position);
        
        await animateBall(path, finalSlot);
        
        if (data.multiplier > 1) {
            msg.textContent = `WIN! ${data.multiplier}x (+${data.profit.toFixed(2)})`;
            msg.className = 'message win';
        } else if (data.multiplier === 1) {
            msg.textContent = `PUSH`;
            msg.className = 'message';
        } else {
            msg.textContent = `LOSE ${data.multiplier}x (${data.profit.toFixed(2)})`;
            msg.className = 'message lose';
        }
        
        balanceEl.textContent = data.balance.toFixed(2);
        newHashEl.textContent = data.new_hash;
        nonceEl.textContent = data.nonce + 1;
        historyBody.innerHTML = data.history_html;
        
    } catch (e) {
        msg.textContent = 'Error contacting server.';
        msg.className = 'message text-red';
    } finally {
        btnSpin.disabled = false;
    }
});
</script>
<?= eg_panel('EVOTE WALLET', false) ?>
</body>
</html>