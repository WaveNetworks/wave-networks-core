<?php
/**
 * loginHistoryFunctions.php
 * Login history tracking and retrieval.
 * Auto-included via glob in common.php / common_auth.php.
 */

/**
 * Record a login event.
 *
 * @param int    $user_id
 * @param string $method   'password', 'oauth', 'remember_me', 'saml', '2fa'
 * @param string $status   'success' or 'failed'
 */
function record_login($user_id, $method = 'password', $status = 'success') {
    $s_uid    = (int) $user_id;
    $s_method = sanitize($method, SQL);
    $s_status = sanitize($status, SQL);
    $ip       = sanitize($_SERVER['REMOTE_ADDR'] ?? '', SQL);
    $ua       = sanitize(substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 512), SQL);
    $browser  = sanitize(parse_browser_name($_SERVER['HTTP_USER_AGENT'] ?? ''), SQL);

    db_query("INSERT INTO login_history (user_id, ip_address, user_agent, browser, login_method, status)
              VALUES ('$s_uid', '$ip', '$ua', '$browser', '$s_method', '$s_status')");
}

/**
 * Get paginated login history for a user.
 *
 * @param int $user_id
 * @param int $limit
 * @param int $offset
 * @return array
 */
function get_login_history($user_id, $limit = 20, $offset = 0) {
    $uid    = (int) $user_id;
    $limit  = (int) $limit;
    $offset = (int) $offset;

    $r = db_query("SELECT * FROM login_history WHERE user_id = '$uid' ORDER BY created DESC LIMIT $offset, $limit");
    $rows = [];
    while ($row = db_fetch($r)) { $rows[] = $row; }
    return $rows;
}

/**
 * Count total login history entries for a user.
 */
function count_login_history($user_id) {
    $uid = (int) $user_id;
    $r = db_query("SELECT COUNT(*) as cnt FROM login_history WHERE user_id = '$uid'");
    $row = db_fetch($r);
    return $row ? (int)$row['cnt'] : 0;
}

/**
 * Check if user needs to re-consent to updated policies.
 * Returns array of consent_types that need re-consent, or empty array if all good.
 *
 * @param int $user_id
 * @return array  e.g. ['terms_of_service' => ['version_id' => 3, 'version_label' => '2.0', ...], ...]
 */
function check_reconsent_needed($user_id) {
    $uid = (int) $user_id;

    // Test accounts (is_test_account=1) are exempt from re-consent so automated
    // test runs do not break when consent_version is bumped. Real PII never goes
    // against test accounts; the exemption is safe.
    $r_test = db_query_prepared("SELECT is_test_account FROM user WHERE user_id = ?", [$uid]);
    $test_row = db_fetch($r_test);
    if ($test_row && (int)$test_row['is_test_account'] === 1) {
        return [];
    }

    // The legal documents decide (legalFunctions.php): owed when never accepted, or when a
    // version published with "requires re-acceptance" has taken effect since the newest
    // one this user accepted. A minor edit published without it asks nobody again.
    return function_exists('wn_legal_pending') ? wn_legal_pending($uid) : [];
}

// ─── SIGN-IN THROTTLE (task #2980 item 1) ────────────────────────────────────
// Every password / TOTP failure is a login_history row (an unknown email is user_id 0),
// so the lockout needs no table of its own. Per account it stops guessing one person's
// password or code; per IP it stops spraying many accounts from one address.
if (!defined('WN_LOGIN_FAIL_WINDOW_MIN')) { define('WN_LOGIN_FAIL_WINDOW_MIN', 15); }
if (!defined('WN_LOGIN_FAIL_MAX_USER'))   { define('WN_LOGIN_FAIL_MAX_USER', 10); }
if (!defined('WN_LOGIN_FAIL_MAX_IP'))     { define('WN_LOGIN_FAIL_MAX_IP', 30); }
/** TOTP codes one pending sign-in may try before it has to start again with the password. */
if (!defined('WN_2FA_MAX_TRIES'))         { define('WN_2FA_MAX_TRIES', 5); }

/** Pure: the refusal for these failure counts, or '' when the sign-in may go ahead. */
function wn_login_throttle_decision($user_fails, $ip_fails) {
    if ((int)$user_fails >= WN_LOGIN_FAIL_MAX_USER || (int)$ip_fails >= WN_LOGIN_FAIL_MAX_IP) {
        return 'Too many failed sign-in attempts. Wait ' . WN_LOGIN_FAIL_WINDOW_MIN . ' minutes and try again.';
    }
    return '';
}

/** Why this sign-in is refused right now ('' = go ahead). $user_id 0 = unknown email: IP only. */
function wn_login_throttle_refusal($user_id) {
    $win  = (int) WN_LOGIN_FAIL_WINDOW_MIN;
    $uid  = (int) $user_id;
    $ip   = sanitize($_SERVER['REMOTE_ADDR'] ?? '', SQL);
    $user_fails = 0;
    if ($uid > 0) {
        $r = db_fetch(db_query("SELECT COUNT(*) AS n FROM login_history WHERE user_id = '$uid' AND status = 'failed'
                                AND created > (NOW() - INTERVAL $win MINUTE)"));
        $user_fails = (int)($r['n'] ?? 0);
    }
    $ip_fails = 0;
    if ($ip !== '') {
        $r = db_fetch(db_query("SELECT COUNT(*) AS n FROM login_history WHERE ip_address = '$ip' AND status = 'failed'
                                AND created > (NOW() - INTERVAL $win MINUTE)"));
        $ip_fails = (int)($r['n'] ?? 0);
    }
    return wn_login_throttle_decision($user_fails, $ip_fails);
}
