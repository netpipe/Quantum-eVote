<?php
declare(strict_types=1);
/* ============================================================
   THE BRASS DERBY — single-file hourly tin-plate horse racing
   Skill wind-up · parimutuel pool · faucet · anonymous tokens
   ============================================================ */
session_start();

/* ---------------- config knobs ---------------- */
const DB_FILE         = __DIR__ . '/brass-derby.sqlite';
const START_CREDITS   = 100;
const FAUCET_AMOUNT   = 250;
const FAUCET_COOLDOWN = 600;
const BET_MAX         = 500;
const RACE_MAX        = 1000;
const HOUSE_TAKE      = 15;
const AUTORUN_WINDOW  = 150;
const NAME_MAX        = 18;
const BOARD_TRIM      = 13;
const CHIPS           = [1, 5, 10, 25, 100];
const MAX_WINDS       = 3;     // winds per customer per race
const HORSES = [
    1 => ['name' => 'Rusty Bolt',      'color' => '#b5443c'],
    2 => ['name' => 'Tin Lizzie',      'color' => '#3f6fae'],
    3 => ['name' => 'Sprocket',        'color' => '#2e8b57'],
    4 => ['name' => 'Penny Fare',      'color' => '#c98a2d'],
    5 => ['name' => 'Wind-Up Whiskey', 'color' => '#7a4b9c'],
    6 => ['name' => 'Iron Clover',     'color' => '#4b4b4b'],
];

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

function shuffle_fair(array $a): array {
    for ($i = count($a) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$a[$i], $a[$j]] = [$a[$j], $a[$i]];
    }
    return $a;
}
function load_user(PDO $pdo, string $token): ?array {
    $st = $pdo->prepare('SELECT * FROM users WHERE token = ?');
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
        $st = $pdo->prepare('SELECT 1 FROM users WHERE name = ?');
        $st->execute([$n]);
        if (!$st->fetch()) return $n;
    }
    return 'Stranger ' . random_int(100, 999);
}
function ensure_race(PDO $pdo, int $raceTime): void {
    $pdo->prepare('INSERT OR IGNORE INTO races (race_time, status) VALUES (?, \'open\')')->execute([$raceTime]);
}
function wind_secret(PDO $pdo): string {
    $st = $pdo->prepare("SELECT val FROM meta WHERE k = 'wind_secret'");
    $st->execute();
    $s = $st->fetchColumn();
    if (!$s) {
        $s = bin2hex(random_bytes(32));
        $pdo->prepare("INSERT INTO meta (k, val) VALUES ('wind_secret', ?)")->execute([$s]);
    }
    return $s;
}

