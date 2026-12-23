<?php
declare(strict_types=1);
/**
 * ─────────────────────────────────────────────────────────────────
 *  ESCARO · 3-party trusted escrow ledger with chat & reputation
 *  PHP 8.1+ · no dependencies · SQLite auto-created in ./data
 * ─────────────────────────────────────────────────────────────────
 */

/* ═════════════════ 1 · CONFIG — EDIT ME ═════════════════ */

const APP_KEY = 'CHANGE-ME-into-a-long-random-string-at-least-32-chars!'; 
const DB_FILE = __DIR__ . '/data/escaro.sqlite';
const FIRST_USER_IS_ADMIN = true;   
const WEBHOOK_SECRET = '';          

const CURRENCIES = ['USD','EUR','GBP','CAD','AUD','USDT','BTC','EVOTE'];

/* EVOTE: paid from account balances inside the site (see 2b). The site wallet, its admin password,
   bankroll and house-profit withdraw live on ?admin (open it while signed in as the Desk). */
const EG_GAME             = 'escaro';                              // -> database file data/escaro.sqlite (= DB_FILE)
const EG_TITLE            = 'Escaro EVOTE escrow';
const EVOTE_URL           = 'http://127.0.0.1/evote/index.php';    // server-side URL of the EVOTE index.php
const EG_DATA_DIR         = __DIR__ . '/data';                     // best: a folder outside the web root (move DB_FILE with it)
const EG_PRACTICE         = false;                                 // no practice chips on an escrow site
const EG_RETURN_IDLE_DAYS = 0;                                     // accounts have passwords: never auto-return balances

const DEFAULT_SETTINGS = [
    'site_name'     => 'Escaro',
    'tagline'       => 'Trusted 3-party escrow ledger',
    'fee_pct'       => '2.5',
    'currency'      => 'USD',
    'support_email' => 'support@your-domain.example',
    'payment_link'  => 'https://YOUR-PAYMENT-PROVIDER.example/checkout?amount={amount}&currency={currency}&ref={code}',
    'verify_link'   => 'https://YOUR-DOMAIN.example/index.php?page=verify&code={code}',
    'observer_share'     => '40',      // % of the Desk fee paid to the deal's Observer
    'observer_extra_pct' => '0',       // extra % of the amount for the Observer, on top of the Desk fee (seller pays)
    'observer_when'      => 'always',  // 'always' = every completed deal, 'arbitrated' = only when the Observer settles it
    'observer_on_refund' => '0',       // 1 = an Observer refund still pays the Observer's share (out of the refund)
];

/* ═════════════════ 2 · CORE ═════════════════ */

error_reporting(E_ALL); ini_set('display_errors','0');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: frame-ancestors 'none'");
header('Referrer-Policy: same-origin');

session_name('escaro_sess');
session_set_cookie_params(['httponly'=>true,'samesite'=>'Lax',
    'secure'=>(!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off')]);
session_start();
require __DIR__ . '/evote-games.php';
if (DB_FILE !== EG_DATA_DIR . '/' . EG_GAME . '.sqlite') {
    http_response_code(500); exit('Config: DB_FILE must be EG_DATA_DIR/EG_GAME.sqlite (one database for deals and EVOTE).');
}

function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $dir = dirname(DB_FILE);
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
        @file_put_contents($dir.'/.htaccess', "Require all denied\n");
        @file_put_contents($dir.'/index.html', '');
    }
    $pdo = eg_db();                    // same file as DB_FILE, shared with the EVOTE wallet layer
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    
    $pdo->exec("CREATE TABLE IF NOT EXISTS users(
        id INTEGER PRIMARY KEY, username TEXT UNIQUE NOT NULL, email TEXT, pass TEXT NOT NULL,
        role TEXT NOT NULL DEFAULT 'user', rating_avg REAL DEFAULT 0, rating_count INTEGER DEFAULT 0,
        created TEXT NOT NULL, fail INTEGER DEFAULT 0, locked_until INTEGER DEFAULT 0)");
        
    $pdo->exec("CREATE TABLE IF NOT EXISTS settings(k TEXT PRIMARY KEY, v TEXT)");
    
    $pdo->exec("CREATE TABLE IF NOT EXISTS deals(
        id INTEGER PRIMARY KEY, code TEXT UNIQUE NOT NULL, 
        creator_id INTEGER NOT NULL, creator_role TEXT NOT NULL, 
        counter_id INTEGER, counter_name TEXT, counter_email TEXT,
        observer_id INTEGER, observer_name TEXT,
        amount REAL NOT NULL, currency TEXT NOT NULL, fee_pct REAL NOT NULL,
        item TEXT, serial_proof TEXT, status TEXT NOT NULL DEFAULT 'awaiting_payment',
        payment_ref TEXT, created TEXT NOT NULL, updated TEXT NOT NULL)");
        
    $pdo->exec("CREATE TABLE IF NOT EXISTS events(
        id INTEGER PRIMARY KEY, deal_id INTEGER NOT NULL, actor TEXT, action TEXT, created TEXT)");
        
    $pdo->exec("CREATE TABLE IF NOT EXISTS disputes(
        id INTEGER PRIMARY KEY, deal_id INTEGER NOT NULL, opened_by TEXT, reason TEXT,
        status TEXT DEFAULT 'open', resolution TEXT, created TEXT, resolved_at TEXT)");
        
    $pdo->exec("CREATE TABLE IF NOT EXISTS messages(
        id INTEGER PRIMARY KEY, deal_id INTEGER NOT NULL, sender_id INTEGER, sender_role TEXT,
        body TEXT NOT NULL, created TEXT NOT NULL)");
        
    $pdo->exec("CREATE TABLE IF NOT EXISTS ratings(
        id INTEGER PRIMARY KEY, deal_id INTEGER NOT NULL, rater_id INTEGER NOT NULL,
        rated_id INTEGER NOT NULL, score INTEGER NOT NULL, comment TEXT, created TEXT NOT NULL,
        UNIQUE(deal_id, rater_id, rated_id))");

    /* EVOTE */
    $pdo->exec("CREATE TABLE IF NOT EXISTS ev_accounts(user_id INTEGER PRIMARY KEY, bal_m INTEGER NOT NULL DEFAULT 0 CHECK(bal_m>=0), addr TEXT NOT NULL DEFAULT '')");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ev_ledger(id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, deal_id INTEGER, kind TEXT NOT NULL,
        delta_m INTEGER NOT NULL, note TEXT NOT NULL DEFAULT '', created TEXT NOT NULL)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ev_ledger_user ON ev_ledger(user_id, id)");
    /* AUCTIONS (auction.php): listings, bids, money held for bids / pre-buy pledges, and the orders they become */
    $pdo->exec("CREATE TABLE IF NOT EXISTS au_categories(id INTEGER PRIMARY KEY, name TEXT UNIQUE NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS au_auctions(id INTEGER PRIMARY KEY, seller_id INTEGER NOT NULL, observer_id INTEGER NOT NULL,
        category_id INTEGER, title TEXT NOT NULL, description TEXT NOT NULL, kind TEXT NOT NULL DEFAULT 'standard',
        start_m INTEGER NOT NULL DEFAULT 0, buy_now_m INTEGER NOT NULL DEFAULT 0, current_m INTEGER NOT NULL DEFAULT 0, incr_m INTEGER NOT NULL DEFAULT 1000,
        qty_total INTEGER NOT NULL DEFAULT 1, min_pool_qty INTEGER NOT NULL DEFAULT 1, prebuy_m INTEGER NOT NULL DEFAULT 0, ship_date TEXT,
        ends_at INTEGER NOT NULL, status TEXT NOT NULL DEFAULT 'active', image_url TEXT, hits INTEGER NOT NULL DEFAULT 0, created TEXT NOT NULL)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_au_status ON au_auctions(status, ends_at)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS au_bids(id INTEGER PRIMARY KEY, auction_id INTEGER NOT NULL, user_id INTEGER NOT NULL, amount_m INTEGER NOT NULL, created TEXT NOT NULL)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_au_bids ON au_bids(auction_id, amount_m)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS au_holds(id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, auction_id INTEGER NOT NULL, kind TEXT NOT NULL,
        amount_m INTEGER NOT NULL CHECK(amount_m>=0), qty INTEGER NOT NULL DEFAULT 1, addr TEXT, status TEXT NOT NULL DEFAULT 'held', deal_id INTEGER,
        created TEXT NOT NULL, updated TEXT NOT NULL)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_au_holds ON au_holds(auction_id, status)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS au_orders(id INTEGER PRIMARY KEY, auction_id INTEGER NOT NULL, buyer_id INTEGER NOT NULL, qty INTEGER NOT NULL,
        amount_m INTEGER NOT NULL, kind TEXT NOT NULL, deal_id INTEGER, addr TEXT, shipped INTEGER NOT NULL DEFAULT 0, created TEXT NOT NULL)");
    $dcols = array_column($pdo->query("PRAGMA table_info(deals)")->fetchAll(), 'name');
    foreach (['amount_m','held_m','paid_m','fee_m','refund_m','obs_m','obs_refund'] as $c)
        if (!in_array($c, $dcols, true)) $pdo->exec("ALTER TABLE deals ADD COLUMN $c INTEGER NOT NULL DEFAULT 0");
    foreach (['obs_share' => "REAL NOT NULL DEFAULT 0", 'obs_extra' => "REAL NOT NULL DEFAULT 0", 'obs_when' => "TEXT NOT NULL DEFAULT 'always'"] as $c => $t)
        if (!in_array($c, $dcols, true)) $pdo->exec("ALTER TABLE deals ADD COLUMN $c $t");      // old deals: no Observer share

    $st = $pdo->prepare("INSERT OR IGNORE INTO settings(k,v) VALUES(?,?)");
    foreach (DEFAULT_SETTINGS as $k=>$v) $st->execute([$k,$v]);
    return $pdo;
}

/* helpers */
function e(?string $s): void { echo htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function esc(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function go(string $u): never { header('Location: '.$u); exit; }
function now(): string { return gmdate('Y-m-d H:i:s'); }

function app_url(string $qs = ''): string {
    $base = $_SERVER['SCRIPT_NAME'] ?? '/index.php';
    if (substr($base, -1) === '/') $base .= 'index.php';
    if (defined('ESCARO_LIB')) $base = rtrim(str_replace('\\', '/', dirname($base)), '/') . '/index.php';   // on auction.php: Escaro's own page
    if ($qs !== '' && substr($qs, 0, 1) === '#') return $base . $qs;
    return $base . ($qs !== '' ? '?' . $qs : '');
}

function abs_url(): string {
    $proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host  = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $base  = $_SERVER['SCRIPT_NAME'] ?? '/index.php';
    if (substr($base, -1) === '/') $base .= 'index.php';
    return $proto . '://' . $host . $base;
}

function setting(string $k, ?string $fb=null): ?string {
    $st = db()->prepare("SELECT v FROM settings WHERE k=?"); $st->execute([$k]);
    $v = $st->fetchColumn();
    return ($v===false || $v===null || $v==='') ? $fb : $v;
}
function set_setting(string $k, string $v): void {
    $st = db()->prepare("INSERT INTO settings(k,v) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v");
    $st->execute([$k,$v]);
}
function csrf(): string { if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32)); return $_SESSION['csrf']; }
function csrf_field(): string { return '<input type="hidden" name="csrf" value="'.csrf().'">'; }
function csrf_check(): void { if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) { http_response_code(419); exit('Invalid session token.'); } }
function flash_set(string $t, string $m): void { $_SESSION['flash'] = [$t,$m]; }
function flash_get(): ?array { if (!empty($_SESSION['flash'])) { $f=$_SESSION['flash']; unset($_SESSION['flash']); return $f; } return null; }

/* AES-256-GCM field encryption */
function enc(string $plain): string {
    if ($plain==='') return '';
    $key = hash('sha256', APP_KEY, true); $iv = random_bytes(12); $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return base64_encode($iv.$tag.$ct);
}
function dec(?string $blob): string {
    if (!$blob) return '';
    $raw = base64_decode($blob, true);
    if ($raw===false || strlen($raw)<29) return '';
    $pt = openssl_decrypt(substr($raw,28), 'aes-256-gcm', hash('sha256', APP_KEY, true),
        OPENSSL_RAW_DATA, substr($raw,0,12), substr($raw,12,16));
    return $pt===false ? '' : $pt;
}

/* auth */
function current_user(): ?array {
    if (empty($_SESSION['uid'])) return null;
    static $u = false;
    if ($u===false) { $st=db()->prepare("SELECT * FROM users WHERE id=?"); $st->execute([$_SESSION['uid']]); $u = $st->fetch() ?: null; }
    return $u;
}
function is_admin(?array $u): bool { return $u && $u['role']==='admin'; }
function require_user(): array { $u=current_user(); if(!$u){ flash_set('error','Sign in to do that.'); go(app_url()); } return $u; }

