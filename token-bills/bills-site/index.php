<?php
declare(strict_types=1);
/**
 * EVOTE BILLS — print paper EVOTE bills that anyone can check with a phone camera.
 *
 *   - People deposit EVOTE (wallet drawer, no account: a play key in a cookie + recovery key) and print
 *     bills from that balance. A bill's value is taken from the balance and LOCKED the moment it is
 *     printed: the coins stay in the site wallet and count as owed (never as free bankroll).
 *   - Every bill = random serial (80 bits) + amount + issue time, signed by the site's own Ed25519 bill
 *     key. The QR on the front holds that signed code inside a link to this page, so any phone camera
 *     opens the check page. No private keys are ever printed: a bill is a claim on the site, checked
 *     against the site's record (an edited amount fails the signature, a spent serial shows as spent).
 *   - QR codes are made locally (qrcode.php, vector squares in the PDF) - nothing is sent to an outside
 *     QR service.
 *   - Duplex PDF (front + back, columns mirrored for long-edge flipping), default EVOTE design or the
 *     admin's own front/back images per denomination.
 *   - Public check page (?bill=...), bill admin (?billadmin): batches, outstanding value, settings,
 *     templates, void a lost bill (optionally refunding the printer). Wallet/bankroll admin: ?admin.
 *
 * Files: index.php (this), evote-games.php (shared EVOTE wallet layer), qrcode.php (QR encoder).
 * Needs PHP >= 8.0 with sodium, pdo_sqlite, curl and gd.
 */

/* ---------------- EVOTE settings ---------------- */
const EG_GAME             = 'bills';
const EG_TITLE            = 'EVOTE Bills';
const EVOTE_URL           = 'http://127.0.0.1/evote/index.php';   // server-side URL of the EVOTE index.php
const EG_DATA_DIR         = __DIR__ . '/bills-data';              // best: a folder outside the web root
const EG_CHIP_M           = 100;
const EG_PRACTICE         = false;   // bills are real EVOTE only
const EG_RETURN_IDLE_DAYS = 30;      // unused balances (not printed bills) go back to the deposit address after 30 idle days (0 = off)

/* ---------------- bill settings (defaults; the admin can change them in ?billadmin) ---------------- */
const BILL_DEFAULT_DENOMS = '0.1,1,5,10,20,50,100';   // weight
const BILL_DEFAULT_MAX    = 100;                       // bills per print job
const BILL_CHECKS_PER_MIN = 30;                        // public checks per IP per minute
const BILL_LAYOUTS = [
    'large' => ['cols' => 1, 'rows' => 4, 'w' => 442.0, 'h' => 188.0, 'label' => '4 per page - banknote size (6.1 x 2.6 in)'],
    'small' => ['cols' => 2, 'rows' => 5, 'w' => 272.0, 'h' => 116.0, 'label' => '10 per page - small (3.8 x 1.6 in)'],
];
const BILL_PAGE_W = 612.0;   // US Letter portrait, points
const BILL_PAGE_H = 792.0;

require __DIR__ . '/evote-games.php';
require __DIR__ . '/qrcode.php';

