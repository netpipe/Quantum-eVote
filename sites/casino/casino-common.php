<?php
declare(strict_types=1);
/**
 * casino-common.php - glue for the small casino games (keno, dice2, plinko, slot, blackjack, minesweep, rocket)
 * on the shared EVOTE wallet layer (evote-games.php). Put both files next to each game's index.php.
 *
 * A game defines EG_GAME / EG_TITLE / EVOTE_URL / EG_DATA_DIR / EG_CHIP_M / EG_PRACTICE... (like roulette),
 * then:  require __DIR__ . '/casino-common.php';
 *
 *  - money in the site is milli-weight; the games show chips with 2 decimals (1 chip = EG_CHIP_M milli)
 *  - one-step games call eg_play() (bankroll checked against the worst case before anything is drawn)
 *  - games with several moves (blackjack, minesweep, rocket) keep an "open game" here: the stake is taken
 *    when it starts, its worst-case payout counts as money owed to players until it ends (so the admin can't
 *    withdraw it and other bets can't use it), the cards / mines / crash point are fixed at the start from
 *    the player's provably-fair seed + nonce, and the seed can't be rotated (revealed) while it is open.
 */
require __DIR__ . '/evote-games.php';

/* CG_GAME: which game of a multi-game site (the mini-casino) this file is. '' on a one-game site (as before). */
if (!defined('CG_GAME')) define('CG_GAME', '');
function cg_db(): PDO {
    static $done = false;
    $db = eg_db();
    if (!$done) {
        $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS cg_names (player TEXT PRIMARY KEY, name TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS cg_spins (id INTEGER PRIMARY KEY AUTOINCREMENT, player TEXT NOT NULL, mode TEXT NOT NULL,
  bet INTEGER NOT NULL, win INTEGER NOT NULL, ts INTEGER NOT NULL);
CREATE INDEX IF NOT EXISTS idx_cg_spins ON cg_spins(mode, id);
CREATE TABLE IF NOT EXISTS cg_open (player TEXT NOT NULL, mode TEXT NOT NULL, stake INTEGER NOT NULL, max_payout INTEGER NOT NULL,
  state TEXT NOT NULL, seed_hash TEXT NOT NULL, client_seed TEXT NOT NULL, nonce INTEGER NOT NULL, started INTEGER NOT NULL,
  game TEXT NOT NULL DEFAULT '', PRIMARY KEY (player, game));
SQL);
        // older one-game databases: add the game column ('' = that site's only game); their key stays (player)
        foreach (["ALTER TABLE cg_spins ADD COLUMN game TEXT NOT NULL DEFAULT ''", "ALTER TABLE cg_open ADD COLUMN game TEXT NOT NULL DEFAULT ''"] as $sql) {
            try { $db->exec($sql); } catch (Throwable $e) { /* already there */ }
        }
        $done = true;
    }
    return $db;
}
/* worst case of games in progress (real EVOTE) = owed to players until they end */
eg_add_liability(fn() => (int)cg_db()->query("SELECT COALESCE(SUM(max_payout),0) FROM cg_open WHERE mode='real'")->fetchColumn());
/* the mini-casino's lotto pots and racing bets are owed to players until the draw / race - counted on EVERY page of the
   casino (the lobby and the other games too), so the admin can never withdraw them from anywhere */
function cg_table_exists(string $t): bool {
    $q = eg_db()->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?"); $q->execute([$t]);
    $r = (bool)$q->fetchColumn(); $q->closeCursor(); return $r;
}
eg_add_liability(fn() => cg_table_exists('lotto_draws')
    ? (int)eg_db()->query("SELECT COALESCE(SUM(pot),0) FROM lotto_draws WHERE status='active' AND mode='real'")->fetchColumn() : 0);
eg_add_liability(fn() => cg_table_exists('ra_bets') && cg_table_exists('ra_races')
    ? (int)eg_db()->query("SELECT COALESCE(SUM(b.amount),0) FROM ra_bets b JOIN ra_races r ON r.id = b.race_id WHERE r.mode = 'real' AND r.status != 'finished'")->fetchColumn() * EG_CHIP_M : 0);

/* the player's seed is revealed when it is rotated - not allowed in the middle of a game (it would show the cards) */
if (($_GET['eg'] ?? '') === 'seed') {
    $p0 = eg_player();
    if ($p0) {
        $q = cg_db()->prepare('SELECT 1 FROM cg_open WHERE player=?'); $q->execute([$p0['id']]);
        $open = $q->fetchColumn(); $q->closeCursor(); unset($q);   // file-level: don't keep this read open while the seed is rotated
        if ($open) eg_fail('finish the game in progress first - changing the seed now would reveal it');
    }
}
eg_route();                                   // wallet API (?eg=...) and admin page (?admin)

