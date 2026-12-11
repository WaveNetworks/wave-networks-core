<?php
/**
 * sessionFunctions.php
 * Session and role-checking helpers.
 */

/**
 * Check if the current user has a given role.
 * Roles are hierarchical: owner > admin > manager > employee.
 *
 * @param string $role  'owner', 'admin', 'manager', 'employee'
 * @return bool
 */
function has_role($role) {
    switch ($role) {
        case 'owner':
            return !empty($_SESSION['is_owner']);
        case 'admin':
            return !empty($_SESSION['is_owner']) || !empty($_SESSION['is_admin']);
        case 'manager':
            return !empty($_SESSION['is_owner']) || !empty($_SESSION['is_admin']) || !empty($_SESSION['is_manager']);
        case 'employee':
            return !empty($_SESSION['is_owner']) || !empty($_SESSION['is_admin']) || !empty($_SESSION['is_manager']) || !empty($_SESSION['is_employee']);
        default:
            return false;
    }
}

/**
 * The role flags a session should hold for this user row (task #2980 item 4), or null when
 * the account is gone and the session must end. Pure, so the probe tests it without a DB.
 */
function wn_session_privileges_from_row($row) {
    if (!is_array($row) || empty($row['user_id'])) { return null; }
    return [
        'email'       => $row['email'] ?? '',
        'shard_id'    => $row['shard_id'] ?? null,
        'is_admin'    => $row['is_admin'] ?? 0,
        'is_owner'    => empty($row['is_agent']) ? ($row['is_owner'] ?? 0) : 0,  // an agent account is never owner (#2779)
        'is_manager'  => $row['is_manager'] ?? 0,
        'is_employee' => $row['is_employee'] ?? 0,
    ];
}

/**
 * Re-read the signed-in user's role flags from the DB on every request (task #2980 item 4).
 * load_user_session() copies them into $_SESSION once at sign-in, so a demoted admin kept
 * admin and a deleted account stayed signed in until the session expired. A missing row
 * empties the session and drops the auto-login cookie; the caller's guard then sends the
 * request to login. A DB error leaves the session as it is (no lock-out on a blip).
 */
