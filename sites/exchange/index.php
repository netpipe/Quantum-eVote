<?php
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');      // never show errors (paths, SQL) to visitors; they go to the PHP error log
ini_set('log_errors', '1');

/*
    EVOTE EXCHANGE - single-file PHP + SQLite exchange where every market is priced in EVOTE
    Features:
    - User login/register, login attempt limiter, admin panel (first admin created on first visit)
    - EVOTE deposits (voucher / signed transfer lines to the site address) and withdrawals (whole
      coins to any EVOTE address), signed by the site wallet - via evote-games.php (shared layer)
    - Coin listings by the admin (site tokens), limit orders + matching, priced in EVOTE
    - Trade bot that quotes each coin; it trades only with EVOTE the admin funds it with from the
      house bankroll (it can never create EVOTE)
    - Site wallet / bankroll / pause: ?admin  (separate password)
    - CLI bot runner: php index.php bot --loop --sleep=15
*/

/* ---------------- EVOTE settings ---------------- */
const EG_GAME             = 'exchange';
const EG_TITLE            = 'EVOTE Exchange';
const EVOTE_URL           = 'http://127.0.0.1/evote/index.php';   // server-side URL of the EVOTE index.php
const EG_DATA_DIR         = __DIR__ . '/exchange-data';           // best: a folder outside the web root
const EG_PRACTICE         = false;   // the exchange has accounts and real EVOTE only
const EG_RETURN_IDLE_DAYS = 0;       // not used here (accounts have passwords, no recovery keys)
require __DIR__ . '/evote-games.php';

define('QUOTE_ASSET', 'EVOTE');      // every market is priced in EVOTE (weight)

define('BOT_EMAIL', 'bot@exchange.local');

define('LOGIN_MAX_ATTEMPTS', 5);
define('LOGIN_WINDOW_MINUTES', 15);

define('BOT_BUY_QUOTE', 50.0);     // max EVOTE the bot puts on its bid per coin (from its funded budget)
define('BOT_SELL_BASE', 1000.0);   // coin amount the bot offers per coin (site tokens, minted by the bot)

/* Everything users (and the bot's budget) hold in EVOTE is owed - only the rest is free bankroll. */
eg_add_liability(function (): int {
    $s = (float)eg_db()->query("SELECT COALESCE(SUM(available + reserved), 0) FROM balances WHERE asset = 'EVOTE'")->fetchColumn();
    return (int)ceil($s * EG_M - 1e-6);
});
eg_route();                          // site wallet / bankroll admin (?admin) - after the hook above

/*
    ------------------------------------------------------------
    DB helpers
    ------------------------------------------------------------
*/

function q(PDO $pdo, string $sql, array $params = []): PDOStatement
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

function fetch_one(PDO $pdo, string $sql, array $params = []): ?array
{
    $row = q($pdo, $sql, $params)->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

function fetch_all(PDO $pdo, string $sql, array $params = []): array
{
    return q($pdo, $sql, $params)->fetchAll(PDO::FETCH_ASSOC);
}

function val(PDO $pdo, string $sql, array $params = [])
{
    return q($pdo, $sql, $params)->fetchColumn();
}

function h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function num($value, int $decimals = 8): string
{
    return number_format((float)$value, $decimals);
}

/*
    ------------------------------------------------------------
    Database init
    ------------------------------------------------------------
*/

function initDb(): PDO
{
    $pdo = eg_db();                  // one database in EG_DATA_DIR (protected folder), shared with the wallet layer

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            email TEXT UNIQUE NOT NULL,
            password_hash TEXT NOT NULL,
            is_admin INTEGER NOT NULL DEFAULT 0,
            is_bot INTEGER NOT NULL DEFAULT 0,
            failed_logins INTEGER NOT NULL DEFAULT 0,
            locked_until TEXT,
            created_at TEXT NOT NULL DEFAULT (datetime('now'))
        );
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS login_attempts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            email TEXT NOT NULL,
            attempt_key TEXT NOT NULL,
            attempted_at TEXT NOT NULL DEFAULT (datetime('now'))
        );
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS coins (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            symbol TEXT UNIQUE NOT NULL,
            name TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'active',
            initial_price REAL NOT NULL DEFAULT 0,
            last_price REAL,
            bot_enabled INTEGER NOT NULL DEFAULT 1,
            bot_spread_pct REAL NOT NULL DEFAULT 2.0,
            created_at TEXT NOT NULL DEFAULT (datetime('now'))
        );
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS balances (
            user_id INTEGER NOT NULL,
            asset TEXT NOT NULL,
            available REAL NOT NULL DEFAULT 0,
            reserved REAL NOT NULL DEFAULT 0,
            PRIMARY KEY (user_id, asset)
        );
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS orders (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            coin_id INTEGER NOT NULL,
            side TEXT NOT NULL CHECK(side IN ('buy','sell')),
            amount REAL NOT NULL,
            price REAL NOT NULL,
            filled REAL NOT NULL DEFAULT 0,
            status TEXT NOT NULL DEFAULT 'open',
            is_bot INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT (datetime('now'))
        );
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS trades (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            coin_id INTEGER NOT NULL,
            buy_order_id INTEGER,
            sell_order_id INTEGER,
            amount REAL NOT NULL,
            price REAL NOT NULL,
            is_bot INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT (datetime('now'))
        );
    ");

    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_orders_book ON orders (coin_id, side, status, price);");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_orders_user ON orders (user_id, status);");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_trades_coin ON trades (coin_id, id);");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_login_attempts_key ON login_attempts (attempt_key, attempted_at);");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_login_attempts_email ON login_attempts (email);");

    $cols = array_column(fetch_all($pdo, 'PRAGMA table_info(users)'), 'name');
    if (!in_array('evote_addr', $cols, true)) {
        $pdo->exec("ALTER TABLE users ADD COLUMN evote_addr TEXT NOT NULL DEFAULT ''");   // last EVOTE address seen for the user
    }

    return $pdo;
}

function ensureSeed(PDO $pdo): void
{
    // No built-in admin (there used to be admin@example.com / Admin123! with 1,000,000 free credits):
    // the first admin account is created on the setup page while no admin exists.
    ensureBotUser($pdo);
}

function hasAdmin(PDO $pdo): bool
{
    return (int)val($pdo, "SELECT COUNT(*) FROM users WHERE is_admin = 1") > 0;
}

function evoteFmt($value): string
{
    return eg_fmt((int)floor((float)$value * EG_M + 1e-6));
}

function ensureBotUser(PDO $pdo): int
{
    $bot = fetch_one($pdo, "SELECT id FROM users WHERE email = ?", [BOT_EMAIL]);

    if ($bot) {
        return (int)$bot['id'];
    }

    q(
        $pdo,
        "INSERT INTO users (email, password_hash, is_bot) VALUES (?, ?, 1)",
        [BOT_EMAIL, password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT)]
    );

    return (int)$pdo->lastInsertId();
}

/*
    ------------------------------------------------------------
    Session / CSRF / flash / auth helpers
    ------------------------------------------------------------
*/

function csrfToken(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf'];
}

function csrfField(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '">';
}

function verifyCsrf(): void
{
    $sent = $_POST['csrf'] ?? '';
    if (!hash_equals($_SESSION['csrf'] ?? '', $sent)) {
        http_response_code(419);
        exit('Invalid CSRF token.');
    }
}

function setFlash(string $type, string $message): void
{
    $_SESSION['flash'] = [$type, $message];
}

function renderFlash(): string
{
    if (empty($_SESSION['flash'])) {
        return '';
    }

    [$type, $message] = $_SESSION['flash'];
    unset($_SESSION['flash']);

    $class = $type === 'success' ? 'success' : 'error';

    return '<div class="flash ' . h($class) . '">' . h($message) . '</div>';
}

function redirect(string $page, array $query = []): void
{
    $url = '?page=' . urlencode($page);

    if ($query) {
        $url .= '&' . http_build_query($query);
    }

    header('Location: ' . $url);
    exit;
}

function currentUser(PDO $pdo): ?array
{
    if (empty($_SESSION['user_id'])) {
        return null;
    }

    $user = fetch_one($pdo, "SELECT * FROM users WHERE id = ?", [(int)$_SESSION['user_id']]);

    if (!$user) {
        unset($_SESSION['user_id']);
        return null;
    }

    return $user;
}

function requireUser(PDO $pdo): array
{
    $user = currentUser($pdo);

    if (!$user) {
        setFlash('error', 'Please login first.');
        redirect('login');
    }

    return $user;
}

function requireAdmin(PDO $pdo): array
{
    $user = requireUser($pdo);

    if (!(int)$user['is_admin']) {
        setFlash('error', 'Admin access required.');
        redirect('market');
    }

    return $user;
}