/* Resolve an overdue race atomically — wind-up tension weights the rolls. */
function resolve_race(PDO $pdo, array $race): void {
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        $st = $pdo->prepare("UPDATE races SET status = 'resolving' WHERE id = ? AND status = 'open'");
        $st->execute([$race['id']]);
        if (!$st->rowCount()) { $pdo->exec('ROLLBACK'); return; }

        /* pace = random roll × wind-up boost */
        $stWt = $pdo->prepare('SELECT horse, COALESCE(SUM(tension),0) t FROM winds WHERE race_id = ? GROUP BY horse');
        $stWt->execute([$race['id']]);
        $windT = [];
        foreach ($stWt as $row) $windT[(int)$row['horse']] = (int)$row['t'];
        $scores = [];
        foreach (HORSES as $h => $_) {
            $mult = min(2.4, 1 + ($windT[$h] ?? 0) / 550);
            $scores[$h] = random_int(0, 1000000) / 1000000 * $mult;
        }
        arsort($scores);
        $order  = array_map('intval', array_keys($scores));
        $winner = $order[0];

        $bs = $pdo->prepare('SELECT id, user_id, horse, amount FROM bets WHERE race_id = ?');
        $bs->execute([$race['id']]);
        $bets = $bs->fetchAll(PDO::FETCH_ASSOC);

        $pool = 0; $winnerStake = 0; $bettorIds = [];
        foreach ($bets as $b) {
            $pool += (int)$b['amount'];
            $bettorIds[(int)$b['user_id']] = true;
            if ((int)$b['horse'] === $winner) $winnerStake += (int)$b['amount'];
        }
        $net = intdiv($pool * (100 - HOUSE_TAKE), 100);

        $updBet = $pdo->prepare('UPDATE bets SET payout = ? WHERE id = ?');
        $updUsr = $pdo->prepare('UPDATE users SET credits = credits + ?, returned = returned + ?, best_win = MAX(best_win, ?), best_mult = CASE WHEN ? > best_mult THEN ? ELSE best_mult END, best_hand = CASE WHEN ? > best_mult THEN ? ELSE best_hand END WHERE id = ?');
        foreach ($bets as $b) {
            $payout = ($winnerStake > 0 && (int)$b['horse'] === $winner)
                    ? intdiv((int)$b['amount'] * $net, $winnerStake) : 0;
            $updBet->execute([$payout, $b['id']]);
            if ($payout > 0) {
                $oddsX10 = intdiv($payout * 10, max(1, (int)$b['amount']));
                $label = hname($winner) . ' ×' . number_format($payout / max(1, (int)$b['amount']), 1);
                $updUsr->execute([$payout, $payout, $payout, $oddsX10, $oddsX10, $oddsX10, $label, $b['user_id']]);
            }
        }

        $pdo->prepare("UPDATE races SET status = 'finished', winner = ?, finish_order = ?, pool = ?, net_pool = ?, winner_stake = ?, bettors = ?, finished_at = ? WHERE id = ?")
            ->execute([$winner, json_encode($order), $pool, $net, $winnerStake, count($bettorIds), time(), $race['id']]);
        $pdo->exec('COMMIT');
    } catch (Throwable $ex) {
        $pdo->exec('ROLLBACK');
        throw $ex;
    }
}

