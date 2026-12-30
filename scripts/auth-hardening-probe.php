<?php
/**
 * auth-hardening-probe.php — task #2980 items 2, 3 and 5 stay fixed. DB-free, static + pure.
 *
 *   2. editUser / deleteUser / adminResetPassword refuse an owner or agent target unless the
 *      session is the owner's (wn_protected_account + wn_is_owner_session).
 *   3. Every password write that is not a login rehash revokes the user's other tokens
 *      (wn_revoke_user_tokens); validate_api_key has an idle expiry; wn_auto_login is set only
 *      through wn_set_auto_login_cookie (Secure on https, SameSite=Lax).
 *   5. apiAdminGrantSelfScopes needs a key that already holds provisioning:admin.
 *   1. Sign-in lockout per account and per IP (wn_login_throttle_refusal) on login, deviceLogin and
 *      verify2FA; at most WN_2FA_MAX_TRIES codes per pending sign-in; a TOTP code is spent once
 *      used (totp_verify_login + user.totp_last_step).
 *   6. SAML: allowed email domains per provider; an existing account signs in only when linked to
 *      the provider + NameID (else the emailed-code link); responses must answer our request ID;
 *      assertion IDs are spent once.
 *   #2979 1c: wn_csrf_guard() in both bootstraps refuses a cross-site POST; enable2FA is POST-only
 *      and never replaces a live secret.
 *
 * Run: php scripts/auth-hardening-probe.php   (exit 1 on any failure)
 */
$root = dirname(__DIR__);
$fail = 0;
$ok = function ($cond, $msg) use (&$fail) { if (!$cond) { $fail++; echo "FAIL: $msg\n"; } };
$src = function ($rel) use ($root) { return (string) @file_get_contents($root . '/' . $rel); };

/** The body of `if (($action ?? null) == 'NAME') { … }` up to the next top-level action block. */
$block = function ($code, $name) {
    $i = strpos($code, "== '$name')");
    if ($i === false) { return ''; }
    $j = strpos($code, "\nif ((\$action", $i + 1);
    return substr($code, $i, $j === false ? null : $j - $i);
};

// ── 1. brute force ───────────────────────────────────────────────────────────
if (!function_exists('sanitize')) { function sanitize($v) { return $v; } }
require $root . '/include/common/loginHistoryFunctions.php';
$ok(wn_login_throttle_decision(0, 0) === '', 'throttle refuses a clean account');
$ok(wn_login_throttle_decision(WN_LOGIN_FAIL_MAX_USER, 0) !== '', 'throttle allows an account at its failure cap');
$ok(wn_login_throttle_decision(0, WN_LOGIN_FAIL_MAX_IP) !== '', 'throttle allows an IP at its failure cap');
$ok(WN_2FA_MAX_TRIES <= 5, 'more than 5 TOTP tries per pending sign-in');
require $root . '/include/common/totpFunctions.php';
$ok(totp_step_is_fresh(100, null) && totp_step_is_fresh(101, '100'), 'a fresh TOTP step is refused');
$ok(!totp_step_is_fresh(100, '100') && !totp_step_is_fresh(99, 100) && !totp_step_is_fresh(0, null), 'a used TOTP step is accepted again');
$login = $src('include/actions/loginActions/loginActions.php');
$l = $block($login, 'login');
$ok(strpos($l, 'wn_login_throttle_refusal(') !== false, 'login has no account/IP lockout');
$v = $block($login, 'verify2FA');
$ok(strpos($v, 'wn_login_throttle_refusal(') !== false && strpos($v, 'WN_2FA_MAX_TRIES') !== false
    && strpos($v, 'totp_verify_login(') !== false && strpos($v, 'totp_verify(') === false, 'verify2FA: no lockout, no try cap, or a replayable code');
$dl = $src('include/actions/apiActions/mobileAuthActions.php');
$ok(strpos($dl, 'wn_login_throttle_refusal(') !== false && strpos($dl, 'totp_verify_login(') !== false
    && strpos($dl, 'totp_verify(') === false, 'deviceLogin: no lockout or a replayable code');