/*
    ------------------------------------------------------------
    Login attempt limiter
    ------------------------------------------------------------
*/

function loginKey(string $email): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'cli';
    return hash('sha256', strtolower(trim($email)) . '|' . $ip);
}

function loginBlocked(PDO $pdo, string $email): bool
{
    $email = strtolower(trim($email));

    $locked = (int)val(
        $pdo,
        "SELECT COUNT(*) FROM users WHERE email = ? AND locked_until IS NOT NULL AND locked_until > datetime('now')",
        [$email]
    );

    if ($locked > 0) {
        return true;
    }

    $key = loginKey($email);

    $count = (int)val(
        $pdo,
        "SELECT COUNT(*) FROM login_attempts WHERE attempt_key = ? AND attempted_at > datetime('now', ?)",
        [$key, '-' . LOGIN_WINDOW_MINUTES . ' minutes']
    );

    return $count >= LOGIN_MAX_ATTEMPTS;
}

function recordLoginAttempt(PDO $pdo, string $email): void
{
    $email = strtolower(trim($email));
    $key = loginKey($email);

    q(
        $pdo,
        "INSERT INTO login_attempts (email, attempt_key, attempted_at) VALUES (?, ?, datetime('now'))",
        [$email, $key]
    );

    q(
        $pdo,
        "UPDATE users SET failed_logins = failed_logins + 1 WHERE email = ?",
        [$email]
    );

    q(
        $pdo,
        "UPDATE users
         SET locked_until = datetime('now', ?)
         WHERE email = ? AND failed_logins >= ?",
        ['+' . LOGIN_WINDOW_MINUTES . ' minutes', $email, LOGIN_MAX_ATTEMPTS]
    );
}

function clearLoginAttempts(PDO $pdo, string $email): void
{
    $email = strtolower(trim($email));

    q($pdo, "DELETE FROM login_attempts WHERE email = ?", [$email]);
    q($pdo, "UPDATE users SET failed_logins = 0, locked_until = NULL WHERE email = ?", [$email]);
}

/*
    ------------------------------------------------------------
    Balance helpers
    ------------------------------------------------------------
*/

function ensureBalance(PDO $pdo, int $userId, string $asset): void
{
    q(
        $pdo,
        "INSERT OR IGNORE INTO balances (user_id, asset, available, reserved) VALUES (?, ?, 0, 0)",
        [$userId, $asset]
    );
}

function creditBalance(PDO $pdo, int $userId, string $asset, float $amount): void
{
    if ($amount <= 0) {
        return;
    }

    ensureBalance($pdo, $userId, $asset);

    q(
        $pdo,
        "UPDATE balances SET available = available + ? WHERE user_id = ? AND asset = ?",
        [$amount, $userId, $asset]
    );
}

function reserveBalance(PDO $pdo, int $userId, string $asset, float $amount): bool
{
    if ($amount <= 0) {
        return false;
    }

    ensureBalance($pdo, $userId, $asset);

    $stmt = q(
        $pdo,
        "UPDATE balances
         SET available = available - ?, reserved = reserved + ?
         WHERE user_id = ? AND asset = ? AND available >= ?",
        [$amount, $amount, $userId, $asset, $amount]
    );

    return $stmt->rowCount() > 0;
}

function adjustBalance(PDO $pdo, int $userId, string $asset, float $availableDelta, float $reservedDelta): void
{
    ensureBalance($pdo, $userId, $asset);

    q(
        $pdo,
        "UPDATE balances
         SET available = available + ?, reserved = reserved + ?
         WHERE user_id = ? AND asset = ?",
        [$availableDelta, $reservedDelta, $userId, $asset]
    );

    $bal = fetch_one(
        $pdo,
        "SELECT available, reserved FROM balances WHERE user_id = ? AND asset = ?",
        [$userId, $asset]
    );

    if ($bal && ($bal['available'] < -0.000001 || $bal['reserved'] < -0.000001)) {
        throw new RuntimeException("Balance integrity failed for {$asset}.");
    }

    if ($bal && $bal['available'] < 0) {
        q($pdo, "UPDATE balances SET available = 0 WHERE user_id = ? AND asset = ?", [$userId, $asset]);
    }

    if ($bal && $bal['reserved'] < 0) {
        q($pdo, "UPDATE balances SET reserved = 0 WHERE user_id = ? AND asset = ?", [$userId, $asset]);
    }
}

/*
    ------------------------------------------------------------
    Matching engine
    ------------------------------------------------------------
*/

function placeOrder(
    PDO $pdo,
    int $userId,
    int $coinId,
    string $side,
    float $amount,
    float $price,
    bool $isBot = false
): int {
    $side = strtolower($side);

    if (!in_array($side, ['buy', 'sell'], true)) {
        throw new RuntimeException('Invalid side.');
    }

    if ($amount <= 0) {
        throw new RuntimeException('Amount must be greater than zero.');
    }

    if ($price <= 0) {
        throw new RuntimeException('Price must be greater than zero.');
    }

    $coin = fetch_one($pdo, "SELECT * FROM coins WHERE id = ? AND status = 'active'", [$coinId]);

    if (!$coin) {
        throw new RuntimeException('Coin not found or inactive.');
    }

    if (eg_setting('paused') === '1') {
        throw new RuntimeException('Trading is paused by the admin (withdrawals still work).');
    }

    $pdo->beginTransaction();

    try {
        if ($side === 'buy') {
            $cost = $amount * $price;
            ensureBalance($pdo, $userId, QUOTE_ASSET);

            if (!reserveBalance($pdo, $userId, QUOTE_ASSET, $cost)) {
                throw new RuntimeException('Insufficient ' . QUOTE_ASSET . ' balance.');
            }
        } else {
            ensureBalance($pdo, $userId, $coin['symbol']);

            if (!reserveBalance($pdo, $userId, $coin['symbol'], $amount)) {
                throw new RuntimeException('Insufficient ' . $coin['symbol'] . ' balance.');
            }
        }

        q(
            $pdo,
            "INSERT INTO orders (user_id, coin_id, side, amount, price, filled, status, is_bot)
             VALUES (?, ?, ?, ?, ?, 0, 'open', ?)",
            [$userId, $coinId, $side, $amount, $price, $isBot ? 1 : 0]
        );

        $orderId = (int)$pdo->lastInsertId();

        matchOrder($pdo, $orderId);

        $pdo->commit();

        return $orderId;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $e;
    }
}

function matchOrder(PDO $pdo, int $orderId): void
{
    while (true) {
        $order = fetch_one($pdo, "SELECT * FROM orders WHERE id = ?", [$orderId]);

        if (!$order || !in_array($order['status'], ['open', 'partial'], true)) {
            break;
        }

        $remaining = (float)$order['amount'] - (float)$order['filled'];

        if ($remaining <= 0.000000001) {
            break;
        }

        if ($order['side'] === 'buy') {
            $counter = fetch_one(
                $pdo,
                "SELECT *
                 FROM orders
                 WHERE coin_id = ?
                   AND side = 'sell'
                   AND status IN ('open','partial')
                   AND price <= ?
                 ORDER BY price ASC, created_at ASC, id ASC
                 LIMIT 1",
                [$order['coin_id'], $order['price']]
            );
        } else {
            $counter = fetch_one(
                $pdo,
                "SELECT *
                 FROM orders
                 WHERE coin_id = ?
                   AND side = 'buy'
                   AND status IN ('open','partial')
                   AND price >= ?
                 ORDER BY price DESC, created_at ASC, id ASC
                 LIMIT 1",
                [$order['coin_id'], $order['price']]
            );
        }

        if (!$counter) {
            break;
        }

        $counterRemaining = (float)$counter['amount'] - (float)$counter['filled'];
        $fillAmount = min($remaining, $counterRemaining);

        if ($fillAmount <= 0.000000001) {
            break;
        }

        $fillPrice = (float)$counter['price'];

        $buyOrderId = $order['side'] === 'buy' ? (int)$order['id'] : (int)$counter['id'];
        $sellOrderId = $order['side'] === 'sell' ? (int)$order['id'] : (int)$counter['id'];

        applyFill($pdo, $buyOrderId, $sellOrderId, $fillAmount, $fillPrice);

        updateOrderFill($pdo, $buyOrderId, $fillAmount);
        updateOrderFill($pdo, $sellOrderId, $fillAmount);

        q(
            $pdo,
            "UPDATE coins SET last_price = ? WHERE id = ?",
            [$fillPrice, $order['coin_id']]
        );
    }
}

