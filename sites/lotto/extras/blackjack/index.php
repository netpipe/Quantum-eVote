<?php
// ==========================================
// CONFIGURATION
// ==========================================
$SECRET_SALT      = 'change_this_to_a_random_salt_string_123';
$ENCRYPTION_KEY   = 'change_this_to_a_random_aes_key_456';
$DB_FILE          = 'casino.db';
$STARTING_BALANCE = 1000.00;
$NUM_DECKS        = 6;

// ==========================================
// DATABASE INITIALIZATION
// ==========================================
try {
    $pdo = new PDO('sqlite:' . $DB_FILE);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec("PRAGMA journal_mode=WAL;");
} catch (PDOException $e) {
    die("Database connection failed: " . $e->getMessage());
}

$pdo->exec("CREATE TABLE IF NOT EXISTS users (
    token TEXT PRIMARY KEY, username TEXT, balance REAL,
    server_seed TEXT, server_seed_hash TEXT, client_seed TEXT, nonce INTEGER
)");
$pdo->exec("CREATE TABLE IF NOT EXISTS spins (
    id INTEGER PRIMARY KEY AUTOINCREMENT, token TEXT, username TEXT,
    bet REAL, win REAL, profit REAL, timestamp INTEGER,
    server_seed TEXT, client_seed TEXT, nonce INTEGER
)");
$pdo->exec("CREATE TABLE IF NOT EXISTS bj_active_games (
    token TEXT PRIMARY KEY, data TEXT
)");

// ==========================================
// CORE HELPERS
// ==========================================
function encrypt($data) {
    global $ENCRYPTION_KEY;
    $iv = openssl_random_pseudo_bytes(openssl_cipher_iv_length('aes-256-cbc'));
    $enc = openssl_encrypt($data, 'aes-256-cbc', $ENCRYPTION_KEY, 0, $iv);
    return base64_encode($iv . $enc);
}
function decrypt($data) {
    global $ENCRYPTION_KEY;
    $data = base64_decode($data);
    $iv_len = openssl_cipher_iv_length('aes-256-cbc');
    $iv = substr($data, 0, $iv_len);
    return openssl_decrypt(substr($data, $iv_len), 'aes-256-cbc', $ENCRYPTION_KEY, 0, $iv);
}
function generate_name() {
    $adj = ['Lucky','Sneaky','Brave','Happy','Sleepy','Crypto','Moon','Diamond','Neon','Cyber'];
    $noun = ['Tiger','Panda','Fox','Eagle','Wolf','Ape','Whale','Shark','Falcon','Lion'];
    return $adj[array_rand($adj)] . $noun[array_rand($noun)] . rand(10, 999);
}
function build_history_html($spins) {
    $html = '';
    foreach ($spins as $s) {
        $cls = $s['profit'] >= 0 ? 'text-green' : 'text-red';
        $sign = $s['profit'] >= 0 ? '+' : '';
        $html .= "<tr><td>".htmlspecialchars($s['username'])."</td><td>".number_format($s['bet'],2).
                 "</td><td>".number_format($s['win'],2)."</td><td class='{$cls}'>{$sign}".
                 number_format($s['profit'],2)."</td><td>".date('H:i:s',$s['timestamp'])."</td></tr>";
    }
    return $html;
}

// ==========================================
// BLACKJACK LOGIC
// ==========================================
function card_rank_value($rank) {
    if ($rank == 'A') return 11;
    if (in_array($rank, ['K','Q','J','10'])) return 10;
    return intval($rank);
}
function hand_value($cards) {
    $total = 0; $aces = 0;
    foreach ($cards as $c) {
        if ($c['rank'] == 'A') { $total += 11; $aces++; }
        elseif (in_array($c['rank'], ['K','Q','J'])) { $total += 10; }
        else { $total += intval($c['rank']); }
    }
    while ($total > 21 && $aces > 0) { $total -= 10; $aces--; }
    return ['total' => $total, 'soft' => ($aces > 0)];
}
function generate_deck($server_seed, $client_seed, $nonce) {
    global $NUM_DECKS;
    $ranks = ['A','2','3','4','5','6','7','8','9','10','J','Q','K'];
    $suits = ['s','h','d','c'];
    $deck = [];
    for ($d = 0; $d < $NUM_DECKS; $d++)
        foreach ($suits as $s) foreach ($ranks as $r) $deck[] = ['rank'=>$r,'suit'=>$s];
    $count = count($deck);
    for ($i = $count - 1; $i > 0; $i--) {
        $hash = hash('sha512', $server_seed . $client_seed . $nonce . ':deck:' . $i);
        $j = hexdec(substr($hash, 0, 8)) % ($i + 1);
        $tmp = $deck[$i]; $deck[$i] = $deck[$j]; $deck[$j] = $tmp;
    }
    return $deck;
}
function draw_card($deck, &$game) {
    $card = $deck[$game['deck_index']];
    $game['deck_index']++;
    return $card;
}
function advance_hands(&$game) {
    while ($game['active_hand'] < count($game['player_hands']) &&
           $game['player_hands'][$game['active_hand']]['done']) {
        $game['active_hand']++;
    }
    return $game['active_hand'] >= count($game['player_hands']);
}

