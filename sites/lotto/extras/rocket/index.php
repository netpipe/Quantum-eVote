<?php
// ==========================================
// CONFIGURATION
// ==========================================
$SECRET_SALT      = 'change_this_to_a_random_salt_string_123';
$ENCRYPTION_KEY   = 'change_this_to_a_random_aes_key_456';
$DB_FILE          = 'casino.db';
$STARTING_BALANCE = 1000.00;
define('GROWTH_K', 0.15);   // multiplier = e^(K*t). MUST match JS 'K'.
define('HOUSE_EDGE', 0.01);
define('MAX_CRASH', 1000.00);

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
$pdo->exec("CREATE TABLE IF NOT EXISTS crash_rounds (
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
function get_balance($pdo, $token) {
    $stmt = $pdo->prepare("SELECT balance FROM users WHERE token = ?");
    $stmt->execute([$token]);
    return floatval($stmt->fetchColumn());
}

// ==========================================
// CRASH LOGIC
// ==========================================
function generate_crash_point($server_seed, $client_seed, $nonce) {
    $hash = hash('sha512', $server_seed . $client_seed . $nonce);
    $h = hexdec(substr($hash, 0, 12));
    $r = $h / pow(2, 48);
    if ($r < HOUSE_EDGE) return 1.00;
    $crash = floor(((1 - HOUSE_EDGE) / (1 - $r)) * 100) / 100;
    return min($crash, MAX_CRASH);
}
function current_multiplier($start_ms) {
    $elapsed = (microtime(true) * 1000 - $start_ms) / 1000.0;
    if ($elapsed < 0) $elapsed = 0;
    return exp(GROWTH_K * $elapsed);
}
function save_round($pdo, $token, $game) {
    $stmt = $pdo->prepare("INSERT OR REPLACE INTO crash_rounds (token, data) VALUES (?, ?)");
    $stmt->execute([$token, encrypt(json_encode($game))]);
}
function load_round($pdo, $token) {
    $stmt = $pdo->prepare("SELECT data FROM crash_rounds WHERE token = ?");
    $stmt->execute([$token]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    return json_decode(decrypt($row['data']), true);
}
function delete_round($pdo, $token) {
    $pdo->prepare("DELETE FROM crash_rounds WHERE token = ?")->execute([$token]);
}

function public_rockets($rockets, $cm = null) {
    $out = [];
    foreach ($rockets as $i => $r) {
        $status = $r['status']; $cash_mult = $r['cash_mult'];
        if ($status === 'flying' && $r['auto_target'] > 0 && $cm !== null && $cm >= $r['auto_target']) {
            $status = 'cashed'; $cash_mult = $r['auto_target'];
        }
        $out[] = ['index'=>$i,'bet'=>$r['bet'],'auto_target'=>$r['auto_target'],'status'=>$status,'cash_mult'=>$cash_mult];
    }
    return $out;
}
function apply_credits(&$game, $pdo, $token) {
    $amt = 0;
    foreach ($game['rockets'] as &$r) {
        if ($r['status'] === 'cashed' && !$r['credited']) {
            $r['credited'] = true;
            $amt += $r['bet'] * $r['cash_mult'];
        }
    }
    unset($r);
    if ($amt > 0) $pdo->prepare("UPDATE users SET balance = balance + ? WHERE token = ?")->execute([$amt, $token]);
    return $amt;
}
function complete_round(&$game, $pdo, $token, $user) {
    $total_win = 0;
    foreach ($game['rockets'] as $r) if ($r['status'] === 'cashed') $total_win += $r['bet'] * $r['cash_mult'];
    $profit = $total_win - $game['total_bet'];
    $ns = bin2hex(random_bytes(16)); $nh = hash('sha256', $ns);
    $pdo->prepare("UPDATE users SET server_seed=?, server_seed_hash=?, nonce=nonce+1 WHERE token=?")
        ->execute([encrypt($ns), $nh, $token]);
    $pdo->prepare("INSERT INTO spins (token,username,bet,win,profit,timestamp,server_seed,client_seed,nonce) VALUES (?,?,?,?,?,?,?,?,?)")
        ->execute([$token,$user['username'],$game['total_bet'],$total_win,$profit,time(),$game['server_seed'],$game['client_seed'],$game['nonce']]);
    delete_round($pdo, $token);
    return ['profit'=>$profit,'new_hash'=>$nh,'revealed_seed'=>$game['server_seed'],'nonce'=>$game['nonce']+1];
}
function finalize_crash(&$game, $pdo, $token, $user) {
    $crash = $game['crash_point'];
    foreach ($game['rockets'] as &$r) {
        if ($r['status'] === 'flying') {
            if ($r['auto_target'] > 0 && $r['auto_target'] <= $crash) { $r['status']='cashed'; $r['cash_mult']=$r['auto_target']; }
            else { $r['status']='lost'; }
        }
    }
    unset($r);
    apply_credits($game, $pdo, $token);
    $info = complete_round($game, $pdo, $token, $user);
    $balance = get_balance($pdo, $token);
    $recent = $pdo->query("SELECT username,bet,win,profit,timestamp FROM spins ORDER BY timestamp DESC LIMIT 15")->fetchAll(PDO::FETCH_ASSOC);
    return ['in_round'=>false,'crashed'=>true,'crash_point'=>$crash,'multiplier'=>$crash,
            'rockets'=>public_rockets($game['rockets']),'profit'=>$info['profit'],'balance'=>$balance,
            'new_hash'=>$info['new_hash'],'revealed_seed'=>$info['revealed_seed'],
            'history_html'=>build_history_html($recent)];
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
    $user = ['token'=>$token,'username'=>$username,'balance'=>$STARTING_BALANCE,'server_seed'=>$server_seed,
             'server_seed_hash'=>$server_seed_hash,'client_seed'=>$client_seed,'nonce'=>1];
} else {
    $user['server_seed'] = decrypt($user['server_seed']);
}

$active_round = load_round($pdo, $token);

// ==========================================
// AJAX HANDLERS
// ==========================================
if (isset($_POST['action'])) {
    header('Content-Type: application/json');
    $action = $_POST['action'];

    if ($action === 'start') {
        if ($active_round) { echo json_encode(['error'=>'Round already in progress']); exit; }
        $rockets_in = json_decode($_POST['rockets'] ?? '[]', true);
        if (!is_array($rockets_in)) { echo json_encode(['error'=>'Bad input']); exit; }
        $rockets = []; $total_bet = 0;
        foreach ($rockets_in as $r) {
            $bet = floatval($r['bet'] ?? 0); $auto = floatval($r['auto'] ?? 0);
            if ($bet <= 0) continue;
            if ($auto > 0 && $auto < 1.01) $auto = 1.01;
            if ($auto > MAX_CRASH) $auto = MAX_CRASH;
            $rockets[] = ['bet'=>$bet,'auto_target'=>$auto,'status'=>'flying','cash_mult'=>null,'credited'=>false];
            $total_bet += $bet;
        }
        if (count($rockets) === 0) { echo json_encode(['error'=>'Set at least one bet']); exit; }
        if (count($rockets) > 3) { echo json_encode(['error'=>'Max 3 rockets']); exit; }
        if ($total_bet > $user['balance']) { echo json_encode(['error'=>'Insufficient balance']); exit; }
        $new_balance = $user['balance'] - $total_bet;
        $pdo->prepare("UPDATE users SET balance=? WHERE token=?")->execute([$new_balance,$token]);
        $crash_point = generate_crash_point($user['server_seed'], $user['client_seed'], $user['nonce']);
        $game = ['start_time'=>round(microtime(true)*1000),'crash_point'=>$crash_point,'rockets'=>$rockets,
                 'server_seed'=>$user['server_seed'],'client_seed'=>$user['client_seed'],'nonce'=>$user['nonce'],'total_bet'=>$total_bet];
        save_round($pdo, $token, $game);
        echo json_encode(['ok'=>true,'start_time'=>$game['start_time'],'rockets'=>public_rockets($rockets),'balance'=>$new_balance]);
        exit;
    }

    if ($action === 'tick') {
        $game = load_round($pdo, $token);
        if (!$game) { echo json_encode(['in_round'=>false]); exit; }
        $cm = current_multiplier($game['start_time']);
        if ($cm >= $game['crash_point']) { echo json_encode(finalize_crash($game,$pdo,$token,$user)); exit; }
        echo json_encode(['in_round'=>true,'crashed'=>false,'multiplier'=>$cm,'rockets'=>public_rockets($game['rockets'],$cm),'balance'=>get_balance($pdo,$token)]);
        exit;
    }

    if ($action === 'cashout') {
        $game = load_round($pdo, $token);
        if (!$game) { echo json_encode(['error'=>'No active round']); exit; }
        $idx = intval($_POST['index'] ?? -1);
        if (!isset($game['rockets'][$idx]) || $game['rockets'][$idx]['status'] !== 'flying') { echo json_encode(['error'=>'Cannot cash out']); exit; }
        $cm = current_multiplier($game['start_time']);
        if ($cm >= $game['crash_point']) { echo json_encode(finalize_crash($game,$pdo,$token,$user)); exit; }
        $game['rockets'][$idx]['status'] = 'cashed';
        $game['rockets'][$idx]['cash_mult'] = $cm;
        $game['rockets'][$idx]['credited'] = true;
        $win = $game['rockets'][$idx]['bet'] * $cm;
        $pdo->prepare("UPDATE users SET balance = balance + ? WHERE token = ?")->execute([$win,$token]);
        save_round($pdo, $token, $game);
        $all = true;
        foreach ($game['rockets'] as $r) if ($r['status'] === 'flying') { $all = false; break; }
        if ($all) {
            $info = complete_round($game,$pdo,$token,$user);
            $recent = $pdo->query("SELECT username,bet,win,profit,timestamp FROM spins ORDER BY timestamp DESC LIMIT 15")->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode(['in_round'=>false,'crashed'=>false,'done'=>true,'crash_point'=>$game['crash_point'],'multiplier'=>$cm,
                'rockets'=>public_rockets($game['rockets']),'profit'=>$info['profit'],'balance'=>get_balance($pdo,$token),
                'new_hash'=>$info['new_hash'],'revealed_seed'=>$info['revealed_seed'],'history_html'=>build_history_html($recent)]);
            exit;
        }
        echo json_encode(['in_round'=>true,'crashed'=>false,'multiplier'=>$cm,'rockets'=>public_rockets($game['rockets'],$cm),'balance'=>get_balance($pdo,$token)]);
        exit;
    }
}

$recent = $pdo->query("SELECT username,bet,win,profit,timestamp FROM spins ORDER BY timestamp DESC LIMIT 15")->fetchAll(PDO::FETCH_ASSOC);
$initial_round = null;
if ($active_round) {
    $cm = current_multiplier($active_round['start_time']);
    $initial_round = ['start_time'=>$active_round['start_time'],'rockets'=>public_rockets($active_round['rockets'], $cm < $active_round['crash_point'] ? $cm : null)];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Provably Fair 3-Rocket Crash</title>
<style>
    body{font-family:'Segoe UI',sans-serif;background:#0a0a12;color:#e0e0e0;display:flex;flex-direction:column;align-items:center;margin:0;padding:20px}
    .container{max-width:900px;width:100%;background:#14141f;padding:30px;border-radius:15px;box-shadow:0 10px 30px rgba(0,0,0,.6);border:1px solid #2a2a3a}
    h1{text-align:center;color:#ff6b35;text-shadow:0 0 15px rgba(255,107,53,.5);margin-top:0}
    .header-info{display:flex;justify-content:space-between;margin-bottom:20px;font-size:1.1em;flex-wrap:wrap}
    .balance{color:#00ff88;font-weight:bold;font-size:1.3em}
    .username{color:#00ccff}
    .crash-display{position:relative;background:radial-gradient(ellipse at bottom,#1a1a2e 0%,#0a0a12 100%);border-radius:15px;padding:40px 20px;text-align:center;margin-bottom:20px;border:1px solid #2a2a3a;overflow:hidden;min-height:160px}
    .crash-display::before{content:'';position:absolute;inset:0;background-image:radial-gradient(1px 1px at 20px 30px,#fff,transparent),radial-gradient(1px 1px at 60px 70px,#aaa,transparent),radial-gradient(1px 1px at 90px 40px,#fff,transparent),radial-gradient(1px 1px at 130px 80px,#888,transparent),radial-gradient(1px 1px at 160px 20px,#fff,transparent);background-size:200px 100px;opacity:.4}
    .mult-big{font-size:4em;font-weight:bold;color:#00ff88;text-shadow:0 0 25px rgba(0,255,136,.5);position:relative;transition:color .15s}
    .mult-big.crashed{color:#ff4444;text-shadow:0 0 25px rgba(255,68,68,.7)}
    .crash-msg{position:relative;font-size:1.1em;color:#888;margin-top:8px;height:24px}
    .rockets-row{display:flex;gap:15px;margin-bottom:20px;flex-wrap:wrap}
    .rocket-panel{flex:1;min-width:200px;background:#0f0f1a;border-radius:12px;padding:15px;border:1px solid #2a2a3a;display:flex;flex-direction:column;gap:8px;align-items:center}
    .ship{font-size:2.2em;transition:transform .2s;height:50px;display:flex;align-items:center}
    .fields{display:flex;gap:8px;width:100%}
    .fields label{flex:1;font-size:.75em;color:#888;display:flex;flex-direction:column;gap:3px}
    .fields input{width:100%;padding:8px;background:#1a1a28;color:#fff;border:1px solid #3a3a4a;border-radius:5px;text-align:center;box-sizing:border-box}
    .rstatus{font-size:.9em;color:#888;min-height:20px;text-align:center}
    .btn-cash{padding:10px;width:100%;font-size:1em;background:linear-gradient(45deg,#00aa55,#00ff88);color:#000;border:none;border-radius:8px;cursor:pointer;font-weight:bold}
    .btn-cash:disabled{opacity:.3;cursor:not-allowed;background:#444}
    #btn-launch{padding:16px 40px;font-size:1.3em;background:linear-gradient(45deg,#ff6b35,#ffcc00);color:#000;border:none;border-radius:50px;cursor:pointer;font-weight:bold;display:block;margin:0 auto;box-shadow:0 4px 20px rgba(255,107,53,.4)}
    #btn-launch:disabled{opacity:.4;cursor:not-allowed}
    .text-green{color:#00ff88}.text-red{color:#ff4444}
    .pf-info{margin-top:30px;background:#0a0a12;padding:15px;border-radius:8px;font-size:.85em;color:#888;word-break:break-all}
    .pf-info strong{color:#ccc}
    table{width:100%;border-collapse:collapse;margin-top:10px}
    th,td{padding:10px;text-align:left;border-bottom:1px solid #2a2a3a;font-size:.9em}
    th{color:#ff6b35}
    @media(max-width:600px){.mult-big{font-size:3em}.rockets-row{flex-direction:column}}
</style>
</head>
<body>
<div class="container">
    <h1>🚀 3-Rocket Crash</h1>
    <div class="header-info">
        <span class="username">Player: <?= htmlspecialchars($user['username']) ?></span>
        <span>Balance: <span class="balance" id="balance"><?= number_format($user['balance'],2) ?></span> Credits</span>
    </div>

    <div class="crash-display">
        <div class="mult-big" id="mult-display">1.00x</div>
        <div class="crash-msg" id="crash-msg">Set your bets and launch!</div>
    </div>

    <div class="rockets-row">
        <?php for ($i = 0; $i < 3; $i++): ?>
        <div class="rocket-panel">
            <div class="ship" id="ship-<?= $i ?>">🚀</div>
            <div class="fields">
                <label>Bet<input type="number" id="bet-<?= $i ?>" value="10" min="1" step="1"></label>
                <label>Auto @<input type="number" id="auto-<?= $i ?>" placeholder="manual" step="0.01" min="0"></label>
            </div>
            <div class="rstatus" id="status-<?= $i ?>">Ready</div>
            <button class="btn-cash" id="cash-<?= $i ?>" onclick="cashoutRocket(<?= $i ?>)" disabled>CASH OUT</button>
        </div>
        <?php endfor; ?>
    </div>

    <button id="btn-launch" onclick="launch()">🚀 LAUNCH</button>

    <div class="pf-info">
        <h3>Provably Fair (1% House Edge)</h3>
        <p><strong>Server Seed Hash:</strong> <span id="new-hash"><?= $user['server_seed_hash'] ?></span></p>
        <p><strong>Client Seed:</strong> <?= $user['client_seed'] ?></p>
        <p><strong>Next Nonce:</strong> <span id="next-nonce"><?= $user['nonce'] ?></span></p>
        <p><em>Crash point = floor(((1-edge)/(1-r))*100)/100 where r is derived from SHA512(ServerSeed + ClientSeed + Nonce). This gives P(crash ≥ x) = 0.99/x — a true 1% house edge. The crash point is never sent to your browser until the round ends.</em></p>
    </div>

    <div class="history">
        <h2>Recent Rounds</h2>
        <table>
            <thead><tr><th>Player</th><th>Bet</th><th>Win</th><th>Profit</th><th>Time</th></tr></thead>
            <tbody id="history-body"><?= build_history_html($recent) ?></tbody>
        </table>
    </div>
</div>

<script>
const K = 0.15; // MUST match PHP GROWTH_K
let inRound=false, crashed=false, crashedAt=null, startTime=0;
let pollTimer=null, animId=null, busy=false;

async function post(data) {
    const fd = new FormData();
    for (const k in data) fd.append(k, data[k]);
    const r = await fetch(window.location.href, {method:'POST', body:fd});
    return await r.json();
}
function setBalance(b){ document.getElementById('balance').textContent = b.toFixed(2); }

function animate() {
    if (!inRound) return;
    let m = crashed ? crashedAt : Math.exp(K * Math.max(0,(Date.now()-startTime)/1000));
    const disp = document.getElementById('mult-display');
    disp.textContent = m.toFixed(2) + 'x';
    const progress = Math.min(1, Math.log(Math.max(1,m)) / Math.log(1000));
    for (let i=0;i<3;i++) {
        const ship = document.getElementById('ship-'+i);
        if (ship.textContent === '🚀') ship.style.transform = 'translateY(' + (-progress*30) + 'px)';
    }
    animId = requestAnimationFrame(animate);
}
function startLoops(){ animId=requestAnimationFrame(animate); pollTimer=setInterval(poll,120); }
function stopLoops(){ if(animId)cancelAnimationFrame(animId); if(pollTimer)clearInterval(pollTimer); animId=null; pollTimer=null; }

async function poll() {
    if (!inRound) return;
    let resp; try { resp = await post({action:'tick'}); } catch(e){ return; }
    if (!resp) return;
    if (resp.crashed) { handleCrash(resp); return; }
    if (!resp.in_round) { resetControls(); return; }
    // sync client clock to server multiplier
    if (resp.multiplier && resp.multiplier > 1) {
        startTime = Date.now() - (Math.log(resp.multiplier)/K)*1000;
    }
    setBalance(resp.balance);
    updateRocketPanels(resp.rockets);
}

function updateRocketPanels(rockets) {
    rockets.forEach(r => {
        const i=r.index, status=document.getElementById('status-'+i),
              ship=document.getElementById('ship-'+i), cash=document.getElementById('cash-'+i);
        if (r.status==='flying') {
            ship.textContent='🚀';
            status.textContent = r.auto_target>0 ? ('Auto @ '+r.auto_target.toFixed(2)+'x') : 'Flying...';
            status.className='rstatus';
            cash.disabled = !inRound;
        } else if (r.status==='cashed') {
            ship.textContent='🚀';
            status.textContent='Cashed @ '+r.cash_mult.toFixed(2)+'x (+'+((r.bet*r.cash_mult)-r.bet).toFixed(2)+')';
            status.className='rstatus text-green';
            cash.disabled=true;
        } else {
            ship.textContent='💥';
            status.textContent='Lost';
            status.className='rstatus text-red';
            cash.disabled=true;
        }
    });
}

function handleCrash(resp) {
    crashed=true; crashedAt=resp.crash_point; inRound=false;
    stopLoops();
    const disp=document.getElementById('mult-display');
    disp.textContent=resp.crash_point.toFixed(2)+'x';
    disp.classList.add('crashed');
    const msg=document.getElementById('crash-msg');
    msg.textContent='💥 CRASHED @ '+resp.crash_point.toFixed(2)+'x — '+(resp.profit>=0?'+':'')+resp.profit.toFixed(2);
    msg.className='crash-msg '+(resp.profit>=0?'text-green':'text-red');
    setBalance(resp.balance);
    updateRocketPanels(resp.rockets);
    if(resp.history_html)document.getElementById('history-body').innerHTML=resp.history_html;
    if(resp.new_hash)document.getElementById('new-hash').textContent=resp.new_hash;
    resetControls();
}
function handleDone(resp) {
    inRound=false; stopLoops();
    const msg=document.getElementById('crash-msg');
    msg.textContent='All rockets cashed! '+(resp.profit>=0?'+':'')+resp.profit.toFixed(2);
    msg.className='crash-msg '+(resp.profit>=0?'text-green':'text-red');
    setBalance(resp.balance);
    updateRocketPanels(resp.rockets);
    if(resp.history_html)document.getElementById('history-body').innerHTML=resp.history_html;
    if(resp.new_hash)document.getElementById('new-hash').textContent=resp.new_hash;
    resetControls();
}

function setupRocketPanels(rockets) {
    for(let i=0;i<3;i++){
        document.getElementById('status-'+i).textContent='—';
        document.getElementById('status-'+i).className='rstatus';
        document.getElementById('ship-'+i).textContent='🚀';
        document.getElementById('ship-'+i).style.transform='';
        document.getElementById('cash-'+i).disabled=true;
        document.getElementById('bet-'+i).disabled=true;
        document.getElementById('auto-'+i).disabled=true;
    }
    rockets.forEach(r=>{
        const i=r.index;
        document.getElementById('status-'+i).textContent = r.auto_target>0?('Auto @ '+r.auto_target.toFixed(2)+'x'):'Flying...';
        document.getElementById('cash-'+i).disabled=false;
    });
    document.getElementById('btn-launch').disabled=true;
}
function resetControls() {
    inRound=false;
    for(let i=0;i<3;i++){
        document.getElementById('bet-'+i).disabled=false;
        document.getElementById('auto-'+i).disabled=false;
        document.getElementById('cash-'+i).disabled=true;
        document.getElementById('status-'+i).textContent='Ready';
        document.getElementById('status-'+i).className='rstatus';
        document.getElementById('ship-'+i).textContent='🚀';
        document.getElementById('ship-'+i).style.transform='';
    }
    document.getElementById('btn-launch').disabled=false;
}

async function launch() {
    if(busy||inRound)return;
    const rockets=[];
    for(let i=0;i<3;i++){
        const bet=parseFloat(document.getElementById('bet-'+i).value)||0;
        const auto=parseFloat(document.getElementById('auto-'+i).value)||0;
        if(bet>0)rockets.push({bet:bet,auto:auto});
    }
    if(rockets.length===0){alert('Set at least one bet');return;}
    busy=true;
    const resp=await post({action:'start',rockets:JSON.stringify(rockets)});
    busy=false;
    if(resp.error){alert(resp.error);return;}
    inRound=true;crashed=false;crashedAt=null;startTime=resp.start_time;
    setBalance(resp.balance);
    const disp=document.getElementById('mult-display');
    disp.textContent='1.00x';disp.classList.remove('crashed');
    document.getElementById('crash-msg').textContent='Flying... cash out before it explodes!';
    document.getElementById('crash-msg').className='crash-msg';
    setupRocketPanels(resp.rockets);
    startLoops();
}
async function cashoutRocket(i) {
    if(busy||!inRound)return;
    busy=true;
    const resp=await post({action:'cashout',index:i});
    busy=false;
    if(resp.error)return;
    if(resp.crashed){handleCrash(resp);return;}
    if(resp.done){handleDone(resp);return;}
    setBalance(resp.balance);
    updateRocketPanels(resp.rockets);
}

<?php if ($initial_round): ?>
inRound=true; startTime=<?= $initial_round['start_time'] ?>;
setupRocketPanels(<?= json_encode($initial_round['rockets']) ?>);
document.getElementById('crash-msg').textContent='Resuming round...';
startLoops();
<?php endif; ?>
</script>
</body>
</html>