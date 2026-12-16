<?php
/**
 * TDD Payments — sign-in, team access and shared storage for index.html.
 *
 * Everything is kept in ./data as JSON inside .php files that start with
 * an exit guard, so the files can never be read over the web even if the
 * host ignores data/.htaccess.
 *
 * Roles: admin (everything, manages people), editor (changes the books),
 * viewer (read only, e.g. an auditor).
 *
 * First run: the server writes a setup code to data/setup-code.php. Read it
 * in cPanel → File Manager and enter it on the setup screen to create the
 * first admin. Forgot the only admin password? Delete data/users.php in File
 * Manager and set up again (the books are kept).
 */
declare(strict_types=1);

date_default_timezone_set('Asia/Colombo');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('X-Frame-Options: DENY');

const DATA = __DIR__ . '/data';
const GUARD = "<?php exit; ?>\n";
const SECTIONS = ['settings', 'accounts', 'customers', 'vendors', 'products', 'invoices', 'estimates', 'bills', 'txns', 'employees', 'payruns', 'recon', 'recurring', 'receipts'];
const SECTION_LABEL = ['settings' => 'business setup', 'accounts' => 'chart of accounts', 'customers' => 'customers', 'vendors' => 'vendors', 'products' => 'products & services', 'invoices' => 'invoices', 'estimates' => 'estimates', 'bills' => 'bills', 'txns' => 'transactions', 'employees' => 'team members', 'payruns' => 'payroll', 'recon' => 'reconciliation', 'recurring' => 'recurring invoices', 'receipts' => 'receipts'];
const ROLES = ['admin', 'editor', 'viewer'];
const COOKIE = 'tddp_auth';
const SESSION_DAYS = 30;
const INVITE_DAYS = 7;
const MIN_PASSWORD = 10;
const MAX_BODY = 25 * 1024 * 1024;

