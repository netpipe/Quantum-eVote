<?php
declare(strict_types=1);

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

/*
    Settings live in auction-settings.php next to this file. It is created on the first run with a
    random APP_KEY (it encrypts messages and shipping addresses: keep it, back it up, never share it)
    and a random first admin password (log in as admin with it; you must change it right away).
*/
$settingsFile = __DIR__ . '/auction-settings.php';
if (!is_file($settingsFile)) {
    $firstPw = bin2hex(random_bytes(6));
    $code = "<?php\n"
        . "// auction site settings - created " . gmdate('Y-m-d H:i') . " UTC\n"
        . "define('APP_KEY', '" . bin2hex(random_bytes(32)) . "');   // encrypts messages + addresses: KEEP IT, never share it\n"
        . "define('APP_NAME', 'EVOTE Auctions');\n"
        . "define('CURRENCY', 'EVOTE');\n"
        . "define('BASE_URL', '');                 // e.g. https://auctions.example.com (used in share links; empty = this server's name)\n"
        . "define('ADMIN_FIRST_PASSWORD', '" . $firstPw . "');   // first login as 'admin'; you must change it then\n"
        . "define('ESCROW_AUTO_RELEASE_DAYS', 30);  // a shipped order is paid to the seller after this many days without a dispute\n";
    if (@file_put_contents($settingsFile, $code, LOCK_EX) === false) {
        http_response_code(500);
        exit('Cannot create auction-settings.php: make this folder writable by PHP (the database is stored here too).');
    }
    @chmod($settingsFile, 0640);
}
require $settingsFile;
defined('APP_NAME') || define('APP_NAME', 'EVOTE Auctions');
defined('CURRENCY') || define('CURRENCY', 'EVOTE');
defined('BASE_URL') || define('BASE_URL', '');
defined('ADMIN_FIRST_PASSWORD') || define('ADMIN_FIRST_PASSWORD', '');
defined('ESCROW_AUTO_RELEASE_DAYS') || define('ESCROW_AUTO_RELEASE_DAYS', 30);
if (!defined('APP_KEY') || strlen((string)APP_KEY) < 32 || strpos((string)APP_KEY, 'CHANGE_ME') !== false) {
    http_response_code(500);
    exit('APP_KEY in auction-settings.php must be a long random value.');
}

/*
    SQLite database file (the .htaccess in this folder blocks web access to it).
    For production you can also move it outside the web root.
*/
define('DB_FILE', __DIR__ . '/.token_auction.sqlite');
define('ADMIN_USERNAME', 'admin');

function db(): PDO
{
    static $pdo = null;

    if ($pdo === null) {
        $pdo = new PDO('sqlite:' . DB_FILE);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA journal_mode = WAL');
    }

    return $pdo;
}

function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

function one(string $sql, array $params = []): ?array
{
    $row = q($sql, $params)->fetch();
    return $row === false ? null : $row;
}

function all(string $sql, array $params = []): array
{
    return q($sql, $params)->fetchAll();
}

function now(): string
{
    return gmdate('Y-m-d H:i:s');
}

function ts(?string $sqliteDateTime): int
{
    if (!$sqliteDateTime) {
        return 0;
    }

    return (int)strtotime($sqliteDateTime . ' UTC');
}

