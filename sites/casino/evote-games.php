<?php
declare(strict_types=1);
/**
 * EVOTE GAMES — shared wallet layer for the EVOTE game sites (roulette, lotto, poker, ...).
 *
 * One copy of this file sits next to each game's index.php. Each site keeps its OWN balances,
 * bankroll, site wallet and admin password (per-site, like the dice site).
 *
 * What it does for a game:
 *   - players: no login; a 160-bit play key in an http-only cookie (+ a recovery key to restore it)
 *   - real EVOTE balance: deposit with a voucher / signed transfer lines made out to the site
 *     address; cash out whole coins, signed by the site wallet (loaded once in the admin)
 *   - practice chips (optional, EG_PRACTICE): free faucet chips that can be played but never cashed out
 *   - provably fair draws: HMAC-SHA256(server seed, "client seed:nonce:block") stream, rejection
 *     sampled; the server seed hash is shown before you play, rotating reveals it; players can
 *     re-check every round in the browser
 *   - bankroll safety: real-money rounds are refused if their worst case could pay out more than
 *     max_profit_pct % of the free bankroll (holdings minus what players are owed)
 *   - admin page (?admin): password setup + login limiter, load site wallet, settings, import
 *     bankroll, withdraw house profit, stats
 *   - JSON API at ?eg=<action> used by the wallet drawer (eg_panel())
 *
 * A game defines its constants, then:   require __DIR__ . '/evote-games.php';
 *   (registers its hooks, e.g. eg_add_liability(...)), then calls eg_route();
 *   EG_GAME (id, a-z0-9), EG_TITLE, EVOTE_URL, EG_DATA_DIR, EG_CHIP_M (milli-weight per chip),
 *   EG_PRACTICE (bool), EG_PRACTICE_START / EG_PRACTICE_CLAIM (chips) / EG_PRACTICE_COOLDOWN (s)
 * and uses: eg_db(), eg_player(), eg_mode(), eg_play(), eg_practice_claim(), eg_panel(), ...
 *
 * Needs PHP >= 8.0 with sodium + pdo_sqlite + curl, and the EVOTE redeem/balance API.
 * Money unit inside the site: milli-weight (1 coin weight = 1000).
 */

if (!defined('EG_GAME'))              define('EG_GAME', 'game');
if (!defined('EG_TITLE'))             define('EG_TITLE', 'EVOTE Game');
if (!defined('EVOTE_URL'))            define('EVOTE_URL', 'http://127.0.0.1/evote/index.php');
if (!defined('EG_DATA_DIR'))          define('EG_DATA_DIR', __DIR__ . '/' . EG_GAME . '-data');
if (!defined('EG_CHIP_M'))            define('EG_CHIP_M', 100);          // 1 chip = 0.1 weight
if (!defined('EG_PRACTICE'))          define('EG_PRACTICE', true);
if (!defined('EG_PRACTICE_START'))    define('EG_PRACTICE_START', 100);
if (!defined('EG_PRACTICE_CLAIM'))    define('EG_PRACTICE_CLAIM', 250);
if (!defined('EG_PRACTICE_COOLDOWN')) define('EG_PRACTICE_COOLDOWN', 600);
if (!defined('EG_ADMIN_MAX_FAILS'))   define('EG_ADMIN_MAX_FAILS', 5);    // wrong admin passwords per IP ...
if (!defined('EG_ADMIN_LOCK_SEC'))    define('EG_ADMIN_LOCK_SEC', 900);   // ... then locked out for 15 minutes
if (!defined('EG_RETURN_IDLE_DAYS'))  define('EG_RETURN_IDLE_DAYS', 30);  // real balances idle this long go back to the address they came from (0 = off)
const EG_M = 1000;                                                           // milli-weight per weight
const EG_DEFAULTS = ['min_bet' => '0.1', 'max_profit_pct' => '1', 'paused' => '0'];

/* ---------------------------------------------------------------- storage */

function eg_db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    if (!is_dir(EG_DATA_DIR)) @mkdir(EG_DATA_DIR, 0700, true);
    foreach ([EG_DATA_DIR . '/.htaccess' => "Require all denied\nDeny from all\n", EG_DATA_DIR . '/index.html' => '',
              EG_DATA_DIR . '/web.config' => "<?xml version=\"1.0\"?><configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n"] as $f => $c)
        if (!is_file($f)) @file_put_contents($f, $c);
    $pdo = new PDO('sqlite:' . EG_DATA_DIR . '/' . EG_GAME . '.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA journal_mode=WAL');
    $pdo->exec('PRAGMA busy_timeout=8000');
    $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS eg_meta (k TEXT PRIMARY KEY, v TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS eg_admin_fails (ip TEXT NOT NULL, ts INTEGER NOT NULL);
CREATE INDEX IF NOT EXISTS idx_eg_admin_fails ON eg_admin_fails(ip,ts);
CREATE TABLE IF NOT EXISTS eg_players (
  id TEXT PRIMARY KEY, balance INTEGER NOT NULL DEFAULT 0, practice INTEGER NOT NULL DEFAULT 0, last_claim INTEGER NOT NULL DEFAULT 0,
  addr TEXT NOT NULL DEFAULT '', server_seed TEXT NOT NULL, client_seed TEXT NOT NULL, nonce INTEGER NOT NULL DEFAULT 0,
  wagered INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL, updated INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS eg_deposits (line_hash TEXT PRIMARY KEY, player TEXT NOT NULL, weight INTEGER NOT NULL, from_addr TEXT NOT NULL, ts INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS eg_rounds (
  id INTEGER PRIMARY KEY AUTOINCREMENT, player TEXT NOT NULL, mode TEXT NOT NULL, stake INTEGER NOT NULL, payout INTEGER NOT NULL,
  result TEXT NOT NULL, draws TEXT NOT NULL, seed_hash TEXT NOT NULL, client_seed TEXT NOT NULL, nonce INTEGER NOT NULL, ts INTEGER NOT NULL);
CREATE INDEX IF NOT EXISTS idx_eg_rounds_player ON eg_rounds(player, id);
CREATE TABLE IF NOT EXISTS eg_seeds (player TEXT NOT NULL, server_seed TEXT NOT NULL, seed_hash TEXT NOT NULL, client_seed TEXT NOT NULL, last_nonce INTEGER NOT NULL, revealed INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS eg_cashouts (
  id INTEGER PRIMARY KEY AUTOINCREMENT, player TEXT NOT NULL, to_addr TEXT NOT NULL, weight INTEGER NOT NULL,
  coins INTEGER NOT NULL, status TEXT NOT NULL, detail TEXT NOT NULL DEFAULT '', ts INTEGER NOT NULL);
SQL);
    $cols = array_column($pdo->query('PRAGMA table_info(eg_players)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('seen', $cols, true)) $pdo->exec('ALTER TABLE eg_players ADD COLUMN seen INTEGER NOT NULL DEFAULT 0');
    return $pdo;
}
function eg_meta_get(string $k): ?string { $q = eg_db()->prepare('SELECT v FROM eg_meta WHERE k=?'); $q->execute([$k]); $v = $q->fetchColumn(); return $v === false ? null : (string)$v; }
function eg_meta_set(string $k, string $v): void { eg_db()->prepare('INSERT INTO eg_meta(k,v) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v')->execute([$k, $v]); }
function eg_setting(string $k): string { return eg_meta_get('set_' . $k) ?? EG_DEFAULTS[$k]; }

/* Master key: lives in a PHP file that prints nothing over HTTP. It encrypts the site wallet's
   seed (sodium secretbox) before it is stored in SQLite. */
function eg_master_key(): string {
    $file = EG_DATA_DIR . '/master-key.php';
    if (is_file($file) && preg_match('/KEY=([A-Za-z0-9+\/=]+)/', (string)file_get_contents($file), $m)) {
        $k = base64_decode($m[1], true); if ($k !== false && strlen($k) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES) return $k;
    }
    eg_db();   // makes sure the folder exists
    $k = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    if (@file_put_contents($file, "<?php http_response_code(404); exit; ?>\nKEY=" . base64_encode($k) . "\n", LOCK_EX) === false)
        throw new RuntimeException('cannot write ' . $file . ' - check folder permissions');
    @chmod($file, 0600);
    return $k;
}
function eg_seal(string $plain): string { $n = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES); return base64_encode($n . sodium_crypto_secretbox($plain, $n, eg_master_key())); }
function eg_unseal(string $box): ?string {
    $raw = base64_decode($box, true); if ($raw === false || strlen($raw) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) return null;
    $p = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), eg_master_key());
    return $p === false ? null : $p;
}

/* ---------------------------------------------------------------- EVOTE crypto + API */

function eg_pub_id_from_raw(string $raw): string {
    $der = hex2bin('302a300506032b6570032100') . $raw;
    return base64_encode("-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n");
}
/* An EVOTE address: today's key id, or a post-quantum E2 address. */
function eg_is_address(string $a): bool { return (bool)preg_match('/^E2[0-9a-f]{64}$/', $a) || eg_raw_from_pub_id($a) !== null; }
function eg_raw_from_pub_id(string $id): ?string {
    $pem = base64_decode($id, true); if ($pem === false) return null;
    $der = base64_decode((string)preg_replace('/-----(BEGIN|END)[^-]*-----|\s+/', '', $pem), true);
    if ($der === false || strlen($der) !== 44 || substr($der, 0, 12) !== hex2bin('302a300506032b6570032100')) return null;
    return substr($der, 12);
}
/* Opens an evote-wallet.json file (v2 legacy stream, v3, v4) exactly like the EVOTE wallet does. */
function eg_wallet_decrypt(array $f, string $pass): array {
    if (($f['format'] ?? '') !== 'evote-wallet') throw new RuntimeException('not an EVOTE wallet file');
    $ver = (int)($f['version'] ?? 2); $v3 = $ver === 3 || $ver === 4;     // v4 = v3 + a post-quantum key (the Ed25519 key is used here)
    if ($ver > 4) throw new RuntimeException("wallet file version $ver is newer than this page");
    $salt = base64_decode((string)($f['kdf']['salt'] ?? ''), true); $nonce = base64_decode((string)($f['nonce'] ?? ''), true);
    $ct = base64_decode((string)($f['ct'] ?? ''), true); $tag = base64_decode((string)($f['tag'] ?? ''), true);
    $iter = (int)($f['kdf']['iter'] ?? 60000);
    if ($salt === false || $nonce === false || $ct === false || $tag === false || $iter < 1000 || $iter > 5000000) throw new RuntimeException('damaged wallet file');
    $dk = hash_pbkdf2('sha256', $pass, $salt, $iter, 64, true);
    [$kE, $kM] = [substr($dk, 0, 32), substr($dk, 32)];
    $want = hash_hmac('sha256', ($ver === 4 ? 'evote-wallet-v4' : ($v3 ? 'evote-wallet-v3' : 'evote-wallet-v2')) . $salt . $nonce . $ct, $kM, true);
    if (!hash_equals($want, $tag)) throw new RuntimeException('wrong passphrase');
    $plain = '';
    $step = $v3 ? 32 : 64;
    for ($i = 0; $i < strlen($ct); $i += $step) {
        $ks = hash_hmac('sha256', ($v3 ? 'ks3' : '') . $nonce . pack('N', intdiv($i, $step)), $kE, true);
        $chunk = substr($ct, $i, $step);
        $plain .= (substr($chunk, 0, 32) ^ substr($ks, 0, strlen(substr($chunk, 0, 32)))) . substr($chunk, 32);
    }
    $data = json_decode($plain, true);
    $seed = is_array($data) ? hex2bin((string)($data['seed'] ?? '')) : false;
    if ($seed === false || strlen($seed) !== 32) throw new RuntimeException('wallet contents unreadable');
    $kp = sodium_crypto_sign_seed_keypair($seed);
    $pub = eg_pub_id_from_raw(sodium_crypto_sign_publickey($kp));
    if ($pub !== ($f['pub'] ?? '')) throw new RuntimeException('wallet public key mismatch');
    return ['seed' => $seed, 'pub' => $pub];
}
function eg_site_key(): ?array {
    $box = eg_meta_get('wallet_box'); if ($box === null) return null;
    $seed = eg_unseal($box); if ($seed === null || strlen($seed) !== 32) return null;
    $kp = sodium_crypto_sign_seed_keypair($seed);
    return ['sk' => sodium_crypto_sign_secretkey($kp), 'pub' => eg_pub_id_from_raw(sodium_crypto_sign_publickey($kp))];
}
function eg_site_addr(): string { return (string)eg_meta_get('wallet_pub'); }
function eg_ready(): bool { return eg_site_addr() !== '' && eg_meta_get('admin_hash') !== null; }
function eg_make_line(array $k, string $type, array $fields): string {
    $payload = implode('|', array_merge([$type, '1', $k['pub'], (string)time(), base64_encode(random_bytes(16))], $fields));
    return $payload . '|' . base64_encode(sodium_crypto_sign_detached($payload, $k['sk']));
}
function eg_evote(string $action, array $body): array {
    $c = curl_init(EVOTE_URL . '?action=' . $action);
    curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 8]);
    $raw = curl_exec($c); $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE); $err = curl_error($c);
    if ($raw === false) throw new RuntimeException('EVOTE server unreachable: ' . $err);
    $j = json_decode((string)$raw, true);
    if (!is_array($j)) throw new RuntimeException("EVOTE server gave an unexpected reply (HTTP $code)");
    if (empty($j['ok'])) throw new RuntimeException('EVOTE: ' . ($j['err'] ?? "HTTP $code"));
    return $j;
}
/* Exact whole-coin set for `target` weight (bounded subset-sum per coin size), else nearest. */
function eg_pick_coins(array $coins, int $target): array {
    $groups = [];
    usort($coins, fn($a, $b) => $a['updated'] <=> $b['updated']);
    foreach ($coins as $c) $groups[$c['amount']][] = $c;
    krsort($groups); $amts = array_keys($groups);
    $total = array_sum(array_column($coins, 'amount'));
    if ($target < 1 || !$coins) return ['exact' => null, 'below' => 0, 'above' => 0];
    $lim = min($total, $target + $amts[0]);
    if (count($amts) * ($lim + 1) > 4000000) $lim = min($lim, intdiv(4000000, count($amts)) - 1);
    $reach = array_fill(0, $lim + 1, false); $reach[0] = true; $layers = [];
    foreach ($amts as $a) {
        $cnt = count($groups[$a]); $nr = $reach; $u = array_fill(0, $lim + 1, 0);
        for ($s = $a; $s <= $lim; $s++) if (!$reach[$s] && $nr[$s - $a] && $u[$s - $a] < $cnt) { $nr[$s] = true; $u[$s] = $u[$s - $a] + 1; }
        $layers[] = $u; $reach = $nr;
    }
    $build = function (int $s) use ($amts, $layers, $groups) {
        $out = [];
        for ($k = count($amts) - 1; $k >= 0; $k--) { $n = $layers[$k][$s]; foreach (array_slice($groups[$amts[$k]], 0, $n) as $c) $out[] = $c; $s -= $n * $amts[$k]; }
        return $out;
    };
    if ($target <= $lim && $reach[$target]) return ['exact' => $build($target), 'below' => 0, 'above' => 0];
    $lo = min($target, $lim); while ($lo > 0 && !$reach[$lo]) $lo--;
    $hi = $target + 1; while ($hi <= $lim && !$reach[$hi]) $hi++;
    return ['exact' => null, 'below' => $lo, 'above' => $hi <= $lim ? $hi : 0];
}