/* ---------- helpers ---------- */
function out(array $data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function fail(string $error, int $code, array $extra = []): void
{
    out(['error' => $error] + $extra, $code);
}
function ensure_data(): void
{
    if (!is_dir(DATA) && !@mkdir(DATA, 0700, true)) fail('storage_unwritable', 500);
    if (!is_file(DATA . '/.htaccess')) @file_put_contents(DATA . '/.htaccess', "Require all denied\nDeny from all\n");
    if (!is_file(DATA . '/index.html')) @file_put_contents(DATA . '/index.html', '');
}
function rd(string $name, $default)
{
    $f = DATA . "/$name.php";
    if (!is_file($f)) return $default;
    $raw = file_get_contents($f);
    if ($raw === false || strncmp($raw, GUARD, strlen(GUARD)) !== 0) return $default;
    $v = json_decode(substr($raw, strlen(GUARD)), true);
    return $v === null ? $default : $v;
}
function wr(string $name, $value): void
{
    $f = DATA . "/$name.php";
    $tmp = DATA . "/.$name." . bin2hex(random_bytes(4)) . '.tmp.php';
    $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false || file_put_contents($tmp, GUARD . $json, LOCK_EX) === false || !@rename($tmp, $f)) {
        @unlink($tmp);
        fail('storage_unwritable', 500);
    }
}
/** Run $fn while holding the data lock, so two saves never interleave. */
function locked(callable $fn)
{
    $h = fopen(DATA . '/.lock', 'c');
    if (!$h) fail('storage_unwritable', 500);
    flock($h, LOCK_EX);
    try {
        return $fn();
    } finally {
        flock($h, LOCK_UN);
        fclose($h);
    }
}
function b64u(string $s): string
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}
function ub64u(string $s): string
{
    return (string) base64_decode(strtr($s, '-_', '+/'));
}
function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || (($_SERVER['SERVER_PORT'] ?? '') === '443');
}
function cookie_path(): string
{
    $d = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
    return rtrim($d, '/') . '/';
}
function secret(): string
{
    $c = rd('config', null);
    if (!is_array($c) || empty($c['secret'])) {
        $c = ['secret' => bin2hex(random_bytes(32)), 'created' => time()];
        wr('config', $c);
    }
    return $c['secret'];
}
function users(): array
{
    $u = rd('users', []);
    return is_array($u) ? $u : [];
}
function pub(array $u): array
{
    return ['id' => $u['id'], 'email' => $u['email'], 'name' => $u['name'] ?? '', 'role' => $u['role'], 'pending' => empty($u['hash'])];
}
function client_ip(): string
{
    return (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
}
function valid_email(string $e): bool
{
    return (bool) filter_var($e, FILTER_VALIDATE_EMAIL) && strlen($e) <= 200;
}
function new_token(): string
{
    return b64u(random_bytes(24));
}

/* ---------- sessions (signed cookie) ---------- */
function set_auth(array $u): void
{
    $exp = time() + SESSION_DAYS * 86400;
    $p = b64u(json_encode(['u' => $u['id'], 'e' => $exp, 'v' => $u['tv'] ?? 1]));
    $t = $p . '.' . b64u(hash_hmac('sha256', $p, secret(), true));
    setcookie(COOKIE, $t, ['expires' => $exp, 'path' => cookie_path(), 'secure' => is_https(), 'httponly' => true, 'samesite' => 'Strict']);
}
function clear_auth(): void
{
    setcookie(COOKIE, '', ['expires' => time() - 3600, 'path' => cookie_path(), 'secure' => is_https(), 'httponly' => true, 'samesite' => 'Strict']);
}
function current_user(): ?array
{
    $t = $_COOKIE[COOKIE] ?? '';
    if (!is_string($t) || substr_count($t, '.') !== 1) return null;
    [$p, $sig] = explode('.', $t);
    if (!hash_equals(b64u(hash_hmac('sha256', $p, secret(), true)), $sig)) return null;
    $d = json_decode(ub64u($p), true);
    if (!is_array($d) || ($d['e'] ?? 0) < time()) return null;
    foreach (users() as $u) {
        if ($u['id'] === ($d['u'] ?? null) && !empty($u['hash']) && ($u['tv'] ?? 1) === ($d['v'] ?? 0)) return $u;
    }
    return null;
}
function need_user(array $roles = ROLES): array
{
    $u = current_user();
    if (!$u) fail('signed_out', 401);
    if (!in_array($u['role'], $roles, true)) fail($u['role'] === 'viewer' ? 'read_only' : 'not_allowed', 403);
    return $u;
}

/* ---------- sign-in throttling ---------- */
function throttle_check(): void
{
    $a = rd('attempts', []);
    $k = hash('sha256', client_ip());
    if (isset($a[$k]) && ($a[$k]['until'] ?? 0) > time()) fail('too_many_attempts', 429, ['retryAfter' => $a[$k]['until'] - time()]);
}
function throttle_hit(bool $ok): void
{
    locked(function () use ($ok) {
        $a = rd('attempts', []);
        $k = hash('sha256', client_ip());
        foreach ($a as $kk => $v) if (($v['t'] ?? 0) < time() - 86400) unset($a[$kk]);
        if ($ok) {
            unset($a[$k]);
        } else {
            $n = ($a[$k]['n'] ?? 0) + 1;
            $a[$k] = ['n' => $n, 't' => time(), 'until' => $n >= 5 ? time() + 900 : 0];
            if ($n >= 5) $a[$k]['n'] = 0;
        }
        wr('attempts', $a);
    });
}

/* ---------- debt tracker ----------
 * Kept apart from the books: its own file (data/debts.php) with its own ids.
 * Amounts are whole cents. The remaining balance is never stored; it is always
 * original - opening payments - later payments. */
function debt_db(): array
{
    $d = rd('debts', null);
    // An unreadable file must never be mistaken for an empty one and saved over.
    if ($d === null && is_file(DATA . '/debts.php')) fail('debts_unreadable', 500);
    $d = is_array($d) ? $d : [];
    return ['debts' => $d['debts'] ?? [], 'payments' => $d['payments'] ?? [], 'log' => $d['log'] ?? []];
}
function debt_index(array $rows, string $id): ?int
{
    foreach ($rows as $k => $r) if ($r['id'] === $id) return $k;
    return null;
}
function debt_rs(int $cents): string
{
    return 'Rs. ' . number_format($cents / 100, 2);
}
/** What is still owed, leaving one payment out when it is being edited. */
function debt_left(array $db, array $debt, string $except = ''): int
{
    $left = $debt['original'];
    foreach ($db['payments'] as $p) if ($p['debtId'] === $debt['id'] && $p['id'] !== $except) $left -= $p['amount'];
    return $left;
}
function debt_log(array &$db, array $u, array $debt, string $what): void
{
    $db['log'][] = ['t' => time(), 'u' => ($u['name'] ?? '') ?: $u['email'], 'debtId' => $debt['id'], 'name' => $debt['name'], 'd' => $what];
}
function debt_text(array $a, string $k, int $max): string
{
    $v = $a[$k] ?? '';
    return is_string($v) && preg_match('/^.{0,' . $max . '}/us', trim($v), $m) ? $m[0] : '';
}
function debt_date(array $a, string $k, bool $required): string
{
    $v = debt_text($a, $k, 20);
    if ($v === '' && !$required) return '';
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $v, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) fail('bad_date', 400);
    return $v;
}
function debt_cents(array $a, string $k, bool $zeroOk = false): int
{
    $v = $a[$k] ?? 0;
    if (!is_int($v) || $v < ($zeroOk ? 0 : 1) || $v > 100000000000000) fail('bad_amount', 400);
    return $v;
}
function debt_id(array $a, string $k = 'id'): string
{
    $v = $a[$k] ?? '';
    if (!is_string($v) || !preg_match('/^[a-z0-9]{6,40}$/D', $v)) fail('bad_request', 400);
    return $v;
}
/** Run one change under the data lock and send back the whole tracker. */
function debt_change(callable $fn): void
{
    $db = locked(function () use ($fn) {
        $db = debt_db();
        $fn($db);
        wr('debts', $db);
        return $db;
    });
    out($db);
}