function applyFill(PDO $pdo, int $buyOrderId, int $sellOrderId, float $amount, float $price): void
{
    $buy = fetch_one($pdo, "SELECT * FROM orders WHERE id = ?", [$buyOrderId]);
    $sell = fetch_one($pdo, "SELECT * FROM orders WHERE id = ?", [$sellOrderId]);

    if (!$buy || !$sell) {
        return;
    }

    $coin = fetch_one($pdo, "SELECT symbol FROM coins WHERE id = ?", [$buy['coin_id']]);

    if (!$coin) {
        return;
    }

    $cost = $amount * $price;

    // Buyer spends reserved quote, receives base coin.
    adjustBalance($pdo, (int)$buy['user_id'], QUOTE_ASSET, 0.0, -$cost);
    adjustBalance($pdo, (int)$buy['user_id'], $coin['symbol'], $amount, 0.0);

    // Seller spends reserved base coin, receives quote.
    adjustBalance($pdo, (int)$sell['user_id'], $coin['symbol'], 0.0, -$amount);
    adjustBalance($pdo, (int)$sell['user_id'], QUOTE_ASSET, $cost, 0.0);

    $isBot = ((int)$buy['is_bot'] || (int)$sell['is_bot']) ? 1 : 0;

    q(
        $pdo,
        "INSERT INTO trades (coin_id, buy_order_id, sell_order_id, amount, price, is_bot)
         VALUES (?, ?, ?, ?, ?, ?)",
        [(int)$buy['coin_id'], $buyOrderId, $sellOrderId, $amount, $price, $isBot]
    );
}

function updateOrderFill(PDO $pdo, int $orderId, float $amount): void
{
    $order = fetch_one($pdo, "SELECT * FROM orders WHERE id = ?", [$orderId]);

    if (!$order) {
        return;
    }

    $newFilled = (float)$order['filled'] + $amount;
    $status = ($newFilled >= (float)$order['amount'] - 0.000000001) ? 'filled' : 'partial';

    q(
        $pdo,
        "UPDATE orders SET filled = ?, status = ? WHERE id = ?",
        [$newFilled, $status, $orderId]
    );

    if ($status === 'filled' && $order['side'] === 'buy') {
        releaseBuyLeftover($pdo, $orderId);
    }
}

function releaseBuyLeftover(PDO $pdo, int $buyOrderId): void
{
    $order = fetch_one($pdo, "SELECT * FROM orders WHERE id = ?", [$buyOrderId]);

    if (!$order || $order['side'] !== 'buy') {
        return;
    }

    $filledCost = (float)val(
        $pdo,
        "SELECT COALESCE(SUM(amount * price), 0) FROM trades WHERE buy_order_id = ?",
        [$buyOrderId]
    );

    $originalCost = (float)$order['amount'] * (float)$order['price'];
    $leftover = $originalCost - $filledCost;

    if ($leftover > 0.000000001) {
        adjustBalance($pdo, (int)$order['user_id'], QUOTE_ASSET, $leftover, -$leftover);
    }
}