function e($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function redirect(string $to): void
{
    header('Location: ' . $to);
    exit;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function verify_csrf(): void
{
    $sent = (string)($_POST['csrf'] ?? '');

    if (!hash_equals($_SESSION['csrf'] ?? '', $sent)) {
        http_response_code(419);
        exit('Invalid CSRF token. Go back, refresh the page, and try again.');
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verify_csrf();
}

function flash(?string $msg = null, string $type = 'success'): string
{
    if ($msg !== null) {
        $_SESSION['flash'][] = ['msg' => $msg, 'type' => $type];
        return '';
    }

    $out = '';

    if (!empty($_SESSION['flash'])) {
        foreach ($_SESSION['flash'] as $f) {
            $out .= '<div class="alert ' . e($f['type']) . '">' . e($f['msg']) . '</div>';
        }
        unset($_SESSION['flash']);
    }

    return $out;
}

function encrypt_text(string $plain): string
{
    if ($plain === '') {
        return '';
    }

    if (!function_exists('openssl_encrypt')) {
        return 'b64:' . base64_encode($plain);
    }

    $key = hash('sha256', APP_KEY, true);
    $iv = random_bytes(12);
    $tag = '';

    $cipher = openssl_encrypt(
        $plain,
        'aes-256-gcm',
        $key,
        OPENSSL_RAW_DATA,
        $iv,
        $tag
    );

    return base64_encode($iv . $tag . $cipher);
}

function decrypt_text(?string $data): string
{
    if (!$data) {
        return '';
    }

    if (strpos($data, 'b64:') === 0) {
        $decoded = base64_decode(substr($data, 4), true);
        return $decoded === false ? '' : $decoded;
    }

    if (!function_exists('openssl_decrypt')) {
        return '';
    }

    $raw = base64_decode($data, true);

    if ($raw === false || strlen($raw) < 28) {
        return '';
    }

    $iv = substr($raw, 0, 12);
    $tag = substr($raw, 12, 16);
    $cipher = substr($raw, 28);
    $key = hash('sha256', APP_KEY, true);

    $plain = openssl_decrypt(
        $cipher,
        'aes-256-gcm',
        $key,
        OPENSSL_RAW_DATA,
        $iv,
        $tag
    );

    return $plain === false ? '' : $plain;
}

function current_user(bool $refresh = false): ?array
{
    static $user = false;

    if ($refresh) {
        $user = false;
    }

    if ($user === false) {
        $user = null;

        if (!empty($_SESSION['uid'])) {
            $row = one('SELECT * FROM users WHERE id = ?', [(int)$_SESSION['uid']]);
            if ($row) {
                $user = $row;
            }
        }
    }

    return $user;
}

function require_login(): array
{
    $u = current_user();

    if (!$u) {
        redirect('?a=login');
    }

    return $u;
}

function require_admin(): array
{
    $u = require_login();

    if ($u['role'] !== 'admin') {
        http_response_code(403);
        exit('Admin only.');
    }

    return $u;
}

function login_user(array $user): void
{
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$user['id'];
    current_user(true);
}

/* whole coins only: amounts are integers everywhere */
function units($v): int
{
    $s = trim((string)$v);
    if (!preg_match('/^\d{1,12}$/', $s)) {
        return -1;                                   // not a whole, positive number
    }
    return (int)$s;
}

function money($v): string
{
    return number_format((int)$v) . ' ' . CURRENCY;
}

/* one transaction that takes the write lock first (two bids at the same moment are done one after
   the other). Nested calls join the outer one. Never redirect() inside: return, then redirect. */
function tx(callable $fn)
{
    static $depth = 0;
    if ($depth > 0) {
        return $fn();
    }
    $depth++;
    db()->exec('BEGIN IMMEDIATE');
    try {
        $r = $fn();
        db()->exec('COMMIT');
        $depth--;
        return $r;
    } catch (Throwable $ex) {
        db()->exec('ROLLBACK');
        $depth--;
        throw $ex;
    }
}

class WalletShort extends RuntimeException {}

/* ---- the wallet layer: the only code that moves money. With the Escaro API these become API calls. ----
   hold    = coins taken from the balance and kept aside (a bid, a pledge, or a paid order in escrow)
   release = back to the owner (outbid, pool failed, refund)
   pay     = to someone else (the seller once the buyer has the item) */
function wallet_balance(int $uid): int
{
    $r = one('SELECT tokens FROM users WHERE id = ?', [$uid]);
    return $r ? (int)$r['tokens'] : 0;
}

function wallet_hold(int $uid, int $amount, string $kind, int $auctionId, ?int $orderId = null): int
{
    if ($amount <= 0) {
        throw new RuntimeException('Amount must be positive.');
    }
    if (wallet_balance($uid) < $amount) {
        throw new WalletShort('Not enough ' . CURRENCY . ' available.');
    }
    add_tokens($uid, -$amount, 'hold_' . $kind, $auctionId);
    q(
        "INSERT INTO holds (user_id, amount, kind, auction_id, order_id, status, created_at)
         VALUES (?, ?, ?, ?, ?, 'held', ?)",
        [$uid, $amount, $kind, $auctionId, $orderId, now()]
    );
    return (int)db()->lastInsertId();
}

function wallet_release(int $holdId, string $reason): bool
{
    $h = one("SELECT * FROM holds WHERE id = ? AND status = 'held'", [$holdId]);
    if (!$h) {
        return false;
    }
    $st = q("UPDATE holds SET status = 'released', settled_at = ? WHERE id = ? AND status = 'held'", [now(), $holdId]);
    if ($st->rowCount() !== 1) {
        return false;
    }
    add_tokens((int)$h['user_id'], (int)$h['amount'], $reason, (int)$h['auction_id']);
    return true;
}

function wallet_pay(int $holdId, int $toUid, string $reason): bool
{
    $h = one("SELECT * FROM holds WHERE id = ? AND status = 'held'", [$holdId]);
    if (!$h) {
        return false;
    }
    $st = q("UPDATE holds SET status = 'paid', paid_to = ?, settled_at = ? WHERE id = ? AND status = 'held'", [$toUid, now(), $holdId]);
    if ($st->rowCount() !== 1) {
        return false;
    }
    add_tokens($toUid, (int)$h['amount'], $reason, (int)$h['auction_id']);
    return true;
}

function wallet_to_escrow(int $holdId, int $orderId): void
{
    q("UPDATE holds SET kind = 'escrow', order_id = ? WHERE id = ? AND status = 'held'", [$orderId, $holdId]);
    q('UPDATE orders SET hold_id = ? WHERE id = ?', [$holdId, $orderId]);
}

function wallet_held_total(int $uid): int
{
    $r = one("SELECT COALESCE(SUM(amount), 0) AS s FROM holds WHERE user_id = ? AND status = 'held'", [$uid]);
    return (int)($r['s'] ?? 0);
}

function active_bid_hold(int $auctionId): ?array
{
    return one("SELECT * FROM holds WHERE auction_id = ? AND kind = 'bid' AND status = 'held' ORDER BY id DESC LIMIT 1", [$auctionId]);
}

/* a notice in the member's Messages (sent from the admin account) */
function notify(int $to, string $subject, string $body): void
{
    $from = one("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1");
    if (!$from || $to <= 0) {
        return;
    }
    q(
        'INSERT INTO messages (from_id, to_id, subject, body, created_at) VALUES (?, ?, ?, ?, ?)',
        [(int)$from['id'], $to, encrypt_text($subject), encrypt_text($body), now()]
    );
}

function add_tokens(int $userId, int $amount, string $reason, ?int $auctionId = null): void
{
    if ($userId <= 0) {
        return;
    }

    q('UPDATE users SET tokens = tokens + ? WHERE id = ?', [$amount, $userId]);
    q(
        'INSERT INTO ledger (user_id, amount, reason, auction_id, created_at)
         VALUES (?, ?, ?, ?, ?)',
        [$userId, $amount, $reason, $auctionId, now()]
    );
}

function rating_stats(int $userId): array
{
    $row = one(
        'SELECT COUNT(*) AS cnt, COALESCE(AVG(stars), 0) AS avg
         FROM ratings
         WHERE target_id = ?',
        [$userId]
    );

    return [
        'count' => (int)($row['cnt'] ?? 0),
        'avg' => (float)($row['avg'] ?? 0),
    ];
}

function star_html(float $avg): string
{
    $full = max(0, min(5, (int)round($avg)));
    return str_repeat('★', $full) . str_repeat('☆', 5 - $full);
}

function auction_live(array $a): bool
{
    return $a['status'] === 'active' && ts($a['ends_at']) > time();
}

function auction_can_bid(array $a): bool
{
    return auction_live($a) && $a['auction_type'] === 'standard';
}

function min_next_bid(array $a): int
{
    $row = one('SELECT COUNT(*) AS c FROM bids WHERE auction_id = ?', [$a['id']]);
    $count = (int)($row['c'] ?? 0);

    if ($count === 0) {
        return max(1, (int)$a['start_price']);
    }

    return (int)$a['current_price'] + max(1, (int)$a['min_increment']);
}

function auction_high_bid(int $auctionId): ?array
{
    return one(
        'SELECT b.*, u.username
         FROM bids b
         JOIN users u ON u.id = b.user_id
         WHERE b.auction_id = ?
         ORDER BY b.amount DESC, b.id ASC
         LIMIT 1',
        [$auctionId]
    );
}

function auction_pledged_qty(int $auctionId): int
{
    $row = one(
        "SELECT COALESCE(SUM(qty), 0) AS q
         FROM orders
         WHERE auction_id = ?
           AND type = 'prebuy'
           AND status IN ('pledged', 'pooled', 'shipped', 'complete', 'disputed')",
        [$auctionId]
    );

    return (int)($row['q'] ?? 0);
}

function auction_access(array $a, ?array $u): bool
{
    if ($u && ((int)$u['id'] === (int)$a['user_id'] || $u['role'] === 'admin')) {
        return true;
    }

    if (empty($a['private_pass']) && empty($a['share_token'])) {
        return true;
    }

    if (!empty($_SESSION['auction_unlocked'][$a['id']])) {
        return true;
    }

    if (
        !empty($a['share_token'])
        && isset($_GET['token'])
        && hash_equals((string)$a['share_token'], (string)$_GET['token'])
    ) {
        $_SESSION['auction_unlocked'][$a['id']] = 1;
        return true;
    }

    return false;
}

function share_url(array $a): string
{
    if (BASE_URL !== '') {
        return rtrim(BASE_URL, '/') . '/?a=auction&id=' . (int)$a['id'] . '&token=' . rawurlencode((string)$a['share_token']);
    }
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = preg_replace('/[^A-Za-z0-9.:\-\[\]]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $dir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');

    return $scheme . '://' . $host . $dir . '/?a=auction&id=' . (int)$a['id']
        . '&token=' . rawurlencode((string)$a['share_token']);
}

function time_left(array $a): string
{
    $diff = ts($a['ends_at']) - time();

    if ($diff <= 0) {
        return 'Ended';
    }

    $d = intdiv($diff, 86400);
    $h = intdiv($diff % 86400, 3600);
    $m = intdiv($diff % 3600, 60);

    if ($d > 0) {
        return $d . 'd ' . $h . 'h';
    }

    if ($h > 0) {
        return $h . 'h ' . $m . 'm';
    }

    return $m . 'm';
}

function insert_order(
    int $auctionId,
    int $buyerId,
    int $qty,
    int $amount,
    string $type,
    string $status,
    ?string $shipDate = null
): int {
    $saved = one('SELECT addr_enc FROM users WHERE id = ?', [$buyerId]);   // the buyer's saved shipping address
    q(
        'INSERT INTO orders (auction_id, buyer_id, qty, amount, type, status, created_at, ship_date, buyer_addr_enc)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$auctionId, $buyerId, $qty, $amount, $type, $status, now(), $shipDate, $saved['addr_enc'] ?? null]
    );
    return (int)db()->lastInsertId();
}

function finalize_auction(array $a): void
{
    if ($a['status'] !== 'active' || ts($a['ends_at']) > time()) {
        return;
    }

    $notes = [];
    try {
        tx(function () use ($a, &$notes) {
            $check = one('SELECT * FROM auctions WHERE id = ?', [$a['id']]);
            if (!$check || $check['status'] !== 'active' || ts($check['ends_at']) > time()) {
                return;
            }
            $a = $check;
            $aid = (int)$a['id'];
            $title = (string)$a['title'];

            if ($a['auction_type'] === 'prebuy') {
                $orders = all("SELECT * FROM orders WHERE auction_id = ? AND type = 'prebuy' AND status = 'pledged'", [$aid]);
                $qty = 0;
                foreach ($orders as $o) {
                    $qty += (int)$o['qty'];
                }
                $need = max(1, (int)$a['min_pool_qty']);

                if ($qty > 0 && $qty >= $need) {
                    // the pool is on: every pledge stays held as that buyer's escrow until they get the item
                    foreach ($orders as $o) {
                        if (!empty($o['hold_id'])) {
                            q("UPDATE holds SET kind = 'escrow' WHERE id = ? AND status = 'held'", [(int)$o['hold_id']]);
                        } else {
                            add_tokens((int)$a['user_id'], (int)$o['amount'], 'prebuy_pool_payout', $aid);   // a pledge from before the update
                        }
                        $notes[] = [(int)$o['buyer_id'], 'Pool reached: ' . $title, 'The pre-buy pool "' . $title . '" reached its minimum. Your ' . money($o['amount']) . ' stays held until you confirm you received the item (Orders page). Add your shipping address there if you have not yet.'];
                    }
                    q("UPDATE orders SET status = 'pooled' WHERE auction_id = ? AND type = 'prebuy' AND status = 'pledged'", [$aid]);
                    q("UPDATE auctions SET status = 'pooled', ends_at = ? WHERE id = ?", [now(), $aid]);
                    $notes[] = [(int)$a['user_id'], 'Pool reached: ' . $title, 'Your pre-buy pool reached ' . $qty . ' units. Each buyer\'s payment is held until they confirm delivery. The pool manager page lists every order with its address.'];
                } else {
                    foreach ($orders as $o) {
                        if (!empty($o['hold_id'])) {
                            wallet_release((int)$o['hold_id'], 'prebuy_refund');
                        } else {
                            add_tokens((int)$o['buyer_id'], (int)$o['amount'], 'prebuy_refund', $aid);
                        }
                        $notes[] = [(int)$o['buyer_id'], 'Pool did not fill: ' . $title, 'The pre-buy pool "' . $title . '" did not reach its minimum. Your ' . money($o['amount']) . ' is back in your balance.'];
                    }
                    q("UPDATE orders SET status = 'refunded' WHERE auction_id = ? AND type = 'prebuy' AND status = 'pledged'", [$aid]);
                    q("UPDATE auctions SET status = 'failed', ends_at = ? WHERE id = ?", [now(), $aid]);
                }
                return;
            }

            $bid = auction_high_bid($aid);
            $hold = active_bid_hold($aid);

            if ($bid && $hold && (int)$hold['user_id'] === (int)$bid['user_id']) {
                // the winner's bid was held all along: it becomes the payment, kept until delivery
                $orderId = insert_order($aid, (int)$bid['user_id'], 1, (int)$hold['amount'], 'winning_bid', 'paid', $a['ship_date']);
                wallet_to_escrow((int)$hold['id'], $orderId);
                q("UPDATE auctions SET status = 'sold', current_price = ?, ends_at = ? WHERE id = ?", [(int)$hold['amount'], now(), $aid]);
                $notes[] = [(int)$bid['user_id'], 'You won: ' . $title, 'You won "' . $title . '" for ' . money($hold['amount']) . '. The payment is held until you confirm you received it. Add or check your shipping address on the Orders page.'];
                $notes[] = [(int)$a['user_id'], 'Sold: ' . $title, '"' . $title . '" sold for ' . money($hold['amount']) . ' to ' . $bid['username'] . '. The buyer\'s payment is held and paid to you when they confirm delivery. Their address is on the Orders page (Sales).'];
            } elseif ($bid) {
                // a bid from before the update (nothing held): take it now if the coins are there
                try {
                    $holdId = wallet_hold((int)$bid['user_id'], (int)$bid['amount'], 'escrow', $aid);
                    $orderId = insert_order($aid, (int)$bid['user_id'], 1, (int)$bid['amount'], 'winning_bid', 'paid', $a['ship_date']);
                    wallet_to_escrow($holdId, $orderId);
                    q("UPDATE auctions SET status = 'sold', current_price = ?, ends_at = ? WHERE id = ?", [(int)$bid['amount'], now(), $aid]);
                } catch (WalletShort $ex) {
                    insert_order($aid, (int)$bid['user_id'], 1, (int)$bid['amount'], 'winning_bid', 'failed', $a['ship_date']);
                    q("UPDATE auctions SET status = 'ended', ends_at = ? WHERE id = ?", [now(), $aid]);
                }
            } else {
                q("UPDATE auctions SET status = 'ended', ends_at = ? WHERE id = ?", [now(), $aid]);
            }
            foreach (all("SELECT id FROM holds WHERE auction_id = ? AND kind = 'bid' AND status = 'held'", [$aid]) as $h) {
                wallet_release((int)$h['id'], 'auction_end_refund');   // never leave a bid hold behind
            }
        });
    } catch (Throwable $ex) {
        error_log('finalize_auction ' . (int)$a['id'] . ': ' . $ex->getMessage());
        return;
    }
    foreach ($notes as $n) {
        notify($n[0], $n[1], $n[2]);
    }
}

/* run on every page: settle auctions whose time is up, and pay out shipped orders nobody disputed */
function sweep(): void
{
    foreach (all("SELECT * FROM auctions WHERE status = 'active' AND ends_at <= ? ORDER BY ends_at LIMIT 25", [now()]) as $a) {
        finalize_auction($a);
    }
    $limit = gmdate('Y-m-d H:i:s', time() - (int)ESCROW_AUTO_RELEASE_DAYS * 86400);
    foreach (all("SELECT o.*, a.user_id AS seller_id, a.title FROM orders o JOIN auctions a ON a.id = o.auction_id
                  WHERE o.status = 'shipped' AND o.shipped_at IS NOT NULL AND o.shipped_at <= ? LIMIT 25", [$limit]) as $o) {
        $done = tx(function () use ($o) {
            $fresh = one("SELECT * FROM orders WHERE id = ? AND status = 'shipped'", [(int)$o['id']]);
            if (!$fresh || empty($fresh['hold_id'])) {
                return false;
            }
            wallet_pay((int)$fresh['hold_id'], (int)$o['seller_id'], 'escrow_auto_release');
            q("UPDATE orders SET status = 'complete', received_at = ? WHERE id = ?", [now(), (int)$o['id']]);
            return true;
        });
        if ($done) {
            notify((int)$o['seller_id'], 'Paid: ' . $o['title'], 'Order #' . (int)$o['id'] . ' was shipped ' . (int)ESCROW_AUTO_RELEASE_DAYS . ' days ago with no problem reported, so its payment of ' . money($o['amount']) . ' was released to you.');
        }
    }
}

function get_auction(int $id): ?array
{
    $sql = 'SELECT a.*, u.username AS seller, c.name AS category
            FROM auctions a
            JOIN users u ON u.id = a.user_id
            LEFT JOIN categories c ON c.id = a.category_id
            WHERE a.id = ?';

    $a = one($sql, [$id]);

    if (!$a) {
        return null;
    }

    if ($a['status'] === 'active' && ts($a['ends_at']) <= time()) {
        finalize_auction($a);
        $a = one($sql, [$id]) ?: null;
    }

    return $a;
}

function auction_card(array $a): void
{
    $live = auction_live($a);

    $price = $a['auction_type'] === 'prebuy'
        ? (int)$a['prebuy_price']
        : (int)($a['current_price'] > 0 ? $a['current_price'] : $a['start_price']);

    if ($live) {
        $status = 'Live';
    } elseif ($a['status'] === 'active') {
        $status = 'Ended';
    } else {
        $status = ucfirst($a['status']);
    }

    $url = '?a=auction&id=' . (int)$a['id'];
    $private = !empty($a['private_pass']) || !empty($a['share_token']);

    ?>
    <div class="card">
        <?php if (!empty($a['image_url'])): ?>
            <img class="thumb" src="<?= e($a['image_url']) ?>" alt="">
        <?php endif; ?>

        <div class="card-title">
            <a href="<?= e($url) ?>"><?= e($a['title']) ?></a>
        </div>

        <div class="meta">
            <span class="badge"><?= e($status) ?></span>
            <span class="badge"><?= $a['auction_type'] === 'prebuy' ? 'Prebuy' : 'Auction' ?></span>
            <?php if ($private): ?>
                <span class="badge">Private</span>
            <?php endif; ?>
        </div>

        <div class="meta">
            <strong><?= e(money($price)) ?></strong>
        </div>

        <div class="meta">
            Seller:
            <a href="?a=profile&id=<?= (int)$a['user_id'] ?>"><?= e($a['seller']) ?></a>
        </div>

        <div class="meta">
            Category: <?= e($a['category'] ?? 'Uncategorized') ?>
        </div>

        <div class="meta">
            Ends: <?= e($a['ends_at']) ?> UTC
            (<?= e(time_left($a)) ?>)
        </div>

        <div class="meta">
            Hits: <?= (int)$a['hits'] ?>
        </div>
    </div>
    <?php
}

function render_header(string $title = ''): void
{
    $u = current_user();
    $pageTitle = $title !== '' ? $title . ' - ' . APP_NAME : APP_NAME;
    ?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($pageTitle) ?></title>
<style>
:root {
    --bg: #f4f7fb;
    --card: #ffffff;
    --text: #172033;
    --muted: #5c6b84;
    --line: #d8e0ec;
    --accent: #2563eb;
    --danger: #b91c1c;
    --ok: #047857;
    --warn: #b45309;
}
* { box-sizing: border-box; }
body {
    margin: 0;
    font-family: Arial, Helvetica, sans-serif;
    background: var(--bg);
    color: var(--text);
}
a { color: var(--accent); text-decoration: none; }
a:hover { text-decoration: underline; }
nav {
    background: #0f172a;
    color: #fff;
    padding: 12px 18px;
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    align-items: center;
}
nav a { color: #dbe7ff; }
nav .spacer { flex: 1; }
.container {
    max-width: 1150px;
    margin: 24px auto;
    padding: 0 16px;
}
.grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(250px, 1fr));
    gap: 14px;
}
.card {
    background: var(--card);
    border: 1px solid var(--line);
    border-radius: 14px;
    padding: 14px;
}
.card-title {
    font-size: 18px;
    font-weight: 700;
    margin: 8px 0;
}
.thumb {
    width: 100%;
    height: 150px;
    object-fit: cover;
    border-radius: 10px;
    border: 1px solid var(--line);
}
.meta {
    color: var(--muted);
    font-size: 14px;
    margin: 4px 0;
}
.badge {
    display: inline-block;
    padding: 3px 8px;
    border-radius: 999px;
    border: 1px solid var(--line);
    background: #eef4ff;
    color: #1e3a8a;
    font-size: 12px;
    margin-right: 4px;
}
.alert {
    padding: 10px 12px;
    border-radius: 10px;
    margin: 10px 0;
    border: 1px solid transparent;
}
.alert.success { background: #e8fff3; border-color: #a7f3d0; color: var(--ok); }
.alert.error { background: #fff1f1; border-color: #fecaca; color: var(--danger); }
form.inline { display: inline; }
input, select, textarea, button {
    font: inherit;
    padding: 9px 10px;
    border-radius: 10px;
    border: 1px solid var(--line);
    background: #fff;
}
textarea { width: 100%; min-height: 120px; }
button {
    background: var(--accent);
    color: #fff;
    border: 0;
    cursor: pointer;
}
button:hover { opacity: 0.92; }
button.danger { background: var(--danger); }
button.secondary { background: #475569; }
label {
    display: block;
    margin: 12px 0 4px;
    font-weight: 700;
}
.field-note {
    color: var(--muted);
    font-size: 13px;
    margin-top: 3px;
}
.toolbar {
    background: var(--card);
    border: 1px solid var(--line);
    border-radius: 14px;
    padding: 14px;
    margin-bottom: 16px;
}
.toolbar form {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    align-items: center;
}
table {
    width: 100%;
    border-collapse: collapse;
    background: var(--card);
    border-radius: 14px;
    overflow: hidden;
}
th, td {
    padding: 10px;
    border-bottom: 1px solid var(--line);
    text-align: left;
    vertical-align: top;
}
th {
    background: #eef2f8;
}
.two-col {
    display: grid;
    grid-template-columns: 2fr 1fr;
    gap: 16px;
}
@media (max-width: 800px) {
    .two-col { grid-template-columns: 1fr; }
}
.panel-box {
    background: var(--card);
    border: 1px solid var(--line);
    border-radius: 14px;
    padding: 14px;
    margin-bottom: 16px;
}
.small {
    font-size: 13px;
    color: var(--muted);
}
.linklike {
    background: none;
    border: 0;
    color: #dbe7ff;
    padding: 0;
    cursor: pointer;
    font: inherit;
}
.linklike:hover { text-decoration: underline; }
</style>
</head>
<body>
<nav>
    <strong><?= e(APP_NAME) ?></strong>
    <a href="?a=home">Browse</a>

    <?php if ($u): ?>
        <a href="?a=add">Add Auction</a>
        <a href="?a=orders">Orders</a>
        <a href="?a=messages">Messages</a>
        <a href="?a=profile&id=<?= (int)$u['id'] ?>">My Profile</a>

        <?php if ($u['role'] === 'admin'): ?>
            <a href="?a=admin">Admin</a>
        <?php endif; ?>

        <span class="spacer"></span>
        <span title="Available balance (held = in bids, pledges and payments waiting for delivery)">
            <?= e($u['username']) ?> |
            <?= e(money($u['tokens'])) ?>
            <?php $heldNow = wallet_held_total((int)$u['id']); if ($heldNow > 0): ?>
                <span class="small">(+<?= e(number_format($heldNow)) ?> held)</span>
            <?php endif; ?>
        </span>

        <form method="post" action="?a=logout" class="inline">
            <?= csrf_field() ?>
            <button class="linklike" type="submit">Logout</button>
        </form>
    <?php else: ?>
        <span class="spacer"></span>
        <a href="?a=login">Login</a>
        <a href="?a=signup">Sign Up</a>
    <?php endif; ?>
</nav>
<div class="container">
<?= flash() ?>
<?php
}

function render_footer(): void
{
    echo '</div></body></html>';
}

function init_db(): void
{
    db()->exec(
        "CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT UNIQUE NOT NULL,
            email TEXT UNIQUE NOT NULL,
            pass TEXT NOT NULL,
            role TEXT NOT NULL DEFAULT 'user',
            tokens REAL NOT NULL DEFAULT 0,
            bio TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL DEFAULT (datetime('now'))
        )"
    );

    db()->exec(
        "CREATE TABLE IF NOT EXISTS categories (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT UNIQUE NOT NULL
        )"
    );

    db()->exec(
        "CREATE TABLE IF NOT EXISTS auctions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            category_id INTEGER,
            title TEXT NOT NULL,
            description TEXT NOT NULL,
            auction_type TEXT NOT NULL DEFAULT 'standard',
            start_price REAL NOT NULL DEFAULT 0,
            buy_now_price REAL,
            current_price REAL NOT NULL DEFAULT 0,
            min_increment REAL NOT NULL DEFAULT 1,
            qty_total INTEGER NOT NULL DEFAULT 1,
            min_pool_qty INTEGER NOT NULL DEFAULT 0,
            prebuy_price REAL NOT NULL DEFAULT 0,
            ship_date TEXT,
            ends_at TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'active',
            created_at TEXT NOT NULL DEFAULT (datetime('now')),
            hits INTEGER NOT NULL DEFAULT 0,
            private_pass TEXT,
            share_token TEXT,
            relist_from INTEGER,
            image_url TEXT
        )"
    );

    db()->exec(
        "CREATE TABLE IF NOT EXISTS bids (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            auction_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            amount REAL NOT NULL,
            created_at TEXT NOT NULL DEFAULT (datetime('now'))
        )"
    );

    db()->exec(
        "CREATE TABLE IF NOT EXISTS orders (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            auction_id INTEGER NOT NULL,
            buyer_id INTEGER NOT NULL,
            qty INTEGER NOT NULL DEFAULT 1,
            amount REAL NOT NULL,
            type TEXT NOT NULL,
            status TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT (datetime('now')),
            ship_date TEXT
        )"
    );

    db()->exec(
        "CREATE TABLE IF NOT EXISTS messages (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            from_id INTEGER NOT NULL,
            to_id INTEGER NOT NULL,
            subject TEXT NOT NULL,
            body TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT (datetime('now')),
            read_at TEXT
        )"
    );

    db()->exec(
        "CREATE TABLE IF NOT EXISTS ratings (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            target_id INTEGER NOT NULL,
            rater_id INTEGER NOT NULL,
            stars INTEGER NOT NULL,
            comment TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL DEFAULT (datetime('now'))
        )"
    );

    db()->exec(
        "CREATE TABLE IF NOT EXISTS ledger (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            amount REAL NOT NULL,
            reason TEXT NOT NULL,
            auction_id INTEGER,
            created_at TEXT NOT NULL DEFAULT (datetime('now'))
        )"
    );

    db()->exec(
        "CREATE TABLE IF NOT EXISTS holds (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            amount INTEGER NOT NULL,
            kind TEXT NOT NULL,
            auction_id INTEGER NOT NULL,
            order_id INTEGER,
            status TEXT NOT NULL DEFAULT 'held',
            paid_to INTEGER,
            created_at TEXT NOT NULL DEFAULT (datetime('now')),
            settled_at TEXT
        )"
    );
    db()->exec('CREATE INDEX IF NOT EXISTS idx_holds_auction ON holds(auction_id, status)');
    db()->exec('CREATE INDEX IF NOT EXISTS idx_holds_user ON holds(user_id, status)');

    // columns added by the update (an existing database gets them on the first page load)
    $cols = function (string $t): array {
        return array_column(all('PRAGMA table_info(' . $t . ')'), 'name');
    };
    $add = function (string $t, string $col, string $def) use ($cols): void {
        if (!in_array($col, $cols($t), true)) {
            db()->exec("ALTER TABLE $t ADD COLUMN $col $def");
        }
    };
    $add('users', 'addr_enc', 'TEXT');
    $add('users', 'must_change_pw', 'INTEGER NOT NULL DEFAULT 0');
    $add('orders', 'hold_id', 'INTEGER');
    $add('orders', 'buyer_addr_enc', 'TEXT');
    $add('orders', 'seller_addr_enc', 'TEXT');
    $add('orders', 'tracking_enc', 'TEXT');
    $add('orders', 'shipped_at', 'TEXT');
    $add('orders', 'received_at', 'TEXT');
    $add('orders', 'dispute_enc', 'TEXT');

    db()->exec('CREATE INDEX IF NOT EXISTS idx_auctions_user ON auctions(user_id)');
    db()->exec('CREATE INDEX IF NOT EXISTS idx_auctions_category ON auctions(category_id)');
    db()->exec('CREATE INDEX IF NOT EXISTS idx_auctions_status ON auctions(status)');
    db()->exec('CREATE INDEX IF NOT EXISTS idx_bids_auction ON bids(auction_id)');
    db()->exec('CREATE INDEX IF NOT EXISTS idx_orders_auction ON orders(auction_id)');
    db()->exec('CREATE INDEX IF NOT EXISTS idx_orders_buyer ON orders(buyer_id)');
    db()->exec('CREATE INDEX IF NOT EXISTS idx_messages_to ON messages(to_id)');
    db()->exec('CREATE INDEX IF NOT EXISTS idx_messages_from ON messages(from_id)');
    db()->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_ratings_unique ON ratings(rater_id, target_id)');

    if (!one('SELECT id FROM categories LIMIT 1')) {
        foreach (['General', 'Electronics', 'Collectibles', 'Art', 'Gaming', 'Trading Cards', 'Other'] as $cat) {
            q('INSERT INTO categories (name) VALUES (?)', [$cat]);
        }
    }

    if (!one('SELECT id FROM users LIMIT 1')) {
        if (strlen((string)ADMIN_FIRST_PASSWORD) < 8) {
            http_response_code(500);
            exit('Set ADMIN_FIRST_PASSWORD (8+ characters) in auction-settings.php for the first admin login.');
        }
        q(
            "INSERT INTO users (username, email, pass, role, tokens, bio, created_at, must_change_pw)
             VALUES (?, ?, ?, 'admin', 0, 'Site administrator', ?, 1)",
            [
                ADMIN_USERNAME,
                'admin@example.invalid',
                password_hash((string)ADMIN_FIRST_PASSWORD, PASSWORD_DEFAULT),
                now(),
            ]
        );
    }
    // an admin still on the old built-in password must change it at the next login
    foreach (all("SELECT id, pass FROM users WHERE role = 'admin' AND must_change_pw = 0") as $ad) {
        if (password_verify('Admin123!', (string)$ad['pass'])) {
            q('UPDATE users SET must_change_pw = 1 WHERE id = ?', [(int)$ad['id']]);
        }
    }
}