/* ---------- activity log ---------- */
/** The sent invoice that a private link token belongs to, or null. Drafts are never shown. */
function invoice_by_token(string $t): ?array
{
    if (strlen($t) < 20 || strlen($t) > 80) return null;
    $invs = rd('book-invoices', []);
    foreach ((is_array($invs) ? $invs : []) as $inv) {
        if (empty($inv['vtok']) || !is_string($inv['vtok']) || !hash_equals($inv['vtok'], $t)) continue;
        return ($inv['status'] ?? '') === 'draft' ? null : $inv;
    }
    return null;
}
function invoice_views(): array
{
    $v = rd('invoice-views', []);
    return is_array($v) ? $v : [];
}
function log_event(array $u, string $what, string $section = ''): void
{
    $log = rd('activity', []);
    if (!is_array($log)) $log = [];
    $last = end($log);
    // Autosave fires often: fold repeated edits of the same section by the same person into one line.
    if ($section !== '' && is_array($last) && ($last['u'] ?? '') === $u['email'] && ($last['s'] ?? '') === $section && ($last['t'] ?? 0) > time() - 600) {
        $log[count($log) - 1]['t'] = time();
    } else {
        $log[] = ['t' => time(), 'u' => $u['email'], 'd' => $what, 's' => $section];
    }
    if (count($log) > 2000) $log = array_slice($log, -2000);
    wr('activity', $log);
}