$ok(strpos($src('db_migrations/main/7.3.sql'), 'totp_last_step') !== false, 'main/7.3 does not add user.totp_last_step');

// ── 2. owner / agent accounts ────────────────────────────────────────────────
require $root . '/include/common/ownerFunctions.php';
$ok(wn_protected_account(['is_owner' => 1]) && wn_protected_account(['is_agent' => 1]), 'wn_protected_account misses owner/agent');
$ok(!wn_protected_account(['is_owner' => 0, 'is_agent' => 0]) && !wn_protected_account(null), 'wn_protected_account flags an ordinary user');
$ok(!wn_session_gate_decision(['user_id' => 5, 'service_key' => false, 'row' => ['is_owner' => 0]], 'owner'), 'an admin passes the owner gate');
$users = $src('include/actions/memberActions/userActions.php');
foreach (['editUser', 'deleteUser'] as $a) {
    $b = $block($users, $a);
    $ok($b !== '' && strpos($b, 'wn_protected_account($user)') !== false && strpos($b, 'wn_is_owner_session()') !== false,
        "$a does not refuse owner/agent targets for a non-owner session");
}
$b = $block($src('include/actions/memberActions/userComplianceActions.php'), 'adminResetPassword');
$ok($b !== '' && strpos($b, 'wn_protected_account($user)') !== false && strpos($b, 'wn_is_owner_session()') !== false,
    'adminResetPassword does not refuse owner/agent targets for a non-owner session');

// ── 3. tokens die with the password; expiry; Secure cookie ───────────────────
$writers = [
    'include/actions/memberActions/userActions.php'           => 'editUser',
    'include/actions/memberActions/accountSecurityActions.php' => 'changeOwnPassword',
    'include/actions/memberActions/userComplianceActions.php'  => 'adminResetPassword',
    'include/actions/loginActions/loginActions.php'            => 'resetPassword',
    'include/actions/apiActions/useCaseActions.php'            => 'apiAdminSetTestUserPassword',
];
foreach ($writers as $file => $a) {
    $b = $block($src($file), $a);
    $ok($b !== '' && strpos($b, 'wn_revoke_user_tokens(') !== false, "$a changes a password without wn_revoke_user_tokens()");
}
$reset = $block($src('include/actions/loginActions/loginActions.php'), 'resetPassword');
$ok(preg_match("/UPDATE forgot SET used = 1 WHERE user_id/", $reset) === 1, 'resetPassword leaves the other reset links of the account usable');
$ak = $src('include/common/apiKeyFunctions.php');
$ok(strpos($ak, 'WN_API_KEY_IDLE_DAYS') !== false && strpos($ak, "ak.key_born >= '\$cutoff'") !== false, 'validate_api_key() has no idle expiry on key_born');
$ok(preg_match("/'secure'\s*=>\s*wn_request_is_https\(\)/", $ak) === 1, 'wn_set_auto_login_cookie() is not Secure on https');
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $p = $f->getPathname();
    if (substr($p, -4) !== '.php' || strpos($p, '/vendor/') !== false || strpos($p, '/scripts/') !== false) { continue; }
    if (preg_match("/setcookie\(\s*'wn_auto_login'/", (string) file_get_contents($p)) && substr($p, -strlen('apiKeyFunctions.php')) !== 'apiKeyFunctions.php') {
        $ok(false, substr($p, strlen($root) + 1) . ": sets wn_auto_login directly — use wn_set_auto_login_cookie()");
    }
}

// ── 5. no self-granted scopes for a plain service key ────────────────────────
$b = $block($src('include/actions/apiActions/useCaseActions.php'), 'apiAdminGrantSelfScopes');
$ok($b !== '' && strpos($b, "in_array('provisioning:admin'") !== false, 'apiAdminGrantSelfScopes lets any service key raise its own scopes');

