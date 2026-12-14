<?php
/**
 * common_api.php
 * API bootstrap — JSON output, no template rendering.
 */

if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header('Content-Type: application/json');
}

// Shared bootstrap: autoload, config + credentials, PDO, helpers, migrations.
// Everything below is what makes THIS entry point different — the auth posture.
require_once __DIR__ . '/bootstrap.php';

// 6. Session — or, for a bundled mobile client, deliberately no session at all.
//
// CORS first: WKWebView enforces it, so a bundled client gets nothing without these
// headers, and a preflight must be answered before anything else runs.
if (function_exists('wn_send_cors_headers')) { wn_send_cors_headers(); }

// A device token authenticates the request by itself. Starting a PHP session for it
// would write a session file (they are file-backed, in $files_location/sessions) on
// every poll from every phone — pure garbage on a shared host. So for these requests
// $_SESSION is an ordinary in-memory array: load_user_session() fills it, every
// downstream action reads it exactly as always, and nothing is persisted.
$_DEVICE_TOKEN_AUTH = false;
if (function_exists('wn_device_token') && wn_device_token() !== '') {
    $_SESSION = [];
    $_DEVICE_TOKEN_AUTH = (bool)wn_authenticate_device_token();

    if (!$_DEVICE_TOKEN_AUTH) {
        if (!headers_sent()) { http_response_code(401); }
        echo json_encode(['error' => 'Login required.', 'success' => '', 'info' => '', 'warning' => '', 'results' => []]);
        exit;
    }
} else {
    init_session_storage();
    session_start();
    // Role flags come from the DB each request, not from sign-in time (task #2980 item 4).
    if (function_exists('wn_refresh_session_privileges')) { wn_refresh_session_privileges(); }
}

// 6b. Service API key authentication (Bearer token)
$_SERVICE_API_KEY = null;
$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
if (preg_match('/^Bearer\s+(wn_sk_.+)$/i', $authHeader, $m)) {
    $_SERVICE_API_KEY = validate_service_api_key($m[1]);
    if (!$_SERVICE_API_KEY) {
        if (!headers_sent()) { http_response_code(401); }
        echo json_encode(['error' => 'Invalid or revoked API key.', 'success' => '', 'info' => '', 'warning' => '', 'results' => []]);
        exit;
    }
}

// 6c. Device tracking — identify API callers via cookie or X-Wn-Device header.
// A server calling with a service key and no device id is not a device: until 2026-10-20 each
// such call minted a new device row (the control plane's monitor: ~18k a day on one app).
$__wn_service_only = $_SERVICE_API_KEY && empty($_SERVER['HTTP_X_WN_DEVICE']) && empty($_COOKIE['wn_device']);
if (function_exists('get_or_create_device') && !$__wn_service_only) {
    try { get_or_create_device(); } catch (Exception $e) { /* graceful */ }
}

// 6d. Refuse a cross-site POST that would ride the session cookie (csrfFunctions.php, task #2979).
// A device token or a service key is its own credential: no cookie, nothing to forge. A call
// with no signed-in session (a marketing site's public form) has nothing to ride either.
if (function_exists('wn_csrf_guard') && !$_DEVICE_TOKEN_AUTH && !$_SERVICE_API_KEY && !empty($_SESSION['user_id'])) {
    wn_csrf_guard(true, true);
}

// 7. definition.php
include(__DIR__ . '/definition.php');

// 7b. An API response reports only what THIS request's action said. A flash left in the session
// by an earlier request (a form POST whose page never rendered it) was otherwise returned by the
// next AJAX call, and apiPost() showed it as a success alert on a page where nothing happened
// (child-app feedback page, nokemo task #3067).
$_SESSION['error'] = $_SESSION['success'] = $_SESSION['info'] = $_SESSION['warning'] = null;

// 8. Action includes
foreach (glob(__DIR__ . '/actions/*/*.php') as $f) { include_once($f); }

// 9. Action logging — record what was just executed
if (function_exists('log_user_action')) {
    $__action = $_POST['action'] ?? 'view';
    try { log_user_action($__action); } catch (Exception $e) { /* silent */ }
    unset($__action);
}
