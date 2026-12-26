<?php
/**
 * common.php
 * Full authenticated bootstrap.
 * Loads config → connects DB → runs migrations → guards session → includes all helpers + actions.
 */

// Shared bootstrap: autoload, config + credentials, PDO, helpers, migrations.
// Everything below is what makes THIS entry point different — the auth posture.
require_once __DIR__ . '/bootstrap.php';

// 6. Session guard (browser requests only — CLI/cron has no session and
// cannot emit headers after job output has already started)
if (php_sapi_name() !== 'cli') {

    // A bundled mobile client authenticates with a Bearer device token, not a cookie
    // (child-app spec 05). It reaches this file because the mobile fragment endpoint IS
    // the ?page= view path — same guard, same view files, same permissions. Only the
    // credential differs, and by the time anything downstream runs, the session it
    // produces is identical to a browser's.
    //
    // No session is started for these requests: sessions are file-backed, and a phone
    // polling chat would leave a file behind on every request.
    if (function_exists('wn_send_cors_headers')) { wn_send_cors_headers(); }

    if (function_exists('wn_device_token') && wn_device_token() !== '') {
        $_SESSION = [];
        if (!wn_authenticate_device_token()) {
            // Never redirect a bundled client to a login PAGE — there is no server to
            // navigate to inside the app. 401 lets the shell route to its login screen.
            if (!headers_sent()) {
                http_response_code(401);
                header('Content-Type: application/json');
            }
            echo json_encode(['error' => 'Login required.', 'success' => '', 'info' => '', 'warning' => '', 'results' => []]);
            exit;
        }
    } else {
        // Ordinary browser request — cookie session, exactly as before.
        init_session_storage();
        session_start();

        // Behind proxy sign-in, a session belongs to the identity that made it. When the
        // proxy now says someone else, drop it and sign in again as them (proxyFunctions.php).
        if (function_exists('wn_proxy_auth_session_mismatch') && wn_proxy_auth_session_mismatch()) {
            logout();
            header('Location: ../auth/login.php');
            exit;
        }

        // Role flags come from the DB each request, not from sign-in time (task #2980 item 4).
        if (function_exists('wn_refresh_session_privileges')) { wn_refresh_session_privileges(); }

        if (empty($_SESSION['user_id'])) {
            // Try auto-login via cookie. Note this validates the SAME credential a
            // device token is (an api_key row) — the only difference is transport.
            $auto_logged = false;
            if (isset($_COOKIE['wn_auto_login'])) {
                $user = validate_api_key($_COOKIE['wn_auto_login']);
                // The cookie is only ever minted for an account without 2FA (loginActions.php). One minted
                // BEFORE the account turned 2FA on must not skip the second factor: sign in again.
                if ($user && empty($user['totp_enabled'])) {
                    load_user_session($user);
                    $auto_logged = true;
                } else {
                    if ($user) { delete_api_key($_COOKIE['wn_auto_login']); }
                    wn_set_auto_login_cookie('', time() - 3600);
                }
            }

            if (!$auto_logged) {
                // A mobile fragment request (mobile-web: cookie session, no Bearer token —
                // the device path is handled above) must get a clean 401, NOT a 302 to the
                // login PAGE. The shell fetches views as fragments; following a redirect would
                // splice the full login.php HTML into the content area. On 401 the shell
                // renders its own bundled login screen. Same contract as the device 401 above.
                if (!empty($_GET['mobile'])) {
                    if (!headers_sent()) {
                        http_response_code(401);
                        header('Content-Type: application/json');
                    }
                    echo json_encode(['error' => 'Login required.', 'success' => '', 'info' => '', 'warning' => '', 'results' => []]);
                    exit;
                }
                header('Location: ../auth/login.php');
                exit;
            }
        }
    }
}

// 6a. Form posts from the mobile shell: keep a post's redirect inside the fragment path
// and carry its flash across (mobileAuthFunctions.php).
if (php_sapi_name() !== 'cli' && function_exists('wn_mobile_form_support')) { wn_mobile_form_support(); }

// 6b. Device tracking — identify all visitors via persistent cookie. Not for a cron or CLI
// script: there is no visitor, and each run minted a blank device plus a 'view' log row
// (one app, 2026-11-07: one per minute once cron was installed).
if (php_sapi_name() !== 'cli' && function_exists('get_or_create_device')) {
    try { get_or_create_device(); } catch (Exception $e) { /* graceful */ }
}

// 6c. Refuse a cross-site POST that would ride the session cookie (csrfFunctions.php, task #2979).
// A device token carries its own credential, so the bundled client is never checked here.
if (php_sapi_name() !== 'cli' && function_exists('wn_csrf_guard')
    && !(function_exists('wn_device_token') && wn_device_token() !== '')) {
    wn_csrf_guard(false, true);   // true: a cross-site GET ?action= is refused too (1b)
}

// 7. definition.php
include(__DIR__ . '/definition.php');

// 8. Action includes
foreach (glob(__DIR__ . '/actions/*/*.php') as $f) { include_once($f); }

// 9. Action logging — record what was just executed (a request, never a CLI run)
if (php_sapi_name() !== 'cli' && function_exists('log_user_action')) {
    $__action = $_POST['action'] ?? 'view';
    try { log_user_action($__action); } catch (Exception $e) { /* silent */ }
    unset($__action);
}