/* deals */
function gen_code(): string {
    $A='ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    do {
        $s=''; for($i=0;$i<8;$i++) $s .= $A[random_int(0,strlen($A)-1)];
        $code = 'ESC-'.substr($s,0,4).'-'.substr($s,4,4);
        $st=db()->prepare("SELECT 1 FROM deals WHERE code=?"); $st->execute([$code]);
    } while ($st->fetchColumn());
    return $code;
}
function deal_by_code(string $code): ?array {
    $st=db()->prepare("SELECT d.*, 
        u.username creator_username, u.rating_avg creator_avg, u.rating_count creator_cnt,
        c.username counter_username, c.rating_avg counter_avg, c.rating_count counter_cnt,
        o.username observer_username, o.rating_avg observer_avg, o.rating_count observer_cnt
        FROM deals d 
        LEFT JOIN users u ON u.id=d.creator_id 
        LEFT JOIN users c ON c.id=d.counter_id 
        LEFT JOIN users o ON o.id=d.observer_id 
        WHERE d.code=?");
    $st->execute([$code]); $d=$st->fetch(); return $d ?: null;
}
function side_of(array $d, ?array $u): ?string {
    if (!$u) return null;
    if ((int)$d['creator_id']===(int)$u['id']) return $d['creator_role'];
    if ($d['counter_id'] && (int)$d['counter_id']===(int)$u['id']) return $d['creator_role']==='buyer' ? 'seller' : 'buyer';
    if ($d['observer_id'] && (int)$d['observer_id']===(int)$u['id']) return 'observer';
    return null;
}
function party_names(array $d): array { 
    $cr = $d['creator_username'] ?? '—';
    $co = $d['counter_username'] ?? ($d['counter_name'] !== '' ? $d['counter_name'].' (invited)' : 'seat open');
    $ob = $d['observer_username'] ?? ($d['observer_name'] !== '' ? $d['observer_name'].' (invited)' : 'seat open');
    if ($d['creator_role']==='buyer') return [$cr, $co, $ob];
    return [$co, $cr, $ob];
}
function log_event(int $dealId, string $actor, string $action): void {
    $p=db()->prepare("INSERT INTO events(deal_id,actor,action,created) VALUES(?,?,?,?)");
    $p->execute([$dealId,$actor,$action,now()]);
    db()->prepare("UPDATE deals SET updated=? WHERE id=?")->execute([now(),$dealId]);
}
const ALL_STATUSES = ['awaiting_payment','paid','shipped','delivered','released','refunded','disputed','cancelled'];
function status_meta(string $s): array {
    return ['awaiting_payment'=>['Awaiting funding','st-await'], 'paid'=>['Held in escrow','st-held'],
        'shipped'=>['Shipped · proof locked','st-shipped'], 'delivered'=>['Delivered · pending release','st-delivered'], 
        'released'=>['Released · complete','st-released'],
        'refunded'=>['Refunded to buyer','st-refunded'], 'disputed'=>['Under dispute','st-disputed'],
        'cancelled'=>['Cancelled','st-cancelled']][$s] ?? [$s,''];
}
function money(float $n, string $cur): string {
    if ($cur==='EVOTE') return eg_fmt((int)round($n*EG_M)).' EVOTE';
    $sym=['USD'=>'$','EUR'=>'€','GBP'=>'£','CAD'=>'C$','AUD'=>'A$'];
    $f=number_format($n,2);
    return isset($sym[$cur]) ? $sym[$cur].$f : $f.' '.$cur;
}
function render_tpl(string $tpl, array $vars): string {
    $m=[]; foreach ($vars as $k=>$v) $m['{'.$k.'}']=(string)$v; return strtr($tpl,$m);
}
function render_stars(float $avg, int $count): string {
    if ($count === 0) return '<span class="lbl" style="font-size:10px;margin-left:6px;vertical-align:middle">New</span>';
    $html = '<span class="stars" style="vertical-align:middle" title="'.number_format($avg,1).' out of 5 ('.$count.' reviews)">';
    for ($i = 1; $i <= 5; $i++) {
        $html .= $i <= round($avg) ? '★' : '<span class="empty">★</span>';
    }
    $html .= '</span>';
    return $html;
}

/* ═════════════════ 2b · EVOTE ESCROW ═════════════════
   EVOTE is a deal currency like the others, but its money really moves inside the site:
   - every account has an EVOTE balance (deposit a voucher / signed transfer made out to the site
     address; withdraw whole coins, signed by the site wallet loaded in ?admin)
   - the buyer funds an EVOTE deal from that balance; the amount is then HELD on the deal
     (deals.held_m) - it is counted as owed, so the admin's ?admin withdraw can never touch it
   - release pays the seller minus the deal's fee (the fee stays with the site = house profit),
     refund returns everything to the buyer. Money only ever moves out of held_m, and held_m is
     zeroed in the same conditional UPDATE, so a double click / two tabs / buyer + observer at the
     same moment can only pay once.
   Unit: milli-EVOTE (1 EVOTE = 1000), the same as the wallet layer. */

function is_evote(array $d): bool { return ($d['currency'] ?? '') === 'EVOTE'; }
function ev_fee_m(int $amountM, float $pct): int { return max(0, min($amountM, (int)floor($amountM * $pct / 100))); }
function ev_buyer_id(array $d): int  { return (int)($d['creator_role'] === 'buyer'  ? $d['creator_id'] : ($d['counter_id'] ?? 0)); }
function ev_seller_id(array $d): int { return (int)($d['creator_role'] === 'seller' ? $d['creator_id'] : ($d['counter_id'] ?? 0)); }
function ev_balance(int $uid): int {
    $q = db()->prepare('SELECT bal_m FROM ev_accounts WHERE user_id=?'); $q->execute([$uid]);
    $v = $q->fetchColumn(); $q->closeCursor(); return (int)($v ?: 0);
}
function ev_log(int $uid, int $delta, ?int $dealId, string $kind, string $note = ''): void {
    db()->prepare('INSERT INTO ev_ledger(user_id,deal_id,kind,delta_m,note,created) VALUES(?,?,?,?,?,?)')
        ->execute([$uid, $dealId, $kind, $delta, $note, now()]);
}
function ev_credit(int $uid, int $m, ?int $dealId, string $kind, string $note = ''): void {
    if ($m <= 0) return;
    db()->prepare('INSERT INTO ev_accounts(user_id,bal_m) VALUES(?,?) ON CONFLICT(user_id) DO UPDATE SET bal_m=bal_m+excluded.bal_m')->execute([$uid, $m]);
    ev_log($uid, $m, $dealId, $kind, $note);
}
function ev_debit(int $uid, int $m, ?int $dealId, string $kind, string $note = ''): bool {
    if ($m <= 0) return false;
    $q = db()->prepare('UPDATE ev_accounts SET bal_m=bal_m-? WHERE user_id=? AND bal_m>=?'); $q->execute([$m, $uid, $m]);
    if ($q->rowCount() !== 1) return false;
    ev_log($uid, -$m, $dealId, $kind, $note);
    return true;
}
/* everything the site owes: account balances + EVOTE held on deals (fees are the site's own) */
function ev_liability(): int {
    return (int)db()->query("SELECT COALESCE((SELECT SUM(bal_m) FROM ev_accounts),0) + COALESCE((SELECT SUM(held_m) FROM deals),0)
                             + COALESCE((SELECT SUM(amount_m) FROM au_holds WHERE status='held'),0)")->fetchColumn();
}
/* one money move: the wallet layer's lock (one at a time) + one write transaction (all or nothing) */
function ev_tx(callable $fn) {
    return eg_lock(function () use ($fn) {
        $pdo = db(); $pdo->exec('BEGIN IMMEDIATE');
        try { $r = $fn(); $pdo->exec('COMMIT'); return $r; }
        catch (Throwable $e) { $pdo->exec('ROLLBACK'); throw $e; }
    });
}
function ev_deal(int $id): array {
    $q = db()->prepare('SELECT * FROM deals WHERE id=?'); $q->execute([$id]); $d = $q->fetch(); $q->closeCursor();
    if (!$d) throw new RuntimeException('Deal not found.');
    return $d;
}
/* buyer pays the deal from their balance -> held. true, or an error message */
function ev_fund(int $dealId, array $u): string|bool {
    return ev_tx(function () use ($dealId, $u) {
        $d = ev_deal($dealId);
        if (!is_evote($d) || $d['status'] !== 'awaiting_payment' || (int)$d['held_m'] !== 0) return 'This deal is no longer waiting for funding.';
        if (ev_buyer_id($d) !== (int)$u['id']) return 'Only the buyer can fund this deal.';
        if (!ev_seller_id($d)) return 'The seller has not joined this deal yet. Wait until they claim their seat, so you can see who you would be paying.';
        $amt = (int)$d['amount_m'];
        if ($amt <= 0) return 'This deal has no EVOTE amount.';
        if (!ev_debit((int)$u['id'], $amt, $dealId, 'fund', $d['code'])) {
            return 'Not enough EVOTE on your balance: you have ' . eg_fmt(ev_balance((int)$u['id'])) . ', this deal needs ' . eg_fmt($amt) . '. Deposit more on the Wallet page.';
        }
        $q = db()->prepare("UPDATE deals SET status='paid', held_m=?, updated=? WHERE id=? AND status='awaiting_payment' AND held_m=0");
        $q->execute([$amt, now(), $dealId]);
        if ($q->rowCount() !== 1) throw new RuntimeException('The deal changed while funding - nothing was taken, try again.');
        log_event($dealId, $u['username'], 'evote_funded');
        return true;
    });
}
/* How a settled amount splits (integer units: milli-EVOTE, or cents for display of other currencies).
   The Observer's terms are locked on the deal when it is created:
     obs_share  = % of the Desk fee that goes to the Observer
     obs_extra  = extra % of the amount for the Observer, on top of the Desk fee (paid by the seller on release)
     obs_when   = 'always' (every completed deal) | 'arbitrated' (only when the Observer settles it themselves)
     obs_refund = 1: when the Observer refunds a deal, their share comes out of the refund
   Returns ['fee' => Desk fee incl. the Observer's cut of it, 'house', 'obs', 'payee' (seller on release, buyer on refund)] */
function obs_split(int $amt, array $d, string $out, bool $byObs): array {
    $fee   = ev_fee_m($amt, (float)$d['fee_pct']);
    $share = (int)floor($fee * max(0, min(100, (float)($d['obs_share'] ?? 0))) / 100);
    $extra = (int)floor($amt * max(0, min(25, (float)($d['obs_extra'] ?? 0))) / 100);
    $qual  = (int)($d['observer_id'] ?? 0) > 0 && (($d['obs_when'] ?? 'always') === 'always' || $byObs);
    if ($out === 'release') {
        $obs = $qual ? $share + $extra : 0;
        return ['fee' => $fee, 'house' => $fee - ($qual ? $share : 0), 'obs' => $obs, 'payee' => $amt - $fee - ($qual ? $extra : 0)];
    }
    $obs = ($byObs && $qual && (int)($d['obs_refund'] ?? 0) === 1) ? min($amt, $share + $extra) : 0;
    return ['fee' => 0, 'house' => 0, 'obs' => $obs, 'payee' => $amt - $obs];
}
/* the held EVOTE leaves the deal exactly once. $out 'release' (seller, minus fees) | 'refund' (buyer).
   $event = the deal event to log (funds_released, force_refunded, ...); $byObs = the deal's Observer settled it.
   true, or an error message */
function ev_settle(int $dealId, string $out, string $actor, string $event, bool $byObs = false): string|bool {
    return ev_tx(function () use ($dealId, $out, $actor, $event, $byObs) {
        $d = ev_deal($dealId);
        $held = (int)$d['held_m'];
        if ($held <= 0) return in_array($d['status'], ['released', 'refunded'], true)
            ? 'This deal was already settled - its EVOTE has been paid out.'
            : 'No EVOTE is held for this deal (it was never funded), so there is nothing to ' . ($out === 'release' ? 'release.' : 'refund. Cancel it instead.');
        $to = $out === 'release' ? ev_seller_id($d) : ev_buyer_id($d);
        if (!$to) return 'That seat is empty - nobody to pay.';
        $sp = obs_split($held, $d, $out, $byObs);
        $q = db()->prepare('UPDATE deals SET held_m=0, status=?, paid_m=paid_m+?, fee_m=fee_m+?, obs_m=obs_m+?, refund_m=refund_m+?, updated=? WHERE id=? AND held_m=?');
        $q->execute([$out === 'release' ? 'released' : 'refunded', $out === 'release' ? $sp['payee'] : 0, $sp['house'], $sp['obs'],
                      $out === 'refund' ? $sp['payee'] : 0, now(), $dealId, $held]);
        if ($q->rowCount() !== 1) return 'This deal was already settled.';
        if ($sp['payee'] + $sp['house'] + $sp['obs'] !== $held) throw new RuntimeException('split does not add up');   // never pays more than held
        ev_credit($to, $sp['payee'], $dealId, $out, $d['code']);
        if ($sp['obs'] > 0) ev_credit((int)$d['observer_id'], $sp['obs'], $dealId, 'observer', $d['code']);
        if ($sp['house'] > 0) ev_log(0, $sp['house'], $dealId, 'fee', $d['code']);          // user 0 = the site (house)
        db()->prepare("UPDATE disputes SET status='resolved', resolution=?, resolved_at=? WHERE deal_id=? AND status='open'")
            ->execute([$out === 'release' ? 'released to seller' : 'refunded to buyer', now(), $dealId]);
        log_event($dealId, $actor, $event);
        log_event($dealId, 'escrow', $out === 'release' ? 'evote_paid_seller' : 'evote_refunded');
        if ($sp['obs'] > 0) log_event($dealId, 'escrow', 'evote_paid_observer');
        return true;
    });
}

eg_add_liability(fn(): int => ev_liability());
if (defined('ESCARO_LIB')) return;          // auction.php (a module) loads the functions above + the page helpers below, not this page
if (isset($_GET['admin']) || isset($_GET['eg'])) {
    $GLOBALS['__eg_routed'] = true;
    if (!is_admin(current_user())) { http_response_code(403); exit('The EVOTE site-wallet admin is for the Desk: sign in to Escaro as the Desk first.'); }
    if (isset($_GET['eg']) && !in_array($_GET['eg'], ['state','admin','admin_setup'], true)) { http_response_code(404); exit('not here'); }
    eg_route();
}

/* ═════════════════ 3 · WEBHOOK STUB ═════════════════ */
if (($_GET['page'] ?? '')==='webhook') {
    $code=$_POST['code']??''; $status=$_POST['status']??''; $sig=$_POST['sig']??'';
    $ok = WEBHOOK_SECRET!=='' && hash_equals(hash_hmac('sha256', $code.'|'.$status, WEBHOOK_SECRET), $sig);
    if ($ok && ($d=deal_by_code($code))) {
        if ($status==='paid' && $d['status']==='awaiting_payment' && !is_evote($d)) {
            db()->prepare("UPDATE deals SET status='paid', updated=? WHERE id=?")->execute([now(),$d['id']]);
            log_event($d['id'],'processor webhook','payment_confirmed');
        }
    }
    http_response_code($ok?200:403); exit($ok?'ok':'bad signature');
}

/* ═════════════════ 4 · POST ROUTER ═════════════════ */
if ($_SERVER['REQUEST_METHOD']==='POST') {
    csrf_check();
    $act = $_POST['action'] ?? '';

    /* ── EVOTE: deposit / withdraw / fund a deal ── */
    if ($act === 'ev_deposit') {
        $u = require_user(); $uid = (int)$u['id'];
        try {
            if (eg_site_addr() === '') throw new RuntimeException('EVOTE deposits are not set up yet - the Desk has to load the site wallet first.');
            $body = eg_redeem_body(trim((string)($_POST['voucher'] ?? '')));
            $res = eg_lock(function () use ($body, $uid) {
                $r = eg_evote('redeem', $body);                       // network call: outside the DB transaction
                return ev_tx(function () use ($r, $uid) {
                    $credit = 0; $from = ''; $notes = [];
                    foreach ($r['items'] ?? [] as $it) {
                        if (($it['status'] ?? '') !== 'deposited' || ($it['to'] ?? '') !== eg_site_addr()) {
                            $notes[] = ($it['status'] ?? '?') . (isset($it['err']) ? ': ' . $it['err'] : ''); continue;
                        }
                        $ins = db()->prepare('INSERT OR IGNORE INTO eg_deposits(line_hash,player,weight,from_addr,ts) VALUES(?,?,?,?,?)');
                        $ins->execute([$it['hash'], 'user:' . $uid, (int)$it['amount'], (string)$it['from'], time()]);
                        if ($ins->rowCount() === 1) { $credit += (int)$it['amount']; $from = $from ?: (string)$it['from']; }
                    }
                    if ($credit > 0) {
                        ev_credit($uid, $credit * EG_M, null, 'deposit', $from);
                        db()->prepare("UPDATE ev_accounts SET addr=CASE WHEN addr='' THEN ? ELSE addr END WHERE user_id=?")->execute([$from, $uid]);
                    }
                    return ['credit' => $credit, 'notes' => $notes];
                });
            });
            if ($res['credit'] > 0) flash_set('ok', 'Deposited ' . $res['credit'] . ' EVOTE to your balance.');
            else flash_set('error', 'Nothing was credited - is the voucher made out to this site\'s address, and not used before?' . ($res['notes'] ? ' (' . implode('; ', array_slice($res['notes'], 0, 3)) . ')' : ''));
        } catch (Throwable $e) { flash_set('error', $e->getMessage()); }
        go(app_url('page=wallet'));
    }

    if ($act === 'ev_withdraw') {
        $u = require_user(); $uid = (int)$u['id'];
        $to = trim((string)($_POST['to'] ?? '')); $w = (int)($_POST['weight'] ?? 0);
        try {
            if (!eg_is_address($to)) throw new RuntimeException('Enter a valid EVOTE address (key id or E2 address).');
            if ($to === eg_site_addr()) throw new RuntimeException('That is the site address - use your own.');
            if ($w < 1 || (string)$w !== trim((string)($_POST['weight'] ?? ''))) throw new RuntimeException('Withdraw a whole number of EVOTE (coins can\'t be split).');
            $res = eg_lock(function () use ($uid, $to, $w) {
                $key = eg_site_key();
                if (!$key) throw new RuntimeException('The site wallet is not loaded - ask the Desk.');
                if (ev_balance($uid) < $w * EG_M) throw new RuntimeException('Not enough EVOTE: you have ' . eg_fmt(ev_balance($uid)) . ' (EVOTE held on your deals is not part of your balance).');
                $plan = eg_send_coins($key, $to, $w);                   // picks an exact set of whole coins (or explains why not)
                $cid = ev_tx(function () use ($uid, $to, $w, $plan) {
                    if (!ev_debit($uid, $w * EG_M, null, 'withdraw', $to)) throw new RuntimeException('Not enough EVOTE on your balance.');
                    db()->prepare('UPDATE ev_accounts SET addr=? WHERE user_id=?')->execute([$to, $uid]);
                    db()->prepare('INSERT INTO eg_cashouts(player,to_addr,weight,coins,status,ts) VALUES(?,?,?,?,?,?)')->execute(['user:' . $uid, $to, $w, $plan['coins'], 'signing', time()]);
                    return (int)db()->lastInsertId();
                });
                $sent = 0; $err = '';
                try {
                    $r = eg_evote('redeem', ['lines' => $plan['lines'], 'to' => $to]);
                    $sent = (int)($r['to']['weight'] ?? 0);
                    foreach ($r['items'] ?? [] as $it) if (($it['status'] ?? '') !== 'deposited') $err .= ($it['status'] ?? '?') . ' ' . ($it['err'] ?? '') . '; ';
                } catch (Throwable $e) { $err = $e->getMessage(); }
                $sent = max(0, min($w, $sent));
                ev_tx(function () use ($uid, $w, $sent, $err, $cid) {
                    if ($w - $sent > 0) ev_credit($uid, ($w - $sent) * EG_M, null, 'withdraw_back', trim($err));
                    db()->prepare('UPDATE eg_cashouts SET status=?, detail=? WHERE id=?')->execute([$sent === $w ? 'sent' : ($sent ? 'partial' : 'failed'), trim($err), $cid]);
                });
                return ['sent' => $sent, 'err' => trim($err)];
            });
            if ($res['sent'] > 0) flash_set('ok', "Sent {$res['sent']} EVOTE to your address." . ($res['sent'] < $w ? " The rest is back on your balance ({$res['err']})." : ''));
            else flash_set('error', 'Withdrawal failed, your balance is unchanged: ' . $res['err']);
        } catch (Throwable $e) { flash_set('error', $e->getMessage()); }
        go(app_url('page=wallet'));
    }

    if ($act === 'fund_evote') {
        $u = require_user();
        $d = deal_by_code(trim($_POST['code'] ?? ''));
        if (!$d) { flash_set('error', 'Deal not found.'); go(app_url()); }
        try {
            $r = ev_fund((int)$d['id'], $u);
            if ($r === true) flash_set('ok', 'Paid ' . eg_fmt((int)$d['amount_m']) . ' EVOTE from your balance - it is now held in escrow.');
            else flash_set('error', $r);
        } catch (Throwable $e) { flash_set('error', $e->getMessage()); }
        go(app_url('page=deal&code=' . $d['code']));
    }

    if ($act==='register') {
        $un=trim($_POST['username']??''); $em=trim($_POST['email']??''); $pw=$_POST['password']??'';
        if (!preg_match('/^[A-Za-z0-9_.-]{3,24}$/',$un)) { flash_set('error','Username: 3–24 letters, digits, _ . -'); go(app_url('#auth')); }
        if (strlen($pw)<8) { flash_set('error','Password must be at least 8 characters.'); go(app_url('#auth')); }
        if ($em!=='' && !filter_var($em,FILTER_VALIDATE_EMAIL)) { flash_set('error','That email does not look valid.'); go(app_url('#auth')); }
        $st=db()->prepare("SELECT 1 FROM users WHERE username=?"); $st->execute([$un]);
        if ($st->fetchColumn()) { flash_set('error','That username is taken.'); go(app_url('#auth')); }
        $count=(int)db()->query("SELECT COUNT(*) FROM users")->fetchColumn();
        $role=(FIRST_USER_IS_ADMIN && $count===0) ? 'admin' : 'user';
        db()->prepare("INSERT INTO users(username,email,pass,role,created) VALUES(?,?,?,?,?)")
            ->execute([$un,$em,password_hash($pw,PASSWORD_DEFAULT),$role,now()]);
        session_regenerate_id(true); $_SESSION['uid']=(int)db()->lastInsertId();
        flash_set('ok', $role==='admin' ? 'Welcome, Desk operator. You run this ledger now.' : 'Account created. Welcome to the ledger.');
        go(app_url());
    }

    if ($act==='login') {
        $un=trim($_POST['username']??''); $pw=$_POST['password']??'';
        $st=db()->prepare("SELECT * FROM users WHERE username=?"); $st->execute([$un]); $u=$st->fetch();
        if ($u) {
            if ((int)$u['locked_until']>time()) { flash_set('error','Too many attempts. Locked for '.ceil(((int)$u['locked_until']-time())/60).' min.'); go(app_url('#auth')); }
            if (password_verify($pw,$u['pass'])) {
                db()->prepare("UPDATE users SET fail=0, locked_until=0 WHERE id=?")->execute([$u['id']]);
                session_regenerate_id(true); $_SESSION['uid']=(int)$u['id'];
                flash_set('ok','Signed in as '.$u['username'].'.'); go(app_url());
            }
            $fail=(int)$u['fail']+1;
            db()->prepare("UPDATE users SET fail=?, locked_until=? WHERE id=?")->execute([$fail, $fail>=5 ? time()+900 : 0, $u['id']]);
        }
        flash_set('error','Bad credentials. After 5 misses the account locks for 15 minutes.');
        go(app_url('#auth'));
    }

    if ($act==='logout') { session_destroy(); go(app_url()); }

    if ($act==='deal_create') {
        $u=require_user();
        $amount=round((float)($_POST['amount']??0),2);
        $cur=in_array($_POST['currency']??'',CURRENCIES,true)?$_POST['currency']:setting('currency','USD');
        $role=($_POST['my_role']??'')==='seller'?'seller':'buyer';
        $item=trim($_POST['item']??''); $cname=trim($_POST['counter_name']??''); $cemail=trim($_POST['counter_email']??'');
        $ob_un = trim($_POST['observer_username'] ?? '');
        $amountM = 0;
        if ($cur==='EVOTE') {
            $amountM = (int)(eg_parse_amount(trim((string)($_POST['amount'] ?? ''))) ?? 0);
            if ($amountM<=0) { flash_set('error','EVOTE amount: a number with up to 3 decimals.'); go(app_url('page=new')); }
            $amount = $amountM / EG_M;
        }
        
        if ($amount<=0 || $amount>100000000) { flash_set('error','Enter a real amount.'); go(app_url('page=new')); }
        if ($item==='' || mb_strlen($item)>2000) { flash_set('error','Describe the item under escrow.'); go(app_url('page=new')); }
        if ($ob_un === '') { flash_set('error', 'You must invite a trusted Observer.'); go(app_url('page=new')); }
        
        $st = db()->prepare("SELECT id, username FROM users WHERE username=?"); $st->execute([$ob_un]);
        $ob = $st->fetch();
        if (!$ob) { flash_set('error', 'Observer not found. They must have a registered account first.'); go(app_url('page=new')); }
        if ((int)$ob['id'] === (int)$u['id']) { flash_set('error', 'You cannot be your own Observer.'); go(app_url('page=new')); }
        
        $fee=(float)setting('fee_pct','2.5');
        $code=gen_code();
        db()->prepare("INSERT INTO deals(code,creator_id,creator_role,counter_name,counter_email,observer_id,observer_name,amount,currency,fee_pct,item,status,created,updated,amount_m,obs_share,obs_extra,obs_when,obs_refund)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,'awaiting_payment',?,?,?,?,?,?,?)")
            ->execute([$code,$u['id'],$role,$cname,enc($cemail),$ob['id'],$ob['username'],$amount,$cur,$fee,enc($item),now(),now(),$amountM,
                       (float)setting('observer_share','40'),(float)setting('observer_extra_pct','0'),setting('observer_when','always')==='arbitrated'?'arbitrated':'always',(int)setting('observer_on_refund','0')===1?1:0]);
        $id=(int)db()->lastInsertId();
        log_event($id,$u['username'],'created');
        log_event($id,$ob['username'],'observer_invited');
        flash_set('ok','Deal '.$code.' opened. Share its link with the counterparty.');
        go(app_url('page=deal&code='.$code));
    }

    if (in_array($act,['claim_seat','mark_paid','lock_proof','mark_delivered','confirm_release','open_dispute','cancel_deal'],true)) {
        $u=require_user();
        $d=deal_by_code(trim($_POST['code']??''));
        if (!$d) { flash_set('error','Deal not found.'); go(app_url()); }
        $back=app_url('page=deal&code='.$d['code']);
        $side=side_of($d,$u); $id=(int)$d['id'];

        if ($act==='claim_seat' && !$d['counter_id'] && (int)$d['creator_id']!==(int)$u['id'] && (int)$d['observer_id']!==(int)$u['id']) {
            db()->prepare("UPDATE deals SET counter_id=?, updated=? WHERE id=?")->execute([$u['id'],now(),$id]);
            log_event($id,$u['username'],'counter_claimed');
            flash_set('ok','Seat claimed.');
        }
        if ($act==='mark_paid' && $side==='buyer' && $d['status']==='awaiting_payment' && !is_evote($d)) {
            db()->prepare("UPDATE deals SET status='paid', payment_ref=?, updated=? WHERE id=?")
                ->execute([enc(trim($_POST['ref']??'')),now(),$id]);
            log_event($id,$u['username'],'payment_confirmed');
            flash_set('ok','Funds marked as held in escrow.');
        }
        if ($act==='lock_proof' && $side==='seller' && $d['status']==='paid') {
            $proof = trim($_POST['serial_proof'] ?? '');
            if ($proof === '') { flash_set('error', 'Proof cannot be empty.'); go($back); }
            db()->prepare("UPDATE deals SET serial_proof=?, status='shipped', updated=? WHERE id=?")
                ->execute([enc($proof), now(), $id]);
            log_event($id, $u['username'], 'proof_locked');
            flash_set('ok', 'Proof cryptographically sealed. Status updated to Shipped.');
        }
        if ($act==='mark_delivered' && $side==='seller' && in_array($d['status'],['paid','shipped'],true)) {
            db()->prepare("UPDATE deals SET status='delivered', updated=? WHERE id=?")->execute([now(),$id]);
            log_event($id,$u['username'],'delivery_marked');
            flash_set('ok','Delivery recorded.');
        }
        if ($act==='confirm_release' && $side==='buyer' && in_array($d['status'],['shipped','delivered'],true) && is_evote($d)) {
            $r = ev_settle($id, 'release', $u['username'], 'funds_released');
            flash_set($r===true ? 'ok' : 'error', $r===true ? 'EVOTE released to the seller. Deal complete.' : $r);
        } elseif ($act==='confirm_release' && $side==='buyer' && in_array($d['status'],['shipped','delivered'],true)) {
            db()->prepare("UPDATE deals SET status='released', updated=? WHERE id=?")->execute([now(),$id]);
            log_event($id,$u['username'],'funds_released');
            flash_set('ok','Funds released to the seller. Deal complete.');
        }
        if ($act==='open_dispute' && in_array($side,['buyer','seller'],true) && in_array($d['status'],['awaiting_payment','paid','shipped','delivered'],true)) {
            $reason=trim($_POST['reason']??'');
            if (mb_strlen($reason)<10) { flash_set('error','Give the Observer at least a sentence.'); go($back); }
            db()->prepare("UPDATE deals SET status='disputed', updated=? WHERE id=?")->execute([now(),$id]);
            db()->prepare("INSERT INTO disputes(deal_id,opened_by,reason,created) VALUES(?,?,?,?)")
                ->execute([$id,$u['username'],enc($reason),now()]);
            log_event($id,$u['username'],'dispute_opened');
            flash_set('error','Dispute opened. The Observer has been notified.');
        }
        if ($act==='cancel_deal' && (int)$d['creator_id']===(int)$u['id'] && $d['status']==='awaiting_payment' && (int)$d['held_m']===0) {
            db()->prepare("UPDATE deals SET status='cancelled', updated=? WHERE id=? AND held_m=0")->execute([now(),$id]);
            log_event($id,$u['username'],'deal_cancelled');
            flash_set('ok','Deal cancelled before funding.');
        }
        go($back);
    }

    if ($act === 'send_message') {
        $u = require_user();
        $d = deal_by_code(trim($_POST['code'] ?? ''));
        if (!$d) go(app_url());
        $back = app_url('page=deal&code='.$d['code']);
        $side = side_of($d, $u);
        $id = (int)$d['id'];
        
        $body = trim($_POST['body'] ?? '');
        if ($body === '' || mb_strlen($body) > 2000) { flash_set('error', 'Message empty or too long.'); go($back); }
        
        $role = $side ?: (is_admin($u) ? 'desk' : 'guest');
        if ($role === 'guest') { flash_set('error', 'You are not part of this deal.'); go($back); }
        
        db()->prepare("INSERT INTO messages(deal_id, sender_id, sender_role, body, created) VALUES(?,?,?,?,?)")
            ->execute([$id, $u['id'], $role, enc($body), now()]);
        log_event($id, $u['username'], 'message_sent');
        go($back);
    }

    if (in_array($act, ['observer_release', 'observer_refund'], true)) {
        $u = require_user();
        $d = deal_by_code(trim($_POST['code'] ?? ''));
        if (!$d) go(app_url());
        $back = app_url('page=deal&code='.$d['code']);
        $id = (int)$d['id'];
        $side = side_of($d, $u);
        $isAdmin = is_admin($u);
        
        if ($side !== 'observer' && !$isAdmin) { flash_set('error', 'Only the Observer or Desk can arbitrate.'); go($back); }
        
        if (is_evote($d) && in_array($d['status'], ['paid', 'shipped', 'delivered', 'disputed'], true)) {
            $rel = $act === 'observer_release';
            $r = ev_settle($id, $rel ? 'release' : 'refund', $u['username'], $rel ? 'force_released' : 'force_refunded', $side === 'observer');
            flash_set($r===true ? 'ok' : 'error', $r===true ? ($rel ? 'EVOTE force-released to the seller (minus the fees).' : 'EVOTE force-refunded to the buyer.') : $r);
        } elseif (in_array($d['status'], ['paid', 'shipped', 'delivered', 'disputed'], true)) {
            $closeDp = db()->prepare("UPDATE disputes SET status='resolved', resolution=?, resolved_at=? WHERE deal_id=? AND status='open'");
            $closeDp->execute([$act === 'observer_release' ? 'released to seller' : 'refunded to buyer', now(), $id]);
            if ($act === 'observer_release') {
                db()->prepare("UPDATE deals SET status='released', updated=? WHERE id=?")->execute([now(), $id]);
                log_event($id, $u['username'], 'force_released');
                flash_set('ok', 'Funds force-released to seller based on evidence.');
            } else {
                db()->prepare("UPDATE deals SET status='refunded', updated=? WHERE id=?")->execute([now(), $id]);
                log_event($id, $u['username'], 'force_refunded');
                flash_set('ok', 'Funds force-refunded to buyer based on evidence.');
            }
        } else {
            flash_set('error', 'Deal cannot be arbitrated in its current state.');
        }
        go($back);
    }

    if ($act === 'submit_rating') {
        $u = require_user();
        $d = deal_by_code(trim($_POST['code'] ?? ''));
        if (!$d) go(app_url());
        $back = app_url('page=deal&code='.$d['code']);
        $id = (int)$d['id'];
        $side = side_of($d, $u);
        
        if (!$side) { flash_set('error', 'Only deal parties can rate.'); go($back); }
        if (!in_array($d['status'], ['released', 'refunded'], true)) { flash_set('error', 'Deal must be completed to rate.'); go($back); }
        
        $score = (int)($_POST['score'] ?? 0);
        $rated_id = (int)($_POST['rated_id'] ?? 0);
        $comment = trim($_POST['comment'] ?? '');
        
        if ($score < 1 || $score > 5) { flash_set('error', 'Invalid star rating.'); go($back); }
        if ($rated_id === (int)$u['id']) { flash_set('error', 'You cannot rate yourself.'); go($back); }
        
        // Ensure rated_id is actually in this deal
        $valid_targets = [(int)$d['creator_id'], (int)$d['counter_id'], (int)$d['observer_id']];
        if (!in_array($rated_id, $valid_targets, true) || $rated_id === 0) {
            flash_set('error', 'Invalid rating target.'); go($back);
        }

        $st = db()->prepare("SELECT 1 FROM ratings WHERE deal_id=? AND rater_id=? AND rated_id=?");
        $st->execute([$id, $u['id'], $rated_id]);
        if ($st->fetchColumn()) { flash_set('error', 'You already rated this person for this deal.'); go($back); }

        db()->prepare("INSERT INTO ratings(deal_id, rater_id, rated_id, score, comment, created) VALUES(?,?,?,?,?,?)")
            ->execute([$id, $u['id'], $rated_id, $score, enc($comment), now()]);
        
        $avg_st = db()->prepare("SELECT AVG(score) as avg, COUNT(*) as cnt FROM ratings WHERE rated_id=?");
        $avg_st->execute([$rated_id]);
        $stats = $avg_st->fetch();
        db()->prepare("UPDATE users SET rating_avg=?, rating_count=? WHERE id=?")
            ->execute([(float)$stats['avg'], (int)$stats['cnt'], $rated_id]);
            
        flash_set('ok', 'Rating submitted. Reputation updated.');
        go($back);
    }

    if (in_array($act,['admin_status','admin_resolve','admin_settings'],true)) {
        $u=require_user();
        if (!is_admin($u)) { flash_set('error','Desk only.'); go(app_url()); }

        if ($act==='admin_status') {
            $d=deal_by_code(trim($_POST['code']??'')); $ns=$_POST['status']??'';
            if ($d && in_array($ns,ALL_STATUSES,true) && is_evote($d) && $ns!==$d['status']) {
                $held=(int)$d['held_m'];
                if (in_array($ns,['released','refunded'],true)) {
                    $r = ev_settle((int)$d['id'], $ns==='released' ? 'release' : 'refund', 'desk', 'admin_status');
                    flash_set($r===true ? 'ok' : 'error', $r===true ? $d['code'].' → '.$ns.' (EVOTE paid out)' : $d['code'].': '.$r);
                } elseif ($held>0 && in_array($ns,['awaiting_payment','cancelled'],true)) {
                    flash_set('error',$d['code'].': '.eg_fmt($held).' EVOTE is held on this deal - set it to refunded instead (that returns it to the buyer).');
                } elseif ($held===0 && in_array($ns,['paid','shipped','delivered'],true)) {
                    flash_set('error',$d['code'].': no EVOTE is held on this deal, so it can\'t be marked funded - the buyer funds it from their balance.');
                } else {
                    db()->prepare("UPDATE deals SET status=?, updated=? WHERE id=?")->execute([$ns,now(),$d['id']]);
                    log_event((int)$d['id'],'desk','admin_status');
                    flash_set('ok',$d['code'].' → '.$ns);
                }
            } elseif ($d && in_array($ns,ALL_STATUSES,true) && !is_evote($d)) {
                db()->prepare("UPDATE deals SET status=?, updated=? WHERE id=?")->execute([$ns,now(),$d['id']]);
                log_event((int)$d['id'],'desk','admin_status');
                flash_set('ok',$d['code'].' → '.$ns);
            }
            go(app_url('page=admin'));
        }
        if ($act==='admin_resolve') {
            $did=(int)($_POST['dispute_id']??0); $out=$_POST['outcome']??'';
            $st=db()->prepare("SELECT * FROM disputes WHERE id=? AND status='open'"); $st->execute([$did]); $dp=$st->fetch();
            $dd = $dp ? ev_deal((int)$dp['deal_id']) : null;
            if ($dp && $dd && in_array($out,['release','refund'],true) && is_evote($dd)) {
                $r = ev_settle((int)$dd['id'], $out, 'desk', 'dispute_resolved');
                flash_set($r===true ? 'ok' : 'error', $r===true ? 'Dispute resolved: EVOTE '.($out==='release' ? 'released to the seller.' : 'refunded to the buyer.') : $r);
            } elseif ($dp && $dd && in_array($dd['status'],['released','refunded','cancelled'],true)) {
                db()->prepare("UPDATE disputes SET status='resolved', resolution=?, resolved_at=? WHERE id=?")->execute(['deal already '.$dd['status'],now(),$did]);
                flash_set('error','That deal was already '.$dd['status'].' - the dispute is closed, nothing changed.');
            } elseif ($dp && in_array($out,['release','refund'],true)) {
                $ns = $out==='release' ? 'released' : 'refunded';
                db()->prepare("UPDATE deals SET status=?, updated=? WHERE id=?")->execute([$ns,now(),$dp['deal_id']]);
                db()->prepare("UPDATE disputes SET status='resolved', resolution=?, resolved_at=? WHERE id=?")
                    ->execute($out==='release' ? ['released to seller',now(),$did] : ['refunded to buyer',now(),$did]);
                log_event((int)$dp['deal_id'],'desk','dispute_resolved');
                flash_set('ok','Dispute resolved: '.$ns.'.');
            }
            go(app_url('page=admin'));
        }
        if ($act==='admin_settings') {
            $allowed=['site_name','tagline','fee_pct','currency','support_email','payment_link','verify_link','observer_share','observer_extra_pct','observer_when','observer_on_refund'];
            if (isset($_POST['observer_share']) && !isset($_POST['observer_on_refund'])) $_POST['observer_on_refund']='0';   // unticked checkbox
            foreach ($allowed as $k) {
                if (!isset($_POST[$k])) continue;
                $v=trim($_POST[$k]);
                if ($k==='fee_pct') { $v=(string)max(0,min(25,(float)$v)); }
                if ($k==='observer_share') { $v=(string)max(0,min(100,(float)$v)); }
                if ($k==='observer_extra_pct') { $v=(string)max(0,min(25,(float)$v)); }
                if ($k==='observer_when') { $v=$v==='arbitrated'?'arbitrated':'always'; }
                if ($k==='observer_on_refund') { $v=$v==='1'?'1':'0'; }
                if ($k==='currency' && !in_array($v,CURRENCIES,true)) continue;
                set_setting($k,$v);
            }
            flash_set('ok','Settings saved.'); go(app_url('page=admin'));
        }
    }
}

/* ═════════════════ 5 · SHARED CHROME ═════════════════ */

function seal(int $s=40): void { ?>
<svg class="seal" viewBox="0 0 72 72" width="<?=$s?>" height="<?=$s?>" aria-hidden="true">
  <circle cx="36" cy="36" r="34" fill="none" stroke="currentColor" stroke-width="1.6"/>
  <circle cx="36" cy="36" r="29.5" fill="none" stroke="currentColor" stroke-width=".8" stroke-dasharray="2.4 3.2"/>
  <path d="M36 17c-5.2 3.5-10.4 4.4-13.6 4.6 0 13.2 4.8 23.4 13.6 28.6 8.8-5.2 13.6-15.4 13.6-28.6-3.2-.2-8.4-1.1-13.6-4.6z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/>
  <circle cx="36" cy="32.6" r="3.7" fill="currentColor"/>
  <path d="M36 35.2l2.8 9h-5.6z" fill="currentColor"/>
</svg><?php }

function tline(string $status, bool $mini=false): void {
    $steps=['Funded','Shipped','Released'];
    $idx=['awaiting_payment'=>0,'paid'=>1,'shipped'=>2,'delivered'=>2,'released'=>3,'refunded'=>3,'disputed'=>1,'cancelled'=>-1][$status] ?? -1;
    echo '<div class="tline'.($mini?' mini':'').'">';
    foreach ($steps as $i=>$lbl) {
        $cls = $i<$idx ? 'done' : ($i===$idx ? 'now' : '');
        echo '<div class="tstep '.$cls.'"><i></i><span>'.esc($lbl).'</span></div>';
    }
    echo '</div>';
}

function html_head(string $title): void { $site=esc(setting('site_name','Escaro')); ?>
<!doctype html><html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=esc($title)?> · <?=$site?></title>
<link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 72 72'%3E%3Ccircle cx='36' cy='36' r='32' fill='%230a1e18' stroke='%23c9a02e' stroke-width='3'/%3E%3Ccircle cx='36' cy='31' r='6' fill='%23c9a02e'/%3E%3Cpath d='M36 35l5 15h-10z' fill='%23c9a02e'/%3E%3C/svg%3E">
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Fraunces:ital,opsz,wght@0,9..144,300..900;1,9..144,300..900&family=IBM+Plex+Mono:wght@400;500;600&family=Public+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
<style>
*{box-sizing:border-box;margin:0;padding:0}
:root{
 --ink:#0a1e18;--ink2:#0f2a21;--paper:#f5efe0;--paper2:#ece3cc;--pline:#cfc3a2;
 --green:#1d6f4b;--green-d:#0f4a31;--gold:#c9a02e;--gold-l:#e8c96a;--red:#96352a;--slate:#2d5a74;--mut:#7c7150;
 --disp:'Fraunces',Georgia,serif;--body:'Public Sans',system-ui,sans-serif;--mono:'IBM Plex Mono',ui-monospace,monospace}
html{scroll-behavior:smooth}
body{font-family:var(--body);color:#efe9d6;background:var(--ink);min-height:100vh;background-image:
 radial-gradient(1100px 520px at 85% -8%,rgba(201,160,46,.10),transparent 60%),
 radial-gradient(900px 620px at -10% 108%,rgba(29,111,75,.28),transparent 60%);background-attachment:fixed}
body::before{content:'';position:fixed;inset:-10%;z-index:0;pointer-events:none;background:
 repeating-radial-gradient(circle at 18% 22%,rgba(245,239,224,.030) 0 1px,transparent 1px 13px),
 repeating-radial-gradient(circle at 82% 78%,rgba(245,239,224,.024) 0 1px,transparent 1px 17px);
 animation:drift 140s linear infinite alternate}
@keyframes drift{to{transform:translate3d(-1.5%,-1%,0) scale(1.04)}}
.wrap{max-width:1160px;margin:0 auto;padding:0 22px;position:relative;z-index:1}
.mono{font-family:var(--mono)} a{color:inherit}
::selection{background:var(--gold);color:var(--ink)}

.mast{position:sticky;top:0;z-index:50;background:rgba(10,30,24,.9);backdrop-filter:blur(9px);
 border-bottom:1px solid rgba(201,160,46,.4);box-shadow:0 1px 0 rgba(201,160,46,.15),0 12px 30px -18px #000}
.mast-in{display:flex;align-items:center;gap:16px;padding:11px 22px;max-width:1160px;margin:0 auto;flex-wrap:wrap}
.brand{display:flex;align-items:center;gap:12px;text-decoration:none}
.brand .seal{color:var(--gold)}
.brand b{font-family:var(--disp);font-weight:640;font-size:22px;letter-spacing:.05em;color:#f7f1de;display:block;line-height:1}
.brand small{font-family:var(--mono);font-size:9px;letter-spacing:.32em;color:#b3a77f;text-transform:uppercase}
.nav{margin-left:auto;display:flex;align-items:center;gap:2px;flex-wrap:wrap}
.nlink{font:600 11.5px/1 var(--body);letter-spacing:.12em;text-transform:uppercase;color:#d9d2b8;
 padding:9px 12px;border-radius:4px;text-decoration:none;background:none;border:0;cursor:pointer;transition:.2s}
.nlink:hover{color:#f7f1de;background:rgba(201,160,46,.14)}
.nlink.gold{color:var(--gold-l)}
.chip{font-family:var(--mono);font-size:10px;letter-spacing:.14em;border:1px solid rgba(201,160,46,.4);
 color:#d9c98a;padding:7px 11px;border-radius:999px;display:inline-flex;gap:7px;align-items:center;white-space:nowrap}
.chip .dot{width:6px;height:6px;border-radius:50%;background:#57c98a;animation:blink 2.4s infinite}
@keyframes blink{50%{opacity:.35}}

.panel{background:linear-gradient(180deg,#f7f1e2,#ede5d0);color:#241f12;border:1px solid var(--pline);
 border-radius:10px;box-shadow:inset 0 1px 0 rgba(255,255,255,.65),0 26px 60px -30px rgba(0,0,0,.8);position:relative}
.panel::before{content:'';position:absolute;inset:7px;border:1px solid rgba(154,122,28,.28);border-radius:6px;pointer-events:none}
.panel>.pad{padding:30px 34px;position:relative;z-index:1}
.lbl{font-family:var(--mono);font-size:9.5px;letter-spacing:.24em;text-transform:uppercase;color:var(--mut)}
.rule{border:0;border-top:1px solid #d9cda9;margin:22px 0}

.stamp{display:inline-block;font-family:var(--mono);font-weight:600;font-size:10.5px;letter-spacing:.16em;
 text-transform:uppercase;padding:7px 11px 6px;border:2px solid;border-radius:3px;transform:rotate(-2.5deg);
 position:relative;white-space:nowrap;background:rgba(255,255,255,.35)}
.stamp::after{content:'';position:absolute;inset:2px;border:1px solid;opacity:.45;border-radius:1px}
.stamp.xl{font-size:13.5px;padding:12px 18px;transform:rotate(-3deg)}
.st-await{color:#8a6a14;border-color:#8a6a14}.st-held,.st-released{color:#175c3c;border-color:#175c3c}
.st-shipped,.st-delivered{color:var(--slate);border-color:var(--slate)}.st-disputed{color:var(--red);border-color:var(--red)}
.st-refunded{color:#4c5a63;border-color:#4c5a63}.st-cancelled{color:#77705e;border-color:#77705e}

.ticket{display:grid;grid-template-columns:198px 1fr;background:linear-gradient(180deg,#f7f1e2,#ebe2ca);
 color:#241f12;text-decoration:none;border:1px solid var(--pline);border-radius:10px;overflow:hidden;
 box-shadow:0 20px 42px -24px rgba(0,0,0,.75);transition:transform .25s,box-shadow .25s;position:relative}
.ticket:hover{transform:translateY(-4px);box-shadow:0 30px 54px -24px rgba(0,0,0,.85)}
.tstub{border-right:2px dashed #c6b98f;padding:18px 16px;display:flex;flex-direction:column;gap:9px;
 align-items:flex-start;position:relative;background:rgba(201,160,46,.08)}
.tstub::before,.tstub::after{content:'';position:absolute;right:-10px;width:18px;height:18px;border-radius:50%;
 background:var(--ink);border:1px solid var(--pline)}
.tstub::before{top:-10px}.tstub::after{bottom:-10px}
.tcode{font-family:var(--mono);font-weight:600;font-size:13px;letter-spacing:.06em;color:#15352a}
.tamount{font-family:var(--disp);font-weight:600;font-size:23px;color:#1d4b33;line-height:1}
.tbody{padding:16px 20px;display:flex;flex-direction:column;gap:10px;min-width:0}
.titem{font-size:14px;font-weight:600;color:#2a2415;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.tsub{font-size:12.5px;color:#6f664a}
.tfoot{display:flex;justify-content:space-between;font-family:var(--mono);font-size:10.5px;color:#8a7f5d;letter-spacing:.06em}
.tfoot .go{color:#175c3c;font-weight:600}
.ticket:hover .tfoot .go{letter-spacing:.14em;transition:.25s}

.tline{display:flex;position:relative;padding:6px 0 2px}
.tline::before{content:'';position:absolute;top:16px;left:12%;right:12%;height:2px;background:#d3c69f}
.tstep{flex:1;text-align:center;position:relative}
.tstep i{width:20px;height:20px;border-radius:50%;border:2px solid #b3a67f;background:#f3ecd9;display:inline-block;position:relative;z-index:1;transition:.3s}
.tstep span{display:block;font-family:var(--mono);font-size:9.5px;letter-spacing:.14em;text-transform:uppercase;color:#8a7f5d;margin-top:7px}
.tstep.done i{background:var(--green);border-color:var(--green)}
.tstep.done i::after{content:'✓';position:absolute;inset:0;color:#f2ecd9;font:700 11px/16px var(--body);text-align:center}
.tstep.done span{color:#175c3c}
.tstep.now i{border-color:var(--gold);box-shadow:0 0 0 0 rgba(201,160,46,.55);animation:pulse 1.9s infinite}
.tstep.now span{color:#8a6a14;font-weight:600}
@keyframes pulse{70%{box-shadow:0 0 0 9px rgba(201,160,46,0)}100%{box-shadow:0 0 0 0 rgba(201,160,46,0)}}
.tline.mini .tstep span{display:none}.tline.mini::before{top:11px}.tline.mini i{width:14px;height:14px}
.tline.mini .tstep.done i::after{font-size:8px;line-height:11px}

.btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;font:600 12px/1 var(--body);
 letter-spacing:.12em;text-transform:uppercase;padding:13px 20px;border-radius:6px;border:1px solid;cursor:pointer;
 text-decoration:none;position:relative;overflow:hidden;transition:transform .16s,box-shadow .2s}
.btn:active{transform:translateY(1px)}
.btn::after{content:'';position:absolute;top:0;bottom:0;width:45%;left:0;background:linear-gradient(100deg,transparent,rgba(255,255,255,.3),transparent);transform:translateX(-180%) skewX(-15deg);transition:transform .55s}
.btn:hover::after{transform:translateX(340%) skewX(-15deg)}
.btn-green{background:linear-gradient(180deg,#217a52,#155a3a);border-color:#0d3d27;color:#f6f0dd;box-shadow:inset 0 1px 0 rgba(255,255,255,.22),0 10px 22px -12px rgba(13,61,39,.9)}
.btn-green:hover{transform:translateY(-1px)}
.btn-gold{background:linear-gradient(180deg,#d8b246,#b58c22);border-color:#7c6114;color:#241c05;box-shadow:inset 0 1px 0 rgba(255,255,255,.4),0 10px 22px -12px rgba(124,97,20,.9)}
.btn-gold:hover{transform:translateY(-1px)}
.btn-danger{background:linear-gradient(180deg,#b04a37,#8f3323);border-color:#5f2015;color:#fbeee7}
.btn-line{background:transparent;border-color:#3c5a4c;color:#d9d2b8}
.btn-line:hover{border-color:var(--gold);color:#f0e6c4}
.btn-paper{background:transparent;border-color:#8d805c;color:#4a4128}
.btn-paper:hover{background:rgba(201,160,46,.12)}
.btn.sm{padding:9px 13px;font-size:10.5px}
.btn[disabled]{opacity:.5;cursor:not-allowed}
.btn[disabled]::after{display:none}

.field{display:flex;flex-direction:column;gap:6px}
.inp{font:500 14.5px var(--body);color:#241f12;background:#fbf6e8;border:1px solid #c2b58f;border-radius:6px;
 padding:11px 13px;width:100%;transition:border-color .2s,box-shadow .2s}
.inp:focus{outline:none;border-color:var(--green);box-shadow:0 0 0 3px rgba(29,111,75,.16)}
textarea.inp{resize:vertical;min-height:84px}
.frow{display:grid;grid-template-columns:1fr 1fr;gap:16px}
.frow3{display:grid;grid-template-columns:1.2fr .8fr 1fr;gap:16px}
@media(max-width:640px){.frow,.frow3{grid-template-columns:1fr}}
.copy-btn{font:600 9.5px var(--mono);letter-spacing:.14em;text-transform:uppercase;background:rgba(201,160,46,.14);
 color:#7c6114;border:1px solid rgba(154,122,28,.5);border-radius:4px;padding:6px 9px;cursor:pointer;transition:.2s}
.copy-btn:hover{background:rgba(201,160,46,.3)}
.copy-btn.ok{background:#175c3c;color:#eaf3ec;border-color:#175c3c}

.eyebrow{font-family:var(--mono);font-size:10.5px;letter-spacing:.32em;text-transform:uppercase;color:var(--gold)}
h1.disp{font-family:var(--disp);font-weight:560;font-size:clamp(2.3rem,4.7vw,3.9rem);line-height:1.04;color:#f7f1de;margin:16px 0 18px}
h1.disp em{font-style:italic;color:var(--gold);font-weight:470}
.lede{color:#c6bfa3;font-size:16px;line-height:1.7;max-width:58ch}
h2.disp{font-family:var(--disp);font-weight:580;font-size:clamp(1.5rem,2.6vw,2.1rem);color:#f5efdc}
.open-grid{display:grid;grid-template-columns:1.12fr .88fr;gap:56px;align-items:center;padding:70px 0 60px}
@media(max-width:920px){.open-grid{grid-template-columns:1fr;gap:44px}}
.statline{display:flex;gap:28px;flex-wrap:wrap;margin-top:32px}
.stat{border-left:1px solid rgba(201,160,46,.45);padding-left:14px}
.stat b{font-family:var(--mono);font-weight:600;font-size:24px;color:#f2ead0;display:block}
.stat span{font-family:var(--mono);font-size:9px;letter-spacing:.26em;color:#8f8664;text-transform:uppercase}
.cta-row{display:flex;gap:14px;margin-top:30px;flex-wrap:wrap}
.sample-wrap{position:relative}
.sheet{position:absolute;inset:0;background:#e2d8ba;border-radius:10px;transform:rotate(3.2deg) translate(12px,14px);opacity:.4;z-index:0}
.sample{position:relative;z-index:1;transform:rotate(-2.6deg);transition:transform .5s cubic-bezier(.2,.8,.2,1)}
.sample-wrap:hover .sample{transform:rotate(-.4deg) translateY(-7px)}
.sample .pad{padding:26px 28px}
.samp-row{display:flex;justify-content:space-between;align-items:flex-start;gap:14px}
.samp-amt{font-family:var(--disp);font-weight:640;font-size:34px;color:#1d4b33;margin:8px 0 2px}
.samp-meta{font-family:var(--mono);font-size:10.5px;color:#8a7f5d;letter-spacing:.05em;line-height:1.9}
.sealmark{position:absolute;right:16px;bottom:8px;color:rgba(154,122,28,.22);transform:rotate(-14deg)}

.proto{display:flex;gap:30px;padding:26px 8px;border-top:1px solid rgba(201,160,46,.22);align-items:baseline;transition:.25s}
.proto:last-child{border-bottom:1px solid rgba(201,160,46,.22)}
.proto:hover{background:rgba(201,160,46,.06);padding-left:20px}
.proto .num{font-family:var(--disp);font-style:italic;font-size:42px;color:var(--gold);min-width:70px;transition:.25s;line-height:1}
.proto:hover .num{color:var(--gold-l);transform:translateY(-2px)}
.proto h3{font-family:var(--disp);font-size:20px;font-weight:600;color:#f2ecd9;margin-bottom:5px}
.proto p{color:#b3ab8f;font-size:14px;line-height:1.65;max-width:62ch}
.proto .tag{margin-left:auto;font-family:var(--mono);font-size:9px;letter-spacing:.22em;color:#8f8664;border:1px solid rgba(201,160,46,.35);padding:6px 9px;border-radius:999px;white-space:nowrap}
@media(max-width:700px){.proto .tag{display:none}}

.auth-grid{display:grid;grid-template-columns:1fr 1.05fr;gap:48px;align-items:start;padding:60px 0 84px}
@media(max-width:920px){.auth-grid{grid-template-columns:1fr}}
.seclist{margin-top:26px;display:flex;flex-direction:column;gap:13px}
.seclist li{list-style:none;display:flex;gap:12px;font-size:14px;color:#c6bfa3;line-height:1.5}
.seclist li::before{content:'✓';font-family:var(--mono);color:var(--gold);font-weight:600}
.seclist b{color:#efe9d6;font-weight:600}
.tabs{display:flex;border-bottom:1px solid #c9bd9a}
.tab{flex:1;font:600 11px var(--mono);letter-spacing:.2em;text-transform:uppercase;padding:14px;background:none;border:0;color:var(--mut);cursor:pointer;position:relative;transition:.2s}
.tab.on{color:#1d4b33}
.tab.on::after{content:'';position:absolute;left:14px;right:14px;bottom:-1px;height:2px;background:var(--gold)}
.pane{display:none;padding:26px 28px 28px}
.pane.on{display:block;animation:fadein .3s}
@keyframes fadein{from{opacity:0;transform:translateY(6px)}}

.topbar{display:flex;align-items:center;gap:18px;padding:36px 0 22px;flex-wrap:wrap}
.topbar h2{margin-right:auto}
.rolechip{font-family:var(--mono);font-size:9px;letter-spacing:.22em;color:#241c05;background:linear-gradient(180deg,#d8b246,#b58c22);padding:5px 9px;border-radius:999px;text-transform:uppercase;vertical-align:middle;margin-left:10px}
.deal-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(440px,1fr));gap:22px;padding-bottom:70px}
@media(max-width:520px){.deal-grid{grid-template-columns:1fr}}
.empty{border:2px dashed rgba(201,160,46,.4);border-radius:10px;padding:44px 30px;text-align:center;color:#b3ab8f;grid-column:1/-1}
.deal-cols{display:grid;grid-template-columns:1.55fr .92fr;gap:24px;align-items:start;padding:38px 0 70px}
@media(max-width:920px){.deal-cols{grid-template-columns:1fr}}
.deal-head{display:flex;justify-content:space-between;align-items:flex-start;gap:18px;flex-wrap:wrap}
.bigcode{font-family:var(--mono);font-weight:600;font-size:clamp(20px,3vw,28px);letter-spacing:.06em;color:#15352a}
.code-line{display:flex;align-items:center;gap:10px;margin-top:6px;flex-wrap:wrap}
.deal-item{font-size:15px;line-height:1.6;color:#3a3221;background:rgba(201,160,46,.1);border-left:3px solid var(--gold);padding:12px 14px;border-radius:0 6px 6px 0;margin-top:18px}
.actbox{border:1px solid #c9bd9a;border-radius:8px;padding:18px;background:rgba(255,255,255,.35);margin-top:20px}
.actbox h4{font-family:var(--mono);font-size:10px;letter-spacing:.24em;text-transform:uppercase;color:var(--mut);margin-bottom:12px}
.actrow{display:flex;gap:12px;flex-wrap:wrap;align-items:center}
.note{font-size:12.5px;color:#6f664a;line-height:1.55;margin-top:10px}
.warn{color:var(--red)}
.log{width:100%;border-collapse:collapse;font-size:13px;margin-top:10px}
.log td{padding:9px 6px;border-top:1px solid #ddd2b3;vertical-align:top}
.log td.t{font-family:var(--mono);font-size:10.5px;color:#8a7f5d;white-space:nowrap;width:1%}
.log td.a{font-weight:600;color:#1d4b33}
.box{padding:22px 24px}
.box+.box{margin-top:18px}
.box h4{font-family:var(--mono);font-size:10px;letter-spacing:.24em;text-transform:uppercase;color:var(--mut);margin-bottom:14px}
.kv{display:flex;justify-content:space-between;gap:12px;font-size:13.5px;padding:7px 0;border-bottom:1px dotted #d3c69f}
.kv:last-of-type{border:0}
.kv b{font-family:var(--mono);font-weight:600}
.copyline{display:flex;gap:8px;align-items:stretch;margin-top:8px}
.copyline .inp{font-family:var(--mono);font-size:11px;padding:9px 10px}

.verify-wrap{max-width:640px;margin:56px auto 80px}
.vresult{margin-top:24px}
.vrow{display:grid;grid-template-columns:140px 1fr;gap:10px;padding:9px 0;border-bottom:1px dotted #d3c69f;font-size:14px}
.vrow:last-child{border:0}
.vrow span{font-family:var(--mono);font-size:10px;letter-spacing:.2em;text-transform:uppercase;color:var(--mut);padding-top:3px}

.tbl{width:100%;border-collapse:collapse;font-size:13px}
.tbl th{font-family:var(--mono);font-size:9.5px;letter-spacing:.2em;text-transform:uppercase;color:var(--mut);text-align:left;padding:8px 10px;border-bottom:2px solid #c9bd9a}
.tbl td{padding:10px;border-bottom:1px solid #ddd2b3;vertical-align:middle}
.tbl tr:hover td{background:rgba(201,160,46,.08)}
.tbl select.inp{width:auto;padding:7px 9px;font-size:12.5px}
.banner{border:1px solid rgba(201,160,46,.55);background:rgba(201,160,46,.1);color:#f0e6c4;border-radius:8px;padding:16px 18px;font-size:13.5px;line-height:1.6;margin-bottom:22px}
.banner b{color:var(--gold-l)}
.banner.paper{background:rgba(201,160,46,.16);color:#4a3d15}
.banner.paper b{color:#7c6114}
.banner.red{background:rgba(150,53,42,.12);border-color:rgba(150,53,42,.5)}

.flash{position:fixed;top:76px;right:22px;z-index:90;max-width:350px;padding:14px 17px;border-radius:8px;
 font:500 13px/1.5 var(--body);color:#f2ecd9;background:#123327;border:1px solid rgba(201,160,46,.5);
 box-shadow:0 20px 44px -16px #000;animation:slidein .4s cubic-bezier(.2,.9,.3,1.2)}
.flash.error{background:#3d1a13;border-color:#a63d2c}
.flash.hide{opacity:0;transform:translateY(-10px);transition:.45s}
@keyframes slidein{from{opacity:0;transform:translateX(22px)}}
.reveal{opacity:0;transform:translateY(16px);transition:opacity .65s ease,transform .65s cubic-bezier(.2,.8,.2,1)}
.reveal.in{opacity:1;transform:none}

.foot{border-top:1px solid rgba(201,160,46,.35);padding:42px 0 50px;color:#968e6d;font-size:12.5px;line-height:1.7;margin-top:10px}
.foot-grid{display:grid;grid-template-columns:1.2fr 1fr 1fr;gap:36px}
@media(max-width:760px){.foot-grid{grid-template-columns:1fr}}
.foot h5{font-family:var(--mono);font-size:9.5px;letter-spacing:.26em;text-transform:uppercase;color:#b3a77f;margin-bottom:10px}
.foot a{text-decoration:none;border-bottom:1px dotted rgba(201,160,46,.4)}
.foot a:hover{color:#e8c96a}

.chat-box { max-height: 400px; overflow-y: auto; padding: 12px; background: rgba(0,0,0,0.03); border: 1px solid #d9cda9; border-radius: 6px; display: flex; flex-direction: column; gap: 12px; margin-bottom: 14px; }
.msg { max-width: 85%; padding: 10px 14px; border-radius: 12px; font-size: 14px; line-height: 1.5; position: relative; }
.msg-head { font-size: 11px; font-family: var(--mono); margin-bottom: 4px; display: flex; align-items: center; gap: 6px; }
.msg-body { color: #241f12; word-break: break-word; }
.msg-buyer { background: #e3f0ea; border: 1px solid #b8d8c8; align-self: flex-start; }
.msg-seller { background: #fdf6e3; border: 1px solid #e8d59b; align-self: flex-end; }
.msg-observer { background: #f0e6ff; border: 1px solid #d1bfff; align-self: center; max-width: 90%; box-shadow: 0 4px 12px rgba(100,50,200,0.1); }
.msg-observer .msg-head { color: #5d3fd3; }
.msg-desk { background: #ffe6e6; border: 1px solid #ffb3b3; align-self: center; max-width: 90%; box-shadow: 0 4px 12px rgba(200,50,50,0.1); }

.star-inputs { display: flex; flex-direction: row-reverse; justify-content: flex-end; gap: 4px; margin: 10px 0; }
.star-inputs input { display: none; }
.star-inputs label { font-size: 28px; color: #ccc; cursor: pointer; transition: color 0.2s; }
.star-inputs input:checked ~ label, .star-inputs label:hover, .star-inputs label:hover ~ label { color: var(--gold); }

.stars { color: var(--gold); letter-spacing: 1px; font-size: 16px; line-height: 1; }
.stars .empty { color: #6f664a; opacity: 0.5; }

.proof-box { background: rgba(201,160,46,0.12); border: 2px dashed var(--gold); border-radius: 6px; padding: 16px; margin-top: 18px; position: relative; }
.proof-box::before { content: '🔒'; position: absolute; top: -12px; left: 14px; background: var(--paper); padding: 0 6px; font-size: 16px; }
.proof-val { font-family: var(--mono); font-size: 18px; font-weight: 600; color: #15352a; letter-spacing: 0.05em; word-break: break-all; }
</style></head><body>
<?php }

function masthead(): void { $u=current_user(); $site=setting('site_name','Escaro'); ?>
<header class="mast"><div class="mast-in">
  <a class="brand" href="<?=esc(app_url())?>"><?php seal(38)?>
    <span><b><?=esc($site)?></b><small><?=esc(setting('tagline','Trusted escrow ledger'))?></small></span></a>
  <nav class="nav">
    <span class="chip"><span class="dot"></span><span id="utc-clock">--:-- UTC</span></span>
    <span class="chip">AES-256-GCM</span>
    <a class="nlink" href="<?=esc(app_url('page=verify'))?>">Verify</a>
    <a class="nlink" href="auction.php">Auctions</a>
    <?php if ($u): ?>
      <a class="nlink" href="<?=esc(app_url())?>">Dashboard</a>
      <a class="nlink gold" href="<?=esc(app_url('page=new'))?>">+ New deal</a>
      <a class="nlink" href="<?=esc(app_url('page=wallet'))?>">Wallet <span class="mono"><?=esc(eg_fmt(ev_balance((int)$u['id'])))?> EVOTE</span></a>
      <?php if (is_admin($u)): ?><a class="nlink gold" href="<?=esc(app_url('page=admin'))?>">Desk</a><?php endif; ?>
      <span class="chip"><?=esc($u['username'])?></span>
      <form method="post" style="display:inline"><?=csrf_field()?><input type="hidden" name="action" value="logout">
        <button class="nlink" type="submit">Sign out</button></form>
    <?php else: ?>
      <a class="nlink" href="<?=esc(app_url('#auth'))?>">Sign in</a>
      <a class="nlink gold" href="<?=esc(app_url('#auth'))?>">Create account</a>
    <?php endif; ?>
  </nav>
</div></header>
<?php $f=flash_get(); if ($f): ?><div class="flash <?=esc($f[0])?>" id="flash"><?=esc($f[1])?></div><?php endif; ?>
<?php }

function page_foot(): void { ?>
<footer class="foot"><div class="wrap foot-grid">
  <div><?php seal(30)?><br><br>
    Every deal field, chat message, and proof is encrypted with AES-256-GCM. Reputation is immutable.</div>
  <div><h5>Operator notes</h5>
    <a href="<?=esc(app_url('page=admin'))?>">Desk &amp; settings</a><br>
    <a href="<?=esc(app_url('page=verify'))?>">Public verification</a><br>
    <a href="<?=esc(app_url('page=new'))?>">Open a deal</a></div>
  <div><h5>Fine print</h5>
    Independent escrow software. Wire a licensed payment processor and check your local regulations before moving real funds.</div>
</div></footer>
<script>
(function(){
 var ck=document.getElementById('utc-clock');
 if(ck){var f=function(){ck.textContent=new Date().toISOString().slice(11,16)+' UTC';};f();setInterval(f,30000);}
 var fl=document.getElementById('flash');
 if(fl){setTimeout(function(){fl.classList.add('hide');setTimeout(function(){fl.remove();},500);},6000);}
 document.querySelectorAll('.copy-btn').forEach(function(b){b.addEventListener('click',function(){
   var t=document.querySelector(b.dataset.copy); if(!t)return;
   var v=t.value!==undefined?t.value:t.textContent;
   if(navigator.clipboard){navigator.clipboard.writeText(v);}
   b.classList.add('ok');var o=b.textContent;b.textContent='✓ Copied';
   setTimeout(function(){b.classList.remove('ok');b.textContent=o;},1400);});});
 document.querySelectorAll('[data-tab]').forEach(function(t){t.addEventListener('click',function(){
   var g=t.dataset.group;
   document.querySelectorAll('[data-tab][data-group="'+g+'"]').forEach(function(x){x.classList.toggle('on',x===t);});
   document.querySelectorAll('[data-pane][data-group="'+g+'"]').forEach(function(p){p.classList.toggle('on',p.dataset.pane===t.dataset.tab);});});});
 function fmt(el,v){var d=parseInt(el.dataset.dec||'0',10),p=el.dataset.prefix||'',s=el.dataset.suffix||'';
   return p+v.toLocaleString('en-US',{minimumFractionDigits:d,maximumFractionDigits:d})+s;}
 document.querySelectorAll('[data-count]').forEach(function(el){
   var t=parseFloat(el.dataset.count||'0'),t0=performance.now(),dur=950;
   function step(n){var k=Math.min(1,(n-t0)/dur),ease=1-Math.pow(1-k,3);
     el.textContent=fmt(el,t*ease); if(k<1)requestAnimationFrame(step);}
   requestAnimationFrame(step);});
 if('IntersectionObserver' in window){var io=new IntersectionObserver(function(es){es.forEach(function(x){
   if(x.isIntersecting){x.target.classList.add('in');io.unobserve(x.target);}});},{threshold:.12});
   document.querySelectorAll('.reveal').forEach(function(el){io.observe(el);});}
 else{document.querySelectorAll('.reveal').forEach(function(el){el.classList.add('in');});}
})();
</script></body></html>
<?php }

/* ═════════════════ 6 · PAGES ═════════════════ */

$page = $_GET['page'] ?? 'home';
$u = current_user();
$siteCur = setting('currency','USD');
$stats = [
  'active'   => (int)db()->query("SELECT COUNT(*) FROM deals WHERE status IN('awaiting_payment','paid','shipped','delivered','disputed')")->fetchColumn(),
  'held'     => (float)db()->query("SELECT COALESCE(SUM(amount),0) FROM deals WHERE status IN('paid','shipped','delivered','disputed')")->fetchColumn(),
  'settled'  => (int)db()->query("SELECT COUNT(*) FROM deals WHERE status IN('released','refunded')")->fetchColumn(),
];

/* ── EVOTE wallet (per account) ── */
if ($page==='wallet') {
    $u=require_user(); $uid=(int)$u['id'];
    $bal=ev_balance($uid);
    $hq=db()->prepare("SELECT COALESCE(SUM(held_m),0) FROM deals WHERE held_m>0 AND ((creator_id=? AND creator_role='buyer') OR (counter_id=? AND creator_role='seller'))");
    $hq->execute([$uid,$uid]); $myHeldM=(int)$hq->fetchColumn(); $hq->closeCursor();
    $lq=db()->prepare("SELECT l.*, d.code FROM ev_ledger l LEFT JOIN deals d ON d.id=l.deal_id WHERE l.user_id=? ORDER BY l.id DESC LIMIT 30");
    $lq->execute([$uid]); $ledger=$lq->fetchAll();
    $cq=db()->prepare("SELECT * FROM eg_cashouts WHERE player=? ORDER BY id DESC LIMIT 10"); $cq->execute(['user:'.$uid]); $cos=$cq->fetchAll();
    $aq=db()->prepare('SELECT addr FROM ev_accounts WHERE user_id=?'); $aq->execute([$uid]); $myAddr=(string)($aq->fetchColumn() ?: ''); $aq->closeCursor();
    $site=eg_site_addr(); $loaded=eg_site_key()!==null;
    $KIND=['deposit'=>'Deposit','withdraw'=>'Withdrawal','withdraw_back'=>'Withdrawal returned','fund'=>'Paid into escrow','release'=>'Released to you','refund'=>'Refunded to you','observer'=>'Observer fee'];
    html_head('EVOTE wallet'); masthead(); ?>
<div class="wrap" style="max-width:900px;padding-top:40px;padding-bottom:80px">
  <p class="eyebrow">Your EVOTE</p>
  <h1 class="disp" style="font-size:clamp(1.8rem,3vw,2.5rem);margin-bottom:22px">Wallet</h1>
  <div class="panel reveal in"><div class="pad">
    <div class="kv"><span>Available balance</span><b class="mono" id="evbal" style="color:#175c3c;font-size:1.3em"><?=esc(eg_fmt($bal))?> EVOTE</b></div>
    <div class="kv"><span>Held in escrow on your deals (as buyer)</span><b class="mono"><?=esc(eg_fmt($myHeldM))?> EVOTE</b></div>
    <p class="note">Fund an EVOTE deal from this balance on the deal page. Held EVOTE goes to the seller on release, or back here on a refund.</p>
  </div></div>

  <div class="panel reveal in" style="margin-top:22px"><div class="pad">
    <h4 class="lbl" style="margin-bottom:12px">Deposit</h4>
    <?php if ($site===''): ?>
      <p class="note warn">EVOTE deposits are not set up yet - the Desk has to load the site wallet first.</p>
    <?php else: ?>
      <p class="note" style="margin-top:0">Make a voucher (or signed transfer) out to this site's address in your EVOTE wallet, then paste it or choose the file:</p>
      <div class="copyline"><input class="inp mono" readonly value="<?=esc($site)?>" id="siteaddr">
        <button class="copy-btn" data-copy="#siteaddr" type="button">Copy</button></div>
      <form method="post" style="margin-top:14px"><?=csrf_field()?><input type="hidden" name="action" value="ev_deposit">
        <textarea class="inp mono" name="voucher" id="evvoucher" required style="font-size:12px;min-height:110px" placeholder="Voucher JSON, coin bundle or signed transfer lines"></textarea>
        <div class="actrow" style="margin-top:10px"><input type="file" id="evfile" accept=".json,.txt,application/json,text/plain">
          <button class="btn btn-gold" type="submit">Deposit</button></div></form>
    <?php endif; ?>
  </div></div>

  <div class="panel reveal in" style="margin-top:22px"><div class="pad">
    <h4 class="lbl" style="margin-bottom:12px">Withdraw</h4>
    <?php if (!$loaded): ?><p class="note warn" style="margin-top:0">Withdrawals are off until the Desk loads the site wallet.</p><?php endif; ?>
    <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="ev_withdraw">
      <div class="frow">
        <div class="field"><label class="lbl">Your EVOTE address</label><input class="inp mono" name="to" required value="<?=esc($myAddr)?>" placeholder="key id or E2..."></div>
        <div class="field"><label class="lbl">Amount (whole EVOTE)</label><input class="inp mono" name="weight" type="number" min="1" step="1" required></div>
      </div>
      <p class="note">Coins can't be split, so withdrawals are whole EVOTE. Anything that can't be sent comes straight back to your balance.</p>
      <div class="actrow"><button class="btn btn-green" type="submit" <?=$loaded?'':'disabled'?>>Withdraw</button></div>
    </form>
  </div></div>

  <div class="panel reveal in" style="margin-top:22px"><div class="pad">
    <h4 class="lbl" style="margin-bottom:12px">History</h4>
    <?php if (!$ledger): ?><p class="note">Nothing yet.</p><?php else: ?>
    <div style="overflow-x:auto"><table class="tbl"><thead><tr><th>When (UTC)</th><th>What</th><th>Deal</th><th>EVOTE</th></tr></thead><tbody>
      <?php foreach ($ledger as $l): ?>
      <tr><td class="mono" style="font-size:11px"><?=esc($l['created'])?></td><td><?=esc($KIND[$l['kind']] ?? $l['kind'])?></td>
        <td class="mono"><?php if ($l['code']): ?><a href="<?=esc(app_url('page=deal&code='.$l['code']))?>" style="color:#175c3c"><?=esc($l['code'])?></a><?php else: ?>—<?php endif; ?></td>
        <td class="mono" style="color:<?=((int)$l['delta_m']<0)?'#96352a':'#175c3c'?>"><?=((int)$l['delta_m']>0?'+':'−').esc(eg_fmt(abs((int)$l['delta_m'])))?></td></tr>
      <?php endforeach; ?></tbody></table></div><?php endif; ?>
    <?php if ($cos): ?>
    <h4 class="lbl" style="margin:18px 0 10px">Withdrawals</h4>
    <div style="overflow-x:auto"><table class="tbl"><thead><tr><th>When (UTC)</th><th>To</th><th>EVOTE</th><th>Status</th></tr></thead><tbody>
      <?php foreach ($cos as $c): ?>
      <tr><td class="mono" style="font-size:11px"><?=esc(gmdate('Y-m-d H:i:s',(int)$c['ts']))?></td><td class="mono" style="font-size:11px"><?=esc(substr($c['to_addr'],0,18))?>…</td>
        <td class="mono"><?=esc((string)$c['weight'])?></td><td><?=esc($c['status'])?><?=$c['detail']!==''?' <span class="note">('.esc($c['detail']).')</span>':''?></td></tr>
      <?php endforeach; ?></tbody></table></div><?php endif; ?>
  </div></div>
</div>
<script>
(function(){ var f=document.getElementById('evfile'), t=document.getElementById('evvoucher');
 if (f && t) f.addEventListener('change', function(){ if (f.files[0]) f.files[0].text().then(function(s){ t.value=s; }); }); })();
</script>
<?php page_foot(); exit;
}

/* ── public verification ── */
if ($page==='verify') {
    $q=trim($_GET['code'] ?? $_POST['q'] ?? '');
    $found = $q!=='' ? deal_by_code($q) : null;
    html_head('Verify a deal'); masthead(); ?>
<div class="wrap verify-wrap reveal in">
  <p class="eyebrow">Public verification desk</p>
  <h1 class="disp" style="font-size:clamp(1.9rem,3.4vw,2.6rem)">Anyone can check a deal. <em>Nobody</em> can fake one.</h1>
  <div class="panel" style="margin-top:26px"><div class="pad">
    <form method="get"><input type="hidden" name="page" value="verify">
      <div class="field"><label class="lbl" for="q">Deal code</label>
        <div class="actrow"><input class="inp mono" id="q" name="q" placeholder="ESC-0000-XX00" value="<?=esc($q)?>" style="flex:1;min-width:200px">
        <button class="btn btn-green" type="submit">Verify</button></div></div>
    </form>
    <?php if ($q!==''): ?>
      <?php if ($found): $m=status_meta($found['status']); [$b,$s,$o]=party_names($found); ?>
      <div class="vresult">
        <div class="deal-head" style="margin-bottom:18px">
          <span class="bigcode"><?=esc($found['code'])?></span>
          <span class="stamp xl <?=esc($m[1])?>"><?=esc($m[0])?></span>
        </div>
        <div class="vrow"><span>Buyer</span><b><?=esc($b)?></b></div>
        <div class="vrow"><span>Seller</span><b><?=esc($s)?></b></div>
        <div class="vrow"><span>Observer</span><b><?=esc($o)?></b></div>
        <div class="vrow"><span>Amount</span><b class="mono"><?=esc(money((float)$found['amount'],$found['currency']))?></b></div>
        <div class="vrow"><span>Opened (UTC)</span><b class="mono"><?=esc($found['created'])?></b></div>
        <div class="vrow"><span>Last movement</span><b class="mono"><?=esc($found['updated'])?></b></div>
      </div>
      <?php else: ?>
      <div class="banner red" style="margin-top:20px"><b>No deal found</b> for code “<?=esc($q)?>”. Check the code with the party who sent it.</div>
      <?php endif; ?>
    <?php endif; ?>
  </div></div>
</div>
<?php page_foot(); exit;
}

/* ── new deal form ── */
if ($page==='new') {
    $u=require_user();
    html_head('New deal'); masthead(); ?>
<div class="wrap" style="max-width:760px;padding-top:44px;padding-bottom:80px">
  <p class="eyebrow">Open an escrow</p>
  <h1 class="disp" style="font-size:clamp(1.8rem,3vw,2.5rem)">Write the deal into the ledger.</h1>
  <div class="panel reveal in" style="margin-top:24px"><div class="pad">
    <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="deal_create">
      <div class="frow3">
        <div class="field"><label class="lbl">Amount</label><input class="inp mono" type="number" name="amount" step="any" min="0.001" required></div>
        <div class="field"><label class="lbl">Currency</label><select class="inp" name="currency">
          <?php foreach (CURRENCIES as $c): ?><option value="<?=$c?>" <?=($c===$siteCur?'selected':'')?>><?=$c?></option><?php endforeach; ?></select></div>
        <div class="field"><label class="lbl">My seat</label><select class="inp" name="my_role">
          <option value="buyer">I am the buyer</option><option value="seller">I am the seller</option></select></div>
      </div>
      <div class="field" style="margin-top:16px"><label class="lbl">Item under escrow (encrypted at rest)</label>
        <textarea class="inp" name="item" required placeholder="What changes hands — serial numbers, condition, delivery terms…"></textarea></div>
      <div class="frow" style="margin-top:16px">
        <div class="field"><label class="lbl">Counterparty name</label><input class="inp" name="counter_name" required placeholder="Who sits across the table"></div>
        <div class="field"><label class="lbl">Counterparty email (encrypted)</label><input class="inp" name="counter_email" placeholder="optional"></div>
      </div>
      <div class="field" style="margin-top:16px">
        <label class="lbl">Trusted Observer (Username)</label>
        <input class="inp mono" name="observer_username" required placeholder="e.g. escrow_agent_01">
        <p class="note">This registered user acts as the 3rd party. They can read the chat, view proof, and resolve disputes. Their reputation is visible to all.</p>
      </div>
      <?php $osh=(float)setting('observer_share','40'); $oex=(float)setting('observer_extra_pct','0'); ?>
      <?php if ($osh>0 || $oex>0): ?><p class="note">Observer: <?=$osh>0?'<b class="mono">'.esc((string)$osh).'%</b> of the Desk fee':''?><?=$osh>0&&$oex>0?' + ':''?><?=$oex>0?'<b class="mono">'.esc((string)$oex).'%</b> of the amount (paid by the seller)':''?>,
        <?=setting('observer_when','always')==='arbitrated'?'only when they settle the deal themselves':'on every completed deal'?><?=setting('observer_on_refund','0')==='1'?'; an Observer refund also pays their share':''?>.</p><?php endif; ?>
      <p class="note">EVOTE deals: the buyer pays from their EVOTE balance (Wallet page), the site holds it until release or refund. Up to 3 decimals.</p>
      <p class="note">Desk fee: <b class="mono"><?=esc(setting('fee_pct','2.5'))?>%</b>, deducted on release. After creating, you'll get a share link — the counterparty claims their seat from it.</p>
      <div class="actrow" style="margin-top:18px"><button class="btn btn-gold" type="submit">Seal &amp; open deal →</button></div>
    </form>
  </div></div>
</div>
<?php page_foot(); exit;
}

/* ── deal detail ── */
if ($page==='deal') {
    $d=deal_by_code(trim($_GET['code']??''));
    html_head($d?$d['code']:'Deal not found'); masthead();
    if (!$d): ?>
      <div class="wrap" style="padding:80px 0;text-align:center"><p class="eyebrow">404</p>
      <h1 class="disp">No such deal on this ledger.</h1>
      <a class="btn btn-line" href="<?=esc(app_url('page=verify'))?>" style="margin-top:18px">Try the verify desk</a></div>
    <?php else:
      $side=side_of($d,$u); $isAdmin=is_admin($u);
      $m=status_meta($d['status']); 
      [$buyer,$seller,$observer]=party_names($d);
      $buyer_avg = $d['creator_role'] === 'buyer' ? (float)$d['creator_avg'] : (float)$d['counter_avg'];
      $buyer_cnt = $d['creator_role'] === 'buyer' ? (int)$d['creator_cnt'] : (int)$d['counter_cnt'];
      $seller_avg = $d['creator_role'] === 'seller' ? (float)$d['creator_avg'] : (float)$d['counter_avg'];
      $seller_cnt = $d['creator_role'] === 'seller' ? (int)$d['creator_cnt'] : (int)$d['counter_cnt'];
      $observer_avg = (float)$d['observer_avg'];
      $observer_cnt = (int)$d['observer_cnt'];
      
      $fee=is_evote($d) ? ev_fee_m((int)$d['amount_m'],(float)$d['fee_pct'])/EG_M : round((float)$d['amount']*(float)$d['fee_pct']/100,2);
      $itemPlain=($side||$isAdmin)?dec($d['item']):'';
      $refPlain=($side||$isAdmin)?dec($d['payment_ref']):'';
      $ev=db()->prepare("SELECT * FROM events WHERE deal_id=? ORDER BY id DESC"); $ev->execute([$d['id']]); $events=$ev->fetchAll();
      $EVT=['created'=>'Deal created','counter_claimed'=>'Counterparty seat claimed','payment_confirmed'=>'Payment confirmed — funds held',
        'proof_locked'=>'Immutable proof locked by seller','delivery_marked'=>'Delivery marked by seller','funds_released'=>'Funds released to seller',
        'dispute_opened'=>'Dispute opened','deal_cancelled'=>'Deal cancelled','admin_status'=>'Status set by the Desk',
        'dispute_resolved'=>'Dispute resolved by the Desk','message_sent'=>'Message sent','force_released'=>'Observer forced release','force_refunded'=>'Observer forced refund','observer_invited'=>'Observer invited to deal',
        'evote_funded'=>'Buyer paid in EVOTE — held by the site','evote_paid_seller'=>'Held EVOTE paid to the seller (fee to the Desk)','evote_refunded'=>'Held EVOTE returned to the buyer','evote_paid_observer'=>'Observer share paid to the Observer'];
      $pay=render_tpl(setting('payment_link',''),['amount'=>number_format((float)$d['amount'],2,'.',''),'currency'=>$d['currency'],'code'=>$d['code']]);
      $payReady=!str_contains($pay,'YOUR-');
      $verify=render_tpl(setting('verify_link',''),['code'=>$d['code']]);
      $share=abs_url().'?page=deal&code='.$d['code'];
      $EVT_LABELS=$EVT; ?>
<div class="wrap deal-cols">
  <div class="panel reveal in"><div class="pad">
    <div class="deal-head">
      <div><div class="lbl">Deal code</div>
        <div class="code-line"><span class="bigcode"><?=esc($d['code'])?></span>
          <button class="copy-btn" data-copy="#ccode" type="button">Copy</button>
          <input hidden id="ccode" value="<?=esc($d['code'])?>"></div>
        <div class="lbl" style="margin-top:10px">Opened <?=esc($d['created'])?> UTC · by <?=esc($d['creator_username'] ?? '—')?> as <?=esc($d['creator_role'])?>
          <?php if($u): ?> · you sit as <b style="color:#175c3c"><?=$side?esc($side):($isAdmin?'desk observer':'guest')?></b><?php endif; ?></div>
      </div>
      <span class="stamp xl <?=esc($m[1])?>"><?=esc($m[0])?></span>
    </div>
    <div style="margin-top:22px"><?php tline($d['status']) ?></div>
    <?php if ($itemPlain!==''): ?><div class="deal-item"><?=esc($itemPlain)?></div>
    <?php else: ?><div class="deal-item" style="color:#8a7f5d;font-style:italic">Item details are sealed — visible only to the deal parties and the Observer.</div><?php endif; ?>

    <?php if ($d['serial_proof'] && ($side||$isAdmin)): ?>
    <div class="proof-box">
      <h4 class="lbl">Immutable Proof (Sealed)</h4>
      <div class="proof-val"><?=esc(dec($d['serial_proof']))?></div>
      <p class="note">This serial/tracking was locked by the seller and cannot be altered.</p>
    </div>
    <?php endif; ?>

    <?php /* ── actions ── */ ?>
    <?php if (!$u): ?>
      <div class="actbox"><h4>Take action</h4><div class="actrow">
        <a class="btn btn-green" href="<?=esc(app_url('#auth'))?>">Sign in to act on this deal</a>
        <?php if (!$d['counter_id']): ?><span class="note" style="margin:0">The counterparty seat is still open.</span><?php endif; ?></div></div>
    <?php elseif (!$side && !$isAdmin && !$d['counter_id'] && (int)$d['creator_id']!==(int)$u['id'] && (int)$d['observer_id']!==(int)$u['id']): ?>
      <div class="actbox"><h4>Claim your seat</h4>
        <p class="note" style="margin:0 0 12px">This deal is addressed to <b><?=esc($d['counter_name'] ?: 'the counterparty')?></b>. If that's you, take the <?=esc($d['creator_role']==='buyer'?'seller':'buyer')?> seat.</p>
        <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="claim_seat">
          <input type="hidden" name="code" value="<?=esc($d['code'])?>">
          <button class="btn btn-green" type="submit">I am the counterparty</button></form></div>
    <?php elseif ($side === 'buyer' || $side === 'seller'): ?>
      <div class="actbox"><h4>Next move</h4>
        <?php if ($d['status']==='awaiting_payment' && $side==='buyer' && is_evote($d)): $myBal=ev_balance((int)$u['id']); $need=(int)$d['amount_m']; ?>
          <?php if (!$d['counter_id']): ?>
            <p class="note" style="margin:0">Waiting for the seller to claim their seat. You can fund once you can see who you are paying.</p>
          <?php else: ?>
          <p class="note" style="margin:0 0 12px">Pay <b class="mono"><?=esc(eg_fmt($need))?> EVOTE</b> from your balance (<span class="mono"><?=esc(eg_fmt($myBal))?></span>) into escrow. Seller: <b><?=esc($d['creator_role']==='buyer' ? ($d['counter_username'] ?? '') : ($d['creator_username'] ?? ''))?></b> · Observer: <b><?=esc($d['observer_username'] ?? '')?></b>.</p>
          <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="fund_evote">
            <input type="hidden" name="code" value="<?=esc($d['code'])?>">
            <div class="actrow"><button class="btn btn-gold" type="submit" <?=$myBal<$need?'disabled':''?> onclick="return confirm('Pay <?=esc(eg_fmt($need))?> EVOTE into escrow for <?=esc($d['code'])?>?')">Pay from my EVOTE balance →</button>
            <?php if ($myBal<$need): ?><a class="btn btn-paper" href="<?=esc(app_url('page=wallet'))?>">Deposit EVOTE</a><span class="note warn" style="margin:0">You need <?=esc(eg_fmt($need-$myBal))?> more.</span><?php endif; ?></div></form>
          <?php endif; ?>
        <?php elseif ($d['status']==='awaiting_payment' && $side==='buyer'): ?>
          <div class="actrow">
            <?php if ($payReady): ?><a class="btn btn-gold" href="<?=esc($pay)?>" target="_blank" rel="noopener">Pay into escrow →</a>
            <?php else: ?><button class="btn btn-gold" disabled title="Desk: configure the payment link in Settings">Pay into escrow</button><?php endif; ?>
          </div>
          <?php if (!$payReady): ?><p class="note warn">Payment link not configured yet — the Desk must set it in Desk → Settings.</p><?php endif; ?>
          <form method="post" style="margin-top:14px"><?=csrf_field()?><input type="hidden" name="action" value="mark_paid">
            <input type="hidden" name="code" value="<?=esc($d['code'])?>">
            <div class="actrow"><input class="inp mono" name="ref" placeholder="Payment reference (optional, encrypted)" style="flex:1;min-width:200px">
            <button class="btn btn-green" type="submit">I've paid — hold funds</button></div></form>
        <?php elseif ($d['status']==='awaiting_payment' && $side==='seller'): ?>
          <p class="note" style="margin:0">Waiting for the buyer to fund the deal.</p>
        <?php elseif ($d['status']==='paid' && $side==='seller'): ?>
          <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="lock_proof">
            <input type="hidden" name="code" value="<?=esc($d['code'])?>">
            <label class="lbl">Serial Number / Tracking / Immutable Proof</label>
            <input class="inp mono" name="serial_proof" required placeholder="e.g., SN:847291 or Tracking:1Z999...">
            <p class="note warn">Once submitted, this proof is cryptographically sealed and cannot be changed.</p>
            <button class="btn btn-gold" type="submit">Lock Proof &amp; Mark Shipped</button></form>
        <?php elseif ($d['status']==='paid' && $side==='buyer'): ?>
          <p class="note" style="margin:0"><b>Funds secured.</b> Waiting for the seller to ship and lock their proof.</p>
        <?php elseif ($d['status']==='shipped' && $side==='buyer'): ?>
          <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="confirm_release">
            <input type="hidden" name="code" value="<?=esc($d['code'])?>">
            <div class="actrow"><button class="btn btn-gold" type="submit">Confirm receipt &amp; release funds</button>
            <span class="note warn" style="margin:0">Irreversible once clicked.</span></div></form>
        <?php elseif ($d['status']==='shipped' && $side==='seller'): ?>
          <p class="note" style="margin:0">Shipped. Proof locked. Waiting on the buyer's release confirmation.</p>
        <?php elseif ($d['status']==='delivered' && $side==='buyer'): ?>
          <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="confirm_release">
            <input type="hidden" name="code" value="<?=esc($d['code'])?>">
            <div class="actrow"><button class="btn btn-gold" type="submit">Confirm delivery &amp; release funds</button>
            <span class="note warn" style="margin:0">Irreversible once clicked.</span></div></form>
        <?php elseif ($d['status']==='released'): ?>
          <p class="note" style="margin:0"><b>Complete.</b> Funds released to the seller. The audit trail below is your receipt.<?php if (is_evote($d) && (int)$d['paid_m']>0): ?> <span class="mono"><?=esc(eg_fmt((int)$d['paid_m']))?> EVOTE</span> went to the seller's balance.<?php endif; ?></p>
        <?php elseif ($d['status']==='refunded'): ?>
          <p class="note" style="margin:0"><b>Refunded.</b> The Observer returned the funds to the buyer.<?php if (is_evote($d) && (int)$d['refund_m']>0): ?> <span class="mono"><?=esc(eg_fmt((int)$d['refund_m']))?> EVOTE</span> went back to the buyer's balance.<?php endif; ?></p>
        <?php elseif ($d['status']==='cancelled'): ?>
          <p class="note" style="margin:0">Cancelled before any funding moved.</p>
        <?php elseif ($d['status']==='disputed'): ?>
          <p class="note warn" style="margin:0"><b>Under dispute.</b> The Observer is reviewing the chat and proof.</p>
        <?php endif; ?>
      </div>
      <?php if (in_array($d['status'],['awaiting_payment','paid','shipped','delivered'],true)): ?>
      <div class="actbox" style="border-color:rgba(150,53,42,.4)"><h4 style="color:#96352a">Escalate to Observer</h4>
        <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="open_dispute">
          <input type="hidden" name="code" value="<?=esc($d['code'])?>">
          <textarea class="inp" name="reason" placeholder="What went wrong? (encrypted, read by the Observer)"></textarea>
          <div class="actrow" style="margin-top:10px"><button class="btn btn-danger sm" type="submit">Open dispute</button>
          <?php if ((int)$d['creator_id']===(int)($u['id']??0) && $d['status']==='awaiting_payment'): ?>
            <button class="btn btn-paper sm" type="submit" form="fcancel" onclick="return confirm('Cancel this deal?')">Cancel deal</button>
          <?php endif; ?></div></form>
        <?php if ((int)$d['creator_id']===(int)($u['id']??0) && $d['status']==='awaiting_payment'): ?>
        <form method="post" id="fcancel"><?=csrf_field()?><input type="hidden" name="action" value="cancel_deal">
          <input type="hidden" name="code" value="<?=esc($d['code'])?>"></form>
        <?php endif; ?>
      </div>
      <?php endif; ?>
    <?php elseif ($side === 'observer'): ?>
      <div class="actbox" style="border-color:#5d3fd3;background:rgba(93,63,211,0.05)"><h4 style="color:#5d3fd3">⚖️ Observer Arbitration</h4>
      <p class="note">You are the trusted 3rd party. Review the chat evidence and locked proof below. You can force a resolution at any time after funding.</p>
      <?php if (in_array($d['status'], ['paid', 'shipped', 'delivered', 'disputed'], true)): ?>
      <div class="actrow" style="margin-top:12px">
        <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="observer_release"><input type="hidden" name="code" value="<?=esc($d['code'])?>">
        <button class="btn btn-green sm" type="submit">Force Release to Seller</button></form>
        <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="observer_refund"><input type="hidden" name="code" value="<?=esc($d['code'])?>">
        <button class="btn btn-danger sm" type="submit">Force Refund to Buyer</button></form>
      </div>
      <?php else: ?>
      <p class="note">Arbitration tools unlock once funds are held in escrow.</p>
      <?php endif; ?>
      </div>
    <?php elseif ($isAdmin): ?>
      <div class="actbox"><h4>Desk Observer</h4><p class="note" style="margin:0">Manage this deal from the <a href="<?=esc(app_url('page=admin'))?>" style="color:#175c3c;font-weight:600">Desk</a> if the assigned Observer abandons the deal.</p></div>
    <?php endif; ?>

    <hr class="rule">
    <h4 class="lbl">Encrypted Ledger Chat</h4>
    <?php 
    $msgs = db()->prepare("SELECT m.*, u.username FROM messages m LEFT JOIN users u ON u.id=m.sender_id WHERE deal_id=? ORDER BY id ASC");
    $msgs->execute([$d['id']]);
    $chat = $msgs->fetchAll();
    if ($side || $isAdmin) {
        echo '<div class="chat-box">';
        if (!$chat) echo '<p class="note" style="text-align:center;margin:auto">No messages yet. Use this channel to share tracking updates or ask the Observer for help.</p>';
        foreach ($chat as $m) {
            $role = $m['sender_role'];
            $cls = 'msg-' . $role;
            echo '<div class="msg ' . esc($cls) . '">';
            echo '<div class="msg-head"><b>' . esc($m['username'] ?: 'System') . '</b> <span class="rolechip">' . esc($role) . '</span> <span class="lbl mono" style="margin-left:auto">' . esc(substr($m['created'], 11, 5)) . '</span></div>';
            echo '<div class="msg-body">' . esc(dec($m['body'])) . '</div>';
            echo '</div>';
        }
        echo '</div>';
        
        if (in_array($d['status'], ['awaiting_payment', 'paid', 'shipped', 'delivered', 'disputed'], true) && $side) {
            echo '<form method="post" class="chat-form">';
            echo csrf_field();
            echo '<input type="hidden" name="action" value="send_message">';
            echo '<input type="hidden" name="code" value="' . esc($d['code']) . '">';
            echo '<textarea name="body" class="inp" placeholder="Message the other party or the Observer..." required></textarea>';
            echo '<button class="btn btn-green sm" type="submit" style="margin-top:8px">Send Message</button>';
            echo '</form>';
        }
    } else {
        echo '<p class="note">Chat is sealed to the deal parties and the Observer.</p>';
    }
    ?>

    <hr class="rule">
    <div class="lbl">Audit trail</div>
    <table class="log">
      <?php foreach ($events as $ev): ?><tr>
        <td class="t"><?=esc($ev['created'])?></td><td class="a"><?=esc($ev['actor'])?></td>
        <td><?=esc($EVT_LABELS[$ev['action']] ?? $ev['action'])?></td></tr><?php endforeach; ?>
      <?php if(!$events): ?><tr><td colspan="3" class="note">No movements recorded.</td></tr><?php endif; ?>
    </table>

    <?php if (in_array($d['status'], ['released', 'refunded'], true) && $side): ?>
      <?php
      $targets = [];
      if ($u['id'] != $d['creator_id'] && $d['creator_id']) $targets[] = ['id'=>$d['creator_id'], 'role'=>$d['creator_role'], 'name'=>$d['creator_username']];
      if ($u['id'] != $d['counter_id'] && $d['counter_id']) $targets[] = ['id'=>$d['counter_id'], 'role'=>($d['creator_role']=='buyer'?'seller':'buyer'), 'name'=>$d['counter_username']];
      if ($u['id'] != $d['observer_id'] && $d['observer_id']) $targets[] = ['id'=>$d['observer_id'], 'role'=>'observer', 'name'=>$d['observer_username']];

      $unrated_targets = [];
      foreach ($targets as $t) {
          $st = db()->prepare("SELECT 1 FROM ratings WHERE deal_id=? AND rater_id=? AND rated_id=?");
          $st->execute([$d['id'], $u['id'], $t['id']]);
          if (!$st->fetchColumn()) $unrated_targets[] = $t;
      }
      
      if (!empty($unrated_targets)) {
          echo '<h4 class="lbl" style="margin-top:24px">Rate your experience</h4>';
          foreach ($unrated_targets as $t) {
              echo '<div class="actbox" style="border-color:var(--gold)">';
              echo '<p class="note" style="margin-bottom:8px">How was your deal with <b>' . esc($t['name']) . '</b> <span class="rolechip">' . esc($t['role']) . '</span>?</p>';
              echo '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="submit_rating"><input type="hidden" name="code" value="' . esc($d['code']) . '"><input type="hidden" name="rated_id" value="' . esc((string)$t['id']) . '">';
              echo '<div class="star-inputs">';
              for ($i = 5; $i >= 1; $i--) {
                  $uid = 's' . $t['id'] . '_' . $i;
                  echo '<input type="radio" name="score_' . $t['id'] . '" value="' . $i . '" id="' . $uid . '" ' . ($i === 5 ? 'checked' : '') . ' required>';
                  echo '<label for="' . $uid . '">★</label>';
              }
              // JS to sync the hidden score input
              echo '<input type="hidden" name="score" value="5">';
              echo '</div>';
              echo '<textarea name="comment" class="inp" placeholder="Leave a comment (encrypted)..."></textarea>';
              echo '<button class="btn btn-gold sm" type="submit" style="margin-top:10px">Submit Rating</button>';
              echo '</form></div>';
          }
          ?>
          <script>
          document.querySelectorAll('.star-inputs input[type="radio"]').forEach(r => {
              r.addEventListener('change', e => {
                  const form = e.target.closest('form');
                  form.querySelector('input[name="score"]').value = e.target.value;
              });
          });
          </script>
          <?php
      } else {
          echo '<div class="actbox"><p class="note" style="margin:0;text-align:center">✓ You have rated all parties in this deal.</p></div>';
      }
      ?>
    <?php endif; ?>

  </div></div>

  <div>
    <div class="panel reveal"><div class="box">
      <h4>Parties</h4>
      <div class="kv"><span>Buyer</span><b><?=esc($buyer)?> <?=render_stars($buyer_avg, $buyer_cnt)?></b></div>
      <div class="kv"><span>Seller</span><b><?=esc($seller)?> <?=render_stars($seller_avg, $seller_cnt)?></b></div>
      <div class="kv" style="border-top:1px dashed #c9bd9a;padding-top:10px"><span>Observer</span><b><?=esc($observer)?> <?=render_stars($observer_avg, $observer_cnt)?></b></div>
      <?php if ($refPlain!==''): ?><div class="kv" style="margin-top:10px"><span>Pay ref</span><b class="mono" style="font-size:11px"><?=esc($refPlain)?></b></div><?php endif; ?>
    </div></div>

    <?php if ($isAdmin && in_array($d['status'], ['paid', 'shipped', 'delivered', 'disputed'], true)): ?>
    <div class="panel reveal" style="margin-top:18px"><div class="box" style="background:rgba(201,160,46,0.08)">
      <h4 style="color:#7c6114">⚖️ Desk Override</h4>
      <p class="note">If the assigned Observer is unresponsive, the Desk can force a resolution.</p>
      <div class="actrow" style="margin-top:12px">
        <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="observer_release"><input type="hidden" name="code" value="<?=esc($d['code'])?>">
        <button class="btn btn-green sm" type="submit">Force Release</button></form>
        <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="observer_refund"><input type="hidden" name="code" value="<?=esc($d['code'])?>">
        <button class="btn btn-danger sm" type="submit">Force Refund</button></form>
      </div>
    </div></div>
    <?php endif; ?>

    <div class="panel reveal"><div class="box">
      <h4>Settlement</h4>
      <div class="kv"><span>Gross</span><b><?=esc(money((float)$d['amount'],$d['currency']))?></b></div>
      <?php $U = is_evote($d) ? EG_M : 100; $amtU = is_evote($d) ? (int)$d['amount_m'] : (int)round((float)$d['amount']*100);
            $spA = obs_split($amtU, $d, 'release', true); $spN = obs_split($amtU, $d, 'release', false); $spR = obs_split($amtU, $d, 'refund', true);
            $um = fn(int $x) => money($x / $U, $d['currency']); ?>
      <div class="kv"><span>Desk fee (<?=esc((string)$d['fee_pct'])?>%)</span><b>−<?=esc($um($spA['fee']))?></b></div>
      <?php if ($spA['obs'] > 0): ?>
      <?php if ($spA['fee'] - $spA['house'] > 0): ?><div class="kv" style="font-size:.92em"><span>· of which to the Observer (<?=esc((string)(float)$d['obs_share'])?>% of the fee)</span><b><?=esc($um($spA['fee'] - $spA['house']))?></b></div><?php endif; ?>
      <?php if ($spA['payee'] < $amtU - $spA['fee']): ?><div class="kv"><span>Observer fee (<?=esc((string)(float)$d['obs_extra'])?>%)</span><b>−<?=esc($um($amtU - $spA['fee'] - $spA['payee']))?></b></div><?php endif; ?>
      <?php endif; ?>
      <div class="kv"><span>Seller receives</span><b style="color:#175c3c"><?=esc($um($spA['payee']))?></b></div>
      <?php if ($spA['obs'] > 0): ?><div class="kv"><span>Observer receives</span><b style="color:#5d3fd3"><?=esc($um($spA['obs']))?></b></div>
        <?php if ($d['obs_when'] === 'arbitrated'): ?><p class="note" style="margin:4px 0 0">The Observer is only paid if they settle the deal themselves<?=$spN['payee']>$spA['payee']?' (otherwise the seller receives '.esc($um($spN['payee'])).')':''?>.</p><?php endif; ?>
        <?php if ($spR['obs'] > 0): ?><p class="note" style="margin:4px 0 0">If the Observer refunds the deal, they keep <?=esc($um($spR['obs']))?> and the buyer gets <?=esc($um($spR['payee']))?> back.</p><?php endif; ?>
      <?php endif; ?>
      <?php if (is_evote($d) && (int)$d['obs_m']>0): ?><div class="kv" style="margin-top:6px"><span>Paid to the Observer</span><b class="mono"><?=esc(eg_fmt((int)$d['obs_m']))?> EVOTE</b></div><?php endif; ?>
      <?php if (is_evote($d)): ?>
      <div class="kv" style="margin-top:8px;border-top:1px dashed rgba(0,0,0,.15);padding-top:8px"><span>Held in escrow now</span><b class="mono"><?=esc(eg_fmt((int)$d['held_m']))?> EVOTE</b></div>
      <?php if ((int)$d['paid_m']>0): ?><div class="kv"><span>Paid to seller</span><b class="mono"><?=esc(eg_fmt((int)$d['paid_m']))?> EVOTE</b></div>
      <div class="kv"><span>Fee kept by the Desk</span><b class="mono"><?=esc(eg_fmt((int)$d['fee_m']))?> EVOTE</b></div><?php endif; ?>
      <?php if ((int)$d['refund_m']>0): ?><div class="kv"><span>Refunded to buyer</span><b class="mono"><?=esc(eg_fmt((int)$d['refund_m']))?> EVOTE</b></div><?php endif; ?>
      <?php endif; ?>
    </div></div>
    <div class="panel reveal"><div class="box">
      <h4>Share this deal</h4>
      <div class="copyline"><input class="inp" readonly value="<?=esc($share)?>" id="sharelink">
        <button class="copy-btn" data-copy="#sharelink" type="button">Copy</button></div>
      <p class="note">Send to the counterparty — they claim their seat from it.</p>
      <h4 style="margin-top:18px">Public verify link</h4>
      <div class="copyline"><input class="inp" readonly value="<?=esc($verify)?>" id="verifylink">
        <button class="copy-btn" data-copy="#verifylink" type="button">Copy</button></div>
      <p class="note">Third parties can confirm status without seeing sealed details.</p>
    </div></div>
  </div>
</div>
<?php endif; page_foot(); exit;
}

/* ── admin / desk ── */
if ($page==='admin') {
    $u=require_user();
    if (!is_admin($u)) { flash_set('error','Desk only.'); go(app_url()); }
    $deals=db()->query("SELECT d.*, u.username creator_username, c.username counter_username, o.username observer_username FROM deals d
      LEFT JOIN users u ON u.id=d.creator_id LEFT JOIN users c ON c.id=d.counter_id LEFT JOIN users o ON o.id=d.observer_id ORDER BY d.updated DESC")->fetchAll();
    $dps=db()->query("SELECT dp.*, d.code, d.amount, d.currency FROM disputes dp JOIN deals d ON d.id=dp.deal_id ORDER BY dp.id DESC")->fetchAll();
    $openDisputes=array_filter($dps,fn($x)=>$x['status']==='open');
    $needPay=str_contains((string)setting('payment_link',''),'YOUR-');
    $needVer=str_contains((string)setting('verify_link',''),'YOUR-DOMAIN');
    html_head('The Desk'); masthead(); ?>
<div class="wrap" style="padding-top:40px;padding-bottom:80px">
  <p class="eyebrow">The Desk · admin</p>
  <h1 class="disp" style="font-size:clamp(1.8rem,3vw,2.5rem);margin-bottom:24px">Every deal, every dispute, every dial.</h1>

  <?php if ($needPay||$needVer): ?>
  <div class="banner reveal in"><b>Setup checklist —</b> before real money moves:
    <?php if($needPay): ?><br>① Set your real <b>payment link</b> below (tokens: <span class="mono">{amount} {currency} {code}</span>).<?php endif; ?>
    <?php if($needVer): ?><br>② Set your public <b>verify link</b> with your domain (token: <span class="mono">{code}</span>).<?php endif; ?>
    <br>③ Optionally wire the processor webhook (<span class="mono">?page=webhook</span>) — see the config block in index.php.</div>
  <?php endif; ?>

  <?php $evBal=(int)db()->query('SELECT COALESCE(SUM(bal_m),0) FROM ev_accounts')->fetchColumn();
        $evHeld=(int)db()->query('SELECT COALESCE(SUM(held_m),0) FROM deals')->fetchColumn();
        $evHeldN=(int)db()->query('SELECT COUNT(*) FROM deals WHERE held_m>0')->fetchColumn();
        $evFees=(int)db()->query("SELECT COALESCE(SUM(delta_m),0) FROM ev_ledger WHERE kind='fee'")->fetchColumn();
        $evObs=(int)db()->query("SELECT COALESCE(SUM(delta_m),0) FROM ev_ledger WHERE kind='observer'")->fetchColumn();
        $evDep=(int)db()->query('SELECT COALESCE(SUM(weight),0) FROM eg_deposits')->fetchColumn();
        $evOut=(int)db()->query("SELECT COALESCE(SUM(weight),0) FROM eg_cashouts WHERE status IN ('sent','partial')")->fetchColumn();
        $evTop=db()->query('SELECT a.user_id, a.bal_m, a.addr, u.username FROM ev_accounts a LEFT JOIN users u ON u.id=a.user_id WHERE a.bal_m>0 ORDER BY a.bal_m DESC LIMIT 25')->fetchAll();
        $evSite=eg_site_addr(); ?>
  <div class="panel reveal" style="margin-bottom:22px"><div class="pad">
    <h4 class="lbl" style="margin-bottom:14px">EVOTE</h4>
    <?php if ($evSite===''): ?><p class="note warn" style="margin-top:0">The site wallet is not set up: open <a href="<?=esc(app_url('admin'))?>" style="color:#175c3c;font-weight:600">EVOTE site wallet</a>, set its admin password and load the site's evote-wallet.json. Until then nobody can deposit EVOTE.</p><?php endif; ?>
    <div class="frow3">
      <div><div class="kv"><span>User balances</span><b class="mono"><?=esc(eg_fmt($evBal))?></b></div>
           <div class="kv"><span>Held on <?=$evHeldN?> deal(s)</span><b class="mono"><?=esc(eg_fmt($evHeld))?></b></div></div>
      <div><div class="kv"><span>Owed in total</span><b class="mono"><?=esc(eg_fmt($evBal+$evHeld))?></b></div>
           <div class="kv"><span>Fees earned</span><b class="mono" style="color:#175c3c"><?=esc(eg_fmt($evFees))?></b></div>
           <div class="kv"><span>Paid to Observers</span><b class="mono" style="color:#5d3fd3"><?=esc(eg_fmt($evObs))?></b></div></div>
      <div><div class="kv"><span>Deposited</span><b class="mono"><?=esc((string)$evDep)?></b></div>
           <div class="kv"><span>Withdrawn</span><b class="mono"><?=esc((string)$evOut)?></b></div></div>
    </div>
    <p class="note">The <a href="<?=esc(app_url('admin'))?>" style="color:#175c3c;font-weight:600">EVOTE site wallet</a> page (separate password) loads the wallet and shows holdings vs. owed. Its withdraw only ever sends the free part (fees), never what users or deals hold.</p>
    <?php if ($evSite!==''): ?><p class="note mono" style="font-size:11px;word-break:break-all">Site address: <?=esc($evSite)?></p><?php endif; ?>
    <?php if ($evTop): ?><div style="overflow-x:auto"><table class="tbl"><thead><tr><th>User</th><th>Balance</th><th>Last address</th></tr></thead><tbody>
      <?php foreach ($evTop as $a): ?><tr><td><?=esc($a['username'] ?? ('#'.$a['user_id']))?></td><td class="mono"><?=esc(eg_fmt((int)$a['bal_m']))?></td><td class="mono" style="font-size:11px"><?=esc($a['addr'] !== '' ? substr($a['addr'],0,20).'…' : '—')?></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
  </div></div>

  <div class="panel reveal"><div class="pad">
    <h4 class="lbl" style="margin-bottom:14px">All deals (<?=count($deals)?>)</h4>
    <?php if(!$deals): ?><p class="note">No deals yet.</p><?php else: ?>
    <div style="overflow-x:auto"><table class="tbl"><thead><tr>
      <th>Code</th><th>Parties</th><th>Amount</th><th>Status</th><th>Updated</th><th>Set</th></tr></thead><tbody>
      <?php foreach ($deals as $d): [$b,$s,$o]=party_names($d); ?>
      <tr><td class="mono"><a href="<?=esc(app_url('page=deal&code='.$d['code']))?>" style="font-weight:600;color:#175c3c;text-decoration:none"><?=esc($d['code'])?></a></td>
        <td><?=esc($b)?> / <?=esc($s)?> <span style="color:#5d3fd3">(<?=esc($o)?>)</span></td>
        <td class="mono"><?=esc(money((float)$d['amount'],$d['currency']))?><?php if (is_evote($d) && (int)$d['held_m']>0): ?><br><span style="font-size:10px;color:#175c3c">held</span><?php endif; ?></td>
        <td><span class="stamp <?=esc(status_meta($d['status'])[1])?>" style="transform:none;font-size:9px;padding:5px 8px"><?=esc(status_meta($d['status'])[0])?></span></td>
        <td class="mono" style="font-size:11px"><?=esc($d['updated'])?></td>
        <td><form method="post" class="actrow" style="gap:6px"><?=csrf_field()?><input type="hidden" name="action" value="admin_status">
          <input type="hidden" name="code" value="<?=esc($d['code'])?>">
          <select class="inp" name="status"><?php foreach (ALL_STATUSES as $st): ?>
            <option value="<?=$st?>" <?=($st===$d['status']?'selected':'')?>><?=$st?></option><?php endforeach; ?></select>
          <button class="btn btn-paper sm" type="submit">Go</button></form></td></tr>
      <?php endforeach; ?></tbody></table></div><?php endif; ?>
  </div></div>

  <div class="panel reveal" style="margin-top:22px"><div class="pad">
    <h4 class="lbl" style="margin-bottom:14px">Disputes (<?=count($openDisputes)?> open)</h4>
    <?php if(!$dps): ?><p class="note">No disputes. Long may it last.</p><?php else: ?>
      <?php foreach ($dps as $dp): ?>
      <div class="actbox" style="margin-top:12px">
        <div class="deal-head"><span class="mono" style="font-weight:600;color:#15352a"><?=esc($dp['code'])?> · <?=esc(money((float)$dp['amount'],$dp['currency']))?></span>
          <span class="stamp <?=esc($dp['status']==='open'?'st-disputed':'st-released')?>" style="transform:none"><?=esc($dp['status']==='open'?'open':'resolved · '.$dp['resolution'])?></span></div>
        <p class="note" style="margin-top:8px"><b>Opened by <?=esc($dp['opened_by'])?> (<?=esc($dp['created'])?>):</b><br><?=esc(dec($dp['reason']) ?: '(sealed)')?></p>
        <?php if ($dp['status']==='open'): ?>
        <div class="actrow" style="margin-top:12px">
          <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="admin_resolve">
            <input type="hidden" name="dispute_id" value="<?=$dp['id']?>"><input type="hidden" name="outcome" value="release">
            <button class="btn btn-green sm" type="submit">Release to seller</button></form>
          <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="admin_resolve">
            <input type="hidden" name="dispute_id" value="<?=$dp['id']?>"><input type="hidden" name="outcome" value="refund">
            <button class="btn btn-danger sm" type="submit">Refund buyer</button></form>
        </div><?php endif; ?>
      </div><?php endforeach; ?>
    <?php endif; ?>
  </div></div>

  <div class="panel reveal" style="margin-top:22px"><div class="pad">
    <h4 class="lbl" style="margin-bottom:16px">Settings</h4>
    <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="admin_settings">
      <div class="frow3">
        <div class="field"><label class="lbl">Site name</label><input class="inp" name="site_name" value="<?=esc((string)setting('site_name'))?>"></div>
        <div class="field"><label class="lbl">Tagline</label><input class="inp" name="tagline" value="<?=esc((string)setting('tagline'))?>"></div>
        <div class="field"><label class="lbl">Currency</label><select class="inp" name="currency">
          <?php foreach (CURRENCIES as $c): ?><option <?=$c===setting('currency')?'selected':''?>><?=$c?></option><?php endforeach; ?></select></div>
      </div>
      <div class="frow3" style="margin-top:14px">
        <div class="field"><label class="lbl">Desk fee %</label><input class="inp mono" name="fee_pct" type="number" step="0.1" min="0" max="25" value="<?=esc((string)setting('fee_pct'))?>"></div>
        <div class="field" style="grid-column:span 2"><label class="lbl">Support email</label><input class="inp" name="support_email" value="<?=esc((string)setting('support_email'))?>"></div>
      </div>
      <div class="frow3" style="margin-top:14px">
        <div class="field"><label class="lbl">Observer share (% of the Desk fee)</label><input class="inp mono" name="observer_share" type="number" step="any" min="0" max="100" value="<?=esc((string)setting('observer_share','40'))?>"></div>
        <div class="field"><label class="lbl">Extra Observer fee (% of amount, seller pays)</label><input class="inp mono" name="observer_extra_pct" type="number" step="any" min="0" max="25" value="<?=esc((string)setting('observer_extra_pct','0'))?>"></div>
        <div class="field"><label class="lbl">Observer is paid</label><select class="inp" name="observer_when">
          <option value="always" <?=setting('observer_when','always')!=='arbitrated'?'selected':''?>>on every completed deal</option>
          <option value="arbitrated" <?=setting('observer_when','always')==='arbitrated'?'selected':''?>>only when the Observer settles it</option></select></div>
      </div>
      <label class="note" style="display:flex;gap:8px;align-items:center;margin-top:10px"><input type="checkbox" name="observer_on_refund" value="1" <?=setting('observer_on_refund','0')==='1'?'checked':''?>>
        When the Observer refunds a deal, their share comes out of the refund (otherwise a refund returns everything).</label>
      <p class="note">These Observer terms are locked onto each deal when it is opened, so changes only affect new deals.</p>
      <div class="field" style="margin-top:14px"><label class="lbl">Payment link template — TODO: your processor. Tokens: {amount} {currency} {code}</label>
        <textarea class="inp mono" name="payment_link" style="font-size:12px"><?=esc((string)setting('payment_link'))?></textarea></div>
      <div class="field" style="margin-top:14px"><label class="lbl">Public verify link template. Token: {code}</label>
        <textarea class="inp mono" name="verify_link" style="font-size:12px"><?=esc((string)setting('verify_link'))?></textarea></div>
      <div class="actrow" style="margin-top:18px"><button class="btn btn-gold" type="submit">Save settings</button></div>
    </form>
  </div></div>
</div>
<?php page_foot(); exit;
}

/* ── home / dashboard ── */
html_head($u?'Dashboard':'Home'); masthead();
if ($u):
  $st=db()->prepare("SELECT d.*, u.username creator_username, u.rating_avg creator_avg, u.rating_count creator_cnt, c.username counter_username, c.rating_avg counter_avg, c.rating_count counter_cnt, o.username observer_username, o.rating_avg observer_avg, o.rating_count observer_cnt 
    FROM deals d LEFT JOIN users u ON u.id=d.creator_id LEFT JOIN users c ON c.id=d.counter_id LEFT JOIN users o ON o.id=d.observer_id 
    WHERE d.creator_id=? OR d.counter_id=? OR d.observer_id=? ORDER BY d.updated DESC");
  $st->execute([$u['id'],$u['id'],$u['id']]); $myDeals=$st->fetchAll();
  $myActive=array_filter($myDeals,fn($d)=>in_array($d['status'],['awaiting_payment','paid','shipped','delivered','disputed'],true));
  $myHeld=array_sum(array_map(fn($d)=>in_array($d['status'],['paid','shipped','delivered','disputed'],true)?(float)$d['amount']:0,$myDeals));
  $myDone=array_filter($myDeals,fn($d)=>in_array($d['status'],['released','refunded'],true)); ?>
<div class="wrap">
  <div class="topbar reveal in">
    <h2 class="disp">Welcome back, <?=esc($u['username'])?>.<?php if(is_admin($u)): ?><span class="rolechip">Desk</span><?php endif; ?></h2>
    <span class="chip"><span class="dot"></span><?=count($myActive)?> active</span>
    <span class="chip mono"><?=esc(money($myHeld,$siteCur))?> held</span>
    <a class="btn btn-gold" href="<?=esc(app_url('page=new'))?>">+ New deal</a>
  </div>
  <div class="deal-grid">
    <?php if(!$myDeals): ?>
      <div class="empty reveal in"><p class="eyebrow" style="margin-bottom:10px">Empty ledger</p>
        <p>No deals yet. Open your first escrow — it takes about thirty seconds.</p>
        <a class="btn btn-gold" style="margin-top:18px" href="<?=esc(app_url('page=new'))?>">Open a deal</a></div>
    <?php endif; ?>
    <?php foreach ($myDeals as $d): $m=status_meta($d['status']); $seat=side_of($d,$u); ?>
    <a class="ticket reveal" href="<?=esc(app_url('page=deal&code='.$d['code']))?>">
      <div class="tstub">
        <span class="lbl">you: <?=esc((string)$seat)?></span>
        <span class="tcode"><?=esc($d['code'])?></span>
        <span class="tamount"><?=esc(money((float)$d['amount'],$d['currency']))?></span>
        <span class="stamp <?=esc($m[1])?>" style="font-size:9px;padding:5px 8px"><?=esc($m[0])?></span>
      </div>
      <div class="tbody">
        <div class="titem"><?=esc(dec($d['item']))?></div>
        <div class="tsub">Obs: <?=esc($d['observer_username'] ?: '—')?></div>
        <?php tline($d['status'],true) ?>
        <div class="tfoot"><span>updated <?=esc(substr($d['updated'],0,16))?> UTC</span><span class="go">OPEN →</span></div>
      </div>
    </a>
    <?php endforeach; ?>
  </div>
</div>
<?php else: ?>
<div class="wrap">
  <section class="open-grid">
    <div class="reveal in">
      <p class="eyebrow">⛨ Escrow protocol · encrypted by default</p>
      <h1 class="disp">Money waits here until <em>both sides</em> say done.</h1>
      <p class="lede">Escaro is a 3-party escrow ledger. Open a deal, invite a trusted Observer, and release only on confirmation. If things go sideways, the Observer reviews the encrypted chat and arbitrates.</p>
      <div class="cta-row">
        <a class="btn btn-gold" href="<?=esc(app_url('#auth'))?>">Open an escrow deal</a>
        <a class="btn btn-line" href="<?=esc(app_url('page=verify'))?>">Verify a deal code</a>
      </div>
      <div class="statline">
        <div class="stat"><b data-count="<?=$stats['active']?>">0</b><span>Live deals</span></div>
        <div class="stat"><b data-count="<?=$stats['held']?>" data-dec="2" data-prefix="<?=esc(['USD'=>'$','EUR'=>'€','GBP'=>'£'][$siteCur] ?? '')?><?=esc($siteCur==='USD'||$siteCur==='EUR'||$siteCur==='GBP'?'':' '.$siteCur)?>">0</b><span>Value held (<?=esc($siteCur)?>)</span></div>
        <div class="stat"><b data-count="<?=$stats['settled']?>">0</b><span>Settled clean</span></div>
      </div>
    </div>
    <div class="sample-wrap reveal in" style="transition-delay:.15s">
      <div class="sheet"></div>
      <div class="sample panel"><div class="pad">
        <div class="samp-row">
          <div><div class="lbl">Deal code</div><div class="tcode" style="font-size:15px;margin-top:4px">ESC-4172-KQ88</div>
            <div class="samp-amt">$1,240<span style="font-size:16px">.00</span></div>
            <div class="samp-meta">ITEM · Vintage chronometer, s/n 0451<br>BUYER · M. Reyes&nbsp;&nbsp;→&nbsp;&nbsp;SELLER · A. Okafor<br>OBERVER · escrow_agent_01 ★★★★</div></div>
          <span class="stamp st-shipped" style="margin-top:4px">Shipped · proof locked</span>
        </div>
        <div style="margin-top:18px"><?php tline('shipped',true) ?></div>
        <div class="samp-meta" style="margin-top:14px">LEDGER ENTRY · AES-256-GCM · <?=gmdate('Y-m-d')?></div>
        <div class="sealmark"><?php seal(84)?></div>
      </div></div>
    </div>
  </section>

  <section class="reveal">
    <p class="eyebrow" style="margin-bottom:8px">The protocol</p>
    <h2 class="disp" style="margin-bottom:22px">Four moves. No trust required.</h2>
    <div class="proto"><span class="num">01</span><div><h3>Create &amp; Invite</h3><p>One party opens a deal and invites a trusted, registered Observer. The Observer's reputation is visible to everyone before they agree.</p></div><span class="tag">3-party trust</span></div>
    <div class="proto"><span class="num">02</span><div><h3>Fund</h3><p>The buyer pays through your payment link and confirms. Funds sit in escrow — the seller sees proof, not promises.</p></div><span class="tag">your processor</span></div>
    <div class="proto"><span class="num">03</span><div><h3>Ship &amp; Lock</h3><p>The seller ships and inputs a tracking number or serial. This proof is cryptographically sealed and cannot be altered later.</p></div><span class="tag">immutable proof</span></div>
    <div class="proto"><span class="num">04</span><div><h3>Release</h3><p>One confirmation unlocks the funds. If things go sideways, the Observer reviews the encrypted chat and arbitrates.</p></div><span class="tag">desk arbitration</span></div>
  </section>

  <section class="auth-grid" id="auth">
    <div class="reveal">
      <p class="eyebrow">Take your seat</p>
      <h2 class="disp" style="margin:10px 0 14px">The table is set.</h2>
      <p class="lede">Create an account to open deals, claim counterparty seats, or act as a trusted Observer. The very first account on a fresh install becomes the Desk — the admin who manages the platform.</p>
      <ul class="seclist">
        <li><span><b>Passwords</b> — salted &amp; hashed, never stored in plain.</span></li>
        <li><span><b>Deal fields</b> — AES-256-GCM encrypted before SQLite writes them.</span></li>
        <li><span><b>Chat</b> — private, tamper-evident messaging for evidence.</span></li>
        <li><span><b>Reputation</b> — immutable 5-star ratings build trust.</span></li>
      </ul>
    </div>
    <div class="panel reveal" style="transition-delay:.12s">
      <div class="tabs">
        <button class="tab on" data-group="auth" data-tab="in" type="button">Sign in</button>
        <button class="tab" data-group="auth" data-tab="up" type="button">Create account</button>
      </div>
      <div class="pane on" data-group="auth" data-pane="in">
        <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="login">
          <div class="field"><label class="lbl">Username</label><input class="inp" name="username" required autocomplete="username"></div>
          <div class="field" style="margin-top:14px"><label class="lbl">Password</label><input class="inp" type="password" name="password" required autocomplete="current-password"></div>
          <button class="btn btn-green" style="width:100%;margin-top:20px" type="submit">Sign in →</button>
        </form>
      </div>
      <div class="pane" data-group="auth" data-pane="up">
        <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="register">
          <div class="field"><label class="lbl">Username</label><input class="inp" name="username" required minlength="3" maxlength="24" autocomplete="username"></div>
          <div class="field" style="margin-top:14px"><label class="lbl">Email (optional)</label><input class="inp" name="email" type="email" autocomplete="email"></div>
          <div class="field" style="margin-top:14px"><label class="lbl">Password (min 8)</label><input class="inp" type="password" name="password" required minlength="8" autocomplete="new-password"></div>
          <button class="btn btn-gold" style="width:100%;margin-top:20px" type="submit">Create account →</button>
        </form>
      </div>
    </div>
  </section>
</div>
<?php endif; page_foot();