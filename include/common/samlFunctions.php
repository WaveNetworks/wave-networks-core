<?php
/**
 * samlFunctions.php
 * SAML 2.0 helpers for Shibboleth/InCommon institutional SSO.
 * Uses onelogin/php-saml library.
 */

use OneLogin\Saml2\Auth as SamlAuth;
use OneLogin\Saml2\Settings as SamlSettings;

/**
 * Get a single SAML provider by ID.
 */
function get_saml_provider($saml_provider_id) {
    $id = (int)$saml_provider_id;
    $r = db_query_prepared("SELECT * FROM saml_provider WHERE saml_provider_id = ?", [$id]);
    return db_fetch($r);
}

/**
 * Get a SAML provider by its URL slug.
 * Used by ACS endpoint to identify which IdP sent the response.
 */
function get_saml_provider_by_slug($slug) {
    $r = db_query_prepared("SELECT * FROM saml_provider WHERE slug = ?", [(string)$slug]);
    return db_fetch($r);
}

/**
 * Get all enabled SAML providers (for login page buttons).
 */
function get_enabled_saml_providers() {
    $r = db_query("SELECT * FROM saml_provider WHERE is_enabled = 1 ORDER BY display_name");
    return db_fetch_all($r);
}

/**
 * Build onelogin/php-saml settings array from a DB provider row.
 *
 * @param array $provider  Row from saml_provider table
 * @return array           Settings array for OneLogin\Saml2\Auth
 */
function build_saml_settings($provider) {
    $base_url = (isset($_SERVER['HTTPS']) ? 'https' : 'http')
              . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');

    // Build path to auth/ directory
    $script   = $_SERVER['SCRIPT_NAME'] ?? '';
    $auth_dir = $base_url . dirname($script);

    // If called from app/ or include/, normalize to auth/
    if (strpos($auth_dir, '/auth') === false) {
        $auth_dir = preg_replace('#/(app|api|include)/?.*$#', '/auth', $auth_dir);
    }
    // Ensure no trailing slash
    $auth_dir = rtrim($auth_dir, '/');

    $acs_url      = $auth_dir . '/saml_callback.php?acs=' . urlencode($provider['slug']);
    $slo_url      = $auth_dir . '/saml_callback.php?sls=' . urlencode($provider['slug']);
    $metadata_url = $auth_dir . '/saml_metadata.php?provider=' . urlencode($provider['slug']);

    $sp_entity_id = !empty($provider['sp_entity_id'])
                  ? $provider['sp_entity_id']
                  : $metadata_url;

    return [
        'strict' => true,
        'debug'  => false,
        'sp' => [
            'entityId' => $sp_entity_id,
            'assertionConsumerService' => [
                'url'     => $acs_url,
                'binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-POST',
            ],
            'singleLogoutService' => [
                'url'     => $slo_url,
                'binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect',
            ],
            'NameIDFormat' => 'urn:oasis:names:tc:SAML:2.0:nameid-format:emailAddress',
        ],
        'idp' => [
            'entityId' => $provider['idp_entity_id'],
            'singleSignOnService' => [
                'url'     => $provider['idp_sso_url'],
                'binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect',
            ],
            'singleLogoutService' => [
                'url'     => $provider['idp_slo_url'] ?: '',
                'binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect',
            ],
            'x509cert' => $provider['idp_x509_cert'],
        ],
        'security' => [
            'wantAssertionsSigned'  => (bool)$provider['want_assertions_signed'],
            'wantNameIdEncrypted'   => (bool)$provider['want_nameid_encrypted'],
            'requestedAuthnContext' => !empty($provider['authn_context'])
                                      ? explode(',', $provider['authn_context'])
                                      : false,
        ],
    ];
}

/**
 * Extract user attributes from a SAML response using the provider's attribute mapping.
 *
 * @param SamlAuth $auth      Authenticated onelogin Auth instance
 * @param array    $provider  Row from saml_provider table
 * @return array              ['email', 'first_name', 'last_name', 'name_id', 'session_index']
 */
