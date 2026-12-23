<?php
declare(strict_types=1);
/* =====================================================================
   EVOTE mini-casino - the lobby. Every game in this folder shares ONE wallet: one EVOTE balance, one set of
   practice chips, one bankroll and one admin (?admin on any page). Settings: casino-settings.php.
   ===================================================================== */
const CG_GAME = 'lobby';
require __DIR__ . '/casino-settings.php';
require __DIR__ . '/casino-common.php';
const CASINO_GAMES = [   // file => [name, icon, one line]
    'dice'      => ['Classic Dice',  '🎲', 'Roll under your number - you choose the odds'],
    'dice2'     => ['Slider Dice',   '🎯', 'Slide your win chance, roll over or under'],
    'keno'      => ['Keno',          '🔢', 'Pick your numbers, watch the draw'],
    'plinko'    => ['Plinko',        '🔻', 'Drop the ball through the pegs'],
    'slot'      => ['Slots',         '🎰', 'Spin the reels'],
    'slot2'     => ['Classic Slots', '🍒', 'The three-reel classic'],
    'blackjack' => ['Blackjack',     '🃏', 'Beat the dealer to 21'],
    'minesweep' => ['Minesweeper',   '💣', 'Find the gems, cash out before a mine'],
    'rocket'    => ['Rocket',        '🚀', 'Cash out before it crashes'],
    'roulette'  => ['Roulette',      '🎡', 'The Brass Wheel: bet the board, spin'],
    'lotto'     => ['Lottery',       '🎟️', 'Buy tickets, everyone shares the draw'],
    'racing'    => ['Horse Racing',  '🏇', 'The Brass Derby: back a horse, wind it up'],
    'poker'     => ['Video Poker',   '🂡', 'Brass Ante: jacks or better, hold and draw'],
];
$mode = eg_mode();
$player = eg_player(true);
// can this casino reach the EVOTE site? (checked at most once a minute; practice chips work either way)
function casino_evote_problem(): string {
    $okAt = (int)(eg_meta_get('evote_ok_at') ?? 0); $failAt = (int)(eg_meta_get('evote_fail_at') ?? 0);
    if (time() - $okAt < 60) return '';
    if (time() - $failAt < 60) return (string)(eg_meta_get('evote_fail_msg') ?? '');
    try { eg_evote('boot', []); eg_meta_set('evote_ok_at', (string)time()); return ''; }
    catch (Throwable $e) { eg_meta_set('evote_fail_at', (string)time()); eg_meta_set('evote_fail_msg', $e->getMessage()); return $e->getMessage(); }
}
$evProblem = isset($_GET['feed']) ? '' : casino_evote_problem();
if (isset($_GET['feed'])) {              // live feed: the latest wins in this mode, every game
    header('Content-Type: application/json'); header('Cache-Control: no-store');
    $q = cg_db()->prepare("SELECT player, game, bet, win, ts FROM cg_spins WHERE mode=? AND win>bet AND game<>'' ORDER BY id DESC LIMIT 15"); $q->execute([$mode]);
    $rows = array_map(fn($r) => ['who' => cg_name($r['player']), 'game' => CASINO_GAMES[$r['game']][0] ?? $r['game'], 'icon' => CASINO_GAMES[$r['game']][1] ?? '•',
        'file' => isset(CASINO_GAMES[$r['game']]) ? $r['game'] . '.php' : '', 'bet' => cg_fmt((int)$r['bet']), 'win' => cg_fmt((int)$r['win']),
        'mult' => (int)$r['bet'] > 0 ? round((int)$r['win'] / (int)$r['bet'], 2) : 0, 'ts' => (int)$r['ts']], $q->fetchAll(PDO::FETCH_ASSOC));
    $t = cg_db()->prepare("SELECT COUNT(*) n, COALESCE(SUM(bet),0) b, COALESCE(MAX(win-bet),0) top FROM cg_spins WHERE mode=? AND ts>=?"); $t->execute([$mode, time() - 86400]); $day = $t->fetch(PDO::FETCH_ASSOC);
    echo json_encode(['mode' => $mode, 'wins' => $rows, 'today' => ['rounds' => (int)$day['n'], 'wagered' => cg_fmt((int)$day['b']), 'top' => cg_fmt((int)$day['top'])],
                      'balance' => cg_fmt(eg_balance(eg_player(), $mode))]); exit;
}
?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= htmlspecialchars(CASINO_NAME) ?></title>
<style>
body{margin:0;background:radial-gradient(1200px 600px at 50% -200px,#2a2140,#0f0f13);color:#e0e0e0;font:15px/1.5 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;padding:16px;min-height:100vh}
.wrap{max-width:1100px;margin:0 auto}h1{text-align:center;font-size:34px;margin:6px 0 2px;letter-spacing:.06em;color:#ffcc00}
.sub{text-align:center;color:#999;margin:0 0 16px}.cg-lobby{display:none}
.layout{display:grid;grid-template-columns:1fr 300px;gap:16px}@media(max-width:860px){.layout{grid-template-columns:1fr}}
.tiles{display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:12px}
.tile{display:block;text-decoration:none;color:#e0e0e0;background:linear-gradient(160deg,#22222e,#16161f);border:1px solid #2a2a35;border-radius:16px;padding:16px;transition:transform .12s,border-color .12s}
.tile:hover{transform:translateY(-3px);border-color:#ffcc00}.tile .ic{font-size:40px}.tile b{display:block;font-size:17px;margin-top:6px;color:#fff}.tile span{font-size:13px;color:#999}
.tile .play{display:inline-block;margin-top:10px;font-size:12px;font-weight:800;letter-spacing:.1em;color:#3a2408;background:linear-gradient(#ffd97a,#e0a83c);padding:5px 10px;border-radius:7px}
.side{background:#1a1a24;border:1px solid #2a2a35;border-radius:16px;padding:14px;align-self:start}.side h3{margin:0 0 8px;font-size:15px;color:#ffcc00;letter-spacing:.05em}
.feed{list-style:none;margin:0;padding:0;max-height:430px;overflow:auto}.feed li{display:flex;gap:8px;align-items:center;padding:7px 0;border-bottom:1px solid #2a2a35;font-size:13px}
.feed .g{flex:1;min-width:0}.feed .g small{display:block;color:#888;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.feed .w{color:#5fdb7a;font-weight:700;text-align:right}
.today{display:flex;gap:6px;margin-bottom:10px}.today div{flex:1;background:#0a0a0f;border-radius:8px;padding:6px;text-align:center;font-size:11px;color:#999}.today b{display:block;color:#fff;font-size:15px}
.foot{text-align:center;color:#777;font-size:12px;margin:18px 0}.foot a{color:#999}
</style>
<?= cg_css() ?>
</head><body>
<div class="wrap">
<h1><?= htmlspecialchars(CASINO_NAME) ?></h1>
<p class="sub">One wallet for every game · provably fair · <?= $mode === 'practice' ? 'you are playing with free practice chips' : 'real EVOTE' ?></p>
<?= cg_topbar($mode, eg_balance($player, $mode)) ?>
<?php if ($evProblem !== ''): ?>
<div style="max-width:900px;margin:0 auto 14px;background:#3a1d1d;border:1px solid #a33;border-radius:12px;padding:12px 16px;font-size:14px">
 <b>Real EVOTE play is not available right now:</b> this casino can't reach the EVOTE site at <code><?= htmlspecialchars(EVOTE_URL) ?></code> (<?= htmlspecialchars($evProblem) ?>).
 Set <code>EVOTE_URL</code> in <code>casino-settings.php</code> to the full address of your EVOTE index.php as this server sees it - for example
 <code>http://localhost/index.php</code> when EVOTE is at the top of this server and the casino in <code>/casino/</code>. Practice chips still work.
</div>
<?php endif; ?>
<div class="layout">
 <div class="tiles">
<?php foreach (CASINO_GAMES as $f => [$name, $ic, $line]): ?>
  <a class="tile" href="<?= htmlspecialchars($f) ?>.php"><div class="ic"><?= $ic ?></div><b><?= htmlspecialchars($name) ?></b><span><?= htmlspecialchars($line) ?></span><br><span class="play">PLAY</span></a>
<?php endforeach; ?>
 </div>
 <div class="side">
  <h3>LIVE WINS</h3>
  <div class="today"><div><b id="tRounds">0</b>rounds today</div><div><b id="tTop">0</b>top win</div></div>
  <ul class="feed" id="feed"><li><span class="g">No wins yet - be the first.</span></li></ul>
 </div>
</div>
<p class="foot">Real EVOTE or practice chips: switch in the wallet (◈ WALLET). Every result is checkable in the wallet (provably fair). · <a href="?admin">admin</a></p>
</div>
<script>
const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const ago = t => { const d = Math.max(0, Math.floor(Date.now() / 1000) - t); return d < 60 ? d + 's' : d < 3600 ? Math.floor(d / 60) + 'm' : Math.floor(d / 3600) + 'h'; };
async function feed() {
  try { const r = await (await fetch('?feed=1', {credentials: 'same-origin', cache: 'no-store'})).json();
    document.getElementById('tRounds').textContent = r.today.rounds; document.getElementById('tTop').textContent = r.today.top;
    if (r.wins.length) document.getElementById('feed').innerHTML = r.wins.map(w => '<li><span style="font-size:20px">' + w.icon + '</span><span class="g"><b>' + esc(w.who) + '</b><small>'
      + (w.file ? '<a href="' + esc(w.file) + '" style="color:#888">' + esc(w.game) + '</a>' : esc(w.game)) + ' · ' + ago(w.ts) + ' ago · bet ' + esc(w.bet) + '</small></span><span class="w">+' + esc(w.win) + '<br><small style="color:#888">' + w.mult + '×</small></span></li>').join('');
  } catch (e) {}
}
feed(); setInterval(feed, 5000);
document.addEventListener('eg-changed', () => location.reload());
</script>
<?= eg_panel('EVOTE WALLET', false) ?>
</body></html>
