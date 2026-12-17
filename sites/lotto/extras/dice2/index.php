<?php
// ==========================================
// CONFIGURATION
// ==========================================
$SECRET_SALT      = 'change_this_to_a_random_salt_string_123';
$ENCRYPTION_KEY   = 'change_this_to_a_random_aes_key_456';
$DB_FILE          = 'casino.db';
$STARTING_BALANCE = 1000.00;

// ==========================================
// DATABASE INITIALIZATION
// ==========================================
try {
    $pdo = new PDO('sqlite:' . $DB_FILE);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die("Database connection failed. Ensure the directory is writable: " . $e->getMessage());
}

$pdo->exec("CREATE TABLE IF NOT EXISTS users (
    token TEXT PRIMARY KEY,
    username TEXT,
    balance REAL,
    server_seed TEXT,      -- Encrypted
    server_seed_hash TEXT, -- Shown to user
    client_seed TEXT,
    nonce INTEGER
)");

$pdo->exec("CREATE TABLE IF NOT EXISTS spins (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    token TEXT,
    username TEXT,
    bet REAL,
    win REAL,
    profit REAL,
    timestamp INTEGER,
    server_seed TEXT,
    client_seed TEXT,
    nonce INTEGER
)");

// ==========================================
// HELPER FUNCTIONS
// ==========================================
function encrypt($data) {
    global $ENCRYPTION_KEY;
    $iv = openssl_random_pseudo_bytes(openssl_cipher_iv_length('aes-256-cbc'));
    $encrypted = openssl_encrypt($data, 'aes-256-cbc', $ENCRYPTION_KEY, 0, $iv);
    return base64_encode($iv . $encrypted);
}

function decrypt($data) {
    global $ENCRYPTION_KEY;
    $data = base64_decode($data);
    $iv_len = openssl_cipher_iv_length('aes-256-cbc');
    $iv = substr($data, 0, $iv_len);
    $encrypted = substr($data, $iv_len);
    return openssl_decrypt($encrypted, 'aes-256-cbc', $ENCRYPTION_KEY, 0, $iv);
}

function generate_name() {
    $adj = ['Lucky', 'Sneaky', 'Brave', 'Happy', 'Sleepy', 'Crypto', 'Moon', 'Diamond', 'Neon', 'Cyber'];
    $noun = ['Tiger', 'Panda', 'Fox', 'Eagle', 'Wolf', 'Ape', 'Whale', 'Shark', 'Falcon', 'Lion'];
    return $adj[array_rand($adj)] . $noun[array_rand($noun)] . rand(10, 999);
}

function build_history_html($spins) {
    $html = '';
    foreach ($spins as $spin) {
        $profit_class = $spin['profit'] >= 0 ? 'text-green' : 'text-red';
        $profit_sign = $spin['profit'] >= 0 ? '+' : '';
        $html .= "<tr>
            <td>" . htmlspecialchars($spin['username']) . "</td>
            <td>" . number_format($spin['bet'], 2) . "</td>
            <td>" . number_format($spin['win'], 2) . "</td>
            <td class='{$profit_class}'>{$profit_sign}" . number_format($spin['profit'], 2) . "</td>
            <td>" . date('H:i:s', $spin['timestamp']) . "</td>
        </tr>";
    }
    return $html;
}

function get_dice_roll($server_seed, $client_seed, $nonce) {
    // Provably Fair Logic: SHA512 -> first 8 hex chars -> decimal % 10000
    $combined = $server_seed . $client_seed . $nonce;
    $hash = hash('sha512', $combined);
    $hex = substr($hash, 0, 8);
    $dec = hexdec($hex); // 0 to 4,294,967,295
    $roll = $dec % 10000; // 0 to 9999
    
    return $roll / 100.0; // Returns float 0.00 to 99.99
}

// ==========================================
// USER LOGIN (IP TOKEN)
// ==========================================
$ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
$token = hash('sha256', $ip . $SECRET_SALT);

$stmt = $pdo->prepare("SELECT * FROM users WHERE token = ?");
$stmt->execute([$token]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$user) {
    $username = generate_name();
    $server_seed = bin2hex(random_bytes(16));
    $server_seed_hash = hash('sha256', $server_seed);
    $client_seed = bin2hex(random_bytes(8));
    $enc_server_seed = encrypt($server_seed);
    
    $stmt = $pdo->prepare("INSERT INTO users (token, username, balance, server_seed, server_seed_hash, client_seed, nonce) VALUES (?, ?, ?, ?, ?, ?, ?)");
    $stmt->execute([$token, $username, $STARTING_BALANCE, $enc_server_seed, $server_seed_hash, $client_seed, 1]);
    
    $user = [
        'token' => $token, 'username' => $username, 'balance' => $STARTING_BALANCE,
        'server_seed_hash' => $server_seed_hash, 'client_seed' => $client_seed, 'nonce' => 1
    ];
} else {
    $user['server_seed'] = decrypt($user['server_seed']);
}