function build_state_response($game, $balance, $message = '') {
    $dealer_value = null;
    if ($game['dealer_hidden']) {
        $dealer_value = hand_value([$game['dealer_hand'][0]])['total'];
    } else {
        $dealer_value = hand_value($game['dealer_hand'])['total'];
    }
    $actions = ['hit'=>false,'stand'=>false,'double'=>false,'split'=>false];
    if ($game['state'] === 'player') {
        $h = $game['player_hands'][$game['active_hand']];
        $hv = hand_value($h['cards'])['total'];
        if ($hv < 21) {
            $actions['hit'] = true;
            $actions['stand'] = true;
            if (count($h['cards']) == 2) {
                $actions['double'] = ($balance >= $h['bet']);
                $same = (card_rank_value($h['cards'][0]['rank']) == card_rank_value($h['cards'][1]['rank']));
                $actions['split'] = ($same && count($game['player_hands']) < 4 && $balance >= $h['bet']);
            }
        }
    }
    return [
        'state' => $game['state'],
        'dealer_cards' => $game['dealer_hand'],
        'dealer_hidden' => $game['dealer_hidden'],
        'dealer_value' => $dealer_value,
        'player_hands' => $game['player_hands'],
        'active_hand' => $game['active_hand'],
        'actions' => $actions,
        'balance' => $balance,
        'message' => $message,
    ];
}

// Dealer plays + resolves all hands. Returns [payout, profit]. Mutates $game.
function finalize(&$game, $deck) {
    $game['dealer_hidden'] = false;
    $needs_dealer = false;
    foreach ($game['player_hands'] as $h) {
        $v = hand_value($h['cards'])['total'];
        if ($v <= 21 && !($h['blackjack'] ?? false)) { $needs_dealer = true; break; }
    }
    if ($needs_dealer) {
        while (hand_value($game['dealer_hand'])['total'] < 17) {
            $game['dealer_hand'][] = draw_card($deck, $game);
        }
    }
    $dealer_v = hand_value($game['dealer_hand'])['total'];
    $dealer_bj = (count($game['dealer_hand']) == 2 && $dealer_v == 21);
    $total_payout = 0; $total_bet = 0;
    foreach ($game['player_hands'] as &$h) {
        $total_bet += $h['bet'];
        $pv = hand_value($h['cards'])['total'];
        $is_bj = ($h['blackjack'] ?? false);
        if ($is_bj) {
            if ($dealer_bj) { $h['result']='push'; $h['payout']=$h['bet']; }
            else { $h['result']='blackjack'; $h['payout']=$h['bet']*2.5; }
        } elseif ($dealer_bj) { $h['result']='lose'; $h['payout']=0; }
        elseif ($pv > 21) { $h['result']='lose'; $h['payout']=0; }
        elseif ($dealer_v > 21) { $h['result']='win'; $h['payout']=$h['bet']*2; }
        elseif ($pv > $dealer_v) { $h['result']='win'; $h['payout']=$h['bet']*2; }
        elseif ($pv < $dealer_v) { $h['result']='lose'; $h['payout']=0; }
        else { $h['result']='push'; $h['payout']=$h['bet']; }
        $total_payout += $h['payout'];
    }
    unset($h);
    $game['state'] = 'done';
    return ['payout'=>$total_payout, 'bet'=>$total_bet, 'profit'=>$total_payout-$total_bet];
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
    $stmt = $pdo->prepare("INSERT INTO users (token,username,balance,server_seed,server_seed_hash,client_seed,nonce) VALUES (?,?,?,?,?,?,?)");
    $stmt->execute([$token,$username,$STARTING_BALANCE,encrypt($server_seed),$server_seed_hash,$client_seed,1]);
    $user = ['token'=>$token,'username'=>$username,'balance'=>$STARTING_BALANCE,
             'server_seed'=>$server_seed,'server_seed_hash'=>$server_seed_hash,
             'client_seed'=>$client_seed,'nonce'=>1];
} else {
    $user['server_seed'] = decrypt($user['server_seed']);
}

