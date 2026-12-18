<?php
declare(strict_types=1);
/* =====================================================================
   Classic Slots for EVOTE coins (real) + optional practice chips
   provably fair (HMAC-SHA256 seed stream, checkable in the wallet), per-site bankroll, admin at ?admin
   Needs evote-games.php and casino-common.php in the same folder.
   ===================================================================== */
const EG_GAME              = 'slot';
const EG_TITLE             = 'Classic Slots';
const EVOTE_URL            = 'http://127.0.0.1/evote/index.php';   // server-side URL of the EVOTE index.php
const EG_DATA_DIR          = __DIR__ . '/slot-data';            // best: a folder outside the web root
const EG_CHIP_M            = 100;     // milli-weight per chip: 100 = 1 chip is 0.1 EVOTE weight
const EG_PRACTICE          = true;    // practice chips (free faucet, play money, never cashable): true / false
const EG_PRACTICE_START    = 1000;    // practice chips a new player starts with
const EG_PRACTICE_CLAIM    = 500;     // practice chips per faucet claim (in the wallet)
const EG_PRACTICE_COOLDOWN = 600;     // seconds between faucet claims
const EG_RETURN_IDLE_DAYS  = 30;      // real balances idle this many days go back to the player's deposit address (0 = off; cron: php index.php return-idle)
require __DIR__ . '/casino-common.php';
/* ---------------- slots (classic): 3 weighted reels, three of a kind pays ---------------- */
$SYMBOLS = ['🍒' => 500, '🍋' => 200, '🍊' => 120, '🍇' => 80, '🍉' => 50, '⭐' => 30, '💎' => 15, '7️⃣' => 5];   // your odds, per 1000
$PAYOUTS = ['🍒' => 6, '🍋' => 10, '🍊' => 30, '🍇' => 80, '🍉' => 200, '⭐' => 500, '💎' => 2000, '7️⃣' => 10000];
$mode = eg_mode();
$player = eg_player(true);
if (cg_action() === 'spin') {
    $bet = cg_bet_m($_POST['bet'] ?? '');
    if ($bet < 1) cg_err('Invalid bet amount');
    try {
        $r = eg_play($mode, $bet, (int)floor($bet * max($PAYOUTS)), function (EgFair $f) use ($bet, $SYMBOLS, $PAYOUTS) {
            $reels = [];
            for ($i = 0; $i < 3; $i++) {
                $v = $f->int(1000); $cum = 0;
                foreach ($SYMBOLS as $sym => $w) { $cum += $w; if ($v < $cum) { $reels[] = $sym; break; } }
            }
            $mult = ($reels[0] === $reels[1] && $reels[1] === $reels[2]) ? $PAYOUTS[$reels[0]] : 0;
            return ['payout' => (int)floor($bet * $mult), 'result' => implode('', $reels) . ' x' . $mult, 'reels' => $reels, 'mult' => $mult];
        });
    } catch (EgError $e) { cg_err(cg_mode_err($mode, $e->getMessage())); }
    cg_log($player['id'], $mode, $bet, $r['payout']);
    cg_out(['reels' => $r['reels'], 'multiplier' => $r['mult'], 'win' => cg_chips($r['payout']), 'profit' => cg_chips($r['payout'] - $bet)] + cg_after($mode, $r['nonce']));
}
$user = cg_user($mode);
$recent_spins = cg_history($mode);          // this page lists them itself

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Provably Fair Fake Slots</title>
    <style>
        body { font-family: 'Segoe UI', sans-serif; background: #0f0f13; color: #e0e0e0; display: flex; flex-direction: column; align-items: center; margin: 0; padding: 20px; }
        .container { max-width: 800px; width: 100%; background: #1a1a24; padding: 30px; border-radius: 15px; box-shadow: 0 10px 30px rgba(0,0,0,0.5); border: 1px solid #2a2a35; }
        h1 { text-align: center; color: #ffcc00; text-shadow: 0 0 10px rgba(255,204,0,0.5); margin-top: 0; }
        .header-info { display: flex; justify-content: space-between; margin-bottom: 20px; font-size: 1.1em; flex-wrap: wrap;}
        .balance { color: #00ff00; font-weight: bold; font-size: 1.3em; }
        .username { color: #00ccff; }
        .slot-machine { display: flex; justify-content: center; gap: 15px; margin: 40px 0; }
        .reel { width: 120px; height: 120px; background: #000; border: 4px solid #ffcc00; border-radius: 10px; display: flex; align-items: center; justify-content: center; font-size: 4em; box-shadow: inset 0 0 20px rgba(255,204,0,0.3); transition: all 0.3s ease; }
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
    </div>
    
    <div class="message" id="message">Place your bet and spin!</div>
    
    <div class="controls">
        <div class="bet-container">
            <label>Bet:</label>
            <input type="number" id="bet" value="10" min="1" step="1">
        </div>
        <button id="btn-spin">SPIN</button>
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
            <tbody>
                <?php foreach ($recent_spins as $spin): ?>
                    <tr>
                        <td><?= htmlspecialchars($spin['username']) ?></td>
                        <td><?= number_format($spin['bet'], 2) ?></td>
                        <td><?= number_format($spin['win'], 2) ?></td>
                        <td class="<?= $spin['profit'] >= 0 ? 'text-green' : 'text-red' ?>">
                            <?= $spin['profit'] >= 0 ? '+' : '' ?><?= number_format($spin['profit'], 2) ?>
                        </td>
                        <td><?= date('H:i:s', $spin['timestamp']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
const btnSpin = document.getElementById('btn-spin');
const inputBet = document.getElementById('bet');
const reels = [document.getElementById('reel-0'), document.getElementById('reel-1'), document.getElementById('reel-2')];
const msg = document.getElementById('message');
const balanceEl = document.getElementById('balance');
const newHashEl = document.getElementById('new-hash');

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
    
    await new Promise(r => setTimeout(r, 800)); // Visual delay
    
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