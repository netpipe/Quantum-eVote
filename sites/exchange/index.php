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

    // API keys for bots / apps: the secret is shown once and only its SHA-256 is stored
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS api_keys (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            key_id TEXT UNIQUE NOT NULL,
            secret_hash TEXT NOT NULL,
            perms TEXT NOT NULL DEFAULT 'read',
            label TEXT NOT NULL DEFAULT '',
            created_at INTEGER NOT NULL,
            last_used INTEGER NOT NULL DEFAULT 0,
            revoked INTEGER NOT NULL DEFAULT 0,
            rl_window INTEGER NOT NULL DEFAULT 0,
            rl_count INTEGER NOT NULL DEFAULT 0
        );
    ");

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

        case 'api_key_create':
            $user = requireUser($pdo);
            $label = mb_substr(trim((string)($_POST['label'] ?? '')), 0, 40);
            $perms = ($_POST['perms'] ?? 'read') === 'trade' ? 'trade' : 'read';
            if ((int)val($pdo, "SELECT COUNT(*) FROM api_keys WHERE user_id = ? AND revoked = 0", [(int)$user['id']]) >= API_MAX_KEYS) {
                setFlash('error', 'You already have ' . API_MAX_KEYS . ' active API keys - revoke one first.');
                redirect('dashboard');
            }
            $keyId = 'ek_' . bin2hex(random_bytes(6));
            $secret = bin2hex(random_bytes(20));
            q($pdo, "INSERT INTO api_keys (user_id, key_id, secret_hash, perms, label, created_at) VALUES (?, ?, ?, ?, ?, ?)",
              [(int)$user['id'], $keyId, hash('sha256', $secret), $perms, $label, time()]);
            $_SESSION['new_api_key'] = $keyId . '.' . $secret;     // shown once on the next page
            setFlash('success', 'API key created - copy it now, it won\'t be shown again.');
            redirect('dashboard');
            break;

        case 'api_key_revoke':
            $user = requireUser($pdo);
            q($pdo, "UPDATE api_keys SET revoked = 1 WHERE user_id = ? AND key_id = ?", [(int)$user['id'], (string)($_POST['key_id'] ?? '')]);
            setFlash('success', 'API key revoked.');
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

function fnum($value, int $max = 8): string
{
    // compact number: up to $max decimals, trailing zeros dropped
    $v = (float)$value;
    $s = number_format($v, $max, '.', ',');
    if (strpos($s, '.') !== false) $s = rtrim(rtrim($s, '0'), '.');
    return $s === '-0' ? '0' : $s;
}

/*
    ------------------------------------------------------------
    Market data (candles, ticker, order book) - read-only, public
    ------------------------------------------------------------
*/

function tradeTs(string $createdAt): int
{
    return (int)strtotime($createdAt . ' UTC');       // trades.created_at is SQLite datetime('now') = UTC
}

function coinRefPrice(array $coin): float
{
    $p = (float)($coin['last_price'] ?? 0);
    return $p > 0 ? $p : (float)$coin['initial_price'];
}

/* OHLC candles [t, open, high, low, close, volume] for the last $n buckets of $tf seconds.
   Buckets without trades carry the previous close (flat, volume 0) so the time axis stays even. */
function coinCandles(PDO $pdo, array $coin, int $tf, int $n = 120): array
{
    $now = time();
    $end = intdiv($now, $tf) * $tf;
    $start = $end - ($n - 1) * $tf;
    $sinceTxt = gmdate('Y-m-d H:i:s', $start);
    $prev = val($pdo, "SELECT price FROM trades WHERE coin_id = ? AND created_at < ? ORDER BY created_at DESC, id DESC LIMIT 1", [(int)$coin['id'], $sinceTxt]);
    $rows = fetch_all($pdo, "SELECT price, amount, created_at FROM trades WHERE coin_id = ? AND created_at >= ? ORDER BY created_at ASC, id ASC LIMIT 50000", [(int)$coin['id'], $sinceTxt]);
    $byBucket = [];
    foreach ($rows as $r) {
        $b = intdiv(tradeTs($r['created_at']), $tf) * $tf;
        $p = (float)$r['price']; $a = (float)$r['amount'];
        if (!isset($byBucket[$b])) { $byBucket[$b] = [$b, $p, $p, $p, $p, $a]; continue; }
        $c = &$byBucket[$b];
        $c[2] = max($c[2], $p); $c[3] = min($c[3], $p); $c[4] = $p; $c[5] += $a;
        unset($c);
    }
    $close = $prev !== null && $prev !== false ? (float)$prev : ($rows ? (float)$rows[0]['price'] : (float)$coin['initial_price']);
    $out = [];
    for ($t = $start; $t <= $end; $t += $tf) {
        if (isset($byBucket[$t])) {
            $c = $byBucket[$t];
            $c[1] = $close;                                   // open = previous close (continuous candles)
            $c[2] = max($c[2], $close); $c[3] = min($c[3], $close);
            $out[] = $c; $close = $c[4];
        } else {
            $out[] = [$t, $close, $close, $close, $close, 0.0];
        }
    }
    return ['candles' => $out, 'has_trades' => (bool)$rows || ($prev !== null && $prev !== false)];
}