// ── #2979 pattern 1c: a cross-site POST never reaches an action ──────────────
require_once $root . '/include/common/csrfFunctions.php';
$own = ['https://app.example'];
$cases = [
    ['POST', ['sec_fetch_site' => 'cross-site', 'origin' => 'https://evil.tld'], false, 'cross-site POST'],
    ['POST', ['sec_fetch_site' => 'same-site', 'origin' => 'https://x.app.example'], false, 'sibling-subdomain POST'],
    ['POST', ['origin' => 'null'], false, 'opaque-origin POST'],
    ['POST', ['referer' => 'https://evil.tld/x'], false, 'foreign-referer POST'],
    ['POST', ['sec_fetch_site' => 'cross-site'], false, 'cross-site POST with no Origin'],
    ['POST', ['sec_fetch_site' => 'same-origin', 'origin' => 'https://app.example'], true, 'same-origin POST'],
    ['POST', ['origin' => 'https://app.example'], true, 'own-origin POST (no Sec-Fetch)'],
    ['POST', ['referer' => 'https://app.example/admin/app/'], true, 'own-referer POST'],
    ['POST', [], true, 'server-to-server POST (webhook)'],
    ['GET',  ['sec_fetch_site' => 'cross-site', 'origin' => 'https://evil.tld'], true, 'cross-site GET'],
];
foreach ($cases as [$m, $h, $accept, $label]) {
    $ok((wn_csrf_decision($m, $h, $own) === '') === $accept, "wn_csrf_decision: $label should be " . ($accept ? 'accepted' : 'refused'));
}
$ok(wn_csrf_decision('POST', ['origin' => 'https://localhost'], $own, ['https://localhost']) === '', 'wn_csrf_decision refuses a CORS-listed app origin');
$ok(wn_csrf_decision('POST', ['origin' => 'null'], $own, ['null']) !== '', 'wn_csrf_decision lets the CORS "null" entry through for a cookie session');
$ok(strpos($src('include/common.php'), 'wn_csrf_guard(false, true)') !== false, 'common.php does not call wn_csrf_guard() with GET actions held to it (1b)');
$ok(strpos($src('include/common_api.php'), 'wn_csrf_guard(true, true)') !== false, 'common_api.php does not call wn_csrf_guard() with GET actions held to it (1b)');
// 1b: a GET that names an action on a signed-in session is a state change ($action reads $_REQUEST).
$gcases = [
    ['GET',  'editUser', true,  ['sec_fetch_site' => 'cross-site'], false, 'cross-site <img> GET ?action=editUser'],
    ['GET',  'editUser', true,  ['referer' => 'https://evil.tld/x'], false, 'foreign-referer GET ?action='],
    ['GET',  'editUser', true,  ['sec_fetch_site' => 'same-origin'], true, 'same-origin GET ?action='],
    ['GET',  'editUser', true,  ['sec_fetch_site' => 'none'], true, 'typed/bookmarked GET ?action='],
    ['GET',  'editUser', false, ['sec_fetch_site' => 'cross-site'], true, 'cross-site GET with no session'],
    ['GET',  '',         true,  ['sec_fetch_site' => 'cross-site'], true, 'cross-site GET of a page (no action)'],
    ['GET',  'serveProfileImage', true, ['sec_fetch_site' => 'cross-site'], true, 'cross-site profile image'],
    ['POST', 'editUser', true,  ['sec_fetch_site' => 'cross-site'], true, 'POST (left to wn_csrf_decision)'],
    ['GET',  'editUser', true,  [], false, 'headerless signed-in GET ?action= (old browser, no-referrer page)'],
    ['GET',  'editUser', true,  ['referer' => 'https://app.example/x'], true, 'own-referer GET ?action= (old browser, our link)'],
    ['GET',  'editUser', false, [], true, 'headerless GET with no session (server-to-server)'],
];
foreach ($gcases as [$m, $a, $sess, $h, $accept, $label]) {
    $ok((wn_csrf_get_action_decision($m, $a, $sess, $h, $own) === '') === $accept, "wn_csrf_get_action_decision: $label should be " . ($accept ? 'accepted' : 'refused'));
}
$ca = $src('include/common_auth.php');
$ok(strpos($ca, 'wn_csrf_guard(false)') !== false, 'common_auth.php does not call wn_csrf_guard() (login/logout/reset CSRF)');
$ok(strpos($ca, "'saml_callback.php', 'oauth_callback.php'") !== false, 'common_auth.php guard does not exempt the SAML ACS / Apple form_post callbacks');
$e2 = $block($src('include/actions/memberActions/twoFactorActions.php'), 'enable2FA');
$ok($e2 !== '' && strpos($e2, "REQUEST_METHOD") !== false && strpos($e2, 'totp_enabled') !== false, 'enable2FA accepts a GET or overwrites a live 2FA secret');

