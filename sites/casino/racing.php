<?php
/* Horse Racing - part of the EVOTE mini-casino (one wallet with every game in this folder; lobby = index.php). */
declare(strict_types=1);
/* ============================================================
   THE BRASS DERBY — hourly tin-plate horse racing for EVOTE coins
   skill wind-up (on/off) · parimutuel win pool · real EVOTE balance + optional practice chips
   provably fair races · admin at ?admin
   Needs evote-games.php in the same folder (the shared EVOTE wallet layer).

   Every bet goes into the race's pool; the house skims HOUSE_TAKE %, the rest is split pro-rata
   among the tickets on the winner. Real EVOTE and practice chips race separately (own pools).
   The house never pays more than the pool, so a race needs no bankroll.

   Skill wind-up (SKILL_MODE): bettors get MAX_WINDS winds per race on a horse they backed - hold to
   crank, release before the hidden snap point. Tension raises that horse's pace (up to x2.4).

   Provably fair: each race's secret seed is fixed (and its SHA-256 shown) when the race opens.
   At the post every horse gets a roll 0..1000000 from HMAC-SHA256(seed, "<bets hash>|<winds hash>:
   <race number>:<block>"); its score is roll x (550 + wound tension, max 770) and the highest score
   wins. The bets hash covers every ticket and the random value each bettor's browser added, the winds
   hash every wind-up. After the race the seed, tickets and winds are published and the page re-checks
   the order in your browser.
   Races run by themselves: the first visit after the post runs it (cron optional: php racing.php race).
   ============================================================ */
session_start();

/* ---------------- EVOTE settings ---------------- */

/* ---------------- race settings ---------------- */
const SKILL_MODE      = true;   // skill wind-up on (true) / off (false: plain race, pure luck)
const MAX_WINDS       = 3;      // winds per customer per race (skill mode)
const RACE_EVERY      = 3600;   // seconds between races (3600 = on the hour)
const BET_MAX         = 500;    // chips per ticket
const RACE_MAX        = 1000;   // chips per player per race
const HOUSE_TAKE      = 15;     // % skimmed from the pool
const NO_WINNER       = 'house';// nobody backed the winner: 'house' keeps the pool (as before) or 'refund' gives every ticket back
const AUTORUN_WINDOW  = 150;    // seconds a fresh result auto-plays
const NAME_MAX        = 18;
const BOARD_TRIM      = 13;
const CHIPS           = [1, 5, 10, 25, 100];
const HORSES = [
    1 => ['name' => 'Rusty Bolt',      'color' => '#b5443c'],
    2 => ['name' => 'Tin Lizzie',      'color' => '#3f6fae'],
    3 => ['name' => 'Sprocket',        'color' => '#2e8b57'],
    4 => ['name' => 'Penny Fare',      'color' => '#c98a2d'],
    5 => ['name' => 'Wind-Up Whiskey', 'color' => '#7a4b9c'],
    6 => ['name' => 'Iron Clover',     'color' => '#4b4b4b'],
];

const CG_GAME = 'racing';            // part of the EVOTE mini-casino: one wallet for every game (casino-settings.php)
require __DIR__ . '/casino-settings.php';
require __DIR__ . '/casino-common.php';   // wallet layer + wallet API/admin routing + money owed by every game

/* ---------------- storage (one database in EG_DATA_DIR for the wallet layer and the game) ---------------- */
function race_db(): PDO {
    static $done = false;
    $pdo = eg_db();
    if (!$done) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS ra_users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            token TEXT UNIQUE NOT NULL,              -- the wallet layer's player id
            name TEXT NOT NULL,
            created_at INTEGER NOT NULL
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS ra_races (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            mode TEXT NOT NULL,                      -- real / practice: separate races and pools
            race_time INTEGER NOT NULL,
            status TEXT NOT NULL DEFAULT 'open',
            seed TEXT NOT NULL,                      -- secret until the race is run
            seed_hash TEXT NOT NULL,                 -- shown from the start
            bets_hash TEXT NOT NULL DEFAULT '',
            winds_hash TEXT NOT NULL DEFAULT '',
            winner INTEGER,
            finish_order TEXT,
            pool INTEGER NOT NULL DEFAULT 0,
            net_pool INTEGER NOT NULL DEFAULT 0,
            winner_stake INTEGER NOT NULL DEFAULT 0,
            bettors INTEGER NOT NULL DEFAULT 0,
            finished_at INTEGER,
            UNIQUE (mode, race_time)
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS ra_bets (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            race_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            horse INTEGER NOT NULL,
            amount INTEGER NOT NULL,                 -- chips
            entropy TEXT NOT NULL,                   -- random value from the bettor's browser
            payout INTEGER,
            created_at INTEGER NOT NULL
        )");
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_bets_race ON ra_bets(race_id, user_id)');
        $pdo->exec("CREATE TABLE IF NOT EXISTS ra_winds (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            race_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            horse INTEGER NOT NULL,
            tension INTEGER NOT NULL,                -- 0 = snapped (or the ticket on that horse was scratched)
            nonce TEXT NOT NULL UNIQUE,              -- each wind-up key works once
            created_at INTEGER NOT NULL
        )");
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_winds_race ON ra_winds(race_id, user_id)');
        $done = true;
    }
    return $pdo;
}
/* Real-EVOTE bets in races that haven't run yet are players' money: owed, never free bankroll. */

/* ---------------- helpers ---------------- */
function e(string $s): string { return htmlspecialchars($s, ENT_QUOTES); }
function tname(string $n): string {
    $t = function_exists('mb_strimwidth')
        ? mb_strimwidth($n, 0, BOARD_TRIM, '…', 'UTF-8')
        : (strlen($n) > BOARD_TRIM ? substr($n, 0, BOARD_TRIM - 1) . '…' : $n);
    return htmlspecialchars($t, ENT_QUOTES);
}
function hname(int $id): string { return HORSES[$id]['name'] ?? '?'; }
function hcolor(int $id): string { return HORSES[$id]['color'] ?? '#777'; }

