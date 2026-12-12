<?php
/**
 * auth-hardening-test.php — the task #2980 sign-in fixes, run against real code on an
 * in-memory SQLite DB (no MySQL, no web server). scripts/auth-hardening-probe.php checks
 * the code is wired in; this checks it BEHAVES:
 *   1  a TOTP code is spent once (replay refused); the lockout thresholds
 *   2  the owner / an agent account is protected from a plain admin
 *   3  a password change kills the other tokens; an idle token expires; a used one slides
 *   4  a demoted / deleted account loses its privileges on the next request
 * php tests/auth-hardening-test.php   (exit 0 = all passed; needs composer install for TOTP)
 */
$root = dirname(__DIR__);
if (is_file($root . '/vendor/autoload.php')) { require $root . '/vendor/autoload.php'; }
require $root . '/include/common/sanitize.inc.php';
require $root . '/include/common/mysqlFunctions.php';
require $root . '/include/common/secretFunctions.php';
require $root . '/include/common/hashCodeFunctions.php';
require $root . '/include/common/apiKeyFunctions.php';
require $root . '/include/common/ownerFunctions.php';
require $root . '/include/common/sessionFunctions.php';
require $root . '/include/common/loginHistoryFunctions.php';
require $root . '/include/common/totpFunctions.php';

$fail = 0;
function check($label, $got, $want) {
    global $fail;
    $ok = $got === $want;
    if (!$ok) { $fail++; }
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . ($ok ? '' : '  (got ' . var_export($got, true) . ')') . "\n";
}

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->sqliteCreateFunction('CURDATE', function () { return date('Y-m-d'); }, 0);
$db->exec("CREATE TABLE user (user_id INTEGER PRIMARY KEY, email TEXT, shard_id TEXT, is_admin INT DEFAULT 0,
           is_owner INT DEFAULT 0, is_agent INT DEFAULT 0, is_manager INT DEFAULT 0, is_employee INT DEFAULT 0,
           totp_secret TEXT, totp_last_step INTEGER)");
$db->exec("CREATE TABLE api_key (api_key_id INTEGER PRIMARY KEY, device_id INT, user_id INT, api_key TEXT,
           key_born TEXT, remember_me TEXT)");