function cancelOrder(PDO $pdo, int $orderId, int $userId, bool $isAdmin = false): void
{
    $order = fetch_one($pdo, "SELECT * FROM orders WHERE id = ?", [$orderId]);

    if (!$order) {
        return;
    }

    if (!$isAdmin && (int)$order['user_id'] !== $userId) {
        throw new RuntimeException('Not your order.');
    }

    if (!in_array($order['status'], ['open', 'partial'], true)) {
        return;
    }

    $coin = fetch_one($pdo, "SELECT symbol FROM coins WHERE id = ?", [$order['coin_id']]);

    if (!$coin) {
        return;
    }

    $pdo->beginTransaction();

    try {
        if ($order['side'] === 'sell') {
            $remaining = (float)$order['amount'] - (float)$order['filled'];

            if ($remaining > 0.000000001) {
                adjustBalance($pdo, (int)$order['user_id'], $coin['symbol'], $remaining, -$remaining);
            }
        } else {
            releaseBuyLeftover($pdo, $orderId);
        }

        q($pdo, "UPDATE orders SET status = 'canceled' WHERE id = ?", [$orderId]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $e;
    }
}

/*
    ------------------------------------------------------------
    Trade bot
    ------------------------------------------------------------
*/

function runBotCycle(PDO $pdo): array
{
    $log = [];
    $botId = ensureBotUser($pdo);

    $coins = fetch_all(
        $pdo,
        "SELECT * FROM coins WHERE status = 'active' AND bot_enabled = 1 ORDER BY id"
    );

    if (!$coins) {
        $log[] = 'No active bot-enabled coins.';
        return $log;
    }

    foreach ($coins as $coin) {
        $symbol = $coin['symbol'];

        $mid = (float)($coin['last_price'] ?? 0);

        if ($mid <= 0) {
            $mid = (float)$coin['initial_price'];
        }

        if ($mid <= 0) {
            $log[] = "{$symbol}: skipped, no initial/last price.";
            continue;
        }

        // Set initial market price for new coin if not already set.
        if ($coin['last_price'] === null || (float)$coin['last_price'] <= 0) {
            q($pdo, "UPDATE coins SET last_price = ? WHERE id = ?", [$mid, $coin['id']]);
            $log[] = "{$symbol}: initialized price at " . num($mid);
        }

        // Cancel old bot orders for this coin.
        $oldOrders = fetch_all(
            $pdo,
            "SELECT id FROM orders WHERE coin_id = ? AND is_bot = 1 AND status IN ('open','partial')",
            [$coin['id']]
        );

        foreach ($oldOrders as $old) {
            try {
                cancelOrder($pdo, (int)$old['id'], $botId, true);
            } catch (Throwable $e) {
                // Ignore stale cancel issues.
            }
        }

        $spreadPct = max(0.05, (float)$coin['bot_spread_pct']);
        $spread = $spreadPct / 100.0;

        $bid = round($mid * (1 - $spread), 8);
        $ask = round($mid * (1 + $spread), 8);

        if ($bid <= 0) {
            $bid = round($mid * 0.99, 8);
        }

        if ($ask <= $bid) {
            $ask = round($bid * 1.001, 8);
        }

        if ($bid <= 0 || $ask <= 0) {
            $log[] = "{$symbol}: invalid quote prices, skipped.";
            continue;
        }

        $budget = min(BOT_BUY_QUOTE, botEvoteAvailable($pdo, $botId));       // funded EVOTE only
        $buyAmount = floor(($budget / $bid) * 100000000) / 100000000;
        $sellAmount = BOT_SELL_BASE;

        ensureBotLiquidity($pdo, $botId, $symbol, $sellAmount, 0.0);

        try {
            if ($buyAmount > 0 && $buyAmount * $bid <= botEvoteAvailable($pdo, $botId)) {
                placeOrder($pdo, $botId, (int)$coin['id'], 'buy', $buyAmount, $bid, true);
                $log[] = "{$symbol}: bot bid {$bid} for " . num($buyAmount);
            } else {
                $log[] = "{$symbol}: no bot bid (fund the bot with EVOTE in the admin panel)";
            }
            placeOrder($pdo, $botId, (int)$coin['id'], 'sell', $sellAmount, $ask, true);

            $log[] = "{$symbol}: bot ask {$ask}";
        } catch (Throwable $e) {
            $log[] = "{$symbol}: bot order error: " . $e->getMessage();
        }
    }

    return $log;
}

function ensureBotLiquidity(PDO $pdo, int $botId, string $coinSymbol, float $neededBase, float $neededQuote): void
{
    $base = fetch_one(
        $pdo,
        "SELECT available FROM balances WHERE user_id = ? AND asset = ?",
        [$botId, $coinSymbol]
    );

    $quote = fetch_one(
        $pdo,
        "SELECT available FROM balances WHERE user_id = ? AND asset = ?",
        [$botId, QUOTE_ASSET]
    );

    $baseAvailable = $base ? (float)$base['available'] : 0.0;

    // The bot may mint the site's own coins it sells ...
    if ($baseAvailable < $neededBase) {
        creditBalance($pdo, $botId, $coinSymbol, $neededBase - $baseAvailable);
    }

    // ... but never EVOTE: its bids are limited to the EVOTE budget the admin funded it with.
    // (It used to top itself up with free quote currency - with real EVOTE that would let anyone
    // sell coins to the bot for EVOTE that doesn't exist and withdraw it.)
}

function botEvoteAvailable(PDO $pdo, int $botId): float
{
    return (float)(val($pdo, "SELECT available FROM balances WHERE user_id = ? AND asset = ?", [$botId, QUOTE_ASSET]) ?? 0);
}

/*
    ------------------------------------------------------------
    CLI
    ------------------------------------------------------------
*/

function handleCli(PDO $pdo): void
{
    global $argv;

    $cmd = $argv[1] ?? 'help';

    if ($cmd === 'bot') {
        $loop = false;
        $sleep = 30;

        foreach (array_slice($argv, 2) as $arg) {
            if ($arg === '--loop') {
                $loop = true;
            }

            if (preg_match('/^--sleep=(\d+)$/', $arg, $m)) {
                $sleep = max(1, (int)$m[1]);
                $loop = true;
            }
        }

        do {
            echo '[' . date('Y-m-d H:i:s') . "] Running bot cycle\n";

            $log = eg_lock(fn() => runBotCycle($pdo));

            foreach ($log as $line) {
                echo "  {$line}\n";
            }

            if ($loop) {
                sleep($sleep);
            }
        } while ($loop);

        return;
    }

    echo "Usage:\n";
    echo "  php index.php bot\n";
    echo "  php index.php bot --loop --sleep=15\n";
}

/*
    ------------------------------------------------------------
    POST actions
    ------------------------------------------------------------
*/

function handlePost(PDO $pdo): void
{
    $action = $_POST['action'] ?? '';

    switch ($action) {
        case 'register':
            $email = strtolower(trim($_POST['email'] ?? ''));
            $password = $_POST['password'] ?? '';

            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                setFlash('error', 'Invalid email address.');
                redirect('register');
            }

            if (strlen($password) < 8) {
                setFlash('error', 'Password must be at least 8 characters.');
                redirect('register');
            }

            try {
                q(
                    $pdo,
                    "INSERT INTO users (email, password_hash) VALUES (?, ?)",
                    [$email, password_hash($password, PASSWORD_DEFAULT)]
                );

                $userId = (int)$pdo->lastInsertId();

                clearLoginAttempts($pdo, $email);

                session_regenerate_id(true);
                $_SESSION['user_id'] = $userId;

                setFlash('success', 'Account created. Deposit EVOTE on your dashboard to start trading.');
                redirect('dashboard');
            } catch (Throwable $e) {
                if (strpos($e->getMessage(), 'UNIQUE') !== false) {
                    setFlash('error', 'Email already exists.');
                } else {
                    setFlash('error', 'Registration failed.');
                }

                redirect('register');
            }

            break;

        case 'login':
            $email = strtolower(trim($_POST['email'] ?? ''));
            $password = $_POST['password'] ?? '';

            if ($email === '') {
                setFlash('error', 'Email required.');
                redirect('login');
            }

            if (loginBlocked($pdo, $email)) {
                setFlash('error', 'Too many login attempts. Please wait ' . LOGIN_WINDOW_MINUTES . ' minutes.');
                redirect('login');
            }

            $user = fetch_one($pdo, "SELECT * FROM users WHERE email = ?", [$email]);

            if (!$user || (int)$user['is_bot'] === 1 || !password_verify($password, $user['password_hash'])) {
                recordLoginAttempt($pdo, $email);
                setFlash('error', 'Invalid credentials.');
                redirect('login');
            }

            clearLoginAttempts($pdo, $email);

            session_regenerate_id(true);
            $_SESSION['user_id'] = (int)$user['id'];

            setFlash('success', 'Logged in.');
            redirect((int)$user['is_admin'] ? 'admin' : 'market');

            break;

        case 'logout':
            $_SESSION = [];
            session_destroy();
            redirect('login');
            break;

        case 'setup_admin':                  // first admin account - only while there is none
            if (hasAdmin($pdo)) {
                setFlash('error', 'The admin account already exists.');
                redirect('login');
            }

            $email = strtolower(trim($_POST['email'] ?? ''));
            $password = $_POST['password'] ?? '';

            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 10) {
                setFlash('error', 'Admin: a valid email and a password of at least 10 characters.');
                redirect('setup');
            }

            try {
                q($pdo, "INSERT INTO users (email, password_hash, is_admin) VALUES (?, ?, 1)", [$email, password_hash($password, PASSWORD_DEFAULT)]);
            } catch (Throwable $e) {
                setFlash('error', 'That email is already registered.');
                redirect('setup');
            }

            session_regenerate_id(true);
            $_SESSION['user_id'] = (int)$pdo->lastInsertId();
            setFlash('success', 'Admin account created. Now open ?admin to set the site wallet password and load the site wallet.');
            redirect('admin');
            break;

        case 'deposit_evote':
            $user = requireUser($pdo);

            try {
                if (eg_site_addr() === '') {
                    throw new RuntimeException('The site wallet is not set up yet.');
                }

                $body = eg_redeem_body(trim((string)($_POST['voucher'] ?? '')));
                $credit = eg_lock(function () use ($pdo, $user, $body) {
                    $r = eg_evote('redeem', $body);
                    $credit = 0; $from = '';
                    $pdo->beginTransaction();
                    foreach ($r['items'] as $it) {
                        if (($it['status'] ?? '') !== 'deposited' || ($it['to'] ?? '') !== eg_site_addr()) continue;
                        $ins = $pdo->prepare('INSERT OR IGNORE INTO eg_deposits(line_hash,player,weight,from_addr,ts) VALUES(?,?,?,?,?)');
                        $ins->execute([$it['hash'], 'user:' . $user['id'], (int)$it['amount'], $it['from'], time()]);
                        if ($ins->rowCount() === 1) { $credit += (int)$it['amount']; $from = $from ?: $it['from']; }
                    }
                    if ($credit > 0) {
                        creditBalance($pdo, (int)$user['id'], QUOTE_ASSET, (float)$credit);
                        q($pdo, "UPDATE users SET evote_addr = CASE WHEN evote_addr = '' THEN ? ELSE evote_addr END WHERE id = ?", [$from, (int)$user['id']]);
                    }
                    $pdo->commit();
                    return $credit;
                });
                setFlash($credit > 0 ? 'success' : 'error', $credit > 0 ? "Deposited {$credit} EVOTE." : 'Nothing was credited - is the voucher made out to this site\'s address, and not used before?');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                setFlash('error', $e->getMessage());
            }

            redirect('dashboard');
            break;

        case 'withdraw_evote':
            $user = requireUser($pdo);
            $to = trim((string)($_POST['to'] ?? ''));
            $w = (int)($_POST['weight'] ?? 0);

            try {
                if (!eg_is_address($to)) throw new RuntimeException('Enter a valid EVOTE address (key id or E2 address).');
                if ($to === eg_site_addr()) throw new RuntimeException('That is the site address - use your own.');
                if ($w < 1) throw new RuntimeException('Withdraw a whole number of EVOTE (coins can\'t be split).');

                $res = eg_lock(function () use ($pdo, $user, $to, $w) {
                    $key = eg_site_key();
                    if (!$key) throw new RuntimeException('The site wallet is not loaded.');
                    $avail = (float)(val($pdo, "SELECT available FROM balances WHERE user_id = ? AND asset = ?", [(int)$user['id'], QUOTE_ASSET]) ?? 0);
                    if ($avail + 1e-9 < $w) throw new RuntimeException('Not enough available EVOTE: you have ' . evoteFmt($avail) . ' (EVOTE in open buy orders is reserved - cancel them first).');
                    $plan = eg_send_coins($key, $to, $w);
                    $pdo->beginTransaction();
                    $u = $pdo->prepare("UPDATE balances SET available = available - ? WHERE user_id = ? AND asset = ? AND available >= ?");
                    $u->execute([(float)$w, (int)$user['id'], QUOTE_ASSET, (float)$w - 1e-9]);
                    if ($u->rowCount() !== 1) { $pdo->rollBack(); throw new RuntimeException('Not enough available EVOTE (EVOTE in open buy orders is reserved - cancel them first).'); }
                    q($pdo, "UPDATE users SET evote_addr = ? WHERE id = ?", [$to, (int)$user['id']]);
                    $pdo->prepare('INSERT INTO eg_cashouts(player,to_addr,weight,coins,status,ts) VALUES(?,?,?,?,?,?)')->execute(['user:' . $user['id'], $to, $w, $plan['coins'], 'signing', time()]);
                    $cid = (int)$pdo->lastInsertId();
                    $pdo->commit();
                    $sent = 0; $err = '';
                    try {
                        $r = eg_evote('redeem', ['lines' => $plan['lines'], 'to' => $to]);
                        $sent = (int)($r['to']['weight'] ?? 0);
                        foreach ($r['items'] as $it) if (($it['status'] ?? '') !== 'deposited') $err .= ($it['status'] ?? '?') . ' ' . ($it['err'] ?? '') . '; ';
                    } catch (Throwable $e) { $err = $e->getMessage(); }
                    $pdo->beginTransaction();
                    if ($w - $sent > 0) creditBalance($pdo, (int)$user['id'], QUOTE_ASSET, (float)($w - $sent));
                    $pdo->prepare('UPDATE eg_cashouts SET status=?, detail=? WHERE id=?')->execute([$sent === $w ? 'sent' : ($sent ? 'partial' : 'failed'), trim($err), $cid]);
                    $pdo->commit();
                    return ['sent' => $sent, 'err' => trim($err)];
                });
                setFlash($res['sent'] ? 'success' : 'error', $res['sent'] ? "Sent {$res['sent']} EVOTE to your address." . ($res['sent'] < $w ? " The rest is back on your balance ({$res['err']})." : '') : 'Withdrawal failed, your balance is unchanged: ' . $res['err']);
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                setFlash('error', $e->getMessage());
            }

            redirect('dashboard');
            break;

        case 'admin_fund_bot':               // move free house EVOTE into the bot's trading budget (or back)
            requireAdmin($pdo);
            $amount = (float)($_POST['amount'] ?? 0);
            $dir = ($_POST['dir'] ?? 'fund') === 'defund' ? 'defund' : 'fund';

            try {
                if ($amount <= 0) throw new RuntimeException('Enter an amount of EVOTE.');
                eg_lock(function () use ($pdo, $amount, $dir) {
                    $botId = ensureBotUser($pdo);
                    if ($dir === 'fund') {
                        $bank = eg_bank();
                        if ($amount * EG_M > $bank['free']) throw new RuntimeException('Only ' . eg_fmt(max(0, $bank['free'])) . ' EVOTE of the bankroll is free (the rest belongs to users).');
                        creditBalance($pdo, $botId, QUOTE_ASSET, $amount);
                    } else {
                        if (botEvoteAvailable($pdo, $botId) + 1e-9 < $amount) throw new RuntimeException('The bot has only ' . evoteFmt(botEvoteAvailable($pdo, $botId)) . ' EVOTE available (cancel its orders or run a bot cycle first).');
                        adjustBalance($pdo, $botId, QUOTE_ASSET, -$amount, 0.0);
                    }
                });
                setFlash('success', $dir === 'fund' ? "Bot funded with {$amount} EVOTE from the house bankroll." : "{$amount} EVOTE returned from the bot to the house bankroll.");
            } catch (Throwable $e) {
                setFlash('error', $e->getMessage());
            }

            redirect('admin');
            break;

        case 'place_order':
            $user = requireUser($pdo);

            $coinId = (int)($_POST['coin_id'] ?? 0);
            $side = ($_POST['side'] ?? 'buy') === 'sell' ? 'sell' : 'buy';
            $amount = (float)($_POST['amount'] ?? 0);
            $price = (float)($_POST['price'] ?? 0);

            try {
                eg_lock(fn() => placeOrder($pdo, (int)$user['id'], $coinId, $side, $amount, $price));
                setFlash('success', 'Order placed.');
            } catch (Throwable $e) {
                setFlash('error', $e->getMessage());
            }

            redirect('trade', ['coin' => $coinId]);
            break;

        case 'cancel_order':
            $user = requireUser($pdo);

            $orderId = (int)($_POST['order_id'] ?? 0);
            $coinId = (int)($_POST['coin_id'] ?? 0);

            try {
                eg_lock(fn() => cancelOrder($pdo, $orderId, (int)$user['id'], (bool)$user['is_admin']));
                setFlash('success', 'Order canceled.');
            } catch (Throwable $e) {
                setFlash('error', $e->getMessage());
            }

            if ($coinId > 0) {
                redirect('trade', ['coin' => $coinId]);
            } else {
                redirect('dashboard');
            }

            break;

        case 'admin_run_bot':
            requireAdmin($pdo);

            $log = eg_lock(fn() => runBotCycle($pdo));

            setFlash('success', 'Bot cycle completed. ' . implode(' | ', array_slice($log, 0, 5)));
            redirect('admin');
            break;

        case 'admin_create_coin':
            requireAdmin($pdo);

            $symbol = preg_replace('/[^A-Z0-9]/', '', strtoupper(trim($_POST['symbol'] ?? '')));
            $name = trim($_POST['name'] ?? '');

            if ($name === '') {
                $name = $symbol;
            }

            $initialPrice = (float)($_POST['initial_price'] ?? 0);
            $spread = (float)($_POST['bot_spread_pct'] ?? 2.0);
            $botEnabled = isset($_POST['bot_enabled']) ? 1 : 0;

            if (strlen($symbol) < 2 || strlen($symbol) > 12) {
                setFlash('error', 'Coin symbol must be 2-12 letters/numbers.');
                redirect('admin');
            }

            if ($initialPrice <= 0) {
                setFlash('error', 'Initial price must be greater than zero.');
                redirect('admin');
            }

            $spread = max(0.05, min(25.0, $spread));

            try {
                q(
                    $pdo,
                    "INSERT INTO coins (symbol, name, initial_price, bot_enabled, bot_spread_pct)
                     VALUES (?, ?, ?, ?, ?)",
                    [$symbol, $name, $initialPrice, $botEnabled, $spread]
                );

                if ($botEnabled) {
                    eg_lock(fn() => runBotCycle($pdo));
                }

                setFlash('success', "Coin {$symbol} created" . ($botEnabled ? ' and bot initialized.' : '.'));
            } catch (Throwable $e) {
                setFlash('error', 'Could not create coin. Symbol may already exist.');
            }

            redirect('admin');
            break;

        case 'admin_toggle_coin':
            requireAdmin($pdo);

            $coinId = (int)($_POST['coin_id'] ?? 0);
            $field = $_POST['field'] ?? '';

            if ($field === 'bot_enabled') {
                q(
                    $pdo,
                    "UPDATE coins SET bot_enabled = CASE WHEN bot_enabled = 1 THEN 0 ELSE 1 END WHERE id = ?",
                    [$coinId]
                );
            }

            if ($field === 'status') {
                q(
                    $pdo,
                    "UPDATE coins SET status = CASE WHEN status = 'active' THEN 'inactive' ELSE 'active' END WHERE id = ?",
                    [$coinId]
                );
            }

            redirect('admin');
            break;

        case 'admin_credit':
            requireAdmin($pdo);

            $email = strtolower(trim($_POST['email'] ?? ''));
            $asset = strtoupper(trim($_POST['asset'] ?? QUOTE_ASSET));
            $amount = (float)($_POST['amount'] ?? 0);

            if ($email === '' || $amount <= 0) {
                setFlash('error', 'Invalid credit request.');
                redirect('admin');
            }

            if ($asset === QUOTE_ASSET) {
                // EVOTE only comes in by deposit: crediting it from here would create EVOTE that isn't in the site wallet
                setFlash('error', 'EVOTE can\'t be credited by hand - users deposit it, and the bot is funded from the bankroll below.');
                redirect('admin');
            }

            $coin = fetch_one($pdo, "SELECT id FROM coins WHERE symbol = ?", [$asset]);

            if (!$coin) {
                setFlash('error', 'Asset is not an existing coin symbol.');
                redirect('admin');
            }

            $target = fetch_one($pdo, "SELECT id FROM users WHERE email = ?", [$email]);

            if (!$target) {
                setFlash('error', 'User not found.');
                redirect('admin');
            }

            creditBalance($pdo, (int)$target['id'], $asset, $amount);

            setFlash('success', "Credited {$amount} {$asset} to {$email}.");
            redirect('admin');
            break;

        case 'admin_reset_attempts':
            requireAdmin($pdo);

            $email = strtolower(trim($_POST['email'] ?? ''));

            if ($email !== '') {
                clearLoginAttempts($pdo, $email);
                setFlash('success', "Login attempts reset for {$email}.");
            }

            redirect('admin');
            break;
    }
}