/* ---------------- amounts ---------------- */
function cg_chips(int $m): float { return round($m / EG_CHIP_M, 2); }                       // milli -> chips (display)
function cg_bet_m($v): int {                                                                 // "1.25" chips -> milli, or 0
    if (!is_numeric($v)) return 0;
    $m = (int)round((float)$v * EG_CHIP_M);
    return ($m >= 1 && abs($m - (float)$v * EG_CHIP_M) < 0.000001 * EG_CHIP_M + 1e-9) ? $m : 0;
}
function cg_fmt(int $m): string { return number_format($m / EG_CHIP_M, 2, '.', ''); }

/* ---------------- players ---------------- */
function cg_name(string $player): string {
    $q = cg_db()->prepare('SELECT name FROM cg_names WHERE player=?'); $q->execute([$player]);
    $n = $q->fetchColumn(); $q->closeCursor();   // close the read before writing (SQLite WAL: else "database is locked")
    if ($n !== false) return (string)$n;
    $adj = ['Lucky', 'Sneaky', 'Brave', 'Happy', 'Sleepy', 'Crypto', 'Moon', 'Diamond', 'Neon', 'Cyber'];
    $noun = ['Tiger', 'Panda', 'Fox', 'Eagle', 'Wolf', 'Ape', 'Whale', 'Shark', 'Falcon', 'Lion'];
    $n = $adj[random_int(0, 9)] . $noun[random_int(0, 9)] . random_int(10, 999);
    cg_db()->prepare('INSERT OR IGNORE INTO cg_names(player,name) VALUES(?,?)')->execute([$player, $n]);
    return $n;
}
function cg_balance_m(string $mode): int { $p = eg_player(); return $p ? eg_balance($p, $mode) : 0; }

/* ---------------- history (per mode) ---------------- */
function cg_log(string $player, string $mode, int $bet, int $win): void {
    cg_db()->prepare('INSERT INTO cg_spins(player,mode,bet,win,ts,game) VALUES(?,?,?,?,?,?)')->execute([$player, $mode, $bet, $win, time(), CG_GAME]);
}
function cg_history(string $mode, int $limit = 15): array {
    $q = cg_db()->prepare('SELECT player, bet, win, ts FROM cg_spins WHERE mode=?' . (CG_GAME !== '' ? ' AND game=?' : '') . ' ORDER BY id DESC LIMIT ' . (int)$limit);
    $q->execute(CG_GAME !== '' ? [$mode, CG_GAME] : [$mode]);
    return array_map(fn($r) => ['username' => cg_name($r['player']), 'bet' => cg_chips((int)$r['bet']), 'win' => cg_chips((int)$r['win']),
                                'profit' => cg_chips((int)$r['win'] - (int)$r['bet']), 'timestamp' => (int)$r['ts']], $q->fetchAll(PDO::FETCH_ASSOC));
}
function cg_history_html(string $mode): string {
    $html = '';
    foreach (cg_history($mode) as $s) {
        $cls = $s['profit'] >= 0 ? 'text-green' : 'text-red';
        $html .= '<tr><td>' . htmlspecialchars($s['username']) . '</td><td>' . number_format($s['bet'], 2) . '</td><td>' . number_format($s['win'], 2)
               . "</td><td class='$cls'>" . ($s['profit'] >= 0 ? '+' : '') . number_format($s['profit'], 2) . '</td><td>' . date('H:i:s', $s['timestamp']) . '</td></tr>';
    }
    return $html;
}

/* ---------------- the game's own POST actions: same origin, form or JSON ---------------- */
function cg_action(): ?string {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !isset($_POST['action'])) return null;
    header('Content-Type: application/json'); header('Cache-Control: no-store');
    if (!eg_same_origin()) { echo json_encode(['error' => 'cross-origin request blocked']); exit; }
    return (string)$_POST['action'];
}
function cg_out(array $a): void { echo json_encode($a); exit; }
function cg_err(string $m): void { cg_out(['error' => $m]); }
function cg_mode_err(string $mode, string $msg): string {
    if ($mode === 'practice' && str_starts_with($msg, 'not enough')) return 'Not enough practice chips - claim more in the wallet.';
    return ucfirst($msg) . '.';
}
/* the player's provably-fair info for the page */
function cg_fair(array $p): array {
    return ['seed_hash' => hash('sha256', $p['server_seed']), 'client_seed' => $p['client_seed'], 'nonce' => (int)$p['nonce']];
}