/* ---------------- main logic (guarded) ---------------- */
try {
    $pdo = new PDO('sqlite:' . DB_FILE);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    try { $pdo->exec('PRAGMA journal_mode = WAL'); } catch (Throwable $ignored) {}
    try { $pdo->exec('PRAGMA busy_timeout = 5000');  } catch (Throwable $ignored) {}

    $pdo->exec("CREATE TABLE IF NOT EXISTS users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        token TEXT UNIQUE NOT NULL,
        name TEXT NOT NULL,
        credits INTEGER NOT NULL DEFAULT 0,
        last_claim INTEGER NOT NULL DEFAULT 0,
        hands INTEGER NOT NULL DEFAULT 0,
        wagered INTEGER NOT NULL DEFAULT 0,
        returned INTEGER NOT NULL DEFAULT 0,
        best_win INTEGER NOT NULL DEFAULT 0,
        best_mult INTEGER NOT NULL DEFAULT 0,
        best_hand TEXT NOT NULL DEFAULT '—',
        created_at INTEGER NOT NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS races (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        race_time INTEGER UNIQUE NOT NULL,
        status TEXT NOT NULL DEFAULT 'open',
        winner INTEGER,
        finish_order TEXT,
        pool INTEGER NOT NULL DEFAULT 0,
        net_pool INTEGER NOT NULL DEFAULT 0,
        winner_stake INTEGER NOT NULL DEFAULT 0,
        bettors INTEGER NOT NULL DEFAULT 0,
        finished_at INTEGER
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS bets (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        race_id INTEGER NOT NULL,
        user_id INTEGER NOT NULL,
        horse INTEGER NOT NULL,
        amount INTEGER NOT NULL,
        payout INTEGER,
        created_at INTEGER NOT NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS winds (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        race_id INTEGER NOT NULL,
        user_id INTEGER NOT NULL,
        horse INTEGER NOT NULL,
        tension INTEGER NOT NULL,
        created_at INTEGER NOT NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, val TEXT NOT NULL)");

    /* ---- browser token / identity ---- */
    $token = $_COOKIE['ba_tok'] ?? null;
    if (!$token || !preg_match('/^[0-9A-F]{8}$/', $token)) {
        $token = strtoupper(bin2hex(random_bytes(4)));
        setcookie('ba_tok', $token, [
            'expires' => time() + 86400 * 365 * 5, 'path' => '/',
            'samesite' => 'Lax', 'httponly' => true,
            'secure' => !empty($_SERVER['HTTPS']),
        ]);
    }
    $user = load_user($pdo, $token);
    $isNew = false;
    if (!$user) {
        $pdo->prepare('INSERT INTO users (token,name,credits,created_at) VALUES (?,?,?,?)')
            ->execute([$token, random_name($pdo), START_CREDITS, time()]);
        $user  = load_user($pdo, $token);
        $isNew = true;
    }
    $uid = (int)$user['id'];
    $tokenDisplay = sprintf('BD-%s-%s', substr($token, 0, 4), substr($token, 4));

    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    $csrf = $_SESSION['csrf'];

    /* ---- race schedule ---- */
    $now       = time();
    $hourStart = strtotime(date('Y-m-d H:00:00'));
    $nextTime  = $hourStart + 3600;
    ensure_race($pdo, $nextTime);

    $over = $pdo->query("SELECT * FROM races WHERE race_time <= $now AND status = 'open' ORDER BY race_time")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($over as $r) resolve_race($pdo, $r);

    $stNext = $pdo->prepare('SELECT * FROM races WHERE race_time = ?');
    $stNext->execute([$nextTime]);
    $next = $stNext->fetch(PDO::FETCH_ASSOC);

    $last = $pdo->query("SELECT * FROM races WHERE status = 'finished' ORDER BY race_time DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;

    /* ---- actions ---- */
    $flash = null;
    $sound = '';
    $creditsBefore = (int)$user['credits'];

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
            $flash = ['err', 'Session expired — refresh and try again.'];
        } else {
            switch ($_POST['action'] ?? '') {

                /* ---- AJAX: issue a signed wind-up challenge ---- */
                case 'wind_token': {
                    header('Content-Type: application/json');
                    $out = ['ok' => 0, 'msg' => 'the key jammed'];
                    do {
                        if (time() >= (int)$next['race_time']) { $out['msg'] = 'the post has come and gone'; break; }
                        $stB = $pdo->prepare('SELECT 1 FROM bets WHERE race_id = ? AND user_id = ? LIMIT 1');
                        $stB->execute([$next['id'], $uid]);
                        if (!$stB->fetch()) { $out['msg'] = 'back a horse first — only bettors take the key'; break; }
                        $stC = $pdo->prepare('SELECT COUNT(*) FROM winds WHERE race_id = ? AND user_id = ?');
                        $stC->execute([$next['id'], $uid]);
                        if ((int)$stC->fetchColumn() >= MAX_WINDS) { $out['msg'] = 'out of winds this race'; break; }
                        $nonce = strtoupper(bin2hex(random_bytes(8)));
                        $base  = random_int(18, 26);
                        $accel = random_int(9, 20);
                        $exp   = time() + 30;
                        $p = implode('|', [$uid, $next['id'], $base, $accel, $nonce, $exp]);
                        $out = ['ok' => 1, 'token' => $p . '.' . hash_hmac('sha256', $p, wind_secret($pdo)),
                                'base' => $base, 'accel' => $accel];
                    } while (false);
                    echo json_encode($out);
                    exit;
                }

                /* ---- AJAX: replay the hold-time against the hidden snap point ---- */
                case 'wind_release': {
                    header('Content-Type: application/json');
                    $out = ['ok' => 0, 'msg' => 'the key slipped'];
                    do {
                        $tok = (string)($_POST['token'] ?? '');
                        $hid = (int)($_POST['horse'] ?? 0);
                        $tms = (int)($_POST['t_ms'] ?? 0);
                        $dot = strrpos($tok, '.');
                        if ($dot === false) { $out['msg'] = 'bad token'; break; }
                        $p = substr($tok, 0, $dot); $sig = substr($tok, $dot + 1);
                        if (!hash_equals(hash_hmac('sha256', $p, wind_secret($pdo)), $sig)) { $out['msg'] = 'bad token'; break; }
                        $f = explode('|', $p);
                        if (count($f) !== 6) { $out['msg'] = 'bad token'; break; }
                        [$tUid, $tRace, $base, $accel, $nonce, $exp] = array_map('intval', $f);
                        if ($tUid !== $uid || $tRace !== (int)$next['id']) { $out['msg'] = 'not your key'; break; }
                        if (time() > $exp) { $out['msg'] = 'too slow — take a fresh wind'; break; }
                        if (!isset(HORSES[$hid])) { $out['msg'] = 'no such horse'; break; }
                        if (time() >= (int)$next['race_time']) { $out['msg'] = 'the field is away'; break; }
                        $stB = $pdo->prepare('SELECT 1 FROM bets WHERE race_id = ? AND user_id = ? AND horse = ? LIMIT 1');
                        $stB->execute([$next['id'], $uid, $hid]);
                        if (!$stB->fetch()) { $out['msg'] = 'you can only wind a horse you backed'; break; }

                        /* snap point derived server-side from the nonce — never transmitted */
                        $snap = 78 + (hexdec(substr(sha1($nonce . wind_secret($pdo)), 0, 6)) % 35);
                        $ts  = min(8, max(0, $tms / 1000));
                        $tension = $base * $ts + $accel * $ts * $ts / 2;
                        $snapped = $tension >= $snap;
                        $score   = $snapped ? 0 : min(119, (int)floor($tension));

                        $pdo->exec('BEGIN IMMEDIATE');
                        try {
                            $stC = $pdo->prepare('SELECT COUNT(*) FROM winds WHERE race_id = ? AND user_id = ?');
                            $stC->execute([$next['id'], $uid]);
                            $cnt = (int)$stC->fetchColumn();
                            if ($cnt >= MAX_WINDS) {
                                $pdo->exec('ROLLBACK');
                                $out['msg'] = 'out of winds this race';
                                break;
                            }
                            $pdo->prepare('INSERT INTO winds (race_id, user_id, horse, tension, created_at) VALUES (?,?,?,?,?)')
                                ->execute([$next['id'], $uid, $hid, $score, time()]);
                            $pdo->exec('COMMIT');
                        } catch (Throwable $ex) {
                            $pdo->exec('ROLLBACK');
                            throw $ex;
                        }

                        $stW = $pdo->prepare('SELECT COUNT(*) c, COALESCE(SUM(tension),0) t FROM winds WHERE race_id = ? AND horse = ?');
                        $stW->execute([$next['id'], $hid]);
                        $hw = $stW->fetch(PDO::FETCH_ASSOC);

                        $out = ['ok' => 1, 'snapped' => $snapped, 'score' => $score,
                                'tension' => (int)round($tension), 'left' => MAX_WINDS - ($cnt + 1),
                                'horseWind' => ['c' => (int)$hw['c'], 't' => (int)$hw['t']]];
                    } while (false);
                    echo json_encode($out);
                    exit;
                }

                case 'claim': {
                    $nowC = time();
                    $stC  = $pdo->prepare('UPDATE users SET credits = credits + ?, last_claim = ? WHERE id = ? AND last_claim <= ?');
                    $stC->execute([FAUCET_AMOUNT, $nowC, $uid, $nowC - FAUCET_COOLDOWN]);
                    if ($stC->rowCount()) {
                        $flavor = ['Fresh chips, hot off the press.', 'The barkeep slides you a stack.', 'Found under a grandstand seat.', 'House money — spend it loud.'];
                        $flash = ['ok', '+' . FAUCET_AMOUNT . ' chips claimed. ' . $flavor[array_rand($flavor)]];
                        $sound = 'claim';
                    } else {
                        $flash = ['err', 'Faucet is still dripping — come back shortly.'];
                    }
                    $user = load_user($pdo, $token);
                    break;
                }

                case 'rename': {
                    $raw   = trim((string)($_POST['name'] ?? ''));
                    $clean = preg_replace('/[\x00-\x1f<>"\'\\\\]/u', '', $raw);
                    if (!is_string($clean)) $clean = preg_replace('/[^\pL\pN _\-]/u', '', $raw) ?? '';
                    $clean = function_exists('mb_substr') ? mb_substr($clean, 0, NAME_MAX) : substr($clean, 0, NAME_MAX);
                    if (strlen(trim($clean)) >= 2) {
                        $pdo->prepare('UPDATE users SET name = ? WHERE id = ?')->execute([$clean, $uid]);
                        $flash = ['ok', 'Name stitched onto your silks.'];
                        $user  = load_user($pdo, $token);
                    } else {
                        $flash = ['err', 'Name needs at least 2 characters.'];
                    }
                    break;
                }

                case 'bet': {
                    $hid = (int)($_POST['horse'] ?? 0);
                    $amt = (int)($_POST['amount'] ?? 0);
                    if (!isset(HORSES[$hid])) { $flash = ['err', 'No such horse on this card.']; break; }
                    if ($amt < 1 || $amt > BET_MAX) { $flash = ['err', 'A ticket runs 1–' . BET_MAX . ' chips.']; break; }
                    if (time() >= (int)$next['race_time']) { $flash = ['err', 'The gate just closed — bet the next race.']; break; }

                    $stSum = $pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM bets WHERE race_id = ? AND user_id = ?');
                    $stSum->execute([$next['id'], $uid]);
                    $already = (int)$stSum->fetchColumn();
                    if ($already + $amt > RACE_MAX) { $flash = ['err', 'Race limit is ' . RACE_MAX . ' chips a customer.']; break; }

                    $stC = $pdo->prepare('UPDATE users SET credits = credits - ?, wagered = wagered + ?, hands = hands + 1 WHERE id = ? AND credits >= ?');
                    $stC->execute([$amt, $amt, $uid, $amt]);
                    if (!$stC->rowCount()) { $flash = ['err', 'Not enough chips — the faucet is right there, partner.']; break; }

                    $pdo->prepare('INSERT INTO bets (race_id, user_id, horse, amount, created_at) VALUES (?,?,?,?,?)')
                        ->execute([$next['id'], $uid, $hid, $amt, time()]);
                    $flash = ['ok', $amt . ' chips on ' . hname($hid) . '. Now take the key and wind.'];
                    $sound = 'tick';
                    $user  = load_user($pdo, $token);
                    break;
                }

                case 'scratch': {
                    $bid = (int)($_POST['bet_id'] ?? 0);
                    $stB = $pdo->prepare('SELECT b.*, r.race_time FROM bets b JOIN races r ON r.id = b.race_id WHERE b.id = ? AND b.user_id = ?');
                    $stB->execute([$bid, $uid]);
                    $bet = $stB->fetch(PDO::FETCH_ASSOC);
                    if (!$bet) { $flash = ['err', 'No such ticket.']; break; }
                    if (time() >= (int)$bet['race_time']) { $flash = ['err', 'Too late — the horses are already walking.']; break; }
                    $pdo->prepare('DELETE FROM bets WHERE id = ?')->execute([$bid]);
                    $pdo->prepare('UPDATE users SET credits = credits + ?, wagered = wagered - ?, hands = MAX(0, hands - 1) WHERE id = ?')
                        ->execute([$bet['amount'], $bet['amount'], $uid]);
                    $flash = ['ok', 'Ticket scratched — ' . $bet['amount'] . ' chips back.'];
                    $user = load_user($pdo, $token);
                    break;
                }
            }
        }
    }
    if ($isNew) $flash = ['ok', "Welcome in, {$user['name']} — " . START_CREDITS . ' chips on the house.'];

    /* ---- pools & odds for the open race ---- */
    $stP = $pdo->prepare('SELECT horse, COALESCE(SUM(amount),0) AS p FROM bets WHERE race_id = ? GROUP BY horse');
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
    $stBettors = $pdo->prepare('SELECT COUNT(DISTINCT user_id) FROM bets WHERE race_id = ?');
    $stBettors->execute([$next['id']]);
    $bettors = (int)$stBettors->fetchColumn();

    /* ---- wind-ups for the open race ---- */
    $stWO = $pdo->prepare('SELECT horse, COUNT(*) c, COALESCE(SUM(tension),0) t FROM winds WHERE race_id = ? GROUP BY horse');
    $stWO->execute([$next['id']]);
    $windByHorse = []; $windTotalOpen = 0;
    foreach ($stWO as $row) {
        $windByHorse[(int)$row['horse']] = ['c' => (int)$row['c'], 't' => (int)$row['t']];
        $windTotalOpen += (int)$row['t'];
    }
    $stMW = $pdo->prepare('SELECT COUNT(*) FROM winds WHERE race_id = ? AND user_id = ?');
    $stMW->execute([$next['id'], $uid]);
    $windsLeft = max(0, MAX_WINDS - (int)$stMW->fetchColumn());

    /* my tickets */
    $stMy = $pdo->prepare('SELECT * FROM bets WHERE race_id = ? AND user_id = ? ORDER BY id');
    $stMy->execute([$next['id'], $uid]);
    $myTickets = $stMy->fetchAll(PDO::FETCH_ASSOC);
    $myBetHorses = array_values(array_unique(array_map('intval', array_column($myTickets, 'horse'))));

    $myLastTickets = []; $myLastNet = 0;
    if ($last) {
        $stML = $pdo->prepare('SELECT * FROM bets WHERE race_id = ? AND user_id = ? ORDER BY id');
        $stML->execute([$last['id'], $uid]);
        $myLastTickets = $stML->fetchAll(PDO::FETCH_ASSOC);
        foreach ($myLastTickets as $t) $myLastNet += (int)$t['payout'] - (int)$t['amount'];
    }

    /* ---- view state ---- */
    $net   = (int)$user['returned'] - (int)$user['wagered'];
    $broke = (int)$user['credits'] < 1;
    $wait  = max(0, (int)$user['last_claim'] + FAUCET_COOLDOWN - time());
    $nextTsFaucet = (int)$user['last_claim'] + FAUCET_COOLDOWN;

    $order = $last ? json_decode($last['finish_order'], true) : [];
    $winnerId  = $last ? (int)$last['winner'] : 0;
    $autorun   = $last && (time() - (int)$last['finished_at']) < AUTORUN_WINDOW;
    $orderJson = json_encode($order);
    $perChip   = ($last && (int)$last['winner_stake'] > 0) ? (int)$last['net_pool'] / (int)$last['winner_stake'] : 0;

    $lastWind = [];
    if ($last) {
        $stLW = $pdo->prepare('SELECT horse, COALESCE(SUM(tension),0) t FROM winds WHERE race_id = ? GROUP BY horse');
        $stLW->execute([$last['id']]);
        foreach ($stLW as $row) $lastWind[(int)$row['horse']] = (int)$row['t'];
    }

    if ($autorun && $myLastNet > 0 && $flash === null) {
        $flash = ['ok', 'Your ticket on ' . hname($winnerId) . ' paid +' . number_format($myLastNet) . ' chips!'];
    }

    $winners = $pdo->query("SELECT id,name,hands,(returned-wagered) AS net FROM users WHERE hands>0 AND (returned-wagered)>0 ORDER BY net DESC, best_mult DESC LIMIT 6")->fetchAll(PDO::FETCH_ASSOC);
    $losers  = $pdo->query("SELECT id,name,hands,(returned-wagered) AS net FROM users WHERE hands>0 AND (returned-wagered)<0 ORDER BY net ASC LIMIT 6")->fetchAll(PDO::FETCH_ASSOC);
    $chatter = $pdo->query("SELECT b.payout, b.horse, u.name FROM bets b JOIN users u ON u.id = b.user_id WHERE b.payout > 0 ORDER BY b.id DESC LIMIT 8")->fetchAll(PDO::FETCH_ASSOC);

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
  font:600 .95rem Oswald;letter-spacing:.08em;animation:flashfade 4.4s forwards;box-shadow:0 12px 30px rgba(0,0,0,.5)}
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
</head>
<body data-csrf="<?= e($csrf) ?>" data-autorun="<?= $autorun ? 1 : 0 ?>" data-order='<?= e($orderJson) ?>'
      data-myout="<?= $last ? ($myLastNet > 0 ? 'win' : ($myLastNet < 0 ? 'lose' : 'none')) : 'none' ?>"
      data-betted="<?= $last && $myLastTickets ? 1 : 0 ?>">

<div class="ambient" aria-hidden="true">
  <i class="fs s1">♞</i><i class="fs s2">♦</i><i class="fs s3">♠</i><i class="fs s4">♞</i>
</div>

<?php if ($flash): ?><div class="flash <?= e($flash[0]) ?>" role="status" aria-live="polite"><?= e($flash[1]) ?></div><?php endif; ?>

<div class="wrap">

  <div class="topbar">
    <div class="who">
      <span class="token" title="Your anonymous browser identity — clear cookies and you're a stranger again."><?= e($tokenDisplay) ?></span>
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
      TICKETS <b><?= number_format((int)$user['hands']) ?></b> &nbsp;·&nbsp;
      NET <b class="<?= $net >= 0 ? 'up' : 'dn' ?>"><?= ($net >= 0 ? '+' : '−') . number_format(abs($net)) ?></b> &nbsp;·&nbsp;
      BEST HIT <b><?= e($user['best_hand']) ?></b>
    </div>
    <div class="purse">
      <span class="chipicon" aria-hidden="true"></span>
      <b id="credits" data-from="<?= $creditsBefore ?>" data-to="<?= (int)$user['credits'] ?>"><?= number_format((int)$user['credits']) ?></b>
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
                  title="<?= $rank + 1 ?>. <?= e(hname((int)$oh)) ?> — wound <?= (int)($lastWind[(int)$oh] ?? 0) ?> tension"><?= $oh ?><small><?= $rank + 1 ?></small></span>
          <?php endforeach; ?>
        </div>
        <p class="poolline">
          POOL <b><?= number_format((int)$last['pool']) ?></b> ·
          WINNER <b><?= e(hname($winnerId)) ?></b><?php if ($perChip > 0): ?> · PAID <b><?= number_format($perChip, 1) ?>×</b><?php else: ?> · <b>NO WINNING TICKETS</b><?php endif; ?> ·
          WOUND <b><?= number_format(array_sum($lastWind)) ?></b> · HOUSE SKIMS <?= HOUSE_TAKE ?>%
        </p>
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
          <h3>RACE №<?= (int)$next['id'] ?> · POSTS AT <?= date('H:i', (int)$next['race_time']) ?></h3>
          <div class="countdown" id="cd" data-at="<?= (int)$next['race_time'] ?>">—</div>
        </div>
        <div class="poolline2">
          <span>POOL <b id="poolNow"><?= number_format($totalPool) ?></b></span>
          <span>BETTORS <b><?= $bettors ?></b></span>
          <span>WOUND <b id="woundNow"><?= number_format($windTotalOpen) ?></b></span>
          <span>WINNER TAKES <b><?= 100 - HOUSE_TAKE ?>%</b></span>
          <span class="clockline">SALOON CLOCK <b id="salClock"><?= date('H:i:s') ?></b></span>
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
            <span class="windcell" data-horse="<?= $h ?>" title="wind-ups: count · total tension">🔑 <?= $wh['c'] ?> · <?= $wh['t'] ?></span>
            <span class="mine"><?= $mineH > 0 ? 'you ' . number_format($mineH) : '' ?></span>
          </button>
        <?php endforeach; ?>

        <form method="post" id="betForm" class="betctl">
          <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
          <input type="hidden" name="action" value="bet">
          <input type="hidden" name="horse" id="betHorse" value="1">
          <input type="hidden" name="amount" id="betAmount" value="5">
          <div class="chiprack" role="group" aria-label="Chip values">
            <?php foreach (CHIPS as $cv): ?>
              <button type="button" data-chip="<?= $cv ?>" class="<?= $cv === 5 ? 'sel' : '' ?>"><?= $cv ?></button>
            <?php endforeach; ?>
          </div>
          <button type="submit" class="btn-bet" id="betBtn">BET 5 ON RUSTY BOLT</button>
          <span class="betmsg">back a horse, then take the wind-up key below · max <?= BET_MAX ?> a ticket, <?= RACE_MAX ?> a race</span>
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

    </section>

    <!-- ================= RAIL ================= -->
    <aside class="rail">

      <div class="panel faucet <?= $wait === 0 ? 'ready' : '' ?>" id="faucet" data-next="<?= $nextTsFaucet ?>">
        <h3>FREE CHIP FAUCET</h3>
        <div class="famount">+<?= FAUCET_AMOUNT ?></div>
        <div class="frow">
          <p class="cd <?= $wait > 0 ? 'waiting' : '' ?>" id="faucetCd">READY — TAKE YOUR CHIPS</p>
          <form method="post">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="claim">
            <button class="fbtn" id="claimBtn" <?= $wait > 0 ? 'disabled' : '' ?>>CLAIM</button>
          </form>
        </div>
        <small>free refill every <?= (int)(FAUCET_COOLDOWN / 60) ?> minutes</small>
      </div>

      <div class="panel">
        <h3>HOW THE DERBY RUNS</h3>
        <ul class="howlist">
          <li><span>One race departs every hour, on the hour. Everyone bets the same pool.</span></li>
          <li><span>Back a horse to earn the wind-up key:</span><span class="pm"><?= MAX_WINDS ?> WINDS</span></li>
          <li><span>Hold to crank, release before it snaps. Tension boosts that horse's pace up to ~+140%.</span></li>
          <li><span>Snap point is dealt server-side — no peeking, no scripts, just nerve.</span></li>
          <li><span>House skims</span><span class="pm"><?= HOUSE_TAKE ?>%</span></li>
          <li><span>Rest splits pro-rata among winner tickets. Scratch for a refund until the post.</span></li>
        </ul>
      </div>

      <div class="panel">
        <h3>HALL OF FAME</h3>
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
        <h3>WIRE — RECENT PAYDAYS</h3>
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

  <footer>PLAY-MONEY TRACK · NO REAL GAMBLING · YOUR IDENTITY IS AN ANONYMOUS BROWSER TOKEN</footer>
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
    let next = +fau.dataset.next;
    const fmt = s => Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');
    const tick = () => {
      const s = Math.max(0, next - Math.floor(Date.now() / 1000));
      if (s <= 0) {
        cd.textContent = 'READY — TAKE YOUR CHIPS'; cd.classList.remove('waiting');
        btn.disabled = false; fau.classList.add('ready'); clearInterval(iv);
      } else cd.textContent = 'next refill in ' + fmt(s);
    };
    tick();
    const iv = setInterval(tick, 1000);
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
</body>
</html>
<?php $GLOBALS['__ba_done'] = true;