/*
    ------------------------------------------------------------
    Rendering
    ------------------------------------------------------------
*/

function renderHeader(string $page, ?array $user): void
{
?>
<!doctype html>
<html>
<head>
<meta charset="utf-8">
<title>EVOTE Exchange</title>
<style>
    body {
        font-family: Arial, sans-serif;
        background: #0f1115;
        color: #e8eaf2;
        margin: 20px;
    }
    a {
        color: #6ab0ff;
        text-decoration: none;
    }
    a:hover {
        text-decoration: underline;
    }
    table {
        border-collapse: collapse;
        width: 100%;
        margin: 12px 0;
    }
    th, td {
        border: 1px solid #333;
        padding: 6px 8px;
        text-align: left;
        vertical-align: top;
    }
    th {
        background: #171a21;
    }
    input, select, button {
        padding: 6px;
        margin: 4px 0;
        background: #111318;
        color: #e8eaf2;
        border: 1px solid #333;
    }
    button {
        cursor: pointer;
    }
    .flash {
        padding: 10px;
        border-radius: 6px;
        margin: 10px 0;
    }
    .success {
        background: #143d14;
    }
    .error {
        background: #4d1414;
    }
    nav {
        margin-bottom: 18px;
    }
    nav a {
        margin-right: 12px;
    }
    form.inline {
        display: inline;
    }
    .small {
        font-size: 12px;
        color: #aaa;
    }
</style>
</head>
<body>
<nav>
    <a href="?page=market">Market</a>

    <?php if ($user): ?>
        <a href="?page=dashboard">Dashboard</a>
    <?php endif; ?>

    <?php if ($user && (int)$user['is_admin']): ?>
        <a href="?page=admin">Admin</a>
    <?php endif; ?>

    <?php if (!$user): ?>
        <a href="?page=login">Login</a>
        <a href="?page=register">Register</a>
    <?php else: ?>
        <form method="post" action="?page=market" class="inline">
            <input type="hidden" name="action" value="logout">
            <?= csrfField() ?>
            <button>Logout (<?= h($user['email']) ?>)</button>
        </form>
    <?php endif; ?>
</nav>
<?php
}

