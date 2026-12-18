<?php
declare(strict_types=1);
/* ============================================================
   THE BRASS WHEEL — roulette saloon for EVOTE coins
   European single-zero · real EVOTE balance + optional practice chips
   provably fair spins · per-site bankroll · admin at ?admin
   Needs evote-games.php in the same folder (the shared EVOTE wallet layer).
   ============================================================ */

/* ---------------- EVOTE settings ---------------- */
const EG_GAME              = 'roulette';
const EG_TITLE             = 'The Brass Wheel';
const EVOTE_URL            = 'http://127.0.0.1/evote/index.php';   // server-side URL of the EVOTE index.php
const EG_DATA_DIR          = __DIR__ . '/roulette-data';           // best: a folder outside the web root
const EG_CHIP_M            = 100;     // milli-weight per chip: 100 = 1 chip is 0.1 EVOTE weight
const EG_PRACTICE          = true;    // practice chips (free faucet, play money, never cashable): true / false
const EG_PRACTICE_START    = 100;     // practice chips a new player starts with
const EG_PRACTICE_CLAIM    = 250;     // practice chips per faucet claim
const EG_PRACTICE_COOLDOWN = 600;     // seconds between faucet claims
const EG_RETURN_IDLE_DAYS  = 30;      // real balances idle this many days go back to the player's deposit address (0 = off; cron: php index.php return-idle)
require __DIR__ . '/evote-games.php';
eg_route();                           // wallet API (?eg=...) and admin page (?admin)

session_start();

/* ---------------- config knobs ---------------- */
const SPOT_MAX        = 500;   // max chips on one spot
const TOTAL_MAX       = 1000;  // max chips per spin
const NAME_MAX        = 18;
const BOARD_TRIM      = 13;
const CHIPS           = [1, 5, 10, 25, 100];
const RED             = [1,3,5,7,9,12,14,16,18,19,21,23,25,27,30,32,34,36];
const WHEEL_ORDER     = [0,32,15,19,4,21,2,25,17,34,6,27,13,36,11,30,8,23,10,5,24,16,33,1,20,14,31,9,22,18,29,7,28,12,35,3,26];

/* ---------------- helpers ---------------- */
function e(string $s): string { return htmlspecialchars($s, ENT_QUOTES); }
function tname(string $n): string {
    $t = function_exists('mb_strimwidth')
        ? mb_strimwidth($n, 0, BOARD_TRIM, '…', 'UTF-8')
        : (strlen($n) > BOARD_TRIM ? substr($n, 0, BOARD_TRIM - 1) . '…' : $n);
    return htmlspecialchars($t, ENT_QUOTES);
}
function is_red(int $n): bool { return in_array($n, RED, true); }
function num_cls(int $n): string { return $n === 0 ? 'g' : (is_red($n) ? 'r' : 'b'); }