function coinTicker(PDO $pdo, array $coin): array
{
    $since = gmdate('Y-m-d H:i:s', time() - 86400);
    $last = coinRefPrice($coin);
    $open = val($pdo, "SELECT price FROM trades WHERE coin_id = ? AND created_at < ? ORDER BY id DESC LIMIT 1", [(int)$coin['id'], $since]);
    if ($open === null || $open === false) {
        $open = val($pdo, "SELECT price FROM trades WHERE coin_id = ? AND created_at >= ? ORDER BY id ASC LIMIT 1", [(int)$coin['id'], $since]);
    }
    $open = ($open === null || $open === false) ? (float)$coin['initial_price'] : (float)$open;
    $agg = fetch_one($pdo, "SELECT MAX(price) hi, MIN(price) lo, COALESCE(SUM(amount),0) vol, COALESCE(SUM(amount*price),0) qvol, COUNT(*) n
                            FROM trades WHERE coin_id = ? AND created_at >= ?", [(int)$coin['id'], $since]);
    return [
        'last' => $last, 'open' => $open,
        'change_pct' => $open > 0 ? ($last - $open) / $open * 100 : 0.0,
        'high' => $agg['hi'] !== null ? (float)$agg['hi'] : $last, 'low' => $agg['lo'] !== null ? (float)$agg['lo'] : $last,
        'volume' => (float)$agg['vol'], 'quote_volume' => (float)$agg['qvol'], 'trades' => (int)$agg['n'],
    ];
}

function coinBook(PDO $pdo, int $coinId, int $depth = 14): array
{
    $side = function (string $s, string $order) use ($pdo, $coinId, $depth) {
        return array_map(fn($r) => [(float)$r['price'], (float)$r['remaining']], fetch_all($pdo,
            "SELECT price, SUM(amount - filled) AS remaining FROM orders
             WHERE coin_id = ? AND side = ? AND status IN ('open','partial')
             GROUP BY price HAVING SUM(amount - filled) > 0 ORDER BY price $order LIMIT $depth", [$coinId, $s]));
    };
    return ['asks' => $side('sell', 'ASC'), 'bids' => $side('buy', 'DESC')];
}

function coinTrades(PDO $pdo, int $coinId, int $n = 30): array
{
    return array_map(fn($t) => ['id' => (int)$t['id'], 'price' => (float)$t['price'], 'amount' => (float)$t['amount'], 'ts' => tradeTs($t['created_at']),
                                'side' => (int)$t['buy_order_id'] > (int)$t['sell_order_id'] ? 'buy' : 'sell'],
        fetch_all($pdo, "SELECT * FROM trades WHERE coin_id = ? ORDER BY id DESC LIMIT $n", [$coinId]));
}

define('API_RATE_PER_MIN', 120);     // requests per minute per API key
define('API_MAX_KEYS', 10);          // keys per user

function apiOut(array $a, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($a);
    exit;
}

function apiFail(string $err, int $code = 400): void
{
    apiOut(['ok' => false, 'err' => $err], $code);
}

/* Bots authenticate with  Authorization: Bearer ek_xxxxxxxxxxxx.SECRET  (or X-API-Key: ...).
   Never with the browser session: a logged-in cookie can't be used to call the API. */
function apiAuth(PDO $pdo, string $need): array
{
    $h = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    $tok = stripos($h, 'Bearer ') === 0 ? trim(substr($h, 7)) : trim((string)($_SERVER['HTTP_X_API_KEY'] ?? ''));
    if (!preg_match('/^(ek_[0-9a-f]{12})\.([0-9a-f]{40})$/', $tok, $m)) apiFail('API key required (Authorization: Bearer ek_....secret)', 401);
    $k = fetch_one($pdo, "SELECT * FROM api_keys WHERE key_id = ?", [$m[1]]);
    if (!$k || (int)$k['revoked'] || !hash_equals((string)$k['secret_hash'], hash('sha256', $m[2]))) apiFail('invalid or revoked API key', 401);
    if ($need === 'trade' && $k['perms'] !== 'trade') apiFail('this API key is read-only', 403);
    $now = time();                    // rate limit per key, per minute
    $st = $pdo->prepare("UPDATE api_keys SET rl_count = CASE WHEN rl_window = ? THEN rl_count + 1 ELSE 1 END, rl_window = ?, last_used = ? WHERE id = ?");
    $w = intdiv($now, 60);
    $st->execute([$w, $w, $now, (int)$k['id']]);
    if ((int)val($pdo, "SELECT rl_count FROM api_keys WHERE id = ?", [(int)$k['id']]) > API_RATE_PER_MIN) apiFail('rate limit: ' . API_RATE_PER_MIN . ' requests per minute per key', 429);
    $user = fetch_one($pdo, "SELECT * FROM users WHERE id = ?", [(int)$k['user_id']]);
    if (!$user || (int)$user['is_bot']) apiFail('invalid API key', 401);
    return $user + ['_perms' => $k['perms'], '_key' => $k['key_id']];
}

function apiInput(): array
{
    $raw = (string)file_get_contents('php://input');
    $j = $raw !== '' ? json_decode($raw, true) : null;
    return is_array($j) ? $j : $_POST;
}

function orderView(array $o): array
{
    return ['id' => (int)$o['id'], 'coin_id' => (int)$o['coin_id'], 'symbol' => $o['symbol'] ?? null, 'side' => $o['side'],
            'price' => (float)$o['price'], 'amount' => (float)$o['amount'], 'filled' => (float)$o['filled'],
            'status' => $o['status'], 'created_at' => tradeTs((string)$o['created_at'])];
}

/* Private endpoints (need an API key): me, balances, orders, mytrades, order (POST), cancel (POST). */
function handlePrivateApi(PDO $pdo, string $fn): void
{
    $post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    if (in_array($fn, ['order', 'cancel'], true) && !$post) apiFail($fn . ' needs POST', 405);
    $user = apiAuth($pdo, in_array($fn, ['order', 'cancel'], true) ? 'trade' : 'read');
    $uid = (int)$user['id'];
    switch ($fn) {
        case 'me':
            apiOut(['ok' => true, 'email' => $user['email'], 'key' => $user['_key'], 'perms' => $user['_perms'], 'quote_asset' => QUOTE_ASSET]);
        case 'balances':
            $rows = fetch_all($pdo, "SELECT asset, available, reserved FROM balances WHERE user_id = ? ORDER BY asset", [$uid]);
            apiOut(['ok' => true, 'balances' => array_map(fn($r) => ['asset' => $r['asset'], 'available' => (float)$r['available'], 'reserved' => (float)$r['reserved']], $rows)]);
        case 'orders':
            $coin = (int)($_GET['coin'] ?? 0); $all = ($_GET['status'] ?? 'open') === 'all';
            $sql = "SELECT o.*, c.symbol FROM orders o JOIN coins c ON c.id = o.coin_id WHERE o.user_id = ?"
                 . ($all ? '' : " AND o.status IN ('open','partial')") . ($coin ? ' AND o.coin_id = ?' : '') . " ORDER BY o.id DESC LIMIT 200";
            apiOut(['ok' => true, 'orders' => array_map('orderView', fetch_all($pdo, $sql, $coin ? [$uid, $coin] : [$uid]))]);
        case 'mytrades':
            $coin = (int)($_GET['coin'] ?? 0); $lim = max(1, min(500, (int)($_GET['limit'] ?? 100)));
            $rows = fetch_all($pdo, "SELECT t.*, c.symbol, b.user_id AS buyer, s.user_id AS seller FROM trades t
                                     JOIN coins c ON c.id = t.coin_id
                                     LEFT JOIN orders b ON b.id = t.buy_order_id LEFT JOIN orders s ON s.id = t.sell_order_id
                                     WHERE (b.user_id = ? OR s.user_id = ?)" . ($coin ? ' AND t.coin_id = ?' : '') . " ORDER BY t.id DESC LIMIT $lim",
                                $coin ? [$uid, $uid, $coin] : [$uid, $uid]);
            apiOut(['ok' => true, 'trades' => array_map(fn($t) => ['id' => (int)$t['id'], 'coin_id' => (int)$t['coin_id'], 'symbol' => $t['symbol'],
                'side' => (int)$t['buyer'] === $uid ? 'buy' : 'sell', 'price' => (float)$t['price'], 'amount' => (float)$t['amount'],
                'total' => (float)$t['price'] * (float)$t['amount'], 'ts' => tradeTs((string)$t['created_at'])], $rows)]);
        case 'order':
            $in = apiInput();
            $coinId = (int)($in['coin'] ?? $in['coin_id'] ?? 0);
            $side = strtolower((string)($in['side'] ?? ''));
            $amount = (float)($in['amount'] ?? 0); $price = (float)($in['price'] ?? 0);
            if (!in_array($side, ['buy', 'sell'], true)) apiFail('side must be buy or sell');
            if (!is_finite($amount) || !is_finite($price)) apiFail('amount and price must be numbers');
            try {
                $id = eg_lock(fn() => placeOrder($pdo, $uid, $coinId, $side, $amount, $price));
            } catch (Throwable $e) {
                apiFail($e->getMessage());
            }
            $o = fetch_one($pdo, "SELECT o.*, c.symbol FROM orders o JOIN coins c ON c.id = o.coin_id WHERE o.id = ?", [$id]);
            apiOut(['ok' => true, 'order' => orderView($o)]);
        case 'cancel':
            $in = apiInput();
            $oid = (int)($in['order_id'] ?? $in['id'] ?? 0);
            $o = fetch_one($pdo, "SELECT * FROM orders WHERE id = ? AND user_id = ?", [$oid, $uid]);
            if (!$o) apiFail('no such order of yours', 404);
            try {
                eg_lock(fn() => cancelOrder($pdo, $oid, $uid, false));
            } catch (Throwable $e) {
                apiFail($e->getMessage());
            }
            $o = fetch_one($pdo, "SELECT o.*, c.symbol FROM orders o JOIN coins c ON c.id = o.coin_id WHERE o.id = ?", [$oid]);
            apiOut(['ok' => true, 'order' => orderView($o)]);
    }
}

/* ?page=api&fn=...  -> JSON. Public: market, coin. Private (API key): me, balances, orders, mytrades, order, cancel. */
function handleApi(PDO $pdo): void
{
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $fn = (string)($_GET['fn'] ?? '');
    if (in_array($fn, ['me', 'balances', 'orders', 'mytrades', 'order', 'cancel'], true)) {
        handlePrivateApi($pdo, $fn);
    }
    if ($fn === 'coin') {
        $coin = fetch_one($pdo, "SELECT * FROM coins WHERE id = ?", [(int)($_GET['coin'] ?? 0)]);
        if (!$coin) { http_response_code(404); echo json_encode(['ok' => false, 'err' => 'no such coin']); exit; }
        $tf = (int)($_GET['tf'] ?? 300);
        if (!in_array($tf, [60, 300, 900, 3600, 14400, 86400], true)) $tf = 300;
        echo json_encode(['ok' => true, 'ticker' => coinTicker($pdo, $coin), 'tf' => $tf] + coinCandles($pdo, $coin, $tf)
                         + ['book' => coinBook($pdo, (int)$coin['id']), 'trades' => coinTrades($pdo, (int)$coin['id'])]);
        exit;
    }
    if ($fn === 'market') {
        $out = [];
        foreach (fetch_all($pdo, "SELECT * FROM coins WHERE status = 'active' ORDER BY id") as $coin) {
            $out[] = ['id' => (int)$coin['id'], 'symbol' => $coin['symbol']] + coinTicker($pdo, $coin);
        }
        echo json_encode(['ok' => true, 'coins' => $out]);
        exit;
    }
    http_response_code(404);
    echo json_encode(['ok' => false, 'err' => 'unknown fn']);
    exit;
}

function sparkline(array $closes, bool $up): string
{
    if (count($closes) < 2) return '';
    $min = min($closes); $max = max($closes); $span = $max - $min ?: 1;
    $w = 120; $h = 32; $pts = [];
    foreach (array_values($closes) as $i => $c) {
        $pts[] = round($i * $w / (count($closes) - 1), 1) . ',' . round($h - 3 - ($c - $min) / $span * ($h - 6), 1);
    }
    $col = $up ? 'var(--up)' : 'var(--down)';
    return '<svg class="spark" viewBox="0 0 ' . $w . ' ' . $h . '" preserveAspectRatio="none"><polyline fill="none" stroke="' . $col . '" stroke-width="1.6" points="' . implode(' ', $pts) . '"/></svg>';
}

function renderHeader(string $page, ?array $user): void
{
    global $pdo;
    $evoteAvail = null;
    if ($user) {
        $evoteAvail = (float)(val($pdo, "SELECT available FROM balances WHERE user_id = ? AND asset = ?", [(int)$user['id'], QUOTE_ASSET]) ?? 0);
    }
    $nav = function (string $p, string $label) use ($page) {
        return '<a href="?page=' . $p . '" class="' . ($page === $p ? 'on' : '') . '">' . $label . '</a>';
    };
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>EVOTE Exchange</title>
<style>
:root {
    --bg: #0a0d16; --panel: #111727; --panel2: #151c2f; --line: #222b42; --ink: #e7ecf6; --mut: #8b97b4;
    --accent: #22d3ee; --accent2: #6366f1; --up: #16c784; --down: #ea3943; --warn: #f59e0b;
}
* { box-sizing: border-box; }
html, body { margin: 0; }
body {
    font: 14px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: var(--ink);
    background: radial-gradient(1100px 500px at 85% -10%, rgba(99,102,241,.14), transparent),
                radial-gradient(900px 500px at -10% 0%, rgba(34,211,238,.08), transparent), var(--bg);
    min-height: 100vh;
}
a { color: var(--accent); text-decoration: none; }
a:hover { text-decoration: underline; }
.topbar { position: sticky; top: 0; z-index: 20; display: flex; align-items: center; gap: 18px; flex-wrap: wrap;
    padding: 10px 20px; background: rgba(10,13,22,.88); backdrop-filter: blur(8px); border-bottom: 1px solid var(--line); }
.logo { font-weight: 800; letter-spacing: .14em; font-size: 15px; color: var(--ink); }
.logo span { color: var(--accent); }
.logo:hover { text-decoration: none; }
nav.main { display: flex; gap: 4px; flex-wrap: wrap; }
nav.main a { color: var(--mut); padding: 6px 12px; border-radius: 8px; font-weight: 600; }
nav.main a:hover { color: var(--ink); background: var(--panel2); text-decoration: none; }
nav.main a.on { color: var(--ink); background: var(--panel2); }
.topbar .right { margin-left: auto; display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.chip { border: 1px solid var(--line); border-radius: 999px; padding: 4px 12px; font-size: 12.5px; color: var(--mut); background: var(--panel); }
.chip b { color: var(--ink); }
.wrap { max-width: 1320px; margin: 0 auto; padding: 18px 20px 60px; }
h1 { font-size: 22px; margin: 6px 0 14px; letter-spacing: -.01em; }
h2 { font-size: 15px; margin: 22px 0 10px; color: var(--mut); text-transform: uppercase; letter-spacing: .08em; }
.card { background: linear-gradient(180deg, var(--panel2), var(--panel)); border: 1px solid var(--line); border-radius: 14px; padding: 14px 16px; }
.card h3 { margin: 0 0 10px; font-size: 12px; letter-spacing: .1em; text-transform: uppercase; color: var(--mut); }
.tablebox { overflow-x: auto; }
table { border-collapse: collapse; width: 100%; margin: 8px 0; font-size: 13px; font-variant-numeric: tabular-nums; }
th, td { border-bottom: 1px solid var(--line); padding: 7px 8px; text-align: left; vertical-align: middle; }
th { color: var(--mut); font-weight: 600; font-size: 11.5px; text-transform: uppercase; letter-spacing: .06em; background: transparent; }
tr:hover td { background: rgba(255,255,255,.015); }
input, select, textarea, button { font: inherit; color: var(--ink); }
input, select, textarea { width: 100%; max-width: 520px; padding: 9px 11px; margin: 4px 0; background: #070a12; border: 1px solid var(--line); border-radius: 9px; }
input:focus, select:focus, textarea:focus { outline: none; border-color: var(--accent); }
form.inline input, form.inline select { width: auto; }
button { padding: 8px 14px; margin: 4px 0; border: 1px solid var(--line); background: #1a2340; border-radius: 9px; cursor: pointer; font-weight: 600; }
button:hover { border-color: var(--accent); }
button.buy { background: var(--up); border-color: var(--up); color: #04150d; }
button.sell { background: var(--down); border-color: var(--down); color: #fff; }
.flash { padding: 10px 14px; border-radius: 10px; margin: 0 0 14px; border: 1px solid; }
.flash.success { background: rgba(22,199,132,.1); border-color: rgba(22,199,132,.4); }
.flash.error { background: rgba(234,57,67,.1); border-color: rgba(234,57,67,.4); }
form.inline { display: inline; }
.small { font-size: 12.5px; color: var(--mut); }
code { font-size: 12px; word-break: break-all; color: #c7d2fe; }
.up { color: var(--up); } .down { color: var(--down); } .mut { color: var(--mut); }
.mono { font-family: ui-monospace, Menlo, Consolas, monospace; }
.authbox { max-width: 420px; margin: 40px auto; }
.authbox input { max-width: none; }
.authbox button { width: 100%; background: linear-gradient(90deg, var(--accent2), var(--accent)); border: 0; color: #04101c; padding: 11px; }
/* market */
.mkt td.sym { font-weight: 700; }
.mkt td.sym small { display: block; color: var(--mut); font-weight: 400; }
.spark { width: 120px; height: 32px; display: block; }
.btn-trade { display: inline-block; padding: 6px 14px; border-radius: 8px; background: #1a2340; border: 1px solid var(--line); color: var(--ink); font-weight: 600; }
.btn-trade:hover { border-color: var(--accent); text-decoration: none; }
/* trade page */
.tickerbar { display: flex; gap: 22px; align-items: baseline; flex-wrap: wrap; margin-bottom: 14px; }
.tickerbar .pair { font-size: 22px; font-weight: 800; }
.tickerbar .pair small { color: var(--mut); font-weight: 600; }
.tickerbar .last { font-size: 22px; font-weight: 700; font-variant-numeric: tabular-nums; }
.tickerbar .stat { font-size: 12px; color: var(--mut); }
.tickerbar .stat b { display: block; color: var(--ink); font-size: 13.5px; font-variant-numeric: tabular-nums; }
.tradegrid { display: grid; grid-template-columns: minmax(0, 1fr) 300px; gap: 14px; }
.tradegrid2 { display: grid; grid-template-columns: 340px minmax(0, 1fr); gap: 14px; margin-top: 14px; }
@media (max-width: 980px) { .tradegrid, .tradegrid2 { grid-template-columns: 1fr; } }
.charthead { display: flex; gap: 6px; align-items: center; flex-wrap: wrap; margin-bottom: 8px; }
.charthead button { padding: 4px 10px; margin: 0; font-size: 12px; background: transparent; }
.charthead button.on { background: #1a2340; border-color: var(--accent); }
.charthead .ohlc { margin-left: auto; font-size: 12px; color: var(--mut); font-variant-numeric: tabular-nums; }
.chartbox { position: relative; height: 420px; }
@media (max-width: 600px) { .chartbox { height: 300px; } }
.chartbox canvas { position: absolute; inset: 0; width: 100%; height: 100%; display: block; }
.chartbox .empty { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; color: var(--mut); pointer-events: none; }
.chartbox .empty[hidden], [hidden] { display: none !important; }   /* the hidden attribute must win over display:flex */
.book { font-size: 12.5px; font-variant-numeric: tabular-nums; }
.book .row { position: relative; display: grid; grid-template-columns: 1fr 1fr 1fr; padding: 2px 6px; cursor: pointer; }
.book .row:hover { background: rgba(255,255,255,.04); }
.book .row span { position: relative; z-index: 1; text-align: right; } .book .row span:first-child { text-align: left; }
.book .row i { position: absolute; top: 0; bottom: 0; right: 0; z-index: 0; }
.book .ask i { background: rgba(234,57,67,.14); } .book .bid i { background: rgba(22,199,132,.14); }
.book .ask span:first-child { color: var(--down); } .book .bid span:first-child { color: var(--up); }
.book .hdr { display: grid; grid-template-columns: 1fr 1fr 1fr; padding: 2px 6px; color: var(--mut); font-size: 11px; text-transform: uppercase; }
.book .hdr span { text-align: right; } .book .hdr span:first-child { text-align: left; }
.book .mid { padding: 8px 6px; font-size: 16px; font-weight: 700; border-top: 1px solid var(--line); border-bottom: 1px solid var(--line); margin: 4px 0; }
.book .mid small { font-size: 11.5px; color: var(--mut); font-weight: 400; margin-left: 6px; }
.sidetabs { display: grid; grid-template-columns: 1fr 1fr; gap: 6px; margin-bottom: 8px; }
.sidetabs button { margin: 0; }
.sidetabs button.on.b { background: var(--up); border-color: var(--up); color: #04150d; }
.sidetabs button.on.s { background: var(--down); border-color: var(--down); color: #fff; }
.orderform label { display: block; font-size: 11.5px; color: var(--mut); text-transform: uppercase; letter-spacing: .06em; margin-top: 8px; }
.orderform input { max-width: none; }
.pcts { display: grid; grid-template-columns: repeat(4, 1fr); gap: 6px; margin-top: 6px; }
.pcts button { margin: 0; padding: 5px 0; font-size: 12px; background: transparent; }
.orderform .total { margin-top: 8px; font-size: 13px; color: var(--mut); }
.orderform .total b { color: var(--ink); }
.orderform button.submit { width: 100%; margin-top: 10px; padding: 11px; }
.trades { font-size: 12.5px; font-variant-numeric: tabular-nums; max-height: 360px; overflow-y: auto; }
.trades .row { display: grid; grid-template-columns: 1fr 1fr 1fr; padding: 2px 6px; }
.trades .row span:not(:first-child) { text-align: right; }
.trades .buy span:first-child { color: var(--up); } .trades .sell span:first-child { color: var(--down); }
.badge { display: inline-block; padding: 1px 8px; border-radius: 999px; font-size: 11px; font-weight: 700; }
.badge.buy { background: rgba(22,199,132,.15); color: var(--up); } .badge.sell { background: rgba(234,57,67,.15); color: var(--down); }
</style>
</head>
<body>
<header class="topbar">
    <a class="logo" href="?page=market">EVOTE <span>EXCHANGE</span></a>
    <nav class="main">
        <?= $nav('market', 'Markets') ?>
        <?php if ($user): ?><?= $nav('dashboard', 'Wallet') ?><?php endif; ?>
        <?php if ($user && (int)$user['is_admin']): ?><?= $nav('admin', 'Admin') ?><?php endif; ?>
    </nav>
    <div class="right">
        <?php if (!$user): ?>
            <?= $nav('login', 'Log in') ?> <a href="?page=register" class="btn-trade">Register</a>
        <?php else: ?>
            <span class="chip"><b><?= evoteFmt($evoteAvail) ?></b> EVOTE</span>
            <span class="chip"><?= h($user['email']) ?></span>
            <form method="post" action="?page=market" class="inline">
                <input type="hidden" name="action" value="logout">
                <?= csrfField() ?>
                <button>Log out</button>
            </form>
        <?php endif; ?>
    </div>
</header>
<main class="wrap">
<?php
}

function renderFooter(): void
{
    echo '</main></body></html>';
}

function renderLogin(): void
{
?>
<div class="authbox card">
<h1>Log in</h1>
<form method="post" action="?page=login">
    <input type="hidden" name="action" value="login">
    <?= csrfField() ?>
    <div><input type="email" name="email" placeholder="Email" required></div>
    <div><input type="password" name="password" placeholder="Password" required></div>
    <div><button>Log in</button></div>
</form>
<p class="small">No account yet? <a href="?page=register">Register</a></p>
</div>
<?php
}

function renderRegister(): void
{
?>
<div class="authbox card">
<h1>Create account</h1>
<form method="post" action="?page=register">
    <input type="hidden" name="action" value="register">
    <?= csrfField() ?>
    <div><input type="email" name="email" placeholder="Email" required></div>
    <div><input type="password" name="password" placeholder="Password, min 8 chars" required></div>
    <div><button>Register</button></div>
</form>
<p class="small">Already have one? <a href="?page=login">Log in</a></p>
</div>
<?php
}

function renderMarket(PDO $pdo, ?array $user): void
{
    $coins = fetch_all($pdo, "SELECT * FROM coins ORDER BY (status = 'active') DESC, id ASC");
?>
<h1>Markets</h1>
<?php if (!$coins): ?>
    <div class="card"><p class="mut">No coins listed yet. The admin can list coins in the admin panel.</p></div>
<?php else: ?>
    <div class="card tablebox">
    <table class="mkt">
        <tr><th>Market</th><th>Last price</th><th>24h change</th><th>24h high / low</th><th>24h volume</th><th>Last 24h</th><th></th></tr>
        <?php foreach ($coins as $coin):
            $t = coinTicker($pdo, $coin);
            $closes = array_column(coinCandles($pdo, $coin, 3600, 24)['candles'], 4);
            $upDay = $t['change_pct'] >= 0; ?>
            <tr>
                <td class="sym"><?= h($coin['symbol']) ?> <span class="mut">/ <?= QUOTE_ASSET ?></span><small><?= h($coin['name']) ?><?= $coin['status'] !== 'active' ? ' · inactive' : '' ?></small></td>
                <td class="mono"><?= fnum($t['last']) ?></td>
                <td class="<?= $upDay ? 'up' : 'down' ?>"><?= ($upDay ? '+' : '') . number_format($t['change_pct'], 2) ?>%</td>
                <td class="mono mut"><?= fnum($t['high']) ?> / <?= fnum($t['low']) ?></td>
                <td class="mono"><?= fnum($t['volume'], 2) ?> <span class="mut"><?= h($coin['symbol']) ?></span><br><span class="mut small"><?= fnum($t['quote_volume'], 3) ?> EVOTE</span></td>
                <td><?= sparkline($closes, $upDay) ?></td>
                <td><a class="btn-trade" href="?page=trade&coin=<?= (int)$coin['id'] ?>">Trade</a></td>
            </tr>
        <?php endforeach; ?>
    </table>
    </div>
<?php endif; ?>
<?php
}

function renderTrade(PDO $pdo, ?array $user): void
{
    $coinId = (int)($_GET['coin'] ?? 0);
    $coin = fetch_one($pdo, "SELECT * FROM coins WHERE id = ?", [$coinId]);

    if (!$coin) {
        echo '<div class="card"><p>Coin not found.</p></div>';
        return;
    }

    $t = coinTicker($pdo, $coin);
    $upDay = $t['change_pct'] >= 0;
    $quoteBal = $baseBal = ['available' => 0, 'reserved' => 0];
    if ($user) {
        $quoteBal = fetch_one($pdo, "SELECT available, reserved FROM balances WHERE user_id = ? AND asset = ?", [(int)$user['id'], QUOTE_ASSET]) ?: $quoteBal;
        $baseBal = fetch_one($pdo, "SELECT available, reserved FROM balances WHERE user_id = ? AND asset = ?", [(int)$user['id'], $coin['symbol']]) ?: $baseBal;
    }
?>
<div class="tickerbar">
    <div class="pair"><?= h($coin['symbol']) ?> <small>/ <?= QUOTE_ASSET ?></small></div>
    <div class="last <?= $upDay ? 'up' : 'down' ?>" id="tkLast"><?= fnum($t['last']) ?></div>
    <div class="stat">24h change<b id="tkChg" class="<?= $upDay ? 'up' : 'down' ?>"><?= ($upDay ? '+' : '') . number_format($t['change_pct'], 2) ?>%</b></div>
    <div class="stat">24h high<b id="tkHi"><?= fnum($t['high']) ?></b></div>
    <div class="stat">24h low<b id="tkLo"><?= fnum($t['low']) ?></b></div>
    <div class="stat">24h volume<b id="tkVol"><?= fnum($t['volume'], 2) ?> <?= h($coin['symbol']) ?></b></div>
    <div class="stat"><?= h($coin['name']) ?><b><?= $coin['status'] === 'active' ? 'Trading' : 'Inactive' ?><?= (int)$coin['bot_enabled'] ? ' · market maker on' : '' ?></b></div>
</div>
<?php if ($coin['status'] !== 'active'): ?><div class="flash error">This coin is inactive. Trading is disabled.</div><?php endif; ?>

<div class="tradegrid">
    <div class="card">
        <div class="charthead" id="tfBtns">
            <?php foreach ([60 => '1m', 300 => '5m', 900 => '15m', 3600 => '1h', 14400 => '4h', 86400 => '1d'] as $sec => $lbl): ?>
                <button type="button" data-tf="<?= $sec ?>" class="<?= $sec === 300 ? 'on' : '' ?>"><?= $lbl ?></button>
            <?php endforeach; ?>
            <span class="ohlc" id="ohlc"></span>
        </div>
        <div class="chartbox"><canvas id="chart"></canvas><div class="empty" id="chartEmpty" hidden>No trades yet - the chart fills in as people trade.</div></div>
    </div>
    <div class="card">
        <h3>Order book</h3>
        <div class="book">
            <div class="hdr"><span>Price</span><span>Amount</span><span>Total</span></div>
            <div id="asks"></div>
            <div class="mid" id="bookMid"><?= fnum($t['last']) ?><small id="spread"></small></div>
            <div id="bids"></div>
        </div>
    </div>
</div>

<div class="tradegrid2">
    <div class="card orderform">
        <h3>Place order</h3>
        <?php if ($user): ?>
        <div class="sidetabs"><button type="button" class="b on" data-side="buy">Buy</button><button type="button" class="s" data-side="sell">Sell</button></div>
        <form method="post" action="?page=trade&coin=<?= (int)$coin['id'] ?>" id="orderForm">
            <input type="hidden" name="action" value="place_order">
            <input type="hidden" name="coin_id" value="<?= (int)$coin['id'] ?>">
            <input type="hidden" name="side" id="sideInput" value="buy">
            <?= csrfField() ?>
            <label>Price (EVOTE per <?= h($coin['symbol']) ?>)</label>
            <input type="number" name="price" id="priceIn" step="any" min="0" value="<?= h(fnum($t['last'])) ?>" required>
            <label>Amount (<?= h($coin['symbol']) ?>)</label>
            <input type="number" name="amount" id="amountIn" step="any" min="0" placeholder="0" required>
            <div class="pcts"><button type="button" data-pct="25">25%</button><button type="button" data-pct="50">50%</button><button type="button" data-pct="75">75%</button><button type="button" data-pct="100">Max</button></div>
            <div class="total">Total: <b id="totalOut">0</b> EVOTE</div>
            <div class="total small">Available: <b id="availOut"></b></div>
            <button class="submit buy" id="submitBtn">Buy <?= h($coin['symbol']) ?></button>
        </form>
        <p class="small">Limit order: it fills against the book at your price or better; the rest waits in the book until filled or cancelled. Click a price in the book to use it.</p>
        <?php else: ?>
            <p><a href="?page=login">Log in</a> or <a href="?page=register">register</a> to trade.</p>
        <?php endif; ?>
    </div>
    <div class="card">
        <h3>Recent trades</h3>
        <div class="trades"><div class="hdr book"><div class="hdr"><span>Price</span><span>Amount</span><span>Time</span></div></div><div id="tradeList"></div></div>
    </div>
</div>

<?php if ($user):
    $myOrders = fetch_all($pdo, "SELECT * FROM orders WHERE user_id = ? AND coin_id = ? AND status IN ('open','partial') ORDER BY id DESC LIMIT 50", [(int)$user['id'], $coinId]); ?>
<div class="card" style="margin-top:14px">
    <h3>My open orders</h3>
    <?php if (!$myOrders): ?><p class="small">No open orders in this market.</p><?php else: ?>
    <div class="tablebox"><table>
        <tr><th>ID</th><th>Side</th><th>Price</th><th>Amount</th><th>Filled</th><th>Status</th><th></th></tr>
        <?php foreach ($myOrders as $order): ?>
        <tr>
            <td class="mut">#<?= (int)$order['id'] ?></td>
            <td><span class="badge <?= h($order['side']) ?>"><?= h($order['side']) ?></span></td>
            <td class="mono"><?= fnum($order['price']) ?></td>
            <td class="mono"><?= fnum($order['amount']) ?></td>
            <td class="mono"><?= fnum($order['filled']) ?></td>
            <td><?= h($order['status']) ?></td>
            <td>
                <form method="post" action="?page=trade&coin=<?= (int)$coin['id'] ?>" class="inline">
                    <input type="hidden" name="action" value="cancel_order">
                    <input type="hidden" name="order_id" value="<?= (int)$order['id'] ?>">
                    <input type="hidden" name="coin_id" value="<?= (int)$coin['id'] ?>">
                    <?= csrfField() ?>
                    <button>Cancel</button>
                </form>
            </td>
        </tr>
        <?php endforeach; ?>
    </table></div>
    <?php endif; ?>
</div>
<?php endif; ?>

<script>
(() => {
const COIN = <?= (int)$coin['id'] ?>, SYM = <?= json_encode($coin['symbol']) ?>;
const BAL = { buy: <?= json_encode((float)$quoteBal['available']) ?>, sell: <?= json_encode((float)$baseBal['available']) ?> };
const $ = id => document.getElementById(id);
const css = n => getComputedStyle(document.documentElement).getPropertyValue(n).trim();
const fmt = (v, d = 8) => { if (!isFinite(v)) return '-'; let s = Number(v).toFixed(d); if (s.includes('.')) s = s.replace(/0+$/, '').replace(/\.$/, ''); return s; };
let TF = 300, DATA = null, HOVER = -1;

/* ---------------- candlestick chart (canvas, no libraries) ---------------- */
const cv = $('chart'), ctx = cv.getContext('2d');
function draw() {
    const dpr = window.devicePixelRatio || 1, W = cv.clientWidth, H = cv.clientHeight;
    if (cv.width !== W * dpr || cv.height !== H * dpr) { cv.width = W * dpr; cv.height = H * dpr; }
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0); ctx.clearRect(0, 0, W, H);
    if (!DATA) return;
    const C = DATA.candles, n = C.length; if (!n) return;
    $('chartEmpty').hidden = DATA.has_trades;
    const padR = 66, padB = 22, volH = Math.round((H - padB) * 0.2), priceH = H - padB - volH - 6, plotW = W - padR;
    let hi = -Infinity, lo = Infinity, vmax = 0;
    for (const c of C) { hi = Math.max(hi, c[2]); lo = Math.min(lo, c[3]); vmax = Math.max(vmax, c[5]); }
    if (hi === lo) { hi *= 1.01; lo *= 0.99; if (hi === lo) { hi = 1; lo = 0; } }
    const pad = (hi - lo) * 0.08; hi += pad; lo -= pad;
    const y = p => 6 + (hi - p) / (hi - lo) * (priceH - 6);
    const step = plotW / n, bw = Math.max(1, Math.min(14, step * 0.7));
    const grid = css('--line'), mut = css('--mut'), up = css('--up'), down = css('--down');
    ctx.font = '11px system-ui, sans-serif'; ctx.textBaseline = 'middle';
    // grid + price labels
    for (let i = 0; i <= 5; i++) {
        const p = lo + (hi - lo) * i / 5, yy = Math.round(y(p)) + .5;
        ctx.strokeStyle = grid; ctx.lineWidth = 1; ctx.beginPath(); ctx.moveTo(0, yy); ctx.lineTo(plotW, yy); ctx.stroke();
        ctx.fillStyle = mut; ctx.textAlign = 'left'; ctx.fillText(fmt(p, 6), plotW + 6, yy);
    }
    // time labels
    ctx.textAlign = 'center';
    const every = Math.max(1, Math.ceil(n / Math.max(2, Math.floor(plotW / 90))));
    for (let i = 0; i < n; i += every) {
        const d = new Date(C[i][0] * 1000), x = i * step + step / 2;
        const lbl = TF >= 86400 ? d.toLocaleDateString([], { month: 'short', day: 'numeric' }) : d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
        ctx.fillStyle = mut; ctx.fillText(lbl, x, H - padB / 2);
    }
    // candles + volume
    for (let i = 0; i < n; i++) {
        const [, o, h, l, c, v] = C[i], x = i * step + step / 2, col = c >= o ? up : down;
        ctx.strokeStyle = col; ctx.fillStyle = col;
        ctx.beginPath(); ctx.moveTo(Math.round(x) + .5, y(h)); ctx.lineTo(Math.round(x) + .5, y(l)); ctx.stroke();
        const top = y(Math.max(o, c)), bh = Math.max(1, Math.abs(y(o) - y(c)));
        ctx.fillRect(Math.round(x - bw / 2), top, Math.round(bw), bh);
        if (vmax > 0 && v > 0) {
            const vh = v / vmax * volH; ctx.globalAlpha = .35;
            ctx.fillRect(Math.round(x - bw / 2), H - padB - vh, Math.round(bw), vh); ctx.globalAlpha = 1;
        }
    }
    // last price line
    const last = C[n - 1][4], ly = Math.round(y(last)) + .5, lcol = last >= C[n - 1][1] ? up : down;
    ctx.setLineDash([4, 4]); ctx.strokeStyle = lcol; ctx.beginPath(); ctx.moveTo(0, ly); ctx.lineTo(plotW, ly); ctx.stroke(); ctx.setLineDash([]);
    ctx.fillStyle = lcol; ctx.fillRect(plotW + 1, ly - 9, padR - 2, 18);
    ctx.fillStyle = '#fff'; ctx.textAlign = 'left'; ctx.fillText(fmt(last, 6), plotW + 6, ly);
    // crosshair + candle info
    const k = HOVER >= 0 && HOVER < n ? HOVER : n - 1;
    if (HOVER >= 0 && HOVER < n) {
        const x = Math.round(k * step + step / 2) + .5;
        ctx.strokeStyle = mut; ctx.globalAlpha = .5; ctx.beginPath(); ctx.moveTo(x, 0); ctx.lineTo(x, H - padB); ctx.stroke(); ctx.globalAlpha = 1;
    }
    const c = C[k], d = new Date(c[0] * 1000);
    $('ohlc').innerHTML = `${d.toLocaleString([], { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' })} &nbsp;O <b>${fmt(c[1], 6)}</b> H <b>${fmt(c[2], 6)}</b> L <b>${fmt(c[3], 6)}</b> C <b class="${c[4] >= c[1] ? 'up' : 'down'}">${fmt(c[4], 6)}</b> V <b>${fmt(c[5], 2)}</b>`;
}
cv.addEventListener('mousemove', e => { if (!DATA) return; const r = cv.getBoundingClientRect(); HOVER = Math.floor((e.clientX - r.left) / ((r.width - 66) / DATA.candles.length)); draw(); });
cv.addEventListener('mouseleave', () => { HOVER = -1; draw(); });
window.addEventListener('resize', draw);

/* ---------------- order book / trades / ticker ---------------- */
function bookRows(rows, cls, reverse) {
    let cum = 0; const out = rows.map(r => { cum += r[1]; return [r[0], r[1], cum]; });
    const max = out.length ? out[out.length - 1][2] : 1;
    const html = out.map(r => `<div class="row ${cls}" data-price="${r[0]}"><i style="width:${(r[2] / max * 100).toFixed(1)}%"></i><span>${fmt(r[0])}</span><span>${fmt(r[1], 4)}</span><span>${fmt(r[2], 4)}</span></div>`);
    return (reverse ? html.reverse() : html).join('') || `<div class="row mut"><span>no ${cls === 'ask' ? 'asks' : 'bids'}</span></div>`;
}
function render(d) {
    DATA = d; draw();
    const t = d.ticker, upDay = t.change_pct >= 0;
    $('tkLast').textContent = fmt(t.last); $('tkLast').className = 'last ' + (upDay ? 'up' : 'down');
    $('tkChg').textContent = (upDay ? '+' : '') + t.change_pct.toFixed(2) + '%'; $('tkChg').className = upDay ? 'up' : 'down';
    $('tkHi').textContent = fmt(t.high); $('tkLo').textContent = fmt(t.low); $('tkVol').textContent = fmt(t.volume, 2) + ' ' + SYM;
    $('asks').innerHTML = bookRows(d.book.asks, 'ask', true); $('bids').innerHTML = bookRows(d.book.bids, 'bid', false);
    const a = d.book.asks[0], b = d.book.bids[0];
    $('bookMid').firstChild.textContent = fmt(t.last);
    $('spread').textContent = a && b ? 'spread ' + fmt(a[0] - b[0]) + ' (' + ((a[0] - b[0]) / a[0] * 100).toFixed(2) + '%)' : '';
    $('tradeList').innerHTML = d.trades.map(x => `<div class="row ${x.side}"><span>${fmt(x.price)}</span><span>${fmt(x.amount, 4)}</span><span class="mut">${new Date(x.ts * 1000).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' })}</span></div>`).join('') || '<div class="row mut"><span>no trades yet</span></div>';
    document.querySelectorAll('.book .row[data-price]').forEach(r => r.onclick = () => { const p = $('priceIn'); if (p) { p.value = fmt(+r.dataset.price); total(); } });
}
async function load() {
    try {
        const r = await fetch('?page=api&fn=coin&coin=' + COIN + '&tf=' + TF, { cache: 'no-store' });
        const d = await r.json(); if (d.ok) render(d);
    } catch (e) { /* next poll retries */ }
}
document.querySelectorAll('#tfBtns [data-tf]').forEach(b => b.onclick = () => {
    TF = +b.dataset.tf; document.querySelectorAll('#tfBtns [data-tf]').forEach(x => x.classList.toggle('on', x === b)); HOVER = -1; load();
});

/* ---------------- order form ---------------- */
let SIDE = 'buy';
function total() {
    const p = parseFloat(($('priceIn') || {}).value) || 0, a = parseFloat(($('amountIn') || {}).value) || 0;
    if ($('totalOut')) $('totalOut').textContent = fmt(p * a, 6);
}
function setSide(s) {
    SIDE = s; $('sideInput').value = s;
    document.querySelectorAll('.sidetabs button').forEach(b => b.classList.toggle('on', b.dataset.side === s));
    const btn = $('submitBtn'); btn.className = 'submit ' + s; btn.textContent = (s === 'buy' ? 'Buy ' : 'Sell ') + SYM;
    $('availOut').textContent = s === 'buy' ? fmt(BAL.buy, 6) + ' EVOTE' : fmt(BAL.sell, 4) + ' ' + SYM;
}
if ($('orderForm')) {
    document.querySelectorAll('.sidetabs button').forEach(b => b.onclick = () => setSide(b.dataset.side));
    document.querySelectorAll('.pcts [data-pct]').forEach(b => b.onclick = () => {
        const pct = +b.dataset.pct / 100, p = parseFloat($('priceIn').value) || 0;
        const amt = SIDE === 'buy' ? (p > 0 ? BAL.buy * pct / p : 0) : BAL.sell * pct;
        $('amountIn').value = Math.floor(amt * 1e8) / 1e8; total();
    });
    $('priceIn').oninput = total; $('amountIn').oninput = total;
    setSide('buy');
}
load(); setInterval(load, 5000);
})();
</script>
<?php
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

    $keys = fetch_all($pdo, "SELECT * FROM api_keys WHERE user_id = ? AND revoked = 0 ORDER BY id DESC", [(int)$user['id']]);
    $newKey = $_SESSION['new_api_key'] ?? null;
    unset($_SESSION['new_api_key']);
    ?>
    <h2>API keys (for bots and apps)</h2>
    <?php if ($newKey): ?>
        <div class="flash success">Your new API key - copy it now, it is shown only once:<br><code id="newApiKey" style="font-size:14px"><?= h($newKey) ?></code></div>
    <?php endif; ?>
    <p class="small">Bots use a key with <code>Authorization: Bearer KEY</code>. "Read" keys see balances, orders and trades; "trade" keys can also place and cancel orders. Withdrawals are never possible with a key. Anyone with a trade key can trade your balance - keep it secret, revoke it if it leaks.</p>
    <?php if ($keys): ?>
    <div class="tablebox"><table>
        <tr><th>Label</th><th>Key id</th><th>Permission</th><th>Created</th><th>Last used</th><th></th></tr>
        <?php foreach ($keys as $k): ?>
        <tr>
            <td><?= h($k['label'] ?: '-') ?></td><td class="mono"><?= h($k['key_id']) ?></td><td><?= h($k['perms']) ?></td>
            <td class="mut"><?= gmdate('Y-m-d H:i', (int)$k['created_at']) ?> UTC</td><td class="mut"><?= (int)$k['last_used'] ? gmdate('Y-m-d H:i', (int)$k['last_used']) . ' UTC' : 'never' ?></td>
            <td><form method="post" action="?page=dashboard" class="inline"><input type="hidden" name="action" value="api_key_revoke"><input type="hidden" name="key_id" value="<?= h($k['key_id']) ?>"><?= csrfField() ?><button>Revoke</button></form></td>
        </tr>
        <?php endforeach; ?>
    </table></div>
    <?php endif; ?>
    <form method="post" action="?page=dashboard" class="inline">
        <input type="hidden" name="action" value="api_key_create">
        <?= csrfField() ?>
        <input type="text" name="label" placeholder="label, e.g. my bot" maxlength="40" style="max-width:220px">
        <select name="perms" style="max-width:160px"><option value="read">read only</option><option value="trade">read + trade</option></select>
        <button>Create API key</button>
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

if (!$isCli && ($_GET['page'] ?? '') === 'api') {
    // API: stateless (no session, no CSRF - authenticated per request with an API key, never a cookie)
    $pdo = initDb();
    ensureSeed($pdo);
    handleApi($pdo);
}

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