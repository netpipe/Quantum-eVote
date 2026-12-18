<?php
declare(strict_types=1);
/* =====================================================================
   Minesweeper for EVOTE coins (real) + optional practice chips
   provably fair (HMAC-SHA256 seed stream, checkable in the wallet), per-site bankroll, admin at ?admin
   Needs evote-games.php and casino-common.php in the same folder.
   ===================================================================== */
const EG_GAME              = 'minesweep';
const EG_TITLE             = 'Minesweeper';
const EVOTE_URL            = 'http://127.0.0.1/evote/index.php';   // server-side URL of the EVOTE index.php
const EG_DATA_DIR          = __DIR__ . '/minesweep-data';            // best: a folder outside the web root
const EG_CHIP_M            = 100;     // milli-weight per chip: 100 = 1 chip is 0.1 EVOTE weight
const EG_PRACTICE          = true;    // practice chips (free faucet, play money, never cashable): true / false
const EG_PRACTICE_START    = 1000;    // practice chips a new player starts with
const EG_PRACTICE_CLAIM    = 500;     // practice chips per faucet claim (in the wallet)
const EG_PRACTICE_COOLDOWN = 600;     // seconds between faucet claims
const EG_RETURN_IDLE_DAYS  = 30;      // real balances idle this many days go back to the player's deposit address (0 = off; cron: php index.php return-idle)
require __DIR__ . '/casino-common.php';
/* ---------------- mines: 25 tiles, 1-24 mines; each safe tile raises the multiplier; cash out any time ---------------- */
function calculate_multiplier($mines, $gems_opened) {         // your table: 0.99 / probability of surviving that many
    if ($gems_opened == 0) return 1.0;
    $prob = 1.0;
    for ($i = 0; $i < $gems_opened; $i++) $prob *= (25 - $mines - $i) / (25 - $i);
    return floor((0.99 / $prob) * 10000) / 10000;
}
/* what the open game reserves: the payout one more safe tile would give (so the next click is always covered) */
function mines_reserve(int $bet, int $mines, int $opened): int {
    return (int)floor($bet * calculate_multiplier($mines, min($opened + 1, 25 - $mines)));
}
$mode = eg_mode();
$player = eg_player(true);
$action = cg_action();
if ($action !== null) {
    try {
        eg_lock(function () use ($action, $mode, $player) {
            $open = cg_open_get($player['id']);
            if ($open && $open['mode'] !== $mode) cg_err('you have a game going in ' . ($open['mode'] === 'real' ? 'real EVOTE' : 'practice chips') . ' - switch back to finish it');
            if ($action === 'start') {
                if ($open) cg_err('Game already in progress');
                $bet = cg_bet_m($_POST['bet'] ?? '');
                $mines = (int)($_POST['mines'] ?? 0);
                if ($bet < 1) cg_err('Invalid bet amount');
                if ($mines < 1 || $mines > 24) cg_err('Mines must be between 1 and 24');
                cg_open_start($mode, $bet, mines_reserve($bet, $mines, 0), function (EgFair $f) use ($mines, $bet) {
                    return ['bet' => $bet, 'mines' => $mines, 'mine_tiles' => array_slice($f->shuffle(range(0, 24)), 0, $mines), 'revealed' => [], 'capped' => false];
                });
                cg_out(['success' => true, 'balance' => cg_chips(cg_balance_m($mode))]);
            }
            if (!$open) cg_err($action === 'cashout' ? 'No valid game to cashout' : 'No active game');
            $g = $open['state'];
            if ($action === 'click') {
                $t = (int)($_POST['tile_idx'] ?? -1);
                if ($t < 0 || $t > 24) cg_err('Invalid tile');
                if (in_array($t, $g['revealed'], true)) cg_err('Tile already revealed');
                if ($g['capped']) cg_err('The bankroll can\'t cover a bigger win right now - cash out');
                if (in_array($t, $g['mine_tiles'], true)) {                       // boom
                    cg_open_finish($open, 0, 'mines ' . $g['mines'] . ': hit a mine after ' . count($g['revealed']) . ' gems');
                    cg_out(['result' => 'mine', 'mine_locations' => $g['mine_tiles']] + cg_after($mode, (int)$open['nonce'] + 1));
                }
                $g['revealed'][] = $t;
                $n = count($g['revealed']);
                $newMax = mines_reserve($g['bet'], $g['mines'], $n);
                if ($mode === 'real' && $newMax > (int)$open['max_payout']) {
                    $bank = eg_bank();
                    if ($newMax - (int)$open['max_payout'] > $bank['max_profit']) { $g['capped'] = true; $newMax = (int)$open['max_payout']; }
                }
                cg_open_save($player['id'], $g, $newMax);
                cg_out(['result' => 'gem', 'multiplier' => calculate_multiplier($g['mines'], $n), 'revealed_tiles' => $g['revealed']]
                       + ($g['capped'] ? ['note' => 'bankroll limit reached - cash out to collect'] : []));
            }
            if ($action === 'cashout') {
                $n = count($g['revealed']);
                if ($n == 0) cg_err('No valid game to cashout');
                $win = (int)floor($g['bet'] * calculate_multiplier($g['mines'], $n));
                cg_open_finish($open, $win, 'mines ' . $g['mines'] . ': cashed out after ' . $n . ' gems');
                cg_out(['result' => 'cashout', 'win' => cg_chips($win), 'profit' => cg_chips($win - $g['bet']), 'mine_locations' => $g['mine_tiles']]
                       + cg_after($mode, (int)$open['nonce'] + 1));
            }
            cg_err('Unknown action');
        });
    } catch (EgError $e) { cg_err(cg_mode_err($mode, $e->getMessage())); }
}
$user = cg_user($mode);
function build_history_html($unused = null) { return cg_history_html(eg_mode()); }
$recent_spins = null;
$open0 = cg_open_get($player['id']);
$active_game = ($open0 && $open0['mode'] === $mode)
    ? ['bet' => cg_chips((int)$open0['state']['bet']), 'mines' => (int)$open0['state']['mines'], 'revealed_tiles' => $open0['state']['revealed']] : null;

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Provably Fair Mines</title>
    <style>
        body { font-family: 'Segoe UI', sans-serif; background: #0f0f13; color: #e0e0e0; display: flex; flex-direction: column; align-items: center; margin: 0; padding: 20px; }
        .container { max-width: 900px; width: 100%; background: #1a1a24; padding: 30px; border-radius: 15px; box-shadow: 0 10px 30px rgba(0,0,0,0.5); border: 1px solid #2a2a35; }
        h1 { text-align: center; color: #ffcc00; text-shadow: 0 0 10px rgba(255,204,0,0.5); margin-top: 0; }
        .header-info { display: flex; justify-content: space-between; margin-bottom: 20px; font-size: 1.1em; flex-wrap: wrap;}
        .balance { color: #00ff00; font-weight: bold; font-size: 1.3em; }
        .username { color: #00ccff; }
        
        .game-layout { display: flex; gap: 30px; margin-bottom: 30px; flex-wrap: wrap; justify-content: center; }
        
        .left-panel { flex: 1; min-width: 250px; display: flex; flex-direction: column; gap: 15px; }
        
        .controls { background: #0a0a0f; padding: 20px; border-radius: 10px; border: 1px solid #333; display: flex; flex-direction: column; gap: 15px; }
        .controls label { font-size: 0.9em; color: #aaa; text-transform: uppercase; letter-spacing: 1px; margin-bottom: -10px; }
        .controls input, .controls select { padding: 12px; font-size: 1.1em; background: #1a1a24; color: white; border: 1px solid #444; border-radius: 5px; text-align: center; }
        
        .cashout-panel { background: #0a0a0f; padding: 20px; border-radius: 10px; border: 1px solid #333; display: flex; flex-direction: column; gap: 15px; text-align: center; }
        .stat { font-size: 0.9em; color: #888; }
        .stat span { display: block; font-size: 1.4em; font-weight: bold; color: #fff; margin-top: 5px; }
        .stat span.text-green { color: #00ff00; }
        
        button { padding: 15px; font-size: 1.2em; background: linear-gradient(45deg, #ff0055, #ffcc00); color: black; border: none; border-radius: 50px; cursor: pointer; font-weight: bold; box-shadow: 0 4px 15px rgba(255,0,85,0.4); transition: transform 0.1s; }
        button:active { transform: scale(0.95); }
        button:disabled { opacity: 0.4; cursor: not-allowed; background: #444; box-shadow: none; }
        
        .game-board {
            display: grid;
            grid-template-columns: repeat(5, 1fr);
            gap: 8px;
            width: 100%;
            max-width: 400px;
            background: #0a0a0f;
            padding: 15px;
            border-radius: 15px;
            border: 2px solid #2a2a35;
            box-sizing: border-box;
        }
        
        .tile {
            aspect-ratio: 1/1;
            background: #1a1a24;
            border: 2px solid #333;
            border-radius: 8px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.8em;
            cursor: pointer;
            transition: all 0.2s;
            user-select: none;
            box-shadow: inset 0 -3px 0 rgba(0,0,0,0.3);
        }
        .tile:hover:not(.gem):not(.mine) {
            background: #2a2a35;
            border-color: #ffcc00;
            transform: translateY(-2px);
        }
        .tile.gem {
            background: linear-gradient(135deg, #00ff00, #008800);
            border-color: #00ff00;
            color: #fff;
            animation: pop 0.3s ease-out;
            box-shadow: 0 0 15px rgba(0,255,0,0.4);
        }
        .tile.mine {
            background: linear-gradient(135deg, #ff4444, #880000);
            border-color: #ff4444;
            color: #fff;
            animation: shake 0.4s ease-out;
            box-shadow: 0 0 15px rgba(255,0,0,0.4);
        }
        
        @keyframes pop {
            0% { transform: scale(0.5); opacity: 0.5; }
            100% { transform: scale(1); opacity: 1; }
        }
        @keyframes shake {
            0%, 100% { transform: translateX(0); }
            20% { transform: translateX(-5px); }
            40% { transform: translateX(5px); }
            60% { transform: translateX(-5px); }
            80% { transform: translateX(5px); }
        }
        
        .pf-info { margin-top: 30px; background: #0f0f13; padding: 15px; border-radius: 8px; font-size: 0.85em; color: #888; word-break: break-all; }
        .pf-info strong { color: #ccc; }
        
        .history { margin-top: 30px; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th, td { padding: 10px; text-align: left; border-bottom: 1px solid #2a2a35; }
        th { color: #ffcc00; }
        .text-green { color: #00ff00; font-weight: bold; }
        .text-red { color: #ff4444; font-weight: bold; }
    </style>
<?= cg_css() ?>
</head>
<body>
<?= cg_topbar($mode, eg_balance(eg_player(true), $mode)) ?>
<div class="container">
    <h1>Provably Fair Mines</h1>
    <div class="header-info">
        <span class="username">Player: <?= htmlspecialchars($user['username']) ?></span>
        <span>Balance: <span class="balance" id="balance"><?= number_format($user['balance'], 2) ?></span> chips</span>
    </div>
    
    <div class="game-layout">
        <div class="left-panel">
            <div class="controls" id="game-controls">
                <label>Bet Amount</label>
                <input type="number" id="bet" value="10" min="1" step="1">
                <label>Number of Mines</label>
                <select id="mines-select">
                    <?php for($i=1; $i<=24; $i++) echo "<option value='$i'>$i</option>"; ?>
                </select>
                <button id="btn-start" onclick="startGame()">Start Game</button>
            </div>
            
            <div class="cashout-panel" id="cashout-panel" style="display: none;">
                <div class="stat">Current Multiplier: <span id="cur-mult">1.0000x</span></div>
                <div class="stat">Profit on Cashout: <span id="cur-profit" class="text-green">0.00</span></div>
                <button id="btn-cashout" onclick="cashout()" disabled>Cashout</button>
            </div>
        </div>
        
        <div class="game-board" id="game-board">
            <?php for($i=0; $i<25; $i++): ?>
                <div class="tile" data-idx="<?= $i ?>" onclick="clickTile(<?= $i ?>)"></div>
            <?php endfor; ?>
        </div>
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
let currentBet = 0;
let currentMines = 0;
let revealedTiles = [];
let gameActive = false;

<?php if ($active_game): ?>
    currentBet = <?= $active_game['bet'] ?>;
    currentMines = <?= $active_game['mines'] ?>;
    revealedTiles = <?= json_encode($active_game['revealed_tiles']) ?>;
    gameActive = true;
    
    document.getElementById('game-controls').style.display = 'none';
    document.getElementById('cashout-panel').style.display = 'flex';
    
    revealedTiles.forEach(idx => {
        const tile = document.querySelector(`.tile[data-idx="${idx}"]`);
        tile.classList.add('gem');
        tile.innerHTML = '💎';
    });
    updateMultUI();
<?php endif; ?>

function updateMultUI() {
    const btn = document.getElementById('btn-cashout');
    if (revealedTiles.length === 0) {
        btn.disabled = true;
        document.getElementById('cur-mult').innerText = '1.0000x';
        document.getElementById('cur-profit').innerText = '0.00';
        return;
    }
    
    btn.disabled = false;
    let prob = 1.0;
    for(let i = 0; i < revealedTiles.length; i++) {
        prob *= (25 - currentMines - i) / (25 - i);
    }
    let mult = Math.floor((0.99 / prob) * 10000) / 10000;
    let profit = (currentBet * mult) - currentBet;
    
    document.getElementById('cur-mult').innerText = mult.toFixed(4) + 'x';
    document.getElementById('cur-profit').innerText = '+' + profit.toFixed(2);
}

async function startGame() {
    const bet = parseFloat(document.getElementById('bet').value);
    const mines = parseInt(document.getElementById('mines-select').value);
    
    const formData = new FormData();
    formData.append('action', 'start');
    formData.append('bet', bet);
    formData.append('mines', mines);
    
    const response = await fetch(window.location.href, { method: 'POST', body: formData });
    const data = await response.json();
    
    if (data.error) {
        alert(data.error);
        return;
    }
    
    currentBet = bet;
    currentMines = mines;
    revealedTiles = [];
    gameActive = true;
    
    document.getElementById('balance').innerText = data.balance.toFixed(2);
    document.getElementById('game-controls').style.display = 'none';
    document.getElementById('cashout-panel').style.display = 'flex';
    updateMultUI();
}

async function clickTile(idx) {
    if (!gameActive || revealedTiles.includes(idx)) return;
    
    const formData = new FormData();
    formData.append('action', 'click');
    formData.append('tile_idx', idx);
    
    const response = await fetch(window.location.href, { method: 'POST', body: formData });
    const data = await response.json();
    
    if (data.error) {
        alert(data.error);
        return;
    }
    
    const tile = document.querySelector(`.tile[data-idx="${idx}"]`);
    
    if (data.result === 'mine') {
        gameActive = false;
        tile.classList.add('mine');
        tile.innerHTML = '💣';
        document.getElementById('btn-cashout').disabled = true;
        
        data.mine_locations.forEach(loc => {
            if (loc !== idx) {
                const t = document.querySelector(`.tile[data-idx="${loc}"]`);
                t.classList.add('mine');
                t.innerHTML = '💣';
            }
        });
        
        document.getElementById('history-body').innerHTML = data.history_html;
        document.getElementById('new-hash').innerText = data.new_hash;
        document.getElementById('next-nonce').innerText = data.nonce;
        document.getElementById('balance').innerText = parseFloat(document.getElementById('balance').innerText).toFixed(2);
        
        setTimeout(() => {
            resetBoard();
            document.getElementById('game-controls').style.display = 'flex';
            document.getElementById('cashout-panel').style.display = 'none';
        }, 2500);
        
    } else if (data.result === 'gem') {
        tile.classList.add('gem');
        tile.innerHTML = '💎';
        revealedTiles.push(idx);
        updateMultUI();
    }
}

async function cashout() {
    if (!gameActive || revealedTiles.length === 0) return;
    
    const formData = new FormData();
    formData.append('action', 'cashout');
    
    const response = await fetch(window.location.href, { method: 'POST', body: formData });
    const data = await response.json();
    
    if (data.error) {
        alert(data.error);
        return;
    }
    
    gameActive = false;
    document.getElementById('balance').innerText = data.balance.toFixed(2);
    document.getElementById('history-body').innerHTML = data.history_html;
    document.getElementById('new-hash').innerText = data.new_hash;
    document.getElementById('next-nonce').innerText = data.nonce;
    
    const profitEl = document.getElementById('cur-profit');
    profitEl.style.transform = 'scale(1.2)';
    profitEl.innerText = '+' + data.profit.toFixed(2) + ' WIN!';
    
    setTimeout(() => {
        resetBoard();
        document.getElementById('game-controls').style.display = 'flex';
        document.getElementById('cashout-panel').style.display = 'none';
        profitEl.style.transform = 'scale(1)';
    }, 2500);
}

function resetBoard() {
    const tiles = document.querySelectorAll('.tile');
    tiles.forEach(t => {
        t.classList.remove('gem', 'mine');
        t.innerHTML = '';
    });
    document.getElementById('btn-cashout').disabled = true;
}
</script>
<?= eg_panel('EVOTE WALLET', false) ?>
</body>
</html>