/* ---------------- storage ---------------- */
function bills_db(): PDO {
    static $done = false;
    $db = eg_db();
    if (!$done) {
        $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS bill_batches (
  id INTEGER PRIMARY KEY AUTOINCREMENT, player TEXT NOT NULL, denom INTEGER NOT NULL, count INTEGER NOT NULL,
  fee INTEGER NOT NULL DEFAULT 0, layout TEXT NOT NULL, base_url TEXT NOT NULL, created INTEGER NOT NULL);
CREATE INDEX IF NOT EXISTS idx_bill_batches_player ON bill_batches(player);
CREATE TABLE IF NOT EXISTS bills (
  serial TEXT PRIMARY KEY, batch_id INTEGER NOT NULL, amount INTEGER NOT NULL, issued INTEGER NOT NULL, sig TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT 'active', redeemed_by TEXT, redeemed_at INTEGER, void_reason TEXT, voided_at INTEGER);
CREATE INDEX IF NOT EXISTS idx_bills_batch ON bills(batch_id);
CREATE INDEX IF NOT EXISTS idx_bills_status ON bills(status);
CREATE TABLE IF NOT EXISTS bill_checks (ip TEXT NOT NULL, ts INTEGER NOT NULL);
CREATE INDEX IF NOT EXISTS idx_bill_checks ON bill_checks(ip, ts);
SQL);
        foreach (['ALTER TABLE bill_batches ADD COLUMN expires INTEGER NOT NULL DEFAULT 0',   // valid-until (0 = never)
                  'ALTER TABLE bills ADD COLUMN faucet INTEGER NOT NULL DEFAULT 0',          // faucet reward this bill carries
                  'ALTER TABLE bills ADD COLUMN paid INTEGER NOT NULL DEFAULT 0',            // what its redeemer got
                  "ALTER TABLE bill_batches ADD COLUMN kind TEXT NOT NULL DEFAULT 'site'",   // site | wallet
                  'ALTER TABLE bills ADD COLUMN sec INTEGER NOT NULL DEFAULT 0'] as $sql) {   // 1 = printed with the 2 security codes
            try { $db->exec($sql); } catch (Throwable $e) { /* already there */ }
        }
        // cold wallet bills: real coins at the bill's own address. Only the address is kept here, never the key.
        $db->exec("CREATE TABLE IF NOT EXISTS wbills (serial TEXT PRIMARY KEY, batch_id INTEGER NOT NULL, addr TEXT NOT NULL, amount INTEGER NOT NULL,
                   created INTEGER NOT NULL, status TEXT NOT NULL DEFAULT 'pending', swept_at INTEGER);
                   CREATE INDEX IF NOT EXISTS idx_wbills_batch ON wbills(batch_id); CREATE INDEX IF NOT EXISTS idx_wbills_addr ON wbills(addr);");
        foreach (["ALTER TABLE wbills ADD COLUMN codemode TEXT NOT NULL DEFAULT 'hidden'",   // hidden | open (printed openly) | mature
                  'ALTER TABLE wbills ADD COLUMN mature_at INTEGER NOT NULL DEFAULT 0',          // mature: the code is shown on the check page from then
                  'ALTER TABLE wbills ADD COLUMN code TEXT'] as $sql) {                          // kept ONLY for maturing bills (never the key)
            try { $db->exec($sql); } catch (Throwable $e) { /* already there */ }
        }
        foreach (["ALTER TABLE wbills ADD COLUMN asset TEXT NOT NULL DEFAULT ''",        // user token id ('' = EVOTE)
                  "ALTER TABLE wbills ADD COLUMN sym TEXT NOT NULL DEFAULT ''"] as $sql) {    // its symbol, for the pages and the PDF
            try { $db->exec($sql); } catch (Throwable $e) { /* already there */ }
        }
        // voucher bills: signed transfer lines from the printer's OWN wallet to this site, printed as a QR (nothing deposited)
        $db->exec("CREATE TABLE IF NOT EXISTS vbills (serial TEXT PRIMARY KEY, lhash TEXT UNIQUE NOT NULL, player TEXT NOT NULL, signer TEXT NOT NULL,
                   lines TEXT NOT NULL, amount INTEGER NOT NULL, created INTEGER NOT NULL, expires INTEGER NOT NULL, status TEXT NOT NULL DEFAULT 'active',
                   redeemed_by TEXT, redeemed_at INTEGER);");
        foreach (["ALTER TABLE vbills ADD COLUMN asset TEXT NOT NULL DEFAULT ''", "ALTER TABLE vbills ADD COLUMN sym TEXT NOT NULL DEFAULT ''"] as $sql) {
            try { $db->exec($sql); } catch (Throwable $e) { /* already there */ }
        }
        // token coins passing through this site (it never keeps them): every move is logged, failed ones can be retried by the admin
        $db->exec("CREATE TABLE IF NOT EXISTS tforwards (id INTEGER PRIMARY KEY AUTOINCREMENT, ts INTEGER NOT NULL, coin TEXT NOT NULL, asset TEXT NOT NULL,
                     sym TEXT NOT NULL, amount INTEGER NOT NULL, src TEXT NOT NULL, dest TEXT NOT NULL, why TEXT NOT NULL, ref TEXT NOT NULL DEFAULT '',
                     status TEXT NOT NULL DEFAULT 'pending', err TEXT NOT NULL DEFAULT '', done_at INTEGER);
                   CREATE INDEX IF NOT EXISTS idx_tforwards_status ON tforwards(status);");
        // bill loader: Load pages (each shows a rotating code) and the loads made with them
        $db->exec("CREATE TABLE IF NOT EXISTS bill_lpages (sid TEXT PRIMARY KEY, player TEXT NOT NULL, created INTEGER NOT NULL, seen INTEGER NOT NULL);
                   CREATE TABLE IF NOT EXISTS bill_loads (id INTEGER PRIMARY KEY AUTOINCREMENT, ts INTEGER NOT NULL, sid TEXT NOT NULL, player TEXT NOT NULL,
                     serial TEXT NOT NULL, amount INTEGER NOT NULL, bonus INTEGER NOT NULL, status TEXT NOT NULL, flags TEXT NOT NULL DEFAULT '', msg TEXT NOT NULL DEFAULT '',
                     snap TEXT, ip TEXT NOT NULL DEFAULT '', decided_at INTEGER);
                   CREATE INDEX IF NOT EXISTS idx_bill_loads_sid ON bill_loads(sid); CREATE INDEX IF NOT EXISTS idx_bill_loads_status ON bill_loads(status);");
        $db->exec('CREATE TABLE IF NOT EXISTS bill_scans (id INTEGER PRIMARY KEY AUTOINCREMENT, ts INTEGER NOT NULL, serial TEXT, state TEXT NOT NULL, ip TEXT NOT NULL);
                   CREATE INDEX IF NOT EXISTS idx_bill_scans_ts ON bill_scans(ts);');
        $done = true;
    }
    return $db;
}
/* Printed, unspent bills are money the site owes: never free bankroll. */
eg_add_liability(fn() => (int)bills_db()->query("SELECT COALESCE(SUM(amount+faucet),0) FROM bills WHERE status IN ('active','held')")->fetchColumn());
eg_route();                           // wallet API (?eg=...) and wallet/bankroll admin (?admin) - after the hook above

/* ---------------- settings ---------------- */
function bill_setting(string $k): string {
    $d = ['denoms' => BILL_DEFAULT_DENOMS, 'max' => (string)BILL_DEFAULT_MAX, 'fee' => '0', 'url' => '', 'paused' => '0',
          'maxdays' => '365',                   // longest "valid for" a printer may choose (days)
          'faucet' => '0', 'fbudget' => '0',    // faucet reward per printed bill + the most the site gives out per day (both > 0 = faucet on)
          'fcap' => '20',                       // faucet bills per printer per day
          'floader' => '1',                     // faucet rewards are paid only through the bill loader (camera + code on screen)
          'fself' => '0',                       // the printer may load the faucet reward of their own bills
          'freview' => '0'];                    // percent of loads held for the admin to look at first
    return eg_meta_get('bill_' . $k) ?? $d[$k];
}
function bill_denoms(): array {        // milli-weight, ascending
    $out = [];
    foreach (explode(',', bill_setting('denoms')) as $d) { $m = eg_parse_amount(trim($d)); if ($m !== null && $m > 0) $out[$m] = $m; }
    ksort($out); return array_values($out);
}
function bill_fee(): int { return eg_parse_amount(bill_setting('fee')) ?? 0; }
function bill_faucet(): int { $f = eg_parse_amount(bill_setting('faucet')) ?? 0; $b = eg_parse_amount(bill_setting('fbudget')) ?? 0; return ($f > 0 && $b > 0) ? $f : 0; }
function bill_day(): int { return intdiv(time(), 86400) * 86400; }   // faucet limits count per UTC day
/* Unspent bills past their valid-until date: no longer spendable, their value goes back to the printer's balance
   (the faucet reward they carried goes back to the site). Runs lazily at the start of every bill request. */
function bill_expire(): void {
    $now = time();
    $n = (int)bills_db()->query("SELECT COUNT(*) FROM bills x JOIN bill_batches b ON b.id=x.batch_id WHERE x.status='active' AND b.expires>0 AND b.expires<$now")->fetchColumn();
    if ($n === 0) return;
    eg_lock(function () use ($now) {
        $db = bills_db(); $db->beginTransaction();
        try {
            $rows = $db->query("SELECT x.serial, x.amount, b.player FROM bills x JOIN bill_batches b ON b.id=x.batch_id WHERE x.status='active' AND b.expires>0 AND b.expires<$now")->fetchAll(PDO::FETCH_ASSOC);
            $u = $db->prepare("UPDATE bills SET status='expired', voided_at=? WHERE serial=? AND status='active'");
            $c = $db->prepare('UPDATE eg_players SET balance=balance+?, updated=? WHERE id=?');
            foreach ($rows as $x) { $u->execute([$now, $x['serial']]); if ($u->rowCount() === 1) $c->execute([(int)$x['amount'], $now, $x['player']]); }
            $db->commit();
        } catch (Throwable $e) { $db->rollBack(); throw $e; }
    });
}
/* ---- cold wallet bills ---- */
// The bill's key is written into a standard EVOTE wallet file (v3: PBKDF2-SHA256 -> HMAC keystream + HMAC tag,
// byte-compatible with the Lite Wallet and the website wallet) locked with the short code printed under a cover.
function bill_wallet_file(string $seed, string $pub, string $code, bool $withCode = false): string {   // withCode: 'open' bills carry their code in the QR too
    $salt = random_bytes(16); $nonce = random_bytes(16); $iter = 20000;      // the code is random (~50 bits), so fewer rounds are fine
    $dk = hash_pbkdf2('sha256', $code, $salt, $iter, 64, true); $kE = substr($dk, 0, 32); $kM = substr($dk, 32);
    $plain = json_encode(['seed' => bin2hex($seed), 'pub' => $pub, 'label' => 'EVOTE bill', 'created' => time()], JSON_UNESCAPED_SLASHES);
    $ct = ''; for ($i = 0, $n = 0; $i < strlen($plain); $i += 32, $n++) $ct .= substr($plain, $i, 32) ^ substr(hash_hmac('sha256', 'ks3' . $nonce . pack('N', $n), $kE, true), 0, min(32, strlen($plain) - $i));
    $tag = hash_hmac('sha256', 'evote-wallet-v3' . $salt . $nonce . $ct, $kM, true);
    return json_encode(['format' => 'evote-wallet', 'version' => 3, 'pub' => $pub, 'kdf' => ['alg' => 'pbkdf2-hmac-sha256', 'salt' => base64_encode($salt), 'iter' => $iter],
                        'nonce' => base64_encode($nonce), 'ct' => base64_encode($ct), 'tag' => base64_encode($tag)] + ($withCode ? ['code' => $code] : []), JSON_UNESCAPED_SLASHES);
}
function bill_wallet_open(string $json, string $code): array {         // -> ['sk' => ..., 'pub' => address]
    $f = json_decode(trim($json), true);
    if (!is_array($f) || ($f['format'] ?? '') !== 'evote-wallet' || (int)($f['version'] ?? 0) !== 3) throw new EgError('that is not the wallet code from the back of a cold wallet bill');
    if (trim($code) === '' && is_string($f['code'] ?? null)) $code = $f['code'];      // a bill printed with its code in the open
    $code = strtoupper(preg_replace('/[\s-]/', '', $code) ?? '');
    $salt = base64_decode((string)($f['kdf']['salt'] ?? ''), true); $nonce = base64_decode((string)($f['nonce'] ?? ''), true);
    $ct = base64_decode((string)($f['ct'] ?? ''), true); $tag = base64_decode((string)($f['tag'] ?? ''), true); $iter = (int)($f['kdf']['iter'] ?? 0);
    if ($salt === false || $nonce === false || $ct === false || $tag === false || $iter < 1000 || $iter > 2000000) throw new EgError('damaged wallet code');
    $dk = hash_pbkdf2('sha256', $code, $salt, $iter, 64, true);
    if (!hash_equals(hash_hmac('sha256', 'evote-wallet-v3' . $salt . $nonce . $ct, substr($dk, 32), true), $tag)) throw new EgError('wrong code (it is the 10 letters/digits under the cover on the back)');
    $plain = ''; for ($i = 0, $n = 0; $i < strlen($ct); $i += 32, $n++) $plain .= substr($ct, $i, 32) ^ substr(hash_hmac('sha256', 'ks3' . $nonce . pack('N', $n), substr($dk, 0, 32), true), 0, min(32, strlen($ct) - $i));
    $w = json_decode($plain, true); $seed = is_array($w) ? hex2bin((string)($w['seed'] ?? '')) : false;
    if ($seed === false || strlen($seed) !== 32) throw new EgError('damaged wallet code');
    $kp = sodium_crypto_sign_seed_keypair($seed);
    return ['sk' => sodium_crypto_sign_secretkey($kp), 'pub' => eg_pub_id_from_raw(sodium_crypto_sign_publickey($kp))];
}
function bill_sym(string $sym): string { return $sym === '' ? 'EVOTE' : $sym; }
function bill_addr_ok(string $a): bool { return eg_raw_from_pub_id($a) !== null || (bool)preg_match('/^E2[0-9a-f]{64}$/', $a); }
/* what kind of coin each of an address's unspent coins is: hash => [asset ('' = EVOTE), sym, amount] (from the EVOTE server) */
function bill_coin_kinds(string $owner): array {
    $b = eg_evote('balance', ['pub' => $owner]); $m = [];
    foreach ($b['coins'] ?? [] as $c) $m[(string)$c['hash']] = ['asset' => '', 'sym' => 'EVOTE', 'amount' => (int)$c['amount']];
    foreach ($b['tokens'] ?? [] as $t) foreach ($t['coins'] ?? [] as $c) $m[(string)$c['hash']] = ['asset' => (string)$t['id'], 'sym' => (string)$t['symbol'], 'amount' => (int)$c['amount']];
    return $m;
}
/* move token coins from $key's address (the site's, or a cold bill's own key) to $dest. Logged first, so nothing is lost if it fails half way.
   $coins: [['hash','amount','asset','sym'], ...]  ->  ['moved' => n, 'amount' => sum, 'failed' => n, 'err' => text] */
function bill_forward(array $coins, string $dest, string $why, string $ref, ?array $key = null): array {
    $key = $key ?? eg_site_key(); if (!$key) throw new EgError('the site wallet is not loaded');
    if (!$coins) return ['moved' => 0, 'amount' => 0, 'failed' => 0, 'err' => ''];
    $db = bills_db(); $ids = [];
    $ins = $db->prepare('INSERT INTO tforwards(ts,coin,asset,sym,amount,src,dest,why,ref) VALUES(?,?,?,?,?,?,?,?,?)');
    foreach ($coins as $c) { $ins->execute([time(), $c['hash'], (string)($c['asset'] ?? ''), (string)($c['sym'] ?? ''), (int)$c['amount'], $key['pub'], $dest, $why, $ref]); $ids[$c['hash']] = (int)$db->lastInsertId(); }
    $lines = []; foreach ($coins as $c) $lines[$c['hash']] = eg_make_line($key, 'SIGNED_TRANSFER', [$c['hash'], $dest, (string)(int)$c['amount'], (string)(time() + 3600)]);
    $ok = []; $err = '';
    try {
        $res = eg_evote('redeem', ['lines' => array_values($lines)]);
        $byLine = []; foreach ($lines as $h => $l) $byLine[hash('sha256', $l)] = $h;
        foreach ($res['items'] ?? [] as $it) {
            $h = $byLine[$it['hash'] ?? ''] ?? null; if ($h === null) continue;
            if (in_array($it['status'] ?? '', ['deposited', 'token_received', 'already_redeemed'], true)) $ok[$h] = true;
            elseif (isset($it['err'])) $err = (string)$it['err'];
        }
    } catch (Throwable $e) { $err = $e->getMessage(); }
    $moved = 0; $sum = 0; $up = $db->prepare('UPDATE tforwards SET status=?, err=?, done_at=? WHERE id=?');
    foreach ($coins as $c) {
        $done = isset($ok[$c['hash']]); if ($done) { $moved++; $sum += (int)$c['amount']; }
        $up->execute([$done ? 'done' : 'failed', $done ? '' : ($err !== '' ? $err : 'not taken by the ledger'), time(), $ids[$c['hash']]]);
    }
    return ['moved' => $moved, 'amount' => $sum, 'failed' => count($coins) - $moved, 'err' => $err];
}
function bill_new_code(): string { $s = ''; for ($i = 0; $i < 10; $i++) $s .= BILL_B32[random_int(0, 31)]; return $s; }   // printed and typed exactly like this (Lite Wallet passphrase)
function bill_wcheck(string $serial): array {                           // public: what's at a cold wallet bill's address right now
    $serial = strtoupper(preg_replace('/[\s-]/', '', $serial) ?? '');
    $q = bills_db()->prepare('SELECT * FROM wbills WHERE serial=?'); $q->execute([$serial]); $w = $q->fetch(PDO::FETCH_ASSOC);
    if (!$w) { bill_log_scan($serial, 'unknown'); return ['valid' => false, 'state' => 'unknown', 'msg' => 'No cold wallet bill with this serial was printed here.']; }
    $sym = bill_sym((string)($w['sym'] ?? ''));
    $out = ['serial' => bill_fmt_serial($w['serial']), 'amount' => eg_fmt((int)$w['amount']), 'issued' => (int)$w['created'], 'addr' => $w['addr'], 'kind' => 'wallet',
            'codemode' => (string)($w['codemode'] ?? 'hidden'), 'sym' => $sym, 'asset' => (string)($w['asset'] ?? '')];
    if ($out['codemode'] === 'mature') {                 // the code is released here on its date (the key itself is only on the paper)
        $out['mature_at'] = (int)$w['mature_at'];
        if (time() >= (int)$w['mature_at']) { $out['code'] = (string)$w['code']; $out['note'] = 'Matured on ' . gmdate('Y-m-d', (int)$w['mature_at']) . ': the code for the back is ' . $w['code'] . '.'; }
        else $out['note'] = 'Locked until ' . gmdate('Y-m-d', (int)$w['mature_at']) . ' UTC: the code for the back appears on this page then.';
    } elseif ($out['codemode'] === 'open') $out['note'] = 'Its code is printed openly on the back: whoever holds the bill can take the coins.';
    try { $b = eg_evote('balance', ['pub' => $w['addr']]); }
    catch (Throwable $e) { return $out + ['valid' => false, 'state' => 'offline', 'msg' => 'The EVOTE ledger could not be reached just now (' . $e->getMessage() . '). The Lite Wallet can check this bill offline from its ledger copy.']; }
    $have = (int)($b['weight'] ?? 0) * EG_M;
    if ((string)($w['asset'] ?? '') !== '') { $have = 0; foreach ($b['tokens'] ?? [] as $t) if ((string)$t['id'] === $w['asset']) $have = (int)$t['amount'] * EG_M; }
    $out['holds'] = eg_fmt($have);
    if ($have >= (int)$w['amount']) return $out + ['valid' => true, 'state' => 'active', 'msg' => 'Genuine: ' . eg_fmt($have) . ' ' . $sym . ' are at this bill\'s own address on the ledger right now. Whoever has the code under the cover can move them.'];
    if ($have === 0 && $w['status'] !== 'swept') bills_db()->prepare("UPDATE wbills SET status='swept', swept_at=? WHERE serial=?")->execute([time(), $w['serial']]);
    bill_log_scan($w['serial'], $have === 0 ? 'swept' : 'partial');
    return $out + ['valid' => false, 'state' => $have === 0 ? 'swept' : 'partial', 'msg' => $have === 0 ? 'EMPTY: the coins were already moved off this bill - it has no value any more.' : 'Only ' . eg_fmt($have) . ' ' . $sym . ' (not ' . eg_fmt((int)$w['amount']) . ')E left on this bill (some were moved off).'];
}
function bill_log_scan(string $serial, string $state): void {     // forged / spent / void / expired / unknown scans, for the admin
    bills_db()->prepare('INSERT INTO bill_scans(ts,serial,state,ip) VALUES(?,?,?,?)')
        ->execute([time(), $serial, $state, substr(hash('sha256', 'bills|' . ($_SERVER['REMOTE_ADDR'] ?? '')), 0, 12)]);
}
function bill_base_url(): string {
    $u = trim(bill_setting('url'));
    if ($u !== '') return $u;
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $path = strtok((string)($_SERVER['REQUEST_URI'] ?? '/'), '?');
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $path;
}

/* ---------------- signing ---------------- */
/* The site's bill key (Ed25519). Made once; the secret half is sealed with the site's master key. */
function bill_keypair(): array {
    if (eg_meta_get('bill_sk_box') === null) {
        eg_lock(function () {
            if (eg_meta_get('bill_sk_box') !== null) return;
            $kp = sodium_crypto_sign_keypair();
            eg_meta_set('bill_sk_box', eg_seal(sodium_crypto_sign_secretkey($kp)));
            eg_meta_set('bill_pk', bin2hex(sodium_crypto_sign_publickey($kp)));
        });
    }
    $sk = eg_unseal((string)eg_meta_get('bill_sk_box'));
    if ($sk === null) throw new EgError('the bill signing key cannot be opened (master key changed?)');
    return ['sk' => $sk, 'pk' => hex2bin((string)eg_meta_get('bill_pk'))];
}
function bill_pk_hex(): string { if (eg_meta_get('bill_pk') === null) bill_keypair(); return (string)eg_meta_get('bill_pk'); }
const BILL_B32 = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';   // Crockford base32 (no I, L, O, U)
function bill_new_serial(): string {
    $bits = ''; foreach (str_split(random_bytes(10)) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    $s = ''; for ($i = 0; $i < 80; $i += 5) $s .= BILL_B32[bindec(substr($bits, $i, 5))];
    return $s;
}
function bill_fmt_serial(string $s): string { return implode('-', str_split($s, 4)); }
function bill_msg(string $serial, int $amount, int $issued): string { return "EVB1|$serial|$amount|$issued"; }
function b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function b64u_dec(string $s): string { return (string)base64_decode(strtr($s, '-_', '+/'), true); }
function bill_token(array $b): string { return 'EVB1.' . $b['serial'] . '.' . (int)$b['amount'] . '.' . (int)$b['issued'] . '.' . $b['sig']; }
function bill_link(array $b, string $base): string { return $base . '?bill=' . bill_token($b); }

/* What was scanned / pasted / typed: a full link, the signed code, or just the serial from the paper. */
function bill_parse_input(string $in): array {
    $in = trim($in);
    if (preg_match('/EVB1\.([0-9A-Z]{16})\.(\d{1,12})\.(\d{9,11})\.([A-Za-z0-9_-]{86})/', $in, $m))
        return ['kind' => 'code', 'serial' => $m[1], 'amount' => (int)$m[2], 'issued' => (int)$m[3], 'sig' => $m[4]];
    $s = strtoupper(preg_replace('/[\s-]/', '', $in) ?? '');
    $s = strtr($s, ['O' => '0', 'I' => '1', 'L' => '1']);                 // the usual misreads of a typed serial
    if (preg_match('/^[0-9A-HJKMNP-TV-Z]{16}$/', $s)) return ['kind' => 'serial', 'serial' => $s];
    return ['kind' => 'bad'];
}
function bill_sig_ok(array $c): bool {
    $sig = b64u_dec($c['sig']);
    return strlen($sig) === SODIUM_CRYPTO_SIGN_BYTES
        && sodium_crypto_sign_verify_detached($sig, bill_msg($c['serial'], $c['amount'], $c['issued']), hex2bin(bill_pk_hex()));
}
/* The full answer for one bill: is it genuine, how much, and can it still be spent. */
function bill_check(string $input): array {
    $c = bill_parse_input($input);
    if ($c['kind'] === 'bad') return ['valid' => false, 'state' => 'unreadable', 'msg' => 'That is not a bill code or serial number.'];
    if ($c['kind'] === 'code' && !bill_sig_ok($c)) {
        bill_log_scan($c['serial'], 'forged');
        return ['valid' => false, 'state' => 'forged', 'msg' => 'NOT GENUINE: the signature does not match. The code was edited or made by someone else.'];
    }
    $q = bills_db()->prepare('SELECT x.*, b.expires, b.player FROM bills x JOIN bill_batches b ON b.id=x.batch_id WHERE x.serial=?'); $q->execute([$c['serial']]); $b = $q->fetch(PDO::FETCH_ASSOC);
    if (!$b) { bill_log_scan($c['serial'], 'unknown'); return ['valid' => false, 'state' => 'unknown', 'msg' => 'No bill with this serial was printed here.']; }
    if ($c['kind'] === 'code' && ((int)$b['amount'] !== $c['amount'] || (int)$b['issued'] !== $c['issued'] || $b['sig'] !== $c['sig'])) {
        bill_log_scan($c['serial'], 'forged');
        return ['valid' => false, 'state' => 'forged', 'msg' => 'NOT GENUINE: the code does not match the bill on record.'];
    }
    $out = ['serial' => bill_fmt_serial($b['serial']), 'amount' => eg_fmt((int)$b['amount']), 'issued' => (int)$b['issued'], 'by_serial' => $c['kind'] === 'serial',
            'expires' => (int)$b['expires'], 'faucet' => (int)$b['faucet'] > 0 ? eg_fmt((int)$b['faucet']) : null];
    if ($b['status'] === 'active' && (int)$b['expires'] > 0 && (int)$b['expires'] < time()) $b['status'] = 'expired';   // (the sweep catches up on the next request)
    if ($b['status'] === 'active') return $out + ['valid' => true, 'state' => 'active', 'msg' => 'Genuine and not spent yet.'
        . ((int)$b['expires'] > 0 ? ' Valid until ' . gmdate('Y-m-d', (int)$b['expires']) . ' (UTC).' : '')
        . ((int)$b['faucet'] > 0 ? (bill_setting('floader') === '1'
            ? ' Carries a ' . eg_fmt((int)$b['faucet']) . ' faucet reward, paid when the bill is loaded with the camera on the Load a bill page.'
            : ' Carries a ' . eg_fmt((int)$b['faucet']) . ' faucet reward for whoever redeems it (not the printer).') : '')];
    bill_log_scan($b['serial'], $b['status']);
    if ($b['status'] === 'held') return $out + ['valid' => false, 'state' => 'held', 'msg' => 'Genuine. It was just loaded with the camera and is waiting for the site\'s review - it can\'t be redeemed again meanwhile.'];
    if ($b['status'] === 'redeemed') return $out + ['valid' => false, 'state' => 'redeemed', 'when' => (int)$b['redeemed_at'], 'msg' => 'Genuine, but ALREADY REDEEMED - it has no value any more.'];
    if ($b['status'] === 'expired') return $out + ['valid' => false, 'state' => 'expired', 'when' => (int)$b['expires'], 'msg' => 'Genuine, but EXPIRED on ' . gmdate('Y-m-d', (int)$b['expires']) . ' - its value went back to the person who printed it.'];
    return $out + ['valid' => false, 'state' => 'void', 'when' => (int)$b['voided_at'], 'msg' => 'This bill was VOIDED by the site' . ($b['void_reason'] ? ' (' . $b['void_reason'] . ')' : '') . ' - it has no value.'];
}
function bill_rate_limit(): void {
    $ip = hash('sha256', 'bills|' . ($_SERVER['REMOTE_ADDR'] ?? ''));
    $db = bills_db(); $now = time();
    if (random_int(1, 50) === 1) $db->prepare('DELETE FROM bill_checks WHERE ts<?')->execute([$now - 120]);
    $q = $db->prepare('SELECT COUNT(*) FROM bill_checks WHERE ip=? AND ts>?'); $q->execute([$ip, $now - 60]);
    $n = (int)$q->fetchColumn(); $q->closeCursor();
    if ($n >= BILL_CHECKS_PER_MIN) throw new EgError('too many checks from your address - wait a minute');
    $db->prepare('INSERT INTO bill_checks(ip,ts) VALUES(?,?)')->execute([$ip, $now]);
}

/* ---------------- templates ---------------- */
function bill_tpl_dir(): string { $d = EG_DATA_DIR . '/templates'; if (!is_dir($d)) mkdir($d, 0700, true); return $d; }
function bill_tpl_key(string $k): ?string {            // 'all' or a denomination in milli-weight
    if ($k === 'all') return 'all';
    $m = eg_parse_amount($k); return ($m !== null && $m > 0) ? (string)$m : null;
}
/* [jpeg bytes, true if it is the built-in design] for a denomination + side. Own uploads win:
   one for this denomination, else one for all denominations, else the built-in EVOTE design. */
function bill_template(int $denom, string $side): array {
    foreach ([(string)$denom, 'all'] as $k) { $f = bill_tpl_dir() . "/{$k}_{$side}.jpg"; if (is_file($f)) return [file_get_contents($f), false]; }
    $f = bill_tpl_dir() . "/builtin_{$side}_v1.jpg";
    if (!is_file($f)) file_put_contents($f, bill_builtin_jpeg($side));
    return [file_get_contents($f), true];
}
/* The built-in design: guilloche border + rosette, drawn with GD. All text is added in the PDF. */
function bill_builtin_jpeg(string $side): string {
    $W = 1400; $H = 596; $im = imagecreatetruecolor($W, $H); imageantialias($im, true);
    $paper = imagecolorallocate($im, 243, 239, 226); $teal = imagecolorallocate($im, 18, 88, 84);
    $band = imagecolorallocate($im, 205, 226, 218); $gold = imagecolorallocate($im, 176, 140, 60); $lite = imagecolorallocate($im, 196, 216, 208);
    imagefill($im, 0, 0, $paper);
    $b = 34;                                                           // border band
    imagefilledrectangle($im, 0, 0, $W - 1, $b, $band); imagefilledrectangle($im, 0, $H - 1 - $b, $W - 1, $H - 1, $band);
    imagefilledrectangle($im, 0, 0, $b, $H - 1, $band); imagefilledrectangle($im, $W - 1 - $b, 0, $W - 1, $H - 1, $band);
    for ($k = 0; $k < 5; $k++) {                                       // interlaced waves in the band
        $ph = $k * 1.26; $px = null; $pyT = $pyB = null;
        for ($x = 0; $x <= $W; $x += 3) {
            $yT = (int)round($b / 2 + 12 * sin($x / 17 + $ph)); $yB = $H - 1 - $yT;
            if ($px !== null) { imageline($im, $px, $pyT, $x, $yT, $teal); imageline($im, $px, $pyB, $x, $yB, $teal); }
            $px = $x; $pyT = $yT; $pyB = $yB;
        }
        $py = null; $pxL = $pxR = null;
        for ($y = 0; $y <= $H; $y += 3) {
            $xL = (int)round($b / 2 + 12 * sin($y / 17 + $ph)); $xR = $W - 1 - $xL;
            if ($py !== null) { imageline($im, $pxL, $py, $xL, $y, $teal); imageline($im, $pxR, $py, $xR, $y, $teal); }
            $py = $y; $pxL = $xL; $pxR = $xR;
        }
    }
    imagesetthickness($im, 4); imagerectangle($im, $b + 8, $b + 8, $W - $b - 9, $H - $b - 9, $teal);
    imagesetthickness($im, 1); imagerectangle($im, $b + 15, $b + 15, $W - $b - 16, $H - $b - 16, $gold);
    $rose = function (int $cx, int $cy, int $R) use ($im, $lite) {     // rose curves, rotated copies
        for ($i = 0; $i < 18; $i++) {
            $rot = $i * M_PI / 18; $pxr = null; $pyr = null;
            for ($t = 0; $t <= 360; $t += 2) {
                $th = deg2rad($t); $r = $R * (0.55 + 0.45 * cos(5 * $th));
                $x = (int)round($cx + $r * cos($th + $rot)); $y = (int)round($cy + $r * sin($th + $rot) * 0.82);
                if ($pxr !== null) imageline($im, $pxr, $pyr, $x, $y, $lite);
                $pxr = $x; $pyr = $y;
            }
        }
    };
    if ($side === 'front') $rose(330, (int)($H / 2), 200); else $rose((int)($W / 2), (int)($H / 2), 230);
    ob_start(); imagejpeg($im, null, 88); $j = (string)ob_get_clean(); imagedestroy($im);
    return $j;
}
function bill_image_to_jpeg(string $bytes): ?string {
    $img = @imagecreatefromstring($bytes); if (!$img) return null;
    $w = imagesx($img); $h = imagesy($img);
    if ($w < 200 || $h < 80 || $w > 6000 || $h > 4000) { imagedestroy($img); return null; }
    $bg = imagecreatetruecolor($w, $h); imagefill($bg, 0, 0, imagecolorallocate($bg, 255, 255, 255));
    imagecopy($bg, $img, 0, 0, 0, 0, $w, $h);
    ob_start(); imagejpeg($bg, null, 92); $j = (string)ob_get_clean(); imagedestroy($img); imagedestroy($bg);
    return $j;
}

/* ---------------- PDF ---------------- */
final class BillPDF {
    private string $buf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
    private array $off = []; private int $n = 0; private array $kids = []; private array $fonts = [];
    private int $pagesId; private int $catalogId;
    public function __construct() {
        $this->catalogId = ++$this->n; $this->pagesId = ++$this->n;
        foreach (['F1' => 'Helvetica', 'F2' => 'Helvetica-Bold', 'F3' => 'Courier-Bold'] as $k => $f)
            $this->fonts[$k] = $this->add("<< /Type /Font /Subtype /Type1 /BaseFont /$f /Encoding /WinAnsiEncoding >>");
    }
    private function put(int $id, string $c): void { $this->off[$id] = strlen($this->buf); $this->buf .= "$id 0 obj\n$c\nendobj\n"; }
    public function add(string $c): int { $id = ++$this->n; $this->put($id, $c); return $id; }
    public function image(string $jpeg): int {
        $im = imagecreatefromstring($jpeg); $w = imagesx($im); $h = imagesy($im); imagedestroy($im);
        return $this->add("<< /Type /XObject /Subtype /Image /Width $w /Height $h /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length " . strlen($jpeg) . " >>\nstream\n$jpeg\nendstream");
    }
    public function page(string $content, array $xobj): void {
        $s = $this->add('<< /Length ' . strlen($content) . " >>\nstream\n$content\nendstream");
        $x = ''; foreach ($xobj as $k => $id) $x .= "/$k $id 0 R ";
        $f = ''; foreach ($this->fonts as $k => $id) $f .= "/$k $id 0 R ";
        $this->kids[] = $this->add("<< /Type /Page /Parent {$this->pagesId} 0 R /MediaBox [0 0 " . BILL_PAGE_W . ' ' . BILL_PAGE_H . "] /Resources << /Font << $f>> /XObject << $x>> >> /Contents $s 0 R >>");
    }
    public function output(): string {
        $this->put($this->pagesId, '<< /Type /Pages /Kids [' . implode(' ', array_map(fn($k) => "$k 0 R", $this->kids)) . '] /Count ' . count($this->kids) . ' >>');
        $this->put($this->catalogId, "<< /Type /Catalog /Pages {$this->pagesId} 0 R >>");
        $xref = strlen($this->buf);
        $out = $this->buf . "xref\n0 " . ($this->n + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= $this->n; $i++) $out .= sprintf("%010d 00000 n \n", $this->off[$i] ?? 0);
        return $out . "trailer\n<< /Size " . ($this->n + 1) . " /Root {$this->catalogId} 0 R >>\nstartxref\n$xref\n%%EOF\n";
    }
}
function pn(float $v): string { return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.') ?: '0'; }
function pdf_str(string $s): string {
    $s = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $s) ?: $s;
    return '(' . str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', '', ''], $s) . ')';
}
function pdf_w(string $s, float $size, string $font): float {   // approximate width (Helvetica metrics), for centering
    if ($font === 'F3') return strlen($s) * 0.6 * $size;
    $w = 0.0;
    foreach (str_split($s) as $ch) {
        if (ctype_digit($ch)) $w += 0.556; elseif ($ch === '.' || $ch === ',' || $ch === ' ') $w += 0.278;
        elseif (ctype_upper($ch)) $w += $font === 'F2' ? 0.72 : 0.67; elseif ($ch === '-' || $ch === ':') $w += 0.333; else $w += 0.53;
    }
    return $w * $size;
}
function pdf_text(string $font, float $size, float $x, float $y, string $s, string $rgb = '0 0 0', bool $center = false): string {
    if ($center) $x -= pdf_w($s, $size, $font) / 2;
    return "BT $rgb rg /$font " . pn($size) . ' Tf ' . pn($x) . ' ' . pn($y) . ' Td ' . pdf_str($s) . " Tj ET\n";
}
/* QR code as vector squares (crisp at any print size), with its 4-module quiet zone. */
function pdf_qr(string $text, float $x, float $y, float $size, string $ecc = 'Q'): string {
    $m = QRCode::encode($text, $ecc)->getMatrix(); $n = count($m); $q = 4; $mod = $size / ($n + 2 * $q);
    $ops = 'q 1 1 1 rg ' . pn($x) . ' ' . pn($y) . ' ' . pn($size) . ' ' . pn($size) . " re f 0 0 0 rg\n";
    for ($r = 0; $r < $n; $r++) {
        for ($c = 0; $c < $n; ) {
            if (!$m[$r][$c]) { $c++; continue; }
            $s = $c; while ($c < $n && $m[$r][$c]) $c++;
            $ops .= sprintf("%.3F %.3F %.3F %.3F re\n", $x + ($q + $s) * $mod, $y + $size - ($q + $r + 1) * $mod - 0.01, ($c - $s) * $mod, $mod + 0.02);
        }
    }
    return $ops . "f Q\n";
}
/* One batch -> duplex PDF. Odd pages = fronts, even pages = backs (columns mirrored: long-edge flip). */
function bill_pdf(array $batch, array $bills): string {
    $L = BILL_LAYOUTS[$batch['layout']] ?? BILL_LAYOUTS['large'];
    $cols = $L['cols']; $rows = $L['rows']; $w = $L['w']; $h = $L['h']; $per = $cols * $rows;
    $gx = (BILL_PAGE_W - $cols * $w) / ($cols + 1); $gy = (BILL_PAGE_H - $rows * $h) / ($rows + 1);
    $pdf = new BillPDF();
    [$fj, $fBuilt] = bill_template((int)$batch['denom'], 'front'); [$bj, $bBuilt] = bill_template((int)$batch['denom'], 'back');
    $fid = $pdf->image($fj); $bid = $pdf->image($bj);
    $amount = eg_fmt((int)$batch['denom']); $host = (string)(parse_url($batch['base_url'], PHP_URL_HOST) ?: '');
    $teal = '0.07 0.345 0.33'; $gold = '0.62 0.48 0.18';
    $cell = function (int $i, bool $back) use ($cols, $w, $h, $gx, $gy, $per): array {
        $k = $i % $per; $r = intdiv($k, $cols); $c = $k % $cols; if ($back) $c = $cols - 1 - $c;
        return [$gx + $c * ($w + $gx), BILL_PAGE_H - ($r + 1) * ($h + $gy)];
    };
    foreach (array_chunk($bills, $per) as $sheet) {
        foreach (['front', 'back'] as $side) {
            $ops = '';
            foreach ($sheet as $i => $b) {
                [$x, $y] = $cell($i, $side === 'back');
                $ops .= 'q ' . pn($w) . ' 0 0 ' . pn($h) . ' ' . pn($x) . ' ' . pn($y) . ' cm /' . ($side === 'front' ? 'TF' : 'TB') . " Do Q\n";
                $ops .= '0.6 0.6 0.6 RG 0.4 w ' . pn($x) . ' ' . pn($y) . ' ' . pn($w) . ' ' . pn($h) . " re S\n";    // cut line
                $serial = bill_fmt_serial($b['serial']);
                if ($side === 'front') {
                    $pw = $w * 0.31; $px = $x + $w - $pw - $w * 0.045; $py = $y + $h * 0.1; $ph = $h * 0.8;
                    $ops .= '1 1 1 rg ' . $teal . ' RG 0.8 w ' . pn($px) . ' ' . pn($py) . ' ' . pn($pw) . ' ' . pn($ph) . " re B\n";
                    $qs = min($pw * 0.9, $ph * 0.74); $qx = $px + ($pw - $qs) / 2; $qy = $py + $ph - $qs - ($pw - $qs) / 2;
                    $ops .= pdf_qr(bill_link($b, $batch['base_url']), $qx, $qy, $qs);
                    $ops .= pdf_text('F2', $h * 0.062, $px + $pw / 2, $py + $ph * 0.12, $amount . ' EVOTE', $teal, true);
                    $ops .= pdf_text('F3', $h * 0.042, $px + $pw / 2, $py + $ph * 0.03, $serial, '0 0 0', true);
                    $tx = $x + $w * 0.075;
                    if ((int)($b['sec'] ?? 0) === 1) {                     // faucet bill: the 2 security codes for the bill loader
                        $G = bill_sec_geom($batch['layout']);
                        foreach (['A', 'B'] as $pos) $ops .= pdf_qr(bill_sec_code($b['serial'], $pos), $x + $G[$pos][0], $y + $h - $G[$pos][1] - $G['s'], $G['s'], 'M');
                        $tx = $x + $G['tx'];
                    }
                    $extra = trim(((int)($batch['expires'] ?? 0) > 0 ? 'VALID UNTIL ' . gmdate('Y-m-d', (int)$batch['expires']) : '') . ((int)($b['faucet'] ?? 0) > 0 ? '  +' . eg_fmt((int)$b['faucet']) . ' FAUCET' : ''));
                    if ($extra !== '') { $ew = pdf_w($extra, $h * 0.04, 'F2') + 8; $ey = $y + $h * 0.025;
                        $ops .= '1 1 1 rg ' . pn($tx - 4) . ' ' . pn($ey - 2) . ' ' . pn($ew) . ' ' . pn($h * 0.055) . " re f\n";
                        $ops .= pdf_text('F2', $h * 0.04, $tx, $ey + $h * 0.008, $extra, '0.55 0.1 0.1'); }
                    if ($fBuilt) {
                        $ops .= pdf_text('F2', $h * 0.13, $tx, $y + $h * 0.70, 'EVOTE', $teal);
                        $ops .= pdf_text('F2', $h * 0.30, $tx, $y + $h * 0.36, $amount, $teal);
                        $room = $px - $tx - 6;
                        foreach (['BEARER BILL - SCAN THE CODE TO CHECK IT', 'SCAN THE CODE TO CHECK IT', 'SCAN TO CHECK'] as $hint) if (pdf_w($hint, $h * 0.05, 'F1') <= $room) break;
                        $ops .= pdf_text('F1', $h * 0.05, $tx, $y + $h * 0.24, $hint, $gold);
                        $ops .= pdf_text('F1', $h * 0.045, $tx, $y + $h * 0.155, 'Issued ' . gmdate('Y-m-d', (int)$b['issued']) . ($host !== '' ? ' - ' . $host : ''), '0.25 0.25 0.25');
                    }
                } else {
                    if ($bBuilt) {
                        $cx = $x + $w / 2;
                        $ops .= pdf_text('F2', $h * 0.1, $cx, $y + $h * 0.74, 'EVOTE BILL', $teal, true);
                        $ops .= pdf_text('F2', $h * 0.3, $cx, $y + $h * 0.38, $amount, $teal, true);
                        $ops .= pdf_text('F1', $h * 0.046, $cx, $y + $h * 0.22, 'Check it before you accept it: scan the code on the front.', '0.2 0.2 0.2', true);
                        $ops .= pdf_text('F1', $h * 0.046, $cx, $y + $h * 0.155, 'Only the first redemption counts - a copied bill is worthless once used.', '0.2 0.2 0.2', true);
                    }
                    $sw = pdf_w($serial, $h * 0.05, 'F3') + 10;
                    $ops .= '1 1 1 rg ' . pn($x + ($w - $sw) / 2) . ' ' . pn($y + $h * 0.07) . ' ' . pn($sw) . ' ' . pn($h * 0.07) . " re f\n";
                    $ops .= pdf_text('F3', $h * 0.05, $x + $w / 2, $y + $h * 0.088, $serial, '0 0 0', true);
                }
            }
            $pdf->page($ops, $side === 'front' ? ['TF' => $fid] : ['TB' => $bid]);
        }
    }
    return $pdf->output();
}

/* Cold wallet bills: every bill gets a fresh key and real coins sent to its own address. The coins for the
   whole job are planned from one snapshot first, so a job is funded completely or not started. The keys
   only ever exist in this request and in the PDF it returns - nothing is stored that could spend them. */
function bill_print_wallet(int $denom, int $count, int $fee, string $mode = 'hidden', int $matureAt = 0): array {
    if ($denom % EG_M !== 0) throw new EgError('cold wallet bills hold real coins, and coins are whole EVOTE - pick 1 or more');
    $w = intdiv($denom, EG_M); $cost = $count * ($denom + $fee);
    return eg_lock(function () use ($denom, $w, $count, $fee, $cost, $mode, $matureAt) {
        $p = eg_player(); if (!$p) throw new EgError('no wallet - reload the page');
        $key = eg_site_key(); if (!$key) throw new EgError('the site wallet is not loaded');
        if ((int)$p['balance'] < $cost) throw new EgError('not enough balance: ' . $count . ' bill(s) cost ' . eg_fmt($cost) . ' weight - deposit first');
        $coins = eg_holdings()['coins']; $plans = [];
        for ($i = 0; $i < $count; $i++) {
            $pl = eg_pick_coins($coins, $w);
            if (!$pl['exact']) throw new EgError("the site's coins can't make " . ($count > 1 ? "$count bills of $w" : "a bill of $w") . ' right now (coins can\'t be split' . ($i ? ", only $i would work" : '') . '). Try fewer or another value; nothing was charged.');
            $plans[] = $pl['exact']; $used = array_column($pl['exact'], 'hash');
            $coins = array_values(array_filter($coins, fn($c) => !in_array($c['hash'], $used, true)));
        }
        $db = bills_db(); $base = bill_base_url(); $items = [];
        $db->beginTransaction();
        try {
            $u = $db->prepare('UPDATE eg_players SET balance=balance-?, updated=? WHERE id=? AND balance>=?'); $u->execute([$cost, time(), $p['id'], $cost]);
            if ($u->rowCount() !== 1) throw new EgError('not enough balance - deposit first');
            $db->prepare('INSERT INTO bill_batches(player,denom,count,fee,layout,base_url,created,kind) VALUES(?,?,?,?,?,?,?,?)')->execute([$p['id'], $denom, $count, $fee, 'large', $base, time(), 'wallet']);
            $bid = (int)$db->lastInsertId();
            $ins = $db->prepare('INSERT INTO wbills(serial,batch_id,addr,amount,created,status,codemode,mature_at,code) VALUES(?,?,?,?,?,?,?,?,?)');
            foreach ($plans as $plan) {
                $seed = random_bytes(32); $kp = sodium_crypto_sign_seed_keypair($seed); $addr = eg_pub_id_from_raw(sodium_crypto_sign_publickey($kp));
                $serial = bill_new_serial(); $code = bill_new_code();
                $ins->execute([$serial, $bid, $addr, $denom, time(), 'pending', $mode, $matureAt, $mode === 'mature' ? $code : null]);
                $items[] = ['serial' => $serial, 'addr' => $addr, 'code' => $code, 'wallet' => bill_wallet_file($seed, $addr, $code, $mode === 'open'), 'plan' => $plan,
                            'issued' => time(), 'mode' => $mode, 'mature' => $matureAt];
                sodium_memzero($seed);
            }
            $db->commit();
        } catch (Throwable $e) { $db->rollBack(); throw $e; }
        $failed = 0; $err = '';
        foreach ($items as &$it) {                 // each bill: its own transfer lines to its own address
            try {
                $lines = array_map(fn($c) => eg_make_line($key, 'SIGNED_TRANSFER', [$c['hash'], $it['addr'], (string)$c['amount'], (string)(time() + 3600)]), $it['plan']);
                $r = eg_evote('redeem', ['lines' => $lines, 'to' => $it['addr']]);
                if ((int)($r['to']['weight'] ?? 0) < $w) throw new RuntimeException('the ledger did not take all of the coins');
                $it['funded'] = true;
            } catch (Throwable $e) { $it['funded'] = false; $failed++; $err = $e->getMessage(); }
            $db->prepare('UPDATE wbills SET status=? WHERE serial=?')->execute([$it['funded'] ? 'funded' : 'failed', $it['serial']]);
        }
        unset($it);
        if ($failed) $db->prepare('UPDATE eg_players SET balance=balance+?, updated=? WHERE id=?')->execute([$failed * ($denom + $fee), time(), $p['id']]);
        $ok = array_values(array_filter($items, fn($x) => $x['funded']));
        $pdf = $ok ? bill_wallet_pdf(['id' => $bid, 'denom' => $denom, 'base_url' => $base], $ok) : '';
        return ['batch' => $bid, 'count' => count($ok), 'failed' => $failed, 'err' => $err, 'cost' => eg_fmt(count($ok) * ($denom + $fee)), 'pdf' => base64_encode($pdf)];
    });
}
function bill_sym_size(string $sym, float $size): float { $n = strlen($sym); return $n <= 5 ? $size : $size * 5 / $n; }   // long symbols print smaller
/* a token voucher that funds cold bills: one signer, one token, every coin still theirs and not expired.
   (Its signatures are checked by the EVOTE ledger when the coins are taken - all or nothing, the rest goes back.) */
function bill_tfund_status(array $lines): array {
    $signer = null; $toks = []; $exp = PHP_INT_MAX;
    foreach ($lines as $l => $p) {
        if ($signer !== null && $signer !== $p[2]) throw new EgError('all coins of the voucher must come from one wallet address');
        if (!ctype_digit($p[7]) || !ctype_digit($p[8])) throw new EgError('that is not a valid voucher');
        $signer = $p[2]; $toks[$p[5]] = (int)$p[7]; $exp = min($exp, (int)$p[8]);
    }
    if ($exp < time() + 300) throw new EgError('this voucher has expired (or expires within minutes) - make a new one');
    $kinds = bill_coin_kinds((string)$signer); $asset = null; $sym = 'EVOTE';
    foreach ($toks as $tok => $a) {
        if (!isset($kinds[$tok]) || $kinds[$tok]['amount'] !== $a) throw new EgError('the voucher\'s coins are not all in the signer\'s wallet any more (spent elsewhere, or already used) - make a new voucher');
        if ($asset !== null && $asset !== $kinds[$tok]['asset']) throw new EgError('one kind of coin per print job: a single token');
        $asset = $kinds[$tok]['asset']; $sym = $kinds[$tok]['sym'];
    }
    return ['valid' => true, 'asset' => (string)$asset, 'sym' => $sym, 'signer' => (string)$signer];
}
function bill_print_token_wallet(string $voucher, int $w, int $count, int $fee, string $mode, int $matureAt): array {
    if ($w < 1) throw new EgError('a token bill holds whole token coins: 1 or more');
    $lines = vbill_lines_from($voucher, true);
    if (!$lines) throw new EgError('paste a voucher of your token coins made out to this site\'s address: ' . eg_site_addr());
    $st = bill_tfund_status($lines);
    if ($st['asset'] === '') throw new EgError('that voucher holds EVOTE - for EVOTE cold bills choose "EVOTE" as the coin (paid from your balance here)');
    $asset = $st['asset']; $sym = $st['sym']; $signer = $st['signer'];
    $pool = []; foreach ($lines as $l => $p) $pool[] = ['hash' => $p[5], 'amount' => (int)$p[7], 'updated' => 0, 'asset' => $asset, 'sym' => $sym];
    $plans = []; $left = $pool;
    for ($i = 0; $i < $count; $i++) {
        $pl = eg_pick_coins($left, $w);
        if (!$pl['exact']) throw new EgError("the voucher's coins (" . implode(', ', array_map(fn($c) => $c['amount'], $pool)) . " $sym) can't make "
            . ($count > 1 ? "$count bills of $w" : "a bill of $w") . ($i ? " (only $i)" : '') . ' - coins can\'t be split. Make a voucher whose coins add up exactly.');
        $plans[] = $pl['exact']; $used = array_column($pl['exact'], 'hash');
        $left = array_values(array_filter($left, fn($c) => !in_array($c['hash'], $used, true)));
    }
    return eg_lock(function () use ($lines, $plans, $left, $w, $count, $fee, $mode, $matureAt, $asset, $sym, $signer) {
        $p = eg_player(); if (!$p) throw new EgError('no wallet - reload the page');
        $site = eg_site_addr(); if (!eg_site_key()) throw new EgError('the site wallet is not loaded');
        $cost = $count * $fee;
        if ((int)$p['balance'] < $cost) throw new EgError('not enough balance for the printing fee: ' . eg_fmt($cost) . ' weight - deposit first');
        $db = bills_db(); $base = bill_base_url(); $items = [];
        $db->beginTransaction();
        try {
            if ($cost > 0) { $u = $db->prepare('UPDATE eg_players SET balance=balance-?, updated=? WHERE id=? AND balance>=?'); $u->execute([$cost, time(), $p['id'], $cost]);
                             if ($u->rowCount() !== 1) throw new EgError('not enough balance - deposit first'); }
            $db->prepare('INSERT INTO bill_batches(player,denom,count,fee,layout,base_url,created,kind) VALUES(?,?,?,?,?,?,?,?)')->execute([$p['id'], $w * EG_M, $count, $fee, 'large', $base, time(), 'wallet']);
            $bid = (int)$db->lastInsertId();
            $ins = $db->prepare('INSERT INTO wbills(serial,batch_id,addr,amount,created,status,codemode,mature_at,code,asset,sym) VALUES(?,?,?,?,?,?,?,?,?,?,?)');
            foreach ($plans as $plan) {
                $seed = random_bytes(32); $kp = sodium_crypto_sign_seed_keypair($seed); $addr = eg_pub_id_from_raw(sodium_crypto_sign_publickey($kp));
                $serial = bill_new_serial(); $code = bill_new_code();
                $ins->execute([$serial, $bid, $addr, $w * EG_M, time(), 'pending', $mode, $matureAt, $mode === 'mature' ? $code : null, $asset, $sym]);
                $items[] = ['serial' => $serial, 'addr' => $addr, 'code' => $code, 'wallet' => bill_wallet_file($seed, $addr, $code, $mode === 'open'), 'plan' => $plan,
                            'issued' => time(), 'mode' => $mode, 'mature' => $matureAt];
                sodium_memzero($seed);
            }
            $db->commit();
        } catch (Throwable $e) { $db->rollBack(); throw $e; }
        // 1) the voucher's coins come to this site (for a moment)
        $res = eg_evote('redeem', ['raw' => implode("\n", array_keys($lines))]);
        $got = []; $why = '';
        foreach ($res['items'] ?? [] as $it) {
            if (($it['to'] ?? '') === $site && in_array($it['status'] ?? '', ['token_received', 'deposited'], true)) $got[(string)$it['coin']] = true;
            elseif (isset($it['err'])) $why = (string)$it['err'];
        }
        $all = array_merge(array_merge(...$plans), $left);
        if (count($got) !== count($all)) {               // not all taken: give back what came, refund the fee, no bills
            bill_forward(array_values(array_filter($all, fn($c) => isset($got[$c['hash']]))), $signer, 'refund', 'batch ' . $bid);
            $db->prepare("UPDATE wbills SET status='failed' WHERE batch_id=?")->execute([$bid]);
            if ($cost > 0) $db->prepare('UPDATE eg_players SET balance=balance+?, updated=? WHERE id=?')->execute([$cost, time(), $p['id']]);
            throw new EgError('the ledger did not take the voucher' . ($why !== '' ? ': ' . $why : '') . ' - nothing was printed' . ($got ? ' and the coins that came were sent back' : ''));
        }
        // 2) each bill's coins go on to its own address; 3) the rest goes back to the voucher's signer
        $failed = 0; $err = '';
        foreach ($items as &$it) {
            $f = bill_forward($it['plan'], $it['addr'], 'cold', $it['serial']);
            $it['funded'] = $f['failed'] === 0;
            if (!$it['funded']) { $failed++; $err = $f['err'];
                $back = []; $q = $db->prepare("SELECT coin FROM tforwards WHERE ref=? AND why='cold' AND status='done'"); $q->execute([$it['serial']]); $arrived = array_flip($q->fetchAll(PDO::FETCH_COLUMN)); $q->closeCursor();
                foreach ($it['plan'] as $c) if (!isset($arrived[$c['hash']])) $back[] = $c;
                bill_forward($back, $signer, 'refund', $it['serial']);
            }
            $db->prepare('UPDATE wbills SET status=? WHERE serial=?')->execute([$it['funded'] ? 'funded' : 'failed', $it['serial']]);
        }
        unset($it);
        $lf = bill_forward($left, $signer, 'leftover', 'batch ' . $bid);
        if ($failed && $fee > 0) $db->prepare('UPDATE eg_players SET balance=balance+?, updated=? WHERE id=?')->execute([$failed * $fee, time(), $p['id']]);
        $ok = array_values(array_filter($items, fn($x) => $x['funded']));
        $pdf = $ok ? bill_wallet_pdf(['id' => $bid, 'denom' => $w * EG_M, 'base_url' => $base, 'sym' => $sym], $ok) : '';
        return ['batch' => $bid, 'count' => count($ok), 'failed' => $failed, 'err' => $err, 'cost' => eg_fmt(count($ok) * $fee), 'sym' => $sym,
                'value' => count($ok) * $w, 'left' => $lf['amount'], 'pdf' => base64_encode($pdf)];
    });
}
function bill_wallet_pdf(array $batch, array $items): string {
    $sym = bill_sym((string)($batch['sym'] ?? ''));
    $L = BILL_LAYOUTS['large']; $w = $L['w']; $h = $L['h']; $rows = $L['rows'];
    $gx = (BILL_PAGE_W - $w) / 2; $gy = (BILL_PAGE_H - $rows * $h) / ($rows + 1);
    $pdf = new BillPDF();
    [$fj, $fBuilt] = bill_template((int)$batch['denom'], 'front'); $fid = $pdf->image($fj);
    $amount = eg_fmt((int)$batch['denom']); $host = (string)(parse_url($batch['base_url'], PHP_URL_HOST) ?: '');
    $teal = '0.07 0.345 0.33'; $red = '0.6 0.1 0.1';
    foreach (array_chunk($items, $rows) as $sheet) {
        foreach (['front', 'back'] as $side) {
            $ops = '';
            foreach ($sheet as $i => $b) {
                $x = $gx; $y = BILL_PAGE_H - ($i + 1) * ($h + $gy);
                $serial = bill_fmt_serial($b['serial']);
                if ($side === 'front') {
                    $ops .= 'q ' . pn($w) . ' 0 0 ' . pn($h) . ' ' . pn($x) . ' ' . pn($y) . " cm /TF Do Q\n";
                    $pw = $w * 0.31; $px = $x + $w - $pw - $w * 0.045; $py = $y + $h * 0.1; $ph = $h * 0.8;
                    $ops .= '1 1 1 rg ' . $teal . ' RG 0.8 w ' . pn($px) . ' ' . pn($py) . ' ' . pn($pw) . ' ' . pn($ph) . " re B\n";
                    $qs = min($pw * 0.9, $ph * 0.74); $qx = $px + ($pw - $qs) / 2; $qy = $py + $ph - $qs - ($pw - $qs) / 2;
                    $ops .= pdf_qr($batch['base_url'] . '?wb=' . $b['serial'], $qx, $qy, $qs);
                    $ops .= pdf_text('F2', $h * 0.062, $px + $pw / 2, $py + $ph * 0.12, $amount . ' ' . $sym, $teal, true);
                    $ops .= pdf_text('F3', $h * 0.042, $px + $pw / 2, $py + $ph * 0.03, $serial, '0 0 0', true);
                    if ($fBuilt) {
                        $tx = $x + $w * 0.075;
                        $ops .= pdf_text('F2', bill_sym_size($sym, $h * 0.13), $tx, $y + $h * 0.70, $sym, $teal);
                        $ops .= pdf_text('F2', $h * 0.30, $tx, $y + $h * 0.36, $amount, $teal);
                        $ops .= pdf_text('F1', $h * 0.05, $tx, $y + $h * 0.24, ($b['mode'] ?? '') === 'mature' ? 'COLD WALLET BILL - MATURES ' . gmdate('Y-m-d', (int)$b['mature']) : 'COLD WALLET BILL - REAL COINS ON THE BILL', $red);
                        $ops .= pdf_text('F1', $h * 0.045, $tx, $y + $h * 0.155, 'Issued ' . gmdate('Y-m-d', (int)$b['issued']) . ($host !== '' ? ' - check: ' . $host : ''), '0.25 0.25 0.25');
                    }
                } else {
                    // back (one column: mirroring is the same cell): wallet QR + the code to cover + how to use it
                    $ops .= '1 1 1 rg ' . pn($x) . ' ' . pn($y) . ' ' . pn($w) . ' ' . pn($h) . " re f\n";
                    $qs = $h * 0.9; $ops .= pdf_qr($b['wallet'], $x + $w * 0.02, $y + ($h - $qs) / 2, $qs, 'M');
                    $tx = $x + $w * 0.02 + $qs + $w * 0.02;
                    $ops .= pdf_text('F2', $h * 0.065, $tx, $y + $h * 0.84, 'COLD WALLET - ' . $amount . ' ' . $sym, $teal);
                    $mode = $b['mode'] ?? 'hidden'; $cw = $w - ($tx - $x) - $w * 0.04; $g = '0.2 0.2 0.2';
                    if ($mode === 'mature') {
                        $ops .= pdf_text('F1', $h * 0.043, $tx, $y + $h * 0.75, 'The QR on the left holds the key, locked with a', $g);
                        $ops .= pdf_text('F1', $h * 0.043, $tx, $y + $h * 0.69, 'code that is NOT on this bill. It matures on:', $g);
                        $ops .= '0.92 0.95 0.94 rg ' . $teal . ' RG 1.2 w ' . pn($tx) . ' ' . pn($y + $h * 0.47) . ' ' . pn($cw) . ' ' . pn($h * 0.17) . " re B\n";
                        $ops .= pdf_text('F2', $h * 0.085, $tx + $cw / 2, $y + $h * 0.515, gmdate('Y-m-d', (int)$b['mature']) . ' UTC', '0 0 0', true);
                        $ops .= pdf_text('F1', $h * 0.04, $tx, $y + $h * 0.37, 'From that day the check page (scan the front) shows', $g);
                        $ops .= pdf_text('F1', $h * 0.04, $tx, $y + $h * 0.315, 'the code. Then: Lite Wallet > QR codes, or the bills', $g);
                        $ops .= pdf_text('F1', $h * 0.04, $tx, $y + $h * 0.26, 'site: "Sweep a cold wallet bill". Value: check any time.', $g);
                        $ops .= pdf_text('F1', $h * 0.04, $tx, $y + $h * 0.175, 'Keep this side safe: it is the key once the code is out.', $red);
                    } else {
                        $ops .= pdf_text('F1', $h * 0.043, $tx, $y + $h * 0.75, $mode === 'open' ? 'The QR on the left holds the key. Its code is' : 'The QR on the left holds the key, locked', $g);
                        $ops .= pdf_text('F1', $h * 0.043, $tx, $y + $h * 0.69, $mode === 'open' ? 'printed openly - this bill works like cash:' : 'with this code (cover it - sticker or fold):', $g);
                        $ops .= ($mode === 'open' ? '0.97 0.97 0.97 rg 0.4 0.4 0.4 RG' : '0.95 0.92 0.85 rg ' . $red . ' RG') . ' 1.2 w ' . pn($tx) . ' ' . pn($y + $h * 0.47) . ' ' . pn($cw) . ' ' . pn($h * 0.17) . " re B\n";
                        $ops .= pdf_text('F3', $h * 0.09, $tx + $cw / 2, $y + $h * 0.515, $b['code'], '0 0 0', true);
                        $ops .= pdf_text('F1', $h * 0.04, $tx, $y + $h * 0.37, 'To take the coins: EVOTE Lite Wallet > QR codes >', $g);
                        $ops .= pdf_text('F1', $h * 0.04, $tx, $y + $h * 0.315, 'read this QR, type the code above (works offline),', $g);
                        $ops .= pdf_text('F1', $h * 0.04, $tx, $y + $h * 0.26, 'or the bills site: "Sweep a cold wallet bill".', $g);
                        $ops .= pdf_text('F1', $h * 0.04, $tx, $y + $h * 0.175, $mode === 'open' ? 'Whoever holds this bill can take the coins.' : 'Anyone with this side AND the code can take them.', $red);
                    }
                    $ops .= pdf_text('F3', $h * 0.04, $tx, $y + $h * 0.09, $serial, '0.3 0.3 0.3');
                }
                $ops .= '0.6 0.6 0.6 RG 0.4 w ' . pn($x) . ' ' . pn($y) . ' ' . pn($w) . ' ' . pn($h) . " re S\n";
            }
            $pdf->page($ops, $side === 'front' ? ['TF' => $fid] : []);
        }
    }
    return $pdf->output();
}


/* ---------------- voucher bills ----------------
   Printed from the person's OWN EVOTE wallet: signed transfer lines of their coins, made out to this site's
   address, printed as a QR. Nothing is deposited when printing; the coins move when someone redeems the bill,
   and the redeemer gets the value here. Anyone can check it (also offline, with the EVOTE node against its
   ledger copy). Until it is redeemed, the printer could still spend those coins elsewhere - the check says so.
   Transfer lines live at most 30 days on the ledger, so a voucher bill is valid for up to 30 days. Post-quantum
   (E2) lines are ~5 KB and don't fit in a QR: voucher bills use coins at a classic address. */
const VBILL_MAX_COINS   = 3;          // coins per voucher bill (one QR, error correction M)
const VBILL_MAX_PAYLOAD = 2300;       // characters in the back QR (version 40-M holds 2331)
const VBILL_MAX_PER_JOB = 40;
const LOAD_OTP_STEP = 5;              // the code on the Load page changes every 5 seconds
const LOAD_OTP_MAX_AGE = 20;          // a scan must use a code at most this many seconds old
const LOAD_PAGE_IDLE = 120;           // a Load page that stopped asking for codes is closed after this
const LOAD_SNAP_MAX = 1500000;        // the snapshot of the scan kept for the admin (bytes)         // voucher bills printed together on sheets (4 or 10 per page)
const VBILL_MIN_MODULE_PT = 0.85;     // smallest QR square on the printed back (points; 0.85 pt = 0.3 mm): smaller won't scan reliably
function vbill_lines_from($v, bool $v2 = false): array {         // voucher JSON / #rawtx= or #voucher= link / raw lines -> [line => fields] made out to this site
    $raw = [];
    if (is_string($v)) {
        $t = trim($v);
        if (preg_match('/#(rawtx|voucher)=(.+)$/s', $t, $m)) { $t = rawurldecode($m[2]); $v = $m[1] === 'voucher' ? json_decode($t, true) : $t; }
        elseif ($t !== '' && $t[0] === '{') $v = json_decode($t, true);
    }
    if (is_array($v)) { foreach ((array)($v['lines'] ?? []) as $l) if (is_string($l)) $raw[] = $l; }
    elseif (is_string($v)) $raw = preg_split('/\s+(?=SIGNED_)/', trim($v)) ?: [];
    $site = eg_site_addr(); $out = [];
    foreach ($raw as $l) {
        $l = trim((string)$l);
        if (strncmp($l, 'SIGNED_TRANSFER|2|', 18) === 0 && $v2) { $p = explode('|', $l); if (count($p) === 12 && $p[6] === $site) $out[$l] = $p; continue; }
        if (strncmp($l, 'SIGNED_TRANSFER|2|', 18) === 0) throw new EgError('these are post-quantum (E2) lines - about 5 KB each, too big for a QR. Voucher bills need coins at your classic EVOTE address: send them there first, or print a site / cold wallet bill.');
        if (strncmp($l, 'SIGNED_TRANSFER|1|', 18) !== 0) continue;
        $p = explode('|', $l);
        if (count($p) === 10 && $p[6] === $site) $out[$l] = $p;
    }
    return $out;
}
function vbill_payload(array $lines, string $base): string { return $base . '?vr=1#rawtx=' . rawurlencode(implode("\n", array_keys($lines))); }
function vbill_lhash(array $lines): string { $k = array_keys($lines); sort($k); return hash('sha256', implode("\n", $k)); }
function vbill_status(array $lines): array {    // -> state active|redeemed|spent|expired|forged|unreadable, msg, amount, expires, signer
    if (!$lines) return ['valid' => false, 'state' => 'unreadable', 'msg' => 'No signed transfer to this site\'s address in it.'];
    $signer = null; $amt = 0; $exp = PHP_INT_MAX; $toks = [];
    foreach ($lines as $l => $p) {
        $raw = eg_raw_from_pub_id($p[2]); $sig = base64_decode($p[9], true);
        if ($raw === null || $sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES || !ctype_digit($p[7]) || !ctype_digit($p[8])
            || !sodium_crypto_sign_verify_detached($sig, substr($l, 0, (int)strrpos($l, '|')), $raw))
            return ['valid' => false, 'state' => 'forged', 'msg' => 'A signature does not match: NOT a genuine voucher.'];
        if ($signer !== null && $signer !== $p[2]) return ['valid' => false, 'state' => 'unreadable', 'msg' => 'All coins on one voucher bill must come from the same wallet.'];
        $signer = $p[2]; $amt += (int)$p[7]; $exp = min($exp, (int)$p[8]); $toks[$p[5]] = [(int)$p[7], hash('sha256', $l)];
    }
    $kinds = bill_coin_kinds($signer); $asset = null; $sym = 'EVOTE';
    foreach ($toks as $tok => [$a, $h]) {
        if (!isset($kinds[$tok])) continue;
        if ($asset !== null && $asset !== $kinds[$tok]['asset']) return ['valid' => false, 'state' => 'unreadable', 'msg' => 'One voucher bill holds one kind of coin: EVOTE or a single token, not a mix.'];
        $asset = $kinds[$tok]['asset']; $sym = $kinds[$tok]['sym'];
    }
    $out = ['amount' => eg_fmt($amt * EG_M), 'expires' => $exp, 'signer' => $signer, 'coins' => count($toks), 'asset' => (string)$asset, 'sym' => $sym];
    $hist = eg_evote('history', ['tokens' => array_keys($toks)])['lines'] ?? [];
    $onLedger = array_flip(array_map(fn($x) => hash('sha256', trim((string)$x)), $hist));
    $red = 0; $gone = 0;
    foreach ($toks as $tok => [$a, $h]) { if (isset($onLedger[$h])) $red++; elseif (($kinds[$tok]['amount'] ?? -1) !== $a) $gone++; }
    if ($red === count($toks)) return $out + ['valid' => false, 'state' => 'redeemed', 'msg' => 'Already redeemed: its coins are on the ledger with this site.'];
    if ($red || $gone) return $out + ['valid' => false, 'state' => 'spent', 'msg' => 'Not worth its amount any more: ' . ($gone ? 'the printer spent some of these coins elsewhere.' : 'part of it was redeemed already.')];
    if (time() > $exp) return $out + ['valid' => false, 'state' => 'expired', 'msg' => 'Expired on ' . gmdate('Y-m-d H:i', $exp) . ' UTC (signed transfers live up to 30 days).'];
    return $out + ['valid' => true, 'state' => 'active', 'msg' => 'Genuine and not redeemed yet: ' . eg_fmt($amt * EG_M) . ' ' . $sym . ', valid until ' . gmdate('Y-m-d H:i', $exp)
        . ' UTC. Until someone redeems it, the printer could still spend these coins elsewhere - redeem it soon after you receive it.'
        . ($asset ? ' Redeeming sends the ' . $sym . ' to your own EVOTE address (this site keeps no tokens).' : '')];
}
function vbill_row(string $serial): ?array {
    $serial = strtoupper(preg_replace('/[\s-]/', '', $serial) ?? '');
    $q = bills_db()->prepare('SELECT * FROM vbills WHERE serial=?'); $q->execute([$serial]); $r = $q->fetch(PDO::FETCH_ASSOC); return $r ?: null;
}
function vbill_check_row(array $r): array {
    $lines = vbill_lines_from(implode("\n", json_decode($r['lines'], true) ?: []));
    $st = vbill_status($lines);
    if ($st['state'] !== 'active' && $st['state'] !== $r['status'] && in_array($st['state'], ['redeemed', 'spent', 'expired'], true))
        bills_db()->prepare('UPDATE vbills SET status=? WHERE serial=?')->execute([$st['state'], $r['serial']]);
    if (!$st['valid']) bill_log_scan($r['serial'], $st['state']);
    if ((string)($r['sym'] ?? '') !== '' && !$st['valid']) { $st['sym'] = $r['sym']; $st['asset'] = $r['asset']; }   // coins gone: the kind is known from printing
    return ['serial' => bill_fmt_serial($r['serial']), 'issued' => (int)$r['created'], 'kind' => 'voucher'] + $st;
}
/* how big one square of a voucher's back QR prints on a layout (points) */
function vbill_module_pt(string $payload, string $layout): float {
    $L = BILL_LAYOUTS[$layout] ?? BILL_LAYOUTS['large'];
    $n = count(QRCode::encode($payload, 'M')->getMatrix());
    return $L['h'] * 0.94 / ($n + 8);
}
/* Voucher bills on sheets, like the other bills: odd pages = fronts, even pages = backs (columns mirrored:
   long-edge flip). $items = [['row' => vbills row, 'payload' => back-QR text], ...] */
function vbill_pdf(array $items, string $layout, string $base): string {
    $L = BILL_LAYOUTS[$layout] ?? BILL_LAYOUTS['large'];
    $cols = $L['cols']; $rows = $L['rows']; $w = $L['w']; $h = $L['h']; $per = $cols * $rows; $small = $layout === 'small';
    $gx = (BILL_PAGE_W - $cols * $w) / ($cols + 1); $gy = (BILL_PAGE_H - $rows * $h) / ($rows + 1);
    $cell = function (int $i, bool $back) use ($cols, $w, $h, $gx, $gy, $per): array {
        $k = $i % $per; $r = intdiv($k, $cols); $c = $k % $cols; if ($back) $c = $cols - 1 - $c;
        return [$gx + $c * ($w + $gx), BILL_PAGE_H - ($r + 1) * ($h + $gy)];
    };
    $pdf = new BillPDF(); $tpl = [];
    $host = (string)(parse_url($base, PHP_URL_HOST) ?: '');
    $teal = '0.07 0.345 0.33'; $red = '0.6 0.1 0.1'; $g = '0.2 0.2 0.2'; $gold = '0.62 0.48 0.18';
    foreach (array_chunk($items, $per) as $sheet) {
        // ---- fronts: the check QR (?vb=serial), amount, serial, valid-until
        $ops = ''; $xo = [];
        foreach ($sheet as $i => $it) {
            $v = $it['row']; $amt = (int)$v['amount'];
            if (!isset($tpl[$amt])) { [$j, $built] = bill_template($amt, 'front'); $tpl[$amt] = [$pdf->image($j), $built, 'TF' . count($tpl)]; }
            [$id, $built, $nm] = $tpl[$amt]; $xo[$nm] = $id;
            [$x, $y] = $cell($i, false);
            $amount = eg_fmt($amt); $serial = bill_fmt_serial($v['serial']); $until = gmdate('Y-m-d', (int)$v['expires']);
            $ops .= 'q ' . pn($w) . ' 0 0 ' . pn($h) . ' ' . pn($x) . ' ' . pn($y) . ' cm /' . $nm . " Do Q\n";
            $pw = $w * 0.31; $px = $x + $w - $pw - $w * 0.045; $py = $y + $h * 0.1; $ph = $h * 0.8;
            $ops .= '1 1 1 rg ' . $teal . ' RG 0.8 w ' . pn($px) . ' ' . pn($py) . ' ' . pn($pw) . ' ' . pn($ph) . " re B\n";
            $qs = min($pw * 0.9, $ph * 0.74); $ops .= pdf_qr($base . '?vb=' . $v['serial'], $px + ($pw - $qs) / 2, $py + $ph - $qs - ($pw - $qs) / 2, $qs);
            $ops .= pdf_text('F2', $h * 0.062, $px + $pw / 2, $py + $ph * 0.12, $amount . ' ' . bill_sym((string)($v['sym'] ?? '')), $teal, true);
            $ops .= pdf_text('F3', $h * 0.042, $px + $pw / 2, $py + $ph * 0.03, $serial, '0 0 0', true);
            // the valid-until date is always on the bill, on a white label (also on your own uploaded artwork)
            $extra = 'VOUCHER BILL - VALID UNTIL ' . $until; $ew = pdf_w($extra, $h * 0.045, 'F2') + 8; $ey = $y + $h * 0.025;
            $ops .= '1 1 1 rg ' . pn($x + $w * 0.075 - 4) . ' ' . pn($ey - 2) . ' ' . pn($ew) . ' ' . pn($h * 0.06) . " re f\n";
            $ops .= pdf_text('F2', $h * 0.045, $x + $w * 0.075, $ey + $h * 0.008, $extra, $red);
            if ($built) {
                $tx = $x + $w * 0.075;
                $ops .= pdf_text('F2', bill_sym_size(bill_sym((string)($v['sym'] ?? '')), $h * 0.13), $tx, $y + $h * 0.70, bill_sym((string)($v['sym'] ?? '')), $teal);
                $ops .= pdf_text('F2', $h * 0.30, $tx, $y + $h * 0.36, $amount, $teal);
                $room = $px - $tx - 6;           // up to the QR panel: the long wording only where it fits (small bills: the short one)
                $hint = 'SCAN THE CODE TO CHECK IT - THE BACK REDEEMS IT';
                foreach ([$hint, 'SCAN THE CODE TO CHECK IT', 'SCAN TO CHECK'] as $hint) if (pdf_w($hint, $h * 0.05, 'F1') <= $room) break;
                $ops .= pdf_text('F1', $h * 0.05, $tx, $y + $h * 0.24, $hint, $gold);
                $ops .= pdf_text('F1', $h * 0.045, $tx, $y + $h * 0.155, 'Issued ' . gmdate('Y-m-d', (int)$v['created']) . ($host !== '' ? ' - ' . $host : ''), '0.25 0.25 0.25');
            }
            $ops .= '0.6 0.6 0.6 RG 0.4 w ' . pn($x) . ' ' . pn($y) . ' ' . pn($w) . ' ' . pn($h) . " re S\n";    // cut line
        }
        $pdf->page($ops, $xo);
        // ---- backs: the voucher itself (signed lines) as a big QR, behind its own front
        $ops = '';
        foreach ($sheet as $i => $it) {
            $v = $it['row']; [$x, $y] = $cell($i, true);
            $amount = eg_fmt((int)$v['amount']); $serial = bill_fmt_serial($v['serial']); $until = gmdate('Y-m-d', (int)$v['expires']);
            $ops .= '1 1 1 rg ' . pn($x) . ' ' . pn($y) . ' ' . pn($w) . ' ' . pn($h) . " re f\n";
            $qs = $h * 0.94; $ops .= pdf_qr($it['payload'], $x + $w * 0.015, $y + ($h - $qs) / 2, $qs, 'M');
            $tx = $x + $w * 0.015 + $qs + $w * 0.025;
            if ($small) {
                $ops .= pdf_text('F2', $h * 0.1, $tx, $y + $h * 0.80, $amount . ' ' . bill_sym((string)($v['sym'] ?? '')), $teal);
                $ops .= pdf_text('F2', $h * 0.062, $tx, $y + $h * 0.64, 'VOUCHER BILL', $teal);
                $ops .= pdf_text('F2', $h * 0.058, $tx, $y + $h * 0.50, 'VALID UNTIL ' . $until, $red);
                $ops .= pdf_text('F1', $h * 0.052, $tx, $y + $h * 0.37, 'Scan this QR to redeem.', $g);
                $ops .= pdf_text('F1', $h * 0.052, $tx, $y + $h * 0.27, 'Check the front first.', $red);
                $ops .= pdf_text('F3', $h * 0.05, $tx, $y + $h * 0.09, $serial, '0.3 0.3 0.3');
            } else {
                $ops .= pdf_text('F2', $h * 0.065, $tx, $y + $h * 0.84, 'VOUCHER - ' . $amount . ' ' . bill_sym((string)($v['sym'] ?? '')), $teal);
                $ops .= pdf_text('F1', $h * 0.042, $tx, $y + $h * 0.74, 'The QR on the left is a signed transfer of the', $g);
                $ops .= pdf_text('F1', $h * 0.042, $tx, $y + $h * 0.68, 'printer\'s coins to ' . ($host ?: 'the bills site') . '. Scan it to redeem', $g);
                $ops .= pdf_text('F1', $h * 0.042, $tx, $y + $h * 0.62, 'the value into your wallet on the bills site.', $g);
                $ops .= pdf_text('F1', $h * 0.042, $tx, $y + $h * 0.52, 'Offline: EVOTE node > Wallet > Paper bills.', $g);
                $ops .= pdf_text('F2', $h * 0.05, $tx, $y + $h * 0.40, 'VALID UNTIL ' . $until, $red);
                $ops .= pdf_text('F1', $h * 0.042, $tx, $y + $h * 0.31, 'Worth its amount only until it is redeemed, the', $red);
                $ops .= pdf_text('F1', $h * 0.042, $tx, $y + $h * 0.25, 'printer spends those coins, or it expires.', $red);
                $ops .= pdf_text('F1', $h * 0.042, $tx, $y + $h * 0.19, 'Check the front before you accept it.', $red);
                $ops .= pdf_text('F3', $h * 0.04, $tx, $y + $h * 0.07, $serial, '0.3 0.3 0.3');
            }
            $ops .= '0.6 0.6 0.6 RG 0.4 w ' . pn($x) . ' ' . pn($y) . ' ' . pn($w) . ' ' . pn($h) . " re S\n";
        }
        $pdf->page($ops, []);
    }
    return $pdf->output();
}


/* ================= the bill loader =================
   The Load page shows a code (QR) that changes every few seconds, signed by the site and tied to that page.
   A camera (phone, or a webcam pointed at the screen) has to see that code AND the printed bill - its main QR
   plus, on faucet bills, its 2 small security codes - in one frame. The site then checks: the code is the one
   showing right now, the 3 bill codes belong to each other, and they sit where they are on a real bill of that
   size. The bill (and its faucet reward) is loaded into the wallet of the person whose screen showed the code.
   None of this can PROVE paper - someone can fake all of it with enough effort - it makes it far more work than
   the reward is worth, and the admin can hold scans for review and look at the snapshot of each one. */
function bill_hkey(): string {                     // the site's secret for the codes (never leaves the server)
    $k = eg_meta_get('bill_hkey');
    if ($k === null) { eg_meta_set('bill_hkey', bin2hex(random_bytes(32))); $k = (string)eg_meta_get('bill_hkey'); }
    return hex2bin($k);
}
function bill_mac(string $msg, int $chars = 10): string {   // Crockford base32 of an HMAC - upper case, so the QR stays small
    $h = hash_hmac('sha256', $msg, bill_hkey(), true); $bits = '';
    foreach (str_split(substr($h, 0, 8)) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    $s = ''; for ($i = 0; $i < $chars * 5; $i += 5) $s .= BILL_B32[bindec(substr($bits, $i, 5))];
    return $s;
}
/* the 2 security codes of a faucet bill: A = top left, B = bottom left. Each is signed with the serial AND its spot. */
function bill_sec_code(string $serial, string $pos): string { return "EVS1.$serial.$pos." . bill_mac("EVS1|$serial|$pos"); }
function bill_sec_parse(string $t): ?array {
    if (!preg_match('/^EVS1\.([0-9A-Z]{16})\.([AB])\.([0-9A-Z]{10})$/', trim($t), $m)) return null;
    return ['serial' => $m[1], 'pos' => $m[2], 'ok' => hash_equals(bill_mac("EVS1|{$m[1]}|{$m[2]}"), $m[3])];
}
/* where things are on the FRONT of a site bill of a layout. Bill units (points), origin top left, y down. */
function bill_sec_geom(string $layout): array {
    $L = BILL_LAYOUTS[$layout] ?? BILL_LAYOUTS['large']; $w = $L['w']; $h = $L['h'];
    $s = $h * 0.34; $m = $w * 0.02; $top = $h * 0.04;
    $pw = $w * 0.31; $px = $w - $pw - $w * 0.045; $py = $h * 0.1; $ph = $h * 0.8;            // the QR box (as in bill_pdf)
    $qs = min($pw * 0.9, $ph * 0.74); $qx = $px + ($pw - $qs) / 2; $qyTop = $h - ($py + $ph - ($pw - $qs) / 2);
    return ['w' => $w, 'h' => $h, 's' => $s, 'A' => [$m, $top], 'B' => [$m, $h - $top - $s], 'tx' => $m + $s + $w * 0.025,
            'q' => [$qx, $qyTop, $qs]];
}
/* the rotating code on a Load page: EVL1.<page>.<time>.<mac> */
function bill_otp(string $sid, int $t): string { return "EVL1.$sid.$t." . bill_mac("EVL1|$sid|$t"); }
function bill_otp_parse(string $t): ?array {
    if (!preg_match('/^EVL1\.([0-9A-Z]{16})\.(\d{9,11})\.([0-9A-Z]{10})$/', trim($t), $m)) return null;
    return ['sid' => $m[1], 't' => (int)$m[2], 'ok' => hash_equals(bill_mac("EVL1|{$m[1]}|{$m[2]}"), $m[3])];
}
function bill_qr_svg(string $text): string {        // a QR as inline SVG for the screen
    $m = QRCode::encode($text, 'M')->getMatrix(); $n = count($m); $q = 4; $d = '';
    for ($r = 0; $r < $n; $r++) for ($c = 0; $c < $n; $c++) if ($m[$r][$c]) $d .= 'M' . ($c + $q) . ' ' . ($r + $q) . 'h1v1h-1z';
    $z = $n + 2 * $q;
    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $z . ' ' . $z . '" shape-rendering="crispEdges"><rect width="' . $z . '" height="' . $z . '" fill="#fff"/><path d="' . $d . '" fill="#000"/></svg>';
}
/* ---- geometry: a homography from bill units to the camera picture, from the 4 corners of the main QR ---- */
function bill_homography(array $src, array $dst): ?array {     // 4 point pairs -> 3x3 (h33 = 1)
    $A = []; $b = [];
    for ($i = 0; $i < 4; $i++) {
        [$x, $y] = $src[$i]; [$u, $v] = $dst[$i];
        $A[] = [$x, $y, 1, 0, 0, 0, -$u * $x, -$u * $y]; $b[] = $u;
        $A[] = [0, 0, 0, $x, $y, 1, -$v * $x, -$v * $y]; $b[] = $v;
    }
    for ($c = 0; $c < 8; $c++) {                               // Gauss-Jordan with partial pivoting
        $p = $c; for ($r = $c + 1; $r < 8; $r++) if (abs($A[$r][$c]) > abs($A[$p][$c])) $p = $r;
        if (abs($A[$p][$c]) < 1e-12) return null;
        [$A[$c], $A[$p]] = [$A[$p], $A[$c]]; [$b[$c], $b[$p]] = [$b[$p], $b[$c]];
        for ($r = 0; $r < 8; $r++) { if ($r === $c) continue; $f = $A[$r][$c] / $A[$c][$c]; if ($f == 0) continue;
            for ($k = $c; $k < 8; $k++) $A[$r][$k] -= $f * $A[$c][$k]; $b[$r] -= $f * $b[$c]; }
    }
    $h = []; for ($i = 0; $i < 8; $i++) $h[] = $b[$i] / $A[$i][$i];
    return [[$h[0], $h[1], $h[2]], [$h[3], $h[4], $h[5]], [$h[6], $h[7], 1.0]];
}
function bill_hpt(array $H, float $x, float $y): array {
    $d = $H[2][0] * $x + $H[2][1] * $y + 1.0; if (abs($d) < 1e-9) $d = 1e-9;
    return [($H[0][0] * $x + $H[0][1] * $y + $H[0][2]) / $d, ($H[1][0] * $x + $H[1][1] * $y + $H[1][2]) / $d];
}
function bill_dist(array $a, array $b): float { return hypot($a[0] - $b[0], $a[1] - $b[1]); }
function bill_quad_ok($q): ?array {                    // [[x,y] x4] = top-left, top-right, bottom-right, bottom-left of the code
    if (!is_array($q) || count($q) !== 4) return null; $o = [];
    foreach (array_values($q) as $p) { if (!is_array($p) || count($p) < 2 || !is_numeric($p[0] ?? null) || !is_numeric($p[1] ?? null)) return null; $o[] = [(float)$p[0], (float)$p[1]]; }
    $side = (bill_dist($o[0], $o[1]) + bill_dist($o[1], $o[2]) + bill_dist($o[2], $o[3]) + bill_dist($o[3], $o[0])) / 4;
    return $side >= 8 ? $o : null;
}
function bill_quad_center(array $q): array { return [($q[0][0] + $q[1][0] + $q[2][0] + $q[3][0]) / 4, ($q[0][1] + $q[1][1] + $q[2][1] + $q[3][1]) / 4]; }
function bill_quad_side(array $q): float { return (bill_dist($q[0], $q[1]) + bill_dist($q[1], $q[2]) + bill_dist($q[2], $q[3]) + bill_dist($q[3], $q[0])) / 4; }
function bill_quad_angle(array $q): float { return atan2($q[1][1] - $q[0][1], $q[1][0] - $q[0][0]); }
function bill_angle_diff(float $a, float $b): float { $d = fmod(abs($a - $b), 2 * M_PI); return rad2deg($d > M_PI ? 2 * M_PI - $d : $d); }
/* Do the 2 security codes sit where they are on a real bill, judged from the main QR? -> null = yes, else the reason */
function bill_geom_check(array $bill, string $layout, array $main, array $secs): ?string {
    $G = bill_sec_geom($layout); [$qx, $qy, $qs] = $G['q'];
    $n = count(QRCode::encode(bill_link($bill, (string)$bill['base_url']), 'Q')->getMatrix()); $md = $qs / ($n + 8);
    $src = [[$qx + 4 * $md, $qy + 4 * $md], [$qx + $qs - 4 * $md, $qy + 4 * $md], [$qx + $qs - 4 * $md, $qy + $qs - 4 * $md], [$qx + 4 * $md, $qy + $qs - 4 * $md]];
    $H = bill_homography($src, $main); if (!$H) return 'the bill code could not be measured';
    $mside = bill_quad_side($main); $mang = bill_quad_angle($main);
    foreach (['A', 'B'] as $pos) {
        $q = $secs[$pos]; [$sx, $sy] = $G[$pos]; $s = $G['s'];
        $pc = bill_hpt($H, $sx + $s / 2, $sy + $s / 2);
        $ns = count(QRCode::encode(bill_sec_code($bill['serial'], $pos), 'M')->getMatrix()); $in = $s * 4 / ($ns + 8);
        $psz = (bill_dist(bill_hpt($H, $sx + $in, $sy + $in), bill_hpt($H, $sx + $s - $in, $sy + $in)) + bill_dist(bill_hpt($H, $sx + $in, $sy + $s - $in), bill_hpt($H, $sx + $s - $in, $sy + $s - $in))) / 2;
        $off = bill_dist($pc, bill_quad_center($q)) / $mside; $ratio = bill_quad_side($q) / max(1.0, $psz);
        if ($off > 0.45) return "security code $pos is not where it is on a real bill (" . round($off, 2) . ')';
        if ($ratio < 0.6 || $ratio > 1.6) return "security code $pos is not the size it is on a real bill (" . round($ratio, 2) . ')';
        if (bill_angle_diff(bill_quad_angle($q), $mang) > 25) return "security code $pos is turned differently from the bill";
    }
    return null;
}
/* Same flat screen? The code on the monitor and the bill's QR with the very same turn and the very same perspective
   = probably both shown on one screen (a real bill held beside a monitor almost never lines up that exactly). */
function bill_same_plane(array $otp, array $main): bool {
    $lr = fn($q) => bill_dist($q[0], $q[3]) / max(1e-6, bill_dist($q[1], $q[2]));
    $tb = fn($q) => bill_dist($q[0], $q[1]) / max(1e-6, bill_dist($q[3], $q[2]));
    return bill_angle_diff(bill_quad_angle($otp), bill_quad_angle($main)) < 1.5 && abs($lr($otp) - $lr($main)) < 0.02 && abs($tb($otp) - $tb($main)) < 0.02;
}
/* pay a loaded bill into a wallet (inside a transaction); the bill must be in $from state */
function bill_load_pay(PDO $db, string $serial, string $player, int $amount, int $bonus, string $from): bool {
    $u = $db->prepare("UPDATE bills SET status='redeemed', redeemed_by=?, redeemed_at=?, paid=? WHERE serial=? AND status=?");
    $u->execute([$player, time(), $amount + $bonus, $serial, $from]);
    if ($u->rowCount() !== 1) return false;
    $db->prepare('UPDATE eg_players SET balance=balance+?, updated=? WHERE id=?')->execute([$amount + $bonus, time(), $player]);
    return true;
}
function bill_snap_dir(): string { $d = EG_DATA_DIR . '/loads'; if (!is_dir($d)) mkdir($d, 0700, true); return $d; }

/* the multi-code camera reader for the Load page: every QR in one frame, with its 4 corners */
const BILL_LOAD_JS = <<<'JS'
const blDone = out => out.some(o => /^EVL1\./.test(o.t)) && out.some(o => /EVB1\./.test(o.t)) && out.filter(o => /^EVS1\./.test(o.t)).length >= 2;
/* -> [{t: text, q: [[x,y] x4]}] in the coordinates of the frame canvas f */
async function blReadAll(f) {
  await billQrLib(); if (!window.jsQR) throw new Error('The QR reader (jsqr.js) is missing on this site.');
  const c = document.createElement('canvas'); c.width = f.width; c.height = f.height; c.getContext('2d', { willReadFrequently: true }).drawImage(f, 0, 0);
  const out = []; blScan(c, out, [1, 0.6, 0.4, 0.25], p => p, blDone);
  const anchor = out.find(x => /EVB1\./.test(x.t)) || out.find(x => /^EVS1\./.test(x.t));
  if (anchor && !blDone(out)) {               // small codes: look again around the bill, enlarged
    const q = anchor.q, cx = (q[0][0] + q[2][0]) / 2, cy = (q[0][1] + q[2][1]) / 2;
    const side = Math.hypot(q[1][0] - q[0][0], q[1][1] - q[0][1]), R = side * (/EVB1\./.test(anchor.t) ? 4.4 : 7.5);
    const x0 = Math.max(0, cx - R), y0 = Math.max(0, cy - R), x1 = Math.min(f.width, cx + R), y1 = Math.min(f.height, cy + R);
    const k = Math.min(2.5, 2200 / Math.max(1, x1 - x0, y1 - y0));
    if (k > 1.15) {
      const z = document.createElement('canvas'); z.width = Math.round((x1 - x0) * k); z.height = Math.round((y1 - y0) * k);
      const g = z.getContext('2d', { willReadFrequently: true }); g.imageSmoothingQuality = 'high'; g.drawImage(c, x0, y0, x1 - x0, y1 - y0, 0, 0, z.width, z.height);
      blScan(z, out, [1, 0.6, 0.4], p => [p[0] / k + x0, p[1] / k + y0], blDone);
    }
  }
  return out;
}
JS;

/* Camera / photo QR reader for the bill pages. Phones and laptops: the camera needs an https page (or localhost). */
const BILL_SCAN_JS = <<<'JS'
async function billQrLib() { if (window.jsQR) return true; return new Promise(res => { const s = document.createElement('script'); s.src = '?js=jsqr'; s.onload = () => res(!!window.jsQR); s.onerror = () => res(false); document.head.appendChild(s); }); }
function blMask(g, q, grow) {                 // paint a found code white so the next pass finds the others
  const cx = (q[0][0] + q[1][0] + q[2][0] + q[3][0]) / 4, cy = (q[0][1] + q[1][1] + q[2][1] + q[3][1]) / 4;
  g.fillStyle = '#fff'; g.beginPath(); q.forEach((p, i) => { const x = cx + (p[0] - cx) * grow, y = cy + (p[1] - cy) * grow; i ? g.lineTo(x, y) : g.moveTo(x, y); }); g.closePath(); g.fill();
}
/* jsQR reads ONE code per call and gets confused when several are in view, so: the whole frame, then overlapping
   square windows (100%, 60%, 40%, 25% of the short side), painting each code white once read; then the area around the bill
   enlarged, for the small security codes. Stops as soon as the screen code, the bill and 2 security codes are found. */
function blWin(g, x, y, w, h, out, map) {
  for (let n = 0; n < 4; n++) {
    const d = g.getImageData(x, y, w, h); const r = jsQR(d.data, w, h, { inversionAttempts: 'dontInvert' });
    if (!r || !r.data) return;
    const L = r.location, q = [L.topLeftCorner, L.topRightCorner, L.bottomRightCorner, L.bottomLeftCorner].map(p => [p.x + x, p.y + y]);
    out.push({ t: r.data, q: q.map(map) }); blMask(g, q, 1.3);
  }
}
function blScan(c, out, fracs, map, enough) {
  const g = c.getContext('2d', { willReadFrequently: true }), W = c.width, H = c.height;
  blWin(g, 0, 0, W, H, out, map);
  for (const f of fracs) {
    if (enough(out)) return;
    const s = Math.round(Math.min(W, H) * f), st = Math.round(s / 2);
    for (let y = 0; y + s <= H + st - 1; y += st) for (let x = 0; x + s <= W + st - 1; x += st) blWin(g, Math.min(x, W - s), Math.min(y, H - s), s, s, out, map);
  }
}

const billSide = t => /^EV[SL]1\./.test(t);     // a faucet bill's small security codes / a Load page's screen code: not the bill itself
async function billQrFromCanvas(c, fracs) { await billQrLib(); if (!window.jsQR) return null;
  const g = c.getContext('2d', { willReadFrequently: true }); const d = g.getImageData(0, 0, c.width, c.height);
  const r = jsQR(d.data, d.width, d.height, { inversionAttempts: 'attemptBoth' }); if (r && r.data && !billSide(r.data)) return r.data;
  const out = []; blScan(c, out, fracs || [1, 0.6, 0.4], p => p, o => o.some(x => !billSide(x.t)));
  const hit = out.find(x => !billSide(x.t)); return hit ? hit.t : null; }
async function billScan(onText) {
  const ov = document.createElement('div'); ov.className = 'scanov';
  ov.innerHTML = '<div class="scanbox"><video playsinline muted></video><div class="tiny" data-m>Point the camera at the QR code…</div>'
    + '<div style="display:flex;gap:8px;justify-content:center;margin-top:8px"><label class="btn" style="margin:0">Use a photo<input type="file" accept="image/*" capture="environment" style="display:none"></label><button class="btn" type="button" data-x>Cancel</button></div></div>';
  document.body.appendChild(ov);
  const v = ov.querySelector('video'), msg = ov.querySelector('[data-m]'); let stream = null, done = false;
  const stop = () => { done = true; if (stream) stream.getTracks().forEach(t => t.stop()); ov.remove(); };
  const found = t => { stop(); onText(String(t).trim()); };
  ov.querySelector('[data-x]').onclick = stop;
  ov.querySelector('input[type=file]').onchange = async e => {
    const f = e.target.files[0]; if (!f) return; msg.textContent = 'Reading the photo…';
    const img = new Image(); img.src = URL.createObjectURL(f); await img.decode().catch(() => {});
    const c = document.createElement('canvas'); const k = Math.min(1, 1600 / Math.max(img.naturalWidth || 1, img.naturalHeight || 1));
    c.width = Math.round(img.naturalWidth * k); c.height = Math.round(img.naturalHeight * k); c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
    const t = await billQrFromCanvas(c); if (t) found(t); else msg.textContent = 'No QR code found in that photo - try a sharper, closer one.'; };
  if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) { msg.textContent = 'This browser has no camera access here' + (location.protocol !== 'https:' ? ' (the camera needs an https page)' : '') + ' - use a photo instead.'; return; }
  try { stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } }); }
  catch (e) { msg.textContent = 'No camera: ' + (location.protocol !== 'https:' && location.hostname !== 'localhost' ? 'it only works on an https page. ' : '') + (e.message || e) + ' - use a photo instead.'; return; }
  v.srcObject = stream; await v.play().catch(() => {});
  let det = null;
  try { if ('BarcodeDetector' in window && (await BarcodeDetector.getSupportedFormats()).includes('qr_code')) det = new BarcodeDetector({ formats: ['qr_code'] }); } catch (e) {}
  if (!det && !(await billQrLib())) { msg.textContent = 'The QR reader (jsqr.js) is missing on this site - use your phone camera app instead.'; return; }
  const c = document.createElement('canvas');
  const tick = async () => {
    if (done) return;
    if (v.videoWidth) {
      try {
        if (det) { const r = (await det.detect(v)).find(x => !billSide(x.rawValue)); if (r) return found(r.rawValue); }
        else { c.width = v.videoWidth; c.height = v.videoHeight; c.getContext('2d').drawImage(v, 0, 0); const t = await billQrFromCanvas(c, [1, 0.6]); if (t) return found(t); }
      } catch (e) {}
    }
    setTimeout(tick, 180);
  };
  tick();
}
JS;
const BILL_SCAN_CSS = '.scanov{position:fixed;inset:0;background:rgba(0,0,0,.82);z-index:9999;display:flex;align-items:center;justify-content:center}'
    . '.scanbox{background:#111a1d;border:1px solid #2b3b40;border-radius:12px;padding:12px;width:min(92vw,520px);text-align:center;color:#dfe8ea}'
    . '.scanbox video{width:100%;border-radius:8px;background:#000;max-height:60vh}';

