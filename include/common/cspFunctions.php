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

/** The script policy for the sign-in pages (no 'unsafe-inline', no 'unsafe-eval', no inline handlers). */
function wn_csp_auth_policy() {
    return "script-src 'self' 'nonce-" . wn_csp_nonce() . "' https://cdn.jsdelivr.net https://www.google.com/recaptcha/ https://www.gstatic.com/recaptcha/; "
         . "script-src-attr 'none'; base-uri 'self'; object-src 'none'";
    // No form-action: Chrome applies it to the redirect after a POST, and sign-in POSTs redirect to OAuth/SAML providers.
}

/** <meta http-equiv="Content-Security-Policy"> for the sign-in template. */
function wn_csp_auth_meta() {
    return '<meta http-equiv="Content-Security-Policy" content="' . htmlspecialchars(wn_csp_auth_policy(), ENT_QUOTES) . '">';
}
