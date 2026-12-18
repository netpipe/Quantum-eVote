<?php
declare(strict_types=1);
/* =====================================================================
   Slots for EVOTE coins (real) + optional practice chips
   provably fair (HMAC-SHA256 seed stream, checkable in the wallet), per-site bankroll, admin at ?admin
   Needs evote-games.php and casino-common.php in the same folder.
   ===================================================================== */
const EG_GAME              = 'slot';
const EG_TITLE             = 'Slots';
const EVOTE_URL            = 'http://127.0.0.1/evote/index.php';   // server-side URL of the EVOTE index.php
const EG_DATA_DIR          = __DIR__ . '/slot-data';            // best: a folder outside the web root
const EG_CHIP_M            = 100;     // milli-weight per chip: 100 = 1 chip is 0.1 EVOTE weight
const EG_PRACTICE          = true;    // practice chips (free faucet, play money, never cashable): true / false
const EG_PRACTICE_START    = 1000;    // practice chips a new player starts with
const EG_PRACTICE_CLAIM    = 500;     // practice chips per faucet claim (in the wallet)
const EG_PRACTICE_COOLDOWN = 600;     // seconds between faucet claims
const EG_RETURN_IDLE_DAYS  = 30;      // real balances idle this many days go back to the player's deposit address (0 = off; cron: php index.php return-idle)
require __DIR__ . '/casino-common.php';
/* ---------------- slots: 5 reels of 8 symbols, 7 = coin ---------------- */
$SYMBOLS = [1 => "🍎", 2 => "🍌", 3 => "🍒", 4 => "🍇", 5 => "🍓", 6 => "🍊", 7 => "7️⃣", 8 => "🍑"];
$MULTS = [1000, 150, 70, 10, 7, 2.5, 1.1, 0];          // your table: 5 coins, 5 of a kind, 4 coins, 4 of a kind, 3, 2, 1 coin, nothing
function slot_win_index(array $reels): int {         // your rules, unchanged
    $coins = count(array_filter($reels, fn($r) => $r == 7));
    if ($coins == 5) return 0;
    if (count(array_unique($reels)) == 1) return 1;
    if ($coins == 4) return 2;
    foreach (array_count_values($reels) as $n) if ($n >= 4) return 3;
    if ($coins == 3) return 4;
    if ($coins == 2) return 5;
    if ($coins == 1) return 6;
    return 7;
}
$mode = eg_mode();
$player = eg_player(true);
if (cg_action() === 'spin') {
    $bet = cg_bet_m($_POST['bet'] ?? '');
    if ($bet < 1) cg_err('Invalid bet amount');
    try {
        $r = eg_play($mode, $bet, (int)floor($bet * max($MULTS)), function (EgFair $f) use ($bet, $MULTS, $SYMBOLS) {
            $reels = []; for ($i = 0; $i < 5; $i++) $reels[] = $f->int(8) + 1;     // each reel: one of the 8 symbols, all equally likely
            $wi = slot_win_index($reels);
            return ['payout' => (int)floor($bet * $MULTS[$wi]), 'result' => implode('', array_map(fn($x) => $SYMBOLS[$x], $reels)) . ' x' . $MULTS[$wi],
                    'reels' => array_map(fn($x) => $SYMBOLS[$x], $reels), 'mult' => $MULTS[$wi]];
        });
    } catch (EgError $e) { cg_err(cg_mode_err($mode, $e->getMessage())); }
    cg_log($player['id'], $mode, $bet, $r['payout']);
    cg_out(['reels' => $r['reels'], 'multiplier' => $r['mult'], 'win' => cg_chips($r['payout']), 'profit' => cg_chips($r['payout'] - $bet)] + cg_after($mode, $r['nonce']));
}
$user = cg_user($mode);
function build_history_html($unused = null) { return cg_history_html(eg_mode()); }
$recent_spins = null;

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Provably Fair Fake Slots</title>
    <style>
        body { font-family: 'Segoe UI', sans-serif; background: #0f0f13; color: #e0e0e0; display: flex; flex-direction: column; align-items: center; margin: 0; padding: 20px; }
        .container { max-width: 1000px; width: 100%; background: #1a1a24; padding: 30px; border-radius: 15px; box-shadow: 0 10px 30px rgba(0,0,0,0.5); border: 1px solid #2a2a35; }
        h1 { text-align: center; color: #ffcc00; text-shadow: 0 0 10px rgba(255,204,0,0.5); margin-top: 0; }
        .header-info { display: flex; justify-content: space-between; margin-bottom: 20px; font-size: 1.1em; flex-wrap: wrap;}
        .balance { color: #00ff00; font-weight: bold; font-size: 1.3em; }
        .username { color: #00ccff; }
        .slot-machine { display: flex; justify-content: center; gap: 10px; margin: 40px 0; }
        .reel { width: 100px; height: 100px; background: #000; border: 4px solid #ffcc00; border-radius: 10px; display: flex; align-items: center; justify-content: center; font-size: 3.5em; box-shadow: inset 0 0 20px rgba(255,204,0,0.3); transition: all 0.3s ease; }
        .reel.spinning { animation: spin 0.1s linear infinite; }
        @keyframes spin { 0% { transform: translateY(-10px); opacity: 0.5; } 100% { transform: translateY(10px); opacity: 1; } }
        .controls { display: flex; flex-direction: column; gap: 15px; align-items: center; }
        .bet-container { display: flex; gap: 10px; align-items: center; }
        input[type="number"] { padding: 10px; font-size: 1.2em; background: #0f0f13; color: white; border: 1px solid #444; border-radius: 5px; width: 100px; text-align: center; }
        button { padding: 15px 40px; font-size: 1.5em; background: linear-gradient(45deg, #ff0055, #ffcc00); color: black; border: none; border-radius: 50px; cursor: pointer; font-weight: bold; box-shadow: 0 4px 15px rgba(255,0,85,0.4); transition: transform 0.1s; }
        button:active { transform: scale(0.95); }
        button:disabled { opacity: 0.5; cursor: not-allowed; }
        .message { text-align: center; font-size: 1.5em; font-weight: bold; height: 40px; margin: 10px 0; }
        .win { color: #00ff00; text-shadow: 0 0 10px #00ff00; }
        .lose { color: #ff4444; }
        .pf-info { margin-top: 30px; background: #0f0f13; padding: 15px; border-radius: 8px; font-size: 0.85em; color: #888; word-break: break-all; }
        .pf-info strong { color: #ccc; }
        .history { margin-top: 30px; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th, td { padding: 10px; text-align: left; border-bottom: 1px solid #2a2a35; }
        th { color: #ffcc00; }
        .text-green { color: #00ff00; font-weight: bold; }
        .text-red { color: #ff4444; font-weight: bold; }
        .text-gold { color: #ffcc00; font-weight: bold; }
        .paytable { margin-top: 30px; background: #0f0f13; padding: 15px; border-radius: 8px; font-size: 0.9em;}
        .paytable h3 { color: #ffcc00; margin-top: 0;}
        .paytable-grid { width: 100%; margin-bottom: 10px; }
        .paytable-grid td { padding: 5px; border: none; border-bottom: 1px solid #222;}
        .small { font-size: 0.8em; color: #666; font-style: italic; }
    </style>
<?= cg_css() ?>
</head>
<body>
<?= cg_topbar($mode, eg_balance(eg_player(true), $mode)) ?>
<div class="container">
    <h1>Provably Fair Fake Slots</h1>
    <div class="header-info">
        <span class="username">Player: <?= htmlspecialchars($user['username']) ?></span>
        <span>Balance: <span class="balance" id="balance"><?= number_format($user['balance'], 2) ?></span> chips</span>
    </div>
    
    <div class="slot-machine">
        <div class="reel" id="reel-0">❔</div>
        <div class="reel" id="reel-1">❔</div>
        <div class="reel" id="reel-2">❔</div>
        <div class="reel" id="reel-3">❔</div>
        <div class="reel" id="reel-4">❔</div>
    </div>
    
    <div class="message" id="message">Place your bet and spin!</div>
    
    <div class="controls">
        <div class="bet-container">
            <label>Bet:</label>
            <input type="number" id="bet" value="10" min="1" step="1">
        </div>
        <button id="btn-spin">SPIN</button>
    </div>

    <div class="paytable">
        <h3>🎰 Payout Chart (Based on 10 Credit Bet)</h3>
        <table class="paytable-grid">
            <tr><td>7️⃣7️⃣7️⃣7️⃣7️⃣</td><td class="text-gold">10,000</td><td>🍎🍎🍎🍎🍎 (5 Kind)</td><td class="text-gold">1,500</td></tr>
            <tr><td>7️⃣7️⃣7️⃣7️⃣ Any</td><td>700</td><td>🍎🍎🍎🍎 Any (4 Kind)</td><td>100</td></tr>
            <tr><td>7️⃣7️⃣7️⃣ Any Any</td><td>70</td><td colspan="2"></td></tr>
            <tr><td>7️⃣7️⃣ Any Any Any</td><td>25</td><td colspan="2"></td></tr>
            <tr><td>7️⃣ Any Any Any Any</td><td>11</td><td colspan="2"></td></tr>
        </table>
        <p class="small">*Payouts scale linearly with your bet. (e.g. Bet 1 credit = 1/10th the payout)</p>
    </div>
    
    <div class="pf-info">
        <h3>Provably Fair Info</h3>
        <?= cg_fair_html(eg_player(true)) ?>
    </div>

    <div class="history">
        <h2>Recent Winners & Losers</h2>
        <table>
            <thead>
                <tr><th>Player</th><th>Bet</th><th>Win</th><th>Profit</th><th>Time</th></tr>
            </thead>
            <tbody id="history-body">
                <?= build_history_html($recent_spins) ?>
            </tbody>
        </table>
    </div>
</div>

<script>
const btnSpin = document.getElementById('btn-spin');
const inputBet = document.getElementById('bet');
const reels = [
    document.getElementById('reel-0'), document.getElementById('reel-1'), document.getElementById('reel-2'),
    document.getElementById('reel-3'), document.getElementById('reel-4')
];
const msg = document.getElementById('message');
const balanceEl = document.getElementById('balance');
const newHashEl = document.getElementById('new-hash');
const nonceEl = document.getElementById('next-nonce');
const historyBody = document.getElementById('history-body');

btnSpin.addEventListener('click', async () => {
    const bet = parseFloat(inputBet.value);
    if (isNaN(bet) || bet <= 0) {
        alert('Please enter a valid bet amount.');
        return;
    }
    
    btnSpin.disabled = true;
    msg.textContent = 'Spinning...';
    msg.className = 'message';
    reels.forEach(r => r.classList.add('spinning'));
    
    await new Promise(r => setTimeout(r, 1000)); // Visual delay
    
    try {
        const formData = new FormData();
        formData.append('action', 'spin');
        formData.append('bet', bet);
        
        const response = await fetch(window.location.href, { method: 'POST', body: formData });
        const data = await response.json();
        
        if (data.error) {
            msg.textContent = data.error;
            msg.className = 'message text-red';
        } else {
            reels.forEach((r, i) => {
                r.classList.remove('spinning');
                r.textContent = data.reels[i];
            });
            
            if (data.multiplier > 0) {
                msg.textContent = `WIN! ${data.multiplier}x (+${data.profit.toFixed(2)})`;
                msg.className = 'message win';
            } else {
                msg.textContent = `LOSE (-${bet.toFixed(2)})`;
                msg.className = 'message lose';
            }
            
            balanceEl.textContent = data.balance.toFixed(2);
            newHashEl.textContent = data.new_hash;
            nonceEl.textContent = data.nonce + 1;
            
            // Update table dynamically!
            historyBody.innerHTML = data.history_html;
        }
    } catch (e) {
        msg.textContent = 'Error contacting server.';
        msg.className = 'message text-red';
    } finally {
        btnSpin.disabled = false;
    }
});
</script>
<?= eg_panel('EVOTE WALLET', false) ?>
</body>
</html>