/* ---------- request ---------- */
ensure_data();
$action = (string) ($_GET['action'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

/*
 * Bank SMS from the phone (MacroDroid etc.). Not a browser call, so it skips
 * the browser checks below and is authorised by the phone key instead.
 * Accepts GET or POST, with key/from/msg as query, form or JSON fields;
 * the key may also come in an X-Key header.
 */
if ($action === 'sms-in') {
    $p = $_GET + $_POST;
    $raw = $method === 'POST' ? file_get_contents('php://input', false, null, 0, 20000) : '';
    if ($raw && ($j = json_decode($raw, true)) && is_array($j)) $p = $j + $p;
    $key = (string) ($_SERVER['HTTP_X_KEY'] ?? ($p['key'] ?? ''));
    $cfg = rd('sms-config', null);
    if (!is_array($cfg) || empty($cfg['keyHash']) || $key === '' || !hash_equals($cfg['keyHash'], hash('sha256', $key))) fail('bad_key', 403);
    $msg = trim(substr(is_string($p['msg'] ?? null) ? $p['msg'] : '', 0, 1000));
    $from = trim(substr(is_string($p['from'] ?? null) ? $p['from'] : '', 0, 60));
    if ($msg === '') fail('no_message', 400);
    // Never keep one-time codes on the server.
    if (preg_match('/\b(otp|one[- ]time|verification|passcode)\b/i', $msg)) out(['ok' => true, 'stored' => false]);
    $stored = locked(function () use ($msg, $from) {
        $box = rd('sms-inbox', []);
        if (!is_array($box)) $box = [];
        $today = date('Y-m-d');
        $n = 0;
        foreach ($box as $b) if (substr($b['at'] ?? '', 0, 10) === $today) $n++;
        if ($n >= 500) return false;
        foreach (array_slice($box, -20) as $b) if (($b['msg'] ?? '') === $msg && (time() - ($b['t'] ?? 0)) < 120) return true; // phone retried
        $box[] = ['id' => bin2hex(random_bytes(6)), 't' => time(), 'at' => date('Y-m-d H:i'), 'from' => $from, 'msg' => $msg];
        if (count($box) > 3000) $box = array_slice($box, -3000);
        wr('sms-inbox', $box);
        return true;
    });
    if (!$stored) fail('daily_limit', 429);
    out(['ok' => true, 'stored' => true]);
}
$in = [];
if ($method === 'POST') {
    if (($_SERVER['HTTP_X_TDD'] ?? '') !== '1') fail('bad_request', 400);
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '') {
        $o = parse_url($origin);
        $oh = ($o['host'] ?? '') . (isset($o['port']) ? ':' . $o['port'] : '');
        if (strcasecmp($oh, (string) ($_SERVER['HTTP_HOST'] ?? '')) !== 0) fail('bad_origin', 403);
    }
    $len = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($len > MAX_BODY) fail('too_large', 413);
    $raw = file_get_contents('php://input');
    $in = json_decode($raw === false || $raw === '' ? '{}' : $raw, true);
    if (!is_array($in)) fail('bad_request', 400);
}
$str = function (string $k, int $max = 300) use ($in): string {
    $v = $in[$k] ?? '';
    return is_string($v) ? trim(substr($v, 0, $max)) : '';
};
$post = function () use ($method) {
    if ($method !== 'POST') fail('bad_request', 405);
};

switch ($action) {
    case 'status':
        $st = rd('book-settings', []);
        $brand = ['name' => is_string($st['name'] ?? null) ? substr($st['name'], 0, 120) : '', 'logo' => (is_string($st['logo'] ?? null) && strncmp($st['logo'], 'data:image/', 11) === 0 && strlen($st['logo']) < 300000) ? $st['logo'] : ''];
                $all = users();
        $hasAdmin = false;
        foreach ($all as $u) if ($u['role'] === 'admin' && !empty($u['hash'])) $hasAdmin = true;
        if (!$hasAdmin) {
            if (!is_array(rd('setup-code', null))) wr('setup-code', ['code' => strtoupper(substr(str_replace(['-', '_'], '', b64u(random_bytes(12))), 0, 10)), 'created' => time()]);
            out(['setup' => true, 'brand' => $brand]);
        }
        $u = current_user();
        out(['setup' => false, 'user' => $u ? pub($u) : null, 'brand' => $brand]);

    case 'setup':
        $post();
        throttle_check();
        $email = strtolower($str('email', 200));
        $pass = (string) ($in['password'] ?? '');
        $name = $str('name', 100);
        $code = strtoupper($str('code', 40));
        $res = locked(function () use ($email, $pass, $name, $code) {
            foreach (users() as $u) if ($u['role'] === 'admin' && !empty($u['hash'])) return 'already_setup';
            $sc = rd('setup-code', null);
            if (!is_array($sc) || $code === '' || !hash_equals((string) $sc['code'], $code)) return 'bad_code';
            if (!valid_email($email)) return 'bad_email';
            if (strlen($pass) < MIN_PASSWORD) return 'weak_password';
            $u = ['id' => bin2hex(random_bytes(8)), 'email' => $email, 'name' => $name, 'role' => 'admin', 'hash' => password_hash($pass, PASSWORD_DEFAULT), 'tv' => 1, 'created' => time()];
            // Keep anyone already invited; drop a previous admin record with the same email.
            $all = array_values(array_filter(users(), function ($x) use ($email) { return $x['email'] !== $email; }));
            $all[] = $u;
            wr('users', $all);
            @unlink(DATA . '/setup-code.php');
            log_event($u, 'Set up the books and became admin');
            return $u;
        });
        if (is_string($res)) {
            if ($res === 'bad_code') throttle_hit(false);
            fail($res, $res === 'already_setup' ? 409 : 400);
        }
        throttle_hit(true);
        set_auth($res);
        out(['user' => pub($res)]);

    case 'login':
        $post();
        throttle_check();
        $email = strtolower($str('email', 200));
        $pass = (string) ($in['password'] ?? '');
        $found = null;
        foreach (users() as $u) if ($u['email'] === $email) $found = $u;
        // Always run a hash check so timing doesn't reveal which emails exist.
        $ok = password_verify($pass, !empty($found['hash']) ? $found['hash'] : password_hash('not-a-user', PASSWORD_DEFAULT));
        if (!$found || empty($found['hash']) || !$ok) {
            throttle_hit(false);
            fail('bad_credentials', 401);
        }
        throttle_hit(true);
        if (password_needs_rehash($found['hash'], PASSWORD_DEFAULT)) {
            locked(function () use ($found, $pass) {
                $all = users();
                foreach ($all as &$x) if ($x['id'] === $found['id']) $x['hash'] = password_hash($pass, PASSWORD_DEFAULT);
                wr('users', $all);
            });
        }
        locked(function () use ($found) { log_event($found, 'Signed in'); });
        set_auth($found);
        out(['user' => pub($found)]);

    case 'logout':
        $post();
        clear_auth();
        out(['ok' => true]);

    case 'load':
        $u = need_user();
        $sections = [];
        $stamps = [];
        foreach (SECTIONS as $s) {
            $v = rd("book-$s", null);
            if ($v !== null) {
                $sections[$s] = $v;
                $stamps[$s] = filemtime(DATA . "/book-$s.php");
            }
        }
        out(['user' => pub($u), 'sections' => (object) $sections, 'stamps' => (object) $stamps, 'views' => (object) invoice_views()]);

    case 'save':
        $post();
        $u = need_user(['admin', 'editor']);
        $s = $str('section', 40);
        if (!in_array($s, SECTIONS, true)) fail('bad_section', 400);
        if (!array_key_exists('data', $in) || !is_array($in['data'])) fail('bad_request', 400);
        locked(function () use ($s, $in, $u) {
            wr("book-$s", $in['data']);
            log_event($u, 'Updated ' . SECTION_LABEL[$s], $s);
        });
        out(['ok' => true, 'stamp' => filemtime(DATA . "/book-$s.php")]);

    case 'password':
        $post();
        $u = need_user();
        $cur = (string) ($in['current'] ?? '');
        $next = (string) ($in['next'] ?? '');
        if (!password_verify($cur, $u['hash'])) fail('bad_credentials', 400);
        if (strlen($next) < MIN_PASSWORD) fail('weak_password', 400);
        $nu = locked(function () use ($u, $next) {
            $all = users();
            $me = null;
            foreach ($all as &$x) if ($x['id'] === $u['id']) {
                $x['hash'] = password_hash($next, PASSWORD_DEFAULT);
                $x['tv'] = ($x['tv'] ?? 1) + 1; // signs out other devices
                $me = $x;
            }
            unset($x);
            wr('users', $all);
            log_event($u, 'Changed their password');
            return $me;
        });
        set_auth($nu);
        out(['ok' => true]);

    case 'users':
        need_user(['admin']);
        out(['users' => array_map('pub', users())]);

    case 'invite':
        $post();
        $me = need_user(['admin']);
        $email = strtolower($str('email', 200));
        $name = $str('name', 100);
        $role = $str('role', 20);
        if (!valid_email($email)) fail('bad_email', 400);
        if (!in_array($role, ROLES, true)) fail('bad_role', 400);
        $token = new_token();
        $res = locked(function () use ($email, $name, $role, $token, $me) {
            $all = users();
            foreach ($all as $x) if ($x['email'] === $email) return 'exists';
            $u = ['id' => bin2hex(random_bytes(8)), 'email' => $email, 'name' => $name, 'role' => $role, 'hash' => '', 'tv' => 1, 'created' => time(), 'invite' => hash('sha256', $token), 'inviteExp' => time() + INVITE_DAYS * 86400];
            $all[] = $u;
            wr('users', $all);
            log_event($me, "Invited $email as $role");
            return $u;
        });
        if ($res === 'exists') fail('exists', 409);
        out(['user' => pub($res), 'token' => $token]);

    case 'link':
        $post();
        $me = need_user(['admin']);
        $id = $str('id', 40);
        $token = new_token();
        $res = locked(function () use ($id, $token, $me) {
            $all = users();
            $hit = null;
            foreach ($all as &$x) if ($x['id'] === $id) {
                $x['invite'] = hash('sha256', $token);
                $x['inviteExp'] = time() + INVITE_DAYS * 86400;
                $hit = $x;
            }
            unset($x);
            if (!$hit) return null;
            wr('users', $all);
            log_event($me, 'Made a new sign-in link for ' . $hit['email']);
            return $hit;
        });
        if (!$res) fail('not_found', 404);
        out(['user' => pub($res), 'token' => $token]);

    case 'invite-info':
        $t = (string) ($_GET['token'] ?? '');
        $h = hash('sha256', $t);
        foreach (users() as $u) {
            if (!empty($u['invite']) && hash_equals($u['invite'], $h) && ($u['inviteExp'] ?? 0) > time()) out(['email' => $u['email'], 'name' => $u['name'] ?? '', 'role' => $u['role'], 'reset' => !empty($u['hash'])]);
        }
        fail('invite_invalid', 404);

    case 'accept':
        $post();
        throttle_check();
        $t = $str('token', 100);
        $pass = (string) ($in['password'] ?? '');
        if (strlen($pass) < MIN_PASSWORD) fail('weak_password', 400);
        $h = hash('sha256', $t);
        $res = locked(function () use ($h, $pass) {
            $all = users();
            $hit = null;
            foreach ($all as &$x) {
                if (!empty($x['invite']) && hash_equals($x['invite'], $h) && ($x['inviteExp'] ?? 0) > time()) {
                    $x['hash'] = password_hash($pass, PASSWORD_DEFAULT);
                    $x['tv'] = ($x['tv'] ?? 1) + 1;
                    unset($x['invite'], $x['inviteExp']);
                    $hit = $x;
                }
            }
            unset($x);
            if (!$hit) return null;
            wr('users', $all);
            log_event($hit, 'Set their password and signed in');
            return $hit;
        });
        if (!$res) {
            throttle_hit(false);
            fail('invite_invalid', 404);
        }
        set_auth($res);
        out(['user' => pub($res)]);

    case 'role':
        $post();
        $me = need_user(['admin']);
        $id = $str('id', 40);
        $role = $str('role', 20);
        if (!in_array($role, ROLES, true)) fail('bad_role', 400);
        if ($id === $me['id']) fail('not_self', 400);
        $res = locked(function () use ($id, $role, $me) {
            $all = users();
            $hit = null;
            foreach ($all as &$x) if ($x['id'] === $id) {
                $x['role'] = $role;
                $hit = $x;
            }
            unset($x);
            if (!$hit) return null;
            wr('users', $all);
            log_event($me, 'Changed ' . $hit['email'] . " to $role");
            return $hit;
        });
        if (!$res) fail('not_found', 404);
        out(['user' => pub($res)]);

    case 'remove':
        $post();
        $me = need_user(['admin']);
        $id = $str('id', 40);
        if ($id === $me['id']) fail('not_self', 400);
        $res = locked(function () use ($id, $me) {
            $all = users();
            $gone = null;
            $keep = [];
            foreach ($all as $x) {
                if ($x['id'] === $id) $gone = $x;
                else $keep[] = $x;
            }
            if (!$gone) return null;
            wr('users', $keep);
            log_event($me, 'Removed access for ' . $gone['email']);
            return $gone;
        });
        if (!$res) fail('not_found', 404);
        out(['ok' => true]);

    case 'receipt':
        // Public: a client opens their payment receipt with the private token from the link.
        header('X-Robots-Tag: noindex, nofollow');
        $t = (string) ($_GET['t'] ?? '');
        if (strlen($t) < 20 || strlen($t) > 80) fail('not_found', 404);
        $invs = rd('book-invoices', []);
        foreach ((is_array($invs) ? $invs : []) as $inv) {
            foreach (($inv['payments'] ?? []) as $p) {
                if (empty($p['rtok']) || !is_string($p['rtok']) || !hash_equals($p['rtok'], $t)) continue;
                $st = rd('book-settings', []);
                $cs = rd('book-customers', []);
                $cn = '';
                foreach ((is_array($cs) ? $cs : []) as $c) if (($c['id'] ?? '') === ($inv['customerId'] ?? '')) $cn = (string) ($c['name'] ?? '');
                $items = array_map(function ($l) {
                    return ['name' => (string) ($l['name'] ?? ''), 'desc' => (string) ($l['desc'] ?? ''), 'qty' => $l['qty'] ?? 1, 'price' => $l['price'] ?? 0, 'taxIds' => $l['taxIds'] ?? []];
                }, $inv['items'] ?? []);
                $pays = array_map(function ($x) {
                    return ['id' => $x['id'] ?? '', 'date' => $x['date'] ?? '', 'amount' => $x['amount'] ?? 0];
                }, $inv['payments'] ?? []);
                $logo = (is_string($st['logo'] ?? null) && strncmp($st['logo'], 'data:image/', 11) === 0) ? $st['logo'] : '';
                out([
                    'biz' => ['name' => $st['name'] ?? '', 'address' => $st['address'] ?? '', 'phone' => $st['phone'] ?? '', 'email' => $st['email'] ?? '', 'web' => $st['web'] ?? '', 'logo' => $logo, 'currency' => $st['currency'] ?? 'LKR'],
                    'customer' => $cn,
                    'invoice' => ['no' => $inv['no'] ?? '', 'date' => $inv['date'] ?? '', 'items' => $items, 'discount' => $inv['discount'] ?? 0, 'discType' => $inv['discType'] ?? '', 'currency' => $inv['currency'] ?? '', 'payments' => $pays],
                    'taxes' => $st['taxes'] ?? [],
                    'payment' => ['id' => $p['id'] ?? '', 'date' => $p['date'] ?? '', 'amount' => $p['amount'] ?? 0, 'method' => $p['method'] ?? ''],
                ]);
            }
        }
        fail('not_found', 404);

    case 'invoice':
        // Public: a client opens their invoice with the private token from the link.
        header('X-Robots-Tag: noindex, nofollow');
        $inv = invoice_by_token((string) ($_GET['t'] ?? ''));
        if (!$inv) fail('not_found', 404);
        $st = rd('book-settings', []);
        $cs = rd('book-customers', []);
        // Only what is printed on the invoice itself leaves the server.
        $pick = function ($from, array $keys): array {
            return array_intersect_key(is_array($from) ? $from : [], array_flip($keys));
        };
        $cu = [];
        foreach ((is_array($cs) ? $cs : []) as $c) if (($c['id'] ?? '') === ($inv['customerId'] ?? '')) $cu = $pick($c, ['name', 'contact', 'address', 'email', 'phone']);
        $doc = $pick($inv, ['no', 'po', 'date', 'due', 'discount', 'discType', 'currency', 'notes', 'title', 'sub', 'footer', 'status']);
        $doc['items'] = array_map(function ($l) use ($pick) { return $pick($l, ['name', 'desc', 'qty', 'price', 'taxIds']); }, array_values($inv['items'] ?? []));
        $doc['payments'] = array_map(function ($x) use ($pick) { return $pick($x, ['date', 'amount']); }, array_values($inv['payments'] ?? []));
        $set = $pick($st, ['name', 'address', 'phone', 'email', 'web', 'regNo', 'logo', 'logoW', 'logoH', 'brand', 'currency', 'payInfo', 'payLink']);
        if (!is_string($set['logo'] ?? null) || strncmp($set['logo'], 'data:image/', 11) !== 0) $set['logo'] = '';
        $set['doc'] = (object) $pick($st['doc'] ?? [], ['template', 'showLogo', 'inv', 'cols']);
        $set['taxes'] = array_map(function ($x) use ($pick) { return $pick($x, ['id', 'name', 'rate']); }, array_values($st['taxes'] ?? []));
        out(['settings' => $set, 'customer' => (object) $cu, 'invoice' => $doc]);

    case 'invoice-open':
        // Public: the invoice page reports that it is on someone's screen. Sent by the page's script,
        // so link previews in WhatsApp or email don't count. Signed-in team members don't count either.
        $post();
        $inv = invoice_by_token($str('t', 80));
        if (!$inv) fail('not_found', 404);
        if (current_user()) out(['ok' => true, 'counted' => false]);
        $counted = locked(function () use ($inv) {
            $id = (string) ($inv['id'] ?? '');
            $all = invoice_views();
            $v = $all[$id] ?? ['n' => 0, 'first' => time(), 'last' => 0];
            if (time() - (int) $v['last'] < 60) return false; // a refresh, not another visit
            $v['n'] = (int) $v['n'] + 1;
            $v['last'] = time();
            $all[$id] = $v;
            wr('invoice-views', $all);
            return true;
        });
        out(['ok' => true, 'counted' => $counted]);

    case 'invoice-views':
        need_user();
        out(['views' => (object) invoice_views()]);

    case 'sms':
        need_user(['admin', 'editor']);
        $box = rd('sms-inbox', []);
        out(['messages' => array_values(is_array($box) ? $box : [])]);

    case 'sms-status':
        need_user(['admin']);
        $cfg = rd('sms-config', null);
        $box = rd('sms-inbox', []);
        $last = is_array($box) && $box ? end($box) : null;
        out(['configured' => is_array($cfg) && !empty($cfg['keyHash']), 'created' => $cfg['created'] ?? null, 'count' => is_array($box) ? count($box) : 0, 'last' => $last['t'] ?? null]);

    case 'sms-key':
        $post();
        $me = need_user(['admin']);
        $key = b64u(random_bytes(24));
        locked(function () use ($key, $me) {
            wr('sms-config', ['keyHash' => hash('sha256', $key), 'created' => time()]);
            log_event($me, 'Made a new phone key for bank SMS');
        });
        out(['key' => $key]);

    case 'activity':
        need_user();
        $log = rd('activity', []);
        out(['events' => array_reverse(array_slice(is_array($log) ? $log : [], -300))]);

    /* ---- debt tracker (separate from the books) ---- */
    case 'debts':
        need_user();
        out(debt_db());

    case 'debt-add': // one or more new debts, all or nothing
        $post();
        $u = need_user(['admin', 'editor']);
        $list = $in['debts'] ?? null;
        if (!is_array($list) || !$list || count($list) > 100) fail('bad_request', 400);
        debt_change(function (array &$db) use ($list, $u) {
            foreach ($list as $a) {
                if (!is_array($a)) fail('bad_request', 400);
                $id = debt_id($a);
                if (debt_index($db['debts'], $id) !== null) continue; // the same save sent twice
                $d = ['id' => $id, 'name' => debt_text($a, 'name', 120), 'category' => debt_text($a, 'category', 60), 'original' => debt_cents($a, 'original'), 'start' => debt_date($a, 'start', true), 'target' => debt_date($a, 'target', false), 'notes' => debt_text($a, 'notes', 2000), 'at' => time()];
                if ($d['name'] === '' || $d['category'] === '') fail('bad_request', 400);
                $paid = debt_cents($a, 'paid', true);
                if ($paid > $d['original']) fail('overpaid', 409, ['left' => $d['original']]);
                $db['debts'][] = $d;
                if ($paid > 0) $db['payments'][] = ['id' => bin2hex(random_bytes(8)), 'debtId' => $id, 'kind' => 'opening', 'amount' => $paid, 'date' => $d['start'], 'method' => '', 'ref' => '', 'notes' => 'Paid before tracking', 'at' => time()];
                debt_log($db, $u, $d, 'Added with an original amount of ' . debt_rs($d['original']) . ($paid ? ' and ' . debt_rs($paid) . ' already paid' : ''));
            }
        });

    case 'debt-edit': // the original amount is deliberately not editable
        $post();
        $u = need_user(['admin', 'editor']);
        debt_change(function (array &$db) use ($in, $u) {
            $k = debt_index($db['debts'], debt_id($in));
            if ($k === null) fail('not_found', 404);
            $old = $db['debts'][$k];
            $new = ['name' => debt_text($in, 'name', 120), 'category' => debt_text($in, 'category', 60), 'start' => debt_date($in, 'start', true), 'target' => debt_date($in, 'target', false), 'notes' => debt_text($in, 'notes', 2000)];
            if ($new['name'] === '' || $new['category'] === '') fail('bad_request', 400);
            $label = ['name' => 'name', 'category' => 'category', 'start' => 'starting date', 'target' => 'target date', 'notes' => 'notes'];
            $diff = [];
            foreach ($new as $f => $v) if ($v !== $old[$f]) $diff[] = $label[$f] . ' ' . ($old[$f] ?: 'none') . ' → ' . ($v ?: 'none');
            $db['debts'][$k] = array_merge($old, $new);
            if ($diff) debt_log($db, $u, $db['debts'][$k], 'Details edited: ' . implode(', ', $diff));
        });

    case 'debt-delete':
        $post();
        $u = need_user(['admin', 'editor']);
        debt_change(function (array &$db) use ($in, $u) {
            $id = debt_id($in);
            $k = debt_index($db['debts'], $id);
            if ($k === null) return;
            $d = $db['debts'][$k];
            $left = debt_left($db, $d);
            array_splice($db['debts'], $k, 1);
            $db['payments'] = array_values(array_filter($db['payments'], function ($p) use ($id) { return $p['debtId'] !== $id; }));
            debt_log($db, $u, $d, 'Debt deleted. Original ' . debt_rs($d['original']) . ', paid ' . debt_rs($d['original'] - $left) . ', remaining ' . debt_rs($left));
        });

    case 'debt-pay': // add a payment, or change one when edit is true
        $post();
        $u = need_user(['admin', 'editor']);
        debt_change(function (array &$db) use ($in, $u) {
            $dk = debt_index($db['debts'], debt_id($in, 'debtId'));
            if ($dk === null) fail('not_found', 404);
            $d = $db['debts'][$dk];
            $id = debt_id($in);
            $k = debt_index($db['payments'], $id);
            $edit = ($in['edit'] ?? false) === true;
            if ($edit && ($k === null || $db['payments'][$k]['debtId'] !== $d['id'])) fail('not_found', 404);
            if (!$edit && $k !== null) return; // the same save sent twice
            $amount = debt_cents($in, 'amount');
            $date = debt_date($in, 'date', true);
            if ($date > date('Y-m-d', time() + 86400)) fail('bad_date', 400); // a day's slack for other time zones
            $left = debt_left($db, $d, $id);
            if ($amount > $left) fail('overpaid', 409, ['left' => $left]);
            $opening = $edit && $db['payments'][$k]['kind'] === 'opening';
            $method = $opening ? '' : debt_text($in, 'method', 20);
            if (!$opening && !in_array($method, ['Cash', 'Bank Transfer', 'Online', 'Other'], true)) fail('bad_request', 400);
            $new = ['amount' => $amount, 'date' => $date, 'method' => $method, 'ref' => debt_text($in, 'ref', 100), 'notes' => debt_text($in, 'notes', 1000)];
            if (!$edit) {
                $db['payments'][] = ['id' => $id, 'debtId' => $d['id'], 'kind' => 'payment'] + $new + ['at' => time()];
                debt_log($db, $u, $d, 'Payment of ' . debt_rs($amount) . ' added, dated ' . $date);
                return;
            }
            $old = $db['payments'][$k];
            $diff = [];
            if ($old['amount'] !== $amount) $diff[] = 'amount ' . debt_rs($old['amount']) . ' → ' . debt_rs($amount);
            foreach (['date' => 'date', 'method' => 'method', 'ref' => 'reference', 'notes' => 'notes'] as $f => $l) if ($old[$f] !== $new[$f]) $diff[] = "$l " . ($old[$f] ?: 'none') . ' → ' . ($new[$f] ?: 'none');
            $db['payments'][$k] = array_merge($old, $new);
            if ($diff) debt_log($db, $u, $d, ($opening ? 'Opening payment' : 'Payment') . ' edited: ' . implode(', ', $diff));
        });

    case 'debt-pay-delete':
        $post();
        $u = need_user(['admin', 'editor']);
        debt_change(function (array &$db) use ($in, $u) {
            $k = debt_index($db['payments'], debt_id($in));
            if ($k === null) return;
            $p = $db['payments'][$k];
            $dk = debt_index($db['debts'], $p['debtId']);
            array_splice($db['payments'], $k, 1);
            if ($dk !== null) debt_log($db, $u, $db['debts'][$dk], ($p['kind'] === 'opening' ? 'Opening payment' : 'Payment') . ' of ' . debt_rs($p['amount']) . ' dated ' . $p['date'] . ' deleted');
        });

    default:
        fail('unknown_action', 404);
}
