<?php
// ==========================================
// CONFIGURATION
// ==========================================
// CHANGE THESE SECRETS BEFORE DEPLOYING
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
    server_seed TEXT,      -- Revealed after spin for verification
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

function get_spin_results($server_seed, $client_seed, $nonce) {
    // Probabilities sum to 1.0
    $symbols = [
        '🍒' => 0.50, '🍋' => 0.20, '🍊' => 0.12, '🍇' => 0.08,
        '🍉' => 0.05, '⭐' => 0.03, '💎' => 0.015, '7️⃣' => 0.005
    ];
    // Multipliers tuned for ~96% RTP
    $payouts = [
        '🍒' => 6, '🍋' => 10, '🍊' => 30, '🍇' => 80,
        '🍉' => 200, '⭐' => 500, '💎' => 2000, '7️⃣' => 10000
    ];

    $reels = [];
    for ($i = 0; $i < 3; $i++) {
        // Provably fair RNG
        $hash = hash('sha512', $server_seed . $client_seed . $nonce . $i);
        $val = hexdec(substr($hash, 0, 8)) / 0xFFFFFFFF;
        
        $cum = 0;
        foreach ($symbols as $sym => $prob) {
            $cum += $prob;
            if ($val <= $cum) {
                $reels[] = $sym;
                break;
            }
        }
    }
    
    $multiplier = 0;
    if ($reels[0] === $reels[1] && $reels[1] === $reels[2]) {
        $multiplier = $payouts[$reels[0]];
    }
    
    return ['reels' => $reels, 'multiplier' => $multiplier];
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
    if ($bet <= 0 || $bet > $user['balance']) {
        echo json_encode(['error' => 'Invalid bet amount']);
        exit;
    }
    
    $results = get_spin_results($user['server_seed'], $user['client_seed'], $user['nonce']);
    $win_amount = $bet * $results['multiplier'];
    $profit = $win_amount - $bet;
    $new_balance = $user['balance'] - $bet + $win_amount;
    
    // Reveal current seed and generate new one for next spin (Provably Fair Rotation)
    $revealed_seed = $user['server_seed'];
    $new_server_seed = bin2hex(random_bytes(16));
    $new_server_seed_hash = hash('sha256', $new_server_seed);
    $new_enc_seed = encrypt($new_server_seed);
    
    $stmt = $pdo->prepare("UPDATE users SET balance = ?, server_seed = ?, server_seed_hash = ?, nonce = nonce + 1 WHERE token = ?");
    $stmt->execute([$new_balance, $new_enc_seed, $new_server_seed_hash, $token]);
    
    $stmt = $pdo->prepare("INSERT INTO spins (token, username, bet, win, profit, timestamp, server_seed, client_seed, nonce) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->execute([$token, $user['username'], $bet, $win_amount, $profit, time(), $revealed_seed, $user['client_seed'], $user['nonce']]);
    
    echo json_encode([
        'reels' => $results['reels'],
        'multiplier' => $results['multiplier'],
        'win' => $win_amount,
        'profit' => $profit,
        'balance' => $new_balance,
        'new_hash' => $new_server_seed_hash,
        'revealed_seed' => $revealed_seed,
        'nonce' => $user['nonce']
    ]);
    exit;
}

// ==========================================
// FETCH LEADERBOARD (RECENT SPINS)
// ==========================================
$recent_stmt = $pdo->query("SELECT username, bet, win, profit, timestamp FROM spins ORDER BY timestamp DESC LIMIT 15");
$recent_spins = $recent_stmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Provably Fair Fake Slots</title>
    <style>
        body { font-family: 'Segoe UI', sans-serif; background: #0f0f13; color: #e0e0e0; display: flex; flex-direction: column; align-items: center; margin: 0; padding: 20px; }
        .container { max-width: 800px; width: 100%; background: #1a1a24; padding: 30px; border-radius: 15px; box-shadow: 0 10px 30px rgba(0,0,0,0.5); border: 1px solid #2a2a35; }
        h1 { text-align: center; color: #ffcc00; text-shadow: 0 0 10px rgba(255,204,0,0.5); margin-top: 0; }
        .header-info { display: flex; justify-content: space-between; margin-bottom: 20px; font-size: 1.1em; flex-wrap: wrap;}
        .balance { color: #00ff00; font-weight: bold; font-size: 1.3em; }
        .username { color: #00ccff; }
        .slot-machine { display: flex; justify-content: center; gap: 15px; margin: 40px 0; }
        .reel { width: 120px; height: 120px; background: #000; border: 4px solid #ffcc00; border-radius: 10px; display: flex; align-items: center; justify-content: center; font-size: 4em; box-shadow: inset 0 0 20px rgba(255,204,0,0.3); transition: all 0.3s ease; }
        .reel.spinning { animation: spin 0.1s linear infinite; }
        @keyframes spin { 0% { transform: translateY(-10px); opacity: 0.5; } 100% { transform: translateY(10px); opacity: 1; } }
        .controls { display: flex; flex-direction: column; gap: 15px; align-items: center; }
        .bet-container { display: flex; gap: 10px; align-items: center; }
        input[type="number"] { padding: 10px; font-size: 1.2em; background: #0f0f13; color: white; border: 1px solid #444; border-radius: 5px; width: 100px; text-align: center; }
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
    </style>
</head>
<body>
<div class="container">
    <h1>Provably Fair Fake Slots</h1>
    <div class="header-info">
        <span class="username">Player: <?= htmlspecialchars($user['username']) ?></span>
        <span>Balance: <span class="balance" id="balance"><?= number_format($user['balance'], 2) ?></span> Credits</span>
    </div>
    
    <div class="slot-machine">
        <div class="reel" id="reel-0">❔</div>
        <div class="reel" id="reel-1">❔</div>
        <div class="reel" id="reel-2">❔</div>
    </div>
    
    <div class="message" id="message">Place your bet and spin!</div>
    
    <div class="controls">
        <div class="bet-container">
            <label>Bet:</label>
            <input type="number" id="bet" value="10" min="1" step="1">
        </div>
        <button id="btn-spin">SPIN</button>
    </div>
    
    <div class="pf-info">
        <h3>Provably Fair Info</h3>
        <p><strong>Next Server Seed Hash:</strong> <span id="new-hash"><?= $user['server_seed_hash'] ?></span></p>
        <p><strong>Client Seed:</strong> <?= $user['client_seed'] ?></p>
        <p><strong>Next Nonce:</strong> <?= $user['nonce'] ?></p>
        <p><em>The Server Seed is AES-256 encrypted in the database and hidden until you spin. After the spin, the previous seed is revealed so you can verify the outcome.</em></p>
        <p><strong>Verification Format:</strong> SHA512( RevealedServerSeed + ClientSeed + Nonce + ReelIndex )</p>
    </div>

    <div class="history">
        <h2>Recent Winners & Losers</h2>
        <table>
            <thead>
                <tr><th>Player</th><th>Bet</th><th>Win</th><th>Profit</th><th>Time</th></tr>
            </thead>
            <tbody>
                <?php foreach ($recent_spins as $spin): ?>
                    <tr>
                        <td><?= htmlspecialchars($spin['username']) ?></td>
                        <td><?= number_format($spin['bet'], 2) ?></td>
                        <td><?= number_format($spin['win'], 2) ?></td>
                        <td class="<?= $spin['profit'] >= 0 ? 'text-green' : 'text-red' ?>">
                            <?= $spin['profit'] >= 0 ? '+' : '' ?><?= number_format($spin['profit'], 2) ?>
                        </td>
                        <td><?= date('H:i:s', $spin['timestamp']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
const btnSpin = document.getElementById('btn-spin');
const inputBet = document.getElementById('bet');
const reels = [document.getElementById('reel-0'), document.getElementById('reel-1'), document.getElementById('reel-2')];
const msg = document.getElementById('message');
const balanceEl = document.getElementById('balance');
const newHashEl = document.getElementById('new-hash');

btnSpin.addEventListener('click', async () => {
    const bet = parseFloat(inputBet.value);
    if (isNaN(bet) || bet <= 0) {
        alert('Please enter a valid bet amount.');
        return;
    }
    
    btnSpin.disabled = true;
    msg.textContent = 'Spinning...';
    msg.className = 'message';
    reels.forEach(r => r.classList.add('spinning'));
    
    await new Promise(r => setTimeout(r, 800)); // Visual delay
    
    try {
        const formData = new FormData();
        formData.append('action', 'spin');
        formData.append('bet', bet);
        
        const response = await fetch(window.location.href, { method: 'POST', body: formData });
        const data = await response.json();
        
        if (data.error) {
            msg.textContent = data.error;
            msg.className = 'message text-red';
        } else {
            reels.forEach((r, i) => {
                r.classList.remove('spinning');
                r.textContent = data.reels[i];
            });
            
            if (data.multiplier > 0) {
                msg.textContent = `WIN! ${data.multiplier}x (+${data.profit.toFixed(2)})`;
                msg.className = 'message win';
            } else {
                msg.textContent = `LOSE (-${bet.toFixed(2)})`;
                msg.className = 'message lose';
            }
            
            balanceEl.textContent = data.balance.toFixed(2);
            newHashEl.textContent = data.new_hash;
        }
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