function renderFooter(): void
{
    echo '</body></html>';
}

function renderLogin(): void
{
?>
<h1>Login</h1>

<form method="post" action="?page=login">
    <input type="hidden" name="action" value="login">
    <?= csrfField() ?>

    <div><input type="email" name="email" placeholder="Email" required></div>
    <div><input type="password" name="password" placeholder="Password" required></div>
    <div><button>Login</button></div>
</form>

<p><a href="?page=register">Register</a></p>
<?php
}

function renderRegister(): void
{
?>
<h1>Register</h1>

<form method="post" action="?page=register">
    <input type="hidden" name="action" value="register">
    <?= csrfField() ?>

    <div><input type="email" name="email" placeholder="Email" required></div>
    <div><input type="password" name="password" placeholder="Password, min 8 chars" required></div>
    <div><button>Register</button></div>
</form>

<p><a href="?page=login">Login</a></p>
<?php
}

function renderMarket(PDO $pdo, ?array $user): void
{
    $coins = fetch_all($pdo, "SELECT * FROM coins ORDER BY created_at DESC, id DESC");
?>
<h1>Market</h1>

<?php if (!$coins): ?>
    <p>No coins listed yet. Admin can create coins in the admin panel.</p>
<?php else: ?>
    <table>
        <tr>
            <th>ID</th>
            <th>Symbol</th>
            <th>Name</th>
            <th>Status</th>
            <th>Last Price</th>
            <th>Initial Price</th>
            <th>Bot</th>
            <th>Trade</th>
        </tr>

        <?php foreach ($coins as $coin): ?>
            <tr>
                <td><?= (int)$coin['id'] ?></td>
                <td><?= h($coin['symbol']) ?></td>
                <td><?= h($coin['name']) ?></td>
                <td><?= h($coin['status']) ?></td>
                <td><?= $coin['last_price'] === null ? 'N/A' : num($coin['last_price']) ?></td>
                <td><?= num($coin['initial_price']) ?></td>
                <td><?= (int)$coin['bot_enabled'] ? 'ON' : 'OFF' ?></td>
                <td><a href="?page=trade&coin=<?= (int)$coin['id'] ?>">Trade</a></td>
            </tr>
        <?php endforeach; ?>
    </table>
<?php endif; ?>
<?php
}

function renderTrade(PDO $pdo, ?array $user): void
{
    $coinId = (int)($_GET['coin'] ?? 0);

    $coin = fetch_one($pdo, "SELECT * FROM coins WHERE id = ?", [$coinId]);

    if (!$coin) {
        echo '<p>Coin not found.</p>';
        return;
    }

    $lastPrice = $coin['last_price'] === null ? 'N/A' : num($coin['last_price']);

    echo '<h1>' . h($coin['symbol']) . ' / ' . QUOTE_ASSET . '</h1>';
    echo '<p>';
    echo 'Name: ' . h($coin['name']) . ' | ';
    echo 'Status: ' . h($coin['status']) . ' | ';
    echo 'Last Price: ' . h($lastPrice) . ' | ';
    echo 'Bot: ' . ((int)$coin['bot_enabled'] ? 'ON' : 'OFF');
    echo '</p>';

    if ($coin['status'] !== 'active') {
        echo '<p><strong>This coin is inactive. Trading is disabled.</strong></p>';
    }

    $asks = fetch_all(
        $pdo,
        "SELECT price, SUM(amount - filled) AS remaining
         FROM orders
         WHERE coin_id = ? AND side = 'sell' AND status IN ('open','partial')
         GROUP BY price
         HAVING SUM(amount - filled) > 0
         ORDER BY price ASC
         LIMIT 20",
        [$coinId]
    );

    $bids = fetch_all(
        $pdo,
        "SELECT price, SUM(amount - filled) AS remaining
         FROM orders
         WHERE coin_id = ? AND side = 'buy' AND status IN ('open','partial')
         GROUP BY price
         HAVING SUM(amount - filled) > 0
         ORDER BY price DESC
         LIMIT 20",
        [$coinId]
    );

    $trades = fetch_all(
        $pdo,
        "SELECT * FROM trades WHERE coin_id = ? ORDER BY id DESC LIMIT 20",
        [$coinId]
    );

    echo '<table><tr><th>Asks</th><th>Bids</th></tr><tr><td>';

    echo '<table><tr><th>Price</th><th>Amount</th></tr>';
    if (!$asks) {
        echo '<tr><td colspan="2">No asks</td></tr>';
    } else {
        foreach ($asks as $ask) {
            echo '<tr><td>' . num($ask['price']) . '</td><td>' . num($ask['remaining']) . '</td></tr>';
        }
    }
    echo '</table>';

    echo '</td><td>';

    echo '<table><tr><th>Price</th><th>Amount</th></tr>';
    if (!$bids) {
        echo '<tr><td colspan="2">No bids</td></tr>';
    } else {
        foreach ($bids as $bid) {
            echo '<tr><td>' . num($bid['price']) . '</td><td>' . num($bid['remaining']) . '</td></tr>';
        }
    }
    echo '</table>';

    echo '</td></tr></table>';

    if ($user) {
        $quoteBal = fetch_one(
            $pdo,
            "SELECT available, reserved FROM balances WHERE user_id = ? AND asset = ?",
            [(int)$user['id'], QUOTE_ASSET]
        );

        $baseBal = fetch_one(
            $pdo,
            "SELECT available, reserved FROM balances WHERE user_id = ? AND asset = ?",
            [(int)$user['id'], $coin['symbol']]
        );

        $quoteAvailable = $quoteBal ? $quoteBal['available'] : 0;
        $quoteReserved = $quoteBal ? $quoteBal['reserved'] : 0;

        $baseAvailable = $baseBal ? $baseBal['available'] : 0;
        $baseReserved = $baseBal ? $baseBal['reserved'] : 0;

        echo '<h2>Balances</h2>';
        echo '<p>';
        echo h(QUOTE_ASSET) . ' available: ' . num($quoteAvailable) . ' | reserved: ' . num($quoteReserved) . '<br>';
        echo h($coin['symbol']) . ' available: ' . num($baseAvailable) . ' | reserved: ' . num($baseReserved);
        echo '</p>';

        echo '<h2>Place Limit Order</h2>';
        ?>
        <form method="post" action="?page=trade&coin=<?= (int)$coin['id'] ?>">
            <input type="hidden" name="action" value="place_order">
            <input type="hidden" name="coin_id" value="<?= (int)$coin['id'] ?>">
            <?= csrfField() ?>

            <select name="side">
                <option value="buy">Buy</option>
                <option value="sell">Sell</option>
            </select>

            <input type="number" name="amount" step="any" min="0" placeholder="Amount" required>
            <input type="number" name="price" step="any" min="0" placeholder="Price" required>

            <button>Place Order</button>
        </form>
        <?php

        $myOrders = fetch_all(
            $pdo,
            "SELECT o.*, c.symbol
             FROM orders o
             JOIN coins c ON c.id = o.coin_id
             WHERE o.user_id = ? AND o.status IN ('open','partial')
             ORDER BY o.id DESC
             LIMIT 50",
            [(int)$user['id']]
        );

        echo '<h2>My Open Orders</h2>';

        if (!$myOrders) {
            echo '<p>No open orders.</p>';
        } else {
            echo '<table>';
            echo '<tr><th>ID</th><th>Coin</th><th>Side</th><th>Amount</th><th>Filled</th><th>Price</th><th>Status</th><th></th></tr>';

            foreach ($myOrders as $order) {
                echo '<tr>';
                echo '<td>' . (int)$order['id'] . '</td>';
                echo '<td>' . h($order['symbol']) . '</td>';
                echo '<td>' . h($order['side']) . '</td>';
                echo '<td>' . num($order['amount']) . '</td>';
                echo '<td>' . num($order['filled']) . '</td>';
                echo '<td>' . num($order['price']) . '</td>';
                echo '<td>' . h($order['status']) . '</td>';
                echo '<td>';
                ?>
                <form method="post" action="?page=trade&coin=<?= (int)$coin['id'] ?>" class="inline">
                    <input type="hidden" name="action" value="cancel_order">
                    <input type="hidden" name="order_id" value="<?= (int)$order['id'] ?>">
                    <input type="hidden" name="coin_id" value="<?= (int)$coin['id'] ?>">
                    <?= csrfField() ?>
                    <button>Cancel</button>
                </form>
                <?php
                echo '</td>';
                echo '</tr>';
            }

            echo '</table>';
        }
    } else {
        echo '<p><a href="?page=login">Login</a> or <a href="?page=register">register</a> to trade.</p>';
    }

    echo '<h2>Recent Trades</h2>';

    if (!$trades) {
        echo '<p>No trades yet.</p>';
    } else {
        echo '<table><tr><th>ID</th><th>Amount</th><th>Price</th><th>Bot</th><th>Time</th></tr>';

        foreach ($trades as $trade) {
            echo '<tr>';
            echo '<td>' . (int)$trade['id'] . '</td>';
            echo '<td>' . num($trade['amount']) . '</td>';
            echo '<td>' . num($trade['price']) . '</td>';
            echo '<td>' . ((int)$trade['is_bot'] ? 'YES' : 'NO') . '</td>';
            echo '<td>' . h($trade['created_at']) . '</td>';
            echo '</tr>';
        }

        echo '</table>';
    }
}

