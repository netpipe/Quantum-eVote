<?php
declare(strict_types=1);
/**
 * LUCKY DRAW LOTTERY — for EVOTE coins (real) + optional practice chips
 *
 *   Tickets go into a pot (minus the house fee). When the countdown ends, 3 tickets win
 *   50 / 30 / 20 % of the pot. Prize shares that can't be awarded (fewer than 3 tickets) and
 *   rounding leftovers roll over into the next pot. Real and practice chips have separate pots.
 *
 *   Provably fair draws: each round's server seed is fixed (and its SHA-256 shown) when the round
 *   opens. Winners are drawn with HMAC-SHA256(seed, "<tickets hash>:<draw id>:<block>") where the
 *   tickets hash covers every ticket and the random value each buyer's browser added. After the
 *   draw the seed and the ticket list are published, and anyone can re-check the winners.
 *
 *   Draws run automatically: the first visit after the countdown ends runs it (or a cron job:
 *   php index.php draw). Admin page: ?admin (wallet, bankroll, settings, pause).
 *   Needs evote-games.php in the same folder (the shared EVOTE wallet layer).
 */

/* ---------------- EVOTE settings ---------------- */
const EG_GAME              = 'lotto';
const EG_TITLE             = 'Lucky Draw Lottery';
const EVOTE_URL            = 'http://127.0.0.1/evote/index.php';   // server-side URL of the EVOTE index.php
const EG_DATA_DIR          = __DIR__ . '/lotto-data';              // best: a folder outside the web root
const EG_CHIP_M            = 100;     // milli-weight per chip: 100 = 1 chip is 0.1 EVOTE weight
const EG_PRACTICE          = true;    // practice chips (free faucet, play money, never cashable): true / false
const EG_PRACTICE_START    = 100;     // practice chips a new player starts with (10 tickets)
const EG_PRACTICE_CLAIM    = 50;      // practice chips per faucet claim
const EG_PRACTICE_COOLDOWN = 300;     // seconds between faucet claims
const EG_RETURN_IDLE_DAYS  = 30;      // real balances idle this many days go back to the player's deposit address (0 = off; cron: php index.php return-idle)

/* ---------------- lottery settings ---------------- */
const TICKET_CHIPS   = 10;            // ticket price in chips (10 chips = 1 EVOTE weight)
const HOUSE_FEE_PCT  = 10;            // % of each ticket kept by the house; the rest goes into the pot
const PRIZE_PCT      = [1 => 50, 2 => 30, 3 => 20];   // % of the pot for 1st / 2nd / 3rd
const DRAW_DURATION  = 3600;          // seconds per round
const MAX_BUY        = 500;           // tickets per purchase

require __DIR__ . '/evote-games.php';

/* ---------------- storage ---------------- */
function lotto_db(): PDO {
    static $done = false;
    $db = eg_db();
    if (!$done) {
        $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS lotto_names (player TEXT PRIMARY KEY, name TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS lotto_draws (
  id INTEGER PRIMARY KEY AUTOINCREMENT, mode TEXT NOT NULL, pot INTEGER NOT NULL DEFAULT 0, carry_in INTEGER NOT NULL DEFAULT 0,
  total_tickets INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT 'active', seed TEXT NOT NULL, seed_hash TEXT NOT NULL,
  tickets_hash TEXT NOT NULL DEFAULT '', carry_out INTEGER NOT NULL DEFAULT 0, opened_at INTEGER NOT NULL, draw_at INTEGER NOT NULL, drawn_at INTEGER);
CREATE INDEX IF NOT EXISTS idx_lotto_draws ON lotto_draws(mode, status);
CREATE TABLE IF NOT EXISTS lotto_tickets (
  id INTEGER PRIMARY KEY AUTOINCREMENT, draw_id INTEGER NOT NULL, player TEXT NOT NULL, number INTEGER NOT NULL, entropy TEXT NOT NULL, ts INTEGER NOT NULL);
CREATE UNIQUE INDEX IF NOT EXISTS idx_lotto_tickets ON lotto_tickets(draw_id, number);
CREATE INDEX IF NOT EXISTS idx_lotto_tickets_player ON lotto_tickets(player, draw_id);
CREATE TABLE IF NOT EXISTS lotto_winners (
  id INTEGER PRIMARY KEY AUTOINCREMENT, draw_id INTEGER NOT NULL, mode TEXT NOT NULL, place INTEGER NOT NULL, player TEXT NOT NULL,
  number INTEGER NOT NULL, amount INTEGER NOT NULL, ts INTEGER NOT NULL);
SQL);
        $done = true;
    }
    return $db;
}
/* Open pots hold players' money until the draw: count them as owed, never as free bankroll. */
eg_add_liability(fn() => (int)lotto_db()->query("SELECT COALESCE(SUM(pot),0) FROM lotto_draws WHERE status='active' AND mode='real'")->fetchColumn());
eg_route();                           // wallet API (?eg=...) and admin page (?admin) - after the hook above