init_db();
sweep();

$action = $_GET['a'] ?? 'home';

$me0 = current_user();
if ($me0 && (int)($me0['must_change_pw'] ?? 0) === 1 && !in_array($action, ['password', 'logout'], true)) {
    flash('Please choose a new password before going on.', 'error');
    redirect('?a=password');
}

switch ($action) {
    case 'password':
        $u = require_login();
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $old = (string)($_POST['old'] ?? '');
            $new = (string)($_POST['new'] ?? '');
            $confirm = (string)($_POST['confirm'] ?? '');
            if (!password_verify($old, (string)$u['pass'])) {
                flash('Your current password is not right.', 'error');
            } elseif (strlen($new) < 10) {
                flash('The new password needs at least 10 characters.', 'error');
            } elseif ($new !== $confirm) {
                flash('The two new passwords are not the same.', 'error');
            } elseif ($new === $old || $new === 'Admin123!' || $new === (string)ADMIN_FIRST_PASSWORD) {
                flash('Choose a password different from the old one.', 'error');
            } else {
                q('UPDATE users SET pass = ?, must_change_pw = 0 WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $u['id']]);
                session_regenerate_id(true);
                flash('Password changed.');
                redirect('?a=home');
            }
        }
        render_header('Change password');
        ?>
        <div class="panel-box" style="max-width:520px;">
            <h1>Change password</h1>
            <form method="post" action="?a=password">
                <?= csrf_field() ?>
                <label>Current password</label>
                <input type="password" name="old" required>
                <label>New password (10+ characters)</label>
                <input type="password" name="new" required>
                <label>New password again</label>
                <input type="password" name="confirm" required>
                <br><br>
                <button type="submit">Change password</button>
            </form>
        </div>
        <?php
        render_footer();
        break;

    case 'signup':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $username = trim((string)($_POST['username'] ?? ''));
            $email = trim((string)($_POST['email'] ?? ''));
            $password = (string)($_POST['password'] ?? '');
            $confirm = (string)($_POST['confirm'] ?? '');

            $errors = [];

            if (!preg_match('/^[A-Za-z0-9_]{3,30}$/', $username)) {
                $errors[] = 'Username must be 3-30 characters: letters, numbers, underscore.';
            }

            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'Valid email required.';
            }

            if (strlen($password) < 8) {
                $errors[] = 'Password must be at least 8 characters.';
            }

            if ($password !== $confirm) {
                $errors[] = 'Passwords do not match.';
            }

            if (one('SELECT id FROM users WHERE username = ?', [$username])) {
                $errors[] = 'Username is already taken.';
            }

            if (one('SELECT id FROM users WHERE email = ?', [$email])) {
                $errors[] = 'Email is already taken.';
            }

            if ($errors) {
                flash(implode(' ', $errors), 'error');
            } else {
                q(
                    'INSERT INTO users (username, email, pass, role, tokens, bio, created_at)
                     VALUES (?, ?, ?, ?, 0, ?, ?)',
                    [
                        $username,
                        $email,
                        password_hash($password, PASSWORD_DEFAULT),
                        'user',
                        '',
                        now(),
                    ]
                );

                $uid = (int)db()->lastInsertId();

                session_regenerate_id(true);
                $_SESSION['uid'] = $uid;
                current_user(true);

                flash('Account created.');
                redirect('?a=home');
            }
        }

        render_header('Sign Up');
        ?>
        <div class="panel-box" style="max-width:520px;">
            <h1>Sign Up</h1>
            <form method="post" action="?a=signup">
                <?= csrf_field() ?>

                <label>Username</label>
                <input name="username" required>

                <label>Email</label>
                <input type="email" name="email" required>

                <label>Password</label>
                <input type="password" name="password" required>

                <label>Confirm password</label>
                <input type="password" name="confirm" required>

                <br><br>
                <button type="submit">Create Account</button>
            </form>
        </div>
        <?php
        render_footer();
        break;

    case 'login':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $identity = trim((string)($_POST['username'] ?? ''));
            $password = (string)($_POST['password'] ?? '');

            $user = one(
                'SELECT * FROM users WHERE username = ? OR email = ?',
                [$identity, $identity]
            );

            if ($user && password_verify($password, $user['pass'])) {
                login_user($user);
                flash('Welcome back, ' . $user['username'] . '.');
                redirect('?a=home');
            }

            flash('Invalid login.', 'error');
        }

        render_header('Login');
        ?>
        <div class="panel-box" style="max-width:520px;">
            <h1>Login</h1>
            <form method="post" action="?a=login">
                <?= csrf_field() ?>

                <label>Username or email</label>
                <input name="username" required>

                <label>Password</label>
                <input type="password" name="password" required>

                <br><br>
                <button type="submit">Login</button>
            </form>
        </div>
        <?php
        render_footer();
        break;

    case 'logout':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $_SESSION = [];
            session_destroy();
            redirect('?a=home');
        }
        break;

    case 'add':
        $u = require_login();
        $categories = all('SELECT * FROM categories ORDER BY name');

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $title = trim((string)($_POST['title'] ?? ''));
            $description = trim((string)($_POST['description'] ?? ''));
            $categoryId = (int)($_POST['category_id'] ?? 0);
            $type = ($_POST['auction_type'] ?? 'standard') === 'prebuy' ? 'prebuy' : 'standard';
            $imageUrl = trim((string)($_POST['image_url'] ?? ''));
            $access = (string)($_POST['access'] ?? 'public');
            $privatePassword = (string)($_POST['private_password'] ?? '');

            $days = (int)($_POST['duration_days'] ?? 7);
            $hours = (int)($_POST['duration_hours'] ?? 0);
            $seconds = ($days * 86400) + ($hours * 3600);

            $errors = [];

            if (strlen($title) < 3 || strlen($title) > 140) {
                $errors[] = 'Title must be 3-140 characters.';
            }

            if (strlen($description) < 3) {
                $errors[] = 'Description is too short.';
            }

            if (!one('SELECT id FROM categories WHERE id = ?', [$categoryId])) {
                $errors[] = 'Invalid category.';
            }

            if ($seconds < 3600) {
                $errors[] = 'Auction duration must be at least 1 hour.';
            }

            $imageUrlValue = filter_var($imageUrl, FILTER_VALIDATE_URL) ?: null;

            $privatePass = null;
            $shareToken = null;

            if ($access === 'password') {
                if (strlen($privatePassword) < 4) {
                    $errors[] = 'Private auction password must be at least 4 characters.';
                } else {
                    $privatePass = password_hash($privatePassword, PASSWORD_DEFAULT);
                }
            } elseif ($access === 'link') {
                $shareToken = bin2hex(random_bytes(16));
            }

            $shipDate = trim((string)($_POST['ship_date'] ?? ''));
            if ($shipDate !== '') {
                $dt = DateTime::createFromFormat('Y-m-d', $shipDate);
                if (!$dt) {
                    $errors[] = 'Ship date must be YYYY-MM-DD.';
                    $shipDate = null;
                } else {
                    $shipDate = $dt->format('Y-m-d');
                }
            } else {
                $shipDate = null;
            }

            if ($type === 'standard') {
                $startPrice = units($_POST['start_price'] ?? '');
                $minIncrement = units($_POST['min_increment'] ?? '1');
                $buyNowRaw = trim((string)($_POST['buy_now_price'] ?? ''));
                $buyNowPrice = $buyNowRaw === '' ? 0 : units($buyNowRaw);

                if ($startPrice < 1) {
                    $errors[] = 'Starting price must be a whole number of ' . CURRENCY . ', at least 1.';
                }

                if ($minIncrement < 1) {
                    $errors[] = 'Minimum bid increment must be a whole number, at least 1.';
                }

                if ($buyNowPrice < 0) {
                    $errors[] = 'Buy It Now price must be a whole number, or left blank.';
                }

                if ($buyNowPrice > 0 && $buyNowPrice <= $startPrice) {
                    $errors[] = 'Buy It Now price must be greater than starting price, or left blank.';
                }

                $buyNowPrice = $buyNowPrice > 0 ? $buyNowPrice : null;
                $currentPrice = $startPrice;

                $qtyTotal = 1;
                $minPoolQty = 0;
                $prebuyPrice = 0;
            } else {
                $prebuyPrice = units($_POST['prebuy_price'] ?? '');
                $qtyTotal = (int)($_POST['qty_total'] ?? 1);
                $minPoolQty = (int)($_POST['min_pool_qty'] ?? 1);

                if ($prebuyPrice < 1) {
                    $errors[] = 'Prebuy price must be a whole number of ' . CURRENCY . ', at least 1.';
                }

                if ($qtyTotal < 1) {
                    $errors[] = 'Prebuy quantity must be at least 1.';
                }

                if ($minPoolQty < 1 || $minPoolQty > $qtyTotal) {
                    $errors[] = 'Minimum pool quantity must be between 1 and total quantity.';
                }

                if (!$shipDate) {
                    $errors[] = 'Prebuy auctions need a planned ship date.';
                }

                $startPrice = 0;
                $minIncrement = 0;
                $buyNowPrice = null;
                $currentPrice = 0;
            }

            if ($errors) {
                flash(implode(' ', $errors), 'error');
            } else {
                $endsAt = gmdate('Y-m-d H:i:s', time() + $seconds);

                q(
                    'INSERT INTO auctions (
                        user_id, category_id, title, description, auction_type,
                        start_price, buy_now_price, current_price, min_increment,
                        qty_total, min_pool_qty, prebuy_price, ship_date, ends_at,
                        status, created_at, hits, private_pass, share_token, relist_from, image_url
                     ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                    [
                        $u['id'],
                        $categoryId,
                        $title,
                        $description,
                        $type,
                        $startPrice,
                        $buyNowPrice,
                        $currentPrice,
                        $minIncrement,
                        $qtyTotal,
                        $minPoolQty,
                        $prebuyPrice,
                        $shipDate,
                        $endsAt,
                        'active',
                        now(),
                        0,
                        $privatePass,
                        $shareToken,
                        null,
                        $imageUrlValue,
                    ]
                );

                $newId = (int)db()->lastInsertId();

                flash('Auction created.');
                redirect('?a=auction&id=' . $newId);
            }
        }

        render_header('Add Auction');
        ?>
        <div class="panel-box">
            <h1>Add Auction</h1>

            <form method="post" action="?a=add">
                <?= csrf_field() ?>

                <div class="two-col">
                    <div>
                        <label>Title</label>
                        <input name="title" required maxlength="140">

                        <label>Description</label>
                        <textarea name="description" required></textarea>

                        <label>Category</label>
                        <select name="category_id">
                            <?php foreach ($categories as $cat): ?>
                                <option value="<?= (int)$cat['id'] ?>"><?= e($cat['name']) ?></option>
                            <?php endforeach; ?>
                        </select>

                        <label>Image URL, optional</label>
                        <input name="image_url" placeholder="https://...">

                        <label>Auction type</label>
                        <select name="auction_type">
                            <option value="standard">Standard auction / Buy It Now</option>
                            <option value="prebuy">Prebuy pool, ships later</option>
                        </select>

                        <label>Duration</label>
                        <input type="number" name="duration_days" value="7" min="0" max="90" style="width:100px;"> days
                        <input type="number" name="duration_hours" value="0" min="0" max="23" style="width:100px;"> hours

                        <label>Access</label>
                        <select name="access">
                            <option value="public">Public</option>
                            <option value="password">Password only</option>
                            <option value="link">Share link only</option>
                        </select>

                        <label>Private password, if password-only</label>
                        <input name="private_password">
                        <div class="field-note">
                            For share-link-only auctions, the link is shown after creation.
                        </div>
                    </div>

                    <div>
                        <h3>Standard auction fields</h3>

                        <label>Starting price, <?= e(CURRENCY) ?></label>
                        <input type="number" step="1" min="1" name="start_price" value="1">

                        <label>Minimum bid increment</label>
                        <input type="number" step="1" min="1" name="min_increment" value="1">

                        <label>Buy It Now price, optional</label>
                        <input type="number" step="1" min="1" name="buy_now_price" value="">

                        <h3>Prebuy fields</h3>

                        <label>Prebuy price per unit, <?= e(CURRENCY) ?></label>
                        <input type="number" step="1" min="1" name="prebuy_price" value="1">

                        <label>Total quantity</label>
                        <input type="number" name="qty_total" value="1">

                        <label>Minimum pooled quantity needed</label>
                        <input type="number" name="min_pool_qty" value="1">

                        <label>Planned ship date</label>
                        <input type="date" name="ship_date">
                    </div>
                </div>

                <br>
                <button type="submit">Create Auction</button>
            </form>
        </div>
        <?php
        render_footer();
        break;

    case 'auction':
        $id = (int)($_GET['id'] ?? 0);
        $a = get_auction($id);

        if (!$a) {
            render_header('Not Found');
            echo '<div class="alert error">Auction not found.</div>';
            render_footer();
            break;
        }

        $u = current_user();
        $do = (string)($_POST['action'] ?? '');

        if (!auction_access($a, $u)) {
            if ($do === 'unlock') {
                $pw = (string)($_POST['password'] ?? '');

                if (!empty($a['private_pass']) && password_verify($pw, $a['private_pass'])) {
                    $_SESSION['auction_unlocked'][$a['id']] = 1;
                    flash('Auction unlocked.');
                    redirect('?a=auction&id=' . (int)$a['id']);
                }

                flash('Invalid access password.', 'error');
            }

            render_header('Private Auction');
            ?>
            <div class="panel-box" style="max-width:560px;">
                <h1>Private auction</h1>

                <?php if (!empty($a['private_pass'])): ?>
                    <p>This auction requires an access password.</p>
                    <form method="post" action="?a=auction&id=<?= (int)$a['id'] ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="unlock">

                        <label>Access password</label>
                        <input type="password" name="password" required>

                        <br><br>
                        <button type="submit">Unlock</button>
                    </form>
                <?php else: ?>
                    <p>This auction is only accessible by a private share link.</p>
                <?php endif; ?>
            </div>
            <?php
            render_footer();
            break;
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if ($do === 'bid') {
                $u = require_login();
                $outbid = null;
                try {
                    $err = tx(function () use ($a, $u, &$outbid) {
                        $a = one('SELECT * FROM auctions WHERE id = ?', [$a['id']]);     // fresh, under the lock
                        if (!$a || !auction_can_bid($a)) {
                            return 'This auction is not open for bids.';
                        }
                        if ((int)$u['id'] === (int)$a['user_id']) {
                            return 'You cannot bid on your own auction.';
                        }
                        $amount = units($_POST['amount'] ?? '');
                        $min = min_next_bid($a);
                        if ($amount < $min) {
                            return 'Minimum bid is ' . money($min) . ' (whole coins).';
                        }
                        $prev = active_bid_hold((int)$a['id']);
                        $mine = $prev && (int)$prev['user_id'] === (int)$u['id'] ? (int)$prev['amount'] : 0;
                        if (wallet_balance((int)$u['id']) + $mine < $amount) {
                            return 'You need ' . money($amount) . ' available to bid that (your bid is held until someone outbids you).';
                        }
                        if ($prev) {
                            wallet_release((int)$prev['id'], $mine ? 'bid_raised' : 'outbid_refund');
                            if (!$mine) {
                                $outbid = [(int)$prev['user_id'], (int)$prev['amount']];
                            }
                        }
                        wallet_hold((int)$u['id'], $amount, 'bid', (int)$a['id']);
                        q('INSERT INTO bids (auction_id, user_id, amount, created_at) VALUES (?, ?, ?, ?)', [$a['id'], $u['id'], $amount, now()]);
                        q('UPDATE auctions SET current_price = ? WHERE id = ?', [$amount, $a['id']]);
                        return '';
                    });
                } catch (WalletShort $ex) {
                    $err = $ex->getMessage();
                }
                if ($err !== '') {
                    flash($err, 'error');
                } else {
                    if ($outbid) {
                        notify($outbid[0], 'Outbid: ' . $a['title'], 'Someone bid more on "' . $a['title'] . '". Your ' . money($outbid[1]) . ' is back in your balance. Auction: ?a=auction&id=' . (int)$a['id']);
                    }
                    flash('Bid placed. The amount is held from your balance until someone outbids you.');
                    redirect('?a=auction&id=' . (int)$a['id']);
                }
            }

            if ($do === 'buy_now') {
                $u = require_login();
                $outbid = null;
                try {
                    $err = tx(function () use ($a, $u, &$outbid) {
                        $a = one('SELECT * FROM auctions WHERE id = ?', [$a['id']]);
                        if (!$a || !auction_live($a) || $a['auction_type'] !== 'standard') {
                            return 'This auction is not available for Buy It Now.';
                        }
                        if (empty($a['buy_now_price'])) {
                            return 'This auction has no Buy It Now price.';
                        }
                        if ((int)$u['id'] === (int)$a['user_id']) {
                            return 'You cannot buy your own auction.';
                        }
                        $price = (int)$a['buy_now_price'];
                        $prev = active_bid_hold((int)$a['id']);
                        $mine = $prev && (int)$prev['user_id'] === (int)$u['id'] ? (int)$prev['amount'] : 0;
                        if (wallet_balance((int)$u['id']) + $mine < $price) {
                            return 'You need ' . money($price) . ' available.';
                        }
                        if ($prev) {
                            wallet_release((int)$prev['id'], $mine ? 'bid_replaced_by_buy_now' : 'outbid_refund');
                            if (!$mine) {
                                $outbid = [(int)$prev['user_id'], (int)$prev['amount']];
                            }
                        }
                        $holdId = wallet_hold((int)$u['id'], $price, 'escrow', (int)$a['id']);
                        $orderId = insert_order((int)$a['id'], (int)$u['id'], 1, $price, 'buy_now', 'paid', $a['ship_date']);
                        wallet_to_escrow($holdId, $orderId);
                        q("UPDATE auctions SET status = 'sold', current_price = ?, ends_at = ? WHERE id = ?", [$price, now(), $a['id']]);
                        return '';
                    });
                } catch (WalletShort $ex) {
                    $err = $ex->getMessage();
                }
                if ($err !== '') {
                    flash($err, 'error');
                } else {
                    if ($outbid) {
                        notify($outbid[0], 'Sold to Buy It Now: ' . $a['title'], 'Someone bought "' . $a['title'] . '" with Buy It Now. Your bid of ' . money($outbid[1]) . ' is back in your balance.');
                    }
                    notify((int)$a['user_id'], 'Sold: ' . $a['title'], '"' . $a['title'] . '" was bought with Buy It Now for ' . money($a['buy_now_price']) . '. The payment is held and paid to you when the buyer confirms delivery. Their address is on the Orders page (Sales).');
                    flash('Purchase complete. Your payment is held until you confirm you received the item. Check your shipping address below.');
                    redirect('?a=orders');
                }
            }

            if ($do === 'prebuy_buy') {
                $u = require_login();
                try {
                    $err = tx(function () use ($a, $u) {
                        $a = one('SELECT * FROM auctions WHERE id = ?', [$a['id']]);
                        if (!$a || !auction_live($a) || $a['auction_type'] !== 'prebuy') {
                            return 'This prebuy pool is not open.';
                        }
                        if ((int)$u['id'] === (int)$a['user_id']) {
                            return 'You cannot buy your own prebuy pool.';
                        }
                        $qty = units($_POST['qty'] ?? '');
                        $remaining = (int)$a['qty_total'] - auction_pledged_qty((int)$a['id']);
                        if ($qty < 1 || $qty > $remaining) {
                            return 'Invalid quantity. Remaining: ' . max(0, $remaining);
                        }
                        $amount = $qty * (int)$a['prebuy_price'];
                        $holdId = wallet_hold((int)$u['id'], $amount, 'pledge', (int)$a['id']);
                        $orderId = insert_order((int)$a['id'], (int)$u['id'], $qty, $amount, 'prebuy', 'pledged', $a['ship_date']);
                        q('UPDATE holds SET order_id = ? WHERE id = ?', [$orderId, $holdId]);
                        q('UPDATE orders SET hold_id = ? WHERE id = ?', [$holdId, $orderId]);
                        return '';
                    });
                } catch (WalletShort $ex) {
                    $err = $ex->getMessage();
                }
                if ($err !== '') {
                    flash($err, 'error');
                } else {
                    flash('Pledge recorded. The amount is held: you get it back if the pool does not fill, or you can withdraw while it is open.');
                    redirect('?a=auction&id=' . (int)$a['id']);
                }
            }

            if ($do === 'unpledge') {
                $u = require_login();
                $err = tx(function () use ($a, $u) {
                    $a = one('SELECT * FROM auctions WHERE id = ?', [$a['id']]);
                    if (!$a || !auction_live($a) || $a['auction_type'] !== 'prebuy') {
                        return 'The pool is closed: pledges can only be withdrawn while it is open.';
                    }
                    $o = one("SELECT * FROM orders WHERE id = ? AND auction_id = ? AND buyer_id = ? AND type = 'prebuy' AND status = 'pledged'",
                        [(int)($_POST['order_id'] ?? 0), $a['id'], $u['id']]);
                    if (!$o || empty($o['hold_id'])) {
                        return 'Pledge not found.';
                    }
                    wallet_release((int)$o['hold_id'], 'pledge_withdrawn');
                    q("UPDATE orders SET status = 'withdrawn' WHERE id = ?", [$o['id']]);
                    return '';
                });
                if ($err !== '') {
                    flash($err, 'error');
                } else {
                    flash('Pledge withdrawn. The amount is back in your balance.');
                    redirect('?a=auction&id=' . (int)$a['id']);
                }
            }

            if ($do === 'end_early') {
                $u = require_login();

                if (!((int)$u['id'] === (int)$a['user_id'] || $u['role'] === 'admin')) {
                    flash('Only the seller or admin can end this auction early.', 'error');
                } else {
                    q(
                        "UPDATE auctions SET ends_at = ? WHERE id = ? AND status = 'active'",
                        [now(), $a['id']]
                    );

                    $fresh = one('SELECT * FROM auctions WHERE id = ?', [$a['id']]);
                    if ($fresh) {
                        finalize_auction($fresh);
                    }

                    flash('Auction ended.');
                    redirect('?a=auction&id=' . (int)$a['id']);
                }
            }

            if ($do === 'relist') {
                $u = require_login();

                if (!((int)$u['id'] === (int)$a['user_id'] || $u['role'] === 'admin')) {
                    flash('Only the seller or admin can relist.', 'error');
                } elseif (auction_live($a)) {
                    flash('This auction is still live.', 'error');
                } else {
                    $days = max(1, min(90, (int)($_POST['relist_days'] ?? 7)));
                    $ends = gmdate('Y-m-d H:i:s', time() + ($days * 86400));

                    $newShare = null;
                    if (!empty($a['share_token'])) {
                        $newShare = bin2hex(random_bytes(16));
                    }

                    q(
                        'INSERT INTO auctions (
                            user_id, category_id, title, description, auction_type,
                            start_price, buy_now_price, current_price, min_increment,
                            qty_total, min_pool_qty, prebuy_price, ship_date, ends_at,
                            status, created_at, hits, private_pass, share_token, relist_from, image_url
                         ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                        [
                            $a['user_id'],
                            $a['category_id'],
                            $a['title'],
                            $a['description'],
                            $a['auction_type'],
                            $a['start_price'],
                            $a['buy_now_price'],
                            $a['auction_type'] === 'standard' ? $a['start_price'] : 0,
                            $a['min_increment'],
                            $a['qty_total'],
                            $a['min_pool_qty'],
                            $a['prebuy_price'],
                            $a['ship_date'],
                            $ends,
                            'active',
                            now(),
                            0,
                            $a['private_pass'],
                            $newShare,
                            $a['id'],
                            $a['image_url'],
                        ]
                    );

                    $newId = (int)db()->lastInsertId();

                    flash('Auction relisted.');
                    redirect('?a=auction&id=' . $newId);
                }
            }
        }

        if (!isset($_SESSION['hit_auctions'][$a['id']])) {
            q('UPDATE auctions SET hits = hits + 1 WHERE id = ?', [$a['id']]);
            $_SESSION['hit_auctions'][$a['id']] = 1;
            $a['hits'] = (int)$a['hits'] + 1;
        }

        $isOwner = $u && ((int)$u['id'] === (int)$a['user_id'] || $u['role'] === 'admin');
        $sellerStats = rating_stats((int)$a['user_id']);
        $highBid = auction_high_bid((int)$a['id']);
        $bids = all(
            'SELECT b.*, u.username
             FROM bids b
             JOIN users u ON u.id = b.user_id
             WHERE b.auction_id = ?
             ORDER BY b.created_at DESC
             LIMIT 25',
            [$a['id']]
        );

        $pledged = 0;
        $remaining = 0;

        if ($a['auction_type'] === 'prebuy') {
            $pledged = auction_pledged_qty((int)$a['id']);
            $remaining = max(0, (int)$a['qty_total'] - $pledged);
        }

        render_header($a['title']);
        ?>
        <div class="two-col">
            <div class="panel-box">
                <h1><?= e($a['title']) ?></h1>

                <div class="meta">
                    <span class="badge"><?= e(auction_live($a) ? 'Live' : ucfirst($a['status'])) ?></span>
                    <span class="badge"><?= $a['auction_type'] === 'prebuy' ? 'Prebuy Pool' : 'Standard Auction' ?></span>
                    <?php if (!empty($a['private_pass']) || !empty($a['share_token'])): ?>
                        <span class="badge">Private</span>
                    <?php endif; ?>
                </div>

                <?php if (!empty($a['image_url'])): ?>
                    <p><img class="thumb" style="max-width:420px;height:auto;" src="<?= e($a['image_url']) ?>" alt=""></p>
                <?php endif; ?>

                <p><?= nl2br(e($a['description'])) ?></p>

                <div class="meta">
                    Seller:
                    <a href="?a=profile&id=<?= (int)$a['user_id'] ?>"><?= e($a['seller']) ?></a>
                    | Rating: <?= e(star_html($sellerStats['avg'])) ?>
                    (<?= (int)$sellerStats['count'] ?>)
                </div>

                <div class="meta">
                    Category: <?= e($a['category'] ?? 'Uncategorized') ?>
                </div>

                <div class="meta">
                    Created: <?= e($a['created_at']) ?> UTC
                </div>

                <div class="meta">
                    Ends: <?= e($a['ends_at']) ?> UTC
                    (<?= e(time_left($a)) ?>)
                </div>

                <div class="meta">
                    Hits: <?= (int)$a['hits'] ?>
                </div>

                <?php if ($a['ship_date']): ?>
                    <div class="meta">
                        Planned ship date: <?= e($a['ship_date']) ?>
                    </div>
                <?php endif; ?>

                <?php if ($isOwner && !empty($a['share_token'])): ?>
                    <div class="alert success">
                        Share link:<br>
                        <code><?= e(share_url($a)) ?></code>
                    </div>
                <?php endif; ?>

                <?php if ($isOwner && !empty($a['private_pass'])): ?>
                    <div class="alert success">
                        This auction is password protected. Only users who know the access password can view it.
                    </div>
                <?php endif; ?>

                <?php if ($isOwner): ?>
                    <p><a href="?a=pool&id=<?= (int)$a['id'] ?>"><?= $a['auction_type'] === 'prebuy' ? 'Pool manager' : 'Orders for this auction' ?></a>: buyers, quantities, addresses, shipping, CSV.</p>
                <?php endif; ?>

                <?php if ($isOwner && auction_live($a)): ?>
                    <form method="post" action="?a=auction&id=<?= (int)$a['id'] ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="end_early">
                        <button class="danger" onclick="return confirm('End this auction now?')">
                            End auction early
                        </button>
                    </form>
                <?php endif; ?>

                <?php if ($isOwner && !auction_live($a)): ?>
                    <form method="post" action="?a=auction&id=<?= (int)$a['id'] ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="relist">

                        <label>Relist for how many days?</label>
                        <input type="number" name="relist_days" value="7" min="1" max="90">

                        <button type="submit">Relist auction</button>
                    </form>
                <?php endif; ?>

                <?php if ($a['auction_type'] === 'standard'): ?>
                    <hr>

                    <h2>Bidding</h2>

                    <div class="meta">
                        Current price:
                        <strong><?= e(money($a['current_price'])) ?></strong>
                    </div>

                    <div class="meta">
                        Minimum next bid:
                        <strong><?= e(money(min_next_bid($a))) ?></strong>
                    </div>

                    <?php if (!empty($a['buy_now_price'])): ?>
                        <div class="meta">
                            Buy It Now:
                            <strong><?= e(money($a['buy_now_price'])) ?></strong>
                        </div>
                    <?php endif; ?>

                    <?php if (auction_live($a) && !$isOwner): ?>
                        <?php if ($u): ?>
                            <form method="post" action="?a=auction&id=<?= (int)$a['id'] ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="bid">

                                <label>Bid amount</label>
                                <input type="number" step="1" min="<?= (int)min_next_bid($a) ?>" name="amount" value="<?= (int)min_next_bid($a) ?>" required>
                                <div class="field-note">Your bid is held from your balance until someone outbids you (then it comes straight back).</div>

                                <br><br>
                                <button type="submit">Place Bid</button>
                            </form>

                            <?php if (!empty($a['buy_now_price'])): ?>
                                <form method="post" action="?a=auction&id=<?= (int)$a['id'] ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="buy_now">
                                    <br>
                                    <button class="secondary" onclick="return confirm('Buy it now for <?= e(money($a['buy_now_price'])) ?>? The payment is held until you confirm delivery.')">
                                        Buy It Now
                                    </button>
                                </form>
                            <?php endif; ?>
                        <?php else: ?>
                            <p><a href="?a=login">Login</a> to bid or buy.</p>
                        <?php endif; ?>
                    <?php endif; ?>

                    <?php if ($bids): ?>
                        <h3>Bid history</h3>
                        <table>
                            <tr>
                                <th>Bidder</th>
                                <th>Amount</th>
                                <th>Time</th>
                            </tr>
                            <?php foreach ($bids as $bid): ?>
                                <tr>
                                    <td><?= e($bid['username']) ?></td>
                                    <td><?= e(money($bid['amount'])) ?></td>
                                    <td><?= e($bid['created_at']) ?> UTC</td>
                                </tr>
                            <?php endforeach; ?>
                        </table>
                    <?php endif; ?>
                <?php else: ?>
                    <hr>

                    <h2>Prebuy Pool</h2>

                    <div class="meta">
                        Price per unit:
                        <strong><?= e(money($a['prebuy_price'])) ?></strong>
                    </div>

                    <div class="meta">
                        Total quantity: <strong><?= (int)$a['qty_total'] ?></strong>
                    </div>

                    <div class="meta">
                        Pledged quantity: <strong><?= (int)$pledged ?></strong>
                    </div>

                    <div class="meta">
                        Remaining: <strong><?= (int)$remaining ?></strong>
                    </div>

                    <div class="meta">
                        Minimum needed to pool: <strong><?= (int)$a['min_pool_qty'] ?></strong>
                    </div>

                    <?php if ($u): ?>
                        <?php $myPledges = all("SELECT * FROM orders WHERE auction_id = ? AND buyer_id = ? AND type = 'prebuy' AND status IN ('pledged','pooled','shipped','complete','disputed') ORDER BY id", [$a['id'], $u['id']]); ?>
                        <?php foreach ($myPledges as $mp): ?>
                            <div class="meta">
                                Your pledge: <?= (int)$mp['qty'] ?> for <strong><?= e(money($mp['amount'])) ?></strong> (<?= e($mp['status']) ?>)
                                <?php if ($mp['status'] === 'pledged' && auction_live($a)): ?>
                                    <form method="post" action="?a=auction&id=<?= (int)$a['id'] ?>" class="inline">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="unpledge">
                                        <input type="hidden" name="order_id" value="<?= (int)$mp['id'] ?>">
                                        <button class="secondary" type="submit">Withdraw</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>

                    <?php if (auction_live($a) && !$isOwner && $remaining > 0): ?>
                        <?php if ($u): ?>
                            <form method="post" action="?a=auction&id=<?= (int)$a['id'] ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="prebuy_buy">

                                <label>Quantity</label>
                                <input type="number" name="qty" value="1" min="1" max="<?= (int)$remaining ?>">

                                <br><br>
                                <button type="submit">Pledge Prebuy</button>
                            </form>
                        <?php else: ?>
                            <p><a href="?a=login">Login</a> to join this prebuy pool.</p>
                        <?php endif; ?>
                    <?php endif; ?>
                <?php endif; ?>
            </div>

            <div>
                <div class="panel-box">
                    <h3>Seller</h3>
                    <p>
                        <a href="?a=profile&id=<?= (int)$a['user_id'] ?>"><?= e($a['seller']) ?></a>
                    </p>
                    <p><?= e(star_html($sellerStats['avg'])) ?> (<?= (int)$sellerStats['count'] ?> ratings)</p>

                    <?php if ($u && (int)$u['id'] !== (int)$a['user_id']): ?>
                        <p>
                            <a href="?a=message_compose&to=<?= (int)$a['user_id'] ?>">Message seller</a>
                        </p>
                    <?php endif; ?>
                </div>

                <div class="panel-box">
                    <h3>Status</h3>
                    <p class="small">
                        Bids are held from the bidder's balance; when someone bids more, the previous bid comes back at once.
                        When the auction ends, the winning bid becomes the payment. It is held until the buyer confirms delivery, then paid to the seller.
                    </p>
                    <p class="small">
                        Prebuy pledges are held too. If the minimum is not reached, everyone gets their coins back; if it is, each payment is held until that buyer has the item.
                    </p>
                </div>
            </div>
        </div>
        <?php
        render_footer();
        break;

    case 'home':
        $u = current_user();
        $categories = all('SELECT * FROM categories ORDER BY name');

        $cat = (int)($_GET['cat'] ?? 0);
        $search = trim((string)($_GET['q'] ?? ''));
        $type = (string)($_GET['type'] ?? '');
        $status = (string)($_GET['status'] ?? 'active');

        $sql = "SELECT a.*, u.username AS seller, c.name AS category
                FROM auctions a
                JOIN users u ON u.id = a.user_id
                LEFT JOIN categories c ON c.id = a.category_id
                WHERE 1=1";

        $params = [];

        $access = ' AND ((a.private_pass IS NULL AND a.share_token IS NULL) OR a.user_id = ?';
        $params[] = $u['id'] ?? 0;

        if (!empty($_SESSION['auction_unlocked'])) {
            $ids = array_map('intval', array_keys($_SESSION['auction_unlocked']));
            if ($ids) {
                $access .= ' OR a.id IN (' . implode(',', $ids) . ')';
            }
        }

        if ($u && $u['role'] === 'admin') {
            $access .= ' OR 1=1';
        }

        $access .= ')';
        $sql .= $access;

        if ($status === 'active') {
            $sql .= " AND a.status = 'active' AND a.ends_at > ?";
            $params[] = now();
        } elseif ($status === 'ended') {
            $sql .= " AND (
                        a.status IN ('ended','sold','pooled','failed')
                        OR (a.status = 'active' AND a.ends_at <= ?)
                     )";
            $params[] = now();
        }

        if ($cat > 0) {
            $sql .= ' AND a.category_id = ?';
            $params[] = $cat;
        }

        if ($type === 'standard' || $type === 'prebuy') {
            $sql .= ' AND a.auction_type = ?';
            $params[] = $type;
        }

        if ($search !== '') {
            $sql .= ' AND (a.title LIKE ? OR a.description LIKE ?)';
            $params[] = '%' . $search . '%';
            $params[] = '%' . $search . '%';
        }

        $sql .= " ORDER BY CASE WHEN a.status = 'active' AND a.ends_at > ? THEN 0 ELSE 1 END,
                           a.ends_at ASC
                  LIMIT 100";
        $params[] = now();

        $items = all($sql, $params);

        render_header('Browse');
        ?>
        <div class="toolbar">
            <form method="get">
                <input type="hidden" name="a" value="home">

                <input name="q" value="<?= e($search) ?>" placeholder="Search auctions...">

                <select name="cat">
                    <option value="0">All categories</option>
                    <?php foreach ($categories as $c): ?>
                        <option value="<?= (int)$c['id'] ?>" <?= $cat === (int)$c['id'] ? 'selected' : '' ?>>
                            <?= e($c['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <select name="type">
                    <option value="">All types</option>
                    <option value="standard" <?= $type === 'standard' ? 'selected' : '' ?>>Standard</option>
                    <option value="prebuy" <?= $type === 'prebuy' ? 'selected' : '' ?>>Prebuy</option>
                </select>

                <select name="status">
                    <option value="active" <?= $status === 'active' ? 'selected' : '' ?>>Active</option>
                    <option value="ended" <?= $status === 'ended' ? 'selected' : '' ?>>Ended</option>
                </select>

                <button type="submit">Search</button>
            </form>
        </div>

        <div class="grid">
            <?php if ($items): ?>
                <?php foreach ($items as $item): ?>
                    <?php auction_card($item); ?>
                <?php endforeach; ?>
            <?php else: ?>
                <div class="panel-box">No auctions found.</div>
            <?php endif; ?>
        </div>
        <?php
        render_footer();
        break;

    case 'profile':
        $profileId = (int)($_GET['id'] ?? 0);
        $profile = one('SELECT * FROM users WHERE id = ?', [$profileId]);

        if (!$profile) {
            render_header('Not Found');
            echo '<div class="alert error">User not found.</div>';
            render_footer();
            break;
        }

        $me = current_user();
        $do = (string)($_POST['action'] ?? '');

        if ($do === 'rate') {
            $me = require_login();

            $traded = one(
                "SELECT o.id FROM orders o JOIN auctions a ON a.id = o.auction_id
                 WHERE o.status = 'complete' AND ((o.buyer_id = ? AND a.user_id = ?) OR (o.buyer_id = ? AND a.user_id = ?)) LIMIT 1",
                [$me['id'], $profile['id'], $profile['id'], $me['id']]
            );
            if ((int)$me['id'] === (int)$profile['id']) {
                flash('You cannot rate yourself.', 'error');
            } elseif (!$traded) {
                flash('You can rate a member after a completed order with them.', 'error');
            } else {
                $stars = (int)($_POST['stars'] ?? 0);
                $comment = trim((string)($_POST['comment'] ?? ''));

                if ($stars < 1 || $stars > 5) {
                    flash('Stars must be 1-5.', 'error');
                } else {
                    $existing = one(
                        'SELECT id FROM ratings WHERE rater_id = ? AND target_id = ?',
                        [$me['id'], $profile['id']]
                    );

                    if ($existing) {
                        q(
                            'UPDATE ratings SET stars = ?, comment = ?, created_at = ? WHERE id = ?',
                            [$stars, $comment, now(), $existing['id']]
                        );
                    } else {
                        q(
                            'INSERT INTO ratings (target_id, rater_id, stars, comment, created_at)
                             VALUES (?, ?, ?, ?, ?)',
                            [$profile['id'], $me['id'], $stars, $comment, now()]
                        );
                    }

                    flash('Rating saved.');
                    redirect('?a=profile&id=' . (int)$profile['id']);
                }
            }
        }

        $stats = rating_stats((int)$profile['id']);

        $activeAuctions = all(
            "SELECT a.*, c.name AS category, (SELECT username FROM users WHERE id = a.user_id) AS seller
             FROM auctions a
             LEFT JOIN categories c ON c.id = a.category_id
             WHERE a.user_id = ? AND a.status = 'active' AND a.ends_at > ?
             ORDER BY a.ends_at ASC
             LIMIT 50",
            [$profile['id'], now()]
        );

        $endedAuctions = all(
            "SELECT a.*, c.name AS category, (SELECT username FROM users WHERE id = a.user_id) AS seller
             FROM auctions a
             LEFT JOIN categories c ON c.id = a.category_id
             WHERE a.user_id = ?
               AND (
                    a.status IN ('ended','sold','pooled','failed')
                    OR (a.status = 'active' AND a.ends_at <= ?)
               )
             ORDER BY a.ends_at DESC
             LIMIT 50",
            [$profile['id'], now()]
        );

        $ratings = all(
            'SELECT r.*, u.username AS rater
             FROM ratings r
             JOIN users u ON u.id = r.rater_id
             WHERE r.target_id = ?
             ORDER BY r.created_at DESC
             LIMIT 50',
            [$profile['id']]
        );

        render_header($profile['username']);
        ?>
        <div class="two-col">
            <div class="panel-box">
                <h1><?= e($profile['username']) ?></h1>

                <p>
                    <?= e(star_html($stats['avg'])) ?>
                    (<?= (int)$stats['count'] ?> ratings)
                </p>

                <p class="small">
                    Member since <?= e($profile['created_at']) ?> UTC.
                </p>

                <?php if (!empty($profile['bio'])): ?>
                    <p><?= nl2br(e($profile['bio'])) ?></p>
                <?php endif; ?>

                <?php if ($me && (int)$me['id'] !== (int)$profile['id']): ?>
                    <p>
                        <a href="?a=message_compose&to=<?= (int)$profile['id'] ?>">Message this user</a>
                    </p>

                    <h3>Rate seller/user</h3>
                    <form method="post" action="?a=profile&id=<?= (int)$profile['id'] ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="rate">

                        <select name="stars">
                            <option value="5">5 stars</option>
                            <option value="4">4 stars</option>
                            <option value="3">3 stars</option>
                            <option value="2">2 stars</option>
                            <option value="1">1 star</option>
                        </select>

                        <br><br>
                        <textarea name="comment" placeholder="Optional comment"></textarea>

                        <br><br>
                        <button type="submit">Save Rating</button>
                    </form>
                <?php endif; ?>

                <hr>

                <h2>Active auctions</h2>
                <div class="grid">
                    <?php if ($activeAuctions): ?>
                        <?php foreach ($activeAuctions as $item): ?>
                            <?php auction_card($item); ?>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="small">No active auctions.</div>
                    <?php endif; ?>
                </div>

                <h2>Ended auctions</h2>
                <div class="grid">
                    <?php if ($endedAuctions): ?>
                        <?php foreach ($endedAuctions as $item): ?>
                            <?php auction_card($item); ?>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="small">No ended auctions.</div>
                    <?php endif; ?>
                </div>
            </div>

            <div>
                <div class="panel-box">
                    <h3>Recent ratings</h3>

                    <?php if ($ratings): ?>
                        <?php foreach ($ratings as $r): ?>
                            <div style="border-bottom:1px solid var(--line); padding:8px 0;">
                                <strong><?= e(star_html((float)$r['stars'])) ?></strong>
                                from
                                <a href="?a=profile&id=<?= (int)$r['rater_id'] ?>"><?= e($r['rater']) ?></a>
                                <div class="small"><?= e($r['created_at']) ?> UTC</div>
                                <?php if ($r['comment'] !== ''): ?>
                                    <div><?= nl2br(e($r['comment'])) ?></div>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="small">No ratings yet.</div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php
        render_footer();
        break;

    case 'messages':
        $u = require_login();
        $tab = ($_GET['tab'] ?? 'inbox') === 'sent' ? 'sent' : 'inbox';

        if ($tab === 'sent') {
            $rows = all(
                'SELECT m.*, u.username AS other
                 FROM messages m
                 JOIN users u ON u.id = m.to_id
                 WHERE m.from_id = ?
                 ORDER BY m.created_at DESC
                 LIMIT 100',
                [$u['id']]
            );
        } else {
            $rows = all(
                'SELECT m.*, u.username AS other
                 FROM messages m
                 JOIN users u ON u.id = m.from_id
                 WHERE m.to_id = ?
                 ORDER BY m.created_at DESC
                 LIMIT 100',
                [$u['id']]
            );
        }

        render_header('Messages');
        ?>
        <div class="panel-box">
            <h1>Messages</h1>

            <p>
                <a href="?a=messages">Inbox</a> |
                <a href="?a=messages&tab=sent">Sent</a> |
                <a href="?a=message_compose">Compose</a>
            </p>

            <table>
                <tr>
                    <th><?= $tab === 'sent' ? 'To' : 'From' ?></th>
                    <th>Subject</th>
                    <th>Preview</th>
                    <th>Date</th>
                    <th></th>
                </tr>

                <?php if ($rows): ?>
                    <?php foreach ($rows as $m): ?>
                        <?php
                        $subject = decrypt_text($m['subject']);
                        $body = decrypt_text($m['body']);
                        ?>
                        <tr>
                            <td><?= e($m['other']) ?></td>
                            <td><?= e($subject !== '' ? $subject : '(no subject)') ?></td>
                            <td><?= e(substr($body, 0, 80)) ?></td>
                            <td><?= e($m['created_at']) ?> UTC</td>
                            <td><a href="?a=message_view&id=<?= (int)$m['id'] ?>">Open</a></td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="5">No messages.</td>
                    </tr>
                <?php endif; ?>
            </table>
        </div>
        <?php
        render_footer();
        break;

    case 'message_view':
        $u = require_login();
        $id = (int)($_GET['id'] ?? 0);

        $m = one('SELECT * FROM messages WHERE id = ?', [$id]);

        if (!$m || !((int)$m['to_id'] === (int)$u['id'] || (int)$m['from_id'] === (int)$u['id'])) {
            render_header('Not Found');
            echo '<div class="alert error">Message not found.</div>';
            render_footer();
            break;
        }

        if ((int)$m['to_id'] === (int)$u['id'] && empty($m['read_at'])) {
            q('UPDATE messages SET read_at = ? WHERE id = ?', [now(), $m['id']]);
        }

        $other = one(
            'SELECT id, username FROM users WHERE id = ?',
            [(int)$m['to_id'] === (int)$u['id'] ? $m['from_id'] : $m['to_id']]
        );

        render_header('Message');
        ?>
        <div class="panel-box">
            <h1><?= e(decrypt_text($m['subject']) ?: '(no subject)') ?></h1>

            <p class="small">
                <?php if ((int)$m['to_id'] === (int)$u['id']): ?>
                    From <a href="?a=profile&id=<?= (int)$other['id'] ?>"><?= e($other['username']) ?></a>
                <?php else: ?>
                    To <a href="?a=profile&id=<?= (int)$other['id'] ?>"><?= e($other['username']) ?></a>
                <?php endif; ?>
                on <?= e($m['created_at']) ?> UTC
            </p>

            <p><?= nl2br(e(decrypt_text($m['body']))) ?></p>

            <p>
                <a href="?a=message_compose&to=<?= (int)$other['id'] ?>">Reply</a>
                |
                <a href="?a=messages">Back to inbox</a>
            </p>
        </div>
        <?php
        render_footer();
        break;

    case 'message_compose':
        $u = require_login();

        $toId = (int)($_GET['to'] ?? 0);
        $toUser = $toId ? one('SELECT * FROM users WHERE id = ?', [$toId]) : null;

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $toUsername = trim((string)($_POST['to_username'] ?? ''));
            $subject = trim((string)($_POST['subject'] ?? ''));
            $body = trim((string)($_POST['body'] ?? ''));

            $target = one('SELECT * FROM users WHERE username = ?', [$toUsername]);

            if (!$target) {
                flash('Recipient not found.', 'error');
            } elseif ((int)$target['id'] === (int)$u['id']) {
                flash('You cannot message yourself.', 'error');
            } elseif ($body === '') {
                flash('Message body is required.', 'error');
            } else {
                q(
                    'INSERT INTO messages (from_id, to_id, subject, body, created_at)
                     VALUES (?, ?, ?, ?, ?)',
                    [
                        $u['id'],
                        $target['id'],
                        encrypt_text($subject !== '' ? $subject : '(no subject)'),
                        encrypt_text($body),
                        now(),
                    ]
                );

                flash('Message sent.');
                redirect('?a=messages');
            }
        }

        render_header('Compose Message');
        ?>
        <div class="panel-box" style="max-width:650px;">
            <h1>Compose Message</h1>

            <form method="post" action="?a=message_compose">
                <?= csrf_field() ?>

                <label>To username</label>
                <input name="to_username" value="<?= e($toUser['username'] ?? '') ?>" required>

                <label>Subject</label>
                <input name="subject">

                <label>Message</label>
                <textarea name="body" required></textarea>

                <br><br>
                <button type="submit">Send</button>
            </form>
        </div>
        <?php
        render_footer();
        break;

    case 'orders':
        $u = require_login();
        $tab = ($_GET['tab'] ?? 'purchases') === 'sales' ? 'sales' : 'purchases';
        $do = (string)($_POST['action'] ?? '');

        if ($do === 'save_default_address') {
            $addr = trim((string)($_POST['address'] ?? ''));
            q('UPDATE users SET addr_enc = ? WHERE id = ?', [$addr === '' ? null : encrypt_text(mb_substr($addr, 0, 600)), $u['id']]);
            flash($addr === '' ? 'Saved address removed.' : 'Saved. New orders get this address automatically.');
            redirect('?a=orders&tab=' . $tab);
        }

        if ($do !== '') {
            $orderId = (int)($_POST['order_id'] ?? 0);
            $order = one(
                'SELECT o.*, a.user_id AS seller_id, a.title
                 FROM orders o JOIN auctions a ON a.id = o.auction_id
                 WHERE o.id = ?',
                [$orderId]
            );
            $isBuyer = $order && (int)$order['buyer_id'] === (int)$u['id'];
            $isSeller = $order && (int)$order['seller_id'] === (int)$u['id'];
            $open = $order && in_array($order['status'], ['paid', 'pooled', 'shipped'], true);
            $msg = 'You cannot do that on this order.';
            $ok = false;
            $notice = null;

            if ($order && $do === 'set_address' && ($isBuyer || $isSeller) && !in_array($order['status'], ['refunded', 'withdrawn', 'failed'], true)) {
                $addr = trim((string)($_POST['address'] ?? ''));
                $col = $isBuyer ? 'buyer_addr_enc' : 'seller_addr_enc';
                q("UPDATE orders SET $col = ? WHERE id = ?", [$addr === '' ? null : encrypt_text(mb_substr($addr, 0, 600)), $orderId]);
                if ($isBuyer && !empty($_POST['save_default'])) {
                    q('UPDATE users SET addr_enc = ? WHERE id = ?', [$addr === '' ? null : encrypt_text(mb_substr($addr, 0, 600)), $u['id']]);
                }
                $ok = true; $msg = 'Address saved. Only the buyer and the seller of this order can see it.';
                $notice = [$isBuyer ? (int)$order['seller_id'] : (int)$order['buyer_id'], 'Address added: ' . $order['title'],
                    ($isBuyer ? 'The buyer' : 'The seller') . ' added an address to order #' . $orderId . ' ("' . $order['title'] . '"). See it on the Orders page.'];
            } elseif ($order && $do === 'mark_shipped' && ($isSeller || $u['role'] === 'admin') && in_array($order['status'], ['paid', 'pooled'], true)) {
                $note = trim((string)($_POST['tracking'] ?? ''));
                q("UPDATE orders SET status = 'shipped', shipped_at = ?, tracking_enc = ? WHERE id = ?",
                    [now(), $note === '' ? null : encrypt_text(mb_substr($note, 0, 300)), $orderId]);
                $ok = true; $msg = 'Marked as shipped. You are paid when the buyer confirms (or after ' . (int)ESCROW_AUTO_RELEASE_DAYS . ' days without a problem report).';
                $notice = [(int)$order['buyer_id'], 'Shipped: ' . $order['title'], 'Order #' . $orderId . ' ("' . $order['title'] . '") was shipped' . ($note !== '' ? ' - ' . $note : '') . '. When it arrives, press "I received it" on the Orders page.'];
            } elseif ($order && $do === 'confirm_received' && $isBuyer && $open) {
                $paid = tx(function () use ($order, $orderId) {
                    $o = one("SELECT * FROM orders WHERE id = ? AND status IN ('paid', 'pooled', 'shipped')", [$orderId]);
                    if (!$o) {
                        return false;
                    }
                    if (!empty($o['hold_id'])) {
                        wallet_pay((int)$o['hold_id'], (int)$order['seller_id'], 'escrow_release');
                    }
                    q("UPDATE orders SET status = 'complete', received_at = ? WHERE id = ?", [now(), $orderId]);
                    return true;
                });
                if ($paid) {
                    $ok = true; $msg = 'Thanks! The payment went to the seller. You can now rate them on their profile.';
                    $notice = [(int)$order['seller_id'], 'Paid: ' . $order['title'], 'The buyer confirmed order #' . $orderId . ' ("' . $order['title'] . '"). ' . money($order['amount']) . ' is now in your balance.'];
                }
            } elseif ($order && $do === 'dispute' && $isBuyer && $open) {
                $why = trim((string)($_POST['reason'] ?? ''));
                if ($why === '') {
                    $msg = 'Please say what went wrong.';
                } else {
                    q("UPDATE orders SET status = 'disputed', dispute_enc = ? WHERE id = ?", [encrypt_text(mb_substr($why, 0, 1000)), $orderId]);
                    $ok = true; $msg = 'Problem reported. The payment stays held while the site admin looks at it.';
                    $notice = [(int)$order['seller_id'], 'Problem reported: ' . $order['title'], 'The buyer reported a problem with order #' . $orderId . ': ' . $why . "\nThe payment stays held until the admin decides."];
                }
            }

            flash($msg, $ok ? 'success' : 'error');
            if ($ok && $notice) {
                notify($notice[0], $notice[1], $notice[2]);
            }
            redirect('?a=orders&tab=' . $tab . '#o' . $orderId);
        }

        if ($tab === 'purchases') {
            $rows = all(
                "SELECT o.*, a.title, a.user_id AS seller_id, u.username AS other
                 FROM orders o
                 JOIN auctions a ON a.id = o.auction_id
                 JOIN users u ON u.id = a.user_id
                 WHERE o.buyer_id = ? AND o.status <> 'withdrawn'
                 ORDER BY o.created_at DESC
                 LIMIT 100",
                [$u['id']]
            );
        } else {
            $rows = all(
                "SELECT o.*, a.title, a.user_id AS seller_id, u.username AS other
                 FROM orders o
                 JOIN auctions a ON a.id = o.auction_id
                 JOIN users u ON u.id = o.buyer_id
                 WHERE a.user_id = ? AND o.status <> 'withdrawn'
                 ORDER BY o.created_at DESC
                 LIMIT 100",
                [$u['id']]
            );
        }
        $savedAddr = decrypt_text($u['addr_enc'] ?? '');
        $statusText = [
            'pledged' => 'Pledged (held, pool still open)',
            'pooled' => 'Paid, held until delivery',
            'paid' => 'Paid, held until delivery',
            'shipped' => 'Shipped, held until the buyer confirms',
            'complete' => 'Complete, paid to the seller',
            'disputed' => 'Problem reported, held for the admin',
            'refunded' => 'Refunded',
            'failed' => 'Failed',
        ];

        render_header('Orders');
        ?>
        <div class="panel-box">
            <h1>Orders</h1>
            <p>
                <a href="?a=orders"><?= $tab === 'purchases' ? '<strong>Purchases</strong>' : 'Purchases' ?></a> |
                <a href="?a=orders&tab=sales"><?= $tab === 'sales' ? '<strong>Sales</strong>' : 'Sales' ?></a>
            </p>
            <p class="small">
                Payments are held by the site until the buyer confirms delivery. Addresses are stored encrypted:
                only the buyer and the seller of an order can read them.
            </p>
            <?php if ($tab === 'purchases'): ?>
                <form method="post" action="?a=orders">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="save_default_address">
                    <label>My saved shipping address (added to new orders automatically)</label>
                    <textarea name="address" rows="3" style="width:100%;max-width:520px;"><?= e($savedAddr) ?></textarea>
                    <br><button type="submit">Save</button>
                </form>
            <?php endif; ?>
        </div>

        <?php if (!$rows): ?>
            <div class="panel-box"><p>No orders.</p></div>
        <?php endif; ?>

        <?php foreach ($rows as $o): ?>
            <?php
            $buyerAddr = decrypt_text($o['buyer_addr_enc'] ?? '');
            $sellerAddr = decrypt_text($o['seller_addr_enc'] ?? '');
            $tracking = decrypt_text($o['tracking_enc'] ?? '');
            $myAddr = $tab === 'purchases' ? $buyerAddr : $sellerAddr;
            $theirAddr = $tab === 'purchases' ? $sellerAddr : $buyerAddr;
            $live = in_array($o['status'], ['paid', 'pooled', 'shipped'], true);
            ?>
            <div class="panel-box" id="o<?= (int)$o['id'] ?>">
                <h3>
                    #<?= (int)$o['id'] ?> -
                    <a href="?a=auction&id=<?= (int)$o['auction_id'] ?>"><?= e($o['title']) ?></a>
                </h3>
                <div class="meta">
                    <?= $tab === 'purchases' ? 'Seller' : 'Buyer' ?>:
                    <a href="?a=profile&id=<?= (int)($tab === 'purchases' ? $o['seller_id'] : $o['buyer_id']) ?>"><?= e($o['other']) ?></a>
                    | <?= e($o['type']) ?> | qty <?= (int)$o['qty'] ?> | <strong><?= e(money($o['amount'])) ?></strong>
                    | <?= e($statusText[$o['status']] ?? $o['status']) ?>
                    <?= $o['ship_date'] ? '| planned ship date ' . e($o['ship_date']) : '' ?>
                </div>
                <?php if ($tracking !== ''): ?>
                    <div class="meta">Shipping note / tracking: <?= e($tracking) ?></div>
                <?php endif; ?>

                <div class="two-col">
                    <div>
                        <strong><?= $tab === 'purchases' ? "The seller's address" : 'Ship to (buyer)' ?></strong>
                        <p><?= $theirAddr !== '' ? nl2br(e($theirAddr)) : '<span class="small">Not added yet.</span>' ?></p>
                    </div>
                    <div>
                        <?php if (!in_array($o['status'], ['refunded', 'failed'], true)): ?>
                            <form method="post" action="?a=orders&tab=<?= e($tab) ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="set_address">
                                <input type="hidden" name="order_id" value="<?= (int)$o['id'] ?>">
                                <label><?= $tab === 'purchases' ? 'My shipping address' : 'My return / contact address (optional)' ?></label>
                                <textarea name="address" rows="3" style="width:100%;"><?= e($myAddr) ?></textarea>
                                <?php if ($tab === 'purchases'): ?>
                                    <label class="small"><input type="checkbox" name="save_default" value="1"> also save it for my next orders</label>
                                <?php endif; ?>
                                <br><button type="submit">Save address</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if ($tab === 'sales' && in_array($o['status'], ['paid', 'pooled'], true)): ?>
                    <form method="post" action="?a=orders&tab=sales">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="mark_shipped">
                        <input type="hidden" name="order_id" value="<?= (int)$o['id'] ?>">
                        <input name="tracking" placeholder="Tracking number / shipping note (optional)" style="width:320px;">
                        <button type="submit">Mark shipped</button>
                    </form>
                <?php endif; ?>

                <?php if ($tab === 'purchases' && $live): ?>
                    <form method="post" action="?a=orders" class="inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="confirm_received">
                        <input type="hidden" name="order_id" value="<?= (int)$o['id'] ?>">
                        <button type="submit" onclick="return confirm('Did you receive the item? The payment goes to the seller.')">I received it</button>
                    </form>
                    <details style="display:inline-block;margin-left:10px;">
                        <summary>Report a problem</summary>
                        <form method="post" action="?a=orders">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="dispute">
                            <input type="hidden" name="order_id" value="<?= (int)$o['id'] ?>">
                            <textarea name="reason" rows="2" style="width:320px;" placeholder="What went wrong?" required></textarea>
                            <br><button class="danger" type="submit">Report</button>
                        </form>
                    </details>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
        <?php
        render_footer();
        break;

    case 'pool':
        $u = require_login();
        $a = get_auction((int)($_GET['id'] ?? 0));
        if (!$a || !((int)$a['user_id'] === (int)$u['id'] || $u['role'] === 'admin')) {
            http_response_code(403);
            render_header('Pool manager');
            echo '<div class="alert error">Only the seller (or the admin) can open this page.</div>';
            render_footer();
            break;
        }
        $do = (string)($_POST['action'] ?? '');
        if ($do === 'ship_selected') {
            $ids = array_map('intval', (array)($_POST['ids'] ?? []));
            $note = trim((string)($_POST['tracking'] ?? ''));
            $n = 0;
            foreach ($ids as $oid) {
                $o = one("SELECT * FROM orders WHERE id = ? AND auction_id = ? AND status IN ('paid', 'pooled')", [$oid, $a['id']]);
                if (!$o) {
                    continue;
                }
                q("UPDATE orders SET status = 'shipped', shipped_at = ?, tracking_enc = ? WHERE id = ?",
                    [now(), $note === '' ? null : encrypt_text(mb_substr($note, 0, 300)), $oid]);
                notify((int)$o['buyer_id'], 'Shipped: ' . $a['title'], 'Your order #' . $oid . ' ("' . $a['title'] . '") was shipped' . ($note !== '' ? ' - ' . $note : '') . '. When it arrives, press "I received it" on the Orders page.');
                $n++;
            }
            flash($n . ' order(s) marked as shipped.', $n ? 'success' : 'error');
            redirect('?a=pool&id=' . (int)$a['id']);
        }

        $orders = all(
            "SELECT o.*, u.username AS buyer FROM orders o JOIN users u ON u.id = o.buyer_id
             WHERE o.auction_id = ? AND o.status <> 'withdrawn' ORDER BY o.id",
            [$a['id']]
        );

        if (isset($_GET['csv'])) {
            $cell = function ($v): string {
                $v = (string)$v;
                if ($v !== '' && strpos('=+-@', $v[0]) !== false) {
                    $v = "'" . $v;                          // a spreadsheet must not run it as a formula
                }
                return '"' . str_replace('"', '""', $v) . '"';
            };
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="auction-' . (int)$a['id'] . '-orders.csv"');
            echo implode(',', array_map($cell, ['order', 'buyer', 'qty', 'amount', 'status', 'address', 'tracking', 'created_utc', 'shipped_utc', 'received_utc'])) . "\r\n";
            foreach ($orders as $o) {
                echo implode(',', array_map($cell, [
                    $o['id'], $o['buyer'], $o['qty'], (int)$o['amount'], $o['status'],
                    str_replace(["\r\n", "\n", "\r"], ', ', decrypt_text($o['buyer_addr_enc'] ?? '')),
                    decrypt_text($o['tracking_enc'] ?? ''), $o['created_at'], $o['shipped_at'] ?? '', $o['received_at'] ?? '',
                ])) . "\r\n";
            }
            exit;
        }

        $sum = ['qty' => 0, 'held' => 0, 'paid_out' => 0, 'to_ship' => 0, 'no_address' => 0];
        foreach ($orders as $o) {
            if (in_array($o['status'], ['pledged', 'pooled', 'paid', 'shipped', 'complete', 'disputed'], true)) {
                $sum['qty'] += (int)$o['qty'];
            }
            if (in_array($o['status'], ['pledged', 'pooled', 'paid', 'shipped', 'disputed'], true)) {
                $sum['held'] += (int)$o['amount'];
            }
            if ($o['status'] === 'complete') {
                $sum['paid_out'] += (int)$o['amount'];
            }
            if (in_array($o['status'], ['pooled', 'paid'], true)) {
                $sum['to_ship']++;
                if (empty($o['buyer_addr_enc'])) {
                    $sum['no_address']++;
                }
            }
        }

        render_header('Pool manager');
        ?>
        <div class="panel-box">
            <h1><?= $a['auction_type'] === 'prebuy' ? 'Pool manager' : 'Orders' ?>: <?= e($a['title']) ?></h1>
            <p class="meta">
                Status: <?= e($a['status']) ?> |
                units ordered: <strong><?= (int)$sum['qty'] ?></strong><?= $a['auction_type'] === 'prebuy' ? ' of ' . (int)$a['qty_total'] . ' (minimum ' . (int)$a['min_pool_qty'] . ')' : '' ?> |
                held for you: <strong><?= e(money($sum['held'])) ?></strong> |
                paid out: <strong><?= e(money($sum['paid_out'])) ?></strong> |
                to ship: <strong><?= (int)$sum['to_ship'] ?></strong><?= $sum['no_address'] ? ' (' . (int)$sum['no_address'] . ' still without an address)' : '' ?>
            </p>
            <p><a href="?a=pool&id=<?= (int)$a['id'] ?>&csv=1">Download CSV</a> | <a href="?a=auction&id=<?= (int)$a['id'] ?>">Back to the auction</a></p>

            <form method="post" action="?a=pool&id=<?= (int)$a['id'] ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="ship_selected">
                <table>
                    <tr><th></th><th>#</th><th>Buyer</th><th>Qty</th><th>Amount</th><th>Status</th><th>Ship to</th><th>Tracking</th><th>Shipped</th></tr>
                    <?php foreach ($orders as $o): ?>
                        <tr>
                            <td><?php if (in_array($o['status'], ['paid', 'pooled'], true)): ?><input type="checkbox" name="ids[]" value="<?= (int)$o['id'] ?>"><?php endif; ?></td>
                            <td><?= (int)$o['id'] ?></td>
                            <td><a href="?a=profile&id=<?= (int)$o['buyer_id'] ?>"><?= e($o['buyer']) ?></a></td>
                            <td><?= (int)$o['qty'] ?></td>
                            <td><?= e(money($o['amount'])) ?></td>
                            <td><?= e($o['status']) ?></td>
                            <td class="small"><?= nl2br(e(decrypt_text($o['buyer_addr_enc'] ?? '') ?: '-')) ?></td>
                            <td class="small"><?= e(decrypt_text($o['tracking_enc'] ?? '')) ?></td>
                            <td class="small"><?= e($o['shipped_at'] ?? '') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$orders): ?><tr><td colspan="9">No orders yet.</td></tr><?php endif; ?>
                </table>
                <br>
                <input name="tracking" placeholder="Tracking / shipping note for the selected (optional)" style="width:340px;">
                <button type="submit">Mark selected as shipped</button>
            </form>
        </div>
        <?php
        render_footer();
        break;

    case 'admin':
        $admin = require_admin();
        $panel = (string)($_GET['panel'] ?? 'dashboard');
        $do = (string)($_POST['action'] ?? '');

        if ($do === 'add_category') {
            $name = trim((string)($_POST['name'] ?? ''));

            if ($name === '') {
                flash('Category name required.', 'error');
            } else {
                try {
                    q('INSERT INTO categories (name) VALUES (?)', [$name]);
                    flash('Category added.');
                } catch (Throwable $ex) {
                    flash('Category could not be added. It may already exist.', 'error');
                }
            }

            redirect('?a=admin&panel=categories');
        }

        if ($do === 'adjust_tokens') {
            $userId = (int)($_POST['user_id'] ?? 0);
            $raw = trim((string)($_POST['amount'] ?? ''));
            $amount = preg_match('/^-?\d{1,12}$/', $raw) ? (int)$raw : 0;
            $reason = trim((string)($_POST['reason'] ?? 'admin_adjustment'));

            $target = one('SELECT id, tokens FROM users WHERE id = ?', [$userId]);

            if (!$target) {
                flash('User not found.', 'error');
            } elseif ($amount === 0) {
                flash('Amount must be a whole number, not zero.', 'error');
            } elseif ((int)$target['tokens'] + $amount < 0) {
                flash('That would make the balance negative (held coins cannot be taken).', 'error');
            } else {
                add_tokens($userId, $amount, 'admin: ' . ($reason !== '' ? $reason : 'adjustment'));
                flash('Balance adjusted.');
            }

            redirect('?a=admin&panel=users');
        }

        if ($do === 'resolve_refund' || $do === 'resolve_pay') {
            $orderId = (int)($_POST['order_id'] ?? 0);
            $o = one("SELECT o.*, a.user_id AS seller_id, a.title FROM orders o JOIN auctions a ON a.id = o.auction_id WHERE o.id = ? AND o.status = 'disputed'", [$orderId]);
            if (!$o) {
                flash('That order is not waiting for a decision.', 'error');
            } else {
                tx(function () use ($o, $do) {
                    if (!empty($o['hold_id'])) {
                        if ($do === 'resolve_refund') {
                            wallet_release((int)$o['hold_id'], 'dispute_refund');
                        } else {
                            wallet_pay((int)$o['hold_id'], (int)$o['seller_id'], 'dispute_paid_to_seller');
                        }
                    }
                    q('UPDATE orders SET status = ?, received_at = ? WHERE id = ?', [$do === 'resolve_refund' ? 'refunded' : 'complete', now(), (int)$o['id']]);
                });
                $txt = $do === 'resolve_refund' ? 'refunded to the buyer' : 'paid to the seller';
                notify((int)$o['buyer_id'], 'Decision: order #' . (int)$o['id'], 'The admin decided order #' . (int)$o['id'] . ' ("' . $o['title'] . '"): ' . money($o['amount']) . ' ' . $txt . '.');
                notify((int)$o['seller_id'], 'Decision: order #' . (int)$o['id'], 'The admin decided order #' . (int)$o['id'] . ' ("' . $o['title'] . '"): ' . money($o['amount']) . ' ' . $txt . '.');
                flash('Order #' . (int)$o['id'] . ': ' . $txt . '.');
            }
            redirect('?a=admin&panel=disputes');
        }

        if ($do === 'end_auction') {
            $auctionId = (int)($_POST['auction_id'] ?? 0);

            q(
                "UPDATE auctions SET ends_at = ? WHERE id = ? AND status = 'active'",
                [now(), $auctionId]
            );

            $fresh = one('SELECT * FROM auctions WHERE id = ?', [$auctionId]);
            if ($fresh) {
                finalize_auction($fresh);
            }

            flash('Auction ended.');
            redirect('?a=admin&panel=auctions');
        }

        if ($do === 'delete_auction') {
            $auctionId = (int)($_POST['auction_id'] ?? 0);
            $busy = one("SELECT COUNT(*) AS c FROM orders WHERE auction_id = ? AND status IN ('paid', 'pooled', 'shipped', 'disputed')", [$auctionId]);
            if ((int)($busy['c'] ?? 0) > 0) {
                flash('This auction has paid orders still waiting for delivery: finish or refund them first (their money is held).', 'error');
                redirect('?a=admin&panel=auctions');
            }
            try {
                tx(function () use ($auctionId) {
                    // give back everything still held for it: bids and open pledges
                    foreach (all("SELECT id FROM holds WHERE auction_id = ? AND status = 'held'", [$auctionId]) as $h) {
                        wallet_release((int)$h['id'], 'admin_delete_refund');
                    }
                    foreach (all("SELECT * FROM orders WHERE auction_id = ? AND type = 'prebuy' AND status = 'pledged' AND hold_id IS NULL", [$auctionId]) as $p) {
                        add_tokens((int)$p['buyer_id'], (int)$p['amount'], 'admin_delete_refund', $auctionId);   // pledges from before the update
                    }
                    q('DELETE FROM bids WHERE auction_id = ?', [$auctionId]);
                    q('DELETE FROM orders WHERE auction_id = ?', [$auctionId]);
                    q('DELETE FROM auctions WHERE id = ?', [$auctionId]);
                });
                flash('Auction deleted. Held bids and pledges went back to their owners.');
            } catch (Throwable $ex) {
                flash('Delete failed.', 'error');
            }

            redirect('?a=admin&panel=auctions');
        }

        render_header('Admin');
        ?>
        <div class="panel-box">
            <h1>Admin</h1>

            <p>
                <a href="?a=admin">Dashboard</a> |
                <a href="?a=admin&panel=users">Users</a> |
                <a href="?a=admin&panel=auctions">Auctions</a> |
                <a href="?a=admin&panel=categories">Categories</a> |
                <a href="?a=admin&panel=orders">Orders</a> |
                <a href="?a=admin&panel=disputes">Problems reported</a>
            </p>
        </div>

        <?php if ($panel === 'users'): ?>
            <?php $users = all('SELECT * FROM users ORDER BY id'); ?>
            <div class="panel-box">
                <h2>Users</h2>

                <table>
                    <tr>
                        <th>ID</th>
                        <th>Username</th>
                        <th>Email</th>
                        <th>Role</th>
                        <th>Balance</th>
                        <th>Held</th>
                        <th>Credit / debit (whole coins; for testing until the Escaro API is connected)</th>
                    </tr>

                    <?php foreach ($users as $user): ?>
                        <tr>
                            <td><?= (int)$user['id'] ?></td>
                            <td>
                                <a href="?a=profile&id=<?= (int)$user['id'] ?>">
                                    <?= e($user['username']) ?>
                                </a>
                            </td>
                            <td><?= e($user['email']) ?></td>
                            <td><?= e($user['role']) ?></td>
                            <td><?= e(number_format((int)$user['tokens'])) ?></td>
                            <td><?= e(number_format(wallet_held_total((int)$user['id']))) ?></td>
                            <td>
                                <form method="post" action="?a=admin&panel=users">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="adjust_tokens">
                                    <input type="hidden" name="user_id" value="<?= (int)$user['id'] ?>">

                                    <input type="number" step="1" name="amount" value="100" style="width:110px;">
                                    <input name="reason" value="admin adjustment" style="width:160px;">

                                    <button type="submit">Apply</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </table>
            </div>
        <?php elseif ($panel === 'auctions'): ?>
            <?php
            $auctions = all(
                'SELECT a.*, u.username
                 FROM auctions a
                 JOIN users u ON u.id = a.user_id
                 ORDER BY a.id DESC
                 LIMIT 200'
            );
            ?>
            <div class="panel-box">
                <h2>Auctions</h2>

                <table>
                    <tr>
                        <th>ID</th>
                        <th>Title</th>
                        <th>Seller</th>
                        <th>Type</th>
                        <th>Status</th>
                        <th>Ends</th>
                        <th>Hits</th>
                        <th>Actions</th>
                    </tr>

                    <?php foreach ($auctions as $a): ?>
                        <tr>
                            <td><?= (int)$a['id'] ?></td>
                            <td><a href="?a=auction&id=<?= (int)$a['id'] ?>"><?= e($a['title']) ?></a></td>
                            <td><?= e($a['username']) ?></td>
                            <td><?= e($a['auction_type']) ?></td>
                            <td><?= e($a['status']) ?></td>
                            <td><?= e($a['ends_at']) ?> UTC</td>
                            <td><?= (int)$a['hits'] ?></td>
                            <td>
                                <?php if ($a['status'] === 'active'): ?>
                                    <form method="post" action="?a=admin&panel=auctions" class="inline">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="end_auction">
                                        <input type="hidden" name="auction_id" value="<?= (int)$a['id'] ?>">
                                        <button class="secondary" type="submit">End</button>
                                    </form>
                                <?php endif; ?>

                                <form method="post" action="?a=admin&panel=auctions" class="inline">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="delete_auction">
                                    <input type="hidden" name="auction_id" value="<?= (int)$a['id'] ?>">
                                    <button class="danger" onclick="return confirm('Delete this auction?')">Delete</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </table>
            </div>
        <?php elseif ($panel === 'categories'): ?>
            <?php $categories = all('SELECT * FROM categories ORDER BY name'); ?>
            <div class="panel-box">
                <h2>Categories</h2>

                <form method="post" action="?a=admin&panel=categories">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="add_category">

                    <input name="name" placeholder="New category name" required>
                    <button type="submit">Add Category</button>
                </form>

                <br>

                <table>
                    <tr>
                        <th>ID</th>
                        <th>Name</th>
                    </tr>

                    <?php foreach ($categories as $cat): ?>
                        <tr>
                            <td><?= (int)$cat['id'] ?></td>
                            <td><?= e($cat['name']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </table>
            </div>
        <?php elseif ($panel === 'orders'): ?>
            <?php
            $orders = all(
                'SELECT o.*, a.title, u.username AS buyer
                 FROM orders o
                 JOIN auctions a ON a.id = o.auction_id
                 JOIN users u ON u.id = o.buyer_id
                 ORDER BY o.id DESC
                 LIMIT 200'
            );
            ?>
            <div class="panel-box">
                <h2>Orders</h2>

                <table>
                    <tr>
                        <th>ID</th>
                        <th>Auction</th>
                        <th>Buyer</th>
                        <th>Type</th>
                        <th>Qty</th>
                        <th>Amount</th>
                        <th>Status</th>
                        <th>Ship date</th>
                        <th>Created</th>
                    </tr>

                    <?php foreach ($orders as $o): ?>
                        <tr>
                            <td><?= (int)$o['id'] ?></td>
                            <td><?= e($o['title']) ?></td>
                            <td><?= e($o['buyer']) ?></td>
                            <td><?= e($o['type']) ?></td>
                            <td><?= (int)$o['qty'] ?></td>
                            <td><?= e(money($o['amount'])) ?></td>
                            <td><?= e($o['status']) ?></td>
                            <td><?= e($o['ship_date'] ?: '') ?></td>
                            <td><?= e($o['created_at']) ?> UTC</td>
                        </tr>
                    <?php endforeach; ?>
                </table>
            </div>
        <?php elseif ($panel === 'disputes'): ?>
            <?php
            $disputes = all(
                "SELECT o.*, a.title, ub.username AS buyer, us.username AS seller
                 FROM orders o JOIN auctions a ON a.id = o.auction_id
                 JOIN users ub ON ub.id = o.buyer_id JOIN users us ON us.id = a.user_id
                 WHERE o.status = 'disputed' ORDER BY o.id"
            );
            ?>
            <div class="panel-box">
                <h2>Problems reported</h2>
                <p class="small">The payment of each order here is held. Read the problem (and the members' messages), then decide.</p>
                <table>
                    <tr><th>#</th><th>Auction</th><th>Buyer</th><th>Seller</th><th>Amount</th><th>Problem</th><th>Tracking</th><th>Decide</th></tr>
                    <?php foreach ($disputes as $o): ?>
                        <tr>
                            <td><?= (int)$o['id'] ?></td>
                            <td><a href="?a=auction&id=<?= (int)$o['auction_id'] ?>"><?= e($o['title']) ?></a></td>
                            <td><?= e($o['buyer']) ?></td>
                            <td><?= e($o['seller']) ?></td>
                            <td><?= e(money($o['amount'])) ?></td>
                            <td class="small"><?= nl2br(e(decrypt_text($o['dispute_enc'] ?? ''))) ?></td>
                            <td class="small"><?= e(decrypt_text($o['tracking_enc'] ?? '')) ?></td>
                            <td>
                                <form method="post" action="?a=admin&panel=disputes" class="inline">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="resolve_refund">
                                    <input type="hidden" name="order_id" value="<?= (int)$o['id'] ?>">
                                    <button class="secondary" onclick="return confirm('Refund the buyer?')">Refund buyer</button>
                                </form>
                                <form method="post" action="?a=admin&panel=disputes" class="inline">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="resolve_pay">
                                    <input type="hidden" name="order_id" value="<?= (int)$o['id'] ?>">
                                    <button onclick="return confirm('Pay the seller?')">Pay seller</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$disputes): ?><tr><td colspan="8">Nothing waiting.</td></tr><?php endif; ?>
                </table>
            </div>
        <?php else: ?>
            <?php
            $userCount = one('SELECT COUNT(*) AS c FROM users')['c'] ?? 0;
            $auctionCount = one('SELECT COUNT(*) AS c FROM auctions')['c'] ?? 0;
            $activeCount = one("SELECT COUNT(*) AS c FROM auctions WHERE status = 'active' AND ends_at > ?", [now()])['c'] ?? 0;
            $orderCount = one('SELECT COUNT(*) AS c FROM orders')['c'] ?? 0;
            $tokenSupply = one('SELECT COALESCE(SUM(tokens), 0) AS s FROM users')['s'] ?? 0;
            $heldSupply = one("SELECT COALESCE(SUM(amount), 0) AS s FROM holds WHERE status = 'held'")['s'] ?? 0;
            $disputeCount = one("SELECT COUNT(*) AS c FROM orders WHERE status = 'disputed'")['c'] ?? 0;
            ?>
            <div class="panel-box">
                <h2>Dashboard</h2>

                <p>Users: <strong><?= (int)$userCount ?></strong></p>
                <p>Total auctions: <strong><?= (int)$auctionCount ?></strong></p>
                <p>Active auctions: <strong><?= (int)$activeCount ?></strong></p>
                <p>Orders: <strong><?= (int)$orderCount ?></strong></p>
                <p>In balances: <strong><?= e(money($tokenSupply)) ?></strong></p>
                <p>Held (bids, pledges, payments waiting for delivery): <strong><?= e(money($heldSupply)) ?></strong></p>
                <p>Problems waiting for a decision: <strong><a href="?a=admin&panel=disputes"><?= (int)$disputeCount ?></a></strong></p>
            </div>
        <?php endif; ?>

        <?php
        render_footer();
        break;

    default:
        redirect('?a=home');
        break;
}