function renderDashboard(PDO $pdo, array $user): void
{
    $balances = fetch_all(
        $pdo,
        "SELECT * FROM balances WHERE user_id = ? ORDER BY asset",
        [(int)$user['id']]
    );

    $orders = fetch_all(
        $pdo,
        "SELECT o.*, c.symbol
         FROM orders o
         JOIN coins c ON c.id = o.coin_id
         WHERE o.user_id = ? AND o.status IN ('open','partial')
         ORDER BY o.id DESC
         LIMIT 100",
        [(int)$user['id']]
    );

    echo '<h1>Dashboard</h1>';

    $site = eg_site_addr();
    $avail = (float)(val($pdo, "SELECT available FROM balances WHERE user_id = ? AND asset = ?", [(int)$user['id'], QUOTE_ASSET]) ?? 0);
    ?>
    <h2>Deposit EVOTE</h2>
    <?php if ($site === ''): ?>
        <p>The site wallet isn't set up yet - deposits open once the admin loads it.</p>
    <?php else: ?>
        <p class="small">In the EVOTE wallet make an <b>offline voucher</b> (or "Sign offline" in Send) to this site's address, then paste it here. Signed transfer lines work too.</p>
        <p class="small" style="word-break:break-all">Site address: <code><?= h($site) ?></code></p>
        <form method="post" action="?page=dashboard">
            <input type="hidden" name="action" value="deposit_evote">
            <?= csrfField() ?>
            <div><textarea name="voucher" rows="4" style="width:100%" placeholder='{"format":"evote-voucher", ...}  or  SIGNED_TRANSFER|1|...' required></textarea></div>
            <button>Deposit</button>
        </form>
    <?php endif; ?>

    <h2>Withdraw EVOTE</h2>
    <p class="small">Whole coins from the site's wallet to your EVOTE address (coins can't be split - fractions stay here). Available: <b><?= evoteFmt($avail) ?></b> EVOTE.</p>
    <form method="post" action="?page=dashboard">
        <input type="hidden" name="action" value="withdraw_evote">
        <?= csrfField() ?>
        <div><input type="text" name="to" placeholder="your key id, or an E2... address" value="<?= h($user['evote_addr'] ?? '') ?>" style="width:100%" required></div>
        <div><input type="number" name="weight" min="1" step="1" placeholder="whole EVOTE" required></div>
        <button>Withdraw</button>
    </form>
    <?php

    echo '<h2>Balances</h2>';

    if (!$balances) {
        echo '<p>No balances yet.</p>';
    } else {
        echo '<table><tr><th>Asset</th><th>Available</th><th>Reserved</th></tr>';

        foreach ($balances as $bal) {
            echo '<tr>';
            echo '<td>' . h($bal['asset']) . '</td>';
            echo '<td>' . num($bal['available']) . '</td>';
            echo '<td>' . num($bal['reserved']) . '</td>';
            echo '</tr>';
        }

        echo '</table>';
    }

    echo '<h2>Open Orders</h2>';

    if (!$orders) {
        echo '<p>No open orders.</p>';
    } else {
        echo '<table><tr><th>ID</th><th>Coin</th><th>Side</th><th>Amount</th><th>Filled</th><th>Price</th><th>Status</th><th></th></tr>';

        foreach ($orders as $order) {
            echo '<tr>';
            echo '<td>' . (int)$order['id'] . '</td>';
            echo '<td>' . h($order['symbol']) . '</td>';
            echo '<td>' . h($order['side']) . '</td>';
            echo '<td>' . num($order['amount']) . '</td>';
            echo '<td>' . num($order['filled']) . '</td>';
            echo '<td>' . num($order['price']) . '</td>';
            echo '<td>' . h($order['status']) . '</td>';
            echo '<td>';
            ?>
            <form method="post" action="?page=dashboard" class="inline">
                <input type="hidden" name="action" value="cancel_order">
                <input type="hidden" name="order_id" value="<?= (int)$order['id'] ?>">
                <?= csrfField() ?>
                <button>Cancel</button>
            </form>
            <?php
            echo '</td>';
            echo '</tr>';
        }

        echo '</table>';
    }
}