// ==========================================
// HANDLE AJAX SPIN
// ==========================================
if (isset($_POST['action']) && $_POST['action'] === 'spin') {
    header('Content-Type: application/json');
    
    $bet = floatval($_POST['bet']);
    $win_chance = floatval($_POST['win_chance']);
    $mode = $_POST['mode'] ?? 'under';
    
    if ($win_chance < 0.01 || $win_chance > 98.01) {
        echo json_encode(['error' => 'Invalid win chance']);
        exit;
    }
    
    if ($bet <= 0 || $bet > $user['balance']) {
        echo json_encode(['error' => 'Invalid bet amount']);
        exit;
    }
    
    // 1% House Edge logic: Payout = 99 / Win Chance
    $payout_mult = 99 / $win_chance;
    $roll = get_dice_roll($user['server_seed'], $user['client_seed'], $user['nonce']);
    
    $is_win = false;
    if ($mode === 'under' && $roll < $win_chance) {
        $is_win = true;
    } elseif ($mode === 'over' && $roll >= (100 - $win_chance)) {
        $is_win = true;
    }
    
    $win_amount = $is_win ? ($bet * $payout_mult) : 0;
    $profit = $win_amount - $bet;
    $new_balance = $user['balance'] - $bet + $win_amount;
    
    $revealed_seed = $user['server_seed'];
    $new_server_seed = bin2hex(random_bytes(16));
    $new_server_seed_hash = hash('sha256', $new_server_seed);
    $new_enc_seed = encrypt($new_server_seed);
    
    $stmt = $pdo->prepare("UPDATE users SET balance = ?, server_seed = ?, server_seed_hash = ?, nonce = nonce + 1 WHERE token = ?");
    $stmt->execute([$new_balance, $new_enc_seed, $new_server_seed_hash, $token]);
    
    $stmt = $pdo->prepare("INSERT INTO spins (token, username, bet, win, profit, timestamp, server_seed, client_seed, nonce) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->execute([$token, $user['username'], $bet, $win_amount, $profit, time(), $revealed_seed, $user['client_seed'], $user['nonce']]);
    
    $recent_stmt = $pdo->query("SELECT username, bet, win, profit, timestamp FROM spins ORDER BY timestamp DESC LIMIT 15");
    $recent_spins = $recent_stmt->fetchAll(PDO::FETCH_ASSOC);
    
    echo json_encode([
        'roll' => $roll,
        'is_win' => $is_win,
        'payout_mult' => $payout_mult,
        'win' => $win_amount,
        'profit' => $profit,
        'balance' => $new_balance,
        'new_hash' => $new_server_seed_hash,
        'revealed_seed' => $revealed_seed,
        'nonce' => $user['nonce'],
        'history_html' => build_history_html($recent_spins)
    ]);
    exit;
}

// ==========================================
// INITIAL PAGE LOAD DATA
// ==========================================
$recent_stmt = $pdo->query("SELECT username, bet, win, profit, timestamp FROM spins ORDER BY timestamp DESC LIMIT 15");
$recent_spins = $recent_stmt->fetchAll(PDO::FETCH_ASSOC);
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
</head>
<body>
<div class="container">
    <h1>Provably Fair Dice V2</h1>
    <div class="header-info">
        <span class="username">Player: <?= htmlspecialchars($user['username']) ?></span>
        <span>Balance: <span class="balance" id="balance"><?= number_format($user['balance'], 2) ?></span> Credits</span>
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
        <p><strong>Next Server Seed Hash:</strong> <span id="new-hash"><?= $user['server_seed_hash'] ?></span></p>
        <p><strong>Client Seed:</strong> <?= $user['client_seed'] ?></p>
        <p><strong>Next Nonce:</strong> <span id="next-nonce"><?= $user['nonce'] ?></span></p>
        <p><em>The outcome is determined by converting the first 8 hex characters of SHA512(ServerSeed + ClientSeed + Nonce) to decimal, modulo 10000. Resulting in a roll from 0.00 to 99.99.</em></p>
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
</body>
</html>