/* ---------------------------------------------------------------- units */

function eg_fmt(int $m): string { return rtrim(rtrim(number_format($m / EG_M, 3, '.', ''), '0'), '.') ?: '0'; }
function eg_parse_amount($v): ?int {                 // "1.25" weight -> 1250 milli, max 3 decimals
    $v = trim((string)$v);
    if (!preg_match('/^\d{1,9}(\.\d{1,3})?$/', $v)) return null;
    [$i, $f] = array_pad(explode('.', $v), 2, '');
    return (int)$i * EG_M + (int)str_pad($f, 3, '0');
}
function eg_chips(int $m): int { return intdiv(max(0, $m), EG_CHIP_M); }
function eg_chip_weight(): string { return eg_fmt(EG_CHIP_M); }

/* ---------------------------------------------------------------- players */

function eg_new_seed(): string { return bin2hex(random_bytes(32)); }
function eg_cookie_name(): string { return 'eg_' . EG_GAME; }
function eg_player_id(string $key): string { return hash('sha256', 'evote-games|' . EG_GAME . '|' . $key); }
function eg_set_key_cookie(string $key): void {
    setcookie(eg_cookie_name(), $key, ['expires' => time() + 86400 * 365 * 5, 'path' => '/', 'samesite' => 'Lax',
        'httponly' => true, 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
    $_COOKIE[eg_cookie_name()] = $key;
}
function eg_play_key(): string {
    $k = (string)($_COOKIE[eg_cookie_name()] ?? '');
    return preg_match('/^[0-9a-f]{40}$/', $k) ? $k : '';
}
/* The current player (from the play-key cookie). With $create, a new player (and cookie) is made. */
function eg_player(bool $create = false): ?array {
    $key = eg_play_key();
    if ($key === '') {
        if (!$create) return null;
        $key = bin2hex(random_bytes(20));
        eg_set_key_cookie($key);
    }
    $id = eg_player_id($key);
    $q = eg_db()->prepare('SELECT * FROM eg_players WHERE id=?'); $q->execute([$id]);
    $p = $q->fetch(PDO::FETCH_ASSOC); $q->closeCursor();   // SQLite WAL: a read left open makes the next write fail at once ("database is locked")
    if (!$p && $create) {
        eg_db()->prepare('INSERT OR IGNORE INTO eg_players(id,practice,server_seed,client_seed,created,updated) VALUES(?,?,?,?,?,?)')
            ->execute([$id, EG_PRACTICE ? EG_PRACTICE_START * EG_CHIP_M : 0, eg_new_seed(), bin2hex(random_bytes(8)), time(), time()]);
        $q->execute([$id]); $p = $q->fetch(PDO::FETCH_ASSOC); $q->closeCursor();
    }
    if ($p && (int)$p['seen'] < time() - 300) {             // last activity, for EG_RETURN_IDLE_DAYS
        eg_db()->prepare('UPDATE eg_players SET seen=? WHERE id=?')->execute([time(), $id]);
        $p['seen'] = time();
    }
    return $p ?: null;
}
/* 'real' (EVOTE balance) or 'practice' (free chips, if EG_PRACTICE). */
function eg_mode(): string {
    if (!EG_PRACTICE) return 'real';
    $c = (string)($_COOKIE['eg_mode_' . EG_GAME] ?? '');
    if ($c === 'real' || $c === 'practice') return $c;
    return eg_ready() ? 'real' : 'practice';
}
function eg_set_mode(string $mode): void {
    if ($mode !== 'real' && $mode !== 'practice') return;
    if (!EG_PRACTICE) $mode = 'real';
    setcookie('eg_mode_' . EG_GAME, $mode, ['expires' => time() + 86400 * 365, 'path' => '/', 'samesite' => 'Lax',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
    $_COOKIE['eg_mode_' . EG_GAME] = $mode;
}
/* Balance (milli-weight) for a mode. */
function eg_balance(array $p, string $mode): int { return (int)($mode === 'practice' ? $p['practice'] : $p['balance']); }
function eg_claim_wait(array $p): int { return max(0, (int)$p['last_claim'] + EG_PRACTICE_COOLDOWN - time()); }

/* ---------------------------------------------------------------- provably fair */

/* A stream of fair integers for one round:
     block_k = HMAC-SHA256(key = server seed (hex string), msg = "client_seed:nonce:k")
   read as big-endian uint32s; int(n) rejects values >= floor(2^32/n)*n (no modulo bias) and
   returns v % n. Every draw is recorded as [n, value] so players can recompute it. */
final class EgFair {
    private string $buf = '';
    private int $block = 0;
    public array $draws = [];
    public function __construct(private string $server, private string $client, private int $nonce) {}
    private function u32(): int {
        if (strlen($this->buf) < 4) { $this->buf .= hash_hmac('sha256', $this->client . ':' . $this->nonce . ':' . $this->block, $this->server, true); $this->block++; }
        $v = unpack('N', substr($this->buf, 0, 4))[1];
        $this->buf = substr($this->buf, 4);
        return $v;
    }
    public function int(int $n): int {
        if ($n < 1 || $n > 1 << 24) throw new InvalidArgumentException('fair int range');
        $lim = intdiv(4294967296, $n) * $n;
        do { $v = $this->u32(); } while ($v >= $lim);
        $r = $v % $n;
        $this->draws[] = [$n, $r];
        return $r;
    }
    /* Fisher-Yates with fair draws (for cards etc.) */
    public function shuffle(array $a): array {
        for ($i = count($a) - 1; $i > 0; $i--) { $j = $this->int($i + 1); [$a[$i], $a[$j]] = [$a[$j], $a[$i]]; }
        return $a;
    }
}

/* ---------------------------------------------------------------- bankroll */

/* Everything the site owes players: their balances + whatever a game holds for them (e.g. lotto pots,
   registered with eg_add_liability). Only this much above it is "free" bankroll. */
function eg_add_liability(callable $fn): void { $GLOBALS['__eg_liab'][] = $fn; }
function eg_liabilities(): int {
    $sum = (int)eg_db()->query('SELECT COALESCE(SUM(balance),0) FROM eg_players')->fetchColumn();
    foreach ($GLOBALS['__eg_liab'] ?? [] as $fn) $sum += (int)$fn();
    return $sum;
}
function eg_holdings(): array {
    if (eg_site_addr() === '') return ['weight' => 0, 'coins' => []];
    $b = eg_evote('balance', ['pub' => eg_site_addr()]);
    return ['weight' => (int)$b['weight'], 'coins' => $b['coins']];
}
function eg_bank(): array {
    $h = eg_holdings(); $liab = eg_liabilities();
    $free = $h['weight'] * EG_M - $liab;
    return ['holdings' => $h['weight'] * EG_M, 'liabilities' => $liab, 'free' => $free,
            'max_profit' => max(0, (int)floor($free * (float)eg_setting('max_profit_pct') / 100))];
}
function eg_lock(callable $fn) {               // one money-moving request at a time (re-entrant within a request)
    static $held = false;
    if ($held) return $fn();
    eg_db();
    $fh = fopen(EG_DATA_DIR . '/money.lock', 'c'); flock($fh, LOCK_EX); $held = true;
    try { return $fn(); } finally { $held = false; flock($fh, LOCK_UN); fclose($fh); }
}

/* ---------------------------------------------------------------- playing a round */

/**
 * Plays one round for the current player.
 *   $stake      milli-weight taken from the mode's balance
 *   $maxPayout  the most this round can pay back (incl. stake) - checked against the bankroll
 *               before anything is drawn (real mode)
 *   $resolve    fn(EgFair $f): ['payout' => milli, 'result' => string, ...extra] - draw with $f only
 * Returns the resolve() array + ['nonce','seed_hash','balance','mode'], or throws EgError.
 */
final class EgError extends RuntimeException {}
function eg_play(string $mode, int $stake, int $maxPayout, callable $resolve): array {
    if ($mode !== 'real' && $mode !== 'practice') throw new EgError('bad mode');
    if ($mode === 'practice' && !EG_PRACTICE) throw new EgError('practice chips are switched off on this site');
    if ($stake < 1) throw new EgError('place a bet first');
    if ($mode === 'real') {
        if (!eg_ready()) throw new EgError('real-EVOTE play is not set up yet on this site (the admin needs to load the site wallet)');
        if (eg_setting('paused') === '1') throw new EgError('real-EVOTE play is paused by the admin');
        $min = eg_parse_amount(eg_setting('min_bet')) ?? 0;
        if ($stake < $min) throw new EgError('minimum bet is ' . eg_setting('min_bet') . ' weight');
    }
    return eg_lock(function () use ($mode, $stake, $maxPayout, $resolve) {
        $p = eg_player(); if (!$p) throw new EgError('no player - reload the page');
        $col = $mode === 'practice' ? 'practice' : 'balance';
        if (eg_balance($p, $mode) < $stake) throw new EgError($mode === 'practice' ? 'not enough practice chips' : 'not enough balance - deposit EVOTE or bet less');
        if ($mode === 'real') {
            $bank = eg_bank();
            if ($maxPayout - $stake > $bank['max_profit'])
                throw new EgError('this bet could win more than the bankroll allows right now (max win ' . eg_fmt($bank['max_profit']) . ' weight) - bet less');
        }
        $f = new EgFair($p['server_seed'], $p['client_seed'], (int)$p['nonce']);
        $r = $resolve($f);
        $payout = max(0, (int)($r['payout'] ?? 0));
        if ($payout > $maxPayout) throw new EgError('internal: payout above the declared maximum');
        $db = eg_db(); $db->beginTransaction();
        $u = $db->prepare("UPDATE eg_players SET $col=$col-?+?, nonce=nonce+1, wagered=wagered+?, updated=? WHERE id=? AND nonce=? AND $col>=?");
        $u->execute([$stake, $payout, $mode === 'real' ? $stake : 0, time(), $p['id'], (int)$p['nonce'], $stake]);
        if ($u->rowCount() !== 1) { $db->rollBack(); throw new EgError('please retry'); }
        $seedHash = hash('sha256', $p['server_seed']);
        $db->prepare('INSERT INTO eg_rounds(player,mode,stake,payout,result,draws,seed_hash,client_seed,nonce,ts) VALUES(?,?,?,?,?,?,?,?,?,?)')
           ->execute([$p['id'], $mode, $stake, $payout, (string)($r['result'] ?? ''), json_encode($f->draws), $seedHash, $p['client_seed'], (int)$p['nonce'], time()]);
        $db->commit();
        return $r + ['payout' => $payout, 'nonce' => (int)$p['nonce'], 'seed_hash' => $seedHash, 'mode' => $mode,
                     'balance' => eg_balance(eg_player(), $mode)];
    });
}

/* For games that don't settle in one step (lotto): take a stake from the current player now, pay
   winnings to any player later. Call both inside eg_lock(). Amounts in milli-weight. */
function eg_take(string $mode, int $m): array {
    if ($mode !== 'real' && $mode !== 'practice') throw new EgError('bad mode');
    if ($mode === 'practice' && !EG_PRACTICE) throw new EgError('practice chips are switched off on this site');
    if ($mode === 'real') {
        if (!eg_ready()) throw new EgError('real-EVOTE play is not set up yet on this site (the admin needs to load the site wallet)');
        if (eg_setting('paused') === '1') throw new EgError('real-EVOTE play is paused by the admin');
    }
    if ($m < 1) throw new EgError('nothing to pay');
    $p = eg_player(); if (!$p) throw new EgError('no player - reload the page');
    $col = $mode === 'practice' ? 'practice' : 'balance';
    $u = eg_db()->prepare("UPDATE eg_players SET $col=$col-?, wagered=wagered+?, updated=? WHERE id=? AND $col>=?");
    $u->execute([$m, $mode === 'real' ? $m : 0, time(), $p['id'], $m]);
    if ($u->rowCount() !== 1) throw new EgError($mode === 'practice' ? 'not enough practice chips' : 'not enough balance - deposit EVOTE or buy less');
    return eg_player();
}
function eg_give(string $playerId, string $mode, int $m): void {
    if ($m < 1) return;
    $col = $mode === 'practice' ? 'practice' : 'balance';
    eg_db()->prepare("UPDATE eg_players SET $col=$col+?, updated=? WHERE id=?")->execute([$m, time(), $playerId]);
}

/* Practice faucet: EG_PRACTICE_CLAIM chips every EG_PRACTICE_COOLDOWN seconds. Returns chips added (0 = wait). */
function eg_practice_claim(): int {
    if (!EG_PRACTICE) return 0;
    $p = eg_player(true);
    $now = time();
    $u = eg_db()->prepare('UPDATE eg_players SET practice=practice+?, last_claim=?, updated=? WHERE id=? AND last_claim<=?');
    $u->execute([EG_PRACTICE_CLAIM * EG_CHIP_M, $now, $now, $p['id'], $now - EG_PRACTICE_COOLDOWN]);
    return $u->rowCount() === 1 ? EG_PRACTICE_CLAIM : 0;
}

function eg_player_view(array $p): array {
    $rounds = eg_db()->prepare('SELECT id,mode,stake,payout,result,draws,seed_hash,client_seed,nonce,ts FROM eg_rounds WHERE player=? ORDER BY id DESC LIMIT 30');
    $rounds->execute([$p['id']]);
    $seeds = eg_db()->prepare('SELECT server_seed,seed_hash,client_seed,last_nonce FROM eg_seeds WHERE player=? ORDER BY rowid DESC LIMIT 5');
    $seeds->execute([$p['id']]);
    return ['play_key' => eg_play_key(), 'mode' => eg_mode(),
            'balance' => eg_fmt((int)$p['balance']), 'balance_m' => (int)$p['balance'], 'chips' => eg_chips((int)$p['balance']),
            'practice_chips' => eg_chips((int)$p['practice']), 'claim_wait' => eg_claim_wait($p), 'addr' => $p['addr'],
            'seed_hash' => hash('sha256', $p['server_seed']), 'client_seed' => $p['client_seed'], 'nonce' => (int)$p['nonce'],
            'wagered' => eg_fmt((int)$p['wagered']),
            'rounds' => array_map(fn($r) => ['id' => (int)$r['id'], 'mode' => $r['mode'], 'stake' => eg_chips((int)$r['stake']),
                'payout' => eg_chips((int)$r['payout']), 'result' => $r['result'], 'draws' => json_decode($r['draws'], true),
                'seed_hash' => $r['seed_hash'], 'client_seed' => $r['client_seed'], 'nonce' => (int)$r['nonce'], 'ts' => (int)$r['ts']],
                $rounds->fetchAll(PDO::FETCH_ASSOC)),
            'old_seeds' => $seeds->fetchAll(PDO::FETCH_ASSOC)];
}

/* ---------------------------------------------------------------- idle balances */

/* Players who haven't been seen for EG_RETURN_IDLE_DAYS get their real balance (whole coins) sent back
   to the address their EVOTE came from (or their last cash-out address). Fractions of a coin stay.
   Runs from cron (php index.php return-idle) or the admin button - never inside a visitor's page load. */
function eg_idle_cutoff(): int { return time() - EG_RETURN_IDLE_DAYS * 86400; }
function eg_idle_waiting(): int {
    if (EG_RETURN_IDLE_DAYS <= 0) return 0;
    $q = eg_db()->prepare("SELECT COUNT(*) FROM eg_players WHERE balance>=? AND addr<>'' AND MAX(seen,updated)<?");
    // bind as INTEGER: MAX(...) has no column affinity, and SQLite treats any integer as smaller than a
    // text value - a string-bound cutoff would make EVERY player look idle
    $q->bindValue(1, EG_M, PDO::PARAM_INT); $q->bindValue(2, eg_idle_cutoff(), PDO::PARAM_INT);
    $q->execute(); return (int)$q->fetchColumn();
}
function eg_return_idle(int $max = 20): array {
    if (EG_RETURN_IDLE_DAYS <= 0) return ['returned' => 0, 'weight' => 0, 'notes' => ['EG_RETURN_IDLE_DAYS is 0 (off)']];
    return eg_lock(function () use ($max) {
        $key = eg_site_key(); if (!$key) throw new EgError('the site wallet is not loaded');
        $q = eg_db()->prepare("SELECT * FROM eg_players WHERE balance>=? AND addr<>'' AND MAX(seen,updated)<? ORDER BY MAX(seen,updated) LIMIT " . max(1, $max));
        $q->bindValue(1, EG_M, PDO::PARAM_INT); $q->bindValue(2, eg_idle_cutoff(), PDO::PARAM_INT);   // integers, see eg_idle_waiting()
        $q->execute();
        $done = 0; $total = 0; $notes = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $w = intdiv((int)$p['balance'], EG_M);
            if (!eg_is_address($p['addr'])) { $notes[] = substr($p['id'], 0, 10) . ': no valid return address'; continue; }
            try { $plan = eg_send_coins($key, $p['addr'], $w); }
            catch (Throwable $e) { $notes[] = substr($p['id'], 0, 10) . ': ' . $e->getMessage(); continue; }
            $db = eg_db(); $db->beginTransaction();
            $u = $db->prepare('UPDATE eg_players SET balance=balance-?, updated=? WHERE id=? AND balance>=?');
            $u->execute([$w * EG_M, time(), $p['id'], $w * EG_M]);
            if ($u->rowCount() !== 1) { $db->rollBack(); continue; }
            $db->prepare('INSERT INTO eg_cashouts(player,to_addr,weight,coins,status,ts) VALUES(?,?,?,?,?,?)')->execute([$p['id'], $p['addr'], $w, $plan['coins'], 'auto-return', time()]);
            $cid = (int)$db->lastInsertId();
            $db->commit();
            $sent = 0; $err = '';
            try {
                $r = eg_evote('redeem', ['lines' => $plan['lines'], 'to' => $p['addr']]);
                $sent = (int)($r['to']['weight'] ?? 0);
                foreach ($r['items'] as $it) if (($it['status'] ?? '') !== 'deposited') $err .= ($it['status'] ?? '?') . ' ' . ($it['err'] ?? '') . '; ';
            } catch (Throwable $e) { $err = $e->getMessage(); }
            $db->beginTransaction();
            if ($w - $sent > 0) $db->prepare('UPDATE eg_players SET balance=balance+? WHERE id=?')->execute([($w - $sent) * EG_M, $p['id']]);
            $db->prepare('UPDATE eg_cashouts SET status=?, detail=? WHERE id=?')->execute([$sent === $w ? 'auto-returned' : ($sent ? 'auto-partial' : 'auto-failed'), trim($err), $cid]);
            $db->commit();
            if ($sent) { $done++; $total += $sent; }
            if ($err !== '') $notes[] = substr($p['id'], 0, 10) . ': ' . trim($err);
        }
        return ['returned' => $done, 'weight' => $total, 'notes' => $notes];
    });
}

/* ---------------------------------------------------------------- http */

function eg_out(array $a, int $code = 200): void { http_response_code($code); header('Content-Type: application/json'); header('Cache-Control: no-store'); echo json_encode($a); exit; }
function eg_fail(string $err, int $code = 400): void { eg_out(['ok' => false, 'err' => $err], $code); }
function eg_same_origin(): bool {
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    foreach (['HTTP_ORIGIN', 'HTTP_REFERER'] as $h) if (!empty($_SERVER[$h])) {
        $p = parse_url((string)$_SERVER[$h]);
        if (($p['host'] ?? '') !== '' && strtolower($p['host'] . (isset($p['port']) ? ':' . $p['port'] : '')) !== $host) return false;
    }
    return true;
}
/* Admin password attempt limiter (per IP). Behind a proxy/CDN every visitor shares the proxy's IP. */
function eg_admin_ip(): string { return (string)($_SERVER['REMOTE_ADDR'] ?? ''); }
function eg_admin_wait(): int {
    $db = eg_db(); $db->prepare('DELETE FROM eg_admin_fails WHERE ts<?')->execute([time() - EG_ADMIN_LOCK_SEC]);
    $q = $db->prepare('SELECT COUNT(*), MAX(ts) FROM eg_admin_fails WHERE ip=?'); $q->execute([eg_admin_ip()]);
    [$n, $last] = $q->fetch(PDO::FETCH_NUM);
    return (int)$n >= EG_ADMIN_MAX_FAILS ? max(1, (int)$last + EG_ADMIN_LOCK_SEC - time()) : 0;
}
function eg_admin_fail(): void { eg_db()->prepare('INSERT INTO eg_admin_fails(ip,ts) VALUES(?,?)')->execute([eg_admin_ip(), time()]); }
function eg_admin_clear(): void { eg_db()->prepare('DELETE FROM eg_admin_fails WHERE ip=?')->execute([eg_admin_ip()]); }
function eg_admin_ok(): bool {
    $h = eg_meta_get('admin_hash'); $t = (string)($_SERVER['HTTP_X_ADMIN_PASS'] ?? '');
    return $h !== null && $t !== '' && sodium_crypto_pwhash_str_verify($h, $t);
}
function eg_redeem_body($v): array {                    // voucher / coin bundle / raw lines -> redeem body
    $body = ['to' => eg_site_addr()];
    if (is_string($v) && $v !== '' && $v[0] === '{') $v = json_decode($v, true);
    if (is_array($v)) {
        if (($v['format'] ?? '') === 'evote-coins') { $lines = []; foreach ((array)($v['coins'] ?? []) as $c) foreach ((array)($c['lines'] ?? []) as $l) $lines[] = $l; $body['lines'] = $lines; }
        else $body['voucher'] = $v;
    } elseif (is_string($v) && trim($v) !== '') $body['raw'] = $v;
    else throw new EgError('paste a voucher or signed transfer lines');
    return $body;
}
function eg_send_coins(array $key, string $to, int $w): array {   // whole coins from the site wallet -> address
    $plan = eg_pick_coins(eg_holdings()['coins'], $w);
    if (!$plan['exact']) throw new EgError("no exact set of the site's coins adds up to $w right now (coins can't be split). Closest: "
        . implode(' or ', array_filter([$plan['below'] ?: null, $plan['above'] ?: null])));
    $lines = array_map(fn($c) => eg_make_line($key, 'SIGNED_TRANSFER', [$c['hash'], $to, (string)$c['amount'], (string)(time() + 3600)]), $plan['exact']);
    return ['coins' => count($plan['exact']), 'lines' => $lines];
}

/* JSON API used by the wallet drawer and the admin page: POST ?eg=<action>, application/json. */
function eg_api(string $action): void {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') eg_fail('POST required', 405);
    if (!eg_same_origin()) eg_fail('cross-origin blocked', 403);
    if (stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') === false) eg_fail('application/json required', 415);
    $in = json_decode((string)file_get_contents('php://input'), true); if (!is_array($in)) $in = [];
    try {
        switch ($action) {
        case 'state': {
            $p = eg_player(true);
            $view = ['ok' => true, 'game' => EG_GAME, 'title' => EG_TITLE, 'site' => eg_site_addr(), 'ready' => eg_ready(),
                     'installed' => eg_meta_get('admin_hash') !== null, 'paused' => eg_setting('paused') === '1',
                     'min_bet' => eg_setting('min_bet'), 'chip' => eg_chip_weight(), 'practice' => EG_PRACTICE,
                     'claim_chips' => EG_PRACTICE_CLAIM, 'player' => eg_player_view($p)];
            try { $b = eg_bank(); $view['max_profit'] = eg_fmt($b['max_profit']); $view['bank_ok'] = true; }
            catch (Throwable $e) { $view['max_profit'] = '0'; $view['bank_ok'] = false; $view['bank_err'] = $e->getMessage(); }
            eg_out($view);
        }
        case 'mode': {
            eg_set_mode((string)($in['mode'] ?? ''));
            eg_out(['ok' => true, 'mode' => eg_mode()]);
        }
        case 'use_key': {                                  // restore a saved play key on this browser
            $k = strtolower(trim((string)($in['key'] ?? '')));
            if (!preg_match('/^[0-9a-f]{40}$/', $k)) eg_fail('a recovery key is 40 letters/digits (0-9, a-f)');
            $q = eg_db()->prepare('SELECT 1 FROM eg_players WHERE id=?'); $q->execute([eg_player_id($k)]);
            $found = $q->fetchColumn(); $q->closeCursor();
            if (!$found) eg_fail('no player with that key on this site');
            eg_set_key_cookie($k);
            eg_out(['ok' => true, 'player' => eg_player_view(eg_player())]);
        }
        case 'claim': {
            if (!EG_PRACTICE) eg_fail('practice chips are switched off on this site');
            $got = eg_lock(fn() => eg_practice_claim());
            if (!$got) eg_fail('the practice faucet refills every ' . (int)ceil(EG_PRACTICE_COOLDOWN / 60) . ' min - come back shortly');
            eg_out(['ok' => true, 'chips' => $got, 'player' => eg_player_view(eg_player())]);
        }
        case 'deposit': {
            $p = eg_player(true);
            if (eg_site_addr() === '') eg_fail('the site wallet is not set up yet');
            $body = eg_redeem_body($in['voucher'] ?? null);
            $r = eg_lock(function () use ($body, $p) {
                $r = eg_evote('redeem', $body);
                $credit = 0; $from = '';
                $db = eg_db(); $db->beginTransaction();
                foreach ($r['items'] as $it) {
                    if (($it['status'] ?? '') !== 'deposited' || ($it['to'] ?? '') !== eg_site_addr()) continue;
                    $ins = $db->prepare('INSERT OR IGNORE INTO eg_deposits(line_hash,player,weight,from_addr,ts) VALUES(?,?,?,?,?)');
                    $ins->execute([$it['hash'], $p['id'], (int)$it['amount'], $it['from'], time()]);
                    if ($ins->rowCount() === 1) { $credit += (int)$it['amount']; $from = $from ?: $it['from']; }
                }
                if ($credit > 0) {
                    $db->prepare("UPDATE eg_players SET balance=balance+?, addr=CASE WHEN addr='' THEN ? ELSE addr END, updated=? WHERE id=?")
                       ->execute([$credit * EG_M, $from, time(), $p['id']]);
                }
                $db->commit();
                return ['credit' => $credit, 'items' => $r['items']];
            });
            $msgs = array_values(array_filter(array_map(fn($i) => ($i['status'] ?? '') === 'deposited' ? null : ($i['status'] . (isset($i['err']) ? ': ' . $i['err'] : '')), $r['items'])));
            eg_out(['ok' => true, 'credited' => $r['credit'], 'notes' => $msgs, 'player' => eg_player_view(eg_player())]);
        }
        case 'seed': {                       // set client seed and/or rotate (reveals the old server seed)
            $p = eg_player(true);
            $cs = trim((string)($in['client_seed'] ?? $p['client_seed']));
            if (!preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $cs)) eg_fail('client seed: 1-64 letters, digits or _ . : -');
            eg_lock(function () use ($p, $cs) {
                $db = eg_db(); $db->beginTransaction();
                $db->prepare('INSERT INTO eg_seeds(player,server_seed,seed_hash,client_seed,last_nonce,revealed) VALUES(?,?,?,?,?,?)')
                   ->execute([$p['id'], $p['server_seed'], hash('sha256', $p['server_seed']), $p['client_seed'], (int)$p['nonce'], time()]);
                $db->prepare('UPDATE eg_players SET server_seed=?, client_seed=?, nonce=0, updated=? WHERE id=?')->execute([eg_new_seed(), $cs, time(), $p['id']]);
                $db->commit();
            });
            eg_out(['ok' => true, 'player' => eg_player_view(eg_player())]);
        }
        case 'cashout': {
            $p = eg_player(); if (!$p) eg_fail('no player');
            $to = trim((string)($in['to'] ?? '')); $w = (int)($in['weight'] ?? 0);
            if (!eg_is_address($to)) eg_fail('enter a valid EVOTE address (key id or E2 address)');
            if ($to === eg_site_addr()) eg_fail('that is the site address - use your own');
            if ($w < 1) eg_fail('enter a whole number of weight');
            $res = eg_lock(function () use ($to, $w) {
                $key = eg_site_key(); if (!$key) throw new EgError('the site wallet is not loaded');
                $p = eg_player();
                if ((int)$p['balance'] < $w * EG_M) throw new EgError('your balance is ' . eg_fmt((int)$p['balance']));
                $plan = eg_send_coins($key, $to, $w);
                $db = eg_db();
                $db->beginTransaction();               // take the balance first, refund whatever does not land
                $u = $db->prepare('UPDATE eg_players SET balance=balance-?, addr=?, updated=? WHERE id=? AND balance>=?');
                $u->execute([$w * EG_M, $to, time(), $p['id'], $w * EG_M]);
                if ($u->rowCount() !== 1) { $db->rollBack(); throw new EgError('please retry'); }
                $db->prepare('INSERT INTO eg_cashouts(player,to_addr,weight,coins,status,ts) VALUES(?,?,?,?,?,?)')->execute([$p['id'], $to, $w, $plan['coins'], 'signing', time()]);
                $cid = (int)$db->lastInsertId();
                $db->commit();
                $sent = 0; $err = '';
                try {
                    $r = eg_evote('redeem', ['lines' => $plan['lines'], 'to' => $to]);
                    $sent = (int)($r['to']['weight'] ?? 0);
                    foreach ($r['items'] as $it) if (($it['status'] ?? '') !== 'deposited') $err .= ($it['status'] ?? '?') . ' ' . ($it['err'] ?? '') . '; ';
                } catch (Throwable $e) { $err = $e->getMessage(); }
                $refund = $w - $sent;
                $db->beginTransaction();
                if ($refund > 0) $db->prepare('UPDATE eg_players SET balance=balance+?, updated=? WHERE id=?')->execute([$refund * EG_M, time(), $p['id']]);
                $db->prepare('UPDATE eg_cashouts SET status=?, detail=? WHERE id=?')->execute([$sent === $w ? 'sent' : ($sent ? 'partial' : 'failed'), trim($err), $cid]);
                $db->commit();
                return ['sent' => $sent, 'refunded' => $refund, 'err' => trim($err)];
            });
            eg_out(['ok' => true] + $res + ['player' => eg_player_view(eg_player())]);
        }

        /* ---- admin ---- */
        case 'admin_setup': {
            if (eg_meta_get('admin_hash') !== null) eg_fail('already set up', 409);
            $pw = (string)($in['password'] ?? '');
            if (strlen($pw) < 10) eg_fail('admin password: at least 10 characters');
            eg_master_key();
            eg_meta_set('admin_hash', sodium_crypto_pwhash_str($pw, SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE, SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE));
            eg_out(['ok' => true]);
        }
        case 'admin': {
            if ($w = eg_admin_wait()) eg_fail('too many wrong admin attempts from your address - try again in ' . ceil($w / 60) . ' min', 429);
            if (!eg_admin_ok()) { eg_admin_fail(); eg_fail('admin password rejected', 403); }
            eg_admin_clear();
            $op = (string)($in['op'] ?? '');
            if ($op === 'state') {
                $bank = null; $bankErr = '';
                try { $bank = eg_bank(); } catch (Throwable $e) { $bankErr = $e->getMessage(); }
                $st = eg_db()->query("SELECT COUNT(*) n, COALESCE(SUM(stake),0) wag, COALESCE(SUM(payout),0) paid FROM eg_rounds WHERE mode='real'")->fetch(PDO::FETCH_ASSOC);
                $pr = (int)eg_db()->query("SELECT COUNT(*) FROM eg_rounds WHERE mode='practice'")->fetchColumn();
                $dep = (int)eg_db()->query('SELECT COALESCE(SUM(weight),0) FROM eg_deposits')->fetchColumn();
                $co = (int)eg_db()->query("SELECT COALESCE(SUM(weight),0) FROM eg_cashouts WHERE status IN ('sent','partial')")->fetchColumn();
                $pl = eg_db()->query('SELECT substr(id,1,10) id, balance, addr, wagered, updated FROM eg_players WHERE balance>0 OR wagered>0 ORDER BY updated DESC LIMIT 30')->fetchAll(PDO::FETCH_ASSOC);
                $cos = eg_db()->query('SELECT id, substr(player,1,10) player, to_addr, weight, coins, status, detail, ts FROM eg_cashouts ORDER BY id DESC LIMIT 20')->fetchAll(PDO::FETCH_ASSOC);
                eg_out(['ok' => true, 'game' => EG_GAME, 'title' => EG_TITLE, 'site' => eg_site_addr(), 'wallet_loaded' => eg_site_key() !== null,
                        'chip' => eg_chip_weight(), 'practice' => EG_PRACTICE,
                        'settings' => ['min_bet' => eg_setting('min_bet'), 'max_profit_pct' => eg_setting('max_profit_pct'), 'paused' => eg_setting('paused')],
                        'bank' => $bank ? ['holdings' => eg_fmt($bank['holdings']), 'liabilities' => eg_fmt($bank['liabilities']), 'free' => eg_fmt($bank['free']), 'max_profit' => eg_fmt($bank['max_profit']), 'short' => $bank['free'] < 0] : null,
                        'bank_err' => $bankErr, 'evote_url' => EVOTE_URL,
                        'idle' => ['days' => EG_RETURN_IDLE_DAYS, 'waiting' => eg_idle_waiting()],
                        'stats' => ['rounds' => (int)$st['n'], 'wagered' => eg_fmt((int)$st['wag']), 'paid' => eg_fmt((int)$st['paid']), 'house_result' => eg_fmt((int)$st['wag'] - (int)$st['paid']),
                                    'practice_rounds' => $pr, 'deposited' => $dep, 'cashed_out' => $co],
                        'players' => array_map(fn($r) => ['id' => $r['id'], 'balance' => eg_fmt((int)$r['balance']), 'wagered' => eg_fmt((int)$r['wagered']), 'addr' => $r['addr'], 'updated' => (int)$r['updated']], $pl),
                        'cashouts' => $cos]);
            }
            if ($op === 'wallet') {
                $f = $in['wallet'] ?? null; if (is_string($f)) $f = json_decode($f, true);
                if (!is_array($f)) eg_fail('choose the site\'s evote-wallet.json file');
                $w = eg_lock(fn() => eg_wallet_decrypt($f, (string)($in['passphrase'] ?? '')));
                if (eg_site_addr() !== '' && eg_site_addr() !== $w['pub'] && eg_liabilities() > 0)
                    eg_fail('players still hold balances on the current site wallet - switch wallets only when liabilities are 0');
                eg_meta_set('wallet_box', eg_seal($w['seed'])); eg_meta_set('wallet_pub', $w['pub']);
                sodium_memzero($w['seed']);
                eg_out(['ok' => true, 'site' => eg_site_addr()]);
            }
            if ($op === 'settings') {
                $mp = (float)($in['max_profit_pct'] ?? 1);
                if ($mp <= 0 || $mp > 25) eg_fail('max win must be 0-25 % of the free bankroll');
                if (eg_parse_amount($in['min_bet'] ?? '') === null) eg_fail('min bet: a number with up to 3 decimals');
                eg_meta_set('set_max_profit_pct', (string)$mp);
                eg_meta_set('set_min_bet', (string)$in['min_bet']); eg_meta_set('set_paused', !empty($in['paused']) ? '1' : '0');
                eg_out(['ok' => true]);
            }
            if ($op === 'import') {                // load bankroll: coin bundle / voucher / raw lines -> EVOTE
                if (eg_site_addr() === '') eg_fail('load the site wallet first');
                $r = eg_evote('redeem', eg_redeem_body($in['data'] ?? ''));
                $h = eg_holdings();
                eg_out(['ok' => true, 'deposited_now' => (int)($r['to']['weight'] ?? 0), 'accepted_lines' => $r['accepted'] ?? 0, 'site_weight' => $h['weight']]);
            }
            if ($op === 'return_idle') {
                $r = eg_return_idle();
                eg_out(['ok' => true] + $r);
            }
            if ($op === 'withdraw') {              // house profit -> any address, never below player liabilities
                $to = trim((string)($in['to'] ?? '')); $w = (int)($in['weight'] ?? 0);
                if (!eg_is_address($to) || $w < 1) eg_fail('address and whole weight required');
                $res = eg_lock(function () use ($to, $w) {
                    $key = eg_site_key(); if (!$key) throw new EgError('the site wallet is not loaded');
                    $bank = eg_bank();
                    if ($w * EG_M > $bank['free']) throw new EgError('only ' . eg_fmt(max(0, $bank['free'])) . ' is free (the rest belongs to players)');
                    $plan = eg_send_coins($key, $to, $w);
                    $r = eg_evote('redeem', ['lines' => $plan['lines'], 'to' => $to]);
                    return ['sent' => (int)($r['to']['weight'] ?? 0)];
                });
                eg_out(['ok' => true] + $res);
            }
            eg_fail('unknown admin op');
        }
        default: eg_fail('unknown action', 404);
        }
    } catch (Throwable $e) { eg_fail($e->getMessage()); }
}

/* ---------------------------------------------------------------- shared front-end */

function eg_css(): string { return <<<'CSS'
/* defaults with zero specificity: a game's own ".eg-root{--eg-accent:...}" always wins */
:where(.eg-root){--eg-bg:#0b0f1a;--eg-panel:#121a2c;--eg-line:#26324d;--eg-ink:#eef2ff;--eg-mut:#97a3c2;--eg-accent:#e6b64f;--eg-good:#3ccf7a;--eg-bad:#ff6b6b;
  --eg-btn:#1a2440;--eg-input:#070a12}
.eg-root{font:14px/1.5 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;color:var(--eg-ink)}
.eg-root *{box-sizing:border-box}
.eg-fab{position:fixed;left:14px;bottom:14px;z-index:60;border:1px solid var(--eg-accent);background:var(--eg-panel);color:var(--eg-ink);
  border-radius:999px;padding:9px 16px;font:700 13px/1 system-ui,sans-serif;letter-spacing:.08em;cursor:pointer;box-shadow:0 8px 28px rgba(0,0,0,.5)}
.eg-fab b{color:var(--eg-accent)}
.eg-shade{position:fixed;inset:0;background:rgba(0,0,0,.55);z-index:61}
.eg-drawer{position:fixed;top:0;right:0;bottom:0;width:min(430px,100vw);z-index:62;background:var(--eg-bg);border-left:1px solid var(--eg-line);
  overflow-y:auto;padding:16px 16px 40px;box-shadow:-20px 0 60px rgba(0,0,0,.5)}
.eg-drawer h2{margin:0;font-size:16px;letter-spacing:.1em}
.eg-x{float:right;border:0;background:none;color:var(--eg-mut);font-size:22px;cursor:pointer;line-height:1}
.eg-card{background:var(--eg-panel);border:1px solid var(--eg-line);border-radius:12px;padding:12px 14px;margin-top:12px}
.eg-card h3{margin:0 0 8px;font-size:12px;letter-spacing:.1em;text-transform:uppercase;color:var(--eg-mut)}
.eg-root label{display:block;font-size:11px;letter-spacing:.08em;text-transform:uppercase;color:var(--eg-mut);margin:8px 0 4px}
.eg-root input,.eg-root textarea{width:100%;background:var(--eg-input);border:1px solid var(--eg-line);color:var(--eg-ink);border-radius:8px;padding:8px 10px;font:inherit}
.eg-root textarea{font:12px/1.4 ui-monospace,Menlo,Consolas,monospace}
.eg-row{display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap}.eg-row>*{flex:1;min-width:110px}
.eg-btn{border:1px solid var(--eg-line);background:var(--eg-btn);color:var(--eg-ink);border-radius:8px;padding:8px 12px;font:600 13px system-ui,sans-serif;cursor:pointer;flex:0 0 auto;min-width:0}
.eg-btn:hover{border-color:var(--eg-accent)}.eg-btn:disabled{opacity:.45;cursor:not-allowed}
.eg-btn.pri{background:var(--eg-accent);border-color:var(--eg-accent);color:#1b1305}
.eg-mode{display:flex;gap:6px;margin-top:10px}.eg-mode button{flex:1}
.eg-mode button.on{background:var(--eg-accent);border-color:var(--eg-accent);color:#1b1305}
.eg-big{font-size:26px;font-weight:800}.eg-mut{color:var(--eg-mut)}.eg-tiny{font-size:12px}
.eg-mono{font:12px/1.4 ui-monospace,Menlo,Consolas,monospace;word-break:break-all}
.eg-good{color:var(--eg-good)}.eg-bad{color:var(--eg-bad)}
.eg-root table{width:100%;border-collapse:collapse;font-size:12.5px}.eg-root td,.eg-root th{padding:5px 4px;border-bottom:1px solid var(--eg-line);text-align:left}
.eg-root th{color:var(--eg-mut);font-weight:600;font-size:11px;text-transform:uppercase}
.eg-toasts{position:fixed;right:14px;bottom:14px;display:flex;flex-direction:column;gap:8px;z-index:70;max-width:360px}
.eg-toast{background:var(--eg-panel);border:1px solid var(--eg-line);border-left:4px solid var(--eg-accent);border-radius:10px;padding:9px 12px;font-size:13.5px;box-shadow:0 8px 30px rgba(0,0,0,.45)}
.eg-toast.bad{border-left-color:var(--eg-bad)}.eg-toast.ok{border-left-color:var(--eg-good)}
.eg-hidden{display:none!important}
CSS; }

/* The shared JS core: api(), toast(), and the fairness re-check (same algorithm as EgFair). */
function eg_js_core(): string { return <<<'JS'
const EG = {
  async api(action, body, extra) {
    const h = { 'Content-Type': 'application/json' }; if (extra) Object.assign(h, extra);
    const r = await fetch('?eg=' + action, { method: 'POST', headers: h, body: JSON.stringify(body || {}), credentials: 'same-origin' });
    const j = await r.json().catch(() => ({ ok: false, err: 'bad server reply' }));
    if (!j.ok) throw new Error(j.err || 'request failed');
    return j;
  },
  toast(msg, kind) {
    let box = document.querySelector('.eg-toasts'); if (!box) { box = document.createElement('div'); box.className = 'eg-toasts eg-root'; document.body.appendChild(box); }
    const t = document.createElement('div'); t.className = 'eg-toast ' + (kind || ''); t.textContent = msg; box.appendChild(t); setTimeout(() => t.remove(), 6500);
  },
  esc: s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c])),
  short(s, n) { s = String(s || ''); return s.length > n * 2 + 1 ? s.slice(0, n) + '…' + s.slice(-n) : s; },
  /* Recompute the draws of one round from the revealed server seed (WebCrypto HMAC-SHA256). */
  async redraw(serverSeed, clientSeed, nonce, ns) {
    const te = new TextEncoder();
    const key = await crypto.subtle.importKey('raw', te.encode(serverSeed), { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']);
    let buf = [], block = 0; const out = [];
    for (const n of ns) {
      const lim = Math.floor(4294967296 / n) * n; let v;
      do {
        if (buf.length < 4) { buf = buf.concat([...new Uint8Array(await crypto.subtle.sign('HMAC', key, te.encode(clientSeed + ':' + nonce + ':' + block)))]); block++; }
        v = buf[0] * 16777216 + (buf[1] << 16) + (buf[2] << 8) + buf[3]; buf = buf.slice(4);
      } while (v >= lim);
      out.push(v % n);
    }
    return out;
  },
  async sha256hex(s) { return [...new Uint8Array(await crypto.subtle.digest('SHA-256', new TextEncoder().encode(s)))].map(x => x.toString(16).padStart(2, '0')).join(''); },
};
JS; }

/* The player's wallet drawer: mode switch, balance, deposit, cash out, recovery key, provably fair.
   Put eg_panel() just before </body>. With $floating = false there is no corner button: the game
   opens the drawer itself with EGPanel.open() (e.g. from a button in its own header).
   A game can listen for the 'eg-changed' event (balance/mode changed) - by default the page
   reloads when the drawer closes after a change. */
function eg_panel(string $openLabel = 'EVOTE WALLET', bool $floating = true, bool $playerSeeds = true): string {
    $css = eg_css(); $core = eg_js_core(); $label = htmlspecialchars($openLabel, ENT_QUOTES);
    $fabCls = $floating ? 'eg-fab' : 'eg-fab eg-hidden';
    $seedCls = $playerSeeds ? 'eg-card' : 'eg-card eg-hidden';     // games with their own fairness (lotto draws) hide these
    $idleNote = EG_RETURN_IDLE_DAYS > 0 ? ' If you lose it: after ' . EG_RETURN_IDLE_DAYS . ' days without a visit, your EVOTE balance (whole coins) is sent back to the address you deposited from.' : '';
    $practice = EG_PRACTICE ? 'true' : 'false';
    return <<<HTML
<style>{$css}</style>
<div class="eg-root" id="egRoot">
<button class="{$fabCls}" id="egFab" type="button">◈ <b>{$label}</b></button>
<div class="eg-shade eg-hidden" id="egShade"></div>
<aside class="eg-drawer eg-hidden" id="egDrawer" aria-label="EVOTE wallet">
  <button class="eg-x" id="egClose" type="button" aria-label="Close">×</button>
  <h2>EVOTE WALLET</h2>
  <div class="eg-tiny eg-mut" id="egSub"></div>
  <div class="eg-mode" id="egModeBox"><button class="eg-btn" data-mode="real" type="button">Real EVOTE</button><button class="eg-btn" data-mode="practice" type="button">Practice chips</button></div>
  <div class="eg-card"><h3>Balance</h3>
    <div class="eg-big"><span id="egBal">0</span> <span class="eg-mut" style="font-size:14px">weight</span></div>
    <div class="eg-tiny eg-mut"><span id="egChips">0</span> chips · 1 chip = <span id="egChipW">0.1</span> weight · min bet <span id="egMin">-</span> · max win per round <span id="egMax">-</span></div>
    <div class="eg-tiny" id="egPrac" style="margin-top:6px"></div>
  </div>
  <div class="eg-card"><h3>Deposit EVOTE</h3>
    <div class="eg-tiny eg-mut">In the EVOTE wallet make an <b>offline voucher</b> (or "Sign offline" in Send) to this site's address, then paste it here or choose the file.</div>
    <label>Site address</label><div class="eg-row"><div class="eg-mono" id="egSite" style="flex:3">-</div><button class="eg-btn" id="egCopySite" type="button">copy</button></div>
    <textarea id="egDep" rows="3" placeholder='{"format":"evote-voucher", ...}  or  SIGNED_TRANSFER|1|...' style="margin-top:8px"></textarea>
    <div class="eg-row" style="margin-top:8px"><input type="file" id="egDepFile" accept=".json,.txt" style="padding:6px"><button class="eg-btn pri" id="egDepBtn" type="button">Deposit</button></div>
  </div>
  <div class="eg-card"><h3>Cash out</h3>
    <div class="eg-tiny eg-mut">Whole coins from the site's wallet to your EVOTE address (coins can't be split - fractions stay here). Practice chips can't be cashed out.</div>
    <label>Your EVOTE address</label><input id="egCoAddr" class="eg-mono" placeholder="your key id, or an E2... address">
    <div class="eg-row"><div><label>Weight</label><input id="egCoW" inputmode="numeric" placeholder="whole number"></div><button class="eg-btn" id="egCoBtn" type="button">Cash out</button></div>
  </div>
  <div class="eg-card"><h3>Recovery key</h3>
    <div class="eg-tiny eg-mut">No login: your balance belongs to this key (kept in a cookie on this browser). Save it to restore your balance on another device or after clearing cookies. Anyone with the key can spend the balance.{$idleNote}</div>
    <div class="eg-row" style="margin-top:6px"><input id="egKey" class="eg-mono" readonly type="password"><button class="eg-btn" id="egShowKey" type="button">show</button><button class="eg-btn" id="egCopyKey" type="button">copy</button></div>
    <div class="eg-row" style="margin-top:6px"><input id="egUseKey" class="eg-mono" placeholder="paste a saved recovery key"><button class="eg-btn" id="egUseBtn" type="button">restore</button></div>
  </div>
  <div class="{$seedCls}"><h3>Provably fair</h3>
    <div class="eg-tiny eg-mut">Each round draws from HMAC-SHA256(server seed, "client seed:nonce:block"). You see the server seed's hash before you play; rotating reveals the old seed so you can re-check every round right here.</div>
    <label>Server seed hash (current)</label><div class="eg-mono" id="egHash">-</div>
    <div class="eg-row"><div><label>Client seed</label><input id="egClient" class="eg-mono"></div><div style="flex:0 0 80px"><label>Nonce</label><input id="egNonce" readonly></div></div>
    <div class="eg-row" style="margin-top:8px"><button class="eg-btn" id="egRotate" type="button">Set seed + rotate</button></div>
    <div id="egOld" class="eg-tiny" style="margin-top:8px"></div>
  </div>
  <div class="{$seedCls}"><h3>Your recent rounds</h3>
    <table><thead><tr><th>#</th><th>Mode</th><th>Stake</th><th>Paid</th><th>Result</th></tr></thead><tbody id="egRounds"></tbody></table>
  </div>
</aside>
</div>
<script>
(() => {
{$core}
window.EG = EG;
const PRACTICE = {$practice};
const \$ = id => document.getElementById(id);
let S = null, changed = false;
const open = () => { \$('egShade').classList.remove('eg-hidden'); \$('egDrawer').classList.remove('eg-hidden'); refresh(); };
const close = () => { \$('egShade').classList.add('eg-hidden'); \$('egDrawer').classList.add('eg-hidden');
  if (changed) { changed = false; const ev = new CustomEvent('eg-changed', { cancelable: true }); if (document.dispatchEvent(ev)) location.reload(); } };
\$('egFab').onclick = open; \$('egClose').onclick = close; \$('egShade').onclick = close;
document.addEventListener('keydown', e => { if (e.key === 'Escape' && !\$('egDrawer').classList.contains('eg-hidden')) close(); });
if (!PRACTICE) \$('egModeBox').classList.add('eg-hidden');
function render(st) {
  S = st; const p = st.player;
  \$('egSub').textContent = st.ready ? (st.paused ? 'Real-EVOTE play is paused by the admin.' : 'Playing as ' + (p.mode === 'practice' ? 'PRACTICE (free chips)' : 'REAL EVOTE'))
    : 'Real-EVOTE play is not set up yet on this site' + (PRACTICE ? ' - practice chips work.' : '.');
  document.querySelectorAll('#egModeBox [data-mode]').forEach(b => b.classList.toggle('on', b.dataset.mode === p.mode));
  \$('egBal').textContent = p.balance; \$('egChips').textContent = p.chips.toLocaleString(); \$('egChipW').textContent = st.chip;
  \$('egMin').textContent = st.min_bet; \$('egMax').textContent = st.bank_ok ? st.max_profit : '-';
  \$('egPrac').innerHTML = PRACTICE ? 'Practice chips: <b>' + p.practice_chips.toLocaleString() + '</b> (play money, not cashable)' : '';
  \$('egSite').textContent = st.site || 'not set up yet';
  \$('egKey').value = p.play_key; if (p.addr && !\$('egCoAddr').value) \$('egCoAddr').value = p.addr;
  \$('egHash').textContent = p.seed_hash; \$('egNonce').value = p.nonce;
  if (document.activeElement !== \$('egClient')) \$('egClient').value = p.client_seed;
  \$('egRounds').innerHTML = p.rounds.map(r => '<tr><td>' + r.nonce + '</td><td>' + (r.mode === 'real' ? 'real' : '<span class="eg-mut">practice</span>') + '</td><td>' + r.stake + '</td><td class="' + (r.payout > r.stake ? 'eg-good' : r.payout < r.stake ? 'eg-bad' : '') + '">' + r.payout + '</td><td>' + EG.esc(r.result) + '</td></tr>').join('') || '<tr><td colspan="5" class="eg-mut">No rounds yet.</td></tr>';
  \$('egOld').innerHTML = p.old_seeds.length ? '<b>Revealed seeds</b>' + p.old_seeds.map((s, i) => '<div class="eg-mono" style="margin-top:6px">server ' + EG.esc(s.server_seed) + '<br><span class="eg-mut">client ' + EG.esc(s.client_seed) + ' · nonces 0-' + (s.last_nonce - 1) + '</span> <button class="eg-btn" data-ver="' + i + '" type="button" style="padding:3px 8px">verify</button> <span id="egV' + i + '"></span></div>').join('') : '';
  document.querySelectorAll('[data-ver]').forEach(b => b.onclick = () => verify(p, p.old_seeds[+b.dataset.ver], 'egV' + b.dataset.ver));
}
async function verify(p, s, out) {
  const hashOk = await EG.sha256hex(s.server_seed) === s.seed_hash; let ok = 0, bad = 0;
  for (const r of p.rounds.filter(x => x.seed_hash === s.seed_hash)) {
    const want = r.draws.map(d => d[1]); const got = await EG.redraw(s.server_seed, r.client_seed, r.nonce, r.draws.map(d => d[0]));
    if (JSON.stringify(want) === JSON.stringify(got)) ok++; else bad++;
  }
  \$(out).innerHTML = hashOk && !bad ? '<span class="eg-good">✓ seed matches its hash, ' + ok + ' round(s) re-drawn identically</span>' : '<span class="eg-bad">✗ mismatch (hash ' + (hashOk ? 'ok' : 'WRONG') + ', ' + bad + ' bad round(s))</span>';
}
async function refresh() { try { render(await EG.api('state')); } catch (e) { EG.toast(e.message, 'bad'); } }
document.querySelectorAll('#egModeBox [data-mode]').forEach(b => b.onclick = async () => {
  try { await EG.api('mode', { mode: b.dataset.mode }); changed = true; close(); } catch (e) { EG.toast(e.message, 'bad'); } });
\$('egDepFile').onchange = async () => { const f = \$('egDepFile').files[0]; if (f) \$('egDep').value = await f.text(); };
\$('egDepBtn').onclick = async () => {
  const v = \$('egDep').value.trim(); if (!v) return EG.toast('Paste a voucher or choose the file first.', 'bad');
  \$('egDepBtn').disabled = true;
  try { const r = await EG.api('deposit', { voucher: v });
    if (r.credited > 0) { EG.toast('Deposited ' + r.credited + ' weight.', 'ok'); \$('egDep').value = ''; \$('egDepFile').value = ''; changed = true; }
    else EG.toast('Nothing was credited. ' + (r.notes.join('; ') || "Is the voucher made out to this site's address?"), 'bad');
    await refresh(); } catch (e) { EG.toast(e.message, 'bad'); }
  \$('egDepBtn').disabled = false;
};
\$('egCoBtn').onclick = async () => {
  \$('egCoBtn').disabled = true;
  try { const r = await EG.api('cashout', { to: \$('egCoAddr').value.trim(), weight: parseInt(\$('egCoW').value, 10) });
    EG.toast(r.sent ? 'Sent ' + r.sent + ' weight to your address.' + (r.refunded ? ' ' + r.refunded + ' returned to your balance (' + r.err + ').' : '') : 'Cash-out failed, your balance is unchanged: ' + r.err, r.sent ? 'ok' : 'bad');
    if (r.sent) changed = true; await refresh(); } catch (e) { EG.toast(e.message, 'bad'); }
  \$('egCoBtn').disabled = false;
};
\$('egShowKey').onclick = () => { const k = \$('egKey'); k.type = k.type === 'password' ? 'text' : 'password'; };
\$('egCopyKey').onclick = () => navigator.clipboard.writeText(\$('egKey').value).then(() => EG.toast('Recovery key copied - keep it private.', 'ok'));
\$('egCopySite').onclick = () => S && S.site && navigator.clipboard.writeText(S.site).then(() => EG.toast('Site address copied.', 'ok'));
\$('egUseBtn').onclick = async () => { try { await EG.api('use_key', { key: \$('egUseKey').value }); \$('egUseKey').value = ''; changed = true; EG.toast('Restored.', 'ok'); await refresh(); } catch (e) { EG.toast(e.message, 'bad'); } };
\$('egRotate').onclick = async () => { try { render(Object.assign(S, { player: (await EG.api('seed', { client_seed: \$('egClient').value.trim() })).player })); EG.toast('New server seed - the previous one is revealed below.', 'ok'); } catch (e) { EG.toast(e.message, 'bad'); } };
/* #rawtx= / #voucher= link -> open the drawer with the deposit filled in */
const m = /^#(rawtx|voucher)=(.+)$/s.exec(location.hash || '');
if (m) { try { \$('egDep').value = decodeURIComponent(m[2]); history.replaceState(null, '', location.pathname + location.search); open(); EG.toast('Transaction loaded from the link - press Deposit.', ''); } catch (e) {} }
window.EGPanel = { open, refresh };
})();
</script>
HTML;
}

/* Standalone admin page (?admin). */
function eg_admin_page(): void {
    header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store');
    header("Content-Security-Policy: default-src 'self'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; frame-ancestors 'none'");
    $title = htmlspecialchars(EG_TITLE, ENT_QUOTES); $css = eg_css(); $core = eg_js_core();
    echo <<<HTML
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>{$title} · admin</title><style>{$css}
body{margin:0;background:#070a12}.eg-wrap{max-width:1000px;margin:0 auto;padding:18px 16px 60px}
.eg-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px}@media(max-width:820px){.eg-grid{grid-template-columns:1fr}}
</style></head><body class="eg-root"><div class="eg-wrap">
<h2 style="margin:6px 0 2px">{$title} — admin</h2><div class="eg-tiny eg-mut" id="aSite">site address: -</div>
<div class="eg-card" id="aSetup"><h3>Admin setup</h3><div class="eg-tiny eg-mut">Choose the admin password for this site (at least 10 characters).</div>
  <div class="eg-row" style="margin-top:6px"><input id="aNewPw" type="password" placeholder="new admin password"><button class="eg-btn pri" id="aSetupBtn" type="button">Save</button></div></div>
<div class="eg-card" id="aLogin"><h3>Admin login</h3>
  <div class="eg-row"><input id="aPw" type="password" placeholder="admin password"><button class="eg-btn pri" id="aLoginBtn" type="button">Open</button></div></div>
<div id="aPanel" class="eg-hidden">
  <div class="eg-grid">
    <div class="eg-card"><h3>Bankroll</h3><div id="aBank" class="eg-tiny"></div>
      <label>Load coins into the bankroll</label>
      <div class="eg-tiny eg-mut">Send coins to the site address from any wallet, or paste an "Export coins" file / voucher made out to the site address.</div>
      <textarea id="aImport" rows="3" style="margin-top:6px"></textarea>
      <div class="eg-row" style="margin-top:8px"><input type="file" id="aImportFile" accept=".json,.txt" style="padding:6px"><button class="eg-btn" id="aImportBtn" type="button">Import</button></div>
      <label>Idle balances</label>
      <div class="eg-row"><div class="eg-tiny" id="aIdle" style="flex:3">-</div><button class="eg-btn" id="aIdleBtn" type="button">Return now</button></div>
      <label>Withdraw house profit</label>
      <div class="eg-row"><input id="aWdTo" class="eg-mono" placeholder="address"><input id="aWdW" placeholder="weight" style="flex:0 0 90px"><button class="eg-btn" id="aWdBtn" type="button">Send</button></div>
    </div>
    <div class="eg-card"><h3>Site wallet</h3><div id="aWallet" class="eg-tiny"></div>
      <label>evote-wallet.json of the site</label><input type="file" id="aWalletFile" accept=".json" style="padding:6px">
      <label>Passphrase</label><input type="password" id="aWalletPass">
      <div class="eg-row" style="margin-top:8px"><button class="eg-btn pri" id="aWalletBtn" type="button">Load wallet</button></div>
      <h3 style="margin-top:16px">Settings</h3>
      <div class="eg-row"><div><label>Min bet (weight)</label><input id="aMin"></div><div><label>Max win % of free bank</label><input id="aMaxP"></div></div>
      <label style="display:flex;gap:8px;align-items:center;text-transform:none;letter-spacing:0;font-size:14px;color:var(--eg-ink)"><input type="checkbox" id="aPaused" style="width:auto"> Pause real-EVOTE play</label>
      <button class="eg-btn" id="aSaveBtn" type="button" style="margin-top:6px">Save settings</button>
      <div class="eg-tiny eg-mut" id="aNote" style="margin-top:8px"></div>
    </div>
  </div>
  <div class="eg-card"><h3>Stats (real EVOTE)</h3><div id="aStats" class="eg-tiny"></div></div>
  <div class="eg-grid">
    <div class="eg-card"><h3>Players</h3><table><thead><tr><th>Player</th><th>Balance</th><th>Wagered</th></tr></thead><tbody id="aPlayers"></tbody></table></div>
    <div class="eg-card"><h3>Cash-outs</h3><table><thead><tr><th>#</th><th>Weight</th><th>Status</th></tr></thead><tbody id="aCash"></tbody></table></div>
  </div>
</div>
</div>
<script>
{$core}
const \$ = id => document.getElementById(id); let PW = '';
const adm = (op, body) => EG.api('admin', Object.assign({ op }, body || {}), { 'X-Admin-Pass': PW });
async function load() {
  const a = await adm('state');
  \$('aLogin').classList.add('eg-hidden'); \$('aPanel').classList.remove('eg-hidden');
  \$('aSite').innerHTML = 'site address: <span class="eg-mono">' + EG.esc(a.site || 'not set') + '</span>';
  \$('aWallet').innerHTML = a.wallet_loaded ? 'Loaded: <span class="eg-mono">' + EG.esc(EG.short(a.site, 20)) + '</span>' : '<span class="eg-bad">No wallet loaded yet.</span>';
  \$('aBank').innerHTML = a.bank ? 'Site holds <b>' + a.bank.holdings + '</b> · owed to players <b>' + a.bank.liabilities + '</b> · free <b class="' + (a.bank.short ? 'eg-bad' : 'eg-good') + '">' + a.bank.free + '</b> · max win per round <b>' + a.bank.max_profit + '</b>' + (a.bank.short ? '<br><b class="eg-bad">Warning: the site holds less than it owes players.</b>' : '')
    : '<span class="eg-bad">' + EG.esc(a.bank_err || 'unavailable') + '</span> (EVOTE_URL = <span class="eg-mono">' + EG.esc(a.evote_url) + '</span>)';
  const s = a.settings; \$('aMin').value = s.min_bet; \$('aMaxP').value = s.max_profit_pct; \$('aPaused').checked = s.paused === '1';
  \$('aNote').textContent = '1 chip = ' + a.chip + ' weight · practice chips are ' + (a.practice ? 'ON' : 'OFF') + ' (EG_PRACTICE in index.php)';
  const t = a.stats;
  \$('aIdle').innerHTML = a.idle.days > 0 ? 'Balances idle for ' + a.idle.days + ' days go back to the player\'s deposit address (cron: php index.php return-idle). Waiting now: <b>' + a.idle.waiting + '</b>' : 'Off (EG_RETURN_IDLE_DAYS = 0)';
  \$('aStats').innerHTML = t.rounds + ' real rounds · wagered ' + t.wagered + ' · paid back ' + t.paid + ' · house result <b>' + t.house_result + '</b> · deposits ' + t.deposited + ' · cash-outs ' + t.cashed_out + ' <span class="eg-mut">· ' + t.practice_rounds + ' practice rounds</span>';
  \$('aPlayers').innerHTML = a.players.map(p => '<tr><td class="eg-mono">' + EG.esc(p.id) + '</td><td>' + EG.esc(p.balance) + '</td><td>' + EG.esc(p.wagered) + '</td></tr>').join('') || '<tr><td colspan="3" class="eg-mut">none</td></tr>';
  \$('aCash').innerHTML = a.cashouts.map(c => '<tr><td>' + c.id + '</td><td>' + c.weight + '</td><td>' + EG.esc(c.status) + ' <span class="eg-mut">' + EG.esc(c.detail) + '</span></td></tr>').join('') || '<tr><td colspan="3" class="eg-mut">none</td></tr>';
}
\$('aSetupBtn').onclick = async () => { try { await EG.api('admin_setup', { password: \$('aNewPw').value }); EG.toast('Admin password saved. Log in below.', 'ok'); \$('aSetup').classList.add('eg-hidden'); } catch (e) { EG.toast(e.message, 'bad'); } };
\$('aLoginBtn').onclick = async () => { PW = \$('aPw').value; try { await load(); } catch (e) { EG.toast(e.message, 'bad'); } };
\$('aPw').onkeydown = e => { if (e.key === 'Enter') \$('aLoginBtn').click(); };
\$('aWalletBtn').onclick = async () => { const f = \$('aWalletFile').files[0]; if (!f) return EG.toast('Choose the wallet file.', 'bad');
  \$('aWalletBtn').disabled = true;
  try { await adm('wallet', { wallet: await f.text(), passphrase: \$('aWalletPass').value }); \$('aWalletPass').value = ''; EG.toast('Site wallet loaded.', 'ok'); await load(); } catch (e) { EG.toast(e.message, 'bad'); }
  \$('aWalletBtn').disabled = false; };
\$('aImportFile').onchange = async () => { const f = \$('aImportFile').files[0]; if (f) \$('aImport').value = await f.text(); };
\$('aImportBtn').onclick = async () => { try { const r = await adm('import', { data: \$('aImport').value.trim() }); EG.toast('Imported: ' + r.deposited_now + ' weight landed now, site holds ' + r.site_weight + '.', 'ok'); \$('aImport').value = ''; load(); } catch (e) { EG.toast(e.message, 'bad'); } };
\$('aSaveBtn').onclick = async () => { try { await adm('settings', { min_bet: \$('aMin').value, max_profit_pct: \$('aMaxP').value, paused: \$('aPaused').checked }); EG.toast('Settings saved.', 'ok'); load(); } catch (e) { EG.toast(e.message, 'bad'); } };
\$('aIdleBtn').onclick = async () => { try { const r = await adm('return_idle'); EG.toast('Returned ' + r.weight + ' weight to ' + r.returned + ' player(s).' + (r.notes.length ? ' ' + r.notes.join('; ') : ''), r.notes.length ? '' : 'ok'); load(); } catch (e) { EG.toast(e.message, 'bad'); } };
\$('aWdBtn').onclick = async () => { try { const r = await adm('withdraw', { to: \$('aWdTo').value.trim(), weight: parseInt(\$('aWdW').value, 10) }); EG.toast('Sent ' + r.sent + ' weight.', 'ok'); load(); } catch (e) { EG.toast(e.message, 'bad'); } };
EG.api('state').then(st => { \$('aSetup').classList.toggle('eg-hidden', !!st.installed); if (st.site) \$('aSite').innerHTML = 'site address: <span class="eg-mono">' + EG.esc(st.site) + '</span>'; }).catch(e => EG.toast(e.message, 'bad'));
</script></body></html>
HTML;
    exit;
}

/* ---------------------------------------------------------------- routing */

/* Call once, AFTER the game has registered its hooks (eg_add_liability etc.): answers the wallet
   API (?eg=...) and the admin page (?admin), otherwise returns so the game can render. It is not
   run automatically on include, so no request is ever answered before the game's liabilities
   are known (an open lotto pot must never look like free bankroll). */
function eg_route(): void {
    $GLOBALS['__eg_routed'] = true;
    if (PHP_SAPI === 'cli' && ($GLOBALS['argv'][1] ?? '') === 'return-idle') {      // cron: php index.php return-idle
        try { $r = eg_return_idle(200); echo "returned {$r['weight']} weight to {$r['returned']} player(s)\n"; foreach ($r['notes'] as $n) echo "  $n\n"; }
        catch (Throwable $e) { echo 'error: ' . $e->getMessage() . "\n"; }
        exit;
    }
    if (isset($_GET['eg'])) eg_api((string)$_GET['eg']);
    if (isset($_GET['admin'])) eg_admin_page();
}
/* Safety net: a game page that forgot eg_route() must not render on an ?eg= / ?admin request. */
register_shutdown_function(function () {
    if (empty($GLOBALS['__eg_routed']) && (isset($_GET['eg']) || isset($_GET['admin'])) && PHP_SAPI !== 'cli')
        error_log('evote-games: the game never called eg_route()');
});
