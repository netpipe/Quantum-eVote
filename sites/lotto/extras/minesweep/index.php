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
    $pdo->exec("PRAGMA journal_mode=WAL;"); // Prevent SQLite locking issues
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

$pdo->exec("CREATE TABLE IF NOT EXISTS active_games (
    token TEXT PRIMARY KEY,
    bet REAL,
    mines INTEGER,
    server_seed TEXT,
    client_seed TEXT,
    nonce INTEGER,
    revealed_tiles TEXT -- JSON array of safe tile indices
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

function get_mine_positions($server_seed, $client_seed, $nonce, $mines) {
    $tiles = range(0, 24);
    // Provably Fair Fisher-Yates Shuffle
    for ($i = 24; $i > 0; $i--) {
        $hash = hash('sha512', $server_seed . $client_seed . $nonce . ':' . $i);
        $hex = substr($hash, 0, 8);
        $dec = hexdec($hex);
        $j = $dec % ($i + 1);
        
        $temp = $tiles[$i];
        $tiles[$i] = $tiles[$j];
        $tiles[$j] = $temp;
    }
    return $tiles; 
}

function calculate_multiplier($mines, $gems_opened) {
    if ($gems_opened == 0) return 1.0;
    $total_tiles = 25;
    $prob = 1.0;
    for ($i = 0; $i < $gems_opened; $i++) {
        $prob *= ($total_tiles - $mines - $i) / ($total_tiles - $i);
    }
    // 1% House Edge (99% RTP)
    return floor((0.99 / $prob) * 10000) / 10000; 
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

// Check for active game
$active_game = null;
$stmt = $pdo->prepare("SELECT * FROM active_games WHERE token = ?");
$stmt->execute([$token]);
$active_game_row = $stmt->fetch(PDO::FETCH_ASSOC);

if ($active_game_row) {
    $active_game = [
        'bet' => $active_game_row['bet'],
        'mines' => $active_game_row['mines'],
        'server_seed' => decrypt($active_game_row['server_seed']),
        'client_seed' => $active_game_row['client_seed'],
        'nonce' => $active_game_row['nonce'],
        'revealed_tiles' => json_decode($active_game_row['revealed_tiles'], true)
    ];
}

// ==========================================
// HANDLE AJAX ACTIONS
// ==========================================
if (isset($_POST['action'])) {
    header('Content-Type: application/json');
    $action = $_POST['action'];
    
    if ($action === 'start') {
        if ($active_game) {
            echo json_encode(['error' => 'Game already in progress']);
            exit;
        }
        $bet = floatval($_POST['bet']);
        $mines = intval($_POST['mines']);
        
        if ($bet <= 0 || $bet > $user['balance']) {
            echo json_encode(['error' => 'Invalid bet amount']);
            exit;
        }
        if ($mines < 1 || $mines > 24) {
            echo json_encode(['error' => 'Mines must be between 1 and 24']);
            exit;
        }
        
        $new_balance = $user['balance'] - $bet;
        $pdo->prepare("UPDATE users SET balance = ? WHERE token = ?")->execute([$new_balance, $token]);
        
        $stmt = $pdo->prepare("INSERT INTO active_games (token, bet, mines, server_seed, client_seed, nonce, revealed_tiles) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$token, $bet, $mines, $user['server_seed'], $user['client_seed'], $user['nonce'], "[]"]);
        
        echo json_encode(['success' => true, 'balance' => $new_balance]);
        exit;
    }
    
    if ($action === 'click') {
        if (!$active_game) {
            echo json_encode(['error' => 'No active game']);
            exit;
        }
        $tile_idx = intval($_POST['tile_idx']);
        if ($tile_idx < 0 || $tile_idx > 24) {
            echo json_encode(['error' => 'Invalid tile']);
            exit;
        }
        
        if (in_array($tile_idx, $active_game['revealed_tiles'])) {
            echo json_encode(['error' => 'Tile already revealed']);
            exit;
        }
        
        $mine_positions = get_mine_positions($active_game['server_seed'], $active_game['client_seed'], $active_game['nonce'], $active_game['mines']);
        $mine_locations = array_slice($mine_positions, 0, $active_game['mines']);
        
        if (in_array($tile_idx, $mine_locations)) {
            // BOOM! Game Over
            $pdo->prepare("DELETE FROM active_games WHERE token = ?")->execute([$token]);
            
            $stmt = $pdo->prepare("INSERT INTO spins (token, username, bet, win, profit, timestamp, server_seed, client_seed, nonce) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$token, $user['username'], $active_game['bet'], 0, -$active_game['bet'], time(), $active_game['server_seed'], $active_game['client_seed'], $active_game['nonce']]);
            
            $new_server_seed = bin2hex(random_bytes(16));
            $new_server_seed_hash = hash('sha256', $new_server_seed);
            $new_enc_seed = encrypt($new_server_seed);
            $pdo->prepare("UPDATE users SET server_seed = ?, server_seed_hash = ?, nonce = nonce + 1 WHERE token = ?")
                ->execute([$new_enc_seed, $new_server_seed_hash, $token]);
                
            $recent_stmt = $pdo->query("SELECT username, bet, win, profit, timestamp FROM spins ORDER BY timestamp DESC LIMIT 15");
            
            echo json_encode([
                'result' => 'mine',
                'mine_locations' => $mine_locations,
                'new_hash' => $new_server_seed_hash,
                'nonce' => $active_game['nonce'] + 1,
                'history_html' => build_history_html($recent_stmt->fetchAll(PDO::FETCH_ASSOC))
            ]);
            exit;
        }
        
        // Safe Tile!
        $active_game['revealed_tiles'][] = $tile_idx;
        $mult = calculate_multiplier($active_game['mines'], count($active_game['revealed_tiles']));
        
        $pdo->prepare("UPDATE active_games SET revealed_tiles = ? WHERE token = ?")
            ->execute([json_encode($active_game['revealed_tiles']), $token]);
            
        echo json_encode(['result' => 'gem', 'multiplier' => $mult, 'revealed_tiles' => $active_game['revealed_tiles']]);
        exit;
    }
    
    if ($action === 'cashout') {
        if (!$active_game || count($active_game['revealed_tiles']) == 0) {
            echo json_encode(['error' => 'No valid game to cashout']);
            exit;
        }
        
        $mult = calculate_multiplier($active_game['mines'], count($active_game['revealed_tiles']));
        $win_amount = $active_game['bet'] * $mult;
        $profit = $win_amount - $active_game['bet'];
        $new_balance = $user['balance'] + $win_amount;
        
        $pdo->prepare("UPDATE users SET balance = ? WHERE token = ?")->execute([$new_balance, $token]);
        $pdo->prepare("DELETE FROM active_games WHERE token = ?")->execute([$token]);
        
        $stmt = $pdo->prepare("INSERT INTO spins (token, username, bet, win, profit, timestamp, server_seed, client_seed, nonce) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$token, $user['username'], $active_game['bet'], $win_amount, $profit, time(), $active_game['server_seed'], $active_game['client_seed'], $active_game['nonce']]);
        
        $new_server_seed = bin2hex(random_bytes(16));
        $new_server_seed_hash = hash('sha256', $new_server_seed);
        $new_enc_seed = encrypt($new_server_seed);
        $pdo->prepare("UPDATE users SET server_seed = ?, server_seed_hash = ?, nonce = nonce + 1 WHERE token = ?")
            ->execute([$new_enc_seed, $new_server_seed_hash, $token]);
            
        $recent_stmt = $pdo->query("SELECT username, bet, win, profit, timestamp FROM spins ORDER BY timestamp DESC LIMIT 15");
        
        echo json_encode([
            'result' => 'cashout',
            'win' => $win_amount,
            'profit' => $profit,
            'balance' => $new_balance,
            'new_hash' => $new_server_seed_hash,
            'nonce' => $active_game['nonce'] + 1,
            'history_html' => build_history_html($recent_stmt->fetchAll(PDO::FETCH_ASSOC))
        ]);
        exit;
    }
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
</head>
<body>
<div class="container">
    <h1>Provably Fair Mines</h1>
    <div class="header-info">
        <span class="username">Player: <?= htmlspecialchars($user['username']) ?></span>
        <span>Balance: <span class="balance" id="balance"><?= number_format($user['balance'], 2) ?></span> Credits</span>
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
        <p><strong>Next Server Seed Hash:</strong> <span id="new-hash"><?= $user['server_seed_hash'] ?></span></p>
        <p><strong>Client Seed:</strong> <?= $user['client_seed'] ?></p>
        <p><strong>Next Nonce:</strong> <span id="next-nonce"><?= $user['nonce'] ?></span></p>
        <p><em>The board is shuffled using a Provably Fair Fisher-Yates algorithm seeded by SHA512(ServerSeed + ClientSeed + Nonce + i) to securely place the hidden mines.</em></p>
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
</body>
</html>