// Load active game
$active_game = null;
$stmt = $pdo->prepare("SELECT data FROM bj_active_games WHERE token = ?");
$stmt->execute([$token]);
$row = $stmt->fetch(PDO::FETCH_ASSOC);
if ($row) {
    $active_game = json_decode($row['data'], true);
    $active_game['server_seed'] = decrypt($active_game['server_seed']);
}

function save_game($pdo, $token, $game) {
    $g = $game;
    $g['server_seed'] = encrypt($g['server_seed']);
    $stmt = $pdo->prepare("INSERT OR REPLACE INTO bj_active_games (token, data) VALUES (?, ?)");
    $stmt->execute([$token, json_encode($g)]);
}
function delete_game($pdo, $token) {
    $pdo->prepare("DELETE FROM bj_active_games WHERE token = ?")->execute([$token]);
}

// ==========================================
// AJAX HANDLERS
// ==========================================
if (isset($_POST['action'])) {
    header('Content-Type: application/json');
    $action = $_POST['action'];

    // ---------- START / DEAL ----------
    if ($action === 'start') {
        if ($active_game) { echo json_encode(['error'=>'Game already in progress']); exit; }
        $bet = floatval($_POST['bet']);
        if ($bet <= 0 || $bet > $user['balance']) { echo json_encode(['error'=>'Invalid bet']); exit; }

        $new_balance = $user['balance'] - $bet;
        $pdo->prepare("UPDATE users SET balance=? WHERE token=?")->execute([$new_balance,$token]);

        $game = [
            'server_seed'=>$user['server_seed'], 'client_seed'=>$user['client_seed'], 'nonce'=>$user['nonce'],
            'deck_index'=>0, 'player_hands'=>[], 'active_hand'=>0,
            'dealer_hand'=>[], 'dealer_hidden'=>true, 'state'=>'player',
        ];
        $deck = generate_deck($game['server_seed'], $game['client_seed'], $game['nonce']);
        $pc1 = draw_card($deck,$game); $dc1 = draw_card($deck,$game);
        $pc2 = draw_card($deck,$game); $dc2 = draw_card($deck,$game);
        $game['player_hands'][] = ['cards'=>[$pc1,$pc2],'bet'=>$bet,'done'=>false,'doubled'=>false];
        $game['dealer_hand'] = [$dc1,$dc2];

        $pv = hand_value([$pc1,$pc2]); $dv = hand_value([$dc1,$dc2]);
        $p_bj = ($pv['total']==21); $d_bj = ($dv['total']==21);
        if ($p_bj) $game['player_hands'][0]['blackjack'] = true;

        $msg = 'Good luck!';
        if ($p_bj || $d_bj) {
            $res = finalize($game, $deck);
            $final_balance = $new_balance + $res['payout'];
            $pdo->prepare("UPDATE users SET balance=? WHERE token=?")->execute([$final_balance,$token]);
            // rotate seed
            $ns = bin2hex(random_bytes(16)); $nh = hash('sha256',$ns);
            $pdo->prepare("UPDATE users SET server_seed=?,server_seed_hash=?,nonce=nonce+1 WHERE token=?")
                ->execute([encrypt($ns),$nh,$token]);
            $pdo->prepare("INSERT INTO spins (token,username,bet,win,profit,timestamp,server_seed,client_seed,nonce) VALUES (?,?,?,?,?,?,?,?,?)")
                ->execute([$token,$user['username'],$res['bet'],$res['payout'],$res['profit'],time(),
                           $game['server_seed'],$game['client_seed'],$game['nonce']]);
            delete_game($pdo,$token);
            $recent = $pdo->query("SELECT username,bet,win,profit,timestamp FROM spins ORDER BY timestamp DESC LIMIT 15")->fetchAll(PDO::FETCH_ASSOC);
            $resp = build_state_response($game,$final_balance, $p_bj&&!$d_bj?'BLACKJACK!':($d_bj?'Dealer Blackjack':'Push'));
            $resp['done'] = true; $resp['profit'] = $res['profit'];
            $resp['new_hash'] = $nh; $resp['revealed_seed'] = $game['server_seed'];
            $resp['history_html'] = build_history_html($recent);
            echo json_encode($resp); exit;
        }

        save_game($pdo,$token,$game);
        echo json_encode(build_state_response($game,$new_balance,$msg));
        exit;
    }

    // All other actions require an active game
    if (!$active_game) { echo json_encode(['error'=>'No active game']); exit; }
    $game = $active_game;
    $deck = generate_deck($game['server_seed'], $game['client_seed'], $game['nonce']);
    $balance = $user['balance'];

    // ---------- HIT ----------
    if ($action === 'hit') {
        $h = &$game['player_hands'][$game['active_hand']];
        $h['cards'][] = draw_card($deck,$game);
        $tot = hand_value($h['cards'])['total'];
        if ($tot >= 21) $h['done'] = true;
    }
    // ---------- STAND ----------
    elseif ($action === 'stand') {
        $game['player_hands'][$game['active_hand']]['done'] = true;
    }
    // ---------- DOUBLE ----------
    elseif ($action === 'double') {
        $h = &$game['player_hands'][$game['active_hand']];
        if (count($h['cards']) != 2 || $balance < $h['bet']) { echo json_encode(['error'=>'Cannot double']); exit; }
        $balance -= $h['bet'];
        $pdo->prepare("UPDATE users SET balance=? WHERE token=?")->execute([$balance,$token]);
        $h['bet'] *= 2; $h['doubled'] = true;
        $h['cards'][] = draw_card($deck,$game);
        $h['done'] = true;
    }
    // ---------- SPLIT ----------
    elseif ($action === 'split') {
        $idx = $game['active_hand'];
        $h = $game['player_hands'][$idx];
        if (count($h['cards']) != 2 || $balance < $h['bet'] || count($game['player_hands']) >= 4 ||
            card_rank_value($h['cards'][0]['rank']) != card_rank_value($h['cards'][1]['rank'])) {
            echo json_encode(['error'=>'Cannot split']); exit;
        }
        $balance -= $h['bet'];
        $pdo->prepare("UPDATE users SET balance=? WHERE token=?")->execute([$balance,$token]);
        $c1=$h['cards'][0]; $c2=$h['cards'][1]; $bet=$h['bet'];
        $nc1 = draw_card($deck,$game); $nc2 = draw_card($deck,$game);
        $h1 = ['cards'=>[$c1,$nc1],'bet'=>$bet,'done'=>false,'doubled'=>false];
        $h2 = ['cards'=>[$c2,$nc2],'bet'=>$bet,'done'=>false,'doubled'=>false];
        if (hand_value($h1['cards'])['total']==21) $h1['done']=true;
        if (hand_value($h2['cards'])['total']==21) $h2['done']=true;
        array_splice($game['player_hands'], $idx, 1, [$h1,$h2]);
    }

    $all_done = advance_hands($game);
    $msg = '';

    if ($all_done) {
        $res = finalize($game, $deck);
        $balance += $res['payout'];
        $pdo->prepare("UPDATE users SET balance=? WHERE token=?")->execute([$balance,$token]);
        $ns = bin2hex(random_bytes(16)); $nh = hash('sha256',$ns);
        $pdo->prepare("UPDATE users SET server_seed=?,server_seed_hash=?,nonce=nonce+1 WHERE token=?")
            ->execute([encrypt($ns),$nh,$token]);
        $pdo->prepare("INSERT INTO spins (token,username,bet,win,profit,timestamp,server_seed,client_seed,nonce) VALUES (?,?,?,?,?,?,?,?,?)")
            ->execute([$token,$user['username'],$res['bet'],$res['payout'],$res['profit'],time(),
                       $game['server_seed'],$game['client_seed'],$game['nonce']]);
        delete_game($pdo,$token);
        $recent = $pdo->query("SELECT username,bet,win,profit,timestamp FROM spins ORDER BY timestamp DESC LIMIT 15")->fetchAll(PDO::FETCH_ASSOC);
        if ($res['profit'] > 0) $msg = "You won +".number_format($res['profit'],2)."!";
        elseif ($res['profit'] < 0) $msg = "You lost ".number_format($res['profit'],2).".";
        else $msg = "Push.";
        $resp = build_state_response($game,$balance,$msg);
        $resp['done'] = true; $resp['profit'] = $res['profit'];
        $resp['new_hash'] = $nh; $resp['revealed_seed'] = $game['server_seed'];
        $resp['history_html'] = build_history_html($recent);
        echo json_encode($resp); exit;
    }

    save_game($pdo,$token,$game);
    echo json_encode(build_state_response($game,$balance,$msg));
    exit;
}

