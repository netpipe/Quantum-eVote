<?php
declare(strict_types=1);
/* =====================================================================
   Blackjack for EVOTE coins (real) + optional practice chips
   provably fair (HMAC-SHA256 seed stream, checkable in the wallet), per-site bankroll, admin at ?admin
   Needs evote-games.php and casino-common.php in the same folder.
   ===================================================================== */
const EG_GAME              = 'blackjack';
const EG_TITLE             = 'Blackjack';
const EVOTE_URL            = 'http://127.0.0.1/evote/index.php';   // server-side URL of the EVOTE index.php
const EG_DATA_DIR          = __DIR__ . '/blackjack-data';            // best: a folder outside the web root
const EG_CHIP_M            = 100;     // milli-weight per chip: 100 = 1 chip is 0.1 EVOTE weight
const EG_PRACTICE          = true;    // practice chips (free faucet, play money, never cashable): true / false
const EG_PRACTICE_START    = 1000;    // practice chips a new player starts with
const EG_PRACTICE_CLAIM    = 500;     // practice chips per faucet claim (in the wallet)
const EG_PRACTICE_COOLDOWN = 600;     // seconds between faucet claims
const EG_RETURN_IDLE_DAYS  = 30;      // real balances idle this many days go back to the player's deposit address (0 = off; cron: php index.php return-idle)
require __DIR__ . '/casino-common.php';
/* ---------------- blackjack: 6-deck shoe, double, split (up to 4 hands), blackjack pays 3:2 ---------------- */
$NUM_DECKS = 6;
function card_rank_value($rank) {
    if ($rank == 'A') return 11;
    if (in_array($rank, ['K', 'Q', 'J', '10'])) return 10;
    return intval($rank);
}
function hand_value($cards) {
    $total = 0; $aces = 0;
    foreach ($cards as $c) {
        if ($c['rank'] == 'A') { $total += 11; $aces++; }
        elseif (in_array($c['rank'], ['K', 'Q', 'J'])) $total += 10;
        else $total += intval($c['rank']);
    }
    while ($total > 21 && $aces > 0) { $total -= 10; $aces--; }
    return ['total' => $total, 'soft' => ($aces > 0)];
}
function fresh_shoe(): array {
    global $NUM_DECKS;
    $deck = [];
    for ($d = 0; $d < $NUM_DECKS; $d++)
        foreach (['s', 'h', 'd', 'c'] as $s) foreach (['A', '2', '3', '4', '5', '6', '7', '8', '9', '10', 'J', 'Q', 'K'] as $r) $deck[] = ['rank' => $r, 'suit' => $s];
    return $deck;
}
/* the shoe of a game: the player's seed + the game's nonce (fixed at the deal, same every time it's rebuilt) */
function game_shoe(array $open): array {
    $p = eg_player();
    if (!$p || hash('sha256', $p['server_seed']) !== $open['seed_hash']) throw new EgError('the seed changed - this game can not continue');
    return (new EgFair($p['server_seed'], $open['client_seed'], (int)$open['nonce']))->shuffle(fresh_shoe());
}
function draw_card(array $deck, array &$game) { return $deck[$game['deck_index']++]; }
function advance_hands(array &$game): bool {
    while ($game['active_hand'] < count($game['player_hands']) && $game['player_hands'][$game['active_hand']]['done']) $game['active_hand']++;
    return $game['active_hand'] >= count($game['player_hands']);
}
/* most the open game can still pay: each hand x2 (x2.5 for a natural blackjack) */
function game_max_payout(array $game): int {
    $m = 0;
    foreach ($game['player_hands'] as $h) $m += ($h['blackjack'] ?? false) ? intdiv($h['bet'] * 5, 2) : $h['bet'] * 2;
    return $m;
}
function build_state_response(array $game, string $mode, string $message = ''): array {
    $balance = cg_balance_m($mode);
    $dealer = $game['dealer_hand'];
    if ($game['dealer_hidden']) $dealer[1] = ['rank' => '?', 'suit' => 's'];      // the hole card never leaves the server
    $dealer_value = $game['dealer_hidden'] ? hand_value([$game['dealer_hand'][0]])['total'] : hand_value($game['dealer_hand'])['total'];
    $actions = ['hit' => false, 'stand' => false, 'double' => false, 'split' => false];
    if ($game['state'] === 'player') {
        $h = $game['player_hands'][$game['active_hand']];
        if (hand_value($h['cards'])['total'] < 21) {
            $actions['hit'] = $actions['stand'] = true;
            if (count($h['cards']) == 2) {
                $actions['double'] = $balance >= $h['bet'];
                $actions['split'] = card_rank_value($h['cards'][0]['rank']) == card_rank_value($h['cards'][1]['rank'])
                                    && count($game['player_hands']) < 4 && $balance >= $h['bet'];
            }
        }
    }
    $hands = array_map(fn($h) => ['bet' => cg_chips($h['bet'])] + $h, $game['player_hands']);
    foreach ($hands as &$h) { if (isset($h['payout'])) $h['payout'] = cg_chips($h['payout']); } unset($h);
    return ['state' => $game['state'], 'dealer_cards' => $dealer, 'dealer_hidden' => $game['dealer_hidden'], 'dealer_value' => $dealer_value,
            'player_hands' => $hands, 'active_hand' => $game['active_hand'], 'actions' => $actions, 'balance' => cg_chips($balance), 'message' => $message];
}
/* dealer plays, every hand is settled (your rules); returns the total payout in milli */
function finalize(array &$game, array $deck): int {
    $game['dealer_hidden'] = false;
    $needs = false;
    foreach ($game['player_hands'] as $h) if (hand_value($h['cards'])['total'] <= 21 && !($h['blackjack'] ?? false)) { $needs = true; break; }
    if ($needs) while (hand_value($game['dealer_hand'])['total'] < 17) $game['dealer_hand'][] = draw_card($deck, $game);
    $dv = hand_value($game['dealer_hand'])['total'];
    $dbj = count($game['dealer_hand']) == 2 && $dv == 21;
    $total = 0;
    foreach ($game['player_hands'] as &$h) {
        $pv = hand_value($h['cards'])['total'];
        if ($h['blackjack'] ?? false) { if ($dbj) { $h['result'] = 'push'; $h['payout'] = $h['bet']; } else { $h['result'] = 'blackjack'; $h['payout'] = intdiv($h['bet'] * 5, 2); } }
        elseif ($dbj || $pv > 21)  { $h['result'] = 'lose'; $h['payout'] = 0; }
        elseif ($dv > 21 || $pv > $dv) { $h['result'] = 'win'; $h['payout'] = $h['bet'] * 2; }
        elseif ($pv < $dv) { $h['result'] = 'lose'; $h['payout'] = 0; }
        else { $h['result'] = 'push'; $h['payout'] = $h['bet']; }
        $total += $h['payout'];
    }
    unset($h);
    $game['state'] = 'done';
    return $total;
}
function bj_done(array $open, array $game, int $payout, string $mode): void {
    $stake = (int)$open['stake'];
    $open['state'] = $game + ['_draws' => $open['state']['_draws'] ?? []];
    cg_open_finish($open, $payout, 'blackjack: ' . implode(' / ', array_map(fn($h) => $h['result'] . ' ' . hand_value($h['cards'])['total'], $game['player_hands']))
                   . ' vs dealer ' . hand_value($game['dealer_hand'])['total']);
    $profit = $payout - $stake;
    $msg = count($game['player_hands']) === 1 && ($game['player_hands'][0]['blackjack'] ?? false) && $game['player_hands'][0]['result'] === 'blackjack' ? 'BLACKJACK!'
         : ($profit > 0 ? 'You won +' . cg_fmt($profit) . '!' : ($profit < 0 ? 'You lost ' . cg_fmt($profit) . '.' : 'Push.'));
    $resp = build_state_response($game, $mode, $msg);
    cg_out($resp + ['done' => true, 'profit' => cg_chips($profit)] + cg_after($mode, (int)$open['nonce']));
}

