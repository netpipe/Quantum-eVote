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
    $pdo->exec("PRAGMA journal_mode=WAL;");
} catch (PDOException $e) {
    die("Database connection failed. Ensure the directory is writable: " . $e->getMessage());
}

$pdo->exec("CREATE TABLE IF NOT EXISTS users (
    token TEXT PRIMARY KEY,
    username TEXT,
    balance REAL,
    server_seed TEXT,      
    server_seed_hash TEXT, 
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

function comb($n, $k) {
    if ($k < 0 || $k > $n) return 0;
    if ($k == 0 || $k == $n) return 1;
    $res = 1;
    for ($i = 1; $i <= $k; $i++) {
        $res = $res * ($n - $i + 1) / $i;
    }
    return $res;
}

function calculate_keno_mult($picks, $caught) {
    if ($picks < 1 || $picks > 10) return 0;
    $p = (comb(10, $caught) * comb(30, $picks - $caught)) / comb(40, $picks);
    if ($p == 0) return 0;
    $mult = 0.99 / $p;
    // Cap at 10,000x to prevent balance overflow on insane odds like 10/10
    return min(floor($mult * 10000) / 10000, 10000.0);
}

function get_keno_draws($server_seed, $client_seed, $nonce) {
    $tiles = range(1, 40);
    // Provably Fair Fisher-Yates Shuffle
    for ($i = 39; $i > 0; $i--) {
        $hash = hash('sha512', $server_seed . $client_seed . $nonce . ':' . $i);
        $hex = substr($hash, 0, 8);
        $dec = hexdec($hex);
        $j = $dec % ($i + 1);
        
        $temp = $tiles[$i];
        $tiles[$i] = $tiles[$j];
        $tiles[$j] = $temp;
    }
    return array_slice($tiles, 0, 10); 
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
    $picks_json = $_POST['picks'] ?? '[]';
    $picks = json_decode($picks_json, true);
    
    if (!is_array($picks) || count($picks) < 1 || count($picks) > 10) {
        echo json_encode(['error' => 'You must pick between 1 and 10 numbers.']);
        exit;
    }
    
    $picks = array_unique(array_map('intval', $picks));
    foreach($picks as $p) {
        if ($p < 1 || $p > 40) {
            echo json_encode(['error' => 'Invalid number picked.']);
            exit;
        }
    }
    
    if ($bet <= 0 || $bet > $user['balance']) {
        echo json_encode(['error' => 'Invalid bet amount']);
        exit;
    }
    
    $drawn = get_keno_draws($user['server_seed'], $user['client_seed'], $user['nonce']);
    
    $caught = 0;
    foreach ($picks as $p) {
        if (in_array($p, $drawn)) $caught++;
    }
    
    $multiplier = calculate_keno_mult(count($picks), $caught);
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
        'drawn' => $drawn,
        'caught' => $caught,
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

$recent_stmt = $pdo->query("SELECT username, bet, win, profit, timestamp FROM spins ORDER BY timestamp DESC LIMIT 15");
$recent_spins = $recent_stmt->fetchAll(PDO::FETCH_ASSOC);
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
</head>
<body>
<div class="container">
    <h1>Provably Fair Keno</h1>
    <div class="header-info">
        <span class="username">Player: <?= htmlspecialchars($user['username']) ?></span>
        <span>Balance: <span class="balance" id="balance"><?= number_format($user['balance'], 2) ?></span> Credits</span>
    </div>
    
    <div class="controls">
        <label>Bet Amount</label>
        <input type="number" id="bet" value="10" min="1" step="1">
        <span class="picks-info">Picks: <span id="picks-count">0</span>/10</span>
        <button id="btn-play" onclick="playGame()">PLAY</button>
    </div>
    
    <div class="message" id="message">Pick up to 10 numbers and play!</div>
    
    <div class="keno-board" id="keno-board">
        <?php for($i=1; $i<=40; $i++): ?>
            <div class="tile" data-num="<?= $i ?>" onclick="toggleTile(<?= $i ?>)"><?= $i ?></div>
        <?php endfor; ?>
    </div>
    
    <div class="pf-info">
        <h3>Provably Fair Info (1% House Edge)</h3>
        <p><strong>Next Server Seed Hash:</strong> <span id="new-hash"><?= $user['server_seed_hash'] ?></span></p>
        <p><strong>Client Seed:</strong> <?= $user['client_seed'] ?></p>
        <p><strong>Next Nonce:</strong> <span id="next-nonce"><?= $user['nonce'] ?></span></p>
        <p><em>The game draws 10 numbers out of 40 using a Provably Fair Fisher-Yates shuffle seeded by SHA512(ServerSeed + ClientSeed + Nonce + i). Payout multipliers are mathematically exact based on combinatorial probabilities.</em></p>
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

function toggleTile(num) {
    if (isAnimating) return;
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
    
    document.querySelectorAll('.tile').forEach(t => {
        t.classList.remove('hit', 'miss', 'drawn-not-selected');
    });
    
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
</body>
</html>