/* ---------------- API: ?b=<action> ---------------- */
function bill_admin_guard(): void {
    if ($w = eg_admin_wait()) eg_fail('too many wrong admin attempts from your address - try again in ' . ceil($w / 60) . ' min', 429);
    if (!eg_admin_ok()) { eg_admin_fail(); eg_fail('admin password rejected', 403); }
    eg_admin_clear();
}
function bill_batches_view(string $where, array $args, int $limit = 30): array {
    $q = bills_db()->prepare("SELECT b.*, SUM(x.status='active') act, SUM(x.status='redeemed') red, SUM(x.status='void') voi, SUM(x.status='expired') exd, SUM(x.faucet>0) fct,
        (SELECT COUNT(*) FROM wbills w WHERE w.batch_id=b.id AND w.status='funded') wf, (SELECT COUNT(*) FROM wbills w WHERE w.batch_id=b.id AND w.status='swept') wsw
        FROM bill_batches b LEFT JOIN bills x ON x.batch_id=b.id WHERE $where GROUP BY b.id ORDER BY b.id DESC LIMIT $limit");
    $q->execute($args);
    return array_map(fn($r) => ['id' => (int)$r['id'], 'player' => substr($r['player'], 0, 10), 'denom' => eg_fmt((int)$r['denom']), 'count' => (int)$r['count'],
        'fee' => eg_fmt((int)$r['fee']), 'layout' => $r['layout'], 'created' => (int)$r['created'],
        'active' => (int)$r['act'], 'redeemed' => (int)$r['red'], 'void' => (int)$r['voi'], 'expired' => (int)$r['exd'], 'faucet_bills' => (int)$r['fct'],
        'expires' => (int)$r['expires'], 'kind' => $r['kind'], 'cold' => (int)$r['wf'], 'swept' => (int)$r['wsw']], $q->fetchAll(PDO::FETCH_ASSOC));
}
function bill_send_pdf(int $batchId, ?string $mustOwner): void {
    $q = bills_db()->prepare('SELECT * FROM bill_batches WHERE id=?'); $q->execute([$batchId]); $batch = $q->fetch(PDO::FETCH_ASSOC);
    if (!$batch || ($mustOwner !== null && !hash_equals($batch['player'], $mustOwner))) { http_response_code(404); exit('No such print job for this wallet.'); }
    if (($batch['kind'] ?? 'site') === 'wallet') { http_response_code(410); exit('Cold wallet bills can only be downloaded once, right after printing: their keys are never kept on the site.'); }
    $q = bills_db()->prepare('SELECT * FROM bills WHERE batch_id=? ORDER BY rowid'); $q->execute([$batchId]);
    $pdf = bill_pdf($batch, $q->fetchAll(PDO::FETCH_ASSOC));
    header('Content-Type: application/pdf'); header('Cache-Control: no-store');
    header('Content-Disposition: attachment; filename="evote-bills-' . $batchId . '.pdf"'); header('Content-Length: ' . strlen($pdf));
    echo $pdf; exit;
}
function bill_api(string $action): void {
    if ($action === 'pdf' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {      // download link for the printer's own jobs
        $p = eg_player(); if (!$p) { http_response_code(404); exit('Open this site with the browser you printed from.'); }
        bill_send_pdf((int)($_GET['batch'] ?? 0), $p['id']);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') eg_fail('POST required', 405);
    if (!eg_same_origin()) eg_fail('cross-origin blocked', 403);
    if (stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') === false) eg_fail('application/json required', 415);
    $in = json_decode((string)file_get_contents('php://input'), true); if (!is_array($in)) $in = [];
    try {
        bill_expire();
        switch ($action) {
        case 'info': {
            $p = eg_player(true);
            eg_out(['ok' => true, 'denoms' => array_map('eg_fmt', bill_denoms()), 'fee' => eg_fmt(bill_fee()), 'max' => (int)bill_setting('max'),
                    'paused' => bill_setting('paused') === '1', 'ready' => eg_ready(), 'balance' => eg_fmt((int)$p['balance']),
                    'layouts' => array_map(fn($l) => $l['label'], BILL_LAYOUTS), 'batches' => bill_batches_view('b.player=?', [$p['id']]),
                    'maxdays' => (int)bill_setting('maxdays'), 'faucet' => bill_faucet() ? eg_fmt(bill_faucet()) : null, 'fcap' => (int)bill_setting('fcap'),
                    'site_addr' => eg_site_addr(), 'vmax' => VBILL_MAX_COINS, 'bill_pk' => bill_pk_hex()]);
        }
        case 'print': {
            if (bill_setting('paused') === '1') throw new EgError('printing is paused by the admin');
            if (!eg_ready()) throw new EgError('printing is not set up yet (the admin needs to load the site wallet)');
            $denom = eg_parse_amount((string)($in['denom'] ?? ''));
            $tokCold = ($in['kind'] ?? 'site') === 'wallet' && ($in['coin'] ?? '') === 'token';
            if (!$tokCold && ($denom === null || !in_array($denom, bill_denoms(), true))) throw new EgError('pick one of the listed bill values');
            $count = (int)($in['count'] ?? 0); $max = (int)bill_setting('max');
            if ($count < 1 || $count > $max) throw new EgError("print 1 to $max bills at a time");
            if (($in['kind'] ?? 'site') === 'wallet') {
                $mode = (string)($in['codemode'] ?? 'hidden'); if (!in_array($mode, ['hidden', 'open', 'mature'], true)) throw new EgError('unknown code option');
                $mat = 0;
                if ($mode === 'mature') {
                    $md = (int)($in['mature_days'] ?? 0); $maxd = max(1, (int)bill_setting('maxdays'));
                    if ($md < 1 || $md > $maxd) throw new EgError("matures in: 1 to $maxd days");
                    $mat = bill_day() + $md * 86400;            // the start of that UTC day
                }
                $r = (($in['coin'] ?? '') === 'token') ? bill_print_token_wallet((string)($in['voucher'] ?? ''), (int)($in['tdenom'] ?? 0), $count, bill_fee(), $mode, $mat)
                                                         : bill_print_wallet($denom, $count, bill_fee(), $mode, $mat);
                eg_out(['ok' => $r['count'] > 0, 'kind' => 'wallet', 'balance' => eg_fmt((int)eg_player()['balance'])] + $r + ($r['count'] > 0 ? [] : ['err' => 'no bill could be funded: ' . $r['err']]));
            }
            $layout = (string)($in['layout'] ?? 'large'); if (!isset(BILL_LAYOUTS[$layout])) throw new EgError('unknown page layout');
            $fee = bill_fee(); $cost = $count * ($denom + $fee);
            $days = (int)($in['valid_days'] ?? 0); $maxd = (int)bill_setting('maxdays');
            if ($days < 0 || $days > $maxd) throw new EgError("valid for: 0 (no end date) to $maxd days");
            $expires = $days > 0 ? bill_day() + ($days + 1) * 86400 - 1 : 0;     // to the end of that UTC day
            $kp = bill_keypair(); $base = bill_base_url();
            $id = eg_lock(function () use ($denom, $count, $layout, $fee, $cost, $kp, $base, $expires) {
                $p = eg_player(); if (!$p) throw new EgError('no wallet - reload the page');
                $db = bills_db(); $db->beginTransaction();
                try {
                    $u = $db->prepare('UPDATE eg_players SET balance=balance-?, updated=? WHERE id=? AND balance>=?');
                    $u->execute([$cost, time(), $p['id'], $cost]);
                    if ($u->rowCount() !== 1) throw new EgError('not enough balance: ' . $count . ' bill(s) cost ' . eg_fmt($cost) . ' weight' . ($fee ? ' (incl. ' . eg_fmt($fee) . ' printing fee each)' : '') . ' - deposit EVOTE first');
                    $db->prepare('INSERT INTO bill_batches(player,denom,count,fee,layout,base_url,created,expires) VALUES(?,?,?,?,?,?,?,?)')
                       ->execute([$p['id'], $denom, $count, $fee, $layout, $base, time(), $expires]);
                    $bid = (int)$db->lastInsertId(); $now = time();
                    // faucet: each bill can carry a small reward paid by the site, within the daily budget, the per-printer
                    // daily cap and what the bankroll can cover. It only pays out when SOMEONE ELSE redeems the bill.
                    $nf = 0; $f = bill_faucet();
                    if ($f > 0) {
                        $day = bill_day();
                        $used = (int)$db->query("SELECT COALESCE(SUM(x.faucet),0) FROM bills x JOIN bill_batches b ON b.id=x.batch_id WHERE b.created>=$day")->fetchColumn();
                        $q = $db->prepare("SELECT COUNT(*) FROM bills x JOIN bill_batches b ON b.id=x.batch_id WHERE b.player=? AND b.created>=$day AND x.faucet>0"); $q->execute([$p['id']]);
                        $budget = eg_parse_amount(bill_setting('fbudget')) ?? 0;
                        $nf = max(0, min($count, (int)bill_setting('fcap') - (int)$q->fetchColumn(), intdiv(max(0, $budget - $used), $f)));
                        if ($nf > 0) { try { $free = eg_bank()['free']; } catch (Throwable $e) { $free = 0; } $nf = max(0, min($nf, intdiv(max(0, $free), $f))); }
                    }
                    $ins = $db->prepare('INSERT OR IGNORE INTO bills(serial,batch_id,amount,issued,sig,faucet,sec) VALUES(?,?,?,?,?,?,?)');
                    for ($i = 0; $i < $count; ) {
                        $s = bill_new_serial();
                        $ins->execute([$s, $bid, $denom, $now, b64u(sodium_crypto_sign_detached(bill_msg($s, $denom, $now), $kp['sk'])), $i < $nf ? $f : 0, $i < $nf ? 1 : 0]);
                        if ($ins->rowCount() === 1) $i++;                          // (a serial clash is ~impossible; just draw again)
                    }
                    $db->commit();
                    return $bid;
                } catch (Throwable $e) { $db->rollBack(); throw $e; }
            });
            $nfq = bills_db()->prepare('SELECT COUNT(*) FROM bills WHERE batch_id=? AND faucet>0'); $nfq->execute([$id]);
            eg_out(['ok' => true, 'batch' => $id, 'count' => $count, 'cost' => eg_fmt($cost), 'pdf' => '?b=pdf&batch=' . $id, 'faucet_bills' => (int)$nfq->fetchColumn(),
                    'balance' => eg_fmt((int)eg_player()['balance'])]);
        }
        case 'check': {
            if (!isset($in['bills'])) { bill_rate_limit(); eg_out(['ok' => true] + bill_check((string)($in['bill'] ?? ''))); }
            $list = $in['bills']; if (!is_array($list) || !$list || count($list) > 100) throw new EgError('check 1 to 100 bills at a time');
            for ($i = 0; $i < count($list); $i += 10) bill_rate_limit();        // a big batch counts as several checks
            $res = []; $sum = ['genuine' => 0, 'value' => 0, 'spent' => 0, 'bad' => 0]; $seen = [];
            foreach ($list as $raw) {
                $c = bill_check((string)$raw); $key = $c['serial'] ?? (string)$raw;
                if (isset($seen[$key])) { $c = ['valid' => false, 'state' => 'duplicate', 'msg' => 'Listed twice.'] + $c; }
                $seen[$key] = 1; $res[] = $c;
                if ($c['valid'] && $c['state'] === 'active') { $sum['genuine']++; $sum['value'] += eg_parse_amount($c['amount']) ?? 0; }
                elseif (in_array($c['state'], ['redeemed', 'void', 'expired', 'duplicate'], true)) $sum['spent']++; else $sum['bad']++;
            }
            $sum['value'] = eg_fmt($sum['value']);
            eg_out(['ok' => true, 'results' => $res, 'summary' => $sum]);
        }
        case 'wcheck': { bill_rate_limit(); eg_out(['ok' => true] + bill_wcheck((string)($in['serial'] ?? ''))); }
        case 'wsweep': {                     // the coins on a cold wallet bill (back QR + code) -> this wallet on the site (token coins -> the given address)
            bill_rate_limit();
            $GLOBALS['__tok_to'] = (string)($in['to'] ?? '');
            $k = bill_wallet_open((string)($in['wallet'] ?? ''), (string)($in['code'] ?? ''));
            $mq = bills_db()->prepare('SELECT codemode, mature_at FROM wbills WHERE addr=?'); $mq->execute([$k['pub']]); $mw = $mq->fetch(PDO::FETCH_ASSOC);
            if ($mw && $mw['codemode'] === 'mature' && time() < (int)$mw['mature_at']) throw new EgError('this bill matures on ' . gmdate('Y-m-d', (int)$mw['mature_at']) . ' UTC - it can be swept from then');
            $r = eg_lock(function () use ($k) {
                $p = eg_player(true); $site = eg_site_addr(); if ($site === '') throw new EgError('the site wallet is not set up yet');
                $bal = eg_evote('balance', ['pub' => $k['pub']]);
                $coins = $bal['coins'] ?? []; $tcoins = [];
                foreach ($bal['tokens'] ?? [] as $t) foreach ($t['coins'] ?? [] as $c) $tcoins[] = ['hash' => $c['hash'], 'amount' => (int)$c['amount'], 'asset' => (string)$t['id'], 'sym' => (string)$t['symbol']];
                if (!$coins && !$tcoins) throw new EgError('this bill is empty: its coins were already moved');
                $tmsg = '';
                if ($tcoins) {
                    $syms = []; foreach ($tcoins as $c) $syms[$c['sym']] = ($syms[$c['sym']] ?? 0) + $c['amount'];
                    $what = implode(' + ', array_map(fn($k2, $v) => "$v $k2", array_keys($syms), $syms));
                    $to = trim((string)($GLOBALS['__tok_to'] ?? ''));
                    if (!bill_addr_ok($to)) throw new EgError("this bill holds $what. This site keeps no tokens: enter your EVOTE address (Your EVOTE address for tokens) and sweep again");
                    $f = bill_forward($tcoins, $to, 'sweep', $k['pub'], $k);
                    if ($f['moved'] === 0) throw new EgError('the ledger took none of the token coins' . ($f['err'] !== '' ? ': ' . $f['err'] : ''));
                    $tmsg = $what . ' sent to your address ' . substr($to, 0, 16) . '...' . ($f['failed'] ? ' (' . $f['failed'] . ' coin(s) not taken: ' . $f['err'] . ')' : '');
                }
                if (!$coins) {
                    bills_db()->prepare("UPDATE wbills SET status='swept', swept_at=? WHERE addr=? AND status<>'swept'")->execute([time(), $k['pub']]);
                    return ['credited' => '0', 'tokens' => $tmsg];
                }
                $lines = array_map(fn($c) => eg_make_line($k, 'SIGNED_TRANSFER', [$c['hash'], $site, (string)$c['amount'], (string)(time() + 3600)]), $coins);
                $res = eg_evote('redeem', ['lines' => $lines]);
                $credit = 0; $db = bills_db(); $db->beginTransaction();
                try {
                    foreach ($res['items'] ?? [] as $it) {
                        if (($it['status'] ?? '') !== 'deposited' || ($it['to'] ?? '') !== $site) continue;
                        $ins = $db->prepare('INSERT OR IGNORE INTO eg_deposits(line_hash,player,weight,from_addr,ts) VALUES(?,?,?,?,?)');
                        $ins->execute([$it['hash'], $p['id'], (int)$it['amount'], $it['from'], time()]);
                        if ($ins->rowCount() === 1) $credit += (int)$it['amount'];
                    }
                    if ($credit > 0) $db->prepare('UPDATE eg_players SET balance=balance+?, updated=? WHERE id=?')->execute([$credit * EG_M, time(), $p['id']]);
                    $db->prepare("UPDATE wbills SET status='swept', swept_at=? WHERE addr=? AND status<>'swept'")->execute([time(), $k['pub']]);
                    $db->commit();
                } catch (Throwable $e) { $db->rollBack(); throw $e; }
                if ($credit === 0) throw new EgError('the ledger took none of the coins (' . implode('; ', array_map(fn($i) => ($i['status'] ?? '?') . (isset($i['err']) ? ': ' . $i['err'] : ''), $res['items'] ?? [])) . ')');
                return ['credited' => eg_fmt($credit * EG_M), 'tokens' => $tmsg];
            });
            eg_out(['ok' => true, 'balance' => eg_fmt((int)eg_player()['balance'])] + $r);
        }
        case 'vcheck': {                     // a voucher bill: by serial (front QR) or by its lines (back QR)
            bill_rate_limit();
            if (($sn = (string)($in['serial'] ?? '')) !== '') {
                $r = vbill_row($sn);
                if (!$r) { bill_log_scan(strtoupper(preg_replace('/[\s-]/', '', $sn) ?? ''), 'unknown'); eg_out(['ok' => true, 'valid' => false, 'state' => 'unknown', 'msg' => 'No voucher bill with this serial was printed here.']); }
                eg_out(['ok' => true] + vbill_check_row($r));
            }
            $lines = vbill_lines_from($in['voucher'] ?? '');
            $st = vbill_status($lines);
            $q = bills_db()->prepare('SELECT serial FROM vbills WHERE lhash=?'); $q->execute([vbill_lhash($lines)]); $sn = $q->fetchColumn();
            eg_out(['ok' => true, 'kind' => 'voucher'] + ($sn ? ['serial' => bill_fmt_serial((string)$sn)] : []) + $st);
        }
        case 'vprint': {                     // voucher bills from vouchers people made in their own wallet - one, or a sheet of them
            bill_rate_limit();
            if (bill_setting('paused') === '1') throw new EgError('printing is paused by the admin');
            if (eg_site_addr() === '') throw new EgError('the site wallet is not set up yet');
            $raw = $in['vouchers'] ?? null;
            if (!is_array($raw)) $raw = [$in['voucher'] ?? ''];
            $raw = array_values(array_filter(array_map(fn($x) => is_string($x) ? $x : '', $raw), fn($x) => trim($x) !== ''));
            if (!$raw) throw new EgError('paste a voucher first');
            if (count($raw) > VBILL_MAX_PER_JOB) throw new EgError('at most ' . VBILL_MAX_PER_JOB . ' voucher bills per print job');
            $layout = (string)($in['layout'] ?? 'large'); if (!isset(BILL_LAYOUTS[$layout])) throw new EgError('unknown page layout');
            $base = bill_base_url(); $todo = []; $seen = [];
            foreach ($raw as $i => $one) {
                $pre = count($raw) > 1 ? 'voucher ' . ($i + 1) . ': ' : '';
                try {
                    $lines = vbill_lines_from($one);
                    if (!$lines) throw new EgError('no signed transfer to this site in it - make the voucher out to this site\'s address: ' . eg_site_addr());
                    if (count($lines) > VBILL_MAX_COINS) throw new EgError('at most ' . VBILL_MAX_COINS . ' coins fit on one voucher bill (one QR) - make several smaller vouchers');
                    $payload = vbill_payload($lines, $base);
                    if (strlen($payload) > VBILL_MAX_PAYLOAD) throw new EgError('too much for one QR - use fewer coins');
                    $st = vbill_status($lines);
                    if (!$st['valid']) throw new EgError($st['msg']);
                    if ($st['expires'] - time() < 3600) throw new EgError('this voucher expires within the hour - make a new one');
                    $lh = vbill_lhash($lines);
                    if (isset($seen[$lh])) throw new EgError('this voucher is in the list twice');
                    $seen[$lh] = true;
                    if ($layout !== 'large' && vbill_module_pt($payload, $layout) < VBILL_MIN_MODULE_PT)
                        throw new EgError('too many coins for the ' . BILL_LAYOUTS[$layout]['label'] . ' size: its back QR would print too small to scan. Use 4 per page, or make it with fewer coins');
                } catch (EgError $e) { throw new EgError($pre . $e->getMessage()); }
                $todo[] = [$lh, $st, $lines, $payload];
            }
            $p = eg_player(true); $db = bills_db(); $items = []; $total = 0;
            foreach ($todo as [$lh, $st, $lines, $payload]) {
                $q = $db->prepare('SELECT * FROM vbills WHERE lhash=?'); $q->execute([$lh]); $row = $q->fetch(PDO::FETCH_ASSOC); $q->closeCursor();
                if (!$row) {                     // printed before: the same serial again, never a second bill
                    $row = ['serial' => bill_new_serial(), 'lhash' => $lh, 'player' => $p['id'], 'signer' => $st['signer'], 'lines' => json_encode(array_keys($lines), JSON_UNESCAPED_SLASHES),
                            'amount' => (int)(eg_parse_amount($st['amount']) ?? 0), 'created' => time(), 'expires' => (int)$st['expires'], 'asset' => $st['asset'], 'sym' => $st['asset'] ? $st['sym'] : ''];
                    $db->prepare('INSERT INTO vbills(serial,lhash,player,signer,lines,amount,created,expires,asset,sym) VALUES(?,?,?,?,?,?,?,?,?,?)')
                       ->execute([$row['serial'], $lh, $row['player'], $row['signer'], $row['lines'], $row['amount'], $row['created'], $row['expires'], $row['asset'], $row['sym']]);
                }
                $items[] = ['row' => $row, 'payload' => $payload]; $total += (int)$row['amount'];
            }
            $first = $items[0]['row'];
            $syms = array_unique(array_map(fn($it) => bill_sym((string)($it['row']['sym'] ?? '')), $items));
            eg_out(['ok' => true, 'count' => count($items), 'serial' => bill_fmt_serial($first['serial']), 'sym' => count($syms) === 1 ? reset($syms) : '',
                    'serials' => array_map(fn($it) => bill_fmt_serial($it['row']['serial']), $items),
                    'amount' => eg_fmt(count($items) === 1 ? (int)$first['amount'] : $total), 'expires' => (int)min(array_map(fn($it) => (int)$it['row']['expires'], $items)),
                    'layout' => $layout, 'pdf' => base64_encode(vbill_pdf($items, $layout, $base))]);
        }
        case 'vredeem': {                    // the back QR (the signed lines): the coins move to this site, the value into this wallet
            bill_rate_limit();
            $lines = vbill_lines_from($in['voucher'] ?? '');
            if (!$lines) throw new EgError('scan the BACK of the voucher bill (the big QR) - the front only checks it');
            $st = vbill_status($lines);
            if (!$st['valid']) throw new EgError($st['msg']);
            if ($st['asset'] !== '') {             // a token voucher: the coins pass through this site to the redeemer's own address
                $to = trim((string)($in['to'] ?? ''));
                if (!bill_addr_ok($to)) throw new EgError('this voucher bill holds ' . $st['amount'] . ' ' . $st['sym'] . '. This site keeps no tokens: enter your EVOTE address to receive them');
                $r = eg_lock(function () use ($lines, $st, $to) {
                    $p = eg_player(true); $site = eg_site_addr(); if (!eg_site_key()) throw new EgError('the site wallet is not loaded');
                    $res = eg_evote('redeem', ['raw' => implode("\n", array_keys($lines))]);
                    $got = []; $why = '';
                    foreach ($res['items'] ?? [] as $it) {
                        if (($it['to'] ?? '') === $site && ($it['status'] ?? '') === 'token_received') $got[] = ['hash' => (string)$it['coin'], 'amount' => (int)$it['amount'], 'asset' => $st['asset'], 'sym' => $st['sym']];
                        elseif (isset($it['err'])) $why = (string)$it['err'];
                    }
                    if (!$got) throw new EgError('the ledger took none of the coins' . ($why !== '' ? ': ' . $why : ''));
                    bills_db()->prepare("UPDATE vbills SET status='redeemed', redeemed_by=?, redeemed_at=? WHERE lhash=?")->execute([$p['id'], time(), vbill_lhash($lines)]);
                    $f = bill_forward($got, $to, 'voucher', vbill_lhash($lines));
                    return ['credited' => $f['amount'] . ' ' . $st['sym'], 'sym' => $st['sym'], 'to' => $to,
                            'tokens' => $f['amount'] . ' ' . $st['sym'] . ' sent to your address ' . substr($to, 0, 16) . '...'
                                      . ($f['failed'] ? ' - ' . $f['failed'] . ' coin(s) are waiting (' . $f['err'] . '); the admin can send them again' : '')];
                });
                eg_out(['ok' => true, 'balance' => eg_fmt((int)eg_player()['balance'])] + $r);
            }
            $r = eg_lock(function () use ($lines) {
                $p = eg_player(true); $site = eg_site_addr();
                $res = eg_evote('redeem', ['raw' => implode("\n", array_keys($lines))]);
                $credit = 0; $db = bills_db(); $db->beginTransaction();
                try {
                    foreach ($res['items'] ?? [] as $it) {
                        if (($it['status'] ?? '') !== 'deposited' || ($it['to'] ?? '') !== $site) continue;
                        $ins = $db->prepare('INSERT OR IGNORE INTO eg_deposits(line_hash,player,weight,from_addr,ts) VALUES(?,?,?,?,?)');
                        $ins->execute([$it['hash'], $p['id'], (int)$it['amount'], $it['from'], time()]);
                        if ($ins->rowCount() === 1) $credit += (int)$it['amount'];
                    }
                    if ($credit > 0) {
                        $db->prepare('UPDATE eg_players SET balance=balance+?, updated=? WHERE id=?')->execute([$credit * EG_M, time(), $p['id']]);
                        $db->prepare("UPDATE vbills SET status='redeemed', redeemed_by=?, redeemed_at=? WHERE lhash=?")->execute([$p['id'], time(), vbill_lhash($lines)]);
                    }
                    $db->commit();
                } catch (Throwable $e) { $db->rollBack(); throw $e; }
                if ($credit === 0) throw new EgError('the ledger took none of the coins (' . implode('; ', array_map(fn($i) => ($i['status'] ?? '?') . (isset($i['err']) ? ': ' . $i['err'] : ''), $res['items'] ?? [])) . ')');
                return ['credited' => eg_fmt($credit * EG_M), 'sym' => 'EVOTE'];
            });
            eg_out(['ok' => true, 'balance' => eg_fmt((int)eg_player()['balance'])] + $r);
        }
        case 'lpage': {                      // open a Load page: it will show a code that changes every few seconds
            $p = eg_player(true); $sid = bill_new_serial(); $now = time();
            $db = bills_db(); $db->prepare('DELETE FROM bill_lpages WHERE seen<?')->execute([$now - 86400]);
            $db->prepare('INSERT INTO bill_lpages(sid,player,created,seen) VALUES(?,?,?,?)')->execute([$sid, $p['id'], $now, $now]);
            eg_out(['ok' => true, 'page' => $sid, 'step' => LOAD_OTP_STEP, 'scan_url' => bill_base_url() . '?load=scan',
                    'faucet_loader' => bill_setting('floader') === '1', 'self' => bill_setting('fself') === '1']);
        }
        case 'lotp': {                       // the Load page asks for its current code (and the result of the last load)
            $p = eg_player(); $sid = (string)($in['page'] ?? ''); $db = bills_db();
            $q = $db->prepare('SELECT * FROM bill_lpages WHERE sid=?'); $q->execute([$sid]); $pg = $q->fetch(PDO::FETCH_ASSOC); $q->closeCursor();
            if (!$pg || !$p || !hash_equals($pg['player'], $p['id'])) throw new EgError('this Load page is not yours - reload it');
            if ((int)$pg['seen'] < time() - LOAD_PAGE_IDLE) throw new EgError('this Load page timed out - press Start again');
            $db->prepare('UPDATE bill_lpages SET seen=? WHERE sid=?')->execute([time(), $sid]);
            $t = intdiv(time(), LOAD_OTP_STEP) * LOAD_OTP_STEP; $code = bill_otp($sid, $t);
            $q = $db->prepare('SELECT id, ts, serial, amount, bonus, status, msg FROM bill_loads WHERE sid=? ORDER BY id DESC LIMIT 5'); $q->execute([$sid]);
            $loads = array_map(fn($x) => ['id' => (int)$x['id'], 'ts' => (int)$x['ts'], 'serial' => bill_fmt_serial($x['serial']), 'amount' => eg_fmt((int)$x['amount']),
                'bonus' => eg_fmt((int)$x['bonus']), 'status' => $x['status'], 'msg' => $x['msg']], $q->fetchAll(PDO::FETCH_ASSOC));
            eg_out(['ok' => true, 'code' => $code, 'svg' => bill_qr_svg($code), 'next' => $t + LOAD_OTP_STEP - time(), 'loads' => $loads,
                    'balance' => eg_fmt((int)$p['balance'])]);
        }
        case 'load': {                       // a camera frame with the code from a Load page + a bill -> load it
            bill_rate_limit();
            $codes = $in['codes'] ?? null;
            if (!is_array($codes) || !$codes || count($codes) > 10) throw new EgError('no codes were read from the picture');
            $otp = null; $bills = []; $secs = []; $ign = 0;
            foreach ($codes as $c) {
                $t = is_array($c) ? trim((string)($c['t'] ?? '')) : ''; $qd = is_array($c) ? bill_quad_ok($c['q'] ?? null) : null;
                if ($t === '' || strlen($t) > 600) continue;
                if (($o = bill_otp_parse($t)) !== null) { if ($otp === null || $o['t'] > $otp['t']) $otp = $o + ['q' => $qd]; continue; }
                if (($sc = bill_sec_parse($t)) !== null) { $secs[] = $sc + ['q' => $qd]; continue; }
                $bc = bill_parse_input($t);
                if ($bc['kind'] === 'code') { $bills[$bc['serial']] = ['raw' => $t, 'q' => $qd]; continue; }
                $ign++;
            }
            if ($otp === null) throw new EgError('The code from your Load page is not in the picture. Hold the bill right next to the code on your screen so the camera sees both.');
            if (!$otp['ok']) throw new EgError('That screen code was not made by this site.');
            $age = time() - $otp['t'];
            if ($age > LOAD_OTP_MAX_AGE || $age < -LOAD_OTP_STEP) throw new EgError("That screen code is too old ({$age} s). It has to be the one showing right now - keep the Load page open and scan again.");
            $db = bills_db();
            $q = $db->prepare('SELECT * FROM bill_lpages WHERE sid=?'); $q->execute([$otp['sid']]); $pg = $q->fetch(PDO::FETCH_ASSOC); $q->closeCursor();
            if (!$pg || (int)$pg['seen'] < time() - LOAD_PAGE_IDLE) throw new EgError('That Load page was closed or timed out - press Start on it again.');
            if (!$bills) throw new EgError('No bill in the picture (or its QR could not be read). Hold the front of the bill flat beside the screen code.');
            if (count($bills) > 1) throw new EgError('Load one bill at a time - there are ' . count($bills) . ' bills in the picture.');
            $serial = array_key_first($bills); $bq = $bills[$serial];
            $chk = bill_check($bq['raw']);
            if (!$chk['valid']) throw new EgError($chk['msg']);
            $q = $db->prepare('SELECT x.*, b.player AS printer, b.layout, b.base_url, b.kind FROM bills x JOIN bill_batches b ON b.id=x.batch_id WHERE x.serial=?');
            $q->execute([$serial]); $b = $q->fetch(PDO::FETCH_ASSOC); $q->closeCursor();
            $flags = [];
            if ((int)$b['sec'] === 1) {
                $have = [];
                foreach ($secs as $sc) {
                    if (!$sc['ok'] || $sc['serial'] !== $serial) { bill_log_scan($serial, 'forged'); throw new EgError('NOT GENUINE: the small security codes do not belong to this bill.'); }
                    $have[$sc['pos']] = $sc['q'];
                }
                if (count($have) < 2) throw new EgError('Both small security codes on the left of the bill (top and bottom corner) must be readable in the picture too. Hold the bill flat and a little closer.');
                if (!$bq['q'] || !$have['A'] || !$have['B']) throw new EgError('The positions of the codes are missing - use the camera on the Load page.');
                $why = bill_geom_check($b, (string)$b['layout'], $bq['q'], $have);
                if ($why !== null) { bill_log_scan($serial, 'geometry'); throw new EgError('The codes in the picture do not match a printed bill: ' . $why . '. Scan the real printed bill, held flat.'); }
            } elseif ((int)$b['faucet'] > 0) $flags[] = 'old-bill';               // printed before the security codes existed
            if ($otp['q'] && $bq['q'] && bill_same_plane($otp['q'], $bq['q'])) $flags[] = 'same-screen?';
            $rv = (int)bill_setting('freview'); if ($rv > 0 && random_int(1, 100) <= $rv) $flags[] = 'spot-check';
            $snap = (string)($in['snap'] ?? ''); $jpg = null;
            if ($snap !== '') { $jpg = base64_decode(preg_replace('~^data:image/jpeg;base64,~', '', $snap) ?? '', true); if ($jpg === false || strlen($jpg) > LOAD_SNAP_MAX || substr($jpg, 0, 3) !== "\xFF\xD8\xFF") $jpg = null; }
            if ($jpg === null) throw new EgError('The snapshot of the scan is missing - use the camera on the Load page.');
            $to = (string)$pg['player']; $amount = (int)$b['amount']; $bonus = (int)$b['faucet'];
            $mine = hash_equals((string)$b['printer'], $to);
            if ($mine && bill_setting('fself') !== '1') $bonus = 0;               // the printer only gets the bill's own value back
            $hold = (bool)array_intersect($flags, ['same-screen?', 'spot-check']);
            $r = eg_lock(function () use ($db, $serial, $to, $amount, $bonus, $hold, $flags, $otp, $jpg, $mine, $b) {
                $db->beginTransaction();
                try {
                    if ($hold) {
                        $u = $db->prepare("UPDATE bills SET status='held' WHERE serial=? AND status='active'"); $u->execute([$serial]);
                        $ok = $u->rowCount() === 1;
                    } else $ok = bill_load_pay($db, $serial, $to, $amount, $bonus, 'active');
                    if (!$ok) throw new EgError('Already redeemed a moment ago.');
                    $msg = $hold ? 'Waiting for the site\'s review (' . implode(', ', $flags) . '). It is loaded as soon as the admin approves it.'
                                 : 'Loaded ' . eg_fmt($amount + $bonus) . ' into your wallet' . ($bonus ? ' (' . eg_fmt($amount) . ' + ' . eg_fmt($bonus) . ' faucet reward)' : '') . '.'
                                   . ($mine && (int)$b['faucet'] > 0 && !$bonus ? ' You printed this bill, so you get its own value back, without the faucet reward.' : '');
                    $db->prepare('INSERT INTO bill_loads(ts,sid,player,serial,amount,bonus,status,flags,msg,ip) VALUES(?,?,?,?,?,?,?,?,?,?)')
                       ->execute([time(), $otp['sid'], $to, $serial, $amount, $bonus, $hold ? 'review' : 'loaded', implode(',', $flags), $msg, hash('sha256', 'bills|' . ($_SERVER['REMOTE_ADDR'] ?? ''))]);
                    $id = (int)$db->lastInsertId(); $f = bill_snap_dir() . "/$id.jpg";
                    if (file_put_contents($f, $jpg) === false) throw new EgError('could not save the snapshot');
                    $db->prepare('UPDATE bill_loads SET snap=? WHERE id=?')->execute(["$id.jpg", $id]);
                    $db->commit();
                    return ['id' => $id, 'status' => $hold ? 'review' : 'loaded', 'msg' => $msg];
                } catch (Throwable $e) { $db->rollBack(); throw $e; }
            });
            eg_out(['ok' => true, 'serial' => bill_fmt_serial($serial), 'amount' => eg_fmt($amount), 'bonus' => eg_fmt($bonus), 'flags' => $flags] + $r);
        }
        case 'redeem': {                     // the bills' value goes into this wallet (withdraw it to an EVOTE address from the wallet drawer)
            $list = $in['bills'] ?? [(string)($in['bill'] ?? '')];
            if (!is_array($list) || !$list || count($list) > 100) throw new EgError('redeem 1 to 100 bills at a time');
            for ($i = 0; $i < count($list); $i += 10) bill_rate_limit();
            $r = eg_lock(function () use ($list) {
                $p = eg_player(true); $db = bills_db(); $db->beginTransaction();
                try {
                    $res = []; $total = 0; $fauc = 0; $now = time();
                    $u = $db->prepare("UPDATE bills SET status='redeemed', redeemed_by=?, redeemed_at=?, paid=? WHERE serial=? AND status='active'");
                    foreach ($list as $raw) {
                        $c = bill_parse_input((string)$raw);
                        if ($c['kind'] !== 'code') { $res[] = ['ok' => false, 'msg' => $c['kind'] === 'serial' ? 'Scan the QR (the full code) to redeem - the serial alone can only check a bill.' : 'Not a bill code.']; continue; }
                        $chk = bill_check((string)$raw);
                        if (!$chk['valid']) { $res[] = ['ok' => false, 'serial' => $chk['serial'] ?? '', 'msg' => $chk['msg']]; continue; }
                        $q = $db->prepare('SELECT x.amount, x.faucet, b.player FROM bills x JOIN bill_batches b ON b.id=x.batch_id WHERE x.serial=?'); $q->execute([$c['serial']]); $b = $q->fetch(PDO::FETCH_ASSOC); $q->closeCursor();
                        if ((int)$b['faucet'] > 0 && bill_setting('floader') === '1') {     // faucet rewards are paid through the bill loader only
                            $res[] = ['ok' => false, 'serial' => $chk['serial'], 'loader' => true, 'msg' => 'This bill carries a ' . eg_fmt((int)$b['faucet']) . ' faucet reward, which is only paid through Load a bill: hold the bill next to the code on your screen and scan both with the camera.']; continue; }
                        $bonus = hash_equals((string)$b['player'], (string)$p['id']) ? 0 : (int)$b['faucet'];   // the printer can't cash their own faucet bills
                        $pay = (int)$b['amount'] + $bonus;
                        $u->execute([$p['id'], $now, $pay, $c['serial']]);
                        if ($u->rowCount() !== 1) { $res[] = ['ok' => false, 'serial' => $chk['serial'], 'msg' => 'Already redeemed a moment ago.']; continue; }
                        $total += $pay; $fauc += $bonus;
                        $res[] = ['ok' => true, 'serial' => $chk['serial'], 'amount' => eg_fmt($pay), 'msg' => 'Redeemed: ' . eg_fmt($pay) . ' weight' . ($bonus ? ' (incl. ' . eg_fmt($bonus) . ' faucet reward)' : '') . '.'];
                    }
                    if ($total > 0) $db->prepare('UPDATE eg_players SET balance=balance+?, updated=? WHERE id=?')->execute([$total, $now, $p['id']]);
                    $db->commit();
                    return ['results' => $res, 'total' => eg_fmt($total), 'faucet' => eg_fmt($fauc), 'redeemed' => count(array_filter($res, fn($x) => $x['ok']))];
                } catch (Throwable $e) { $db->rollBack(); throw $e; }
            });
            eg_out(['ok' => true, 'balance' => eg_fmt((int)eg_player()['balance'])] + $r);
        }
        case 'admin': {
            bill_admin_guard();
            $op = (string)($in['op'] ?? '');
            $db = bills_db();
            if ($op === 'state') {
                $t = $db->query("SELECT COUNT(*) n, COALESCE(SUM(amount),0) v, COALESCE(SUM(status='active'),0) an, COALESCE(SUM(CASE WHEN status='active' THEN amount END),0) av,
                    COALESCE(SUM(status='redeemed'),0) rn, COALESCE(SUM(status='void'),0) vn, COALESCE(SUM(status='expired'),0) en FROM bills")->fetch(PDO::FETCH_ASSOC);
                $day = bill_day();
                $fs = $db->query("SELECT COALESCE(SUM(CASE WHEN status='active' THEN faucet END),0) owed, COALESCE(SUM(CASE WHEN status='redeemed' THEN paid-amount END),0) paidout,
                    COALESCE(SUM(CASE WHEN status='redeemed' AND paid=amount THEN faucet END),0) kept FROM bills WHERE faucet>0")->fetch(PDO::FETCH_ASSOC);
                $ftoday = (int)$db->query("SELECT COALESCE(SUM(x.faucet),0) FROM bills x JOIN bill_batches b ON b.id=x.batch_id WHERE b.created>=$day")->fetchColumn();
                $scans = array_map(fn($x) => ['ts' => (int)$x['ts'], 'serial' => $x['serial'] ? bill_fmt_serial($x['serial']) : '', 'state' => $x['state'], 'ip' => $x['ip']],
                    $db->query('SELECT * FROM bill_scans ORDER BY id DESC LIMIT 40')->fetchAll(PDO::FETCH_ASSOC));
                $printers = array_map(fn($x) => ['player' => substr($x['player'], 0, 10), 'printed' => (int)$x['n'], 'faucet' => (int)$x['nf'], 'by_others' => (int)$x['other'], 'by_self' => (int)$x['self'], 'unspent' => (int)$x['act']],
                    $db->query("SELECT b.player, COUNT(*) n, SUM(x.faucet>0) nf, SUM(x.status='redeemed' AND x.redeemed_by<>b.player) other, SUM(x.status='redeemed' AND x.redeemed_by=b.player) self, SUM(x.status='active') act
                                FROM bills x JOIN bill_batches b ON b.id=x.batch_id GROUP BY b.player ORDER BY n DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC));
                $fees = (int)$db->query('SELECT COALESCE(SUM(fee*count),0) FROM bill_batches')->fetchColumn();
                $bank = null; try { $b = eg_bank(); $bank = ['holdings' => eg_fmt($b['holdings']), 'owed' => eg_fmt($b['liabilities']), 'free' => eg_fmt($b['free']), 'short' => $b['free'] < 0]; } catch (Throwable $e) { $bank = ['err' => $e->getMessage()]; }
                $tpl = []; foreach (glob(bill_tpl_dir() . '/*_{front,back}.jpg', GLOB_BRACE) ?: [] as $f) { $k = basename($f, '.jpg'); if (!str_starts_with($k, 'builtin_')) $tpl[] = $k; }
                eg_out(['ok' => true, 'bank' => $bank, 'pk' => bill_pk_hex(),
                        'totals' => ['printed' => (int)$t['n'], 'printed_value' => eg_fmt((int)$t['v']), 'outstanding' => (int)$t['an'], 'outstanding_value' => eg_fmt((int)$t['av']),
                                     'redeemed' => (int)$t['rn'], 'void' => (int)$t['vn'], 'expired' => (int)$t['en'], 'fees' => eg_fmt($fees)],
                        'faucet' => ['on' => bill_faucet() > 0, 'owed' => eg_fmt((int)$fs['owed']), 'paid' => eg_fmt((int)$fs['paidout']), 'kept' => eg_fmt((int)$fs['kept']), 'today' => eg_fmt($ftoday)],
                        'scans' => $scans, 'printers' => $printers,
                        'loads' => array_map(fn($x) => ['id' => (int)$x['id'], 'ts' => (int)$x['ts'], 'serial' => bill_fmt_serial($x['serial']), 'amount' => eg_fmt((int)$x['amount']),
                            'bonus' => eg_fmt((int)$x['bonus']), 'player' => substr($x['player'], 0, 10), 'status' => $x['status'], 'flags' => $x['flags'], 'ip' => substr($x['ip'], 0, 8)],
                            $db->query("SELECT * FROM bill_loads ORDER BY (status='review') DESC, id DESC LIMIT 40")->fetchAll(PDO::FETCH_ASSOC)),
                        'loader' => ['floader' => bill_setting('floader') === '1', 'fself' => bill_setting('fself') === '1', 'freview' => (int)bill_setting('freview'),
                            'review' => (int)$db->query("SELECT COUNT(*) FROM bill_loads WHERE status='review'")->fetchColumn()],
                        'settings' => ['denoms' => bill_setting('denoms'), 'max' => bill_setting('max'), 'fee' => bill_setting('fee'), 'url' => bill_setting('url'), 'paused' => bill_setting('paused') === '1', 'maxdays' => bill_setting('maxdays'), 'faucet' => bill_setting('faucet'), 'fbudget' => bill_setting('fbudget'), 'fcap' => bill_setting('fcap'), 'auto_url' => bill_base_url()],
                        'templates' => $tpl, 'batches' => bill_batches_view('1', [], 40)]);
            }
            if ($op === 'settings') {
                $d = []; foreach (explode(',', (string)($in['denoms'] ?? '')) as $x) { $m = eg_parse_amount(trim($x)); if ($m === null || $m < 1) eg_fail('bill values: numbers with up to 3 decimals, separated by commas'); $d[] = eg_fmt($m); }
                if (!$d || count($d) > 20) eg_fail('give 1 to 20 bill values');
                $max = (int)($in['max'] ?? 0); if ($max < 1 || $max > 500) eg_fail('bills per print job: 1 to 500');
                if (eg_parse_amount((string)($in['fee'] ?? '')) === null) eg_fail('printing fee: a number of weight (0 = free)');
                $url = trim((string)($in['url'] ?? ''));
                if ($url !== '' && !preg_match('~^https?://[^\s?#]+$~', $url)) eg_fail('public link: the full https://... address of this page, without ?');
                eg_meta_set('bill_denoms', implode(',', array_unique($d))); eg_meta_set('bill_max', (string)$max);
                $md = (int)($in['maxdays'] ?? 365); if ($md < 0 || $md > 3650) eg_fail('longest "valid for": 0 to 3650 days');
                foreach (['faucet' => 'faucet reward per bill', 'fbudget' => 'faucet budget per day'] as $k => $lbl)
                    if (eg_parse_amount((string)($in[$k] ?? '0')) === null) eg_fail("$lbl: a number of weight (0 = faucet off)");
                $fc = (int)($in['fcap'] ?? 20); if ($fc < 0 || $fc > 1000) eg_fail('faucet bills per printer per day: 0 to 1000');
                eg_meta_set('bill_fee', (string)$in['fee']); eg_meta_set('bill_url', $url); eg_meta_set('bill_paused', !empty($in['paused']) ? '1' : '0');
                if (array_key_exists('freview', $in)) { $rv = (int)$in['freview']; if ($rv < 0 || $rv > 100) eg_fail('loads held for review: 0 to 100 percent'); eg_meta_set('bill_freview', (string)$rv); }
                if (array_key_exists('floader', $in)) eg_meta_set('bill_floader', !empty($in['floader']) ? '1' : '0');
                if (array_key_exists('fself', $in)) eg_meta_set('bill_fself', !empty($in['fself']) ? '1' : '0');
                eg_meta_set('bill_maxdays', (string)$md); eg_meta_set('bill_faucet', (string)($in['faucet'] ?? '0')); eg_meta_set('bill_fbudget', (string)($in['fbudget'] ?? '0')); eg_meta_set('bill_fcap', (string)$fc);
                eg_out(['ok' => true]);
            }
            if ($op === 'template') {
                $k = bill_tpl_key((string)($in['key'] ?? '')); $side = (string)($in['side'] ?? '');
                if ($k === null || !in_array($side, ['front', 'back'], true)) eg_fail('template: which bill value (or "all") and which side');
                $f = bill_tpl_dir() . "/{$k}_{$side}.jpg";
                $data = (string)($in['image'] ?? '');
                if ($data === '') { if (is_file($f)) unlink($f); eg_out(['ok' => true, 'removed' => true]); }
                $raw = base64_decode(preg_replace('~^data:image/[a-z+]+;base64,~', '', $data) ?? '', true);
                if ($raw === false || strlen($raw) > 4 * 1024 * 1024) eg_fail('the image must be under 4 MB');
                $j = bill_image_to_jpeg($raw); if ($j === null) eg_fail('not a usable image (JPEG/PNG/GIF/WebP, at least 200 x 80 px)');
                file_put_contents($f, $j);
                eg_out(['ok' => true]);
            }
            if ($op === 'find') {
                $c = bill_parse_input((string)($in['bill'] ?? ''));
                if ($c['kind'] === 'bad') eg_fail('enter a serial or scan/paste a bill code');
                $q = $db->prepare('SELECT x.*, b.player, b.created FROM bills x JOIN bill_batches b ON b.id=x.batch_id WHERE x.serial=?'); $q->execute([$c['serial']]);
                $b = $q->fetch(PDO::FETCH_ASSOC); if (!$b) eg_fail('no bill with that serial');
                eg_out(['ok' => true, 'bill' => ['serial' => bill_fmt_serial($b['serial']), 'amount' => eg_fmt((int)$b['amount']), 'status' => $b['status'], 'batch' => (int)$b['batch_id'],
                        'printer' => substr($b['player'], 0, 10), 'issued' => (int)$b['issued'], 'void_reason' => $b['void_reason'], 'redeemed_at' => $b['redeemed_at'] ? (int)$b['redeemed_at'] : null]]);
            }
            if ($op === 'void') {
                $c = bill_parse_input((string)($in['bill'] ?? '')); if ($c['kind'] === 'bad') eg_fail('enter the serial of the bill to void');
                $reason = mb_substr(trim((string)($in['reason'] ?? '')), 0, 120); $refund = !empty($in['refund']);
                $r = eg_lock(function () use ($c, $reason, $refund) {
                    $db = bills_db(); $db->beginTransaction();
                    try {
                        $q = $db->prepare('SELECT x.amount, b.player FROM bills x JOIN bill_batches b ON b.id=x.batch_id WHERE x.serial=? AND x.status=\'active\''); $q->execute([$c['serial']]);
                        $b = $q->fetch(PDO::FETCH_ASSOC); if (!$b) throw new EgError('no unspent bill with that serial');
                        $u = $db->prepare("UPDATE bills SET status='void', void_reason=?, voided_at=? WHERE serial=? AND status='active'"); $u->execute([$reason, time(), $c['serial']]);
                        if ($u->rowCount() !== 1) throw new EgError('please retry');
                        if ($refund) $db->prepare('UPDATE eg_players SET balance=balance+?, updated=? WHERE id=?')->execute([(int)$b['amount'], time(), $b['player']]);
                        $db->commit();
                        return ['amount' => eg_fmt((int)$b['amount']), 'refunded' => $refund];
                    } catch (Throwable $e) { $db->rollBack(); throw $e; }
                });
                eg_out(['ok' => true] + $r);
            }
            if ($op === 'lsnap') {                   // the snapshot of one load
                $q = $db->prepare('SELECT snap FROM bill_loads WHERE id=?'); $q->execute([(int)($in['id'] ?? 0)]); $f = (string)$q->fetchColumn(); $q->closeCursor();
                if ($f === '' || !preg_match('/^\d+\.jpg$/', $f) || !is_file(bill_snap_dir() . '/' . $f)) eg_fail('no snapshot for this load');
                eg_out(['ok' => true, 'img' => 'data:image/jpeg;base64,' . base64_encode((string)file_get_contents(bill_snap_dir() . '/' . $f))]);
            }
            if ($op === 'lreview') {                 // approve (pay) / reject (the bill is unspent again) / void a held load
                $id = (int)($in['id'] ?? 0); $act = (string)($in['action'] ?? '');
                if (!in_array($act, ['approve', 'reject', 'void'], true)) eg_fail('approve, reject or void');
                $r = eg_lock(function () use ($id, $act) {
                    $db = bills_db(); $db->beginTransaction();
                    try {
                        $q = $db->prepare("SELECT * FROM bill_loads WHERE id=? AND status='review'"); $q->execute([$id]); $l = $q->fetch(PDO::FETCH_ASSOC); $q->closeCursor();
                        if (!$l) throw new EgError('no load waiting for review with that number');
                        if ($act === 'approve') {
                            if (!bill_load_pay($db, $l['serial'], $l['player'], (int)$l['amount'], (int)$l['bonus'], 'held')) throw new EgError('the bill is not held any more');
                            $st = 'loaded'; $msg = 'Approved and loaded: ' . eg_fmt((int)$l['amount'] + (int)$l['bonus']) . ' into your wallet.';
                        } else {
                            $u = $act === 'void' ? $db->prepare("UPDATE bills SET status='void', void_reason='rejected in the bill loader review', voided_at=? WHERE serial=? AND status='held'")
                                                 : $db->prepare("UPDATE bills SET status='active' WHERE serial=? AND status='held'");
                            $u->execute($act === 'void' ? [time(), $l['serial']] : [$l['serial']]);
                            if ($u->rowCount() !== 1) throw new EgError('the bill is not held any more');
                            $st = 'rejected'; $msg = $act === 'void' ? 'Rejected by the site: the bill was voided.' : 'Not approved by the site. The bill is unspent again.';
                        }
                        $db->prepare('UPDATE bill_loads SET status=?, msg=?, decided_at=? WHERE id=?')->execute([$st, $msg, time(), $id]);
                        $db->commit();
                        return ['status' => $st];
                    } catch (Throwable $e) { $db->rollBack(); throw $e; }
                });
                eg_out(['ok' => true] + $r);
            }
            if ($op === 'tforwards') {               // token coins that passed through this site; 'retry' resends the failed ones
                $db = bills_db();
                if (!empty($in['retry'])) {
                    $q = $db->query("SELECT * FROM tforwards WHERE status='failed' AND src=" . $db->quote(eg_site_addr()) . " ORDER BY id LIMIT 200"); $rows = $q->fetchAll(PDO::FETCH_ASSOC); $q->closeCursor();
                    $by = []; foreach ($rows as $x) $by[$x['dest'] . '|' . $x['why'] . '|' . $x['ref']][] = $x;
                    $moved = 0;
                    foreach ($by as $grp) {
                        $f = bill_forward(array_map(fn($x) => ['hash' => $x['coin'], 'amount' => (int)$x['amount'], 'asset' => $x['asset'], 'sym' => $x['sym']], $grp), $grp[0]['dest'], $grp[0]['why'], $grp[0]['ref']);
                        if ($f['moved']) $db->exec("UPDATE tforwards SET status='resent' WHERE id IN (" . implode(',', array_map(fn($x) => (int)$x['id'], $grp)) . ") AND status='failed'");
                        $moved += $f['moved'];
                    }
                    eg_out(['ok' => true, 'resent' => $moved]);
                }
                $q = $db->query('SELECT id,ts,coin,sym,amount,dest,why,ref,status,err FROM tforwards ORDER BY id DESC LIMIT 100');
                eg_out(['ok' => true, 'rows' => $q->fetchAll(PDO::FETCH_ASSOC),
                        'failed' => (int)$db->query("SELECT COUNT(*) FROM tforwards WHERE status='failed'")->fetchColumn()]);
            }
            if ($op === 'pdf') {
                $q = $db->prepare('SELECT * FROM bill_batches WHERE id=?'); $q->execute([(int)($in['batch'] ?? 0)]); $batch = $q->fetch(PDO::FETCH_ASSOC);
                if (!$batch) eg_fail('no such print job');
                $q = $db->prepare('SELECT * FROM bills WHERE batch_id=? ORDER BY rowid'); $q->execute([(int)$batch['id']]);
                eg_out(['ok' => true, 'pdf' => base64_encode(bill_pdf($batch, $q->fetchAll(PDO::FETCH_ASSOC)))]);
            }
            eg_fail('unknown admin op');
        }
        default: eg_fail('unknown action', 404);
        }
    } catch (Throwable $e) { eg_fail($e->getMessage()); }
}
if (isset($_GET['b'])) bill_api((string)$_GET['b']);

/* ---------------- pages ---------------- */
function bill_page_head(string $title): void {
    header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store');
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'unsafe-inline'; img-src 'self' data: blob:; media-src 'self' blob:; frame-ancestors 'none'");
    $t = htmlspecialchars($title, ENT_QUOTES);
    echo <<<HTML
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>{$t}</title>
<style>
:root{--bg:#0c1416;--card:#13201f;--line:#24403c;--ink:#e9f1ee;--mut:#93aaa4;--teal:#2fb3a3;--gold:#d9b25c;--bad:#ff7a6b;--good:#5fe0a2}
*{box-sizing:border-box}body{margin:0;background:radial-gradient(1200px 600px at 20% -10%,#163331 0,transparent 60%),var(--bg);color:var(--ink);font:15px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
.wrap{max-width:980px;margin:0 auto;padding:22px 16px 80px}h1{font-size:28px;margin:4px 0 2px;letter-spacing:.5px}h1 b{color:var(--gold)}h2{font-size:18px;margin:0 0 10px}
.sub{color:var(--mut);margin:0 0 18px}.card{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:18px;margin:0 0 14px}
.grid{display:grid;grid-template-columns:1.1fr .9fr;gap:14px}@media(max-width:820px){.grid{grid-template-columns:1fr}}
label{display:block;font-size:12px;text-transform:uppercase;letter-spacing:.08em;color:var(--mut);margin:10px 0 4px}
input,select,textarea{width:100%;background:#0b1514;border:1px solid var(--line);border-radius:9px;color:var(--ink);padding:9px 11px;font:inherit}
.row{display:flex;gap:10px;align-items:flex-end}.row>*{flex:1}
.btn{background:#1d3532;border:1px solid var(--line);color:var(--ink);padding:9px 16px;border-radius:9px;font-weight:600;cursor:pointer;font:inherit;font-weight:600}
.btn.pri{background:linear-gradient(180deg,#e2c06c,#c99a3d);border-color:#c99a3d;color:#1a1408}.btn:disabled{opacity:.5;cursor:default}
.mut{color:var(--mut)}.tiny{font-size:13px}.mono{font-family:ui-monospace,Menlo,Consolas,monospace}.good{color:var(--good)}.bad{color:var(--bad)}
table{width:100%;border-collapse:collapse;font-size:14px}td,th{padding:7px 6px;border-bottom:1px solid var(--line);text-align:left}th{color:var(--mut);font-weight:600;font-size:12px;text-transform:uppercase}
.pill{display:inline-block;padding:1px 8px;border-radius:99px;background:#1d3532;font-size:12px}.top{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap}
.res{border-radius:12px;padding:16px;margin-top:12px;border:1px solid var(--line)}.res.ok{background:#0f2a1f;border-color:#2b6b4c}.res.no{background:#2c1412;border-color:#7a3029}
.res .big{font-size:22px;font-weight:700}.hidden{display:none}a{color:var(--teal)}
</style></head><body><div class="wrap">
HTML;
}
function bill_page_foot(): void { echo "</div></body></html>"; }

/* --- public check page: ?bill=<signed code>  (what a phone camera opens) --- */
if (isset($_GET['bill'])) {
    try { bill_expire(); bill_rate_limit(); $r = bill_check((string)$_GET['bill']); }
    catch (Throwable $e) { $r = ['valid' => false, 'state' => 'error', 'msg' => $e->getMessage()]; }
    bill_page_head('Check an EVOTE bill');
    $cls = $r['valid'] ? 'ok' : 'no';
    $head = $r['valid'] ? '✓ Genuine EVOTE bill' : (in_array($r['state'], ['redeemed', 'void', 'expired'], true) ? '✗ Not spendable' : '✗ Not a valid bill');
    echo '<h1>EVOTE <b>Bill check</b></h1><div class="res ' . $cls . '"><div class="big">' . $head . '</div>';
    if (isset($r['amount'])) echo '<div style="font-size:40px;font-weight:800;margin:6px 0">' . htmlspecialchars($r['amount']) . ' <span class="mut" style="font-size:20px">EVOTE</span></div>';
    echo '<div>' . htmlspecialchars($r['msg']) . '</div>';
    if (isset($r['serial'])) echo '<div class="tiny mut" style="margin-top:8px">Serial <span class="mono">' . htmlspecialchars($r['serial']) . '</span> · issued ' . gmdate('Y-m-d', (int)$r['issued'])
        . (isset($r['when']) && $r['state'] !== 'expired' ? ' · ' . ($r['state'] === 'redeemed' ? 'redeemed ' : 'voided ') . gmdate('Y-m-d H:i', (int)$r['when']) . ' UTC' : '') . '</div>';
    if ($r['valid'] && !empty($r['faucet']) && bill_setting('floader') === '1') {
        echo '<div style="margin-top:12px"><a class="btn pri" href="' . htmlspecialchars(strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?')) . '?load" style="text-decoration:none;display:inline-block">Load this bill (+' . htmlspecialchars($r['faucet']) . ' faucet) →</a></div>'
           . '<div class="tiny mut" style="margin-top:4px">Open Load a bill on your computer, then hold the bill next to the code on the screen and scan both with your phone camera.</div>';
    } elseif ($r['valid'] && !$r['by_serial']) {    // came from the QR: offer to take the value right here
        echo '<div style="margin-top:12px"><button class="btn pri" id="redeemBtn" type="button">Redeem into my wallet on this site</button> <span id="redeemOut" class="tiny"></span></div>'
           . '<div class="tiny mut" style="margin-top:4px">Only redeem a bill that was given to you. The value goes into this browser\'s wallet; withdraw it to your EVOTE address from the wallet on the main page.</div>'
           . '<script>document.getElementById("redeemBtn").onclick=async()=>{const b=document.getElementById("redeemBtn");b.disabled=true;'
           . 'try{const r=await fetch("?b=redeem",{method:"POST",headers:{"Content-Type":"application/json"},credentials:"same-origin",body:JSON.stringify({bills:[' . json_encode((string)$_GET['bill']) . ']})});'
           . 'const j=await r.json();const x=(j.results||[])[0]||{};document.getElementById("redeemOut").innerHTML=j.ok&&x.ok?"<b class=good>"+x.msg+" Wallet balance: "+j.balance+"</b>":"<b class=bad>"+(x.msg||j.err||"failed")+"</b>";}'
           . 'catch(e){document.getElementById("redeemOut").textContent=e.message;b.disabled=false;}};</script>';
    }
    echo '</div><p class="tiny mut">Checked against this site\'s own record just now. A bill is worth its amount only until the first time it is redeemed - always check before you accept one.'
        . ' Bills are signed with the site key <span class="mono">' . htmlspecialchars(substr(bill_pk_hex(), 0, 16)) . '…</span>.</p>';
    echo '<p><a href="' . htmlspecialchars(strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?')) . '">Print your own bills →</a></p>';
    bill_page_foot(); exit;
}

/* --- the QR reader library (jsqr.js next to this file, Apache-2.0) for the camera button --- */
if (($_GET['js'] ?? '') === 'jsqr') {
    $f = __DIR__ . '/jsqr.js';
    if (!is_file($f)) { http_response_code(404); header('Content-Type: text/plain'); echo 'jsqr.js not installed'; exit; }
    header('Content-Type: application/javascript; charset=utf-8'); header('Cache-Control: public, max-age=86400'); readfile($f); exit;
}

/* --- voucher bills: ?vb=<serial> (front QR: check) and ?vr=1#rawtx=... (back QR: check + redeem) --- */
if (isset($_GET['vb']) || isset($_GET['vr'])) {
    $r = null;
    if (isset($_GET['vb'])) {
        try { bill_rate_limit(); $row = vbill_row((string)$_GET['vb']); $r = $row ? vbill_check_row($row) : ['valid' => false, 'state' => 'unknown', 'msg' => 'No voucher bill with this serial was printed here.']; }
        catch (Throwable $e) { $r = ['valid' => false, 'state' => 'error', 'msg' => $e->getMessage()]; }
    }
    bill_page_head('Voucher bill');
    echo '<style>' . BILL_SCAN_CSS . '</style><h1>EVOTE <b>Voucher bill</b></h1><div class="res" id="vres">';
    if ($r) {
        echo '<div class="big">' . ($r['valid'] ? '✓ Genuine, not redeemed yet' : '✗ ' . htmlspecialchars(['redeemed' => 'Already redeemed', 'spent' => 'Not worth its amount any more', 'expired' => 'Expired', 'forged' => 'Not genuine', 'unknown' => 'Unknown bill'][$r['state']] ?? 'Not valid')) . '</div>';
        if (isset($r['amount'])) echo '<div style="font-size:40px;font-weight:800;margin:6px 0">' . htmlspecialchars($r['amount']) . ' <span class="mut" style="font-size:20px">' . htmlspecialchars($r['sym'] ?? 'EVOTE') . '</span></div>';
        echo '<div>' . htmlspecialchars($r['msg']) . '</div>';
        if (isset($r['serial'])) echo '<div class="tiny mut" style="margin-top:8px">Serial <span class="mono">' . htmlspecialchars($r['serial']) . '</span>' . (isset($r['expires']) ? ' · valid until ' . gmdate('Y-m-d H:i', (int)$r['expires']) . ' UTC' : '') . '</div>';
        echo '<div class="tiny mut" style="margin-top:8px">This is the front (check only). To redeem, scan the big QR on the BACK.</div>';
    } else echo '<div class="big" id="vbig">Reading the voucher…</div>';
    echo '</div><div id="vact" style="margin-top:10px"></div>';
    echo '<p class="tiny mut">A voucher bill is a signed transfer of the printer\'s own coins to this site, checked against the public ledger. It is worth its amount until it is redeemed, the printer spends those coins, or it expires.</p>';
    echo '<p><a href="' . htmlspecialchars(strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?')) . '">Bills site →</a></p>';
    echo '<script>' . BILL_SCAN_JS . '</script>';
    if (!$r) echo <<<'JS'
<script>
(async () => {
  const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const api = async (a, b) => { const r = await fetch('?b=' + a, {method:'POST', headers:{'Content-Type':'application/json'}, credentials:'same-origin', body:JSON.stringify(b)}); const j = await r.json(); if (!j.ok) throw new Error(j.err || 'error'); return j; };
  const v = location.hash; const box = document.getElementById('vres'), act = document.getElementById('vact');
  if (!/#(rawtx|voucher)=/.test(v)) { document.getElementById('vbig').textContent = 'Scan the back of a voucher bill to open it here.'; return; }
  try {
    const r = await api('vcheck', {voucher: v});
    box.className = 'res ' + (r.valid ? 'ok' : 'no');
    box.innerHTML = '<div class="big">' + (r.valid ? '✓ Genuine, not redeemed yet' : '✗ ' + esc(r.state)) + '</div>' + (r.amount ? '<div style="font-size:40px;font-weight:800;margin:6px 0">' + esc(r.amount) + ' <span class="mut" style="font-size:20px">' + esc(r.sym || 'EVOTE') + '</span></div>' : '')
      + '<div>' + esc(r.msg) + '</div>' + (r.serial ? '<div class="tiny mut" style="margin-top:8px">Serial <span class="mono">' + esc(r.serial) + '</span></div>' : '');
    if (r.valid) {
      const tok = r.asset ? true : false;
      act.innerHTML = (tok ? '<input id="vTo" class="mono" style="width:100%;margin-bottom:6px" placeholder="your EVOTE address - the ' + esc(r.sym) + ' go there (this site keeps no tokens)">' : '')
        + '<button class="btn pri" id="vRed" type="button">' + (tok ? 'Redeem to my address' : 'Redeem into my wallet on this site') + '</button> <span id="vOut" class="tiny"></span><div class="tiny mut" style="margin-top:4px">Only redeem a bill that was given to you.' + (tok ? '' : ' Withdraw the value to your EVOTE address from the wallet on the bills site.') + '</div>';
      if (tok) { try { document.getElementById('vTo').value = localStorage.getItem('bills_to') || ''; } catch (e) {} }
      document.getElementById('vRed').onclick = async () => { const b = document.getElementById('vRed'); b.disabled = true;
        const to = tok ? document.getElementById('vTo').value.trim() : ''; if (tok) { try { localStorage.setItem('bills_to', to); } catch (e) {} }
        try { const x = await api('vredeem', {voucher: v, to}); document.getElementById('vOut').innerHTML = '<b class="good">' + (tok ? esc(x.tokens) : '+' + esc(x.credited) + ' EVOTE in your wallet here (balance ' + esc(x.balance) + ').') + '</b>'; }
        catch (e) { document.getElementById('vOut').innerHTML = '<b class="bad">' + esc(e.message) + '</b>'; b.disabled = false; } };
    }
  } catch (e) { box.className = 'res no'; box.innerHTML = '<div class="big">' + esc(e.message) + '</div>'; }
})();
</script>
JS;
    bill_page_foot(); exit;
}

/* --- public check page for cold wallet bills: ?wb=<serial> (the QR on their front) --- */
if (isset($_GET['wb'])) {
    try { bill_rate_limit(); $r = bill_wcheck((string)$_GET['wb']); }
    catch (Throwable $e) { $r = ['valid' => false, 'state' => 'error', 'msg' => $e->getMessage()]; }
    bill_page_head('Check a cold wallet bill');
    echo '<h1>EVOTE <b>Cold wallet bill</b></h1><div class="res ' . ($r['valid'] ? 'ok' : 'no') . '"><div class="big">' . ($r['valid'] ? '✓ Coins are on this bill' : ($r['state'] === 'offline' ? '… Ledger not reachable' : '✗ Not spendable')) . '</div>';
    $wsym = htmlspecialchars((string)($r['sym'] ?? 'EVOTE')); $wtok = !empty($r['asset']);
    if (isset($r['holds'])) echo '<div style="font-size:40px;font-weight:800;margin:6px 0">' . htmlspecialchars($r['holds']) . ' <span class="mut" style="font-size:20px">' . $wsym . '</span></div>';
    echo '<div>' . htmlspecialchars($r['msg']) . '</div>';
    if (isset($r['note'])) echo '<div style="margin-top:8px"><b>' . htmlspecialchars($r['note']) . '</b></div>';
    if (isset($r['serial'])) echo '<div class="tiny mut" style="margin-top:8px">Serial <span class="mono">' . htmlspecialchars($r['serial']) . '</span> · printed for ' . htmlspecialchars($r['amount']) . ' ' . $wsym . ' on ' . gmdate('Y-m-d', (int)$r['issued'])
        . '<br>Address <span class="mono">' . htmlspecialchars(substr($r['addr'], 0, 40)) . '…</span></div>';
    echo '</div><p class="tiny mut">A cold wallet bill holds real ' . $wsym . ' at its own address - this page reads the public ledger. The key is on the back, locked with a code under the cover: whoever has both can move the coins. If the cover was opened, ask the giver to sweep it in front of you.</p>';
    if (!empty($r['valid']) && (($r['codemode'] ?? '') !== 'mature' || isset($r['code']))) {
        echo '<style>' . BILL_SCAN_CSS . '</style><div class="card" style="margin-top:12px"><h2>Take the coins into my wallet here</h2>'
           . '<div class="tiny mut">Scan the big QR on the BACK of the bill' . (isset($r['code']) ? '; the code from this page is filled in for you' : ($r['codemode'] === 'open' ? ' (its code is in the QR)' : ' and type the code from under the cover')) . '.</div>'
           . '<div style="margin-top:8px"><button class="btn" id="wbScan" type="button">📷 Scan the back</button></div>'
           . '<textarea id="wbW" rows="2" style="width:100%;margin-top:8px" class="mono" placeholder=\'{"format":"evote-wallet",...}\'></textarea>'
           . ($wtok ? '<input id="wbTo" class="mono" style="width:100%;margin-top:6px" placeholder="your EVOTE address - the ' . $wsym . ' go there (this site keeps no tokens)">' : '')
           . '<div class="row" style="margin-top:6px"><div><input id="wbC" class="mono" maxlength="14" placeholder="code" value="' . htmlspecialchars((string)($r['code'] ?? '')) . '"></div>'
           . '<div style="flex:0 0 auto"><button class="btn pri" id="wbGo" type="button">Sweep into my wallet</button></div></div><div id="wbOut" class="tiny" style="margin-top:6px"></div></div>'
           . '<script>' . BILL_SCAN_JS . '</script><script>'
           . 'const $w=id=>document.getElementById(id);if($w("wbTo"))try{$w("wbTo").value=localStorage.getItem("bills_to")||""}catch(e){}$w("wbScan").onclick=()=>billScan(t=>{$w("wbW").value=t;try{const j=JSON.parse(t);if(j.code&&!$w("wbC").value)$w("wbC").value=j.code;}catch(e){}});'
           . '$w("wbGo").onclick=async()=>{$w("wbGo").disabled=true;try{const r=await fetch("?b=wsweep",{method:"POST",headers:{"Content-Type":"application/json"},credentials:"same-origin",body:JSON.stringify({wallet:$w("wbW").value,code:$w("wbC").value,to:$w("wbTo")?$w("wbTo").value.trim():""})});'
           . 'const j=await r.json();if(!j.ok)throw new Error(j.err||"error");if($w("wbTo"))try{localStorage.setItem("bills_to",$w("wbTo").value.trim())}catch(e){}'
           . '$w("wbOut").innerHTML="<b class=good>"+(j.tokens?j.tokens+(parseFloat(j.credited)?" and +"+j.credited+" EVOTE in your wallet on the bills site":""):"+"+j.credited+" EVOTE in your wallet on the bills site (balance "+j.balance+")")+".</b>";}'
           . 'catch(e){$w("wbOut").innerHTML="<b class=bad>"+e.message+"</b>";$w("wbGo").disabled=false;}};</script>';
    }
    echo '<p><a href="' . htmlspecialchars(strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?')) . '">Bills site →</a></p>';
    bill_page_foot(); exit;
}

/* --- Load a bill: ?load (the screen with the code) and ?load=scan (the camera, e.g. a phone) --- */
if (isset($_GET['load'])) {
    $scanMode = ($_GET['load'] ?? '') === 'scan';
    bill_page_head(EG_TITLE . ' · load a bill');
    $js = BILL_SCAN_JS . "\n" . BILL_LOAD_JS; $home = htmlspecialchars(strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?'));
    $mode = $scanMode ? 'scan' : 'screen';
    echo <<<HTML
<div class="top"><h1>EVOTE <b>Load a bill</b></h1><a href="{$home}">← Bills</a></div>
<div id="scr" class="hidden">
 <p class="sub">Loads a printed bill - and its faucet reward - into the wallet of this browser. The camera has to see the code below and the paper bill side by side.</p>
 <div class="grid">
  <div class="card" style="text-align:center"><h2>Your code</h2>
   <div id="otp" style="width:min(70vw,300px);margin:0 auto;background:#fff;padding:6px;border-radius:8px"><div class="mut tiny" style="padding:100px 0">press Start</div></div>
   <div class="tiny mut" id="otpT" style="margin-top:6px"></div>
   <button class="btn pri" id="start" type="button" style="margin-top:8px">Start</button></div>
  <div class="card"><h2>How</h2>
   <ol class="tiny" style="padding-left:18px;margin:0">
    <li>Press Start. The code on the left changes every few seconds; it only works while this page is open.</li>
    <li>Hold the FRONT of the printed bill flat, right next to the code (both corners of the bill with the small codes in view).</li>
    <li>Scan both together: with a phone (open <span class="mono" id="scanUrl">…</span>) or with a webcam that can see this screen (button below).</li>
    <li>The result shows up here; the value goes into this browser's wallet.</li></ol>
   <div style="margin-top:10px"><button class="btn" id="here" type="button">📷 Use a camera on this computer</button></div>
   <div id="camBox" class="hidden" style="margin-top:8px"><video id="v" playsinline muted style="width:100%;border-radius:8px;background:#000"></video><div class="tiny" id="camMsg"></div></div></div>
 </div>
 <div class="card"><h2>Loads <span class="tiny mut">· wallet balance <b id="bal">…</b></span></h2><div id="loads" class="tiny mut">Nothing loaded yet.</div></div>
</div>
<div id="scn" class="hidden">
 <p class="sub">Point the camera at the code on the other screen with the bill held flat right next to it.</p>
 <div class="card"><video id="v2" playsinline muted style="width:100%;border-radius:8px;background:#000;max-height:70vh"></video>
  <div id="seen" class="tiny" style="margin-top:8px">Starting the camera…</div><div id="res"></div>
  <div style="margin-top:8px"><button class="btn hidden" id="again" type="button">Scan another bill</button></div></div>
</div>
<script>
{$js}
const MODE = '{$mode}';
const $ = id => document.getElementById(id);
const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
async function api(a, body) { const r = await fetch('?b=' + a, {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(body||{}), credentials:'same-origin'});
  const j = await r.json().catch(() => ({ok:false, err:'bad server reply'})); if (!j.ok) throw new Error(j.err || 'failed'); return j; }
/* the camera loop: every QR in a frame; when the screen code + a bill are in it, send that frame */
async function camLoop(video, say, onFrame) {
  let stream;
  if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) { say('This browser has no camera access here' + (location.protocol !== 'https:' ? ' (the camera needs an https page)' : '') + '.'); return null; }
  try { stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment', width: { ideal: 1920 }, height: { ideal: 1080 } } }); }
  catch (e) { say('No camera: ' + (e.message || e)); return null; }
  video.srcObject = stream; await video.play().catch(() => {});
  const f = document.createElement('canvas'); let stop = false, busy = false, firstBoth = 0;
  const tick = async () => {
    if (stop) return;
    if (video.videoWidth && !busy) {
      busy = true;
      try {
        f.width = video.videoWidth; f.height = video.videoHeight; f.getContext('2d').drawImage(video, 0, 0);
        const codes = await blReadAll(f);
        const otp = codes.some(c => /^EVL1\./.test(c.t)), bill = codes.some(c => /EVB1\./.test(c.t)), sec = codes.filter(c => /^EVS1\./.test(c.t)).length;
        say((otp ? '✓' : '·') + ' screen code   ' + (bill ? '✓' : '·') + ' bill   ' + sec + '/2 security codes');
        if (otp && bill) {
          if (!firstBoth) firstBoth = Date.now();
          if (sec >= 2 || Date.now() - firstBoth > 4000) {       // old bills have no security codes: send after a few seconds anyway
            const k = Math.min(1, 1280 / f.width), sn = document.createElement('canvas'); sn.width = Math.round(f.width * k); sn.height = Math.round(f.height * k);
            sn.getContext('2d').drawImage(f, 0, 0, sn.width, sn.height);
            stop = await onFrame(codes, sn.toDataURL('image/jpeg', 0.75));
            firstBoth = 0;
          }
        } else firstBoth = 0;
      } catch (e) { say(e.message || String(e)); }
      busy = false;
    }
    if (!stop) setTimeout(tick, 250); else stream.getTracks().forEach(t => t.stop());
  };
  tick();
  return { stop: () => { stop = true; stream.getTracks().forEach(t => t.stop()); } };
}
async function sendLoad(codes, snap, show) {
  try { const r = await api('load', {codes, snap}); show('<div class="res ' + (r.status === 'loaded' ? 'ok' : 'no') + '"><div class="big">' + (r.status === 'loaded' ? '✓ Loaded' : '⏳ Held for review') + '</div>' + esc(r.msg) + '</div>'); }
  catch (e) { show('<div class="res no"><div class="big">✗ Not loaded</div>' + esc(e.message) + '</div>'); }
  return true;
}
let PAGE = null, timer = null, cam = null;      // the Load page's id, its poll timer, the camera on this computer
if (MODE === 'scan') {
  $('scn').classList.remove('hidden');
  const go = () => { $('res').innerHTML = ''; $('again').classList.add('hidden');
    camLoop($('v2'), m => $('seen').textContent = m, (codes, snap) => sendLoad(codes, snap, h => { $('res').innerHTML = h; $('again').classList.remove('hidden'); })); };
  $('again').onclick = go; go();
} else {
  $('scr').classList.remove('hidden');
  const draw = l => '<div style="padding:4px 0;border-bottom:1px solid var(--line)"><span class="pill">' + esc(l.status) + '</span> <span class="mono">' + esc(l.serial) + '</span> · ' + esc(l.msg) + '</div>';
  async function poll() {
    try { const r = await api('lotp', {page: PAGE}); $('otp').innerHTML = r.svg; $('otpT').textContent = 'changes in ' + r.next + ' s'; $('bal').textContent = r.balance;
      if (r.loads.length) $('loads').innerHTML = r.loads.map(draw).join(''); timer = setTimeout(poll, 1000); }
    catch (e) { $('otp').innerHTML = '<div class="bad tiny" style="padding:90px 10px">' + esc(e.message) + '</div>'; $('start').classList.remove('hidden'); PAGE = null; }
  }
  $('start').onclick = async () => { try { const r = await api('lpage'); PAGE = r.page; $('scanUrl').textContent = r.scan_url; $('start').classList.add('hidden'); clearTimeout(timer); poll(); }
    catch (e) { $('otp').innerHTML = '<div class="bad tiny">' + esc(e.message) + '</div>'; } };
  $('scanUrl').textContent = location.href.split('?')[0] + '?load=scan';
  $('here').onclick = async () => { if (!PAGE) await $('start').onclick(); $('camBox').classList.remove('hidden'); if (cam) cam.stop();
    cam = await camLoop($('v'), m => $('camMsg').textContent = m, async (codes, snap) => { await sendLoad(codes, snap, h => { $('camMsg').innerHTML = h; }); setTimeout(() => { if (cam) $('here').click(); }, 4000); return true; }); };
}
</script>
HTML;
    bill_page_foot(); exit;
}

/* --- bill admin page: ?billadmin --- */
if (isset($_GET['billadmin'])) {
    bill_page_head(EG_TITLE . ' · bill admin');
    $layouts = json_encode(array_map(fn($l) => $l['label'], BILL_LAYOUTS));
    echo <<<'HTML'
<div class="top"><h1>EVOTE <b>Bills</b> · admin</h1><a href="?admin">Wallet &amp; bankroll admin →</a></div>
<p class="sub">Uses the same admin password as the wallet admin page.</p>
<div class="card" id="login"><div class="row"><div><label>Admin password</label><input id="pw" type="password"></div><div style="flex:0 0 auto"><button class="btn pri" id="go">Open</button></div></div><div id="lerr" class="bad tiny"></div></div>
<div id="panel" class="hidden">
 <div class="grid">
  <div class="card"><h2>Bills</h2><div id="tot" class="tiny"></div></div>
  <div class="card"><h2>Bankroll</h2><div id="bank" class="tiny"></div></div>
 </div>
 <div class="card"><h2>Settings</h2>
  <div class="row"><div><label>Bill values (weight, comma separated)</label><input id="sDen"></div><div style="flex:0 0 160px"><label>Bills per print job</label><input id="sMax"></div><div style="flex:0 0 160px"><label>Printing fee per bill</label><input id="sFee"></div></div>
  <label>Public link printed in the QR codes (empty = automatic)</label><input id="sUrl"><div class="tiny mut" id="sAuto"></div>
  <div class="row"><div style="flex:0 0 200px"><label>Longest "valid for" (days)</label><input id="sDays"></div><div style="flex:0 0 200px"><label>Faucet reward per bill</label><input id="sFau" placeholder="e.g. 0.1"></div><div style="flex:0 0 200px"><label>Faucet budget per day</label><input id="sFb" placeholder="e.g. 5"></div><div style="flex:0 0 200px"><label>Faucet bills / printer / day</label><input id="sFc"></div></div>
  <div class="tiny mut">Faucet: when both the reward and the daily budget are above 0, each printed bill can carry the reward, paid by the site to whoever redeems it - never to the person who printed it (they only get the bill's own value back). Unspent faucet rewards count as owed, so the bankroll has to cover them.</div>
  <label style="display:flex;gap:8px;align-items:center;text-transform:none;letter-spacing:0;font-size:14px;color:var(--ink)"><input type="checkbox" id="sFl" style="width:auto"> Faucet rewards only through the bill loader (camera + the code on the person's screen). Off = paid on any redeem, as before.</label>
  <label style="display:flex;gap:8px;align-items:center;text-transform:none;letter-spacing:0;font-size:14px;color:var(--ink)"><input type="checkbox" id="sFs" style="width:auto"> The printer may load the faucet reward of their own bills (off = only someone else gets it; the printer gets the bill's value back)</label>
  <div class="row"><div style="flex:0 0 260px"><label>Loads held for review (% at random)</label><input id="sRv" placeholder="0"></div><div class="tiny mut" style="align-self:flex-end">Loads that look like both codes were on one screen are always held. Held bills can't be redeemed until you approve or reject them below.</div></div>
  <label style="display:flex;gap:8px;align-items:center;text-transform:none;letter-spacing:0;font-size:14px;color:var(--ink)"><input type="checkbox" id="sPause" style="width:auto"> Pause printing</label>
  <button class="btn" id="sSave">Save settings</button> <span id="sNote" class="tiny"></span></div>
 <div class="card"><h2>Bill designs</h2><div class="tiny mut">Upload your own front / back image for one bill value or for all of them (wide images, roughly 2.35 : 1, e.g. 1400 x 596 px). The QR box is placed on the right of the front. Without an upload the built-in EVOTE design is used.</div>
  <div class="row"><div style="flex:0 0 160px"><label>For bill value</label><input id="tKey" value="all"></div><div style="flex:0 0 140px"><label>Side</label><select id="tSide"><option value="front">front</option><option value="back">back</option></select></div><div><label>Image</label><input type="file" id="tFile" accept="image/*"></div></div>
  <div style="margin-top:8px"><button class="btn" id="tUp">Upload</button> <button class="btn" id="tDel">Remove (back to built-in)</button> <span id="tNote" class="tiny"></span></div>
  <div class="tiny mut" id="tList" style="margin-top:6px"></div></div>
 <div class="card"><h2>Find / void a bill</h2>
  <div class="row"><div><label>Serial or scanned code</label><input id="fIn" class="mono"></div><div style="flex:0 0 auto"><button class="btn" id="fGo">Find</button></div></div>
  <div id="fOut" class="tiny" style="margin-top:8px"></div>
  <div class="row"><div><label>Reason (shown on the check page)</label><input id="vWhy" placeholder="e.g. reported lost"></div><div style="flex:0 0 auto"><label style="display:flex;gap:6px;align-items:center;text-transform:none;letter-spacing:0;font-size:14px;color:var(--ink)"><input type="checkbox" id="vRef" style="width:auto" checked> refund the printer</label></div><div style="flex:0 0 auto"><button class="btn" id="vGo">Void</button></div></div></div>
 <div class="card"><h2>Bill loader <span class="pill" id="lRev"></span></h2><div class="tiny mut">Bills loaded with the camera. Held ones wait for you: look at the snapshot, then approve (pays the wallet), reject (the bill is unspent again) or void the bill.</div>
  <table><thead><tr><th>#</th><th>When</th><th>Serial</th><th>Value + faucet</th><th>Wallet</th><th>Status</th><th>Flags</th><th></th></tr></thead><tbody id="lds"></tbody></table>
  <div id="lImg" style="margin-top:8px"></div></div>
 <div class="card"><h2>Print jobs</h2><table><thead><tr><th>#</th><th>Wallet</th><th>Value</th><th>Bills</th><th>Unspent / redeemed / void / expired</th><th>Valid until</th><th>When</th><th></th></tr></thead><tbody id="jobs"></tbody></table></div>
 <div class="grid">
  <div class="card"><h2>Printers (watch for faucet farming)</h2><div class="tiny mut">Bills redeemed by the printer themselves earn no faucet; many self-redeemed or never-spent faucet bills from one wallet is worth a look.</div>
   <table><thead><tr><th>Wallet</th><th>Printed</th><th>With faucet</th><th>Redeemed by others</th><th>By the printer</th><th>Unspent</th></tr></thead><tbody id="prn"></tbody></table></div>
  <div class="card"><h2>Suspicious scans</h2><div class="tiny mut">Fake, spent, voided, expired or unknown bills that someone tried to check or redeem (latest 40). Same short ID = same address.</div>
   <table><thead><tr><th>When</th><th>Serial</th><th>Result</th><th>From</th></tr></thead><tbody id="scn"></tbody></table></div>
 </div>
</div>
<script>
const $ = id => document.getElementById(id); let PW = '';
const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
async function adm(op, body) {
  const r = await fetch('?b=admin', {method:'POST', headers:{'Content-Type':'application/json','X-Admin-Pass':PW}, body:JSON.stringify(Object.assign({op}, body||{}))});
  const j = await r.json().catch(() => ({ok:false, err:'bad server reply'})); if (!j.ok) throw new Error(j.err || 'failed'); return j;
}
const when = t => new Date(t*1000).toISOString().slice(0,16).replace('T',' ');
async function load() {
  const s = await adm('state'); $('login').classList.add('hidden'); $('panel').classList.remove('hidden');
  const t = s.totals;
  $('tot').innerHTML = `Printed: <b>${t.printed}</b> bills (${esc(t.printed_value)} weight)<br>Outstanding (unspent): <b>${t.outstanding}</b> bills = <b>${esc(t.outstanding_value)}</b> weight locked<br>Redeemed: ${t.redeemed} · voided: ${t.void} · expired: ${t.expired}<br>Printing fees earned: ${esc(t.fees)} weight<br>Faucet ${s.faucet.on ? '<b class="good">on</b>' : 'off'}: carried by unspent bills ${esc(s.faucet.owed)} · paid out ${esc(s.faucet.paid)} · kept (self-redeemed) ${esc(s.faucet.kept)} · given out today ${esc(s.faucet.today)}<br><span class="mut">Bill key: <span class="mono">${esc(s.pk.slice(0,32))}…</span></span>`;
  $('bank').innerHTML = s.bank.err ? '<span class="bad">'+esc(s.bank.err)+'</span>' : `Site wallet holds <b>${esc(s.bank.holdings)}</b> · owed to people (balances + unspent bills) <b>${esc(s.bank.owed)}</b> · free <b class="${s.bank.short?'bad':'good'}">${esc(s.bank.free)}</b>`;
  $('sDen').value = s.settings.denoms; $('sMax').value = s.settings.max; $('sFee').value = s.settings.fee; $('sUrl').value = s.settings.url; $('sPause').checked = s.settings.paused;
  $('sDays').value = s.settings.maxdays; $('sFau').value = s.settings.faucet; $('sFb').value = s.settings.fbudget; $('sFc').value = s.settings.fcap;
  $('sFl').checked = s.loader.floader; $('sFs').checked = s.loader.fself; $('sRv').value = s.loader.freview; $('lRev').textContent = s.loader.review ? s.loader.review + ' waiting' : ''; $('lRev').style.display = s.loader.review ? '' : 'none';
  $('lds').innerHTML = s.loads.map(x => `<tr><td>${x.id}</td><td>${when(x.ts)}</td><td class="mono">${esc(x.serial)}</td><td>${esc(x.amount)} + ${esc(x.bonus)}</td><td class="mono">${esc(x.player)}</td><td><span class="pill">${esc(x.status)}</span></td><td>${esc(x.flags)}</td>`
    + `<td><button class="btn" data-snap="${x.id}" style="padding:2px 8px">Snapshot</button>` + (x.status === 'review' ? ` <button class="btn pri" data-lr="approve" data-id="${x.id}" style="padding:2px 8px">Approve</button> <button class="btn" data-lr="reject" data-id="${x.id}" style="padding:2px 8px">Reject</button> <button class="btn" data-lr="void" data-id="${x.id}" style="padding:2px 8px">Void bill</button>` : '') + '</td></tr>').join('') || '<tr><td colspan="8" class="mut">No loads yet.</td></tr>';
  document.querySelectorAll('[data-snap]').forEach(b => b.onclick = async () => { try { const r = await adm('lsnap', {id:+b.dataset.snap}); $('lImg').innerHTML = '<div class="tiny mut">Load #' + b.dataset.snap + '</div><img src="' + r.img + '" style="max-width:100%;border-radius:8px">'; } catch (e) { $('lImg').innerHTML = '<span class="bad">' + esc(e.message) + '</span>'; } });
  document.querySelectorAll('[data-lr]').forEach(b => b.onclick = async () => { if (b.dataset.lr === 'void' && !confirm('Void this bill? It can never be redeemed after this.')) return;
    try { await adm('lreview', {id:+b.dataset.id, action:b.dataset.lr}); load(); } catch (e) { $('lImg').innerHTML = '<span class="bad">' + esc(e.message) + '</span>'; } });
  $('prn').innerHTML = s.printers.map(x => `<tr><td class="mono">${esc(x.player)}</td><td>${x.printed}</td><td>${x.faucet}</td><td>${x.by_others}</td><td>${x.by_self}</td><td>${x.unspent}</td></tr>`).join('') || '<tr><td colspan="6" class="mut">Nothing printed yet.</td></tr>';
  $('scn').innerHTML = s.scans.map(x => `<tr><td>${when(x.ts)}</td><td class="mono">${esc(x.serial)}</td><td class="bad">${esc(x.state)}</td><td class="mono">${esc(x.ip)}</td></tr>`).join('') || '<tr><td colspan="4" class="mut">None.</td></tr>';
  $('sAuto').textContent = 'Automatic: ' + s.settings.auto_url;
  $('tList').textContent = s.templates.length ? 'Uploaded: ' + s.templates.join(', ') : 'No uploads - all bills use the built-in design.';
  $('jobs').innerHTML = s.batches.map(b => `<tr><td>${b.id}</td><td class="mono">${esc(b.player)}</td><td>${esc(b.denom)}</td><td>${b.count}</td><td>${b.kind === 'wallet' ? 'cold: ' + b.cold + ' with coins / ' + b.swept + ' swept' : b.active + ' / ' + b.redeemed + ' / ' + b.void + ' / ' + b.expired}</td><td>${b.expires ? when(b.expires).slice(0,10) : '-'}</td><td>${when(b.created)}</td><td>${b.kind === 'wallet' ? '<span class="mut">keys not kept</span>' : '<button class="btn" data-pdf="' + b.id + '" style="padding:4px 10px">PDF</button>'}</td></tr>`).join('') || '<tr><td colspan="8" class="mut">Nothing printed yet.</td></tr>';
  document.querySelectorAll('[data-pdf]').forEach(b => b.onclick = async () => { try { const r = await adm('pdf', {batch:+b.dataset.pdf});
    const bin = atob(r.pdf), u8 = new Uint8Array(bin.length); for (let i=0;i<bin.length;i++) u8[i]=bin.charCodeAt(i);
    const a = document.createElement('a'); a.href = URL.createObjectURL(new Blob([u8], {type:'application/pdf'})); a.download = 'evote-bills-' + b.dataset.pdf + '.pdf'; a.click(); } catch (e) { alert(e.message); } });
}
$('go').onclick = async () => { PW = $('pw').value; try { await load(); } catch (e) { $('lerr').textContent = e.message; } };
$('pw').onkeydown = e => { if (e.key === 'Enter') $('go').click(); };
$('sSave').onclick = async () => { try { await adm('settings', {denoms:$('sDen').value, max:+$('sMax').value, fee:$('sFee').value.trim()||'0', url:$('sUrl').value.trim(), paused:$('sPause').checked, maxdays:+$('sDays').value, faucet:$('sFau').value.trim()||'0', fbudget:$('sFb').value.trim()||'0', fcap:+$('sFc').value, floader:$('sFl').checked, fself:$('sFs').checked, freview:+($('sRv').value||0)}); $('sNote').innerHTML = '<span class="good">saved</span>'; load(); } catch (e) { $('sNote').innerHTML = '<span class="bad">'+esc(e.message)+'</span>'; } };
$('tUp').onclick = async () => { const f = $('tFile').files[0]; if (!f) return $('tNote').textContent = 'choose an image first';
  const data = await new Promise(r => { const fr = new FileReader(); fr.onload = () => r(fr.result); fr.readAsDataURL(f); });
  try { await adm('template', {key:$('tKey').value.trim(), side:$('tSide').value, image:data}); $('tNote').innerHTML = '<span class="good">uploaded</span>'; load(); } catch (e) { $('tNote').innerHTML = '<span class="bad">'+esc(e.message)+'</span>'; } };
$('tDel').onclick = async () => { try { await adm('template', {key:$('tKey').value.trim(), side:$('tSide').value, image:''}); $('tNote').innerHTML = '<span class="good">removed</span>'; load(); } catch (e) { $('tNote').innerHTML = '<span class="bad">'+esc(e.message)+'</span>'; } };
$('fGo').onclick = async () => { try { const b = (await adm('find', {bill:$('fIn').value})).bill;
  $('fOut').innerHTML = `Serial <span class="mono">${esc(b.serial)}</span> · <b>${esc(b.amount)}</b> weight · <span class="pill">${esc(b.status)}</span> · job #${b.batch} · printed by <span class="mono">${esc(b.printer)}</span> ${when(b.issued)}` + (b.void_reason ? ' · reason: ' + esc(b.void_reason) : ''); } catch (e) { $('fOut').innerHTML = '<span class="bad">'+esc(e.message)+'</span>'; } };
$('vGo').onclick = async () => { if (!confirm('Void this bill? It can never be redeemed after this.')) return;
  try { const r = await adm('void', {bill:$('fIn').value, reason:$('vWhy').value, refund:$('vRef').checked}); $('fOut').innerHTML = '<span class="good">Voided (' + esc(r.amount) + ' weight' + (r.refunded ? ', refunded to the printer' : ', kept by the site') + ')</span>'; load(); } catch (e) { $('fOut').innerHTML = '<span class="bad">'+esc(e.message)+'</span>'; } };
</script>
HTML;
    bill_page_foot(); exit;
}

/* --- main page: print bills --- */
$player = eg_player(true);
bill_page_head(EG_TITLE);
$scanCss = BILL_SCAN_CSS; $scanJs = BILL_SCAN_JS;
$layoutOpts = ''; foreach (BILL_LAYOUTS as $k => $l) $layoutOpts .= '<option value="' . $k . '">' . htmlspecialchars($l['label']) . '</option>';
echo <<<HTML
<div class="top"><div><h1>EVOTE <b>Bills</b></h1><p class="sub">Print paper EVOTE bills. Each one is signed by this site and can be checked with any phone camera.</p></div>
<button class="btn" id="walletBtn" type="button">◈ Wallet · <span id="bal">…</span> weight</button></div>
<div id="notReady" class="card hidden"><b>Printing is not open yet.</b> <span class="mut">The site admin still has to load the site wallet.</span></div>
<div class="card" style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap"><div><b>Load a bill</b> <span class="tiny mut">Got a printed bill with a faucet reward? Hold it next to a code on your screen and scan both to load it into your wallet.</span></div><a class="btn pri" href="?load" style="text-decoration:none">Load a bill →</a></div>
<div class="grid">
 <div class="card"><h2>Print bills</h2>
  <label>Kind</label><select id="kind"><option value="site">Site bill - checked against this site (any value, valid-until, faucet)</option><option value="wallet">Cold wallet bill - real coins on the bill, works without this site (whole EVOTE)</option></select>
  <div id="coinRow" style="display:none"><label>Coin</label><select id="coin"><option value="evote">EVOTE - paid from your balance here</option><option value="token">A token - from a voucher of your token coins</option></select>
   <div id="tokRow" style="display:none"><div class="tiny mut" style="margin-top:4px">In the EVOTE wallet: Tokens &gt; Send &gt; put this site's address (<span class="mono" id="tAddr" style="word-break:break-all">…</span>) &gt; the total for all the bills &gt; <b>Sign offline voucher</b>, then paste it here. Each bill gets its own coins; anything left over goes back to you. This site never keeps your tokens.</div>
    <textarea id="tvIn" rows="3" style="width:100%;margin-top:6px" class="mono" placeholder='{"format":"evote-voucher",...} of your token coins'></textarea>
    <label>Bill value (whole tokens)</label><input id="tden" type="number" min="1" value="10"></div></div>
  <div id="codeRow" style="display:none"><label>Code on the back</label><select id="cmode"><option value="hidden">Hidden code - cover it (sticker or fold)</option><option value="open">No code to hide - printed openly, works like cash</option><option value="mature">Matures on a date - the code shows on the check page from then</option></select>
   <div id="matRow" style="display:none"><label>Matures in (days)</label><input id="mdays" type="number" min="1" value="30"></div></div>
  <div class="row"><div id="denBox"><label>Bill value (weight)</label><select id="den"></select></div><div style="flex:0 0 120px"><label>How many</label><input id="cnt" type="number" min="1" value="4"></div></div>
  <label>Page layout</label><select id="lay">{$layoutOpts}</select>
  <label>Valid for</label><select id="days"><option value="0">no end date</option><option value="7">7 days</option><option value="30">30 days</option><option value="90">90 days</option><option value="365">1 year</option></select>
  <div class="tiny mut" id="fauNote"></div>
  <div class="tiny" id="coldNote" style="display:none;color:var(--warn,#e6b64f)">Cold wallet bills: banknote size only. Their keys are NOT kept on this site - the PDF downloads once, right after printing. Save it before you close the page.</div>
  <div class="tiny" id="cost" style="margin:10px 0"></div>
  <button class="btn pri" id="printBtn" type="button">Print</button>
  <div class="tiny mut" style="margin-top:10px">The value of each bill is taken from your wallet balance and locked when it is printed. Print the PDF double-sided (flip on the long edge) and cut along the grey lines. A bill can be redeemed once: keep it safe like cash.</div>
 </div>
 <div class="card"><h2>Check a bill</h2>
  <div class="tiny mut">Scan any bill here (site, cold wallet or voucher bill, front or back), or paste the link / type the serial printed on it.</div>
  <div style="margin-top:8px"><button class="btn" id="scanBtn" type="button">📷 Scan a bill</button></div>
  <div class="row" style="margin-top:8px"><div><input id="chk" placeholder="XXXX-XXXX-XXXX-XXXX or link"></div><div style="flex:0 0 auto"><button class="btn" id="chkBtn" type="button">Check</button></div></div>
  <div id="chkOut"></div>
 </div>
</div>
<div class="card"><h2>Sweep a cold wallet bill</h2>
  <div class="tiny mut">Scan the big code on the BACK of a cold wallet bill (your phone shows it as text - copy it here) and type the 10-character code from under the cover. Its coins move into your wallet here. Offline instead: the EVOTE Lite Wallet's QR codes tab reads it the same way.</div>
  <div style="margin-top:8px"><button class="btn" id="swScan" type="button">📷 Scan the back</button></div>
  <textarea id="swW" rows="3" style="width:100%;margin-top:8px" class="mono" placeholder='{"format":"evote-wallet",...}'></textarea>
  <input id="swTo" class="mono" style="width:100%;margin-top:6px" placeholder="your EVOTE address - only needed for bills that hold a token (this site keeps no tokens)">
  <div class="row" style="margin-top:6px"><div><input id="swC" class="mono" placeholder="code under the cover" maxlength="14"></div><div style="flex:0 0 auto"><button class="btn pri" id="swBtn" type="button">Sweep into my wallet</button></div></div>
  <div id="swOut" class="tiny" style="margin-top:8px"></div></div>
<div class="card" id="vCard"><h2>Voucher bills (from your own EVOTE wallet - EVOTE or a token)</h2>
  <div class="tiny mut">A voucher bill is a signed transfer of your OWN coins, printed as a QR - nothing is deposited here. In the EVOTE wallet make an offline voucher (up to <span id="vMax">3</span> coins at your classic address) out to this site's address, then paste it here and print. Whoever redeems the bill gets the value here; until then you could still spend those coins, so the bill shows a check page. Valid up to 30 days (ledger rule for signed transfers).</div>
  <div class="tiny" style="margin-top:6px">This site's address: <span class="mono" id="vAddr" style="word-break:break-all">…</span> <button class="btn" id="vCopy" type="button" style="padding:2px 8px">Copy</button></div>
  <div style="margin-top:8px"><button class="btn" id="vScan" type="button">📷 Scan a voucher</button></div>
  <textarea id="vIn" rows="3" style="width:100%;margin-top:8px" class="mono" placeholder='{"format":"evote-voucher",...}  or  index.php#rawtx=...  or  SIGNED_TRANSFER|1|...'></textarea>
  <input id="vTo" class="mono" style="width:100%;margin-top:6px" placeholder="your EVOTE address - only needed to redeem a TOKEN voucher bill (the tokens go there)">
  <div style="margin-top:8px"><button class="btn" id="vChk" type="button">Check</button> <button class="btn" id="vAdd" type="button">Add to sheet</button> <button class="btn pri" id="vPrint" type="button">Print as a voucher bill</button> <button class="btn" id="vRed" type="button">Redeem into my wallet</button></div>
  <div id="vSheet" style="margin-top:8px;display:none"><div class="tiny"><b>Sheet:</b> <span id="vSheetSum"></span></div><ul id="vList" class="tiny" style="margin:4px 0 0 18px;padding:0"></ul>
    <div class="row" style="margin-top:6px"><div><label class="tiny">Page layout</label><select id="vLay"><option value="large">4 per page - banknote size</option><option value="small">10 per page - small</option></select></div>
    <div style="flex:0 0 auto;align-self:flex-end"><button class="btn pri" id="vPrintSheet" type="button">Print the sheet</button> <button class="btn" id="vClear" type="button">Clear</button></div></div></div>
  <div id="vOut" class="tiny" style="margin-top:8px"></div></div>
<div class="card"><h2>Check or redeem many bills</h2>
  <div class="tiny mut">Paste or scan bill codes, one per line (up to 100). Check shows each bill's state and the total; Redeem puts the value of the genuine, unspent ones into your wallet here.</div>
  <textarea id="many" rows="4" style="width:100%;margin-top:8px" class="mono" placeholder="https://.../?bill=EVB1....&#10;EVB1...."></textarea>
  <div style="margin-top:8px"><button class="btn" id="manyChk" type="button">Check all</button> <button class="btn pri" id="manyRed" type="button">Redeem the genuine ones</button></div>
  <div id="manyOut" class="tiny" style="margin-top:8px"></div></div>
<div class="card"><h2>My print jobs</h2><table><thead><tr><th>#</th><th>Value</th><th>Bills</th><th>Unspent / redeemed / void / expired</th><th>Valid until</th><th>When</th><th></th></tr></thead><tbody id="jobs"></tbody></table>
<div class="tiny mut" style="margin-top:8px">This site's bill key (paste it into the EVOTE node > Wallet > Paper bills to check site bills offline): <span class="mono" id="billPk" style="word-break:break-all">…</span></div>
<div class="tiny mut" style="margin-top:8px">Download links work from this browser (your wallet key). Keep your recovery key from the wallet drawer to reach them elsewhere.</div></div>
<style>{$scanCss}</style>
<script>{$scanJs}</script>
<script>
const $ = id => document.getElementById(id); let INFO = null;
const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
async function api(a, body) { const r = await fetch('?b=' + a, {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(body||{}), credentials:'same-origin'});
  const j = await r.json().catch(() => ({ok:false, err:'bad server reply'})); if (!j.ok) throw new Error(j.err || 'request failed'); return j; }
const when = t => new Date(t*1000).toISOString().slice(0,16).replace('T',' ');
const tokCold = () => $('kind').value === 'wallet' && $('coin').value === 'token';
function costText() { if (!INFO) return; if (tokCold()) { const n = parseInt($('cnt').value,10)||0, f = parseFloat(INFO.fee)||0, d = parseInt($('tden').value,10)||0;
    $('cost').innerHTML = n + ' bill(s) of ' + d + ' tokens = <b>' + (n*d) + ' tokens</b> from your voucher' + (f ? ' + ' + esc(INFO.fee) + ' printing fee each from your balance (' + esc(INFO.balance) + ')' : ''); return; }
  const d = parseFloat($('den').value)||0, n = parseInt($('cnt').value,10)||0, f = parseFloat(INFO.fee)||0;
  const total = Math.round(n*(d+f)*1000)/1000; $('cost').innerHTML = n + ' × ' + esc($('den').value) + ' weight' + (f ? ' + ' + esc(INFO.fee) + ' printing fee each' : '') + ' = <b>' + total + ' weight</b> from your balance (' + esc(INFO.balance) + ')'; }
async function load() {
  INFO = await api('info'); $('bal').textContent = INFO.balance;
  $('vAddr').textContent = INFO.site_addr || '(site wallet not set up yet)'; $('tAddr').textContent = INFO.site_addr || '(site wallet not set up yet)';
  try { const t = localStorage.getItem('bills_to') || ''; if (!$('swTo').value) $('swTo').value = t; if (!$('vTo').value) $('vTo').value = t; } catch (e) {} $('vMax').textContent = INFO.vmax; $('billPk').textContent = INFO.bill_pk || '';
  const keep = $('den').value; $('den').innerHTML = INFO.denoms.map(d => '<option>' + esc(d) + '</option>').join(''); if (keep && INFO.denoms.includes(keep)) $('den').value = keep;
  $('cnt').max = INFO.max; $('notReady').classList.toggle('hidden', INFO.ready); $('printBtn').disabled = !INFO.ready || INFO.paused;
  if (INFO.paused) $('cost').innerHTML = '<span class="bad">Printing is paused by the admin.</span>'; else costText();
  [...$('days').options].forEach(o => o.hidden = +o.value > INFO.maxdays);
  $('fauNote').innerHTML = INFO.faucet ? 'Faucet: each bill you print can carry a <b>' + esc(INFO.faucet) + '</b> reward from the site (up to ' + INFO.fcap + ' bills a day), paid to whoever redeems it - not to you. Hand them out!' : '';
  $('jobs').innerHTML = INFO.batches.map(b => '<tr><td>' + b.id + '</td><td>' + esc(b.denom) + '</td><td>' + b.count + '</td><td>' + (b.kind === 'wallet' ? 'cold: ' + b.cold + ' with coins / ' + b.swept + ' swept' : b.active + ' / ' + b.redeemed + ' / ' + b.void + ' / ' + b.expired) + '</td><td>' + (b.expires ? when(b.expires).slice(0,10) : '-') + '</td><td>' + when(b.created) + '</td><td>' + (b.kind === 'wallet' ? '<span class="mut">keys not kept</span>' : '<a class="btn" style="padding:4px 10px;text-decoration:none" href="?b=pdf&batch=' + b.id + '">PDF</a>') + '</td></tr>').join('') || '<tr><td colspan="7" class="mut">Nothing printed yet.</td></tr>';
}
$('den').onchange = costText; $('cnt').oninput = costText;
$('kind').onchange = () => { const c = $('kind').value === 'wallet';
  [...$('den').options].forEach(o => o.hidden = c && parseFloat(o.value) % 1 !== 0);
  if (c && parseFloat($('den').value) % 1 !== 0) { const ok = [...$('den').options].find(o => parseFloat(o.value) % 1 === 0); if (ok) $('den').value = ok.value; }
  $('lay').disabled = c; $('days').disabled = c; $('fauNote').style.display = c ? 'none' : ''; $('coldNote').style.display = c ? '' : 'none'; $('codeRow').style.display = c ? '' : 'none';
  $('coinRow').style.display = c ? '' : 'none'; $('tokRow').style.display = tokCold() ? '' : 'none'; $('denBox').style.display = tokCold() ? 'none' : ''; costText(); };
$('coin').onchange = () => $('kind').onchange(); $('tden').oninput = costText;
const saveTo = v => { try { if (v) localStorage.setItem('bills_to', v); } catch (e) {} };
$('cmode').onchange = () => { $('matRow').style.display = $('cmode').value === 'mature' ? '' : 'none'; };
$('swBtn').onclick = async () => { try { const to = $('swTo').value.trim(); const r = await api('wsweep', {wallet:$('swW').value, code:$('swC').value, to}); $('bal').textContent = r.balance; saveTo(to);
  $('swOut').innerHTML = '<b class="good">' + (r.tokens ? esc(r.tokens) + (parseFloat(r.credited) ? ' and +' + esc(r.credited) + ' weight moved into your wallet here' : '') : '+' + esc(r.credited) + ' weight moved into your wallet here') + '.</b>'; $('swW').value = ''; $('swC').value = ''; load(); }
  catch (e) { $('swOut').innerHTML = '<span class="bad">' + esc(e.message) + '</span>'; } };
$('printBtn').onclick = async () => { $('printBtn').disabled = true;
  if ($('kind').value === 'wallet') { try { const r = await api('print', Object.assign({kind:'wallet', denom:$('den').value, count:parseInt($('cnt').value,10), codemode:$('cmode').value, mature_days:parseInt($('mdays').value,10)},
        tokCold() ? {coin:'token', voucher:$('tvIn').value, tdenom:parseInt($('tden').value,10)} : {}));
      const bin = atob(r.pdf), u8 = new Uint8Array(bin.length); for (let i = 0; i < bin.length; i++) u8[i] = bin.charCodeAt(i);
      const a = document.createElement('a'); a.href = URL.createObjectURL(new Blob([u8], {type:'application/pdf'})); a.download = 'evote-cold-bills-' + r.batch + '.pdf'; a.click();
      if (r.sym) $('tvIn').value = '';
      EG.toast(r.count + ' cold wallet bill(s) funded' + (r.sym ? ' with ' + r.value + ' ' + r.sym + (r.left ? ' (' + r.left + ' ' + r.sym + ' left over went back to you)' : '') + (parseFloat(r.cost) ? ', fee ' + r.cost + ' weight' : '') : ' for ' + r.cost + ' weight') + (r.failed ? ' (' + r.failed + ' could not be funded and were refunded: ' + r.err + ')' : '') + '. SAVE THE PDF - it is the only copy of the keys.', 'ok'); await load(); }
    catch (e) { EG.toast(e.message, 'bad'); } $('printBtn').disabled = false; return; }
  try { const r = await api('print', {denom:$('den').value, count:parseInt($('cnt').value,10), layout:$('lay').value, valid_days:parseInt($('days').value,10)});
    EG.toast(r.count + ' bill(s) printed for ' + r.cost + ' weight' + (r.faucet_bills ? ' (' + r.faucet_bills + ' with a faucet reward)' : '') + ' - downloading the PDF.', 'ok'); await load(); location.href = r.pdf; }
  catch (e) { EG.toast(e.message, 'bad'); } $('printBtn').disabled = false; };
$('chkBtn').onclick = async () => { try { const r = await api('check', {bill:$('chk').value});
  $('chkOut').innerHTML = '<div class="res ' + (r.valid ? 'ok' : 'no') + '"><div class="big">' + (r.valid ? '✓ ' + esc(r.amount) + ' ' + esc(r.sym || 'EVOTE') + ' - genuine' : '✗ ' + (r.amount ? esc(r.amount) + ' ' + esc(r.sym || 'EVOTE') + ' - ' : '') + 'not spendable') + '</div><div>' + esc(r.msg) + '</div>' + (r.serial ? '<div class="tiny mut">Serial <span class="mono">' + esc(r.serial) + '</span> · issued ' + when(r.issued) + '</div>' : '') + '</div>'; }
  catch (e) { $('chkOut').innerHTML = '<div class="res no">' + esc(e.message) + '</div>'; } };
const lines = () => $('many').value.split(/\s+/).map(x => x.trim()).filter(Boolean);
const stateTxt = {active:'genuine, unspent', redeemed:'already redeemed', void:'voided', expired:'expired', forged:'NOT GENUINE', unknown:'not from this site', unreadable:'unreadable', duplicate:'listed twice'};
$('manyChk').onclick = async () => { try { const r = await api('check', {bills:lines()}); const s = r.summary;
  $('manyOut').innerHTML = '<b>' + s.genuine + ' genuine unspent = ' + esc(s.value) + ' weight</b> · ' + s.spent + ' spent/expired · ' + s.bad + ' not genuine<br>' +
    r.results.map(x => '<span class="mono">' + esc(x.serial || '?') + '</span> ' + (x.amount ? esc(x.amount) + ' · ' : '') + '<span class="' + (x.valid ? 'good' : 'bad') + '">' + esc(stateTxt[x.state] || x.state) + '</span>').join('<br>'); }
  catch (e) { $('manyOut').innerHTML = '<span class="bad">' + esc(e.message) + '</span>'; } };
$('manyRed').onclick = async () => { if (!confirm('Redeem these bills into this wallet? Only redeem bills that were given to you.')) return;
  try { const r = await api('redeem', {bills:lines()}); $('bal').textContent = r.balance;
    $('manyOut').innerHTML = '<b class="good">' + r.redeemed + ' redeemed: +' + esc(r.total) + ' weight</b>' + (parseFloat(r.faucet) ? ' (incl. ' + esc(r.faucet) + ' faucet)' : '') + '<br>' +
      r.results.map(x => '<span class="mono">' + esc(x.serial || '?') + '</span> <span class="' + (x.ok ? 'good' : 'bad') + '">' + esc(x.msg) + '</span>').join('<br>'); load(); }
  catch (e) { $('manyOut').innerHTML = '<span class="bad">' + esc(e.message) + '</span>'; } };
$('walletBtn').onclick = () => window.EGPanel && EGPanel.open();
const showRes = (r, title) => '<div class="res ' + (r.valid ? 'ok' : 'no') + '"><div class="big">' + (r.valid ? '✓ ' : '✗ ') + esc(title) + (r.amount ? ' - ' + esc(r.holds || r.amount) + ' ' + esc(r.sym || 'EVOTE') : '') + '</div><div>' + esc(r.msg) + '</div>' + (r.note ? '<div><b>' + esc(r.note) + '</b></div>' : '') + (r.serial ? '<div class="tiny mut">Serial <span class="mono">' + esc(r.serial) + '</span></div>' : '') + '</div>';
async function handleScan(t) {            // any bill, front or back -> the right check / form
  try {
    if (/"format"\s*:\s*"evote-wallet"/.test(t)) { $('swW').value = t; try { const j = JSON.parse(t); if (j.code) $('swC').value = j.code; } catch (e) {} $('swW').scrollIntoView({behavior:'smooth', block:'center'}); EG.toast('Back of a cold wallet bill: ' + ($('swC').value ? 'its code is filled in - press Sweep.' : 'type the code, then Sweep.'), 'ok'); return; }
    if (/#(rawtx|voucher)=|"evote-voucher"|^SIGNED_TRANSFER\|/.test(t)) { $('vIn').value = t; $('vCard').scrollIntoView({behavior:'smooth', block:'center'}); $('vChk').click(); return; }
    let m = t.match(/[?&]wb=([0-9A-Za-z-]+)/); if (m) { const r = await api('wcheck', {serial:m[1]}); $('chkOut').innerHTML = showRes(r, 'Cold wallet bill'); return; }
    m = t.match(/[?&]vb=([0-9A-Za-z-]+)/); if (m) { const r = await api('vcheck', {serial:m[1]}); $('chkOut').innerHTML = showRes(r, 'Voucher bill') + '<div class="tiny mut">That was the front. To redeem it, scan the big QR on the back.</div>'; return; }
    $('chk').value = t; $('chkBtn').click();
  } catch (e) { $('chkOut').innerHTML = '<div class="res no">' + esc(e.message) + '</div>'; }
}
$('scanBtn').onclick = () => billScan(handleScan);
$('swScan').onclick = () => billScan(t => { $('swW').value = t; try { const j = JSON.parse(t); if (j.code) $('swC').value = j.code; } catch (e) {} });
$('vScan').onclick = () => billScan(t => { $('vIn').value = t; $('vChk').click(); });
$('vCopy').onclick = () => { navigator.clipboard && navigator.clipboard.writeText($('vAddr').textContent); EG.toast('Address copied', 'ok'); };
$('vChk').onclick = async () => { try { const r = await api('vcheck', {voucher:$('vIn').value}); $('vOut').innerHTML = showRes(r, 'Voucher'); } catch (e) { $('vOut').innerHTML = '<span class="bad">' + esc(e.message) + '</span>'; } };
const vSheet = [];                      // vouchers added to the sheet: {v, amount, until}
const vPdf = (r, name) => { const bin = atob(r.pdf), u8 = new Uint8Array(bin.length); for (let i = 0; i < bin.length; i++) u8[i] = bin.charCodeAt(i);
  const a = document.createElement('a'); a.href = URL.createObjectURL(new Blob([u8], {type:'application/pdf'})); a.download = name; a.click(); };
const vDraw = () => { $('vSheet').style.display = vSheet.length ? '' : 'none';
  const tot = {}; vSheet.forEach(x => { tot[x.sym] = (tot[x.sym] || 0) + parseFloat(x.amount || 0); });
  $('vSheetSum').textContent = vSheet.length + ' voucher bill(s), ' + Object.keys(tot).map(k => (Math.round(tot[k] * 1000) / 1000) + ' ' + k).join(' + ');
  $('vList').innerHTML = vSheet.map((x, i) => '<li>' + esc(x.amount) + ' ' + esc(x.sym) + ' - valid until ' + esc(x.until) + ' <a href="#" data-i="' + i + '">remove</a></li>').join('');
  $('vList').querySelectorAll('a[data-i]').forEach(a => a.onclick = e => { e.preventDefault(); vSheet.splice(+a.dataset.i, 1); vDraw(); }); };
$('vAdd').onclick = async () => { const v = $('vIn').value.trim(); if (!v) { $('vOut').innerHTML = '<span class="bad">Paste or scan a voucher first.</span>'; return; }
  try { const r = await api('vcheck', {voucher: v});
    if (!r.valid) { $('vOut').innerHTML = showRes(r, 'Voucher'); return; }
    if (vSheet.some(x => x.v === v)) { $('vOut').innerHTML = '<span class="bad">That voucher is already on the sheet.</span>'; return; }
    vSheet.push({v, amount: r.amount, sym: r.sym || 'EVOTE', until: r.expires ? new Date(r.expires * 1000).toISOString().slice(0, 10) : ''}); $('vIn').value = ''; vDraw();
    $('vOut').innerHTML = '<span class="good">Added. Paste or scan the next one, or print the sheet.</span>'; }
  catch (e) { $('vOut').innerHTML = '<span class="bad">' + esc(e.message) + '</span>'; } };
$('vClear').onclick = () => { vSheet.length = 0; vDraw(); $('vOut').innerHTML = ''; };
$('vPrintSheet').onclick = async () => { $('vPrintSheet').disabled = true;
  try { const r = await api('vprint', {vouchers: vSheet.map(x => x.v), layout: $('vLay').value});
    vPdf(r, 'evote-voucher-bills-' + r.serial + '.pdf');
    $('vOut').innerHTML = '<b class="good">' + r.count + ' voucher bill(s)' + (r.sym ? ', ' + esc(r.amount) + ' ' + esc(r.sym) : '') + ' - PDF downloading. Print double-sided (flip on the long edge) and cut on the grey lines.</b>';
    vSheet.length = 0; vDraw(); }
  catch (e) { $('vOut').innerHTML = '<span class="bad">' + esc(e.message) + '</span>'; } $('vPrintSheet').disabled = false; };
$('vPrint').onclick = async () => { $('vPrint').disabled = true;
  try { const r = await api('vprint', {voucher:$('vIn').value, layout: $('vLay').value});
    vPdf(r, 'evote-voucher-bill-' + r.serial + '.pdf');
    $('vOut').innerHTML = '<b class="good">Voucher bill ' + esc(r.serial) + ' for ' + esc(r.amount) + ' ' + esc(r.sym || 'EVOTE') + ' - PDF downloading (front + back, print double-sided). To print several on one sheet, use Add to sheet.</b>'; }
  catch (e) { $('vOut').innerHTML = '<span class="bad">' + esc(e.message) + '</span>'; } $('vPrint').disabled = false; };
$('vRed').onclick = async () => { if (!confirm('Redeem this voucher into this wallet? Only redeem bills that were given to you.')) return;
  try { const to = $('vTo').value.trim(); const r = await api('vredeem', {voucher:$('vIn').value, to}); $('bal').textContent = r.balance;
    if (r.tokens) saveTo(to);
    $('vOut').innerHTML = '<b class="good">' + (r.tokens ? esc(r.tokens) : '+' + esc(r.credited) + ' EVOTE moved into your wallet here') + '.</b>'; $('vIn').value = ''; load(); }
  catch (e) { $('vOut').innerHTML = '<span class="bad">' + esc(e.message) + '</span>'; } };
document.addEventListener('eg-changed', load);
load().catch(e => EG.toast(e.message, 'bad'));
</script>
HTML;
echo eg_panel('EVOTE WALLET', false, false);
bill_page_foot();