$mode = eg_mode();
$player = eg_player(true);
$action = cg_action();
if ($action !== null) {
    try {
        eg_lock(function () use ($action, $mode, $player) {
            $open = cg_open_get($player['id']);
            if ($open && $open['mode'] !== $mode) cg_err('you have a game going in ' . ($open['mode'] === 'real' ? 'real EVOTE' : 'practice chips') . ' - switch back to finish it');
            if ($action === 'start') {
                if ($open) cg_err('Game already in progress');
                $bet = cg_bet_m($_POST['bet'] ?? '');
                if ($bet < 1) cg_err('Invalid bet');
                [$state, $open] = cg_open_start($mode, $bet, intdiv($bet * 5, 2), function (EgFair $f) use ($bet) {
                    $deck = $f->shuffle(fresh_shoe());
                    $g = ['deck_index' => 0, 'player_hands' => [], 'active_hand' => 0, 'dealer_hand' => [], 'dealer_hidden' => true, 'state' => 'player'];
                    $pc1 = draw_card($deck, $g); $dc1 = draw_card($deck, $g); $pc2 = draw_card($deck, $g); $dc2 = draw_card($deck, $g);
                    $g['player_hands'][] = ['cards' => [$pc1, $pc2], 'bet' => $bet, 'done' => false, 'doubled' => false];
                    $g['dealer_hand'] = [$dc1, $dc2];
                    if (hand_value([$pc1, $pc2])['total'] == 21) $g['player_hands'][0]['blackjack'] = true;
                    return $g;
                });
                $game = $state; unset($game['_draws']);
                $pbj = $game['player_hands'][0]['blackjack'] ?? false; $dbj = hand_value($game['dealer_hand'])['total'] == 21;
                if ($pbj || $dbj) { $pay = finalize($game, game_shoe($open)); bj_done($open, $game, $pay, $mode); }
                cg_out(build_state_response($game, $mode, 'Good luck!'));
            }
            if (!$open) cg_err('No active game');
            $game = $open['state']; $draws = $game['_draws'] ?? []; unset($game['_draws']);
            if ($game['state'] !== 'player') cg_err('No active game');
            $deck = game_shoe($open);
            $idx = $game['active_hand'];
            if ($action === 'hit') {
                $game['player_hands'][$idx]['cards'][] = draw_card($deck, $game);
                if (hand_value($game['player_hands'][$idx]['cards'])['total'] >= 21) $game['player_hands'][$idx]['done'] = true;
            } elseif ($action === 'stand') {
                $game['player_hands'][$idx]['done'] = true;
            } elseif ($action === 'double' || $action === 'split') {
                $h = $game['player_hands'][$idx];
                if (count($h['cards']) != 2) cg_err($action === 'double' ? 'Cannot double' : 'Cannot split');
                if ($action === 'split' && (count($game['player_hands']) >= 4 || card_rank_value($h['cards'][0]['rank']) != card_rank_value($h['cards'][1]['rank']))) cg_err('Cannot split');
                $extra = (int)$h['bet'];
                if ($action === 'double') { $game['player_hands'][$idx]['bet'] *= 2; $game['player_hands'][$idx]['doubled'] = true;
                                            $game['player_hands'][$idx]['cards'][] = draw_card($deck, $game); $game['player_hands'][$idx]['done'] = true; }
                else {
                    $c1 = $h['cards'][0]; $c2 = $h['cards'][1];
                    $h1 = ['cards' => [$c1, draw_card($deck, $game)], 'bet' => $h['bet'], 'done' => false, 'doubled' => false];
                    $h2 = ['cards' => [$c2, draw_card($deck, $game)], 'bet' => $h['bet'], 'done' => false, 'doubled' => false];
                    if (hand_value($h1['cards'])['total'] == 21) $h1['done'] = true;
                    if (hand_value($h2['cards'])['total'] == 21) $h2['done'] = true;
                    array_splice($game['player_hands'], $idx, 1, [$h1, $h2]);
                }
                // the extra stake - and the bankroll must cover the bigger possible win
                $newMax = game_max_payout($game);
                if ($mode === 'real') {
                    $bank = eg_bank();
                    if (($newMax - (int)$open['max_payout']) - $extra > $bank['max_profit']) cg_err('the bankroll can\'t cover a ' . $action . ' right now - hit or stand');
                }
                eg_take($mode, $extra);
                cg_db()->prepare('UPDATE cg_open SET stake=stake+?, max_payout=? WHERE player=?')->execute([$extra, $newMax, $player['id']]);
                $open['stake'] = (int)$open['stake'] + $extra; $open['max_payout'] = $newMax;
            } else cg_err('Unknown action');
            if (advance_hands($game)) { $pay = finalize($game, $deck); $open['state'] = ['_draws' => $draws]; bj_done($open, $game, $pay, $mode); }
            cg_open_save($player['id'], $game + ['_draws' => $draws]);
            cg_out(build_state_response($game, $mode));
        });
    } catch (EgError $e) { cg_err(cg_mode_err($mode, $e->getMessage())); }
}
$user = cg_user($mode);
function build_history_html($unused = null) { return cg_history_html(eg_mode()); }
$recent = null;
$open0 = cg_open_get($player['id']);
$initial_state = null;
if ($open0 && $open0['mode'] === $mode) { $g0 = $open0['state']; unset($g0['_draws']); $initial_state = build_state_response($g0, $mode); }

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Provably Fair Blackjack</title>
<style>
    body{font-family:'Segoe UI',sans-serif;background:#0f0f13;color:#e0e0e0;display:flex;flex-direction:column;align-items:center;margin:0;padding:20px}
    .container{max-width:900px;width:100%;background:#1a1a24;padding:30px;border-radius:15px;box-shadow:0 10px 30px rgba(0,0,0,.5);border:1px solid #2a2a35}
    h1{text-align:center;color:#ffcc00;text-shadow:0 0 10px rgba(255,204,0,.5);margin-top:0}
    .header-info{display:flex;justify-content:space-between;margin-bottom:20px;font-size:1.1em;flex-wrap:wrap}
    .balance{color:#00ff00;font-weight:bold;font-size:1.3em}
    .username{color:#00ccff}
    .table{background:radial-gradient(ellipse at center,#1b5e3a 0%,#0d3321 100%);border-radius:20px;padding:30px 20px;margin-bottom:20px;border:4px solid #3a2a1a;min-height:320px;display:flex;flex-direction:column;justify-content:space-between}
    .zone-label{font-size:.8em;text-transform:uppercase;letter-spacing:2px;color:rgba(255,255,255,.5);margin-bottom:8px}
    .cards-row{display:flex;align-items:center;min-height:90px;flex-wrap:wrap}
    .card{width:60px;height:84px;background:#fff;border-radius:8px;display:inline-flex;flex-direction:column;align-items:center;justify-content:center;font-weight:bold;box-shadow:0 4px 8px rgba(0,0,0,.4);margin-right:-22px;position:relative;font-size:1.1em;animation:dealIn .3s ease-out}
    .card:last-child{margin-right:0}
    .card.red{color:#d9534f}.card.black{color:#222}
    .card .rank{font-size:1.3em;line-height:1}
    .card .suit{font-size:1.4em;line-height:1}
    .card.back{background:repeating-linear-gradient(45deg,#2a2a35,#2a2a35 6px,#1a1a24 6px,#1a1a24 12px);border:2px solid #ffcc00}
    @keyframes dealIn{0%{transform:translateY(-30px) scale(.5);opacity:0}100%{transform:translateY(0) scale(1);opacity:1}}
    .value-badge{display:inline-block;background:rgba(0,0,0,.6);padding:4px 12px;border-radius:20px;margin-left:15px;font-size:1.1em;font-weight:bold}
    #player-hands{display:flex;gap:25px;flex-wrap:wrap}
    .hand{padding:10px;border-radius:12px;border:2px solid transparent;transition:all .2s}
    .hand.active{border-color:#ffcc00;background:rgba(255,204,0,.08);box-shadow:0 0 15px rgba(255,204,0,.2)}
    .hand-info{margin-top:8px;font-size:.9em;display:flex;gap:10px;align-items:center;flex-wrap:wrap}
    .result-badge{padding:3px 10px;border-radius:12px;font-weight:bold;font-size:.9em}
    .result-win{background:#00aa44;color:#fff}
    .result-lose{background:#cc2222;color:#fff}
    .result-push{background:#888;color:#fff}
    .result-blackjack{background:#ffcc00;color:#000}
    .message{text-align:center;font-size:1.5em;font-weight:bold;height:40px;margin:15px 0;display:flex;align-items:center;justify-content:center}
    .text-green{color:#00ff00}.text-red{color:#ff4444}.text-gold{color:#ffcc00}
    .controls{background:#0a0a0f;padding:20px;border-radius:10px;border:1px solid #333;display:flex;gap:12px;align-items:center;justify-content:center;flex-wrap:wrap;margin-bottom:20px}
    .controls input{padding:12px;font-size:1.1em;background:#1a1a24;color:#fff;border:1px solid #444;border-radius:5px;text-align:center;width:110px}
    button{padding:14px 28px;font-size:1.1em;background:linear-gradient(45deg,#ff0055,#ffcc00);color:#000;border:none;border-radius:50px;cursor:pointer;font-weight:bold;box-shadow:0 4px 15px rgba(255,0,85,.4);transition:transform .1s}
    button:active{transform:scale(.95)}
    button:disabled{opacity:.35;cursor:not-allowed;background:#444;box-shadow:none}
    .btn-action{background:linear-gradient(45deg,#0077ff,#00ccff)}
    .btn-stand{background:linear-gradient(45deg,#ff8800,#ffcc00)}
    #action-buttons{display:none;gap:12px;justify-content:center;flex-wrap:wrap;margin-bottom:20px}
    .pf-info{margin-top:30px;background:#0f0f13;padding:15px;border-radius:8px;font-size:.85em;color:#888;word-break:break-all}
    .pf-info strong{color:#ccc}
    table{width:100%;border-collapse:collapse;margin-top:10px}
    th,td{padding:10px;text-align:left;border-bottom:1px solid #2a2a35;font-size:.9em}
    th{color:#ffcc00}
    @media(max-width:600px){.card{width:46px;height:66px;margin-right:-18px}.card .rank{font-size:1.1em}.card .suit{font-size:1.1em}}
</style>
<?= cg_css() ?>
</head>
<body>
<?= cg_topbar($mode, eg_balance(eg_player(true), $mode)) ?>
<div class="container">
    <h1>Provably Fair Blackjack</h1>
    <div class="header-info">
        <span class="username">Player: <?= htmlspecialchars($user['username']) ?></span>
        <span>Balance: <span class="balance" id="balance"><?= number_format($user['balance'],2) ?></span> chips</span>
    </div>

    <div class="table">
        <div>
            <div class="zone-label">Dealer <span class="value-badge" id="dealer-value"></span></div>
            <div class="cards-row" id="dealer-cards"></div>
        </div>
        <div>
            <div class="zone-label">Your Hands</div>
            <div id="player-hands"></div>
        </div>
    </div>

    <div class="message" id="message">Place your bet and deal!</div>

    <div id="action-buttons">
        <button class="btn-action" id="btn-hit" onclick="doAction('hit')">HIT</button>
        <button class="btn-stand" id="btn-stand" onclick="doAction('stand')">STAND</button>
        <button id="btn-double" onclick="doAction('double')">DOUBLE</button>
        <button id="btn-split" onclick="doAction('split')">SPLIT</button>
    </div>

    <div class="controls" id="bet-controls">
        <label>Bet</label>
        <input type="number" id="bet" value="10" min="1" step="1">
        <button id="btn-deal" onclick="startGame()">DEAL</button>
    </div>

    <div class="pf-info">
        <h3>Provably Fair Info</h3>
        <?= cg_fair_html(eg_player(true)) ?>
    </div>

    <div class="history">
        <h2>Recent Hands</h2>
        <table>
            <thead><tr><th>Player</th><th>Bet</th><th>Win</th><th>Profit</th><th>Time</th></tr></thead>
            <tbody id="history-body"><?= build_history_html($recent) ?></tbody>
        </table>
    </div>
</div>

<script>
const SUITS = {s:'♠',h:'♥',d:'♦',c:'♣'};
let busy = false;

function cardHtml(card, hidden) {
    if (hidden) return '<div class="card back"></div>';
    const color = (card.suit==='h'||card.suit==='d')?'red':'black';
    return `<div class="card ${color}"><span class="rank">${card.rank}</span><span class="suit">${SUITS[card.suit]}</span></div>`;
}
function handValue(cards) {
    let total=0, aces=0;
    cards.forEach(c=>{
        if(c.rank==='A'){total+=11;aces++;}
        else if(['K','Q','J'].includes(c.rank)) total+=10;
        else total+=parseInt(c.rank);
    });
    while(total>21 && aces>0){total-=10;aces--;}
    return {total, soft:aces>0};
}
function resultBadge(result) {
    const map = {win:['WIN','result-win'],lose:['LOSE','result-lose'],push:['PUSH','result-push'],blackjack:['BLACKJACK','result-blackjack']};
    const m = map[result];
    return m ? `<span class="result-badge ${m[1]}">${m[0]}</span>` : '';
}

function renderState(d) {
    // Dealer
    const dc = document.getElementById('dealer-cards');
    dc.innerHTML = '';
    d.dealer_cards.forEach((c,i)=>{
        dc.innerHTML += cardHtml(c, d.dealer_hidden && i===1);
    });
    document.getElementById('dealer-value').textContent = d.dealer_hidden ? d.dealer_value+' + ?' : d.dealer_value;

    // Player hands
    const ph = document.getElementById('player-hands');
    ph.innerHTML = '';
    d.player_hands.forEach((hand, idx)=>{
        const isActive = (idx===d.active_hand && d.state==='player');
        let cardsHtml='';
        hand.cards.forEach(c=>{ cardsHtml += cardHtml(c,false); });
        const v = handValue(hand.cards);
        const badge = hand.result ? resultBadge(hand.result) : '';
        ph.innerHTML += `
            <div class="hand ${isActive?'active':''}">
                <div class="cards-row">${cardsHtml}</div>
                <div class="hand-info">
                    <span>${v.total}${v.soft?' (soft)':''}</span>
                    <span>Bet: ${hand.bet}</span>
                    ${badge}
                </div>
            </div>`;
    });

    // Balance
    document.getElementById('balance').textContent = d.balance.toFixed(2);

    // Buttons
    const inGame = (d.state==='player');
    document.getElementById('action-buttons').style.display = inGame?'flex':'none';
    document.getElementById('bet-controls').style.display = inGame?'none':'flex';
    if (inGame) {
        document.getElementById('btn-hit').disabled = !d.actions.hit;
        document.getElementById('btn-stand').disabled = !d.actions.stand;
        document.getElementById('btn-double').disabled = !d.actions.double;
        document.getElementById('btn-split').disabled = !d.actions.split;
    }

    if (d.message) {
        const m = document.getElementById('message');
        m.textContent = d.message;
        m.className = 'message ' + (d.profit>0?'text-green':(d.profit<0?'text-red':'text-gold'));
    }
    if (d.new_hash) document.getElementById('new-hash').textContent = d.new_hash;
    if (d.history_html) document.getElementById('history-body').innerHTML = d.history_html;
    if (d.done) {
        // allow new game after a moment
        setTimeout(()=>{ document.getElementById('message').textContent='Place your bet and deal!'; }, 3000);
    }
}

async function postAction(data) {
    busy = true;
    try {
        const fd = new FormData();
        for (const k in data) fd.append(k, data[k]);
        const resp = await fetch(window.location.href, {method:'POST', body:fd});
        const json = await resp.json();
        if (json.error) { alert(json.error); return; }
        renderState(json);
    } catch(e) { alert('Server error'); }
    finally { busy = false; }
}

function startGame() {
    if (busy) return;
    const bet = parseFloat(document.getElementById('bet').value);
    if (isNaN(bet)||bet<=0){alert('Enter a valid bet');return;}
    postAction({action:'start', bet:bet});
}
function doAction(a) {
    if (busy) return;
    postAction({action:a});
}

<?php if ($initial_state): ?>
renderState(<?= json_encode($initial_state) ?>);
<?php endif; ?>
</script>
<?= eg_panel('EVOTE WALLET', false) ?>
</body>
</html>