$recent = $pdo->query("SELECT username,bet,win,profit,timestamp FROM spins ORDER BY timestamp DESC LIMIT 15")->fetchAll(PDO::FETCH_ASSOC);
$initial_state = null;
if ($active_game) {
    $initial_state = build_state_response($active_game, $user['balance']);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Provably Fair Blackjack</title>
<style>
    body{font-family:'Segoe UI',sans-serif;background:#0f0f13;color:#e0e0e0;display:flex;flex-direction:column;align-items:center;margin:0;padding:20px}
    .container{max-width:900px;width:100%;background:#1a1a24;padding:30px;border-radius:15px;box-shadow:0 10px 30px rgba(0,0,0,.5);border:1px solid #2a2a35}
    h1{text-align:center;color:#ffcc00;text-shadow:0 0 10px rgba(255,204,0,.5);margin-top:0}
    .header-info{display:flex;justify-content:space-between;margin-bottom:20px;font-size:1.1em;flex-wrap:wrap}
    .balance{color:#00ff00;font-weight:bold;font-size:1.3em}
    .username{color:#00ccff}
    .table{background:radial-gradient(ellipse at center,#1b5e3a 0%,#0d3321 100%);border-radius:20px;padding:30px 20px;margin-bottom:20px;border:4px solid #3a2a1a;min-height:320px;display:flex;flex-direction:column;justify-content:space-between}
    .zone-label{font-size:.8em;text-transform:uppercase;letter-spacing:2px;color:rgba(255,255,255,.5);margin-bottom:8px}
    .cards-row{display:flex;align-items:center;min-height:90px;flex-wrap:wrap}
    .card{width:60px;height:84px;background:#fff;border-radius:8px;display:inline-flex;flex-direction:column;align-items:center;justify-content:center;font-weight:bold;box-shadow:0 4px 8px rgba(0,0,0,.4);margin-right:-22px;position:relative;font-size:1.1em;animation:dealIn .3s ease-out}
    .card:last-child{margin-right:0}
    .card.red{color:#d9534f}.card.black{color:#222}
    .card .rank{font-size:1.3em;line-height:1}
    .card .suit{font-size:1.4em;line-height:1}
    .card.back{background:repeating-linear-gradient(45deg,#2a2a35,#2a2a35 6px,#1a1a24 6px,#1a1a24 12px);border:2px solid #ffcc00}
    @keyframes dealIn{0%{transform:translateY(-30px) scale(.5);opacity:0}100%{transform:translateY(0) scale(1);opacity:1}}
    .value-badge{display:inline-block;background:rgba(0,0,0,.6);padding:4px 12px;border-radius:20px;margin-left:15px;font-size:1.1em;font-weight:bold}
    #player-hands{display:flex;gap:25px;flex-wrap:wrap}
    .hand{padding:10px;border-radius:12px;border:2px solid transparent;transition:all .2s}
    .hand.active{border-color:#ffcc00;background:rgba(255,204,0,.08);box-shadow:0 0 15px rgba(255,204,0,.2)}
    .hand-info{margin-top:8px;font-size:.9em;display:flex;gap:10px;align-items:center;flex-wrap:wrap}
    .result-badge{padding:3px 10px;border-radius:12px;font-weight:bold;font-size:.9em}
    .result-win{background:#00aa44;color:#fff}
    .result-lose{background:#cc2222;color:#fff}
    .result-push{background:#888;color:#fff}
    .result-blackjack{background:#ffcc00;color:#000}
    .message{text-align:center;font-size:1.5em;font-weight:bold;height:40px;margin:15px 0;display:flex;align-items:center;justify-content:center}
    .text-green{color:#00ff00}.text-red{color:#ff4444}.text-gold{color:#ffcc00}
    .controls{background:#0a0a0f;padding:20px;border-radius:10px;border:1px solid #333;display:flex;gap:12px;align-items:center;justify-content:center;flex-wrap:wrap;margin-bottom:20px}
    .controls input{padding:12px;font-size:1.1em;background:#1a1a24;color:#fff;border:1px solid #444;border-radius:5px;text-align:center;width:110px}
    button{padding:14px 28px;font-size:1.1em;background:linear-gradient(45deg,#ff0055,#ffcc00);color:#000;border:none;border-radius:50px;cursor:pointer;font-weight:bold;box-shadow:0 4px 15px rgba(255,0,85,.4);transition:transform .1s}
    button:active{transform:scale(.95)}
    button:disabled{opacity:.35;cursor:not-allowed;background:#444;box-shadow:none}
    .btn-action{background:linear-gradient(45deg,#0077ff,#00ccff)}
    .btn-stand{background:linear-gradient(45deg,#ff8800,#ffcc00)}
    #action-buttons{display:none;gap:12px;justify-content:center;flex-wrap:wrap;margin-bottom:20px}
    .pf-info{margin-top:30px;background:#0f0f13;padding:15px;border-radius:8px;font-size:.85em;color:#888;word-break:break-all}
    .pf-info strong{color:#ccc}
    table{width:100%;border-collapse:collapse;margin-top:10px}
    th,td{padding:10px;text-align:left;border-bottom:1px solid #2a2a35;font-size:.9em}
    th{color:#ffcc00}
    @media(max-width:600px){.card{width:46px;height:66px;margin-right:-18px}.card .rank{font-size:1.1em}.card .suit{font-size:1.1em}}
</style>
</head>
<body>
<div class="container">
    <h1>Provably Fair Blackjack</h1>
    <div class="header-info">
        <span class="username">Player: <?= htmlspecialchars($user['username']) ?></span>
        <span>Balance: <span class="balance" id="balance"><?= number_format($user['balance'],2) ?></span> Credits</span>
    </div>

    <div class="table">
        <div>
            <div class="zone-label">Dealer <span class="value-badge" id="dealer-value"></span></div>
            <div class="cards-row" id="dealer-cards"></div>
        </div>
        <div>
            <div class="zone-label">Your Hands</div>
            <div id="player-hands"></div>
        </div>
    </div>

    <div class="message" id="message">Place your bet and deal!</div>

    <div id="action-buttons">
        <button class="btn-action" id="btn-hit" onclick="doAction('hit')">HIT</button>
        <button class="btn-stand" id="btn-stand" onclick="doAction('stand')">STAND</button>
        <button id="btn-double" onclick="doAction('double')">DOUBLE</button>
        <button id="btn-split" onclick="doAction('split')">SPLIT</button>
    </div>

    <div class="controls" id="bet-controls">
        <label>Bet</label>
        <input type="number" id="bet" value="10" min="1" step="1">
        <button id="btn-deal" onclick="startGame()">DEAL</button>
    </div>

    <div class="pf-info">
        <h3>Provably Fair Info</h3>
        <p><strong>Server Seed Hash:</strong> <span id="new-hash"><?= $user['server_seed_hash'] ?></span></p>
        <p><strong>Client Seed:</strong> <?= $user['client_seed'] ?></p>
        <p><strong>Next Nonce:</strong> <span id="next-nonce"><?= $user['nonce'] ?></span></p>
        <p><em>The <?= $NUM_DECKS ?>-deck shoe is shuffled via Fisher-Yates using SHA512(ServerSeed + ClientSeed + Nonce + ":deck:" + i). The deck is regenerated deterministically from the committed seed.</em></p>
    </div>

    <div class="history">
        <h2>Recent Hands</h2>
        <table>
            <thead><tr><th>Player</th><th>Bet</th><th>Win</th><th>Profit</th><th>Time</th></tr></thead>
            <tbody id="history-body"><?= build_history_html($recent) ?></tbody>
        </table>
    </div>
</div>

<script>
const SUITS = {s:'♠',h:'♥',d:'♦',c:'♣'};
let busy = false;

function cardHtml(card, hidden) {
    if (hidden) return '<div class="card back"></div>';
    const color = (card.suit==='h'||card.suit==='d')?'red':'black';
    return `<div class="card ${color}"><span class="rank">${card.rank}</span><span class="suit">${SUITS[card.suit]}</span></div>`;
}
function handValue(cards) {
    let total=0, aces=0;
    cards.forEach(c=>{
        if(c.rank==='A'){total+=11;aces++;}
        else if(['K','Q','J'].includes(c.rank)) total+=10;
        else total+=parseInt(c.rank);
    });
    while(total>21 && aces>0){total-=10;aces--;}
    return {total, soft:aces>0};
}
function resultBadge(result) {
    const map = {win:['WIN','result-win'],lose:['LOSE','result-lose'],push:['PUSH','result-push'],blackjack:['BLACKJACK','result-blackjack']};
    const m = map[result];
    return m ? `<span class="result-badge ${m[1]}">${m[0]}</span>` : '';
}

function renderState(d) {
    // Dealer
    const dc = document.getElementById('dealer-cards');
    dc.innerHTML = '';
    d.dealer_cards.forEach((c,i)=>{
        dc.innerHTML += cardHtml(c, d.dealer_hidden && i===1);
    });
    document.getElementById('dealer-value').textContent = d.dealer_hidden ? d.dealer_value+' + ?' : d.dealer_value;

    // Player hands
    const ph = document.getElementById('player-hands');
    ph.innerHTML = '';
    d.player_hands.forEach((hand, idx)=>{
        const isActive = (idx===d.active_hand && d.state==='player');
        let cardsHtml='';
        hand.cards.forEach(c=>{ cardsHtml += cardHtml(c,false); });
        const v = handValue(hand.cards);
        const badge = hand.result ? resultBadge(hand.result) : '';
        ph.innerHTML += `
            <div class="hand ${isActive?'active':''}">
                <div class="cards-row">${cardsHtml}</div>
                <div class="hand-info">
                    <span>${v.total}${v.soft?' (soft)':''}</span>
                    <span>Bet: ${hand.bet}</span>
                    ${badge}
                </div>
            </div>`;
    });

    // Balance
    document.getElementById('balance').textContent = d.balance.toFixed(2);

    // Buttons
    const inGame = (d.state==='player');
    document.getElementById('action-buttons').style.display = inGame?'flex':'none';
    document.getElementById('bet-controls').style.display = inGame?'none':'flex';
    if (inGame) {
        document.getElementById('btn-hit').disabled = !d.actions.hit;
        document.getElementById('btn-stand').disabled = !d.actions.stand;
        document.getElementById('btn-double').disabled = !d.actions.double;
        document.getElementById('btn-split').disabled = !d.actions.split;
    }

    if (d.message) {
        const m = document.getElementById('message');
        m.textContent = d.message;
        m.className = 'message ' + (d.profit>0?'text-green':(d.profit<0?'text-red':'text-gold'));
    }
    if (d.new_hash) document.getElementById('new-hash').textContent = d.new_hash;
    if (d.history_html) document.getElementById('history-body').innerHTML = d.history_html;
    if (d.done) {
        // allow new game after a moment
        setTimeout(()=>{ document.getElementById('message').textContent='Place your bet and deal!'; }, 3000);
    }
}

async function postAction(data) {
    busy = true;
    try {
        const fd = new FormData();
        for (const k in data) fd.append(k, data[k]);
        const resp = await fetch(window.location.href, {method:'POST', body:fd});
        const json = await resp.json();
        if (json.error) { alert(json.error); return; }
        renderState(json);
    } catch(e) { alert('Server error'); }
    finally { busy = false; }
}

function startGame() {
    if (busy) return;
    const bet = parseFloat(document.getElementById('bet').value);
    if (isNaN(bet)||bet<=0){alert('Enter a valid bet');return;}
    postAction({action:'start', bet:bet});
}
function doAction(a) {
    if (busy) return;
    postAction({action:a});
}

<?php if ($initial_state): ?>
renderState(<?= json_encode($initial_state) ?>);
<?php endif; ?>
</script>
</body>
</html>