$db->exec("INSERT INTO user (user_id, email, shard_id, is_admin, is_owner, is_agent) VALUES
           (1, 'owner@nokemo.com', 's1', 1, 1, 0), (2, 'admin@nokemo.com', 's1', 1, 0, 0),
           (3, 'agent@nokemo.com', 's1', 1, 1, 1)");
function user_row($id) { global $db; return $db->query("SELECT * FROM user WHERE user_id = " . (int)$id)->fetch(PDO::FETCH_ASSOC); }
function key_count($uid) { global $db; return (int)$db->query("SELECT COUNT(*) FROM api_key WHERE user_id = " . (int)$uid)->fetchColumn(); }

// ── 1. Brute force ───────────────────────────────────────────────────────────
check('throttle: 9 account / 29 IP failures still allowed', wn_login_throttle_decision(WN_LOGIN_FAIL_MAX_USER - 1, WN_LOGIN_FAIL_MAX_IP - 1), '');
check('throttle: account limit refuses', wn_login_throttle_decision(WN_LOGIN_FAIL_MAX_USER, 0) !== '', true);
check('throttle: IP limit refuses (unknown email = user 0)', wn_login_throttle_decision(0, WN_LOGIN_FAIL_MAX_IP) !== '', true);
check('2FA tries per pending sign-in is small', WN_2FA_MAX_TRIES <= 5 && WN_2FA_MAX_TRIES > 0, true);
if (class_exists('RobThree\Auth\TwoFactorAuth')) {
    $secret = totp_instance()->createSecret();
    $db->prepare("UPDATE user SET totp_secret = ? WHERE user_id = 2")->execute([$secret]);
    $code = totp_instance()->getCode($secret);
    check('TOTP: a fresh code signs in', totp_verify_login(user_row(2), $code), true);
    check('TOTP: the same code again is refused (replay)', totp_verify_login(user_row(2), $code), false);
    check('TOTP: a stale row cannot double-spend (race)', totp_verify_login(array_merge(user_row(2), ['totp_last_step' => null]), $code), false);
    check('TOTP: a wrong code is refused', totp_verify_login(user_row(2), $code === '000000' ? '111111' : '000000'), false);
} else {
    echo "FAIL TOTP checks need robthree/twofactorauth: run composer install\n";
    $fail++;
}
check('TOTP step: older step is not fresh', totp_step_is_fresh(100, 100), false);
check('TOTP step: newer step is fresh', totp_step_is_fresh(101, 100), true);

// ── 2. Owner / agent accounts ────────────────────────────────────────────────
check('owner account is protected', wn_protected_account(user_row(1)), true);
check('agent account is protected', wn_protected_account(user_row(3)), true);
check('plain admin is not protected', wn_protected_account(user_row(2)), false);
$_SESSION = ['user_id' => 2, 'is_admin' => 1, 'is_owner' => 1];   // a forged/stale session flag
check('admin session claiming is_owner is not an owner session', wn_is_owner_session(), false);
$_SESSION = ['user_id' => 3];
check('agent account is not an owner session', wn_is_owner_session(), false);
$_SESSION = ['user_id' => 1];
check('owner signed in is an owner session', wn_is_owner_session(), true);
$GLOBALS['_SERVICE_API_KEY'] = ['scopes' => '["*"]'];
check('owner session via a service key is not', wn_is_owner_session(), false);
$GLOBALS['_SERVICE_API_KEY'] = null;

// ── 3. Tokens vs password change; idle expiry ───────────────────────────────
$k_phone = create_api_key(2, 11);
$k_web   = create_api_key(2, 12);
$k_tab   = create_api_key(2, 13);
check('stored key is a hash, not the token', (int)$db->query("SELECT COUNT(*) FROM api_key WHERE api_key = " . $db->quote($k_phone))->fetchColumn(), 0);
check('a new token validates', (int)(validate_api_key($k_phone)['user_id'] ?? 0), 2);
check('the stored hash does not work as a token', validate_api_key(wn_token_hash($k_phone)), false);
wn_revoke_user_tokens(2, 12);   // changeOwnPassword from device 12
check('password change: other devices signed out', validate_api_key($k_phone), false);
check('password change: the current device stays', (int)(validate_api_key($k_web)['user_id'] ?? 0), 2);
wn_revoke_user_tokens(2);       // reset / admin set
check('password reset: every token gone', key_count(2), 0);
$k_old = create_api_key(2, 14);
$idle  = date('Y-m-d', time() - 86400 * (WN_API_KEY_IDLE_DAYS + 1));
$db->exec("UPDATE api_key SET key_born = '$idle' WHERE user_id = 2");
check('idle token past WN_API_KEY_IDLE_DAYS refused', validate_api_key($k_old), false);
$recent = date('Y-m-d', time() - 86400 * 3);
$db->exec("UPDATE api_key SET key_born = '$recent' WHERE user_id = 2");
check('token used 3 days ago still works', (int)(validate_api_key($k_old)['user_id'] ?? 0), 2);
check('use slides key_born to today', $db->query("SELECT key_born FROM api_key WHERE user_id = 2")->fetchColumn(), date('Y-m-d'));
check('validate_api_key never returns the stored value', array_key_exists('api_key', validate_api_key($k_old) ?: []), false);

// ── 4. Stale session privileges ──────────────────────────────────────────────
$_SESSION = ['user_id' => 2, 'is_admin' => 1, 'is_owner' => 0, 'email' => 'admin@nokemo.com'];
$db->exec("UPDATE user SET is_admin = 0 WHERE user_id = 2");
wn_refresh_session_privileges();
check('demoted admin loses is_admin on the next request', (int)$_SESSION['is_admin'], 0);
$_SESSION = ['user_id' => 3, 'is_admin' => 1, 'is_owner' => 1];
wn_refresh_session_privileges();
check('agent session never keeps is_owner', (int)$_SESSION['is_owner'], 0);
$k_del = create_api_key(2, 15);
$_COOKIE['wn_auto_login'] = $k_del;
$_SESSION = ['user_id' => 2, 'is_admin' => 1];
$db->exec("DELETE FROM user WHERE user_id = 2");
@wn_refresh_session_privileges();   // @: setcookie after CLI output
check('deleted account: session emptied', $_SESSION, []);
check('deleted account: its auto-login token deleted', (int)$db->query("SELECT COUNT(*) FROM api_key WHERE api_key = " . $db->quote(wn_token_hash($k_del)))->fetchColumn(), 0);

echo $fail ? "$fail FAILED\n" : "all passed\n";
exit($fail ? 1 : 0);
