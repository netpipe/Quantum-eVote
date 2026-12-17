<?php
/**
 * Single-file Lottery Site — FIXED
 * php -S localhost:8000 lottery.php
 * php lottery.php set-admin mypassword
 */

// ============================================================================
// CONFIG
// ============================================================================
define('DB_FILE', __DIR__ . '/lottery.db');
define('TICKET_PRICE', 100);
define('HOUSE_FEE', 0.10);
define('PAYOUT_1ST', 0.50);
define('PAYOUT_2ND', 0.30);
define('PAYOUT_3RD', 0.20);
define('TOKEN_COOKIE', 'lottery_token');
define('ADMIN_COOKIE', 'lottery_admin');
define('CLAIM_COOKIE', 'last_claim');
define('FREE_CREDITS', 500);
define('CLAIM_COOLDOWN', 300);
define('DRAW_DURATION', 3600);

// ============================================================================
// DATABASE
// ============================================================================
function getDB() {
    static $db = null;
    if ($db) return $db;
    $db = new PDO('sqlite:' . DB_FILE);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $db->exec("PRAGMA journal_mode=WAL");
    initDB($db);
    return $db;
}

function initDB($db) {
    $db->exec("CREATE TABLE IF NOT EXISTS tokens (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        token TEXT UNIQUE NOT NULL,
        name TEXT NOT NULL DEFAULT 'Anonymous',
        balance INTEGER NOT NULL DEFAULT 1000,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS draws (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        pot INTEGER NOT NULL DEFAULT 0,
        total_tickets INTEGER NOT NULL DEFAULT 0,
        status TEXT NOT NULL DEFAULT 'active',
        draw_at DATETIME NOT NULL,
        drawn_at DATETIME NULL
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS tickets (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        token_id INTEGER NOT NULL,
        draw_id INTEGER NOT NULL,
        ticket_number INTEGER NOT NULL,
        purchased_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS winners (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        draw_id INTEGER NOT NULL,
        place INTEGER NOT NULL,
        token_id INTEGER NOT NULL,
        ticket_number INTEGER NOT NULL,
        amount INTEGER NOT NULL,
        drawn_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS settings (
        key TEXT PRIMARY KEY,
        value TEXT NOT NULL
    )");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_tickets_draw ON tickets(draw_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_tickets_token ON tickets(token_id)");

    // Default admin password
    $stmt = $db->query("SELECT value FROM settings WHERE key = 'admin_hash'");
    if (!$stmt->fetch()) {
        $db->prepare("INSERT INTO settings (key, value) VALUES ('admin_hash', ?)")
           ->execute([password_hash('admin', PASSWORD_DEFAULT)]);
    }

    // Ensure active draw exists
    $stmt = $db->query("SELECT COUNT(*) FROM draws WHERE status = 'active'");
    if ($stmt->fetchColumn() == 0) {
        $drawAt = date('Y-m-d H:i:s', time() + DRAW_DURATION);
        $db->prepare("INSERT INTO draws (pot, total_tickets, status, draw_at) VALUES (0, 0, 'active', ?)")
           ->execute([$drawAt]);
    }
}

function getActiveDraw($db) {
    $stmt = $db->query("SELECT * FROM draws WHERE status = 'active' ORDER BY id DESC LIMIT 1");
    $draw = $stmt->fetch();
    if (!$draw) {
        $drawAt = date('Y-m-d H:i:s', time() + DRAW_DURATION);
        $db->prepare("INSERT INTO draws (pot, total_tickets, status, draw_at) VALUES (0, 0, 'active', ?)")
           ->execute([$drawAt]);
        $draw = $db->query("SELECT * FROM draws WHERE status = 'active' ORDER BY id DESC LIMIT 1")->fetch();
    }
    return $draw;
}

function getSetting($db, $key) {
    $stmt = $db->prepare("SELECT value FROM settings WHERE key = ?");
    $stmt->execute([$key]);
    return $stmt->fetchColumn();
}

// ============================================================================
// SESSION / AUTH
// ============================================================================
function getToken($db) {
    $token = $_COOKIE[TOKEN_COOKIE] ?? null;
    if ($token) {
        $stmt = $db->prepare("SELECT * FROM tokens WHERE token = ?");
        $stmt->execute([$token]);
        $existing = $stmt->fetch();
        if ($existing) return $existing;
    }
    $token = bin2hex(random_bytes(16));
    $randomName = 'Player_' . substr($token, 0, 4);
    $db->prepare("INSERT INTO tokens (token, name, balance) VALUES (?, ?, 1000)")
       ->execute([$token, $randomName]);
    setcookie(TOKEN_COOKIE, $token, time() + 31536000, '/', '', false, false);
    $id = $db->lastInsertId();
    return $db->query("SELECT * FROM tokens WHERE id = $id")->fetch();
}

function isAdmin() {
    $val = $_COOKIE[ADMIN_COOKIE] ?? '';
    return $val === 'authenticated';
}

function verifyAdminPassword($db, $password) {
    $hash = getSetting($db, 'admin_hash');
    if (!$hash) return false;
    return password_verify($password, $hash);
}

// ============================================================================
// API
// ============================================================================
function handleAPI() {
    $action = $_GET['action'] ?? $_POST['action'] ?? '';
    if (!$action) return false;

    $db = getDB();
    $token = getToken($db);

    header('Content-Type: application/json');
    header('Cache-Control: no-cache, no-store, must-revalidate');

    try {
        switch ($action) {
            case 'status':
                // If the active round has expired, complete it automatically.
                // The draw routine uses a database write lock so simultaneous
                // visitors cannot complete or pay out the same round twice.
                $draw = getActiveDraw($db);
                if (strtotime($draw['draw_at']) <= time()) {
                    performDraw($db, true);
                    $draw = getActiveDraw($db);
                }

                $stmt = $db->prepare("SELECT COUNT(*) FROM tickets WHERE token_id = ? AND draw_id = ?");
                $stmt->execute([$token['id'], $draw['id']]);
                $myTickets = (int)$stmt->fetchColumn();

                // FIXED: was tok.id, now t.id
                $stmt = $db->prepare("
                    SELECT t.id as token_id, t.name, COUNT(*) as ticket_count
                    FROM tickets ti
                    JOIN tokens t ON t.id = ti.token_id
                    WHERE ti.draw_id = ?
                    GROUP BY t.id
                    ORDER BY ticket_count DESC
                    LIMIT 50
                ");
                $stmt->execute([$draw['id']]);
                $players = $stmt->fetchAll();

                $stmt = $db->query("
                    SELECT w.place, w.amount, t.name, w.ticket_number, w.drawn_at
                    FROM winners w JOIN tokens t ON w.token_id = t.id
                    ORDER BY w.id DESC LIMIT 20
                ");
                $recentWinners = $stmt->fetchAll();

                $odds = $draw['total_tickets'] > 0 ? round(($myTickets / $draw['total_tickets']) * 100, 2) : 0;
                $secondsLeft = max(0, strtotime($draw['draw_at']) - time());

                echo json_encode([
                    'success' => true,
                    'me' => [
                        'id' => (int)$token['id'],
                        'name' => $token['name'],
                        'balance' => (int)$token['balance'],
                    ],
                    'draw' => [
                        'id' => (int)$draw['id'],
                        'pot' => (int)$draw['pot'],
                        'total_tickets' => (int)$draw['total_tickets'],
                        'ticket_price' => TICKET_PRICE,
                        'seconds_left' => $secondsLeft,
                        'payouts' => [
                            '1st' => (int)($draw['pot'] * PAYOUT_1ST),
                            '2nd' => (int)($draw['pot'] * PAYOUT_2ND),
                            '3rd' => (int)($draw['pot'] * PAYOUT_3RD),
                        ]
                    ],
                    'my_tickets' => $myTickets,
                    'my_odds' => $odds,
                    'players' => $players,
                    'player_count' => count($players),
                    'recent_winners' => $recentWinners,
                    'is_admin' => isAdmin(),
                ]);
                break;

            case 'buy':
                $quantity = max(1, min(1000, (int)($_POST['quantity'] ?? $_GET['quantity'] ?? 1)));
                $totalCost = $quantity * TICKET_PRICE;

                if ($token['balance'] < $totalCost) {
                    echo json_encode(['success' => false, 'error' => 'Insufficient balance']);
                    break;
                }

                $draw = getActiveDraw($db);
                if (strtotime($draw['draw_at']) < time()) {
                    echo json_encode(['success' => false, 'error' => 'Draw is due! Wait for admin to trigger it.']);
                    break;
                }

                $db->beginTransaction();
                try {
                    $db->prepare("UPDATE tokens SET balance = balance - ? WHERE id = ?")
                       ->execute([$totalCost, $token['id']]);

                    $stmt = $db->prepare("SELECT COALESCE(MAX(ticket_number), 0) + 1 FROM tickets WHERE draw_id = ?");
                    $stmt->execute([$draw['id']]);
                    $startNumber = (int)$stmt->fetchColumn();

                    $stmt = $db->prepare("INSERT INTO tickets (token_id, draw_id, ticket_number) VALUES (?, ?, ?)");
                    for ($i = 0; $i < $quantity; $i++) {
                        $stmt->execute([$token['id'], $draw['id'], $startNumber + $i]);
                    }

                    $potAddition = (int)($totalCost * (1 - HOUSE_FEE));
                    $db->prepare("UPDATE draws SET pot = pot + ?, total_tickets = total_tickets + ? WHERE id = ?")
                       ->execute([$potAddition, $quantity, $draw['id']]);

                    $db->commit();

                    // Return updated data immediately
                    $stmt = $db->prepare("SELECT balance FROM tokens WHERE id = ?");
                    $stmt->execute([$token['id']]);
                    $newBalance = (int)$stmt->fetchColumn();

                    $stmt = $db->prepare("SELECT COUNT(*) FROM tickets WHERE token_id = ? AND draw_id = ?");
                    $stmt->execute([$token['id'], $draw['id']]);
                    $newMyTickets = (int)$stmt->fetchColumn();

                    $stmt = $db->prepare("SELECT pot, total_tickets FROM draws WHERE id = ?");
                    $stmt->execute([$draw['id']]);
                    $newDraw = $stmt->fetch();

                    echo json_encode([
                        'success' => true,
                        'tickets_bought' => $quantity,
                        'cost' => $totalCost,
                        'balance' => $newBalance,
                        'my_tickets' => $newMyTickets,
                        'pot' => (int)$newDraw['pot'],
                        'total_tickets' => (int)$newDraw['total_tickets'],
                        'odds' => $newDraw['total_tickets'] > 0 ? round(($newMyTickets / $newDraw['total_tickets']) * 100, 2) : 0,
                    ]);
                } catch (Exception $e) {
                    $db->rollBack();
                    echo json_encode(['success' => false, 'error' => 'Purchase failed: ' . $e->getMessage()]);
                }
                break;

            case 'claim_free':
                $lastClaim = (int)($_COOKIE[CLAIM_COOKIE] ?? 0);
                $elapsed = time() - $lastClaim;
                if ($elapsed < CLAIM_COOLDOWN) {
                    $remaining = CLAIM_COOLDOWN - $elapsed;
                    echo json_encode(['success' => false, 'error' => 'Wait ' . ceil($remaining / 60) . ' min']);
                    break;
                }
                $db->prepare("UPDATE tokens SET balance = balance + ? WHERE id = ?")
                   ->execute([FREE_CREDITS, $token['id']]);
                setcookie(CLAIM_COOKIE, (string)time(), time() + 3600, '/', '', false, false);
                $newBalance = (int)$token['balance'] + FREE_CREDITS;
                echo json_encode(['success' => true, 'message' => "Claimed $FREE_CREDITS credits!", 'balance' => $newBalance]);
                break;

            case 'set_name':
                $name = trim($_POST['name'] ?? $_GET['name'] ?? '');
                if ($name === '' || mb_strlen($name) > 20) {
                    echo json_encode(['success' => false, 'error' => 'Name must be 1-20 characters']);
                    break;
                }
                $name = preg_replace('/[^\w\s\-_.]/', '', $name);
                $db->prepare("UPDATE tokens SET name = ? WHERE id = ?")->execute([$name, $token['id']]);
                echo json_encode(['success' => true, 'name' => $name]);
                break;

            case 'my_tickets':
                $draw = getActiveDraw($db);
                $stmt = $db->prepare("SELECT ticket_number FROM tickets WHERE token_id = ? AND draw_id = ? ORDER BY ticket_number");
                $stmt->execute([$token['id'], $draw['id']]);
                $tickets = $stmt->fetchAll(PDO::FETCH_COLUMN);
                echo json_encode(['success' => true, 'tickets' => $tickets]);
                break;

            case 'login_admin':
                $password = $_POST['password'] ?? '';
                if (verifyAdminPassword($db, $password)) {
                    setcookie(ADMIN_COOKIE, 'authenticated', time() + 86400, '/', '', false, false);
                    echo json_encode(['success' => true, 'message' => 'Admin login successful']);
                } else {
                    echo json_encode(['success' => false, 'error' => 'Wrong password']);
                }
                break;

            case 'logout_admin':
                setcookie(ADMIN_COOKIE, '', time() - 3600, '/', '', false, false);
                echo json_encode(['success' => true]);
                break;

            case 'draw':
                $draw = getActiveDraw($db);
                if (strtotime($draw['draw_at']) > time()) {
                    echo json_encode(['success' => false, 'error' => 'Countdown not finished yet']);
                    break;
                }
                // Check admin: either already logged in OR password provided this request
                $password = $_POST['password'] ?? '';
                $hasAuth = isAdmin() || (!empty($password) && verifyAdminPassword($db, $password));
                if (!$hasAuth) {
                    echo json_encode(['success' => false, 'error' => 'Admin authentication required']);
                    break;
                }
                $result = performDraw($db, true);
                echo json_encode($result);
                break;

            default:
                echo json_encode(['success' => false, 'error' => 'Unknown action']);
        }
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => 'Server error: ' . $e->getMessage()]);
    }
    exit;
}

function performDraw($db, $requireDue = false) {
    // SQLite's IMMEDIATE transaction serializes draw attempts. A second
    // request will see the next active round rather than paying twice.
    $db->exec('BEGIN IMMEDIATE');

    try {
        $draw = getActiveDraw($db);
        if (!$draw) {
            $db->exec('COMMIT');
            return ['success' => false, 'error' => 'No active draw'];
        }

        if ($requireDue && strtotime($draw['draw_at']) > time()) {
            $db->exec('COMMIT');
            return ['success' => false, 'not_due' => true, 'error' => 'Draw is not due yet'];
        }

        $stmt = $db->prepare("SELECT ti.*, t.name FROM tickets ti JOIN tokens t ON t.id = ti.token_id WHERE ti.draw_id = ?");
        $stmt->execute([$draw['id']]);
        $allTickets = $stmt->fetchAll();

        $drawnTicketIds = [];
        $winners = [];
        $prizes = [
            1 => (int)($draw['pot'] * PAYOUT_1ST),
            2 => (int)($draw['pot'] * PAYOUT_2ND),
            3 => (int)($draw['pot'] * PAYOUT_3RD),
        ];

        for ($place = 1; $place <= 3; $place++) {
            $available = array_filter($allTickets, fn($t) => !in_array($t['id'], $drawnTicketIds));
            if (empty($available)) break;

            $winner = $available[array_rand($available)];
            $drawnTicketIds[] = $winner['id'];

            $db->prepare("UPDATE tokens SET balance = balance + ? WHERE id = ?")
               ->execute([$prizes[$place], $winner['token_id']]);
            $db->prepare("INSERT INTO winners (draw_id, place, token_id, ticket_number, amount) VALUES (?, ?, ?, ?, ?)")
               ->execute([$draw['id'], $place, $winner['token_id'], $winner['ticket_number'], $prizes[$place]]);

            $winners[] = [
                'place' => $place,
                'ticket_number' => $winner['ticket_number'],
                'amount' => $prizes[$place],
                'name' => $winner['name'],
            ];
        }

        // Complete even an empty round, so the site can keep cycling.
        $db->prepare("UPDATE draws SET status = 'completed', drawn_at = CURRENT_TIMESTAMP WHERE id = ? AND status = 'active'")
           ->execute([$draw['id']]);

        $drawAt = date('Y-m-d H:i:s', time() + DRAW_DURATION);
        $db->prepare("INSERT INTO draws (pot, total_tickets, status, draw_at) VALUES (0, 0, 'active', ?)")
           ->execute([$drawAt]);

        $db->exec('COMMIT');
        return ['success' => true, 'winners' => $winners, 'old_pot' => (int)$draw['pot']];
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
}

// CLI
if (php_sapi_name() === 'cli') {
    $db = getDB();
    if (($argv[1] ?? '') === 'draw') {
        echo json_encode(performDraw($db), JSON_PRETTY_PRINT) . "\n";
    } elseif (($argv[1] ?? '') === 'set-admin') {
        $pass = $argv[2] ?? '';
        if (strlen($pass) < 4) { echo "Password too short (min 4 chars)\n"; exit(1); }
        $db->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES ('admin_hash', ?)")
           ->execute([password_hash($pass, PASSWORD_DEFAULT)]);
        echo "Admin password updated.\n";
    } else {
        echo "Usage:\n  php lottery.php draw\n  php lottery.php set-admin <password>\n";
    }
    exit;
}

// API mode
if (!empty($_GET['action']) || !empty($_POST['action'])) {
    handleAPI();
}

// ============================================================================
// HTML
// ============================================================================
$db = getDB();
$token = getToken($db);
$draw = getActiveDraw($db);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>🎰 Lucky Draw Lottery</title>
<style>
* { margin: 0; padding: 0; box-sizing: border-box; }
body {
    font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
    background: linear-gradient(135deg, #1a1a2e 0%, #16213e 50%, #0f3460 100%);
    color: #fff; min-height: 100vh; padding: 20px;
}
.container { max-width: 1000px; margin: 0 auto; }
header { text-align: center; margin-bottom: 30px; }
header h1 {
    font-size: 2.5em;
    background: linear-gradient(90deg, #ffd700, #ffed4e);
    -webkit-background-clip: text; -webkit-text-fill-color: transparent; background-clip: text;
}
.subtitle { color: #a0a0b0; font-size: 1.1em; }
.card {
    background: rgba(255,255,255,0.05); border: 1px solid rgba(255,255,255,0.1);
    border-radius: 12px; padding: 20px; margin-bottom: 20px; backdrop-filter: blur(10px);
}
.card h3 { margin-bottom: 15px; font-size: 1.2em; color: #ffd700; }
.dashboard { display: grid; grid-template-columns: 1fr 1fr; gap: 15px; margin-bottom: 20px; }
@media (max-width: 768px) { .dashboard { grid-template-columns: 1fr; } }
.info-row { display: flex; justify-content: space-between; padding: 8px 0; border-bottom: 1px solid rgba(255,255,255,0.05); align-items: center; }
.label { color: #a0a0b0; }
.value { font-weight: bold; }
.balance { font-size: 1.3em; color: #4ade80; }
.credits { color: #a0a0b0; font-size: 0.85em; margin-left: 3px; }
.name-display { display: flex; align-items: center; gap: 8px; }
.name-value { font-weight: bold; color: #60a5fa; }
.name-edit-btn { background: none; border: none; color: #a0a0b0; cursor: pointer; padding: 2px 6px; font-size: 0.85em; }
.name-edit-btn:hover { color: #ffd700; }
.timer {
    text-align: center; padding: 15px;
    background: linear-gradient(135deg, rgba(96,165,250,0.1), rgba(96,165,250,0.05));
    border-radius: 8px; border: 1px solid rgba(96,165,250,0.2); margin-bottom: 15px;
}
.timer.urgent { background: rgba(239,68,68,0.1); border-color: #ef4444; animation: pulse 1s infinite; }
@keyframes pulse { 0%,100% { box-shadow: 0 0 0 0 rgba(239,68,68,0.4); } 50% { box-shadow: 0 0 0 8px rgba(239,68,68,0); } }
.timer.done { background: rgba(74,222,128,0.1); border-color: #4ade80; }
.timer-amount { font-size: 2em; font-weight: bold; color: #60a5fa; font-family: monospace; }
.timer.urgent .timer-amount { color: #ef4444; }
.timer.done .timer-amount { color: #4ade80; }
.timer-label { color: #a0a0b0; font-size: 0.85em; }
.pot {
    text-align: center; padding: 15px;
    background: linear-gradient(135deg, rgba(255,215,0,0.1), rgba(255,215,0,0.05));
    border-radius: 8px; border: 1px solid rgba(255,215,0,0.2); margin: 10px 0;
}
.pot-amount { font-size: 2.2em; font-weight: bold; color: #ffd700; }
.pot-label { color: #a0a0b0; font-size: 0.9em; }
.draw-stats, .my-stats { display: flex; justify-content: space-around; padding: 10px 0; }
.stat { text-align: center; }
.stat-value { display: block; font-size: 1.4em; font-weight: bold; }
.stat-label { color: #a0a0b0; font-size: 0.8em; }
.payouts { display: flex; justify-content: space-around; padding-top: 10px; border-top: 1px solid rgba(255,255,255,0.1); }
.payout { text-align: center; }
.place { display: block; font-size: 0.8em; padding: 2px 8px; border-radius: 4px; margin-bottom: 5px; font-weight: bold; }
.place.gold { background: #ffd700; color: #000; }
.place.silver { background: #c0c0c0; color: #000; }
.place.bronze { background: #cd7f32; color: #fff; }
.payout .amount { font-weight: bold; color: #4ade80; }
.ticket-numbers { max-height: 80px; overflow-y: auto; display: flex; flex-wrap: wrap; gap: 4px; padding: 8px; background: rgba(0,0,0,0.2); border-radius: 6px; margin-top: 10px; }
.ticket-number { background: rgba(74,222,128,0.2); color: #4ade80; padding: 2px 6px; border-radius: 4px; font-size: 0.8em; font-family: monospace; }
.empty { color: #666; font-style: italic; }
.buy-controls { display: flex; flex-direction: column; gap: 15px; align-items: center; }
.quantity-selector { display: flex; gap: 8px; flex-wrap: wrap; justify-content: center; }
.qty-btn { padding: 8px 16px; border: 1px solid rgba(255,255,255,0.2); background: rgba(255,255,255,0.05); color: #fff; border-radius: 6px; cursor: pointer; transition: all 0.2s; font-size: 1em; }
.qty-btn:hover, .qty-btn.active { background: #ffd700; color: #000; border-color: #ffd700; }
.buy-input-group { display: flex; align-items: center; gap: 10px; }
.buy-input-group input { width: 80px; padding: 10px; border: 1px solid rgba(255,255,255,0.2); background: rgba(255,255,255,0.1); color: #fff; border-radius: 6px; text-align: center; font-size: 1.1em; }
.buy-cost { font-size: 1.1em; color: #ffd700; }
.btn { padding: 12px 24px; border: none; border-radius: 8px; cursor: pointer; font-size: 1em; font-weight: bold; transition: all 0.2s; }
.btn:hover { transform: translateY(-2px); box-shadow: 0 4px 12px rgba(0,0,0,0.3); }
.btn:disabled { opacity: 0.5; cursor: not-allowed; transform: none; }
.btn-buy { background: linear-gradient(135deg, #ffd700, #ffed4e); color: #000; padding: 15px 40px; font-size: 1.2em; }
.btn-small { padding: 6px 12px; font-size: 0.85em; }
.btn-claim { background: rgba(74,222,128,0.2); color: #4ade80; border: 1px solid #4ade80; margin-top: 10px; }
.btn-admin { background: rgba(239,68,68,0.2); color: #ef4444; border: 1px solid #ef4444; }
.btn-login { background: rgba(96,165,250,0.2); color: #60a5fa; border: 1px solid #60a5fa; }
.btn-save { background: #4ade80; color: #000; padding: 4px 12px; font-size: 0.85em; }
.btn-cancel { background: rgba(255,255,255,0.1); color: #fff; padding: 4px 12px; font-size: 0.85em; }
.buy-section, .admin-section { text-align: center; }
.buy-hint { text-align: center; color: #a0a0b0; margin-bottom: 15px; }
.winners-list { max-height: 250px; overflow-y: auto; }
.winner-row { display: flex; justify-content: space-between; align-items: center; padding: 8px 10px; border-bottom: 1px solid rgba(255,255,255,0.05); gap: 10px; }
.winner-place { padding: 2px 8px; border-radius: 4px; font-size: 0.8em; font-weight: bold; flex-shrink: 0; }
.winner-name { color: #60a5fa; font-weight: bold; }
.winner-ticket { color: #a0a0b0; font-size: 0.85em; font-family: monospace; }
.winner-amount { color: #4ade80; font-weight: bold; flex-shrink: 0; }
.players-list { max-height: 300px; overflow-y: auto; }
.player-row { display: flex; justify-content: space-between; align-items: center; padding: 8px 10px; border-bottom: 1px solid rgba(255,255,255,0.05); }
.player-row.me { background: rgba(74,222,128,0.1); border-left: 3px solid #4ade80; }
.player-rank { color: #a0a0b0; font-size: 0.85em; min-width: 30px; }
.player-name { font-weight: bold; color: #60a5fa; }
.player-tickets { color: #ffd700; font-weight: bold; }
.player-odds { color: #a0a0b0; font-size: 0.85em; }
.notification { position: fixed; top: 20px; right: 20px; padding: 15px 20px; border-radius: 8px; font-weight: bold; z-index: 1000; animation: slideIn 0.3s ease; max-width: 350px; }
.notification.success { background: #4ade80; color: #000; }
.notification.error { background: #ef4444; color: #fff; }
.notification.hidden { display: none; }
@keyframes slideIn { from { transform: translateX(100%); opacity: 0; } to { transform: translateX(0); opacity: 1; } }
.how-it-works ul { list-style: none; padding: 0; }
.how-it-works li { padding: 8px 0 8px 12px; color: #c0c0d0; border-left: 2px solid #ffd700; margin-bottom: 5px; }
.hint { color: #666; font-size: 0.8em; margin-top: 10px; }
.loading { color: #666; font-style: italic; }
.spin { animation: spin 1s linear infinite; display: inline-block; }
@keyframes spin { from { transform: rotate(0deg); } to { transform: rotate(360deg); } }
.admin-panel { background: rgba(239,68,68,0.05); border: 1px solid rgba(239,68,68,0.3); }
.admin-panel h3 { color: #ef4444; }
.admin-login-form { display: flex; gap: 10px; align-items: center; justify-content: center; flex-wrap: wrap; }
.admin-login-form input { padding: 8px 12px; border: 1px solid rgba(255,255,255,0.2); background: rgba(255,255,255,0.1); color: #fff; border-radius: 6px; }
.admin-controls { display: flex; gap: 10px; justify-content: center; align-items: center; flex-wrap: wrap; }
.status-badge { display: inline-block; padding: 4px 10px; border-radius: 12px; font-size: 0.8em; font-weight: bold; }
.status-badge.admin { background: #ef4444; color: #fff; }
.status-badge.user { background: rgba(255,255,255,0.1); color: #a0a0b0; }
.modal-overlay { position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(0,0,0,0.7); display: none; align-items: center; justify-content: center; z-index: 2000; }
.modal-overlay.active { display: flex; }
.modal { background: #1a1a2e; border: 1px solid rgba(255,255,255,0.2); border-radius: 12px; padding: 30px; max-width: 400px; width: 90%; }
.modal h3 { margin-bottom: 15px; }
.modal p { margin-bottom: 15px; color: #a0a0b0; }
.modal input { width: 100%; padding: 10px; margin-bottom: 15px; border: 1px solid rgba(255,255,255,0.2); background: rgba(255,255,255,0.1); color: #fff; border-radius: 6px; }
.modal-buttons { display: flex; gap: 10px; justify-content: flex-end; }
</style>
</head>
<body>
<div class="container">
    <header>
        <h1>🎰 Lucky Draw Lottery</h1>
        <p class="subtitle">Buy tickets. Win big. No signup required.</p>
    </header>

    <div class="dashboard">
        <div class="card player-info">
            <h3>Your Account</h3>
            <div class="info-row">
                <span class="label">Name:</span>
                <div class="name-display">
                    <span class="name-value" id="myName"><?= htmlspecialchars($token['name']) ?></span>
                    <button class="name-edit-btn" id="editNameBtn" title="Change name">✏️</button>
                </div>
            </div>
            <div class="info-row">
                <span class="label">Balance:</span>
                <span><span class="value balance" id="balance"><?= number_format($token['balance']) ?></span><span class="credits">credits</span></span>
            </div>
            <button class="btn btn-small btn-claim" id="claimBtn">+ Claim Free Credits</button>
            <p class="hint">1000 credits on first visit. Claim <?= FREE_CREDITS ?> more every 5 min!</p>
        </div>

        <div class="card draw-info">
            <h3>Draw #<span id="drawId"><?= $draw['id'] ?></span></h3>
            <div class="timer" id="timerBox">
                <div class="timer-amount" id="timer">--:--:--</div>
                <div class="timer-label">Time until draw</div>
            </div>
            <div class="pot">
                <div class="pot-amount" id="pot"><?= number_format($draw['pot']) ?></div>
                <div class="pot-label">Current Pot</div>
            </div>
            <div class="draw-stats">
                <div class="stat"><span class="stat-value" id="totalTickets"><?= $draw['total_tickets'] ?></span><span class="stat-label">Tickets</span></div>
                <div class="stat"><span class="stat-value" id="playerCount">0</span><span class="stat-label">Players</span></div>
                <div class="stat"><span class="stat-value"><?= TICKET_PRICE ?></span><span class="stat-label">Per Ticket</span></div>
            </div>
            <div class="payouts">
                <div class="payout"><span class="place gold">1st</span><span class="amount" id="payout1">0</span></div>
                <div class="payout"><span class="place silver">2nd</span><span class="amount" id="payout2">0</span></div>
                <div class="payout"><span class="place bronze">3rd</span><span class="amount" id="payout3">0</span></div>
            </div>
        </div>

        <div class="card my-tickets">
            <h3>Your Tickets</h3>
            <div class="my-stats">
                <div class="stat"><span class="stat-value" id="myTickets">0</span><span class="stat-label">Your Tickets</span></div>
                <div class="stat"><span class="stat-value" id="myOdds">0%</span><span class="stat-label">Win Chance</span></div>
            </div>
            <div class="ticket-numbers" id="ticketNumbers"><span class="empty">No tickets yet!</span></div>
        </div>

        <div class="card players-card">
            <h3>👥 Players This Round</h3>
            <div class="players-list" id="playersList"><span class="loading">Loading...</span></div>
        </div>
    </div>

    <div class="card buy-section">
        <h3>🎫 Buy Tickets</h3>
        <p class="buy-hint">Each ticket costs <?= TICKET_PRICE ?> credits. More tickets = better odds!</p>
        <div class="buy-controls">
            <div class="quantity-selector">
                <button class="qty-btn" data-qty="1">1</button>
                <button class="qty-btn" data-qty="5">5</button>
                <button class="qty-btn" data-qty="10">10</button>
                <button class="qty-btn" data-qty="25">25</button>
                <button class="qty-btn active" data-qty="50">50</button>
                <button class="qty-btn" data-qty="100">100</button>
            </div>
            <div class="buy-input-group">
                <input type="number" id="ticketQty" value="50" min="1" max="1000">
                <span>tickets</span>
            </div>
            <div class="buy-cost">Cost: <span id="totalCost"><?= TICKET_PRICE * 50 ?></span> credits</div>
            <button class="btn btn-buy" id="buyBtn">🎫 Buy Tickets</button>
        </div>
    </div>

    <div class="card recent-winners">
        <h3>🏆 Recent Winners</h3>
        <div class="winners-list" id="winnersList"><span class="loading">Loading...</span></div>
    </div>

    <div class="card how-it-works">
        <h3>How It Works</h3>
        <ul>
            <li>🎫 Buy tickets with credits (<?= TICKET_PRICE ?> each)</li>
            <li>📈 More tickets = higher chance of winning</li>
            <li>⏰ Draw happens when countdown reaches zero</li>
            <li>🏆 3 random winners: 50% / 30% / 20% of pot</li>
            <li>🏦 10% house fee on purchases</li>
        </ul>
    </div>

    <div class="card admin-panel" id="adminPanel">
        <h3>🔐 Admin Panel <span class="status-badge" id="adminStatus">Not logged in</span></h3>
        <div id="adminLoginArea">
            <div class="admin-login-form">
                <input type="password" id="adminPassword" placeholder="Admin password">
                <button class="btn btn-login" id="adminLoginBtn">Login</button>
            </div>
            <p class="hint">Default password: <code>admin</code> — change via CLI: <code>php lottery.php set-admin &lt;newpass&gt;</code></p>
        </div>
        <div id="adminControlsArea" style="display:none;">
            <div class="admin-controls">
                <button class="btn btn-admin" id="drawBtn">🎲 Trigger Draw</button>
                <button class="btn btn-login" id="adminLogoutBtn">Logout</button>
            </div>
        </div>
    </div>

    <div id="notification" class="notification hidden"></div>
</div>

<!-- Modals -->
<div class="modal-overlay" id="drawModal">
    <div class="modal">
        <h3>🎲 Confirm Draw</h3>
        <p>Trigger the draw now? This cannot be undone.</p>
        <div class="modal-buttons">
            <button class="btn btn-cancel" id="cancelDrawBtn">Cancel</button>
            <button class="btn btn-admin" id="confirmDrawBtn">Trigger Draw</button>
        </div>
    </div>
</div>

<div class="modal-overlay" id="nameModal">
    <div class="modal">
        <h3>✏️ Change Name</h3>
        <p>Shown in players list and winners board.</p>
        <input type="text" id="nameInput" maxlength="20" placeholder="New name (max 20 chars)">
        <div class="modal-buttons">
            <button class="btn btn-cancel" id="cancelNameBtn">Cancel</button>
            <button class="btn btn-save" id="saveNameBtn">Save</button>
        </div>
    </div>
</div>

<script>
const API = location.pathname;
const $ = s => document.querySelector(s);
const $$ = s => document.querySelectorAll(s);

let myTokenId = <?= (int)$token['id'] ?>;
let secondsLeft = 0;
let lastSync = Date.now();

function notify(msg, type = 'success') {
    const n = $('#notification');
    n.textContent = msg;
    n.className = 'notification ' + type;
    setTimeout(() => n.classList.add('hidden'), 3500);
}

async function api(action, data = {}, method = 'GET') {
    try {
        if (method === 'GET') {
            const r = await fetch(API + '?' + new URLSearchParams({ action, ...data }), { cache: 'no-store' });
            return await r.json();
        }
        const fd = new FormData();
        fd.append('action', action);
        for (const [k, v] of Object.entries(data)) fd.append(k, v);
        const r = await fetch(API, { method: 'POST', body: fd, cache: 'no-store' });
        return await r.json();
    } catch (e) {
        console.error('API error:', e);
        return { success: false, error: 'Network error' };
    }
}

function formatTime(sec) {
    if (sec <= 0) return '00:00:00';
    const h = Math.floor(sec / 3600);
    const m = Math.floor((sec % 3600) / 60);
    const s = sec % 60;
    return `${String(h).padStart(2,'0')}:${String(m).padStart(2,'0')}:${String(s).padStart(2,'0')}`;
}

function updateTimerDisplay() {
    const timerEl = $('#timer');
    const box = $('#timerBox');
    if (secondsLeft <= 0) {
        timerEl.textContent = 'READY';
        box.className = 'timer done';
        box.querySelector('.timer-label').textContent = 'Draw processing automatically...';
    } else {
        timerEl.textContent = formatTime(secondsLeft);
        box.className = 'timer' + (secondsLeft <= 60 ? ' urgent' : '');
        box.querySelector('.timer-label').textContent = 'Time until draw';
    }
}

function escapeHtml(str) {
    const d = document.createElement('div');
    d.textContent = str;
    return d.innerHTML;
}

async function refreshStatus() {
    const d = await api('status');
    if (!d.success) return;

    myTokenId = d.me.id;
    lastSync = Date.now();
    secondsLeft = d.draw.seconds_left;

    $('#myName').textContent = d.me.name;
    $('#balance').textContent = d.me.balance.toLocaleString();
    $('#drawId').textContent = d.draw.id;
    $('#pot').textContent = d.draw.pot.toLocaleString();
    $('#totalTickets').textContent = d.draw.total_tickets.toLocaleString();
    $('#playerCount').textContent = d.player_count;
    $('#myTickets').textContent = d.my_tickets;
    $('#myOdds').textContent = d.my_odds + '%';
    $('#payout1').textContent = d.draw.payouts['1st'].toLocaleString();
    $('#payout2').textContent = d.draw.payouts['2nd'].toLocaleString();
    $('#payout3').textContent = d.draw.payouts['3rd'].toLocaleString();

    updateTimerDisplay();

    // Admin UI
    if (d.is_admin) {
        $('#adminLoginArea').style.display = 'none';
        $('#adminControlsArea').style.display = 'block';
        $('#adminStatus').textContent = 'Logged in';
        $('#adminStatus').className = 'status-badge admin';
    } else {
        $('#adminLoginArea').style.display = 'block';
        $('#adminControlsArea').style.display = 'none';
        $('#adminStatus').textContent = 'Not logged in';
        $('#adminStatus').className = 'status-badge user';
    }

    // Players list
    if (d.players && d.players.length > 0) {
        const total = d.draw.total_tickets;
        $('#playersList').innerHTML = d.players.map((p, i) => {
            const isMe = p.token_id == myTokenId;
            const odds = total > 0 ? ((p.ticket_count / total) * 100).toFixed(2) : '0.00';
            return `<div class="player-row ${isMe ? 'me' : ''}">
                <span class="player-rank">#${i + 1}</span>
                <span class="player-name">${escapeHtml(p.name)}${isMe ? ' (you)' : ''}</span>
                <span class="player-tickets">${p.ticket_count} 🎫</span>
                <span class="player-odds">${odds}%</span>
            </div>`;
        }).join('');
    } else {
        $('#playersList').innerHTML = '<span class="empty">No players yet. Be the first!</span>';
    }

    // Winners
    if (d.recent_winners && d.recent_winners.length > 0) {
        $('#winnersList').innerHTML = d.recent_winners.map(w => {
            const cls = w.place == 1 ? 'gold' : w.place == 2 ? 'silver' : 'bronze';
            const lbl = w.place == 1 ? '1st' : w.place == 2 ? '2nd' : '3rd';
            return `<div class="winner-row">
                <span class="winner-place ${cls}">${lbl}</span>
                <span class="winner-name">${escapeHtml(w.name)}</span>
                <span class="winner-ticket">#${w.ticket_number}</span>
                <span class="winner-amount">+${Number(w.amount).toLocaleString()}</span>
            </div>`;
        }).join('');
    } else {
        $('#winnersList').innerHTML = '<span class="empty">No winners yet</span>';
    }
}

async function loadMyTickets() {
    const d = await api('my_tickets');
    if (d.success && d.tickets) {
        const c = $('#ticketNumbers');
        if (d.tickets.length > 0) {
            c.innerHTML = d.tickets.map(n => `<span class="ticket-number">#${n}</span>`).join('');
        } else {
            c.innerHTML = '<span class="empty">No tickets yet!</span>';
        }
    }
}

function updateCost() {
    const qty = parseInt($('#ticketQty').value) || 0;
    $('#totalCost').textContent = (qty * <?= TICKET_PRICE ?>).toLocaleString();
}

// Timer tick
setInterval(() => {
    if (secondsLeft > 0) {
        secondsLeft--;
        updateTimerDisplay();
    }
}, 1000);

// Auto refresh every 4 seconds
setInterval(refreshStatus, 4000);

// Qty buttons
$$('.qty-btn').forEach(btn => {
    btn.addEventListener('click', () => {
        $$('.qty-btn').forEach(b => b.classList.remove('active'));
        btn.classList.add('active');
        $('#ticketQty').value = btn.dataset.qty;
        updateCost();
    });
});
$('#ticketQty').addEventListener('input', () => {
    $$('.qty-btn').forEach(b => b.classList.remove('active'));
    updateCost();
});

// Buy tickets
$('#buyBtn').addEventListener('click', async () => {
    const qty = parseInt($('#ticketQty').value) || 1;
    const btn = $('#buyBtn');
    btn.disabled = true;
    btn.innerHTML = '<span class="spin">⏳</span>';
    try {
        const d = await api('buy', { quantity: qty }, 'POST');
        if (d.success) {
            notify(`Bought ${d.tickets_bought} tickets for ${d.cost} credits!`);
            // Optimistic update
            $('#balance').textContent = d.balance.toLocaleString();
            $('#myTickets').textContent = d.my_tickets;
            $('#myOdds').textContent = d.odds + '%';
            $('#pot').textContent = d.pot.toLocaleString();
            $('#totalTickets').textContent = d.total_tickets.toLocaleString();
            // Full refresh to get players list
            await Promise.all([refreshStatus(), loadMyTickets()]);
        } else {
            notify(d.error || 'Purchase failed', 'error');
        }
    } catch (e) { notify('Error', 'error'); }
    finally { btn.disabled = false; btn.textContent = '🎫 Buy Tickets'; }
});

// Claim free
$('#claimBtn').addEventListener('click', async () => {
    const btn = $('#claimBtn');
    btn.disabled = true;
    const d = await api('claim_free', {}, 'POST');
    if (d.success) {
        notify(d.message);
        $('#balance').textContent = d.balance.toLocaleString();
    } else {
        notify(d.error || 'Failed', 'error');
    }
    btn.disabled = false;
});

// Name edit
$('#editNameBtn').addEventListener('click', () => {
    $('#nameInput').value = $('#myName').textContent;
    $('#nameModal').classList.add('active');
});
$('#cancelNameBtn').addEventListener('click', () => $('#nameModal').classList.remove('active'));
$('#saveNameBtn').addEventListener('click', async () => {
    const name = $('#nameInput').value.trim();
    if (!name) return notify('Name cannot be empty', 'error');
    const d = await api('set_name', { name }, 'POST');
    if (d.success) {
        notify('Name updated!');
        $('#nameModal').classList.remove('active');
        await refreshStatus();
    } else notify(d.error, 'error');
});

// Admin login
$('#adminLoginBtn').addEventListener('click', async () => {
    const pass = $('#adminPassword').value;
    if (!pass) return notify('Enter password', 'error');
    const d = await api('login_admin', { password: pass }, 'POST');
    if (d.success) {
        notify('Logged in as admin!');
        $('#adminPassword').value = '';
        await refreshStatus();
    } else {
        notify(d.error || 'Login failed', 'error');
    }
});

$('#adminLogoutBtn').addEventListener('click', async () => {
    await api('logout_admin', {}, 'POST');
    notify('Logged out');
    await refreshStatus();
});

// Draw
$('#drawBtn').addEventListener('click', () => {
    if (secondsLeft > 0) return notify('Countdown not finished!', 'error');
    $('#drawModal').classList.add('active');
});
$('#cancelDrawBtn').addEventListener('click', () => $('#drawModal').classList.remove('active'));
$('#confirmDrawBtn').addEventListener('click', async () => {
    $('#drawModal').classList.remove('active');
    const btn = $('#drawBtn');
    btn.disabled = true;
    btn.innerHTML = '<span class="spin">🎲</span>';
    const d = await api('draw', {}, 'POST');
    if (d.success) {
        const msg = d.winners.map(w => `${w.place}${['','st','nd','rd'][w.place]}: ${w.name} (+${w.amount})`).join(' | ');
        notify('🎉 Draw complete! ' + msg);
        setTimeout(() => Promise.all([refreshStatus(), loadMyTickets()]), 500);
    } else {
        notify(d.error || 'Draw failed', 'error');
    }
    btn.disabled = false;
    btn.textContent = '🎲 Trigger Draw';
});

// Init
refreshStatus();
loadMyTickets();
</script>
</body>
</html>