// These two files test $_POST['action'] directly, so cut from the name to the next `if (`.
$postBlock = function ($code, $name) {
    $i = strpos($code, "== '$name' &&");
    if ($i === false) { return ''; }
    $j = strpos($code, "\nif (", $i + 1);
    return substr($code, $i, $j === false ? null : $j - $i);
};
$la = $postBlock($src('include/actions/memberActions/loginApproveActions.php'), 'loginApproveDecide');
$ok($la !== '' && strpos($la, 'wn_request_is_device_token()') !== false, 'loginApproveDecide accepts a browser session (must be the device token)');
$tp = $postBlock($src('include/actions/memberActions/twofaPushApproveActions.php'), 'twofaPushDecide');
$ok($tp !== '' && strpos($tp, 'wn_request_is_device_token()') !== false, 'twofaPushDecide approves from a browser session when no device key is bound');
require_once $root . '/include/common/mobileAuthFunctions.php';
$_SESSION = ['auth_method' => 'device_token'];
$ok(wn_request_is_device_token(), 'wn_request_is_device_token wrong for a sessionless device-token request');
$_SESSION = [];
$ok(!wn_request_is_device_token(), 'wn_request_is_device_token true with no device token');
// An AI assistant's connector token is a device token too, but never the phone (2026-12-30).
$ok(wn_device_is_connector(['cookie_id' => 'mcp-oauth-abc']) && wn_device_is_connector(['cookie_id' => 'mcp-abc']), 'a connector token passes for the phone app');
$ok(!wn_device_is_connector(['cookie_id' => 'mobile-abc']) && !wn_device_is_connector(false), 'a phone is mistaken for a connector');
$ok(strpos($src('include/common/mobileAuthFunctions.php'), '&& !wn_request_is_connector_token()') !== false, 'wn_request_is_device_token does not refuse connector tokens');

// ── #2979 pattern 3: an email change is a signed, single-use, expiring link ──
if (!function_exists('wn_pepper_ring')) { function wn_pepper_ring() { return ['current' => 'p9', 'keys' => ['p9' => 'probe-pepper']]; } }
require_once $root . '/include/common/emailChangeFunctions.php';
$tok = wn_email_change_token(7, 'Old@x.test', 'new@x.test');
$d = wn_email_change_verify($tok);
$ok($d && $d['u'] === 7 && $d['o'] === 'old@x.test' && $d['n'] === 'new@x.test', 'email-change token does not round-trip');
[$b, $s] = explode('.', $tok);
$forged = rtrim(strtr(base64_encode(json_encode(['u' => 1, 'o' => 'old@x.test', 'n' => 'evil@x.test', 'x' => time() + 99])), '+/', '-_'), '=');
$ok(wn_email_change_verify($forged . '.' . $s) === null, 'email-change token accepts a forged payload');
$ok(wn_email_change_verify(wn_email_change_token(7, 'a@x.test', 'b@x.test', time() - 1)) === null, 'email-change token accepts an expired link');
$ok(!wn_email_change_check_password(['password' => 'h'], ''), 'email change allowed with no current password');
$la = $src('include/actions/loginActions/loginActions.php');
$ok(strpos($block($la, 'confirmAccount'), 'wn_email_change_apply(') !== false, 'confirmAccount does not route ec. links to wn_email_change_apply');

