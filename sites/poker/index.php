<?php
declare(strict_types=1);
/* ============================================================
   BRASS ANTE — single-file video poker saloon (rev 2)
   fixes: hold-state bug · fatal-error black screen · tab restore
   ============================================================ */
session_start();

/* ---------------- config knobs ---------------- */
const DB_FILE         = __DIR__ . '/brass-ante.sqlite';
const START_CREDITS   = 100;
const FAUCET_AMOUNT   = 250;
const FAUCET_COOLDOWN = 600;
const MIN_BET         = 10;
const MAX_BET         = 1000;
const NAME_MAX        = 18;
const BOARD_TRIM      = 13;

const PAYTABLE = [
    'Royal Flush'     => 250,
    'Straight Flush'  => 50,
    'Four of a Kind'  => 25,
    'Full House'      => 9,
    'Flush'           => 6,
    'Straight'        => 4,
    'Three of a Kind' => 3,
    'Two Pair'        => 2,
    'Jacks or Better' => 1,
];

/* ---------------- helpers ---------------- */
function e(string $s): string { return htmlspecialchars($s, ENT_QUOTES); }
function tname(string $n): string {
    $t = function_exists('mb_strimwidth')
        ? mb_strimwidth($n, 0, BOARD_TRIM, '…', 'UTF-8')
        : (strlen($n) > BOARD_TRIM ? substr($n, 0, BOARD_TRIM - 1) . '…' : $n);
    return htmlspecialchars($t, ENT_QUOTES);
}
function fatal_page(string $msg): void {
    if (!empty($GLOBALS['__ba_done'])) return;          // never double-render
    $GLOBALS['__ba_done'] = true;
    if (!headers_sent()) { http_response_code(500); header('Content-Type: text/html; charset=utf-8'); }
    $safe = htmlspecialchars($msg, ENT_QUOTES);
    echo <<<HTML
<!doctype html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Brass Ante — table closed</title>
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
<div class="card"><div class="s">♠</div><h1>THE TABLE&rsquo;S CLOSED</h1>
<p>The saloon hit a snag and couldn&rsquo;t deal. Usual suspects: the folder isn&rsquo;t writable by PHP
(database can&rsquo;t be created/locked), the SQLite file is locked by another request, or the
<em>pdo_sqlite</em> extension is missing.</p>
<code>{$safe}</code>
<button onclick="location.reload()">TRY AGAIN</button>
</div></body></html>
HTML;
}
register_shutdown_function(function (): void {          // catches template-level fatals too
    $er = error_get_last();
    if ($er && in_array($er['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        fatal_page($er['message']);
    }
});

function fresh_deck(): array {
    $d = [];
    for ($s = 0; $s < 4; $s++) for ($r = 2; $r <= 14; $r++) $d[] = ['r' => $r, 's' => $s];
    return $d;
}
function eval_hand(array $cards): array {
    $ranks = array_map(fn($c) => $c['r'], $cards);
    $suits = array_map(fn($c) => $c['s'], $cards);
    sort($ranks);
    $counts = array_count_values($ranks);
    arsort($counts);
    $shape    = implode('-', array_values($counts));
    $isFlush  = count(array_unique($suits)) === 1;
    $uniq     = array_values(array_unique($ranks));
    $isStrait = false; $high = 0;
    if (count($uniq) === 5) {
        if ($uniq[4] - $uniq[0] === 4)   { $isStrait = true; $high = $uniq[4]; }
        elseif ($uniq === [2,3,4,5,14])  { $isStrait = true; $high = 5; }
    }
    if ($isStrait && $isFlush) return $high === 14 ? ['Royal Flush', 250] : ['Straight Flush', 50];
    if ($shape === '4-1')   return ['Four of a Kind', 25];
    if ($shape === '3-2')   return ['Full House', 9];
    if ($isFlush)           return ['Flush', 6];
    if ($isStrait)          return ['Straight', 4];
    if ($shape === '3-1-1') return ['Three of a Kind', 3];
    if ($shape === '2-2-1') return ['Two Pair', 2];
    if ($shape === '2-1-1-1') {
        $pair = (int)array_search(2, $counts, true);
        return $pair >= 11 ? ['Jacks or Better', 1] : ['Low Pair', 0];
    }
    return ['No Hand', 0];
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
    $pdo->exec("CREATE TABLE IF NOT EXISTS rounds (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        bet INTEGER NOT NULL,
        payout INTEGER NOT NULL,
        hand TEXT NOT NULL,
        created_at INTEGER NOT NULL
    )");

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
    $tokenDisplay = sprintf('BA-%s-%s', substr($token, 0, 4), substr($token, 4));

    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    $csrf = $_SESSION['csrf'];

    /* ---- actions ---- */
    $flash = null;
    $sound = '';
    $creditsBefore = (int)$user['credits'];

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
            $flash = ['err', 'Session expired — refresh and try again.'];
        } else {
            switch ($_POST['action'] ?? '') {

                case 'claim': {
                    $now = time();
                    $st  = $pdo->prepare('UPDATE users SET credits = credits + ?, last_claim = ? WHERE id = ? AND last_claim <= ?');
                    $st->execute([FAUCET_AMOUNT, $now, $uid, $now - FAUCET_COOLDOWN]);
                    if ($st->rowCount()) {
                        $flavor = ['Fresh chips, hot off the press.', 'The barkeep slides you a stack.', 'Found under a stool. Lucky you.', 'House money — spend it loud.'];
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
                        $flash = ['ok', 'Name stitched onto your vest.'];
                        $user  = load_user($pdo, $token);
                    } else {
                        $flash = ['err', 'Name needs at least 2 characters.'];
                    }
                    break;
                }

                case 'deal': {
                    $bet = max(MIN_BET, min(MAX_BET, (int)($_POST['bet'] ?? 0)));
                    $st  = $pdo->prepare('UPDATE users SET credits = credits - ?, wagered = wagered + ? WHERE id = ? AND credits >= ?');
                    $st->execute([$bet, $bet, $uid, $bet]);
                    if (!$st->rowCount()) {
                        $flash = ['err', 'Not enough chips — the faucet is right there, partner.'];
                        break;
                    }
                    $deck = fresh_deck();
                    shuffle($deck);
                    $_SESSION['round']    = ['uid' => $uid, 'bet' => $bet, 'hand' => array_slice($deck, 0, 5), 'deck' => array_slice($deck, 5)];
                    $_SESSION['last_bet'] = $bet;
                    unset($_SESSION['shown']);
                    $user  = load_user($pdo, $token);
                    $sound = 'deal';
                    break;
                }

                case 'draw': {
                    $r = $_SESSION['round'] ?? null;
                    if (!$r || $r['uid'] !== $uid) { unset($_SESSION['round']); $flash = ['err', 'Round expired — deal again.']; break; }
                    $holds = array_values(array_filter(
                        array_unique(array_map('intval', (array)($_POST['hold'] ?? []))),
                        fn($h) => $h >= 0 && $h <= 4
                    ));
                    $hand = $r['hand']; $deck = $r['deck'];
                    for ($i = 0; $i < 5; $i++) if (!in_array($i, $holds, true)) $hand[$i] = array_pop($deck);
                    [$hname, $mult] = eval_hand($hand);
                    $payout = $r['bet'] * $mult;

                    $bestWin  = max((int)$user['best_win'], $payout);
                    $bestMult = (int)$user['best_mult']; $bestHand = $user['best_hand'];
                    if ($mult > $bestMult) { $bestMult = $mult; $bestHand = $hname; }

                    $pdo->prepare('UPDATE users SET credits = credits + ?, hands = hands + 1, returned = returned + ?, best_win = ?, best_mult = ?, best_hand = ? WHERE id = ?')
                        ->execute([$payout, $payout, $bestWin, $bestMult, $bestHand, $uid]);
                    $pdo->prepare('INSERT INTO rounds (user_id, bet, payout, hand, created_at) VALUES (?,?,?,?,?)')
                        ->execute([$uid, $r['bet'], $payout, $hname, time()]);

                    $_SESSION['shown'] = ['hand' => $hand, 'held' => $holds, 'bet' => $r['bet'], 'payout' => $payout, 'name' => $hname, 'mult' => $mult];
                    unset($_SESSION['round']);
                    $user  = load_user($pdo, $token);
                    $sound = $payout > 0 ? ($mult >= 9 ? 'bigwin' : 'win') : 'lose';
                    break;
                }
            }
        }
    }
    if ($isNew) $flash = ['ok', "Welcome in, {$user['name']} — " . START_CREDITS . ' chips on the house.'];

    /* ---- view state ---- */
    $phase = 'idle';
    if (isset($_SESSION['round']) && $_SESSION['round']['uid'] === $uid) $phase = 'hold';
    elseif (isset($_SESSION['shown']))                                    $phase = 'result';
    $last = $_SESSION['shown'] ?? null;

    $betDefault = max(MIN_BET, min(MAX_BET, (int)($_SESSION['last_bet'] ?? MIN_BET)));
    $net        = (int)$user['returned'] - (int)$user['wagered'];
    $broke      = (int)$user['credits'] < MIN_BET;
    $wait       = max(0, (int)$user['last_claim'] + FAUCET_COOLDOWN - time());
    $nextTs     = (int)$user['last_claim'] + FAUCET_COOLDOWN;

    $winners = $pdo->query("SELECT id,name,hands,(returned-wagered) AS net FROM users WHERE hands>0 AND (returned-wagered)>0 ORDER BY net DESC, best_mult DESC LIMIT 6")->fetchAll(PDO::FETCH_ASSOC);
    $losers  = $pdo->query("SELECT id,name,hands,(returned-wagered) AS net FROM users WHERE hands>0 AND (returned-wagered)<0 ORDER BY net ASC LIMIT 6")->fetchAll(PDO::FETCH_ASSOC);
    $chatter = $pdo->query("SELECT r.bet, r.payout, r.hand, u.name FROM rounds r JOIN users u ON u.id = r.user_id ORDER BY r.id DESC LIMIT 8")->fetchAll(PDO::FETCH_ASSOC);

    $RL = [2=>'2',3=>'3',4=>'4',5=>'5',6=>'6',7=>'7',8=>'8',9=>'9',10=>'10',11=>'J',12=>'Q',13=>'K',14=>'A'];
    $SG = ['♠','♥','♦','♣'];

    $handCards = null; $holdsShown = [];
    if ($phase === 'hold')                $handCards = $_SESSION['round']['hand'];
    elseif ($phase === 'result' && $last) { $handCards = $last['hand']; $holdsShown = $last['held']; }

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
<title>Brass Ante · Video Poker Saloon</title>
<link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><text y='.9em' font-size='90'>♠</text></svg>">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Rye&family=Oswald:wght@500;600&family=Barlow+Semi+Condensed:wght@400;500;600;700&display=swap" rel="stylesheet">
<style>
:root{
  --felt1:#17603a; --felt2:#0b3a22;
  --wood:#3c2413; --wood2:#2a1809;
  --gold:#e6b64f; --gold2:#ffd97a; --red:#d2453b;
  --cream:#f4ead3; --ink:#1c1712;
  --tx:#efe3c6; --dim:#a3916c;
}
*{box-sizing:border-box;margin:0;padding:0}
html{scrollbar-color:#5a3b1e #1a1108}
body{
  font-family:'Barlow Semi Condensed',sans-serif; color:var(--tx); min-height:100vh;
  background:
    radial-gradient(1100px 560px at 50% -8%, rgba(233,185,73,.09), transparent 60%),
    radial-gradient(900px 520px at 88% 112%, rgba(210,69,59,.06), transparent 60%),
    #14100a;
}
body::after{ /* grain */
  content:''; position:fixed; inset:0; pointer-events:none; z-index:1; opacity:.5;
  background-image:url("data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' width='160' height='160'><filter id='n'><feTurbulence type='fractalNoise' baseFrequency='0.9' numOctaves='2'/><feColorMatrix type='saturate' values='0'/></filter><rect width='100%25' height='100%25' filter='url(%23n)' opacity='0.05'/></svg>");
}
.ambient{position:fixed;inset:0;overflow:hidden;pointer-events:none;z-index:0}
.fs{position:absolute;font-style:normal;opacity:.05;animation:drift 40s ease-in-out infinite alternate}
.s1{left:4%;top:12%;font-size:180px;color:var(--gold);animation-duration:46s}
.s2{right:6%;top:6%;font-size:120px;color:var(--red);animation-duration:38s;animation-delay:-8s}
.s3{left:12%;bottom:8%;font-size:150px;color:var(--red);animation-duration:52s;animation-delay:-20s}
.s4{right:14%;bottom:14%;font-size:200px;color:var(--gold);animation-duration:44s;animation-delay:-14s}
.s5{left:46%;top:38%;font-size:110px;color:var(--cream);animation-duration:60s;animation-delay:-30s}
@keyframes drift{from{transform:translate(0,0) rotate(-8deg)}to{transform:translate(34px,-46px) rotate(10deg)}}

.wrap{max-width:1180px;margin:0 auto;padding:0 18px 40px;position:relative;z-index:2}

/* ---- flash toast ---- */
.flash{position:fixed;top:14px;left:50%;transform:translateX(-50%);z-index:60;padding:10px 24px;border-radius:10px;
  font:600 .95rem Oswald;letter-spacing:.08em;animation:flashfade 4.4s forwards;box-shadow:0 12px 30px rgba(0,0,0,.5)}
.flash.ok{background:#1d3a29;color:#8fe6ae;border:1px solid #2e6b46}
.flash.err{background:#3a1d1d;color:#ff9d94;border:1px solid #6b2e2e}
@keyframes flashfade{0%{opacity:0;transform:translate(-50%,-10px)}8%{opacity:1;transform:translate(-50%,0)}82%{opacity:1}100%{opacity:0}}

/* ---- top bar ---- */
.topbar{display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap;padding:14px 2px;border-bottom:1px solid rgba(230,182,79,.16)}
.who{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.token{font:500 .68rem ui-monospace,Menlo,monospace;color:#8f7a55;border:1px solid #4b3419;padding:3px 8px;border-radius:6px;background:rgba(0,0,0,.35);cursor:help}
.pname{font:600 1.2rem Oswald;letter-spacing:.06em}
.iconbtn{background:none;border:1px solid transparent;color:var(--dim);cursor:pointer;font-size:.95rem;border-radius:6px;padding:2px 7px;transition:.15s}
.iconbtn:hover{color:var(--gold2);border-color:#52351b;transform:translateY(-1px)}
#renameForm{display:flex;gap:6px}
#renameForm input{background:#0f0a05;border:1px solid #52351b;color:var(--tx);border-radius:7px;padding:5px 9px;font:600 .95rem Oswald;letter-spacing:.04em;width:170px}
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

/* ---- marquee sign ---- */
.sign{text-align:center;margin:20px auto 24px;max-width:620px;padding:14px 30px 16px;position:relative;
  background:linear-gradient(#2b1a0c,#1c1005);border:2px solid #59371c;border-radius:16px;
  box-shadow:0 16px 34px rgba(0,0,0,.45),inset 0 0 30px rgba(0,0,0,.5)}
.bulbs{height:8px;margin:6px 2px;background-image:radial-gradient(circle,var(--gold2) 2.6px,rgba(230,182,79,.15) 3.4px,transparent 4px);
  background-size:22px 8px;background-repeat:repeat-x;animation:blink 1.1s steps(2) infinite;filter:drop-shadow(0 0 4px rgba(255,217,122,.7))}
@keyframes blink{50%{background-position:11px 0}}
.sign h1{font-family:Rye,serif;font-weight:400;font-size:clamp(2.1rem,5.4vw,3.4rem);color:var(--gold2);letter-spacing:.05em;
  text-shadow:0 2px 0 #7c5518,0 6px 18px rgba(0,0,0,.6),0 0 32px rgba(255,217,122,.25)}
.sign p{font:500 .7rem Oswald;letter-spacing:.42em;color:#c8a86a;margin-top:4px}

/* ---- layout ---- */
.layout{display:grid;grid-template-columns:minmax(0,1fr) 330px;gap:22px;align-items:start}
.rail{display:flex;flex-direction:column;gap:18px}

/* ---- felt table ---- */
.felt{position:relative;border-radius:26px;padding:24px 22px 18px;overflow:hidden;
  background:radial-gradient(120% 90% at 50% 0%,rgba(255,255,255,.09),transparent 55%),radial-gradient(closest-side,var(--felt1),var(--felt2) 78%,#092e1b);
  border:12px solid var(--wood);outline:2px solid #59371c;
  box-shadow:inset 0 0 70px rgba(0,0,0,.55),inset 0 0 0 2px rgba(230,182,79,.22),0 24px 50px rgba(0,0,0,.5)}
.felt::before{content:'';position:absolute;inset:9px;border:1px dashed rgba(230,182,79,.25);border-radius:16px;pointer-events:none}
.wm{position:absolute;right:2px;bottom:-52px;font-size:220px;color:rgba(255,255,255,.035);transform:rotate(-12deg);pointer-events:none;user-select:none}
.banner{text-align:center;min-height:56px;display:grid;place-content:center;gap:2px;margin-bottom:4px}
.banner b{font:600 1.05rem Oswald;letter-spacing:.22em;color:#cdb98a}
.banner span{font-size:.85rem;color:#b3a583}
.banner.win b{color:var(--gold2);font-size:1.4rem;text-shadow:0 0 20px rgba(255,217,122,.55)}
.banner.win span{color:#8fe6ae;font:600 1.05rem Oswald;letter-spacing:.12em}
.banner.lose b{color:#b0946f}

.cards{display:flex;gap:12px;justify-content:center;padding:12px 0 6px;min-height:150px;align-items:flex-start}
.slot{width:clamp(58px,10.5vw,92px);aspect-ratio:5/7;border:2px dashed rgba(230,182,79,.3);border-radius:10px;
  display:grid;place-items:center;color:rgba(230,182,79,.25);font-size:1.8rem;animation:slotFloat 3.4s ease-in-out infinite;animation-delay:calc(var(--i)*.35s)}
@keyframes slotFloat{50%{transform:translateY(-5px)}}

.card{position:relative;width:clamp(58px,10.5vw,92px);aspect-ratio:5/7;border-radius:10px;cursor:pointer;user-select:none;
  background:linear-gradient(160deg,#fbf3e0,#eadfc2);color:var(--ink);
  box-shadow:0 8px 16px rgba(0,0,0,.45),inset 0 0 0 1px rgba(0,0,0,.15);
  transition:transform .18s,box-shadow .18s;
  animation:flipIn .55s cubic-bezier(.2,.7,.3,1.1) backwards;animation-delay:calc(var(--i)*.09s)}
@keyframes flipIn{0%{transform:rotateY(95deg) translateY(-16px);opacity:0}100%{transform:rotateY(0) translateY(0);opacity:1}}
.card input{position:absolute;opacity:0}
.card.red{color:#c0392b}
.card:hover{transform:translateY(-6px)}
.card.held{transform:translateY(-14px);box-shadow:0 14px 22px rgba(0,0,0,.5),0 0 0 2px var(--gold),0 0 22px rgba(230,182,79,.4)}
.card.win{animation:flipIn .55s backwards,winGlow 1.2s ease-in-out infinite alternate;animation-delay:calc(var(--i)*.09s),0s}
@keyframes winGlow{from{box-shadow:0 8px 16px rgba(0,0,0,.45),0 0 0 2px rgba(230,182,79,.6)}to{box-shadow:0 8px 16px rgba(0,0,0,.45),0 0 0 3px var(--gold2),0 0 30px rgba(255,217,122,.7)}}
.cnr{position:absolute;display:flex;flex-direction:column;align-items:center;line-height:1;font-family:Oswald;font-weight:600}
.cnr b{font-size:1.05rem}.cnr i{font-style:normal;font-size:.95rem}
.cnr.tl{top:6px;left:7px}.cnr.br{bottom:6px;right:7px;transform:rotate(180deg)}
.pip{position:absolute;inset:0;display:grid;place-items:center;font-size:2.1rem;opacity:.9}
.holdtag{position:absolute;left:50%;bottom:-11px;transform:translateX(-50%) scale(.6);opacity:0;
  font:600 .58rem Oswald;letter-spacing:.2em;color:#3a2408;background:linear-gradient(var(--gold2),#dfa63c);
  padding:3px 9px;border-radius:5px;border:1px solid #8a5f1d;transition:.18s}
.card.held .holdtag{opacity:1;transform:translateX(-50%) scale(1)}
.feltline{text-align:center;font:500 .62rem Oswald;letter-spacing:.5em;color:rgba(230,182,79,.4);margin-top:14px}

/* ---- controls ---- */
.controls{margin-top:14px;background:linear-gradient(#4a2c17,#31190b);border:1px solid #59371c;border-radius:14px;
  padding:12px 16px;display:flex;align-items:center;gap:18px;flex-wrap:wrap;
  box-shadow:inset 0 1px 0 rgba(255,255,255,.08),0 10px 24px rgba(0,0,0,.35)}
.dealform{display:flex;align-items:center;gap:18px;flex-wrap:wrap;width:100%}
.betbox{display:flex;align-items:center;gap:8px}
.step{width:38px;height:38px;border-radius:9px;background:#241305;color:var(--gold);border:1px solid #6b451f;
  font:600 1.2rem Oswald;cursor:pointer;transition:.15s}
.step:hover{background:#33200c;transform:translateY(-2px);color:var(--gold2)}
.step:active{transform:translateY(1px)}
.betval{text-align:center;min-width:74px}
.betval small{display:block;font:500 .58rem Oswald;letter-spacing:.3em;color:var(--dim)}
#betVal,#anteLock{font:600 1.7rem Oswald;color:var(--gold2)}
.chips{display:flex;gap:9px;align-items:center}
.chips button[data-bet]{width:46px;height:46px;border-radius:50%;color:#fff;font:600 .78rem Oswald;cursor:pointer;
  border:3px dashed rgba(255,255,255,.65);background:radial-gradient(circle at 35% 30%,rgba(255,255,255,.35),transparent 42%),var(--chipcol,#777);
  box-shadow:0 4px 9px rgba(0,0,0,.45),inset 0 0 0 4px rgba(0,0,0,.22);transition:.15s}
.chips button[data-bet]:hover{transform:translateY(-3px) rotate(-4deg)}
.chips button[data-bet].on{outline:2px solid var(--gold2);outline-offset:2px}
.chips [data-bet="10"]{--chipcol:#3f6fae}.chips [data-bet="25"]{--chipcol:#2e8b57}
.chips [data-bet="50"]{--chipcol:#b5443c}.chips [data-bet="100"]{--chipcol:#232323}
.chips [data-bet="250"]{--chipcol:#7a4b9c}
#betMax{font:600 .72rem Oswald;letter-spacing:.18em;color:var(--gold);background:none;border:1px solid #6b451f;border-radius:8px;padding:10px 12px;cursor:pointer;transition:.15s}
#betMax:hover{background:#33200c;color:var(--gold2)}
.btn-deal{margin-left:auto;font:600 1.15rem Oswald;letter-spacing:.16em;padding:13px 38px;border-radius:10px;cursor:pointer;
  color:#3a2408;background:linear-gradient(var(--gold2),#e0a83c);border:1px solid #8a5f1d;
  box-shadow:0 4px 0 #7c5518,0 10px 18px rgba(0,0,0,.35);transition:.15s}
.btn-deal:hover{transform:translateY(-2px);box-shadow:0 6px 0 #7c5518,0 14px 22px rgba(0,0,0,.4),0 0 24px rgba(255,217,122,.35)}
.btn-deal:active{transform:translateY(2px);box-shadow:0 1px 0 #7c5518}
.btn-deal.draw{animation:urge 1.5s ease-in-out infinite}
@keyframes urge{50%{box-shadow:0 4px 0 #7c5518,0 0 34px rgba(255,217,122,.65)}}
.brokehint{font-size:.85rem;color:#e07a70;width:100%}

/* ---- rail panels ---- */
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
.cd{font:600 .85rem Oswald;letter-spacing:.12em;color:#8fe6ae}
.cd.waiting{color:var(--dim)}
.panel small{color:var(--dim);font-size:.75rem;letter-spacing:.06em}

.paytable{list-style:none}
.paytable li{display:flex;justify-content:space-between;padding:5px 9px;border-radius:7px;font-size:.92rem;transition:.15s}
.paytable li:nth-child(odd){background:rgba(255,255,255,.028)}
.paytable li .pm{font:600 .85rem Oswald;color:var(--gold)}
.paytable li.hit{background:rgba(230,182,79,.16);outline:1px solid rgba(230,182,79,.45);transform:scale(1.03)}
.paytable li.hit .pn{color:var(--gold2);font-weight:700}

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
.chatter li{display:flex;gap:8px;align-items:baseline;padding:4px 8px;border-left:2px solid #4b3419;animation:slideIn .45s backwards;animation-delay:calc(var(--i)*.06s)}
.chatter .hh{color:var(--dim);flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}

footer{margin-top:34px;text-align:center;font:500 .66rem Oswald;letter-spacing:.28em;color:#7a6a4c}

#confetti{position:fixed;inset:0;pointer-events:none;z-index:70;overflow:hidden}
#confetti i{position:absolute;top:-16px;width:9px;height:15px;border-radius:2px;animation:fall 2.5s ease-in forwards}
@keyframes fall{to{transform:translate(var(--dx),82vh) rotate(760deg);opacity:0}}

@media (max-width:980px){.layout{grid-template-columns:1fr}}
@media (prefers-reduced-motion:reduce){*,*::before,*::after{animation:none!important;transition:none!important}}
</style>
</head>
<body data-phase="<?= $phase ?>" data-sound="<?= e($sound) ?>" data-mult="<?= (int)($last['mult'] ?? 0) ?>"
      data-minbet="<?= MIN_BET ?>" data-maxbet="<?= MAX_BET ?>" data-purse="<?= (int)$user['credits'] ?>">

<div class="ambient" aria-hidden="true">
  <i class="fs s1">♠</i><i class="fs s2">♥</i><i class="fs s3">♣</i><i class="fs s4">♦</i><i class="fs s5">♠</i>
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
      HANDS <b><?= number_format((int)$user['hands']) ?></b> &nbsp;·&nbsp;
      NET <b class="<?= $net >= 0 ? 'up' : 'dn' ?>"><?= ($net >= 0 ? '+' : '−') . number_format(abs($net)) ?></b> &nbsp;·&nbsp;
      BEST <b><?= e($user['best_hand']) ?></b>
    </div>
    <div class="purse">
      <span class="chipicon" aria-hidden="true"></span>
      <b id="credits" data-from="<?= $creditsBefore ?>" data-to="<?= (int)$user['credits'] ?>"><?= number_format((int)$user['credits']) ?></b>
      <button class="iconbtn" id="muteBtn" title="Toggle sound" type="button">🔊</button>
    </div>
  </div>

  <div class="sign">
    <div class="bulbs"></div>
    <h1>BRASS ANTE</h1>
    <p>JACKS OR BETTER · VIDEO POKER SALOON</p>
    <div class="bulbs"></div>
  </div>

  <main class="layout">

    <!-- ================= TABLE ================= -->
    <section class="stage">
      <div class="felt">
        <div class="wm" aria-hidden="true">♠</div>

        <?php if ($phase === 'result' && $last): ?>
          <?php if ($last['payout'] > 0): ?>
            <div class="banner win"><b>★ <?= e($last['name']) ?> ★</b><span>+<?= number_format($last['payout']) ?> CHIPS BACK</span></div>
          <?php else: ?>
            <div class="banner lose"><b>NO LUCK, PARTNER</b><span>the house keeps your ante</span></div>
          <?php endif; ?>
        <?php elseif ($phase === 'hold'): ?>
          <div class="banner hold"><b>HOLD YOUR CARDS</b><span>tap the cards you keep, then hit draw</span></div>
        <?php else: ?>
          <div class="banner idle"><b>PLACE YOUR ANTE</b><span>jacks or better pays — royal pays 250×</span></div>
        <?php endif; ?>

        <form method="post" id="drawform">
          <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
          <input type="hidden" name="action" value="draw">
          <div class="cards">
            <?php if ($handCards): ?>
              <?php foreach ($handCards as $i => $c):
                $red  = $c['s'] === 1 || $c['s'] === 2;
                /* FIX: only mark held when it was genuinely held (result view).
                   During 'hold' phase everything starts UNheld and JS toggles it. */
                $held = $phase === 'result' && in_array($i, $holdsShown, true);
                $winC = $phase === 'result' && $last && $last['payout'] > 0; ?>
                <label class="card <?= $red ? 'red' : '' ?> <?= $held ? 'held' : '' ?> <?= $winC ? 'win' : '' ?>" style="--i:<?= $i ?>">
                  <?php if ($phase === 'hold'): ?><input type="checkbox" name="hold[]" value="<?= $i ?>"><?php endif; ?>
                  <span class="cnr tl"><b><?= $RL[$c['r']] ?></b><i><?= $SG[$c['s']] ?></i></span>
                  <span class="pip"><?= $SG[$c['s']] ?></span>
                  <span class="cnr br"><b><?= $RL[$c['r']] ?></b><i><?= $SG[$c['s']] ?></i></span>
                  <span class="holdtag">HOLD</span>
                </label>
              <?php endforeach; ?>
            <?php else: ?>
              <?php for ($i = 0; $i < 5; $i++): ?><div class="slot" style="--i:<?= $i ?>"><span>♠</span></div><?php endfor; ?>
            <?php endif; ?>
          </div>
        </form>
        <noscript><p style="text-align:center;color:#ff9d94;padding:8px">This table needs JavaScript to deal.</p></noscript>

        <div class="feltline">HOLD · DRAW · WIN</div>
      </div>

      <div class="controls">
        <?php if ($phase === 'hold'): ?>
          <div class="dealform">
            <div class="betbox">
              <div class="betval"><small>ANTE</small><span id="anteLock"><?= number_format($_SESSION['round']['bet']) ?></span></div>
            </div>
            <button type="submit" form="drawform" class="btn-deal draw">DRAW ▸</button>
          </div>
        <?php else: ?>
          <form method="post" class="dealform">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="deal">
            <div class="betbox">
              <button type="button" class="step" id="betMinus" aria-label="Lower bet">−</button>
              <div class="betval"><small>ANTE</small><span id="betVal"><?= $betDefault ?></span></div>
              <button type="button" class="step" id="betPlus" aria-label="Raise bet">+</button>
              <input type="hidden" name="bet" id="betInput" value="<?= $betDefault ?>">
            </div>
            <div class="chips">
              <?php foreach ([10,25,50,100,250] as $v): if ($v <= MAX_BET): ?>
                <button type="button" data-bet="<?= $v ?>"><?= $v ?></button>
              <?php endif; endforeach; ?>
              <button type="button" id="betMax">MAX</button>
            </div>
            <button type="submit" class="btn-deal">DEAL</button>
            <?php if ($broke): ?><p class="brokehint">You're felted — claim the faucet below to buy back in.</p><?php endif; ?>
          </form>
        <?php endif; ?>
      </div>
    </section>

    <!-- ================= RAIL ================= -->
    <aside class="rail">

      <div class="panel faucet <?= $wait === 0 ? 'ready' : '' ?>" id="faucet" data-next="<?= $nextTs ?>">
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
        <small>free refill every <?= (int)(FAUCET_COOLDOWN / 60) ?> minutes · no strings</small>
      </div>

      <div class="panel">
        <h3>PAYTABLE</h3>
        <ul class="paytable">
          <?php foreach (PAYTABLE as $hn => $m): ?>
            <li class="<?= ($phase === 'result' && $last && $last['name'] === $hn) ? 'hit' : '' ?>">
              <span class="pn"><?= e($hn) ?></span><span class="pm">×<?= $m ?></span>
            </li>
          <?php endforeach; ?>
        </ul>
      </div>

      <div class="panel">
        <h3>HALL OF FAME</h3>
        <div class="tabs">
          <button class="tab on" data-t="win" type="button">🏆 WINNERS</button>
          <button class="tab" data-t="lose" type="button">💀 LOSERS</button>
        </div>
        <ol class="rows" id="tabWin">
          <?php if (!$winners): ?><li class="empty">no winners yet — chase the royal</li>
          <?php else: foreach ($winners as $i => $w): ?>
            <li class="<?= $w['id'] == $uid ? 'me' : '' ?>">
              <span class="rk <?= $i < 3 ? 'r' . ($i + 1) : '' ?>"><?= $i + 1 ?></span>
              <span class="nm" title="<?= e($w['name']) ?>"><?= tname($w['name']) ?></span>
              <span class="hg"><?= (int)$w['hands'] ?> h</span>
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
              <span class="hg"><?= (int)$w['hands'] ?> h</span>
              <span class="net dn">−<?= number_format(abs((int)$w['net'])) ?></span>
            </li>
          <?php endforeach; endif; ?>
        </ol>
      </div>

      <div class="panel">
        <h3>TABLE CHATTER</h3>
        <ul class="chatter">
          <?php if (!$chatter): ?><li class="empty" style="color:var(--dim)">the table is quiet…</li>
          <?php else: foreach ($chatter as $i => $r): ?>
            <li style="--i:<?= $i ?>">
              <span class="nm" title="<?= e($r['name']) ?>"><?= tname($r['name']) ?></span>
              <span class="hh"><?= e($r['hand']) ?></span>
              <span class="net <?= $r['payout'] > 0 ? 'up' : 'dn' ?>">
                <?= $r['payout'] > 0 ? '+' . number_format((int)$r['payout']) : '−' . number_format((int)$r['bet']) ?>
              </span>
            </li>
          <?php endforeach; endif; ?>
        </ul>
      </div>

    </aside>
  </main>

  <footer>PLAY-MONEY SALOON · NO REAL GAMBLING · YOUR IDENTITY IS AN ANONYMOUS BROWSER TOKEN</footer>
</div>

<div id="confetti" aria-hidden="true"></div>

<script>
(function(){
  const $ = s => document.querySelector(s);
  const $$ = s => [...document.querySelectorAll(s)];

  /* ---- held-state sync (checkbox is the single source of truth) ---- */
  const syncHeld = () => $$('#drawform input[type=checkbox]').forEach(cb =>
    cb.closest('.card').classList.toggle('held', cb.checked));
  syncHeld();
  $$('#drawform input[type=checkbox]').forEach(cb => {
    cb.addEventListener('change', () => { syncHeld(); play('tick'); });
  });

  /* ---- wake the compositor when the tab is restored (fixes black tab) ---- */
  const wake = () => {
    document.body.style.opacity = '.999';
    requestAnimationFrame(() => { document.body.style.opacity = ''; });
    syncHeld(); // bfcache restores checked states — re-match the visuals
  };
  document.addEventListener('visibilitychange', () => { if (!document.hidden) wake(); });
  window.addEventListener('pageshow', wake);   // fires on bfcache restore too
  window.addEventListener('focus', wake);

  /* ---- faucet countdown ---- */
  const fau = $('#faucet');
  if (fau) {
    const cd = $('#faucetCd'), btn = $('#claimBtn');
    let next = +fau.dataset.next;
    const fmt = s => Math.floor(s/60) + ':' + String(s%60).padStart(2,'0');
    const tick = () => {
      const s = Math.max(0, next - Math.floor(Date.now()/1000));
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

  /* ---- bet controls ---- */
  const bi = $('#betInput');
  if (bi) {
    const bv = $('#betVal'),
          min = +document.body.dataset.minbet,
          max = +document.body.dataset.maxbet,
          purse = +document.body.dataset.purse,
          cap = purse >= min ? Math.min(max, purse) : min,
          STEPS = [10,25,50,100,250,500,1000].filter(v => v <= max);
    const setBet = v => {
      v = Math.max(min, Math.min(cap, v));
      bi.value = v; bv.textContent = v.toLocaleString();
      $$('.chips [data-bet]').forEach(b => b.classList.toggle('on', +b.dataset.bet === v));
    };
    const stepDir = dir => {
      const v = +bi.value;
      const next = dir > 0 ? STEPS.find(s => s > v) : [...STEPS].reverse().find(s => s < v);
      setBet(next ?? (dir > 0 ? cap : min));
    };
    $('#betMinus').onclick = () => stepDir(-1);
    $('#betPlus').onclick  = () => stepDir(1);
    $('#betMax').onclick   = () => setBet(cap);
    $$('.chips [data-bet]').forEach(b => b.onclick = () => setBet(+b.dataset.bet));
    setBet(+bi.value);
  }

  /* ---- board tabs ---- */
  $$('.tab').forEach(t => t.onclick = () => {
    $$('.tab').forEach(x => x.classList.remove('on')); t.classList.add('on');
    $('#tabWin').classList.toggle('hide', t.dataset.t !== 'win');
    $('#tabLose').classList.toggle('hide', t.dataset.t !== 'lose');
  });

  /* ---- rename ---- */
  const rf = $('#renameForm');
  $('#editName').onclick = () => {
    rf.classList.toggle('hide');
    if (!rf.classList.contains('hide')) rf.querySelector('input[name=name]').focus();
  };
  rf.addEventListener('submit', () => {
    if (!rf.querySelector('input').value.trim()) rf.querySelector('input').value = $('#pname').textContent;
  });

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
    deal:  () => [196,247,294,330,392].forEach((f,i)=>tone(f,i*.06,.05,'triangle',.04)),
    tick:  () => tone(880,0,.03,'square',.02),
    claim: () => { tone(660,0,.1); tone(880,.12,.15); },
    win:   () => [523,659,784,1047].forEach((f,i)=>tone(f,i*.09,.13,'triangle',.06)),
    bigwin:() => { [523,659,784,1047,1319].forEach((f,i)=>tone(f,i*.09,.14,'triangle',.07));
                   [1047,1319,1568].forEach((f,i)=>tone(f,.5+i*.1,.22,'triangle',.06)); },
    lose:  () => tone(130,0,.3,'sawtooth',.03),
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
  const snd = document.body.dataset.sound;
  if (snd) setTimeout(() => play(snd), 300);

  /* ---- confetti on big wins ---- */
  if (+document.body.dataset.mult >= 9) {
    const box = $('#confetti'), cols = ['#ffd97a','#e6b64f','#d2453b','#f4ead3','#2e8b57'];
    for (let i = 0; i < 34; i++) {
      const p = document.createElement('i');
      p.style.left = Math.random()*100 + '%';
      p.style.background = cols[i % cols.length];
      p.style.setProperty('--dx', (Math.random()*180 - 90) + 'px');
      p.style.animationDelay = (Math.random()*.5) + 's';
      box.appendChild(p); setTimeout(() => p.remove(), 3200);
    }
  }
})();
</script>
</body>
</html>
<?php $GLOBALS['__ba_done'] = true;