/* ---------------- games with several moves ---------------- */
function cg_open_get(string $player): ?array {
    $q = cg_db()->prepare('SELECT * FROM cg_open WHERE player=? AND game=?'); $q->execute([$player, CG_GAME]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;
    $r['state'] = json_decode($r['state'], true);
    return $r;
}
/* Start: checks + takes the stake, fixes the game's randomness from the player's seed + nonce (call inside eg_lock).
   $build(EgFair $f) returns the initial state. Returns [state, game row]. */
function cg_open_start(string $mode, int $stake, int $maxPayout, callable $build): array {
    if ($mode === 'real') {
        if (!eg_ready()) throw new EgError('real-EVOTE play is not set up yet on this site (the admin needs to load the site wallet)');
        if (eg_setting('paused') === '1') throw new EgError('real-EVOTE play is paused by the admin');
        $min = eg_parse_amount(eg_setting('min_bet')) ?? 0;
        if ($stake < $min) throw new EgError('minimum bet is ' . eg_setting('min_bet') . ' weight');
        $bank = eg_bank();
        if ($maxPayout - $stake > $bank['max_profit'])
            throw new EgError('this bet could win more than the bankroll allows right now (max win ' . eg_fmt($bank['max_profit']) . ' weight) - bet less');
    }
    $p = eg_player(); if (!$p) throw new EgError('no player - reload the page');
    if (cg_open_get($p['id'])) throw new EgError('a game is already in progress');
    $db = cg_db(); $db->beginTransaction();
    try {
        eg_take($mode, $stake);
        $u = $db->prepare('UPDATE eg_players SET nonce=nonce+1 WHERE id=? AND nonce=?'); $u->execute([$p['id'], (int)$p['nonce']]);
        if ($u->rowCount() !== 1) throw new EgError('please retry');
        $f = new EgFair($p['server_seed'], $p['client_seed'], (int)$p['nonce']);
        $state = $build($f);
        $state['_draws'] = $f->draws;
        $db->prepare('INSERT INTO cg_open(player,mode,stake,max_payout,state,seed_hash,client_seed,nonce,started,game) VALUES(?,?,?,?,?,?,?,?,?,?)')
           ->execute([$p['id'], $mode, $stake, $maxPayout, json_encode($state), hash('sha256', $p['server_seed']), $p['client_seed'], (int)$p['nonce'], time(), CG_GAME]);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    return [$state, cg_open_get($p['id'])];
}
function cg_open_save(string $player, array $state, ?int $maxPayout = null): void {
    if ($maxPayout === null) cg_db()->prepare('UPDATE cg_open SET state=? WHERE player=? AND game=?')->execute([json_encode($state), $player, CG_GAME]);
    else cg_db()->prepare('UPDATE cg_open SET state=?, max_payout=? WHERE player=? AND game=?')->execute([json_encode($state), $maxPayout, $player, CG_GAME]);
}
/* End: pays out (never more than the reserved worst case), records the round for checking (call inside eg_lock).
   $alreadyPaid: what was credited during the game (rocket cash-outs) - counted in the round, not paid again. */
function cg_open_finish(array $game, int $payout, string $result, int $alreadyPaid = 0): void {
    $payout = max(0, min($payout, (int)$game['max_payout']));
    $db = cg_db(); $db->beginTransaction();
    try {
        $d = $db->prepare('DELETE FROM cg_open WHERE player=? AND game=?'); $d->execute([$game['player'], (string)($game['game'] ?? CG_GAME)]);
        if ($d->rowCount() !== 1) throw new EgError('this game has already ended');
        eg_give($game['player'], $game['mode'], $payout);
        $db->prepare('INSERT INTO eg_rounds(player,mode,stake,payout,result,draws,seed_hash,client_seed,nonce,ts) VALUES(?,?,?,?,?,?,?,?,?,?)')
           ->execute([$game['player'], $game['mode'], (int)$game['stake'], $payout + $alreadyPaid, $result, json_encode($game['state']['_draws'] ?? []),
                      $game['seed_hash'], $game['client_seed'], (int)$game['nonce'], time()]);
        cg_log($game['player'], $game['mode'], (int)$game['stake'], $payout + $alreadyPaid);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
}

/* ---------------- page bits ---------------- */
function cg_topbar(string $mode, int $balM): string {
    $lbl = $mode === 'practice' ? 'PRACTICE CHIPS' : 'REAL EVOTE';
    $lobby = defined('CG_LOBBY') ? '<a class="cg-lobby" href="' . htmlspecialchars(CG_LOBBY) . '" title="All games">◂ ' . htmlspecialchars(defined('CG_CASINO_NAME') ? CG_CASINO_NAME : 'Casino') . '</a>' : '';
    return '<div class="cg-bar">' . $lobby . '<button type="button" class="cg-mode ' . $mode . '" onclick="window.EGPanel&&EGPanel.open()" title="Real EVOTE or practice chips - change it in the wallet">' . $lbl . '</button>'
         . '<span class="cg-w">1 chip = ' . htmlspecialchars(eg_chip_weight()) . ' EVOTE' . ($mode === 'real' ? ' · balance = <b id="cg-weight">' . htmlspecialchars(eg_fmt($balM)) . '</b> EVOTE' : ' · play money') . '</span>'
         . '<button type="button" class="cg-wallet" onclick="window.EGPanel&&EGPanel.open()" title="Deposit, cash out, recovery key, provably fair">◈ WALLET</button></div>';
}
function cg_css(): string {
    return '<style>.cg-bar{display:flex;gap:10px;align-items:center;justify-content:center;flex-wrap:wrap;margin:0 0 14px;font:13px sans-serif}'
         . '.cg-mode{font:600 11px/1 sans-serif;letter-spacing:.12em;padding:6px 10px;border-radius:999px;cursor:pointer;border:1px solid #ffcc00;background:rgba(255,204,0,.12);color:#ffcc00}'
         . '.cg-mode.practice{border-color:#6fbf73;background:rgba(80,160,90,.15);color:#a9e0ab}.cg-w{color:#999}'
         . '.cg-lobby{font:700 12px/1 sans-serif;padding:7px 11px;border-radius:8px;border:1px solid #3a3a48;color:#ffcc00;text-decoration:none;background:#1a1a24}.cg-lobby:hover{border-color:#ffcc00}'
         . '.cg-wallet{font:700 11px/1 sans-serif;letter-spacing:.12em;padding:7px 11px;border-radius:8px;cursor:pointer;border:1px solid #b8860b;background:linear-gradient(#ffd97a,#e0a83c);color:#3a2408}'
         . '.eg-root{--eg-bg:#0f0f13;--eg-panel:#1a1a24;--eg-line:#2a2a35;--eg-ink:#e0e0e0;--eg-mut:#999;--eg-accent:#ffcc00;--eg-btn:#2a2a35;--eg-input:#0a0a0f}</style>';
}
function cg_fair_html(array $p): string {
    $f = cg_fair($p);
    return '<p><strong>Server Seed Hash:</strong> <span id="new-hash">' . htmlspecialchars($f['seed_hash']) . '</span></p>'
         . '<p><strong>Client Seed:</strong> ' . htmlspecialchars($f['client_seed']) . '</p>'
         . '<p><strong>Next Nonce:</strong> <span id="next-nonce">' . $f['nonce'] . '</span></p>'
         . '<p><em>Every result comes from HMAC-SHA256(server seed, "client seed:nonce:block"). The server seed stays fixed (its hash above) until you '
         . 'rotate it in the wallet, which reveals it - then the wallet re-checks all your rounds in your browser.</em></p>';
}
/* what the original pages read: $user[...] and build_history_html() */
function cg_user(string $mode): array {
    $p = eg_player(true); $f = cg_fair($p);
    return ['username' => cg_name($p['id']), 'balance' => cg_chips(eg_balance($p, $mode)), 'server_seed_hash' => $f['seed_hash'],
            'client_seed' => $f['client_seed'], 'nonce' => $f['nonce'], 'token' => $p['id']];
}
/* the answer fields every original page expects after a round */
function cg_after(string $mode, int $nonce): array {
    $p = eg_player();
    return ['balance' => cg_chips(eg_balance($p, $mode)), 'balance_weight' => eg_fmt(eg_balance($p, $mode)), 'new_hash' => hash('sha256', $p['server_seed']),
            'revealed_seed' => 'rotate your seed in the wallet to reveal it', 'nonce' => $nonce, 'history_html' => cg_history_html($mode)];
}
