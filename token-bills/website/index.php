<?php
declare(strict_types=1);
/**
 * EVOTE v2 — single-file decentralized coin + ballot console.
 *
 *   Server role : public bulletin board (validating replica) + admin issuer mint.
 *   Client role : the wallet lives in the browser (Ed25519, load/save wallet file),
 *                 the ledger is replayed + verified locally, coins are listed/exported.
 *
 *   Deploy: upload this one file, open it, complete the install screen. Done.
 *   CLI   : php evote.php id | export | reset-admin   (optional)
 *   Wire  : TYPE|1|pub|ts|nonce|fields...|sigB64  (identical to EVOTE newer3 / v1)
 *
 * Requires PHP >= 8.0 with sodium + pdo_sqlite (both stock). No composer, no CDN.
 */

const DATA_DIR    = __DIR__ . '/evote-data';   // best: point this OUTSIDE the web root, e.g. '/var/lib/evote'
const DB_FILE     = DATA_DIR . '/evote.sqlite';
const INSTALL_KEY = '';                       // optional: gate the first-run installer
const TURN_SECRET = '';                       // coturn static-auth-secret ('' = STUN only)
const TURN_URLS   = [];                       // ['turn:turn.example.org:3478?transport=udp']
const STUN_URLS   = ['stun:stun.l.google.com:19302', 'stun:global.stun.twilio.com:3478'];
const MAX_PUSH    = 250;
const MAX_LINE_BYTES = 8192;                  // v1 lines ~0.5 KB, v2 (post-quantum) lines ~5.4 KB
const FAUCET_COINS = 3;
const FAUCET_ON_INSTALL = false;              // faucet starts OFF; the admin can switch it on
const FAUCET_PER_IP_DAY = 1;                  // claims allowed per IP address per 24h
const FAUCET_DAY_CAP    = 200;                // claims allowed in total per 24h
const MAX_COIN_WEIGHT   = 1000000;            // largest weight a single coin may carry (issue check + admin mint)
const MAX_MINT          = 5000;               // most coins one admin mint may create (pushed in chunks of MAX_PUSH)
/* User tokens: anyone can create a token (symbol, name, fixed supply cap) on this same ledger and mint
   it up to its cap. Creation fee (admin can change these in the admin panel):
     'pct'  = ASSET_FEE_PCT % of the supply goes to the treasury automatically (one coin, made by the
              SIGNED_ASSET line itself - every replica creates the same coin)
     'flat' = the creator first pays ASSET_FLAT_FEE EVOTE to the treasury address; the token line names
              those transfer lines (each can pay for one token only)
   Token coins never count as EVOTE: they can't vote, and balance/redeem keep them apart from weight. */
const ASSET_MAX_CAP     = 1000000000;         // largest supply a token may have
const ASSET_FEE_PCT     = 6;                  // default % of the supply for the treasury
const ASSET_FLAT_FEE    = 10;                 // default flat fee in EVOTE weight
const ASSET_MAX_FEE_REFS = 20;                // fee transfer lines one token line may name
const LEDGERS_DIR       = DATA_DIR . '/ledgers';   // one SQLite file per user token = that token's own ledger
const DELIST_DAYS       = 7;                  // default: a delisted token's ledger is removed this many days later (admin setting)
const ADMIN_MAX_FAILS = 5;                    // wrong admin passwords per IP ...
const ADMIN_LOCK_SEC  = 900;                  // ... before that IP is locked out for 15 minutes
const MAX_EXPIRY_SEC    = 30 * 86400;         // a transfer/voucher can live at most 30 days
const CHECKPOINT_EVERY  = 1000;               // a signed state snapshot every N ledger lines (browsers start from it)
const CHECKPOINTS_KEEP  = 3;                  // older snapshots are deleted; the full ledger always stays in `lines`
/* FOLLOWER MODE (see FOLLOW-MODE.txt): this site keeps its own checked copy of a main EVOTE site's ledger.
   Put the main site's address here, e.g. 'https://evote.example.org/index.php'. '' = this is a main site
   (the follow address can also be given on the install screen instead). */
const FOLLOW_URL    = '';
const FOLLOW_EVERY  = 15;                     // seconds between pulls from the main site (visitors trigger them; cron: php index.php follow)
const FOLLOW_BUDGET = 4;                      // seconds one visitor-triggered pull may take (a cron run gets 50)


/* ---------------------------------------------------------------- storage */

/* ---- ledgers: '' = the main EVOTE ledger (evote.sqlite), <token id> = that token's own ledger (ledgers/<id>.sqlite).
   db() is the ledger being worked on (in_ledger() switches it), db_main() is always the EVOTE one. */
function cur_ledger(): string { return (string)($GLOBALS['EV_L'] ?? ''); }
function in_ledger(string $L, callable $fn) {
    $prev = cur_ledger(); $GLOBALS['EV_L'] = $L;
    try { return $fn(); } finally { $GLOBALS['EV_L'] = $prev; }
}
function db(): PDO { $L = cur_ledger(); return $L === '' ? db_main() : db_ledger($L); }
const LEDGER_SCHEMA = <<<'SQL'
CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, v TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS lines (
  id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT UNIQUE NOT NULL, type TEXT NOT NULL,
  pub TEXT NOT NULL, ts INTEGER NOT NULL, nonce TEXT NOT NULL, token_hash TEXT,
  line TEXT NOT NULL, recv INTEGER NOT NULL, asset TEXT);
CREATE TABLE IF NOT EXISTS tokens (
  token_hash TEXT PRIMARY KEY, owner_pub TEXT NOT NULL, amount INTEGER NOT NULL,
  spent INTEGER NOT NULL DEFAULT 0, issuer TEXT NOT NULL, ts INTEGER NOT NULL, updated INTEGER NOT NULL, asset TEXT);
CREATE TABLE IF NOT EXISTS votes (token_hash TEXT PRIMARY KEY, candidate TEXT NOT NULL, voter_pub TEXT NOT NULL, ts INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS nonces (pub TEXT NOT NULL, nonce TEXT NOT NULL, ts INTEGER NOT NULL, PRIMARY KEY(pub,nonce));
CREATE TABLE IF NOT EXISTS conflicts (
  id INTEGER PRIMARY KEY AUTOINCREMENT, token_hash TEXT NOT NULL, kind TEXT NOT NULL,
  a_line TEXT NOT NULL, b_line TEXT NOT NULL, ts INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS checkpoints (
  line_id INTEGER PRIMARY KEY, count INTEGER NOT NULL, head TEXT NOT NULL, state_hash TEXT NOT NULL,
  created INTEGER NOT NULL, sig TEXT NOT NULL, data BLOB NOT NULL);
CREATE TABLE IF NOT EXISTS assets (
  asset_id TEXT PRIMARY KEY, creator TEXT NOT NULL, symbol TEXT NOT NULL, name TEXT NOT NULL, cap INTEGER NOT NULL,
  minted INTEGER NOT NULL DEFAULT 0, fee_mode TEXT NOT NULL, fee_arg TEXT NOT NULL, frozen INTEGER NOT NULL DEFAULT 0,
  ts INTEGER NOT NULL, line_hash TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS ballots (
  ballot_id TEXT PRIMARY KEY, asset TEXT, creator TEXT NOT NULL, question TEXT NOT NULL, options TEXT NOT NULL,
  closes INTEGER NOT NULL DEFAULT 0, closed INTEGER NOT NULL DEFAULT 0, ts INTEGER NOT NULL, line_hash TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS bvotes (
  ballot_id TEXT NOT NULL, token_hash TEXT NOT NULL, candidate TEXT NOT NULL, voter_pub TEXT NOT NULL, amount INTEGER NOT NULL,
  ts INTEGER NOT NULL, line_hash TEXT NOT NULL, PRIMARY KEY(ballot_id, token_hash));
CREATE INDEX IF NOT EXISTS idx_lines_token ON lines(token_hash);
SQL;
function ledger_file(string $aid): string { return LEDGERS_DIR . '/' . $aid . '.sqlite'; }
function db_ledger(string $aid): PDO {
    if (isset($GLOBALS['EV_POOL'][$aid])) return $GLOBALS['EV_POOL'][$aid];
    if (!preg_match('/^[0-9a-f]{64}$/', $aid)) throw new RuntimeException('bad ledger id');
    db_main();
    if (!is_dir(LEDGERS_DIR)) @mkdir(LEDGERS_DIR, 0700, true);
    $pdo = new PDO('sqlite:' . ledger_file($aid));
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA journal_mode=WAL');
    $pdo->exec('PRAGMA busy_timeout=8000');
    $pdo->exec(LEDGER_SCHEMA);
    return $GLOBALS['EV_POOL'][$aid] = $pdo;
}
function db_ledger_close(string $aid): void { unset($GLOBALS['EV_POOL'][$aid]); }
function db_main(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0700, true);
    lock_data_dir();
    $pdo = new PDO('sqlite:' . DB_FILE);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA journal_mode=WAL');
    $pdo->exec('PRAGMA busy_timeout=8000');
    $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, v TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS lines (
  id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT UNIQUE NOT NULL, type TEXT NOT NULL,
  pub TEXT NOT NULL, ts INTEGER NOT NULL, nonce TEXT NOT NULL, token_hash TEXT,
  line TEXT NOT NULL, recv INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS tokens (
  token_hash TEXT PRIMARY KEY, owner_pub TEXT NOT NULL, amount INTEGER NOT NULL,
  spent INTEGER NOT NULL DEFAULT 0, issuer TEXT NOT NULL, ts INTEGER NOT NULL, updated INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS votes (
  token_hash TEXT PRIMARY KEY, candidate TEXT NOT NULL, voter_pub TEXT NOT NULL, ts INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS nonces (pub TEXT NOT NULL, nonce TEXT NOT NULL, ts INTEGER NOT NULL, PRIMARY KEY(pub,nonce));
CREATE TABLE IF NOT EXISTS issuers (pub TEXT PRIMARY KEY, label TEXT, added INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS labels (pub TEXT PRIMARY KEY, label TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS conflicts (
  id INTEGER PRIMARY KEY AUTOINCREMENT, token_hash TEXT NOT NULL, kind TEXT NOT NULL,
  a_line TEXT NOT NULL, b_line TEXT NOT NULL, ts INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS orphans (id INTEGER PRIMARY KEY AUTOINCREMENT, line TEXT UNIQUE NOT NULL, ts INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS claims (pub TEXT PRIMARY KEY, ts INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS claim_ips (ip TEXT NOT NULL, ts INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS admin_fails (ip TEXT NOT NULL, ts INTEGER NOT NULL);
CREATE INDEX IF NOT EXISTS idx_admin_fails ON admin_fails(ip,ts);
CREATE TABLE IF NOT EXISTS checkpoints (
  line_id INTEGER PRIMARY KEY, count INTEGER NOT NULL, head TEXT NOT NULL, state_hash TEXT NOT NULL,
  created INTEGER NOT NULL, sig TEXT NOT NULL, data BLOB NOT NULL);
CREATE INDEX IF NOT EXISTS idx_claim_ips ON claim_ips(ip,ts);
CREATE TABLE IF NOT EXISTS signals (
  id INTEGER PRIMARY KEY AUTOINCREMENT, room TEXT NOT NULL, sender TEXT NOT NULL,
  target TEXT NOT NULL DEFAULT '', kind TEXT NOT NULL, payload TEXT NOT NULL, ts INTEGER NOT NULL);
CREATE INDEX IF NOT EXISTS idx_sig ON signals(room,id);
CREATE INDEX IF NOT EXISTS idx_lines_token ON lines(token_hash);
CREATE TABLE IF NOT EXISTS assets (
  asset_id TEXT PRIMARY KEY, creator TEXT NOT NULL, symbol TEXT NOT NULL, name TEXT NOT NULL, cap INTEGER NOT NULL,
  minted INTEGER NOT NULL DEFAULT 0, fee_mode TEXT NOT NULL, fee_arg TEXT NOT NULL, frozen INTEGER NOT NULL DEFAULT 0,
  ts INTEGER NOT NULL, line_hash TEXT NOT NULL);
CREATE UNIQUE INDEX IF NOT EXISTS idx_assets_symbol ON assets(symbol);
CREATE TABLE IF NOT EXISTS asset_fee_refs (line_hash TEXT PRIMARY KEY, asset_id TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS ballots (
  ballot_id TEXT PRIMARY KEY, asset TEXT, creator TEXT NOT NULL, question TEXT NOT NULL, options TEXT NOT NULL,
  closes INTEGER NOT NULL DEFAULT 0, closed INTEGER NOT NULL DEFAULT 0, ts INTEGER NOT NULL, line_hash TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS bvotes (
  ballot_id TEXT NOT NULL, token_hash TEXT NOT NULL, candidate TEXT NOT NULL, voter_pub TEXT NOT NULL, amount INTEGER NOT NULL,
  ts INTEGER NOT NULL, line_hash TEXT NOT NULL, PRIMARY KEY(ballot_id, token_hash));
SQL);
    foreach (['tokens', 'lines'] as $t) {                  // older ledgers: add the token column once
        $cols = array_column($pdo->query("PRAGMA table_info($t)")->fetchAll(PDO::FETCH_ASSOC), 'name');
        if (!in_array('asset', $cols, true)) $pdo->exec("ALTER TABLE $t ADD COLUMN asset TEXT");
    }
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_lines_asset ON lines(asset, id)');
    // separate token ledgers: where each token coin / token ballot / holder lives (routing indexes, not ledger state)
    $pdo->exec('CREATE TABLE IF NOT EXISTS coin_home (token_hash TEXT PRIMARY KEY, asset TEXT NOT NULL);
                CREATE INDEX IF NOT EXISTS idx_coin_home_asset ON coin_home(asset);
                CREATE TABLE IF NOT EXISTS ballot_home (ballot_id TEXT PRIMARY KEY, asset TEXT NOT NULL, ts INTEGER NOT NULL);
                CREATE TABLE IF NOT EXISTS holder_home (pub TEXT NOT NULL, asset TEXT NOT NULL, PRIMARY KEY(pub, asset));');
    $cols = array_column($pdo->query('PRAGMA table_info(assets)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('delisted', $cols, true)) $pdo->exec('ALTER TABLE assets ADD COLUMN delisted INTEGER NOT NULL DEFAULT 0');   // time of the delist line (0 = listed)
    if (!in_array('removed', $cols, true)) $pdo->exec('ALTER TABLE assets ADD COLUMN removed INTEGER NOT NULL DEFAULT 0');     // when its ledger was deleted
    return $pdo;
}
/* Deny web access to the data folder (Apache 2.2/2.4 + IIS). nginx ignores these files:
   add  location ~ /evote-data/ { deny all; }  to the server block. */
function lock_data_dir(): void {
    $files = [DATA_DIR . '/.htaccess'  => "Require all denied\nDeny from all\n",
              DATA_DIR . '/web.config' => "<?xml version=\"1.0\"?><configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
              DATA_DIR . '/index.html' => ''];
    foreach ($files as $f => $c) if (!is_file($f)) @file_put_contents($f, $c);
}
/* The issuer seed lives in a PHP file that prints nothing if it is ever requested over HTTP,
   never in the SQLite file. Older installs kept a plain copy in meta.seed_plain_demo: it is
   moved here on first use and deleted from the database. */
const KEY_FILE = DATA_DIR . '/issuer-key.php';
function issuer_seed_get(): ?string {
    if (is_file(KEY_FILE) && preg_match('/SEED=([A-Za-z0-9+\/=]+)/', (string)file_get_contents(KEY_FILE), $m)) {
        $seed = base64_decode($m[1], true);
        if ($seed !== false && strlen($seed) === 32) return $seed;
    }
    $old = meta_get('seed_plain_demo');
    if ($old !== null) {
        $seed = base64_decode($old, true);
        if ($seed !== false && strlen($seed) === 32 && issuer_seed_put($seed)) { db()->exec("DELETE FROM meta WHERE k='seed_plain_demo'"); return $seed; }
    }
    return null;
}
function issuer_seed_put(string $seed): bool {
    $ok = @file_put_contents(KEY_FILE, "<?php http_response_code(404); exit; ?>\nSEED=" . base64_encode($seed) . "\n", LOCK_EX) !== false;
    if ($ok) @chmod(KEY_FILE, 0600);
    return $ok;
}
function meta_get(string $k): ?string {
    $q = db_main()->prepare('SELECT v FROM meta WHERE k=?'); $q->execute([$k]);
    $v = $q->fetchColumn(); $q->closeCursor(); return $v === false ? null : (string)$v;
}
function meta_set(string $k, string $v): void {
    db_main()->prepare('INSERT INTO meta(k,v) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v')->execute([$k, $v]);
}
function lmeta_get(string $k): ?string {           // per-ledger values (chain head), on the ledger being worked on
    $q = db()->prepare('SELECT v FROM meta WHERE k=?'); $q->execute([$k]);
    $v = $q->fetchColumn(); $q->closeCursor(); return $v === false ? null : (string)$v;
}
function lmeta_set(string $k, string $v): void {
    db()->prepare('INSERT INTO meta(k,v) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v')->execute([$k, $v]);
}
function label_set(string $pub, string $label): void {
    if ($label === '') return;
    db_main()->prepare('INSERT INTO labels(pub,label) VALUES(?,?) ON CONFLICT(pub) DO UPDATE SET label=excluded.label')->execute([$pub, $label]);
}
function labels_all(): array {
    $o = []; foreach (db_main()->query('SELECT pub,label FROM labels') as $r) $o[$r['pub']] = $r['label']; return $o;
}
function ballot(): array {
    $b = json_decode(meta_get('ballot') ?: '{}', true) ?: [];
    return ['question' => $b['question'] ?? 'Community Treasury — Season 4 allocation',
            'options'  => $b['options'] ?? ['Developer grants', 'Infrastructure & relays', 'Education & docs', 'Reserve / rainy day'],
            'closed'   => (bool)($b['closed'] ?? false)];
}

/* ---------------------------------------------------------------- crypto helpers */

function pub_id_from_raw(string $raw): string {
    $der = hex2bin('302a300506032b6570032100') . $raw;
    return base64_encode("-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n");
}
function raw_from_pub_id(string $id): ?string {
    $pem = base64_decode($id, true); if ($pem === false) return null;
    $der = base64_decode((string)preg_replace('/-----(BEGIN|END)[^-]*-----|\s+/', '', $pem), true);
    if ($der === false || strlen($der) !== 44) return null;
    if (substr($der, 0, 12) !== hex2bin('302a300506032b6570032100')) return null;
    return substr($der, 12);
}

/* ---------------------------------------------------------------- post-quantum (v2 lines)
   ML-DSA-44 (FIPS 204) in plain PHP + EVOTE v2 hybrid lines. Public domain (CC0) - see PQC-POC.txt. */

/* ML-DSA-44 (FIPS 204) in plain PHP - no extensions needed (64-bit PHP 7.4+/8.x).
 * License: public domain (CC0 1.0 Universal) - written for EVOTE; use, copy and change freely, no conditions.
 * keygen from a 32-byte seed, sign (hedged or deterministic), verify, with the FIPS 204 context string.
 * Checked byte-for-byte against two independent implementations (noble-post-quantum, dilithium-py).
 * Not constant-time (PHP can't promise that): fine for verifying public data on a server; for signing
 * with long-lived secret keys keep it on a machine you control. */

final class Shake {
    private static $RC = null;
    private const ROT = [0, 1, 62, 28, 27, 36, 44, 6, 55, 20, 3, 10, 43, 25, 39, 41, 45, 15, 21, 8, 18, 2, 61, 56, 14];
    private $s, $rate, $buf = '', $out = '';

    public function __construct(int $bits, string $data) {   // SHAKE128 / SHAKE256: absorb everything up front
        if (self::$RC === null) self::init();
        $this->rate = $bits === 128 ? 168 : 136;
        $this->s = array_fill(0, 25, 0);
        $data .= "\x1f";
        $pad = ($this->rate - (strlen($data) % $this->rate)) % $this->rate;   // 0 when 0x1f filled the block: 0x80 then shares that byte
        $data .= str_repeat("\0", $pad);
        $data[strlen($data) - 1] = chr(ord($data[strlen($data) - 1]) | 0x80);
        for ($o = 0, $n = strlen($data); $o < $n; $o += $this->rate) {
            $w = unpack('P*', substr($data, $o, $this->rate));
            $i = 0; foreach ($w as $lane) $this->s[$i++] ^= $lane;
            $this->permute();
        }
        $this->out = pack('P*', ...array_slice($this->s, 0, $this->rate >> 3));
    }
    public function read(int $n): string {
        while (strlen($this->out) < $n) { $this->buf .= $this->out; $n -= strlen($this->out); $this->permute(); $this->out = pack('P*', ...array_slice($this->s, 0, $this->rate >> 3)); }
        $r = $this->buf . substr($this->out, 0, $n); $this->out = substr($this->out, $n); $this->buf = '';
        return $r;
    }
    public static function hash(int $bits, string $data, int $len): string { return (new Shake($bits, $data))->read($len); }

    private static function init(): void {
        $rc = [[0, 1], [0, 0x8082], [0x80000000, 0x808a], [0x80000000, 0x80008000], [0, 0x808b], [0, 0x80000001], [0x80000000, 0x80008081], [0x80000000, 0x8009],
               [0, 0x8a], [0, 0x88], [0, 0x80008009], [0, 0x8000000a], [0, 0x8000808b], [0x80000000, 0x8b], [0x80000000, 0x8089], [0x80000000, 0x8003],
               [0x80000000, 0x8002], [0x80000000, 0x80], [0, 0x800a], [0x80000000, 0x8000000a], [0x80000000, 0x80008081], [0x80000000, 0x8080], [0, 0x80000001], [0x80000000, 0x80008008]];
        self::$RC = array_map(fn($p) => ($p[0] << 32) | $p[1], $rc);
    }
    private function permute(): void {
        $a = $this->s; $R = self::ROT;
        for ($round = 0; $round < 24; $round++) {
            $c = [$a[0] ^ $a[5] ^ $a[10] ^ $a[15] ^ $a[20], $a[1] ^ $a[6] ^ $a[11] ^ $a[16] ^ $a[21], $a[2] ^ $a[7] ^ $a[12] ^ $a[17] ^ $a[22],
                  $a[3] ^ $a[8] ^ $a[13] ^ $a[18] ^ $a[23], $a[4] ^ $a[9] ^ $a[14] ^ $a[19] ^ $a[24]];
            for ($x = 0; $x < 5; $x++) {
                $v = $c[($x + 1) % 5];
                $d = $c[($x + 4) % 5] ^ (($v << 1) | (($v >> 63) & 1));
                for ($y = 0; $y < 25; $y += 5) $a[$y + $x] ^= $d;
            }
            $b = [];
            for ($i = 0; $i < 25; $i++) {          // rho + pi
                $x = $i % 5; $y = intdiv($i, 5); $r = $R[$i]; $v = $a[$i];
                $b[$y + 5 * ((2 * $x + 3 * $y) % 5)] = $r === 0 ? $v : (($v << $r) | (($v >> (64 - $r)) & ((1 << $r) - 1)));
            }
            for ($y = 0; $y < 25; $y += 5) {        // chi
                $b0 = $b[$y]; $b1 = $b[$y + 1]; $b2 = $b[$y + 2]; $b3 = $b[$y + 3]; $b4 = $b[$y + 4];
                $a[$y] = $b0 ^ (~$b1 & $b2); $a[$y + 1] = $b1 ^ (~$b2 & $b3); $a[$y + 2] = $b2 ^ (~$b3 & $b4);
                $a[$y + 3] = $b3 ^ (~$b4 & $b0); $a[$y + 4] = $b4 ^ (~$b0 & $b1);
            }
            $a[0] ^= self::$RC[$round];             // iota
        }
        $this->s = $a;
    }
}

final class MLDSA44 {
    const Q = 8380417, N = 256, K = 4, L = 4, ETA = 2, TAU = 39, BETA = 78, GAMMA1 = 131072, GAMMA2 = 95232, OMEGA = 80, D = 13, CTILDE = 32;
    const PK_BYTES = 1312, SK_BYTES = 2560, SIG_BYTES = 2420;
    private static $zetas = null;
    private const NINV = 8347681;                    // 256^-1 mod q

    private static function zetas(): array {
        if (self::$zetas !== null) return self::$zetas;
        $z = []; $q = self::Q;
        for ($i = 0; $i < 256; $i++) {
            $br = 0; for ($b = 0; $b < 8; $b++) if ($i & (1 << $b)) $br |= 1 << (7 - $b);
            $r = 1; $base = 1753; $e = $br;
            while ($e > 0) { if ($e & 1) $r = ($r * $base) % $q; $base = ($base * $base) % $q; $e >>= 1; }
            $z[$i] = $r;
        }
        return self::$zetas = $z;
    }
    private static function ntt(array $f): array {
        $z = self::zetas(); $q = self::Q; $k = 0;
        for ($len = 128; $len >= 1; $len >>= 1)
            for ($start = 0; $start < 256; $start += 2 * $len) {
                $zeta = $z[++$k];
                for ($j = $start; $j < $start + $len; $j++) {
                    $t = ($zeta * $f[$j + $len]) % $q;
                    $f[$j + $len] = ($f[$j] - $t + $q) % $q;
                    $f[$j] = ($f[$j] + $t) % $q;
                }
            }
        return $f;
    }
    private static function intt(array $f): array {
        $z = self::zetas(); $q = self::Q; $k = 256;
        for ($len = 1; $len < 256; $len <<= 1)
            for ($start = 0; $start < 256; $start += 2 * $len) {
                $zeta = $q - $z[--$k];
                for ($j = $start; $j < $start + $len; $j++) {
                    $t = $f[$j];
                    $f[$j] = ($t + $f[$j + $len]) % $q;
                    $f[$j + $len] = ($zeta * (($t - $f[$j + $len] + $q) % $q)) % $q;
                }
            }
        for ($j = 0; $j < 256; $j++) $f[$j] = ($f[$j] * self::NINV) % $q;
        return $f;
    }
    private static function pmul(array $a, array $b): array { $q = self::Q; $r = []; for ($i = 0; $i < 256; $i++) $r[$i] = ($a[$i] * $b[$i]) % $q; return $r; }
    private static function padd(array $a, array $b): array { $q = self::Q; $r = []; for ($i = 0; $i < 256; $i++) $r[$i] = ($a[$i] + $b[$i]) % $q; return $r; }
    private static function psub(array $a, array $b): array { $q = self::Q; $r = []; for ($i = 0; $i < 256; $i++) $r[$i] = ($a[$i] - $b[$i] + $q) % $q; return $r; }
    private static function modq(int $x): int { $x %= self::Q; return $x < 0 ? $x + self::Q : $x; }
    private static function centered(int $x): int { $x = self::modq($x); return $x > (self::Q >> 1) ? $x - self::Q : $x; }

    // ------------------------------------------------------------- sampling (FIPS 204 Algorithms 29-34)
    private static function expandA(string $rho): array {
        $A = [];
        for ($i = 0; $i < self::K; $i++) for ($j = 0; $j < self::L; $j++) {
            $x = new Shake(128, $rho . chr($j) . chr($i)); $c = [];
            while (count($c) < 256) {
                $buf = $x->read(504);
                for ($o = 0; $o + 3 <= 504 && count($c) < 256; $o += 3) {
                    $v = (ord($buf[$o]) | (ord($buf[$o + 1]) << 8) | (ord($buf[$o + 2]) << 16)) & 0x7FFFFF;
                    if ($v < self::Q) $c[] = $v;
                }
            }
            $A[$i][$j] = $c;
        }
        return $A;
    }
    private static function boundedPoly(string $rhoP, int $nonce): array {   // eta = 2
        $x = new Shake(256, $rhoP . pack('v', $nonce)); $c = [];
        while (count($c) < 256) {
            $buf = $x->read(136);
            for ($o = 0; $o < 136 && count($c) < 256; $o++) {
                $b = ord($buf[$o]);
                foreach ([$b & 15, $b >> 4] as $h) if ($h < 15 && count($c) < 256) $c[] = self::modq(2 - ($h % 5));
            }
        }
        return $c;
    }
    private static function maskPoly(string $rhoPP, int $nonce): array {   // gamma1 = 2^17, 18 bits each
        $bytes = Shake::hash(256, $rhoPP . pack('v', $nonce), 576);
        return array_map(fn($v) => self::modq(self::GAMMA1 - $v), self::unpackBits($bytes, 18));
    }
    private static function sampleInBall(string $ctilde): array {
        $x = new Shake(256, $ctilde);
        $s = $x->read(8); $signs = []; for ($i = 0; $i < 64; $i++) $signs[$i] = (ord($s[$i >> 3]) >> ($i & 7)) & 1;
        $c = array_fill(0, 256, 0); $si = 0;
        for ($i = 256 - self::TAU; $i < 256; $i++) {
            do { $j = ord($x->read(1)); } while ($j > $i);
            $c[$i] = $c[$j];
            $c[$j] = $signs[$si++] ? self::Q - 1 : 1;
        }
        return $c;
    }

    // ------------------------------------------------------------- bit packing
    private static function packBits(array $vals, int $bits): string {
        $out = ''; $acc = 0; $n = 0;
        foreach ($vals as $v) { $acc |= $v << $n; $n += $bits; while ($n >= 8) { $out .= chr($acc & 0xFF); $acc >>= 8; $n -= 8; } }
        if ($n > 0) $out .= chr($acc & 0xFF);
        return $out;
    }
    private static function unpackBits(string $b, int $bits): array {
        $out = []; $acc = 0; $n = 0; $mask = (1 << $bits) - 1; $len = strlen($b);
        for ($i = 0; $i < $len && count($out) < 256; $i++) { $acc |= ord($b[$i]) << $n; $n += 8; while ($n >= $bits && count($out) < 256) { $out[] = $acc & $mask; $acc >>= $bits; $n -= $bits; } }
        return $out;
    }

    // ------------------------------------------------------------- rounding (Algorithms 35-40)
    private static function power2Round(int $r): array { $r = self::modq($r); $r0 = $r & 8191; if ($r0 > 4096) $r0 -= 8192; return [($r - $r0) >> 13, $r0]; }
    private static function decompose(int $r): array {
        $r = self::modq($r); $a = 2 * self::GAMMA2;
        $r0 = $r % $a; if ($r0 > ($a >> 1)) $r0 -= $a;
        if ($r - $r0 === self::Q - 1) return [0, $r0 - 1];
        return [intdiv($r - $r0, $a), $r0];
    }
    private static function useHint(int $h, int $r): int {
        [$r1, $r0] = self::decompose($r); $m = intdiv(self::Q - 1, 2 * self::GAMMA2);
        if (!$h) return $r1;
        return $r0 > 0 ? ($r1 + 1) % $m : ($r1 - 1 + $m) % $m;
    }
    private static function infNormAtLeast(array $p, int $bound): bool { foreach ($p as $c) if (abs(self::centered($c)) >= $bound) return true; return false; }

    // ------------------------------------------------------------- key generation (Algorithm 6)
    public static function keygen(string $seed): array {
        if (strlen($seed) !== 32) throw new InvalidArgumentException('seed must be 32 bytes');
        $h = Shake::hash(256, $seed . chr(self::K) . chr(self::L), 128);
        $rho = substr($h, 0, 32); $rhoP = substr($h, 32, 64); $Kk = substr($h, 96, 32);
        $A = self::expandA($rho);
        $s1 = []; $s2 = [];
        for ($i = 0; $i < self::L; $i++) $s1[$i] = self::boundedPoly($rhoP, $i);
        for ($i = 0; $i < self::K; $i++) $s2[$i] = self::boundedPoly($rhoP, self::L + $i);
        $s1h = array_map([self::class, 'ntt'], $s1);
        $t1 = []; $t0 = [];
        for ($i = 0; $i < self::K; $i++) {
            $acc = array_fill(0, 256, 0);
            for ($j = 0; $j < self::L; $j++) $acc = self::padd($acc, self::pmul($A[$i][$j], $s1h[$j]));
            $t = self::padd(self::intt($acc), $s2[$i]);
            foreach ($t as $n => $c) { [$hi, $lo] = self::power2Round($c); $t1[$i][$n] = $hi; $t0[$i][$n] = $lo; }
        }
        $pk = $rho; foreach ($t1 as $p) $pk .= self::packBits($p, 10);
        $tr = Shake::hash(256, $pk, 64);
        $sk = $rho . $Kk . $tr;
        foreach ($s1 as $p) $sk .= self::packBits(array_map(fn($c) => self::ETA - self::centered($c), $p), 3);
        foreach ($s2 as $p) $sk .= self::packBits(array_map(fn($c) => self::ETA - self::centered($c), $p), 3);
        foreach ($t0 as $p) $sk .= self::packBits(array_map(fn($c) => 4096 - $c, $p), 13);
        return [$pk, $sk];
    }

    // ------------------------------------------------------------- signing (Algorithms 2 + 7)
    public static function sign(string $sk, string $msg, string $ctx = '', bool $deterministic = false): string {
        if (strlen($sk) !== self::SK_BYTES || strlen($ctx) > 255) throw new InvalidArgumentException('bad secret key or context');
        $rho = substr($sk, 0, 32); $Kk = substr($sk, 32, 32); $tr = substr($sk, 64, 64); $o = 128;
        $s1 = []; $s2 = []; $t0 = [];
        for ($i = 0; $i < self::L; $i++, $o += 96) $s1[$i] = array_map(fn($v) => self::modq(self::ETA - $v), self::unpackBits(substr($sk, $o, 96), 3));
        for ($i = 0; $i < self::K; $i++, $o += 96) $s2[$i] = array_map(fn($v) => self::modq(self::ETA - $v), self::unpackBits(substr($sk, $o, 96), 3));
        for ($i = 0; $i < self::K; $i++, $o += 416) $t0[$i] = array_map(fn($v) => self::modq(4096 - $v), self::unpackBits(substr($sk, $o, 416), 13));
        $s1h = array_map([self::class, 'ntt'], $s1); $s2h = array_map([self::class, 'ntt'], $s2); $t0h = array_map([self::class, 'ntt'], $t0);
        $A = self::expandA($rho);
        $mu = Shake::hash(256, $tr . "\0" . chr(strlen($ctx)) . $ctx . $msg, 64);
        $rnd = $deterministic ? str_repeat("\0", 32) : random_bytes(32);
        $rhoPP = Shake::hash(256, $Kk . $rnd . $mu, 64);
        for ($kappa = 0; ; $kappa += self::L) {
            $y = []; $yh = [];
            for ($j = 0; $j < self::L; $j++) { $y[$j] = self::maskPoly($rhoPP, $kappa + $j); $yh[$j] = self::ntt($y[$j]); }
            $w = []; $w1 = '';
            for ($i = 0; $i < self::K; $i++) {
                $acc = array_fill(0, 256, 0);
                for ($j = 0; $j < self::L; $j++) $acc = self::padd($acc, self::pmul($A[$i][$j], $yh[$j]));
                $w[$i] = self::intt($acc);
                $w1 .= self::packBits(array_map(fn($c) => self::decompose($c)[0], $w[$i]), 6);
            }
            $ctilde = Shake::hash(256, $mu . $w1, self::CTILDE);
            $ch = self::ntt(self::sampleInBall($ctilde));
            $z = []; $bad = false;
            for ($j = 0; $j < self::L && !$bad; $j++) { $z[$j] = self::padd($y[$j], self::intt(self::pmul($ch, $s1h[$j]))); $bad = self::infNormAtLeast($z[$j], self::GAMMA1 - self::BETA); }
            if ($bad) continue;
            $hints = []; $count = 0;
            for ($i = 0; $i < self::K && !$bad; $i++) {
                $cs2 = self::intt(self::pmul($ch, $s2h[$i]));
                $wcs2 = self::psub($w[$i], $cs2);
                foreach ($wcs2 as $c) if (abs(self::decompose($c)[1]) >= self::GAMMA2 - self::BETA) { $bad = true; break; }
                if ($bad) break;
                $ct0 = self::intt(self::pmul($ch, $t0h[$i]));
                if (self::infNormAtLeast($ct0, self::GAMMA2)) { $bad = true; break; }
                $hints[$i] = [];
                for ($n = 0; $n < 256; $n++) {      // MakeHint(-ct0, w - cs2 + ct0)
                    $r = self::modq($wcs2[$n] + $ct0[$n]);
                    if (self::decompose($r)[0] !== self::decompose(self::modq($r - $ct0[$n]))[0]) { $hints[$i][] = $n; $count++; }
                }
                if ($count > self::OMEGA) $bad = true;
            }
            if ($bad) continue;
            $sig = $ctilde;
            foreach ($z as $p) $sig .= self::packBits(array_map(fn($c) => self::GAMMA1 - self::centered($c), $p), 18);
            $hb = array_fill(0, self::OMEGA + self::K, 0); $idx = 0;
            for ($i = 0; $i < self::K; $i++) { foreach ($hints[$i] as $n) $hb[$idx++] = $n; $hb[self::OMEGA + $i] = $idx; }
            return $sig . pack('C*', ...$hb);
        }
    }

    // ------------------------------------------------------------- verification (Algorithms 3 + 8)
    public static function verify(string $pk, string $msg, string $sig, string $ctx = ''): bool {
        if (strlen($pk) !== self::PK_BYTES || strlen($sig) !== self::SIG_BYTES || strlen($ctx) > 255) return false;
        $rho = substr($pk, 0, 32); $t1 = [];
        for ($i = 0; $i < self::K; $i++) $t1[$i] = self::unpackBits(substr($pk, 32 + 320 * $i, 320), 10);
        $ctilde = substr($sig, 0, self::CTILDE); $z = [];
        for ($j = 0; $j < self::L; $j++) {
            $z[$j] = array_map(fn($v) => self::modq(self::GAMMA1 - $v), self::unpackBits(substr($sig, self::CTILDE + 576 * $j, 576), 18));
            if (self::infNormAtLeast($z[$j], self::GAMMA1 - self::BETA)) return false;
        }
        // HintBitUnpack (Algorithm 21) - strict: malformed hints are rejected
        $y = array_values(unpack('C*', substr($sig, self::CTILDE + 576 * self::L)));
        $h = array_fill(0, self::K, array_fill(0, 256, 0)); $index = 0;
        for ($i = 0; $i < self::K; $i++) {
            $end = $y[self::OMEGA + $i];
            if ($end < $index || $end > self::OMEGA) return false;
            $first = $index;
            while ($index < $end) {
                if ($index > $first && $y[$index - 1] >= $y[$index]) return false;
                $h[$i][$y[$index]] = 1; $index++;
            }
        }
        for ($i = $index; $i < self::OMEGA; $i++) if ($y[$i] !== 0) return false;
        $A = self::expandA($rho);
        $tr = Shake::hash(256, $pk, 64);
        $mu = Shake::hash(256, $tr . "\0" . chr(strlen($ctx)) . $ctx . $msg, 64);
        $ch = self::ntt(self::sampleInBall($ctilde));
        $zh = array_map([self::class, 'ntt'], $z);
        $w1 = '';
        for ($i = 0; $i < self::K; $i++) {
            $acc = array_fill(0, 256, 0);
            for ($j = 0; $j < self::L; $j++) $acc = self::padd($acc, self::pmul($A[$i][$j], $zh[$j]));
            $t1h = self::ntt(array_map(fn($c) => ($c << self::D) % self::Q, $t1[$i]));
            $wap = self::intt(self::psub($acc, self::pmul($ch, $t1h)));
            $w1 .= self::packBits(array_map(fn($n) => self::useHint($h[$i][$n], $wap[$n]), range(0, 255)), 6);
        }
        return hash_equals($ctilde, Shake::hash(256, $mu . $w1, self::CTILDE));
    }
}


/* EVOTE v2 hybrid lines (proof of concept)
 * License: public domain (CC0 1.0 Universal) - written for EVOTE; use, copy and change freely, no conditions.
 *   TYPE|2|address|ts|nonce|fields...|keyB64|edSigB64|pqSigB64
 *   address = "E2" + hex(sha256("EVOTE-ADDR-v2" | ed25519 pk | ML-DSA-44 pk))   (66 chars, short and fixed)
 *   keyB64  = base64(ed25519 pk 32 bytes | ML-DSA-44 pk 1312 bytes)               (needed to check the spend)
 *   both signatures cover the same text "TYPE|2|address|ts|nonce|fields..."; ML-DSA uses context "EVOTE-v2"
 * A line is valid only if the key hashes to the address AND both signatures are valid (hybrid: safe while
 * either algorithm holds). Until an address spends, only its hash is public. */

final class EvoteV2 {
    const CTX = 'EVOTE-v2';

    public static function keyFromSeed(string $seed64): array {            // 64 bytes: 32 for Ed25519, 32 for ML-DSA
        $kp = sodium_crypto_sign_seed_keypair(substr($seed64, 0, 32));
        [$pqPk, $pqSk] = MLDSA44::keygen(substr($seed64, 32, 32));
        $edPk = sodium_crypto_sign_publickey($kp);
        return ['edSk' => sodium_crypto_sign_secretkey($kp), 'edPk' => $edPk, 'pqSk' => $pqSk, 'pqPk' => $pqPk,
                'bundle' => $edPk . $pqPk, 'address' => self::address($edPk . $pqPk)];
    }
    public static function address(string $bundle): string { return 'E2' . hash('sha256', 'EVOTE-ADDR-v2' . $bundle); }
    public static function isAddress(string $a): bool { return (bool)preg_match('/^E2[0-9a-f]{64}$/', $a); }

    public static function makeLine(array $key, string $type, array $fields, ?int $ts = null): string {
        $payload = implode('|', array_merge([$type, '2', $key['address'], (string)($ts ?? time()), base64_encode(random_bytes(16))], $fields));
        $ed = sodium_crypto_sign_detached($payload, $key['edSk']);
        $pq = MLDSA44::sign($key['pqSk'], $payload, self::CTX);
        return $payload . '|' . base64_encode($key['bundle']) . '|' . base64_encode($ed) . '|' . base64_encode($pq);
    }

    /** Returns the parsed line (like parse_line) or null. */
    public static function parse(string $line): ?array {
        $line = trim($line);
        $p = explode('|', $line);
        if (count($p) < 9 || $p[1] !== '2' || !self::isAddress($p[2]) || !ctype_digit($p[3])) return null;
        $pq = base64_decode(array_pop($p), true); $ed = base64_decode(array_pop($p), true); $bundle = base64_decode(array_pop($p), true);
        if ($pq === false || $ed === false || $bundle === false) return null;
        if (strlen($bundle) !== 32 + MLDSA44::PK_BYTES || strlen($ed) !== 64 || strlen($pq) !== MLDSA44::SIG_BYTES) return null;
        if (!hash_equals($p[2], self::address($bundle))) return null;                         // key must belong to the address
        $payload = implode('|', $p);
        if (!sodium_crypto_sign_verify_detached($ed, $payload, substr($bundle, 0, 32))) return null;   // cheap check first
        if (!MLDSA44::verify(substr($bundle, 32), $payload, $pq, self::CTX)) return null;
        return ['type' => $p[0], 'pub' => $p[2], 'ts' => (int)$p[3], 'nonce' => $p[4], 'p' => $p, 'line' => $line, 'hash' => hash('sha256', $line)];
    }
}

function is_v2_address(string $a): bool { return (bool)preg_match('/^E2[0-9a-f]{64}$/', $a); }
function is_address(string $a): bool { return is_v2_address($a) || raw_from_pub_id($a) !== null; }
function make_line_with(string $sk, string $pubId, string $type, array $fields): string {
    $payload = implode('|', array_merge([$type, '1', $pubId, (string)time(), base64_encode(random_bytes(16))], $fields));
    return $payload . '|' . base64_encode(sodium_crypto_sign_detached($payload, $sk));
}
function parse_line(string $line): ?array {
    $line = trim($line);
    $parts = explode('|', $line);
    if (count($parts) >= 9 && $parts[1] === '2') return EvoteV2::parse($line);   // hashed address + Ed25519 AND ML-DSA
    if (count($parts) < 6 || $parts[1] !== '1' || !ctype_digit($parts[3])) return null;
    $sig = base64_decode((string)array_pop($parts), true);
    if ($sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) return null;
    $raw = raw_from_pub_id($parts[2]); if ($raw === null) return null;
    $payload = implode('|', $parts);
    if (!sodium_crypto_sign_verify_detached($sig, $payload, $raw)) return null;
    return ['type' => $parts[0], 'pub' => $parts[2], 'ts' => (int)$parts[3], 'nonce' => $parts[4],
            'p' => $parts, 'line' => $line, 'hash' => hash('sha256', $line)];
}
function server_pub(): string { return (string)meta_get('server_pub'); }
function is_issuer(string $pub): bool {
    $q = db_main()->prepare('SELECT 1 FROM issuers WHERE pub=?'); $q->execute([$pub]); $r = (bool)$q->fetchColumn(); $q->closeCursor(); return $r;
}
function server_sk(string $adminToken): string {
    $salt = base64_decode((string)meta_get('seed_salt'));
    $key = sodium_crypto_pwhash(32, $adminToken, $salt,
        SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE, SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
    $seed = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
        base64_decode((string)meta_get('seed_ct')), '', base64_decode((string)meta_get('seed_nonce')), $key);
    sodium_memzero($key);
    if ($seed === false) throw new RuntimeException('admin token rejected');
    return sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($seed));
}

/* ---------------------------------------------------------------- user tokens */
function asset_row(string $id): ?array {
    $q = db()->prepare('SELECT * FROM assets WHERE asset_id=?'); $q->execute([$id]); return $q->fetch(PDO::FETCH_ASSOC) ?: null;
}
function asset_fee_pct(): int { return max(0, min(50, (int)(meta_get('asset_fee_pct') ?? ASSET_FEE_PCT))); }
function asset_flat_fee(): int { return max(0, (int)(meta_get('asset_flat_fee') ?? ASSET_FLAT_FEE)); }
function asset_modes(): array { return array_values(array_intersect(['pct', 'flat'], explode(',', (string)(meta_get('asset_modes') ?? 'pct,flat')))); }
function asset_fee_coin(string $id): string { return hash('sha256', 'EVOTE-ASSET-FEE|' . $id); }
function asset_fee_amount(int $cap, int $pct): int { return intdiv($cap * $pct + 99, 100); }   // rounded up
function asset_symbol_ok(string $s): bool { return (bool)preg_match('/^[A-Z0-9]{2,10}$/', $s) && $s !== 'EVOTE'; }
function asset_name_ok(string $n): bool {
    return mb_check_encoding($n, 'UTF-8') && trim($n) !== '' && mb_strlen($n) <= 48 && !preg_match('/[\x00-\x1f\x7f|]/', $n);
}
function asset_view(array $a, bool $detail = false): array {
    $v = ['id' => $a['asset_id'], 'symbol' => $a['symbol'], 'name' => $a['name'], 'cap' => (int)$a['cap'], 'minted' => (int)$a['minted'],
          'creator' => $a['creator'], 'fee_mode' => $a['fee_mode'], 'frozen' => (int)$a['frozen'] === 1, 'ts' => (int)$a['ts']];
    $del = (int)($a['delisted'] ?? 0);
    $v['delisted'] = $del > 0; $v['removed'] = (int)($a['removed'] ?? 0) > 0;
    if ($del > 0 && !$v['removed']) $v['removes_at'] = $del + delist_days() * 86400;
    if ($v['removed']) return $v;
    if ($detail) return in_ledger($a['asset_id'], fn() => asset_view_detail($a, $v));
    return $v;
}
function delist_days(): int { return max(0, (int)(meta_get('delist_days') ?? DELIST_DAYS)); }
/* delisted tokens whose grace period is over: their ledger file and index rows go */
function ledgers_cleanup(): int {
    $n = 0; $m = db_main();
    foreach ($m->query('SELECT asset_id, delisted FROM assets WHERE delisted>0 AND removed=0')->fetchAll(PDO::FETCH_ASSOC) as $a) {
        if ((int)$a['delisted'] + delist_days() * 86400 > time()) continue;
        db_ledger_close($a['asset_id']);
        foreach (['', '-wal', '-shm'] as $x) @unlink(ledger_file($a['asset_id']) . $x);
        foreach (['coin_home', 'ballot_home', 'holder_home'] as $t) $m->prepare("DELETE FROM $t WHERE asset=?")->execute([$a['asset_id']]);
        $m->prepare('UPDATE assets SET removed=? WHERE asset_id=?')->execute([time(), $a['asset_id']]);
        $n++;
    }
    return $n;
}
function asset_view_detail(array $a, array $v): array {
    $own = asset_row($a['asset_id']);                     // the token ledger's own numbers
    if ($own) { $v['minted'] = (int)$own['minted']; $v['frozen'] = (int)$own['frozen'] === 1; }
    $v['ledger_lines'] = (int)db()->query('SELECT COALESCE(MAX(id),0) FROM lines')->fetchColumn();
    if (true) {
        $q = db()->prepare('SELECT owner_pub, SUM(amount) amt, COUNT(*) n FROM tokens WHERE asset=? AND spent=0 GROUP BY owner_pub ORDER BY amt DESC');
        $q->execute([$a['asset_id']]); $h = $q->fetchAll(PDO::FETCH_ASSOC);
        $v['holders'] = count($h);
        $v['top'] = array_map(fn($r) => ['address' => $r['owner_pub'], 'amount' => (int)$r['amt'], 'coins' => (int)$r['n']], array_slice($h, 0, 25));
        $q = db()->prepare('SELECT id, hash, type, pub, ts, line FROM lines WHERE asset=? ORDER BY id DESC LIMIT 30'); $q->execute([$a['asset_id']]);
        $v['recent'] = array_map(function ($r) {
            $p = explode('|', $r['line']);
            $o = ['id' => (int)$r['id'], 'hash' => $r['hash'], 'type' => $r['type'], 'by' => $r['pub'], 'ts' => (int)$r['ts']];
            if ($r['type'] === 'SIGNED_ASSET_ISSUE') { $o['to'] = $p[7] ?? ''; $o['amount'] = (int)($p[8] ?? 0); }
            if ($r['type'] === 'SIGNED_TRANSFER') { $o['to'] = $p[6] ?? ''; $o['amount'] = (int)($p[7] ?? 0); }
            if ($r['type'] === 'SIGNED_ASSET_FREEZE') $o['frozen'] = ($p[6] ?? '') === '1';
            return $o;
        }, $q->fetchAll(PDO::FETCH_ASSOC));
    }
    return $v;
}

/* ---------------------------------------------------------------- ledger */

/* ---- ballot rounds (part 12): a vote is recorded per ballot and never burns the coin; each coin votes
   at most once per ballot, even after it changes hands. EVOTE ballots are opened by issuers, token ballots
   by the token's creator, and only that ballot's own coins can vote in it. */
const BALLOT_MAX_OPTIONS = 12, BALLOT_OPT_LEN = 60, BALLOT_Q_LEN = 200;
function ballot_row(string $id): ?array { $q = db()->prepare('SELECT * FROM ballots WHERE ballot_id=?'); $q->execute([$id]); $r = $q->fetch(PDO::FETCH_ASSOC); return $r ?: null; }
function ballot_text_ok(string $s, int $max): bool { return mb_check_encoding($s, 'UTF-8') && trim($s) !== '' && mb_strlen($s) <= $max && !preg_match('/[\x00-\x1f\x7f]/', $s); }
function ballot_view(array $b, ?string $pub = null): array {
    $opts = json_decode($b['options'], true) ?: []; $tally = array_fill_keys($opts, 0); $voters = [];
    $q = db()->prepare('SELECT candidate, voter_pub, amount, token_hash FROM bvotes WHERE ballot_id=?'); $q->execute([$b['ballot_id']]);
    $mine = [];
    foreach ($q as $v) { $tally[$v['candidate']] = ($tally[$v['candidate']] ?? 0) + (int)$v['amount']; $voters[$v['voter_pub']] = 1; if ($pub !== null && $v['voter_pub'] === $pub) $mine[] = $v['token_hash']; }
    $a = $b['asset'] ? asset_row($b['asset']) : null;
    $open = !(int)$b['closed'] && (!(int)$b['closes'] || time() <= (int)$b['closes']);
    return ['id' => $b['ballot_id'], 'asset' => $b['asset'] ?: null, 'symbol' => $a ? $a['symbol'] : 'EVOTE', 'creator' => $b['creator'], 'question' => $b['question'],
            'options' => $opts, 'closes' => (int)$b['closes'], 'closed' => !$open, 'ts' => (int)$b['ts'], 'tally' => $tally, 'voters' => count($voters),
            'weight' => array_sum($tally)] + ($pub !== null ? ['my_coins' => $mine] : []);
}
function token_row(string $h): ?array {
    $q = db()->prepare('SELECT * FROM tokens WHERE token_hash=?'); $q->execute([$h]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: null;
}
function note_conflict(string $tok, string $kind, string $a, string $b): void {
    db()->prepare('INSERT INTO conflicts(token_hash,kind,a_line,b_line,ts) VALUES(?,?,?,?,?)')
        ->execute([$tok, $kind, $a, $b, time()]);
}
function spend_line(string $tok): ?string {
    $q = db()->prepare("SELECT line FROM lines WHERE token_hash=? AND type IN ('SIGNED_VOTE','SIGNED_TRANSFER') ORDER BY id LIMIT 1");
    $q->execute([$tok]); $v = $q->fetchColumn(); return $v === false ? null : (string)$v;
}

/* Which ledger a line belongs to: '' (EVOTE), a token id, null = not known yet (kept as an orphan and retried),
   or an array = refused (the token was delisted). Lines carry everything needed, so wallets just push. */
function token_ledger_ok(string $aid) {
    if (!preg_match('/^[0-9a-f]{64}$/', $aid)) return ['ok' => false, 'err' => 'token values'];
    $q = db_main()->prepare('SELECT delisted, removed FROM assets WHERE asset_id=?'); $q->execute([$aid]); $a = $q->fetch(PDO::FETCH_ASSOC); $q->closeCursor();
    if (!$a) return null;
    if ((int)$a['removed'] || ((int)$a['delisted'] && !ev_trusted())) return ['ok' => false, 'err' => 'token delisted by the admin'];
    return $aid;
}
function coin_ledger(string $h) {
    $q = db_main()->prepare('SELECT 1 FROM tokens WHERE token_hash=?'); $q->execute([$h]); $m = $q->fetchColumn(); $q->closeCursor();
    if ($m) return '';
    $q = db_main()->prepare('SELECT asset FROM coin_home WHERE token_hash=?'); $q->execute([$h]); $a = $q->fetchColumn(); $q->closeCursor();
    return $a === false ? null : token_ledger_ok((string)$a);
}
function ballot_ledger(string $bid) {
    $q = db_main()->prepare('SELECT 1 FROM ballots WHERE ballot_id=?'); $q->execute([$bid]); $m = $q->fetchColumn(); $q->closeCursor();
    if ($m) return '';
    $q = db_main()->prepare('SELECT asset FROM ballot_home WHERE ballot_id=?'); $q->execute([$bid]); $a = $q->fetchColumn(); $q->closeCursor();
    return $a === false ? null : token_ledger_ok((string)$a);
}
function ledger_for(array $v) {
    $p = $v['p'];
    switch ($v['type']) {
        case 'SIGNED_ASSET_ISSUE': case 'SIGNED_ASSET_FREEZE': return token_ledger_ok((string)($p[5] ?? ''));
        case 'SIGNED_BALLOT': return ($p[6] ?? '-') === '-' ? '' : token_ledger_ok((string)$p[6]);
        case 'SIGNED_TRANSFER': return coin_ledger((string)($p[5] ?? ''));
        case 'SIGNED_BALLOT_CLOSE': return ballot_ledger((string)($p[5] ?? ''));
        case 'SIGNED_BVOTE': {                       // the coin has to live on the ballot's own ledger
            $Lb = ballot_ledger((string)($p[5] ?? '')); if (!is_string($Lb)) return $Lb;
            $Lc = coin_ledger((string)($p[7] ?? ''));
            if (is_string($Lc) && $Lc !== $Lb) return ['ok' => false, 'err' => $Lb === '' ? 'only EVOTE coins can vote in this ballot' : 'only coins of this ballot\'s token can vote in it'];
            return $Lb;
        }
        case 'SIGNED_VOTE': {                        // a token coin: judged in its own ledger, so the checks (and the words) stay those of before
            $h = (string)($p[6] ?? '');
            $q = db_main()->prepare('SELECT 1 FROM tokens WHERE token_hash=?'); $q->execute([$h]); $m = $q->fetchColumn(); $q->closeCursor();
            if ($m) return '';
            $q = db_main()->prepare('SELECT c.asset, a.removed FROM coin_home c JOIN assets a ON a.asset_id=c.asset WHERE c.token_hash=?'); $q->execute([$h]); $x = $q->fetch(PDO::FETCH_ASSOC); $q->closeCursor();
            if (!$x) return '';
            return (int)$x['removed'] ? ['ok' => false, 'err' => 'only EVOTE coins can vote'] : (string)$x['asset'];
        }
    }
    return '';                                    // EVOTE issue / vote, token creation + delist (the registry), anything else
}
/* a coin on any ledger -> its row + 'ledger', or null */
function coin_find(string $h): ?array {
    $L = coin_ledger($h); if (!is_string($L)) return null;
    $t = in_ledger($L, fn() => token_row($h));
    return $t ? $t + ['ledger' => $L] : null;
}
function ingest_one(string $line): array {
    $v = parse_line($line);
    if (!$v) return ['ok' => false, 'err' => 'bad signature'];
    $L = ledger_for($v);
    if ($L === null) return ['ok' => false, 'err' => 'orphan', 'orphan' => true];
    if (is_array($L)) return $L;
    $r = in_ledger($L, fn() => ingest_one_here($line));
    if ($r['ok']) { $r['ledger'] = $L; after_ingest($L, $v); }
    return $r;
}
/* after a line is stored: keep the routing indexes + the registry's numbers up to date, and give a new token its ledger */
function after_ingest(string $L, array $v): void {
    $p = $v['p']; $m = db_main();
    if ($L === '') {
        if ($v['type'] === 'SIGNED_ASSET') ledger_genesis((string)$p[5]);
        return;
    }
    if ($v['type'] === 'SIGNED_ASSET_ISSUE') {
        $m->prepare('INSERT OR IGNORE INTO coin_home(token_hash,asset) VALUES(?,?)')->execute([$p[6], $L]);
        $m->prepare('INSERT OR IGNORE INTO holder_home(pub,asset) VALUES(?,?)')->execute([$p[7], $L]);
    } elseif ($v['type'] === 'SIGNED_TRANSFER') {
        $m->prepare('INSERT OR IGNORE INTO holder_home(pub,asset) VALUES(?,?)')->execute([$p[6], $L]);
    } elseif ($v['type'] === 'SIGNED_BALLOT') {
        $m->prepare('INSERT OR IGNORE INTO ballot_home(ballot_id,asset,ts) VALUES(?,?,?)')->execute([$p[5], $L, $v['ts']]);
    }
    if ($v['type'] === 'SIGNED_ASSET_ISSUE' || $v['type'] === 'SIGNED_ASSET_FREEZE') {      // the registry shows minted / frozen
        $a = in_ledger($L, fn() => asset_row($L));
        if ($a) $m->prepare('UPDATE assets SET minted=?, frozen=? WHERE asset_id=?')->execute([(int)$a['minted'], (int)$a['frozen'], $L]);
    }
}
/* a new token's own ledger starts with a copy of its creation line (so the token ledger alone rebuilds everything) */
function ledger_genesis(string $aid): void {
    $q = db_main()->prepare("SELECT line, recv FROM lines WHERE asset=? AND type='SIGNED_ASSET'"); $q->execute([$aid]); $g = $q->fetch(PDO::FETCH_ASSOC); $q->closeCursor();
    if (!$g) return;
    $have = in_ledger($aid, fn() => (int)db()->query('SELECT COUNT(*) FROM lines')->fetchColumn());
    if ($have > 0) return;
    $keep = [$GLOBALS['EV_FORCE_ID'] ?? null, $GLOBALS['EV_NOW'] ?? null, $GLOBALS['EV_TRUST'] ?? null];
    $GLOBALS['EV_FORCE_ID'] = 1; $GLOBALS['EV_NOW'] = (int)$g['recv']; $GLOBALS['EV_TRUST'] = true; $GLOBALS['EV_GENESIS'] = true;
    try { $r = in_ledger($aid, fn() => ingest_one_here($g['line'])); }
    finally {
        unset($GLOBALS['EV_GENESIS']);
        foreach (['EV_FORCE_ID', 'EV_NOW', 'EV_TRUST'] as $i => $k) { if ($keep[$i] === null) unset($GLOBALS[$k]); else $GLOBALS[$k] = $keep[$i]; }
    }
    if (!$r['ok']) throw new RuntimeException('could not start the token ledger: ' . $r['err']);
    if (asset_fee_coin($aid) !== '' && in_ledger($aid, fn() => token_row(asset_fee_coin($aid)))) {
        db_main()->prepare('INSERT OR IGNORE INTO coin_home(token_hash,asset) VALUES(?,?)')->execute([asset_fee_coin($aid), $aid]);
        db_main()->prepare('INSERT OR IGNORE INTO holder_home(pub,asset) VALUES(?,?)')->execute([server_pub(), $aid]);
    }
}
function ingest_one_here(string $line): array {
    $db = db();
    $own = !$db->inTransaction();
    // own transaction per line; inside a caller's transaction (bulk mint) a savepoint undoes a failed line
    if ($own) $db->beginTransaction(); else $db->exec('SAVEPOINT ingest_line');
    try {
        $r = ingest_one_tx($line);
        if ($own) { if ($r['ok']) $db->commit(); else $db->rollBack(); }
        else { if (!$r['ok']) $db->exec('ROLLBACK TO ingest_line'); $db->exec('RELEASE ingest_line'); }
        return $r;
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) $db->rollBack();
        elseif (!$own) { $db->exec('ROLLBACK TO ingest_line'); $db->exec('RELEASE ingest_line'); }
        throw $e;
    }
}
function ingest_one_tx(string $line): array {
    $v = parse_line($line);
    if (!$v) return ['ok' => false, 'err' => 'bad signature'];
    $db = db();
    $q = $db->prepare('SELECT 1 FROM lines WHERE hash=?'); $q->execute([$v['hash']]);
    if ($q->fetchColumn()) return ['ok' => false, 'err' => 'duplicate', 'dup' => true];
    if ($v['ts'] > ev_now() + 3600) return ['ok' => false, 'err' => 'timestamp in future'];
    $p = $v['p']; $tok = null; $asset = null;
    try {
        $db->prepare('INSERT INTO nonces(pub,nonce,ts) VALUES(?,?,?)')->execute([$v['pub'], $v['nonce'], $v['ts']]);
    } catch (PDOException $e) { return ['ok' => false, 'err' => 'nonce replay', 'dup' => true]; }

    if ($v['type'] === 'SIGNED_ISSUE') {
        if (count($p) !== 8) return ['ok' => false, 'err' => 'issue fields'];
        if (!is_issuer($v['pub']) && !ev_trusted()) return ['ok' => false, 'err' => 'not an issuer'];
        if (!ctype_digit($p[7])) return ['ok' => false, 'err' => 'issue values'];
        [$tok, $owner, $amt] = [$p[5], $p[6], (int)$p[7]];
        if (!preg_match('/^[0-9a-f]{64}$/', $tok) || !is_address($owner) || $amt < 1 || $amt > MAX_COIN_WEIGHT)
            return ['ok' => false, 'err' => 'issue values'];
        $db->prepare('INSERT OR IGNORE INTO tokens(token_hash,owner_pub,amount,spent,issuer,ts,updated) VALUES(?,?,?,0,?,?,?)')
           ->execute([$tok, $owner, $amt, $v['pub'], $v['ts'], $v['ts']]);
    } elseif ($v['type'] === 'SIGNED_VOTE') {
        if (count($p) !== 7) return ['ok' => false, 'err' => 'vote fields'];
        $cand = base64_decode($p[5], true); $tok = $p[6];
        if ($cand === false || trim($cand) === '' || strlen($cand) > 200) return ['ok' => false, 'err' => 'candidate'];
        $b = ballot();
        if ($b['closed'] && !ev_trusted()) return ['ok' => false, 'err' => 'ballot closed'];
        if (!ev_trusted() && !in_array($cand, $b['options'], true)) return ['ok' => false, 'err' => 'not a ballot option'];
        $t = token_row($tok);
        if (!$t) return ['ok' => false, 'err' => 'orphan', 'orphan' => true];
        if ($t['owner_pub'] !== $v['pub']) return ['ok' => false, 'err' => 'not owner'];
        if ($t['asset'] !== null) return ['ok' => false, 'err' => 'only EVOTE coins can vote'];
        if ((int)$t['spent'] !== 0) { note_conflict($tok, 'double-spend vote', (string)spend_line($tok), $v['line']); return ['ok' => false, 'err' => 'already spent']; }
        $u = $db->prepare('UPDATE tokens SET spent=1, updated=? WHERE token_hash=? AND owner_pub=? AND spent=0');
        $u->execute([$v['ts'], $tok, $v['pub']]);
        if ($u->rowCount() !== 1) return ['ok' => false, 'err' => 'race'];
        $db->prepare('INSERT OR REPLACE INTO votes(token_hash,candidate,voter_pub,ts) VALUES(?,?,?,?)')
           ->execute([$tok, $cand, $v['pub'], $v['ts']]);
    } elseif ($v['type'] === 'SIGNED_TRANSFER') {
        if (count($p) !== 9) return ['ok' => false, 'err' => 'transfer fields'];
        if (!ctype_digit($p[7]) || !ctype_digit($p[8])) return ['ok' => false, 'err' => 'transfer values'];
        [$tok, $rcv, $amt, $exp] = [$p[5], $p[6], (int)$p[7], (int)$p[8]];
        if (!is_address($rcv) || $amt < 1) return ['ok' => false, 'err' => 'transfer values'];
        if ($exp < $v['ts'] || $exp - $v['ts'] > MAX_EXPIRY_SEC) return ['ok' => false, 'err' => 'bad expiry'];
        if (ev_now() > $exp) return ['ok' => false, 'err' => 'expired'];
        $t = token_row($tok);
        if (!$t) return ['ok' => false, 'err' => 'orphan', 'orphan' => true];
        if ($t['owner_pub'] !== $v['pub']) return ['ok' => false, 'err' => 'not owner'];
        if ((int)$t['spent'] !== 0) { note_conflict($tok, 'double-spend transfer', (string)spend_line($tok), $v['line']); return ['ok' => false, 'err' => 'already spent']; }
        if ((int)$t['amount'] !== $amt) return ['ok' => false, 'err' => 'amount mismatch'];
        if ($t['asset'] !== null) { $asset = $t['asset']; $a = asset_row($asset); if ($a && (int)$a['frozen'] === 1) return ['ok' => false, 'err' => 'token frozen by the admin']; }
        $u = $db->prepare('UPDATE tokens SET owner_pub=?, updated=? WHERE token_hash=? AND owner_pub=? AND spent=0');
        $u->execute([$rcv, $v['ts'], $tok, $v['pub']]);
        if ($u->rowCount() !== 1) return ['ok' => false, 'err' => 'race'];
    } elseif ($v['type'] === 'SIGNED_ASSET') {               // create a user token
        if (count($p) !== 11) return ['ok' => false, 'err' => 'token fields'];
        [$aid, $sym64, $name64, $capS, $mode, $arg] = array_slice($p, 5, 6);
        $sym = base64_decode($sym64, true); $name = base64_decode($name64, true);
        if (!preg_match('/^[0-9a-f]{64}$/', $aid) || $sym === false || $name === false || !ctype_digit($capS)) return ['ok' => false, 'err' => 'token values'];
        if (!asset_symbol_ok($sym)) return ['ok' => false, 'err' => 'symbol: 2-10 capital letters / digits (not EVOTE)'];
        if (!asset_name_ok($name)) return ['ok' => false, 'err' => 'name: 1-48 characters'];
        $cap = (int)$capS;
        if ($cap < 1 || $cap > ASSET_MAX_CAP) return ['ok' => false, 'err' => 'supply cap: 1 to ' . ASSET_MAX_CAP];
        if (asset_row($aid)) return ['ok' => false, 'err' => 'token id already exists'];
        $q = $db->prepare('SELECT 1 FROM assets WHERE symbol=?'); $q->execute([$sym]);
        if ($q->fetchColumn()) return ['ok' => false, 'err' => "symbol $sym is taken"];
        if (!in_array($mode, ['pct', 'flat'], true) || (!ev_trusted() && !in_array($mode, asset_modes(), true))) return ['ok' => false, 'err' => 'this creation fee option is switched off by the admin'];
        $minted = 0; $asset = $aid; $here = cur_ledger();
        if ($here !== '' && ($here !== $aid || empty($GLOBALS['EV_GENESIS']))) return ['ok' => false, 'err' => 'a token is created on the main ledger'];
        if ($mode === 'pct') {
            if (!ctype_digit($arg) || (!ev_trusted() && (int)$arg !== asset_fee_pct())) return ['ok' => false, 'err' => 'the creation fee is ' . asset_fee_pct() . '% of the supply'];
            $fee = asset_fee_amount($cap, (int)$arg);
            if ($fee > 0) {
                if ($here !== '') {                             // the treasury's share is a coin of the token's own ledger
                    $tok = asset_fee_coin($aid);
                    $db->prepare('INSERT INTO tokens(token_hash,owner_pub,amount,spent,issuer,ts,updated,asset) VALUES(?,?,?,0,?,?,?,?)')
                       ->execute([$tok, server_pub(), $fee, $v['pub'], $v['ts'], $v['ts'], $aid]);
                }
                $minted = $fee;
            }
        } elseif ($here !== '') {
            // the genesis copy in the token's own ledger: the main ledger already checked the EVOTE fee payments
        } else {                                                // 'flat': named EVOTE payments to the treasury
            $refs = array_values(array_unique(array_filter(explode(',', $arg), fn($x) => $x !== '')));
            if (!$refs || count($refs) > ASSET_MAX_FEE_REFS) return ['ok' => false, 'err' => 'name the fee payment lines'];
            $paid = 0;
            foreach ($refs as $h) {
                if (!preg_match('/^[0-9a-f]{64}$/', $h)) return ['ok' => false, 'err' => 'fee payment reference'];
                $q = $db->prepare("SELECT l.line, t.asset FROM lines l LEFT JOIN tokens t ON t.token_hash=l.token_hash WHERE l.hash=? AND l.type='SIGNED_TRANSFER'"); $q->execute([$h]);
                $row = $q->fetch(PDO::FETCH_ASSOC);
                if (!$row) return ['ok' => false, 'err' => 'fee payment not on the ledger yet', 'orphan' => true];
                $fp = explode('|', $row['line']);
                if ($fp[2] !== $v['pub'] || $fp[6] !== server_pub() || $row['asset'] !== null) return ['ok' => false, 'err' => 'the fee must be EVOTE sent by the creator to the treasury address'];
                $q = $db->prepare('SELECT 1 FROM asset_fee_refs WHERE line_hash=?'); $q->execute([$h]);
                if ($q->fetchColumn()) return ['ok' => false, 'err' => 'that fee payment was already used for another token'];
                $paid += (int)$fp[7];
            }
            if (!ev_trusted() && $paid < asset_flat_fee()) return ['ok' => false, 'err' => 'the creation fee is ' . asset_flat_fee() . ' EVOTE (paid ' . $paid . ')'];
            foreach ($refs as $h) $db->prepare('INSERT INTO asset_fee_refs(line_hash,asset_id) VALUES(?,?)')->execute([$h, $aid]);
        }
        $db->prepare('INSERT INTO assets(asset_id,creator,symbol,name,cap,minted,fee_mode,fee_arg,frozen,ts,line_hash) VALUES(?,?,?,?,?,?,?,?,0,?,?)')
           ->execute([$aid, $v['pub'], $sym, $name, $cap, $minted, $mode, $arg, $v['ts'], $v['hash']]);
    } elseif ($v['type'] === 'SIGNED_ASSET_ISSUE') {         // the creator mints, up to the cap
        if (count($p) !== 9) return ['ok' => false, 'err' => 'token issue fields'];
        [$aid, $tok, $owner, $amtS] = array_slice($p, 5, 4);
        $a = asset_row($aid);
        if (!$a) return ['ok' => false, 'err' => 'orphan', 'orphan' => true];
        if ($a['creator'] !== $v['pub']) return ['ok' => false, 'err' => 'only the token creator can mint it'];
        if ((int)$a['frozen'] === 1) return ['ok' => false, 'err' => 'token frozen by the admin'];
        if (!preg_match('/^[0-9a-f]{64}$/', $tok) || !is_address($owner) || !ctype_digit($amtS) || (int)$amtS < 1) return ['ok' => false, 'err' => 'token issue values'];
        $amt = (int)$amtS;
        if (token_row($tok) || (empty($GLOBALS['EV_MIGRATE']) && coin_ledger($tok) !== null)) return ['ok' => false, 'err' => 'coin id already exists'];
        if ((int)$a['minted'] + $amt > (int)$a['cap']) return ['ok' => false, 'err' => 'over the supply cap (' . ((int)$a['cap'] - (int)$a['minted']) . ' left)'];
        $u = $db->prepare('UPDATE assets SET minted=minted+? WHERE asset_id=? AND minted+?<=cap'); $u->execute([$amt, $aid, $amt]);
        if ($u->rowCount() !== 1) return ['ok' => false, 'err' => 'race'];
        $db->prepare('INSERT INTO tokens(token_hash,owner_pub,amount,spent,issuer,ts,updated,asset) VALUES(?,?,?,0,?,?,?,?)')
           ->execute([$tok, $owner, $amt, $v['pub'], $v['ts'], $v['ts'], $aid]);
        $asset = $aid;
    } elseif ($v['type'] === 'SIGNED_ASSET_FREEZE') {        // treasury issuer freezes / unfreezes a token
        if (count($p) !== 7) return ['ok' => false, 'err' => 'freeze fields'];
        if (!is_issuer($v['pub']) && !ev_trusted()) return ['ok' => false, 'err' => 'not an issuer'];
        [$aid, $st] = [$p[5], $p[6]];
        if (!asset_row($aid)) return ['ok' => false, 'err' => 'orphan', 'orphan' => true];
        if ($st !== '0' && $st !== '1') return ['ok' => false, 'err' => 'freeze values'];
        $db->prepare('UPDATE assets SET frozen=? WHERE asset_id=?')->execute([(int)$st, $aid]);
        $asset = $aid;
    } elseif ($v['type'] === 'SIGNED_ASSET_DELIST') {        // treasury issuer delists a token (1) or takes it back during the grace period (0)
        if (count($p) !== 7) return ['ok' => false, 'err' => 'delist fields'];
        if (cur_ledger() !== '') return ['ok' => false, 'err' => 'unknown type'];
        if (!is_issuer($v['pub']) && !ev_trusted()) return ['ok' => false, 'err' => 'not an issuer'];
        [$aid, $st] = [$p[5], $p[6]];
        $a = asset_row($aid); if (!$a) return ['ok' => false, 'err' => 'orphan', 'orphan' => true];
        if ($st !== '0' && $st !== '1') return ['ok' => false, 'err' => 'delist values'];
        if ((int)$a['removed']) return ['ok' => false, 'err' => 'that token\'s ledger was already removed'];
        if (($st === '1') === ((int)$a['delisted'] > 0)) return ['ok' => false, 'err' => $st === '1' ? 'already delisted' : 'not delisted'];
        $db->prepare('UPDATE assets SET delisted=? WHERE asset_id=?')->execute([$st === '1' ? $v['ts'] : 0, $aid]);
        $asset = $aid;
    } elseif ($v['type'] === 'SIGNED_BALLOT') {              // a new ballot round (EVOTE: an issuer; a token: its creator)
        if (count($p) !== 10) return ['ok' => false, 'err' => 'ballot fields'];
        [$bid, $ast, $q64, $o64, $closesS] = array_slice($p, 5, 5);
        $qq = base64_decode($q64, true); $oj = base64_decode($o64, true); $opts = $oj === false ? null : json_decode($oj, true);
        if (!preg_match('/^[0-9a-f]{64}$/', $bid) || ($ast !== '-' && !preg_match('/^[0-9a-f]{64}$/', $ast)) || $qq === false || !ctype_digit($closesS)) return ['ok' => false, 'err' => 'ballot values'];
        if (!ballot_text_ok($qq, BALLOT_Q_LEN)) return ['ok' => false, 'err' => 'question: 1-' . BALLOT_Q_LEN . ' characters'];
        if (!is_array($opts) || !array_is_list($opts) || count($opts) < 2 || count($opts) > BALLOT_MAX_OPTIONS || count(array_unique($opts)) !== count($opts)
            || array_filter($opts, fn($o) => !is_string($o) || !ballot_text_ok($o, BALLOT_OPT_LEN) || trim($o) !== $o))
            return ['ok' => false, 'err' => 'options: 2-' . BALLOT_MAX_OPTIONS . ' different answers, up to ' . BALLOT_OPT_LEN . ' characters each'];
        $closes = (int)$closesS;
        if ($closes !== 0 && $closes <= $v['ts']) return ['ok' => false, 'err' => 'the closing time must be after the ballot opens'];
        if (ballot_row($bid)) return ['ok' => false, 'err' => 'ballot id already exists'];
        if ($ast === '-') { if (!is_issuer($v['pub']) && !ev_trusted()) return ['ok' => false, 'err' => 'only an issuer can open an EVOTE ballot']; }
        else { $a = asset_row($ast); if (!$a) return ['ok' => false, 'err' => 'orphan', 'orphan' => true];
               if ($a['creator'] !== $v['pub']) return ['ok' => false, 'err' => 'only the token creator can open a ballot for it']; $asset = $ast; }
        $db->prepare('INSERT INTO ballots(ballot_id,asset,creator,question,options,closes,closed,ts,line_hash) VALUES(?,?,?,?,?,?,0,?,?)')
           ->execute([$bid, $asset, $v['pub'], $qq, json_encode($opts, JSON_UNESCAPED_UNICODE), $closes, $v['ts'], $v['hash']]);
    } elseif ($v['type'] === 'SIGNED_BALLOT_CLOSE') {        // its creator ends a ballot round
        if (count($p) !== 6) return ['ok' => false, 'err' => 'ballot close fields'];
        $b = ballot_row($p[5]); if (!$b) return ['ok' => false, 'err' => 'orphan', 'orphan' => true];
        if ($b['creator'] !== $v['pub']) return ['ok' => false, 'err' => 'only the ballot creator can close it'];
        if ((int)$b['closed']) return ['ok' => false, 'err' => 'ballot already closed'];
        $db->prepare('UPDATE ballots SET closed=1 WHERE ballot_id=?')->execute([$p[5]]);
        $asset = $b['asset'];
    } elseif ($v['type'] === 'SIGNED_BVOTE') {               // a vote in a ballot round: the coin is NOT spent
        if (count($p) !== 8) return ['ok' => false, 'err' => 'vote fields'];
        [$bid, $c64, $coin] = array_slice($p, 5, 3);
        $cand = base64_decode($c64, true);
        if ($cand === false || trim($cand) === '' || strlen($cand) > 200) return ['ok' => false, 'err' => 'candidate'];
        $b = ballot_row($bid); if (!$b) return ['ok' => false, 'err' => 'orphan', 'orphan' => true];
        // closed by its creator, past its closing time, or signed after it (replays only see the line's own time)
        if ((int)$b['closed'] || ((int)$b['closes'] && (ev_now() > (int)$b['closes'] || $v['ts'] > (int)$b['closes']))) return ['ok' => false, 'err' => 'ballot closed'];
        if (!in_array($cand, json_decode($b['options'], true) ?: [], true)) return ['ok' => false, 'err' => 'not a ballot option'];
        $t = token_row($coin); if (!$t) return ['ok' => false, 'err' => 'orphan', 'orphan' => true];
        if ($t['owner_pub'] !== $v['pub']) return ['ok' => false, 'err' => 'not owner'];
        if ((int)$t['spent'] !== 0) return ['ok' => false, 'err' => 'already spent'];
        if ((string)($t['asset'] ?? '') !== (string)($b['asset'] ?? '')) return ['ok' => false, 'err' => $b['asset'] ? 'only coins of this ballot\'s token can vote in it' : 'only EVOTE coins can vote in this ballot'];
        if ($t['asset'] !== null) { $a = asset_row($t['asset']); if ($a && (int)$a['frozen'] === 1) return ['ok' => false, 'err' => 'token frozen by the admin']; }
        $q = $db->prepare('SELECT 1 FROM bvotes WHERE ballot_id=? AND token_hash=?'); $q->execute([$bid, $coin]);
        if ($q->fetchColumn()) return ['ok' => false, 'err' => 'this coin already voted in this ballot'];
        $db->prepare('INSERT INTO bvotes(ballot_id,token_hash,candidate,voter_pub,amount,ts,line_hash) VALUES(?,?,?,?,?,?,?)')
           ->execute([$bid, $coin, $cand, $v['pub'], (int)$t['amount'], $v['ts'], $v['hash']]);
        $asset = $b['asset'];                                 // token_hash stays empty: a vote is not part of the coin's chain
    } else {
        return ['ok' => false, 'err' => 'unknown type'];
    }
    // a follower keeps the main site's line numbers (checkpoints and wallets count by them)
    $db->prepare('INSERT INTO lines(id,hash,type,pub,ts,nonce,token_hash,line,recv,asset) VALUES(?,?,?,?,?,?,?,?,?,?)')
       ->execute([$GLOBALS['EV_FORCE_ID'] ?? null, $v['hash'], $v['type'], $v['pub'], $v['ts'], $v['nonce'], $tok, $v['line'], ev_now(), $asset]);
    return ['ok' => true, 'hash' => $v['hash']];
}

function push_lines(array $lines): array {
    $accepted = []; $rejected = []; $db = db(); $touched = [];
    foreach (array_slice($lines, 0, MAX_PUSH) as $l) {
        if (!is_string($l) || strlen($l) > MAX_LINE_BYTES) { $rejected[] = ['err' => 'oversize']; continue; }
        $r = ingest_one($l);
        if ($r['ok']) { $accepted[] = $r['hash']; $touched[$r['ledger']] = 1; continue; }
        if (!empty($r['orphan'])) {
            try { $db->prepare('INSERT OR IGNORE INTO orphans(line,ts) VALUES(?,?)')->execute([$l, time()]); } catch (Throwable $e) {}
            continue;
        }
        if (empty($r['dup'])) $rejected[] = ['err' => $r['err'], 'line' => substr($l, 0, 80), 'hash' => hash('sha256', trim($l))];
    }
    for ($pass = 0; $pass < 4; $pass++) {
        $rows = $db->query('SELECT id,line FROM orphans ORDER BY id LIMIT 400')->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) break;
        $progress = false;
        foreach ($rows as $row) {
            $r = ingest_one($row['line']);
            if ($r['ok']) { $accepted[] = $r['hash']; $touched[$r['ledger']] = 1; $db->prepare('DELETE FROM orphans WHERE id=?')->execute([$row['id']]); $progress = true; }
            elseif (empty($r['orphan']) && empty($r['dup'])) { $db->prepare('DELETE FROM orphans WHERE id=?')->execute([$row['id']]); }
        }
        if (!$progress) break;
    }
    $db->exec('DELETE FROM orphans WHERE ts < ' . (time() - 86400));
    foreach (array_keys($touched) as $L) in_ledger((string)$L, fn() => maybe_checkpoint());
    return ['accepted' => $accepted, 'rejected' => $rejected];
}

/* ---------------------------------------------------------------- checkpoints (ledger trimming)
   Every CHECKPOINT_EVERY lines the server freezes the full state (every coin with owner/amount/
   spent, every vote) at line id L, plus a running chain hash over all lines 1..L, and signs
   "EVOTE-CHECKPOINT|1|L|count|head|state_hash|created" with the issuer key. Browsers load the
   newest snapshot + only the lines after L, so their storage no longer grows with history. */
function chain_head_to(int $upto): array {
    $db = db();
    $id = (int)(lmeta_get('chain_id') ?? 0); $head = lmeta_get('chain_head') ?? str_repeat('0', 64);
    if ($upto < $id) { $id = 0; $head = str_repeat('0', 64); }    // never happens unless lines were deleted
    $q = $db->prepare('SELECT id, hash FROM lines WHERE id>? AND id<=? ORDER BY id ASC LIMIT 5000');
    for (;;) {
        $q->bindValue(1, $id, PDO::PARAM_INT); $q->bindValue(2, $upto, PDO::PARAM_INT); $q->execute();
        $rows = $q->fetchAll(PDO::FETCH_NUM);
        foreach ($rows as [$lid, $h]) { $head = hash('sha256', $head . $h); $id = (int)$lid; }
        if (count($rows) < 5000) break;
    }
    return [$id, $head];
}
function checkpoint_message(array $c): string {
    $L = (string)($c['ledger'] ?? cur_ledger());   // a token's checkpoint names its ledger, so it can never pass for another one
    if ($L !== '') return implode('|', ['EVOTE-CHECKPOINT', '2', $L, $c['line_id'], $c['count'], $c['head'], $c['state_hash'], $c['created']]);
    return implode('|', ['EVOTE-CHECKPOINT', '1', $c['line_id'], $c['count'], $c['head'], $c['state_hash'], $c['created']]);
}
function checkpoint_build(): ?array {      // the state at the newest line, unsigned (the main site signs it, a follower compares it)
    $db = db();
    $db->beginTransaction();                  // one consistent read of lines + tokens + votes
    try {
        $upto = (int)$db->query('SELECT COALESCE(MAX(id),0) FROM lines')->fetchColumn();
        if ($upto === 0) { $db->rollBack(); return null; }
        $count = (int)$db->query('SELECT COUNT(*) FROM lines WHERE id<=' . $upto)->fetchColumn();
        [$cid, $head] = chain_head_to($upto);
        $owners = []; $oi = function (string $p) use (&$owners) { if (!isset($owners[$p])) $owners[$p] = count($owners); return $owners[$p]; };
        $last = [];
        foreach ($db->query("SELECT token_hash, MAX(id) mid FROM lines WHERE token_hash IS NOT NULL GROUP BY token_hash") as $r) $last[$r['token_hash']] = (int)$r['mid'];
        $lastHash = [];
        if ($last) { $q = $db->query('SELECT id, hash FROM lines WHERE id IN (' . implode(',', array_values($last)) . ')'); foreach ($q as $r) $lastHash[(int)$r['id']] = $r['hash']; }
        $recv = [];
        foreach ($db->query("SELECT DISTINCT token_hash FROM lines WHERE type='SIGNED_TRANSFER'") as $r) $recv[$r['token_hash']] = 1;
        $tokens = [];
        foreach ($db->query('SELECT token_hash, owner_pub, amount, spent, issuer, ts, updated, asset FROM tokens ORDER BY ts, token_hash') as $t)
            $tokens[] = [$t['token_hash'], $oi($t['owner_pub']), (int)$t['amount'], (int)$t['spent'], $oi($t['issuer']), (int)$t['ts'], (int)$t['updated'],
                         $lastHash[$last[$t['token_hash']] ?? 0] ?? '', isset($recv[$t['token_hash']]) ? 1 : 0, (string)($t['asset'] ?? '')];
        $assets = [];
        foreach ($db->query('SELECT * FROM assets ORDER BY ts, asset_id') as $a)
            $assets[] = cur_ledger() === ''
                ? [$a['asset_id'], $oi($a['creator']), $a['symbol'], $a['name'], (int)$a['cap'], $a['fee_mode'] === 'pct' ? asset_fee_amount((int)$a['cap'], (int)$a['fee_arg']) : 0, $a['fee_mode'], $a['fee_arg'], 0, (int)$a['ts'], $a['line_hash'], (int)($a['delisted'] ?? 0)]
                : [$a['asset_id'], $oi($a['creator']), $a['symbol'], $a['name'], (int)$a['cap'], (int)$a['minted'], $a['fee_mode'], $a['fee_arg'], (int)$a['frozen'], (int)$a['ts'], $a['line_hash']];
        $ballots = [];
        foreach ($db->query('SELECT * FROM ballots ORDER BY ts, ballot_id') as $b)
            $ballots[] = [$b['ballot_id'], (string)($b['asset'] ?? ''), $oi($b['creator']), base64_encode($b['question']), $b['options'], (int)$b['closes'], (int)$b['closed'], (int)$b['ts'], $b['line_hash']];
        $bvotes = [];
        foreach ($db->query('SELECT * FROM bvotes ORDER BY ts, ballot_id, token_hash') as $b)
            $bvotes[] = [$b['ballot_id'], $b['token_hash'], base64_encode($b['candidate']), $oi($b['voter_pub']), (int)$b['amount'], (int)$b['ts'], $b['line_hash']];
        $votes = [];
        foreach ($db->query('SELECT v.token_hash, v.candidate, v.voter_pub, v.ts, l.hash FROM votes v LEFT JOIN lines l ON l.token_hash=v.token_hash AND l.type=\'SIGNED_VOTE\' ORDER BY v.ts, v.token_hash') as $v)
            $votes[] = [$v['token_hash'], base64_encode($v['candidate']), $oi($v['voter_pub']), (int)$v['ts'], (string)$v['hash']];
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    $data = json_encode(['v' => 1, 'line_id' => $upto, 'owners' => array_keys($owners), 'tokens' => $tokens, 'votes' => $votes, 'assets' => $assets, 'ballots' => $ballots, 'bvotes' => $bvotes], JSON_UNESCAPED_SLASHES);
    return ['line_id' => $upto, 'count' => $count, 'head' => $head, 'state_hash' => hash('sha256', $data), 'data' => $data, 'cid' => $cid];
}
function make_checkpoint(): ?array {
    if (is_follower()) return null;           // a follower never signs: it serves the main site's checkpoints it has matched
    $b = checkpoint_build(); if (!$b) return null;
    $db = db(); $data = $b['data']; $cid = $b['cid']; $head = $b['head'];
    $c = ['line_id' => $b['line_id'], 'count' => $b['count'], 'head' => $head, 'state_hash' => $b['state_hash'], 'created' => time()];
    $c['sig'] = base64_encode(sodium_crypto_sign_detached(checkpoint_message($c), server_sk_raw()));
    $db->prepare('INSERT OR REPLACE INTO checkpoints(line_id,count,head,state_hash,created,sig,data) VALUES(?,?,?,?,?,?,?)')
       ->execute([$c['line_id'], $c['count'], $c['head'], $c['state_hash'], $c['created'], $c['sig'], gzcompress($data, 6)]);
    lmeta_set('chain_id', (string)$cid); lmeta_set('chain_head', $head);
    $db->exec('DELETE FROM checkpoints WHERE line_id NOT IN (SELECT line_id FROM checkpoints ORDER BY line_id DESC LIMIT ' . CHECKPOINTS_KEEP . ')');
    return $c;
}
function maybe_checkpoint(): void {
    if (is_follower()) return;
    try {
        $last = (int)db()->query('SELECT COALESCE(MAX(line_id),0) FROM checkpoints')->fetchColumn();
        $max = (int)db()->query('SELECT COALESCE(MAX(id),0) FROM lines')->fetchColumn();
        if ($max - $last >= CHECKPOINT_EVERY) make_checkpoint();
    } catch (Throwable $e) { /* a missing issuer key must never block ingest */ }
}
function checkpoint_meta(): ?array {
    $r = db()->query('SELECT line_id, count, head, state_hash, created, sig FROM checkpoints ORDER BY line_id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    return $r ? ['line_id' => (int)$r['line_id'], 'count' => (int)$r['count'], 'head' => $r['head'], 'state_hash' => $r['state_hash'], 'created' => (int)$r['created'], 'sig' => $r['sig']] + (cur_ledger() !== '' ? ['ledger' => cur_ledger()] : []) : null;
}
/* Redeem a voucher / raw tx lines: push them, then report each spend and the weight
   that actually landed per recipient. Only spends accepted by THIS call count as
   "deposited", so redeeming the same voucher twice never credits twice. */
function redeem_lines(array $lines, int $spends = 0): array {
    $lines = array_values(array_filter(array_map(fn($l) => trim((string)$l), $lines), fn($l) => $l !== ''));
    $tail = $spends > 0 ? array_slice($lines, -$spends) : $lines;
    $before = [];
    $q = db()->prepare('SELECT 1 FROM lines WHERE hash=?');
    foreach ($tail as $l) { $q->execute([hash('sha256', $l)]); $before[hash('sha256', $l)] = (bool)$q->fetchColumn(); }
    $r = push_lines($lines);
    $acc = array_flip($r['accepted']);
    $rej = [];
    foreach ($r['rejected'] as $x) if (isset($x['hash'])) $rej[$x['hash']] = $x['err'];
    $items = []; $deposited = [];
    foreach ($tail as $l) {
        $v = parse_line($l);
        if (!$v) { $items[] = ['status' => 'rejected', 'err' => 'bad signature', 'line' => substr($l, 0, 80)]; continue; }
        if ($v['type'] !== 'SIGNED_TRANSFER' && $v['type'] !== 'SIGNED_VOTE') continue;
        $tok = $v['type'] === 'SIGNED_TRANSFER' ? $v['p'][5] : $v['p'][6];
        $it = ['hash' => $v['hash'], 'type' => $v['type'] === 'SIGNED_TRANSFER' ? 'transfer' : 'vote', 'coin' => $tok, 'from' => $v['pub']];
        if ($v['type'] === 'SIGNED_TRANSFER') { $it['to'] = $v['p'][6]; $it['amount'] = (int)$v['p'][7]; $it['expires'] = (int)$v['p'][8]; }
        if (isset($acc[$v['hash']])) {
            $t = coin_find($tok);
            $it['status'] = 'deposited';
            if ($t && $t['asset'] !== null) {                  // a user-token coin: reported apart, never counted as EVOTE weight
                $a = asset_row($t['asset']); $it['asset'] = $t['asset']; $it['symbol'] = $a['symbol'] ?? '';
                $it['status'] = 'token_received'; $items[] = $it; continue;
            }
            if ($it['type'] === 'transfer') {
                if ($t && $t['owner_pub'] === $it['to'] && (int)$t['spent'] === 0) $deposited[$it['to']] = ($deposited[$it['to']] ?? 0) + (int)$t['amount'];
                else $it['status'] = 'moved';   // accepted, but the coin was passed on again in the same batch
            } else $it['status'] = 'voted';
        } elseif (!empty($before[$v['hash']])) $it['status'] = 'already_redeemed';
        elseif (isset($rej[$v['hash']])) { $it['status'] = 'rejected'; $it['err'] = $rej[$v['hash']]; }
        else {
            $q->execute([$v['hash']]);
            if ($q->fetchColumn()) $it['status'] = 'already_redeemed';
            else { $it['status'] = 'pending'; $it['err'] = 'coin history missing on this server - include the provenance lines'; }
        }
        $items[] = $it;
    }
    return ['deposited' => $deposited, 'weight' => array_sum($deposited), 'items' => $items,
            'accepted' => count($r['accepted']), 'rejected' => $r['rejected']];
}
function balance_of(string $pub): array {
    // 'coins' / 'count' / 'weight' are EVOTE only (sites pay out of these); user tokens are listed under 'tokens'
    $rows = db_main()->prepare('SELECT t.token_hash,t.amount,t.issuer,t.updated,t.asset,NULL symbol FROM tokens t WHERE t.owner_pub=? AND t.spent=0 ORDER BY t.updated DESC');
    $rows->execute([$pub]); $all = $rows->fetchAll(PDO::FETCH_ASSOC);
    $h = db_main()->prepare('SELECT h.asset, a.symbol FROM holder_home h JOIN assets a ON a.asset_id=h.asset WHERE h.pub=? AND a.removed=0'); $h->execute([$pub]);
    foreach ($h->fetchAll(PDO::FETCH_ASSOC) as $x)          // each token ledger this address has held coins on
        foreach (in_ledger($x['asset'], function () use ($pub) { $q = db()->prepare('SELECT token_hash,amount,issuer,updated,asset FROM tokens WHERE owner_pub=? AND spent=0 ORDER BY updated DESC'); $q->execute([$pub]); return $q->fetchAll(PDO::FETCH_ASSOC); }) as $r)
            $all[] = $r + ['symbol' => $x['symbol']];
    $coins = []; $toks = [];
    foreach ($all as $r) {
        $c = ['hash' => $r['token_hash'], 'amount' => (int)$r['amount'], 'issuer' => $r['issuer'], 'updated' => (int)$r['updated']];
        if ($r['asset'] === null) { $coins[] = $c; continue; }
        $k = $r['asset'];
        if (!isset($toks[$k])) $toks[$k] = ['id' => $k, 'symbol' => (string)$r['symbol'], 'amount' => 0, 'coins' => []];
        $toks[$k]['amount'] += $c['amount']; $toks[$k]['coins'][] = $c;
    }
    return ['address' => $pub, 'coins' => $coins, 'count' => count($coins), 'weight' => array_sum(array_column($coins, 'amount')), 'tokens' => array_values($toks)];
}
function pull_lines(int $since, int $limit = 400, ?array $assets = null): array {
    if ($assets === null) {
        $q = db()->prepare('SELECT id,line,recv FROM lines WHERE id>? ORDER BY id ASC LIMIT ?');
        $q->bindValue(1, $since, PDO::PARAM_INT); $q->bindValue(2, $limit, PDO::PARAM_INT);
    } else {                                    // only EVOTE lines + the lines of the tokens this client carries
        $assets = array_values(array_filter(array_slice($assets, 0, 50), fn($a) => is_string($a) && preg_match('/^[0-9a-f]{64}$/', $a)));
        $in = $assets ? ' OR asset IN (' . implode(',', array_fill(0, count($assets), '?')) . ')' : '';
        $q = db()->prepare("SELECT id,line,recv FROM lines WHERE id>? AND (asset IS NULL$in) ORDER BY id ASC LIMIT ?");
        $i = 1; $q->bindValue($i++, $since, PDO::PARAM_INT); foreach ($assets as $a) $q->bindValue($i++, $a); $q->bindValue($i, $limit, PDO::PARAM_INT);
    }
    $q->execute();
    $out = []; $last = $since;
    foreach ($q as $r) { $out[] = ['id' => (int)$r['id'], 'line' => $r['line'], 'recv' => (int)$r['recv']]; $last = (int)$r['id']; }
    return ['lines' => $out, 'last' => $last, 'total' => (int)db()->query('SELECT COUNT(*) FROM lines')->fetchColumn(), 'ledger' => cur_ledger()];
}
function counts(): array {
    $d = db();
    return ['lines' => (int)$d->query('SELECT COUNT(*) FROM lines')->fetchColumn(),
            'tokens' => (int)$d->query('SELECT COUNT(*) FROM tokens')->fetchColumn(),
            'votes' => (int)$d->query('SELECT COUNT(*) FROM votes')->fetchColumn(),
            'spent' => (int)$d->query('SELECT COUNT(*) FROM tokens WHERE spent=1')->fetchColumn(),
            'conflicts' => (int)$d->query('SELECT COUNT(*) FROM conflicts')->fetchColumn()];
}
function mint(string $sk, string $to, int $count, int $amount): array {
    $lines = [];
    for ($i = 0; $i < $count; $i++) {
        $tok = hash('sha256', base64_encode(random_bytes(32)));
        $lines[] = make_line_with($sk, server_pub(), 'SIGNED_ISSUE', [$tok, $to, (string)$amount]);
    }
    return $lines;
}
function seed_demo(int $voters = 6, int $coinsEach = 5): int {
    $names = ['ada.lovelace', 'grace.hopper', 'alan.turing', 'margaret.hamilton', 'katherine.j', 'satoshi.n', 'radia.perlman', 'barbara.liskov'];
    $opts = ballot()['options'];
    $sk = server_sk_raw();
    $people = []; $issueLines = [];
    for ($i = 0; $i < $voters; $i++) {
        $kp = sodium_crypto_sign_keypair();
        $pub = pub_id_from_raw(sodium_crypto_sign_publickey($kp));
        label_set($pub, $names[$i % count($names)]);
        $people[] = ['sk' => sodium_crypto_sign_secretkey($kp), 'pub' => $pub, 'tokens' => []];
        for ($c = 0; $c < $coinsEach; $c++) {
            $tok = hash('sha256', base64_encode(random_bytes(32)));
            $people[$i]['tokens'][] = $tok;
            $issueLines[] = make_line_with($sk, server_pub(), 'SIGNED_ISSUE', [$tok, $pub, '1']);
        }
    }
    push_lines($issueLines);
    $acts = [];
    foreach ($people as $i => $p) {
        $n = count($p['tokens']);
        for ($c = 0; $c < $n; $c++) {
            $roll = mt_rand(0, 99);
            if ($roll < 62) {
                $opt = $opts[mt_rand(0, count($opts) - 1)];
                $acts[] = make_line_with($p['sk'], $p['pub'], 'SIGNED_VOTE', [base64_encode($opt), $p['tokens'][$c]]);
            } elseif ($roll < 74) {
                $to = $people[($i + 1) % count($people)]['pub'];
                $acts[] = make_line_with($p['sk'], $p['pub'], 'SIGNED_TRANSFER', [$p['tokens'][$c], $to, '1', (string)(time() + 86400)]);
            }
        }
    }
    push_lines($acts);
    return count($issueLines) + count($acts);
}
function server_sk_raw(): string {
    $seed = issuer_seed_get();
    if ($seed !== null) return sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($seed));
    throw new RuntimeException('issuer key unavailable');
}

/* ---------------------------------------------------------------- http plumbing */

function out(array $a, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json'); header('Cache-Control: no-store');
    echo json_encode($a); exit;
}
function body(): array { $j = json_decode((string)file_get_contents('php://input'), true); return is_array($j) ? $j : []; }
function same_origin(): bool {
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    foreach (['HTTP_ORIGIN', 'HTTP_REFERER'] as $h) {
        if (!empty($_SERVER[$h])) {
            $p = parse_url((string)$_SERVER[$h]);
            if (($p['host'] ?? '') !== '' && strtolower($p['host'] . (isset($p['port']) ? ':' . $p['port'] : '')) !== $host) return false;
        }
    }
    return true;
}
/* Admin password attempt limiter: ADMIN_MAX_FAILS wrong passwords from one IP within
   ADMIN_LOCK_SEC lock that IP out of the admin until ADMIN_LOCK_SEC after its last miss.
   A correct login clears the count. Behind a proxy/CDN every visitor shares the proxy's IP. */
function admin_ip(): string { return (string)($_SERVER['REMOTE_ADDR'] ?? ''); }
function admin_wait(): int {
    $db = db(); $db->prepare('DELETE FROM admin_fails WHERE ts<?')->execute([time() - ADMIN_LOCK_SEC]);
    $q = $db->prepare('SELECT COUNT(*), MAX(ts) FROM admin_fails WHERE ip=?'); $q->execute([admin_ip()]);
    [$n, $last] = $q->fetch(PDO::FETCH_NUM);
    return (int)$n >= ADMIN_MAX_FAILS ? max(1, (int)$last + ADMIN_LOCK_SEC - time()) : 0;
}
function admin_fail(): void { db()->prepare('INSERT INTO admin_fails(ip,ts) VALUES(?,?)')->execute([admin_ip(), time()]); }
function admin_clear(): void { db()->prepare('DELETE FROM admin_fails WHERE ip=?')->execute([admin_ip()]); }
function admin_token(): string { return (string)($_SERVER['HTTP_X_ADMIN_TOKEN'] ?? ''); }
function admin_ok(): bool {
    $h = meta_get('admin_hash'); $t = admin_token(); if (!$h || $t === '') return false;
    if (preg_match('/^[0-9a-f]{64}$/', $h)) {             // pre-fix install: plain sha256, upgrade on success
        if (!hash_equals($h, hash('sha256', $t))) return false;
        meta_set('admin_hash', sodium_crypto_pwhash_str($t, SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE, SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE));
        return true;
    }
    return sodium_crypto_pwhash_str_verify($h, $t);
}

/* ---------------------------------------------------------------- CLI */

if (PHP_SAPI === 'cli') {
    $cmd = $argv[1] ?? 'help';
    try {
        if ($cmd === 'id') { echo server_pub() ?: "(not installed)\n"; }
        elseif ($cmd === 'checkpoint') { $c = make_checkpoint(); echo $c ? "checkpoint at line {$c['line_id']} ({$c['count']} lines)\n" : "nothing to checkpoint\n"; }
        elseif ($cmd === 'export') { $s = 0; for (;;) { $r = pull_lines($s, 500); foreach ($r['lines'] as $l) echo $l['line'], "\n"; $s = $r['last']; if (count($r['lines']) < 500) break; } }
        elseif ($cmd === 'follow') {          // follower: pull + check now (cron: every minute or so)
            if (!is_follower()) { echo "this site is not a follower (set FOLLOW_URL at the top of the file)\n"; exit(1); }
            $r = follow_sync(50); echo json_encode(follow_status(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n"; exit(empty($r['alarm']) && empty($r['error']) ? 0 : 2);
        }
        elseif ($cmd === 'follow-reset') { $s = follow_state(); unset($s['alarm'], $s['error']); follow_save($s); echo "follower alarm cleared - it checks again on the next pull\n"; }
        elseif ($cmd === 'reset-admin') { db()->exec("DELETE FROM meta WHERE k IN ('admin_hash','seed_salt','seed_nonce','seed_ct','seed_plain_demo')"); @unlink(KEY_FILE); echo "admin cleared — reopen the page to install again\n"; }
        else echo "EVOTE v2\n  php evote.php id\n  php evote.php export > ledger.txt\n  php evote.php reset-admin\n  php evote.php follow        (follower: pull + check now)\n  php evote.php follow-reset  (follower: clear a stop and check again)\n";
    } catch (Throwable $e) { fwrite(STDERR, 'error: ' . $e->getMessage() . "\n"); exit(1); }
    exit(0);
}


/* ---------------------------------------------------------------- follower mode
   A follower keeps its own copy of a main site's ledger. It pulls every line in the main site's order and
   checks each one itself with the same rules as the main site (signatures, nonces, coin owner, double
   spending, amounts, supply caps, frozen tokens, one vote per coin per round...), keeping the same line
   numbers. At every signed checkpoint of the main site it recomputes the whole state itself and only
   serves that checkpoint to wallets when its own state is identical. Site settings that are not on the
   ledger (who may issue coins, the main ballot's options / closed state, token fee rates) and the time a
   line arrived come from the main site. Wallets use a follower like the main site: reads are answered
   here, new lines are passed on to the main site. If the main site is gone for good, its owner can turn
   the follower into the main site with the issuer key (promote). */
function follow_url(): string {
    if (meta_get('follow_promoted') === '1') return '';
    return FOLLOW_URL !== '' ? FOLLOW_URL : (string)(meta_get('follow_url') ?? '');
}
function is_follower(): bool { return follow_url() !== ''; }
function ev_now(): int { return $GLOBALS['EV_NOW'] ?? time(); }
function ev_trusted(): bool { return !empty($GLOBALS['EV_TRUST']); }
function follow_state(): array { return json_decode((string)(meta_get('follow_state') ?? ''), true) ?: []; }
function follow_save(array $s): void { meta_set('follow_state', json_encode($s, JSON_UNESCAPED_SLASHES)); }
function follow_call(string $action, array $body = [], int $timeout = 15, ?string $url = null): array {
    $url = $url ?? follow_url();
    $url .= (strpos($url, '?') === false ? '?' : '&') . 'action=' . rawurlencode($action);
    $json = json_encode((object)$body, JSON_UNESCAPED_SLASHES); $err = ''; $code = 0;
    if (function_exists('curl_init')) {
        $c = curl_init($url);
        curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $json, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'], CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(8, $timeout), CURLOPT_FOLLOWLOCATION => false, CURLOPT_USERAGENT => 'EVOTE-follower/1']);
        $raw = curl_exec($c); $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE); $err = curl_error($c); curl_close($c);
    } else {
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'content' => $json, 'timeout' => $timeout, 'ignore_errors' => true, 'follow_location' => 0,
            'header' => "Content-Type: application/json\r\nAccept: application/json\r\nUser-Agent: EVOTE-follower/1\r\n"]]);
        $raw = @file_get_contents($url, false, $ctx);
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\b/', $http_response_header[0], $m)) $code = (int)$m[1];
    }
    if ($raw === false || $raw === '') throw new RuntimeException('the main site can\'t be reached' . ($err !== '' ? " ($err)" : ''));
    $j = json_decode((string)$raw, true);
    if (!is_array($j)) throw new RuntimeException("the main site answered (HTTP $code) with something that isn't EVOTE data - check the address" . ($code >= 300 && $code < 400 ? ' (it redirects: use the final https address)' : ''));
    $j['_http'] = $code;
    return $j;
}
function follow_mirror(array $boot): void {          // site settings that are not on the ledger: shown here like on the main site
    $db = db(); $db->beginTransaction();
    try {
        $db->exec('DELETE FROM issuers');
        $q = $db->prepare('INSERT OR IGNORE INTO issuers(pub,label,added) VALUES(?,?,?)');
        foreach ((array)($boot['issuers'] ?? []) as $i) if (is_array($i) && is_string($i['pub'] ?? null)) $q->execute([$i['pub'], (string)($i['label'] ?? ''), time()]);
        foreach ((array)($boot['labels'] ?? []) as $p => $l) if (is_string($p) && is_string($l)) label_set($p, $l);
        if (is_array($boot['ballot'] ?? null)) meta_set('ballot', json_encode($boot['ballot']));
        if (is_array($boot['tokenFees'] ?? null) && defined('ASSET_FEE_PCT')) {
            $f = $boot['tokenFees'];
            meta_set('asset_fee_pct', (string)(int)($f['pct'] ?? ASSET_FEE_PCT)); meta_set('asset_flat_fee', (string)(int)($f['flat'] ?? ASSET_FLAT_FEE));
            meta_set('asset_modes', implode(',', array_intersect(['pct', 'flat'], (array)($f['modes'] ?? ['pct', 'flat']))));
        }
        meta_set('faucet', '0');
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
}
function follow_last_id(): int { return (int)db()->query('SELECT COALESCE(MAX(id),0) FROM lines')->fetchColumn(); }
// compare our own state with one of the main site's signed checkpoints, taken when we are exactly at its line
function follow_check_checkpoint(array $c): ?string {
    $msg = checkpoint_message($c); $sig = base64_decode((string)($c['sig'] ?? ''), true); $raw = raw_from_pub_id(server_pub());
    if ($raw === null || $sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES || !sodium_crypto_sign_verify_detached($sig, $msg, $raw))
        return 'the checkpoint is not signed by the main site\'s issuer key';
    $b = checkpoint_build();
    if (!$b || $b['line_id'] !== (int)$c['line_id']) return 'not at the checkpoint\'s line';
    if ($b['count'] !== (int)$c['count']) return "a different number of lines (here {$b['count']}, main site {$c['count']})";
    if ($b['head'] !== $c['head']) return 'a different chain of lines (the line hashes up to it differ)';
    if ($b['state_hash'] !== $c['state_hash']) return 'a different state (coins, owners, votes or tokens differ)';
    $db = db();                               // identical: keep it, wallets here start from it (same bytes the main site signed)
    $db->prepare('INSERT OR REPLACE INTO checkpoints(line_id,count,head,state_hash,created,sig,data) VALUES(?,?,?,?,?,?,?)')
       ->execute([(int)$c['line_id'], (int)$c['count'], $c['head'], $c['state_hash'], (int)$c['created'], $c['sig'], gzcompress($b['data'], 6)]);
    lmeta_set('chain_id', (string)$b['cid']); lmeta_set('chain_head', $b['head']);
    $db->exec('DELETE FROM checkpoints WHERE line_id NOT IN (SELECT line_id FROM checkpoints ORDER BY line_id DESC LIMIT ' . CHECKPOINTS_KEEP . ')');
    return null;
}
/* one ledger (the current one): compare at the main site's checkpoints, pull its lines with the main site's numbers.
   Returns false when it stopped on something (the alarm is in $s). */
function follow_one(array &$s, float $t0, float $budget, int &$added): bool {
    $L = cur_ledger(); $tag = $L === '' ? '' : " (token ledger " . substr($L, 0, 12) . ")";
    $vref = $L === '' ? ($s['verified'] ?? 0) : ($s['lv'][$L] ?? 0); $verified = (int)$vref;
    $cps = [];                                // the main site's signed checkpoints for this ledger, oldest first
    try { $r = follow_call('checkpoints', $L === '' ? [] : ['ledger' => $L], 10); if (!empty($r['ok'])) $cps = (array)$r['checkpoints']; } catch (Throwable $e) {}
    if ($L === '' && !$cps && is_array($s['_boot']['checkpoint'] ?? null)) $cps = [$s['_boot']['checkpoint']];
    usort($cps, fn($a, $b) => (int)$a['line_id'] <=> (int)$b['line_id']);
    $last = follow_last_id();
    foreach ($cps as $c) if ((int)$c['line_id'] < $last && (int)$c['line_id'] > $verified) { $s['missed'] = (int)($s['missed'] ?? 0) + 1; $verified = (int)$c['line_id']; }
    $save = function () use (&$s, &$verified, $L) { if ($L === '') $s['verified'] = $verified; else $s['lv'][$L] = $verified; };
    $save();
    for (;;) {
        $target = null;                       // the next checkpoint to compare at
        foreach ($cps as $c) if ((int)$c['line_id'] > $verified) { $target = $c; break; }
        if ($target && (int)$target['line_id'] === $last) {
            $why = follow_check_checkpoint($target);
            if ($why !== null) { $s['alarm'] = ['kind' => 'checkpoint', 'at' => time(), 'line' => $last, 'ledger' => $L, 'err' => "at the main site's checkpoint (line $last$tag) this copy has $why"]; $save(); return false; }
            $verified = $last; $save(); $s['cp_ok'] = (int)($s['cp_ok'] ?? 0) + 1; $s['cp_at'] = time();
            continue;
        }
        if (microtime(true) - $t0 > $budget) break;
        $r = follow_call('pull', ['since' => $last] + ($L === '' ? [] : ['ledger' => $L]), 20);
        if (empty($r['ok'])) throw new RuntimeException('the main site refused to send lines' . $tag . ': ' . (string)($r['err'] ?? '?'));
        $lines = (array)($r['lines'] ?? []);
        if (!$lines) break;
        $stop = false;
        foreach ($lines as $l) {
            $id = (int)($l['id'] ?? 0); $line = (string)($l['line'] ?? '');
            if ($id <= $last) continue;
            if ($target && $id > (int)$target['line_id']) break;          // compare at the checkpoint first
            $GLOBALS['EV_FORCE_ID'] = $id; $GLOBALS['EV_NOW'] = (int)($l['recv'] ?? 0) ?: time(); $GLOBALS['EV_TRUST'] = true;
            try { $res = strlen($line) > MAX_LINE_BYTES ? ['ok' => false, 'err' => 'oversize'] : ingest_one_here($line); }
            finally { unset($GLOBALS['EV_FORCE_ID'], $GLOBALS['EV_NOW'], $GLOBALS['EV_TRUST']); }
            if ($res['ok']) { $v = parse_line($line); if ($v) after_ingest($L, $v); }
            elseif (!empty($res['dup'])) {        // already here under that number (a token's first line, made when its creation arrived)
                $q = db()->prepare('SELECT id FROM lines WHERE hash=?'); $q->execute([hash('sha256', trim($line))]); $have = (int)$q->fetchColumn(); $q->closeCursor();
                if ($have === $id) $res = ['ok' => true];
            }
            if (!$res['ok']) {
                $s['alarm'] = ['kind' => 'line', 'at' => time(), 'line' => $id, 'ledger' => $L, 'hash' => hash('sha256', trim($line)),
                               'err' => "the main site's line $id$tag is refused here: " . $res['err']];
                $stop = true; break;
            }
            unset($s['alarm']); $last = $id; $added++;
            if (microtime(true) - $t0 > $budget) { $stop = true; break; }
        }
        if ($stop) { $save(); return empty($s['alarm']); }
        // a short batch = caught up, unless we stopped exactly on a checkpoint that still has to be compared
        if (count($lines) < 400 && !($target && (int)$target['line_id'] === $last)) break;
    }
    $save();
    return true;
}
function follow_sync(float $budget): array {
    if (!is_follower()) return ['ok' => false, 'err' => 'not a follower'];
    if (!is_dir(DATA_DIR)) db();
    $lock = @fopen(DATA_DIR . '/follow.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return ['ok' => true, 'busy' => true];   // another visitor is already pulling
    $t0 = microtime(true); $s = follow_state(); $added = 0;
    $s['tried'] = time(); unset($s['error']);
    try {
        if (!empty($s['alarm']) && ($s['alarm']['kind'] ?? '') !== 'line') { follow_save($s); return ['ok' => false, 'alarm' => $s['alarm']]; }
        $boot = follow_call('boot', [], 10);
        if (empty($boot['ok']) || empty($boot['installed']) || empty($boot['serverPub'])) throw new RuntimeException('the main site is not an installed EVOTE site');
        if (server_pub() === '') meta_set('server_pub', (string)$boot['serverPub']);
        if (!hash_equals(server_pub(), (string)$boot['serverPub'])) {
            $s['alarm'] = ['kind' => 'key', 'at' => time(), 'err' => 'the main site now has a different issuer key - it is not the ledger this site has been following'];
            follow_save($s); return ['ok' => false, 'alarm' => $s['alarm']];
        }
        follow_mirror($boot);
        $s['main_lines'] = (int)($boot['counts']['lines'] ?? 0);
        $s['_boot'] = ['checkpoint' => $boot['checkpoint'] ?? null];
        // the EVOTE ledger first (it holds the token registry), then each token's own ledger, taking turns
        $ok = in_ledger('', function () use (&$s, $t0, $budget, &$added) { return follow_one($s, $t0, $budget, $added); });
        if ($ok) {
            $ids = db_main()->query('SELECT asset_id FROM assets WHERE removed=0 ORDER BY ts, asset_id')->fetchAll(PDO::FETCH_COLUMN);
            $n = count($ids); $start = $n ? ((int)($s['lnext'] ?? 0)) % $n : 0;
            for ($k = 0; $k < $n; $k++) {
                $aid = $ids[($start + $k) % $n];
                if (microtime(true) - $t0 > $budget) { $s['lnext'] = ($start + $k) % $n; break; }
                if (!in_ledger($aid, function () use (&$s, $t0, $budget, &$added) { return follow_one($s, $t0, $budget, $added); })) break;
                $s['lnext'] = ($start + $k + 1) % max(1, $n);
            }
            $s['token_ledgers'] = $n;
        }
        unset($s['_boot']);
        $s['ok_at'] = time();
    } catch (Throwable $e) {
        $s['error'] = $e->getMessage(); unset($s['_boot']);
    } finally {
        follow_save($s);
        flock($lock, LOCK_UN); fclose($lock);
    }
    return ['ok' => empty($s['error']) && empty($s['alarm']), 'added' => $added, 'error' => $s['error'] ?? null, 'alarm' => $s['alarm'] ?? null];
}
function follow_status(): array {
    $s = follow_state(); $here = (int)db()->query('SELECT COUNT(*) FROM lines')->fetchColumn();
    return ['follower' => is_follower(), 'following' => follow_url(), 'promoted' => meta_get('follow_promoted') === '1',
            'lines' => $here, 'main_lines' => $s['main_lines'] ?? null, 'behind' => isset($s['main_lines']) ? max(0, (int)$s['main_lines'] - $here) : null,
            'last_line' => follow_last_id(), 'last_ok' => (int)($s['ok_at'] ?? 0), 'last_try' => (int)($s['tried'] ?? 0),
            'checkpoint_matched' => (int)($s['verified'] ?? 0), 'checkpoints_matched' => (int)($s['cp_ok'] ?? 0), 'checkpoints_missed' => (int)($s['missed'] ?? 0),
            'alarm' => $s['alarm'] ?? null, 'error' => $s['error'] ?? null, 'every' => FOLLOW_EVERY, 'token_ledgers' => (int)($s['token_ledgers'] ?? 0)];
}
// the issuer key as pasted: the SEED=... line of issuer-key.php (or the whole file), base64 or 64 hex characters
function follow_seed_from(string $t): ?string {
    $t = trim($t);
    if (preg_match('/SEED=([A-Za-z0-9+\/=]+)/', $t, $m)) $t = $m[1];
    if (preg_match('/^[0-9a-fA-F]{64}$/', $t)) return hex2bin($t);
    $b = base64_decode($t, true);
    return ($b !== false && strlen($b) === 32) ? $b : null;
}
// on a follower: writes go to the main site, reads are answered here after a short catch-up
function follow_route(string $action, array $in): void {
    if ($action === 'push' || $action === 'redeem') {
        try { $r = follow_call($action, $in, 30); }
        catch (Throwable $e) { out(['ok' => false, 'err' => 'this site follows ' . follow_url() . ', which can\'t be reached right now: ' . $e->getMessage()], 502); }
        $code = (int)($r['_http'] ?? 200); unset($r['_http']);
        if (!empty($r['ok'])) {
            try { follow_sync(3); } catch (Throwable $e) {}
            if ($action === 'push') $r['last'] = follow_last_id();
            $r['via'] = 'main site';
        }
        out($r, $code >= 200 && $code < 600 ? $code : 502);
    }
    if ($action === 'claim') out(['ok' => false, 'err' => 'free coins come from the main site: ' . follow_url()], 409);
    if ($action === 'install') out(['ok' => false, 'err' => 'this site follows ' . follow_url() . ' - there is nothing to install'], 409);
    if ($action === 'admin') out(['ok' => false, 'err' => 'this site is a follower - use the main site\'s admin (or take over with the issuer key)'], 409);
    if ($action === 'follow' || $action === 'promote' || $action === 'sig') return;
    $s = follow_state();
    if (time() - (int)($s['tried'] ?? 0) >= FOLLOW_EVERY) { try { follow_sync(FOLLOW_BUDGET); } catch (Throwable $e) {} }
}

function req_ledger(array $in): string {
    $L = (string)($in['ledger'] ?? '');
    if ($L === '') return '';
    if (!preg_match('/^[0-9a-f]{64}$/', $L)) out(['ok' => false, 'err' => 'ledger: a token id'], 400);
    $q = db_main()->prepare('SELECT removed FROM assets WHERE asset_id=?'); $q->execute([$L]); $r = $q->fetch(PDO::FETCH_ASSOC); $q->closeCursor();
    if (!$r) out(['ok' => false, 'err' => 'no such token ledger'], 404);
    if ((int)$r['removed']) out(['ok' => false, 'err' => 'this token was delisted and its ledger removed'], 410);
    return $L;
}
/* One-time move from the shared ledger (parts 11-13) to one ledger per token. Deterministic, so a follower that
   upgrades on its own ends up with the same line numbers as its main site. Any refusal = nothing changes. */
function ledgers_upgrade(): void {
    if (meta_get('ledgers_v') === '2' || meta_get('server_pub') === null) return;
    if (meta_get('ledgers_error') !== null && empty($GLOBALS['EV_FORCE_UPGRADE'])) return;   // failed once: the admin retries (op ledgers_upgrade)
    $lock = @fopen(DATA_DIR . '/ledgers-upgrade.lock', 'c');
    if (!$lock) return;
    flock($lock, LOCK_EX);
    try {
        if (meta_get('ledgers_v') === '2') return;
        $m = db_main();
        // only a database written by parts 11-13 has token lines / token coins in the EVOTE tables; anything else just gets the mark
        $old = (int)$m->query("SELECT COUNT(*) FROM lines WHERE asset IS NOT NULL AND type NOT IN ('SIGNED_ASSET','SIGNED_ASSET_DELIST')")->fetchColumn()
             + (int)$m->query('SELECT COUNT(*) FROM tokens WHERE asset IS NOT NULL')->fetchColumn();
        if ($old === 0) { meta_set('ledgers_v', '2'); if (meta_get('ledger_epoch') === null) meta_set('ledger_epoch', (string)time()); return; }
        $assets = $m->query('SELECT asset_id FROM assets ORDER BY ts, asset_id')->fetchAll(PDO::FETCH_COLUMN);
        @set_time_limit(600);
        $bak = DATA_DIR . '/backup-before-ledgers-' . date('Ymd-His') . '.sqlite';
        $m->exec('VACUUM INTO ' . $m->quote($bak));
        $made = []; $GLOBALS['EV_MIGRATE'] = true;
        try {
            foreach ($assets as $aid) {
                foreach (['', '-wal', '-shm'] as $x) @unlink(ledger_file($aid) . $x);
                $made[] = $aid;
                ledger_genesis($aid);
                $q = $m->prepare("SELECT line, recv FROM lines WHERE asset=? AND type NOT IN ('SIGNED_ASSET','SIGNED_ASSET_DELIST') ORDER BY id"); $q->execute([$aid]);
                $rows = $q->fetchAll(PDO::FETCH_ASSOC);
                in_ledger($aid, function () use ($rows, $aid) {
                    $db = db(); $db->beginTransaction();
                    try {
                        foreach ($rows as $r) {
                            $GLOBALS['EV_NOW'] = (int)$r['recv']; $GLOBALS['EV_TRUST'] = true;
                            try { $x = ingest_one_here($r['line']); } finally { unset($GLOBALS['EV_NOW'], $GLOBALS['EV_TRUST']); }
                            if (!$x['ok']) throw new RuntimeException("token $aid: line " . substr(hash('sha256', trim($r['line'])), 0, 12) . ' refused: ' . $x['err']);
                        }
                        $db->commit();
                    } catch (Throwable $e) { $db->rollBack(); throw $e; }
                });
            }
        } catch (Throwable $e) {
            foreach ($made as $aid) { db_ledger_close($aid); foreach (['', '-wal', '-shm'] as $x) @unlink(ledger_file($aid) . $x); }
            meta_set('ledgers_error', $e->getMessage());
            return;
        } finally { unset($GLOBALS['EV_MIGRATE']); }
        $m->beginTransaction();
        try {
            foreach ($assets as $aid) {
                $m->prepare("DELETE FROM lines WHERE asset=? AND type NOT IN ('SIGNED_ASSET','SIGNED_ASSET_DELIST')")->execute([$aid]);
                $m->prepare('DELETE FROM bvotes WHERE ballot_id IN (SELECT ballot_id FROM ballots WHERE asset=?)')->execute([$aid]);
                $m->prepare('DELETE FROM ballots WHERE asset=?')->execute([$aid]);
                $m->prepare('DELETE FROM tokens WHERE asset=?')->execute([$aid]);
                $st = in_ledger($aid, fn() => ['c' => db()->query('SELECT token_hash, owner_pub FROM tokens')->fetchAll(PDO::FETCH_NUM),
                                               'b' => db()->query('SELECT ballot_id, ts FROM ballots')->fetchAll(PDO::FETCH_NUM),
                                               'a' => asset_row($aid)]);
                foreach ($st['c'] as [$h, $o]) { $m->prepare('INSERT OR IGNORE INTO coin_home(token_hash,asset) VALUES(?,?)')->execute([$h, $aid]);
                                                 $m->prepare('INSERT OR IGNORE INTO holder_home(pub,asset) VALUES(?,?)')->execute([$o, $aid]); }
                foreach ($st['b'] as [$b, $ts]) $m->prepare('INSERT OR IGNORE INTO ballot_home(ballot_id,asset,ts) VALUES(?,?,?)')->execute([$b, $aid, (int)$ts]);
                if ($st['a']) $m->prepare('UPDATE assets SET minted=?, frozen=? WHERE asset_id=?')->execute([(int)$st['a']['minted'], (int)$st['a']['frozen'], $aid]);
            }
            $m->exec("DELETE FROM meta WHERE k IN ('chain_id','chain_head')");
            $m->exec('DELETE FROM checkpoints');
            $m->prepare('INSERT INTO meta(k,v) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v')->execute(['ledgers_v', '2']);
            $m->prepare('INSERT INTO meta(k,v) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v')->execute(['ledger_epoch', (string)time()]);
            $m->commit();
        } catch (Throwable $e) { $m->rollBack(); meta_set('ledgers_error', $e->getMessage()); return; }
        $m->exec("DELETE FROM meta WHERE k='ledgers_error'");
        if (!is_follower()) { try { make_checkpoint(); foreach ($assets as $aid) in_ledger($aid, fn() => make_checkpoint()); } catch (Throwable $e) { /* no issuer key yet */ } }
    } finally { flock($lock, LOCK_UN); fclose($lock); }
}

/* ---------------------------------------------------------------- router */

$action = (string)($_GET['action'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'OPTIONS') { http_response_code(204); exit; }

if ($action === '') {                       // serve the app
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
} else {
    if ($method !== 'POST') out(['ok' => false, 'err' => 'POST required'], 405);
    if (!same_origin()) out(['ok' => false, 'err' => 'cross-origin blocked'], 403);
    if (stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') === false) out(['ok' => false, 'err' => 'application/json required'], 415);
    $in = body();
    try {
        ledgers_upgrade();
        if (is_follower()) follow_route($action, $in);   // writes are forwarded / refused there; reads continue below
        switch ($action) {

        case 'boot': {
            $installed = meta_get('admin_hash') !== null || (is_follower() && server_pub() !== '');
            $iss = []; foreach (db()->query('SELECT pub,label FROM issuers') as $r) $iss[] = ['pub' => $r['pub'], 'label' => $r['label']];
            out(['ok' => true, 'mode' => 'server', 'installed' => $installed, 'serverPub' => server_pub(),
                 'issuers' => $iss, 'labels' => labels_all(), 'ballot' => ballot(),
                 'faucet' => meta_get('faucet') !== '0', 'counts' => $installed ? counts() : ['lines' => 0, 'tokens' => 0, 'votes' => 0, 'spent' => 0, 'conflicts' => 0],
                 'installGuard' => INSTALL_KEY !== '', 'ts' => time(), 'maxMint' => MAX_MINT, 'maxCoinWeight' => MAX_COIN_WEIGHT,
                 'tokenFees' => ['pct' => asset_fee_pct(), 'flat' => asset_flat_fee(), 'modes' => asset_modes(), 'maxCap' => ASSET_MAX_CAP], 'checkpoint' => $installed ? checkpoint_meta() : null,
                 'ledgers' => ['v' => 2, 'epoch' => (int)(meta_get('ledger_epoch') ?? 0), 'delistDays' => delist_days()] + (meta_get('ledgers_error') !== null ? ['error' => meta_get('ledgers_error')] : []),
                 'follow' => is_follower() ? follow_status() : null]);
        }

        case 'install': {
            if (meta_get('admin_hash') !== null) out(['ok' => false, 'err' => 'already installed'], 409);
            if (($fu = trim((string)($in['follow'] ?? ''))) !== '') {      // become a follower of an existing main site
                if (INSTALL_KEY !== '' && !hash_equals(INSTALL_KEY, (string)($in['installKey'] ?? ''))) out(['ok' => false, 'err' => 'install key rejected'], 403);
                if (!preg_match('~^https?://[^\s/?#]+~i', $fu) || strlen($fu) > 500) out(['ok' => false, 'err' => 'the main site address must start with https:// (or http://)'], 400);
                try { $mb = follow_call('boot', [], 10, $fu); } catch (Throwable $e) { out(['ok' => false, 'err' => $e->getMessage()], 400); }
                if (empty($mb['ok']) || empty($mb['installed']) || empty($mb['serverPub'])) out(['ok' => false, 'err' => 'that address is not an installed EVOTE site'], 400);
                if (!empty($mb['follow'])) out(['ok' => false, 'err' => 'that site is itself a follower - follow its main site instead: ' . (string)($mb['follow']['following'] ?? '')], 400);
                meta_set('server_pub', (string)$mb['serverPub']); meta_set('follow_url', $fu);
                $r = follow_sync(FOLLOW_BUDGET);
                out(['ok' => true, 'serverPub' => server_pub(), 'follow' => follow_status(), 'seeded' => 0]);
            }
            $tok = (string)($in['token'] ?? '');
            if (strlen($tok) < 8) out(['ok' => false, 'err' => 'admin token must be at least 8 characters'], 400);
            if (INSTALL_KEY !== '' && !hash_equals(INSTALL_KEY, (string)($in['installKey'] ?? ''))) out(['ok' => false, 'err' => 'install key rejected'], 403);
            $kp = sodium_crypto_sign_keypair();
            $seed = substr(sodium_crypto_sign_secretkey($kp), 0, SODIUM_CRYPTO_SIGN_SEEDBYTES);
            $pub = pub_id_from_raw(sodium_crypto_sign_publickey($kp));
            $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
            $k = sodium_crypto_pwhash(32, $tok, $salt, SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE, SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
            $n = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
            meta_set('seed_ct', base64_encode(sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($seed, '', $n, $k)));
            meta_set('seed_salt', base64_encode($salt)); meta_set('seed_nonce', base64_encode($n));
            if (!issuer_seed_put($seed)) out(['ok' => false, 'err' => 'cannot write ' . KEY_FILE . ' - check folder permissions'], 500);
            meta_set('admin_hash', sodium_crypto_pwhash_str($tok, SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE, SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE));
            meta_set('server_pub', $pub);
            meta_set('ledgers_v', '2'); meta_set('ledger_epoch', (string)time());      // born with one ledger per token
            meta_set('faucet', FAUCET_ON_INSTALL ? '1' : '0');
            $q = trim((string)($in['question'] ?? '')); $opts = (array)($in['options'] ?? []);
            $opts = array_values(array_filter(array_map(fn($o) => trim((string)$o), $opts), fn($o) => $o !== ''));
            meta_set('ballot', json_encode(['question' => $q !== '' ? $q : ballot()['question'],
                                            'options' => $opts ?: ballot()['options'], 'closed' => false]));
            db()->prepare('INSERT OR IGNORE INTO issuers(pub,label,added) VALUES(?,?,?)')->execute([$pub, 'treasury issuer', time()]);
            label_set($pub, 'treasury issuer');
            $seeded = !empty($in['seed']) ? seed_demo(6, 5) : 0;
            out(['ok' => true, 'serverPub' => $pub, 'seeded' => $seeded]);
        }

        case 'pull': {              // {since, ledger}: '' / none = the EVOTE ledger, a token id = that token's own ledger
            $L = req_ledger($in);
            out(['ok' => true] + in_ledger($L, fn() => pull_lines((int)($in['since'] ?? 0), 400, null)));
        }

        case 'assets': {            // the token registry (with ?id: one token with holders + recent lines)
            $id = (string)($in['id'] ?? '');
            if ($id !== '') { $a = asset_row($id); if (!$a) out(['ok' => false, 'err' => 'no such token'], 404); out(['ok' => true, 'token' => asset_view($a, true)]); }
            $rows = db()->query('SELECT * FROM assets ORDER BY ts DESC LIMIT 500')->fetchAll(PDO::FETCH_ASSOC);
            out(['ok' => true, 'tokens' => array_map(fn($a) => asset_view($a), $rows),
                 'fees' => ['pct' => asset_fee_pct(), 'flat' => asset_flat_fee(), 'modes' => asset_modes(), 'treasury' => server_pub(), 'maxCap' => ASSET_MAX_CAP]]);
        }

        case 'ballots': {           // ballot rounds with live tallies (?asset = one token's ballots, '-' = EVOTE ones; ?pub = which of my coins voted)
            $pub = isset($in['pub']) ? (string)$in['pub'] : null; $ast = (string)($in['asset'] ?? '');
            if (($id = (string)($in['id'] ?? '')) !== '') {
                $L = ballot_ledger($id); $b = is_string($L) ? in_ledger($L, fn() => ballot_row($id)) : null;
                if (!$b) out(['ok' => false, 'err' => 'no such ballot'], 404);
                out(['ok' => true, 'ballot' => in_ledger($L, fn() => ballot_view($b, $pub))]);
            }
            $list = [];                       // [ledger, ballot row] newest first: EVOTE ones here, token ones in each token's ledger
            if ($ast === '' || $ast === '-') foreach (db_main()->query('SELECT * FROM ballots ORDER BY ts DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC) as $b) $list[] = ['', $b];
            if ($ast !== '-') {
                $q = db_main()->prepare('SELECT ballot_id, asset FROM ballot_home h WHERE (?=\'\' OR asset=?) AND asset IN (SELECT asset_id FROM assets WHERE removed=0) ORDER BY ts DESC LIMIT 100');
                $q->execute([$ast, $ast]);
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $h) { $b = in_ledger($h['asset'], fn() => ballot_row($h['ballot_id'])); if ($b) $list[] = [$h['asset'], $b]; }
            }
            usort($list, fn($x, $y) => (int)$y[1]['ts'] <=> (int)$x[1]['ts']);
            out(['ok' => true, 'ballots' => array_map(fn($x) => in_ledger($x[0], fn() => ballot_view($x[1], $pub)), array_slice($list, 0, 100)),
                 'limits' => ['options' => BALLOT_MAX_OPTIONS, 'option_len' => BALLOT_OPT_LEN, 'question_len' => BALLOT_Q_LEN]]);
        }

        case 'snapshot': {          // newest signed checkpoint, state data as the exact string that was hashed
            $L = req_ledger($in); if ($L !== '') $GLOBALS['EV_L'] = $L;
            $r = db()->query('SELECT line_id, count, head, state_hash, created, sig, data FROM checkpoints ORDER BY line_id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
            if (!$r) out(['ok' => true, 'checkpoint' => null]);
            out(['ok' => true, 'checkpoint' => ['line_id' => (int)$r['line_id'], 'count' => (int)$r['count'], 'head' => $r['head'], 'state_hash' => $r['state_hash'],
                 'created' => (int)$r['created'], 'sig' => $r['sig']] + ($L !== '' ? ['ledger' => $L] : []), 'data' => gzuncompress($r['data'])]);
        }

        case 'checkpoints': {       // the signed checkpoints kept (no state data): a follower compares its own state at each
            $L = req_ledger($in); if ($L !== '') $GLOBALS['EV_L'] = $L;
            $rows = db()->query('SELECT line_id, count, head, state_hash, created, sig FROM checkpoints ORDER BY line_id ASC')->fetchAll(PDO::FETCH_ASSOC);
            out(['ok' => true, 'checkpoints' => array_map(fn($r) => ['line_id' => (int)$r['line_id'], 'count' => (int)$r['count'], 'head' => $r['head'],
                 'state_hash' => $r['state_hash'], 'created' => (int)$r['created'], 'sig' => $r['sig']], $rows)]);
        }

        case 'follow': {            // follower status (public: what it follows, how far, last check, any stop)
            if (!empty($in['now']) && is_follower()) { $st = follow_state(); if (time() - (int)($st['tried'] ?? 0) >= 3) follow_sync(FOLLOW_BUDGET); }
            out(['ok' => true] + follow_status());
        }

        case 'promote': {           // follower -> main site, with the main site's issuer key (only its owner has it)
            if (!is_follower()) out(['ok' => false, 'err' => 'this site is not a follower'], 409);
            if (($w = admin_wait()) > 0) out(['ok' => false, 'err' => "too many wrong tries - try again in $w s"], 429);
            $tok = (string)($in['token'] ?? '');
            if (strlen($tok) < 8) out(['ok' => false, 'err' => 'choose an admin token of at least 8 characters'], 400);
            $seed = follow_seed_from((string)($in['key'] ?? ''));
            if ($seed === null || !hash_equals(server_pub(), pub_id_from_raw(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed))))) {
                admin_fail(); out(['ok' => false, 'err' => 'that is not the main site\'s issuer key'], 403);
            }
            admin_clear();
            if (empty($in['skip_sync'])) { try { follow_sync(20); } catch (Throwable $e) {} }   // last catch-up while the main site may still answer
            $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
            $k = sodium_crypto_pwhash(32, $tok, $salt, SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE, SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
            $n = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
            if (!issuer_seed_put($seed)) out(['ok' => false, 'err' => 'cannot write ' . KEY_FILE . ' - check folder permissions'], 500);
            meta_set('seed_ct', base64_encode(sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($seed, '', $n, $k)));
            meta_set('seed_salt', base64_encode($salt)); meta_set('seed_nonce', base64_encode($n));
            meta_set('admin_hash', sodium_crypto_pwhash_str($tok, SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE, SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE));
            db()->prepare('INSERT OR IGNORE INTO issuers(pub,label,added) VALUES(?,?,?)')->execute([server_pub(), 'treasury issuer', time()]);
            $was = follow_url(); $st = follow_state();
            meta_set('follow_promoted', '1'); meta_set('follow_promoted_from', $was);
            out(['ok' => true, 'lines' => follow_last_id(), 'alarm' => $st['alarm'] ?? null,
                 'note' => "This site is now the main site (it followed $was). Set FOLLOW_URL back to '' at the top of index.php, point wallets and nodes here, and keep the old main site switched off - two main sites would split the ledger."]);
        }

        case 'history': {           // every ledger line of the given coins (voucher / export provenance)
            $toks = array_values(array_filter(array_slice((array)($in['tokens'] ?? []), 0, 250), fn($t) => is_string($t) && preg_match('/^[0-9a-f]{64}$/', $t)));
            if (!$toks) out(['ok' => true, 'lines' => []]);
            $by = [];                         // each coin's lines come from its own ledger
            foreach ($toks as $t) { $L = coin_ledger($t); if (is_string($L)) $by[$L][] = $t; }
            $all = [];
            foreach ($by as $L => $ts) foreach (in_ledger((string)$L, function () use ($ts) {
                $q = db()->prepare('SELECT line FROM lines WHERE token_hash IN (' . implode(',', array_fill(0, count($ts), '?')) . ') ORDER BY id ASC'); $q->execute($ts); return $q->fetchAll(PDO::FETCH_COLUMN); }) as $l) $all[] = $l;
            out(['ok' => true, 'lines' => $all]);
        }

        case 'push': {
            $lines = (array)($in['lines'] ?? []);
            if (count($lines) > MAX_PUSH) out(['ok' => false, 'err' => 'too many lines'], 413);
            $r = push_lines($lines);
            out(['ok' => true] + $r + ['last' => (int)db()->query('SELECT COALESCE(MAX(id),0) FROM lines')->fetchColumn()]);
        }

        case 'redeem': {            // API: voucher file / raw tx lines -> deposited weight per address
            $v = $in['voucher'] ?? null;
            if (is_string($v)) $v = json_decode($v, true);
            $spends = 0;
            if (is_array($v)) {
                if (($v['format'] ?? '') !== 'evote-voucher') out(['ok' => false, 'err' => 'not an evote-voucher'], 400);
                $lines = (array)($v['lines'] ?? []); $spends = max(0, (int)($v['spends'] ?? 0));
            } elseif (isset($in['lines'])) $lines = (array)$in['lines'];
            elseif (isset($in['raw'])) $lines = preg_split('/\r?\n/', (string)$in['raw']);
            else out(['ok' => false, 'err' => 'send voucher, lines or raw'], 400);
            if (count($lines) > MAX_PUSH) out(['ok' => false, 'err' => 'too many lines'], 413);
            $r = redeem_lines($lines, $spends);
            $to = trim((string)($in['to'] ?? ''));
            if ($to !== '') $r['to'] = ['address' => $to, 'weight' => (int)($r['deposited'][$to] ?? 0)];
            out(['ok' => true] + $r);
        }

        case 'balance': {           // API: unspent coins + weight held by an address
            $pub = trim((string)($in['pub'] ?? ''));
            if (!is_address($pub)) out(['ok' => false, 'err' => 'invalid address'], 400);
            out(['ok' => true] + balance_of($pub));
        }

        case 'claim': {
            if (meta_get('faucet') === '0') out(['ok' => false, 'err' => 'faucet disabled by admin'], 403);
            $pub = trim((string)($in['pub'] ?? ''));
            if (!is_address($pub)) out(['ok' => false, 'err' => 'invalid address'], 400);
            $q = db()->prepare('SELECT 1 FROM claims WHERE pub=?'); $q->execute([$pub]);
            if ($q->fetchColumn()) out(['ok' => false, 'err' => 'this address already claimed its allowance'], 409);
            $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
            $day = time() - 86400;
            $q = db()->prepare('SELECT COUNT(*) FROM claim_ips WHERE ip=? AND ts>?'); $q->execute([$ip, $day]);
            if ((int)$q->fetchColumn() >= FAUCET_PER_IP_DAY) out(['ok' => false, 'err' => 'faucet limit reached for your connection - try again tomorrow'], 429);
            $q = db()->prepare('SELECT COUNT(*) FROM claim_ips WHERE ts>?'); $q->execute([$day]);
            if ((int)$q->fetchColumn() >= FAUCET_DAY_CAP) out(['ok' => false, 'err' => 'faucet is empty for today'], 429);
            db()->prepare('DELETE FROM claim_ips WHERE ts<?')->execute([$day]);
            db()->prepare('INSERT INTO claims(pub,ts) VALUES(?,?)')->execute([$pub, time()]);
            db()->prepare('INSERT INTO claim_ips(ip,ts) VALUES(?,?)')->execute([$ip, time()]);
            $lines = mint(server_sk_raw(), $pub, FAUCET_COINS, 1);
            $r = push_lines($lines);
            out(['ok' => true, 'lines' => $lines, 'accepted' => $r['accepted']]);
        }

        case 'selftest': {
            $msg = (string)($in['msg'] ?? ''); $pub = (string)($in['pub'] ?? ''); $sig = (string)($in['sig'] ?? '');
            $valid = false;
            $raw = raw_from_pub_id($pub); $sb = base64_decode($sig, true);
            if ($raw !== null && $sb !== false && strlen($sb) === SODIUM_CRYPTO_SIGN_BYTES && strlen($msg) < 4096)
                $valid = sodium_crypto_sign_verify_detached($sb, $msg, $raw);
            $l2 = (string)($in['line2'] ?? ''); $valid2 = null;        // optional: a PQ_SELFTEST v2 line signed by the browser
            if ($l2 !== '' && strlen($l2) <= MAX_LINE_BYTES && strncmp($l2, 'PQ_SELFTEST|2|', 14) === 0) $valid2 = EvoteV2::parse($l2) !== null;
            $smsg = 'EVOTE-SELFTEST|' . hash('sha256', $msg) . ':server';   // domain-separated: can never parse as a ledger line
            out(['ok' => true, 'valid' => $valid, 'valid2' => $valid2, 'serverPub' => server_pub(),
                 'serverMsg' => $smsg, 'serverSig' => is_follower() ? null : base64_encode(sodium_crypto_sign_detached($smsg, server_sk_raw()))]);
        }

        case 'admin': {
            if ($w = admin_wait()) out(['ok' => false, 'err' => 'too many wrong admin attempts from your address - try again in ' . ceil($w / 60) . ' min'], 429);
            if (!admin_ok()) { admin_fail(); out(['ok' => false, 'err' => 'admin token rejected'], 403); }
            admin_clear();
            $op = (string)($in['op'] ?? '');
            if ($op === 'state') {
                ledgers_cleanup();
                $toks = db()->query('SELECT token_hash,owner_pub,amount,spent,issuer,ts FROM tokens ORDER BY ts DESC LIMIT 500')->fetchAll(PDO::FETCH_ASSOC);
                $conf = db()->query('SELECT * FROM conflicts ORDER BY id DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);
                $iss = []; foreach (db()->query('SELECT pub,label FROM issuers') as $r) $iss[] = ['pub' => $r['pub'], 'label' => $r['label']];
                $claims = (int)db()->query('SELECT COUNT(*) FROM claims')->fetchColumn();
                $assetsAll = array_map(fn($a) => asset_view($a), db()->query('SELECT * FROM assets ORDER BY ts DESC LIMIT 500')->fetchAll(PDO::FETCH_ASSOC));
                $treasury = balance_of(server_pub());
                out(['ok' => true, 'counts' => counts(), 'tokens' => $toks, 'conflicts' => $conf, 'issuers' => $iss,
                     'userTokens' => $assetsAll, 'treasury' => $treasury,
                     'tokenFees' => ['pct' => asset_fee_pct(), 'flat' => asset_flat_fee(), 'modes' => asset_modes()], 'delistDays' => delist_days(),
                     'ballot' => ballot(), 'faucet' => meta_get('faucet') !== '0', 'labels' => labels_all(), 'claims' => $claims]);
            }
            if ($op === 'issue') {
                $to = trim((string)($in['to'] ?? ''));
                if (!is_address($to)) out(['ok' => false, 'err' => 'invalid recipient address'], 400);
                $count = max(1, min(MAX_MINT, (int)($in['count'] ?? 1)));
                $amount = max(1, min(MAX_COIN_WEIGHT, (int)($in['amount'] ?? 1)));
                if ($count > 500) @set_time_limit(300);
                $lines = mint(server_sk(admin_token()), $to, $count, $amount);
                // every minted line is stored (push_lines() stops at MAX_PUSH, so a mint above 250 used to hand back
                // coins the server never kept), in one transaction so 5000 coins take seconds, and only the lines the
                // ledger really accepted are returned
                $stored = []; $db = db(); $db->beginTransaction();
                try { foreach ($lines as $l) { $r = ingest_one($l); if ($r['ok']) $stored[] = $l; } $db->commit(); }
                catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
                maybe_checkpoint();
                if (!empty($in['label'])) label_set($to, trim((string)$in['label']));
                out(['ok' => true, 'lines' => $stored, 'requested' => $count, 'accepted' => count($stored)]);
            }
            if ($op === 'ballot') {
                $opts = array_values(array_filter(array_map(fn($o) => trim((string)$o), (array)($in['options'] ?? [])), fn($o) => $o !== ''));
                if (!$opts) out(['ok' => false, 'err' => 'at least one option required'], 400);
                meta_set('ballot', json_encode(['question' => trim((string)($in['question'] ?? '')) ?: ballot()['question'],
                                                'options' => array_slice($opts, 0, 12), 'closed' => !empty($in['closed'])]));
                out(['ok' => true, 'ballot' => ballot()]);
            }
            if ($op === 'issuer_add') {
                $pub = trim((string)($in['pub'] ?? ''));
                if (!is_address($pub)) out(['ok' => false, 'err' => 'invalid key'], 400);
                db()->prepare('INSERT OR IGNORE INTO issuers(pub,label,added) VALUES(?,?,?)')->execute([$pub, trim((string)($in['label'] ?? '')), time()]);
                if (!empty($in['label'])) label_set($pub, trim((string)$in['label']));
                out(['ok' => true]);
            }
            if ($op === 'issuer_del') {
                $pub = trim((string)($in['pub'] ?? ''));
                if ($pub === server_pub()) out(['ok' => false, 'err' => 'cannot remove the treasury issuer'], 400);
                db()->prepare('DELETE FROM issuers WHERE pub=?')->execute([$pub]); out(['ok' => true]);
            }
            if ($op === 'label') { label_set(trim((string)($in['pub'] ?? '')), trim((string)($in['label'] ?? ''))); out(['ok' => true, 'labels' => labels_all()]); }
            if ($op === 'faucet') { meta_set('faucet', !empty($in['enabled']) ? '1' : '0'); out(['ok' => true, 'faucet' => !empty($in['enabled'])]); }
            if ($op === 'seed') { $n = seed_demo(max(2, min(8, (int)($in['voters'] ?? 4))), max(1, min(8, (int)($in['coins'] ?? 4)))); out(['ok' => true, 'seeded' => $n]); }
            if ($op === 'checkpoint') { $L = req_ledger($in); $c = in_ledger($L, fn() => make_checkpoint()); out(['ok' => true, 'checkpoint' => $c]); }
            if ($op === 'token_settings') {
                $pct = (int)($in['pct'] ?? ASSET_FEE_PCT); $flat = (int)($in['flat'] ?? ASSET_FLAT_FEE);
                $modes = array_values(array_intersect(['pct', 'flat'], (array)($in['modes'] ?? ['pct', 'flat'])));
                if ($pct < 0 || $pct > 50 || $flat < 0) out(['ok' => false, 'err' => 'fee: 0-50 % and a flat fee of 0 or more EVOTE'], 400);
                meta_set('asset_fee_pct', (string)$pct); meta_set('asset_flat_fee', (string)$flat); meta_set('asset_modes', implode(',', $modes));
                out(['ok' => true, 'fees' => ['pct' => asset_fee_pct(), 'flat' => asset_flat_fee(), 'modes' => asset_modes()]]);
            }
            if ($op === 'ballot_round') {          // a new EVOTE ballot round, signed by the server key (an issuer)
                $opts = array_values(array_filter(array_map(fn($o) => trim((string)$o), (array)($in['options'] ?? [])), fn($o) => $o !== ''));
                $hours = (int)($in['hours'] ?? 0); $closes = $hours > 0 ? time() + $hours * 3600 : 0;
                $bid = hash('sha256', random_bytes(32));
                $line = make_line_with(server_sk(admin_token()), server_pub(), 'SIGNED_BALLOT',
                    [$bid, '-', base64_encode(trim((string)($in['question'] ?? ''))), base64_encode(json_encode($opts, JSON_UNESCAPED_UNICODE)), (string)$closes]);
                $r = push_lines([$line]);
                if (!$r['accepted']) out(['ok' => false, 'err' => $r['rejected'][0]['err'] ?? 'refused'], 400);
                out(['ok' => true, 'ballot' => ballot_view(ballot_row($bid)), 'line' => $line]);
            }
            if ($op === 'ballot_close') {
                $b = ballot_row((string)($in['ballot'] ?? '')); if (!$b) out(['ok' => false, 'err' => 'no such ballot'], 404);
                $line = make_line_with(server_sk(admin_token()), server_pub(), 'SIGNED_BALLOT_CLOSE', [$b['ballot_id']]);
                $r = push_lines([$line]);
                out(['ok' => (bool)$r['accepted'], 'line' => $line, 'err' => $r['rejected'][0]['err'] ?? null]);
            }
            if ($op === 'token_freeze') {          // signed by the treasury issuer, so every replica applies it the same way
                $aid = (string)($in['asset'] ?? ''); if (!asset_row($aid)) out(['ok' => false, 'err' => 'no such token'], 404);
                $line = make_line_with(server_sk(admin_token()), server_pub(), 'SIGNED_ASSET_FREEZE', [$aid, !empty($in['frozen']) ? '1' : '0']);
                $r = push_lines([$line]);
                out(['ok' => (bool)$r['accepted'], 'line' => $line, 'rejected' => $r['rejected']]);
            }
            if ($op === 'treasury_send') {         // move a coin the treasury owns (e.g. token creation fees)
                $coin = (string)($in['coin'] ?? ''); $to = trim((string)($in['to'] ?? ''));
                $t = coin_find($coin);
                if (!$t || $t['owner_pub'] !== server_pub() || (int)$t['spent'] !== 0) out(['ok' => false, 'err' => 'the treasury holds no unspent coin with that id'], 400);
                if (!is_address($to)) out(['ok' => false, 'err' => 'invalid recipient address'], 400);
                $line = make_line_with(server_sk(admin_token()), server_pub(), 'SIGNED_TRANSFER', [$coin, $to, (string)$t['amount'], (string)(time() + 86400)]);
                $r = push_lines([$line]);
                out(['ok' => (bool)$r['accepted'], 'line' => $line, 'rejected' => $r['rejected']]);
            }
            if ($op === 'export') {           // every ledger: 'lines' = EVOTE, 'ledgers' = token id -> its lines
                $dump = function () { $all = []; $s = 0; for (;;) { $r = pull_lines($s, 500); foreach ($r['lines'] as $l) $all[] = $l['line']; $s = $r['last']; if (count($r['lines']) < 500) break; } return $all; };
                $led = []; foreach (db_main()->query('SELECT asset_id FROM assets WHERE removed=0 ORDER BY ts')->fetchAll(PDO::FETCH_COLUMN) as $aid) $led[$aid] = in_ledger($aid, $dump);
                out(['ok' => true, 'lines' => $dump(), 'ledgers' => $led]);
            }
            if ($op === 'token_delist') {         // delist (on) / take back during the grace period (off); signed by the treasury issuer
                $aid = (string)($in['asset'] ?? ''); if (!asset_row($aid)) out(['ok' => false, 'err' => 'no such token'], 404);
                $line = make_line_with(server_sk(admin_token()), server_pub(), 'SIGNED_ASSET_DELIST', [$aid, !empty($in['on']) ? '1' : '0']);
                $r = push_lines([$line]);
                if (!$r['accepted']) out(['ok' => false, 'err' => $r['rejected'][0]['err'] ?? 'refused', 'line' => $line], 400);
                $removed = ledgers_cleanup();
                out(['ok' => true, 'line' => $line, 'token' => asset_view(asset_row($aid)), 'removed' => $removed]);
            }
            if ($op === 'ledgers_upgrade') {      // retry the move to one ledger per token after a failure
                db_main()->exec("DELETE FROM meta WHERE k='ledgers_error'"); $GLOBALS['EV_FORCE_UPGRADE'] = true; ledgers_upgrade();
                out(['ok' => meta_get('ledgers_v') === '2', 'error' => meta_get('ledgers_error')]);
            }
            if ($op === 'delist_days') {
                $d = (int)($in['days'] ?? DELIST_DAYS); if ($d < 0 || $d > 365) out(['ok' => false, 'err' => 'days: 0 to 365'], 400);
                meta_set('delist_days', (string)$d); $removed = ledgers_cleanup();
                out(['ok' => true, 'days' => delist_days(), 'removed' => $removed]);
            }
            out(['ok' => false, 'err' => 'unknown admin op'], 400);
        }

        case 'sig': {
            $op = (string)($in['op'] ?? '');
            if ($op === 'ice') {
                $servers = []; foreach (STUN_URLS as $u) $servers[] = ['urls' => $u];
                if (TURN_SECRET !== '' && TURN_URLS) {
                    $user = (string)(time() + 3600);
                    $servers[] = ['urls' => TURN_URLS, 'username' => $user, 'credential' => base64_encode(hash_hmac('sha1', $user, TURN_SECRET, true))];
                }
                out(['ok' => true, 'iceServers' => $servers]);
            }
            if ($op === 'push') {
                $room = (string)($in['room'] ?? ''); $sender = (string)($in['sender'] ?? '');
                $target = (string)($in['target'] ?? ''); $kind = (string)($in['kind'] ?? '');
                if ($room === '' || strlen($room) > 64 || strlen($sender) > 64 || strlen($target) > 64) out(['ok' => false, 'err' => 'bad room/sender'], 400);
                if (!in_array($kind, ['presence', 'offer', 'answer', 'candidate'], true)) out(['ok' => false, 'err' => 'bad kind'], 400);
                $payload = json_encode($in['payload'] ?? null);
                if (strlen($payload) > 65536) out(['ok' => false, 'err' => 'payload too big'], 413);
                $c = db()->prepare('SELECT COUNT(*) FROM signals WHERE room=?'); $c->execute([$room]);
                if ((int)$c->fetchColumn() > 4000) db()->prepare('DELETE FROM signals WHERE room=? AND ts<?')->execute([$room, time() - 300]);
                db()->prepare('INSERT INTO signals(room,sender,target,kind,payload,ts) VALUES(?,?,?,?,?,?)')
                    ->execute([$room, $sender, $target, $kind, $payload, time()]);
                out(['ok' => true]);
            }
            if ($op === 'poll') {
                if (random_int(1, 60) === 1) db()->exec('DELETE FROM signals WHERE ts<' . (time() - 1800));
                $q = db()->prepare("SELECT id,sender,kind,payload FROM signals WHERE room=? AND id>? AND sender!=? AND (target='' OR target=?) ORDER BY id ASC LIMIT 200");
                $q->execute([(string)($in['room'] ?? ''), (int)($in['since'] ?? 0), (string)($in['sender'] ?? ''), (string)($in['sender'] ?? '')]);
                $msgs = []; foreach ($q as $r) $msgs[] = ['id' => (int)$r['id'], 'sender' => $r['sender'], 'kind' => $r['kind'], 'payload' => json_decode($r['payload'], true)];
                out(['ok' => true, 'msgs' => $msgs]);
            }
            out(['ok' => false, 'err' => 'unknown sig op'], 400);
        }

        default: out(['ok' => false, 'err' => 'unknown action'], 404);
        }
    } catch (Throwable $e) { out(['ok' => false, 'err' => $e->getMessage()], 400); }
    exit;
}
?>
<!doctype html>
<html lang="en" data-theme="midnight" data-density="comfortable">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<title>EVOTE · ledger console</title>
<meta name="color-scheme" content="dark">
<style>
/* ============================== design system ============================== */
:root{
  --bg:#060912; --bg2:#0a1020; --surface:#0f1729; --surface2:#141f37; --overlay:#1a2745; --scrim:rgba(4,7,15,.72);
  --line:#22304f; --line2:#31456e; --text:#e9edfb; --muted:#94a2c6; --faint:#65739b;
  --indigo:#4c6fff; --cyan:#22d3ee; --green:#9ae63c; --amber:#ffb020; --magenta:#e455f0; --red:#ff4d63; --violet:#8b5cf6; --teal:#2dd4bf;
  --ok:var(--green); --warn:var(--amber); --danger:var(--red); --info:var(--cyan);
  --grad-a:linear-gradient(115deg,var(--indigo),var(--cyan) 55%,var(--teal));
  --grad-b:linear-gradient(115deg,var(--magenta),var(--amber));
  --grad-c:linear-gradient(115deg,var(--violet),var(--indigo));
  --r:14px; --r-sm:9px; --pad:18px; --row:46px; --fs:14px;
  --shadow:0 18px 50px -22px rgba(0,0,0,.9),0 2px 0 rgba(255,255,255,.03) inset;
  --mono:ui-monospace,"SF Mono",SFMono-Regular,Menlo,Consolas,"Liberation Mono",monospace;
  --sans:ui-sans-serif,system-ui,-apple-system,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;
  --nav:236px; --top:62px;
}
html[data-theme="ember"]{
  --bg:#0d0805; --bg2:#150d07; --surface:#1c1209; --surface2:#25180d; --overlay:#301f11; --scrim:rgba(10,5,2,.74);
  --line:#3d2716; --line2:#57381f; --text:#fdeee0; --muted:#c8a688; --faint:#96745a;
  --indigo:#ff7a18; --cyan:#ffc247; --green:#c3e63c; --amber:#ff9f1c; --magenta:#ff4d6d; --red:#ff3b30; --violet:#e0559b; --teal:#f2c14e;
  --grad-a:linear-gradient(115deg,#ff7a18,#ffc247 55%,#ffe08a);
  --grad-b:linear-gradient(115deg,#ff4d6d,#ff9f1c);
  --grad-c:linear-gradient(115deg,#e0559b,#ff7a18);
}
html[data-theme="chlorophyll"]{
  --bg:#04100c; --bg2:#071a14; --surface:#0b241c; --surface2:#103026; --overlay:#164034; --scrim:rgba(2,12,9,.74);
  --line:#1c4a3a; --line2:#2a6a53; --text:#e6fbf1; --muted:#8fc4ae; --faint:#5f9481;
  --indigo:#2dd4bf; --cyan:#67e8f9; --green:#a3e635; --amber:#facc15; --magenta:#f472b6; --red:#fb7185; --violet:#34d399; --teal:#4ade80;
  --grad-a:linear-gradient(115deg,#2dd4bf,#a3e635 55%,#facc15);
  --grad-b:linear-gradient(115deg,#f472b6,#facc15);
  --grad-c:linear-gradient(115deg,#34d399,#2dd4bf);
}
html[data-density="compact"]{ --pad:12px; --row:36px; --fs:13px; --r:11px; }
*{box-sizing:border-box}
html,body{margin:0;padding:0}
body{
  background:var(--bg); color:var(--text); font:var(--fs)/1.5 var(--sans);
  -webkit-font-smoothing:antialiased; overflow-x:hidden; min-height:100vh;
}
/* layered ambient background */
.bg{position:fixed;inset:0;z-index:0;pointer-events:none;overflow:hidden}
.bg .blob{position:absolute;border-radius:50%;filter:blur(90px);opacity:.30;mix-blend-mode:screen}
.bg .b1{width:52vw;height:52vw;left:-12vw;top:-14vw;background:var(--indigo);animation:drift1 34s ease-in-out infinite}
.bg .b2{width:44vw;height:44vw;right:-10vw;top:8vh;background:var(--magenta);opacity:.20;animation:drift2 41s ease-in-out infinite}
.bg .b3{width:48vw;height:48vw;left:22vw;bottom:-22vw;background:var(--cyan);opacity:.18;animation:drift3 47s ease-in-out infinite}
.bg .grid{position:absolute;inset:0;opacity:.30;
  background-image:linear-gradient(var(--line) 1px,transparent 1px),linear-gradient(90deg,var(--line) 1px,transparent 1px);
  background-size:64px 64px;mask-image:radial-gradient(ellipse at 50% 0%,#000 10%,transparent 72%)}
.bg .grain{position:absolute;inset:0;opacity:.055;
  background-image:url("data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' width='140' height='140'><filter id='n'><feTurbulence type='fractalNoise' baseFrequency='.85' numOctaves='3'/></filter><rect width='140' height='140' filter='url(%23n)'/></svg>")}
@keyframes drift1{0%,100%{transform:translate(0,0) scale(1)}50%{transform:translate(8vw,6vh) scale(1.12)}}
@keyframes drift2{0%,100%{transform:translate(0,0) scale(1)}50%{transform:translate(-7vw,10vh) scale(1.15)}}
@keyframes drift3{0%,100%{transform:translate(0,0) scale(1)}50%{transform:translate(6vw,-8vh) scale(1.08)}}
html[data-motion="off"] .bg .blob{animation:none}
@media (prefers-reduced-motion:reduce){.bg .blob{animation:none}}

::-webkit-scrollbar{width:11px;height:11px}
::-webkit-scrollbar-track{background:var(--bg2)}
::-webkit-scrollbar-thumb{background:linear-gradient(var(--indigo),var(--cyan));border-radius:20px;border:3px solid var(--bg2)}
::-webkit-scrollbar-thumb:hover{background:linear-gradient(var(--cyan),var(--magenta))}
*{scrollbar-color:var(--indigo) var(--bg2);scrollbar-width:thin}

/* ============================== chrome ============================== */
.top{position:fixed;top:0;left:0;right:0;height:var(--top);z-index:60;display:flex;align-items:center;gap:14px;
  padding:0 16px;background:color-mix(in srgb,var(--surface) 82%,transparent);backdrop-filter:blur(16px);
  border-bottom:1px solid var(--line)}
.brand{display:flex;align-items:center;gap:10px;min-width:0}
.brand svg{flex:none;filter:drop-shadow(0 0 10px color-mix(in srgb,var(--cyan) 60%,transparent))}
.brand b{font-size:16px;letter-spacing:.16em;font-weight:800}
.brand small{display:block;font-size:9.5px;letter-spacing:.26em;color:var(--faint);text-transform:uppercase;margin-top:-2px}
.top .spacer{flex:1}
.pill{display:inline-flex;align-items:center;gap:7px;padding:5px 11px;border-radius:999px;border:1px solid var(--line2);
  background:var(--surface2);font-size:11.5px;color:var(--muted);white-space:nowrap;font-variant-numeric:tabular-nums}
.pill b{color:var(--text);font-weight:650}
.dot{width:7px;height:7px;border-radius:50%;background:var(--faint);flex:none}
.dot.live{background:var(--green);box-shadow:0 0 0 0 color-mix(in srgb,var(--green) 70%,transparent);animation:ping 2.4s infinite}
.dot.warn{background:var(--amber)} .dot.bad{background:var(--red)} .dot.info{background:var(--cyan)}
@keyframes ping{0%{box-shadow:0 0 0 0 color-mix(in srgb,var(--green) 60%,transparent)}70%{box-shadow:0 0 0 7px transparent}100%{box-shadow:0 0 0 0 transparent}}
html[data-motion="off"] .dot.live{animation:none}
.iconbtn{width:34px;height:34px;display:grid;place-items:center;border-radius:10px;border:1px solid var(--line2);
  background:var(--surface2);color:var(--muted);cursor:pointer;transition:.16s}
.iconbtn:hover{color:var(--text);border-color:var(--cyan);transform:translateY(-1px)}
.iconbtn.on{color:var(--bg);background:var(--grad-a);border-color:transparent;font-weight:700}
.walletchip{display:flex;align-items:center;gap:9px;padding:5px 12px 5px 6px;border-radius:999px;border:1px solid var(--line2);
  background:var(--surface2);cursor:pointer;transition:.16s;max-width:230px}
.walletchip:hover{border-color:var(--indigo)}
.avatar{width:26px;height:26px;border-radius:50%;flex:none;background:var(--grad-c);display:grid;place-items:center;font-size:11px;font-weight:800;color:#fff}
.walletchip .addr{font:11.5px/1.2 var(--mono);color:var(--muted);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.walletchip .nm{font-size:12px;font-weight:650;color:var(--text);line-height:1.2}

.nav{position:fixed;top:var(--top);bottom:0;left:0;width:var(--nav);z-index:50;padding:16px 12px;overflow-y:auto;
  background:color-mix(in srgb,var(--bg2) 88%,transparent);border-right:1px solid var(--line);backdrop-filter:blur(10px)}
.nav .eyebrow{font-size:9.5px;letter-spacing:.24em;color:var(--faint);text-transform:uppercase;padding:10px 10px 6px}
.nav a{display:flex;align-items:center;gap:11px;padding:9px 11px;border-radius:10px;color:var(--muted);text-decoration:none;
  font-size:13.5px;font-weight:550;position:relative;transition:.15s;margin-bottom:2px}
.nav a svg{flex:none;opacity:.85}
.nav a:hover{background:var(--surface);color:var(--text)}
.nav a.active{background:linear-gradient(90deg,color-mix(in srgb,var(--indigo) 26%,transparent),transparent);color:var(--text)}
.nav a.active::before{content:"";position:absolute;left:-12px;top:8px;bottom:8px;width:3px;border-radius:0 3px 3px 0;background:var(--grad-a)}
.nav a .count{margin-left:auto;font:11px/1 var(--mono);color:var(--faint);background:var(--surface2);padding:3px 6px;border-radius:6px}
.nav .netcard{margin-top:14px;padding:12px;border-radius:var(--r);border:1px solid var(--line);background:var(--surface)}
.nav .netcard h6{margin:0 0 8px;font-size:10px;letter-spacing:.2em;text-transform:uppercase;color:var(--faint)}
.nav .kv{display:flex;justify-content:space-between;font-size:11.5px;color:var(--muted);padding:3px 0;font-variant-numeric:tabular-nums}
.nav .kv b{color:var(--text);font-weight:600}

main{position:relative;z-index:10;margin-left:var(--nav);padding:calc(var(--top) + 22px) 26px 90px;max-width:1500px}
section{scroll-margin-top:calc(var(--top) + 16px);margin-bottom:40px;animation:rise .5s cubic-bezier(.2,.7,.3,1) both}
@keyframes rise{from{opacity:0;transform:translateY(14px)}to{opacity:1;transform:none}}
html[data-motion="off"] section{animation:none}
.shead{display:flex;align-items:flex-end;gap:16px;flex-wrap:wrap;margin-bottom:16px}
.shead .eyebrow{font-size:10px;letter-spacing:.26em;text-transform:uppercase;color:var(--cyan);font-weight:700}
.shead h2{margin:2px 0 0;font-size:26px;letter-spacing:-.02em;font-weight:750}
.shead p{margin:4px 0 0;color:var(--muted);font-size:13px;max-width:62ch}
.shead .acts{margin-left:auto;display:flex;gap:8px;flex-wrap:wrap}

.card{background:linear-gradient(180deg,color-mix(in srgb,var(--surface) 96%,transparent),var(--surface));
  border:1px solid var(--line);border-radius:var(--r);box-shadow:var(--shadow);position:relative;overflow:hidden}
.card::after{content:"";position:absolute;inset:0 0 auto;height:1px;background:linear-gradient(90deg,transparent,color-mix(in srgb,var(--cyan) 55%,transparent),transparent);opacity:.7}
.card .hd{display:flex;align-items:center;gap:10px;padding:13px var(--pad);border-bottom:1px solid var(--line)}
.card .hd h3{margin:0;font-size:13px;font-weight:700;letter-spacing:.02em}
.card .hd .sub{font-size:11px;color:var(--faint)}
.card .hd .acts{margin-left:auto;display:flex;gap:6px;align-items:center}
.card .bd{padding:var(--pad)}
.grid{display:grid;gap:16px}
.g2{grid-template-columns:repeat(2,minmax(0,1fr))}
.g3{grid-template-columns:repeat(3,minmax(0,1fr))}
.g4{grid-template-columns:repeat(4,minmax(0,1fr))}
.hero{grid-template-columns:minmax(0,1.55fr) minmax(0,1fr)}

button,.btn{font:inherit}
.btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;padding:9px 15px;border-radius:10px;cursor:pointer;
  border:1px solid var(--line2);background:var(--surface2);color:var(--text);font-size:13px;font-weight:600;transition:.16s;white-space:nowrap}
.btn:hover{border-color:var(--cyan);transform:translateY(-1px);box-shadow:0 6px 18px -10px var(--cyan)}
.btn:active{transform:translateY(0)}
.btn.primary{background:var(--grad-a);color:#04070f;border-color:transparent;font-weight:750}
.btn.primary:hover{box-shadow:0 10px 26px -10px var(--cyan)}
.btn.mag{background:var(--grad-b);color:#160208;border-color:transparent;font-weight:750}
.btn.ghost{background:transparent}
.btn.danger{border-color:color-mix(in srgb,var(--red) 55%,transparent);color:var(--red)}
.btn.danger:hover{background:color-mix(in srgb,var(--red) 16%,transparent);border-color:var(--red);box-shadow:none}
.btn.sm{padding:6px 10px;font-size:12px;border-radius:8px}
.btn[disabled]{opacity:.45;pointer-events:none}
input,select,textarea{font:inherit;color:var(--text);background:var(--bg2);border:1px solid var(--line2);border-radius:9px;padding:9px 11px;width:100%;transition:.15s}
input:focus,select:focus,textarea:focus{outline:none;border-color:var(--cyan);box-shadow:0 0 0 3px color-mix(in srgb,var(--cyan) 18%,transparent)}
input[type=range]{padding:0;height:26px;background:transparent;border:none;-webkit-appearance:none;appearance:none}
input[type=range]::-webkit-slider-runnable-track{height:5px;border-radius:5px;background:linear-gradient(90deg,var(--indigo),var(--cyan))}
input[type=range]::-webkit-slider-thumb{-webkit-appearance:none;width:15px;height:15px;border-radius:50%;background:var(--text);margin-top:-5px;border:2px solid var(--indigo);cursor:pointer;box-shadow:0 0 10px -2px var(--cyan)}
input[type=range]::-moz-range-track{height:5px;border-radius:5px;background:linear-gradient(90deg,var(--indigo),var(--cyan))}
input[type=range]::-moz-range-thumb{width:13px;height:13px;border-radius:50%;background:var(--text);border:2px solid var(--indigo);cursor:pointer}
input[type=checkbox]{width:16px;height:16px;accent-color:var(--cyan);cursor:pointer}
label.f{display:block;font-size:11px;letter-spacing:.13em;text-transform:uppercase;color:var(--faint);font-weight:650;margin:0 0 6px}
.field{margin-bottom:13px}
.row{display:flex;gap:10px;align-items:center;flex-wrap:wrap}
.mono{font-family:var(--mono);font-variant-numeric:tabular-nums}
.muted{color:var(--muted)} .faint{color:var(--faint)}
.tiny{font-size:11.5px}
.switch{display:inline-flex;align-items:center;gap:9px;cursor:pointer;user-select:none;font-size:12.5px;color:var(--muted)}
.switch input{display:none}
.switch .tr{width:38px;height:21px;border-radius:999px;background:var(--overlay);border:1px solid var(--line2);position:relative;transition:.18s;flex:none}
.switch .tr::after{content:"";position:absolute;top:2px;left:2px;width:15px;height:15px;border-radius:50%;background:var(--faint);transition:.18s}
.switch input:checked + .tr{background:var(--grad-a);border-color:transparent}
.switch input:checked + .tr::after{left:19px;background:#04070f}
.chips{display:flex;gap:7px;flex-wrap:wrap}
.chip{padding:6px 12px;border-radius:999px;border:1px solid var(--line2);background:var(--surface2);color:var(--muted);
  font-size:12px;cursor:pointer;transition:.15s;font-weight:600}
.chip:hover{color:var(--text);border-color:var(--cyan)}
.chip.on{background:var(--grad-a);color:#04070f;border-color:transparent}
.badge{display:inline-flex;align-items:center;gap:5px;padding:3px 9px;border-radius:7px;font-size:10.5px;font-weight:750;letter-spacing:.07em;text-transform:uppercase}
.badge.issue{background:color-mix(in srgb,var(--amber) 18%,transparent);color:var(--amber)}
.badge.vote{background:color-mix(in srgb,var(--green) 18%,transparent);color:var(--green)}
.badge.transfer{background:color-mix(in srgb,var(--cyan) 18%,transparent);color:var(--cyan)}
.badge.conflict{background:color-mix(in srgb,var(--red) 20%,transparent);color:var(--red)}
.badge.admin{background:color-mix(in srgb,var(--magenta) 20%,transparent);color:var(--magenta)}
.badge.neutral{background:var(--overlay);color:var(--muted)}
.badge.ok{background:color-mix(in srgb,var(--green) 16%,transparent);color:var(--green)}
.badge.pending{background:color-mix(in srgb,var(--amber) 16%,transparent);color:var(--amber)}

/* stats */
.stat{padding:15px var(--pad);border-radius:var(--r);border:1px solid var(--line);background:var(--surface);position:relative;overflow:hidden}
.stat .lb{font-size:10px;letter-spacing:.2em;text-transform:uppercase;color:var(--faint);font-weight:700}
.stat .vl{font-size:30px;font-weight:780;letter-spacing:-.03em;font-variant-numeric:tabular-nums;margin-top:5px;line-height:1}
.stat .dl{font-size:11.5px;color:var(--muted);margin-top:6px}
.stat .spark{position:absolute;right:-6px;bottom:-6px;opacity:.20}
.stat.a{border-color:color-mix(in srgb,var(--cyan) 34%,var(--line))}
.stat.b{border-color:color-mix(in srgb,var(--amber) 34%,var(--line))}
.stat.c{border-color:color-mix(in srgb,var(--green) 34%,var(--line))}
.stat.d{border-color:color-mix(in srgb,var(--magenta) 34%,var(--line))}

/* visualizer */
.viz{position:relative;height:392px;background:radial-gradient(ellipse at 50% 45%,color-mix(in srgb,var(--indigo) 16%,transparent),transparent 65%),var(--bg2)}
.viz canvas{display:block;width:100%;height:100%}
.viz .legend{position:absolute;left:14px;bottom:12px;display:flex;gap:12px;flex-wrap:wrap;font-size:10.5px;color:var(--muted)}
.viz .legend i{width:8px;height:8px;border-radius:2px;display:inline-block;margin-right:5px}
.viz .hud{position:absolute;right:14px;top:12px;text-align:right;font:11px/1.6 var(--mono);color:var(--muted)}
.viz .hud b{color:var(--text)}
.rail{display:flex;flex-direction:column;gap:11px;padding:var(--pad);border-left:1px solid var(--line);background:var(--surface2);min-width:212px}
.rail h6{margin:0;font-size:10px;letter-spacing:.2em;text-transform:uppercase;color:var(--faint)}
.rail .ctl{display:grid;gap:4px}
.rail .ctl .lbl{display:flex;justify-content:space-between;font-size:11.5px;color:var(--muted)}
.rail .ctl .lbl b{color:var(--text);font-variant-numeric:tabular-nums;font-weight:600}
.vizwrap{display:grid;grid-template-columns:minmax(0,1fr) 212px}

/* tables */
.tbl{width:100%;border-collapse:collapse;font-size:13px}
.tbl th{text-align:left;font-size:10px;letter-spacing:.16em;text-transform:uppercase;color:var(--faint);font-weight:700;
  padding:9px 12px;border-bottom:1px solid var(--line);position:sticky;top:0;background:var(--surface);z-index:2}
.tbl td{padding:0 12px;height:var(--row);border-bottom:1px solid color-mix(in srgb,var(--line) 60%,transparent);vertical-align:middle}
.tbl tbody tr{transition:.13s;cursor:pointer}
.tbl tbody tr:hover{background:color-mix(in srgb,var(--indigo) 10%,transparent)}
.tbl tbody tr.sel{background:color-mix(in srgb,var(--cyan) 12%,transparent)}
.tbl .hash{font:12px var(--mono);color:var(--text)}
.tbl .sub{font-size:11px;color:var(--faint)}
.tbl .num{text-align:right;font-variant-numeric:tabular-nums}
.scroll{max-height:520px;overflow:auto}
.empty{padding:38px 20px;text-align:center;color:var(--faint)}
.empty svg{opacity:.4;margin-bottom:10px}
.empty b{display:block;color:var(--muted);font-size:14px;margin-bottom:5px}
.bulkbar{display:flex;align-items:center;gap:10px;padding:10px var(--pad);border-bottom:1px solid var(--line);
  background:linear-gradient(90deg,color-mix(in srgb,var(--cyan) 14%,transparent),transparent);animation:rise .22s both}
.bulkbar b{font-size:13px}

/* tally */
.opt{padding:12px 14px;border-radius:12px;border:1px solid var(--line);background:var(--surface2);margin-bottom:10px;position:relative;overflow:hidden;transition:.16s}
.opt:hover{border-color:var(--line2)}
.opt.mine{border-color:color-mix(in srgb,var(--green) 55%,transparent)}
.opt .bar{position:absolute;left:0;top:0;bottom:0;opacity:.20;transition:width .7s cubic-bezier(.2,.8,.2,1)}
.opt .bar.stripes{background-image:repeating-linear-gradient(45deg,currentColor 0 6px,transparent 6px 12px)}
.opt .top{display:flex;align-items:center;gap:10px;position:relative}
.opt .nm{font-weight:650;font-size:13.5px}
.opt .pc{margin-left:auto;font-weight:750;font-variant-numeric:tabular-nums;font-size:15px}
.opt .meta{position:relative;font-size:11.5px;color:var(--muted);margin-top:5px;display:flex;gap:12px}
.opt .swatch{width:11px;height:11px;border-radius:3px;flex:none}
.votecard{display:flex;gap:11px;align-items:flex-start;padding:12px;border-radius:11px;border:1px solid var(--line);
  background:var(--surface2);cursor:pointer;transition:.15s;margin-bottom:9px}
.votecard:hover{border-color:var(--cyan);transform:translateX(2px)}
.votecard.on{border-color:var(--cyan);background:color-mix(in srgb,var(--cyan) 10%,transparent)}
.votecard .radio{width:17px;height:17px;border-radius:50%;border:2px solid var(--line2);flex:none;margin-top:2px;transition:.15s}
.votecard.on .radio{border-color:var(--cyan);background:radial-gradient(circle,var(--cyan) 42%,transparent 46%)}

/* activity */
.feed{max-height:330px;overflow:auto}
.fitem{display:flex;gap:11px;padding:10px var(--pad);border-bottom:1px solid color-mix(in srgb,var(--line) 55%,transparent);animation:rise .3s both}
.fitem .ic{width:28px;height:28px;border-radius:8px;display:grid;place-items:center;flex:none;font-size:13px}
.fitem .tx{min-width:0;flex:1}
.fitem .tx b{font-size:12.5px;font-weight:650;display:block}
.fitem .tx span{font-size:11px;color:var(--faint);font-family:var(--mono)}
.fitem time{font-size:10.5px;color:var(--faint);white-space:nowrap}

/* drawer + modal + toast */
.scrim{position:fixed;inset:0;background:var(--scrim);backdrop-filter:blur(4px);z-index:80;opacity:0;pointer-events:none;transition:.22s}
.scrim.on{opacity:1;pointer-events:auto}
.drawer{position:fixed;top:0;right:0;bottom:0;width:min(520px,100%);z-index:90;background:var(--surface);border-left:1px solid var(--line2);
  transform:translateX(102%);transition:transform .3s cubic-bezier(.2,.8,.2,1);display:flex;flex-direction:column;box-shadow:-30px 0 70px -30px #000}
.drawer.on{transform:none}
.drawer .dh{display:flex;align-items:center;gap:12px;padding:16px 18px;border-bottom:1px solid var(--line);background:var(--surface2)}
.drawer .dh h3{margin:0;font-size:15px}
.drawer .db{padding:18px;overflow-y:auto;flex:1}
.modal{position:fixed;z-index:95;left:50%;top:50%;transform:translate(-50%,-46%) scale(.97);opacity:0;pointer-events:none;
  width:min(600px,calc(100vw - 28px));max-height:88vh;overflow:auto;background:var(--surface);border:1px solid var(--line2);
  border-radius:18px;box-shadow:0 40px 90px -30px #000;transition:.24s cubic-bezier(.2,.8,.2,1)}
.modal.on{opacity:1;pointer-events:auto;transform:translate(-50%,-50%) scale(1)}
.modal .mh{padding:20px 22px 0} .modal .mb{padding:18px 22px 22px}
.modal h3{margin:0 0 6px;font-size:20px;letter-spacing:-.01em}
.toasts{position:fixed;right:18px;bottom:18px;z-index:120;display:flex;flex-direction:column;gap:9px;max-width:min(400px,calc(100vw - 36px))}
.toast{display:flex;gap:11px;align-items:flex-start;padding:12px 14px;border-radius:12px;border:1px solid var(--line2);
  background:var(--overlay);box-shadow:0 18px 40px -18px #000;animation:toastin .3s cubic-bezier(.2,.8,.2,1) both}
@keyframes toastin{from{opacity:0;transform:translateX(24px)}to{opacity:1;transform:none}}
.toast.out{animation:toastout .25s both}
@keyframes toastout{to{opacity:0;transform:translateX(24px)}}
.toast .bar{width:3px;border-radius:3px;align-self:stretch;flex:none}
.toast b{display:block;font-size:13px;margin-bottom:2px}
.toast p{margin:0;font-size:12px;color:var(--muted)}
.toast button{margin-left:auto;align-self:center}
.kv2{display:grid;grid-template-columns:auto 1fr;gap:7px 14px;font-size:12.5px}
.kv2 dt{color:var(--faint)} .kv2 dd{margin:0;font-family:var(--mono);word-break:break-all}
.codebox{font:11.5px/1.6 var(--mono);background:var(--bg2);border:1px solid var(--line);border-radius:10px;padding:11px;
  word-break:break-all;white-space:pre-wrap;max-height:190px;overflow:auto}
.progress{height:5px;border-radius:5px;background:var(--overlay);overflow:hidden}
.progress i{display:block;height:100%;background:var(--grad-a);transition:width .2s}
.drag{cursor:grab} .drag.over{border-color:var(--cyan);background:color-mix(in srgb,var(--cyan) 12%,transparent)}
.optrow{display:flex;align-items:center;gap:9px;padding:8px 10px;border:1px solid var(--line);border-radius:10px;background:var(--surface2);margin-bottom:7px}
.optrow .grip{color:var(--faint);cursor:grab}
.locked{padding:34px 22px;text-align:center}
.locked svg{opacity:.55;margin-bottom:12px}
.addrbook{display:flex;gap:7px;flex-wrap:wrap;margin-top:7px}
.addrbook button{font:11px var(--mono);padding:4px 9px;border-radius:7px;border:1px solid var(--line2);background:var(--bg2);color:var(--muted);cursor:pointer}
.addrbook button:hover{border-color:var(--cyan);color:var(--text)}
.banner{display:flex;gap:11px;align-items:center;padding:11px 15px;border-radius:12px;border:1px solid margin;
  border:1px solid color-mix(in srgb,var(--amber) 40%,transparent);background:color-mix(in srgb,var(--amber) 10%,transparent);margin-bottom:16px;font-size:12.5px}
.banner.info{border-color:color-mix(in srgb,var(--cyan) 40%,transparent);background:color-mix(in srgb,var(--cyan) 9%,transparent)}
.banner b{font-weight:700}
.tabs{display:flex;gap:6px;border-bottom:1px solid var(--line);padding:0 var(--pad)}
.tabs button{padding:11px 13px;background:none;border:none;color:var(--muted);cursor:pointer;font-size:12.5px;font-weight:650;border-bottom:2px solid transparent}
.tabs button.on{color:var(--text);border-bottom-color:var(--cyan)}
.mobile-nav{display:none}
@media (max-width:1180px){ .hero{grid-template-columns:1fr} .g4{grid-template-columns:repeat(2,1fr)} }
@media (max-width:900px){
  :root{--nav:0px}
  .nav{display:none}
  main{margin-left:0;padding:calc(var(--top) + 16px) 14px 96px}
  .g2,.g3,.g4{grid-template-columns:1fr}
  .vizwrap{grid-template-columns:1fr} .rail{border-left:none;border-top:1px solid var(--line)}
  .viz{height:300px}
  .top .hide-sm{display:none}
  .mobile-nav{display:flex;position:fixed;left:0;right:0;bottom:0;z-index:70;background:color-mix(in srgb,var(--surface) 94%,transparent);
    backdrop-filter:blur(14px);border-top:1px solid var(--line);padding:6px 4px;justify-content:space-around}
  .mobile-nav a{display:flex;flex-direction:column;align-items:center;gap:3px;color:var(--faint);text-decoration:none;font-size:9.5px;padding:5px 7px;border-radius:9px}
  .mobile-nav a.active{color:var(--cyan);background:color-mix(in srgb,var(--cyan) 12%,transparent)}
  .tbl thead{display:none}
  .tbl tr{display:grid;grid-template-columns:auto 1fr auto;gap:4px 10px;padding:10px 12px;border-bottom:1px solid var(--line)}
  .tbl td{border:none;height:auto;padding:0}
  .tbl td.wide{grid-column:1/-1}
  .shead h2{font-size:21px}
}
</style>
</head>
<body>
<div class="bg"><div class="blob b1"></div><div class="blob b2"></div><div class="blob b3"></div><div class="grid"></div><div class="grain"></div></div>

<header class="top">
  <div class="brand">
    <svg width="30" height="30" viewBox="0 0 32 32" fill="none" aria-hidden="true">
      <defs><linearGradient id="bg1" x1="0" y1="0" x2="32" y2="32"><stop stop-color="var(--indigo)"/><stop offset=".55" stop-color="var(--cyan)"/><stop offset="1" stop-color="var(--magenta)"/></linearGradient></defs>
      <path d="M16 2l12 7v14l-12 7L4 23V9z" stroke="url(#bg1)" stroke-width="1.8" fill="none"/>
      <path d="M16 8l7 4v8l-7 4-7-4v-8z" fill="url(#bg1)" opacity=".22"/>
      <path d="M11.5 16.2l3.2 3.2 6-6.4" stroke="url(#bg1)" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" fill="none"/>
    </svg>
    <div><b>EVOTE</b><small>ledger console</small></div>
  </div>
  <div class="pill hide-sm" id="pillMode"><span class="dot" id="dotMode"></span><span id="txtMode">connecting…</span></div>
  <div class="pill hide-sm"><span class="dot info"></span>height <b id="pillHeight">0</b></div>
  <div class="pill hide-sm" id="pillPeers"><span class="dot"></span>peers <b id="pillPeerCount">0</b></div>
  <div class="spacer"></div>
  <button class="iconbtn on" id="btnSound" data-act="sound" title="Sound on — click to mute" aria-label="Toggle sound">
    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M11 5L6 9H2v6h4l5 4V5z"/><path d="M15.5 8.5a5 5 0 010 7" class="wave"/></svg>
  </button>
  <button class="iconbtn" data-act="theme" title="Cycle palette" aria-label="Cycle palette">
    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="9"/><path d="M12 3a9 9 0 000 18z" fill="currentColor"/></svg>
  </button>
  <button class="iconbtn" data-act="goto-admin" title="Admin area" aria-label="Admin area">
    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M12 2l8 4v6c0 5-3.4 8.6-8 10-4.6-1.4-8-5-8-10V6z"/><path d="M9.5 12l1.8 1.8 3.4-3.6"/></svg>
  </button>
  <div class="walletchip" data-act="goto-vault" id="walletChip" role="button" tabindex="0">
    <div class="avatar" id="wAvatar">?</div>
    <div style="min-width:0"><div class="nm" id="wName">No wallet</div><div class="addr" id="wAddr">create or import</div></div>
  </div>
</header>

<nav class="nav" id="nav">
  <div class="eyebrow">Workspace</div>
  <a href="#overview" data-nav="overview" class="active"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="9" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="16" width="7" height="5" rx="1.5"/></svg>Overview</a>
  <a href="#coins" data-nav="coins"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="9" cy="9" r="6"/><path d="M15.5 4.2a6 6 0 010 15.6M9 15a6 6 0 006 6"/></svg>My coins<span class="count" id="navCoins">0</span></a>
  <a href="#tokens" data-nav="tokens"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2l3 6 7 1-5 5 1 7-6-3-6 3 1-7-5-5 7-1z"/></svg>Tokens<span class="count" id="navTokens">0</span></a>
  <a href="#ballot" data-nav="ballot"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 20h16M7 16V9M12 16V4M17 16v-5"/></svg>Ballot<span class="count" id="navVotes">0</span></a>
  <a href="#rounds" data-nav="rounds"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 12a8 8 0 0 1 14-5.3M20 12a8 8 0 0 1-14 5.3M18 3v4h-4M6 21v-4h4"/></svg>Rounds<span class="count" id="navRounds">0</span></a>
  <a href="#ledger" data-nav="ledger"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 5h16M4 10h16M4 15h10M4 20h7"/></svg>Ledger<span class="count" id="navLines">0</span></a>
  <a href="#peers" data-nav="peers"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="5" r="2.5"/><circle cx="5" cy="18" r="2.5"/><circle cx="19" cy="18" r="2.5"/><path d="M12 7.5L6 16M12 7.5L18 16M7.5 18h9"/></svg>Network<span class="count" id="navPeers">0</span></a>
  <div class="eyebrow">Control</div>
  <a href="#admin" data-nav="admin"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M12 2l8 4v6c0 5-3.4 8.6-8 10-4.6-1.4-8-5-8-10V6z"/></svg>Admin<span class="count" id="navAdmin">locked</span></a>
  <a href="#vault" data-nav="vault"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="12" cy="12" r="3"/><path d="M12 9V7M12 17v-2"/></svg>Vault &amp; settings</a>
  <div class="netcard">
    <h6>Replica</h6>
    <div class="kv"><span>lines</span><b id="ncLines">0</b></div>
    <div class="kv"><span>verified</span><b id="ncVerified">0</b></div>
    <div class="kv"><span>conflicts</span><b id="ncConflicts">0</b></div>
    <div class="kv"><span>last sync</span><b id="ncSync">—</b></div>
    <div class="kv"><span>crypto</span><b id="ncCrypto">…</b></div>
  </div>
</nav>

<main id="main">
  <div id="banner"></div>

  <section id="overview">
    <div class="shead">
      <div><div class="eyebrow">Live replica</div><h2>Treasury &amp; ballot at a glance</h2>
        <p>Every coin is a signed line. Every vote spends one. Your browser verifies the whole chain itself — the server only relays.</p></div>
      <div class="acts">
        <button class="btn" data-act="sync-now"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M21 12a9 9 0 11-3-6.7M21 4v5h-5"/></svg>Sync now</button>
        <button class="btn primary" data-act="quick-vote">Cast a vote</button>
      </div>
    </div>
    <div class="grid g4" style="margin-bottom:16px">
      <div class="stat a"><div class="lb">Coins held</div><div class="vl" id="stCoins">0</div><div class="dl" id="stCoinsSub">unspent, owned by you</div>
        <svg class="spark" width="70" height="46" viewBox="0 0 70 46"><circle cx="46" cy="26" r="20" stroke="var(--cyan)" stroke-width="2" fill="none"/><circle cx="30" cy="20" r="14" stroke="var(--indigo)" stroke-width="2" fill="none"/></svg></div>
      <div class="stat b"><div class="lb">Coins in circulation</div><div class="vl" id="stSupply">0</div><div class="dl" id="stSupplySub">minted by allowlisted issuers</div></div>
      <div class="stat c"><div class="lb">Ballots cast</div><div class="vl" id="stVotes">0</div><div class="dl" id="stVotesSub">weight counted per coin</div></div>
      <div class="stat d"><div class="lb">Ledger lines</div><div class="vl" id="stLines">0</div><div class="dl" id="stLinesSub">append-only, signed</div></div>
    </div>
    <div class="grid hero">
      <div class="card">
        <div class="hd"><h3>Ledger constellation</h3><span class="sub">live gossip &amp; holdings</span>
          <div class="acts"><button class="btn sm ghost" data-act="viz-random">Randomize</button><button class="btn sm ghost" data-act="viz-reset">Reset</button><button class="btn sm" data-act="viz-export">Export PNG</button></div></div>
        <div class="vizwrap">
          <div class="viz"><canvas id="viz"></canvas>
            <div class="hud"><div>nodes <b id="hudNodes">0</b></div><div>in flight <b id="hudParticles">0</b></div><div>fps <b id="hudFps">0</b></div></div>
            <div class="legend"><span><i style="background:var(--amber)"></i>issue</span><span><i style="background:var(--green)"></i>vote</span><span><i style="background:var(--cyan)"></i>transfer</span><span><i style="background:var(--red)"></i>conflict</span></div>
          </div>
          <div class="rail">
            <h6>Visual controls</h6>
            <div class="ctl"><div class="lbl"><span>Orbit speed</span><b id="vSpeedV">1.0×</b></div><input type="range" id="vSpeed" min="0" max="30" value="10" data-viz="speed"></div>
            <div class="ctl"><div class="lbl"><span>Glow</span><b id="vGlowV">100%</b></div><input type="range" id="vGlow" min="0" max="20" value="10" data-viz="glow"></div>
            <div class="ctl"><div class="lbl"><span>Particles</span><b id="vPartsV">1.0×</b></div><input type="range" id="vParts" min="0" max="30" value="10" data-viz="particles"></div>
            <div class="ctl"><div class="lbl"><span>Orbit radius</span><b id="vOrbitV">100%</b></div><input type="range" id="vOrbit" min="4" max="16" value="10" data-viz="orbit"></div>
            <div class="ctl"><div class="lbl"><span>Trail length</span><b id="vTrailV">50%</b></div><input type="range" id="vTrail" min="0" max="20" value="10" data-viz="trails"></div>
            <div class="ctl"><div class="lbl"><span>Node scale</span><b id="vScaleV">1.0×</b></div><input type="range" id="vScale" min="5" max="20" value="10" data-viz="scale"></div>
            <div class="ctl"><div class="lbl"><span>Palette</span></div><select id="vTheme" data-viz="theme"><option value="midnight">Midnight</option><option value="ember">Ember</option><option value="chlorophyll">Chlorophyll</option></select></div>
            <label class="switch"><input type="checkbox" id="vGrid" data-viz="grid" checked><span class="tr"></span>Grid &amp; guides</label>
            <label class="switch"><input type="checkbox" id="vMotion" data-viz="motion" checked><span class="tr"></span>Motion</label>
          </div>
        </div>
      </div>
      <div style="display:grid;gap:16px;align-content:start">
        <div class="card"><div class="hd"><h3>Standings</h3><span class="sub" id="tallySubMini">live</span>
          <div class="acts"><button class="btn sm ghost" data-act="goto-ballot">Open ballot</button></div></div>
          <div class="bd" id="tallyMini"></div></div>
        <div class="card"><div class="hd"><h3>Activity</h3><span class="sub">newest first</span></div>
          <div class="feed" id="feed"></div></div>
      </div>
    </div>
  </section>

  <section id="coins">
    <div class="shead">
      <div><div class="eyebrow">Holdings</div><h2>My coins</h2><p>Each row is an unspent token you own, with its full provenance chain. Select any set and export it as a portable bundle.</p></div>
      <div class="acts">
        <button class="btn" data-act="claim" id="btnClaim">Claim test allowance</button>
        <button class="btn" data-act="export-coins-all">Export all coins</button>
        <button class="btn primary" data-act="receive">Receive / my address</button>
      </div>
    </div>
    <div class="card">
      <div class="hd" style="gap:12px;flex-wrap:wrap">
        <div style="position:relative;flex:1;min-width:200px;max-width:330px">
          <input id="coinQuery" placeholder="Search hash, issuer, label…  ( / )" data-act="coin-query" style="padding-left:32px">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--faint)" stroke-width="2" style="position:absolute;left:10px;top:11px"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
        </div>
        <div class="chips" id="coinFilters">
          <button class="chip on" data-filter="unspent">Unspent</button>
          <button class="chip" data-filter="spent">Spent</button>
          <button class="chip" data-filter="incoming">Received</button>
          <button class="chip" data-filter="all">Everything</button>
        </div>
        <select id="coinSort" data-act="coin-sort" style="width:auto;min-width:150px">
          <option value="newest">Newest first</option><option value="oldest">Oldest first</option>
          <option value="amount">Largest amount</option><option value="hash">Hash A→Z</option><option value="issuer">Issuer</option>
        </select>
        <button class="btn sm ghost" data-act="save-view">Save view</button>
      </div>
      <div id="savedViews" class="bd" style="padding-top:10px;padding-bottom:0"></div>
      <div id="coinBulk"></div>
      <div class="scroll"><table class="tbl"><thead><tr>
        <th style="width:34px"><input type="checkbox" id="coinAll" data-act="coin-select-all" aria-label="Select all"></th>
        <th>Token</th><th>Amount</th><th>Issuer</th><th>Acquired</th><th>State</th><th style="width:150px"></th>
      </tr></thead><tbody id="coinRows"></tbody></table></div>
      <div id="coinEmpty"></div>
    </div>
  </section>

  <section id="tokens">
    <div class="shead">
      <div><div class="eyebrow">One ledger per token</div><h2>Tokens</h2><p>Anyone can start a token here: a symbol, a name and a fixed supply cap. Each token has its own ledger, separate from EVOTE's; its coins move with the same wallet, but they never count as EVOTE and can't vote.</p></div>
      <div class="acts"><button class="btn" data-act="tk-refresh">Refresh</button></div>
    </div>
    <div class="grid g2">
      <div class="card"><div class="hd"><h3>My token balances</h3><span class="sub" id="tkMineSub"></span></div>
        <div class="scroll"><table class="tbl"><thead><tr><th>Token</th><th>Balance</th><th>Coins</th><th style="width:170px"></th></tr></thead><tbody id="tkMine"></tbody></table></div>
        <div id="tkMineEmpty"></div></div>
      <div class="card"><div class="hd"><h3>Create a token</h3><span class="sub" id="tkFeeSub"></span></div>
        <div class="bd">
          <div class="row"><div style="flex:1"><label class="f">Symbol</label><input id="tkSym" placeholder="e.g. ALC" maxlength="10" style="text-transform:uppercase"></div>
            <div style="flex:2"><label class="f">Name</label><input id="tkName" placeholder="e.g. Alice Coin" maxlength="48"></div></div>
          <div class="row" style="margin-top:10px"><div style="flex:1"><label class="f">Supply cap (units, up to 1,000,000,000)</label><input id="tkCap" type="number" min="1" max="1000000000" value="1000000"></div></div>
          <label class="f" style="margin-top:10px">Creation fee</label>
          <div id="tkModes"></div>
          <div class="tiny faint" id="tkFeeNote" style="margin:8px 0"></div>
          <button class="btn mag" style="width:100%" data-act="tk-create">Create token</button>
        </div></div>
    </div>
    <div class="grid g2" style="margin-top:16px">
      <div class="card"><div class="hd"><h3>Mint</h3><span class="sub">tokens you created</span></div>
        <div class="bd" id="tkMintBox"></div></div>
      <div class="card"><div class="hd"><h3>All tokens</h3><span class="sub" id="tkAllSub"></span></div>
        <div class="scroll" style="max-height:340px"><table class="tbl"><thead><tr><th>Token</th><th>Supply</th><th>Creator</th><th></th></tr></thead><tbody id="tkAll"></tbody></table></div></div>
    </div>
  </section>

  <section id="ballot">
    <div class="shead">
      <div><div class="eyebrow">One coin, one ballot</div><h2 id="ballotTitle">Ballot</h2><p id="ballotDesc">Casting a vote spends the coin permanently — the signature is the ballot, the ledger is the count.</p></div>
      <div class="acts"><button class="btn" data-act="export-tally">Export results CSV</button></div>
    </div>
    <div class="grid hero">
      <div class="card"><div class="hd"><h3>Live results</h3><span class="sub" id="tallySub">counting…</span></div>
        <div class="bd" id="tallyFull"></div></div>
      <div class="card"><div class="hd"><h3>Cast your ballot</h3><span class="sub">signed in your browser</span></div>
        <div class="bd">
          <div id="voteOptions"></div>
<div class="field" style="margin-top:14px">
  <label class="f">Coins to spend <span id="voteSelCount" class="badge neutral">0</span></label>
  <div class="row" style="margin-bottom:7px">
    <button class="btn sm ghost" data-act="vote-select-all">All</button>
    <button class="btn sm ghost" data-act="vote-select-none">None</button>
    <button class="btn sm" data-act="vote-add-one">+ Add one</button>
  </div>
  <div id="voteCoinList" style="max-height:190px;overflow:auto;border:1px solid var(--line);border-radius:10px;padding:6px"></div>
  <div class="tiny faint" style="margin-top:6px" id="voteCoinHint"></div>
</div>
<button class="btn primary" style="width:100%" data-act="cast-vote" id="btnVote">Sign &amp; cast ballot</button>
          <div class="tiny faint" style="margin-top:10px">Your wallet signs <span class="mono">SIGNED_VOTE</span> locally. The coin is marked spent and can never vote twice.</div>
        </div></div>
    </div>
    <div class="card" style="margin-top:16px"><div class="hd"><h3>My ballots</h3><span class="sub" id="myVotesSub"></span></div>
      <div class="scroll" style="max-height:300px"><table class="tbl"><thead><tr><th>Choice</th><th>Coin</th><th>Weight</th><th>When</th></tr></thead><tbody id="myVoteRows"></tbody></table></div>
      <div id="myVoteEmpty"></div></div>
  </section>
  <section id="rounds">
    <div class="shead"><div><div class="eyebrow">Votes that don't spend your coins</div><h2>Ballot rounds</h2>
      <p>Every coin counts once per round and stays yours - a new round lets the same coins vote again. EVOTE rounds are opened by the issuers; a token's creator can open rounds where only that token's coins vote.</p></div></div>
    <div id="roundsList"></div>
    <div class="card" style="margin-top:14px"><div class="hd"><h3>Open a round</h3><span class="sub" id="rnWho"></span></div><div class="bd">
      <div class="field"><label class="f">For</label><select id="rnAsset"></select></div>
      <div class="field"><label class="f">Question</label><input id="rnQ" maxlength="200" placeholder="e.g. Which logo should we use?"></div>
      <div class="field"><label class="f">Answers - one per line (2 to 12)</label><textarea id="rnOpts" rows="4" placeholder="Red&#10;Blue"></textarea></div>
      <div class="field"><label class="f">Closes after (hours; 0 = when you close it)</label><input id="rnHours" type="number" min="0" value="0"></div>
      <button class="btn primary" data-act="round-open" id="rnBtn">Sign &amp; open the round</button>
    </div></div>
  </section>

  <section id="ledger">
    <div class="shead">
      <div><div class="eyebrow">Append-only history</div><h2>Ledger</h2><p>Raw signed lines, verified with Ed25519 in this tab. Import a ledger file to merge another replica's history.</p></div>
      <div class="acts">
        <button class="btn" data-act="import-ledger">Import voucher</button>
        <button class="btn" data-act="export-ledger">Export ledger</button>
        <button class="btn ghost" data-act="export-ledger-txt">Raw .txt</button>
      </div>
    </div>
    <div class="card">
      <div class="hd" style="gap:12px;flex-wrap:wrap">
        <div class="chips" id="ledgerFilters">
          <button class="chip on" data-lfilter="all">All</button><button class="chip" data-lfilter="SIGNED_ISSUE">Issues</button>
          <button class="chip" data-lfilter="SIGNED_VOTE">Votes</button><button class="chip" data-lfilter="SIGNED_TRANSFER">Transfers</button>
          <button class="chip" data-lfilter="bad">Rejected</button>
        </div>
        <input id="ledgerQuery" placeholder="Search signer, token, candidate…" data-act="ledger-query" style="flex:1;min-width:180px;max-width:320px">
        <span class="tiny faint" id="ledgerCount"></span>
      </div>
      <div class="scroll"><table class="tbl"><thead><tr><th style="width:64px">#</th><th>Type</th><th>Signer</th><th>Token / payload</th><th>When</th><th style="width:90px">Verify</th></tr></thead><tbody id="ledgerRows"></tbody></table></div>
      <div class="bd" id="ledgerMore"></div>
    </div>
  </section>

  <section id="peers">
    <div class="shead">
      <div><div class="eyebrow">Transport</div><h2>Network</h2><p>The bulletin board is always on. WebRTC adds direct browser-to-browser gossip on top — same signed lines, no server in the path.</p></div>
      <div class="acts"><button class="btn" data-act="mesh-leave" id="btnMeshLeave" style="display:none">Leave room</button></div>
    </div>
    <div class="grid g2">
      <div class="card"><div class="hd"><h3>Bulletin board</h3><span class="sub" id="bbSub">—</span></div>
        <div class="bd">
          <dl class="kv2" id="bbInfo"></dl>
          <div class="row" style="margin-top:14px">
            <label class="switch"><input type="checkbox" id="prefAuto" data-pref="autoSync" checked><span class="tr"></span>Auto-sync</label>
            <div style="flex:1;min-width:150px"><div class="lbl tiny muted" style="display:flex;justify-content:space-between"><span>Interval</span><b id="syncSecV">6s</b></div>
              <input type="range" id="prefSync" min="2" max="30" value="6" data-pref="syncSec"></div>
          </div>
          <div class="progress" style="margin-top:12px"><i id="syncBar" style="width:0%"></i></div>
        </div></div>
      <div class="card"><div class="hd"><h3>WebRTC mesh</h3><span class="sub" id="meshSub">not joined</span></div>
        <div class="bd">
          <div class="row"><input id="meshRoom" placeholder="room name" value="evote-main" style="flex:1;min-width:140px">
            <button class="btn primary" data-act="mesh-join" id="btnMeshJoin">Join</button></div>
          <div class="tiny faint" style="margin-top:8px" id="iceInfo">ICE servers load when you join.</div>
          <div id="peerList" style="margin-top:12px"></div>
        </div></div>
    </div>
    <div class="card" style="margin-top:16px"><div class="hd"><h3>Sneakernet</h3><span class="sub">paste signed lines from any replica</span>
      <div class="acts"><button class="btn sm primary" data-act="paste-ingest">Verify &amp; merge</button></div></div>
      <div class="bd"><textarea id="pasteBox" rows="4" placeholder="SIGNED_ISSUE|1|LS0tLS1CRUdJTiBQVUJMSUMgS0VZLS0tLS0…|1794806258|nonce|tokenhash|owner|1|signature"></textarea></div></div>
  </section>

  <section id="admin">
    <div class="shead">
      <div><div class="eyebrow">Restricted</div><h2>Admin &amp; treasury</h2><p>Only allowlisted issuer keys can mint. Everything here is gated by the admin token; users never need it.</p></div>
      <div class="acts" id="adminActs"></div>
    </div>
    <div id="adminBody"></div>
  </section>

  <section id="vault">
    <div class="shead">
      <div><div class="eyebrow">Keys &amp; preferences</div><h2>Vault</h2><p>Your wallet is a passphrase-encrypted file that only ever lives in this browser. Export it, carry it, import it anywhere.</p></div>
      <div class="acts"><button class="btn" data-act="wallet-export">Export wallet file</button><button class="btn" data-act="wallet-import">Import wallet</button></div>
    </div>
    <div class="grid g2">
      <div class="card"><div class="hd"><h3>Wallet</h3><span class="sub" id="vaultState">—</span></div><div class="bd" id="vaultWallet"></div></div>
      <div class="card"><div class="hd"><h3>Console preferences</h3><span class="sub">applied live</span></div>
        <div class="bd">
          <div class="field"><label class="f">Palette</label><select data-pref="theme" id="prefTheme"><option value="midnight">Midnight — indigo / cyan</option><option value="ember">Ember — amber / coral</option><option value="chlorophyll">Chlorophyll — teal / lime</option></select></div>
          <div class="field"><label class="f">Density</label><select data-pref="density" id="prefDensity"><option value="comfortable">Comfortable</option><option value="compact">Compact</option></select></div>
          <div class="row" style="gap:18px;margin-bottom:13px">
            <label class="switch"><input type="checkbox" data-pref="motion" id="prefMotion" checked><span class="tr"></span>Motion</label>
            <label class="switch"><input type="checkbox" data-pref="sound" id="prefSound" checked><span class="tr"></span>Sound</label>
            <label class="switch"><input type="checkbox" data-pref="verify" id="prefVerify" checked><span class="tr"></span>Verify on import</label>
          </div>
          <div class="field"><label class="f">Data</label>
            <div class="row"><button class="btn sm" data-act="export-all">Export everything</button>
              <button class="btn sm" data-act="import-ledger">Import voucher</button>
              <button class="btn sm danger" data-act="clear-ledger">Clear local replica</button></div></div>
        </div></div>
    </div>
    <div class="grid g2" style="margin-top:16px">
      <div class="card"><div class="hd"><h3>Protocol</h3><span class="sub">wire compatible with EVOTE newer3</span></div>
        <div class="bd"><div class="codebox">TYPE|1|pubkey|ts|nonce|fields…|signature
SIGNED_ISSUE    |tokenHash|owner|amount
SIGNED_VOTE     |candidateB64|tokenHash
SIGNED_TRANSFER |tokenHash|receiver|amount|expiry
TYPE|2|E2address|ts|nonce|fields…|key|ed25519 sig|ML-DSA sig</div>
          <dl class="kv2" style="margin-top:13px">
            <dt>Signatures</dt><dd>Ed25519 (RFC 8032), pure JS in this tab · E2 lines: Ed25519 AND ML-DSA-44 (FIPS 204)</dd>
            <dt>Key id</dt><dd>base64(PEM SPKI) — same as the Qt/OpenSSL node · E2 = sha256 of both public keys</dd>
            <dt>Token id</dt><dd>sha256(base64(32 random bytes))</dd>
            <dt>Wallet file</dt><dd>PBKDF2-HMAC-SHA256 → HMAC stream cipher, encrypt-then-MAC · v4 adds the ML-DSA key</dd>
            <dt>Ordering</dt><dd>deterministic replay by (ts, hash); forks logged as conflicts</dd>
          </dl></div></div>
      <div class="card"><div class="hd"><h3>Crypto self-test</h3><span class="sub" id="selftestSub">running…</span></div>
        <div class="bd" id="selftestBody"></div></div>
    </div>
  </section>
</main>

<div class="mobile-nav" id="mnav">
  <a href="#overview" data-nav="overview" class="active"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="9" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="16" width="7" height="5" rx="1.5"/></svg>Home</a>
  <a href="#coins" data-nav="coins"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="9" cy="9" r="6"/><path d="M15.5 4.2a6 6 0 010 15.6"/></svg>Coins</a>
  <a href="#tokens" data-nav="tokens"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2l3 6 7 1-5 5 1 7-6-3-6 3 1-7-5-5 7-1z"/></svg><span>Tokens</span></a>
  <a href="#ballot" data-nav="ballot"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 20h16M7 16V9M12 16V4M17 16v-5"/></svg>Vote</a>
  <a href="#ledger" data-nav="ledger"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 5h16M4 10h16M4 15h10M4 20h7"/></svg>Ledger</a>
  <a href="#vault" data-nav="vault"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="12" cy="12" r="3"/></svg>Vault</a>
</div>

<div class="scrim" id="scrim" data-act="close-all"></div>
<aside class="drawer" id="drawer" role="dialog" aria-modal="true" aria-label="Details">
  <div class="dh"><h3 id="drawerTitle">Details</h3><div style="flex:1"></div><button class="iconbtn" data-act="close-all" aria-label="Close">✕</button></div>
  <div class="db" id="drawerBody"></div>
</aside>
<div class="modal" id="modal" role="dialog" aria-modal="true"><div class="mh" id="modalHead"></div><div class="mb" id="modalBody"></div></div>
<div class="toasts" id="toasts"></div>
<input type="file" id="filePick" accept=".json,.txt,.evote,application/json,text/plain" style="display:none">

<script>
/*! evote-pq.min.js - bundle of @noble/post-quantum 0.7.1, @noble/curves 2.4.0, @noble/hashes 2.4.0
 * Each: The MIT License (MIT), Copyright (c) 2022-2024 Paul Miller (https://paulmillr.com)
 * Permission is hereby granted, free of charge, to any person obtaining a copy
 * of this software and associated documentation files (the “Software”), to deal
 * in the Software without restriction, including without limitation the rights
 * to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 * copies of the Software, and to permit persons to whom the Software is
 * furnished to do so, subject to the following conditions:
 * 
 * The above copyright notice and this permission notice shall be included in
 * all copies or substantial portions of the Software.
 * 
 * THE SOFTWARE IS PROVIDED “AS IS”, WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 * OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN
 * THE SOFTWARE. */
(()=>{var Gr=Object.defineProperty;var Kr=(t,e,n)=>e in t?Gr(t,e,{enumerable:!0,configurable:!0,writable:!0,value:n}):t[e]=n;var x=(t,e,n)=>Kr(t,typeof e!="symbol"?e+"":e,n);function Qt(t){return t instanceof Uint8Array||ArrayBuffer.isView(t)&&t.constructor.name==="Uint8Array"&&"BYTES_PER_ELEMENT"in t&&t.BYTES_PER_ELEMENT===1}var Be=t=>t?`"${t}" `:"";function rt(t,e=""){if(typeof t!="number")throw new TypeError(Be(e)+"expected number, got "+typeof t);if(!Number.isSafeInteger(t)||t<0)throw new RangeError(Be(e)+"expected integer >= 0, got "+t);return t}function In(t,e=""){if(typeof t!="boolean")throw new TypeError(Be(e)+"expected boolean, got type="+typeof t);return t}function H(t,e,n=""){if(Qt(t)&&(e===void 0||t.length===e))return t;e!==void 0&&rt(e,"length");let o=Qt(t),r=e!==void 0?` of length ${e}`:"",s=o?`length=${t.length}`:`type=${typeof t}`,i=Be(n)+"expected Uint8Array"+r+", got "+s;throw o?new RangeError(i):new TypeError(i)}function Nn(t){if(typeof t!="function"||typeof t.create!="function")throw new TypeError("expected hash wrapped by utils.createHasher");if(rt(t.outputLen),rt(t.blockLen),t.outputLen<1||t.blockLen<1)throw new Error("hash blockLen / outputLen must be >= 1")}var Wr=(t,e)=>{if(t===null||typeof t!="object"||Array.isArray(t))throw new TypeError((e==="object"?"":`"${e}" `)+"expected object, got type="+typeof t)},vn=(t,e)=>{Wr(t,e);let n=Object.getPrototypeOf(t);if(n!==Object.prototype&&n!==null)throw new TypeError(`"${e}" expected plain object`);if(Object.hasOwn(t,"__proto__"))throw new TypeError(`"${e}.__proto__" is not allowed`)};function Jt(t,e=!0){if(t.destroyed)throw new Error("hash was destroyed");if(e&&t.finished)throw new Error("digest() was already called")}function Te(t,e){H(t,void 0,"output");let n=e.outputLen;if(!(t.length>=n))throw new RangeError('"output" expected length >= '+n)}function ze(t){return new Uint32Array(t.buffer,t.byteOffset,Math.floor(t.byteLength/4))}function Lt(...t){for(let e=0;e<t.length;e++)t[e].fill(0)}function Oe(t){return new DataView(t.buffer,t.byteOffset,t.byteLength)}function xt(t,e){return t<<32-e|t>>>e}var Mn=new Uint8Array(new Uint32Array([287454020]).buffer)[0]===68;function Vr(t){return t<<24&4278190080|t<<8&16711680|t>>>8&65280|t>>>24&255}function Qr(t){for(let e=0;e<t.length;e++)t[e]=Vr(t[e]);return t}var $e=Mn?t=>t:Qr,Fn=typeof Uint8Array.from([]).toHex=="function"&&typeof Uint8Array.fromHex=="function",Jr=Array.from({length:256},(t,e)=>e.toString(16).padStart(2,"0"));function te(t){if(H(t),Fn)return t.toHex();let e="";for(let n=0;n<t.length;n++)e+=Jr[t[n]];return e}function Ln(t){return t>=48&&t<=57?t-48:t>=65&&t<=70?t-55:t>=97&&t<=102?t-87:void 0}function Ae(t){if(typeof t!="string")throw new TypeError("hex string expected, got "+typeof t);if(Fn)try{return Uint8Array.fromHex(t)}catch(r){throw r instanceof SyntaxError?new RangeError(r.message):r}let e=t.length,n=e/2;if(e%2)throw new RangeError("hex string expected, got unpadded hex of length "+e);let o=new Uint8Array(n);for(let r=0,s=0;r<n;r++,s+=2){let i=Ln(t.charCodeAt(s)),c=Ln(t.charCodeAt(s+1));if(i===void 0||c===void 0){let f=t[s]+t[s+1];throw new RangeError('hex string expected, got non-hex character "'+f+'" at index '+s)}o[r]=i*16+c}return o}function ee(...t){let e=0;for(let o=0;o<t.length;o++){let r=t[o];H(r),e+=r.length}let n=new Uint8Array(e);for(let o=0,r=0;o<t.length;o++){let s=t[o];n.set(s,r),r+=s.length}return n}function Ze(t,e,n="opts"){return vn(t,"defaults"),e!==void 0&&vn(e,n),Object.assign(Object.create(null),t,e)}function ce(t,e={}){if(typeof t!="function")throw new TypeError('"hashCons" expected function, got type='+typeof t);e=Ze({},e,"info");let n=(r,s)=>t(s).update(r).digest(),o=t(void 0);return n.outputLen=o.outputLen,n.blockLen=o.blockLen,n.canXOF=o.canXOF,n.create=r=>t(r),Object.assign(n,e),Object.freeze(n)}function _e(t=32){rt(t,"bytesLength");let e=typeof globalThis=="object"?globalThis.crypto:null;if(typeof e?.getRandomValues!="function")throw new Error("crypto.getRandomValues must be defined");if(t>65536)throw new RangeError(`"bytesLength" expected <= 65536, got ${t}`);return e.getRandomValues(new Uint8Array(t))}var ne=t=>({oid:Uint8Array.from([6,9,96,134,72,1,101,3,4,2,t])});/*! noble-curves - MIT License (c) 2022 Paul Miller (paulmillr.com) */function fe(t,e,n=()=>{}){if(!Array.isArray(t))throw new TypeError(`"${e}" expected array, got type=${typeof t}`);for(let o=0;o<t.length;o++)n(t[o],`${e}[${o}]`);return t}var ut=(t,e,n)=>H(t,e,n),Pe=rt;function It(t,e="object"){if(t===null||typeof t!="object"||Array.isArray(t))throw new TypeError(e==="object"?"expected valid options object":`"${e}" expected object, got type=${typeof t}`);return t}function Pt(t,e){if(typeof t!="function")throw new TypeError(`"${e}" is invalid: expected function, got ${typeof t}`);return t}var jn=te,Ye=(...t)=>ee(...t),Cn=t=>Ae(t),ae=Qt,Xe=t=>_e(t),Se=BigInt(0),kn=BigInt(1),to=t=>t?`"${t}" `:"";function bt(t,e=""){if(typeof t!="boolean")throw new TypeError(to(e)+"expected boolean, got type="+typeof t);return t}function eo(t){if(typeof t=="bigint"){if(!Nt(t))throw new RangeError("positive bigint expected, got "+t)}else Pe(t);return t}function re(t,e=""){if(typeof t!="number"){let n=e&&`"${e}" `;throw new TypeError(n+"expected number, got type="+typeof t)}if(!Number.isSafeInteger(t)){let n=e&&`"${e}" `;throw new RangeError(n+"expected safe integer, got "+t)}}function Dn(t){if(typeof t!="string")throw new TypeError("hex string expected, got "+typeof t);return t===""?Se:BigInt("0x"+t)}function Re(t){return Dn(te(t))}function oe(t){return Dn(te(ue(H(t)).reverse()))}function Ge(t,e){if(rt(e),e===0)throw new Error("zero output length is invalid");t=eo(t);let n=e*2,o=t.toString(16);if(o.length>n)throw new RangeError("number is too large");return Ae(o.padStart(n,"0"))}function qn(t,e){return Ge(t,e).reverse()}function ue(t){return Uint8Array.from(ut(t))}function Nt(t){return typeof t=="bigint"&&Se<=t}function Ke(t,e,n){return Nt(t)&&Nt(e)&&Nt(n)&&e<=t&&t<n}function We(t,e,n,o){if(!Ke(e,n,o))throw new RangeError("expected valid "+t+": "+n+" <= n < "+o+", got "+e)}function Ve(t){if(t<Se)throw new Error("expected non-negative bigint, got "+t);return t===Se?0:t.toString(2).length}var Hn=t=>(re(t,"n"),(kn<<BigInt(t))-kn);function Tt(t,e={},n={},o="object"){It(t,o),It(e,"fields"),It(n,"optFields");function r(i,c,f){let a=o==="object"?`param "${String(i)}"`:`"${o}.${String(i)}"`,l=t[i];if(!Object.hasOwn(t,i)&&(f?l!==void 0:c!=="function"))throw new TypeError(`${a} is invalid: expected own property`);if(f&&l===void 0)return;let h=typeof l;if(h!==c||l===null)throw new TypeError(`${a} is invalid: expected ${c}, got ${h}`)}let s=(i,c)=>Object.entries(i).forEach(([f,a])=>r(f,a,c));s(e,!1),s(n,!0)}var ve=BigInt(4294967295),Un=BigInt(32);function no(t,e=!1){return e?{h:Number(t&ve),l:Number(t>>Un&ve)}:{h:Number(t>>Un&ve)|0,l:Number(t&ve)|0}}function Le(t,e=!1){let n=t.length,o=new Uint32Array(n),r=new Uint32Array(n);for(let s=0;s<n;s++){let{h:i,l:c}=no(t[s],e);[o[s],r[s]]=[i,c]}return[o,r]}var ro=t=>t/2**32|0,oo=t=>t>>>0;function zn(t,e,n,o){let r=ro(n),s=oo(n);t.setUint32(e,o?s:r,o),t.setUint32(e+4,o?r:s,o)}var Qe=(t,e,n)=>t>>>n,Je=(t,e,n)=>t<<32-n|e>>>n,Yt=(t,e,n)=>t>>>n|e<<32-n,Xt=(t,e,n)=>t<<32-n|e>>>n,le=(t,e,n)=>t<<64-n|e>>>n-32,de=(t,e,n)=>t>>>n-32|e<<64-n;function Ot(t,e,n,o){let r=(e>>>0)+(o>>>0);return{h:t+n+(r/2**32|0)|0,l:r|0}}var $n=(t,e,n)=>(t>>>0)+(e>>>0)+(n>>>0),Zn=(t,e,n,o)=>e+n+o+(t/2**32|0)|0,Pn=(t,e,n,o)=>(t>>>0)+(e>>>0)+(n>>>0)+(o>>>0),Yn=(t,e,n,o,r)=>e+n+o+r+(t/2**32|0)|0,Xn=(t,e,n,o,r)=>(t>>>0)+(e>>>0)+(n>>>0)+(o>>>0)+(r>>>0),Gn=(t,e,n,o,r,s)=>e+n+o+r+s+(t/2**32|0)|0;var io=BigInt(0),he=BigInt(1),co=BigInt(2),fo=BigInt(7),ao=BigInt(256),uo=BigInt(113),Vn=[],Qn=[],Jn=[];for(let t=0,e=he,n=1,o=0;t<24;t++){[n,o]=[o,(2*n+3*o)%5],Vn.push(2*(5*o+n)),Qn.push((t+1)*(t+2)/2%64);let r=io;for(let s=0;s<7;s++)e=(e<<he^(e>>fo)*uo)%ao,e&co&&(r^=he<<(he<<BigInt(s))-he);Jn.push(r)}var tr=Le(Jn,!0),lo=tr[0],ho=tr[1],po=(t,e,n)=>t<<n|e>>>32-n,xo=(t,e,n)=>e<<n|t>>>32-n,bo=(t,e,n)=>e<<n-32|t>>>64-n,yo=(t,e,n)=>t<<n-32|e>>>64-n,Kn=(t,e,n)=>n>32?bo(t,e,n):po(t,e,n),Wn=(t,e,n)=>n>32?yo(t,e,n):xo(t,e,n),se=new Uint32Array(5*2);function go(t,e=24){if(!(t instanceof Uint32Array))throw new TypeError('"s" expected Uint32Array(50), got type='+typeof t);if(t.length!==50)throw new RangeError('"s" expected Uint32Array(50), got length='+t.length);if(rt(e,"rounds"),e<1||e>24)throw new Error('"rounds" expected integer 1..24');for(let n=24-e;n<24;n++){for(let s=0;s<10;s++)se[s]=t[s]^t[s+10]^t[s+20]^t[s+30]^t[s+40];for(let s=0;s<10;s+=2){let i=(s+8)%10,c=(s+2)%10,f=se[c],a=se[c+1],l=Kn(f,a,1)^se[i],h=Wn(f,a,1)^se[i+1];for(let d=0;d<50;d+=10)t[s+d]^=l,t[s+d+1]^=h}let o=t[2],r=t[3];for(let s=0;s<24;s++){let i=Qn[s],c=Kn(o,r,i),f=Wn(o,r,i),a=Vn[s];o=t[a],r=t[a+1],t[a]=c,t[a+1]=f}for(let s=0;s<50;s+=10){let i=t[s],c=t[s+1],f=t[s+2],a=t[s+3];t[s]^=~t[s+2]&t[s+4],t[s+1]^=~t[s+3]&t[s+5],t[s+2]^=~t[s+4]&t[s+6],t[s+3]^=~t[s+5]&t[s+7],t[s+4]^=~t[s+6]&t[s+8],t[s+5]^=~t[s+7]&t[s+9],t[s+6]^=~t[s+8]&i,t[s+7]^=~t[s+9]&c,t[s+8]^=~i&f,t[s+9]^=~c&a}t[0]^=lo[n],t[1]^=ho[n]}Lt(se)}var tn=class t{constructor(e,n,o,r=!1,s=24){x(this,"state");x(this,"pos",0);x(this,"posOut",0);x(this,"finished",!1);x(this,"state32");x(this,"destroyed",!1);x(this,"blockLen");x(this,"suffix");x(this,"outputLen");x(this,"canXOF");x(this,"enableXOF",!1);x(this,"rounds");if(rt(e,"blockLen"),rt(n,"suffix"),rt(s,"rounds"),In(r,"enableXOF"),this.blockLen=e,this.suffix=n,this.outputLen=o,this.enableXOF=r,this.canXOF=r,this.rounds=s,rt(o,"outputLen"),!(0<e&&e<200))throw new Error('"blockLen" must be 1..199');this.state=new Uint8Array(200),this.state32=ze(this.state)}clone(){return this._cloneInto()}keccak(){$e(this.state32),go(this.state32,this.rounds),$e(this.state32),this.posOut=0,this.pos=0}update(e){Jt(this),H(e);let{blockLen:n,state:o,state32:r}=this,s=e.length,i=n%4===0&&e.byteOffset%4===0,c=n/4,f=i&&s>=n?ze(e):void 0;for(let a=0;a<s;){if(f!==void 0&&this.pos===0&&a%4===0&&s-a>=n){for(let h=0,d=a/4;h<c;h++)r[h]^=f[d+h];a+=n,this.pos=n,this.keccak();continue}let l=Math.min(n-this.pos,s-a);for(let h=0;h<l;h++)o[this.pos++]^=e[a++];this.pos===n&&this.keccak()}return this}finish(){if(this.finished)return;this.finished=!0;let{state:e,suffix:n,pos:o,blockLen:r}=this;e[o]^=n,n&128&&o===r-1&&this.keccak(),e[r-1]^=128,this.keccak()}writeInto(e){Jt(this,!1),H(e),this.finish();let n=this.state,{blockLen:o}=this;for(let r=0,s=e.length;r<s;){this.posOut>=o&&this.keccak();let i=Math.min(o-this.posOut,s-r);e.set(n.subarray(this.posOut,this.posOut+i),r),this.posOut+=i,r+=i}return e}xofInto(e){if(!this.enableXOF)throw new Error("XOF is not enabled");return this.writeInto(e)}xof(e){return rt(e),this.xofInto(new Uint8Array(e))}digestInto(e){if(Te(e,this),this.finished)throw new Error("digest() was already called");this.writeInto(e.length===this.outputLen?e:e.subarray(0,this.outputLen)),this.destroy()}digest(){let e=new Uint8Array(this.outputLen);return this.digestInto(e),e}destroy(){this.destroyed=!0,Lt(this.state)}_cloneInto(e){let{blockLen:n,suffix:o,outputLen:r,rounds:s,enableXOF:i}=this;return e||(e=new t(n,o,r,i,s)),e.blockLen=n,e.state32.set(this.state32),e.pos=this.pos,e.posOut=this.posOut,e.finished=this.finished,e.rounds=s,e.suffix=o,e.outputLen=r,e.enableXOF=i,e.canXOF=this.canXOF,e.destroyed=this.destroyed,e}};var er=(t,e,n,o={})=>ce((r={})=>(r=Ze({},r),new tn(e,t,r.dkLen===void 0?n:r.dkLen,!0)),o),nr=er(31,168,16,ne(11)),lt=er(31,136,32,ne(12));/*! noble-curves - MIT License (c) 2022 Paul Miller (paulmillr.com) */var tt=BigInt(0),K=BigInt(1),Gt=BigInt(2),sr=BigInt(3),en=BigInt(4),ir=BigInt(5),wo=BigInt(7),cr=BigInt(8),mo=BigInt(9),Eo=BigInt(15),fr=BigInt(16),Bo=BigInt("0x10000000000000000");function J(t,e){if(e<=tt)throw new Error("mod: expected positive modulus, got "+e);let n=t%e;return n>=tt?n:e+n}function To(t,e,n){if(n<=K)throw new Error("pow: expected modulus > 1, got "+n);if(typeof e!="bigint")throw new TypeError("invalid exponent: expected bigint, got "+typeof e);if(e<tt)throw new Error("invalid exponent, negatives unsupported");if(e===tt)return K;if(e===K)return t;let o=t%n;if(o<tt&&(o+=n),e<Bo){let c=K;for(;e>tt;)e&K&&(c=c*o%n),o=o*o%n,e>>=K;return c}let r=[];for(;e>tt;)r.push(Number(e&Eo)),e>>=en;let s=new Array(16);s[0]=K,s[1]=o;for(let c=2;c<16;c++)s[c]=s[c-1]*o%n;let i=s[r[r.length-1]];for(let c=r.length-2;c>=0;c--){i=i*i%n,i=i*i%n,i=i*i%n,i=i*i%n;let f=r[c];f!==0&&(i=i*s[f]%n)}return i}function yt(t,e,n){if(n<=K)throw new Error("pow2: expected modulus > 1, got "+n);if(e<tt)throw new Error("pow2: expected non-negative exponent, got "+e);let o=t;for(;e-- >tt;)o*=o,o%=n;return o}function rr(t,e){if(t===tt)throw new Error("invert: expected non-zero number");if(e<=K)throw new Error("invert: expected modulus > 1, got "+e);let n=J(t,e),o=e,r=tt,s=K;for(;n!==tt;){let c=o/n,f=o-n*c,a=r-s*c;o=n,n=f,r=s,s=a}if(o!==K)throw new Error("invert: does not exist");return J(r,e)}function nn(t,e,n){let o=t;if(!o.eql(o.sqr(e),n))throw new Error("Cannot find square root")}function rn(t,e){if((t&K)===tt)throw new Error(e+": expected odd modulus, got "+t)}function ar(t,e){let n=t,o=(n.ORDER+K)/en,r=n.pow(e,o);return nn(n,r,e),r}function Oo(t,e){let n=t,o=(n.ORDER-ir)/cr,r=n.mul(e,Gt),s=n.pow(r,o),i=n.mul(e,s),c=n.mul(n.mul(i,Gt),s),f=n.mul(i,n.sub(c,n.ONE));return nn(n,f,e),f}function Ao(t){let e=Me(t),n=ur(t),o=n(e,e.neg(e.ONE)),r=n(e,o),s=n(e,e.neg(o)),i=(t+wo)/fr;return(c,f)=>{let a=c,l=a.pow(f,i),h=a.mul(l,o),d=a.mul(l,r),m=a.mul(l,s),_=a.eql(a.sqr(h),f),S=a.eql(a.sqr(d),f);l=a.cmov(l,h,_),h=a.cmov(m,d,S);let L=a.eql(a.sqr(h),f),D=a.cmov(l,h,L);return nn(a,D,f),D}}function ur(t){if(t<sr)throw new Error("sqrt is not defined for small field");rn(t,"tonelliShanks");let e=t-K,n=0;for(;e%Gt===tt;)e/=Gt,n++;let o=Gt,r=Me(t);for(;pe(r,o)===1;)if(o++>1e3)throw new Error("Cannot find square root: probably non-prime P");if(n===1)return ar;let s=r.pow(o,e),i=(e+K)/Gt;return function(f,a){let l=f;if(l.is0(a))return a;if(pe(l,a)!==1)throw new Error("Cannot find square root");let h=n,d=l.mul(l.ONE,s),m=l.pow(a,e),_=l.pow(a,i);for(;!l.eql(m,l.ONE);){if(l.is0(m))throw new Error("Cannot find square root: probably non-prime P");let S=1,L=l.sqr(m);for(;!l.eql(L,l.ONE);)if(S++,L=l.sqr(L),S===h)throw new Error("Cannot find square root");let D=K<<BigInt(h-S-1),M=l.pow(d,D);h=S,d=l.sqr(M),m=l.mul(m,d),_=l.mul(_,M)}return _}}function _o(t){return rn(t,"Fp.sqrt"),t%en===sr?ar:t%cr===ir?Oo:t%fr===mo?Ao(t):ur(t)}var lr=(t,e)=>(J(t,e)&K)===K,So=["create","isValid","is0","neg","inv","sqrt","sqr","eql","add","sub","mul","pow","div","addN","subN","mulN","sqrN"];function ie(t){if(It(t,"field"),typeof t.ORDER!="bigint")throw new TypeError('param "ORDER" is invalid: expected bigint, got '+typeof t.ORDER);re(t.BYTES,"BYTES"),re(t.BITS,"BITS");for(let e of So)Pt(t[e],"field."+e);if(t.BYTES<1||t.BITS<1)throw new Error("invalid field: expected BYTES/BITS > 0");if(t.ORDER<=K)throw new Error("invalid field: expected ORDER > 1, got "+t.ORDER);return t}function Ne(t,e,n=!1){ie(t),fe(e,"nums"),bt(n,"passZero");let o=t,r=new Array(e.length).fill(n?o.ZERO:void 0),s=e.reduce((c,f,a)=>o.is0(f)?c:(r[a]=c,o.mul(c,f)),o.ONE),i=o.inv(s);return e.reduceRight((c,f,a)=>o.is0(f)?c:(r[a]=o.mul(c,r[a]),o.mul(c,f)),i),r}function pe(t,e){ie(t);let n=t;rn(n.ORDER,"FpLegendre");let o=(n.ORDER-K)/Gt,r=n.pow(e,o),s=n.eql(r,n.ONE),i=n.eql(r,n.ZERO),c=n.eql(r,n.neg(n.ONE));if(!s&&!i&&!c)throw new Error("invalid Legendre symbol result");return s?1:i?0:-1}function Ro(t,e){if(e!==void 0&&Pe(e),t<=tt)throw new Error("invalid n length: expected positive n, got "+t);if(e!==void 0&&e<1)throw new Error("invalid n length: expected positive bit length, got "+e);let n=Ve(t);if(e!==void 0&&e<n)throw new Error(`invalid n length: expected nBitLength (${e}) >= bitLen(n) (${n})`);let o=e!==void 0?e:n,r=Math.ceil(o/8);return{nBitLength:o,nByteLength:r}}var or=new WeakMap,Ie=class{constructor(e,n={}){x(this,"ORDER");x(this,"BITS");x(this,"BYTES");x(this,"isLE");x(this,"ZERO",tt);x(this,"ONE",K);x(this,"_lengths");x(this,"_mod");if(e<=K)throw new Error("invalid field: expected ORDER > 1, got "+e);let o;this.isLE=!1,n!=null&&typeof n=="object"&&(typeof n.BITS=="number"&&(o=n.BITS),typeof n.sqrt=="function"&&Object.defineProperty(this,"sqrt",{value:n.sqrt,enumerable:!0}),typeof n.isLE=="boolean"&&(this.isLE=n.isLE),n.allowedLengths&&(this._lengths=Object.freeze(n.allowedLengths.slice())),typeof n.modFromBytes=="boolean"&&(this._mod=n.modFromBytes));let{nBitLength:r,nByteLength:s}=Ro(e,o);if(s>2048)throw new Error("invalid field: expected ORDER of <= 2048 bytes");this.ORDER=e,this.BITS=r,this.BYTES=s,Object.freeze(this)}create(e){return J(e,this.ORDER)}isValid(e){if(typeof e!="bigint")throw new TypeError("invalid field element: expected bigint, got "+typeof e);return tt<=e&&e<this.ORDER}is0(e){return e===tt}isValidNot0(e){return!this.is0(e)&&this.isValid(e)}isOdd(e){return(e&K)===K}neg(e){return J(-e,this.ORDER)}eql(e,n){return e===n}sqr(e){return J(e*e,this.ORDER)}add(e,n){return J(e+n,this.ORDER)}sub(e,n){return J(e-n,this.ORDER)}mul(e,n){return J(e*n,this.ORDER)}pow(e,n){return To(e,n,this.ORDER)}div(e,n){return J(e*rr(n,this.ORDER),this.ORDER)}sqrN(e){return e*e}addN(e,n){return e+n}subN(e,n){return e-n}mulN(e,n){return e*n}inv(e){return rr(e,this.ORDER)}sqrt(e){let n=or.get(this);return n||or.set(this,n=_o(this.ORDER)),n(this,e)}toBytes(e){return this.isLE?qn(e,this.BYTES):Ge(e,this.BYTES)}fromBytes(e,n=!1){ut(e);let{_lengths:o,BYTES:r,isLE:s,ORDER:i,_mod:c}=this;if(o){if(e.length<1||!o.includes(e.length)||e.length>r)throw new Error("Field.fromBytes: expected "+o+" bytes, got "+e.length);let a=new Uint8Array(r);a.set(e,s?0:a.length-e.length),e=a}if(e.length!==r)throw new Error("Field.fromBytes: expected "+r+" bytes, got "+e.length);let f=s?oe(e):Re(e);if(c&&(f=J(f,i)),!n&&!this.isValid(f))throw new Error("invalid field element: outside of range 0..ORDER");return f}invertBatch(e){return Ne(this,e,!0)}cmov(e,n,o){return bt(o,"condition"),o?n:e}};function Me(t,e={}){return Object.freeze(Ie.prototype),new Ie(t,e)}function xe(t,e="n"){if(typeof t!="number")throw new TypeError(`wrong u32 integer "${e}": expected number, got type=${typeof t}`);if(!Number.isSafeInteger(t)||t<0||t>4294967295)throw new RangeError(`wrong u32 integer "${e}": expected 0..4294967295, got ${t}`);return t}function hr(t){return xe(t,"x"),(t&t-1)===0&&t!==0}function on(t,e){if(xe(t),typeof e!="number")throw new TypeError('"bits" expected number, got type='+typeof e);if(!Number.isSafeInteger(e)||e<0||e>32)throw new Error(`expected integer 0 <= bits <= 32, got ${e}`);let n=0;for(let o=0;o<e;o++,t>>>=1)n=n<<1|t&1;return n>>>0}function pr(t){return xe(t),31-Math.clz32(t)}function dr(t){if(!t||typeof t!="object"||typeof t.length!="number")throw new TypeError('"values" expected array-like, got type='+typeof t);let e=t.length;if(!hr(e))throw new Error("expected positive power-of-two length, got "+e);let n=pr(e);for(let o=0;o<e;o++){let r=on(o,n);if(o<r){let s=t[o];t[o]=t[r],t[r]=s}}return t}var sn=(t,e)=>{Tt(e,{N:"number",roots:"object",dit:"boolean"},{invertButterflies:"boolean",skipStages:"number",brp:"boolean"},"coreOpts");let{N:n,roots:o,dit:r,invertButterflies:s=!1,skipStages:i=0,brp:c=!0}=e;xe(n,"coreOpts.N");let f=pr(n);if(!hr(n))throw new Error("FFT: Polynomial size should be power of two");xe(i,"coreOpts.skipStages");let a=f===0?0:f-1;if(i>a)throw new Error(`FFT: wrong skipStages: expected 0 <= skipStages <= ${a}`);if(o.length!==n)throw new Error(`FFT: wrong roots length: expected ${n}, got ${o.length}`);let l=r!==s;return h=>{if(h.length!==n)throw new Error("FFT: wrong Polynomial length");r&&c&&dr(h);for(let d=0,m=1;d<f-i;d++){let _=r?d+1+i:f-d,S=1<<_,L=S>>1,D=n>>_;for(let M=0;M<n;M+=S)for(let b=0,u=m++;b<L;b++){let y=s?r?n-u:u:b*D,B=M+b,F=M+b+L,I=o[y],O=h[F],R=h[B];if(l){let k=t.mul(O,I);h[B]=t.add(R,k),h[F]=t.sub(R,k)}else s?(h[B]=t.add(O,R),h[F]=t.mul(t.sub(O,R),I)):(h[B]=t.add(R,O),h[F]=t.mul(t.sub(R,O),I))}}return!r&&c&&dr(h),h}};/*! noble-post-quantum - MIT License (c) 2024 Paul Miller (paulmillr.com) */var Mt=H;var cn=_e;function vo(t,e,n=()=>{}){if(!Array.isArray(t))throw new TypeError(`"${e}" expected array, got type=${typeof t}`);for(let o=0;o<t.length;o++)n(t[o],`${e}[${o}]`);return t}function Lo(t,e="object"){if(t===null||typeof t!="object"||Array.isArray(t))throw new TypeError(e==="object"?"expected valid options object":`"${e}" expected object, got type=${typeof t}`);return t}function fn(t,e){if(t=H(t),e=H(e),t.length!==e.length)return!1;let n=0;for(let o=0;o<t.length;o++)n|=t[o]^e[o];return n===0}function Io(t){if(Qt(t))throw new TypeError('"opts" expected object, got Uint8Array');Lo(t,"opts");let e=Object.getPrototypeOf(t);if(e!==null&&e!==Object.prototype)throw new TypeError('"opts" expected a plain object')}var No=Object.freeze(["context"]),Mo=Object.freeze(["context","extraEntropy"]);function Fe(t,e){Io(t);let n=Object.assign(Object.create(null),t);for(let[o,r]of Object.entries(n))if(r!==void 0&&!e.includes(o))throw new TypeError('unexpected option "'+String(o)+'"; expected one of: '+e.join(", "));return Object.freeze(n)}function an(t,e=No){let n=Fe(t,e);return n.context!==void 0&&H(n.context,void 0,"opts.context"),n}function ke(t,e=Mo){let n=Fe(t,e);return n.context!==void 0&&H(n.context,void 0,"opts.context"),n.extraEntropy!==!1&&n.extraEntropy!==void 0&&H(n.extraEntropy,void 0,"opts.extraEntropy"),n}function be(t,...e){let n=r=>typeof r=="number"?r:r.bytesLen,o=e.reduce((r,s)=>r+n(s),0);return{bytesLen:o,encode:r=>{let s=new Uint8Array(o);for(let i=0,c=0;i<e.length;i++){let f=e[i],a=n(f),l=typeof f=="number"?r[i]:f.encode(r[i]);H(l,a,t),s.set(l,c),typeof f!="number"&&l.fill(0),c+=a}return s},decode:r=>{H(r,o,t);let s=[];for(let i of e){let c=n(i),f=r.subarray(0,c);s.push(typeof i=="number"?f:i.decode(f)),r=r.subarray(c)}return s}}}function Kt(t,e){let n=t,o=e*n.bytesLen;return{bytesLen:o,encode:r=>{let s=vo(r,"u");if(s.length!==e)throw new RangeError(`vecCoder.encode: wrong length=${s.length}. Expected: ${e}`);let i=new Uint8Array(o);for(let c=0,f=0;c<s.length;c++){let a=n.encode(s[c]);i.set(a,f),a.fill(0),f+=a.length}return i},decode:r=>{H(r,o);let s=[];for(let i=0;i<r.length;i+=n.bytesLen)s.push(n.decode(r.subarray(i,i+n.bytesLen)));return s}}}function ot(...t){for(let e of t)if(Array.isArray(e))for(let n of e)n.fill(0);else e.fill(0)}function un(t){if(rt(t,"bits"),t>32)throw new RangeError('"bits" expected <= 32, got '+t);return t===32?4294967295:~(-1<<t)>>>0}var xr=Uint8Array.of();function ln(t,e=xr){if(H(t,void 0,"msg"),H(e,void 0,"ctx"),e.length>255)throw new RangeError("context should be 255 bytes or less");return ee(new Uint8Array([0,e.length]),e,t)}var Fo=Uint8Array.from([6,9,96,134,72,1,101,3,4,2]),ko={"060960864801650304020b":32,"060960864801650304020c":64};function dn(t,e=0){if(typeof t!="function"||typeof t.create!="function")throw new TypeError('"hash" expected hash function, got type='+typeof t);Nn(t),rt(e,"requiredStrength");let n=t.oid;if(H(n,void 0,"hash.oid"),!fn(n.subarray(0,10),Fo))throw new Error('"hash.oid" is invalid: expected NIST hash');let o=ko[te(n)];if(o!==void 0&&t.outputLen!==o)throw new Error("Pre-hash XOF output length must be "+o+" bytes for this OID, got: "+t.outputLen);let r=t.outputLen*8/2;if(e>r)throw new Error("Pre-hash security strength too low: "+r+", required: "+e)}function hn(t,e,n=xr){if(dn(t),H(e,void 0,"msg"),H(n,void 0,"ctx"),n.length>255)throw new RangeError("context should be 255 bytes or less");let o=t(e);return ee(new Uint8Array([1,n.length]),n,t.oid,o)}/*! noble-post-quantum - MIT License (c) 2024 Paul Miller (paulmillr.com) */var br=t=>{let{newPoly:e,N:n,Q:o,F:r,ROOT_OF_UNITY:s,brvBits:i,isKyber:c}=t,f=(b,u=o)=>{let y=b%u|0;return(y>=0?y|0:u+y|0)|0},a=(b,u=o)=>{let y=f(b,u)|0;return(y>u>>1?y-u|0:y)|0};function l(){let b=e(n);for(let u=0;u<n;u++){let y=on(u,i),B=BigInt(s)**BigInt(y)%BigInt(o);b[u]=Number(B)|0}return b}let h=l(),d=b=>{throw new Error("not implemented")},m=c?{add:(b,u)=>{let y=b+u|0;return y>=o?y-o|0:y},sub:(b,u)=>{let y=b-u|0;return y<0?y+o|0:y},mul:(b,u)=>f((b|0)*(u|0))|0,inv:d}:{add:(b,u)=>f((b|0)+(u|0))|0,sub:(b,u)=>f((b|0)-(u|0))|0,mul:(b,u)=>f((b|0)*(u|0))|0,inv:d},_={N:n,roots:h,invertButterflies:!0,skipStages:c?1:0,brp:!1},S=sn(m,{dit:!1,..._}),L=sn(m,{dit:!0,..._}),D={encode:b=>S(b),decode:b=>{L(b);for(let u=0;u<b.length;u++)b[u]=f(r*b[u]);return b}};return{mod:f,smod:a,nttZetas:h,NTT:{encode:b=>D.encode(b),decode:b=>D.decode(b)},bitsCoder:(b,u)=>{for(let F=0,I=0;F<n;F++)I+=b,I>32&&un(I),I%=8;let y=un(b),B=b*(n/8);return{bytesLen:B,encode:F=>{let I=F,O=new Uint8Array(B);for(let R=0,k=0,z=0,$=0;R<I.length;R++)for(k|=(u.encode(I[R])&y)<<z,z+=b;z>=8;z-=8,k>>=8)O[$++]=k&255;return O},decode:F=>{let I=e(n);for(let O=0,R=0,k=0,z=0;O<F.length;O++)for(R|=F[O]<<k,k+=8;k>=b;k-=b,R>>=b)I[z++]=u.decode(R&y);return I}}}}},yr=t=>(e,n)=>{n||(n=t.blockLen);let o=new Uint8Array(e.length+2);o.set(e);let r=e.length,s=new Uint8Array(n),i=t.create({}),c=0,f=0;return{stats:()=>({calls:c,xofs:f}),get:(a,l)=>(o[r+0]=a,o[r+1]=l,i.destroy(),i=t.create({}).update(o),c++,()=>(f++,i.xofInto(s))),clean:()=>{i.destroy(),ot(s,o)}}},gr=yr(nr),wr=yr(lt);/*! noble-post-quantum - MIT License (c) 2024 Paul Miller (paulmillr.com) */var mr=Object.freeze(["extraEntropy","externalMu"]),jo=Object.freeze(["externalMu"]);function Er(t,e){let n=Fe(t,e);return n.externalMu!==void 0&&bt(n.externalMu,"opts.externalMu"),n}var X=256,jt=8380417,Co=1753,Do=8347681,Wt=13,pn=Math.floor((jt-1)/88)|0,xn=Math.floor((jt-1)/32)|0,qo=Object.freeze({2:Object.freeze({K:4,L:4,D:Wt,GAMMA1:2**17,GAMMA2:pn,TAU:39,ETA:2,OMEGA:80}),3:Object.freeze({K:6,L:5,D:Wt,GAMMA1:2**19,GAMMA2:xn,TAU:49,ETA:4,OMEGA:55}),5:Object.freeze({K:8,L:7,D:Wt,GAMMA1:2**19,GAMMA2:xn,TAU:60,ETA:2,OMEGA:75})}),dt=t=>new Int32Array(t),U=br({N:X,Q:jt,F:Do,ROOT_OF_UNITY:Co,newPoly:dt,isKyber:!1,brvBits:8}),Br=t=>t,ye=(t,e=Br,n=Br)=>U.bitsCoder(t,{encode:o=>e(n(o)),decode:o=>n(e(o))}),Ft=(t,e)=>{let n=t,o=e;for(let r=0;r<n.length;r++)n[r]=U.mod(n[r]+o[r]);return n},Tr=(t,e)=>{let n=t,o=e;for(let r=0;r<n.length;r++)n[r]=U.mod(n[r]-o[r]);return n},Ho=t=>{let e=t;for(let n=0;n<X;n++)e[n]<<=Wt;return e},ge=(t,e)=>{let n=t;for(let o=0;o<X;o++)if(Math.abs(U.smod(n[o]))>=e)return!0;return!1},kt=(t,e)=>{let n=t,o=e,r=dt(X);for(let s=0;s<n.length;s++)r[s]=U.mod(n[s]*o[s]);return r};function je(t){let e=t,n=dt(X);for(let o=0;o<X;){let r=e();if(r.length%3)throw new Error("RejNTTPoly: unaligned block");for(let s=0;o<X&&s<=r.length-3;s+=3){let i=(r[s+0]|r[s+1]<<8|r[s+2]<<16)&8388607;i<jt&&(n[o++]=i)}}return n}function Uo(t){let e=t,{K:n,L:o,GAMMA1:r,GAMMA2:s,TAU:i,ETA:c,OMEGA:f}=e,{CRH_BYTES:a,TR_BYTES:l,C_TILDE_BYTES:h,XOF128:d,XOF256:m,securityLevel:_}=e;if(![2,4].includes(c))throw new Error("Wrong ETA");if(![1<<17,1<<19].includes(r))throw new Error("Wrong GAMMA1");if(![pn,xn].includes(s))throw new Error("Wrong GAMMA2");let S=i*c,L=p=>{let T=U.mod(p),g=U.smod(T,2*s)|0;return T-g===jt-1?{r1:0,r0:g-1|0}:{r1:Math.floor((T-g)/(2*s))|0,r0:g}},D=p=>L(p).r1,M=p=>L(p).r0,b=(p,T)=>p<=s||p>jt-s||p===jt-s&&T===0?0:1,u=Math.floor((jt-1)/(2*s)),y=(p,T)=>{let{r1:g,r0:w}=L(T);return p===1?w>0?U.mod(g+1,u)|0:U.mod(g-1,u)|0:g|0},B=p=>{let T=U.mod(p),g=U.smod(T,2**Wt)|0;return{r1:Math.floor((T-g)/2**Wt)|0,r0:g}},F={bytesLen:f+n,encode:p=>{let T=p;if(T===!1)throw new Error("hint.encode: hint is false");let g=new Uint8Array(f+n);for(let w=0,A=0;w<n;w++){for(let v=0;v<X;v++)T[w][v]!==0&&(g[A++]=v);g[f+w]=A}return g},decode:p=>{let T=[],g=0;for(let w=0;w<n;w++){let A=dt(X);if(p[f+w]<g||p[f+w]>f)return!1;for(let v=g;v<p[f+w];v++){if(v>g&&p[v]<=p[v-1])return!1;A[p[v]]=1}g=p[f+w],T.push(A)}for(let w=g;w<f;w++)if(p[w]!==0)return!1;return T}},I=ye(c===2?3:4,p=>c-p,p=>{if(!(-c<=p&&p<=c))throw new Error(`malformed key s1/s3 ${p} outside of ETA range [${-c}, ${c}]`);return p}),O=ye(13,p=>(1<<Wt-1)-p),R=ye(10),k=ye(r===1<<17?18:20,p=>U.smod(r-p)),z=ye(s===pn?6:4),$=Kt(z,n),E=be("publicKey",32,Kt(R,n)),j=be("secretKey",32,32,l,Kt(I,o),Kt(I,n),Kt(O,n)),C=be("signature",h,Kt(k,o),F),Z=c===2?p=>p<15?2-p%5:!1:p=>p<9?4-p:!1;function W(p){let T=p,g=dt(X);for(let w=0;w<X;){let A=T();for(let v=0;w<X&&v<A.length;v+=1){let q=Z(A[v]&15),V=Z(A[v]>>4&15);q!==!1&&(g[w++]=q),w<X&&V!==!1&&(g[w++]=V)}}return g}let G=p=>{let T=dt(X),g=lt.create({}).update(p),w=new Uint8Array(lt.blockLen);g.xofInto(w);let A=w.slice(0,8);for(let v=X-i,q=8,V=0,it=0;v<X;v++){let ct=v+1;for(;ct>v;)ct=w[q++],!(q<lt.blockLen)&&(g.xofInto(w),q=0);T[v]=T[ct],T[ct]=1-((A[V]>>it++&1)<<1),it>=8&&(V++,it=0)}return T},ht=p=>{let T=p,g=dt(X),w=dt(X);for(let A=0;A<T.length;A++){let{r0:v,r1:q}=B(T[A]);g[A]=v,w[A]=q}return{r0:g,r1:w}},gt=(p,T)=>{let g=p,w=T;for(let A=0;A<X;A++)g[A]=y(w[A],g[A]);return g},_t=(p,T)=>{let g=p,w=T,A=dt(X),v=0;for(let q=0;q<X;q++){let V=b(g[q],w[q]);A[q]=V,v+=V}return{v:A,cnt:v}},At=32,wt=be("seed",32,64,32),st=Object.freeze({info:Object.freeze({type:"internal-ml-dsa"}),lengths:Object.freeze({secretKey:j.bytesLen,publicKey:E.bytesLen,seed:32,signature:C.bytesLen,signRand:At}),keygen:p=>{let T=new Uint8Array(34),g=p===void 0;g&&(p=cn(32)),Mt(p,32,"seed"),T.set(p),g&&ot(p),T[32]=n,T[33]=o;let[w,A,v]=wt.decode(lt(T,{dkLen:wt.bytesLen})),q=m(A),V=[];for(let N=0;N<o;N++)V.push(W(q.get(N&255,N>>8&255)));let it=[];for(let N=o;N<o+n;N++)it.push(W(q.get(N&255,N>>8&255)));let ct=V.map(N=>U.NTT.encode(N.slice())),ft=[],at=[],mt=d(w),et=dt(X);for(let N=0;N<n;N++){ot(et);for(let Q=0;Q<o;Q++){let nt=je(mt.get(Q,N));Ft(et,kt(nt,ct[Q]))}U.NTT.decode(et);let{r0:Ut,r1:P}=ht(Ft(et,it[N]));ft.push(Ut),at.push(P)}let pt=E.encode([w,at]),St=lt(pt,{dkLen:l}),Ht=j.encode([w,v,St,V,it,ft]);return mt.clean(),q.clean(),ot(w,A,v,V,it,ct,et,ft,at,St,T),{publicKey:pt,secretKey:Ht}},getPublicKey:p=>{let[T,g,w,A,v,q]=j.decode(p),V=d(T),it=A.map(at=>U.NTT.encode(at.slice())),ct=[],ft=dt(X);for(let at=0;at<n;at++){ft.fill(0);for(let et=0;et<o;et++){let pt=je(V.get(et,at));Ft(ft,kt(pt,it[et]))}U.NTT.decode(ft),Ft(ft,v[at]);let{r1:mt}=ht(ft);ct.push(mt)}return V.clean(),ot(ft,it,q,A,v),E.encode([T,ct])},sign:(p,T,g={})=>{g=ke(g,mr),g=Er(g,mr);let{extraEntropy:w,externalMu:A=!1}=g;A&&Mt(p,a,"mu");let v=w===!1||w===void 0,q=w===!1?new Uint8Array(32):w===void 0?cn(At):w;Mt(q,32,"extraEntropy");let V=(()=>{try{return j.decode(T)}catch(P){throw v&&ot(q),P}})(),[it,ct,ft,at,mt,et]=V,pt=[],St=d(it);for(let P=0;P<n;P++){let Q=[];for(let nt=0;nt<o;nt++)Q.push(je(St.get(nt,P)));pt.push(Q)}St.clean();for(let P=0;P<o;P++)U.NTT.encode(at[P]);for(let P=0;P<n;P++)U.NTT.encode(mt[P]),U.NTT.encode(et[P]);let Ht=A?p:lt.create({dkLen:a}).update(ft).update(p).digest(),N=lt.create({dkLen:a}).update(ct).update(q).update(Ht).digest();v&&ot(q),Mt(N,a);let Ut=m(N,k.bytesLen);t:for(let P=0;;){let Q=[];for(let Y=0;Y<o;Y++,P++)Q.push(k.decode(Ut.get(P&255,P>>8)()));let nt=Q.map(Y=>U.NTT.encode(Y.slice())),Et=[];for(let Y=0;Y<n;Y++){let Zt=dt(X);for(let Bt=0;Bt<o;Bt++)Ft(Zt,kt(pt[Y][Bt],nt[Bt]));U.NTT.decode(Zt),Et.push(Zt)}let zt=Et.map(Y=>Y.map(D)),$t=lt.create({dkLen:h}).update(Ht).update($.encode(zt)).digest(),Rt=U.NTT.encode(G($t)),vt=at.map(Y=>kt(Y,Rt));for(let Y=0;Y<o;Y++)if(Ft(U.NTT.decode(vt[Y]),Q[Y]),ge(vt[Y],r-S)){ot($t,vt,Rt,zt,Et,nt,Q);continue t}let Sn=0,Vt=[];for(let Y=0;Y<n;Y++){let Zt=U.NTT.decode(kt(mt[Y],Rt)),Bt=Tr(Et[Y],Zt).map(M);if(ge(Bt,s-S)){ot($t,vt,Rt,zt,Et,nt,Q,Vt,Zt,Bt);continue t}let Ue=U.NTT.decode(kt(et[Y],Rt));if(ge(Ue,s)){ot($t,vt,Rt,zt,Et,nt,Q,Vt,Zt,Bt,Ue);continue t}Ft(Bt,Ue);let Rn=_t(Bt,zt[Y]);Vt.push(Rn.v),Sn+=Rn.cnt}if(Sn>f){ot($t,vt,Rt,zt,Et,nt,Q,Vt);continue}Ut.clean();let Xr=C.encode([$t,vt,Vt]);return ot($t,vt,Vt,Rt,zt,Et,nt,Q,N,at,mt,et,...pt),A||ot(Ht),Xr}throw new Error("Unreachable code path reached, report this error")},verify:(p,T,g,w={})=>{w=Er(w,jo);let{externalMu:A=!1}=w;A&&Mt(T,a,"mu");let[v,q]=E.decode(g),V=lt(g,{dkLen:l});if(p.length!==C.bytesLen)return!1;let[it,ct,ft]=C.decode(p);if(ft===!1)return!1;for(let N=0;N<o;N++)if(ge(ct[N],r-S))return!1;let at=A?T:lt.create({dkLen:a}).update(V).update(T).digest(),mt=U.NTT.encode(G(it)),et=ct.map(N=>N.slice());for(let N=0;N<o;N++)U.NTT.encode(et[N]);let pt=[],St=d(v);for(let N=0;N<n;N++){let Ut=kt(U.NTT.encode(Ho(q[N])),mt),P=dt(X);for(let nt=0;nt<o;nt++){let Et=je(St.get(nt,N));Ft(P,kt(Et,et[nt]))}let Q=U.NTT.decode(Tr(P,Ut));pt.push(gt(Q,ft[N]))}St.clean();let Ht=lt.create({dkLen:h}).update(at).update($.encode(pt)).digest();for(let N of ft)if(!(N.reduce((P,Q)=>P+Q,0)<=f))return!1;for(let N of ct)if(ge(N,r-S))return!1;return fn(it,Ht)}});return Object.freeze({info:Object.freeze({type:"ml-dsa"}),internal:st,securityLevel:_,keygen:st.keygen,lengths:st.lengths,getPublicKey:st.getPublicKey,sign:(p,T,g={})=>{g=ke(g);let w=ln(p,g.context),A=st.sign(w,T,{extraEntropy:g.extraEntropy,externalMu:!1});return ot(w),A},verify:(p,T,g,w={})=>(w=an(w),Mt(p,void 0,"signature"),st.verify(p,ln(T,w.context),g,{externalMu:!1})),prehash:p=>{dn(p,_);let T=p;return Object.freeze({info:Object.freeze({type:"hashml-dsa"}),securityLevel:_,lengths:st.lengths,keygen:st.keygen,getPublicKey:st.getPublicKey,sign:(g,w,A={})=>{A=ke(A);let v=hn(T,g,A.context),q=st.sign(v,w,{extraEntropy:A.extraEntropy,externalMu:!1});return ot(v),q},verify:(g,w,A,v={})=>(v=an(v),Mt(g,void 0,"signature"),st.verify(g,hn(T,w,v.context),A,{externalMu:!1}))})}})}var Or=Uo({...qo[2],CRH_BYTES:64,TR_BYTES:64,C_TILDE_BYTES:32,XOF128:gr,XOF256:wr,securityLevel:128});function Ar(t,e,n){return t&e^~t&n}function _r(t,e,n){return t&e^t&n^e&n}var we=class{constructor(e,n,o,r){x(this,"blockLen");x(this,"outputLen");x(this,"canXOF",!1);x(this,"padOffset");x(this,"isLE");x(this,"buffer");x(this,"view");x(this,"finished",!1);x(this,"length",0);x(this,"pos",0);x(this,"destroyed",!1);this.blockLen=e,this.outputLen=n,this.padOffset=o,this.isLE=r,this.buffer=new Uint8Array(e),this.view=Oe(this.buffer)}update(e){Jt(this),H(e);let{view:n,buffer:o,blockLen:r}=this,s=e.length,i=!1;for(let c=0;c<s;){let f=Math.min(r-this.pos,s-c);if(f===r){let a=Oe(e);for(;r<=s-c;c+=r)this.process(a,c);i=!0;continue}o.set(c===0&&f===s?e:e.subarray(c,c+f),this.pos),this.pos+=f,c+=f,this.pos===r&&(this.process(n,0),this.pos=0,i=!0)}return this.length+=e.length,i&&this.roundClean(),this}digestInto(e){Jt(this),Te(e,this),this.finished=!0;let{buffer:n,view:o,blockLen:r,isLE:s}=this,{pos:i}=this;n[i++]=128,n.fill(0,i),this.padOffset>r-i&&(this.process(o,0),n.fill(0)),zn(o,r-8,this.length*8,s),this.process(o,0),this.roundClean();let c=e===n?o:Oe(e),f=this.outputLen,a=f/4,l=this.get();if(f%4||a>l.length)throw new Error("invalid outputLen");for(let h=0;h<a;h++)c.setUint32(4*h,l[h],s)}digest(){let{buffer:e,outputLen:n}=this;this.digestInto(e);let o=e.slice(0,n);return this.destroy(),o}_cloneIntoMeta(e){let{buffer:n,length:o,finished:r,destroyed:s,pos:i}=this;return e.destroyed=s,e.finished=r,e.length=o,e.pos=i,i&&e.buffer.set(n),e}clone(){return this._cloneInto()}},Sr=Uint32Array.from([1779033703,3144134277,1013904242,2773480762,1359893119,2600822924,528734635,1541459225]);var Rr=Uint32Array.from([1779033703,4089235720,3144134277,2227873595,1013904242,4271175723,2773480762,1595750129,1359893119,2917565137,2600822924,725511199,528734635,4215389547,1541459225,327033209]);var zo=Uint32Array.from([1116352408,1899447441,3049323471,3921009573,961987163,1508970993,2453635748,2870763221,3624381080,310598401,607225278,1426881987,1925078388,2162078206,2614888103,3248222580,3835390401,4022224774,264347078,604807628,770255983,1249150122,1555081692,1996064986,2554220882,2821834349,2952996808,3210313671,3336571891,3584528711,113926993,338241895,666307205,773529912,1294757372,1396182291,1695183700,1986661051,2177026350,2456956037,2730485921,2820302411,3259730800,3345764771,3516065817,3600352804,4094571909,275423344,430227734,506948616,659060556,883997877,958139571,1322822218,1537002063,1747873779,1955562222,2024104815,2227730452,2361852424,2428436474,2756734187,3204031479,3329325298]),Ct=new Uint32Array(64),bn=class extends we{constructor(n,o){super(64,n,8,!1);x(this,"A",0);x(this,"B",0);x(this,"C",0);x(this,"D",0);x(this,"E",0);x(this,"F",0);x(this,"G",0);x(this,"H",0);this.A=o[0]|0,this.B=o[1]|0,this.C=o[2]|0,this.D=o[3]|0,this.E=o[4]|0,this.F=o[5]|0,this.G=o[6]|0,this.H=o[7]|0}get(){let{A:n,B:o,C:r,D:s,E:i,F:c,G:f,H:a}=this;return[n,o,r,s,i,c,f,a]}set(n,o,r,s,i,c,f,a){this.A=n|0,this.B=o|0,this.C=r|0,this.D=s|0,this.E=i|0,this.F=c|0,this.G=f|0,this.H=a|0}_cloneInto(n){return(n||(n=new this.constructor)).set(...this.get()),this._cloneIntoMeta(n)}process(n,o){for(let d=0;d<16;d++,o+=4)Ct[d]=n.getUint32(o,!1);for(let d=16;d<64;d++){let m=Ct[d-15],_=Ct[d-2],S=xt(m,7)^xt(m,18)^m>>>3,L=xt(_,17)^xt(_,19)^_>>>10;Ct[d]=L+Ct[d-7]+S+Ct[d-16]|0}let{A:r,B:s,C:i,D:c,E:f,F:a,G:l,H:h}=this;for(let d=0;d<64;d++){let m=xt(f,6)^xt(f,11)^xt(f,25),_=h+m+Ar(f,a,l)+zo[d]+Ct[d]|0,L=(xt(r,2)^xt(r,13)^xt(r,22))+_r(r,s,i)|0;h=l,l=a,a=f,f=c+_|0,c=i,i=s,s=r,r=_+L|0}r=r+this.A|0,s=s+this.B|0,i=i+this.C|0,c=c+this.D|0,f=f+this.E|0,a=a+this.F|0,l=l+this.G|0,h=h+this.H|0,this.set(r,s,i,c,f,a,l,h)}roundClean(){Lt(Ct)}destroy(){this.destroyed=!0,this.set(0,0,0,0,0,0,0,0),Lt(this.buffer)}},yn=class extends bn{constructor(){super(32,Sr)}};var vr=Le(["0x428a2f98d728ae22","0x7137449123ef65cd","0xb5c0fbcfec4d3b2f","0xe9b5dba58189dbbc","0x3956c25bf348b538","0x59f111f1b605d019","0x923f82a4af194f9b","0xab1c5ed5da6d8118","0xd807aa98a3030242","0x12835b0145706fbe","0x243185be4ee4b28c","0x550c7dc3d5ffb4e2","0x72be5d74f27b896f","0x80deb1fe3b1696b1","0x9bdc06a725c71235","0xc19bf174cf692694","0xe49b69c19ef14ad2","0xefbe4786384f25e3","0x0fc19dc68b8cd5b5","0x240ca1cc77ac9c65","0x2de92c6f592b0275","0x4a7484aa6ea6e483","0x5cb0a9dcbd41fbd4","0x76f988da831153b5","0x983e5152ee66dfab","0xa831c66d2db43210","0xb00327c898fb213f","0xbf597fc7beef0ee4","0xc6e00bf33da88fc2","0xd5a79147930aa725","0x06ca6351e003826f","0x142929670a0e6e70","0x27b70a8546d22ffc","0x2e1b21385c26c926","0x4d2c6dfc5ac42aed","0x53380d139d95b3df","0x650a73548baf63de","0x766a0abb3c77b2a8","0x81c2c92e47edaee6","0x92722c851482353b","0xa2bfe8a14cf10364","0xa81a664bbc423001","0xc24b8b70d0f89791","0xc76c51a30654be30","0xd192e819d6ef5218","0xd69906245565a910","0xf40e35855771202a","0x106aa07032bbd1b8","0x19a4c116b8d2d0c8","0x1e376c085141ab53","0x2748774cdf8eeb99","0x34b0bcb5e19b48a8","0x391c0cb3c5c95a63","0x4ed8aa4ae3418acb","0x5b9cca4f7763e373","0x682e6ff3d6b2b8a3","0x748f82ee5defb2fc","0x78a5636f43172f60","0x84c87814a1f0ab72","0x8cc702081a6439ec","0x90befffa23631e28","0xa4506cebde82bde9","0xbef9a3f7b2c67915","0xc67178f2e372532b","0xca273eceea26619c","0xd186b8c721c0c207","0xeada7dd6cde0eb1e","0xf57d4f7fee6ed178","0x06f067aa72176fba","0x0a637dc5a2c898a6","0x113f9804bef90dae","0x1b710b35131c471b","0x28db77f523047d84","0x32caab7b40c72493","0x3c9ebe0a15c9bebc","0x431d67c49c100d4c","0x4cc5d4becb3e42b6","0x597f299cfc657e2a","0x5fcb6fab3ad6faec","0x6c44198c4a475817"].map(t=>BigInt(t))),$o=vr[0],Zo=vr[1],Dt=new Uint32Array(80),qt=new Uint32Array(80),gn=class extends we{constructor(n,o){super(128,n,16,!1);x(this,"Ah",0);x(this,"Al",0);x(this,"Bh",0);x(this,"Bl",0);x(this,"Ch",0);x(this,"Cl",0);x(this,"Dh",0);x(this,"Dl",0);x(this,"Eh",0);x(this,"El",0);x(this,"Fh",0);x(this,"Fl",0);x(this,"Gh",0);x(this,"Gl",0);x(this,"Hh",0);x(this,"Hl",0);this.Ah=o[0]|0,this.Al=o[1]|0,this.Bh=o[2]|0,this.Bl=o[3]|0,this.Ch=o[4]|0,this.Cl=o[5]|0,this.Dh=o[6]|0,this.Dl=o[7]|0,this.Eh=o[8]|0,this.El=o[9]|0,this.Fh=o[10]|0,this.Fl=o[11]|0,this.Gh=o[12]|0,this.Gl=o[13]|0,this.Hh=o[14]|0,this.Hl=o[15]|0}get(){let{Ah:n,Al:o,Bh:r,Bl:s,Ch:i,Cl:c,Dh:f,Dl:a,Eh:l,El:h,Fh:d,Fl:m,Gh:_,Gl:S,Hh:L,Hl:D}=this;return[n,o,r,s,i,c,f,a,l,h,d,m,_,S,L,D]}set(n,o,r,s,i,c,f,a,l,h,d,m,_,S,L,D){this.Ah=n|0,this.Al=o|0,this.Bh=r|0,this.Bl=s|0,this.Ch=i|0,this.Cl=c|0,this.Dh=f|0,this.Dl=a|0,this.Eh=l|0,this.El=h|0,this.Fh=d|0,this.Fl=m|0,this.Gh=_|0,this.Gl=S|0,this.Hh=L|0,this.Hl=D|0}_cloneInto(n){return(n||(n=new this.constructor)).set(...this.get()),this._cloneIntoMeta(n)}process(n,o){for(let u=0;u<16;u++,o+=4)Dt[u]=n.getUint32(o),qt[u]=n.getUint32(o+=4);for(let u=16;u<80;u++){let y=Dt[u-15]|0,B=qt[u-15]|0,F=Yt(y,B,1)^Yt(y,B,8)^Qe(y,B,7),I=Xt(y,B,1)^Xt(y,B,8)^Je(y,B,7),O=Dt[u-2]|0,R=qt[u-2]|0,k=Yt(O,R,19)^le(O,R,61)^Qe(O,R,6),z=Xt(O,R,19)^de(O,R,61)^Je(O,R,6),$=Pn(I,z,qt[u-7],qt[u-16]),E=Yn($,F,k,Dt[u-7],Dt[u-16]);Dt[u]=E|0,qt[u]=$|0}let{Ah:r,Al:s,Bh:i,Bl:c,Ch:f,Cl:a,Dh:l,Dl:h,Eh:d,El:m,Fh:_,Fl:S,Gh:L,Gl:D,Hh:M,Hl:b}=this;for(let u=0;u<80;u++){let y=Yt(d,m,14)^Yt(d,m,18)^le(d,m,41),B=Xt(d,m,14)^Xt(d,m,18)^de(d,m,41),F=d&_^~d&L,I=m&S^~m&D,O=Xn(b,B,I,Zo[u],qt[u]),R=Gn(O,M,y,F,$o[u],Dt[u]),k=O|0,z=Yt(r,s,28)^le(r,s,34)^le(r,s,39),$=Xt(r,s,28)^de(r,s,34)^de(r,s,39),E=r&i^r&f^i&f,j=s&c^s&a^c&a;M=L|0,b=D|0,L=_|0,D=S|0,_=d|0,S=m|0,{h:d,l:m}=Ot(l|0,h|0,R|0,k|0),l=f|0,h=a|0,f=i|0,a=c|0,i=r|0,c=s|0;let C=$n(k,$,j);r=Zn(C,R,z,E),s=C|0}({h:r,l:s}=Ot(this.Ah|0,this.Al|0,r|0,s|0)),{h:i,l:c}=Ot(this.Bh|0,this.Bl|0,i|0,c|0),{h:f,l:a}=Ot(this.Ch|0,this.Cl|0,f|0,a|0),{h:l,l:h}=Ot(this.Dh|0,this.Dl|0,l|0,h|0),{h:d,l:m}=Ot(this.Eh|0,this.El|0,d|0,m|0),{h:_,l:S}=Ot(this.Fh|0,this.Fl|0,_|0,S|0),{h:L,l:D}=Ot(this.Gh|0,this.Gl|0,L|0,D|0),{h:M,l:b}=Ot(this.Hh|0,this.Hl|0,M|0,b|0),this.set(r,s,i,c,f,a,l,h,d,m,_,S,L,D,M,b)}roundClean(){Lt(Dt,qt)}destroy(){this.destroyed=!0,Lt(this.buffer),this.set(0,0,0,0,0,0,0,0,0,0,0,0,0,0,0,0)}},wn=class extends gn{constructor(){super(64,Rr)}};var Lr=ce(()=>new yn,ne(1));var mn=ce(()=>new wn,ne(3));/*! noble-curves - MIT License (c) 2022 Paul Miller (paulmillr.com) */var Tn=BigInt(0),me=BigInt(1),Po=BigInt(4),En=16,Ir=128,Yo=5,Nr=2**31;function Ee(t){let e=t;if(typeof e!="function")throw new TypeError('"Point" expected constructor, got type='+typeof t);Pt(e.fromAffine,"Point.fromAffine"),Pt(e.fromBytes,"Point.fromBytes"),Pt(e.fromHex,"Point.fromHex"),It(e.BASE,"Point.BASE"),It(e.ZERO,"Point.ZERO"),ie(e.Fp),ie(e.Fn)}function Fr(t,e){Ee(t),kr(e,t);let n=Ne(t.Fp,e.map(o=>o.Z));return e.map((o,r)=>t.fromAffine(o.toAffine(n[r])))}function Xo(t,e,n=1){if(!Number.isSafeInteger(t)||t<n||t>e)throw new Error("invalid window size, expected ["+n+".."+e+"], got W="+t)}function Go(t,e){let n=t*(4*e+128);if(n>Nr)throw new Error("invalid window size: table would need ~"+Math.ceil(n/2**20)+" MiB, max "+Nr/2**20+" MiB")}function Ko(t,e){if(t!==void 0){Pt(t,"randomBytes");try{let n=t(e);if(!ae(n)||n.length!==e)return}catch{return}return t}}function kr(t,e){fe(t,"points"),t.forEach((n,o)=>{if(!(n instanceof e))throw new Error("invalid point at index "+o)})}function Wo(t,e,n){if(!Array.isArray(t))throw new Error("array of scalars expected");t.forEach((o,r)=>{if(!(n===void 0?e.isValid(o):Nt(o)&&o<n))throw new Error("invalid scalar at index "+r)})}var jr=new WeakMap;function Bn(t){return jr.get(t)||1}function Vo(t,e){let n=t.double(),o=[t];for(let r=1;r<e;r++)o.push(o[r-1].add(n));return o}function Qo(t,e){let n=2**e,o=n/2,r=BigInt(n-1),s=[];for(;t>Tn;){let i=0;t&me&&(i=Number(t&r),i>=o&&(i-=n),t-=BigInt(i)),s.push(i),t>>=me}return s}function Jo(t,e,n){let o=2**e,r=o/2,s=BigInt(o-1),i=BigInt(e),c=[];for(let f=0;f<n;f++){let a=Number(t&s);t>>=i,a>r&&(a-=o,t+=me),c.push(a)}if(t!==Tn)throw new Error("invalid wnaf");return c}function ts(t,e,n){let o=0;for(let s of n)o=Math.max(o,s.length);let r=t;for(let s=o-1;s>=0;s--){s!==o-1&&(r=r.double());for(let i=0;i<n.length;i++){let c=n[i][s];if(c){let f=e[i][Math.abs(c)-1>>1];r=r.add(c<0?f.negate():f)}}}return r}var Ce=class{constructor(e,n){x(this,"Point");x(this,"BASE");x(this,"ZERO");x(this,"randomBytes");x(this,"wnafPrecomputes",new WeakMap);x(this,"baseCanBeBlinded");x(this,"bits");Ee(e),this.randomBytes=Ko(n,En),this.Point=e,this.BASE=e.BASE,this.ZERO=e.ZERO,this.bits=e.Fn.BITS}buildWnafTable(e,n,o){let r=Math.ceil(o/n)+1,s=2**(n-1),i=[],c=e;for(let f=0;f<r;f++){let a=c;for(let l=0;l<s;l++)i.push(a),a=a.add(c);c=i[i.length-1].double()}return{W:n,bits:o,windows:r,comp:i}}wnafCachedCT(e,n){let{W:o,windows:r,comp:s}=e,i=2**(o-1),c=Jo(n,o,r),f=this.ZERO,a=this.BASE;for(let l=0;l<r;l++){let h=c[l],d=l*i,m=Math.abs(h)-1,_=s[d];for(let L=1;L<i;L++)_=L===m?s[d+L]:_;let S=_.negate();h===0?a=a.add(s[d]):f=f.add(h<0?S:_)}return{p:f,f:a}}getWnafPrecomputes(e,n,o,r){let s=this.wnafPrecomputes.get(n),i=s?.find(c=>c.W===e&&c.bits===o);return i||(i=this.buildWnafTable(n,e,o),typeof r=="function"&&(i={...i,comp:r(i.comp)}),s||(s=[],this.wnafPrecomputes.set(n,s)),s.push(i)),i}assertPoint(e){if(!(e instanceof this.Point))throw new TypeError('"point" expected Point instance, got type='+typeof e)}validateMulInput(e,n){if(this.assertPoint(e),!Ke(n,me,this.Point.Fn.ORDER))throw new Error("invalid scalar")}runCT(e,n,o,r){let s=Bn(e);return s===1?this.fixedWindowCT(e,n,o):this.wnafCachedCT(this.getWnafPrecomputes(s,e,o,r),n)}mulCT(e,n,o){return this.validateMulInput(e,n),this.runCT(e,n,this.bits,o)}mulCTBlinded(e,n,o){if(this.validateMulInput(e,n),this.randomBytes===void 0)throw new Error("randomBytes is required for scalar blinding");let r=this.Point.Fn.BITS+Ir,s=this.randomBytes(En);if(!ae(s)||s.length!==En)throw new Error("randomBytes returned invalid byte array");s[0]=s[0]&63|128;let i=n+Re(s)*this.Point.Fn.ORDER;return this.runCT(e,i,r,o)}fixedWindowCT(e,n,o){let r=Yo,s=1<<r,i=Hn(r),c=new Array(s);c[0]=this.ZERO;for(let l=1;l<s;l++)c[l]=c[l-1].add(e);let f=Math.ceil(o/r),a=this.ZERO;for(let l=f-1;l>=0;l--){if(l!==f-1)for(let m=0;m<r;m++)a=a.double();let h=Number(n>>BigInt(l*r)&i),d=c[0];for(let m=1;m<s;m++)d=m===h?c[m]:d;a=a.add(d)}return{p:a,f:a}}shouldBlind(e,n){return this.randomBytes===void 0?!1:n===me?!0:e!==this.BASE?!1:(this.baseCanBeBlinded===void 0&&(this.baseCanBeBlinded=this.mulUnsafe(this.BASE,this.Point.Fn.ORDER).is0()),this.baseCanBeBlinded)}mulSecret(e,n,o,r){return this.shouldBlind(e,o)?this.mulCTBlinded(e,n,r):this.mulCT(e,n,r)}mulUnsafe(e,n,o){if(this.assertPoint(e),!Nt(n))throw new Error("invalid scalar");let r=Bn(e);if(r===1||n>=this.Point.Fn.ORDER)return es(this.Point,[e],[n],!0);let s=this.getWnafPrecomputes(r,e,this.bits,o);return this.wnafCachedCT(s,n).p}setWindowSize(e,n){this.assertPoint(e),Xo(n,this.bits);let o=Math.ceil((this.bits+Ir)/n)+1;Go(o*2**(n-1),this.Point.Fp.BYTES),jr.set(e,n),this.wnafPrecomputes.delete(e)}hasWindowSize(e){return Bn(e)!==1}};function es(t,e,n,o=!1){if(Ee(t),kr(e,t),bt(o,"allowOversized"),Wo(n,t.Fn,o?t.Fn.ORDER**Po:void 0),e.length!==n.length)throw new Error("arrays of points and scalars must have equal length");let r=e.map(i=>Vo(i,4)),s=n.map(i=>Qo(i,4));return ts(t.ZERO,r,s)}function Mr(t,e,n){if(e){if(e.ORDER!==t)throw new Error("Field.ORDER must match order: Fp == p, Fn == n");return ie(e),e}else return Me(t,{isLE:n})}function Cr(t,e,n={},o){if(t!=="weierstrass"&&t!=="edwards")throw new Error('expected curve type "weierstrass" or "edwards"');if(o===void 0&&(o=t==="edwards"),!e||typeof e!="object")throw new Error(`expected valid ${t} CURVE object`);Tt(n);for(let f of["p","n","h"]){let a=e[f];if(!(Nt(a)&&a!==Tn))throw new Error(`CURVE.${f} must be positive bigint`)}let r=Mr(e.p,n.Fp,o),s=Mr(e.n,n.Fn,o),c=["Gx","Gy","a",t==="weierstrass"?"b":"d"];for(let f of c)if(!r.isValid(e[f]))throw new Error(`CURVE.${f} must be valid field element of CURVE.Fp`);return e=Object.freeze(Object.assign({},e)),{CURVE:e,Fp:r,Fn:s}}function Dr(t,e){return function(o){let r=t(o);return{secretKey:r,publicKey:e(r)}}}/*! noble-curves - MIT License (c) 2022 Paul Miller (paulmillr.com) */var De=BigInt(0),qe=BigInt(1),He=BigInt(2),ns=BigInt(4),qr=BigInt(8);function rs(t,e,n,o){let r=t.sqr(n),s=t.sqr(o),i=t.add(t.mul(e.a,r),s),c=t.add(t.ONE,t.mul(e.d,t.mul(r,s)));return t.eql(i,c)}function Hr(t,e={}){Tt(e,{},{},"extraOpts");let n=e,o=Cr("edwards",t,n,n.FpFnLE),{Fp:r,Fn:s}=o,i=o.CURVE,{h:c}=i;if(pe(r,i.a)!==1)throw new Error("edwards: CURVE.a must be a square in Fp for complete addition formulas");if(pe(r,i.d)!==-1)throw new Error("edwards: CURVE.d must be a non-square in Fp for complete addition formulas");Tt(n,{},{uvRatio:"function",randomBytes:"function"});let f=n.randomBytes===void 0?Xe:n.randomBytes,a=He<<BigInt(r.BYTES*8)-qe;function l(b){if(!r.isOdd)throw new Error("Field does not have .isOdd()");return r.isOdd(b)}let h=n.uvRatio===void 0?(b,u)=>{try{return{isValid:!0,value:r.sqrt(r.div(b,u))}}catch{return{isValid:!1,value:De}}}:n.uvRatio;if(!rs(r,i,i.Gx,i.Gy))throw new Error("bad curve params: generator point");let d=r.eql(i.a,r.neg(r.ONE))?b=>r.neg(b):r.eql(i.a,r.ONE)?b=>b:b=>r.mul(i.a,b);function m(b,u,y=!1){let B=y?qe:De;return We("coordinate "+b,u,B,a),u}function _(b){if(!(b instanceof S))throw new Error("EdwardsPoint expected")}let M=class M{constructor(u,y,B,F){x(this,"X");x(this,"Y");x(this,"Z");x(this,"T");this.X=m("x",u),this.Y=m("y",y),this.Z=m("z",B,!0),this.T=m("t",F),Object.freeze(this)}static CURVE(){return i}static fromAffine(u){if(u instanceof M)throw new Error("extended point not allowed");let{x:y,y:B}=u||{};return m("x",y),m("y",B),new M(y,B,r.ONE,r.mul(y,B))}static fromBytes(u,y=!1){let B=r.BYTES,{a:F,d:I}=i;u=ue(ut(u,B,"point")),bt(y,"zip215");let O=ue(u),R=u[B-1];O[B-1]=R&-129;let k=oe(O),z=y?a:r.ORDER;We("point.y",k,De,z);let $=r.sqr(k),E=r.sub($,r.ONE),j=r.sub(r.mulN(I,$),F),{isValid:C,value:Z}=h(E,j);if(!C)throw new Error("bad point: invalid y coordinate");let W=l(Z),G=(R&128)!==0;if(!y&&r.is0(Z)&&G)throw new Error("bad point: x=0 and x_0=1");return G!==W&&(Z=r.neg(Z)),M.fromAffine({x:Z,y:k})}static fromHex(u,y=!1){return M.fromBytes(Cn(u),y)}get x(){return this.toAffine().x}get y(){return this.toAffine().y}precompute(u=6,y=!0){return D.setWindowSize(this,u),y||this.multiply(He),this}assertValidity(){let u=this,{a:y,d:B}=i;if(u.is0())throw new Error("bad point: ZERO");let{X:F,Y:I,Z:O,T:R}=u,k=r.sqr(F),z=r.sqr(I),$=r.sqr(O),E=r.sqr($),j=r.mul(k,y),C=r.mul(r.add(j,z),$),Z=r.add(E,r.mul(B,r.mul(k,z)));if(!r.eql(C,Z))throw new Error("bad point: equation left != right (1)");let W=r.mul(F,I),G=r.mul(O,R);if(!r.eql(W,G))throw new Error("bad point: equation left != right (2)")}equals(u){_(u);let{X:y,Y:B,Z:F}=this,{X:I,Y:O,Z:R}=u,k=r.mul(y,R),z=r.mul(I,F),$=r.mul(B,R),E=r.mul(O,F);return r.eql(k,z)&&r.eql($,E)}is0(){return this.equals(M.ZERO)}negate(){return new M(r.neg(this.X),this.Y,this.Z,r.neg(this.T))}double(){let{X:u,Y:y,Z:B}=this,F=r.sqr(u),I=r.sqr(y),O=r.mul(r.sqr(B),He),R=d(F),k=r.addN(u,y),z=r.sub(r.subN(r.sqr(k),F),I),$=r.addN(R,I),E=r.subN($,O),j=r.subN(R,I),C=r.mul(z,E),Z=r.mul($,j),W=r.mul(z,j),G=r.mul(E,$);return new M(C,Z,G,W)}add(u){_(u);let{d:y}=i,{X:B,Y:F,Z:I,T:O}=this,{X:R,Y:k,Z:z,T:$}=u,E=r.mul(B,R),j=r.mul(F,k),C=r.mul(r.mulN(O,y),$),Z=r.mul(I,z),W=r.sub(r.subN(r.mulN(r.addN(B,F),r.addN(R,k)),E),j),G=r.subN(Z,C),ht=r.addN(Z,C),gt=r.sub(j,d(E)),_t=r.mul(W,G),At=r.mul(ht,gt),wt=r.mul(W,gt),st=r.mul(G,ht);return new M(_t,At,st,wt)}subtract(u){return _(u),this.add(u.negate())}multiply(u){if(!s.isValidNot0(u))throw new RangeError("invalid scalar: expected 1 <= sc < curve.n");let{p:y,f:B}=D.mulSecret(this,u,c,L);return L([y,B])[0]}multiplyUnsafe(u){if(!s.isValid(u))throw new RangeError("invalid scalar: expected 0 <= sc < curve.n");return u===De?M.ZERO:this.is0()||u===qe?this:D.mulUnsafe(this,u,L)}isSmallOrder(){return this.clearCofactor().is0()}isTorsionFree(){return D.mulUnsafe(this,i.n).is0()}toAffine(u){let y=this,B=u;if(B!=null&&typeof B!="bigint")throw new TypeError('"invertedZ" expected bigint, got type='+typeof B);let{X:F,Y:I,Z:O}=y,R=y.is0();B==null&&(B=R?r.create(qr):r.inv(O));let k=r.mul(F,B),z=r.mul(I,B),$=r.mul(O,B);if(R)return{x:r.ZERO,y:r.ONE};if(!r.eql($,r.ONE))throw new Error("invZ was invalid");return{x:k,y:z}}clearCofactor(){return c===qe?this:c===He?this.double():c===ns?this.double().double():c===qr?this.double().double().double():this.multiplyUnsafe(c)}toBytes(){let{x:u,y}=this.toAffine(),B=r.toBytes(y);return B[B.length-1]|=l(u)?128:0,B}toHex(){return jn(this.toBytes())}toString(){return`<Point ${this.is0()?"ZERO":this.toHex()}>`}};x(M,"BASE",new M(i.Gx,i.Gy,r.ONE,r.mul(i.Gx,i.Gy))),x(M,"ZERO",new M(r.ZERO,r.ONE,r.ONE,r.ZERO)),x(M,"Fp",r),x(M,"Fn",s);let S=M,L=b=>Fr(S,b),D=new Ce(S,f);return D.bits>=6&&S.BASE.precompute(6),Object.freeze(S.prototype),Object.freeze(S),S}function Ur(t,e,n={}){if(Ee(t),typeof e!="function")throw new Error('"hash" function param is required');let o=e,r=n;Tt(r,{},{adjustScalarBytes:"function",randomBytes:"function",domain:"function",prehash:"function",zip215:"boolean",mapToCurve:"function",toMontgomery:"function",toMontgomerySecret:"function"});let{prehash:s}=r,{BASE:i,Fp:c,Fn:f}=t,a=o.outputLen,l=2*c.BYTES;if(a!==void 0&&(re(a,"hash.outputLen"),a!==l))throw new Error(`hash.outputLen must be ${l}, got ${a}`);let h=r.randomBytes===void 0?Xe:r.randomBytes,d=r.toMontgomery,m=r.toMontgomerySecret,_=r.adjustScalarBytes===void 0?E=>E:r.adjustScalarBytes,S=r.domain===void 0?(E,j,C)=>{if(bt(C,"phflag"),j.length||C)throw new Error("Contexts/pre-hash are not supported");return E}:r.domain;function L(E){return f.create(oe(E))}function D(E){let j=O.secretKey;ut(E,O.secretKey,"secretKey");let C=ut(o(E),2*j,"hashedSecretKey"),Z=_(C.slice(0,j)),W=C.slice(j,2*j),G=L(Z);return{head:Z,prefix:W,scalar:G}}function M(E){let{head:j,prefix:C,scalar:Z}=D(E),W=i.multiply(Z),G=W.toBytes();return{head:j,prefix:C,scalar:Z,point:W,pointBytes:G}}function b(E){return M(E).pointBytes}function u(E=Uint8Array.of(),...j){let C=Ye(...j);return L(o(S(C,ut(E,void 0,"context"),!!s)))}function y(E,j,C={}){Tt(C,{},{},"options"),E=ue(ut(E,void 0,"message")),s&&(E=s(E));let{prefix:Z,scalar:W,pointBytes:G}=M(j),ht=u(C.context,Z,E),gt=i.multiply(ht).toBytes(),_t=u(C.context,gt,G,E),At=f.create(ht+_t*W);if(!f.isValid(At))throw new Error("sign failed: invalid s");let wt=Ye(gt,f.toBytes(At));return ut(wt,O.signature,"result")}let B={zip215:r.zip215};function F(E,j,C,Z=B){Tt(Z);let{context:W}=Z,G=Z.zip215===void 0?!!B.zip215:Z.zip215,ht=O.signature;E=ut(E,ht,"signature"),j=ut(j,void 0,"message"),C=ut(C,O.publicKey,"publicKey"),G!==void 0&&bt(G,"zip215"),s&&(j=s(j));let gt=ht/2,_t=E.subarray(0,gt),At=oe(E.subarray(gt,ht)),wt,st,p;try{wt=t.fromBytes(C,G),st=t.fromBytes(_t,G),p=i.multiplyUnsafe(At)}catch{return!1}if(!G&&wt.isSmallOrder())return!1;let T=u(W,_t,C,j);return st.add(wt.multiplyUnsafe(T)).subtract(p).clearCofactor().is0()}let I=c.BYTES,O={secretKey:I,publicKey:I,signature:2*I,seed:I};function R(E){return E=E===void 0?h(O.seed):E,ut(E,O.seed,"seed")}function k(E){return ae(E)&&E.length===O.secretKey}function z(E,j){try{return!!t.fromBytes(E,j===void 0?B.zip215:j)}catch{return!1}}let $={getExtendedPublicKey:M,randomSecretKey:R,isValidSecretKey:k,isValidPublicKey:z,toMontgomery(E){if(d===void 0)throw new Error("Montgomery conversion is not supported for this curve");return d(t.fromBytes(E))},toMontgomerySecret(E){if(m===void 0)throw new Error("Montgomery conversion is not supported for this curve");return m(E)}};return Object.freeze(O),Object.freeze($),Object.freeze({keygen:Dr(R,b),getPublicKey:b,sign:y,verify:F,utils:$,Point:t,lengths:O})}/*! noble-curves - MIT License (c) 2022 Paul Miller (paulmillr.com) */var On=BigInt(1),zr=BigInt(2);var os=BigInt(5),ss=BigInt(8),An=BigInt("0x7fffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffed"),is={p:An,n:BigInt("0x1000000000000000000000000000000014def9dea2f79cd65812631a5cf5d3ed"),h:ss,a:BigInt("0x7fffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffec"),d:BigInt("0x52036cee2b6ffe738cc740797779e89800700a4d4141d8ab75eb4dca135978a3"),Gx:BigInt("0x216936d3cd6e53fec0a4e231fdd6dc5c692cc7609525a7b2c9562d608f25d51a"),Gy:BigInt("0x6666666666666666666666666666666666666666666666666666666666666658")};function cs(t){let e=BigInt(10),n=BigInt(20),o=BigInt(40),r=BigInt(80),s=An,c=t*t%s*t%s,f=yt(c,zr,s)*c%s,a=yt(f,On,s)*t%s,l=yt(a,os,s)*a%s,h=yt(l,e,s)*l%s,d=yt(h,n,s)*h%s,m=yt(d,o,s)*d%s,_=yt(m,r,s)*m%s,S=yt(_,r,s)*m%s,L=yt(S,e,s)*l%s;return{pow_p_5_8:yt(L,zr,s)*t%s,b2:c}}function Pr(t){return t[0]&=248,t[31]&=127,t[31]|=64,t}var $r=BigInt("19681161376707505956807079304988542015446066515923890162744021073123829784752");function fs(t,e){let n=An,o=J(e*e*e,n),r=J(o*o*e,n),s=cs(t*r).pow_p_5_8,i=J(t*o*s,n),c=J(e*i*i,n),f=i,a=J(i*$r,n),l=c===t,h=c===J(-t,n),d=c===J(-t*$r,n);return l&&(i=f),(h||d)&&(i=a),lr(i,n)&&(i=J(-i,n)),{isValid:l||h,value:i}}var _n=Hr(is,{uvRatio:fs}),Zr=_n.Fp;function as(t){let{y:e}=t;return Zr.toBytes(Zr.div(On+e,On-e))}function us(t){let e=_n.Fp.BYTES;return H(t,e),Pr(mn(t.subarray(0,e))).subarray(0,e)}function ls(t){return Ur(_n,mn,Object.assign({adjustScalarBytes:Pr,toMontgomery:as,toMontgomerySecret:us,zip215:!0},t))}var Yr=ls({});window.EvotePQ={ml_dsa44:Or,ed25519:Yr,sha256:Lr};})();
</script>
<script>
"use strict";
/* ==========================================================================
   EVOTE v2 client — crypto, ledger, transport, UI. No dependencies, no CDN.
   ========================================================================== */
const $ = id => document.getElementById(id);
const el = (t, c, h) => { const n = document.createElement(t); if (c) n.className = c; if (h != null) n.innerHTML = h; return n; };
const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const clamp = (v, a, b) => Math.max(a, Math.min(b, v));
const nowSec = () => Math.floor(Date.now() / 1000);
const tick = () => new Promise(r => setTimeout(r, 0));
const rand = n => { const b = new Uint8Array(n); crypto.getRandomValues(b); return b; };
const u8 = n => new Uint8Array(n);
const concat = (...arrs) => { let n = 0; for (const a of arrs) n += a.length; const o = u8(n); let p = 0; for (const a of arrs) { o.set(a, p); p += a.length; } return o; };
const b64 = bytes => { let s = ''; for (let i = 0; i < bytes.length; i++) s += String.fromCharCode(bytes[i]); return btoa(s); };
const unb64 = str => { const s = atob(String(str).trim()); const b = u8(s.length); for (let i = 0; i < s.length; i++) b[i] = s.charCodeAt(i); return b; };
const hex = bytes => Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('');
const unhex = h => { const b = u8(h.length / 2); for (let i = 0; i < b.length; i++) b[i] = parseInt(h.substr(i * 2, 2), 16); return b; };
const enc = s => new TextEncoder().encode(s);
const dec = b => new TextDecoder().decode(b);
const short = (s, n = 10) => !s ? '—' : (s.length <= n * 2 ? s : s.slice(0, n) + '…' + s.slice(-6));
const ago = ts => { const d = nowSec() - ts; if (d < 60) return d + 's ago'; if (d < 3600) return Math.floor(d / 60) + 'm ago'; if (d < 86400) return Math.floor(d / 3600) + 'h ago'; return Math.floor(d / 86400) + 'd ago'; };
const fmtTime = ts => new Date(ts * 1000).toLocaleString();
const be32 = n => { const b = u8(4); new DataView(b.buffer).setUint32(0, n >>> 0, false); return b; };

/* ---------------------------------------------------------------- hashing */
function firstPrimes(n) { const out = []; for (let c = 2; out.length < n; c++) { let p = true; for (let d = 2; d * d <= c; d++) if (c % d === 0) { p = false; break; } if (p) out.push(c); } return out; }
function isqrt(n) { if (n < 2n) return n; let x = 1n << BigInt(Math.ceil(n.toString(2).length / 2)); for (;;) { const y = (x + n / x) >> 1n; if (y >= x) return x; x = y; } }
function icbrt(n) { if (n < 2n) return n; let x = 1n << BigInt(Math.ceil(n.toString(2).length / 3) + 1); for (;;) { const y = (2n * x + n / (x * x)) / 3n; if (y >= x) return x; x = y; } }
const PRIMES = firstPrimes(80);
const M32 = 0xffffffffn;
const K256 = PRIMES.slice(0, 64).map(p => Number(icbrt(BigInt(p) << 96n) & M32));
const H256 = PRIMES.slice(0, 8).map(p => Number(isqrt(BigInt(p) << 64n) & M32));
const M64 = (1n << 64n) - 1n;
const K512 = PRIMES.map(p => icbrt(BigInt(p) << 192n) & M64);
const H512 = PRIMES.slice(0, 8).map(p => isqrt(BigInt(p) << 128n) & M64);

function sha256(msg) {
  const len = msg.length, pad = (56 - (len + 1) % 64 + 64) % 64, total = len + 1 + pad + 8;
  const buf = u8(total); buf.set(msg); buf[len] = 0x80;
  const dv = new DataView(buf.buffer), bits = len * 8;
  dv.setUint32(total - 8, Math.floor(bits / 4294967296), false); dv.setUint32(total - 4, bits >>> 0, false);
  const H = Uint32Array.from(H256), W = new Uint32Array(64);
  for (let off = 0; off < total; off += 64) {
    for (let t = 0; t < 16; t++) W[t] = dv.getUint32(off + t * 4, false);
    for (let t = 16; t < 64; t++) {
      const x = W[t - 15], y = W[t - 2];
      const s0 = ((x >>> 7) | (x << 25)) ^ ((x >>> 18) | (x << 14)) ^ (x >>> 3);
      const s1 = ((y >>> 17) | (y << 15)) ^ ((y >>> 19) | (y << 13)) ^ (y >>> 10);
      W[t] = (W[t - 16] + s0 + W[t - 7] + s1) >>> 0;
    }
    let a = H[0], b = H[1], c = H[2], d = H[3], e = H[4], f = H[5], g = H[6], h = H[7];
    for (let t = 0; t < 64; t++) {
      const S1 = ((e >>> 6) | (e << 26)) ^ ((e >>> 11) | (e << 21)) ^ ((e >>> 25) | (e << 7));
      const ch = (e & f) ^ (~e & g);
      const t1 = (h + S1 + ch + K256[t] + W[t]) >>> 0;
      const S0 = ((a >>> 2) | (a << 30)) ^ ((a >>> 13) | (a << 19)) ^ ((a >>> 22) | (a << 10));
      const mj = (a & b) ^ (a & c) ^ (b & c);
      const t2 = (S0 + mj) >>> 0;
      h = g; g = f; f = e; e = (d + t1) >>> 0; d = c; c = b; b = a; a = (t1 + t2) >>> 0;
    }
    H[0] = (H[0] + a) >>> 0; H[1] = (H[1] + b) >>> 0; H[2] = (H[2] + c) >>> 0; H[3] = (H[3] + d) >>> 0;
    H[4] = (H[4] + e) >>> 0; H[5] = (H[5] + f) >>> 0; H[6] = (H[6] + g) >>> 0; H[7] = (H[7] + h) >>> 0;
  }
  const out = u8(32), odv = new DataView(out.buffer);
  for (let i = 0; i < 8; i++) odv.setUint32(i * 4, H[i], false);
  return out;
}
const r64 = (x, n) => ((x >> n) | (x << (64n - n))) & M64;
function sha512(msg) {
  const len = msg.length, pad = (112 - (len + 1) % 128 + 128) % 128, total = len + 1 + pad + 16;
  const buf = u8(total); buf.set(msg); buf[len] = 0x80;
  let bits = BigInt(len) * 8n;
  for (let i = 0; i < 16; i++) { buf[total - 1 - i] = Number(bits & 255n); bits >>= 8n; }
  const H = H512.slice(), W = new Array(80);
  for (let off = 0; off < total; off += 128) {
    for (let t = 0; t < 16; t++) { let w = 0n; for (let j = 0; j < 8; j++) w = (w << 8n) | BigInt(buf[off + t * 8 + j]); W[t] = w; }
    for (let t = 16; t < 80; t++) {
      const x = W[t - 15], y = W[t - 2];
      const s0 = r64(x, 1n) ^ r64(x, 8n) ^ (x >> 7n);
      const s1 = r64(y, 19n) ^ r64(y, 61n) ^ (y >> 6n);
      W[t] = (W[t - 16] + s0 + W[t - 7] + s1) & M64;
    }
    let a = H[0], b = H[1], c = H[2], d = H[3], e = H[4], f = H[5], g = H[6], h = H[7];
    for (let t = 0; t < 80; t++) {
      const S1 = r64(e, 14n) ^ r64(e, 18n) ^ r64(e, 41n);
      const ch = (e & f) ^ (~e & g);
      const t1 = (h + S1 + ch + K512[t] + W[t]) & M64;
      const S0 = r64(a, 28n) ^ r64(a, 34n) ^ r64(a, 39n);
      const mj = (a & b) ^ (a & c) ^ (b & c);
      const t2 = (S0 + mj) & M64;
      h = g; g = f; f = e; e = (d + t1) & M64; d = c; c = b; b = a; a = (t1 + t2) & M64;
    }
    H[0] = (H[0] + a) & M64; H[1] = (H[1] + b) & M64; H[2] = (H[2] + c) & M64; H[3] = (H[3] + d) & M64;
    H[4] = (H[4] + e) & M64; H[5] = (H[5] + f) & M64; H[6] = (H[6] + g) & M64; H[7] = (H[7] + h) & M64;
  }
  const out = u8(64);
  for (let i = 0; i < 8; i++) { let v = H[i]; for (let j = 7; j >= 0; j--) { out[i * 8 + j] = Number(v & 255n); v >>= 8n; } }
  return out;
}
function hmac256(key, msg) {
  if (key.length > 64) key = sha256(key);
  const k = u8(64); k.set(key);
  const ip = u8(64), op = u8(64);
  for (let i = 0; i < 64; i++) { ip[i] = k[i] ^ 0x36; op[i] = k[i] ^ 0x5c; }
  return sha256(concat(op, sha256(concat(ip, msg))));
}
async function pbkdf2(pass, salt, iter, dkLen, onProgress) {
  const blocks = Math.ceil(dkLen / 32), out = u8(blocks * 32);
  for (let b = 1; b <= blocks; b++) {
    let U = hmac256(pass, concat(salt, be32(b)));
    const T = U.slice();
    for (let i = 1; i < iter; i++) {
      U = hmac256(pass, U);
      for (let j = 0; j < 32; j++) T[j] ^= U[j];
      if ((i & 2047) === 0) { if (onProgress) onProgress(((b - 1) * iter + i) / (blocks * iter)); await tick(); }
    }
    out.set(T, (b - 1) * 32);
  }
  return out.slice(0, dkLen);
}
// v3 keystream: one full 32-byte HMAC block per 32 bytes of data. (The v2 stream below stepped
// 64 bytes per 32-byte block, so bytes 32-63 of every block were never encrypted.)
function streamXor3(key, nonce, data) {
  const out = u8(data.length);
  for (let i = 0; i < data.length; i += 32) {
    const ks = hmac256(key, concat(enc('ks3'), nonce, be32(i / 32)));
    for (let j = 0; j < 32 && i + j < data.length; j++) out[i + j] = data[i + j] ^ ks[j];
  }
  return out;
}
function streamXor(key, nonce, data) {      // legacy v2 - decrypt only
  const out = u8(data.length);
  for (let i = 0; i < data.length; i += 64) {
    const ks = hmac256(key, concat(nonce, be32(i / 64)));
    for (let j = 0; j < 64 && i + j < data.length; j++) out[i + j] = data[i + j] ^ ks[j];
  }
  return out;
}

/* ---------------------------------------------------------------- ed25519 */
const P = (1n << 255n) - 19n;
const L = (1n << 252n) + 27742317777372353535851937790883648493n;
const md = (a, m = P) => { const r = a % m; return r >= 0n ? r : r + m; };
function pw(b, e, m = P) { let r = 1n; b = md(b, m); while (e > 0n) { if (e & 1n) r = r * b % m; b = b * b % m; e >>= 1n; } return r; }
const iv = a => pw(md(a), P - 2n);
const D = md(-121665n * iv(121666n));
const SQRT_M1 = pw(2n, (P - 1n) / 4n);
function recoverX(y, sign) {
  if (y >= P) return null;
  const y2 = y * y % P, u = md(y2 - 1n), v = md(D * y2 + 1n);
  if (v === 0n) return null;
  let x = md(u * pw(v, 3n) % P * pw(md(u * pw(v, 7n)), (P - 5n) / 8n));
  const chk = md(v * x % P * x);
  if (chk !== u) { if (chk === md(-u)) x = md(x * SQRT_M1); else return null; }
  if (x === 0n && sign === 1) return null;
  if (Number(x & 1n) !== sign) x = P - x;
  return x;
}
const GY = md(4n * iv(5n)), GX = recoverX(GY, 0);
const G = [GX, GY, 1n, md(GX * GY)];
const IDENT = [0n, 1n, 1n, 0n];
function ptAdd(p, q) {
  const A = md((p[1] - p[0]) * (q[1] - q[0]));
  const B = md((p[1] + p[0]) * (q[1] + q[0]));
  const C = md(2n * p[3] * q[3] * D);
  const E2 = md(2n * p[2] * q[2]);
  const E = md(B - A), F = md(E2 - C), Gg = md(E2 + C), H = md(B + A);
  return [md(E * F), md(Gg * H), md(F * Gg), md(E * H)];
}
function ptMul(p, s) {
  s = md(s, L); if (s === 0n) return IDENT;
  const tbl = [IDENT]; for (let i = 1; i < 16; i++) tbl.push(ptAdd(tbl[i - 1], p));
  let acc = IDENT, started = false;
  for (let i = 63; i >= 0; i--) {
    if (started) { acc = ptAdd(acc, acc); acc = ptAdd(acc, acc); acc = ptAdd(acc, acc); acc = ptAdd(acc, acc); }
    const d = Number((s >> BigInt(i * 4)) & 15n);
    if (d) { acc = ptAdd(acc, tbl[d]); started = true; }
  }
  return acc;
}
let GTBL = null;
function initG() {
  if (GTBL) return;
  GTBL = []; let base = G;
  for (let i = 0; i < 64; i++) {
    const w = [IDENT]; let acc = base;
    for (let j = 1; j < 16; j++) { w.push(acc); acc = ptAdd(acc, base); }
    GTBL.push(w); base = acc;
  }
}
function gMul(s) { initG(); let acc = IDENT; for (let i = 0; i < 64; i++) { const d = Number((s >> BigInt(i * 4)) & 15n); if (d) acc = ptAdd(acc, GTBL[i][d]); } return acc; }
function ptEncode(p) {
  const z = iv(p[2]), x = md(p[0] * z), y = md(p[1] * z);
  const out = u8(32); let v = y;
  for (let i = 0; i < 32; i++) { out[i] = Number(v & 255n); v >>= 8n; }
  if (Number(x & 1n)) out[31] |= 0x80;
  return out;
}
function ptDecode(b) {
  if (b.length !== 32) return null;
  const sign = b[31] >> 7; let y = 0n;
  for (let i = 31; i >= 0; i--) y = (y << 8n) | BigInt(i === 31 ? b[i] & 0x7f : b[i]);
  const x = recoverX(y, sign); if (x === null) return null;
  return [x, y, 1n, md(x * y)];
}
const leBytes = b => { let v = 0n; for (let i = b.length - 1; i >= 0; i--) v = (v << 8n) | BigInt(b[i]); return v; };
function le32(v) { const o = u8(32); for (let i = 0; i < 32; i++) { o[i] = Number(v & 255n); v >>= 8n; } return o; }
const ED = {
  keyFromSeed(seed) {
    if (seed.length !== 32) throw new Error('seed must be 32 bytes');
    const h = sha512(seed), a = h.slice(0, 32);
    a[0] &= 248; a[31] &= 127; a[31] |= 64;
    const scalar = leBytes(a), pub = ptEncode(gMul(scalar));
    return { seed, scalar, prefix: h.slice(32), pub, id: pubToId(pub) };
  },
  sign(msg, key) {
    const r = md(leBytes(sha512(concat(key.prefix, msg))), L);
    const R = ptEncode(gMul(r));
    const k = md(leBytes(sha512(concat(R, key.pub, msg))), L);
    const S = md(r + k * key.scalar, L);
    return concat(R, le32(S));
  },
  verify(msg, sig, pub) {
    try {
      if (sig.length !== 64) return false;
      const R = ptDecode(sig.slice(0, 32)); if (!R) return false;
      const A = ptDecode(pub); if (!A) return false;
      const S = leBytes(sig.slice(32)); if (S >= L) return false;
      const k = md(leBytes(sha512(concat(sig.slice(0, 32), pub, msg))), L);
      const lhs = gMul(S), rhs = ptAdd(R, ptMul(A, k));
      return md(lhs[0] * rhs[2]) === md(rhs[0] * lhs[2]) && md(lhs[1] * rhs[2]) === md(rhs[1] * lhs[2]);
    } catch (e) { return false; }
  }
};
const SPKI = unhex('302a300506032b6570032100');
function pubToId(pub) {
  const der = concat(SPKI, pub), b = b64(der);
  let pem = '-----BEGIN PUBLIC KEY-----\n';
  for (let i = 0; i < b.length; i += 64) pem += b.slice(i, i + 64) + '\n';
  pem += '-----END PUBLIC KEY-----\n';
  return btoa(pem);
}
function idToPub(id) {
  try {
    const pem = atob(String(id).trim());
    const der = unb64(pem.replace(/-----(BEGIN|END)[^-]*-----|\s+/g, ''));
    if (der.length !== 44) return null;
    return der.slice(12);
  } catch (e) { return null; }
}

/* ---------------------------------------------------------------- post-quantum (v2) key
   ML-DSA-44 + SHA-256 here come from the inlined noble bundle (MIT). The E2 key = the wallet's Ed25519 key + an ML-DSA-44
   key from a 32-byte seed; seed layout ed25519 seed (32) | ML-DSA seed (32) is the same as tools/v2tool.php. */
const PQ = window.EvotePQ || null;
const PQ_CTX = enc('EVOTE-v2'), PQ_PK = 1312, PQ_SIG = 2420;
function v2Address(bundle) { return 'E2' + hex(sha256(concat(enc('EVOTE-ADDR-v2'), bundle))); }
function pqAttach(key, pqSeed) {
  if (!PQ) throw new Error('post-quantum code did not load');
  const kp = PQ.ml_dsa44.keygen(pqSeed);
  key.pqSeed = pqSeed; key.pqPk = kp.publicKey; key.pqSk = kp.secretKey;
  key.bundle = concat(key.pub, kp.publicKey); key.addr2 = v2Address(key.bundle);
  return key;
}
const isMine = a => !!(S.key && a && (a === S.key.id || (S.key.addr2 && a === S.key.addr2)));
const myAddrs = () => S.key ? [S.key.id, ...(S.key.addr2 ? [S.key.addr2] : [])] : [];
const mainAddr = () => S.key ? (S.key.addr2 || S.key.id) : '';

/* ---------------------------------------------------------------- wallet file */
const WALLET_ITER = 60000;
async function walletEncrypt(key, pass, label, onProgress) {
  const salt = rand(16), nonce = rand(16);
  const dk = await pbkdf2(enc(pass), salt, WALLET_ITER, 64, onProgress);
  const kE = dk.slice(0, 32), kM = dk.slice(32);
  const v4 = !!key.pqSeed;            // v4 = v3 + the post-quantum (E2) key; same encryption, own MAC label
  const data = { seed: hex(key.seed), pub: key.id, label, created: nowSec() };
  if (v4) { data.pq_seed = hex(key.pqSeed); data.addr = key.addr2; }
  const ct = streamXor3(kE, nonce, enc(JSON.stringify(data)));
  const tag = hmac256(kM, concat(enc(v4 ? 'evote-wallet-v4' : 'evote-wallet-v3'), salt, nonce, ct));
  return Object.assign({ format: 'evote-wallet', version: v4 ? 4 : 3, pub: key.id }, v4 ? { addr: key.addr2 } : {}, { label, created: nowSec(),
           kdf: { alg: 'pbkdf2-hmac-sha256', salt: b64(salt), iter: WALLET_ITER }, nonce: b64(nonce), ct: b64(ct), tag: b64(tag) });
}
async function walletDecrypt(file, pass, onProgress) {
  if (!file || file.format !== 'evote-wallet') throw new Error('not an EVOTE wallet file');
  const salt = unb64(file.kdf.salt), nonce = unb64(file.nonce), ct = unb64(file.ct), tag = unb64(file.tag);
  const dk = await pbkdf2(enc(pass), salt, file.kdf.iter || WALLET_ITER, 64, onProgress);
  const kE = dk.slice(0, 32), kM = dk.slice(32);
  const ver = file.version | 0, v3 = ver === 3 || ver === 4;
  if (ver > 4) throw new Error('wallet file version ' + ver + ' is newer than this page - update index.php');
  const want = hmac256(kM, concat(enc(ver === 4 ? 'evote-wallet-v4' : v3 ? 'evote-wallet-v3' : 'evote-wallet-v2'), salt, nonce, ct));
  let diff = 0; for (let i = 0; i < 32; i++) diff |= want[i] ^ tag[i];
  if (diff !== 0) throw new Error('wrong passphrase (authentication tag mismatch)');
  const data = JSON.parse(dec(v3 ? streamXor3(kE, nonce, ct) : streamXor(kE, nonce, ct)));
  const key = ED.keyFromSeed(unhex(data.seed));
  if (key.id !== file.pub) throw new Error('wallet public key mismatch');
  if (ver === 4) {
    if (!/^[0-9a-f]{64}$/.test(String(data.pq_seed || ''))) throw new Error('wallet file is missing its post-quantum key');
    pqAttach(key, unhex(data.pq_seed));
    if (key.addr2 !== data.addr || (file.addr && key.addr2 !== file.addr)) throw new Error('wallet E2 address mismatch');
  }
  return { key, label: data.label || file.label || '', created: data.created || file.created || nowSec() };
}

/* ---------------------------------------------------------------- wire + ledger */
function makeLine(key, type, fields, v2) {
  if (v2) {                              // hybrid post-quantum line: Ed25519 AND ML-DSA-44 over the same text
    if (!key.pqSk) throw new Error('this wallet has no post-quantum key');
    const payload = [type, '2', key.addr2, String(nowSec()), b64(rand(16)), ...fields.map(String)].join('|'), m = enc(payload);
    return payload + '|' + b64(key.bundle) + '|' + b64(ED.sign(m, key)) + '|' + b64(PQ.ml_dsa44.sign(m, key.pqSk, { context: PQ_CTX }));
  }
  const payload = [type, '1', key.id, String(nowSec()), b64(rand(16)), ...fields.map(String)].join('|');
  return payload + '|' + b64(ED.sign(enc(payload), key));
}
/* sign as whichever of my addresses owns the coin: the old key id -> v1 line, my E2 address -> v2 line */
function signAs(owner, type, fields) { return makeLine(S.key, type, fields, !!S.key.addr2 && owner === S.key.addr2); }
const isV2Addr = a => /^E2[0-9a-f]{64}$/.test(String(a || ''));
const isAddr = a => isV2Addr(a) || !!idToPub(a);
function parseLine(line) {
  const t = String(line).trim();
  const parts = t.split('|');
  if (parts.length >= 9 && parts[1] === '2' && isV2Addr(parts[2]) && /^\d+$/.test(parts[3])) {
    // v2 (post-quantum) line: ...|key|ed25519 sig|ML-DSA sig - checked right here (verifyParsed), like the server does
    let pqSig, edSig, bundle;
    try { pqSig = unb64(parts.pop()); edSig = unb64(parts.pop()); bundle = unb64(parts.pop()); } catch (e) { return null; }
    if (bundle.length !== 32 + PQ_PK || edSig.length !== 64 || pqSig.length !== PQ_SIG) return null;
    return { line: t, hash: hex(sha256(enc(t))), type: parts[0], pub: parts[2], v2: true, ts: parseInt(parts[3], 10), nonce: parts[4], p: parts,
             payload: parts.join('|'), bundle, sig: edSig, pqSig };
  }
  if (parts.length < 6 || parts[1] !== '1' || !/^\d+$/.test(parts[3])) return null;
  const sigB = parts.pop();
  let sig; try { sig = unb64(sigB); } catch (e) { return null; }
  const pub = idToPub(parts[2]); if (!pub || sig.length !== 64) return null;
  const payload = parts.join('|');
  return { line: t, hash: hex(sha256(enc(t))), type: parts[0], pub: parts[2], pubBytes: pub,
           ts: parseInt(parts[3], 10), nonce: parts[4], p: parts, sig, payload };
}
function verifyV2(v) {
  try {
    if (v2Address(v.bundle) !== v.pub) return false;                       // the key must belong to the E2 address
    const m = enc(v.payload);
    if (!ED.verify(m, v.sig, v.bundle.slice(0, 32))) return false;          // cheap check first
    if (!PQ) return S.srvId.has(v.hash);                                    // (bundle missing: fall back to the server's word)
    return PQ.ml_dsa44.verify(v.pqSig, m, v.bundle.slice(32), { context: PQ_CTX });
  } catch (e) { return false; }
}
function verifyParsed(v) { return v.v2 ? verifyV2(v) : ED.verify(enc(v.payload), v.sig, v.pubBytes); }

const S = {
  mode: 'boot', backend: null, boot: null,
  key: null, walletFile: null, label: '', created: 0, pass: '',
  lines: [], byHash: new Map(), verified: new Set(), bad: new Set(),
  st: { tokens: new Map(), votes: new Map(), conflicts: [], assets: new Map(), ballots: new Map(), bvotes: new Map() },
  lastId: 0, lastSync: 0, syncing: false, snap: null,
  srvId: new Map(),                                  // line hash -> server line id (= the server's first-come order)
  ledgerOf: new Map(),                               // line hash -> token id, for lines of a token's own ledger (EVOTE lines: not in here)
  cur: {}, tsnap: {},                                // per token ledger this browser carries: pull cursor + its signed checkpoint
  carry: new Set(), held: new Set(), reg: new Map(), regAt: 0,   // carried token ledgers, tokens my addresses hold, the server's registry
  rePushed: new Set(),                               // unconfirmed lines already offered to the server this page load
  prefs: { theme: 'midnight', density: 'comfortable', motion: false, sound: true, syncSec: 6, autoSync: true, verify: true,
           viz: { speed: 1, glow: 1, particles: 1, orbit: 1, trails: .5, scale: 1, grid: true } },
  ui: { section: 'overview', coinFilter: 'unspent', coinSort: 'newest', coinQuery: '', sel: new Set(), views: [],
        lfilter: 'all', lquery: '', llimit: 120, adminToken: '', admin: null, voteChoice: null, voteCoin: '', voteCoins: new Set() },
  mesh: { room: '', joined: false, since: 0, peers: new Map(), pcs: new Map(), chans: new Map(), authed: new Map(), making: new Map(), ignore: new Map(), buf: new Map(), myId: hex(rand(4)), ice: [], polling: false, rx: 0, tx: 0 },
  activity: [], selftest: null, undo: null, fileMode: null
};
const OPT_COLORS = ['--indigo', '--cyan', '--green', '--amber', '--magenta', '--violet', '--teal', '--red'];
const cssVar = n => getComputedStyle(document.documentElement).getPropertyValue(n).trim();
const nameOf = pub => { const L = (S.boot && S.boot.labels) || {}; return L[pub] || (isMine(pub) ? (S.label || 'you') + (S.key.addr2 ? (pub === S.key.addr2 ? ' (E2)' : ' (old key)') : '') : short(pub, 8)); };
const issuerSet = () => new Set(((S.boot && S.boot.issuers) || []).map(i => i.pub));

const height = () => (S.snap ? S.snap.meta.count : 0) + S.lines.length;
const SEP = () => !!(S.boot && S.boot.ledgers && S.boot.ledgers.v >= 2);   // the server keeps one ledger per token
function replay() {
  const iss = issuerSet();
  // Order = the server's first-come order for every line it confirmed (its line id), then lines only
  // seen locally / from peers ("unconfirmed"), by timestamp. A signer picks their own timestamp, so a
  // back-dated second spend can no longer jump ahead of the spend the server accepted first.
  const sid = l => S.srvId.get(l.hash);
  const lg = l => S.ledgerOf.get(l.hash) || '';           // '' = EVOTE (it holds the token registry, so it goes first)
  const arr = S.lines.filter(l => !S.bad.has(l.hash)).slice().sort((a, b) => {
    const ia = sid(a), ib = sid(b);
    if (ia != null && ib != null) { const la = lg(a), lb = lg(b); if (la !== lb) return la === '' ? -1 : lb === '' ? 1 : (la < lb ? -1 : 1); return ia - ib; }
    if (ia != null) return -1;
    if (ib != null) return 1;
    return a.ts - b.ts || (a.hash < b.hash ? -1 : a.hash > b.hash ? 1 : 0);
  });
  const tokens = new Map(), votes = new Map(), conflicts = [], assets = new Map();
  const ballots = new Map(), bvotes = new Map();          // ballot rounds (part 12) + their votes, key ballot|coin
  const spendOf = new Map(), lastOf = new Map();
  if (S.snap) {                                   // start from the signed checkpoint state, then apply newer lines
    const O = S.snap.owners;
    for (const [id, ci, symbol, name, cap, minted, feeMode, feeArg, frozen, ts, lh, delisted] of (S.snap.assets || []))
      assets.set(id, { id, creator: O[ci], symbol, name, cap, minted, feeMode, feeArg, frozen: !!frozen, ts, line: lh, delisted: delisted || 0 });
    for (const [h, o, amount, spent, is, ts, updated, last, recv, asset] of S.snap.tokens) {
      if (asset ? !assets.has(asset) : !iss.has(O[is])) continue;
      tokens.set(h, { hash: h, owner: O[o], amount, spent: !!spent, issuer: O[is], ts, updated, history: last ? [last] : [], received: !!recv, snap: true, asset: asset || null });
      if (last) { lastOf.set(h, last); if (spent) spendOf.set(h, last); }
    }
    for (const [id, ast, ci, q64, opts, closes, closed, ts, lh] of (S.snap.ballots || [])) {
      let question = '', options = []; try { question = dec(unb64(q64)); options = JSON.parse(opts); } catch (e) { continue; }
      ballots.set(id, { id, asset: ast || null, creator: O[ci], question, options, closes, closed: !!closed, ts, line: lh });
    }
    for (const [bid, coin, c64, vi, amount, ts, vh] of (S.snap.bvotes || [])) {
      let cand = ''; try { cand = dec(unb64(c64)); } catch (e) { continue; }
      bvotes.set(bid + '|' + coin, { ballot: bid, coin, candidate: cand, voter: O[vi], amount, ts, hash: vh });
    }
    for (const [tok, c64, vi, ts, vh] of S.snap.votes) {
      const t = tokens.get(tok); if (!t) continue;
      let cand = ''; try { cand = dec(unb64(c64)); } catch (e) { continue; }
      votes.set(tok, { candidate: cand, voter: O[vi], ts, amount: t.amount, hash: vh });
    }
  }
  for (const [aid, ts] of Object.entries(S.tsnap)) {    // each carried token ledger's signed checkpoint: its coins, its live numbers, its ballots
    const O = ts.owners;
    for (const [id, ci, symbol, name, cap, minted, feeMode, feeArg, frozen, t0, lh] of (ts.assets || [])) {
      if (id !== aid) continue; const was = assets.get(id) || {};
      assets.set(id, { id, creator: O[ci], symbol, name, cap, minted, feeMode, feeArg, frozen: !!frozen, ts: t0, line: lh, delisted: was.delisted || 0 });
    }
    for (const [h, o, amount, spent, is, t0, updated, last, recv, asset] of ts.tokens) {
      if (asset !== aid) continue;
      tokens.set(h, { hash: h, owner: O[o], amount, spent: !!spent, issuer: O[is], ts: t0, updated, history: last ? [last] : [], received: !!recv, snap: true, asset });
      if (last) { lastOf.set(h, last); if (spent) spendOf.set(h, last); }
    }
    for (const [id, ast, ci, q64, opts, closes, closed, t0, lh] of (ts.ballots || [])) {
      let question = '', options = []; try { question = dec(unb64(q64)); options = JSON.parse(opts); } catch (e) { continue; }
      ballots.set(id, { id, asset: ast || null, creator: O[ci], question, options, closes, closed: !!closed, ts: t0, line: lh });
    }
    for (const [bid, coin, c64, vi, amount, t0, vh] of (ts.bvotes || [])) {
      let cand = ''; try { cand = dec(unb64(c64)); } catch (e) { continue; }
      bvotes.set(bid + '|' + coin, { ballot: bid, coin, candidate: cand, voter: O[vi], amount, ts: t0, hash: vh });
    }
  }
  // Lines signed in the same second sort by hash, so a spend can come before its coin's issue (or
  // a B->C transfer before A->B). Such lines are retried after the rest instead of being dropped.
  const snapTo = S.snap ? S.snap.meta.line_id : 0;
  const apply = l => {
    const p = l.p;
    const upto = lg(l) ? ((S.tsnap[lg(l)] || {}).meta || {}).line_id || 0 : snapTo;       // that line's own ledger's checkpoint
    if ((TOKEN_TYPES.has(l.type) || BALLOT_TYPES.has(l.type)) && upto && sid(l) != null && sid(l) <= upto) return 'done';   // already inside the checkpoint
    if (l.type !== 'SIGNED_ISSUE' && lastOf.get(l.type === 'SIGNED_VOTE' ? p[6] : p[5]) === l.hash) return 'done';   // already inside the checkpoint
    if (l.type === 'SIGNED_ISSUE' && p.length === 8) {
      if (!iss.has(l.pub)) return 'done';
      const tok = p[5], owner = p[6], amt = /^\d+$/.test(p[7]) ? parseInt(p[7], 10) : NaN;
      if (!/^[0-9a-f]{64}$/.test(tok) || !(amt > 0) || amt > ((S.boot && S.boot.maxCoinWeight) || 1000000)) return 'done';
      if (!tokens.has(tok)) tokens.set(tok, { hash: tok, owner, amount: amt, spent: false, issuer: l.pub, ts: l.ts, updated: l.ts, history: [l.hash], received: false });
    } else if (l.type === 'SIGNED_TRANSFER' && p.length === 9) {
      const tok = p[5], rcv = p[6], amt = /^\d+$/.test(p[7]) ? parseInt(p[7], 10) : NaN, t = tokens.get(tok);
      if (!t || t.owner !== l.pub) return 'retry';
      if (t.spent) { conflicts.push({ token: tok, kind: 'transfer after spend', a: spendOf.get(tok), b: l.hash }); return 'done'; }
      if (t.amount !== amt) return 'done';
      if (t.asset && assets.get(t.asset) && (assets.get(t.asset).frozen || (assets.get(t.asset).delisted && sid(l) == null))) return 'done';   // frozen / delisted (unconfirmed only): the server refused it too
      t.owner = rcv; t.updated = l.ts; t.history.push(l.hash); t.received = true; spendOf.set(tok, l.hash);
    } else if (l.type === 'SIGNED_VOTE' && p.length === 7) {
      const tok = p[6], t = tokens.get(tok);
      let cand = ''; try { cand = dec(unb64(p[5])); } catch (e) { return 'done'; }
      if (!cand.trim()) return 'done';
      if (!t || t.owner !== l.pub) return 'retry';
      if (t.asset) return 'done';                                    // only EVOTE coins vote
      if (t.spent) { conflicts.push({ token: tok, kind: 'double spend', a: spendOf.get(tok), b: l.hash }); return 'done'; }
      t.spent = true; t.updated = l.ts; t.history.push(l.hash); spendOf.set(tok, l.hash);
      votes.set(tok, { candidate: cand, voter: l.pub, ts: l.ts, amount: t.amount, hash: l.hash });
    } else if (l.type === 'SIGNED_ASSET' && p.length === 11) {        // a user token is created
      const id = p[5], cap = /^\d+$/.test(p[8]) ? parseInt(p[8], 10) : NaN;
      let symbol = '', name = ''; try { symbol = dec(unb64(p[6])); name = dec(unb64(p[7])); } catch (e) { return 'done'; }
      if (!/^[0-9a-f]{64}$/.test(id) || !/^[A-Z0-9]{2,10}$/.test(symbol) || symbol === 'EVOTE' || !(cap >= 1 && cap <= 1e9)) return 'done';
      if (assets.has(id) || [...assets.values()].some(a => a.symbol === symbol)) return 'done';
      const a = { id, creator: l.pub, symbol, name, cap, minted: 0, feeMode: p[9], feeArg: p[10], frozen: false, ts: l.ts, line: l.hash };
      if (p[9] === 'pct' && /^\d+$/.test(p[10])) {                  // the treasury's share: one coin every replica makes the same way
        const fee = Math.floor((cap * parseInt(p[10], 10) + 99) / 100);
        if (fee > 0) {
          const fh = hex(sha256(enc('EVOTE-ASSET-FEE|' + id)));
          tokens.set(fh, { hash: fh, owner: (S.boot && S.boot.serverPub) || '', amount: fee, spent: false, issuer: l.pub, ts: l.ts, updated: l.ts, history: [l.hash], received: false, asset: id });
          a.minted = fee;
        }
      }
      assets.set(id, a);
    } else if (l.type === 'SIGNED_ASSET_ISSUE' && p.length === 9) {   // the creator mints, up to the cap
      const a = assets.get(p[5]);
      if (!a) return 'retry';
      const tok = p[6], owner = p[7], amt = /^\d+$/.test(p[8]) ? parseInt(p[8], 10) : NaN;
      if (a.creator !== l.pub || a.frozen || !/^[0-9a-f]{64}$/.test(tok) || !(amt > 0) || tokens.has(tok) || a.minted + amt > a.cap) return 'done';
      tokens.set(tok, { hash: tok, owner, amount: amt, spent: false, issuer: l.pub, ts: l.ts, updated: l.ts, history: [l.hash], received: false, asset: a.id });
      a.minted += amt;
    } else if (l.type === 'SIGNED_ASSET_FREEZE' && p.length === 7) {
      if (!iss.has(l.pub)) return 'done';
      const a = assets.get(p[5]); if (!a) return 'retry';
      if (p[6] === '1' || p[6] === '0') a.frozen = p[6] === '1';
    } else if (l.type === 'SIGNED_ASSET_DELIST' && p.length === 7) {      // the treasury delists a token (or takes it back in the grace period)
      if (!iss.has(l.pub)) return 'done';
      const a = assets.get(p[5]); if (!a) return 'retry';
      if (p[6] === '1' && !a.delisted) a.delisted = l.ts; else if (p[6] === '0') a.delisted = 0;
    } else if (l.type === 'SIGNED_BALLOT' && p.length === 10) {          // a ballot round (same rules as the server)
      const [id, ast, q64, o64, cl] = p.slice(5, 10);
      if (ballots.has(id) || !/^[0-9a-f]{64}$/.test(id) || !/^\d+$/.test(cl)) return 'done';
      let question = '', options = null; try { question = dec(unb64(q64)); options = JSON.parse(dec(unb64(o64))); } catch (e) { return 'done'; }
      if (!Array.isArray(options) || options.length < 2 || options.length > 12 || new Set(options).size !== options.length) return 'done';
      if (ast === '-') { if (!iss.has(l.pub)) return 'done'; }
      else { const a = assets.get(ast); if (!a) return 'retry'; if (a.creator !== l.pub) return 'done'; }
      ballots.set(id, { id, asset: ast === '-' ? null : ast, creator: l.pub, question, options, closes: parseInt(cl, 10), closed: false, ts: l.ts, line: l.hash });
    } else if (l.type === 'SIGNED_BALLOT_CLOSE' && p.length === 6) {
      const b = ballots.get(p[5]); if (!b) return 'retry';
      if (b.creator === l.pub) b.closed = true;
    } else if (l.type === 'SIGNED_BVOTE' && p.length === 8) {             // a vote that does NOT spend the coin
      const [bid, c64, coin] = p.slice(5, 8), b = ballots.get(bid), t = tokens.get(coin);
      if (!b || !t || t.owner !== l.pub) return 'retry';
      let cand = ''; try { cand = dec(unb64(c64)); } catch (e) { return 'done'; }
      const key = bid + '|' + coin;
      if (bvotes.has(key) || b.closed || (b.closes && l.ts > b.closes) || t.spent || (t.asset || null) !== (b.asset || null) || !b.options.includes(cand)) return 'done';
      if (t.asset && assets.get(t.asset) && assets.get(t.asset).frozen) return 'done';
      bvotes.set(key, { ballot: bid, coin, candidate: cand, voter: l.pub, amount: t.amount, ts: l.ts, hash: l.hash });
    }
    return 'done';
  };
  let pending = arr.filter(l => apply(l) === 'retry');
  for (let pass = 0; pending.length && pass < 50; pass++) {
    const before = pending.length;
    pending = pending.filter(l => apply(l) === 'retry');
    if (pending.length === before) break;
  }
  if (SEP()) for (const [id, a] of assets) {
    const r = S.reg.get(id); if (!r || S.carry.has(id)) continue;
    a.minted = r.minted; a.frozen = !!r.frozen; a.delisted = r.delisted ? (a.delisted || 1) : 0; a.server = true;
  }
  S.st = { tokens, votes, conflicts, assets, ballots, bvotes };
}
const TOKEN_TYPES = new Set(['SIGNED_ASSET', 'SIGNED_ASSET_ISSUE', 'SIGNED_ASSET_FREEZE', 'SIGNED_ASSET_DELIST']);
const BALLOT_TYPES = new Set(['SIGNED_BALLOT', 'SIGNED_BALLOT_CLOSE', 'SIGNED_BVOTE']);
function ballotTally(b) {                                 // option -> weight, voters
  const tally = Object.fromEntries(b.options.map(o => [o, 0])), voters = new Set(); let weight = 0;
  for (const v of S.st.bvotes.values()) if (v.ballot === b.id) { tally[v.candidate] = (tally[v.candidate] || 0) + v.amount; voters.add(v.voter); weight += v.amount; }
  return { tally, voters: voters.size, weight };
}
function ballotOpen(b) { return !b.closed && !(b.closes && Date.now() / 1000 > b.closes); }
function myIssuerAddr() {                // which of my addresses (key id or E2) is on the issuer list
  if (!S.key) return ''; const iss = issuerSet();
  return iss.has(S.key.id) ? S.key.id : (S.key.addr2 && iss.has(S.key.addr2) ? S.key.addr2 : '');
}
function roundCoins(b) { return myCoins('unspent').filter(t => (t.asset || null) === (b.asset || null) && !S.st.bvotes.has(b.id + '|' + t.hash)); }
function renderRounds() {
  const box = $('roundsList'); if (!box) return;
  const list = [...S.st.ballots.values()].sort((a, b) => (ballotOpen(b) - ballotOpen(a)) || b.ts - a.ts);
  const picked = {}; document.querySelectorAll('#roundsList input[type=radio]:checked').forEach(x => picked[x.name] = x.value);
  box.innerHTML = list.length ? list.map(b => {
    const { tally, voters, weight } = ballotTally(b), open = ballotOpen(b), sym = b.asset ? symOf(b.asset) : 'EVOTE', mine = open ? roundCoins(b) : [];
    const max = Math.max(1, ...Object.values(tally));
    return `<div class="card" style="margin-bottom:12px" data-round="${b.id}"><div class="hd"><h3>${esc(b.question)}</h3><span class="sub">${esc(sym)} · ${open ? (b.closes ? 'closes ' + new Date(b.closes * 1000).toLocaleString() : 'open') : 'closed'} · ${voters} voter(s), ${weight} ${esc(sym)}</span></div><div class="bd">
      ${b.options.map(o => `<div class="optrow"><label style="flex:1;display:flex;gap:8px;align-items:center">${mine.length ? `<input type="radio" name="rv_${b.id}" value="${esc(o)}" ${picked['rv_' + b.id] === o ? 'checked' : ''}>` : ''}${esc(o)}</label>
        <span class="mono" style="min-width:60px;text-align:right">${tally[o] || 0}</span><div style="width:30%;height:8px;background:var(--line);border-radius:4px;margin-left:10px"><div style="height:8px;border-radius:4px;background:var(--green);width:${(tally[o] || 0) / max * 100}%"></div></div></div>`).join('')}
      ${open ? (mine.length ? `<div class="tiny faint" style="margin:8px 0">${mine.length} of your ${esc(sym)} coin(s) can vote here (${mine.reduce((a, t) => a + t.amount, 0)} weight). Voting does not spend them.</div><button class="btn primary sm" data-act="round-vote" data-id="${b.id}">Vote with all of them</button>`
        : `<div class="tiny faint" style="margin-top:8px">${S.key ? 'No ' + esc(sym) + ' coins of yours left to vote with in this round.' : 'Unlock your wallet to vote.'}</div>`) : ''}
      ${open && isMine(b.creator) ? ` <button class="btn sm ghost" data-act="round-close" data-id="${b.id}">Close this round</button>` : ''}
    </div></div>`;
  }).join('') : '<div class="tiny faint">No ballot rounds yet.</div>';
  const sel = $('rnAsset');
  if (sel && document.activeElement !== sel) {
    const keep = sel.value, opts = [];
    if (myIssuerAddr()) opts.push(['-', 'EVOTE - you are an issuer']);
    for (const a of S.st.assets.values()) if (isMine(a.creator)) opts.push([a.id, a.symbol + ' - your token']);
    sel.innerHTML = opts.map(([v, t]) => `<option value="${v}">${esc(t)}</option>`).join(''); if (keep && opts.some(o => o[0] === keep)) sel.value = keep;
    $('rnBtn').disabled = !opts.length;
    $('rnWho').textContent = opts.length ? 'signed by your wallet' : 'only issuers (EVOTE) and token creators (their token) can open rounds';
  }
}
async function roundVote(id) {
  const b = S.st.ballots.get(id); if (!b || !S.key) return;
  const opt = (document.querySelector(`#roundsList input[name="rv_${id}"]:checked`) || {}).value;
  if (!opt) return toast('Pick an answer', 'warn', 'Select one of the answers first.');
  const coins = roundCoins(b); if (!coins.length) return;
  const lines = coins.map(t => signAs(t.owner, 'SIGNED_BVOTE', [id, b64(enc(opt)), t.hash]));
  await addLines(lines, { skipVerify: true }); render();
  const r = await pushLines(lines);
  if (r && !(r.rejected || []).length) toast('Vote counted', 'ok', `${opt} - ${coins.length} coin(s). Your coins are not spent.`);
  syncNow(true);
}
async function roundOpen() {
  if (!S.key) return toast('Wallet locked', 'warn', 'Unlock your wallet first.');
  const asset = $('rnAsset').value, q = $('rnQ').value.trim(), opts = $('rnOpts').value.split('\n').map(x => x.trim()).filter(Boolean), h = parseInt($('rnHours').value, 10) || 0;
  if (!asset) return toast('Not allowed', 'warn', 'Only issuers and token creators can open rounds.');
  if (!q || q.length > 200) return toast('Question', 'warn', 'Write a question (up to 200 characters).');
  if (opts.length < 2 || opts.length > 12 || new Set(opts).size !== opts.length || opts.some(o => o.length > 60)) return toast('Answers', 'warn', '2 to 12 different answers, up to 60 characters each.');
  const id = hex(sha256(rand(32))), closes = h > 0 ? Math.floor(Date.now() / 1000) + h * 3600 : 0;
  const signer = asset === '-' ? myIssuerAddr() : (S.st.assets.get(asset) || {}).creator;   // the address that holds the right
  if (!signer || !isMine(signer)) return toast('Not allowed', 'warn', 'That needs an issuer address or the token creator\'s address.');
  const line = signAs(signer, 'SIGNED_BALLOT', [id, asset, b64(enc(q)), b64(enc(JSON.stringify(opts))), String(closes)]);
  await addLines([line], { skipVerify: true }); render();
  const r = await pushLines([line]);
  if (r && !(r.rejected || []).length) { toast('Round opened', 'ok', q); $('rnQ').value = ''; $('rnOpts').value = ''; }
  syncNow(true);
}
async function roundClose(id) {
  if (!confirm('Close this round? Nobody can vote in it after this.')) return;
  const b = S.st.ballots.get(id); if (!b || !isMine(b.creator)) return;
  const line = signAs(b.creator, 'SIGNED_BALLOT_CLOSE', [id]);
  await addLines([line], { skipVerify: true }); render(); await pushLines([line]); syncNow(true);
}
/* Newest signed checkpoint: checks the server signature over the header and the sha256 of the
   state data, and never goes back to an older checkpoint than this browser has already seen. */
async function loadSnapshot(ledger) {
  if (!S.backend || !S.backend.snapshot || !S.boot || (!ledger && !S.boot.checkpoint)) return false;
  const r = await S.backend.snapshot(ledger), c = r.checkpoint;
  if (!c) return false;
  if (ledger && c.ledger !== ledger) throw new Error('the server sent another ledger\'s checkpoint');
  // a token's checkpoint names its ledger in what is signed, so it can't stand in for the EVOTE one (or another token's)
  const msg = (ledger ? ['EVOTE-CHECKPOINT', '2', ledger, c.line_id, c.count, c.head, c.state_hash, c.created] : ['EVOTE-CHECKPOINT', '1', c.line_id, c.count, c.head, c.state_hash, c.created]).join('|');
  const pub = idToPub(S.boot.serverPub);
  let sigOk = false; try { sigOk = !!pub && ED.verify(enc(msg), unb64(c.sig), pub); } catch (e) {}
  if (!sigOk) throw new Error('checkpoint signature is not valid for this server');
  if (hex(sha256(enc(r.data))) !== c.state_hash) throw new Error('checkpoint data does not match its signed hash');
  const d = JSON.parse(r.data);
  if (d.line_id !== c.line_id) throw new Error('checkpoint header and data disagree');
  const sk = ledger ? 'snapCount_' + ledger : 'snapCount';
  if (c.count < LS.get(sk, 0)) throw new Error('server offered an older checkpoint than this browser already saw');
  const snap = { meta: c, owners: d.owners, tokens: d.tokens, votes: d.votes, assets: d.assets || [], ballots: d.ballots || [], bvotes: d.bvotes || [] };
  if (ledger) S.tsnap[ledger] = snap; else S.snap = snap;
  LS.set(sk, c.count);
  return true;
}
/* All ledger lines of the given coins: local ones, plus the server's copy for coins whose early
   history is only inside the checkpoint (needed so vouchers / bundles redeem on any replica). */
async function provenance(hashes) {
  const byCoin = new Map(hashes.map(h => [h, []]));
  const need = hashes.filter(h => { const t = S.st.tokens.get(h); return t && (t.snap || t.history.some(x => !S.byHash.has(x))); });
  if (need.length && S.backend && S.backend.history) {
    for (let i = 0; i < need.length; i += 250) {
      const r = await S.backend.history(need.slice(i, i + 250));
      for (const raw of r.lines || []) { const v = parseLine(raw); if (!v) continue; const tok = v.type === 'SIGNED_VOTE' ? v.p[6] : v.p[5]; if (byCoin.has(tok)) byCoin.get(tok).push(raw); }
    }
  }
  for (const h of hashes) {
    const t = S.st.tokens.get(h); if (!t || byCoin.get(h).length) continue;
    t.history.forEach(x => { const l = S.byHash.get(x); if (l) byCoin.get(h).push(l.line); });
  }
  return byCoin;
}
async function fullLedgerLines() {
  if (!S.backend || S.backend.kind !== 'server') return S.lines.map(l => l.line);
  const out = []; let since = 0;
  for (;;) { const r = await S.backend.pull(since); if (!r.lines || !r.lines.length) break; r.lines.forEach(x => out.push(x.line)); since = r.last; if (r.lines.length < 400) break; }
  for (const id of S.carry) { let s2 = 0; for (;;) { const r = await S.backend.pull(s2, id); if (!r.lines || !r.lines.length) break; r.lines.forEach(x => { if (!out.includes(x.line)) out.push(x.line); }); s2 = r.last; if (r.lines.length < 400) break; } }
  return out;
}
function myCoins(filter) {
  if (!S.key) return [];
  const out = [];
  for (const t of S.st.tokens.values()) {
    const mine = isMine(t.owner), wasMine = t.history.some(h => { const l = S.byHash.get(h); return l && (isMine(l.p[6]) || isMine(l.pub)); });
    if (filter === 'unspent' && (!mine || t.spent)) continue;
    if (filter === 'spent' && !(wasMine && (t.spent || !mine))) continue;
    if (filter === 'incoming' && !(mine && t.received)) continue;
    if (filter === 'all' && !(mine || wasMine)) continue;
    out.push(t);
  }
  return out;
}
function tally() {
  const opts = (S.boot && S.boot.ballot && S.boot.ballot.options) || [];
  const m = new Map(opts.map(o => [o, { weight: 0, count: 0 }]));
  let total = 0;
  for (const v of S.st.votes.values()) {
    if (!m.has(v.candidate)) m.set(v.candidate, { weight: 0, count: 0 });
    const e = m.get(v.candidate); e.weight += v.amount; e.count++; total += v.amount;
  }
  const rows = [...m.entries()].map(([name, e], i) => ({ name, ...e, pct: total ? e.weight / total * 100 : 0, color: OPT_COLORS[i % OPT_COLORS.length] }));
  rows.sort((a, b) => b.weight - a.weight);
  return { rows, total, ballots: S.st.votes.size };
}
async function addLines(rawLines, opts = {}) {
  const fresh = [];
  for (const raw of rawLines) {
    if (typeof raw !== 'string' || raw.length > 8192) continue;
    const v = parseLine(raw);
    if (!v) { continue; }
    if (S.byHash.has(v.hash)) continue;
    S.byHash.set(v.hash, v); S.lines.push(v); fresh.push(v);
  }
  if (!fresh.length) return { added: 0, verified: 0 };
  let ok = 0;
  const skipVerify = opts.skipVerify || !S.prefs.verify;
  for (let i = 0; i < fresh.length; i++) {
    const v = fresh[i];
    if (S.verified.has(v.hash)) { ok++; continue; }
    if (skipVerify) { S.verified.add(v.hash); ok++; continue; }
    if (verifyParsed(v)) { S.verified.add(v.hash); ok++; } else { S.bad.add(v.hash); }
    if (i % 12 === 11) { setProgress((i + 1) / fresh.length); await tick(); }
  }
  setProgress(0);
  replay(); saveLocal(); pushActivity(fresh);
  return { added: fresh.length, verified: ok };
}
function pushActivity(list) {
  for (const v of list.slice(-40)) {
    S.activity.unshift({ type: v.type, pub: v.pub, ts: v.ts, hash: v.hash, token: v.p[5] || '', bad: S.bad.has(v.hash) });
    Viz.pulse(v.type, S.bad.has(v.hash));
  }
  S.activity = S.activity.slice(0, 120);
}

/* ---------------------------------------------------------------- persistence */
const LS = {
  get(k, d) { try { const v = localStorage.getItem('evote.' + k); return v == null ? d : JSON.parse(v); } catch (e) { return d; } },
  set(k, v) { try { localStorage.setItem('evote.' + k, JSON.stringify(v)); } catch (e) {} },
  del(k) { try { localStorage.removeItem('evote.' + k); } catch (e) {} }
};
function saveLocal() {
  LS.set('lines', S.lines.map(l => l.line).slice(-4000));
  LS.set('srvIds', S.lines.slice(-4000).filter(l => S.srvId.has(l.hash)).map(l => [l.hash, S.srvId.get(l.hash)]));
  LS.set('linesTrunc', S.lines.length > 4000);       // cache holds only the newest 4000 lines
  LS.set('verified', [...S.verified].slice(-6000));
  LS.set('lastId', S.lastId);
  LS.set('curs', S.cur);
  LS.set('ledgerOf', S.lines.slice(-4000).filter(l => S.ledgerOf.has(l.hash)).map(l => [l.hash, S.ledgerOf.get(l.hash)]));
}
function savePrefs() { LS.set('prefs', S.prefs); }
function loadPrefs() {
  const p = LS.get('prefs', null);
  if (p) { S.prefs = Object.assign(S.prefs, p); S.prefs.viz = Object.assign({ speed: 1, glow: 1, particles: 1, orbit: 1, trails: .5, scale: 1, grid: true }, p.viz || {}); }
  if (window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches) S.prefs.motion = false;
  S.ui.views = LS.get('views', []);
}

/* ---------------------------------------------------------------- sound */
const Sound = {
  ctx: null,
  ready() { if (!S.prefs.sound) return null; if (!this.ctx) { try { this.ctx = new (window.AudioContext || window.webkitAudioContext)(); } catch (e) { return null; } } if (this.ctx.state === 'suspended') this.ctx.resume(); return this.ctx; },
  tone(f, t0, dur, type, gain) {
    const c = this.ctx; if (!c) return;
    const o = c.createOscillator(), g = c.createGain();
    o.type = type || 'sine'; o.frequency.setValueAtTime(f, c.currentTime + t0);
    g.gain.setValueAtTime(0, c.currentTime + t0);
    g.gain.linearRampToValueAtTime(gain || .06, c.currentTime + t0 + .012);
    g.gain.exponentialRampToValueAtTime(.0001, c.currentTime + t0 + dur);
    o.connect(g); g.connect(c.destination); o.start(c.currentTime + t0); o.stop(c.currentTime + t0 + dur + .02);
  },
  play(name) {
    const c = this.ready(); if (!c) return;
    if (name === 'mint') { [523, 659, 784, 1046].forEach((f, i) => this.tone(f, i * .055, .3, 'triangle', .05)); }
    else if (name === 'vote') { this.tone(660, 0, .16, 'sine', .06); this.tone(990, .07, .26, 'sine', .045); }
    else if (name === 'transfer') { this.tone(420, 0, .14, 'sawtooth', .035); this.tone(720, .06, .2, 'sine', .04); }
    else if (name === 'peer') { this.tone(392, 0, .12, 'sine', .05); this.tone(587, .08, .18, 'sine', .04); }
    else if (name === 'error') { this.tone(180, 0, .22, 'square', .045); this.tone(120, .1, .26, 'square', .04); }
    else if (name === 'tick') { this.tone(1200, 0, .05, 'sine', .018); }
    else if (name === 'unlock') { [392, 523, 659].forEach((f, i) => this.tone(f, i * .06, .26, 'sine', .05)); }
  }
};

/* ---------------------------------------------------------------- visualizer */
const Viz = {
  cv: null, ctx: null, w: 0, h: 0, dpr: 1, raf: 0, t: 0, last: 0, fps: 0, frames: 0, fpsT: 0,
  nodes: [], parts: [], rings: [], pulses: [],
  init() {
    this.cv = $('viz'); if (!this.cv) return;
    this.ctx = this.cv.getContext('2d');
    this.resize();
    new ResizeObserver(() => this.resize()).observe(this.cv.parentElement);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) this.start(); });
    this.start();
  },
  resize() {
    const r = this.cv.parentElement.getBoundingClientRect();
    this.dpr = Math.min(2, window.devicePixelRatio || 1);
    this.w = Math.max(240, r.width); this.h = Math.max(200, r.height);
    this.cv.width = Math.floor(this.w * this.dpr); this.cv.height = Math.floor(this.h * this.dpr);
    this.ctx.setTransform(this.dpr, 0, 0, this.dpr, 0, 0);
    this.build();
  },
  build() {
    const pubs = [...new Set([...S.st.tokens.values()].map(t => t.owner))].slice(0, 14);
    const peers = [...S.mesh.peers.keys()];
    const list = [{ id: 'you', label: S.label || 'you', kind: 'you' }];
    if (S.boot && S.boot.serverPub) list.push({ id: S.boot.serverPub, label: 'bulletin board', kind: 'server' });
    peers.forEach(p => list.push({ id: p, label: 'peer ' + p.slice(0, 4), kind: 'peer' }));
    pubs.filter(p => !S.key || p !== S.key.id).slice(0, 10).forEach(p => list.push({ id: p, label: nameOf(p), kind: 'holder' }));
    const n = list.length;
    this.nodes = list.map((d, i) => {
      const a = (i / Math.max(1, n - 1)) * Math.PI * 2;
      const held = [...S.st.tokens.values()].filter(t => t.owner === d.id && !t.spent).length;
      return { ...d, a, r: d.kind === 'you' ? 0 : (d.kind === 'server' ? .52 : .82 + (i % 3) * .07), held,
               spin: .12 + (i % 5) * .035, ph: Math.random() * 6.28 };
    });
    this.rings = S.lines.slice(-26).map((l, i) => ({ a: (i / 26) * 6.283, type: l.type }));
  },
  pulse(type, bad) {
    const count = Math.round((bad ? 3 : 5) * S.prefs.viz.particles);
    const color = bad ? cssVar('--red') : type === 'SIGNED_ISSUE' ? cssVar('--amber') : type === 'SIGNED_VOTE' ? cssVar('--green') : cssVar('--cyan');
    for (let i = 0; i < count; i++) {
      const target = 1 + Math.floor(Math.random() * Math.max(1, this.nodes.length - 1));
      this.parts.push({ t: -Math.random() * .4, target, color, speed: .5 + Math.random() * .6, dir: Math.random() < .5 ? 1 : -1 });
    }
    this.pulses.push({ t: 0, color });
    if (this.parts.length > 420) this.parts.splice(0, this.parts.length - 420);
  },
  start() { if (!this.raf) { this.last = performance.now(); this.raf = requestAnimationFrame(ts => this.loop(ts)); } },
  loop(ts) {
    this.raf = requestAnimationFrame(t => this.loop(t));
    const dt = Math.min(.05, (ts - this.last) / 1000); this.last = ts;
    if (document.hidden) return;
    this.frames++; if (ts - this.fpsT > 500) { this.fps = Math.round(this.frames * 100 / (ts - this.fpsT)); this.frames = 0; this.fpsT = ts; const f = $('hudFps'); if (f) f.textContent = this.fps; }
    if (S.prefs.motion) this.t += dt * S.prefs.viz.speed;
    this.draw(dt);
  },
  draw(dt) {
    const c = this.ctx; if (!c) return;
    const W = this.w, H = this.h, cx = W / 2, cy = H / 2, R = Math.min(W, H) * .39 * S.prefs.viz.orbit;
    const V = S.prefs.viz;
    c.clearRect(0, 0, W, H);
    const g = c.createRadialGradient(cx, cy, 4, cx, cy, Math.max(W, H) * .7);
    g.addColorStop(0, 'rgba(255,255,255,.045)'); g.addColorStop(1, 'rgba(0,0,0,0)');
    c.fillStyle = g; c.fillRect(0, 0, W, H);
    if (V.grid) {
      c.save(); c.globalAlpha = .16; c.strokeStyle = cssVar('--line2'); c.lineWidth = 1;
      for (let i = 1; i <= 4; i++) { c.beginPath(); c.arc(cx, cy, R * i / 4, 0, 6.2832); c.stroke(); }
      for (let i = 0; i < 12; i++) { const a = i / 12 * 6.2832 + this.t * .04; c.beginPath(); c.moveTo(cx, cy); c.lineTo(cx + Math.cos(a) * R * 1.15, cy + Math.sin(a) * R * 1.15); c.stroke(); }
      c.restore();
    }
    const pos = this.nodes.map((n, i) => {
      if (n.kind === 'you') return { x: cx, y: cy, n };
      const a = n.a + this.t * n.spin * (n.kind === 'server' ? .3 : 1);
      const rr = R * n.r + Math.sin(this.t * .8 + n.ph) * 5;
      return { x: cx + Math.cos(a) * rr, y: cy + Math.sin(a) * rr * .78, n };
    });
    c.save();
    pos.forEach((p, i) => {
      if (i === 0) return;
      c.globalAlpha = .30; c.lineWidth = 1;
      const grd = c.createLinearGradient(cx, cy, p.x, p.y);
      grd.addColorStop(0, cssVar('--indigo')); grd.addColorStop(1, p.n.kind === 'server' ? cssVar('--magenta') : cssVar('--cyan'));
      c.strokeStyle = grd; c.beginPath(); c.moveTo(cx, cy); c.lineTo(p.x, p.y); c.stroke();
    });
    c.restore();
    if (S.prefs.motion) {
      for (const p of this.parts) p.t += dt * p.speed * (.4 + V.speed * .6);
      this.parts = this.parts.filter(p => p.t < 1.25);
    }
    c.save();
    for (const p of this.parts) {
      if (p.t < 0) continue;
      const tgt = pos[Math.min(p.target, pos.length - 1)] || pos[0];
      const k = clamp(p.t, 0, 1), from = p.dir > 0 ? { x: cx, y: cy } : tgt, to = p.dir > 0 ? tgt : { x: cx, y: cy };
      const x = from.x + (to.x - from.x) * k, y = from.y + (to.y - from.y) * k;
      const trail = V.trails;
      if (trail > .02) {
        const k0 = clamp(k - trail * .22, 0, 1);
        const x0 = from.x + (to.x - from.x) * k0, y0 = from.y + (to.y - from.y) * k0;
        c.globalAlpha = .35; c.strokeStyle = p.color; c.lineWidth = 1.6;
        c.beginPath(); c.moveTo(x0, y0); c.lineTo(x, y); c.stroke();
      }
      c.globalAlpha = 1; c.fillStyle = p.color;
      c.shadowBlur = 12 * V.glow; c.shadowColor = p.color;
      c.beginPath(); c.arc(x, y, 2.4, 0, 6.2832); c.fill();
    }
    c.restore();
    for (const pu of this.pulses) pu.t += dt * 1.4;
    this.pulses = this.pulses.filter(p => p.t < 1);
    for (const pu of this.pulses) {
      c.save(); c.globalAlpha = (1 - pu.t) * .5; c.strokeStyle = pu.color; c.lineWidth = 2;
      c.beginPath(); c.arc(cx, cy, 16 + pu.t * R * .9, 0, 6.2832); c.stroke(); c.restore();
    }
    pos.forEach((p, i) => {
      const isYou = i === 0, isSrv = p.n.kind === 'server';
      const base = isYou ? 13 : isSrv ? 10 : 6 + Math.min(7, p.n.held * .7);
      const r = base * V.scale * (1 + (S.prefs.motion ? Math.sin(this.t * 2 + i) * .04 : 0));
      const col = isYou ? cssVar('--cyan') : isSrv ? cssVar('--magenta') : p.n.kind === 'peer' ? cssVar('--green') : cssVar('--indigo');
      c.save(); c.shadowBlur = (isYou ? 26 : 14) * V.glow; c.shadowColor = col;
      c.fillStyle = col; c.globalAlpha = isYou ? 1 : .9;
      c.beginPath();
      if (isYou || isSrv) { for (let k = 0; k < 6; k++) { const a = k / 6 * 6.2832 - Math.PI / 2 + this.t * .2; const x = p.x + Math.cos(a) * r, y = p.y + Math.sin(a) * r; k ? c.lineTo(x, y) : c.moveTo(x, y); } c.closePath(); }
      else c.arc(p.x, p.y, r, 0, 6.2832);
      c.fill(); c.restore();
      if (isYou || isSrv || p.n.held > 0) {
        c.save(); c.globalAlpha = .85; c.fillStyle = cssVar('--muted'); c.font = '10px ui-monospace,monospace'; c.textAlign = 'center';
        c.fillText(isYou ? (S.label || 'you') : isSrv ? 'board' : p.n.label.slice(0, 14), p.x, p.y + r + 13);
        if (!isYou && p.n.held) { c.fillStyle = col; c.fillText(p.n.held + '◈', p.x, p.y - r - 6); }
        c.restore();
      }
    });
    const rn = this.rings.length;
    this.rings.forEach((rg, i) => {
      const a = rg.a + this.t * .25, rr = R * 1.16;
      const col = rg.type === 'SIGNED_ISSUE' ? cssVar('--amber') : rg.type === 'SIGNED_VOTE' ? cssVar('--green') : cssVar('--cyan');
      c.save(); c.globalAlpha = .55; c.fillStyle = col; c.shadowBlur = 8 * V.glow; c.shadowColor = col;
      c.beginPath(); c.arc(cx + Math.cos(a) * rr, cy + Math.sin(a) * rr * .78, 2, 0, 6.2832); c.fill(); c.restore();
    });
    const hn = $('hudNodes'), hp = $('hudParticles');
    if (hn) hn.textContent = this.nodes.length;
    if (hp) hp.textContent = this.parts.length;
  },
  exportPNG() {
    try {
      const a = document.createElement('a');
      a.download = 'evote-constellation.png'; a.href = this.cv.toDataURL('image/png'); a.click();
      toast('Snapshot exported', 'ok', 'PNG saved at current settings.');
    } catch (e) { toast('Export failed', 'bad', String(e.message || e)); }
  }
};

/* ---------------------------------------------------------------- backends */
function ServerBackend() {
  async function call(action, body, adminToken) {
    const h = { 'Content-Type': 'application/json' };
    if (adminToken) h['X-Admin-Token'] = adminToken;
    const r = await fetch('?action=' + action, { method: 'POST', headers: h, body: JSON.stringify(body || {}) });
    const j = await r.json().catch(() => ({ ok: false, err: 'bad server response' }));
    if (!r.ok && j.ok !== true) throw new Error(j.err || ('HTTP ' + r.status));
    return j;
  }
  return {
    kind: 'server',
    boot: () => call('boot'),
    install: b => call('install', b),
    pull: (since, ledger) => call('pull', ledger ? { since, ledger } : { since }),
    snapshot: ledger => call('snapshot', ledger ? { ledger } : {}),
    assets: id => call('assets', id ? { id } : {}),
    balance: pub => call('balance', { pub }),
    history: tokens => call('history', { tokens }),
    push: lines => call('push', { lines }),
    claim: pub => call('claim', { pub }),
    selftest: b => call('selftest', b),
    follow: now => call('follow', now ? { now: 1 } : {}),
    promote: b => call('promote', b),
    admin: (op, b, tok) => call('admin', Object.assign({ op }, b || {}), tok),
    sig: b => call('sig', b)
  };
}
function LocalBackend() {
  const store = {
    installed: LS.get('local.installed', false),
    lines: LS.get('local.lines', []),
    labels: LS.get('local.labels', {}),
    ballot: LS.get('local.ballot', { question: 'Community Treasury — Season 4 allocation', options: ['Developer grants', 'Infrastructure & relays', 'Education & docs', 'Reserve / rainy day'], closed: false }),
    issuers: LS.get('local.issuers', []),
    faucet: LS.get('local.faucet', true),
    claims: LS.get('local.claims', []),
    key: null, token: 'local-demo'
  };
  const persist = () => { LS.set('local.installed', store.installed); LS.set('local.lines', store.lines.slice(-4000)); LS.set('local.labels', store.labels); LS.set('local.ballot', store.ballot); LS.set('local.issuers', store.issuers); LS.set('local.faucet', store.faucet); LS.set('local.claims', store.claims); };
  const seedKey = LS.get('local.seed', null);
  if (seedKey) store.key = ED.keyFromSeed(unhex(seedKey));
  const accepted = lines => { const set = new Set(store.lines); const add = []; for (const l of lines) if (!set.has(l)) { set.add(l); store.lines.push(l); add.push(l); } persist(); return add; };
  const validIssuer = pub => store.issuers.some(i => i.pub === pub);
  function filterValid(lines) {
    const out = [];
    for (const l of lines) { const v = parseLine(l); if (!v || !verifyParsed(v)) continue;
      if (v.type === 'SIGNED_ISSUE' && !validIssuer(v.pub)) continue; out.push(l); }
    return out;
  }
  return {
    kind: 'local', store,
    async boot() {
      return { ok: true, mode: 'local', installed: store.installed, serverPub: store.key ? store.key.id : '',
        issuers: store.issuers, labels: store.labels, ballot: store.ballot, faucet: store.faucet,
        counts: { lines: store.lines.length, tokens: 0, votes: 0, spent: 0, conflicts: 0 }, installGuard: false, ts: nowSec() };
    },
    async install(b) {
      if (store.installed) throw new Error('already installed');
      if (String(b.token || '').length < 8) throw new Error('admin token must be at least 8 characters');
      store.token = b.token;
      const key = ED.keyFromSeed(rand(32));
      store.key = key; LS.set('local.seed', hex(key.seed));
      store.issuers = [{ pub: key.id, label: 'local treasury' }];
      store.labels[key.id] = 'local treasury';
      if (b.question) store.ballot.question = b.question;
      if (b.options && b.options.length) store.ballot.options = b.options;
      store.installed = true; persist();
      let seeded = 0;
      if (b.seed) seeded = await this.admin('seed', { voters: 6, coins: 5 }, b.token).then(r => r.seeded);
      return { ok: true, serverPub: key.id, seeded };
    },
    async pull(since, ledger) { if (ledger) return { ok: true, lines: [], last: since, total: 0 }; const slice = store.lines.slice(since); return { ok: true, lines: slice.map((l, i) => ({ id: since + i + 1, line: l })), last: store.lines.length, total: store.lines.length }; },
    async push(lines) { const add = accepted(filterValid(lines)); return { ok: true, accepted: add.map(l => hex(sha256(enc(l)))), rejected: [], last: store.lines.length }; },
    async claim(pub) {
      if (!store.faucet) throw new Error('faucet disabled by admin');
      if (store.claims.includes(pub)) throw new Error('this address already claimed its allowance');
      store.claims.push(pub);
      const lines = []; for (let i = 0; i < 3; i++) lines.push(makeLine(store.key, 'SIGNED_ISSUE', [hex(sha256(rand(32))), pub, '1']));
      accepted(lines); persist(); return { ok: true, lines };
    },
    async selftest(b) {
      const msg = b.msg + ':server';
      return { ok: true, valid: ED.verify(enc(b.msg), unb64(b.sig), idToPub(b.pub)), serverPub: store.key.id, serverMsg: msg, serverSig: b64(ED.sign(enc(msg), store.key)) };
    },
    async admin(op, b, tok) {
      if (tok !== store.token) throw new Error('admin token rejected');
      if (op === 'state') return { ok: true, counts: { lines: store.lines.length, tokens: S.st.tokens.size, votes: S.st.votes.size, spent: [...S.st.tokens.values()].filter(t => t.spent).length, conflicts: S.st.conflicts.length },
        tokens: [...S.st.tokens.values()].map(t => ({ token_hash: t.hash, owner_pub: t.owner, amount: t.amount, spent: t.spent ? 1 : 0, issuer: t.issuer, ts: t.ts })),
        conflicts: S.st.conflicts.map(c => ({ token_hash: c.token, kind: c.kind, a_line: (S.byHash.get(c.a) || {}).line || '', b_line: (S.byHash.get(c.b) || {}).line || '' })),
        issuers: store.issuers, ballot: store.ballot, faucet: store.faucet, labels: store.labels, claims: store.claims.length };
      if (op === 'issue') {
        if (!isAddr(b.to)) throw new Error('invalid recipient address');
        const lines = []; for (let i = 0; i < clamp(b.count | 0 || 1, 1, 50); i++) lines.push(makeLine(store.key, 'SIGNED_ISSUE', [hex(sha256(rand(32))), b.to, String(clamp(b.amount | 0 || 1, 1, 1000000))]));
        accepted(lines); if (b.label) { store.labels[b.to] = b.label; } persist();
        return { ok: true, lines };
      }
      if (op === 'ballot') { store.ballot = { question: b.question || store.ballot.question, options: (b.options || []).filter(Boolean).slice(0, 12), closed: !!b.closed }; persist(); return { ok: true, ballot: store.ballot }; }
      if (op === 'issuer_add') { if (!idToPub(b.pub)) throw new Error('invalid key'); if (!validIssuer(b.pub)) store.issuers.push({ pub: b.pub, label: b.label || '' }); if (b.label) store.labels[b.pub] = b.label; persist(); return { ok: true }; }
      if (op === 'issuer_del') { if (b.pub === store.key.id) throw new Error('cannot remove the treasury issuer'); store.issuers = store.issuers.filter(i => i.pub !== b.pub); persist(); return { ok: true }; }
      if (op === 'label') { store.labels[b.pub] = b.label; persist(); return { ok: true, labels: store.labels }; }
      if (op === 'faucet') { store.faucet = !!b.enabled; persist(); return { ok: true, faucet: store.faucet }; }
      if (op === 'seed') {
        const names = ['ada.lovelace', 'grace.hopper', 'alan.turing', 'margaret.hamilton', 'katherine.j', 'satoshi.n', 'radia.perlman', 'barbara.liskov'];
        const opts = store.ballot.options, people = [], issues = [];
        const nv = clamp(b.voters | 0 || 4, 2, 8), nc = clamp(b.coins | 0 || 4, 1, 8);
        for (let i = 0; i < nv; i++) {
          const k = ED.keyFromSeed(rand(32)); store.labels[k.id] = names[i % names.length];
          const toks = [];
          for (let c = 0; c < nc; c++) { const t = hex(sha256(rand(32))); toks.push(t); issues.push(makeLine(store.key, 'SIGNED_ISSUE', [t, k.id, '1'])); }
          people.push({ k, toks });
        }
        accepted(issues);
        const acts = [];
        people.forEach((p, i) => p.toks.forEach(t => {
          const roll = Math.random();
          if (roll < .62) acts.push(makeLine(p.k, 'SIGNED_VOTE', [b64(enc(opts[Math.floor(Math.random() * opts.length)])), t]));
          else if (roll < .74) acts.push(makeLine(p.k, 'SIGNED_TRANSFER', [t, people[(i + 1) % people.length].k.id, '1', String(nowSec() + 86400)]));
        }));
        accepted(acts); persist();
        return { ok: true, seeded: issues.length + acts.length };
      }
      if (op === 'export') return { ok: true, lines: store.lines.slice() };
      throw new Error('unknown admin op');
    },
    async sig() { throw new Error('WebRTC signalling needs the PHP server'); }
  };
}

/* ---------------------------------------------------------------- toasts / modal / drawer */
function toast(title, kind, msg, actionLabel, actionFn) {
  const colors = { ok: '--green', bad: '--red', warn: '--amber', info: '--cyan' };
  const t = el('div', 'toast');
  t.innerHTML = `<div class="bar" style="background:var(${colors[kind] || '--cyan'})"></div>
    <div style="min-width:0"><b>${esc(title)}</b><p>${esc(msg || '')}</p></div>`;
  if (actionLabel) { const b = el('button', 'btn sm', esc(actionLabel)); b.onclick = () => { actionFn && actionFn(); dismiss(); }; t.appendChild(b); }
  const close = el('button', 'iconbtn', '✕'); close.style.width = '26px'; close.style.height = '26px'; close.onclick = dismiss; t.appendChild(close);
  $('toasts').appendChild(t);
  const timer = setTimeout(dismiss, actionLabel ? 9000 : 4600);
  function dismiss() { clearTimeout(timer); t.classList.add('out'); setTimeout(() => t.remove(), 240); }
  if (kind === 'bad') Sound.play('error');
  return dismiss;
}
function openModal(headHTML, bodyHTML, onMount) {
  $('modalHead').innerHTML = headHTML; $('modalBody').innerHTML = bodyHTML;
  $('modal').classList.add('on'); $('scrim').classList.add('on');
  if (onMount) onMount();
  const f = $('modalBody').querySelector('input,select,button'); if (f) setTimeout(() => f.focus(), 60);
}
function openDrawer(title, html) {
  $('drawerTitle').textContent = title; $('drawerBody').innerHTML = html;
  $('drawer').classList.add('on'); $('scrim').classList.add('on');
}
function closeAll() { $('modal').classList.remove('on'); $('drawer').classList.remove('on'); $('scrim').classList.remove('on'); }
function setProgress(f) { const b = $('syncBar'); if (b) b.style.width = (clamp(f, 0, 1) * 100).toFixed(0) + '%'; }
function download(name, text, mime) {
  const blob = new Blob([text], { type: mime || 'application/json' });
  const a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = name;
  document.body.appendChild(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(a.href), 4000);
}
function pickFile(mode) { S.fileMode = mode; $('filePick').value = ''; $('filePick').click(); }

/* ---------------------------------------------------------------- render */
let renderQueued = false;
function render() { if (renderQueued) return; renderQueued = true; requestAnimationFrame(() => { renderQueued = false; doRender(); renderRounds(); }); }
function doRender() {
  const me = S.key ? mainAddr() : null;
  const coins = myCoins('unspent').filter(c => !c.asset), t = tally();
  const supply = [...S.st.tokens.values()].filter(x => !x.asset).reduce((a, x) => a + x.amount, 0);
  $('pillHeight').textContent = height();
  $('pillPeerCount').textContent = S.mesh.authed.size;
  $('navCoins').textContent = coins.length; $('navVotes').textContent = S.st.votes.size; $('navRounds').textContent = [...S.st.ballots.values()].filter(ballotOpen).length;
  $('navLines').textContent = height(); $('navPeers').textContent = S.mesh.authed.size;
  $('ncLines').textContent = height(); $('ncVerified').textContent = S.verified.size;
  $('ncConflicts').textContent = S.st.conflicts.length;
  $('ncSync').textContent = S.lastSync ? ago(S.lastSync) : '—';
  $('stCoins').textContent = coins.length;
  $('stCoinsSub').textContent = me ? `${coins.reduce((a, c) => a + c.amount, 0)} weight · ${nameOf(me)}` : 'create a wallet to hold coins';
  $('stSupply').textContent = supply; $('stSupplySub').textContent = `${[...S.st.tokens.values()].filter(x => !x.asset).length} coins · ${issuerSet().size} issuer(s) · ${S.st.assets.size} user token(s)`;
  $('navTokens').textContent = S.st.assets.size;
  $('stVotes').textContent = t.ballots; $('stVotesSub').textContent = `${t.total} weight counted`;
  $('stLines').textContent = height(); $('stLinesSub').textContent = `${S.bad.size} rejected · ${S.st.conflicts.length} conflicts`;
  $('wName').textContent = S.key ? (S.label || 'My wallet') : 'No wallet';
  $('wAddr').textContent = S.key ? short(mainAddr(), 8) : 'create or import';
  $('wAvatar').textContent = S.key ? (S.label || 'ME').slice(0, 2).toUpperCase() : '?';
  $('navAdmin').textContent = S.ui.admin ? 'open' : 'locked';
  $('btnClaim').style.display = (S.key && S.boot && S.boot.faucet) ? '' : 'none';
  renderTally($('tallyMini'), t, true);
  renderTally($('tallyFull'), t, false);
  $('tallySub').textContent = `${t.ballots} ballots · ${t.total} weight`;
  $('tallySubMini').textContent = `${t.ballots} ballots`;
  $('ballotTitle').textContent = (S.boot && S.boot.ballot.question) || 'Ballot';
  renderFeed(); renderCoins(); renderTokens(); renderVoteComposer(); renderMyVotes(); renderLedger(); renderPeers(); renderAdmin(); renderVault(); renderBanner();
  Viz.build();
}
/* ---------------------------------------------------------------- user tokens */
function symOf(id) { const a = S.st.assets.get(id) || S.reg.get(id); return a ? a.symbol : short(id, 4); }
function tokName(id) { const a = S.st.assets.get(id) || S.reg.get(id); return a ? a.name : 'unknown token'; }
function delistNote(id) {                                // shown wherever a delisted token appears
  const r = S.reg.get(id), a = S.st.assets.get(id);
  if (r && r.removed) return 'delisted - its ledger was removed';
  const at = r && r.removes_at ? r.removes_at : (a && a.delisted ? a.delisted + (((S.boot || {}).ledgers || {}).delistDays || 7) * 86400 : 0);
  return (r && r.delisted) || (a && a.delisted) ? 'delisted - removed on ' + new Date(at * 1000).toLocaleDateString() : '';
}
function tokenFees() { return (S.boot && S.boot.tokenFees) || { pct: 6, flat: 10, modes: ['pct', 'flat'], maxCap: 1e9 }; }
function myTokenBalances() {
  const by = new Map();
  for (const t of myCoins('unspent')) { if (!t.asset) continue; const e = by.get(t.asset) || { id: t.asset, amount: 0, coins: [] }; e.amount += t.amount; e.coins.push(t); by.set(t.asset, e); }
  return [...by.values()].sort((a, b) => symOf(a.id).localeCompare(symOf(b.id)));
}
/* whole coins that add up to exactly `target` (coins can't be split); else the nearest sums below / above */
function pickExact(coins, target) {
  const cs = coins.slice().sort((a, b) => b.amount - a.amount);
  let best = null, below = 0, above = Infinity, steps = 0;
  const dfs = (i, sum, used) => {
    if (best || ++steps > 200000) return;
    if (sum === target) { best = used.slice(); return; }
    if (sum > target) { above = Math.min(above, sum); return; }
    below = Math.max(below, sum);
    for (let k = i; k < cs.length; k++) { used.push(cs[k]); dfs(k + 1, sum + cs[k].amount, used); used.pop(); if (best) return; }
  };
  dfs(0, 0, []);
  return { exact: best, below, above: above === Infinity ? 0 : above };
}
function renderTokens() {
  if (!$('tkMine')) return;
  const fees = tokenFees(), mine = myTokenBalances();
  $('tkMineSub').textContent = S.key ? mine.length + ' token(s)' : 'no wallet';
  $('tkMine').innerHTML = mine.map(e => `<tr><td><b>${esc(symOf(e.id))}</b><div class="sub">${esc(tokName(e.id))}</div></td>
    <td class="mono">${e.amount}</td><td>${e.coins.length}</td>
    <td><div class="row" style="gap:5px;justify-content:flex-end"><button class="btn sm" data-act="tk-send" data-id="${esc(e.id)}">Send</button>
      <button class="btn sm ghost" data-act="tk-view" data-id="${esc(e.id)}">Details</button></div></td></tr>`).join('');
  $('tkMineEmpty').innerHTML = mine.length ? '' : `<div class="empty"><b>${S.key ? 'No token coins yet' : 'No wallet yet'}</b>${S.key ? 'Create a token, or ask a token creator to send you some.' : 'Create or import a wallet in the Vault first.'}</div>`;
  const modes = fees.modes || [];
  if (!$('tkModes').dataset.sig || $('tkModes').dataset.sig !== JSON.stringify(fees)) {
    $('tkModes').dataset.sig = JSON.stringify(fees);
    $('tkModes').innerHTML = modes.map((m, i) => `<label class="switch" style="margin-right:14px"><input type="radio" name="tkMode" value="${m}" ${i === 0 ? 'checked' : ''} data-act="tk-mode"><span class="tr"></span>${m === 'pct' ? fees.pct + '% of the supply' : fees.flat + ' EVOTE'}</label>`).join('') || '<span class="tiny faint">Token creation is switched off by the admin.</span>';
  }
  $('tkFeeSub').textContent = modes.length ? 'fee: ' + modes.map(m => m === 'pct' ? fees.pct + '% of supply' : fees.flat + ' EVOTE').join(' or ') : 'switched off';
  tkFeeNote();
  const own = [...S.st.assets.values()].filter(a => S.key && isMine(a.creator));
  const mb = $('tkMintBox'), sig = JSON.stringify(own.map(a => [a.id, a.minted, a.frozen]));
  if (mb.dataset.sig !== sig) {
    mb.dataset.sig = sig;
    mb.innerHTML = own.length ? `<div class="field"><label class="f">Token</label><select id="tkMintId">${own.map(a => `<option value="${esc(a.id)}">${esc(a.symbol)} · ${a.cap - a.minted} of ${a.cap} left${a.frozen ? ' · FROZEN' : ''}</option>`).join('')}</select></div>
      <div class="field"><label class="f">To address</label><input id="tkMintTo" value="${esc(S.key ? mainAddr() : '')}"></div>
      <div class="row"><div style="flex:2"><label class="f">Amount</label><input id="tkMintAmt" type="number" min="1" value="1000"></div>
        <div style="flex:1"><label class="f">Split into coins</label><input id="tkMintN" type="number" min="1" max="200" value="1"></div></div>
      <div class="tiny faint" style="margin:8px 0">Coins move whole: mint several smaller coins if you want to send different amounts later.</div>
      <button class="btn mag" style="width:100%" data-act="tk-mint">Mint</button>` : `<div class="empty"><b>No tokens of yours yet</b>Create one on the right; you can then mint it here up to its cap.</div>`;
  }
  // every token from the server's registry (its numbers are live); each token has its own ledger, kept here only if carried
  const all = (SEP() && S.reg.size ? [...S.reg.values()] : [...S.st.assets.values()]).slice().sort((a, b) => b.ts - a.ts);
  $('tkAllSub').textContent = SEP() ? `${all.length} token(s), each with its own ledger · this browser carries ${S.carry.size}` : all.length + ' on this ledger';
  $('tkAll').innerHTML = all.map(a => { const dn = delistNote(a.id), on = S.carry.has(a.id), auto = S.held.has(a.id) || (S.key && isMine(a.creator));
    return `<tr><td><b>${esc(a.symbol)}</b>${a.frozen ? ' <span class="badge conflict">frozen</span>' : ''}${dn ? ` <span class="badge conflict">${esc(dn)}</span>` : ''}<div class="sub">${esc(a.name)}</div></td>
    <td class="mono">${a.minted} / ${a.cap}</td><td>${esc(nameOf(a.creator))}<div class="sub mono">${esc(short(a.creator, 6))}</div></td>
    <td><div class="row" style="gap:5px;justify-content:flex-end">${SEP() && !(a.removed) ? `<label class="switch tiny" title="${auto ? 'carried because you hold or created it' : 'keep a checked copy of this token\'s ledger in this browser'}"><input type="checkbox" data-act="tk-carry" data-id="${esc(a.id)}" ${on ? 'checked' : ''} ${auto ? 'disabled' : ''}><span class="tr"></span>carry</label>` : ''}
      <button class="btn sm ghost" data-act="tk-view" data-id="${esc(a.id)}">Details</button></div></td></tr>`; }).join('') || '<tr><td colspan="4" class="tiny faint">No tokens yet.</td></tr>';
}
function tkMode() { const r = document.querySelector('input[name=tkMode]:checked'); return r ? r.value : ''; }
function tkFeeNote() {
  const fees = tokenFees(), cap = parseInt($('tkCap').value, 10) || 0, m = tkMode();
  $('tkFeeNote').textContent = m === 'pct' ? `${Math.floor((cap * fees.pct + 99) / 100)} of the ${cap} units go to the treasury when the token is created; you can mint the other ${cap - Math.floor((cap * fees.pct + 99) / 100)}.`
    : m === 'flat' ? `Your wallet first sends ${fees.flat} EVOTE to the treasury (whole coins), then creates the token. You can mint the full ${cap}.` : '';
}
async function createToken() {
  if (!S.key) return toast('No wallet', 'warn', 'Create or unlock a wallet in the Vault first.');
  const fees = tokenFees(), sym = $('tkSym').value.trim().toUpperCase(), name = $('tkName').value.trim(), cap = parseInt($('tkCap').value, 10), mode = tkMode();
  if (!/^[A-Z0-9]{2,10}$/.test(sym) || sym === 'EVOTE') return toast('Symbol', 'bad', '2-10 capital letters or digits (not EVOTE).');
  if (!name || name.length > 48 || /[|\x00-\x1f]/.test(name)) return toast('Name', 'bad', '1-48 characters, no "|".');
  if (!(cap >= 1 && cap <= (fees.maxCap || 1e9))) return toast('Supply cap', 'bad', '1 to ' + (fees.maxCap || 1e9) + ' units.');
  if ([...S.st.assets.values()].some(a => a.symbol === sym)) return toast('Symbol taken', 'bad', sym + ' already exists on this ledger.');
  if (!mode) return toast('Switched off', 'bad', 'The admin has switched token creation off.');
  const me = mainAddr(), id = hex(sha256(rand(32))), lines = [];
  let arg = String(fees.pct);
  if (mode === 'flat') {
    const evote = myCoins('unspent').filter(t => !t.asset);
    let pick = pickExact(evote, fees.flat).exact;
    if (!pick) {                                                    // no exact set: the smallest set above the fee (the extra goes to the treasury)
      const cs = evote.slice().sort((a, b) => a.amount - b.amount); pick = []; let sum = 0;
      for (const c of cs) { if (sum >= fees.flat) break; pick.push(c); sum += c.amount; }
      if (sum < fees.flat) return toast('Not enough EVOTE', 'bad', `Creating a token costs ${fees.flat} EVOTE; you hold ${sum}.`);
      if (!confirm(`Your coins can't make exactly ${fees.flat} EVOTE. Pay ${sum} EVOTE instead (the extra ${sum - fees.flat} goes to the treasury)?`)) return;
    }
    const treasury = S.boot.serverPub;
    for (const c of pick) lines.push(signAs(c.owner, 'SIGNED_TRANSFER', [c.hash, treasury, String(c.amount), String(nowSec() + 3600)]));
    arg = lines.map(l => hex(sha256(enc(l)))).join(',');
  }
  lines.push(signAs(me, 'SIGNED_ASSET', [id, b64(enc(sym)), b64(enc(name)), String(cap), mode, arg]));
  const r = await pushLines(lines);
  const acc = new Set((r && r.accepted) || []);
  if (!acc.has(hex(sha256(enc(lines[lines.length - 1]))))) return toast('Token not created', 'bad', (r && r.rejected && r.rejected[0] && r.rejected[0].err) || 'network error');
  await addLines(lines, { skipVerify: true }); render(); Sound.play('transfer');
  toast('Token created', 'ok', `${sym} · cap ${cap}. Mint it from the Mint card.`);
  $('tkSym').value = ''; $('tkName').value = '';
}
async function mintToken() {
  const id = $('tkMintId').value, a = S.st.assets.get(id), to = $('tkMintTo').value.trim();
  const amt = parseInt($('tkMintAmt').value, 10), n = Math.max(1, Math.min(200, parseInt($('tkMintN').value, 10) || 1));
  if (!a || !isMine(a.creator)) return toast('Not yours', 'bad', 'Only the creator can mint a token.');
  if (!isAddr(to)) return toast('Bad address', 'bad', 'Recipient must be a key id or an E2 address.');
  if (!(amt >= n)) return toast('Amount', 'bad', 'At least 1 unit per coin.');
  if (a.minted + amt > a.cap) return toast('Over the cap', 'bad', `Only ${a.cap - a.minted} ${a.symbol} left to mint.`);
  if (delistNote(id)) return toast('Delisted', 'bad', a.symbol + ' was delisted by the admin.');
  const base = Math.floor(amt / n), lines = [];
  for (let i = 0; i < n; i++) lines.push(signAs(a.creator, 'SIGNED_ASSET_ISSUE', [id, hex(sha256(rand(32))), to, String(base + (i === 0 ? amt - base * n : 0))]));
  const r = await pushLines(lines); const ok = ((r && r.accepted) || []).length;
  if (!ok) return toast('Mint refused', 'bad', (r && r.rejected && r.rejected[0] && r.rejected[0].err) || 'network error');
  await addLines(lines.filter(l => r.accepted.includes(hex(sha256(enc(l))))), { skipVerify: true }); render(); Sound.play('transfer');
  toast('Minted', 'ok', `${amt} ${a.symbol} in ${ok} coin(s) → ${nameOf(to)}`);
}
function tokenSendModal(id) {
  const e = myTokenBalances().find(x => x.id === id); if (!e) return;
  openModal(`<h3>Send ${esc(symOf(id))}</h3>`, `<div class="field"><label class="f">To address</label><input id="tkSendTo" placeholder="key id or E2… address"></div>
    <div class="field"><label class="f">Amount (you hold ${e.amount} in ${e.coins.length} coin(s): ${esc(e.coins.map(c => c.amount).sort((a, b) => b - a).slice(0, 12).join(', '))}${e.coins.length > 12 ? '…' : ''})</label><input id="tkSendAmt" type="number" min="1" value="${e.coins[0] ? e.coins[0].amount : 1}"></div>
    <div class="tiny faint" style="margin-bottom:10px">Coins move whole, so the amount must be a sum of your coins.</div>
    <button class="btn primary" style="width:100%" data-act="tk-send-go" data-id="${esc(id)}">Send</button>
    <div class="field" style="margin-top:14px"><label class="f">…or sign an offline voucher (not sent now), e.g. for token bills on a bills site: valid for (hours)</label><input id="tkVoHours" type="number" value="168" min="1" max="720"></div>
    <button class="btn ghost" style="width:100%" data-act="tk-voucher-go" data-id="${esc(id)}">Sign offline voucher</button>
    <div class="tiny faint" style="margin-top:6px">For a bills site, put the bills site's address in "To address". The voucher file downloads, and its text is copied for pasting.</div>`);
}
async function sendToken(id) {
  const to = $('tkSendTo').value.trim(), amt = parseInt($('tkSendAmt').value, 10), e = myTokenBalances().find(x => x.id === id);
  if (!e || !isAddr(to)) return toast('Bad address', 'bad', 'Recipient must be a key id or an E2 address.');
  const a = S.st.assets.get(id); if (a && a.frozen) return toast('Frozen', 'bad', symOf(id) + ' is frozen by the admin.');
  if (delistNote(id)) return toast('Delisted', 'bad', symOf(id) + ' was delisted by the admin: its coins can no longer move.');
  const pk = pickExact(e.coins.filter(c => c.owner !== to), amt);
  if (!pk.exact) return toast('Can\'t make that amount', 'bad', `No set of your coins adds up to ${amt}. Closest: ${[pk.below, pk.above].filter(Boolean).join(' or ')}.`);
  closeAll();
  const lines = pk.exact.map(c => signAs(c.owner, 'SIGNED_TRANSFER', [c.hash, to, String(c.amount), String(nowSec() + 86400)]));
  const r = await pushLines(lines); const acc = new Set((r && r.accepted) || []);
  if (!lines.every(l => acc.has(hex(sha256(enc(l)))))) toast('Partly refused', 'bad', (r && r.rejected && r.rejected[0] && r.rejected[0].err) || 'network error');
  await addLines(lines.filter(l => acc.has(hex(sha256(enc(l))))), { skipVerify: true }); render(); Sound.play('transfer');
  if (acc.size) { toast('Sent', 'ok', `${amt} ${symOf(id)} → ${nameOf(to)}`); Mesh.broadcast(lines.filter(l => acc.has(hex(sha256(enc(l)))))); }
}
async function tokenVoucher(id) {                 // token coins signed over to an address, not broadcast (a token voucher bill, a token cold bill job)
  if (!S.key) return toast('Wallet locked', 'warn', 'Unlock first.');
  const to = $('tkSendTo').value.trim(), amt = parseInt($('tkSendAmt').value, 10), e = myTokenBalances().find(x => x.id === id);
  if (!e || !isAddr(to)) return toast('Bad address', 'bad', 'Recipient must be a key id or an E2 address.');
  const a = S.st.assets.get(id); if (a && a.frozen) return toast('Frozen', 'bad', symOf(id) + ' is frozen by the admin.');
  if (delistNote(id)) return toast('Delisted', 'bad', symOf(id) + ' was delisted by the admin: its coins can no longer move.');
  const pk = pickExact(e.coins.filter(c => c.owner !== to), amt);
  if (!pk.exact) return toast('Can\'t make that amount', 'bad', `No set of your coins adds up to ${amt}. Closest: ${[pk.below, pk.above].filter(Boolean).join(' or ')}.`);
  const hrs = clamp(parseInt($('tkVoHours').value, 10) || 168, 1, 720);
  const hist = await provenance(pk.exact.map(c => c.hash)), prov = new Set(), spends = [];
  for (const c of pk.exact) {
    (hist.get(c.hash) || []).forEach(l => prov.add(l));
    spends.push(signAs(c.owner, 'SIGNED_TRANSFER', [c.hash, to, String(c.amount), String(nowSec() + hrs * 3600)]));
  }
  const v = { format: 'evote-voucher', version: 1, kind: 'transfer', created: new Date().toISOString(), signer: mainAddr(), recipient: to,
              token: symOf(id), token_id: id, amount: amt, lines: [...prov, ...spends], spends: spends.length,
              note: 'Not yet broadcast. Until it is redeemed, deliver it once only.' };
  const text = JSON.stringify(v);
  download('evote-' + symOf(id) + '-voucher.json', JSON.stringify(v, null, 2));
  let copied = false; try { await navigator.clipboard.writeText(text); copied = true; } catch (_) {}
  closeAll(); Sound.play('transfer');
  toast('Voucher signed', 'ok', `${amt} ${symOf(id)} to ${nameOf(to)} in ${spends.length} coin(s), valid ${hrs} h. Not sent: the file downloaded${copied ? ' and its text is copied' : ''}.`);
  return v;
}
async function tokenDetail(id) {
  if (SEP() && !S.carry.has(id)) return tokenDetailServer(id);   // not carried here: the server's view of that token's ledger
  const a = S.st.assets.get(id); if (!a) return;
  const hold = new Map(); let circ = 0;
  for (const t of S.st.tokens.values()) if (t.asset === id && !t.spent) { hold.set(t.owner, (hold.get(t.owner) || 0) + t.amount); circ += t.amount; }
  const top = [...hold.entries()].sort((x, y) => y[1] - x[1]).slice(0, 20);
  const coinIds = new Set([...S.st.tokens.values()].filter(t => t.asset === id).map(t => t.hash));
  const recent = S.lines.filter(l => (TOKEN_TYPES.has(l.type) && l.p[5] === id) || (l.type === 'SIGNED_TRANSFER' && coinIds.has(l.p[5]))).slice(-15).reverse();
  openDrawer(a.symbol + ' · ' + a.name, `
    <dl class="kv2"><dt>Symbol</dt><dd><b>${esc(a.symbol)}</b>${a.frozen ? ' <span class="badge conflict">frozen by the admin</span>' : ''}</dd><dt>Name</dt><dd>${esc(a.name)}</dd>
      <dt>Supply</dt><dd>${a.minted} minted of a ${a.cap} cap</dd><dt>Creator</dt><dd>${esc(nameOf(a.creator))}<div class="tiny faint mono">${esc(a.creator)}</div></dd>
      <dt>Creation fee</dt><dd>${a.feeMode === 'pct' ? esc(a.feeArg) + '% of the supply to the treasury' : 'flat EVOTE fee paid'}</dd>
      <dt>Token id</dt><dd class="mono tiny">${esc(a.id)}</dd><dt>Holders</dt><dd>${hold.size}</dd>
      ${SEP() ? `<dt>Ledger</dt><dd>its own · checked copy in this browser${S.tsnap[id] ? ' (from its signed checkpoint @' + S.tsnap[id].meta.line_id + ')' : ''}</dd>` : ''}${delistNote(id) ? `<dt>Status</dt><dd><span class="badge conflict">${esc(delistNote(id))}</span></dd>` : ''}</dl>
    <h4 style="margin:14px 0 6px">Largest holders</h4>${top.map(([o, v]) => `<div class="optrow"><div style="flex:1">${esc(nameOf(o))}<div class="tiny faint mono">${esc(short(o, 10))}</div></div><b class="mono">${v}</b></div>`).join('') || '<div class="tiny faint">nobody yet</div>'}
    <h4 style="margin:14px 0 6px">Recent activity</h4>${recent.map(l => `<div class="optrow"><span class="badge ${l.type === 'SIGNED_TRANSFER' ? 'transfer' : l.type === 'SIGNED_ASSET_FREEZE' ? 'conflict' : 'issue'}">${esc(l.type.replace('SIGNED_', ''))}</span><div style="flex:1;min-width:0" class="tiny">${esc(nameOf(l.pub))} · ${ago(l.ts)}</div></div>`).join('') || '<div class="tiny faint">no lines in this replica yet</div>'}`);
}

async function tokenDetailServer(id) {
  let d; try { d = (await S.backend.assets(id)).token; } catch (e) { return toast('Token', 'bad', String(e.message || e)); }
  openDrawer(d.symbol + ' · ' + d.name, `
    <dl class="kv2"><dt>Symbol</dt><dd><b>${esc(d.symbol)}</b>${d.frozen ? ' <span class="badge conflict">frozen by the admin</span>' : ''}${delistNote(id) ? ` <span class="badge conflict">${esc(delistNote(id))}</span>` : ''}</dd><dt>Name</dt><dd>${esc(d.name)}</dd>
      <dt>Supply</dt><dd>${d.minted} minted of a ${d.cap} cap</dd><dt>Creator</dt><dd>${esc(nameOf(d.creator))}<div class="tiny faint mono">${esc(d.creator)}</div></dd>
      <dt>Token id</dt><dd class="mono tiny">${esc(d.id)}</dd><dt>Holders</dt><dd>${d.holders == null ? '-' : d.holders}</dd>
      <dt>Ledger</dt><dd>its own · ${d.ledger_lines || 0} line(s) on the server · not carried in this browser (tick "carry" to keep a checked copy)</dd></dl>
    <h4 style="margin:14px 0 6px">Largest holders</h4>${(d.top || []).map(x => `<div class="optrow"><div style="flex:1">${esc(nameOf(x.address))}<div class="tiny faint mono">${esc(short(x.address, 10))}</div></div><b class="mono">${x.amount}</b></div>`).join('') || '<div class="tiny faint">nobody yet</div>'}
    <h4 style="margin:14px 0 6px">Recent activity</h4>${(d.recent || []).map(l => `<div class="optrow"><span class="badge ${l.type === 'SIGNED_TRANSFER' ? 'transfer' : l.type === 'SIGNED_ASSET_FREEZE' ? 'conflict' : 'issue'}">${esc(l.type.replace('SIGNED_', ''))}</span><div style="flex:1;min-width:0" class="tiny">${esc(nameOf(l.by))} · ${ago(l.ts)}</div></div>`).join('') || '<div class="tiny faint">none</div>'}`);
}
function renderBanner() {
  const b = $('banner'); const parts = [];
  if (S.mode === 'local') parts.push(`<div class="banner"><b>Local vault mode.</b> No PHP backend reachable — everything runs in this browser with a locally generated issuer. Admin token: <span class="mono">local-demo</span>. Upload <span class="mono">evote.php</span> to a server to make it shared.</div>`);
  if (S.boot && !S.boot.installed) parts.push(`<div class="banner info"><b>Not installed yet.</b> Complete the install to create the treasury issuer.</div>`);
  const le = S.boot && S.boot.ledgers && S.boot.ledgers.error;
  if (le) parts.push(`<div class="banner"><b>Upgrade to one ledger per token did not finish.</b> ${esc(le)}. Nothing was moved and a backup is in the data folder; EVOTE works as before, token actions wait until it finishes. Send this message to your developer.</div>`);
  const fo = S.boot && S.boot.follow;
  if (fo) {
    if (fo.alarm) parts.push(`<div class="banner"><div style="flex:1"><b>Follower stopped.</b> ${esc(fo.alarm.err)}. It still shows everything up to line ${esc(fo.last_line)}.</div> <button class="btn sm" data-act="follow-status">Details</button></div>`);
    else parts.push(`<div class="banner info"><div style="flex:1"><b>Follower site.</b> A checked copy of <span class="mono">${esc(fo.following)}</span>: every line is verified here too, and new transactions are passed on to the main site.${fo.behind ? ` ${esc(fo.behind)} line(s) still to copy.` : ''}</div> <button class="btn sm" data-act="follow-status">Status / take over</button></div>`);
  }
  if (S.st.conflicts.length) parts.push(`<div class="banner"><b>${S.st.conflicts.length} conflict(s) detected.</b> Two different spends reference the same coin — deterministic replay kept the first by (ts, hash). Review them in Admin.</div>`);
  if (S.selftest && !S.selftest.ok) parts.push(`<div class="banner"><b>Crypto self-test failed.</b> ${esc(S.selftest.detail || '')}</div>`);
  b.innerHTML = parts.join('');
}
function renderTally(host, t, mini) {
  if (!host) return;
  const rows = mini ? t.rows.slice(0, 4) : t.rows;
  if (!rows.length) { host.innerHTML = `<div class="empty"><b>No ballots yet</b>Cast the first vote to start the count.</div>`; return; }
  const mine = new Set([...S.st.votes.values()].filter(v => isMine(v.voter)).map(v => v.candidate));
  host.innerHTML = rows.map((r, i) => {
    const col = `var(${r.color})`;
    return `<div class="opt ${mine.has(r.name) ? 'mine' : ''}">
      <div class="bar ${i % 2 ? 'stripes' : ''}" style="width:${r.pct.toFixed(1)}%;background:${col};color:${col}"></div>
      <div class="top"><span class="swatch" style="background:${col}"></span><span class="nm">${esc(r.name)}</span>
        ${mine.has(r.name) ? '<span class="badge ok">your vote</span>' : ''}
        <span class="pc" style="color:${col}">${r.pct.toFixed(1)}%</span></div>
      <div class="meta"><span>${r.weight} weight</span><span>${r.count} coin${r.count === 1 ? '' : 's'}</span>${mini ? '' : `<span>${r.count ? (r.weight / r.count).toFixed(1) : '0'} avg</span>`}</div>
    </div>`;
  }).join('');
}
function renderFeed() {
  const host = $('feed');
  if (!S.activity.length) { host.innerHTML = `<div class="empty"><b>Quiet chain</b>Activity appears as lines arrive.</div>`; return; }
  host.innerHTML = S.activity.slice(0, 26).map(a => {
    const map = { SIGNED_ISSUE: ['issue', '◈', '--amber', 'Coin minted'], SIGNED_VOTE: ['vote', '✓', '--green', 'Ballot cast'], SIGNED_TRANSFER: ['transfer', '→', '--cyan', 'Coin transferred'], SIGNED_ASSET: ['issue', '★', '--amber', 'Token created'], SIGNED_ASSET_ISSUE: ['issue', '◈', '--amber', 'Token minted'], SIGNED_ASSET_FREEZE: ['conflict', '❄', '--red', 'Token frozen / unfrozen'] };
    const m = map[a.type] || ['neutral', '•', '--muted', a.type];
    return `<div class="fitem" data-act="inspect" data-hash="${esc(a.hash)}">
      <div class="ic" style="background:color-mix(in srgb,var(${m[2]}) 18%,transparent);color:var(${m[2]})">${m[1]}</div>
      <div class="tx"><b>${m[3]}${a.bad ? ' · rejected' : ''}</b><span>${esc(nameOf(a.pub))} · ${esc(short(a.token || a.hash, 8))}</span></div>
      <time>${ago(a.ts)}</time></div>`;
  }).join('');
}
function coinList() {
  let list = myCoins(S.ui.coinFilter);
  const q = S.ui.coinQuery.trim().toLowerCase();
  if (q) list = list.filter(t => t.hash.includes(q) || nameOf(t.issuer).toLowerCase().includes(q) || t.issuer.toLowerCase().includes(q));
  const s = S.ui.coinSort;
  list.sort((a, b) => s === 'newest' ? b.updated - a.updated : s === 'oldest' ? a.updated - b.updated :
    s === 'amount' ? b.amount - a.amount : s === 'hash' ? (a.hash < b.hash ? -1 : 1) : nameOf(a.issuer).localeCompare(nameOf(b.issuer)));
  return list;
}
function renderCoins() {
  const list = coinList(), host = $('coinRows');
  $('coinEmpty').innerHTML = list.length ? '' : `<div class="empty">
    <svg width="42" height="42" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><circle cx="9" cy="9" r="6"/><path d="M15.5 4.2a6 6 0 010 15.6"/></svg>
    <b>${S.key ? 'No coins in this view' : 'No wallet yet'}</b>
    ${S.key ? (S.boot && S.boot.faucet ? 'Claim your test allowance, or ask the admin to mint to your address.' : 'Ask the admin to mint coins to your address.') : 'Create or import a wallet in the Vault to hold coins.'}
    <div style="margin-top:12px">${S.key ? '' : '<button class="btn primary" data-act="goto-vault">Open vault</button>'}</div></div>`;
  host.innerHTML = list.slice(0, 300).map(t => {
    const sel = S.ui.sel.has(t.hash);
    const state = t.spent ? '<span class="badge vote">spent · voted</span>' : (isMine(t.owner) ? '<span class="badge ok">unspent</span>' : '<span class="badge neutral">moved on</span>');
    return `<tr class="${sel ? 'sel' : ''}" data-act="inspect-coin" data-hash="${esc(t.hash)}">
      <td><input type="checkbox" ${sel ? 'checked' : ''} data-act="coin-sel" data-hash="${esc(t.hash)}" aria-label="select coin"></td>
      <td class="wide"><div class="hash">${esc(short(t.hash, 12))}</div><div class="sub">${t.history.length} line provenance chain</div></td>
      <td><span class="badge ${t.asset ? 'issue' : 'neutral'} mono">${t.amount}${t.asset ? ' ' + esc(symOf(t.asset)) : ''}</span></td>
      <td>${t.asset ? `<div>${esc(tokName(t.asset))}</div><div class="sub">user token</div>` : `<div>${esc(nameOf(t.issuer))}</div><div class="sub mono">${esc(short(t.issuer, 6))}</div>`}</td>
      <td><div>${ago(t.updated)}</div><div class="sub">${t.received ? 'received' : 'minted to you'}</div></td>
      <td>${state}</td>
      <td><div class="row" style="gap:5px;justify-content:flex-end">
        ${!t.spent && isMine(t.owner) ? `${t.asset ? '' : `<button class="btn sm" data-act="vote-with" data-hash="${esc(t.hash)}">Vote</button>`}
        <button class="btn sm ghost" data-act="transfer" data-hash="${esc(t.hash)}">Send</button>` : ''}
        <button class="btn sm ghost" data-act="export-coin" data-hash="${esc(t.hash)}">Export</button></div></td></tr>`;
  }).join('');
  const n = S.ui.sel.size;
  $('coinBulk').innerHTML = n ? `<div class="bulkbar"><b>${n} selected</b>
    <button class="btn sm primary" data-act="export-selected">Export bundle</button>
    <button class="btn sm" data-act="vote-selected">Vote with selected</button>
    <button class="btn sm ghost" data-act="voucher-selected">Offline voucher</button>
    <button class="btn sm ghost" data-act="clear-sel">Clear</button>
    <span class="tiny faint" style="margin-left:auto">bundle = proof · voucher = signed spend</span></div>` : '';
  const views = S.ui.views;
  $('savedViews').innerHTML = views.length ? `<div class="chips">${views.map((v, i) =>
    `<button class="chip" data-act="load-view" data-i="${i}" title="filter ${esc(v.filter)} · sort ${esc(v.sort)}">${esc(v.name)} ✕</button>`).join('')}</div>` : '';
}
function renderVoteComposer() {
  const opts = (S.boot && S.boot.ballot.options) || [];
  const closed = S.boot && S.boot.ballot.closed;
  $('voteOptions').innerHTML = opts.map((o, i) => `<div class="votecard ${S.ui.voteChoice === o ? 'on' : ''}" data-act="pick-option" data-opt="${esc(o)}">
    <div class="radio"></div><div><b style="font-size:13.5px">${esc(o)}</b><div class="tiny faint">option ${i + 1}</div></div>
    <span class="swatch" style="width:11px;height:11px;border-radius:3px;background:var(${OPT_COLORS[i % OPT_COLORS.length]});margin-left:auto"></span></div>`).join('')
    || '<div class="empty"><b>No options configured</b>The admin has not set the ballot yet.</div>';
  const coins = myCoins('unspent');
  for (const h of [...S.ui.voteCoins]) if (!coins.some(c => c.hash === h)) S.ui.voteCoins.delete(h);
  //if (!S.ui.voteCoins.size && coins.length) S.ui.voteCoins.add(coins[0].hash);
  $('voteCoinList').innerHTML = coins.length ? coins.map(c => `
    <label class="optrow" style="cursor:pointer;margin-bottom:5px">
      <input type="checkbox" data-act="vote-coin" data-hash="${esc(c.hash)}" ${S.ui.voteCoins.has(c.hash) ? 'checked' : ''}>
      <div style="flex:1;min-width:0"><b class="mono" style="font-size:12px">${esc(short(c.hash, 10))}</b>
        <div class="tiny faint">${c.amount} weight · ${ago(c.updated)}</div></div>
      <span class="badge neutral">${c.amount}</span></label>`).join('')
    : '<div class="tiny faint" style="padding:8px">No unspent coins. Claim an allowance or receive a transfer.</div>';
  const weight = coins.filter(c => S.ui.voteCoins.has(c.hash)).reduce((a, c) => a + c.amount, 0);
  $('voteSelCount').textContent = `${S.ui.voteCoins.size} selected · ${weight} weight`;
  $('voteCoinHint').textContent = coins.length ? `${coins.length} unspent available · each selected coin is consumed once` : 'Acquire coins first.';
  $('btnVote').disabled = !S.key || !S.ui.voteCoins.size || !S.ui.voteChoice || closed;
  $('btnVote').textContent = closed ? 'Ballot closed by admin' : !S.key ? 'Unlock a wallet to vote' : `Cast with ${S.ui.voteCoins.size} coin(s) · ${weight} weight`;
  $('ballotDesc').textContent = closed ? 'The admin has closed this ballot. Results remain verifiable.' : 'Each selected coin signs its own ballot line and is spent permanently.';
}
function renderMyVotes() {
  const mine = [...S.st.votes.entries()].filter(([h, v]) => isMine(v.voter));
  $('myVotesSub').textContent = `${mine.length} ballot(s) signed by you`;
  $('myVoteRows').innerHTML = mine.map(([h, v]) => `<tr data-act="inspect" data-hash="${esc(v.hash)}">
    <td class="wide"><b>${esc(v.candidate)}</b></td><td class="mono">${esc(short(h, 10))}</td><td>${v.amount}</td><td>${ago(v.ts)}</td></tr>`).join('');
  $('myVoteEmpty').innerHTML = mine.length ? '' : '<div class="empty"><b>No ballots yet</b>Your signed votes will be listed here.</div>';
}
function renderLedger() {
  const q = S.ui.lquery.trim().toLowerCase();
  let list = S.lines.slice().sort((a, b) => b.ts - a.ts || (a.hash < b.hash ? 1 : -1));
  if (S.ui.lfilter === 'bad') list = list.filter(l => S.bad.has(l.hash));
  else if (S.ui.lfilter !== 'all') list = list.filter(l => l.type === S.ui.lfilter);
  if (q) list = list.filter(l => l.line.toLowerCase().includes(q));
  $('ledgerCount').textContent = S.snap ? `${list.length} line(s) since checkpoint @${S.snap.meta.line_id} · full history: Export ledger` : `${list.length} line(s)`;
  const slice = list.slice(0, S.ui.llimit);
  $('ledgerRows').innerHTML = slice.map(l => {
    const badge = l.type === 'SIGNED_ISSUE' || l.type === 'SIGNED_ASSET' || l.type === 'SIGNED_ASSET_ISSUE' ? 'issue' : l.type === 'SIGNED_VOTE' ? 'vote' : l.type === 'SIGNED_ASSET_FREEZE' ? 'conflict' : 'transfer';
    let payload = short(l.p[5] || '', 10);
    if (l.type === 'SIGNED_VOTE') { try { payload = dec(unb64(l.p[5])); } catch (e) {} }
    if (l.type === 'SIGNED_TRANSFER') payload = short(l.p[5], 8) + ' → ' + nameOf(l.p[6]);
    if (l.type === 'SIGNED_ASSET') { try { payload = dec(unb64(l.p[6])) + ' · ' + dec(unb64(l.p[7])) + ' · cap ' + l.p[8]; } catch (e) {} }
    if (l.type === 'SIGNED_ASSET_ISSUE') payload = l.p[8] + ' ' + symOf(l.p[5]) + ' → ' + nameOf(l.p[7]);
    if (l.type === 'SIGNED_ASSET_FREEZE') payload = symOf(l.p[5]) + (l.p[6] === '1' ? ' frozen' : ' unfrozen');
    const ok = S.verified.has(l.hash) && !S.bad.has(l.hash);
    return `<tr data-act="inspect" data-hash="${esc(l.hash)}">
      <td class="mono faint">${esc(short(l.hash, 4))}</td>
      <td><span class="badge ${badge}">${l.type.replace('SIGNED_', '')}</span></td>
      <td class="wide"><div>${esc(nameOf(l.pub))}</div><div class="sub mono">${esc(short(l.pub, 6))}</div></td>
      <td class="wide mono" style="font-size:12px">${esc(payload)}</td>
      <td><div>${ago(l.ts)}</div><div class="sub">${new Date(l.ts * 1000).toLocaleDateString()}</div></td>
      <td>${S.bad.has(l.hash) ? '<span class="badge conflict">bad sig</span>' : ok ? '<span class="badge ok">verified</span>' : '<span class="badge neutral">cached</span>'}${S.mode === 'server' && !S.srvId.has(l.hash) ? ' <span class="badge pending" title="Not confirmed by the server yet - it can never override a confirmed line">unconfirmed</span>' : ''}</td></tr>`;
  }).join('') || '<tr><td colspan="6"><div class="empty"><b>Nothing matches</b>Adjust the filters or import a ledger.</div></td></tr>';
  $('ledgerMore').innerHTML = list.length > slice.length ? `<button class="btn sm" data-act="ledger-more">Load ${Math.min(200, list.length - slice.length)} more</button>` : '';
}
function renderPeers() {
  const bb = $('bbInfo');
  bb.innerHTML = `<dt>mode</dt><dd>${S.mode === 'server' ? 'PHP bulletin board' : 'local vault (browser only)'}</dd>
    <dt>issuer</dt><dd>${esc(short((S.boot && S.boot.serverPub) || '', 12))}</dd>
    <dt>replica height</dt><dd>${height()} lines · cursor ${S.lastId}${S.snap ? ` · from signed checkpoint @${S.snap.meta.line_id} (${S.lines.length} newer lines held locally)` : ''}</dd>
    <dt>verified</dt><dd>${S.verified.size} signatures · ${S.bad.size} rejected</dd>
    <dt>last sync</dt><dd>${S.lastSync ? fmtTime(S.lastSync) : 'never'}</dd>`;
  $('bbSub').textContent = S.mode === 'server' ? 'same-origin API' : 'offline';
  $('syncSecV').textContent = S.prefs.syncSec + 's';
  $('meshSub').textContent = S.mesh.joined ? `room “${S.mesh.room}” · ${S.mesh.authed.size} authenticated` : 'not joined';
  $('btnMeshLeave').style.display = S.mesh.joined ? '' : 'none';
  $('btnMeshJoin').textContent = S.mesh.joined ? 'Rejoin' : 'Join';
  $('iceInfo').textContent = S.mesh.ice.length ? `ICE: ${S.mesh.ice.map(s => Array.isArray(s.urls) ? s.urls[0] : s.urls).join(' · ')}` : 'ICE servers load when you join.';
  const peers = [...S.mesh.peers.entries()];
  $('peerList').innerHTML = peers.length ? peers.map(([id, p]) => {
    const ch = S.mesh.chans.get(id), auth = S.mesh.authed.has(id);
    return `<div class="optrow"><span class="dot ${auth ? 'live' : ch && ch.readyState === 'open' ? 'info' : 'warn'}"></span>
      <div style="flex:1"><b class="mono" style="font-size:12px">${esc(id)}</b><div class="tiny faint">${auth ? 'authenticated · ' + esc(short(S.mesh.authed.get(id), 6)) : (p.state || 'negotiating')}</div></div>
      <span class="tiny faint mono">↓${p.rx || 0} ↑${p.tx || 0}</span></div>`;
  }).join('') : '<div class="tiny faint">No peers yet. Open this page in another browser and join the same room.</div>';
}
function renderAdmin() {
  const host = $('adminBody'), acts = $('adminActs');
  if (!S.ui.admin) {
    if (host.dataset.sig === 'locked' && $('adminTok')) return;    // keep a half-typed token
    host.dataset.sig = 'locked';
    acts.innerHTML = '';
    host.innerHTML = `<div class="card"><div class="locked">
      <svg width="46" height="46" viewBox="0 0 24 24" fill="none" stroke="var(--magenta)" stroke-width="1.6"><rect x="4" y="10" width="16" height="10" rx="2"/><path d="M8 10V7a4 4 0 018 0v3"/></svg>
      <h3 style="margin:0 0 6px">Admin area</h3>
      <p class="muted" style="max-width:46ch;margin:0 auto 16px">Minting, ballot configuration and issuer allowlist live here. Regular voters never need this token.</p>
      <div class="row" style="max-width:420px;margin:0 auto">
        <input id="adminTok" type="password" placeholder="admin token" style="flex:1">
        <button class="btn mag" data-act="admin-unlock">Unlock</button></div>
      ${S.mode === 'local' ? '<div class="tiny faint" style="margin-top:10px">Local vault token: <span class="mono">local-demo</span> (or the one you set at install)</div>' : ''}
    </div></div>`;
    return;
  }
  const a = S.ui.admin;
  const known = [...new Set([...S.st.tokens.values()].map(t => t.owner))];
  // The wallet redraws every few seconds (auto-sync). Rebuilding this panel each time wiped whatever
  // the admin was typing (ballot options, mint form). Rebuild only when the admin data changed.
  const sig = JSON.stringify([a, S.mode]);
  if (host.dataset.sig === sig && $('balOpts')) {
    const book = host.querySelector('.addrbook');
    if (book) book.innerHTML = known.slice(0, 8).map(p => `<button data-act="mint-pick" data-pub="${esc(p)}">${esc(nameOf(p))}</button>`).join('');
    return;
  }
  host.dataset.sig = sig;
  acts.innerHTML = `<button class="btn" data-act="admin-refresh">Refresh</button><button class="btn" data-act="admin-export">Export full ledger</button><button class="btn ghost" data-act="admin-lock">Lock</button>`;
  const bal = a.ballot || (S.boot && S.boot.ballot) || { question: '', options: [] };
  host.innerHTML = `
  <div class="grid g4" style="margin-bottom:16px">
    <div class="stat b"><div class="lb">Minted</div><div class="vl">${a.counts.tokens}</div><div class="dl">${a.counts.spent} spent</div></div>
    <div class="stat c"><div class="lb">Ballots</div><div class="vl">${a.counts.votes}</div><div class="dl">on-chain votes</div></div>
    <div class="stat a"><div class="lb">Claims</div><div class="vl">${a.claims || 0}</div><div class="dl">faucet ${a.faucet ? 'enabled' : 'disabled'}</div></div>
    <div class="stat d"><div class="lb">Conflicts</div><div class="vl">${a.counts.conflicts}</div><div class="dl">equivocation evidence</div></div>
  </div>
  <div class="grid g2">
    <div class="card"><div class="hd"><h3>Mint coins</h3><span class="sub">signed by the treasury issuer</span></div>
      <div class="bd">
        <div class="field"><label class="f">Recipient address</label><input id="mintTo" placeholder="key id or E2… address" value="${esc(S.key ? S.key.id : '')}">
          <div class="addrbook">${known.slice(0, 8).map(p => `<button data-act="mint-pick" data-pub="${esc(p)}">${esc(nameOf(p))}</button>`).join('')}</div></div>
        <div class="row"><div style="flex:1"><label class="f">Count</label><input id="mintCount" type="number" min="1" max="${S.boot && S.boot.maxMint || 50}" value="5"></div>
          <div style="flex:1"><label class="f">Amount each</label><input id="mintAmount" type="number" min="1" max="1000000" value="1"></div>
          <div style="flex:1"><label class="f">Label (optional)</label><input id="mintLabel" placeholder="voter name"></div></div>
        <button class="btn mag" style="width:100%;margin-top:13px" data-act="mint">Mint &amp; broadcast</button>
        <div class="row" style="margin-top:12px">
          <label class="switch"><input type="checkbox" id="faucetTgl" ${a.faucet ? 'checked' : ''} data-act="faucet"><span class="tr"></span>Public faucet (3 coins per address)</label>
          <button class="btn sm ghost" data-act="seed-demo" style="margin-left:auto">Seed demo voters</button></div>
      </div></div>
    <div class="card"><div class="hd"><h3>Ballot configuration</h3><span class="sub">drag to reorder</span></div>
      <div class="bd">
        <div class="field"><label class="f">Question</label><input id="balQ" value="${esc(bal.question)}"></div>
        <label class="f">Options</label><div id="balOpts">${bal.options.map((o, i) => `
          <div class="optrow drag" draggable="true" data-i="${i}"><span class="grip">⠿</span>
            <input value="${esc(o)}" data-act="bal-opt" data-i="${i}" style="flex:1">
            <button class="iconbtn" data-act="bal-del" data-i="${i}" aria-label="remove">✕</button></div>`).join('')}</div>
        <div class="row" style="margin-top:9px"><input id="balNew" placeholder="add an option" style="flex:1"><button class="btn sm" data-act="bal-add">Add</button></div>
        <div class="row" style="margin-top:13px"><label class="switch"><input type="checkbox" id="balClosed" ${bal.closed ? 'checked' : ''}><span class="tr"></span>Ballot closed</label>
          <button class="btn primary sm" data-act="bal-save" style="margin-left:auto">Save ballot</button></div>
      </div></div>
    <div class="card"><div class="hd"><h3>New EVOTE ballot round</h3><span class="sub">votes don't spend coins</span></div>
      <div class="bd">
        <div class="field"><label class="f">Question</label><input id="arQ" maxlength="200"></div>
        <div class="field"><label class="f">Answers - one per line (2 to 12)</label><textarea id="arOpts" rows="4"></textarea></div>
        <div class="row"><div class="field" style="flex:1"><label class="f">Closes after (hours, 0 = never)</label><input id="arHours" type="number" min="0" value="0"></div>
          <button class="btn primary sm" data-act="admin-round" style="margin-left:auto;align-self:flex-end">Open round</button></div>
        <div class="tiny faint">Signed by the server key. Close a round from the Ballot rounds section (the server key is its creator) or here via the API op ballot_close.</div>
      </div></div>
  </div>
  <div class="grid g2" style="margin-top:16px">
    <div class="card"><div class="hd"><h3>Issuer allowlist</h3><span class="sub">only these keys can mint</span></div>
      <div class="bd">
        ${(a.issuers || []).map(i => `<div class="optrow"><span class="dot live"></span><div style="flex:1"><b style="font-size:12.5px">${esc(i.label || 'issuer')}</b><div class="tiny faint mono">${esc(short(i.pub, 12))}</div></div>
          <button class="btn sm ghost" data-act="issuer-del" data-pub="${esc(i.pub)}">Remove</button></div>`).join('')}
        <div class="row" style="margin-top:10px"><input id="issPub" placeholder="public key id" style="flex:2"><input id="issLabel" placeholder="label" style="flex:1"><button class="btn sm" data-act="issuer-add">Add</button></div>
      </div></div>
    <div class="card"><div class="hd"><h3>Conflicts</h3><span class="sub">two spends, one coin</span></div>
      <div class="scroll" style="max-height:280px">${(a.conflicts || []).length ? a.conflicts.map(c => `
        <div class="fitem"><div class="ic" style="background:color-mix(in srgb,var(--red) 18%,transparent);color:var(--red)">!</div>
          <div class="tx"><b>${esc(c.kind)}</b><span>${esc(short(c.token_hash, 12))}</span></div>
          <button class="btn sm ghost" data-act="conflict-view" data-a="${esc(c.a_line)}" data-b="${esc(c.b_line)}">Inspect</button></div>`).join('')
        : '<div class="empty"><b>No conflicts</b>Every coin has a single spend history.</div>'}</div></div>
  </div>
  <div class="grid g2" style="margin-top:16px">
    <div class="card"><div class="hd"><h3>User tokens</h3><span class="sub">${(a.userTokens || []).length} created</span></div>
      <div class="bd">
        <div class="row"><div style="flex:1"><label class="f">Fee: % of supply</label><input id="tkAdmPct" type="number" min="0" max="50" value="${a.tokenFees ? a.tokenFees.pct : 6}"></div>
          <div style="flex:1"><label class="f">or flat EVOTE</label><input id="tkAdmFlat" type="number" min="0" value="${a.tokenFees ? a.tokenFees.flat : 10}"></div></div>
        <div class="row" style="margin-top:9px"><label class="switch"><input type="checkbox" id="tkAdm_pct" ${!a.tokenFees || a.tokenFees.modes.includes('pct') ? 'checked' : ''}><span class="tr"></span>allow % fee</label>
          <label class="switch"><input type="checkbox" id="tkAdm_flat" ${!a.tokenFees || a.tokenFees.modes.includes('flat') ? 'checked' : ''}><span class="tr"></span>allow flat fee</label>
          <button class="btn primary sm" data-act="tk-settings" style="margin-left:auto">Save</button></div>
        <div class="scroll" style="max-height:240px;margin-top:12px">${(a.userTokens || []).map(x => `<div class="optrow"><div style="flex:1"><b>${esc(x.symbol)}</b> <span class="tiny faint">${esc(x.name)} · ${x.minted}/${x.cap}</span></div>
          ${x.removed ? '<span class="tiny faint">ledger removed</span>' : `${x.delisted ? `<span class="tiny faint" style="margin-right:6px">removed on ${new Date((x.removes_at || 0) * 1000).toLocaleDateString()}</span>` : `<button class="btn sm ${x.frozen ? 'primary' : 'ghost'}" data-act="tk-freeze" data-id="${esc(x.id)}" data-frozen="${x.frozen ? '0' : '1'}">${x.frozen ? 'Unfreeze' : 'Freeze'}</button>`}
          <button class="btn sm ${x.delisted ? 'primary' : 'ghost'}" data-act="tk-delist" data-id="${esc(x.id)}" data-on="${x.delisted ? '0' : '1'}">${x.delisted ? 'Undo delist' : 'Delist'}</button>`}</div>`).join('') || '<div class="tiny faint">No user tokens yet.</div>'}</div>
        <div class="row" style="margin-top:10px;align-items:flex-end"><div style="flex:1"><label class="f">Delisted tokens: ledger removed after (days)</label><input id="tkDelistDays" type="number" min="0" max="365" value="${a.delistDays ?? 7}"></div>
          <button class="btn sm" data-act="tk-delist-days">Save</button></div>
        <div class="tiny faint" style="margin-top:6px">Each token has its own ledger. Delist stops its coins at once; after these days its ledger file is deleted (EVOTE and other tokens are not touched). Until then you can undo it.</div>
      </div></div>
    <div class="card"><div class="hd"><h3>Treasury</h3><span class="sub">creation fees land here</span></div>
      <div class="bd">${a.treasury ? `<div class="tiny" style="margin-bottom:8px">${a.treasury.weight} EVOTE in ${a.treasury.count} coin(s)</div>` +
        (a.treasury.tokens || []).map(tk => tk.coins.map(c => `<div class="optrow"><div style="flex:1"><b class="mono">${c.amount} ${esc(tk.symbol)}</b><div class="tiny faint mono">${esc(short(c.hash, 10))}</div></div>
          <button class="btn sm ghost" data-act="tk-tsend" data-hash="${esc(c.hash)}">Send…</button></div>`).join('')).join('') : ''}${a.treasury && (a.treasury.tokens || []).length ? '' : '<div class="tiny faint">No token fee coins yet.</div>'}</div></div>
  </div>`;
}
function renderVault() {
  const w = $('vaultWallet');
  $('vaultState').textContent = S.key ? 'unlocked in this tab' : (S.walletFile ? 'locked' : 'empty');
  if (!S.key) {
    w.innerHTML = `<div class="empty" style="padding:22px 8px"><b>No wallet loaded</b>
      Create one here, or import an existing <span class="mono">.evote</span> wallet file.
      <div class="row" style="justify-content:center;margin-top:14px">
        <button class="btn primary" data-act="wallet-create">Create wallet</button>
        <button class="btn" data-act="wallet-import">Import file</button></div>
      ${S.walletFile ? `<div class="row" style="justify-content:center;margin-top:12px"><input id="unlockPass" type="password" placeholder="passphrase" style="max-width:220px"><button class="btn" data-act="wallet-unlock">Unlock</button></div>` : ''}</div>`;
  } else {
    w.innerHTML = `<dl class="kv2">
      <dt>Label</dt><dd><input id="wLabel" value="${esc(S.label)}" data-act="wallet-label" style="max-width:240px"></dd>
      ${S.key.addr2 ? `<dt>E2 address</dt><dd><span id="wE2" class="mono">${esc(short(S.key.addr2, 14))}</span> <button class="btn sm ghost" data-act="copy-addr">copy</button> <span class="badge ok">post-quantum</span></dd>
      <dt>Old key</dt><dd>${esc(short(S.key.id, 18))} <button class="btn sm ghost" data-act="copy-addr" data-which="old">copy</button> <span class="tiny faint">${myCoins('unspent').filter(t => t.owner === S.key.id).length} coin(s) here</span></dd>`
      : `<dt>Address</dt><dd>${esc(short(S.key.id, 18))} <button class="btn sm ghost" data-act="copy-addr">copy</button></dd>`}
      <dt>Created</dt><dd>${S.created ? fmtTime(S.created) : '—'}</dd>
      <dt>Holdings</dt><dd>${myCoins('unspent').length} unspent · ${myCoins('all').length} touched</dd>
      <dt>Storage</dt><dd>encrypted file in this browser only</dd></dl>
      <div class="row" style="margin-top:14px">
        ${!S.key.addr2 ? '<button class="btn primary" data-act="wallet-pq-add" id="wPqAdd">Add post-quantum (E2) address</button>' : ''}
        ${S.key.addr2 && myCoins('unspent').some(t => t.owner === S.key.id) ? '<button class="btn primary" data-act="wallet-pq-move" id="wPqMove">Move old-key coins to E2</button>' : ''}
        <button class="btn" data-act="wallet-export">Export wallet</button>
        <button class="btn" data-act="receive">Receive</button>
        <button class="btn ghost" data-act="wallet-lock">Lock</button>
        <button class="btn danger" data-act="wallet-forget">Forget</button></div>
      <div class="tiny faint" style="margin-top:10px">The wallet file is PBKDF2-HMAC-SHA256 (${WALLET_ITER.toLocaleString()} iterations) + encrypt-then-MAC. Lose the passphrase and the key is unrecoverable.</div>`;
  }
  const st = S.selftest;
  $('selftestSub').textContent = st ? (st.ok ? 'passed' : 'failed') : 'running…';
  $('selftestBody').innerHTML = st ? `<dl class="kv2">
      <dt>SHA-256</dt><dd>${st.sha ? '✓ constants derived from primes' : '✗'}</dd>
      <dt>Ed25519 round-trip</dt><dd>${st.round ? '✓ sign → verify' : '✗'}</dd>
      <dt>Server verifies us</dt><dd>${st.server ? '✓ libsodium accepted our signature' : '✗'}</dd>
      <dt>We verify server</dt><dd>${st.client ? '✓ libsodium signature verified in JS' : '✗'}</dd>
      <dt>Key id format</dt><dd>${st.pem ? '✓ base64(PEM SPKI) matches OpenSSL' : '✗'}</dd>
      <dt>ML-DSA-44 (post-quantum)</dt><dd id="stPq">${st.pq ? '✓ v2 line sign → verify, tampered copy refused' : '✗'}${st.pqServer === true ? ' · ✓ server accepted it' : st.pqServer === false ? ' · ✗ server refused it' : ''}</dd>
      <dt>Detail</dt><dd>${esc(st.detail || 'all checks green')}</dd></dl>
      <button class="btn sm" style="margin-top:12px" data-act="selftest">Run again</button>`
    : '<div class="tiny faint">Running cross-checks…</div>';
  $('prefTheme').value = S.prefs.theme; $('prefDensity').value = S.prefs.density;
  $('prefMotion').checked = S.prefs.motion; $('prefSound').checked = S.prefs.sound; $('prefVerify').checked = S.prefs.verify;
  $('prefAuto').checked = S.prefs.autoSync; $('prefSync').value = S.prefs.syncSec;
}

/* ---------------------------------------------------------------- actions */
/* which token ledgers this browser keeps a checked copy of: tokens my addresses hold or created, plus the ticked ones */
function wantCarry() {
  const w = new Set(S.prefs.carry || []);
  for (const a of S.held) w.add(a);
  if (S.key) for (const a of S.st.assets.values()) if (isMine(a.creator)) w.add(a.id);
  for (const id of [...w]) { const r = S.reg.get(id); if (r && r.removed) w.delete(id); }
  return w;
}
async function pullLedger(ledger) {                     // '' = EVOTE; returns lines added
  let guard = 0, added = 0;
  for (;;) {
    const since = ledger ? (S.cur[ledger] || 0) : S.lastId;
    const r = await S.backend.pull(since, ledger || undefined);
    if (!r.lines || !r.lines.length) break;
    for (const x of r.lines) {
      const h = hex(sha256(enc(String(x.line).trim())));
      if (ledger && S.srvId.has(h) && !S.ledgerOf.has(h)) continue;   // a token's first line = its creation line, already known from the EVOTE ledger
      S.srvId.set(h, x.id); if (ledger) S.ledgerOf.set(h, ledger);
    }
    const res = await addLines(r.lines.map(x => x.line));
    added += res.added; if (ledger) S.cur[ledger] = r.last; else S.lastId = r.last; guard++;
    if (r.lines.length < 400 || guard > 250) break;
  }
  return added;
}
async function syncTokens() {                            // registry + holdings from the server, then the carried token ledgers
  if (!SEP() || S.mode !== 'server') return 0;
  if (nowSec() - S.regAt > 20 && S.backend.assets) {
    try { const r = await S.backend.assets(); S.reg = new Map((r.tokens || []).map(t => [t.id, t])); S.regAt = nowSec(); S.regNew = true; } catch (e) {}
  }
  if (S.key && S.backend.balance) {
    const held = new Set();
    for (const a of new Set([S.key.id, S.key.addr2].filter(Boolean))) { try { const b = await S.backend.balance(a); for (const t of (b.tokens || [])) held.add(t.id); } catch (e) {} }
    S.held = held;
  }
  let added = 0, fresh = false; const want = wantCarry();
  for (const id of [...S.carry]) if (!want.has(id)) dropLedger(id);
  for (const id of want) {
    if (!S.carry.has(id)) {
      S.carry.add(id); fresh = true;
      try { if (await loadSnapshot(id)) S.cur[id] = S.tsnap[id].meta.line_id; }
      catch (e) { delete S.tsnap[id]; S.cur[id] = 0; toast('Token checkpoint refused', 'bad', symOf(id) + ': ' + String(e.message || e) + ' - loading its full history instead.'); }
    }
    try { added += await pullLedger(id); } catch (e) { /* the next sync tries again */ }
  }
  if (added || fresh || S.regNew) replay();              // a newly carried ledger's checkpoint / fresh registry numbers count too
  S.regNew = false;
  return added + (fresh ? 1 : 0);
}
function dropLedger(id) {                                 // stop carrying a token ledger: forget its lines + checkpoint
  S.carry.delete(id); delete S.cur[id]; delete S.tsnap[id];
  const gone = new Set([...S.ledgerOf.entries()].filter(([, l]) => l === id).map(([h]) => h));
  S.lines = S.lines.filter(l => !gone.has(l.hash)); gone.forEach(h => { S.byHash.delete(h); S.ledgerOf.delete(h); S.srvId.delete(h); });
  replay();
}
async function syncNow(quiet) {
  if (S.syncing || !S.backend) return;
  S.syncing = true;
  try {
    let guard = 0, added = await pullLedger('');
    added += await syncTokens();
    // Lines this browser holds that the server never confirmed (e.g. from a mesh peer, or a push that was cut
    // short) are offered to the server again: at most MAX_PUSH per sync, each line once per page load.
    if (S.mode === 'server') {
      const cutoff = nowSec() - 10;
      const again = S.lines.filter(l => !S.srvId.has(l.hash) && !S.bad.has(l.hash) && !S.rePushed.has(l.hash) && l.ts <= cutoff).slice(0, 250);
      if (again.length) {
        again.forEach(l => S.rePushed.add(l.hash));
        try {
          const pr = await S.backend.push(again.map(l => l.line));
          if (pr.accepted && pr.accepted.length) { added += await pullLedger(''); for (const id of S.carry) added += await pullLedger(id); replay(); }
        } catch (e) { /* next sync tries the remaining lines */ }
      }
    }
    S.lastSync = nowSec(); saveLocal();
    if (added) { render(); if (!quiet) Sound.play('tick'); }
    else render();
  } catch (e) { if (!quiet) toast('Sync failed', 'bad', String(e.message || e)); }
  finally { S.syncing = false; }
}
async function adminRound() {
  try {
    const r = await S.backend.admin('ballot_round', { question: $('arQ').value.trim(), options: $('arOpts').value.split('\n').map(x => x.trim()).filter(Boolean), hours: parseInt($('arHours').value, 10) || 0 }, S.ui.adminToken);
    toast('Round opened', 'ok', r.ballot.question); $('arQ').value = ''; $('arOpts').value = ''; syncNow(true);
  } catch (e) { toast('Could not open the round', 'bad', String(e.message || e)); }
}
async function pushLines(lines, label) {
  try {
    const r = await S.backend.push(lines);
    if (r.rejected && r.rejected.length) toast('Partially rejected', 'warn', `${r.accepted.length} accepted, ${r.rejected.length} rejected: ${r.rejected[0].err}`);
    return r;
  } catch (e) { toast('Broadcast failed', 'bad', String(e.message || e)); return null; }
}
async function castVote() {
  if (!S.key) return toast('Wallet locked', 'warn', 'Unlock your wallet first.');
  const opt = S.ui.voteChoice;
  if (!opt) return toast('Pick an option', 'warn', 'Select a ballot option.');
  const hashes = [...S.ui.voteCoins];
  if (!hashes.length) return toast('No coins selected', 'warn', 'Pick at least one coin.');
  const lines = []; let weight = 0;
  for (const hash of hashes) {
    const t = S.st.tokens.get(hash);
    if (!t || t.spent || !isMine(t.owner)) return toast('Coin unavailable', 'bad', short(hash, 6) + ' is not spendable by you.');
    if (t.asset) return toast('Token coins can\'t vote', 'bad', short(hash, 6) + ' is a ' + symOf(t.asset) + ' coin - only EVOTE coins vote.');
    lines.push(signAs(t.owner, 'SIGNED_VOTE', [b64(enc(opt)), hash])); weight += t.amount;
  }
  await addLines(lines, { skipVerify: true }); render(); Sound.play('vote'); Viz.pulse('SIGNED_VOTE');
  toast('Ballot cast', 'ok', `${opt} — ${lines.length} coin(s), ${weight} weight.`);
  const r = await pushLines(lines);
  const acc = new Set((r && r.accepted) || []);
  const bad = lines.filter(l => !acc.has(hex(sha256(enc(l)))));
  if (bad.length) {
    const badH = new Set(bad.map(l => hex(sha256(enc(l)))));
    S.lines = S.lines.filter(l => !badH.has(l.hash)); badH.forEach(h => S.byHash.delete(h)); replay(); render();
    toast(bad.length === lines.length ? 'Vote rejected' : 'Partially rejected', 'bad', `${bad.length} line(s) not accepted.`);
  } else { Mesh.broadcast(lines); S.ui.voteCoins.clear(); syncNow(true); }
}
async function doTransfer(hash, to, hours) {
  const t = S.st.tokens.get(hash);
  if (!S.key || !t || !isMine(t.owner) || t.spent) return toast('Cannot send', 'bad', 'Coin is not spendable by you.');
  if (!isAddr(to)) return toast('Bad address', 'bad', 'Recipient must be a key id or an E2 address.');
  if (to === t.owner) return toast('Same address', 'warn', 'That coin is already at that address.');
  const line = signAs(t.owner, 'SIGNED_TRANSFER', [hash, to, String(t.amount), String(nowSec() + hours * 3600)]);
  await addLines([line], { skipVerify: true }); render(); Sound.play('transfer');
  toast('Coin sent', 'ok', `${short(hash, 6)} → ${nameOf(to)}`);
  const r = await pushLines([line]);
  if (!r || (r.rejected && r.rejected.length && !r.accepted.length)) {
    S.lines = S.lines.filter(l => l.line !== line); S.byHash.delete(hex(sha256(enc(line)))); replay(); render();
    toast('Transfer rejected', 'bad', (r && r.rejected[0] && r.rejected[0].err) || 'network error');
  } else { Mesh.broadcast([line]); syncNow(true); }
}
async function coinBundle(hashes) {
  const prov = await provenance(hashes);
  const coins = hashes.map(h => {
    const t = S.st.tokens.get(h); if (!t) return null;
    return { token_hash: h, amount: t.amount, owner: t.owner, spent: t.spent, lines: prov.get(h) || [] };
  }).filter(Boolean);
  return { format: 'evote-coins', version: 2, exported: new Date().toISOString(), owner: S.key ? S.key.id : null, coins };
}
async function exportCoins(hashes, name) {
  if (!hashes.length) return toast('Nothing selected', 'warn', 'Select at least one coin.');
  download(name || 'evote-coins.json', JSON.stringify(await coinBundle(hashes), null, 2));
  toast('Coins exported', 'ok', `${hashes.length} coin(s) with full provenance.`);
}
async function exportLedger(txt) {
  const lines = await fullLedgerLines();           // the browser may hold only lines after the checkpoint
  if (txt) download('evote-ledger.txt', lines.join('\n'), 'text/plain');
  else download('evote-ledger.json', JSON.stringify({ format: 'evote-ledger', version: 2, exported: new Date().toISOString(), lines }, null, 2));
  toast('Ledger exported', 'ok', `${lines.length} signed lines.`);
}
async function importText(text, push) {
  let lines = [], kind = 'ledger';
  const trimmed = text.trim();
  if (trimmed.startsWith('{')) {
    const j = JSON.parse(trimmed);
    if (j.format === 'evote-coins') { kind = 'coin bundle'; j.coins.forEach(c => lines.push(...c.lines)); }
    else if (j.format === 'evote-voucher') { kind = 'voucher'; lines = j.lines || []; }
    else if (j.lines) lines = j.lines;
    else throw new Error('unrecognised JSON file');
  } else lines = trimmed.split('\n').map(s => s.trim()).filter(Boolean);
  const res = await addLines(lines);
  render();
  toast(kind === 'voucher' ? 'Voucher redeemed' : 'Ledger merged', res.added ? 'ok' : 'info', `${res.added} new line(s), ${res.verified} verified, ${S.bad.size} total rejected.`);
  if (push && res.added) await pushLines(lines);
  return res;
}
async function runSelftest() {
  const st = { sha: hex(sha256(enc('abc'))) === 'ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad', round: false, server: false, client: false, pem: false, pq: false, pqServer: null, ok: false, detail: '' };
  try {
    const k = ED.keyFromSeed(rand(32));
    const msg = enc('evote selftest ' + Date.now());
    const sig = ED.sign(msg, k);
    st.round = ED.verify(msg, sig, k.pub);
    st.pem = !!idToPub(k.id) && hex(idToPub(k.id)) === hex(k.pub);
    let line2 = '';
    try {                                  // post-quantum: sign a v2 line, check it here, and (below) on the server
      pqAttach(k, rand(32)); line2 = makeLine(k, 'PQ_SELFTEST', ['x'], true);
      const i = line2.lastIndexOf('|') + 100, flip = line2.slice(0, i) + (line2[i] === 'A' ? 'B' : 'A') + line2.slice(i + 1);
      const v = parseLine(line2), bad = parseLine(flip);   // one changed character inside the ML-DSA signature
      st.pq = !!v && verifyV2(v) && !!bad && !verifyV2(bad);
    } catch (e) { st.pq = false; }
    if (S.backend && S.boot && S.boot.installed) {
      const r = await S.backend.selftest({ msg: dec(msg), pub: k.id, sig: b64(sig), line2 });
      st.server = !!r.valid; st.pqServer = r.valid2 === undefined ? null : r.valid2;
      st.client = r.serverSig ? ED.verify(enc(r.serverMsg), unb64(r.serverSig), idToPub(r.serverPub)) : st.round;   // a follower has no issuer key to sign with
    } else { st.server = st.round; st.client = st.round; st.detail = 'local round-trip (no server installed yet)'; }
    st.ok = st.sha && st.round && st.server && st.client && st.pem && st.pq && st.pqServer !== false;
    if (!st.detail) st.detail = st.ok ? 'JS Ed25519 cross-checked against libsodium' : 'one or more checks failed';
  } catch (e) { st.detail = String(e.message || e); }
  S.selftest = st; $('ncCrypto').textContent = st.ok ? 'verified' : 'check';
  render();
}

/* ---------------------------------------------------------------- wallet flows */
function walletCreateModal() {
  openModal(`<h3>Create a wallet</h3><p class="muted">A fresh key is generated in this tab: Ed25519 plus a post-quantum ML-DSA-44 key, giving you an E2 address. The passphrase encrypts the file — it never leaves your browser.</p>`,
    `<div class="field"><label class="f">Label</label><input id="nwLabel" placeholder="e.g. ada" value="my wallet"></div>
     <div class="field"><label class="f">Passphrase</label><input id="nwPass" type="password" placeholder="at least 8 characters"></div>
     <div class="field"><label class="f">Repeat passphrase</label><input id="nwPass2" type="password"></div>
     <div class="progress" style="margin-bottom:12px"><i id="nwBar" style="width:0%"></i></div>
     <div class="row"><button class="btn primary" data-act="wallet-create-go" style="flex:1">Generate &amp; encrypt</button>
       <button class="btn ghost" data-act="close-all">Cancel</button></div>
     <div class="tiny faint" style="margin-top:10px">Deriving the key takes a second — that cost is what makes the file expensive to brute-force.</div>`);
}
async function walletCreateGo() {
  const label = $('nwLabel').value.trim() || 'my wallet';
  const p1 = $('nwPass').value, p2 = $('nwPass2').value;
  if (p1.length < 8) return toast('Passphrase too short', 'warn', 'Use at least 8 characters.');
  if (p1 !== p2) return toast('Passphrases differ', 'warn', 'Both fields must match.');
  const btn = document.querySelector('[data-act="wallet-create-go"]'); btn.disabled = true; btn.textContent = 'Deriving key…';
  try {
    const key = pqAttach(ED.keyFromSeed(rand(32)), rand(32));
    const file = await walletEncrypt(key, p1, label, f => { $('nwBar').style.width = (f * 100).toFixed(0) + '%'; });
    S.key = key; S.label = label; S.created = nowSec(); S.pass = p1; S.walletFile = file;
    LS.set('wallet', file); sessionStorage.setItem('evote.pass', p1);
    closeAll(); Sound.play('unlock'); render(); Viz.build();
    toast('Wallet created', 'ok', 'Export the file to keep it safe.', 'Export now', () => download('evote-wallet.json', JSON.stringify(file, null, 2)));
    if (S.boot && S.boot.faucet) setTimeout(() => toast('Test allowance available', 'info', 'Claim 3 coins to try voting and transfers.', 'Claim', claimAllowance), 900);
  } catch (e) { toast('Could not create wallet', 'bad', String(e.message || e)); }
  finally { btn.disabled = false; btn.textContent = 'Generate & encrypt'; }
}
async function walletUnlock(pass) {
  if (!S.walletFile) return toast('No wallet file', 'warn', 'Create or import one first.');
  try {
    const r = await walletDecrypt(S.walletFile, pass, f => setProgress(f));
    S.key = r.key; S.label = r.label || 'my wallet'; S.created = r.created; S.pass = pass;
    sessionStorage.setItem('evote.pass', pass);
    if ((S.walletFile.version | 0) < 3) {           // re-save old v2 files in the fixed v3 format
      const up = await walletEncrypt(r.key, pass, S.label, f => setProgress(f));
      up.created = r.created; S.walletFile = up; LS.set('wallet', up);
      toast('Wallet file upgraded', 'warn', 'Re-saved with the fixed encryption (v3). Export it again and delete old copies.', 'Export now', () => download('evote-wallet.json', JSON.stringify(up, null, 2)));
    }
    setProgress(0); closeAll(); Sound.play('unlock'); render(); Viz.build();
    toast('Wallet unlocked', 'ok', nameOf(S.key.id));
  } catch (e) { setProgress(0); toast('Unlock failed', 'bad', String(e.message || e)); }
}
function walletImportModal() { pickFile('wallet'); }
/* old (v3) wallet -> add an ML-DSA-44 key and an E2 address, re-save as v4. The old key and its coins stay. */
async function walletAddPQ() {
  if (!S.key) return toast('Wallet locked', 'warn', 'Unlock your wallet first.');
  if (S.key.addr2) return toast('Already done', 'info', 'This wallet already has an E2 address.');
  if (!S.pass) return toast('Passphrase needed', 'warn', 'Lock and unlock the wallet once, then try again.');
  try {
    pqAttach(S.key, rand(32));
    const up = await walletEncrypt(S.key, S.pass, S.label, f => setProgress(f));
    up.created = S.created || up.created; S.walletFile = up; LS.set('wallet', up); setProgress(0);
    replay(); render();
    toast('E2 address added', 'ok', 'Your wallet file is now v4. Export it and keep it instead of the old file - the old file does not have the new key.', 'Export now', () => download('evote-wallet.json', JSON.stringify(up, null, 2)));
  } catch (e) { setProgress(0); delete S.key.addr2; delete S.key.pqSk; delete S.key.pqSeed; toast('Could not add the E2 address', 'bad', String(e.message || e)); }
}
/* open "Send coins" with every unspent old-key coin, made out to my own E2 address */
function walletMoveToE2() {
  if (!S.key || !S.key.addr2) return;
  const old = myCoins('unspent').filter(t => t.owner === S.key.id).map(t => t.hash);
  if (!old.length) return toast('Nothing to move', 'info', 'All your coins are already at your E2 address.');
  S.ui.sel = new Set(old); transferModal(old[0]);
  const to = $('btTo'); if (to) { to.value = S.key.addr2; bulkRender(); }
}
async function handleFile(file) {
  const text = await file.text();
  if (S.fileMode === 'wallet') {
    try {
      const j = JSON.parse(text);
      if (j.format !== 'evote-wallet') throw new Error('not an EVOTE wallet file');
      S.walletFile = j; LS.set('wallet', j);
      openModal(`<h3>Unlock imported wallet</h3><p class="muted">${esc(j.label || 'wallet')} · ${esc(short(j.pub, 12))}</p>`,
        `<div class="field"><label class="f">Passphrase</label><input id="impPass" type="password"></div>
         <div class="progress" style="margin-bottom:12px"><i id="impBar" style="width:0%"></i></div>
         <button class="btn primary" style="width:100%" data-act="wallet-import-unlock">Unlock wallet</button>`);
    } catch (e) { toast('Import failed', 'bad', String(e.message || e)); }
  } else {
    try { await importText(text, true); } catch (e) { toast('Import failed', 'bad', String(e.message || e)); }
  }
}
async function claimAllowance() {
  if (!S.key) return toast('No wallet', 'warn', 'Create a wallet first.');
  try {
    const r = await S.backend.claim(S.key.id);
    await addLines(r.lines, { skipVerify: true }); render(); Sound.play('mint');
    toast('Allowance claimed', 'ok', `${r.lines.length} coins minted to your address.`);
    syncNow(true);
  } catch (e) { toast('Claim failed', 'bad', String(e.message || e)); }
}
function receiveModal() {
  if (!S.key) return walletCreateModal();
  openModal(`<h3>Receive coins</h3><p class="muted">Give this address to the admin or to anyone sending you a coin. It is safe to share.</p>`,
    `<label class="f">${S.key.addr2 ? 'Your E2 address (post-quantum)' : 'Your address'}</label><div class="codebox" id="recvAddr">${esc(mainAddr())}</div>
     ${S.key.addr2 ? `<div class="tiny faint" style="margin-top:8px">Old key address (still works, Ed25519 only): <span class="mono">${esc(short(S.key.id, 14))}</span> <button class="btn sm ghost" data-act="copy-addr" data-which="old">copy</button></div>` : ''}
     <div class="row" style="margin-top:12px"><button class="btn primary" data-act="copy-addr" style="flex:1">Copy address</button>
       <button class="btn" data-act="close-all">Done</button></div>
     <div class="tiny faint" style="margin-top:10px">Label: ${esc(S.label)} · ${myCoins('unspent').length} unspent coins held</div>`);
}
function transferModal(hash) {
  const t = S.st.tokens.get(hash); if (!t) return;
  const known = [...new Set([...S.st.tokens.values()].map(x => x.owner))].filter(p => p !== S.key.id);
  openModal(`<h3>Send coin</h3><p class="muted">${esc(short(hash, 14))} · ${t.amount} weight. Ownership moves; the coin stays unspent and can still vote for its new owner.</p>`,
    `<div class="field"><label class="f">Recipient address</label><input id="tfTo" placeholder="base64 PEM public key id">
      <div class="addrbook">${known.slice(0, 10).map(p => `<button data-act="tf-pick" data-pub="${esc(p)}">${esc(nameOf(p))}</button>`).join('')}</div></div>
     <div class="field"><label class="f">Offer expires in (hours)</label><input id="tfHours" type="number" min="1" max="720" value="24"></div>
     <button class="btn primary" style="width:100%" data-act="transfer-go" data-hash="${esc(hash)}">Sign &amp; send</button>`);
}
function voucherModal(hashes) {
  const coins = hashes.map(h => S.st.tokens.get(h)).filter(t => t && isMine(t.owner) && !t.spent);
  if (!coins.length) return toast('Nothing to sign', 'warn', 'Select unspent coins you own.');
  const opts = (S.boot && S.boot.ballot && S.boot.ballot.options) || [];
  openModal(`<h3>Sign offline voucher</h3><p class="muted">Signs ${coins.length} coin(s) now and exports a file. It is <b>not broadcast</b>. Redeem by importing it on any replica — ownership then moves automatically.</p>`,
    `<div class="field"><label class="f">Action</label><select id="voKind"><option value="transfer">Transfer ownership</option><option value="vote">Cast ballot</option></select></div>
     <div id="voTransfer"><div class="field"><label class="f">Recipient address</label><input id="voTo" placeholder="base64 PEM public key id"></div>
       <div class="field"><label class="f">Expires in (hours)</label><input id="voHours" type="number" value="24" min="1" max="720"></div></div>
     <div id="voVote" style="display:none"><div class="field"><label class="f">Option</label><select id="voOpt">${opts.map(o => `<option>${esc(o)}</option>`).join('')}</select></div></div>
     <button class="btn primary" style="width:100%" data-act="voucher-sign" data-hashes="${esc(hashes.join(','))}">Sign &amp; export voucher</button>
     <div class="tiny faint" style="margin-top:10px">Includes the provenance chain so it redeems on a fresh replica. Until redeemed you can still sign a conflicting spend — deliver each voucher once.</div>`);
  $('voKind').addEventListener('change', () => { $('voTransfer').style.display = $('voKind').value === 'transfer' ? '' : 'none'; $('voVote').style.display = $('voKind').value === 'vote' ? '' : 'none'; });
}
async function signVoucher(hashes) {
  if (!S.key) return toast('Wallet locked', 'warn', 'Unlock first.');
  const kind = $('voKind').value, spends = [], prov = new Set();
  const lines = await provenance(hashes);
  let to = '', hrs = 24, opt = '';
  if (kind === 'transfer') {
    to = $('voTo').value.trim();
    if (!isAddr(to)) return toast('Bad address', 'bad', 'Recipient must be a valid key id.');
    hrs = clamp(parseInt($('voHours').value, 10) || 24, 1, 720);
  } else {
    opt = $('voOpt').value;
    if (!opt) return toast('Pick an option', 'warn', 'No ballot option selected.');
  }
  for (const h of hashes) {
    const t = S.st.tokens.get(h); if (!t || t.spent || !isMine(t.owner)) continue;
    (lines.get(h) || []).forEach(l => prov.add(l));
    if (kind === 'transfer') { if (t.owner === to) continue; spends.push(signAs(t.owner, 'SIGNED_TRANSFER', [h, to, String(t.amount), String(nowSec() + hrs * 3600)])); }
    else spends.push(signAs(t.owner, 'SIGNED_VOTE', [b64(enc(opt)), h]));
  }
  if (!spends.length) return toast('Nothing signed', 'warn', 'No spendable coins.');
  download('evote-voucher.json', JSON.stringify({ format: 'evote-voucher', version: 1, kind, created: new Date().toISOString(), signer: mainAddr(), lines: [...prov, ...spends], spends: spends.length, note: 'Not yet broadcast. Import on any replica to redeem.' }, null, 2));
  closeAll(); Sound.play('transfer');
  toast('Voucher exported', 'ok', `${spends.length} spend(s) + provenance. Import to redeem.`);
}
function inspectCoin(hash) {
  const t = S.st.tokens.get(hash); if (!t) return;
  const chain = t.history.map(h => S.byHash.get(h)).filter(Boolean);
  openDrawer('Coin ' + short(hash, 8), `
    <dl class="kv2"><dt>Token</dt><dd>${esc(hash)}</dd><dt>Amount</dt><dd>${t.amount}</dd>
      <dt>Owner</dt><dd>${esc(nameOf(t.owner))}</dd><dt>Issuer</dt><dd>${esc(nameOf(t.issuer))}</dd>
      <dt>State</dt><dd>${t.spent ? 'spent (voted)' : 'unspent'}</dd><dt>Minted</dt><dd>${fmtTime(t.ts)}</dd></dl>
    <div class="row" style="margin:14px 0">
      <button class="btn sm" data-act="export-coin" data-hash="${esc(hash)}">Export this coin</button>
      ${!t.spent && isMine(t.owner) ? `<button class="btn sm" data-act="vote-with" data-hash="${esc(hash)}">Vote with it</button>
      <button class="btn sm ghost" data-act="transfer" data-hash="${esc(hash)}">Send</button>
      <button class="btn sm ghost" data-act="voucher" data-hash="${esc(hash)}">Offline voucher</button>` : ''}</div>
    <label class="f">Provenance chain (${chain.length} lines)</label>
    ${chain.map((l, i) => `<div class="optrow"><span class="badge ${l.type === 'SIGNED_ISSUE' ? 'issue' : l.type === 'SIGNED_VOTE' ? 'vote' : 'transfer'}">${i + 1}</span>
      <div style="flex:1;min-width:0"><b style="font-size:12px">${esc(l.type.replace('SIGNED_', ''))}</b><div class="tiny faint mono">${esc(nameOf(l.pub))} · ${ago(l.ts)}</div></div>
      <button class="btn sm ghost" data-act="inspect" data-hash="${esc(l.hash)}">View</button></div>`).join('')}`);
}
function inspectLine(hash) {
  const l = S.byHash.get(hash); if (!l) return;
  let payload = '';
  if (l.type === 'SIGNED_VOTE') { try { payload = dec(unb64(l.p[5])); } catch (e) { payload = '(undecodable)'; } }
  openDrawer(l.type.replace('SIGNED_', '') + ' line', `
    <dl class="kv2"><dt>Type</dt><dd>${esc(l.type)}</dd><dt>Signer</dt><dd>${esc(nameOf(l.pub))}</dd>
      <dt>Timestamp</dt><dd>${fmtTime(l.ts)}</dd><dt>Nonce</dt><dd>${esc(l.nonce)}</dd>
      ${payload ? `<dt>Choice</dt><dd>${esc(payload)}</dd>` : ''}
      ${l.p[5] ? `<dt>Token</dt><dd>${esc(l.p[5])}</dd>` : ''}
      ${l.p[6] ? `<dt>Counterparty</dt><dd>${esc(l.p[6].length > 64 ? nameOf(l.p[6]) : l.p[6])}</dd>` : ''}
      <dt>Signature</dt><dd>${S.bad.has(l.hash) ? 'INVALID' : 'Ed25519 · verified'}</dd><dt>Hash</dt><dd>${esc(l.hash)}</dd></dl>
    <label class="f" style="margin-top:14px">Raw wire line</label><div class="codebox">${esc(l.line)}</div>
    <div class="row" style="margin-top:12px"><button class="btn sm" data-act="copy-line" data-hash="${esc(l.hash)}">Copy line</button>
      <button class="btn sm ghost" data-act="reverify" data-hash="${esc(l.hash)}">Re-verify signature</button></div>`);
}

/* ---------------------------------------------------------------- admin flows */
async function adminUnlock() {
  const tok = $('adminTok').value.trim();
  if (!tok) return toast('Token required', 'warn', 'Enter the admin token.');
  try {
    const a = await S.backend.admin('state', {}, tok);
    S.ui.adminToken = tok; S.ui.admin = a; render(); Sound.play('unlock');
    toast('Admin unlocked', 'ok', 'Treasury controls available.');
  } catch (e) { toast('Admin rejected', 'bad', String(e.message || e)); }
}
async function adminRefresh() {
  if (!S.ui.adminToken) return;
  try { S.ui.admin = await S.backend.admin('state', {}, S.ui.adminToken); render(); } catch (e) { toast('Refresh failed', 'bad', String(e.message || e)); }
}
async function adminMint() {
  const to = $('mintTo').value.trim(), count = parseInt($('mintCount').value, 10) || 1, amount = parseInt($('mintAmount').value, 10) || 1;
  const label = $('mintLabel').value.trim();
  try {
    const r = await S.backend.admin('issue', { to, count, amount, label }, S.ui.adminToken);
    await addLines(r.lines, { skipVerify: true });
    Sound.play('mint'); Viz.pulse('SIGNED_ISSUE'); render();
    if (r.requested && r.lines.length < r.requested) toast('Partly minted', 'warn', `${r.lines.length} of ${r.requested} coin(s) stored → ${nameOf(to)}`);
    else toast('Minted', 'ok', `${r.lines.length} coin(s) → ${nameOf(to)}`);
    Mesh.broadcast(r.lines); adminRefresh(); syncNow(true);
  } catch (e) { toast('Mint failed', 'bad', String(e.message || e)); }
}
async function adminSaveBallot() {
  const opts = [...document.querySelectorAll('[data-act="bal-opt"]')].map(i => i.value.trim()).filter(Boolean);
  try {
    const r = await S.backend.admin('ballot', { question: $('balQ').value.trim(), options: opts, closed: $('balClosed').checked }, S.ui.adminToken);
    S.boot.ballot = r.ballot; replay(); render(); adminRefresh();
    toast('Ballot saved', 'ok', `${opts.length} options · ${r.ballot.closed ? 'closed' : 'open'}`);
  } catch (e) { toast('Save failed', 'bad', String(e.message || e)); }
}

/* ---------------------------------------------------------------- WebRTC mesh */
const Mesh = {
  async join() {
    if (S.mode !== 'server') return toast('Mesh unavailable', 'warn', 'WebRTC signalling needs the PHP backend.');
    const room = $('meshRoom').value.trim(); if (!room) return toast('Room required', 'warn', 'Name a room to join.');
    try {
      const ice = await S.backend.sig({ op: 'ice' });
      S.mesh.ice = ice.iceServers || [];
      S.mesh.room = room; S.mesh.joined = true; S.mesh.since = 0;
      this.send('', 'presence'); render();
      toast('Joined room', 'ok', `${room} · ${S.mesh.ice.length} ICE server(s)`);
    } catch (e) { toast('Join failed', 'bad', String(e.message || e)); }
  },
  leave() {
    for (const [id] of S.mesh.pcs) this.drop(id);
    S.mesh.joined = false; S.mesh.peers.clear(); render();
    toast('Left room', 'info', 'WebRTC mesh disconnected.');
  },
  send(target, kind, payload) {
    if (!S.mesh.joined) return;
    S.backend.sig({ op: 'push', room: S.mesh.room, sender: S.mesh.myId, target, kind, payload: payload || {} }).catch(() => {});
  },
  learn(peer) {
    if (!peer || peer === S.mesh.myId || S.mesh.peers.has(peer)) return;
    S.mesh.peers.set(peer, { state: 'negotiating', rx: 0, tx: 0 });
    this.send(peer, 'presence');
    if (S.mesh.myId < peer) this.attach(peer, this.pc(peer).createDataChannel('gossip', { ordered: true }));
    render();
  },
  pc(peer) {
    if (S.mesh.pcs.has(peer)) return S.mesh.pcs.get(peer);
    const pc = new RTCPeerConnection({ iceServers: S.mesh.ice });
    S.mesh.pcs.set(peer, pc); S.mesh.making.set(peer, false); S.mesh.ignore.set(peer, false);
    pc.onicecandidate = e => { if (e.candidate) this.send(peer, 'candidate', { candidate: e.candidate }); };
    pc.ondatachannel = e => this.attach(peer, e.channel);
    pc.onnegotiationneeded = async () => {
      try { S.mesh.making.set(peer, true); await pc.setLocalDescription(); this.send(peer, 'offer', { sdp: pc.localDescription }); }
      catch (err) {} finally { S.mesh.making.set(peer, false); }
    };
    pc.onconnectionstatechange = () => {
      const p = S.mesh.peers.get(peer); if (p) { p.state = pc.connectionState; render(); }
      if (pc.connectionState === 'failed' || pc.connectionState === 'closed') this.drop(peer);
    };
    return pc;
  },
  drop(peer) {
    try { const pc = S.mesh.pcs.get(peer); if (pc) pc.close(); } catch (e) {}
    S.mesh.pcs.delete(peer); S.mesh.chans.delete(peer); S.mesh.authed.delete(peer);
    S.mesh.making.delete(peer); S.mesh.ignore.delete(peer); S.mesh.buf.delete(peer); S.mesh.peers.delete(peer);
    render();
  },
  attach(peer, ch) {
    S.mesh.chans.set(peer, ch);
    ch.onopen = () => {
      const p = S.mesh.peers.get(peer); if (p) p.state = 'open';
      if (S.key) { const hello = makeLine(S.key, 'HELLO', []); ch.send(JSON.stringify({ t: 'HELLO', line: hello })); }
      else ch.send(JSON.stringify({ t: 'ANON' }));
      render();
    };
    ch.onclose = () => { S.mesh.authed.delete(peer); S.mesh.chans.delete(peer); render(); };
    ch.onmessage = async ev => {
      let m; try { m = JSON.parse(ev.data); } catch (e) { return; }
      const p = S.mesh.peers.get(peer) || { rx: 0, tx: 0 };
      if (m.t === 'HELLO') {
        const v = parseLine(m.line || '');
        if (v && v.type === 'HELLO' && Math.abs(nowSec() - v.ts) < 300 && verifyParsed(v)) {
          S.mesh.authed.set(peer, v.pub); Sound.play('peer');
          ch.send(JSON.stringify({ t: 'SYNC', lines: S.lines.slice(-400).map(l => l.line) }));
          toast('Peer authenticated', 'ok', short(v.pub, 8));
        } else { ch.close(); }
        render(); return;
      }
      if (m.t === 'ANON') { ch.send(JSON.stringify({ t: 'SYNC', lines: S.lines.slice(-400).map(l => l.line) })); return; }
      if (m.t === 'SYNC' && Array.isArray(m.lines)) {
        p.rx += m.lines.length; S.mesh.rx += m.lines.length;
        const res = await addLines(m.lines);
        if (res.added) { render(); syncNow(true); }
      }
    };
  },
  broadcast(lines) {
    for (const [id, ch] of S.mesh.chans) {
      if (ch.readyState !== 'open') continue;
      for (let i = 0; i < lines.length; i += 40) {
        try { ch.send(JSON.stringify({ t: 'SYNC', lines: lines.slice(i, i + 40) })); S.mesh.tx += Math.min(40, lines.length - i); } catch (e) {}
      }
      const p = S.mesh.peers.get(id); if (p) p.tx += lines.length;
    }
  },
  async handle(m) {
    const peer = m.sender;
    if (m.kind === 'presence') { this.learn(peer); return; }
    this.learn(peer);
    const pc = this.pc(peer), polite = S.mesh.myId > peer;
    try {
      if (m.kind === 'offer') {
        const collision = S.mesh.making.get(peer) || pc.signalingState !== 'stable';
        S.mesh.ignore.set(peer, !polite && collision);
        if (S.mesh.ignore.get(peer)) return;
        await pc.setRemoteDescription(m.payload.sdp);
        await this.flush(peer, pc);
        await pc.setLocalDescription();
        this.send(peer, 'answer', { sdp: pc.localDescription });
      } else if (m.kind === 'answer') {
        if (pc.signalingState === 'have-local-offer') { await pc.setRemoteDescription(m.payload.sdp); await this.flush(peer, pc); }
      } else if (m.kind === 'candidate') {
        if (pc.remoteDescription) { try { await pc.addIceCandidate(m.payload.candidate); } catch (e) {} }
        else { const b = S.mesh.buf.get(peer) || []; b.push(m.payload.candidate); S.mesh.buf.set(peer, b); }
      }
    } catch (e) {}
  },
  async flush(peer, pc) { const b = S.mesh.buf.get(peer) || []; S.mesh.buf.set(peer, []); for (const c of b) { try { await pc.addIceCandidate(c); } catch (e) {} } },
  async poll() {
    if (!S.mesh.joined || S.mesh.polling) return;
    S.mesh.polling = true;
    try {
      const r = await S.backend.sig({ op: 'poll', room: S.mesh.room, sender: S.mesh.myId, since: S.mesh.since });
      for (const m of (r.msgs || [])) { S.mesh.since = Math.max(S.mesh.since, m.id); await this.handle(m); }
    } catch (e) {} finally { S.mesh.polling = false; }
  }
};

/* ---------------------------------------------------------------- install / onboarding */
function installModal() {
  const b = (S.boot && S.boot.ballot) || { question: 'Community Treasury — Season 4 allocation', options: ['Developer grants', 'Infrastructure & relays', 'Education & docs', 'Reserve / rainy day'] };
  openModal(`<h3>Install this treasury</h3><p class="muted">First run: this creates the issuer key and the admin token. Whoever completes this screen owns the admin area — do it now.</p>`,
    `<div class="field"><label class="f">Admin token (min 8 chars)</label><input id="inTok" type="password" placeholder="keep this secret"></div>
     ${S.boot && S.boot.installGuard ? '<div class="field"><label class="f">Install key</label><input id="inKey" type="password"></div>' : ''}
     <div class="field"><label class="f">Ballot question</label><input id="inQ" value="${esc(b.question)}"></div>
     <div class="field"><label class="f">Options (one per line)</label><textarea id="inOpts" rows="4">${esc(b.options.join('\n'))}</textarea></div>
     <label class="switch" style="margin-bottom:14px"><input type="checkbox" id="inSeed" checked><span class="tr"></span>Seed demo voters &amp; ballots</label>
     <button class="btn primary" style="width:100%" data-act="install-go">Create treasury &amp; launch</button>
     <h4 style="margin:18px 0 6px">…or follow an existing EVOTE site</h4>
     <p class="tiny muted">This site then keeps a checked copy of that site's ledger (no new coins, no admin here) and can take over if it goes down.</p>
     <div class="field"><label class="f">Main site address</label><input id="inFollow" placeholder="https://evote.example.org/index.php"></div>
     <button class="btn" style="width:100%" data-act="install-follow">Follow that site</button>`);
}
async function installFollow() {
  const url = $('inFollow').value.trim(); const btn = document.querySelector('[data-act="install-follow"]');
  if (!url) { toast('Main site address', 'bad', 'Type the main EVOTE site\'s address first.'); return; }
  btn.disabled = true; btn.textContent = 'Connecting…';
  try {
    const r = await S.backend.install({ follow: url, installKey: $('inKey') ? $('inKey').value : '' });
    closeAll(); toast('Following ' + url, 'ok', `${(r.follow && r.follow.lines) || 0} lines copied and checked so far.`);
    await boot(true); onboarding();
  } catch (e) { toast('Could not follow that site', 'bad', String(e.message || e)); btn.disabled = false; btn.textContent = 'Follow that site'; }
}
function followAgo(ts) { return ts ? ago(ts) : 'never'; }
async function followModal() {
  let f = null; try { f = await S.backend.follow(true); } catch (e) { toast('Follower status', 'bad', String(e.message || e)); return; }
  if (S.boot) S.boot.follow = f.follower ? f : null;
  openModal(`<h3>Follower status</h3><p class="muted">This site keeps its own copy of <span class="mono">${esc(f.following)}</span>. Each line is checked here with the same rules, and at every signed checkpoint of the main site the whole state is recomputed and compared.</p>`,
    `<dl class="kv2">
      <dt>lines here</dt><dd>${esc(f.lines)}${f.main_lines != null ? ` of ${esc(f.main_lines)} on the main site` : ''}</dd>
      <dt>last pull</dt><dd>${esc(followAgo(f.last_ok))}${f.error ? ` - <span style="color:var(--red)">${esc(f.error)}</span>` : ''}</dd>
      <dt>checkpoints matched</dt><dd>${esc(f.checkpoints_matched)}${f.checkpoint_matched ? ` (latest at line ${esc(f.checkpoint_matched)})` : ''}</dd>
      <dt>state</dt><dd>${f.alarm ? `<span style="color:var(--red)">stopped: ${esc(f.alarm.err)}</span>` : 'in agreement with the main site'}</dd></dl>
     <h4 style="margin:16px 0 6px">Take over (main site gone for good)</h4>
     <p class="tiny muted">Paste the main site's issuer key (the line starting with SEED in evote-data/issuer-key.php on the main site) and choose an admin token. This site then becomes the main site. Only do this if the old main site stays switched off.</p>
     <div class="field"><label class="f">Issuer key</label><input id="fpKey" type="password" placeholder="the SEED line, or the whole file"></div>
     <div class="field"><label class="f">New admin token (min 8 chars)</label><input id="fpTok" type="password"></div>
     <button class="btn" style="width:100%" data-act="follow-promote">Make this the main site</button>`);
}
async function followPromote() {
  const btn = document.querySelector('[data-act="follow-promote"]'); btn.disabled = true; btn.textContent = 'Checking the key…';
  try {
    const r = await S.backend.promote({ key: $('fpKey').value, token: $('fpTok').value });
    S.ui.adminToken = $('fpTok').value; closeAll(); toast('This is now the main site', 'ok', r.note || '');
    await boot(true);
  } catch (e) { toast('Take over refused', 'bad', String(e.message || e)); btn.disabled = false; btn.textContent = 'Make this the main site'; }
}
async function installGo() {
  const token = $('inTok').value;
  const opts = $('inOpts').value.split('\n').map(s => s.trim()).filter(Boolean);
  const btn = document.querySelector('[data-act="install-go"]'); btn.disabled = true; btn.textContent = 'Creating issuer key…';
  try {
    const r = await S.backend.install({ token, question: $('inQ').value.trim(), options: opts, seed: $('inSeed').checked, installKey: $('inKey') ? $('inKey').value : '' });
    S.ui.adminToken = token;
    closeAll(); toast('Treasury created', 'ok', `${r.seeded || 0} demo lines seeded.`);
    await boot(true); onboarding();
  } catch (e) { toast('Install failed', 'bad', String(e.message || e)); btn.disabled = false; btn.textContent = 'Create treasury & launch'; }
}
function onboarding() {
  if (S.key) return;
  openModal(`<h3>Welcome to the console</h3><p class="muted">The ledger is public and already loaded. To hold coins and vote you need a wallet — it is generated here, in your browser, and never sent to the server.</p>`,
    `<div class="row" style="gap:10px">
      <button class="btn primary" style="flex:1" data-act="wallet-create">Create a wallet</button>
      <button class="btn" style="flex:1" data-act="wallet-import">Import wallet file</button></div>
     <button class="btn ghost" style="width:100%;margin-top:10px" data-act="close-all">Explore read-only first</button>
     <div class="tiny faint" style="margin-top:12px">Read-only mode still verifies every signature, lists the ledger and shows live results.</div>`);
}

/* ---------------------------------------------------------------- boot */
async function boot(keepWallet) {
  let backend = ServerBackend(), info = null;
  try { info = await backend.boot(); if (!info || info.ok !== true) throw new Error('bad boot'); }
  catch (e) { backend = LocalBackend(); info = await backend.boot(); }
  S.backend = backend; S.boot = info; S.mode = info.mode === 'server' ? 'server' : 'local';
  $('dotMode').className = 'dot ' + (S.mode === 'server' ? 'live' : 'warn');
  $('txtMode').textContent = S.mode === 'server' ? 'bulletin board' : 'local vault';
  if (!keepWallet) { S.lines = []; S.byHash.clear(); S.lastId = 0; }
  if (info.installed && !S.deferSync) await syncNow(true);
  render();
  return info;
}
async function init() {
  loadPrefs(); applyPrefs();
  S.walletFile = LS.get('wallet', null);
  const cached = LS.get('lines', []); S.verified = new Set(LS.get('verified', []));
  if (cached.length) { for (const raw of cached) { const v = parseLine(raw); if (v) { S.byHash.set(v.hash, v); S.lines.push(v); } } }
  for (const [h, id] of LS.get('srvIds', [])) S.srvId.set(h, id);
  for (const [h, l] of LS.get('ledgerOf', [])) S.ledgerOf.set(h, l);
  // A truncated cache is missing the oldest lines (issues of older coins), so pulling only from
  // lastId would leave those coins invisible after a reload. Re-pull the full ledger instead.
  S.lastId = LS.get('linesTrunc', false) ? 0 : LS.get('lastId', 0);
  Viz.init();
  S.deferSync = true;                           // first sync waits until we know where to start from
  const info = await boot(true);
  S.deferSync = false;
  const epoch = (info && info.ledgers && info.ledgers.epoch) || 0;
  if (epoch !== LS.get('ledgerEpoch', 0)) {       // the server moved to one ledger per token (or was reset): its line numbers start over here
    // keep the lines the server never confirmed (signed here, not on the server yet): they are offered to it again
    const mine = S.lines.filter(l => !S.srvId.has(l.hash));
    S.lines = mine; S.byHash = new Map(mine.map(l => [l.hash, l])); S.srvId.clear(); S.ledgerOf.clear(); S.lastId = 0; S.cur = {}; S.tsnap = {}; S.carry.clear();
    for (const k of Object.keys(localStorage)) if (k.startsWith('evote.snapCount')) localStorage.removeItem(k);
    LS.set('ledgerEpoch', epoch); LS.del('srvIds'); LS.del('ledgerOf'); LS.set('lastId', 0); LS.set('curs', {});
  }
  if (info && info.checkpoint && S.backend.snapshot) {
    try {
      if (await loadSnapshot()) {               // trimmed start: checkpoint state + only the lines after it
        const mine = S.lines.filter(l => !S.srvId.has(l.hash));   // lines the server never confirmed stay (they are offered again)
        S.lines = mine; S.byHash = new Map(mine.map(l => [l.hash, l])); S.srvId.clear(); S.ledgerOf.clear(); S.cur = {}; S.tsnap = {}; S.carry.clear();
        S.lastId = S.snap.meta.line_id;
      }
    } catch (e) { S.snap = null; S.lastId = 0; toast('Checkpoint refused', 'bad', String(e.message || e) + ' - loading the full history instead.'); }
  }
  if (info && info.installed) await syncNow(true);
  replay(); render();
  const saved = sessionStorage.getItem('evote.pass');
  if (S.walletFile && saved) { try { await walletUnlock(saved); } catch (e) {} }
  await runSelftest();
  if (!info.installed) installModal(); else if (!S.key) onboarding();
  hashLink();
  setInterval(() => { if (S.prefs.autoSync && S.boot && S.boot.installed) syncNow(true); }, Math.max(2, S.prefs.syncSec) * 1000);
  setInterval(() => Mesh.poll(), 1300);
  setInterval(() => { if (S.mesh.joined) Mesh.send('', 'presence'); }, 25000);
  setInterval(() => { if (S.lastSync) $('ncSync').textContent = ago(S.lastSync); }, 5000);
  const obs = new IntersectionObserver(es => {
    es.forEach(e => { if (e.isIntersecting) { S.ui.section = e.target.id; document.querySelectorAll('[data-nav]').forEach(a => a.classList.toggle('active', a.dataset.nav === e.target.id)); } });
  }, { rootMargin: '-25% 0px -65% 0px' });
  document.querySelectorAll('main section').forEach(s => obs.observe(s));
}
/* index.php#rawtx=<url-encoded line(s)>  or  #voucher=<url-encoded voucher JSON>
   fills the Sneakernet box. A fragment never reaches the server, so signed lines stay out of logs. */
function hashLink() {
  const m = /^#(rawtx|voucher)=(.+)$/s.exec(location.hash || '');
  if (!m) return;
  let text = '';
  try { text = decodeURIComponent(m[2]).trim(); } catch (e) { return toast('Bad link', 'bad', 'The transaction in this link is damaged.'); }
  history.replaceState(null, '', location.pathname + location.search);
  const box = $('pasteBox'); if (!box || !text) return;
  box.value = text;
  window.scrollTo({ top: box.getBoundingClientRect().top + window.scrollY - 140, behavior: 'smooth' });
  toast(m[1] === 'voucher' ? 'Voucher loaded from link' : 'Transaction loaded from link', 'info', 'Check it in the Sneakernet box, then merge.', 'Verify & merge', async () => {
    try { await importText(box.value.trim(), true); box.value = ''; } catch (err) { toast('Merge failed', 'bad', String(err.message || err)); }
  });
}
function applyPrefs() {
  document.documentElement.dataset.theme = S.prefs.theme;
  document.documentElement.dataset.density = S.prefs.density;
  document.documentElement.dataset.motion = S.prefs.motion ? 'on' : 'off';
  const b = $('btnSound'); if (b) { b.classList.toggle('on', S.prefs.sound); b.title = S.prefs.sound ? 'Sound on — click to mute' : 'Sound muted — click to enable'; }
  const v = S.prefs.viz;
  const set = (id, val, txt) => { const e = $(id); if (e) e.value = val; const t = $(txt); if (t) t.textContent = null; };
  if ($('vSpeed')) { $('vSpeed').value = v.speed * 10; $('vSpeedV').textContent = v.speed.toFixed(1) + '×'; }
  if ($('vGlow')) { $('vGlow').value = v.glow * 10; $('vGlowV').textContent = Math.round(v.glow * 100) + '%'; }
  if ($('vParts')) { $('vParts').value = v.particles * 10; $('vPartsV').textContent = v.particles.toFixed(1) + '×'; }
  if ($('vOrbit')) { $('vOrbit').value = v.orbit * 10; $('vOrbitV').textContent = Math.round(v.orbit * 100) + '%'; }
  if ($('vTrail')) { $('vTrail').value = v.trails * 20; $('vTrailV').textContent = Math.round(v.trails * 100) + '%'; }
  if ($('vScale')) { $('vScale').value = v.scale * 10; $('vScaleV').textContent = v.scale.toFixed(1) + '×'; }
  if ($('vGrid')) $('vGrid').checked = v.grid;
  if ($('vMotion')) $('vMotion').checked = S.prefs.motion;
  if ($('vTheme')) $('vTheme').value = S.prefs.theme;
}

/* ---------------------------------------------------------------- events */
document.addEventListener('input', e => { if (e.target && e.target.id === 'tkCap') tkFeeNote(); });
document.addEventListener('click', async e => {
  const nav = e.target.closest('[data-nav]');
  if (nav) { e.preventDefault(); const t = document.getElementById(nav.dataset.nav); if (t) window.scrollTo({ top: t.offsetTop - 74, behavior: S.prefs.motion ? 'smooth' : 'auto' }); return; }
  const f = e.target.closest('[data-filter]');
  if (f) { S.ui.coinFilter = f.dataset.filter; document.querySelectorAll('[data-filter]').forEach(c => c.classList.toggle('on', c === f)); S.ui.sel.clear(); render(); return; }
  const lf = e.target.closest('[data-lfilter]');
  if (lf) { S.ui.lfilter = lf.dataset.lfilter; document.querySelectorAll('[data-lfilter]').forEach(c => c.classList.toggle('on', c === lf)); S.ui.llimit = 120; render(); return; }
  const t = e.target.closest('[data-act]'); if (!t) return;
  const act = t.dataset.act, hash = t.dataset.hash;
  if (act !== 'coin-sel') Sound.ready();
  switch (act) {
    case 'close-all': closeAll(); break;
    case 'sound': S.prefs.sound = !S.prefs.sound; savePrefs(); applyPrefs(); if (S.prefs.sound) Sound.play('tick'); render(); break;
    case 'theme': { const order = ['midnight', 'ember', 'chlorophyll']; S.prefs.theme = order[(order.indexOf(S.prefs.theme) + 1) % 3]; savePrefs(); applyPrefs(); render(); break; }
    case 'goto-admin': window.scrollTo({ top: $('admin').offsetTop - 74, behavior: 'smooth' }); break;
    case 'goto-vault': window.scrollTo({ top: $('vault').offsetTop - 74, behavior: 'smooth' }); break;
    case 'goto-ballot': case 'quick-vote': window.scrollTo({ top: $('ballot').offsetTop - 74, behavior: 'smooth' }); break;
    case 'sync-now': await syncNow(); toast('Synced', 'info', `${S.lines.length} lines in replica.`); break;
    case 'viz-export': Viz.exportPNG(); break;
    case 'viz-reset': S.prefs.viz = { speed: 1, glow: 1, particles: 1, orbit: 1, trails: .5, scale: 1, grid: true }; savePrefs(); applyPrefs(); break;
    case 'viz-random': S.prefs.viz = { speed: +(Math.random() * 2.4 + .2).toFixed(1), glow: +(Math.random() * 1.8).toFixed(1), particles: +(Math.random() * 2.5 + .3).toFixed(1), orbit: +(Math.random() * .8 + .6).toFixed(2), trails: +Math.random().toFixed(2), scale: +(Math.random() * 1.2 + .6).toFixed(1), grid: Math.random() < .6 }; savePrefs(); applyPrefs(); Viz.build(); break;
    case 'claim': await claimAllowance(); break;
    case 'receive': receiveModal(); break;
    case 'tk-refresh': await syncNow(); render(); break;
    case 'tk-mode': tkFeeNote(); break;
    case 'tk-create': await createToken(); break;
    case 'tk-mint': await mintToken(); break;
    case 'tk-send': tokenSendModal(t.dataset.id); break;
    case 'tk-send-go': await sendToken(t.dataset.id); break;
    case 'tk-voucher-go': await tokenVoucher(t.dataset.id); break;
    case 'tk-view': tokenDetail(t.dataset.id); break;
    case 'tk-carry': { const c = new Set(S.prefs.carry || []); if (t.checked) c.add(t.dataset.id); else { c.delete(t.dataset.id); }
      S.prefs.carry = [...c]; savePrefs(); await syncNow(true); render(); break; }
    case 'tk-delist': { const on = t.dataset.on === '1';
      if (on && !confirm('Delist this token? Its coins stop moving now, and its whole ledger is removed after the grace period (' + (((S.ui.admin || {}).delistDays) ?? 7) + ' days). Holders lose those coins.')) break;
      try { await S.backend.admin('token_delist', { asset: t.dataset.id, on }, S.ui.adminToken); S.regAt = 0; await syncNow(true); await adminRefresh(); toast(on ? 'Delisted' : 'Taken back', on ? 'warn' : 'ok', symOf(t.dataset.id)); }
      catch (e) { toast('Delist', 'bad', String(e.message || e)); } break; }
    case 'tk-delist-days': { try { const r = await S.backend.admin('delist_days', { days: parseInt($('tkDelistDays').value, 10) }, S.ui.adminToken); S.regAt = 0; await adminRefresh(); toast('Saved', 'ok', 'Delisted tokens are removed ' + r.days + ' day(s) after delisting.'); }
      catch (e) { toast('Delist days', 'bad', String(e.message || e)); } break; }
    case 'tk-freeze': { try { await S.backend.admin('token_freeze', { asset: t.dataset.id, frozen: t.dataset.frozen === '1' }, S.ui.adminToken); S.regAt = 0; await syncNow(true); await adminRefresh(); toast(t.dataset.frozen === '1' ? 'Token frozen' : 'Token unfrozen', 'ok', symOf(t.dataset.id)); } catch (err) { toast('Failed', 'bad', String(err.message || err)); } break; }
    case 'tk-settings': { const modes = ['pct', 'flat'].filter(m => $('tkAdm_' + m).checked);
      try { await S.backend.admin('token_settings', { pct: parseInt($('tkAdmPct').value, 10), flat: parseInt($('tkAdmFlat').value, 10), modes }, S.ui.adminToken); S.boot = await S.backend.boot(); await adminRefresh(); toast('Token fees saved', 'ok', ''); } catch (err) { toast('Failed', 'bad', String(err.message || err)); } break; }
    case 'tk-tsend': { const to = prompt('Send this treasury coin to which address?', S.key ? mainAddr() : ''); if (!to) break;
      try { const r = await S.backend.admin('treasury_send', { coin: t.dataset.hash, to: to.trim() }, S.ui.adminToken); if (!r.ok) throw new Error((r.rejected && r.rejected[0] && r.rejected[0].err) || 'refused'); await syncNow(true); await adminRefresh(); toast('Sent', 'ok', short(t.dataset.hash, 6) + ' → ' + nameOf(to.trim())); } catch (err) { toast('Failed', 'bad', String(err.message || err)); } break; }
    case 'copy-addr': if (S.key) { navigator.clipboard.writeText(t.dataset.which === 'old' ? S.key.id : mainAddr()).then(() => toast('Address copied', 'ok', 'Paste it to the sender or admin.')); } break;
    case 'copy-line': { const l = S.byHash.get(hash); if (l) navigator.clipboard.writeText(l.line).then(() => toast('Line copied', 'ok', 'Paste it into any replica.')); break; }
    case 'reverify': { const l = S.byHash.get(hash); if (l) { const ok = verifyParsed(l); if (ok) { S.verified.add(hash); S.bad.delete(hash); } else S.bad.add(hash); replay(); render(); toast(ok ? 'Signature valid' : 'Signature INVALID', ok ? 'ok' : 'bad', short(hash, 8)); } break; }
    case 'inspect': inspectLine(hash); break;
    case 'inspect-coin': if (!e.target.closest('input,button')) inspectCoin(hash); break;
    case 'coin-sel': { e.stopPropagation(); if (t.checked) S.ui.sel.add(hash); else S.ui.sel.delete(hash); render(); break; }
    case 'coin-select-all': { const list = coinList(); if (t.checked) list.forEach(c => S.ui.sel.add(c.hash)); else S.ui.sel.clear(); render(); break; }
    case 'clear-sel': S.ui.sel.clear(); render(); break;
    case 'export-selected': exportCoins([...S.ui.sel], 'evote-coins-selected.json'); break;
    case 'export-coin': e.stopPropagation(); exportCoins([hash], 'evote-coin-' + hash.slice(0, 8) + '.json'); break;
    case 'export-coins-all': exportCoins(myCoins('all').map(c => c.hash), 'evote-coins-all.json'); break;
        case 'vote-coin': if (t.checked) S.ui.voteCoins.add(hash); else S.ui.voteCoins.delete(hash); render(); break;
    case 'vote-select-all': myCoins('unspent').forEach(c => S.ui.voteCoins.add(c.hash)); render(); break;
    case 'vote-select-none': S.ui.voteCoins.clear(); render(); break;
    case 'vote-add-one': { const next = myCoins('unspent').find(c => !S.ui.voteCoins.has(c.hash));
      if (!next) { toast('No more coins', 'warn', 'All unspent coins already selected. Claim or mint more.'); break; }
      S.ui.voteCoins.add(next.hash); render(); break; }
    case 'vote-selected': S.ui.voteCoins = new Set([...S.ui.sel]); window.scrollTo({ top: $('ballot').offsetTop - 74, behavior: 'smooth' }); render(); toast('Coins loaded', 'info', `${S.ui.voteCoins.size} coin(s) ready to vote.`); break;
    case 'vote-with': S.ui.voteCoins = new Set([hash]); window.scrollTo({ top: $('ballot').offsetTop - 74, behavior: 'smooth' }); render(); break;
    case 'voucher': voucherModal([hash]); break;
    case 'voucher-selected': voucherModal([...S.ui.sel]); break;
    case 'voucher-sign': signVoucher(t.dataset.hashes.split(',')); break;
    case 'transfer': e.stopPropagation(); transferModal(hash); break;
    case 'tf-pick': $('tfTo').value = t.dataset.pub; break;
    case 'transfer-go': { const to = $('tfTo').value.trim(), hrs = clamp(parseInt($('tfHours').value, 10) || 24, 1, 720); closeAll(); await doTransfer(hash, to, hrs); break; }
    case 'pick-option': S.ui.voteChoice = t.dataset.opt; render(); break;
    case 'cast-vote': await castVote(); break;
    case 'round-vote': await roundVote(t.dataset.id); break;
    case 'round-open': await roundOpen(); break;
    case 'round-close': await roundClose(t.dataset.id); break;
    case 'admin-round': await adminRound(); break;
    case 'export-tally': { const tt = tally(); download('evote-results.csv', 'option,weight,coins,percent\n' + tt.rows.map(r => `"${r.name.replace(/"/g, '""')}",${r.weight},${r.count},${r.pct.toFixed(2)}`).join('\n'), 'text/csv'); toast('Results exported', 'ok', 'CSV saved.'); break; }
    case 'export-ledger': exportLedger(false); break;
    case 'export-ledger-txt': exportLedger(true); break;
    case 'export-all': { download('evote-everything.json', JSON.stringify({ format: 'evote-bundle', version: 2, exported: new Date().toISOString(), wallet: S.walletFile, ledger: await fullLedgerLines(), coins: await coinBundle(myCoins('all').map(c => c.hash)) }, null, 2)); toast('Everything exported', 'ok', 'Wallet file + ledger + coins.'); break; }
    case 'import-ledger': pickFile('ledger'); break;
    case 'paste-ingest': { const v = $('pasteBox').value.trim(); if (!v) break; try { await importText(v, true); $('pasteBox').value = ''; } catch (err) { toast('Merge failed', 'bad', String(err.message || err)); } break; }
    case 'ledger-more': S.ui.llimit += 200; render(); break;
    case 'clear-ledger': { const snap = S.lines.map(l => l.line), id = S.lastId;
      S.lines = []; S.byHash.clear(); S.verified.clear(); S.bad.clear(); S.lastId = 0; S.ledgerOf.clear(); S.cur = {}; S.tsnap = {}; S.carry.clear(); replay(); saveLocal(); render();
      toast('Local replica cleared', 'warn', 'Server copy untouched.', 'Undo', async () => { await addLines(snap, { skipVerify: true }); S.lastId = id; saveLocal(); render(); }); break; }
    case 'save-view': { const name = prompt('Name this view', `${S.ui.coinFilter} · ${S.ui.coinSort}`); if (!name) break;
      S.ui.views.push({ name, filter: S.ui.coinFilter, sort: S.ui.coinSort, q: S.ui.coinQuery }); LS.set('views', S.ui.views); render(); toast('View saved', 'ok', name); break; }
    case 'load-view': { const i = +t.dataset.i, v = S.ui.views[i];
      if (e.offsetX > t.offsetWidth - 26) { S.ui.views.splice(i, 1); LS.set('views', S.ui.views); render(); toast('View removed', 'info', v.name, 'Undo', () => { S.ui.views.splice(i, 0, v); LS.set('views', S.ui.views); render(); }); }
      else { S.ui.coinFilter = v.filter; S.ui.coinSort = v.sort; S.ui.coinQuery = v.q || ''; $('coinQuery').value = S.ui.coinQuery; $('coinSort').value = v.sort;
        document.querySelectorAll('[data-filter]').forEach(c => c.classList.toggle('on', c.dataset.filter === v.filter)); render(); }
      break; }
    case 'mesh-join': await Mesh.join(); break;
    case 'mesh-leave': Mesh.leave(); break;
    case 'admin-unlock': await adminUnlock(); break;
    case 'admin-lock': S.ui.admin = null; S.ui.adminToken = ''; render(); break;
    case 'admin-refresh': await adminRefresh(); break;
    case 'admin-export': { try { const r = await S.backend.admin('export', {}, S.ui.adminToken); download('evote-server-ledger.json', JSON.stringify({ format: 'evote-ledger', version: 2, lines: r.lines }, null, 2)); toast('Server ledger exported', 'ok', `${r.lines.length} lines.`); } catch (err) { toast('Export failed', 'bad', String(err.message || err)); } break; }
    case 'mint': await adminMint(); break;
    case 'mint-pick': $('mintTo').value = t.dataset.pub; break;
    case 'faucet': { try { await S.backend.admin('faucet', { enabled: t.checked }, S.ui.adminToken); S.boot.faucet = t.checked; adminRefresh(); toast('Faucet ' + (t.checked ? 'enabled' : 'disabled'), 'info', ''); } catch (err) { toast('Failed', 'bad', String(err.message || err)); } break; }
    case 'seed-demo': { try { const r = await S.backend.admin('seed', { voters: 4, coins: 4 }, S.ui.adminToken); await syncNow(true); Sound.play('mint'); toast('Demo voters seeded', 'ok', `${r.seeded} lines added.`); adminRefresh(); } catch (err) { toast('Seed failed', 'bad', String(err.message || err)); } break; }
    case 'bal-add': { const v = $('balNew').value.trim(); if (!v) break; const host = $('balOpts'); const i = host.children.length;
      host.appendChild(el('div', 'optrow drag', `<span class="grip">⠿</span><input value="${esc(v)}" data-act="bal-opt" data-i="${i}" style="flex:1"><button class="iconbtn" data-act="bal-del" data-i="${i}">✕</button>`));
      host.lastChild.draggable = true; $('balNew').value = ''; break; }
    case 'bal-del': t.closest('.optrow').remove(); break;
    case 'bal-save': await adminSaveBallot(); break;
    case 'issuer-add': { try { await S.backend.admin('issuer_add', { pub: $('issPub').value.trim(), label: $('issLabel').value.trim() }, S.ui.adminToken); await adminRefresh(); await boot(true); toast('Issuer added', 'ok', ''); } catch (err) { toast('Failed', 'bad', String(err.message || err)); } break; }
    case 'issuer-del': { const pub = t.dataset.pub; try { await S.backend.admin('issuer_del', { pub }, S.ui.adminToken); await adminRefresh(); await boot(true);
      toast('Issuer removed', 'warn', short(pub, 8), 'Undo', async () => { await S.backend.admin('issuer_add', { pub }, S.ui.adminToken); await adminRefresh(); await boot(true); }); } catch (err) { toast('Failed', 'bad', String(err.message || err)); } break; }
    case 'conflict-view': openDrawer('Conflict evidence', `<label class="f">Spend A (kept)</label><div class="codebox">${esc(t.dataset.a)}</div><label class="f" style="margin-top:12px">Spend B (rejected)</label><div class="codebox">${esc(t.dataset.b)}</div><p class="tiny faint" style="margin-top:12px">Both lines carry valid signatures from the same owner. Deterministic replay keeps the earlier (ts, hash); the pair is proof of equivocation.</p>`); break;
    case 'wallet-create': walletCreateModal(); break;
    case 'wallet-create-go': await walletCreateGo(); break;
    case 'wallet-import': walletImportModal(); break;
    case 'wallet-import-unlock': await walletUnlock($('impPass').value); break;
    case 'wallet-unlock': await walletUnlock($('unlockPass').value); break;
    case 'wallet-pq-add': await walletAddPQ(); break;
    case 'wallet-pq-move': walletMoveToE2(); break;
    case 'wallet-export': if (S.walletFile) { download('evote-wallet.json', JSON.stringify(S.walletFile, null, 2)); toast('Wallet exported', 'ok', 'Encrypted file saved.'); } else toast('No wallet', 'warn', 'Create one first.'); break;
    case 'wallet-lock': S.key = null; S.pass = ''; sessionStorage.removeItem('evote.pass'); render(); toast('Wallet locked', 'info', 'Passphrase required to sign again.'); break;
    case 'wallet-forget': { const f = S.walletFile; S.key = null; S.walletFile = null; S.pass = ''; LS.del('wallet'); sessionStorage.removeItem('evote.pass'); render();
      toast('Wallet forgotten', 'warn', 'Removed from this browser.', 'Undo', () => { S.walletFile = f; LS.set('wallet', f); render(); }); break; }
    case 'install-go': await installGo(); break;
    case 'install-follow': await installFollow(); break;
    case 'follow-status': await followModal(); break;
    case 'follow-promote': await followPromote(); break;
    case 'selftest': await runSelftest(); toast('Self-test complete', S.selftest.ok ? 'ok' : 'bad', S.selftest.detail); break;
  }
});
document.addEventListener('input', e => {
  const t = e.target;
  if (t.dataset.act === 'coin-query') { S.ui.coinQuery = t.value; render(); }
  if (t.dataset.act === 'ledger-query') { S.ui.lquery = t.value; S.ui.llimit = 120; render(); }
  if (t.dataset.act === 'wallet-label' && S.key) { S.label = t.value; if (S.walletFile) { S.walletFile.label = t.value; LS.set('wallet', S.walletFile); } render(); }
  if (t.dataset.viz) {
    const k = t.dataset.viz;
    if (k === 'theme') { S.prefs.theme = t.value; applyPrefs(); }
    else if (k === 'grid') S.prefs.viz.grid = t.checked;
    else if (k === 'motion') { S.prefs.motion = t.checked; applyPrefs(); }
    else S.prefs.viz[k] = (k === 'trails' ? +t.value / 20 : +t.value / 10);
    savePrefs(); applyPrefs();
  }
  if (t.dataset.pref) {
    const k = t.dataset.pref;
    if (k === 'syncSec') S.prefs.syncSec = clamp(+t.value, 2, 30);
    else if (t.type === 'checkbox') S.prefs[k] = t.checked;
    else S.prefs[k] = t.value;
    savePrefs(); applyPrefs(); render();
  }
});
document.addEventListener('change', e => {
  const t = e.target;
  if (t.dataset.act === 'coin-sort') { S.ui.coinSort = t.value; render(); }
  if (t.id === 'voteCoin') S.ui.voteCoin = t.value;
  if (t.id === 'filePick' && t.files && t.files[0]) handleFile(t.files[0]);
});
document.addEventListener('keydown', e => {
  if (e.key === 'Escape') closeAll();
  if (e.key === '/' && !/input|textarea|select/i.test(document.activeElement.tagName)) { e.preventDefault(); window.scrollTo({ top: $('coins').offsetTop - 74, behavior: 'smooth' }); setTimeout(() => $('coinQuery').focus(), 320); }
  if (e.key === 'Enter' && document.activeElement.id === 'adminTok') adminUnlock();
  if (e.key === 'Enter' && document.activeElement.id === 'unlockPass') walletUnlock($('unlockPass').value);
  if (e.key === 'Enter' && document.activeElement.id === 'impPass') walletUnlock($('impPass').value);
});
let dragEl = null;
document.addEventListener('dragstart', e => { const r = e.target.closest('.drag'); if (!r) return; dragEl = r; e.dataTransfer.effectAllowed = 'move'; try { e.dataTransfer.setData('text/plain', r.dataset.i || ''); } catch (err) {} });
document.addEventListener('dragover', e => { const r = e.target.closest('.drag'); if (!r || !dragEl || r === dragEl) return; e.preventDefault(); r.classList.add('over'); });
document.addEventListener('dragleave', e => { const r = e.target.closest('.drag'); if (r) r.classList.remove('over'); });
document.addEventListener('drop', e => {
  const r = e.target.closest('.drag'); if (!r || !dragEl || r === dragEl) return;
  e.preventDefault(); r.classList.remove('over');
  const host = r.parentElement;
  const kids = [...host.children];
  if (kids.indexOf(dragEl) < kids.indexOf(r)) host.insertBefore(dragEl, r.nextSibling); else host.insertBefore(dragEl, r);
  [...host.children].forEach((c, i) => { c.dataset.i = i; const inp = c.querySelector('input'); if (inp) inp.dataset.i = i; const b = c.querySelector('button'); if (b) b.dataset.i = i; });
  dragEl = null;
});
window.addEventListener('error', ev => { console.error(ev.error || ev.message); });
/* ============ BULK SEND · My Coins multi-select → one address (self-contained) ============ */
const BULK = { hashes: new Set(), busy: false };

function bulkKnown() {
  const set = new Set();
  if (S.key && S.key.addr2) set.add(S.key.addr2);               // my own E2 address: move old-key coins over
  for (const t of S.st.tokens.values()) if (t.owner && !isMine(t.owner)) set.add(t.owner);
  if (S.boot && S.boot.serverPub && !isMine(S.boot.serverPub)) set.add(S.boot.serverPub);
  return [...set].slice(0, 12);
}
function bulkCoins() {
  return [...BULK.hashes].map(h => S.st.tokens.get(h)).filter(t => t && isMine(t.owner) && !t.spent);
}
function bulkWeight() { return bulkCoins().reduce((a, t) => a + t.amount, 0); }

function transferModal(hash) {
  if (!S.key) return toast('Wallet locked', 'warn', 'Unlock your wallet to send coins.');
  if (!S.st.tokens.get(hash)) return toast('Coin not found', 'bad', 'That coin is not in your replica.');
  const sel = S.ui.sel;
  const start = (sel.size > 1 && sel.has(hash)) ? [...sel] : [hash];
  BULK.hashes = new Set(start.filter(h => { const t = S.st.tokens.get(h); return t && isMine(t.owner) && !t.spent; }));
  BULK.busy = false;
  const known = bulkKnown();
  openModal(`<h3>Send coins</h3><p class="muted">Move one or many coins to a single address. Ownership transfers on the ledger; the coins stay unspent and can still vote for their new owner.</p>`, `
    <div class="field"><label class="f">Recipient address</label>
      <input id="btTo" placeholder="key id or E2… address" autocomplete="off" spellcheck="false">
      <div class="addrbook">${known.map(p => `<button data-act="bt-pick" data-pub="${esc(p)}">${esc(nameOf(p))}</button>`).join('')}</div>
      <div class="tiny faint" id="btToHint" style="margin-top:6px">Paste an address or pick a known holder.</div></div>
    <div class="row" style="align-items:flex-end;margin-bottom:6px">
      <div style="flex:1;min-width:150px"><label class="f">Send weight</label><input id="btWeight" type="number" min="1" step="1" placeholder="e.g. 7 - picks the coins for you"></div>
      <button class="btn sm" data-act="bt-weight" style="margin-bottom:2px">Pick coins</button></div>
    <div class="tiny faint" id="btWeightHint" style="margin-bottom:10px"></div>
    <div class="row" style="align-items:flex-end">
      <div style="flex:1;min-width:150px"><label class="f">Offer expires in (hours)</label><input id="btHours" type="number" min="1" max="720" value="24"></div>
      <div class="row" style="gap:6px;padding-bottom:2px">
        <button class="btn sm ghost" data-act="bt-all">All unspent</button>
        <button class="btn sm ghost" data-act="bt-none">Clear</button>
        ${sel.size ? `<button class="btn sm ghost" data-act="bt-include-sel">+ ${sel.size} selected</button>` : ''}
      </div></div>
    <label class="f" style="margin-top:12px">Coins in this transfer</label>
    <div id="btList" style="max-height:210px;overflow:auto;border:1px solid var(--line);border-radius:10px;padding:6px"></div>
    <div id="btSummary" style="margin-top:12px"></div>
    <div class="progress" style="margin:12px 0"><i id="btBar" style="width:0%"></i></div>
    <div class="row">
      <button class="btn primary" id="btSend" data-act="bt-send" style="flex:1">Sign &amp; send</button>
      <button class="btn" data-act="bt-voucher">Sign offline</button>
      <button class="btn ghost" data-act="close-all">Cancel</button></div>
    <div class="tiny faint" style="margin-top:10px">Each coin signs its own line, so a partial rejection never moves the others. Accepted transfers are permanent.</div>`);
  bulkRender();
  setTimeout(() => { const i = $('btTo'); if (i) i.focus(); }, 70);
}

/* Pick unspent coins that add up to exactly `target` weight. Coins can't be split, so when no
   exact set exists it returns the nearest totals below and above instead. Bounded subset-sum
   per distinct coin amount; falls back to largest-first greedy for huge inputs. */
function weightPlan(coins, target) {
  const total = coins.reduce((a, c) => a + c.amount, 0);
  if (!(target >= 1) || !coins.length) return { exact: null, below: null, above: null, total };
  const groups = new Map();
  [...coins].sort((a, b) => a.updated - b.updated).forEach(c => { if (!groups.has(c.amount)) groups.set(c.amount, []); groups.get(c.amount).push(c); });
  const amts = [...groups.keys()].sort((a, b) => b - a);
  const lim = Math.min(total, target + amts[0]);
  const build = s => { const out = []; for (let k = amts.length - 1; k >= 0; k--) { const n = layers[k][s]; out.push(...groups.get(amts[k]).slice(0, n)); s -= n * amts[k]; } return out; };
  let layers = [];
  if (amts.length * (lim + 1) > 3e6) {                 // greedy fallback
    const pick = []; let sum = 0;
    for (const c of [...coins].sort((a, b) => b.amount - a.amount)) if (sum + c.amount <= target) { pick.push(c); sum += c.amount; }
    return sum === target ? { exact: pick, below: null, above: null, total } : { exact: null, below: sum ? { weight: sum, coins: pick } : null, above: null, total };
  }
  let reach = new Uint8Array(lim + 1); reach[0] = 1;
  for (const a of amts) {
    const cnt = groups.get(a).length, nr = reach.slice(), u = new Uint32Array(lim + 1);
    for (let s = a; s <= lim; s++) if (!reach[s] && nr[s - a] && u[s - a] < cnt) { nr[s] = 1; u[s] = u[s - a] + 1; }
    layers.push(u); reach = nr;
  }
  if (target <= lim && reach[target]) return { exact: build(target), below: null, above: null, total };
  let lo = Math.min(target, lim); while (lo > 0 && !reach[lo]) lo--;
  let hi = target + 1; while (hi <= lim && !reach[hi]) hi++;
  return { exact: null, total,
           below: lo > 0 ? { weight: lo, coins: build(lo) } : null,
           above: hi <= lim ? { weight: hi, coins: build(hi) } : null };
}
function bulkPickWeight(w) {
  const hint = $('btWeightHint'); if (!hint) return;
  const target = w != null ? w : parseInt(($('btWeight') || {}).value, 10);
  if (!(target >= 1)) { hint.textContent = 'Enter a whole number of weight to send.'; return; }
  const plan = weightPlan(myCoins('unspent'), target);
  const use = list => { BULK.hashes = new Set(list.map(c => c.hash)); bulkRender(); };
  if (plan.exact) { use(plan.exact); $('btWeight').value = target; hint.textContent = `Picked ${plan.exact.length} coin(s) = exactly ${target} weight.`; return; }
  BULK.hashes.clear(); bulkRender();                  // never leave an old pick selected when there is no exact match
  if (target > plan.total) { hint.textContent = `You only hold ${plan.total} unspent weight.`; return; }
  const opt = o => o ? `<button class="btn sm ghost" data-act="bt-weight-alt" data-w="${o.weight}">Use ${o.weight} (${o.coins.length} coin${o.coins.length === 1 ? '' : 's'})</button>` : '';
  hint.innerHTML = `No exact set of coins adds up to ${target} (coins can't be split). Closest: ${opt(plan.below)} ${opt(plan.above)}`;
}

function bulkRender() {
  const list = $('btList'); if (!list) return;
  const all = myCoins('unspent'), coins = bulkCoins();
  list.innerHTML = all.length ? all.map(c => {
    const on = BULK.hashes.has(c.hash);
    return `<div class="optrow" data-act="bt-toggle" data-hash="${esc(c.hash)}" style="cursor:pointer;margin-bottom:5px;${on ? 'border-color:var(--cyan);background:color-mix(in srgb,var(--cyan) 10%,transparent)' : ''}">
      <input type="checkbox" ${on ? 'checked' : ''} style="pointer-events:none" tabindex="-1" aria-hidden="true">
      <div style="flex:1;min-width:0"><b class="mono" style="font-size:12px">${esc(short(c.hash, 10))}</b><div class="tiny faint">${c.amount} weight · ${ago(c.updated)}${S.key.addr2 ? (c.owner === S.key.addr2 ? ' · E2' : ' · old key') : ''}</div></div>
      <span class="badge ${on ? 'ok' : 'neutral'}">${on ? 'included' : c.amount}</span></div>`;
  }).join('') : '<div class="tiny faint" style="padding:8px">No unspent coins available.</div>';
  const to = (($('btTo') || {}).value || '').trim();
  const sameAddr = !!to && coins.length > 0 && coins.every(c => c.owner === to);
  const valid = isAddr(to) && to !== S.key.id && !sameAddr;
  const w = bulkWeight();
  $('btSummary').innerHTML = `<div class="optrow" style="border-color:color-mix(in srgb,var(--indigo) 45%,var(--line));background:linear-gradient(90deg,color-mix(in srgb,var(--indigo) 14%,transparent),transparent)">
    <div style="flex:1"><b style="font-size:13px">${coins.length} coin${coins.length === 1 ? '' : 's'} · ${w} weight</b>
      <div class="tiny faint">${valid ? 'to ' + esc(nameOf(to)) : 'recipient not set'}</div></div>
    <span class="badge ${valid && coins.length ? 'ok' : 'neutral'}">${valid && coins.length ? 'ready' : 'incomplete'}</span></div>`;
  const btn = $('btSend');
  btn.disabled = BULK.busy || !valid || !coins.length;
  if (!BULK.busy) btn.textContent = coins.length > 1 ? `Sign & send ${coins.length} coins` : 'Sign & send 1 coin';
  const hint = $('btToHint');
  if (hint) hint.textContent = !to ? 'Paste an address or pick a known holder.'
    : to === S.key.id ? 'That is your old key address — choose a different recipient.'
    : sameAddr ? 'These coins are already at that address.'
    : S.key.addr2 && to === S.key.addr2 ? 'Your own E2 (post-quantum) address — moves these coins to it.'
    : valid ? 'Address looks valid.' : 'Not a valid key id or E2 address.';
}

async function bulkSend() {
  if (BULK.busy) return;
  const to = $('btTo').value.trim();
  if (!isAddr(to)) return toast('Bad address', 'bad', 'Recipient must be a valid public key id.');
  if (to === S.key.id) return toast('Own address', 'warn', 'Pick a different recipient.');
  const coins = bulkCoins().filter(c => c.owner !== to);
  if (!coins.length) return toast('Nothing to send', 'warn', 'Include at least one unspent coin.');
  const hrs = clamp(parseInt($('btHours').value, 10) || 24, 1, 720);
  BULK.busy = true;
  const btn = $('btSend'); btn.disabled = true;
  const lines = [], weights = [];
  for (let i = 0; i < coins.length; i++) {
    btn.textContent = `Signing ${i + 1}/${coins.length}…`;
    $('btBar').style.width = ((i / coins.length) * 60).toFixed(0) + '%';
    lines.push(signAs(coins[i].owner, 'SIGNED_TRANSFER', [coins[i].hash, to, String(coins[i].amount), String(nowSec() + hrs * 3600)]));
    weights.push(coins[i].amount);
    await tick();
  }
  $('btBar').style.width = '70%';
  await addLines(lines, { skipVerify: true });
  render(); Sound.play('transfer'); coins.forEach(() => Viz.pulse('SIGNED_TRANSFER'));
  const accepted = new Set();
  let netErr = '';
  const step = lines.some(l => l.length > 1000) ? 50 : 200;      // v2 lines are ~5.4 KB each
  for (let i = 0; i < lines.length; i += step) {
    try {
      const r = await S.backend.push(lines.slice(i, i + step));
      ((r && r.accepted) || []).forEach(h => accepted.add(h));
    } catch (err) { netErr = String(err.message || err); }
    $('btBar').style.width = (70 + Math.min(1, (i + step) / lines.length) * 30).toFixed(0) + '%';
    await tick();
  }
  const okLines = [], bad = [];
  lines.forEach((l, i) => (accepted.has(hex(sha256(enc(l)))) ? okLines.push({ l, w: weights[i] }) : bad.push(l)));
  if (bad.length) {
    const badH = new Set(bad.map(l => hex(sha256(enc(l)))));
    S.lines = S.lines.filter(l => !badH.has(l.hash));
    badH.forEach(h => { S.byHash.delete(h); S.verified.delete(h); });
    replay();
  }
  BULK.busy = false; $('btBar').style.width = '100%';
  closeAll(); S.ui.sel.clear(); BULK.hashes.clear();
  render(); syncBulkUI();
  if (okLines.length) {
    const w = okLines.reduce((a, x) => a + x.w, 0);
    toast('Coins sent', 'ok', `${okLines.length} coin(s) · ${w} weight → ${nameOf(to)}`);
    Mesh.broadcast(okLines.map(x => x.l)); syncNow(true);
  }
  if (bad.length) toast(bad.length === lines.length ? 'Transfer rejected' : 'Partially rejected', 'bad',
    `${bad.length} coin(s) not accepted — they remain yours.${netErr ? ' ' + netErr : ''} Use “Sign offline” to prepare transfers without a connection.`);
}

async function bulkVoucher() {
  if (!S.key) return toast('Wallet locked', 'warn', 'Unlock first.');
  const to = $('btTo').value.trim();
  const coins = bulkCoins().filter(c => c.owner !== to);
  if (!coins.length) return toast('Nothing to sign', 'warn', 'Include at least one coin.');
  if (!isAddr(to)) return toast('Bad address', 'bad', 'Recipient must be a valid public key id.');
  const hrs = clamp(parseInt($('btHours').value, 10) || 24, 1, 720);
  const prov = new Set(), spends = [], lines = await provenance(coins.map(c => c.hash));
  for (const c of coins) {
    (lines.get(c.hash) || []).forEach(l => prov.add(l));
    spends.push(signAs(c.owner, 'SIGNED_TRANSFER', [c.hash, to, String(c.amount), String(nowSec() + hrs * 3600)]));
  }
  download('evote-transfer-voucher.json', JSON.stringify({
    format: 'evote-voucher', version: 1, kind: 'transfer', created: new Date().toISOString(),
    signer: mainAddr(), recipient: to, lines: [...prov, ...spends], spends: spends.length,
    note: 'Not yet broadcast. Import on any replica to redeem.' }, null, 2));
  closeAll(); Sound.play('transfer');
  toast('Voucher exported', 'ok', `${spends.length} transfer(s) + provenance. Import to redeem.`);
}

function syncBulkUI() {
  const n = S.ui.sel.size;
  const bar = document.querySelector('#coinBulk .bulkbar');
  if (bar) {
    let b = bar.querySelector('[data-act="send-selected"]');
    if (!b) {
      b = document.createElement('button');
      b.className = 'btn sm primary'; b.dataset.act = 'send-selected';
      const anchor = bar.querySelector('[data-act="vote-selected"]') || bar.querySelector('[data-act="export-selected"]');
      if (anchor && anchor.nextSibling) bar.insertBefore(b, anchor.nextSibling); else bar.appendChild(b);
    }
    const label = `Send ${n} →`;
    if (b.textContent !== label) b.textContent = label;
    b.title = `Send all ${n} selected coin(s) to one address`;
  }
  document.querySelectorAll('#coinRows [data-act="transfer"]').forEach(b => {
    const multi = n > 1 && S.ui.sel.has(b.dataset.hash);
    const label = multi ? `Send ${n}` : 'Send';
    if (b.textContent !== label) b.textContent = label;
    b.classList.toggle('primary', multi);
    b.classList.toggle('ghost', !multi);
    b.title = multi ? `Send all ${n} selected coins to one address` : 'Send this coin';
  });
}

let bulkSyncing = false;
const bulkMO = new MutationObserver(() => {
  if (bulkSyncing) return;
  bulkSyncing = true;
  try { syncBulkUI(); } finally { bulkSyncing = false; }
});
if ($('coins')) bulkMO.observe($('coins'), { childList: true, subtree: true });

document.addEventListener('click', e => {
  const t = e.target.closest('[data-act]'); if (!t) return;
  const act = t.dataset.act, hash = t.dataset.hash;
  if (act === 'send-selected') {
    const hs = [...S.ui.sel].filter(h => { const c = S.st.tokens.get(h); return c && isMine(c.owner) && !c.spent; });
    if (!hs.length) return toast('Nothing to send', 'warn', 'Select unspent coins you own.');
    transferModal(hs[0]);
  }
  else if (act === 'bt-toggle') { if (BULK.hashes.has(hash)) BULK.hashes.delete(hash); else BULK.hashes.add(hash); bulkRender(); }
  else if (act === 'bt-all') { myCoins('unspent').forEach(c => BULK.hashes.add(c.hash)); bulkRender(); }
  else if (act === 'bt-none') { BULK.hashes.clear(); bulkRender(); }
  else if (act === 'bt-include-sel') { [...S.ui.sel].forEach(h => { const c = S.st.tokens.get(h); if (c && isMine(c.owner) && !c.spent) BULK.hashes.add(h); }); bulkRender(); }
  else if (act === 'bt-pick') { $('btTo').value = t.dataset.pub; bulkRender(); }
  else if (act === 'bt-send') bulkSend();
  else if (act === 'bt-voucher') bulkVoucher();
  else if (act === 'bt-weight') bulkPickWeight();
  else if (act === 'bt-weight-alt') bulkPickWeight(parseInt(t.dataset.w, 10));
}, true);

document.addEventListener('input', e => {
  if (e.target && (e.target.id === 'btTo' || e.target.id === 'btHours')) bulkRender();
});
document.addEventListener('keydown', e => {
  if (e.key === 'Enter' && e.target && e.target.id === 'btTo') { e.preventDefault(); bulkSend(); }
  if (e.key === 'Enter' && e.target && e.target.id === 'btWeight') { e.preventDefault(); bulkPickWeight(); }
});
syncBulkUI();
/* ============ end bulk send ============ */
init();
</script>
</body>
</html>