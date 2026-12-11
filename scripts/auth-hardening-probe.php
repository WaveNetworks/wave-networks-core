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

echo $fail ? "auth-hardening-probe: $fail failure(s)\n" : "auth-hardening-probe: OK\n";
exit($fail ? 1 : 0);