function fatal_page(string $msg): void {
    if (!empty($GLOBALS['__ba_done'])) return;
    $GLOBALS['__ba_done'] = true;
    if (!headers_sent()) { http_response_code(500); header('Content-Type: text/html; charset=utf-8'); }
    $safe = htmlspecialchars($msg, ENT_QUOTES);
    echo <<<HTML
<!doctype html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>The Brass Wheel — table closed</title>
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
<div class="card"><div class="s">◉</div><h1>THE WHEEL&rsquo;S JAMMED</h1>
<p>The saloon hit a snag and couldn&rsquo;t spin. Usual suspects: the folder isn&rsquo;t writable by PHP,
the SQLite file is locked by another request, or the <em>pdo_sqlite</em> extension is missing.</p>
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

function allowed_spots(): array {
    static $s = null;
    if ($s === null) {
        $s = array_map(fn($i) => 'n' . $i, range(0, 36));
        $s = array_merge($s, ['red','black','odd','even','low','high','d1','d2','d3','c1','c2','c3']);
    }
    return $s;
}
function spot_return(string $spot, int $n): int { // total multiplier incl. stake, 0 = loss
    if (str_starts_with($spot, 'n')) return ((int)substr($spot, 1)) === $n ? 36 : 0;
    if ($n === 0) return 0;
    return match ($spot) {
        'red'   => is_red($n) ? 2 : 0,
        'black' => is_red($n) ? 0 : 2,
        'odd'   => $n % 2 === 1 ? 2 : 0,
        'even'  => $n % 2 === 0 ? 2 : 0,
        'low'   => $n <= 18 ? 2 : 0,
        'high'  => $n >= 19 ? 2 : 0,
        'd1'    => $n <= 12 ? 3 : 0,
        'd2'    => ($n >= 13 && $n <= 24) ? 3 : 0,
        'd3'    => $n >= 25 ? 3 : 0,
        'c1'    => $n % 3 === 1 ? 3 : 0,
        'c2'    => $n % 3 === 2 ? 3 : 0,
        'c3'    => $n % 3 === 0 ? 3 : 0,
        default => 0,
    };
}
function spot_label(string $spot): string {
    return [
        'red'=>'RED','black'=>'BLACK','odd'=>'ODD','even'=>'EVEN','low'=>'1–18','high'=>'19–36',
        'd1'=>'1st 12','d2'=>'2nd 12','d3'=>'3rd 12','c1'=>'COLUMN','c2'=>'COLUMN','c3'=>'COLUMN',
    ][$spot] ?? $spot;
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
function load_user(PDO $pdo, string $token): ?array {
    $st = $pdo->prepare('SELECT * FROM users WHERE token = ?');
    $st->execute([$token]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    return $u ?: null;
}

/* ---------------- main logic (guarded) ---------------- */
try {
    $pdo = eg_db();        // one database (in EG_DATA_DIR) for the wallet layer and the game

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
    $pdo->exec("CREATE TABLE IF NOT EXISTS rounds (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        mode TEXT NOT NULL DEFAULT 'real',
        bet INTEGER NOT NULL,
        payout INTEGER NOT NULL,
        result INTEGER NOT NULL,
        created_at INTEGER NOT NULL
    )");

    /* ---- identity: the EVOTE wallet layer's player (160-bit play key in an http-only cookie) ---- */
    $player = eg_player(true);
    $token  = $player['id'];                       // users.token = the player's id (a hash of the play key)
    $user = load_user($pdo, $token);
    $isNew = false;
    if (!$user) {
        $pdo->prepare('INSERT INTO users (token,name,credits,created_at) VALUES (?,?,?,?)')
            ->execute([$token, random_name($pdo), 0, time()]);
        $user  = load_user($pdo, $token);
        $isNew = true;
    }
    $uid = (int)$user['id'];
    $tokenDisplay = 'BW-' . strtoupper(substr($token, 0, 4) . '-' . substr($token, 4, 4));
    $mode  = eg_mode();                            // 'real' = EVOTE balance, 'practice' = free chips
    $ready = eg_ready();

    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    $csrf = $_SESSION['csrf'];

    /* ---- actions (post / redirect / get: a refresh never repeats a spin) ---- */
    $flash = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);
    $animate = !empty($_SESSION['animate']); unset($_SESSION['animate']);
    $creditsBefore = isset($_SESSION['purse_before']) ? (int)$_SESSION['purse_before'] : eg_chips(eg_balance($player, $mode));
    unset($_SESSION['purse_before']);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $_SESSION['purse_before'] = eg_chips(eg_balance($player, $mode));
        if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
            $flash = ['err', 'Session expired — refresh and try again.'];
        } else {
            switch ($_POST['action'] ?? '') {

                case 'claim': {                       // practice chips only (never cashable)
                    if (!EG_PRACTICE) { $flash = ['err', 'Practice chips are switched off at this saloon.']; break; }
                    $got = eg_lock(fn() => eg_practice_claim());
                    if ($got) {
                        $flavor = ['Fresh chips, hot off the press.', 'The barkeep slides you a stack.', 'Found under a stool. Lucky you.', 'House money — spend it loud.'];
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
                        $pdo->prepare('UPDATE users SET name = ? WHERE id = ?')->execute([$clean, $uid]);
                        $flash = ['ok', 'Name stitched onto your vest.'];
                        $user  = load_user($pdo, $token);
                    } else {
                        $flash = ['err', 'Name needs at least 2 characters.'];
                    }
                    break;
                }

                case 'spin': {
                    $bets = json_decode((string)($_POST['bets'] ?? ''), true);
                    $okBets = [];
                    if (is_array($bets)) {
                        foreach ($bets as $spot => $amt) {
                            if (!in_array((string)$spot, allowed_spots(), true)) continue;
                            $amt = (int)$amt;
                            if ($amt >= 1 && $amt <= SPOT_MAX) $okBets[(string)$spot] = $amt;
                        }
                    }
                    $total = array_sum($okBets);
                    if ($total < 1)            { $flash = ['err', 'Place at least one chip before you spin.']; break; }
                    if ($total > TOTAL_MAX)    { $flash = ['err', 'Table limit is ' . TOTAL_MAX . ' chips a spin.']; break; }

                    // worst case for the house: the pocket that pays these bets the most
                    $worst = 0;
                    for ($k = 0; $k <= 36; $k++) {
                        $ret = 0; foreach ($okBets as $spot => $amt) $ret += $amt * spot_return($spot, $k);
                        $worst = max($worst, $ret);
                    }
                    try {
                        $res = eg_play($mode, $total * EG_CHIP_M, $worst * EG_CHIP_M, function (EgFair $f) use ($okBets): array {
                            $n = $f->int(37);                         // provably fair pocket 0-36
                            $chips = 0;
                            foreach ($okBets as $spot => $amt) $chips += $amt * spot_return($spot, $n);
                            return ['payout' => $chips * EG_CHIP_M, 'result' => 'pocket ' . $n, 'n' => $n, 'chips' => $chips];
                        });
                    } catch (EgError $ex) {
                        $msg = $ex->getMessage();
                        if ($mode === 'practice' && str_starts_with($msg, 'not enough')) $msg = 'Not enough practice chips — the faucet is right there, partner.';
                        $flash = ['err', ucfirst($msg) . '.'];
                        break;
                    }
                    $n = $res['n']; $payout = $res['chips'];
                    $hits = []; $winSpots = []; $bestMult = 0; $bestLabel = '';
                    foreach ($okBets as $spot => $amt) {
                        $m = spot_return($spot, $n);
                        if ($m > 0) {
                            $winSpots[] = $spot;
                            $hits[] = ($spot === 'n' . $n ? '№' . $n : spot_label($spot)) . ' ×' . $m;
                            if ($m > $bestMult) { $bestMult = $m; $bestLabel = $spot === 'n' . $n ? 'Straight №' . $n : spot_label($spot); }
                        }
                    }

                    $bestWin = max((int)$user['best_win'], $payout);
                    $uBestMult = (int)$user['best_mult']; $uBestHand = $user['best_hand'];
                    if ($bestMult > $uBestMult) { $uBestMult = $bestMult; $uBestHand = $bestLabel ?: '—'; }

                    $pdo->prepare('UPDATE users SET hands = hands + 1, best_win = ?, best_mult = ?, best_hand = ? WHERE id = ?')
                        ->execute([$bestWin, $uBestMult, $uBestHand, $uid]);
                    $pdo->prepare('INSERT INTO rounds (user_id, mode, bet, payout, result, created_at) VALUES (?,?,?,?,?,?)')
                        ->execute([$uid, $mode, $total, $payout, $n, time()]);

                    $_SESSION['last_spin'] = [
                        'n' => $n, 'bet' => $total, 'payout' => $payout, 'mode' => $mode,
                        'hits' => $hits, 'winSpots' => $winSpots, 'nonce' => $res['nonce'],
                    ];
                    $_SESSION['animate'] = 1;
                    break;
                }
            }
        }
        $_SESSION['flash'] = $flash;
        header('Location: ' . strtok((string)($_SERVER['REQUEST_URI'] ?? '/'), '?'), true, 303);
        exit;
    }
    if ($isNew) $flash = ['ok', "Welcome in, {$user['name']}" . (EG_PRACTICE ? ' — ' . EG_PRACTICE_START . ' practice chips on the house.' : '.')
                              . ($ready ? ' Deposit EVOTE in the wallet (bottom left) to play for real.' : '')];
    if (!$flash && $mode === 'real' && !$ready) $flash = ['err', 'Real-EVOTE play isn\'t set up on this table yet' . (EG_PRACTICE ? ' — open the wallet and switch to practice chips.' : '.')];

    /* ---- view state ---- */
    $player  = eg_player();
    $purse   = eg_chips(eg_balance($player, $mode));     // chips in the current mode
    $spin    = $_SESSION['last_spin'] ?? null;
    $my      = $pdo->prepare('SELECT COUNT(*) n, COALESCE(SUM(payout - bet),0) net FROM rounds WHERE user_id = ? AND mode = ?');
    $my->execute([$uid, $mode]); $myStats = $my->fetch(PDO::FETCH_ASSOC);
    $net     = (int)$myStats['net'];
    $broke   = $purse < 1;
    $wait    = eg_claim_wait($player);
    $nextTs  = (int)$player['last_claim'] + EG_PRACTICE_COOLDOWN;
    $modeLbl = $mode === 'practice' ? 'PRACTICE CHIPS' : 'REAL EVOTE';

    $board = fn(string $cmp, string $ord) => (function () use ($pdo, $mode, $cmp, $ord) {
        $q = $pdo->prepare("SELECT u.id, u.name, COUNT(*) AS hands, SUM(r.payout - r.bet) AS net FROM rounds r JOIN users u ON u.id = r.user_id
                            WHERE r.mode = ? GROUP BY u.id HAVING net $cmp 0 ORDER BY net $ord LIMIT 6");
        $q->execute([$mode]); return $q->fetchAll(PDO::FETCH_ASSOC);
    })();
    $winners = $board('>', 'DESC');
    $losers  = $board('<', 'ASC');
    $ch = $pdo->prepare("SELECT r.bet, r.payout, r.result, u.name FROM rounds r JOIN users u ON u.id = r.user_id WHERE r.mode = ? ORDER BY r.id DESC LIMIT 8");
    $ch->execute([$mode]); $chatter = $ch->fetchAll(PDO::FETCH_ASSOC);
    $myNums  = $pdo->prepare("SELECT result FROM rounds WHERE user_id = ? ORDER BY id DESC LIMIT 12");
    $myNums->execute([$uid]);
    $myNums  = $myNums->fetchAll(PDO::FETCH_COLUMN);

    /* wheel visuals */
    $seg = 360 / 37;
    $stops = [];
    foreach (WHEEL_ORDER as $i => $n) {
        $col = $n === 0 ? '#1c7a44' : (is_red($n) ? '#a83a32' : '#181512');
        $stops[] = $col . ' ' . number_format($i * $seg, 4) . 'deg ' . number_format(($i + 1) * $seg, 4) . 'deg';
    }
    $wheelBg = 'conic-gradient(from 0deg,' . implode(',', $stops) . ')';

    $spinNet = $spin ? ($spin['payout'] - $spin['bet']) : 0;
    $headline = $spin ? ($spin['n'] === 0 ? '№ 0 — GREEN ZERO' : '№ ' . $spin['n'] . ' — ' . (is_red($spin['n']) ? 'RED' : 'BLACK') . ' · ' . ($spin['n'] % 2 ? 'ODD' : 'EVEN')) : '';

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
<title>The Brass Wheel · Roulette Saloon</title>
<link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><text y='.9em' font-size='90'>◉</text></svg>">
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
.s2{right:5%;top:14%;font-size:140px;color:var(--red);animation-duration:38s;animation-delay:-8s}
.s3{left:10%;bottom:6%;font-size:150px;color:var(--cream);animation-duration:52s;animation-delay:-20s}
.s4{right:12%;bottom:10%;font-size:200px;color:var(--gold);animation-duration:44s;animation-delay:-14s}
@keyframes drift{from{transform:translate(0,0) rotate(-8deg)}to{transform:translate(34px,-46px) rotate(10deg)}}

.wrap{max-width:1200px;margin:0 auto;padding:0 18px 40px;position:relative;z-index:2}

/* flash toast */
.flash{position:fixed;top:14px;left:50%;transform:translateX(-50%);z-index:60;padding:10px 24px;border-radius:10px;
  font:600 .95rem Oswald;letter-spacing:.08em;animation:flashfade 4.4s forwards;box-shadow:0 12px 30px rgba(0,0,0,.5);
  pointer-events:none}   /* it fades out but stays in place - never block the buttons underneath */
.flash.ok{background:#1d3a29;color:#8fe6ae;border:1px solid #2e6b46}
.flash.err{background:#3a1d1d;color:#ff9d94;border:1px solid #6b2e2e}
@keyframes flashfade{0%{opacity:0;transform:translate(-50%,-10px)}8%{opacity:1;transform:translate(-50%,0)}82%{opacity:1}100%{opacity:0}}

/* top bar */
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

/* sign */
.sign{text-align:center;margin:20px auto 24px;max-width:640px;padding:14px 30px 16px;position:relative;
  background:linear-gradient(#2b1a0c,#1c1005);border:2px solid #59371c;border-radius:16px;
  box-shadow:0 16px 34px rgba(0,0,0,.45),inset 0 0 30px rgba(0,0,0,.5)}
.bulbs{height:8px;margin:6px 2px;background-image:radial-gradient(circle,var(--gold2) 2.6px,rgba(230,182,79,.15) 3.4px,transparent 4px);
  background-size:22px 8px;background-repeat:repeat-x;animation:blink 1.1s steps(2) infinite;filter:drop-shadow(0 0 4px rgba(255,217,122,.7))}
@keyframes blink{50%{background-position:11px 0}}
.sign h1{font-family:Rye,serif;font-weight:400;font-size:clamp(2rem,5.2vw,3.2rem);color:var(--gold2);letter-spacing:.05em;
  text-shadow:0 2px 0 #7c5518,0 6px 18px rgba(0,0,0,.6),0 0 32px rgba(255,217,122,.25)}
.sign p{font:500 .7rem Oswald;letter-spacing:.4em;color:#c8a86a;margin-top:4px}

/* layout */
.layout{display:grid;grid-template-columns:minmax(0,1fr) 330px;gap:22px;align-items:start}
.rail{display:flex;flex-direction:column;gap:18px}

/* felt stage */
.felt{position:relative;border-radius:26px;padding:24px 22px 20px;overflow:hidden;
  background:radial-gradient(120% 90% at 50% 0%,rgba(255,255,255,.09),transparent 55%),radial-gradient(closest-side,var(--felt1),var(--felt2) 78%,#092e1b);
  border:12px solid var(--wood);outline:2px solid #59371c;
  box-shadow:inset 0 0 70px rgba(0,0,0,.55),inset 0 0 0 2px rgba(230,182,79,.22),0 24px 50px rgba(0,0,0,.5)}
.felt::before{content:'';position:absolute;inset:9px;border:1px dashed rgba(230,182,79,.25);border-radius:16px;pointer-events:none}

/* wheel zone */
.wheelzone{display:grid;grid-template-columns:auto minmax(0,1fr);gap:28px;align-items:center;margin-bottom:20px}
.wheelwrap{position:relative;width:min(320px,72vw);aspect-ratio:1;margin:0 auto}
.pointer{position:absolute;top:-13px;left:50%;transform:translateX(-50%);width:0;height:0;z-index:6;
  border:11px solid transparent;border-top:17px solid var(--gold2);filter:drop-shadow(0 2px 3px rgba(0,0,0,.6))}
.wheel{position:absolute;inset:0;border-radius:50%;will-change:transform;
  box-shadow:0 0 0 10px #3c2413,0 0 0 12px #59371c,0 18px 40px rgba(0,0,0,.55),inset 0 0 34px rgba(0,0,0,.55);
  transition:transform 4.4s cubic-bezier(.12,.78,.18,1)}
.wnum{position:absolute;inset:0;transform:rotate(var(--a))}
.wnum b{position:absolute;top:8px;left:50%;transform:translateX(-50%);font:600 .6rem Oswald;color:#f4ead3;text-shadow:0 1px 2px #000}
.hub{position:absolute;inset:31%;border-radius:50%;z-index:4;display:grid;place-items:center;
  background:radial-gradient(circle at 35% 28%,#ffd97a,#b98a2e 60%,#7c5518);
  box-shadow:0 6px 16px rgba(0,0,0,.5),inset 0 0 14px rgba(0,0,0,.35)}
.hub span{font-family:Rye,serif;font-size:.95rem;color:#4a2c17}
.ball{position:absolute;inset:4%;border-radius:50%;pointer-events:none;z-index:5}
.ball i{position:absolute;top:3px;left:50%;width:11px;height:11px;margin-left:-5.5px;border-radius:50%;
  background:radial-gradient(circle at 35% 30%,#fff,#cfc9b8 70%);box-shadow:0 2px 5px rgba(0,0,0,.6)}
.ball.spin{animation:orbit 4.5s cubic-bezier(.25,.55,.35,1) forwards}
@keyframes orbit{from{transform:rotate(0)}to{transform:rotate(-1440deg)}}

.callout{min-width:0}
.idlehint{text-align:center;color:#cdb98a;font:500 .95rem Oswald;letter-spacing:.2em;padding:20px 10px;
  border:1px dashed rgba(230,182,79,.3);border-radius:12px}
.lastres{display:flex;gap:18px;align-items:center;padding:14px 18px;border-radius:14px;
  background:rgba(0,0,0,.28);border:1px solid rgba(230,182,79,.3);transition:opacity .5s}
.bignum{width:76px;height:76px;border-radius:50%;display:grid;place-items:center;flex:none;
  font:600 2.1rem Oswald;color:#fff;border:3px dashed rgba(255,255,255,.55);
  box-shadow:0 8px 18px rgba(0,0,0,.5),inset 0 0 0 5px rgba(0,0,0,.2)}
.bignum.r{background:#a83a32}.bignum.b{background:#191512}.bignum.g{background:#1c7a44}
.reslines{display:flex;flex-direction:column;gap:4px;min-width:0}
.reslines b{font:600 1.15rem Oswald;letter-spacing:.16em;color:var(--gold2)}
.netline{font:600 1.05rem Oswald;letter-spacing:.08em}
.netline.up{color:#8fe6ae}.netline.dn{color:#e07a70}.netline.ev{color:var(--dim)}
.hits{font-size:.86rem;color:#cdb98a;line-height:1.45;word-break:break-word}
.mystrip{margin-top:12px;display:flex;align-items:center;gap:7px;flex-wrap:wrap}
.mystrip small{font:500 .62rem Oswald;letter-spacing:.24em;color:var(--dim);margin-right:4px}
.pill{width:26px;height:26px;border-radius:50%;display:grid;place-items:center;font:600 .72rem Oswald;color:#fff;
  border:1px solid rgba(255,255,255,.35);box-shadow:0 2px 5px rgba(0,0,0,.4);animation:slideIn .4s backwards;animation-delay:calc(var(--i)*.04s)}
.pill.r{background:#a83a32}.pill.b{background:#191512}.pill.g{background:#1c7a44}
body.spun-hold .lastres,body.spun-hold .mystrip{opacity:0}
body.spun-hold .btn-spin{pointer-events:none;opacity:.55}

/* betting board */
.tableboard{user-select:none;position:relative}
.gridrow{display:grid;grid-template-columns:44px 1fr 54px;gap:6px}
.spot{position:relative;background:rgba(0,0,0,.18);border:1px solid rgba(243,233,210,.35);color:var(--cream);
  border-radius:6px;font:600 .95rem Oswald;letter-spacing:.06em;cursor:pointer;transition:background .12s,border-color .12s,box-shadow .12s;min-height:38px}
.spot:hover{background:rgba(255,217,122,.13);border-color:var(--gold)}
.spot.num.r{background:linear-gradient(160deg,#a83a32,#7e2a24)}
.spot.num.b{background:linear-gradient(160deg,#28231e,#141110)}
.spot.zero{background:linear-gradient(160deg,#1f7a48,#125232);font-size:1.25rem}
.spot.armed{border-color:var(--gold2);box-shadow:0 0 0 1px var(--gold2),0 0 14px rgba(255,217,122,.35)}
.spot.hitwin{animation:hitPulse 1.1s ease-in-out infinite alternate}
@keyframes hitPulse{from{box-shadow:0 0 0 1px var(--gold2)}to{box-shadow:0 0 0 3px var(--gold2),0 0 26px rgba(255,217,122,.75)}}
.stack{position:absolute;left:50%;top:50%;width:27px;height:27px;border-radius:50%;pointer-events:none;
  transform:translate(-50%,-50%) scale(0);transition:transform .15s;
  background:radial-gradient(circle at 35% 30%,rgba(255,255,255,.4),transparent 45%),var(--gold);
  border:2px dashed rgba(255,255,255,.85);display:grid;place-items:center;
  font:600 .58rem Oswald;color:#3a2408;box-shadow:0 3px 6px rgba(0,0,0,.5)}
.spot.armed .stack{transform:translate(-50%,-50%) scale(1)}
.nums{display:grid;grid-template-columns:repeat(3,1fr);grid-auto-rows:minmax(36px,auto);gap:6px}
.colbets{display:flex;flex-direction:column;gap:6px}
.colbets .spot{flex:1;font-size:.78rem;letter-spacing:.14em}
.sw{display:inline-block;width:12px;height:12px;transform:rotate(45deg);margin-right:6px;vertical-align:baseline}
.sw.r{background:#c0392b}.sw.b{background:#111}
.dozensrow{display:grid;grid-template-columns:repeat(3,1fr);gap:6px;margin:6px 0 0 50px}
.evensrow{display:grid;grid-template-columns:repeat(6,1fr);gap:6px;margin:6px 0 0 50px}
.dozensrow .spot,.evensrow .spot{font-size:.8rem;letter-spacing:.1em;min-height:40px}

/* controls */
.controls{margin-top:16px;background:linear-gradient(#4a2c17,#31190b);border:1px solid #59371c;border-radius:14px;
  padding:12px 16px;display:flex;align-items:center;gap:18px;flex-wrap:wrap;
  box-shadow:inset 0 1px 0 rgba(255,255,255,.08),0 10px 24px rgba(0,0,0,.35)}
.chiprack{display:flex;gap:9px;align-items:center}
.chiprack button{width:48px;height:48px;border-radius:50%;color:#fff;font:600 .8rem Oswald;cursor:pointer;
  border:3px dashed rgba(255,255,255,.65);background:radial-gradient(circle at 35% 30%,rgba(255,255,255,.35),transparent 42%),var(--chipcol,#777);
  box-shadow:0 4px 9px rgba(0,0,0,.45),inset 0 0 0 4px rgba(0,0,0,.22);transition:.15s}
.chiprack button:hover{transform:translateY(-3px) rotate(-4deg)}
.chiprack button.sel{outline:2px solid var(--gold2);outline-offset:3px;transform:translateY(-4px)}
.chiprack [data-chip="1"]{--chipcol:#cfc6b0;color:#333}
.chiprack [data-chip="5"]{--chipcol:#b5443c}
.chiprack [data-chip="10"]{--chipcol:#3f6fae}
.chiprack [data-chip="25"]{--chipcol:#2e8b57}
.chiprack [data-chip="100"]{--chipcol:#232323}
.stackops{display:flex;gap:8px}
.stackops button{font:600 .7rem Oswald;letter-spacing:.16em;color:var(--gold);background:none;border:1px solid #6b451f;border-radius:8px;padding:10px 13px;cursor:pointer;transition:.15s}
.stackops button:hover{background:#33200c;color:var(--gold2)}
.stake{margin-left:auto;text-align:right}
.stake small{display:block;font:500 .58rem Oswald;letter-spacing:.28em;color:var(--dim)}
.stake b{font:600 1.6rem Oswald;color:var(--gold2)}
.stake .warn{color:#ff9d94}
#stakeMsg{display:block;font-size:.72rem;color:#ff9d94;min-height:1em}
.btn-spin{font:600 1.2rem Oswald;letter-spacing:.18em;padding:14px 40px;border-radius:10px;cursor:pointer;
  color:#3a2408;background:linear-gradient(var(--gold2),#e0a83c);border:1px solid #8a5f1d;
  box-shadow:0 4px 0 #7c5518,0 10px 18px rgba(0,0,0,.35);transition:.15s}
.btn-spin:hover:not(:disabled){transform:translateY(-2px);box-shadow:0 6px 0 #7c5518,0 14px 22px rgba(0,0,0,.4),0 0 24px rgba(255,217,122,.35)}
.btn-spin:active:not(:disabled){transform:translateY(2px);box-shadow:0 1px 0 #7c5518}
.btn-spin:disabled{filter:grayscale(.7) brightness(.65);cursor:not-allowed}
.hintline{width:100%;font-size:.75rem;color:var(--dim);letter-spacing:.04em}

/* rail panels */
.panel{background:linear-gradient(#241509,#1a0f06);border:1px solid #52351b;border-radius:14px;padding:16px;
  box-shadow:inset 0 1px 0 rgba(255,255,255,.05),0 12px 26px rgba(0,0,0,.35)}
.panel h3{font:600 .78rem Oswald;letter-spacing:.24em;color:var(--gold);display:flex;align-items:center;gap:9px;margin-bottom:13px}
.panel h3::after{content:'';flex:1;height:1px;background:linear-gradient(90deg,rgba(230,182,79,.5),transparent)}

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

.odds{list-style:none}
.odds li{display:flex;justify-content:space-between;align-items:center;padding:6px 9px;border-radius:7px;font-size:.92rem}
.odds li:nth-child(odd){background:rgba(255,255,255,.028)}
.odds .pm{font:600 .88rem Oswald;color:var(--gold)}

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
.chatter .net{margin-left:auto}

footer{margin-top:34px;text-align:center;font:500 .66rem Oswald;letter-spacing:.28em;color:#7a6a4c}

#confetti{position:fixed;inset:0;pointer-events:none;z-index:70;overflow:hidden}
#confetti i{position:absolute;top:-16px;width:9px;height:15px;border-radius:2px;animation:fall 2.5s ease-in forwards}
@keyframes fall{to{transform:translate(var(--dx),82vh) rotate(760deg);opacity:0}}

@media (max-width:980px){.layout{grid-template-columns:1fr}}
@media (max-width:680px){
  .wheelzone{grid-template-columns:1fr}
  .gridrow{grid-template-columns:34px 1fr 44px}
  .dozensrow,.evensrow{margin-left:40px}
  .evensrow{grid-template-columns:repeat(3,1fr)}
}
.modebtn{font:600 .7rem/1 sans-serif;letter-spacing:.12em;padding:5px 9px;border-radius:999px;cursor:pointer;
  border:1px solid var(--gold);background:rgba(230,182,79,.15);color:var(--gold2)}
.modebtn.practice{border-color:#6f8f6f;background:rgba(80,140,90,.15);color:#a9d6a9}
.walletbtn{font:700 .68rem/1 sans-serif;letter-spacing:.12em;padding:7px 10px;border-radius:8px;cursor:pointer;margin-left:8px;
  border:1px solid #8a5f1d;background:linear-gradient(#ffd97a,#e0a83c);color:#3a2408}
.pursew{display:block;font:500 .62rem/1 sans-serif;letter-spacing:.1em;color:var(--dim);margin-top:2px}
.eg-root{--eg-bg:#140d07;--eg-panel:#22150a;--eg-line:#4b3419;--eg-ink:#f4ead3;--eg-mut:#a3916c;--eg-accent:#e6b64f;--eg-btn:#3a2410;--eg-input:#0f0904}
@media (prefers-reduced-motion:reduce){*,*::before,*::after{animation:none!important;transition:none!important}}
</style>
</head>
<body data-spun="<?= ($spin && $animate) ? 1 : 0 ?>" data-result="<?= $spin ? $spin['n'] : '' ?>"
      data-big="<?= ($spin && $spinNet > 0 && $spin['payout'] >= $spin['bet'] * 5) ? 1 : 0 ?>"
      data-outcome="<?= $spin ? ($spinNet > 0 ? 'win' : ($spinNet < 0 ? 'lose' : 'even')) : 'none' ?>"
      data-spotmax="<?= SPOT_MAX ?>" data-totalmax="<?= TOTAL_MAX ?>" data-purse="<?= $purse ?>">

<div class="ambient" aria-hidden="true">
  <i class="fs s1">◉</i><i class="fs s2">♦</i><i class="fs s3">♠</i><i class="fs s4">◉</i>
</div>

<?php if ($flash): ?><div class="flash <?= e($flash[0]) ?>" role="status" aria-live="polite"><?= e($flash[1]) ?></div><?php endif; ?>

<div class="wrap">

  <div class="topbar">
    <div class="who">
      <span class="token" title="Your table id. Your balance belongs to a recovery key - open the EVOTE wallet (bottom left) to save it."><?= e($tokenDisplay) ?></span>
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
      SPINS <b><?= number_format((int)$myStats['n']) ?></b> &nbsp;·&nbsp;
      NET <b class="<?= $net >= 0 ? 'up' : 'dn' ?>"><?= ($net >= 0 ? '+' : '−') . number_format(abs($net)) ?></b> &nbsp;·&nbsp;
      BEST HIT <b><?= e($user['best_hand']) ?></b>
    </div>
    <div class="purse">
      <span class="chipicon" aria-hidden="true"></span>
      <b id="credits" data-from="<?= $creditsBefore ?>" data-to="<?= $purse ?>"><?= number_format($purse) ?></b>
      <small class="pursew"><?= $mode === 'practice' ? 'practice' : '= ' . e(eg_fmt($purse * EG_CHIP_M)) . ' EVOTE' ?></small>
      <button class="walletbtn" id="walletBtn" title="Deposit, cash out, recovery key, provably fair" type="button">◈ WALLET</button>
      <button class="iconbtn" id="muteBtn" title="Toggle sound" type="button">🔊</button>
    </div>
  </div>

  <div class="sign">
    <div class="bulbs"></div>
    <h1>THE BRASS WHEEL</h1>
    <p>EUROPEAN ROULETTE · SINGLE ZERO SALOON</p>
    <div class="bulbs"></div>
  </div>

  <main class="layout">

    <!-- ================= TABLE ================= -->
    <section class="stage">
      <div class="felt">

        <div class="wheelzone">
          <div class="wheelwrap">
            <div class="pointer"></div>
            <div class="wheel" id="wheel" style="background:<?= e($wheelBg) ?>">
              <?php foreach (WHEEL_ORDER as $i => $n): ?>
                <span class="wnum" style="--a:<?= number_format($i * $seg + $seg / 2, 3) ?>deg"><b><?= $n ?></b></span>
              <?php endforeach; ?>
            </div>
            <div class="hub"><span>№</span></div>
            <div class="ball" id="ball"><i></i></div>
          </div>

          <div class="callout">
            <?php if ($spin): ?>
              <div class="lastres">
                <span class="bignum <?= num_cls($spin['n']) ?>"><?= $spin['n'] ?></span>
                <div class="reslines">
                  <b><?= e($headline) ?></b>
                  <span class="netline <?= $spinNet > 0 ? 'up' : ($spinNet < 0 ? 'dn' : 'ev') ?>">
                    <?= ($spinNet >= 0 ? '+' : '−') . number_format(abs($spinNet)) ?> <?= ($spin['mode'] ?? 'real') === 'practice' ? 'PRACTICE CHIPS' : 'CHIPS' ?>
                    <small style="color:var(--dim)">· staked <?= number_format($spin['bet']) ?> · returned <?= number_format($spin['payout']) ?></small>
                  </span>
                  <span class="hits"><?= $spin['hits'] ? 'HITS: ' . e(implode(' · ', $spin['hits'])) : 'no bets hit the pocket' ?></span>
                </div>
              </div>
            <?php else: ?>
              <p class="idlehint">PLACE YOUR BETS · SPIN THE WHEEL</p>
            <?php endif; ?>

            <?php if ($myNums): ?>
              <div class="mystrip">
                <small>YOUR LAST NUMBERS</small>
                <?php foreach ($myNums as $i => $mn): ?>
                  <span class="pill <?= num_cls((int)$mn) ?>" style="--i:<?= $i ?>"><?= (int)$mn ?></span>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
          </div>
        </div>

        <!-- betting board -->
        <div class="tableboard">
          <div class="gridrow">
            <button type="button" class="spot zero <?= in_array('n0', $spin['winSpots'] ?? [], true) ? 'hitwin' : '' ?>" data-spot="n0">0<i class="stack"></i></button>
            <div class="nums">
              <?php for ($r = 0; $r < 12; $r++): foreach ([3, 2, 1] as $c): $n = $r * 3 + $c; ?>
                <button type="button" class="spot num <?= is_red($n) ? 'r' : 'b' ?> <?= in_array('n' . $n, $spin['winSpots'] ?? [], true) ? 'hitwin' : '' ?>" data-spot="n<?= $n ?>"><?= $n ?><i class="stack"></i></button>
              <?php endforeach; endfor; ?>
            </div>
            <div class="colbets">
              <?php foreach ([['c3', '2 : 1'], ['c2', '2 : 1'], ['c1', '2 : 1']] as [$k, $lbl]): ?>
                <button type="button" class="spot <?= in_array($k, $spin['winSpots'] ?? [], true) ? 'hitwin' : '' ?>" data-spot="<?= $k ?>"><?= $lbl ?><i class="stack"></i></button>
              <?php endforeach; ?>
            </div>
          </div>
          <div class="dozensrow">
            <?php foreach ([['d1', '1st 12'], ['d2', '2nd 12'], ['d3', '3rd 12']] as [$k, $lbl]): ?>
              <button type="button" class="spot <?= in_array($k, $spin['winSpots'] ?? [], true) ? 'hitwin' : '' ?>" data-spot="<?= $k ?>"><?= $lbl ?><i class="stack"></i></button>
            <?php endforeach; ?>
          </div>
          <div class="evensrow">
            <?php foreach ([['low', '1–18'], ['even', 'EVEN'], ['red', '<span class="sw r"></span>RED'], ['black', '<span class="sw b"></span>BLACK'], ['odd', 'ODD'], ['high', '19–36']] as [$k, $lbl]): ?>
              <button type="button" class="spot <?= in_array($k, $spin['winSpots'] ?? [], true) ? 'hitwin' : '' ?>" data-spot="<?= $k ?>"><?= $lbl ?><i class="stack"></i></button>
            <?php endforeach; ?>
          </div>
        </div>

        <!-- controls -->
        <div class="controls">
          <div class="chiprack" role="group" aria-label="Chip values">
            <?php foreach (CHIPS as $ci => $cv): ?>
              <button type="button" data-chip="<?= $cv ?>" class="<?= $cv === 5 ? 'sel' : '' ?>"><?= $cv ?></button>
            <?php endforeach; ?>
          </div>
          <div class="stackops">
            <button type="button" id="undoBtn">UNDO</button>
            <button type="button" id="clearBtn">CLEAR</button>
          </div>
          <div class="stake">
            <small>TOTAL STAKE</small>
            <b id="stakeVal">0</b>
            <span id="stakeMsg"></span>
          </div>
          <form id="spinForm" method="post">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="spin">
            <input type="hidden" name="bets" id="betsInput" value="">
            <button type="submit" class="btn-spin" id="spinBtn" disabled>SPIN</button>
          </form>
          <p class="hintline">left-click a spot to add a chip · right-click to take one off · winning spots glow after the spin<?php if ($broke): ?> · <b style="color:#ff9d94"><?= $mode === 'practice' ? "you're felted — hit the faucet" : 'deposit EVOTE in the wallet (bottom left)' . (EG_PRACTICE ? ' or switch to practice chips' : '') ?></b><?php endif; ?>
            · 1 chip = <?= e(eg_chip_weight()) ?> EVOTE · provably fair: check every spin in the wallet</p>
        </div>

      </div>
      <noscript><p style="text-align:center;color:#ff9d94;padding:10px">This wheel needs JavaScript to spin.</p></noscript>
    </section>

    <!-- ================= RAIL ================= -->
    <aside class="rail">

      <?php if (EG_PRACTICE): ?>
      <div class="panel faucet <?= $wait === 0 ? 'ready' : '' ?>" id="faucet" data-next="<?= $nextTs ?>">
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
        <h3>HOUSE ODDS</h3>
        <ul class="odds">
          <li><span>Straight number</span><span class="pm">35 : 1</span></li>
          <li><span>Dozen / Column</span><span class="pm">2 : 1</span></li>
          <li><span>Red · Black</span><span class="pm">1 : 1</span></li>
          <li><span>Odd · Even</span><span class="pm">1 : 1</span></li>
          <li><span>1–18 · 19–36</span><span class="pm">1 : 1</span></li>
          <li><span style="color:var(--dim)">single zero · 37 pockets</span><span class="pm" style="color:var(--dim)">2.7% edge</span></li>
        </ul>
      </div>

      <div class="panel">
        <h3>HALL OF FAME <small style="color:var(--dim);font-size:.7em"><?= $mode === 'practice' ? '· PRACTICE' : '· REAL EVOTE' ?></small></h3>
        <div class="tabs">
          <button class="tab on" data-t="win" type="button">🏆 WINNERS</button>
          <button class="tab" data-t="lose" type="button">💀 LOSERS</button>
        </div>
        <ol class="rows" id="tabWin">
          <?php if (!$winners): ?><li class="empty">no winners yet — break the bank</li>
          <?php else: foreach ($winners as $i => $w): ?>
            <li class="<?= $w['id'] == $uid ? 'me' : '' ?>">
              <span class="rk <?= $i < 3 ? 'r' . ($i + 1) : '' ?>"><?= $i + 1 ?></span>
              <span class="nm" title="<?= e($w['name']) ?>"><?= tname($w['name']) ?></span>
              <span class="hg"><?= (int)$w['hands'] ?> sp</span>
              <span class="net up">+<?= number_format((int)$w['net']) ?></span>
            </li>
          <?php endforeach; endif; ?>
        </ol>
        <ol class="rows hide" id="tabLose">
          <?php if (!$losers): ?><li class="empty">nobody's busted yet… give it time</li>
          <?php else: foreach ($losers as $i => $w): ?>
            <li class="<?= $w['id'] == $uid ? 'me' : '' ?>">
              <span class="rk <?= $i < 3 ? 'r' . ($i + 1) : '' ?>"><?= $i + 1 ?></span>
              <span class="nm" title="<?= e($w['name']) ?>"><?= tname($w['name']) ?></span>
              <span class="hg"><?= (int)$w['hands'] ?> sp</span>
              <span class="net dn">−<?= number_format(abs((int)$w['net'])) ?></span>
            </li>
          <?php endforeach; endif; ?>
        </ol>
      </div>

      <div class="panel">
        <h3>LAST SPINS <small style="color:var(--dim);font-size:.7em"><?= $mode === 'practice' ? '· PRACTICE' : '· REAL EVOTE' ?></small></h3>
        <ul class="chatter">
          <?php if (!$chatter): ?><li style="color:var(--dim)">the wheel hasn't turned yet…</li>
          <?php else: foreach ($chatter as $i => $r): $rn = (int)$r['result']; $rnet = (int)$r['payout'] - (int)$r['bet']; ?>
            <li style="--i:<?= $i ?>">
              <span class="pill <?= num_cls($rn) ?>"><?= $rn ?></span>
              <span class="nm" title="<?= e($r['name']) ?>"><?= tname($r['name']) ?></span>
              <span class="net <?= $rnet > 0 ? 'up' : ($rnet < 0 ? 'dn' : '') ?>">
                <?= ($rnet >= 0 ? '+' : '−') . number_format(abs($rnet)) ?>
              </span>
            </li>
          <?php endforeach; endif; ?>
        </ul>
      </div>

    </aside>
  </main>

  <footer>EVOTE SALOON · <?= EG_PRACTICE ? 'PRACTICE CHIPS ARE PLAY MONEY · ' : '' ?>REAL CHIPS ARE EVOTE (1 CHIP = <?= e(eg_chip_weight()) ?> WEIGHT) · NO LOGIN: SAVE YOUR RECOVERY KEY IN THE WALLET</footer>
</div>

<div id="confetti" aria-hidden="true"></div>
<?= eg_panel('EVOTE WALLET', false) ?>

<script>
(function(){
  const $  = s => document.querySelector(s);
  const $$ = s => [...document.querySelectorAll(s)];

  /* ---- sound ---- */
  let AC = null, queued = null, muted = localStorage.getItem('ba_mute') === '1';
  const muteBtn = $('#muteBtn');
  const setIcon = () => muteBtn.textContent = muted ? '🔇' : '🔊';
  setIcon();
  muteBtn.onclick = () => { muted = !muted; localStorage.setItem('ba_mute', muted ? '1' : '0'); setIcon(); };
  const ac = () => { if (!AC) { const C = window.AudioContext || window.webkitAudioContext; if (C) AC = new C(); } return AC; };
  const tone = (f, at, d = .09, type = 'triangle', v = .05) => {
    const c = ac(); if (!c || muted) return;
    const o = c.createOscillator(), g = c.createGain(), t = c.currentTime + at;
    o.type = type; o.frequency.value = f;
    g.gain.setValueAtTime(v, t); g.gain.exponentialRampToValueAtTime(.0001, t + d);
    o.connect(g); g.connect(c.destination); o.start(t); o.stop(t + d + .02);
  };
  const SONGS = {
    tick:  () => tone(920, 0, .03, 'square', .02),
    claim: () => { tone(660, 0, .1); tone(880, .12, .15); },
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

  /* ---- mode badge opens the EVOTE wallet drawer ---- */
  const mb = $('#modeBtn'); if (mb) mb.addEventListener('click', () => window.EGPanel && EGPanel.open());
  const wb = $('#walletBtn'); if (wb) wb.addEventListener('click', () => window.EGPanel && EGPanel.open());

  /* ---- faucet countdown ---- */
  const fau = $('#faucet');
  if (fau) {
    const cd = $('#faucetCd'), btn = $('#claimBtn');
    let next = +fau.dataset.next, iv = null;   // declared before tick() runs (it used to throw when the faucet was ready on load)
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

  /* ---- betting ---- */
  const SPOT_MAX = +document.body.dataset.spotmax;
  const TOTAL_MAX = +document.body.dataset.totalmax;
  const purse = +document.body.dataset.purse;
  const spots = $$('.spot');
  const bets = {};
  const log = [];
  let chip = 5;

  const total = () => Object.values(bets).reduce((a, b) => a + b, 0);
  const stakeVal = $('#stakeVal'), stakeMsg = $('#stakeMsg'), spinBtn = $('#spinBtn');
  let msgT = null;
  const msg = t => { stakeMsg.textContent = t; clearTimeout(msgT); if (t) msgT = setTimeout(() => stakeMsg.textContent = '', 2600); };

  const renderAll = () => {
    spots.forEach(s => {
      const amt = bets[s.dataset.spot] || 0;
      s.classList.toggle('armed', amt > 0);
      const st = s.querySelector('.stack');
      if (st) st.textContent = amt > 0 ? amt : '';
    });
    const t = total();
    stakeVal.textContent = t.toLocaleString();
    stakeVal.classList.toggle('warn', t > purse);
    spinBtn.disabled = t <= 0;
  };
  const add = spot => {
    const cur = bets[spot] || 0;
    if (cur >= SPOT_MAX) return msg('spot limit: ' + SPOT_MAX);
    if (total() + chip > TOTAL_MAX) return msg('table limit: ' + TOTAL_MAX + ' total');
    bets[spot] = cur + chip;
    log.push([spot, chip]);
    play('tick');
    renderAll();
  };
  const sub = spot => {
    const cur = bets[spot] || 0;
    if (cur <= 0) return;
    const v = Math.min(chip, cur);
    bets[spot] = cur - v;
    if (bets[spot] === 0) delete bets[spot];
    log.push([spot, -v]);
    renderAll();
  };
  spots.forEach(s => {
    s.addEventListener('click', () => add(s.dataset.spot));
    s.addEventListener('contextmenu', ev => { ev.preventDefault(); sub(s.dataset.spot); });
  });
  $$('.chiprack button').forEach(b => b.addEventListener('click', () => {
    chip = +b.dataset.chip;
    $$('.chiprack button').forEach(x => x.classList.toggle('sel', x === b));
    play('tick');
  }));
  $('#undoBtn').addEventListener('click', () => {
    const en = log.pop();
    if (!en) return;
    const cur = (bets[en[0]] || 0) - en[1];
    if (cur <= 0) delete bets[en[0]]; else bets[en[0]] = cur;
    renderAll();
  });
  $('#clearBtn').addEventListener('click', () => {
    for (const k in bets) delete bets[k];
    log.length = 0;
    renderAll();
  });

  /* ---- spin submit ---- */
  $('#spinForm').addEventListener('submit', ev => {
    const t = total();
    if (t <= 0)      { ev.preventDefault(); msg('place at least one chip'); return; }
    if (t > purse)   { ev.preventDefault(); msg(document.querySelector('#modeBtn.practice') ? 'not enough chips — hit the faucet' : 'not enough chips — deposit in the wallet'); return; }
    $('#betsInput').value = JSON.stringify(bets);
    spinBtn.disabled = true;
  });
  renderAll();

  /* ---- wheel animation for a completed spin ---- */
  const ORDER = <?= json_encode(WHEEL_ORDER) ?>;
  const seg = 360 / ORDER.length;
  if (document.body.dataset.spun === '1') {
    const n = +document.body.dataset.result;
    document.body.classList.add('spun-hold');
    const idx = ORDER.indexOf(n);
    const center = idx * seg + seg / 2;
    const jitter = (Math.random() * 2 - 1) * (seg / 2 - 2);
    const turns = 5 + Math.floor(Math.random() * 3);
    requestAnimationFrame(() => requestAnimationFrame(() => {
      $('#wheel').style.transform = 'rotate(' + (turns * 360 + 360 - center + jitter) + 'deg)';
      $('#ball').classList.add('spin');
    }));
    /* slowing tick-tock */
    let el = 0, delay = 60;
    (function rk() {
      if (!muted) tone(1300 + Math.random() * 300, 0, .025, 'square', .015);
      el += delay; delay = 60 + 260 * Math.pow(el / 4400, 2.2);
      if (el < 4400) setTimeout(rk, delay);
    })();
    setTimeout(() => {
      document.body.classList.remove('spun-hold');
      const oc = document.body.dataset.outcome;
      if (oc === 'win') play(document.body.dataset.big === '1' ? 'bigwin' : 'win');
      else if (oc === 'lose') play('lose');
      if (document.body.dataset.big === '1') {
        const box = $('#confetti'), cols = ['#ffd97a', '#e6b64f', '#d2453b', '#f4ead3', '#2e8b57'];
        for (let i = 0; i < 40; i++) {
          const p = document.createElement('i');
          p.style.left = Math.random() * 100 + '%';
          p.style.background = cols[i % cols.length];
          p.style.setProperty('--dx', (Math.random() * 180 - 90) + 'px');
          p.style.animationDelay = (Math.random() * .5) + 's';
          box.appendChild(p); setTimeout(() => p.remove(), 3200);
        }
      }
    }, 4700);
  }
})();
</script>
</body>
</html>
<?php $GLOBALS['__ba_done'] = true;