function renderAdmin(PDO $pdo, array $user): void
{
    $coins = fetch_all($pdo, "SELECT * FROM coins ORDER BY id DESC");
    $users = fetch_all($pdo, "SELECT * FROM users ORDER BY id");
    $attemptCount = (int)val(
        $pdo,
        "SELECT COUNT(*) FROM login_attempts WHERE attempted_at > datetime('now', ?)",
        ['-' . LOGIN_WINDOW_MINUTES . ' minutes']
    );

    $recentOrders = fetch_all(
        $pdo,
        "SELECT o.*, u.email, c.symbol
         FROM orders o
         JOIN users u ON u.id = o.user_id
         JOIN coins c ON c.id = o.coin_id
         ORDER BY o.id DESC
         LIMIT 100"
    );

    $recentTrades = fetch_all(
        $pdo,
        "SELECT t.*, c.symbol
         FROM trades t
         JOIN coins c ON c.id = t.coin_id
         ORDER BY t.id DESC
         LIMIT 100"
    );

    $recentAttempts = fetch_all(
        $pdo,
        "SELECT email, attempted_at FROM login_attempts ORDER BY id DESC LIMIT 30"
    );

    echo '<h1>Admin Panel</h1>';

    echo '<h2>Run Bot</h2>';
    echo '<p class="small">Use this for a one-time bot cycle. For continuous bot operation use CLI: php index.php bot --loop --sleep=15</p>';
    $botId = ensureBotUser($pdo);
    $botAvail = botEvoteAvailable($pdo, $botId);
    $botRes = (float)(val($pdo, "SELECT reserved FROM balances WHERE user_id = ? AND asset = ?", [$botId, QUOTE_ASSET]) ?? 0);
    try { $bank = eg_bank(); $bankLine = 'Site wallet holds <b>' . eg_fmt($bank['holdings']) . '</b> EVOTE · owed to users (incl. the bot budget) <b>' . eg_fmt($bank['liabilities']) . '</b> · free <b>' . eg_fmt($bank['free']) . '</b>'; }
    catch (Throwable $e) { $bankLine = 'Bankroll unavailable: ' . h($e->getMessage()); }
    echo '<h2>Bot EVOTE budget</h2>';
    echo '<p class="small">The bot buys coins only with EVOTE you give it from the free bankroll (it can no longer create EVOTE). ' . $bankLine . '. '
       . 'Bot: <b>' . evoteFmt($botAvail) . '</b> available + <b>' . evoteFmt($botRes) . '</b> in open bids. Site wallet, bankroll, pause: <a href="?admin">?admin</a></p>';
    ?>
    <form method="post" action="?page=admin" class="inline">
        <input type="hidden" name="action" value="admin_fund_bot">
        <?= csrfField() ?>
        <input type="number" name="amount" step="any" min="0" placeholder="EVOTE" required>
        <select name="dir"><option value="fund">fund the bot</option><option value="defund">take back from the bot</option></select>
        <button>Apply</button>
    </form>
    <?php
    ?>
    <form method="post" action="?page=admin">
        <input type="hidden" name="action" value="admin_run_bot">
        <?= csrfField() ?>
        <button>Run Bot Once</button>
    </form>

    <h2>Create Coin / Placement</h2>

    <form method="post" action="?page=admin">
        <input type="hidden" name="action" value="admin_create_coin">
        <?= csrfField() ?>

        <div><input type="text" name="symbol" placeholder="Symbol, e.g. DOGE" required></div>
        <div><input type="text" name="name" placeholder="Name, e.g. Vote Token"></div>
        <div><input type="number" name="initial_price" step="any" min="0" placeholder="Initial price" required></div>
        <div><input type="number" name="bot_spread_pct" step="any" min="0.05" max="25" value="2" placeholder="Bot spread %"></div>
        <div><label><input type="checkbox" name="bot_enabled" checked> Enable trade bot</label></div>

        <button>Create Coin</button>
    </form>

    <h2>Credit User</h2>

    <form method="post" action="?page=admin">
        <input type="hidden" name="action" value="admin_credit">
        <?= csrfField() ?>

        <div><input type="email" name="email" placeholder="User email" required></div>
        <div><input type="text" name="asset" value="" placeholder="Coin symbol (site tokens only - not EVOTE)" required></div>
        <div><input type="number" name="amount" step="any" min="0" placeholder="Amount" required></div>

        <button>Credit</button>
    </form>

    <h2>Coins</h2>

    <?php if (!$coins): ?>
        <p>No coins yet.</p>
    <?php else: ?>
        <table>
            <tr>
                <th>ID</th>
                <th>Symbol</th>
                <th>Name</th>
                <th>Status</th>
                <th>Initial</th>
                <th>Last</th>
                <th>Bot</th>
                <th>Spread %</th>
                <th>Actions</th>
            </tr>

            <?php foreach ($coins as $coin): ?>
                <tr>
                    <td><?= (int)$coin['id'] ?></td>
                    <td><?= h($coin['symbol']) ?></td>
                    <td><?= h($coin['name']) ?></td>
                    <td><?= h($coin['status']) ?></td>
                    <td><?= num($coin['initial_price']) ?></td>
                    <td><?= $coin['last_price'] === null ? 'N/A' : num($coin['last_price']) ?></td>
                    <td><?= (int)$coin['bot_enabled'] ? 'ON' : 'OFF' ?></td>
                    <td><?= num($coin['bot_spread_pct'], 2) ?></td>
                    <td>
                        <form method="post" action="?page=admin" class="inline">
                            <input type="hidden" name="action" value="admin_toggle_coin">
                            <input type="hidden" name="coin_id" value="<?= (int)$coin['id'] ?>">
                            <input type="hidden" name="field" value="bot_enabled">
                            <?= csrfField() ?>
                            <button><?= (int)$coin['bot_enabled'] ? 'Disable Bot' : 'Enable Bot' ?></button>
                        </form>

                        <form method="post" action="?page=admin" class="inline">
                            <input type="hidden" name="action" value="admin_toggle_coin">
                            <input type="hidden" name="coin_id" value="<?= (int)$coin['id'] ?>">
                            <input type="hidden" name="field" value="status">
                            <?= csrfField() ?>
                            <button><?= $coin['status'] === 'active' ? 'Deactivate' : 'Activate' ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table>
    <?php endif; ?>

    <h2>Users</h2>

    <table>
        <tr>
            <th>ID</th>
            <th>Email</th>
            <th>Admin</th>
            <th>Bot</th>
            <th>Failed Logins</th>
            <th>Locked Until</th>
            <th>Created</th>
            <th>Actions</th>
        </tr>

        <?php foreach ($users as $u): ?>
            <tr>
                <td><?= (int)$u['id'] ?></td>
                <td><?= h($u['email']) ?></td>
                <td><?= (int)$u['is_admin'] ? 'YES' : 'NO' ?></td>
                <td><?= (int)$u['is_bot'] ? 'YES' : 'NO' ?></td>
                <td><?= (int)$u['failed_logins'] ?></td>
                <td><?= h($u['locked_until'] ?? '') ?></td>
                <td><?= h($u['created_at']) ?></td>
                <td>
                    <form method="post" action="?page=admin" class="inline">
                        <input type="hidden" name="action" value="admin_reset_attempts">
                        <input type="hidden" name="email" value="<?= h($u['email']) ?>">
                        <?= csrfField() ?>
                        <button>Reset Login Attempts</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
    </table>

    <p>Login attempts in last <?= LOGIN_WINDOW_MINUTES ?> minutes: <strong><?= $attemptCount ?></strong></p>

    <h2>Recent Login Attempts</h2>

    <?php if (!$recentAttempts): ?>
        <p>No recent login attempts.</p>
    <?php else: ?>
        <table>
            <tr>
                <th>Email</th>
                <th>Time UTC</th>
            </tr>

            <?php foreach ($recentAttempts as $attempt): ?>
                <tr>
                    <td><?= h($attempt['email']) ?></td>
                    <td><?= h($attempt['attempted_at']) ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
    <?php endif; ?>

    <h2>Recent Orders</h2>

    <?php if (!$recentOrders): ?>
        <p>No orders yet.</p>
    <?php else: ?>
        <table>
            <tr>
                <th>ID</th>
                <th>User</th>
                <th>Coin</th>
                <th>Side</th>
                <th>Amount</th>
                <th>Filled</th>
                <th>Price</th>
                <th>Status</th>
                <th>Bot</th>
                <th>Created</th>
            </tr>

            <?php foreach ($recentOrders as $order): ?>
                <tr>
                    <td><?= (int)$order['id'] ?></td>
                    <td><?= h($order['email']) ?></td>
                    <td><?= h($order['symbol']) ?></td>
                    <td><?= h($order['side']) ?></td>
                    <td><?= num($order['amount']) ?></td>
                    <td><?= num($order['filled']) ?></td>
                    <td><?= num($order['price']) ?></td>
                    <td><?= h($order['status']) ?></td>
                    <td><?= (int)$order['is_bot'] ? 'YES' : 'NO' ?></td>
                    <td><?= h($order['created_at']) ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
    <?php endif; ?>

    <h2>Recent Trades</h2>

    <?php if (!$recentTrades): ?>
        <p>No trades yet.</p>
    <?php else: ?>
        <table>
            <tr>
                <th>ID</th>
                <th>Coin</th>
                <th>Amount</th>
                <th>Price</th>
                <th>Bot</th>
                <th>Time</th>
            </tr>

            <?php foreach ($recentTrades as $trade): ?>
                <tr>
                    <td><?= (int)$trade['id'] ?></td>
                    <td><?= h($trade['symbol']) ?></td>
                    <td><?= num($trade['amount']) ?></td>
                    <td><?= num($trade['price']) ?></td>
                    <td><?= (int)$trade['is_bot'] ? 'YES' : 'NO' ?></td>
                    <td><?= h($trade['created_at']) ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
    <?php endif; ?>
<?php
}

/*
    ------------------------------------------------------------
    Main dispatch
    ------------------------------------------------------------
*/

$isCli = PHP_SAPI === 'cli';

if (!$isCli) {
    // session cookie: not readable by scripts, not sent on cross-site requests, HTTPS-only when on HTTPS
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
    session_start();
}

$pdo = initDb();
ensureSeed($pdo);

if ($isCli) {
    handleCli($pdo);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    handlePost($pdo);
}

$user = currentUser($pdo);
$page = $_GET['page'] ?? 'market';

if (!hasAdmin($pdo) && !in_array($page, ['setup'], true) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('setup');               // fresh install: create the admin account first
}

if ($page === 'setup' && hasAdmin($pdo)) {
    redirect('login');
}

if ($page === 'dashboard') {
    $user = requireUser($pdo);
}

if ($page === 'admin') {
    $user = requireAdmin($pdo);
}

renderHeader($page, $user);

echo renderFlash();

switch ($page) {
    case 'setup':
        ?>
        <h1>Set up the exchange</h1>
        <p>Create the admin account (there is no built-in one). Then open <code>?admin</code> for the site wallet.</p>
        <form method="post" action="?page=setup">
            <input type="hidden" name="action" value="setup_admin">
            <?= csrfField() ?>
            <div><input type="email" name="email" placeholder="Admin email" required></div>
            <div><input type="password" name="password" placeholder="Admin password (at least 10 characters)" minlength="10" required></div>
            <button>Create admin</button>
        </form>
        <?php
        break;

    case 'login':
        renderLogin();
        break;

    case 'register':
        renderRegister();
        break;

    case 'dashboard':
        renderDashboard($pdo, $user);
        break;

    case 'admin':
        renderAdmin($pdo, $user);
        break;

    case 'trade':
        renderTrade($pdo, $user);
        break;

    default:
        renderMarket($pdo, $user);
        break;
}

renderFooter();