// ── 4. a demoted or deleted account loses its session privileges ─────────────
require_once $root . '/include/common/sessionFunctions.php';
$ok(wn_session_privileges_from_row(null) === null && wn_session_privileges_from_row([]) === null, 'a deleted account keeps its session');
$pv = wn_session_privileges_from_row(['user_id' => 7, 'is_admin' => 0, 'is_owner' => 1, 'is_agent' => 1, 'is_manager' => 0, 'is_employee' => 1]);
$ok(is_array($pv) && empty($pv['is_admin']) && empty($pv['is_owner']) && !empty($pv['is_employee']), 'session flags do not follow the DB row (or an agent keeps owner)');
foreach (['include/common.php', 'include/common_api.php', 'include/common_auth.php'] as $f) {
    $ok(strpos($src($f), 'wn_refresh_session_privileges()') !== false, "$f does not re-check role flags each request");
}

// ── 6. SAML: no takeover by an asserted email, no unsolicited or replayed response ──
if (!defined('WN_SAML_RQ_COOKIE')) {
    $saml = $src('include/common/samlFunctions.php');
    eval('?>' . preg_replace('/^use .*;$/m', '', $saml));
}
$pr = ['allowed_email_domains' => 'uw.edu, @Example.org'];
$ok(saml_email_domain_allowed($pr, 'a@uw.edu') && saml_email_domain_allowed($pr, 'a@med.uw.edu') && saml_email_domain_allowed($pr, 'a@EXAMPLE.org'),
    'SAML domain allow-list refuses an allowed domain or subdomain');
$ok(!saml_email_domain_allowed($pr, 'a@evil.com') && !saml_email_domain_allowed($pr, 'a@notuw.edu') && !saml_email_domain_allowed($pr, 'uw.edu'),
    'SAML domain allow-list lets a foreign domain through');
$ok(saml_email_domain_allowed(['allowed_email_domains' => ''], 'a@any.com'), 'SAML empty allow-list should mean any domain');
$cb = $src('auth/saml_callback.php');
$ok(strpos($cb, 'saml_remember_request(') !== false && strpos($cb, 'getLastRequestID()') !== false, 'SAML login does not remember its request ID');
$ok(preg_match('/processResponse\(\$request_id\)/', $cb) && strpos($cb, 'saml_take_request_id(') !== false, 'SAML ACS accepts unsolicited responses (processResponse without a request ID)');
$ok(strpos($cb, 'saml_claim_assertion(') !== false, 'SAML ACS does not refuse a replayed assertion');
$ok(strpos($cb, 'saml_email_domain_allowed(') !== false, 'SAML ACS has no email domain allow-list');
$ok(strpos($cb, 'oauth_provider = ? AND oauth_id = ?') !== false && strpos($cb, 'oauth_link_pending') !== false,
    'SAML ACS signs in an existing account by email alone (must be linked by provider + NameID, else emailed-code link)');
$ok(!preg_match('/get_user_by_email\([^)]*\);\s*\n\s*if \(\$user\)/', $cb), 'SAML ACS still logs in whatever account matches the asserted email');
$ok(strpos($src('db_migrations/main/7.4.sql'), 'saml_assertion_seen') !== false, 'main/7.4 does not add saml_assertion_seen');

// ── 7. Smaller items: SVG sandbox, baseline headers, feedback link scheme, confirm-link expiry ──
foreach (['media.php', 'branding.php'] as $f) {
    $ok(preg_match('/\$ext === \'svg\'.*Content-Security-Policy:[^"]*sandbox/s', $src($f)), "$f serves an uploaded SVG without a sandbox CSP");
}
$ht = $src('.htaccess');
$ok(strpos($ht, 'Strict-Transport-Security') !== false && strpos($ht, "%{HTTPS} == 'on'") !== false, '.htaccess has no HSTS (https-only)');
$ok(preg_match("/Content-Security-Policy \"[^\"]*frame-ancestors 'self'[^\"]*object-src 'none'/", $ht), '.htaccess has no baseline CSP');
$fb = $src('views/feedback_admin.php');
$ok(strpos($fb, 'function safeUrl(') !== false && !preg_match('/href="\' \+ esc\(row\.page_url\)/', $fb),
    'feedback_admin links page_url without an http(s) scheme check');
$la = $src('include/actions/loginActions/loginActions.php');
$ok(preg_match('/confirm_hash = \'\$safe_hash\'.*INTERVAL \$confirm_days DAY/s', $la) || preg_match('/INTERVAL \$confirm_days DAY.*confirm_hash = \'\$safe_hash\'/s', $la),
    'confirm.php accepts a confirmation link of any age');

