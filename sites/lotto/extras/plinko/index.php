<?php
// ==========================================
// CONFIGURATION
// ==========================================
$SECRET_SALT      = 'change_this_to_a_random_salt_string_123';
$ENCRYPTION_KEY   = 'change_this_to_a_random_aes_key_456';
$DB_FILE          = 'casino.db';
$STARTING_BALANCE = 1000.00;

// Exact Crypto.Games Plinko Paytables (16 Rows)
$paytables = [
    'green'  => [10, 8, 6, 3, 2, 1.3, 1, 0.8, 0.5, 0.8, 1, 1.3, 2, 3, 6, 8, 10],
    'red'    => [20, 7, 5, 3, 2, 1.1, 1, 0.6, 1, 0.6, 1, 1.1, 2, 3, 5, 7, 20],
    'blue'   => [50, 8, 3, 2, 1.4, 1.2, 1.1, 1, 0.4, 1, 1.1, 1.2, 1.4, 2, 3, 8, 50],
    'yellow' => [650, 30, 7, 3, 1.5, 1.2, 1, 0.7, 0.7, 0.7, 1, 1.2, 1.5, 3, 7, 30, 650]
];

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

function get_plinko_position($server_seed, $client_seed, $nonce) {
    $combined_seed = $server_seed . $client_seed . $nonce;
    $hash = hash('sha512', $combined_seed);
    $first_four = substr($hash, 0, 4);
    $hex_to_dec = hexdec($first_four);
    
    // Crypto.Games exact mapping logic
    $weights = [1, 17, 137, 697, 2517, 6885, 14893, 26333, 39203, 50643, 58651, 63019, 64839, 65399, 65519, 65535, 65536];
    
    $position = 0;
    while ($hex_to_dec >= $weights[$position]) {
        $position++;
    }
    return $position;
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
    $risk = $_POST['risk'] ?? 'green';
    $valid_risks = ['green', 'red', 'blue', 'yellow'];
    if (!in_array($risk, $valid_risks)) $risk = 'green';
    
    if ($bet <= 0 || $bet > $user['balance']) {
        echo json_encode(['error' => 'Invalid bet amount']);
        exit;
    }
    
    $position = get_plinko_position($user['server_seed'], $user['client_seed'], $user['nonce']);
    $multiplier = $paytables[$risk][$position];
    
    $win_amount = $bet * $multiplier;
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
        'position' => $position,
        'multiplier' => $multiplier,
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
$selected_risk = $_GET['risk'] ?? 'green';
if (!in_array($selected_risk, ['green', 'red', 'blue', 'yellow'])) $selected_risk = 'green';
$current_payouts = $paytables[$selected_risk];

$recent_stmt = $pdo->query("SELECT username, bet, win, profit, timestamp FROM spins ORDER BY timestamp DESC LIMIT 15");
$recent_spins = $recent_stmt->fetchAll(PDO::FETCH_ASSOC);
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
</head>
<body>
<div class="container">
    <h1>Provably Fair Plinko</h1>
    <div class="header-info">
        <span class="username">Player: <?= htmlspecialchars($user['username']) ?></span>
        <span>Balance: <span class="balance" id="balance"><?= number_format($user['balance'], 2) ?></span> Credits</span>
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
        <p><strong>Next Server Seed Hash:</strong> <span id="new-hash"><?= $user['server_seed_hash'] ?></span></p>
        <p><strong>Client Seed:</strong> <?= $user['client_seed'] ?></p>
        <p><strong>Next Nonce:</strong> <span id="next-nonce"><?= $user['nonce'] ?></span></p>
        <p><em>The outcome is determined by the first 4 hex characters of SHA512(RevealedServerSeed + ClientSeed + Nonce), converted to decimal (0-65535) and mapped to the board paths.</em></p>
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
</body>
</html>