<?php
declare(strict_types=1);
/* =====================================================================
   Dice for EVOTE coins (real) + optional practice chips
   provably fair (HMAC-SHA256 seed stream, checkable in the wallet), per-site bankroll, admin at ?admin
   Needs evote-games.php and casino-common.php in the same folder.
   ===================================================================== */
const EG_GAME              = 'dice2';
const EG_TITLE             = 'Dice';
const EVOTE_URL            = 'http://127.0.0.1/evote/index.php';   // server-side URL of the EVOTE index.php
const EG_DATA_DIR          = __DIR__ . '/dice2-data';            // best: a folder outside the web root
const EG_CHIP_M            = 100;     // milli-weight per chip: 100 = 1 chip is 0.1 EVOTE weight
const EG_PRACTICE          = true;    // practice chips (free faucet, play money, never cashable): true / false
const EG_PRACTICE_START    = 1000;    // practice chips a new player starts with
const EG_PRACTICE_CLAIM    = 500;     // practice chips per faucet claim (in the wallet)
const EG_PRACTICE_COOLDOWN = 600;     // seconds between faucet claims
const EG_RETURN_IDLE_DAYS  = 30;      // real balances idle this many days go back to the player's deposit address (0 = off; cron: php index.php return-idle)
require __DIR__ . '/casino-common.php';
/* ---------------- dice: roll 0.00-99.99, under / over your win chance, pays 99 / chance ---------------- */
$mode = eg_mode();
$player = eg_player(true);
if (cg_action() === 'spin') {
    $bet = cg_bet_m($_POST['bet'] ?? '');
    $chance = (int)round((float)($_POST['win_chance'] ?? 0) * 100);           // in hundredths of a percent
    $dir = ($_POST['mode'] ?? 'under') === 'over' ? 'over' : 'under';
    if ($chance < 1 || $chance > 9801) cg_err('Invalid win chance');
    if ($bet < 1) cg_err('Invalid bet amount');
    $winPay = intdiv($bet * 9900, $chance);                                   // bet x 99 / chance, rounded down
    try {
        $r = eg_play($mode, $bet, $winPay, function (EgFair $f) use ($chance, $dir, $winPay) {
            $roll = $f->int(10000);                                            // 0 .. 9999 = 0.00 .. 99.99
            $win = $dir === 'under' ? $roll < $chance : $roll >= 10000 - $chance;
            return ['payout' => $win ? $winPay : 0, 'result' => sprintf('%s %.2f, rolled %.2f', $dir, $chance / 100, $roll / 100),
                    'roll' => $roll / 100, 'win' => $win];
        });
    } catch (EgError $e) { cg_err(cg_mode_err($mode, $e->getMessage())); }
    cg_log($player['id'], $mode, $bet, $r['payout']);
    cg_out(['roll' => $r['roll'], 'is_win' => $r['win'], 'payout_mult' => 99 / ($chance / 100), 'win' => cg_chips($r['payout']),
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
    <title>Provably Fair Dice V2</title>
    <style>
        body { font-family: 'Segoe UI', sans-serif; background: #0f0f13; color: #e0e0e0; display: flex; flex-direction: column; align-items: center; margin: 0; padding: 20px; }
        .container { max-width: 800px; width: 100%; background: #1a1a24; padding: 30px; border-radius: 15px; box-shadow: 0 10px 30px rgba(0,0,0,0.5); border: 1px solid #2a2a35; }
        h1 { text-align: center; color: #ffcc00; text-shadow: 0 0 10px rgba(255,204,0,0.5); margin-top: 0; }
        .header-info { display: flex; justify-content: space-between; margin-bottom: 20px; font-size: 1.1em; flex-wrap: wrap;}
        .balance { color: #00ff00; font-weight: bold; font-size: 1.3em; }
        .username { color: #00ccff; }
        
        .dice-board { width: 100%; padding: 20px 0; margin-bottom: 20px; position: relative; }
        .dice-bar {
            position: relative; height: 60px; border-radius: 10px; overflow: hidden;
            box-shadow: inset 0 0 10px rgba(0,0,0,0.8); margin-bottom: 10px;
            border: 2px solid #333;
        }
        .dice-bar.under {
            background: linear-gradient(to right, #28a745 0%, #28a745 var(--win-width), #dc3545 var(--win-width), #dc3545 100%);
        }
        .dice-bar.over {
            background: linear-gradient(to left, #28a745 0%, #28a745 var(--win-width), #dc3545 var(--win-width), #dc3545 100%);
        }
        
        .dice-roller {
            position: absolute; top: -15px; width: 6px; height: 90px;
            background: #ffcc00; box-shadow: 0 0 15px #ffcc00, 0 0 5px #fff; border-radius: 3px;
            z-index: 10; left: 0;
        }
        .dice-roller.win { background: #00ff00; box-shadow: 0 0 20px #00ff00; }
        .dice-roller.lose { background: #ff4444; box-shadow: 0 0 20px #ff4444; }
        
        .bar-labels { display: flex; justify-content: space-between; font-size: 0.9em; color: #888; font-weight: bold; }
        .roll-result { text-align: center; font-size: 2em; font-weight: bold; margin-top: 20px; height: 40px; }
        
        .controls { display: flex; flex-direction: column; gap: 20px; margin-bottom: 20px; }
        .control-row { display: flex; gap: 15px; align-items: center; flex-wrap: wrap; justify-content: center; }
        .control-group { display: flex; flex-direction: column; align-items: center; flex: 1; min-width: 150px; }
        label { margin-bottom: 5px; font-size: 0.9em; color: #aaa; text-transform: uppercase; letter-spacing: 1px;}
        
        select, input[type="number"] { 
            padding: 12px; font-size: 1.2em; background: #0f0f13; color: white; 
            border: 1px solid #444; border-radius: 5px; text-align: center; width: 100%; box-sizing: border-box;
        }
        select { cursor: pointer; }
        
        .slider-container { background: #0f0f13; padding: 20px; border-radius: 10px; border: 1px solid #2a2a35; }
        .slider-header { display: flex; justify-content: space-between; margin-bottom: 15px; font-size: 1.1em; }
        .slider-header strong { color: #ffcc00; font-size: 1.2em; }
        
        input[type="range"] { width: 100%; cursor: pointer; -webkit-appearance: none; height: 10px; background: #333; border-radius: 5px; outline: none; }
        input[type="range"]::-webkit-slider-thumb { -webkit-appearance: none; width: 24px; height: 24px; background: #ffcc00; border-radius: 50%; cursor: grab; box-shadow: 0 0 10px rgba(255,204,0,0.5); }
        input[type="range"]::-moz-range-thumb { width: 24px; height: 24px; background: #ffcc00; border-radius: 50%; cursor: grab; border: none; box-shadow: 0 0 10px rgba(255,204,0,0.5); }
        
        .slider-labels { display: flex; justify-content: space-between; font-size: 0.8em; color: #666; margin-top: 5px; }
        
        .math-readout { display: flex; justify-content: space-around; background: #2a2a35; padding: 15px; border-radius: 8px; }
        .stat { text-align: center; font-size: 1.1em; color: #aaa; }
        .stat strong { display: block; font-size: 1.4em; color: #fff; margin-top: 5px; }
        .stat strong.text-green { color: #00ff00; }
        
        button { padding: 18px 40px; font-size: 1.5em; background: linear-gradient(45deg, #ff0055, #ffcc00); color: black; border: none; border-radius: 50px; cursor: pointer; font-weight: bold; box-shadow: 0 4px 15px rgba(255,0,85,0.4); transition: transform 0.1s; width: 100%; }
        button:active { transform: scale(0.98); }
        button:disabled { opacity: 0.5; cursor: not-allowed; }
        
        .pf-info { margin-top: 30px; background: #0f0f13; padding: 15px; border-radius: 8px; font-size: 0.85em; color: #888; word-break: break-all; }
        .pf-info strong { color: #ccc; }
        
        .history { margin-top: 30px; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th, td { padding: 10px; text-align: left; border-bottom: 1px solid #2a2a35; }
        th { color: #ffcc00; }
        .text-green { color: #00ff00; font-weight: bold; }
        .text-red { color: #ff4444; font-weight: bold; }
        
        @media (max-width: 600px) {
            .control-row { flex-direction: column; align-items: stretch; }
            .math-readout { flex-direction: column; gap: 10px; }
        }
    </style>
<?= cg_css() ?>
</head>
<body>
<?= cg_topbar($mode, eg_balance(eg_player(true), $mode)) ?>
<div class="container">
    <h1>Provably Fair Dice V2</h1>
    <div class="header-info">
        <span class="username">Player: <?= htmlspecialchars($user['username']) ?></span>
        <span>Balance: <span class="balance" id="balance"><?= number_format($user['balance'], 2) ?></span> chips</span>
    </div>
    
    <div class="dice-board">
        <div class="dice-bar under" id="dice-bar" style="--win-width: 49.5%;">
            <div class="dice-roller" id="dice-roller"></div>
        </div>
        <div class="bar-labels">
            <span>0.00</span>
            <span>25.00</span>
            <span>50.00</span>
            <span>75.00</span>
            <span>99.99</span>
        </div>
        <div class="roll-result" id="roll-result">Roll the dice!</div>
    </div>
    
    <div class="controls">
        <div class="slider-container">
            <div class="slider-header">
                <span>Win Chance: <strong id="win-chance-val">49.50%</strong></span>
                <span>Multiplier: <strong id="payout-val">2.0000x</strong></span>
            </div>
            <input type="range" id="win-chance-slider" min="0.01" max="98" step="0.01" value="49.5">
            <div class="slider-labels">
                <span>1% (9900x)</span>
                <span>98% (1.01x)</span>
            </div>
        </div>

        <div class="control-row">
            <div class="control-group">
                <label for="bet">Bet Amount</label>
                <input type="number" id="bet" value="10" min="1" step="1">
            </div>
            <div class="control-group">
                <label for="mode-select">Condition</label>
                <select id="mode-select">
                    <option value="under">Roll Under</option>
                    <option value="over">Roll Over</option>
                </select>
            </div>
        </div>
        
        <div class="math-readout">
            <div class="stat">
                Profit on Win: 
                <strong class="text-green" id="profit-val">+10.00</strong>
            </div>
            <div class="stat">
                Roll Result: 
                <strong id="actual-roll-val">0.00</strong>
            </div>
        </div>
        
        <button id="btn-spin">ROLL DICE</button>
    </div>
    
    <div class="pf-info">
        <h3>Provably Fair Info (1% House Edge)</h3>
        <?= cg_fair_html(eg_player(true)) ?>
    </div>

    <div class="history">
        <h2>Recent Rolls</h2>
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
const slider = document.getElementById('win-chance-slider');
const winChanceVal = document.getElementById('win-chance-val');
const payoutVal = document.getElementById('payout-val');
const profitVal = document.getElementById('profit-val');
const modeSelect = document.getElementById('mode-select');
const inputBet = document.getElementById('bet');
const diceBar = document.getElementById('dice-bar');

const btnSpin = document.getElementById('btn-spin');
const rollResult = document.getElementById('roll-result');
const actualRollVal = document.getElementById('actual-roll-val');
const balanceEl = document.getElementById('balance');
const newHashEl = document.getElementById('new-hash');
const nonceEl = document.getElementById('next-nonce');
const historyBody = document.getElementById('history-body');
const roller = document.getElementById('dice-roller');

function updateMath() {
    const winChance = parseFloat(slider.value);
    const bet = parseFloat(inputBet.value) || 0;
    const payout = 99 / winChance;
    const profitOnWin = (bet * payout) - bet;
    
    winChanceVal.textContent = winChance.toFixed(2) + '%';
    payoutVal.textContent = payout.toFixed(4) + 'x';
    profitVal.textContent = '+' + profitOnWin.toFixed(2);
    
    diceBar.style.setProperty('--win-width', winChance + '%');
    diceBar.className = 'dice-bar ' + modeSelect.value;
}

slider.addEventListener('input', updateMath);
modeSelect.addEventListener('change', updateMath);
inputBet.addEventListener('input', updateMath);

async function animateRoll(finalRoll, isWin) {
    const barWidth = diceBar.offsetWidth;
    const finalPixel = (finalRoll / 99.99) * barWidth;
    
    roller.style.transition = 'none';
    roller.style.left = '0px';
    roller.className = 'dice-roller';
    
    // Force reflow to restart animation
    roller.offsetWidth; 
    
    roller.style.transition = 'left 2s cubic-bezier(0.1, 0.7, 0.1, 1)';
    roller.style.left = finalPixel + 'px';
    
    await new Promise(r => setTimeout(r, 2100));
    
    if (isWin) {
        roller.classList.add('win');
        rollResult.textContent = `WIN! Rolled ${finalRoll.toFixed(2)}`;
        rollResult.className = 'roll-result text-green';
    } else {
        roller.classList.add('lose');
        rollResult.textContent = `LOSE. Rolled ${finalRoll.toFixed(2)}`;
        rollResult.className = 'roll-result text-red';
    }
    actualRollVal.textContent = finalRoll.toFixed(2);
}

btnSpin.addEventListener('click', async () => {
    const bet = parseFloat(inputBet.value);
    const winChance = parseFloat(slider.value);
    const mode = modeSelect.value;
    
    if (isNaN(bet) || bet <= 0) {
        alert('Please enter a valid bet amount.');
        return;
    }
    
    btnSpin.disabled = true;
    rollResult.textContent = 'Rolling...';
    rollResult.className = 'roll-result';
    actualRollVal.textContent = '...';
    
    try {
        const formData = new FormData();
        formData.append('action', 'spin');
        formData.append('bet', bet);
        formData.append('win_chance', winChance);
        formData.append('mode', mode);
        
        const response = await fetch(window.location.href, { method: 'POST', body: formData });
        const data = await response.json();
        
        if (data.error) {
            alert(data.error);
            btnSpin.disabled = false;
            return;
        }
        
        await animateRoll(data.roll, data.is_win);
        
        balanceEl.textContent = data.balance.toFixed(2);
        newHashEl.textContent = data.new_hash;
        nonceEl.textContent = data.nonce + 1;
        historyBody.innerHTML = data.history_html;
        
    } catch (e) {
        alert('Error contacting server.');
    } finally {
        btnSpin.disabled = false;
    }
});

// Initialize UI
updateMath();
</script>
<?= eg_panel('EVOTE WALLET', false) ?>
</body>
</html>