// ── 7. phone handoff: a custom scheme is safe only while these hold (docs/phone-signin-app-links.md) ──
$of = $src('include/common/oauthFunctions.php');
$fnBody = function ($code, $name) {  // `function NAME(` up to the next top-level function
    $i = strpos($code, "function $name(");
    if ($i === false) { return ''; }
    $j = strpos($code, "\nfunction ", $i + 1);
    return substr($code, $i, $j === false ? null : $j - $i);
};
$ex = $fnBody($of, 'oauth_device_exchange');
$ok(strpos($ex, "hash_equals(\$row['challenge'], hash('sha256', \$verifier))") !== false,
    'deviceOAuthExchange does not bind the code to the app\'s verifier (PKCE)');
$ok(strpos($ex, 'used_at IS NULL') !== false && strpos($ex, 'rowCount()') !== false, 'a phone sign-in code can be spent twice');
$ok(strpos($fnBody($of, 'oauth_device_handoff'), 'INTERVAL 5 MINUTE') !== false, 'a phone sign-in code lives longer than 5 minutes');
$ok(strpos($fnBody($of, 'oauth_device_handoff'), '<meta name="referrer" content="no-referrer">') !== false,
    'the phone hand-off page can send its code-bearing URL as a Referer (.htaccess overrides the header)');
$hcp = $fnBody($of, 'oauth_handle_callback_page');
$dso = $fnBody($of, 'oauth_device_scheme_ok');
$ok(strpos($hcp, "\$opts['device_scheme']") !== false && strpos($hcp, "\$_GET['scheme']") === false
    && strpos($hcp, 'oauth_device_scheme_ok(') !== false
    && strpos($dso, "'javascript'") !== false && strpos($dso, "'https'") !== false && strpos($dso, "'intent'") !== false,
    'the phone return scheme can come from the URL or be a web/script scheme');
// https return (App Links / Universal Links): opt-in per app page, and app-return.php leaks nothing
$ok(strpos($hcp, "(\$opts['device_return'] ?? 'scheme') === 'https'") !== false && strpos($hcp, "\$_GET['return']") === false,
    'the https phone return is not an opt-in of the app\'s page');
$arp = $fnBody($of, 'oauth_app_return_page');
$ok(strpos($arp, "preg_match('/^[0-9a-f]{48}$/', \$code)") !== false && strpos($arp, 'oauth_device_scheme_ok($scheme)') !== false
    && strpos($arp, "\$opts['device_scheme']") !== false && strpos($arp, "\$_GET['scheme']") === false
    && strpos($arp, "header('Cache-Control: no-store')") !== false && strpos($arp, '<meta name="referrer" content="no-referrer">') !== false,
    'auth/app-return.php can echo a non-code value, take its scheme from the URL, or be cached/leak a Referer');
$ok(strpos((string)@file_get_contents($root . '/auth/app-return.php'), 'oauth_app_return_page(') !== false,
    'auth/app-return.php missing or not oauth_app_return_page()');

// ── 7. per-page script CSP on the sign-in pages: nonce, no 'unsafe-inline'; every inline script and handler nonced/absent ──
$cspf = $src('include/common/cspFunctions.php');
$pol = $fnBody($cspf, 'wn_csp_auth_policy');
$ok(strpos($pol, "'nonce-") !== false && strpos($pol, "script-src-attr 'none'") !== false
    && strpos($pol, 'unsafe-inline') === false && strpos($pol, 'unsafe-eval') === false,
    'the sign-in script CSP is missing, or allows inline/eval scripts');