function fatal_page(string $msg): void {
    if (!empty($GLOBALS['__ba_done'])) return;
    $GLOBALS['__ba_done'] = true;
    if (!headers_sent()) { http_response_code(500); header('Content-Type: text/html; charset=utf-8'); }
    $safe = htmlspecialchars($msg, ENT_QUOTES);
    echo <<<HTML
<!doctype html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>The Brass Derby — track closed</title>
<style>
body{margin:0;min-height:100vh;display:grid;place-items:center;background:#14100a;color:#efe3c6;font-family:Georgia,serif}
.card{max-width:500px;margin:20px;padding:34px 38px;background:linear-gradient(#241509,#1a0f06);
border:1px solid #52351b;border-radius:16px;box-shadow:0 24px 60px rgba(0,0,0,.6);text-align:center}
.s{font-size:3rem;color:#e6b64f}
h1{font-size:1.3rem;letter-spacing:.14em;color:#ffd97a;margin:8px 0 10px}
p{color:#a3916c;font-size:.95rem;line-height:1.55}
code{display:block;margin:14px 0;padding:10px;background:rgba(0,0,0,.4);border:1px solid #4b3419;
border-radius:8px;color:#ff9d94;font-size:.78rem;word-break:break-word}
button{margin-top:6px;font:600 .9rem sans-serif;letter-spacing:.14em;padding:11px 30px;border-radius:9px;
border:1px solid #8a5f1d;background:linear-gradient(#ffd97a,#e0a83c);color:#3a2408;cursor:pointer}
</style></head><body>
<div class="card"><div class="s">♞</div><h1>THE TRACK&rsquo;S CLOSED</h1>
<p>The saloon hit a snag. Usual suspects: the folder isn&rsquo;t writable by PHP, the SQLite file is
locked by another request, or the <em>pdo_sqlite</em> extension is missing.</p>
<code>{$safe}</code>
<button onclick="location.reload()">TRY AGAIN</button>
</div></body></html>
HTML;
}
register_shutdown_function(function (): void {
    $er = error_get_last();
    if ($er && in_array($er['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        fatal_page($er['message']);
    }
});

function load_user(PDO $pdo, string $token): ?array {
    $st = $pdo->prepare('SELECT * FROM ra_users WHERE token = ?');
    $st->execute([$token]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    return $u ?: null;
}
function random_name(PDO $pdo): string {
    $a = ['Ace','River','Velvet','Sly','Lucky','Neon','Pocket','Ivory','Smoke','Delta','Copper','Duchess','Midnight','Faro','Brass'];
    $b = ['Maverick','Shark','Bandit','Falcon','Jinx','Sultan','Viper','Rocket','Jackal','Monarch','Drifter','Coyote','Serpent','Wager','Owl'];
    for ($i = 0; $i < 40; $i++) {
        $n = $a[array_rand($a)] . ' ' . $b[array_rand($b)];
        if ($i > 10) $n .= ' ' . random_int(2, 99);
        $st = $pdo->prepare('SELECT 1 FROM ra_users WHERE name = ?');
        $st->execute([$n]);
        if (!$st->fetch()) return $n;
    }
    return 'Stranger ' . random_int(100, 999);
}
function race_next_time(): int { return (intdiv(time(), RACE_EVERY) + 1) * RACE_EVERY; }
function ensure_race(PDO $pdo, int $raceTime, string $mode): void {
    $ex = $pdo->prepare('SELECT 1 FROM ra_races WHERE mode = ? AND race_time = ?');
    $ex->execute([$mode, $raceTime]);
    $found = $ex->fetchColumn(); $ex->closeCursor();   // close the read before writing (SQLite WAL: else "database is locked")
    if ($found) return;
    // check again under the wallet lock: two page views at the same moment both saw "no race yet", and the ignored
    // second INSERT still used up a race number (races 1, 2, 3, 5...)
    eg_lock(function () use ($pdo, $raceTime, $mode, $ex) {
        $ex->execute([$mode, $raceTime]);
        $found = $ex->fetchColumn(); $ex->closeCursor();
        if ($found) return;
        $seed = bin2hex(random_bytes(32));
        $pdo->prepare("INSERT OR IGNORE INTO ra_races (mode, race_time, status, seed, seed_hash) VALUES (?, ?, 'open', ?, ?)")
            ->execute([$mode, $raceTime, $seed, hash('sha256', $seed)]);
    });
}
/* "id:horse:amount:entropy" lines in ticket order - the browser re-computes this to verify a race */
function race_bets_hash(array $bets): string {
    return hash('sha256', implode("\n", array_map(fn($b) => $b['id'] . ':' . $b['horse'] . ':' . $b['amount'] . ':' . $b['entropy'], $bets)));
}
/* "id:horse:tension" lines in wind order */
function race_winds_hash(array $winds): string {
    return hash('sha256', implode("\n", array_map(fn($w) => $w['id'] . ':' . $w['horse'] . ':' . $w['tension'], $winds)));
}
/* Every horse gets a fair roll 0..1000000; score = roll x (550 + its wound tension, max 770) - i.e. the original
   "roll x min(2.4, 1 + tension/550)" in whole numbers, so the browser can re-check it exactly. Highest score wins
   (equal scores: lower horse number first). Without winds this is a plain random order. */
function race_order(string $seed, string $betsHash, string $windsHash, int $raceId, array $tension): array {
    $f = new EgFair($seed, $betsHash . '|' . $windsHash, $raceId);
    $score = [];
    foreach (array_keys(HORSES) as $h) $score[$h] = $f->int(1000001) * (550 + min(770, (int)($tension[$h] ?? 0)));
    $order = array_keys(HORSES);
    usort($order, fn($a, $b) => $score[$b] <=> $score[$a] ?: $a <=> $b);
    return $order;
}
function wind_secret(): string {
    $s = eg_meta_get('race_wind_secret');
    if (!$s) { $s = bin2hex(random_bytes(32)); eg_meta_set('race_wind_secret', $s); }
    return $s;
}

/* Run an overdue race - first visitor through the door (or cron) runs it, under the money lock. */
function resolve_race(PDO $pdo, int $raceId): void {
    eg_lock(function () use ($pdo, $raceId) {
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $st = $pdo->prepare("SELECT * FROM ra_races WHERE id = ? AND status = 'open'");
            $st->execute([$raceId]);
            $race = $st->fetch(PDO::FETCH_ASSOC);
            if (!$race) { $pdo->exec('ROLLBACK'); return; }        // someone beat us to it

            $bs = $pdo->prepare('SELECT b.id, b.user_id, b.horse, b.amount, b.entropy, u.token FROM ra_bets b JOIN ra_users u ON u.id = b.user_id WHERE b.race_id = ? ORDER BY b.id');
            $bs->execute([$raceId]);
            $bets = $bs->fetchAll(PDO::FETCH_ASSOC);
            $betsHash = race_bets_hash($bets);
            $ws = $pdo->prepare('SELECT id, horse, tension FROM ra_winds WHERE race_id = ? ORDER BY id');
            $ws->execute([$raceId]);
            $winds = $ws->fetchAll(PDO::FETCH_ASSOC);
            $windsHash = race_winds_hash($winds);
            $tension = [];
            foreach ($winds as $w) $tension[(int)$w['horse']] = ($tension[(int)$w['horse']] ?? 0) + (int)$w['tension'];
            $order  = race_order($race['seed'], $betsHash, $windsHash, $raceId, $tension);
            $winner = $order[0];

            $pool = 0; $winnerStake = 0; $bettorIds = [];
            foreach ($bets as $b) {
                $pool += (int)$b['amount'];
                $bettorIds[(int)$b['user_id']] = true;
                if ((int)$b['horse'] === $winner) $winnerStake += (int)$b['amount'];
            }
            $net = intdiv($pool * (100 - HOUSE_TAKE), 100);
            $refund = $winnerStake === 0 && NO_WINNER === 'refund';

            $updBet = $pdo->prepare('UPDATE ra_bets SET payout = ? WHERE id = ?');
            foreach ($bets as $b) {
                if ($refund) $payout = (int)$b['amount'];
                else $payout = ($winnerStake > 0 && (int)$b['horse'] === $winner) ? intdiv((int)$b['amount'] * $net, $winnerStake) : 0;
                $updBet->execute([$payout, $b['id']]);
                if ($payout > 0) eg_give($b['token'], $race['mode'], $payout * EG_CHIP_M);   // chips -> the race's own balance (real or practice)
                cg_log($b['token'], $race['mode'], (int)$b['amount'] * EG_CHIP_M, $payout * EG_CHIP_M);   // the casino lobby's live feed
            }
            $pdo->prepare("UPDATE ra_races SET status = 'finished', bets_hash = ?, winds_hash = ?, winner = ?, finish_order = ?, pool = ?, net_pool = ?, winner_stake = ?, bettors = ?, finished_at = ? WHERE id = ?")
                ->execute([$betsHash, $windsHash, $winner, json_encode($order), $pool, $refund ? $pool : $net, $winnerStake, count($bettorIds), time(), $raceId]);
            $pdo->exec('COMMIT');
        } catch (Throwable $ex) {
            $pdo->exec('ROLLBACK');
            throw $ex;
        }
    });
}
function race_run_due(PDO $pdo): void {
    $over = $pdo->prepare("SELECT id FROM ra_races WHERE race_time <= ? AND status = 'open' ORDER BY race_time");
    $over->execute([time()]);
    foreach ($over->fetchAll(PDO::FETCH_COLUMN) as $id) resolve_race($pdo, (int)$id);
}

/* ---------------- CLI: php racing.php race  (runs any race that is due - handy for cron) ---------------- */
if (PHP_SAPI === 'cli') {
    if (($argv[1] ?? '') === 'race') { race_run_due(race_db()); echo "ok\n"; }
    else echo "Usage: php racing.php race   (runs due races)\nAdmin: open index.php?admin in a browser\n";
    exit;
}

/* ---------------- race check: everything needed to re-check a finished race (JSON) ---------------- */
if (isset($_GET['race_info'])) {
    $st = race_db()->prepare("SELECT * FROM ra_races WHERE id = ? AND status = 'finished'");
    $st->execute([(int)$_GET['race_info']]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    $bets = []; $winds = [];
    if ($r) {
        $bs = race_db()->prepare('SELECT id, horse, amount, entropy FROM ra_bets WHERE race_id = ? ORDER BY id');
        $bs->execute([$r['id']]);
        $bets = array_map(fn($b) => [(int)$b['id'], (int)$b['horse'], (int)$b['amount'], $b['entropy']], $bs->fetchAll(PDO::FETCH_ASSOC));
        $ws = race_db()->prepare('SELECT id, horse, tension FROM ra_winds WHERE race_id = ? ORDER BY id');
        $ws->execute([$r['id']]);
        $winds = array_map(fn($w) => [(int)$w['id'], (int)$w['horse'], (int)$w['tension']], $ws->fetchAll(PDO::FETCH_ASSOC));
    }
    header('Content-Type: application/json'); header('Cache-Control: no-store');
    echo json_encode($r ? ['ok' => true, 'race' => ['id' => (int)$r['id'], 'mode' => $r['mode'], 'seed' => $r['seed'], 'seed_hash' => $r['seed_hash'],
        'bets_hash' => $r['bets_hash'], 'winds_hash' => $r['winds_hash'], 'order' => json_decode((string)$r['finish_order'], true),
        'horses' => array_keys(HORSES), 'bets' => $bets, 'winds' => $winds]]
        : ['ok' => false, 'error' => 'no finished race with that number']);
    exit;
}

/* ---------------- main logic (guarded) ---------------- */
try {
    $pdo = race_db();

    /* ---- identity: the EVOTE wallet layer's player (160-bit play key in an http-only cookie) ---- */
    $player = eg_player(true);
    $token  = $player['id'];                       // users.token = the player's id (a hash of the play key)
    $user = load_user($pdo, $token);
    $isNew = false;
    if (!$user) {
        $pdo->prepare('INSERT INTO ra_users (token,name,created_at) VALUES (?,?,?)')
            ->execute([$token, random_name($pdo), time()]);
        $user  = load_user($pdo, $token);
        $isNew = true;
    }
    $uid = (int)$user['id'];
    $tokenDisplay = 'BD-' . strtoupper(substr($token, 0, 4) . '-' . substr($token, 4, 4));
    $mode  = eg_mode();                            // 'real' = EVOTE balance, 'practice' = free chips
    $ready = eg_ready();

    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    $csrf = $_SESSION['csrf'];

    /* ---- race schedule: run anything overdue, make sure the next post exists ---- */
    $nextTime = race_next_time();
    race_run_due($pdo);
    ensure_race($pdo, $nextTime, $mode);

    $stNext = $pdo->prepare('SELECT * FROM ra_races WHERE race_time = ? AND mode = ?');
    $stNext->execute([$nextTime, $mode]);
    $next = $stNext->fetch(PDO::FETCH_ASSOC);

    $stLast = $pdo->prepare("SELECT * FROM ra_races WHERE status = 'finished' AND mode = ? ORDER BY race_time DESC LIMIT 1");
    $stLast->execute([$mode]);
    $last = $stLast->fetch(PDO::FETCH_ASSOC) ?: null;

    /* ---- actions (post / redirect / get: a refresh never repeats a bet) ---- */
    $flash = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);
    $creditsBefore = isset($_SESSION['purse_before']) ? (int)$_SESSION['purse_before'] : eg_chips(eg_balance($player, $mode));
    unset($_SESSION['purse_before']);

    /* ---- AJAX wind-up (skill mode): a signed one-use key, then the hold time is checked against the hidden snap point ---- */
    $act = (string)($_POST['action'] ?? '');
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($act === 'wind_token' || $act === 'wind_release')) {
        header('Content-Type: application/json'); header('Cache-Control: no-store');
        $out = ['ok' => 0, 'msg' => $act === 'wind_token' ? 'the key jammed' : 'the key slipped'];
        do {
            if (!SKILL_MODE) { $out['msg'] = 'the wind-up is switched off at this track'; break; }
            if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) { $out['msg'] = 'session expired — refresh the page'; break; }
            if (time() >= (int)$next['race_time']) { $out['msg'] = 'the post has come and gone'; break; }
            if ($act === 'wind_token') {
                $stB = $pdo->prepare('SELECT 1 FROM ra_bets WHERE race_id = ? AND user_id = ? LIMIT 1');
                $stB->execute([$next['id'], $uid]);
                if (!$stB->fetch()) { $out['msg'] = 'back a horse first — only bettors take the key'; break; }
                $stC = $pdo->prepare('SELECT COUNT(*) FROM ra_winds WHERE race_id = ? AND user_id = ?');
                $stC->execute([$next['id'], $uid]);
                if ((int)$stC->fetchColumn() >= MAX_WINDS) { $out['msg'] = 'out of winds this race'; break; }
                $nonce = strtoupper(bin2hex(random_bytes(8)));
                $base  = random_int(18, 26);
                $accel = random_int(9, 20);
                $p = implode('|', [$uid, $next['id'], $base, $accel, $nonce, time() + 30, (int)floor(microtime(true) * 1000)]);
                $out = ['ok' => 1, 'token' => $p . '.' . hash_hmac('sha256', $p, wind_secret()), 'base' => $base, 'accel' => $accel];
                break;
            }
            $tok = (string)($_POST['token'] ?? ''); $hid = (int)($_POST['horse'] ?? 0); $tms = (int)($_POST['t_ms'] ?? 0);
            $dot = strrpos($tok, '.');
            if ($dot === false) { $out['msg'] = 'bad token'; break; }
            $p = substr($tok, 0, $dot); $sig = substr($tok, $dot + 1);
            if (!hash_equals(hash_hmac('sha256', $p, wind_secret()), $sig)) { $out['msg'] = 'bad token'; break; }
            $f = explode('|', $p);
            if (count($f) !== 7) { $out['msg'] = 'bad token'; break; }
            [$tUid, $tRace, $base, $accel, $nonce, $exp, $issued] = [(int)$f[0], (int)$f[1], (int)$f[2], (int)$f[3], $f[4], (int)$f[5], (int)$f[6]];
            if ($tUid !== $uid || $tRace !== (int)$next['id']) { $out['msg'] = 'not your key'; break; }
            if (time() > $exp) { $out['msg'] = 'too slow — take a fresh wind'; break; }
            if (!isset(HORSES[$hid])) { $out['msg'] = 'no such horse'; break; }
            // the hold can't be longer than the time since the key was handed out (a script can't just claim one)
            $tms = max(0, min($tms, (int)floor(microtime(true) * 1000) - $issued));
            $snap = 78 + (hexdec(substr(sha1($nonce . wind_secret()), 0, 6)) % 35);     // never sent to the browser
            $ts = min(8, $tms / 1000);
            $tension = $base * $ts + $accel * $ts * $ts / 2;
            $snapped = $tension >= $snap;
            $score = $snapped ? 0 : min(119, (int)floor($tension));
            $pdo->exec('BEGIN IMMEDIATE');
            try {
                $st = $pdo->prepare("SELECT status, race_time FROM ra_races WHERE id = ?"); $st->execute([$next['id']]);
                $rs = $st->fetch(PDO::FETCH_ASSOC);
                if (!$rs || $rs['status'] !== 'open' || time() >= (int)$rs['race_time']) { $pdo->exec('ROLLBACK'); $out['msg'] = 'the field is away'; break; }
                $stB = $pdo->prepare('SELECT 1 FROM ra_bets WHERE race_id = ? AND user_id = ? AND horse = ? LIMIT 1');
                $stB->execute([$next['id'], $uid, $hid]);
                if (!$stB->fetch()) { $pdo->exec('ROLLBACK'); $out['msg'] = 'you can only wind a horse you backed'; break; }
                $stC = $pdo->prepare('SELECT COUNT(*) FROM ra_winds WHERE race_id = ? AND user_id = ?');
                $stC->execute([$next['id'], $uid]);
                $cnt = (int)$stC->fetchColumn();
                if ($cnt >= MAX_WINDS) { $pdo->exec('ROLLBACK'); $out['msg'] = 'out of winds this race'; break; }
                $ins = $pdo->prepare('INSERT OR IGNORE INTO ra_winds (race_id, user_id, horse, tension, nonce, created_at) VALUES (?,?,?,?,?,?)');
                $ins->execute([$next['id'], $uid, $hid, $score, $nonce, time()]);
                if ($ins->rowCount() !== 1) { $pdo->exec('ROLLBACK'); $out['msg'] = 'that key was already used — take a fresh wind'; break; }
                $pdo->exec('COMMIT');
            } catch (Throwable $ex) { $pdo->exec('ROLLBACK'); throw $ex; }
            $stW = $pdo->prepare('SELECT COUNT(*) c, COALESCE(SUM(tension),0) t FROM ra_winds WHERE race_id = ? AND horse = ?');
            $stW->execute([$next['id'], $hid]);
            $hw = $stW->fetch(PDO::FETCH_ASSOC);
            $out = ['ok' => 1, 'snapped' => $snapped, 'score' => $score, 'tension' => (int)round($tension), 'left' => MAX_WINDS - ($cnt + 1),
                    'horseWind' => ['c' => (int)$hw['c'], 't' => (int)$hw['t']]];
        } while (false);
        echo json_encode($out);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $_SESSION['purse_before'] = eg_chips(eg_balance($player, $mode));
        if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
            $flash = ['err', 'Session expired — refresh and try again.'];
        } else {
            switch ($_POST['action'] ?? '') {

                case 'claim': {                       // practice chips only (never cashable)
                    if (!EG_PRACTICE) { $flash = ['err', 'Practice chips are switched off at this track.']; break; }
                    $got = eg_lock(fn() => eg_practice_claim());
                    if ($got) {
                        $flavor = ['Fresh chips, hot off the press.', 'The barkeep slides you a stack.', 'Found under a grandstand seat.', 'House money — spend it loud.'];
                        $flash = ['ok', '+' . $got . ' practice chips claimed. ' . $flavor[array_rand($flavor)]];
                        if ($mode !== 'practice') { eg_set_mode('practice'); $flash[1] .= ' Switched you to practice chips.'; }
                    } else {
                        $flash = ['err', 'Faucet is still dripping — come back shortly.'];
                    }
                    break;
                }

                case 'rename': {
                    $raw   = trim((string)($_POST['name'] ?? ''));
                    $clean = preg_replace('/[\x00-\x1f<>"\'\\\\]/u', '', $raw);
                    if (!is_string($clean)) $clean = preg_replace('/[^\pL\pN _\-]/u', '', $raw) ?? '';
                    $clean = function_exists('mb_substr') ? mb_substr($clean, 0, NAME_MAX) : substr($clean, 0, NAME_MAX);
                    if (strlen(trim($clean)) >= 2) {
                        $pdo->prepare('UPDATE ra_users SET name = ? WHERE id = ?')->execute([$clean, $uid]);
                        $flash = ['ok', 'Name stitched onto your silks.'];
                    } else {
                        $flash = ['err', 'Name needs at least 2 characters.'];
                    }
                    break;
                }

                case 'bet': {
                    $hid = (int)($_POST['horse'] ?? 0);
                    $amt = (int)($_POST['amount'] ?? 0);
                    $ent = strtolower((string)($_POST['entropy'] ?? ''));
                    if (!preg_match('/^[0-9a-f]{16,64}$/', $ent)) $ent = bin2hex(random_bytes(16));   // no JavaScript: the server adds it
                    if (!isset(HORSES[$hid])) { $flash = ['err', 'No such horse on this card.']; break; }
                    if ($amt < 1 || $amt > BET_MAX) { $flash = ['err', 'A ticket runs 1–' . BET_MAX . ' chips.']; break; }
                    if ($mode === 'real' && $amt * EG_CHIP_M < (eg_parse_amount(eg_setting('min_bet')) ?? 0)) {
                        $flash = ['err', 'Minimum ticket is ' . eg_setting('min_bet') . ' EVOTE (' . (int)ceil((eg_parse_amount(eg_setting('min_bet')) ?? 0) / EG_CHIP_M) . ' chips).']; break;
                    }
                    try {
                        $flash = eg_lock(function () use ($pdo, $mode, $nextTime, $uid, $hid, $amt, $ent) {
                            $st = $pdo->prepare("SELECT * FROM ra_races WHERE race_time = ? AND mode = ? AND status = 'open'");
                            $st->execute([$nextTime, $mode]);
                            $race = $st->fetch(PDO::FETCH_ASSOC);
                            if (!$race || time() >= (int)$race['race_time']) return ['err', 'The gate just closed — bet the next race.'];
                            $stSum = $pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM ra_bets WHERE race_id = ? AND user_id = ?');
                            $stSum->execute([$race['id'], $uid]);
                            if ((int)$stSum->fetchColumn() + $amt > RACE_MAX) return ['err', 'Race limit is ' . RACE_MAX . ' chips a customer.'];
                            $pdo->beginTransaction();
                            try {
                                eg_take($mode, $amt * EG_CHIP_M);                 // from the real or practice balance
                                $pdo->prepare('INSERT INTO ra_bets (race_id, user_id, horse, amount, entropy, created_at) VALUES (?,?,?,?,?,?)')
                                    ->execute([$race['id'], $uid, $hid, $amt, $ent, time()]);
                                $pdo->commit();
                            } catch (Throwable $ex) { $pdo->rollBack(); throw $ex; }
                            return ['ok', $amt . ' chips on ' . hname($hid) . (SKILL_MODE ? '. Now take the key and wind.' : '. Luck be a tin horse.')];
                        });
                    } catch (EgError $ex) {
                        $msg = $ex->getMessage();
                        if ($mode === 'practice' && str_starts_with($msg, 'not enough')) $msg = 'Not enough practice chips — the faucet is right there, partner.';
                        $flash = ['err', ucfirst($msg) . '.'];
                    }
                    break;
                }

                case 'scratch': {
                    $bid = (int)($_POST['bet_id'] ?? 0);
                    $flash = eg_lock(function () use ($pdo, $bid, $uid, $token) {
                        $stB = $pdo->prepare("SELECT b.*, r.race_time, r.mode, r.status FROM ra_bets b JOIN ra_races r ON r.id = b.race_id WHERE b.id = ? AND b.user_id = ?");
                        $stB->execute([$bid, $uid]);
                        $bet = $stB->fetch(PDO::FETCH_ASSOC);
                        if (!$bet) return ['err', 'No such ticket.'];
                        if ($bet['status'] !== 'open' || time() >= (int)$bet['race_time']) return ['err', 'Too late — the horses are already walking.'];
                        $pdo->beginTransaction();
                        try {
                            $del = $pdo->prepare('DELETE FROM ra_bets WHERE id = ?'); $del->execute([$bid]);
                            if ($del->rowCount() !== 1) { $pdo->rollBack(); return ['err', 'No such ticket.']; }
                            eg_give($token, $bet['mode'], (int)$bet['amount'] * EG_CHIP_M);     // back to the balance it came from
                            // no ticket left on that horse: its wind-ups by this player stop counting (they still use up the 3 winds)
                            $still = $pdo->prepare('SELECT 1 FROM ra_bets WHERE race_id = ? AND user_id = ? AND horse = ? LIMIT 1');
                            $still->execute([$bet['race_id'], $uid, $bet['horse']]);
                            if (!$still->fetch()) $pdo->prepare('UPDATE ra_winds SET tension = 0 WHERE race_id = ? AND user_id = ? AND horse = ?')->execute([$bet['race_id'], $uid, $bet['horse']]);
                            if ($bet['mode'] === 'real') $pdo->prepare('UPDATE eg_players SET wagered = MAX(0, wagered - ?) WHERE id = ?')->execute([(int)$bet['amount'] * EG_CHIP_M, $token]);
                            $pdo->commit();
                        } catch (Throwable $ex) { $pdo->rollBack(); throw $ex; }
                        return ['ok', 'Ticket scratched — ' . $bet['amount'] . ' chips back.'];
                    });
                    break;
                }
            }
        }
        $_SESSION['flash'] = $flash;
        header('Location: ' . strtok((string)($_SERVER['REQUEST_URI'] ?? '/'), '?'), true, 303);
        exit;
    }
    if ($isNew) $flash = ['ok', "Welcome in, {$user['name']}" . (EG_PRACTICE ? ' — ' . EG_PRACTICE_START . ' practice chips on the house.' : '.')
                              . ($ready ? ' Deposit EVOTE in the wallet to bet for real.' : '')];
    if (!$flash && $mode === 'real' && !$ready) $flash = ['err', 'Real-EVOTE racing isn\'t set up at this track yet' . (EG_PRACTICE ? ' — open the wallet and switch to practice chips.' : '.')];

    /* ---- pools & odds for the open race ---- */
    $stP = $pdo->prepare('SELECT horse, COALESCE(SUM(amount),0) AS p FROM ra_bets WHERE race_id = ? GROUP BY horse');
    $stP->execute([$next['id']]);
    $poolByHorse = [];
    $totalPool = 0;
    foreach ($stP as $row) { $poolByHorse[(int)$row['horse']] = (int)$row['p']; $totalPool += (int)$row['p']; }
    $netLive = intdiv($totalPool * (100 - HOUSE_TAKE), 100);
    $oddsEst = []; $favorite = 0; $favOdds = INF;
    foreach (HORSES as $h => $_) {
        $p = $poolByHorse[$h] ?? 0;
        $oddsEst[$h] = $p > 0 ? $netLive / $p : null;
        if ($oddsEst[$h] !== null && $oddsEst[$h] < $favOdds) { $favOdds = $oddsEst[$h]; $favorite = $h; }
    }
    $stBettors = $pdo->prepare('SELECT COUNT(DISTINCT user_id) FROM ra_bets WHERE race_id = ?');
    $stBettors->execute([$next['id']]);
    $bettors = (int)$stBettors->fetchColumn();

    /* ---- wind-ups for the open race ---- */
    $stWO = $pdo->prepare('SELECT horse, COUNT(*) c, COALESCE(SUM(tension),0) t FROM ra_winds WHERE race_id = ? GROUP BY horse');
    $stWO->execute([$next['id']]);
    $windByHorse = []; $windTotalOpen = 0;
    foreach ($stWO as $row) {
        $windByHorse[(int)$row['horse']] = ['c' => (int)$row['c'], 't' => (int)$row['t']];
        $windTotalOpen += (int)$row['t'];
    }
    $stMW = $pdo->prepare('SELECT COUNT(*) FROM ra_winds WHERE race_id = ? AND user_id = ?');
    $stMW->execute([$next['id'], $uid]);
    $windsLeft = max(0, MAX_WINDS - (int)$stMW->fetchColumn());

    /* my tickets */
    $stMy = $pdo->prepare('SELECT * FROM ra_bets WHERE race_id = ? AND user_id = ? ORDER BY id');
    $stMy->execute([$next['id'], $uid]);
    $myTickets = $stMy->fetchAll(PDO::FETCH_ASSOC);
    $myBetHorses = array_values(array_unique(array_map('intval', array_column($myTickets, 'horse'))));

    $myLastTickets = []; $myLastNet = 0;
    if ($last) {
        $stML = $pdo->prepare('SELECT * FROM ra_bets WHERE race_id = ? AND user_id = ? ORDER BY id');
        $stML->execute([$last['id'], $uid]);
        $myLastTickets = $stML->fetchAll(PDO::FETCH_ASSOC);
        foreach ($myLastTickets as $t) $myLastNet += (int)$t['payout'] - (int)$t['amount'];
    }

    /* ---- view state (stats and boards per mode: real EVOTE and practice chips are kept apart) ---- */
    $player = eg_player();
    $purse  = eg_chips(eg_balance($player, $mode));
    $stS = $pdo->prepare("SELECT COUNT(*) n, COALESCE(SUM(b.payout - b.amount),0) net,
                                 MAX(CASE WHEN b.payout > 0 THEN b.payout * 10 / b.amount END) bx10
                          FROM ra_bets b JOIN ra_races r ON r.id = b.race_id WHERE b.user_id = ? AND r.mode = ? AND r.status = 'finished'");
    $stS->execute([$uid, $mode]); $myStats = $stS->fetch(PDO::FETCH_ASSOC);
    $stO = $pdo->prepare("SELECT COUNT(*) FROM ra_bets b JOIN ra_races r ON r.id = b.race_id WHERE b.user_id = ? AND r.mode = ? AND r.status != 'finished'");
    $stO->execute([$uid, $mode]);
    $myStats['n'] = (int)$myStats['n'] + (int)$stO->fetchColumn();
    $net   = (int)$myStats['net'];
    $bestHit = $myStats['bx10'] !== null ? '×' . number_format((int)$myStats['bx10'] / 10, 1) : '—';
    $broke = $purse < 1;
    $wait  = eg_claim_wait($player);
    $nextTsFaucet = (int)$player['last_claim'] + EG_PRACTICE_COOLDOWN;
    $modeLbl = $mode === 'practice' ? 'PRACTICE CHIPS' : 'REAL EVOTE';

    $order = $last ? json_decode($last['finish_order'], true) : [];
    $winnerId  = $last ? (int)$last['winner'] : 0;
    $autorun   = $last && (time() - (int)$last['finished_at']) < AUTORUN_WINDOW;
    $orderJson = json_encode($order);
    $perChip   = ($last && (int)$last['winner_stake'] > 0) ? (int)$last['net_pool'] / (int)$last['winner_stake'] : 0;

    $lastWind = [];
    if ($last) {
        $stLW = $pdo->prepare('SELECT horse, COALESCE(SUM(tension),0) t FROM ra_winds WHERE race_id = ? GROUP BY horse');
        $stLW->execute([$last['id']]);
        foreach ($stLW as $row) $lastWind[(int)$row['horse']] = (int)$row['t'];
    }

    if ($autorun && $myLastNet > 0 && $flash === null) {
        $flash = ['ok', 'Your ticket on ' . hname($winnerId) . ' paid +' . number_format($myLastNet) . ' chips!'];
    }

    $board = function (string $cmp, string $ord) use ($pdo, $mode): array {
        $q = $pdo->prepare("SELECT u.id, u.name, COUNT(*) AS hands, SUM(b.payout - b.amount) AS net FROM ra_bets b JOIN ra_races r ON r.id = b.race_id
                            JOIN ra_users u ON u.id = b.user_id WHERE r.mode = ? AND r.status = 'finished' GROUP BY u.id HAVING net $cmp 0 ORDER BY net $ord LIMIT 6");
        $q->execute([$mode]); return $q->fetchAll(PDO::FETCH_ASSOC);
    };
    $winners = $board('>', 'DESC');
    $losers  = $board('<', 'ASC');
    $ch = $pdo->prepare("SELECT b.payout, b.horse, u.name FROM ra_bets b JOIN ra_users u ON u.id = b.user_id JOIN ra_races r ON r.id = b.race_id
                         WHERE b.payout > 0 AND r.mode = ? ORDER BY b.id DESC LIMIT 8");
    $ch->execute([$mode]); $chatter = $ch->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $ex) {
    fatal_page($ex->getMessage());
    exit;
}
?>

<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>The Brass Derby · Tin-Plate Handicap</title>
<link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><text y='.9em' font-size='90'>♞</text></svg>">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Rye&family=Oswald:wght@500;600&family=Barlow+Semi+Condensed:wght@400;500;600;700&display=swap" rel="stylesheet">
<style>
:root{
  --felt1:#17603a; --felt2:#0b3a22;
  --wood:#3c2413;
  --gold:#e6b64f; --gold2:#ffd97a; --red:#d2453b;
  --cream:#f4ead3; --tx:#efe3c6; --dim:#a3916c;
}
*{box-sizing:border-box;margin:0;padding:0}
html{scrollbar-color:#5a3b1e #1a1108}
body{
  font-family:'Barlow Semi Condensed',sans-serif;color:var(--tx);min-height:100vh;
  background:
    radial-gradient(1100px 560px at 50% -8%, rgba(233,185,73,.09), transparent 60%),
    radial-gradient(900px 520px at 88% 112%, rgba(210,69,59,.06), transparent 60%),
    #14100a;
}
body::after{
  content:'';position:fixed;inset:0;pointer-events:none;z-index:1;opacity:.5;
  background-image:url("data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' width='160' height='160'><filter id='n'><feTurbulence type='fractalNoise' baseFrequency='0.9' numOctaves='2'/><feColorMatrix type='saturate' values='0'/></filter><rect width='100%25' height='100%25' filter='url(%23n)' opacity='0.05'/></svg>");
}
.ambient{position:fixed;inset:0;overflow:hidden;pointer-events:none;z-index:0}
.fs{position:absolute;font-style:normal;opacity:.05;animation:drift 44s ease-in-out infinite alternate}
.s1{left:3%;top:10%;font-size:190px;color:var(--gold);animation-duration:46s}
.s2{right:5%;top:14%;font-size:150px;color:var(--red);animation-duration:38s;animation-delay:-8s}
.s3{left:9%;bottom:6%;font-size:160px;color:var(--cream);animation-duration:52s;animation-delay:-20s}
.s4{right:11%;bottom:9%;font-size:210px;color:var(--gold);animation-duration:44s;animation-delay:-14s}
@keyframes drift{from{transform:translate(0,0) rotate(-8deg)}to{transform:translate(34px,-46px) rotate(10deg)}}

.wrap{max-width:1200px;margin:0 auto;padding:0 18px 40px;position:relative;z-index:2}

.flash{position:fixed;top:14px;left:50%;transform:translateX(-50%);z-index:60;padding:10px 24px;border-radius:10px;
  font:600 .95rem Oswald;letter-spacing:.08em;animation:flashfade 4.4s forwards;box-shadow:0 12px 30px rgba(0,0,0,.5);
  pointer-events:none}   /* it fades out but stays in place - never block the buttons underneath */
.modebtn{font:600 .7rem/1 sans-serif;letter-spacing:.12em;padding:5px 9px;border-radius:999px;cursor:pointer;
  border:1px solid var(--gold);background:rgba(230,182,79,.15);color:var(--gold2)}
.modebtn.practice{border-color:#6f8f6f;background:rgba(80,140,90,.15);color:#a9d6a9}
.walletbtn{font:700 .68rem/1 sans-serif;letter-spacing:.12em;padding:7px 10px;border-radius:8px;cursor:pointer;margin-left:8px;
  border:1px solid #8a5f1d;background:linear-gradient(#ffd97a,#e0a83c);color:#3a2408}
.pursew{display:block;font:500 .62rem/1 sans-serif;letter-spacing:.1em;color:var(--dim);margin-top:2px}
.fairline{font:500 .72rem/1.5 'Barlow Semi Condensed',sans-serif;color:var(--dim);margin-top:8px;word-break:break-all}
.fairline code{font:500 .7rem ui-monospace,Consolas,monospace;color:#cdbb92}
.fairline .ok{color:#8fe6ae}.fairline .bad{color:#ff9d94}
.checkbtn{font:600 .66rem/1 sans-serif;letter-spacing:.1em;padding:5px 9px;border-radius:6px;cursor:pointer;margin-left:6px;
  border:1px solid #6b5230;background:rgba(230,182,79,.08);color:var(--gold2)}
.eg-root{--eg-bg:#140d07;--eg-panel:#22150a;--eg-line:#4b3419;--eg-ink:#f4ead3;--eg-mut:#a3916c;--eg-accent:#e6b64f;--eg-btn:#3a2410;--eg-input:#0f0904}
.flash.ok{background:#1d3a29;color:#8fe6ae;border:1px solid #2e6b46}
.flash.err{background:#3a1d1d;color:#ff9d94;border:1px solid #6b2e2e}
@keyframes flashfade{0%{opacity:0;transform:translate(-50%,-10px)}8%{opacity:1;transform:translate(-50%,0)}82%{opacity:1}100%{opacity:0}}

.topbar{display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap;padding:14px 2px;border-bottom:1px solid rgba(230,182,79,.16)}
.who{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.token{font:500 .68rem ui-monospace,Menlo,monospace;color:#8f7a55;border:1px solid #4b3419;padding:3px 8px;border-radius:6px;background:rgba(0,0,0,.35);cursor:help}
.pname{font:600 1.2rem Oswald;letter-spacing:.06em}
.iconbtn{background:none;border:1px solid transparent;color:var(--dim);cursor:pointer;font-size:.95rem;border-radius:6px;padding:2px 7px;transition:.15s}
.iconbtn:hover{color:var(--gold2);border-color:#52351b;transform:translateY(-1px)}
#renameForm{display:flex;gap:6px}
#renameForm input{background:#0f0a05;border:1px solid #52351b;color:var(--tx);border-radius:7px;padding:5px 9px;font:600 .95rem Oswald;width:170px}
#renameForm input:focus{outline:none;border-color:var(--gold)}
.hide{display:none!important}
.purse{display:flex;align-items:center;gap:12px}
.chipicon{width:26px;height:26px;border-radius:50%;background:radial-gradient(circle at 35% 30%,rgba(255,255,255,.35),transparent 45%),#b5443c;border:3px dashed rgba(255,255,255,.75);box-shadow:0 3px 6px rgba(0,0,0,.4)}
#credits{font:600 1.75rem Oswald;color:var(--gold2);min-width:90px;text-align:right;display:inline-block}
#credits.pop{animation:pop .5s}
@keyframes pop{40%{transform:scale(1.18);text-shadow:0 0 22px rgba(255,217,122,.8)}}
.stats{font:500 .72rem Oswald;letter-spacing:.14em;color:var(--dim)}
.stats b{color:var(--tx)}
.stats .up{color:#7de0a0}.stats .dn{color:#e07a70}

.sign{text-align:center;margin:20px auto 24px;max-width:680px;padding:14px 30px 16px;position:relative;
  background:linear-gradient(#2b1a0c,#1c1005);border:2px solid #59371c;border-radius:16px;
  box-shadow:0 16px 34px rgba(0,0,0,.45),inset 0 0 30px rgba(0,0,0,.5)}
.bulbs{height:8px;margin:6px 2px;background-image:radial-gradient(circle,var(--gold2) 2.6px,rgba(230,182,79,.15) 3.4px,transparent 4px);
  background-size:22px 8px;background-repeat:repeat-x;animation:blink 1.1s steps(2) infinite;filter:drop-shadow(0 0 4px rgba(255,217,122,.7))}
@keyframes blink{50%{background-position:11px 0}}
.sign h1{font-family:Rye,serif;font-weight:400;font-size:clamp(2rem,5.2vw,3.2rem);color:var(--gold2);letter-spacing:.05em;
  text-shadow:0 2px 0 #7c5518,0 6px 18px rgba(0,0,0,.6),0 0 32px rgba(255,217,122,.25)}
.sign p{font:500 .68rem Oswald;letter-spacing:.34em;color:#c8a86a;margin-top:4px}

.layout{display:grid;grid-template-columns:minmax(0,1fr) 330px;gap:22px;align-items:start}
.rail{display:flex;flex-direction:column;gap:18px}
.stage{display:flex;flex-direction:column;gap:18px}

/* ---- track ---- */
.trackcard{position:relative;border-radius:18px;overflow:hidden;border:12px solid var(--wood);outline:2px solid #59371c;
  box-shadow:0 24px 50px rgba(0,0,0,.5),inset 0 0 0 2px rgba(230,182,79,.22)}
.awning{height:16px;background:repeating-linear-gradient(90deg,#a83a32 0 26px,#e9dcbb 26px 52px);
  box-shadow:inset 0 -4px 6px rgba(0,0,0,.35);position:relative;z-index:3}
.trackstrip{position:relative;padding:6px 0 8px;background:
  repeating-linear-gradient(90deg, rgba(90,60,20,.07) 0 46px, transparent 46px 92px),
  linear-gradient(#e6d5ae,#d5bf8d)}
.trackstrip::before,.trackstrip::after{content:'';position:absolute;left:0;right:0;height:7px;z-index:2;
  background:repeating-linear-gradient(90deg,#6b451f 0 14px,#8a5f2c 14px 28px);box-shadow:0 2px 4px rgba(0,0,0,.3)}
.trackstrip::before{top:0}.trackstrip::after{bottom:0}
.track{position:relative;margin:8px 0}
.lane{position:relative;height:48px;border-bottom:1px dashed rgba(60,36,19,.3)}
.lane:last-child{border-bottom:none}
.lbl{position:absolute;left:52px;top:3px;font:600 .6rem Oswald;letter-spacing:.12em;color:rgba(60,36,19,.65);z-index:1;pointer-events:none}
.startline{position:absolute;left:44px;top:0;bottom:0;width:3px;background:repeating-linear-gradient(#5b3a1c 0 6px,transparent 6px 11px);z-index:1}
.finishline{position:absolute;right:38px;top:0;bottom:0;width:12px;z-index:1;
  background:repeating-conic-gradient(#241d16 0 25%,#f4ead3 0 50%) 0 0/12px 12px;box-shadow:0 0 6px rgba(0,0,0,.25)}
.horse{position:absolute;left:0;top:5px;width:46px;height:38px;will-change:transform;z-index:2;transform:translate(12px,0)}
.steed{position:relative;display:block;font-size:34px;line-height:38px;color:transparent;
  background:linear-gradient(165deg,#8f897d,#332e28 52%,#96907f);-webkit-background-clip:text;background-clip:text;
  filter:drop-shadow(0 3px 2px rgba(0,0,0,.35));animation:bob 1.7s ease-in-out infinite;animation-delay:var(--d,0s)}
@keyframes bob{0%,100%{transform:translateY(0) rotate(0)}50%{transform:translateY(-2px) rotate(-1.4deg)}}
body.racing .steed{animation:none}
.cloth{position:absolute;left:15px;top:15px;width:17px;height:13px;border-radius:3px;background:var(--silk,#777);
  color:#fff;font:700 .58rem Oswald;display:grid;place-items:center;border:1px solid rgba(0,0,0,.35);box-shadow:inset 0 0 0 1px rgba(255,255,255,.35)}
.tracknote{text-align:center;font:600 .66rem Oswald;letter-spacing:.3em;color:rgba(60,36,19,.6);padding:2px 0 6px;background:linear-gradient(#d5bf8d,#cbb27e)}

/* ---- panels ---- */
.panel{background:linear-gradient(#241509,#1a0f06);border:1px solid #52351b;border-radius:14px;padding:16px;
  box-shadow:inset 0 1px 0 rgba(255,255,255,.05),0 12px 26px rgba(0,0,0,.35)}
.panel h3{font:600 .78rem Oswald;letter-spacing:.24em;color:var(--gold);display:flex;align-items:center;gap:9px;margin-bottom:13px}
.panel h3::after{content:'';flex:1;height:1px;background:linear-gradient(90deg,rgba(230,182,79,.5),transparent)}
.racehead{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:12px}
.racehead h3{margin-bottom:0}
.clockline{font:500 .68rem Oswald;letter-spacing:.18em;color:var(--dim)}

/* last race */
.podium{display:flex;gap:10px;margin-bottom:12px}
.pod{flex:1;text-align:center;padding:10px 6px;border-radius:10px;background:rgba(255,255,255,.03);border:1px solid #4b3419}
.pod .md{font-size:1.2rem}
.pod .pn{font:600 .85rem Oswald;letter-spacing:.06em;margin-top:4px;display:flex;align-items:center;justify-content:center;gap:6px}
.pod .silkdot{width:11px;height:11px;border-radius:50%;background:var(--c);border:1px solid rgba(255,255,255,.4);display:inline-block}
.pod.gold{border-color:var(--gold);background:rgba(230,182,79,.1)}
.orderstrip{display:flex;gap:7px;flex-wrap:wrap;margin-bottom:11px}
.ochip{width:30px;height:30px;border-radius:50%;display:grid;place-items:center;font:600 .78rem Oswald;color:#fff;
  background:var(--c);border:2px solid rgba(255,255,255,.35);box-shadow:0 3px 6px rgba(0,0,0,.4);position:relative;cursor:help}
.ochip small{position:absolute;top:-7px;right:-5px;background:#241509;border:1px solid #52351b;border-radius:6px;font-size:.55rem;padding:0 3px;color:var(--dim)}
.poolline{font:500 .8rem Oswald;letter-spacing:.1em;color:var(--dim);margin-bottom:8px}
.poolline b{color:var(--gold2)}
.myoutcome{font:600 1rem Oswald;letter-spacing:.06em;padding:8px 12px;border-radius:9px;margin-top:8px}
.myoutcome.up{background:rgba(143,230,174,.1);color:#8fe6ae}
.myoutcome.dn{background:rgba(224,122,112,.1);color:#e07a70}
.myoutcome.ev{background:rgba(255,255,255,.04);color:var(--dim)}
.replaybtn{font:600 .74rem Oswald;letter-spacing:.2em;color:var(--gold);background:none;border:1px solid #6b451f;border-radius:8px;padding:8px 14px;cursor:pointer;transition:.15s}
.replaybtn:hover{background:#33200c;color:var(--gold2);transform:translateY(-1px)}

/* bet board */
.countdown{font:600 1.7rem Oswald;color:var(--gold2);letter-spacing:.08em;text-shadow:0 0 18px rgba(255,217,122,.3)}
.countdown.hot{color:#ff9d94;animation:urge 1s infinite}
.poolline2{display:flex;gap:14px;flex-wrap:wrap;font:500 .74rem Oswald;letter-spacing:.12em;color:var(--dim);margin-bottom:11px}
.poolline2 b{color:var(--tx)}
.hrow{display:grid;grid-template-columns:30px minmax(90px,1.2fr) 1fr 54px 46px 62px 56px;gap:9px;align-items:center;width:100%;
  background:rgba(255,255,255,.03);border:1px solid #4b3419;border-radius:10px;padding:8px 12px;margin-bottom:7px;
  color:var(--tx);cursor:pointer;transition:.14s;text-align:left;font-family:inherit}
.hrow:hover{background:rgba(255,217,122,.09);transform:translateX(2px)}
.hrow.sel{border-color:var(--gold2);box-shadow:0 0 0 1px var(--gold2),0 0 16px rgba(255,217,122,.25);background:rgba(230,182,79,.1)}
.hrow .silk{width:26px;height:26px;border-radius:50%;background:var(--c);color:#fff;font:600 .78rem Oswald;
  display:grid;place-items:center;border:2px dashed rgba(255,255,255,.6);box-shadow:0 2px 5px rgba(0,0,0,.4)}
.hrow .hname{font:600 .98rem Oswald;letter-spacing:.05em;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.hrow .favtag{font-size:.6rem;color:var(--gold2);letter-spacing:.14em;margin-left:6px}
.pbar{height:9px;border-radius:5px;background:rgba(0,0,0,.4);overflow:hidden;border:1px solid rgba(255,255,255,.07)}
.pbar i{display:block;height:100%;background:linear-gradient(90deg,var(--c),var(--gold));transition:width .4s}
.hp{font:600 .85rem Oswald;color:var(--tx);text-align:right}
.odds{font:600 .95rem Oswald;color:var(--gold2);text-align:right}
.windcell{font:600 .72rem Oswald;color:#cdb98a;text-align:right;letter-spacing:.02em}
.mine{font:500 .72rem Oswald;color:var(--dim);text-align:right;letter-spacing:.06em}
.betctl{display:flex;align-items:center;gap:14px;flex-wrap:wrap;margin-top:12px}
.chiprack{display:flex;gap:8px}
.chiprack button{width:44px;height:44px;border-radius:50%;color:#fff;font:600 .78rem Oswald;cursor:pointer;
  border:3px dashed rgba(255,255,255,.65);background:radial-gradient(circle at 35% 30%,rgba(255,255,255,.35),transparent 42%),var(--chipcol,#777);
  box-shadow:0 4px 9px rgba(0,0,0,.45),inset 0 0 0 4px rgba(0,0,0,.22);transition:.15s}
.chiprack button:hover{transform:translateY(-3px) rotate(-4deg)}
.chiprack button.sel{outline:2px solid var(--gold2);outline-offset:3px;transform:translateY(-4px)}
.chiprack [data-chip="1"]{--chipcol:#cfc6b0;color:#333}
.chiprack [data-chip="5"]{--chipcol:#b5443c}
.chiprack [data-chip="10"]{--chipcol:#3f6fae}
.chiprack [data-chip="25"]{--chipcol:#2e8b57}
.chiprack [data-chip="100"]{--chipcol:#232323}
.btn-bet{font:600 1.05rem Oswald;letter-spacing:.16em;padding:12px 30px;border-radius:10px;cursor:pointer;
  color:#3a2408;background:linear-gradient(var(--gold2),#e0a83c);border:1px solid #8a5f1d;
  box-shadow:0 4px 0 #7c5518,0 10px 18px rgba(0,0,0,.35);transition:.15s}
.btn-bet:hover:not(:disabled){transform:translateY(-2px);box-shadow:0 6px 0 #7c5518,0 0 22px rgba(255,217,122,.35)}
.btn-bet:active:not(:disabled){transform:translateY(2px);box-shadow:0 1px 0 #7c5518}
.btn-bet:disabled{filter:grayscale(.7) brightness(.65);cursor:not-allowed}
.betmsg{font:600 .8rem Oswald;letter-spacing:.08em;color:var(--dim);min-height:1em;width:100%}
.tickets{list-style:none;margin-top:12px;display:flex;flex-direction:column;gap:6px}
.tickets li{display:flex;align-items:center;gap:10px;background:rgba(255,255,255,.03);border:1px solid #4b3419;
  border-radius:9px;padding:6px 11px;font-size:.9rem}
.tickets .silk{width:18px;height:18px;border-radius:50%;background:var(--c);flex:none;border:1px solid rgba(255,255,255,.4)}
.tickets .tn{flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.tickets .tv{font:600 .85rem Oswald;color:var(--gold2)}
.tickets .est{font:500 .72rem Oswald;color:var(--dim)}
.tickets .scr{background:none;border:1px solid #6b451b;color:#e07a70;border-radius:6px;font-size:.7rem;
  padding:3px 8px;cursor:pointer;letter-spacing:.1em;transition:.15s}
.tickets .scr:hover{background:#3a1d1d}

/* ---- wind-up widget ---- */
.windleft{font:600 .8rem Oswald;color:var(--gold2);letter-spacing:.14em}
.windhint{color:var(--dim);font-size:.9rem}
.windrow{display:flex;gap:18px;align-items:center;flex-wrap:wrap}
.wsel{display:flex;gap:7px;flex-wrap:wrap}
.wsel button{width:32px;height:32px;border-radius:50%;background:var(--c);color:#fff;font:600 .8rem Oswald;
  border:2px dashed rgba(255,255,255,.55);cursor:pointer;transition:.14s}
.wsel button:hover{transform:translateY(-2px)}
.wsel button.sel{outline:2px solid var(--gold2);outline-offset:2px;transform:scale(1.1)}
.keybox{width:78px;height:88px;display:grid;place-items:center;flex:none;border-radius:12px;
  background:radial-gradient(circle at 50% 40%, rgba(255,217,122,.13), transparent 70%)}
.wkey{width:54px;height:62px;filter:drop-shadow(0 4px 5px rgba(0,0,0,.5));transform-origin:50% 46%}
.keybox.snap .wkey{animation:unwind .75s ease-out}
@keyframes unwind{0%{transform:rotate(0)}25%{transform:rotate(110deg)}100%{transform:rotate(-760deg)}}
.gaugewrap{flex:1;min-width:180px}
.gauge{position:relative;height:16px;border-radius:9px;background:#0f0a05;border:1px solid #52351b;overflow:hidden}
.gauge i{position:absolute;left:0;top:0;bottom:0;width:0;background:linear-gradient(90deg,#2e8b57,#e6b64f 55%,#d2453b 82%)}
.gauge i.busted{background:#7e2a24}
.gauge i.goodflash{box-shadow:0 0 20px rgba(143,230,174,.95)}
.gauge .dz{position:absolute;left:75%;right:0;top:0;bottom:0;border-left:1px solid rgba(210,69,59,.85);
  background:repeating-linear-gradient(135deg, rgba(210,69,59,.5) 0 6px, rgba(210,69,59,.14) 6px 12px)}
.gauge.hot{animation:gshake .12s linear infinite}
@keyframes gshake{25%{transform:translate(1px,-1px)}75%{transform:translate(-1px,1px)}}
.glabels{display:flex;justify-content:space-between;margin-top:5px;font:600 .62rem Oswald;letter-spacing:.24em;color:var(--dim)}
.glabels b{font-size:.95rem;color:var(--gold2);letter-spacing:.05em}
.btn-wind{font:600 1.05rem Oswald;letter-spacing:.16em;padding:14px 28px;border-radius:10px;cursor:pointer;user-select:none;touch-action:none;
  color:#3a2408;background:linear-gradient(var(--gold2),#e0a83c);border:1px solid #8a5f1d;
  box-shadow:0 4px 0 #7c5518,0 10px 18px rgba(0,0,0,.35);transition:.15s}
.btn-wind:hover:not(:disabled){transform:translateY(-2px)}
.btn-wind.winding{transform:translateY(2px);box-shadow:0 1px 0 #7c5518;animation:urge .9s infinite}
.btn-wind:disabled{filter:grayscale(.7) brightness(.65);cursor:not-allowed}
.windmsg{margin-top:10px;font-size:.82rem;color:var(--dim);min-height:1.2em}

/* ---- rail ---- */
.howlist{list-style:none}
.howlist li{padding:6px 9px;border-radius:7px;font-size:.88rem;display:flex;justify-content:space-between;gap:10px}
.howlist li:nth-child(odd){background:rgba(255,255,255,.028)}
.howlist .pm{font:600 .8rem Oswald;color:var(--gold);white-space:nowrap}

.tabs{display:flex;gap:7px;margin-bottom:11px}
.tab{flex:1;font:600 .72rem Oswald;letter-spacing:.2em;padding:8px 0;border-radius:8px;cursor:pointer;
  background:rgba(255,255,255,.03);border:1px solid #4b3419;color:var(--dim);transition:.15s}
.tab:hover{color:var(--tx)}
.tab.on[data-t="win"]{background:rgba(230,182,79,.15);border-color:var(--gold);color:var(--gold2)}
.tab.on[data-t="lose"]{background:rgba(210,69,59,.14);border-color:#8a3a34;color:#ff9d94}
.rows{list-style:none;display:flex;flex-direction:column;gap:6px}
.rows li{display:grid;grid-template-columns:26px minmax(0,1fr) auto auto;gap:9px;align-items:center;
  padding:6px 9px;border-radius:8px;background:rgba(255,255,255,.03);font-size:.92rem;animation:slideIn .45s backwards}
.rows li:nth-child(1){animation-delay:.03s}.rows li:nth-child(2){animation-delay:.08s}.rows li:nth-child(3){animation-delay:.13s}
.rows li:nth-child(4){animation-delay:.18s}.rows li:nth-child(5){animation-delay:.23s}.rows li:nth-child(6){animation-delay:.28s}
@keyframes slideIn{from{opacity:0;transform:translateX(-10px)}}
.rows li.me{background:rgba(230,182,79,.12);outline:1px solid rgba(230,182,79,.4)}
.rows li.empty{display:block;color:var(--dim);font-style:italic;background:none}
.rk{font:600 .78rem Oswald;text-align:center;border-radius:6px;padding:2px 0;color:#8f7a55}
.r1{color:#241505;background:linear-gradient(var(--gold2),#d99b2b)}
.r2{color:#222;background:linear-gradient(#eee,#9a9a9a)}
.r3{color:#221105;background:linear-gradient(#e0975f,#9c5a2b)}
.nm{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.hg{font-size:.72rem;color:var(--dim)}
.net{font:600 .88rem Oswald}
.net.up{color:#7de0a0}.net.dn{color:#e07a70}

.chatter{list-style:none;display:flex;flex-direction:column;gap:5px;font-size:.86rem}
.chatter li{display:flex;gap:9px;align-items:center;padding:4px 8px;border-left:2px solid #4b3419;animation:slideIn .45s backwards;animation-delay:calc(var(--i)*.06s)}
.chatter .nm{flex:1}
.chatter .hh{color:var(--dim);font-size:.8rem}
.chatter .net{margin-left:auto}

.famount{font:600 2.5rem Oswald;color:var(--gold2);text-shadow:0 0 24px rgba(255,217,122,.3);line-height:1}
.frow{display:flex;align-items:center;justify-content:space-between;gap:12px;margin:10px 0 8px}
.fbtn{font:600 .95rem Oswald;letter-spacing:.18em;padding:11px 26px;border-radius:9px;cursor:pointer;color:#3a2408;
  background:linear-gradient(var(--gold2),#e0a83c);border:1px solid #8a5f1d;box-shadow:0 3px 0 #7c5518;transition:.15s}
.fbtn:hover:not(:disabled){transform:translateY(-2px);box-shadow:0 5px 0 #7c5518,0 0 20px rgba(255,217,122,.4)}
.fbtn:disabled{filter:grayscale(.8) brightness(.6);cursor:not-allowed}
.faucet.ready .fbtn{animation:urge 1.4s infinite}
@keyframes urge{50%{box-shadow:0 3px 0 #7c5518,0 0 30px rgba(255,217,122,.65)}}
.cd{font:600 .85rem Oswald;letter-spacing:.12em;color:#8fe6ae}
.cd.waiting{color:var(--dim)}
.panel small{color:var(--dim);font-size:.75rem;letter-spacing:.06em}

footer{margin-top:34px;text-align:center;font:500 .66rem Oswald;letter-spacing:.28em;color:#7a6a4c}

#confetti{position:fixed;inset:0;pointer-events:none;z-index:70;overflow:hidden}
#confetti i{position:absolute;top:-16px;width:9px;height:15px;border-radius:2px;animation:fall 2.5s ease-in forwards}
@keyframes fall{to{transform:translate(var(--dx),82vh) rotate(760deg);opacity:0}}

@media (max-width:980px){.layout{grid-template-columns:1fr}}
@media (max-width:680px){
  .hrow{grid-template-columns:30px minmax(70px,1fr) 50px 58px;gap:8px}
  .hrow .pbar,.hrow .mine,.hrow .odds{display:none}
  .podium{flex-direction:column}
}
@media (prefers-reduced-motion:reduce){*,*::before,*::after{animation:none!important;transition:none!important}}
</style>
<?= cg_css() ?>
</head>
<body data-csrf="<?= e($csrf) ?>" data-autorun="<?= $autorun ? 1 : 0 ?>" data-order='<?= e($orderJson) ?>'
      data-myout="<?= $last ? ($myLastNet > 0 ? 'win' : ($myLastNet < 0 ? 'lose' : 'none')) : 'none' ?>"
      data-betted="<?= $last && $myLastTickets ? 1 : 0 ?>">
<div class="cg-bar" style="margin:8px 0"><a class="cg-lobby" href="<?= htmlspecialchars(CG_LOBBY) ?>" title="All games">◂ <?= htmlspecialchars(CASINO_NAME) ?></a></div>

<div class="ambient" aria-hidden="true">
  <i class="fs s1">♞</i><i class="fs s2">♦</i><i class="fs s3">♠</i><i class="fs s4">♞</i>
</div>

<?php if ($flash): ?><div class="flash <?= e($flash[0]) ?>" role="status" aria-live="polite"><?= e($flash[1]) ?></div><?php endif; ?>

<div class="wrap">

  <div class="topbar">
    <div class="who">
      <span class="token" title="Your track id. Your balance belongs to a recovery key - open the EVOTE wallet to save it."><?= e($tokenDisplay) ?></span>
      <span class="pname" id="pname"><?= e($user['name']) ?></span>
      <button class="iconbtn" id="editName" title="Change your name" type="button">✎</button>
      <form id="renameForm" class="hide" method="post">
        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
        <input type="hidden" name="action" value="rename">
        <input name="name" maxlength="<?= NAME_MAX ?>" value="<?= e($user['name']) ?>" aria-label="New name">
        <button class="iconbtn" type="submit" title="Save">✔</button>
      </form>
    </div>
    <div class="stats">
      <button type="button" class="modebtn <?= $mode ?>" id="modeBtn" title="Real EVOTE or practice chips - change it in the wallet"><?= $modeLbl ?></button> &nbsp;
      TICKETS <b><?= number_format((int)$myStats['n']) ?></b> &nbsp;·&nbsp;
      NET <b class="<?= $net >= 0 ? 'up' : 'dn' ?>"><?= ($net >= 0 ? '+' : '−') . number_format(abs($net)) ?></b> &nbsp;·&nbsp;
      BEST HIT <b><?= e($bestHit) ?></b>
    </div>
    <div class="purse">
      <span class="chipicon" aria-hidden="true"></span>
      <b id="credits" data-from="<?= $creditsBefore ?>" data-to="<?= $purse ?>"><?= number_format($purse) ?></b>
      <small class="pursew"><?= $mode === 'practice' ? 'practice' : '= ' . e(eg_fmt($purse * EG_CHIP_M)) . ' EVOTE' ?></small>
      <button class="walletbtn" id="walletBtn" title="Deposit, cash out, recovery key" type="button">◈ WALLET</button>
      <button class="iconbtn" id="muteBtn" title="Toggle sound" type="button">🔊</button>
    </div>
  </div>

  <div class="sign">
    <div class="bulbs"></div>
    <h1>THE BRASS DERBY</h1>
    <p>TIN-PLATE HANDICAP · BACK A HORSE · WIND ITS SPRING · POSTS EVERY HOUR</p>
    <div class="bulbs"></div>
  </div>

  <main class="layout">

    <!-- ================= TRACK ================= -->
    <section class="stage">

      <div class="trackcard">
        <div class="awning" aria-hidden="true"></div>
        <div class="trackstrip">
          <div class="track" id="track">
            <div class="startline" aria-hidden="true"></div>
            <div class="finishline" aria-hidden="true"></div>
            <?php foreach (HORSES as $h => $info): ?>
              <div class="lane">
                <span class="lbl">№<?= $h ?> · <?= e(strtoupper($info['name'])) ?></span>
                <div class="horse" data-horse="<?= $h ?>" style="--silk:<?= e($info['color']) ?>">
                  <span class="steed" style="--d:<?= $h * 0.22 ?>s">♞<i class="cloth"><?= $h ?></i></span>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
        <div class="tracknote">WIND THE KEY · HOLD YOUR NERVE · THEY HOP WHEN THEY PLEASE</div>
      </div>

      <?php if ($last): $ord = $order; ?>
      <div class="panel">
        <div class="racehead">
          <h3>LAST RACE №<?= (int)$last['id'] ?> · <?= date('H:i', (int)$last['race_time']) ?></h3>
          <button class="replaybtn" id="replayBtn" type="button">⟲ REPLAY PHOTO</button>
        </div>
        <div class="podium">
          <?php foreach ([0 => '🥇', 1 => '🥈', 2 => '🥉'] as $pi => $medal): if (isset($ord[$pi])): $ph = (int)$ord[$pi]; ?>
            <div class="pod <?= $pi === 0 ? 'gold' : '' ?>">
              <div class="md"><?= $medal ?></div>
              <div class="pn"><span class="silkdot" style="--c:<?= e(hcolor($ph)) ?>"></span><?= e(hname($ph)) ?></div>
            </div>
          <?php endif; endforeach; ?>
        </div>
        <div class="orderstrip">
          <?php foreach ($ord as $rank => $oh): ?>
            <span class="ochip" style="--c:<?= e(hcolor((int)$oh)) ?>"
                  title="<?= $rank + 1 ?>. <?= e(hname((int)$oh)) ?><?= SKILL_MODE ? ' — wound ' . (int)($lastWind[(int)$oh] ?? 0) . ' tension' : '' ?>"><?= $oh ?><small><?= $rank + 1 ?></small></span>
          <?php endforeach; ?>
        </div>
        <p class="poolline">
          POOL <b><?= number_format((int)$last['pool']) ?></b> ·
          WINNER <b><?= e(hname($winnerId)) ?></b><?php if ($perChip > 0): ?> · PAID <b><?= number_format($perChip, 1) ?>×</b><?php else: ?> · <b>NO WINNING TICKETS<?= NO_WINNER === 'refund' && (int)$last['pool'] > 0 ? ' — ALL REFUNDED' : '' ?></b><?php endif; ?> ·
          <?php if (SKILL_MODE): ?>WOUND <b><?= number_format(array_sum($lastWind)) ?></b> · <?php endif; ?>HOUSE SKIMS <?= HOUSE_TAKE ?>%
        </p>
        <p class="fairline">Provably fair: seed <code><?= e($last['seed']) ?></code>
          <button class="checkbtn" id="checkBtn" type="button" data-race="<?= (int)$last['id'] ?>">CHECK THIS RACE</button>
          <span id="checkOut"></span></p>
        <?php if ($myLastTickets): ?>
          <div class="myoutcome <?= $myLastNet > 0 ? 'up' : ($myLastNet < 0 ? 'dn' : 'ev') ?>">
            YOUR TICKETS: <?= ($myLastNet >= 0 ? '+' : '−') . number_format(abs($myLastNet)) ?> CHIPS
          </div>
          <ul class="tickets">
            <?php foreach ($myLastTickets as $t): ?>
              <li>
                <span class="silk" style="--c:<?= e(hcolor((int)$t['horse'])) ?>"></span>
                <span class="tn"><?= e(hname((int)$t['horse'])) ?></span>
                <span class="tv"><?= number_format((int)$t['amount']) ?></span>
                <span class="est">paid <?= number_format((int)$t['payout']) ?></span>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </div>
      <?php endif; ?>

      <div class="panel">
        <div class="racehead">
          <h3>RACE №<?= (int)$next['id'] ?> · POSTS AT <?= date('H:i', (int)$next['race_time']) ?> <small style="color:var(--dim);font-size:.7em"><?= $mode === 'practice' ? '· PRACTICE' : '· REAL EVOTE' ?></small></h3>
          <div class="countdown" id="cd" data-at="<?= (int)$next['race_time'] ?>">—</div>
        </div>
        <div class="poolline2">
          <span>POOL <b id="poolNow"><?= number_format($totalPool) ?></b></span>
          <span>BETTORS <b><?= $bettors ?></b></span>
          <?php if (SKILL_MODE): ?><span>WOUND <b id="woundNow"><?= number_format($windTotalOpen) ?></b></span><?php endif; ?>
          <span>WINNER TAKES <b><?= 100 - HOUSE_TAKE ?>%</b></span>
          <span class="clockline">SALOON CLOCK <b id="salClock"><?= date('H:i:s') ?></b></span>
          <span class="fairline" style="flex-basis:100%;margin-top:2px" title="The secret seed of this race is fixed now; it is published after the race so anyone can check the result">SEED FINGERPRINT (SHA-256) <code><?= e($next['seed_hash']) ?></code></span>
        </div>

        <?php foreach (HORSES as $h => $info):
          $p = $poolByHorse[$h] ?? 0;
          $mineH = 0; foreach ($myTickets as $t) if ((int)$t['horse'] === $h) $mineH += (int)$t['amount'];
          $wh = $windByHorse[$h] ?? ['c' => 0, 't' => 0];
        ?>
          <button type="button" class="hrow" data-horse="<?= $h ?>">
            <span class="silk" style="--c:<?= e($info['color']) ?>"><?= $h ?></span>
            <span class="hname"><?= e($info['name']) ?><?php if ($favorite === $h): ?><span class="favtag">★ FAV</span><?php endif; ?></span>
            <span class="pbar"><i style="width:<?= $totalPool > 0 ? (int)round($p / $totalPool * 100) : 0 ?>%;--c:<?= e($info['color']) ?>"></i></span>
            <span class="hp"><?= number_format($p) ?></span>
            <span class="odds"><?= $oddsEst[$h] !== null ? number_format($oddsEst[$h], 1) . '×' : '—' ?></span>
            <?php if (SKILL_MODE): ?><span class="windcell" data-horse="<?= $h ?>" title="wind-ups: count · total tension">🔑 <?= $wh['c'] ?> · <?= $wh['t'] ?></span><?php endif; ?>
            <span class="mine"><?= $mineH > 0 ? 'you ' . number_format($mineH) : '' ?></span>
          </button>
        <?php endforeach; ?>

        <form method="post" id="betForm" class="betctl">
          <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
          <input type="hidden" name="action" value="bet">
          <input type="hidden" name="horse" id="betHorse" value="1">
          <input type="hidden" name="amount" id="betAmount" value="5">
          <input type="hidden" name="entropy" id="betEntropy" value="">
          <div class="chiprack" role="group" aria-label="Chip values">
            <?php foreach (CHIPS as $cv): ?>
              <button type="button" data-chip="<?= $cv ?>" class="<?= $cv === 5 ? 'sel' : '' ?>"><?= $cv ?></button>
            <?php endforeach; ?>
          </div>
          <button type="submit" class="btn-bet" id="betBtn">BET 5 ON RUSTY BOLT</button>
          <span class="betmsg"><?= SKILL_MODE ? 'back a horse, then take the wind-up key below' : 'pick a horse · pick a chip' ?> · max <?= BET_MAX ?> a ticket, <?= RACE_MAX ?> a race · scratch any time before the post · 1 chip = <?= e(eg_chip_weight()) ?> EVOTE<?php if ($broke): ?> · <b style="color:#ff9d94"><?= $mode === 'practice' ? "you're out of chips — hit the faucet" : 'deposit EVOTE in the wallet' . (EG_PRACTICE ? ' or switch to practice chips' : '') ?></b><?php endif; ?></span>
        </form>

        <?php if ($myTickets): ?>
          <ul class="tickets">
            <?php foreach ($myTickets as $t):
              $est = $oddsEst[(int)$t['horse']] !== null ? (int)round((int)$t['amount'] * $oddsEst[(int)$t['horse']]) : null; ?>
              <li>
                <span class="silk" style="--c:<?= e(hcolor((int)$t['horse'])) ?>"></span>
                <span class="tn"><?= e(hname((int)$t['horse'])) ?></span>
                <span class="tv"><?= number_format((int)$t['amount']) ?></span>
                <span class="est"><?= $est !== null ? '≈ ' . number_format($est) . ' back' : 'odds TBD' ?></span>
                <form method="post" style="display:inline">
                  <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                  <input type="hidden" name="action" value="scratch">
                  <input type="hidden" name="bet_id" value="<?= (int)$t['id'] ?>">
                  <button class="scr" type="submit">SCRATCH ✕</button>
                </form>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </div>

      <?php if (SKILL_MODE): ?>
      <!-- ---- THE WIND-UP ---- -->
      <div class="panel" id="windPanel" data-left="<?= $windsLeft ?>">
        <div class="racehead">
          <h3>THE WIND-UP · RIDE WHAT YOU BACK</h3>
          <span class="windleft" id="windLeft">WINDS LEFT <?= $windsLeft ?>/<?= MAX_WINDS ?></span>
        </div>
        <?php if (!$myTickets): ?>
          <p class="windhint">Back a horse first — only bettors take the key. Tension you crank feeds that horse's pace at the post.</p>
        <?php else: ?>
          <div class="windrow">
            <?php if (count($myBetHorses) > 1): ?>
              <div class="wsel" id="wsel">
                <?php foreach ($myBetHorses as $mh): ?>
                  <button type="button" data-horse="<?= $mh ?>" style="--c:<?= e(hcolor($mh)) ?>" title="wind <?= e(hname($mh)) ?>"><?= $mh ?></button>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
            <div class="keybox" id="keybox">
              <svg class="wkey" id="wkey" viewBox="0 0 64 74" aria-hidden="true">
                <circle cx="32" cy="18" r="11" fill="none" stroke="#d9a94e" stroke-width="7"/>
                <rect x="28" y="27" width="8" height="30" rx="3" fill="#d9a94e"/>
                <rect x="21" y="54" width="22" height="9" rx="3" fill="#b98a2e"/>
              </svg>
            </div>
            <div class="gaugewrap">
              <div class="gauge" id="gauge"><i id="gfill"></i><span class="dz"></span></div>
              <div class="glabels"><span>TENSION</span><b id="gnum">0</b></div>
            </div>
            <button class="btn-wind" id="windBtn" type="button" <?= $windsLeft <= 0 ? 'disabled' : '' ?>>HOLD TO WIND</button>
          </div>
          <p class="windmsg" id="windMsg">hold to crank — the longer you hold, the faster it turns · release before the spring snaps · the snap point is dealt behind the bar, so ride your nerve · snapped springs wind nothing</p>
        <?php endif; ?>
      </div>

      <?php endif; ?>
    </section>

    <!-- ================= RAIL ================= -->
    <aside class="rail">

      <?php if (EG_PRACTICE): ?>
      <div class="panel faucet <?= $wait === 0 ? 'ready' : '' ?>" id="faucet" data-next="<?= $nextTsFaucet ?>">
        <h3>PRACTICE CHIP FAUCET</h3>
        <div class="famount">+<?= EG_PRACTICE_CLAIM ?></div>
        <div class="frow">
          <p class="cd <?= $wait > 0 ? 'waiting' : '' ?>" id="faucetCd">READY — TAKE YOUR CHIPS</p>
          <form method="post">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="claim">
            <button class="fbtn" id="claimBtn" <?= $wait > 0 ? 'disabled' : '' ?>>CLAIM</button>
          </form>
        </div>
        <small>free refill every <?= (int)(EG_PRACTICE_COOLDOWN / 60) ?> minutes · play money, can't be cashed out</small>
      </div>
      <?php endif; ?>

      <div class="panel">
        <h3>HOW THE DERBY RUNS</h3>
        <ul class="howlist">
          <li><span>One race departs every hour, on the hour. Everyone bets the same pool.</span></li>
          <?php if (SKILL_MODE): ?>
          <li><span>Back a horse to earn the wind-up key:</span><span class="pm"><?= MAX_WINDS ?> WINDS</span></li>
          <li><span>Hold to crank, release before it snaps. Tension boosts that horse's pace up to ~+140%.</span></li>
          <li><span>The snap point is dealt server-side and each key works once.</span></li>
          <?php endif; ?>
          <li><span>House skims</span><span class="pm"><?= HOUSE_TAKE ?>%</span></li>
          <li><span>Rest splits pro-rata among winner tickets. Scratch for a refund until the post.</span></li>
          <li><span>Nobody on the winner?</span><span class="pm"><?= NO_WINNER === 'refund' ? 'REFUND' : 'HOUSE' ?></span></li>
          <li><span>Real EVOTE and practice chips race separately.</span></li>
          <li><span>Provably fair: the seed's fingerprint is shown before the race; check any race after.</span></li>
        </ul>
      </div>

      <div class="panel">
        <h3>HALL OF FAME <small style="color:var(--dim);font-size:.7em"><?= $mode === 'practice' ? '· PRACTICE' : '· REAL EVOTE' ?></small></h3>
        <div class="tabs">
          <button class="tab on" data-t="win" type="button">🏆 WINNERS</button>
          <button class="tab" data-t="lose" type="button">💀 LOSERS</button>
        </div>
        <ol class="rows" id="tabWin">
          <?php if (!$winners): ?><li class="empty">no winners yet — back a tin horse</li>
          <?php else: foreach ($winners as $i => $w): ?>
            <li class="<?= $w['id'] == $uid ? 'me' : '' ?>">
              <span class="rk <?= $i < 3 ? 'r' . ($i + 1) : '' ?>"><?= $i + 1 ?></span>
              <span class="nm" title="<?= e($w['name']) ?>"><?= tname($w['name']) ?></span>
              <span class="hg"><?= (int)$w['hands'] ?> tk</span>
              <span class="net up">+<?= number_format((int)$w['net']) ?></span>
            </li>
          <?php endforeach; endif; ?>
        </ol>
        <ol class="rows hide" id="tabLose">
          <?php if (!$losers): ?><li class="empty">nobody's busted yet… give it an hour</li>
          <?php else: foreach ($losers as $i => $w): ?>
            <li class="<?= $w['id'] == $uid ? 'me' : '' ?>">
              <span class="rk <?= $i < 3 ? 'r' . ($i + 1) : '' ?>"><?= $i + 1 ?></span>
              <span class="nm" title="<?= e($w['name']) ?>"><?= tname($w['name']) ?></span>
              <span class="hg"><?= (int)$w['hands'] ?> tk</span>
              <span class="net dn">−<?= number_format(abs((int)$w['net'])) ?></span>
            </li>
          <?php endforeach; endif; ?>
        </ol>
      </div>

      <div class="panel">
        <h3>WIRE — RECENT PAYDAYS <small style="color:var(--dim);font-size:.7em"><?= $mode === 'practice' ? '· PRACTICE' : '· REAL EVOTE' ?></small></h3>
        <ul class="chatter">
          <?php if (!$chatter): ?><li style="color:var(--dim)">no paydays on the wire yet…</li>
          <?php else: foreach ($chatter as $i => $c): ?>
            <li style="--i:<?= $i ?>">
              <span style="width:16px;height:16px;border-radius:50%;flex:none;border:1px solid rgba(255,255,255,.4);background:<?= e(hcolor((int)$c['horse'])) ?>"></span>
              <span class="nm" title="<?= e($c['name']) ?>"><?= tname($c['name']) ?></span>
              <span class="hh"><?= e(hname((int)$c['horse'])) ?></span>
              <span class="net up">+<?= number_format((int)$c['payout']) ?></span>
            </li>
          <?php endforeach; endif; ?>
        </ul>
      </div>

    </aside>
  </main>

  <footer>EVOTE TRACK · <?= EG_PRACTICE ? 'PRACTICE CHIPS ARE PLAY MONEY · ' : '' ?>REAL CHIPS ARE EVOTE (1 CHIP = <?= e(eg_chip_weight()) ?> WEIGHT) · NO LOGIN: SAVE YOUR RECOVERY KEY IN THE WALLET · <a href="?admin" style="color:inherit">ADMIN</a></footer>
</div>

<div id="confetti" aria-hidden="true"></div>

<script>
(function(){
  const $  = s => document.querySelector(s);
  const $$ = s => [...document.querySelectorAll(s)];
  const csrfTok = document.body.dataset.csrf;

  /* ---- sound ---- */
  let AC = null, queued = null, muted = localStorage.getItem('ba_mute') === '1';
  const muteBtn = $('#muteBtn');
  const setIcon = () => muteBtn.textContent = muted ? '🔇' : '🔊';
  setIcon();
  muteBtn.onclick = () => { muted = !muted; localStorage.setItem('ba_mute', muted ? '1' : '0'); setIcon(); };
  const ac = () => { if (!AC) { const C = window.AudioContext || window.webkitAudioContext; if (C) AC = new C(); } return AC; };
  let lastHoof = 0;
  const tone = (f, at, d = .09, type = 'triangle', v = .05) => {
    const c = ac(); if (!c || muted) return;
    const o = c.createOscillator(), g = c.createGain(), t = c.currentTime + at;
    o.type = type; o.frequency.value = f;
    g.gain.setValueAtTime(v, t); g.gain.exponentialRampToValueAtTime(.0001, t + d);
    o.connect(g); g.connect(c.destination); o.start(t); o.stop(t + d + .02);
  };
  const hoof = () => { const n = performance.now(); if (n - lastHoof < 45) return; lastHoof = n; tone(700 + Math.random() * 500, 0, .03, 'square', .018); };
  const SONGS = {
    tick:  () => tone(880, 0, .03, 'square', .02),
    claim: () => { tone(660, 0, .1); tone(880, .12, .15); },
    bell:  () => { tone(1568, 0, .5, 'triangle', .09); tone(1568, .18, .6, 'triangle', .07); },
    snap:  () => { tone(220, 0, .22, 'sawtooth', .07); tone(110, .08, .32, 'sawtooth', .06); },
    ratchet: tn => tone(180 + tn * 4, 0, .025, 'square', .02),
    win:   () => [523, 659, 784, 1047].forEach((f, i) => tone(f, i * .09, .13, 'triangle', .06)),
    bigwin:() => { [523,659,784,1047,1319].forEach((f,i)=>tone(f,i*.09,.14,'triangle',.07));
                   [1047,1319,1568].forEach((f,i)=>tone(f,.5+i*.1,.22,'triangle',.06)); },
    lose:  () => tone(130, 0, .3, 'sawtooth', .03),
  };
  const play = n => {
    if (muted || !SONGS[n]) return;
    const c = ac(); if (!c) return;
    if (c.state === 'suspended') { queued = n; c.resume().catch(()=>{}); } else SONGS[n]();
  };
  document.addEventListener('pointerdown', () => {
    const c = ac(); if (!c) return;
    c.resume().then(() => { if (queued) { SONGS[queued] && SONGS[queued](); queued = null; } }).catch(()=>{});
  });

  /* ---- wake the compositor when the tab is restored ---- */
  const wake = () => {
    document.body.style.opacity = '.999';
    requestAnimationFrame(() => { document.body.style.opacity = ''; });
  };
  document.addEventListener('visibilitychange', () => { if (!document.hidden) wake(); });
  window.addEventListener('pageshow', wake);
  window.addEventListener('focus', wake);

  /* ---- faucet countdown ---- */
  const fau = $('#faucet');
  if (fau) {
    const cd = $('#faucetCd'), btn = $('#claimBtn');
    let next = +fau.dataset.next, iv = null;   // declared before tick() runs (it threw when the faucet was ready on load, which stopped the betting script)
    const fmt = s => Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');
    const tick = () => {
      const s = Math.max(0, next - Math.floor(Date.now() / 1000));
      if (s <= 0) {
        cd.textContent = 'READY — TAKE YOUR CHIPS'; cd.classList.remove('waiting');
        btn.disabled = false; fau.classList.add('ready'); clearInterval(iv);
      } else cd.textContent = 'next refill in ' + fmt(s);
    };
    tick();
    if (!fau.classList.contains('ready')) iv = setInterval(tick, 1000);
  }

  /* ---- credits count-up ---- */
  const cred = $('#credits');
  const from = +cred.dataset.from, to = +cred.dataset.to;
  if (from !== to) {
    cred.classList.add('pop');
    const t0 = performance.now(), D = 700;
    (function step(t){
      const p = Math.min(1, (t - t0) / D);
      cred.textContent = Math.round(from + (to - from) * (1 - Math.pow(1 - p, 3))).toLocaleString();
      if (p < 1) requestAnimationFrame(step);
    })(t0);
  }

  /* ---- race-to-post countdown + saloon clock ---- */
  const cdEl = $('#cd'), atTs = +cdEl.dataset.at;
  const clockEl = $('#salClock');
  let reloaded = false;
  const pad = n => String(n).padStart(2, '0');
  const fmtCd = s => {
    const h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60), sec = s % 60;
    return (h > 0 ? h + ':' : '') + pad(m) + ':' + pad(sec);
  };
  const cdTick = () => {
    const nowS = Math.floor(Date.now() / 1000);
    const s = atTs - nowS;
    if (s <= 0) {
      cdEl.textContent = 'THE FIELD IS AWAY!'; cdEl.classList.add('hot');
      if (!reloaded) { reloaded = true; setTimeout(() => location.reload(), 2200); }
    } else {
      cdEl.textContent = fmtCd(s);
      cdEl.classList.toggle('hot', s <= 30);
    }
    if (clockEl) {
      const d = new Date();
      clockEl.textContent = pad(d.getHours()) + ':' + pad(d.getMinutes()) + ':' + pad(d.getSeconds());
    }
  };
  cdTick();
  setInterval(cdTick, 1000);

  /* ---- betting ---- */
  let selHorse = 1, chip = 5;
  const betBtn = $('#betBtn'), horseInput = $('#betHorse'), amtInput = $('#betAmount');
  const horseNames = <?= json_encode(array_map(fn($h) => $h['name'], HORSES)) ?>;
  const updBetBtn = () => {
    horseInput.value = selHorse;
    amtInput.value = chip;
    betBtn.textContent = 'BET ' + chip + ' ON ' + String(horseNames[selHorse]).toUpperCase();
  };
  $$('.hrow').forEach(r => r.addEventListener('click', () => {
    selHorse = +r.dataset.horse;
    $$('.hrow').forEach(x => x.classList.toggle('sel', x === r));
    play('tick');
    updBetBtn();
  }));
  $$('.hrow')[0].classList.add('sel');
  $$('.chiprack button').forEach(b => b.addEventListener('click', () => {
    chip = +b.dataset.chip;
    $$('.chiprack button').forEach(x => x.classList.toggle('sel', x === b));
    play('tick');
    updBetBtn();
  }));
  updBetBtn();
  // a random value from this browser goes into the race draw (see "provably fair")
  $('#betForm').addEventListener('submit', () => {
    const r = new Uint8Array(16); crypto.getRandomValues(r);
    $('#betEntropy').value = [...r].map(x => x.toString(16).padStart(2, '0')).join('');
  });
  /* ---- mode badge / wallet button open the EVOTE wallet drawer ---- */
  const mb = $('#modeBtn'); if (mb) mb.addEventListener('click', () => window.EGPanel && EGPanel.open());
  const wb = $('#walletBtn'); if (wb) wb.addEventListener('click', () => window.EGPanel && EGPanel.open());
  /* ---- check the last race in this browser: seed -> fingerprint, tickets + winds -> hashes, re-roll the horses ---- */
  const cb = $('#checkBtn');
  if (cb) cb.addEventListener('click', async () => {
    const out = $('#checkOut'); out.textContent = ' checking...';
    try {
      const r = await (await fetch('?race_info=' + cb.dataset.race, { cache: 'no-store' })).json();
      if (!r.ok) throw new Error(r.error || 'not found');
      const d = r.race;
      const seedOk = await EG.sha256hex(d.seed) === d.seed_hash;
      const bh = await EG.sha256hex(d.bets.map(b => b.join(':')).join('\n'));
      const wh = await EG.sha256hex(d.winds.map(w => w.join(':')).join('\n'));
      const hashOk = bh === d.bets_hash && wh === d.winds_hash;
      const rolls = await EG.redraw(d.seed, d.bets_hash + '|' + d.winds_hash, d.id, d.horses.map(() => 1000001));
      const t = {}; d.winds.forEach(w => t[w[1]] = (t[w[1]] || 0) + w[2]);
      const score = {}; d.horses.forEach((h, i) => score[h] = rolls[i] * (550 + Math.min(770, t[h] || 0)));
      const order = d.horses.slice().sort((a, b) => (score[b] - score[a]) || (a - b));
      const ordOk = JSON.stringify(order) === JSON.stringify(d.order);
      out.innerHTML = (seedOk && hashOk && ordOk)
        ? ' <span class="ok">✓ checks out: the seed matches the fingerprint shown before the race, the ' + d.bets.length + ' tickets' + (d.winds.length ? ' and ' + d.winds.length + ' wind-ups' : '') + ' match their hashes, and re-rolling gives the same finish.</span>'
        : ' <span class="bad">✗ does NOT check out (seed ' + (seedOk ? 'ok' : 'WRONG') + ', tickets/winds ' + (hashOk ? 'ok' : 'WRONG') + ', order ' + (ordOk ? 'ok' : 'WRONG') + ')</span>';
    } catch (e) { out.innerHTML = ' <span class="bad">' + String(e.message || e).replace(/</g, '&lt;') + '</span>'; }
  });

  /* ---- the wind-up mini-game ---- */
  const windBtn = $('#windBtn');
  if (windBtn) {
    const key = $('#wkey'), keybox = $('#keybox'), gfill = $('#gfill'), gnum = $('#gnum'),
          gauge = $('#gauge'), msgEl = $('#windMsg'), leftEl = $('#windLeft'),
          woundNow = $('#woundNow');
    const MAXW = <?= MAX_WINDS ?>;
    let windHorse = <?= $myBetHorses ? (int)$myBetHorses[0] : 0 ?>;
    let left = +$('#windPanel').dataset.left;
    let winding = false, awaiting = false, cancelReq = false;
    let token = null, base = 0, accel = 0, t0 = 0, raf = 0, deg = 0, lastS = 0, lastRk = -1;
    const tensionAt = s => base * s + accel * s * s / 2;
    const setMsg = t => msgEl.textContent = t;
    const updLeft = () => leftEl.textContent = 'WINDS LEFT ' + left + '/' + MAXW;

    $$('#wsel button').forEach(b => b.addEventListener('click', () => {
      windHorse = +b.dataset.horse;
      $$('#wsel button').forEach(x => x.classList.toggle('sel', x === b));
      play('tick');
    }));
    const firstSel = $('#wsel button'); if (firstSel) firstSel.classList.add('sel');

    async function getToken() {
      const fd = new FormData();
      fd.set('csrf', csrfTok); fd.set('action', 'wind_token');
      const r = await fetch('', { method: 'POST', body: fd });
      return r.json();
    }
    async function release(tms) {
      const fd = new FormData();
      fd.set('csrf', csrfTok); fd.set('action', 'wind_release');
      fd.set('token', token); fd.set('horse', windHorse); fd.set('t_ms', Math.round(tms));
      const r = await fetch('', { method: 'POST', body: fd });
      return r.json();
    }

    function frame(ts) {
      if (!winding) return;
      const s = (ts - t0) / 1000;
      const tn = Math.min(124, tensionAt(s));
      gfill.style.width = Math.min(100, tn / 120 * 100) + '%';
      gnum.textContent = Math.floor(tn);
      gauge.classList.toggle('hot', tn >= 85);
      const rate = base + accel * s;
      deg += rate * (s - lastS) * 34; lastS = s;
      key.style.transform = 'rotate(' + deg + 'deg)';
      const rk = Math.floor(s * 11);
      if (rk !== lastRk) { lastRk = rk; SONGS.ratchet(tn); }
      raf = requestAnimationFrame(frame);
    }

    async function startWind(e) {
      if (winding || awaiting || left <= 0) return;
      if (e && e.preventDefault) e.preventDefault();
      try { if (e && e.pointerId !== undefined) windBtn.setPointerCapture(e.pointerId); } catch (_) {}
      awaiting = true; cancelReq = false;
      setMsg('fetching the key…');
      let tk;
      try { tk = await getToken(); } catch { awaiting = false; setMsg('the key jammed — try again'); return; }
      awaiting = false;
      if (cancelReq) return;
      if (!tk.ok) { setMsg(tk.msg || 'no winds left'); return; }
      token = tk.token; base = tk.base; accel = tk.accel;
      winding = true; deg = 0; lastS = 0; lastRk = -1;
      keybox.classList.remove('snap');
      gfill.classList.remove('busted');
      windBtn.classList.add('winding');
      windBtn.textContent = 'RELEASE TO LOCK';
      setMsg('cranking… ease off before it snaps');
      t0 = performance.now();
      raf = requestAnimationFrame(frame);
    }

    async function endWind() {
      if (awaiting) { cancelReq = true; return; }
      if (!winding) return;
      winding = false;
      cancelAnimationFrame(raf);
      windBtn.classList.remove('winding');
      windBtn.textContent = 'HOLD TO WIND';
      gauge.classList.remove('hot');
      const tms = performance.now() - t0;
      let res;
      try { res = await release(tms); } catch { setMsg('lost the wire — that wind is spent, sorry'); return; }
      if (!res.ok) { setMsg(res.msg || 'that wind is spent'); return; }
      left = res.left; updLeft();
      const cell = document.querySelector('.windcell[data-horse="' + windHorse + '"]');
      if (cell && res.horseWind) cell.textContent = '🔑 ' + res.horseWind.c + ' · ' + res.horseWind.t;
      if (woundNow && res.horseWind) {
        const cur = parseInt(woundNow.textContent.replace(/[^\d]/g, ''), 10) || 0;
        woundNow.textContent = (cur + res.score).toLocaleString();
      }
      key.style.transform = '';
      if (res.snapped) {
        keybox.classList.add('snap');
        gfill.classList.add('busted');
        play('snap');
        setMsg('SPROING! the spring snapped at ' + res.tension + ' tension — nothing wound · ' + left + ' winds left');
      } else {
        gfill.classList.add('goodflash');
        setTimeout(() => gfill.classList.remove('goodflash'), 700);
        play('claim');
        setMsg('+' + res.score + ' tension fed to ' + horseNames[windHorse] + ' · ' + left + ' winds left');
      }
      if (left <= 0) { windBtn.disabled = true; setMsg(msgEl.textContent + ' — out of winds, see you at the post'); }
    }

    windBtn.addEventListener('pointerdown', startWind);
    windBtn.addEventListener('pointerup', endWind);
    windBtn.addEventListener('pointercancel', endWind);
    windBtn.addEventListener('contextmenu', ev => ev.preventDefault());
    windBtn.addEventListener('keydown', ev => { if ((ev.code === 'Space' || ev.code === 'Enter') && !ev.repeat) { ev.preventDefault(); startWind(null); } });
    windBtn.addEventListener('keyup', ev => { if (ev.code === 'Space' || ev.code === 'Enter') { ev.preventDefault(); endWind(); } });
    updLeft();
  }

  /* ---- the race animation (cosmetic — the server already decided the order) ---- */
  const ORDER = JSON.parse(document.body.dataset.order || '[]');
  const horses = {};
  $$('.horse').forEach(h => horses[h.dataset.horse] = h);
  let racing = false;

  function resetHorses() {
    Object.values(horses).forEach(h => { h.style.transform = 'translate(12px,0)'; });
  }

  function runRace(order, onDone) {
    if (racing || !order.length) return;
    racing = true;
    document.body.classList.add('racing');
    resetHorses();

    const track = $('#track');
    const start = 12;
    const len = track.clientWidth - start - 46 - 38;
    const times = {};
    let t = 3600 + Math.random() * 600;
    order.forEach(hid => { times[hid] = t; t += 300 + Math.random() * 680; });

    const state = {};
    order.forEach(hid => { state[hid] = { x: start, px: -1, wob: 1, seed: Math.random() * 6.28, done: false }; });

    let t0 = null, finished = 0, total = order.length;
    function frame(ts) {
      if (!t0) t0 = ts;
      const el = ts - t0;
      let allDone = true;
      order.forEach(hid => {
        const h = horses[hid], s = state[hid];
        if (s.done) return;
        const dur = times[hid];
        if (el >= dur) {
          s.x = start + len; s.done = true; finished++;
          if (finished === 1) play('bell');
        } else {
          allDone = false;
          const p = el / dur;
          const surge = Math.sin(p * Math.PI * 3 + s.seed) * 7 * (1 - p);
          s.x = start + len * p + surge;
        }
        const qx = Math.round(s.x / 7) * 7;
        if (qx !== s.px) {
          s.px = qx; s.wob *= -1;
          if (!s.done) hoof();
        }
        const wobY = s.done ? 0 : s.wob * 2;
        const rot  = s.done ? 0 : s.wob * 2.2;
        h.style.transform = 'translate(' + qx + 'px,' + wobY + 'px) rotate(' + rot + 'deg)';
      });
      if (!allDone) requestAnimationFrame(frame);
      else setTimeout(() => { racing = false; document.body.classList.remove('racing'); if (onDone) onDone(); }, 500);
    }
    requestAnimationFrame(frame);
  }

  const afterRace = () => {
    const out = document.body.dataset.myout;
    const betted = document.body.dataset.betted === '1';
    if (betted) play(out === 'win' ? 'bigwin' : (out === 'lose' ? 'lose' : 'tick'));
    if (out === 'win') {
      const box = $('#confetti'), cols = ['#ffd97a', '#e6b64f', '#d2453b', '#f4ead3', '#2e8b57'];
      for (let i = 0; i < 36; i++) {
        const p = document.createElement('i');
        p.style.left = Math.random() * 100 + '%';
        p.style.background = cols[i % cols.length];
        p.style.setProperty('--dx', (Math.random() * 180 - 90) + 'px');
        p.style.animationDelay = (Math.random() * .5) + 's';
        box.appendChild(p); setTimeout(() => p.remove(), 3200);
      }
    }
  };

  const replayBtn = $('#replayBtn');
  if (replayBtn) replayBtn.addEventListener('click', () => runRace(ORDER, null));

  if (document.body.dataset.autorun === '1') {
    setTimeout(() => runRace(ORDER, afterRace), 700);
  } else {
    resetHorses();
  }
})();
</script>
<?= eg_panel('EVOTE WALLET', false, false) ?>
</body>
</html>
<?php $GLOBALS['__ba_done'] = true;