function extract_saml_user_attributes($auth, $provider) {
    $attrs  = $auth->getAttributes();
    $nameId = $auth->getNameId();

    // Email: try mapped attribute first, fall back to NameID
    $email = '';
    if (!empty($provider['attr_email']) && !empty($attrs[$provider['attr_email']])) {
        $email = $attrs[$provider['attr_email']][0];
    }
    if (empty($email)) {
        $email = $nameId; // Many IdPs set NameID to email
    }

    // First name
    $firstName = '';
    if (!empty($provider['attr_first_name']) && !empty($attrs[$provider['attr_first_name']])) {
        $firstName = $attrs[$provider['attr_first_name']][0];
    }

    // Last name
    $lastName = '';
    if (!empty($provider['attr_last_name']) && !empty($attrs[$provider['attr_last_name']])) {
        $lastName = $attrs[$provider['attr_last_name']][0];
    }

    // If no first/last name, try display name
    if (empty($firstName) && !empty($provider['attr_display_name']) && !empty($attrs[$provider['attr_display_name']])) {
        $parts = explode(' ', $attrs[$provider['attr_display_name']][0], 2);
        $firstName = $parts[0] ?? '';
        $lastName  = $parts[1] ?? '';
    }

    return [
        'email'         => $email,
        'first_name'    => $firstName,
        'last_name'     => $lastName,
        'name_id'       => $nameId,
        'session_index' => $auth->getSessionIndex(),
    ];
}

// ─── Takeover / replay guards (nokemo task #2980 item 6) ────────────────────

/** Cookie that ties an IdP response to the sign-in THIS browser started (the session cookie is
 *  SameSite=Lax, so it does not come back on the IdP's cross-site POST to the ACS). */
define('WN_SAML_RQ_COOKIE', 'wn_saml_rq');

/** Remember the AuthnRequest ID we just sent for $slug (10 minutes). */
function saml_remember_request($slug, $request_id) {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
          || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    setcookie(WN_SAML_RQ_COOKIE, $slug . '|' . $request_id, [
        'expires'  => time() + 600,
        'path'     => '/',
        'secure'   => $https,
        'httponly' => true,
        'samesite' => $https ? 'None' : 'Lax',
    ]);
}

/** The request ID this browser is waiting on for $slug, or null (unsolicited response). Spent once read. */
function saml_take_request_id($slug) {
    $raw = (string)($_COOKIE[WN_SAML_RQ_COOKIE] ?? '');
    setcookie(WN_SAML_RQ_COOKIE, '', ['expires' => time() - 3600, 'path' => '/']);
    $parts = explode('|', $raw, 2);
    if (count($parts) !== 2 || $parts[0] !== (string)$slug || !preg_match('/^[A-Za-z0-9_\-]{8,128}$/', $parts[1])) return null;
    return $parts[1];
}

/** Domains an IdP may assert (lowercase, no "@"); [] = any. */
function saml_allowed_domains($provider) {
    $list = preg_split('/[\s,;]+/', strtolower((string)($provider['allowed_email_domains'] ?? '')), -1, PREG_SPLIT_NO_EMPTY);
    return array_values(array_unique(array_map(function ($d) { return ltrim($d, '@.'); }, $list)));
}

/** Is $email's domain one this provider may assert (exact or a subdomain)? */
function saml_email_domain_allowed($provider, $email) {
    $allowed = saml_allowed_domains($provider);
    if (!$allowed) return true;
    $at = strrpos((string)$email, '@');
    if ($at === false) return false;
    $domain = strtolower(substr($email, $at + 1));
    foreach ($allowed as $d) {
        if ($domain === $d || substr($domain, -strlen($d) - 1) === '.' . $d) return true;
    }
    return false;
}

/**
 * Record an accepted assertion ID. False = seen before (a replay) or it could not be recorded,
 * so the caller refuses the sign-in (fail closed).
 */
function saml_claim_assertion($slug, $assertion_id, $not_on_or_after) {
    $assertion_id = (string)$assertion_id;
    if ($assertion_id === '' || strlen($assertion_id) > 191) return false;
    $exp = (int)$not_on_or_after > time() ? (int)$not_on_or_after : time() + 3600;
    if (mt_rand(1, 50) === 1) { db_query("DELETE FROM saml_assertion_seen WHERE expires_at < NOW()"); }
    $r = db_query_prepared("INSERT IGNORE INTO saml_assertion_seen (assertion_id, provider_slug, expires_at) VALUES (?, ?, FROM_UNIXTIME(?))",
                           [$assertion_id, (string)$slug, $exp]);
    return $r && $r->rowCount() === 1;
}