function lotto_name(string $player): string {
    $q = lotto_db()->prepare('SELECT name FROM lotto_names WHERE player=?'); $q->execute([$player]);
    $n = $q->fetchColumn();
    if ($n !== false) return (string)$n;
    $n = 'Player_' . substr($player, 0, 4);
    lotto_db()->prepare('INSERT OR IGNORE INTO lotto_names(player,name) VALUES(?,?)')->execute([$player, $n]);
    return $n;
}
function lotto_open(string $mode, int $carry = 0): array {
    $seed = bin2hex(random_bytes(32));
    lotto_db()->prepare('INSERT INTO lotto_draws(mode,pot,carry_in,seed,seed_hash,opened_at,draw_at) VALUES(?,?,?,?,?,?,?)')
        ->execute([$mode, $carry, $carry, $seed, hash('sha256', $seed), time(), time() + DRAW_DURATION]);
    return lotto_active($mode, false);
}
function lotto_active(string $mode, bool $create = true): ?array {
    $q = lotto_db()->prepare("SELECT * FROM lotto_draws WHERE mode=? AND status='active' ORDER BY id DESC LIMIT 1"); $q->execute([$mode]);
    $d = $q->fetch(PDO::FETCH_ASSOC);
    if (!$d && $create) {
        $d = eg_lock(function () use ($mode, $q) {        // re-check under the lock: never two open rounds per mode
            $q->execute([$mode]); $d = $q->fetch(PDO::FETCH_ASSOC);
            if ($d) return $d;
            $c = lotto_db()->prepare("SELECT carry_out FROM lotto_draws WHERE mode=? AND status='completed' ORDER BY id DESC LIMIT 1"); $c->execute([$mode]);
            return lotto_open($mode, (int)($c->fetchColumn() ?: 0));
        });
    }
    return $d ?: null;
}
function lotto_tickets(int $drawId): array {
    $q = lotto_db()->prepare('SELECT number, entropy, player FROM lotto_tickets WHERE draw_id=? ORDER BY number'); $q->execute([$drawId]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}
/* SHA-256 over "number:entropy" lines, in ticket order (the browser re-computes this to verify). */
function lotto_tickets_hash(array $tickets): string {
    return hash('sha256', implode("\n", array_map(fn($t) => $t['number'] . ':' . $t['entropy'], $tickets)));
}

/* Runs the draw for $mode if its countdown is over (call inside eg_lock). Returns the winners or null. */
function lotto_draw_if_due(string $mode, bool $force = false): ?array {
    $d = lotto_active($mode);
    if (!$force && $d['draw_at'] > time()) return null;
    $db = lotto_db(); $db->beginTransaction();
    try {
        $tickets = lotto_tickets((int)$d['id']);
        $th = lotto_tickets_hash($tickets);
        $f = new EgFair($d['seed'], $th, (int)$d['id']);
        $pot = (int)$d['pot']; $paid = 0; $winners = [];
        $left = $tickets;
        foreach (PRIZE_PCT as $place => $pct) {
            if (!$left) break;
            $i = $f->int(count($left));
            $t = $left[$i]; array_splice($left, $i, 1);
            $amount = intdiv(intdiv($pot, EG_CHIP_M) * $pct, 100) * EG_CHIP_M;    // whole chips; the rest rolls over
            eg_give($t['player'], $mode, $amount);
            $db->prepare('INSERT INTO lotto_winners(draw_id,mode,place,player,number,amount,ts) VALUES(?,?,?,?,?,?,?)')
               ->execute([$d['id'], $mode, $place, $t['player'], $t['number'], $amount, time()]);
            $paid += $amount;
            $winners[] = ['place' => $place, 'number' => (int)$t['number'], 'amount' => eg_chips($amount), 'name' => lotto_name($t['player'])];
        }
        $carry = $pot - $paid;                         // unawarded places + rounding -> next pot
        $db->prepare("UPDATE lotto_draws SET status='completed', tickets_hash=?, carry_out=?, drawn_at=? WHERE id=? AND status='active'")
           ->execute([$th, $carry, time(), $d['id']]);
        lotto_open($mode, $carry);
        $db->commit();
        return ['draw_id' => (int)$d['id'], 'winners' => $winners];
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
}
function lotto_run_due(): void {
    foreach (['real', 'practice'] as $m) {
        if ($m === 'practice' && !EG_PRACTICE) continue;
        $d = lotto_active($m);
        if ($d['draw_at'] <= time()) eg_lock(fn() => lotto_draw_if_due($m));
    }
}

/* ---------------- CLI: php index.php draw  (runs any draw that is due - handy for cron) ---------------- */
if (PHP_SAPI === 'cli') {
    if (($argv[1] ?? '') === 'draw') { lotto_run_due(); echo "ok\n"; }
    else echo "Usage: php index.php draw   (runs due draws)\nAdmin: open index.php?admin in a browser\n";
    exit;
}

/* ---------------- game API: POST ?action=<name>, application/json, same origin ---------------- */
function lotto_status(string $mode): array {
    $p = eg_player(true);
    $d = lotto_active($mode);
    $db = lotto_db();
    $q = $db->prepare('SELECT COUNT(*) FROM lotto_tickets WHERE player=? AND draw_id=?'); $q->execute([$p['id'], $d['id']]);
    $mine = (int)$q->fetchColumn();
    $q = $db->prepare('SELECT player, COUNT(*) n FROM lotto_tickets WHERE draw_id=? GROUP BY player ORDER BY n DESC LIMIT 50'); $q->execute([$d['id']]);
    $players = array_map(fn($r) => ['name' => lotto_name($r['player']), 'ticket_count' => (int)$r['n'], 'me' => $r['player'] === $p['id']], $q->fetchAll(PDO::FETCH_ASSOC));
    $q = $db->prepare('SELECT draw_id, place, player, number, amount FROM lotto_winners WHERE mode=? ORDER BY id DESC LIMIT 20'); $q->execute([$mode]);
    $wins = array_map(fn($r) => ['draw_id' => (int)$r['draw_id'], 'place' => (int)$r['place'], 'name' => lotto_name($r['player']), 'ticket_number' => (int)$r['number'],
                                 'amount' => eg_chips((int)$r['amount']), 'me' => $r['player'] === $p['id']], $q->fetchAll(PDO::FETCH_ASSOC));
    $q = $db->prepare("SELECT id FROM lotto_draws WHERE mode=? AND status='completed' ORDER BY id DESC LIMIT 1"); $q->execute([$mode]);
    $last = (int)($q->fetchColumn() ?: 0);
    $pot = (int)$d['pot'];
    $chips = eg_chips(eg_balance($p, $mode));
    return ['success' => true, 'mode' => $mode, 'ready' => eg_ready(), 'paused' => eg_setting('paused') === '1', 'practice_on' => EG_PRACTICE,
        'chip' => eg_chip_weight(),
        'me' => ['name' => lotto_name($p['id']), 'balance' => $chips, 'balance_weight' => eg_fmt(eg_balance($p, $mode)), 'claim_wait' => eg_claim_wait($p)],
        'draw' => ['id' => (int)$d['id'], 'pot' => eg_chips($pot), 'pot_weight' => eg_fmt($pot), 'carry_in' => eg_chips((int)$d['carry_in']),
                   'total_tickets' => (int)$d['total_tickets'], 'ticket_price' => TICKET_CHIPS, 'seconds_left' => max(0, (int)$d['draw_at'] - time()),
                   'seed_hash' => $d['seed_hash'],
                   'payouts' => ['1st' => intdiv(eg_chips($pot) * PRIZE_PCT[1], 100), '2nd' => intdiv(eg_chips($pot) * PRIZE_PCT[2], 100), '3rd' => intdiv(eg_chips($pot) * PRIZE_PCT[3], 100)]],
        'my_tickets' => $mine, 'my_odds' => $d['total_tickets'] > 0 ? round($mine / $d['total_tickets'] * 100, 2) : 0,
        'players' => $players, 'player_count' => count($players), 'recent_winners' => $wins, 'last_draw' => $last];
}
function lotto_api(string $action): void {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') eg_fail('POST required', 405);
    if (!eg_same_origin()) eg_fail('cross-origin blocked', 403);
    if (stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') === false) eg_fail('application/json required', 415);
    $in = json_decode((string)file_get_contents('php://input'), true); if (!is_array($in)) $in = [];
    $mode = eg_mode();
    try {
        lotto_run_due();
        switch ($action) {
        case 'status': eg_out(lotto_status($mode) + ['ok' => true]);
        case 'buy': {
            $qty = (int)($in['quantity'] ?? 0);
            if ($qty < 1 || $qty > MAX_BUY) eg_fail('buy 1 to ' . MAX_BUY . ' tickets at a time');
            $ent = strtolower((string)($in['entropy'] ?? ''));
            if (!preg_match('/^[0-9a-f]{16,64}$/', $ent)) eg_fail('missing ticket randomness - reload the page');
            $res = eg_lock(function () use ($mode, $qty, $ent) {
                $d = lotto_active($mode);
                if ($d['draw_at'] <= time()) { lotto_draw_if_due($mode); $d = lotto_active($mode); }   // round just ended: buy into the next one
                $cost = $qty * TICKET_CHIPS * EG_CHIP_M;
                $db = lotto_db(); $db->beginTransaction();
                try {
                    $p = eg_take($mode, $cost);
                    $start = (int)$db->query('SELECT COALESCE(MAX(number),0)+1 FROM lotto_tickets WHERE draw_id=' . (int)$d['id'])->fetchColumn();
                    $ins = $db->prepare('INSERT INTO lotto_tickets(draw_id,player,number,entropy,ts) VALUES(?,?,?,?,?)');
                    for ($i = 0; $i < $qty; $i++) $ins->execute([$d['id'], $p['id'], $start + $i, $ent, time()]);
                    $toPot = intdiv($qty * TICKET_CHIPS * (100 - HOUSE_FEE_PCT), 100) * EG_CHIP_M;   // whole chips into the pot, the rest is the house fee
                    $db->prepare('UPDATE lotto_draws SET pot=pot+?, total_tickets=total_tickets+? WHERE id=?')->execute([$toPot, $qty, $d['id']]);
                    $db->commit();
                    return ['first' => $start, 'last' => $start + $qty - 1, 'cost' => $qty * TICKET_CHIPS];
                } catch (Throwable $e) { $db->rollBack(); throw $e; }
            });
            eg_out(['ok' => true, 'success' => true, 'tickets_bought' => $qty, 'cost' => $res['cost'], 'first' => $res['first'], 'last' => $res['last']] + lotto_status($mode));
        }
        case 'set_name': {
            $p = eg_player(true);
            $name = trim(preg_replace('/[^\w\s\-.]/u', '', (string)($in['name'] ?? '')) ?? '');
            if ($name === '' || mb_strlen($name) > 20) eg_fail('name: 1-20 letters, digits, spaces, - _ .');
            lotto_db()->prepare('INSERT INTO lotto_names(player,name) VALUES(?,?) ON CONFLICT(player) DO UPDATE SET name=excluded.name')->execute([$p['id'], $name]);
            eg_out(['ok' => true, 'success' => true, 'name' => $name]);
        }
        case 'my_tickets': {
            $p = eg_player(true); $d = lotto_active($mode);
            $q = lotto_db()->prepare('SELECT number FROM lotto_tickets WHERE player=? AND draw_id=? ORDER BY number'); $q->execute([$p['id'], $d['id']]);
            eg_out(['ok' => true, 'success' => true, 'tickets' => array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN))]);
        }
        case 'draw_info': {                       // everything needed to re-check a finished draw
            $id = (int)($in['id'] ?? 0);
            $q = lotto_db()->prepare("SELECT * FROM lotto_draws WHERE id=? AND status='completed'"); $q->execute([$id]);
            $d = $q->fetch(PDO::FETCH_ASSOC); if (!$d) eg_fail('no finished draw with that number');
            $w = lotto_db()->prepare('SELECT place, number, amount FROM lotto_winners WHERE draw_id=? ORDER BY place'); $w->execute([$id]);
            eg_out(['ok' => true, 'success' => true, 'draw' => ['id' => (int)$d['id'], 'mode' => $d['mode'], 'seed' => $d['seed'], 'seed_hash' => $d['seed_hash'],
                'tickets_hash' => $d['tickets_hash'], 'pot' => eg_chips((int)$d['pot']), 'carry_out' => eg_chips((int)$d['carry_out']),
                'tickets' => array_map(fn($t) => [(int)$t['number'], $t['entropy']], lotto_tickets($id)),
                'winners' => array_map(fn($r) => ['place' => (int)$r['place'], 'number' => (int)$r['number'], 'amount' => eg_chips((int)$r['amount'])], $w->fetchAll(PDO::FETCH_ASSOC))]]);
        }
        default: eg_fail('unknown action', 404);
        }
    } catch (Throwable $e) { eg_fail($e->getMessage()); }
}
if (isset($_GET['action'])) lotto_api((string)$_GET['action']);

/* ---------------- page ---------------- */
try { lotto_run_due(); } catch (Throwable $e) { /* the page still loads; the next visit retries */ }
$mode   = eg_mode();
$player = eg_player(true);
$st     = lotto_status($mode);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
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
.modebar { display:flex; gap:8px; align-items:center; justify-content:center; flex-wrap:wrap; margin-top:12px; }
.modebtn, .walletbtn { border-radius:999px; padding:6px 14px; font-weight:700; font-size:.8em; letter-spacing:.08em; cursor:pointer; }
.modebtn { border:1px solid #fbbf24; background:rgba(251,191,36,.12); color:#fde68a; }
.modebtn.practice { border-color:#4ade80; background:rgba(74,222,128,.1); color:#bbf7d0; }
.walletbtn { border:0; background:linear-gradient(135deg,#fbbf24,#f59e0b); color:#1a1a2e; }
.notice { max-width:1000px; margin:0 auto 16px; padding:10px 14px; border-radius:10px; background:rgba(239,68,68,.12); border:1px solid rgba(239,68,68,.35); text-align:center; }
.fair-panel { background: rgba(99,102,241,0.06); border: 1px solid rgba(99,102,241,0.3); }
.fair-panel h3 { color: #a5b4fc; }
.mono { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: .8em; word-break: break-all; color:#c7d2fe; }
.ok { color:#4ade80; } .bad { color:#f87171; }
.eg-root { --eg-accent:#fbbf24; --eg-bg:#11132a; --eg-panel:#1a1d3d; --eg-line:#2e3366; --eg-btn:#252a55; }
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
        <p class="subtitle">Buy tickets with EVOTE. Win big. No signup required.</p>
        <div class="modebar">
            <button class="modebtn <?= $mode ?>" id="modeBtn" title="Real EVOTE or practice chips - change it in the wallet"><?= $mode === 'practice' ? 'PRACTICE CHIPS' : 'REAL EVOTE' ?></button>
            <button class="walletbtn" id="walletBtn" title="Deposit, cash out, recovery key">◈ WALLET</button>
        </div>
    </header>
    <div class="notice" id="notice" style="display:<?= ($mode === 'real' && (!$st['ready'] || $st['paused'])) ? 'block' : 'none' ?>">
        <?= !$st['ready'] ? 'Real-EVOTE play isn\'t set up on this site yet' . (EG_PRACTICE ? ' - open the wallet and switch to practice chips.' : '.') : 'Real-EVOTE ticket sales are paused by the admin.' ?>
    </div>

    <div class="dashboard">
        <div class="card player-info">
            <h3>Your Account</h3>
            <div class="info-row">
                <span class="label">Name:</span>
                <div class="name-display">
                    <span class="name-value" id="myName"><?= htmlspecialchars($st['me']['name']) ?></span>
                    <button class="name-edit-btn" id="editNameBtn" title="Change name">✏️</button>
                </div>
            </div>
            <div class="info-row">
                <span class="label">Balance:</span>
                <span><span class="value balance" id="balance"><?= number_format($st['me']['balance']) ?></span><span class="credits" id="balUnit"><?= $mode === 'practice' ? 'practice chips' : 'chips' ?></span></span>
            </div>
            <p class="hint" id="balWeight"><?= $mode === 'practice' ? 'play money - can\'t be cashed out' : '= ' . htmlspecialchars($st['me']['balance_weight']) . ' EVOTE · 1 chip = ' . htmlspecialchars($st['chip']) . ' weight' ?></p>
            <?php if (EG_PRACTICE): ?>
            <button class="btn btn-small btn-claim" id="claimBtn">+ Claim Practice Chips</button>
            <p class="hint"><?= EG_PRACTICE_START ?> practice chips on first visit. Claim <?= EG_PRACTICE_CLAIM ?> more every <?= (int)(EG_PRACTICE_COOLDOWN / 60) ?> min (play money).</p>
            <?php endif; ?>
        </div>

        <div class="card draw-info">
            <h3>Draw #<span id="drawId"><?= $st['draw']['id'] ?></span> <small style="opacity:.6;font-size:.7em"><?= $mode === 'practice' ? 'PRACTICE' : 'REAL EVOTE' ?></small></h3>
            <div class="timer" id="timerBox">
                <div class="timer-amount" id="timer">--:--:--</div>
                <div class="timer-label">Time until draw</div>
            </div>
            <div class="pot">
                <div class="pot-amount" id="pot"><?= number_format($st['draw']['pot']) ?></div>
                <div class="pot-label" id="potLabel">Current Pot (chips<?= $mode === 'real' ? ' = ' . htmlspecialchars($st['draw']['pot_weight']) . ' EVOTE' : '' ?>)</div>
            </div>
            <div class="draw-stats">
                <div class="stat"><span class="stat-value" id="totalTickets"><?= $st['draw']['total_tickets'] ?></span><span class="stat-label">Tickets</span></div>
                <div class="stat"><span class="stat-value" id="playerCount">0</span><span class="stat-label">Players</span></div>
                <div class="stat"><span class="stat-value"><?= TICKET_CHIPS ?></span><span class="stat-label">Chips / Ticket</span></div>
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
        <p class="buy-hint">Each ticket costs <?= TICKET_CHIPS ?> chips (<?= htmlspecialchars(eg_fmt(TICKET_CHIPS * EG_CHIP_M)) ?> EVOTE). More tickets = better odds!</p>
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
            <div class="buy-cost">Cost: <span id="totalCost"><?= TICKET_CHIPS * 50 ?></span> chips</div>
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
            <li>💰 Deposit EVOTE in the wallet (or play with practice chips<?= EG_PRACTICE ? '' : ' - switched off here' ?>)</li>
            <li>🎫 Buy tickets (<?= TICKET_CHIPS ?> chips each) - more tickets = higher chance of winning</li>
            <li>⏰ The draw runs automatically when the countdown reaches zero</li>
            <li>🏆 3 winning tickets: <?= PRIZE_PCT[1] ?>% / <?= PRIZE_PCT[2] ?>% / <?= PRIZE_PCT[3] ?>% of the pot, paid straight to your balance</li>
            <li>🔁 Prizes that can't be awarded (fewer than 3 tickets) roll over into the next pot</li>
            <li>🏦 <?= HOUSE_FEE_PCT ?>% house fee on ticket sales · real and practice pots are separate</li>
            <li>🔍 Provably fair: check any finished draw below</li>
        </ul>
    </div>

    <div class="card fair-panel" id="fairPanel">
        <h3>🔍 Provably Fair Draws</h3>
        <p class="hint">Each round's secret seed is fixed when the round opens - here is its fingerprint (SHA-256) for the current round:</p>
        <p class="mono" id="seedHash"><?= htmlspecialchars($st['draw']['seed_hash']) ?></p>
        <p class="hint" style="margin-top:8px">When the round ends, the winners are drawn from HMAC-SHA256(seed, "tickets hash : draw number : block").
           The tickets hash covers every ticket plus a random value from each buyer's browser. After the draw the seed is published,
           so anyone can re-check it - this browser does it for you:</p>
        <div class="admin-controls" style="margin-top:10px">
            <input type="number" id="verifyId" min="1" placeholder="draw #" style="width:110px;padding:8px;border-radius:6px;border:1px solid rgba(255,255,255,.2);background:rgba(255,255,255,.1);color:#fff" value="<?= $st['last_draw'] ?: '' ?>">
            <button class="btn btn-login" id="verifyBtn">Verify draw</button>
        </div>
        <div id="verifyOut" class="hint" style="margin-top:10px"></div>
        <p class="hint" style="margin-top:10px">Site admin: <a href="?admin" style="color:#a5b4fc">?admin</a></p>
    </div>

    <div id="notification" class="notification hidden"></div>
</div>

<!-- Modals -->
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

let secondsLeft = 0;
const TICKET = <?= TICKET_CHIPS ?>;
let lastSync = Date.now();

function notify(msg, type = 'success') {
    const n = $('#notification');
    n.textContent = msg;
    n.className = 'notification ' + type;
    setTimeout(() => n.classList.add('hidden'), 3500);
}

async function api(action, data = {}) {
    try {
        const r = await fetch(API + '?action=' + encodeURIComponent(action), { method: 'POST', cache: 'no-store', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(data) });
        const j = await r.json();
        if (j.ok === false && !j.error) j.error = j.err;
        return j;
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

    lastSync = Date.now();
    secondsLeft = d.draw.seconds_left;

    $('#myName').textContent = d.me.name;
    $('#balance').textContent = d.me.balance.toLocaleString();
    $('#drawId').textContent = d.draw.id;
    $('#pot').textContent = d.draw.pot.toLocaleString();
    $('#potLabel').textContent = 'Current Pot (chips' + (d.mode === 'real' ? ' = ' + d.draw.pot_weight + ' EVOTE' : '') + ')';
    $('#balWeight').textContent = d.mode === 'practice' ? "play money - can't be cashed out" : '= ' + d.me.balance_weight + ' EVOTE · 1 chip = ' + d.chip + ' weight';
    $('#seedHash').textContent = d.draw.seed_hash;
    if (!$('#verifyId').value && d.last_draw) $('#verifyId').value = d.last_draw;
    $('#totalTickets').textContent = d.draw.total_tickets.toLocaleString();
    $('#playerCount').textContent = d.player_count;
    $('#myTickets').textContent = d.my_tickets;
    $('#myOdds').textContent = d.my_odds + '%';
    $('#payout1').textContent = d.draw.payouts['1st'].toLocaleString();
    $('#payout2').textContent = d.draw.payouts['2nd'].toLocaleString();
    $('#payout3').textContent = d.draw.payouts['3rd'].toLocaleString();

    updateTimerDisplay();

    // Players list
    if (d.players && d.players.length > 0) {
        const total = d.draw.total_tickets;
        $('#playersList').innerHTML = d.players.map((p, i) => {
            const isMe = p.me;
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
                <span class="winner-name">${escapeHtml(w.name)}${w.me ? ' (you)' : ''} <small style="opacity:.6">draw #${w.draw_id}</small></span>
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
    $('#totalCost').textContent = (qty * TICKET).toLocaleString();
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
        // a random value from this browser goes into the tickets hash the draw is based on
        const ent = [...crypto.getRandomValues(new Uint8Array(16))].map(b => b.toString(16).padStart(2, '0')).join('');
        const d = await api('buy', { quantity: qty, entropy: ent });
        if (d.success) {
            notify(`Bought ${d.tickets_bought} tickets (#${d.first}-#${d.last}) for ${d.cost} chips!`);
            // Full refresh to get players list
            await Promise.all([refreshStatus(), loadMyTickets()]);
        } else {
            notify(d.error || 'Purchase failed', 'error');
        }
    } catch (e) { notify('Error', 'error'); }
    finally { btn.disabled = false; btn.textContent = '🎫 Buy Tickets'; }
});

// Claim practice chips (shared wallet faucet)
if ($('#claimBtn')) $('#claimBtn').addEventListener('click', async () => {
    const btn = $('#claimBtn');
    btn.disabled = true;
    try {
        const r = await EG.api('claim');
        notify(`+${r.chips} practice chips!` + ($('#modeBtn').classList.contains('practice') ? '' : ' Switch to practice chips in the wallet to use them.'));
        await refreshStatus();
    } catch (e) { notify(e.message, 'error'); }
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
    const d = await api('set_name', { name });
    if (d.success) {
        notify('Name updated!');
        $('#nameModal').classList.remove('active');
        await refreshStatus();
    } else notify(d.error, 'error');
});

// Mode badge + wallet button open the EVOTE wallet drawer
$('#modeBtn').addEventListener('click', () => window.EGPanel && EGPanel.open());
$('#walletBtn').addEventListener('click', () => window.EGPanel && EGPanel.open());

// Verify a finished draw in this browser: seed -> hash, tickets -> tickets hash, re-draw the 3 winners
$('#verifyBtn').addEventListener('click', async () => {
    const out = $('#verifyOut');
    const id = parseInt($('#verifyId').value, 10);
    if (!id) return notify('Enter a draw number', 'error');
    out.textContent = 'checking...';
    const r = await api('draw_info', { id });
    if (!r.success) { out.innerHTML = `<span class="bad">${escapeHtml(r.error || 'not found')}</span>`; return; }
    const d = r.draw;
    const seedOk = await EG.sha256hex(d.seed) === d.seed_hash;
    const th = await EG.sha256hex(d.tickets.map(t => t[0] + ':' + t[1]).join('\n'));
    const thOk = th === d.tickets_hash;
    const ns = []; for (let i = 0; i < Math.min(3, d.tickets.length); i++) ns.push(d.tickets.length - i);
    const idx = await EG.redraw(d.seed, d.tickets_hash, d.id, ns);
    const left = d.tickets.map(t => t[0]); const picked = idx.map(i => left.splice(i, 1)[0]);
    const want = d.winners.map(w => w.number);
    const winOk = JSON.stringify(picked) === JSON.stringify(want);
    out.innerHTML = (seedOk && thOk && winOk
        ? `<span class="ok">✓ Draw #${d.id} (${d.mode}) checks out:</span> the seed matches the fingerprint shown before the draw, the ${d.tickets.length} tickets match the tickets hash, and re-drawing gives the same winners`
        : `<span class="bad">✗ Draw #${d.id} does NOT check out</span> (seed ${seedOk ? 'ok' : 'WRONG'}, tickets ${thOk ? 'ok' : 'WRONG'}, winners ${winOk ? 'ok' : 'WRONG'})`)
        + `<br>winning tickets: ${picked.length ? picked.map((n, i) => ['1st', '2nd', '3rd'][i] + ' #' + n).join(' · ') : 'none (no tickets) - pot rolled over'}`
        + `<br><span class="mono">seed ${escapeHtml(d.seed)}</span>`;
});

// Init
refreshStatus();
loadMyTickets();
</script>
<?= eg_panel('EVOTE WALLET', false, false) ?>
</body>
</html>