<?php
/* EVOTE mini-casino settings (every game file in this folder loads these) */
const CASINO_NAME          = 'EVOTE Casino';
const EG_GAME              = 'casino';          // ONE wallet for every game in this folder
const EG_TITLE             = CASINO_NAME;
const EVOTE_URL            = 'http://127.0.0.1/evote/index.php';   // server-side URL of the EVOTE index.php
const EG_DATA_DIR          = __DIR__ . '/casino-data';            // best: a folder outside the web root
const EG_CHIP_M            = 100;     // milli-weight per chip: 100 = 1 chip is 0.1 EVOTE weight
const EG_PRACTICE          = true;    // practice chips (free faucet, play money, never cashable): true / false
const EG_PRACTICE_START    = 1000;    // practice chips a new player starts with
const EG_PRACTICE_CLAIM    = 500;     // practice chips per faucet claim (in the wallet)
const EG_PRACTICE_COOLDOWN = 600;     // seconds between faucet claims
const EG_RETURN_IDLE_DAYS  = 30;      // real balances idle this many days go back to the player's deposit address (0 = off; cron: php index.php return-idle)
const CG_LOBBY             = 'index.php';
const DICE_EDGE            = 1.0;     // Classic Dice house edge in % (a win pays bet x (100 - edge) / target)