$tpl = $src('auth/template.php');
$ok(preg_match('/<meta charset="UTF-8">\s*<\?= wn_csp_auth_meta\(\) \?>/', $tpl), 'auth/template.php does not emit the script CSP first in <head>');
foreach (glob($root . '/auth/*.php') as $f) {
    $code = (string) file_get_contents($f);
    if (basename($f) !== 'template.php' && strpos($code, "template.php'") === false) { continue; }  // own HTML, not under the policy
    $ok(!preg_match('/<script(?![^>]*\bsrc=)(?![^>]*wn_csp_nonce_attr\(\))[^>]*>/i', $code), 'auth/' . basename($f) . ' has an inline <script> without the CSP nonce');
    $ok(!preg_match('/<[a-z][^>]*\son[a-z]+\s*=/i', $code), 'auth/' . basename($f) . ' has an inline on*= handler (blocked by script-src-attr)');
    // snippets the page includes render under the same policy (legal_agree.php on register was missed once)
    preg_match_all("#snippets/([a-z0-9_]+\.php)#i", $code, $inc);
    foreach (array_unique($inc[1]) as $sn) {
        $sc = $src('snippets/' . $sn);
        $ok(!preg_match('/<script(?![^>]*\bsrc=)(?![^>]*wn_csp_nonce_attr\(\))[^>]*>/i', $sc) && !preg_match('/<[a-z][^>]*\son[a-z]+\s*=/i', $sc),
            "snippets/$sn (included by auth/" . basename($f) . ') has an un-nonced inline script or on*= handler');
    }
}
$ok(!preg_match('/<script(?![^>]*\bsrc=)|\son[a-z]+\s*=\s*"/i', $src('snippets/feedback.php')), 'snippets/feedback.php (in the sign-in template) has inline script');

// ── 8. admin template: the same script policy on every core view except the ones still listed as pending ──
$atpl = $src('views/template.php');
$ok(preg_match('/<meta charset="UTF-8">\s*<\?= wn_csp_admin_meta\(\$current_page_file \?\? \'\'\) \?>/', $atpl), 'views/template.php does not emit the admin script CSP first in <head>');
$ok(strpos($fnBody($cspf, 'wn_csp_admin_meta'), 'wn_csp_auth_meta()') !== false, 'wn_csp_admin_meta does not use the nonce-only script policy');
$unNonced = '/<script(?![^>]*\bsrc=)(?![^>]*wn_csp_nonce_attr\(\))[^>]*>/i';
$handler  = '/\son[a-z]+\s*=\s*["\']/i';  // anywhere, so a handler after a PHP echo in the tag or built in a JS string counts
$pendingSrc = $fnBody($cspf, 'wn_csp_admin_pending_views');
preg_match_all("/'([a-z_]+)'/", $pendingSrc, $pm);
$pending = $pm[1];
$ok(count($pending) > 0 || strpos($pendingSrc, 'return []') !== false, 'could not read wn_csp_admin_pending_views()');
foreach (glob($root . '/views/*.php') as $f) {
    $b = basename($f, '.php');
    $code = (string) file_get_contents($f);
    $code = preg_replace('#^\s*//.*$#m', '', $code);  // comments that mention <script> are not tags
    $ok(!preg_match($unNonced, $code), "views/$b.php has an inline <script> without the CSP nonce");
    if (in_array($b, $pending, true)) { continue; }
    $ok(!preg_match($handler, $code), "views/$b.php has an on*= handler but is not in wn_csp_admin_pending_views() (blocked by script-src-attr)");
    preg_match_all("#snippets/([a-z0-9_]+\.php)#i", $code, $inc);
    foreach (array_unique($inc[1]) as $sn) {
        $sc = $src('snippets/' . $sn);
        $ok(!preg_match($unNonced, $sc) && !preg_match($handler, $sc), "snippets/$sn (included by views/$b.php) has an un-nonced inline script or on*= handler");
    }
}

// ── 8. edge caches: every app page and API answer is private unless it says otherwise (a phone's device-token call has no session) ──
$bs = $src('include/bootstrap.php');
$ok(($p0 = strpos($bs, "header('Cache-Control: private, no-store, max-age=0')")) !== false && $p0 < strpos($bs, 'vendor/autoload.php'),
    'bootstrap.php must mark every answer private before anything runs, or an edge cache can serve one person\'s API answer to another');

echo $fail ? "auth-hardening-probe: $fail failure(s)\n" : "auth-hardening-probe: OK\n";
exit($fail ? 1 : 0);
