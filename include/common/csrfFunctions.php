<?php
/**
 * csrfFunctions.php — refuse a cross-site POST to a cookie session (task #2979 pattern 1c).
 *
 * Until 2026-12-11 nothing anywhere checked where a POST came from, so an admin who opened
 * an attacker's page could be made to run editUser / changeEmail / enable2FA on their own
 * session. common.php and common_api.php call wn_csrf_guard() once, before any action runs.
 *
 * Exempt by construction, not by list:
 *   - a device token or a service key (no cookie, nothing to ride): common_api.php does not
 *     call the guard for those, and common.php handles device tokens before a session exists;
 *   - SAML ACS and the other auth/ pages (common_auth.php does not call it; the IdP POST is
 *     cross-site by design);
 *   - webhooks / IPN and every other server-to-server caller: no Sec-Fetch-Site, no Origin,
 *     no Referer, so the browser-only rule below never fires.
 */

/**
 * Pure decision, kept free of $_SERVER so the probe can test it.
 *
 * @param string   $method   request method
 * @param array    $h        ['sec_fetch_site'=>, 'origin'=>, 'referer'=>]
 * @param string[] $own      origins this app answers on (scheme://host[:port])
 * @param string[] $trusted  extra origins allowed to POST with the cookie (CORS list)
 * @return string '' to accept, otherwise the reason it is refused
 */
function wn_csrf_decision($method, array $h, array $own, array $trusted = []) {
    if (!in_array(strtoupper((string)$method), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) { return ''; }

    $sfs = strtolower(trim((string)($h['sec_fetch_site'] ?? '')));
    if ($sfs === 'same-origin' || $sfs === 'none') { return ''; }

    $norm = function ($url) {
        $u = parse_url(trim((string)$url));
        if (empty($u['scheme']) || empty($u['host'])) { return ''; }
        return strtolower($u['scheme']) . '://' . strtolower($u['host']) . (!empty($u['port']) ? ':' . (int)$u['port'] : '');
    };
    $own = array_filter(array_map($norm, $own));
    $trusted = array_filter(array_map($norm, array_diff($trusted, ['null', 'file://'])));

    $origin = trim((string)($h['origin'] ?? ''));
    if ($origin !== '') {
        if ($origin === 'null') { return 'opaque origin'; }
        $o = $norm($origin);
        if ($o !== '' && (in_array($o, $own, true) || in_array($o, $trusted, true))) { return ''; }
        return 'origin ' . $origin;
    }

    $referer = trim((string)($h['referer'] ?? ''));
    if ($referer !== '') {
        $r = $norm($referer);
        if ($r !== '' && (in_array($r, $own, true) || in_array($r, $trusted, true))) { return ''; }
        return 'referer host ' . (parse_url($referer, PHP_URL_HOST) ?: '?');
    }

    // No Origin and no Referer: a browser that still says cross-site is refused; a client
    // that sends none of these headers is not a browser riding a cookie.
    if ($sfs === 'cross-site' || $sfs === 'same-site') { return 'sec-fetch-site ' . $sfs; }
    return '';
}

/**
 * Pattern 1b (task #2979): ~150 actions dispatch on $action, which definition.php reads from
 * $_REQUEST, so a GET runs them too and <img src="…?action=editUser&…"> would ride the cookie
 * past a POST-only check. A GET that names an action on a signed-in session is therefore held
 * to the same rule as a POST. Read-only GET actions that are embedded on purpose stay open.
 *
 * @return string '' to accept, otherwise the reason it is refused
 */
function wn_csrf_get_action_decision($method, $action, $has_session, array $h, array $own, array $trusted = []) {
    if (!in_array(strtoupper((string)$method), ['GET', 'HEAD'], true)) { return ''; }
    if (!$has_session || trim((string)$action) === '') { return ''; }
    if (in_array((string)$action, ['serveProfileImage', 'wallpaper'], true)) { return ''; }   // read-only images (pwt wallpaper: <img> from the bundled phone app)
    $why = wn_csrf_decision('POST', $h, $own, $trusted);
    if ($why !== '') { return $why; }
    // A top-level GET carries no Origin, so a browser too old for Sec-Fetch-Site (Safari < 16.4)
    // following a link from a no-referrer attacker page sends nothing at all, and the Lax cookie
    // still rides. Our own links and XHR always send Sec-Fetch-Site or a Referer, so a signed-in
    // GET ?action= with neither is refused (the per-session token's job, without editing every form).
    if (trim((string)($h['sec_fetch_site'] ?? '')) === '' && trim((string)($h['origin'] ?? '')) === ''
        && trim((string)($h['referer'] ?? '')) === '') {
        return 'no sec-fetch-site, origin or referer';
    }
    return '';
}

/** The origins this request may legitimately come from: the request host and the canonical one. */
function wn_csrf_own_origins() {
    $own = [];
    $host = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
    if ($host !== '') {
        $https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off');
        $own[] = 'https://' . $host;   // behind a TLS-terminating proxy HTTPS may read off
        if (!$https) { $own[] = 'http://' . $host; }
    }
    if (function_exists('wn_public_origin')) {
        $p = wn_public_origin();
        if ($p !== '') { $own[] = $p; }
    }
    return $own;
}

/**
 * Stop a cross-site state-changing request before any action file runs.
 * $json: answer in the API envelope (common_api.php) instead of plain text.
 */
function wn_csrf_guard($json = false, $get_actions = false) {
    if (PHP_SAPI === 'cli') { return; }
    $method  = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $h = [
        'sec_fetch_site' => $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '',
        'origin'         => $_SERVER['HTTP_ORIGIN'] ?? '',
        'referer'        => $_SERVER['HTTP_REFERER'] ?? '',
    ];
    $own     = wn_csrf_own_origins();
    $trusted = function_exists('wn_cors_origins') ? wn_cors_origins() : [];
    $why = wn_csrf_decision($method, $h, $own, $trusted);
    if ($why === '' && $get_actions) {
        $why = wn_csrf_get_action_decision($method, $_GET['action'] ?? '', !empty($_SESSION['user_id']), $h, $own, $trusted);
    }
    if ($why === '') { return; }

    error_log('wn_csrf_guard: refused cross-site ' . $method . ' action='
        . substr(preg_replace('/[^A-Za-z0-9_]/', '', (string)($_REQUEST['action'] ?? '')), 0, 64) . ' (' . $why . ')');
    if (!headers_sent()) { http_response_code(403); }
    $msg = 'This request came from another site and was refused. Reload the page and try again.';
    if ($json) {
        if (!headers_sent()) { header('Content-Type: application/json'); }
        echo json_encode(['error' => $msg, 'success' => '', 'info' => '', 'warning' => '', 'results' => []]);
    } else {
        if (!headers_sent()) { header('Content-Type: text/plain; charset=utf-8'); }
        echo $msg;
    }
    exit;
}