function wn_refresh_session_privileges() {
    $uid = (int) ($_SESSION['user_id'] ?? 0);
    global $db;
    if ($uid <= 0 || !($db instanceof PDO)) { return; }
    try {
        $st = $db->prepare("SELECT user_id, email, shard_id, is_admin, is_owner, is_agent, is_manager, is_employee FROM user WHERE user_id = ?");
        $st->execute([$uid]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {
        error_log('wn_refresh_session_privileges: ' . $e->getMessage());
        return;
    }
    $p = wn_session_privileges_from_row($row);
    if ($p === null) {
        if (isset($_COOKIE['wn_auto_login'])) {
            delete_api_key($_COOKIE['wn_auto_login']);
            wn_set_auto_login_cookie('', time() - 3600);
        }
        $_SESSION = [];
        return;
    }
    foreach ($p as $k => $v) { $_SESSION[$k] = $v; }
}

/**
 * Check if user is logged in.
 *
 * @return bool
 */
function is_logged_in() {
    return !empty($_SESSION['user_id']);
}

/**
 * Get the full display name of the current user.
 *
 * @return string
 */
function get_display_name() {
    $first = $_SESSION['first_name'] ?? '';
    $last  = $_SESSION['last_name'] ?? '';
    $name  = trim("$first $last");
    return $name ?: ($_SESSION['email'] ?? 'User');
}

/**
 * Configure per-deployment session storage before session_start().
 *
 * Default session.save_path is /tmp, which on shared hosts produces
 * "Permission denied" / "Failed to read session data" warnings when
 * another tenant or PHP-FPM pool writes /tmp/sess_* files under a
 * different UID, or when /tmp cleanup races a live request. Route
 * session files to a dedicated directory inside $files_location
 * (outside webroot, owned by this site's UID) so each deployment
 * owns its own session storage.
 */
function init_session_storage() {
    global $files_location;

    // session.save_path cannot be changed once a session is active. This
    // happens when a CLI/cron process bootstraps twice (e.g. cron.php loads
    // common_readonly.php → session_start(), then a job includes common.php
    // which calls init_session_storage() again). Bail quietly instead of
    // emitting a "Session save path cannot be changed" warning.
    if (session_status() === PHP_SESSION_ACTIVE) { return; }

    wn_harden_session_cookie();

    if (empty($files_location)) { return; }

    $sessionDir = rtrim($files_location, '/') . '/sessions';

    if (!is_dir($sessionDir)) {
        if (!@mkdir($sessionDir, 0700, true) && !is_dir($sessionDir)) {
            return;
        }
    }

    if (!is_writable($sessionDir)) { return; }

    session_save_path($sessionDir);
}

/**
 * Destroy session and clear auto-login cookie.
 */
function logout() {
    // Delete API key if cookie exists
    if (isset($_COOKIE['wn_auto_login'])) {
        delete_api_key($_COOKIE['wn_auto_login']);
        wn_set_auto_login_cookie('', time() - 3600);
    }

    session_unset();
    session_destroy();
}

/**
 * Where to send a user after they authenticate.
 *
 * Core is deployed per-app: each child app's deploy.yml rsyncs this repo into its
 * own public_html/admin/ alongside public_html/<slug>/. So on those deployments the
 * thing a person logged in to use is the CHILD app, not admin's own scaffold app —
 * but login.php, loginActions.php and consentActions.php all sent them to ../app/,
 * which is admin's. A supporter who registered from a campaign site landed in a
 * bare admin shell and had no idea where they were or how to get back.
 *
 * Detected by looking for a sibling app/index.php, the same one-app-per-deployment
 * assumption admin/cron/cron.php makes when it globs ../../{*}/cron/cron.php.
 *
 * Returns a path relative to /admin/<dir>/, matching the existing '../app/' callers.
 * Falls back to admin's own app when there is no sibling, so a standalone core
 * deployment is unchanged.
 */
function get_post_login_home($fallback = '../app/') {
    // A site admin who opened /admin/ itself (.htaccess sends it to login.php?to=admin, and
    // the login form posts back to the same URL) asked for the admin area: give them it.
    // Everyone else still lands in the deployment's child app (7afd0e7). Owner 2026-09-30:
    // "when I try to go to /admin/ I'm redirected to the app".
    if (($_GET['to'] ?? '') === 'admin' && function_exists('has_role') && has_role('admin')) {
        return $fallback;
    }
    static $cached = null;
    if ($cached !== null) return $cached;

    // sessionFunctions.php sits at admin/include/common/, so three up is the web root.
    // Mounted sub-admins (beta/, helpdesk/, ... with a subadmin.json) also have an app/ but are
    // never anyone's home: an Apple sign-in landed on /beta/app/ "Admins only" (owner 2026-10-14).
    $webroot = dirname(__DIR__, 3);
    $is_home = function ($slug) use ($webroot) {
        return $slug !== '' && $slug !== 'admin' && $slug !== '.' && $slug !== '..'
            && is_file($webroot . '/' . $slug . '/app/index.php')
            && !is_file($webroot . '/' . $slug . '/subadmin.json');
    };
    // The child app this request came through (/<slug>/auth/login.php) wins.
    $first = explode('/', trim((string)($_SERVER['SCRIPT_NAME'] ?? ''), '/'))[0] ?? '';
    if ($is_home($first)) return $cached = '../../' . $first . '/app/';
    foreach (glob($webroot . '/*/app/index.php') ?: [] as $file) {
        $slug = basename(dirname($file, 2));
        if ($is_home($slug)) return $cached = '../../' . $slug . '/app/';
    }
    return $cached = $fallback;
}

/**
 * Session cookie flags (task #2979 pattern 1a). Called by init_session_storage(), which
 * every bootstrap runs right before session_start().
 *  - HttpOnly: page script (a toast XSS, say) cannot read the session id.
 *  - SameSite=Lax: a cross-site POST (an attacker page auto-submitting action=editUser)
 *    arrives WITHOUT the session, so it runs logged out. Top-level GET links still carry it.
 *    SAML ACS is a cross-site POST by design: it only WRITES the session (auth/saml_callback.php),
 *    and the Set-Cookie on that response is accepted, so sign-in still lands.
 *  - Secure whenever this request is https (http-only hosts keep working).
 *  - use_strict_mode: an id the server never issued is refused (session fixation).
 */
function wn_harden_session_cookie() {
    if (session_status() === PHP_SESSION_ACTIVE || headers_sent()) { return; }
    $p = session_get_cookie_params();
    $https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off');
    @ini_set('session.use_strict_mode', '1');
    @ini_set('session.use_only_cookies', '1');
    session_set_cookie_params([
        'lifetime' => $p['lifetime'],
        'path'     => $p['path'] ?: '/',
        'domain'   => $p['domain'],
        'secure'   => $https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

/**
 * New session id on sign-in and on any privilege change, so an id planted or read
 * before the change is worthless after it (task #2979 pattern 1a).
 */
function wn_session_regenerate() {
    if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
        @session_regenerate_id(true);
    }
}

/**
 * scheme://host for links that leave this request — emailed reset / confirm / sign-in links
 * and the approve-sign-in QR (task #2979 pattern 4). Never the raw Host header: a forged
 * `Host: evil.tld` on forgotPassword would otherwise mail the victim a live token pointing
 * at the attacker.
 *   1. $canonical_base_url in config.php (or env CANONICAL_BASE_URL, or config/canonical_origin.txt
 *      which the app's deploy writes from the repo variable CANONICAL_BASE_URL), e.g. 'https://foo.com'
 *      — only its scheme + host[:port] are used; the app path still comes from the script.
 *   2. else the request host, only if it is in $allowed_hosts (config) when that is set.
 *   3. else the request host if it is a plain hostname[:port]; logged once per request so
 *      an app without (1) shows up in its error log.
 * Returns '' when nothing safe is available (callers then send no link host at all).
 */
function wn_public_origin() {
    global $canonical_base_url, $allowed_hosts;
    $canon = !empty($canonical_base_url) ? (string)$canonical_base_url : (string)(getenv('CANONICAL_BASE_URL') ?: '');
    if ($canon === '') {
        // Written by the app's deploy from the repo variable CANONICAL_BASE_URL, so no
        // per-server config.php edit is needed. Not a secret; first line only.
        static $deployed = null;
        if ($deployed === null) {
            $f = __DIR__ . '/../../config/canonical_origin.txt';
            $deployed = is_readable($f) ? trim((string)strtok((string)file_get_contents($f), "\n")) : '';
        }
        $canon = $deployed;
    }
    if ($canon !== '') {
        $u = parse_url($canon);
        if (!empty($u['host'])) {
            $scheme = (isset($u['scheme']) && strtolower($u['scheme']) === 'http') ? 'http' : 'https';
            return $scheme . '://' . strtolower($u['host']) . (!empty($u['port']) ? ':' . (int)$u['port'] : '');
        }
    }
    $host = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
    if (!preg_match('/^[a-z0-9]([a-z0-9.\-]*[a-z0-9])?(:\d{1,5})?$/', $host)) { return ''; }
    if (!empty($allowed_hosts) && is_array($allowed_hosts)) {
        $bare = preg_replace('/:\d+$/', '', $host);
        $ok = false;
        foreach ($allowed_hosts as $h) {
            if (strtolower((string)$h) === $host || strtolower((string)$h) === $bare) { $ok = true; break; }
        }
        if (!$ok) { return ''; }
    } else {
        static $warned = false;
        if (!$warned) { $warned = true; error_log('wn_public_origin: $canonical_base_url not set; emailed links use the request host'); }
    }
    $https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off');
    return ($https ? 'https' : 'http') . '://' . $host;
}
