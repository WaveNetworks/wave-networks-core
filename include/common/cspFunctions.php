<?php
/**
 * cspFunctions.php
 * Per-page script Content-Security-Policy (nokemo task #2980 item 7).
 *
 * .htaccess sends a baseline CSP to every response (frame-ancestors, base-uri, object-src) that cannot
 * break inline scripts. A page that has moved every script to a nonce adds the script policy below as a
 * <meta> tag: a second policy is enforced alongside the header (both must pass), and a meta tag is not
 * replaced by .htaccess the way a PHP header is. It must be the first thing in <head>, before any <script>.
 *
 * With it, an injected <script> or on*="" handler does not run: only scripts carrying this request's
 * nonce, same-origin files, Bootstrap's CDN and reCAPTCHA load.
 */

/** This request's script nonce (one per request, 128 bits, base64). */
function wn_csp_nonce() {
    static $nonce = null;
    if ($nonce === null) { $nonce = base64_encode(random_bytes(16)); }
    return $nonce;
}

/** nonce="…" for an inline <script>. */
function wn_csp_nonce_attr() {
    return 'nonce="' . htmlspecialchars(wn_csp_nonce(), ENT_QUOTES) . '"';
}

/** The script policy for the sign-in pages and converted admin pages (no 'unsafe-inline', no 'unsafe-eval', no inline handlers). */
function wn_csp_auth_policy() {
    return "script-src 'self' 'nonce-" . wn_csp_nonce() . "' https://cdn.jsdelivr.net https://www.google.com/recaptcha/ https://www.gstatic.com/recaptcha/; "
         . "script-src-attr 'none'; base-uri 'self'; object-src 'none'";
    // No form-action: Chrome applies it to the redirect after a POST, and sign-in POSTs redirect to OAuth/SAML providers.
}

/** <meta http-equiv="Content-Security-Policy"> for the sign-in template. */
function wn_csp_auth_meta() {
    return '<meta http-equiv="Content-Security-Policy" content="' . htmlspecialchars(wn_csp_auth_policy(), ENT_QUOTES) . '">';
}

/**
 * Admin views (views/*.php basenames) that still have inline on*="" handlers and so render WITHOUT the
 * script policy. Every other core admin view gets it. Converting a view = move its handlers into its
 * nonced <script> (addEventListener / delegation), then take it off this list; auth-hardening-probe
 * fails if a view off the list has a handler or an un-nonced inline script.
 */
function wn_csp_admin_pending_views() {
    return ['feedback_admin', 'email', 'error_log', 'use_cases', 'notification_admin', 'stripe', 'costs',
            'mobile_parity', 'notification_preferences', 'api_keys', 'media', 'legal', 'notifications', 'acquisition',
            'settings', 'onboarding_tours'];
}

/**
 * <meta> script policy for the admin template, or '' for a view still pending or a view file that is not
 * core's own (only core views are checked by the probe).
 */
function wn_csp_admin_meta($view_file) {
    $view_file = (string) $view_file;
    if ($view_file === '' || realpath(dirname($view_file)) !== realpath(__DIR__ . '/../../views')) { return ''; }
    if (in_array(basename($view_file, '.php'), wn_csp_admin_pending_views(), true)) { return ''; }
    return wn_csp_auth_meta();
}
