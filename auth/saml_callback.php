<?php
/**
 * saml_callback.php
 * SAML 2.0 SP endpoint — login initiation, ACS (Assertion Consumer Service), and SLS.
 *
 * Routes:
 *   ?login=<slug>  — Redirect user to IdP for authentication
 *   ?acs=<slug>    — Receive POST from IdP after authentication (ACS)
 *   ?sls=<slug>    — Single Logout Service callback
 */
include(__DIR__ . '/../include/common_auth.php');

use OneLogin\Saml2\Auth as SamlAuth;

// ─── INITIATE LOGIN (redirect to IdP) ─────────────────────────────────────

if (isset($_GET['login'])) {
    $slug = $_GET['login'];
    $provider = get_saml_provider_by_slug($slug);

    if (!$provider || !$provider['is_enabled']) {
        $_SESSION['error'] = 'SAML provider not found or disabled.';
        header('Location: login.php');
        exit;
    }

    $settings = build_saml_settings($provider);
    $auth = new SamlAuth($settings);
    // Stay here long enough to remember the request ID: the ACS only accepts a response to it.
    $sso_url = $auth->login(null, [], false, false, true);
    saml_remember_request($slug, $auth->getLastRequestID());
    header('Location: ' . $sso_url);
    exit;
}

// ─── ACS (receive POST from IdP) ──────────────────────────────────────────

if (isset($_GET['acs']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $slug = $_GET['acs'];
    $provider = get_saml_provider_by_slug($slug);

    if (!$provider || !$provider['is_enabled']) {
        $_SESSION['error'] = 'SAML provider not found or disabled.';
        header('Location: login.php');
        exit;
    }

    $settings = build_saml_settings($provider);
    $auth = new SamlAuth($settings);

    // Only a response to a request THIS browser started (InResponseTo checked by the library);
    // an unsolicited / IdP-initiated POST has no cookie and is refused (task #2980 item 6).
    $request_id = saml_take_request_id($slug);
    if ($request_id === null) {
        $_SESSION['error'] = 'That sign-in was not started here. Please choose your institution again.';
        header('Location: login.php');
        exit;
    }
    $auth->processResponse($request_id);
    $errors = $auth->getErrors();

    if (!empty($errors) || !$auth->isAuthenticated()) {
        $errorMsg = implode(', ', $errors);
        $reason   = $auth->getLastErrorReason();
        error_log("SAML ACS error (provider=$slug): $errorMsg — $reason");
        $_SESSION['error'] = 'SAML authentication failed. Please try again.';
        header('Location: login.php');
        exit;
    }

    // Extract user data from SAML assertion
    $userData = extract_saml_user_attributes($auth, $provider);

    if (empty($userData['email'])) {
        $_SESSION['error'] = 'Could not retrieve your email from the identity provider.';
        header('Location: login.php');
        exit;
    }

    // A captured response cannot be posted twice.
    if (!saml_claim_assertion($slug, $auth->getLastAssertionId(), $auth->getLastAssertionNotOnOrAfter())) {
        error_log("SAML ACS replay refused (provider=$slug)");
        $_SESSION['error'] = 'SAML authentication failed. Please try again.';
        header('Location: login.php');
        exit;
    }

    if (!saml_email_domain_allowed($provider, $userData['email'])) {
        error_log("SAML ACS email domain not allowed (provider=$slug)");
        $_SESSION['error'] = $provider['display_name'] . ' cannot sign in addresses at that email domain.';
        header('Location: login.php');
        exit;
    }

    // ─── USER MATCHING / REGISTRATION (mirrors oauthFunctions.php) ─────────
    // Only an account already linked to THIS provider + NameID signs in. An email match alone
    // is not proof (any IdP admin can assert any address): it waits on an emailed code.

    $s_provider = 'saml:' . $slug;
    $s_name_id  = (string)$userData['name_id'];
    $linked = $s_name_id === '' ? false
        : db_fetch(db_query_prepared("SELECT user_id FROM user WHERE oauth_provider = ? AND oauth_id = ? LIMIT 1", [$s_provider, $s_name_id]));
    $user = $linked ? get_user((int)$linked['user_id']) : null;

    if (!$user && ($existing = get_user_by_email($userData['email']))) {
        if ($s_name_id === '' || !function_exists('wn_login_code_enabled') || !wn_login_code_enabled()) {
            $_SESSION['error'] = 'An account already uses ' . $userData['email'] . '. Sign in with your password, then link '
                               . $provider['display_name'] . ' from your account security page.';
            header('Location: login.php');
            exit;
        }
        $_SESSION['oauth_link_pending'] = [
            'user_id'  => (int)$existing['user_id'],
            'provider' => $s_provider,
            'oauth_id' => $s_name_id,
            'refresh'  => '',
            'expires'  => time() + 60 * (defined('WN_LOGIN_CODE_TTL_MIN') ? WN_LOGIN_CODE_TTL_MIN : 15),
        ];
        $err = wn_login_code_request($userData['email']);
        $_SESSION['login_code_email'] = $userData['email'];
        if ($err) {
            $_SESSION['error'] = $err;
        } else {
            $_SESSION['success'] = 'You already have an account with ' . $userData['email'] . '. To connect '
                                 . $provider['display_name'] . ', enter the code we just emailed you. You only do this once.';
        }
        header('Location: code.php');
        exit;
    }

    if ($user) {
        // Check 2FA
        if ($user['totp_enabled']) {
            $_SESSION['2fa_pending'] = true;
            $_SESSION['2fa_user_id'] = $user['user_id'];
            $_SESSION['2fa_first_factor'] = 'saml';
            header('Location: 2fa.php');
            exit;
        }

        load_user_session($user);

        // Store SAML session data for potential SLO
        $_SESSION['saml_session_index'] = $userData['session_index'] ?? null;
        $_SESSION['saml_name_id']       = $userData['name_id'] ?? null;
        $_SESSION['saml_provider_slug'] = $slug;

        // Link migration map if this SAML provider is configured as migration source
        if (function_exists('link_saml_migration_map')) {
            link_saml_migration_map($user['user_id'], $userData['email'], $slug);
        }

        $_SESSION['success'] = 'Welcome back!';
        header('Location: ../app/');
        exit;

    } else {
        // New user — auto-register
        $settings_row = db_fetch(db_query("SELECT registration_mode FROM auth_settings WHERE setting_id = 1"));
        $mode = $settings_row['registration_mode'] ?? 'open';

        if ($mode === 'closed') {
            $_SESSION['error'] = 'Registration is currently closed.';
            header('Location: login.php');
            exit;
        }

        $shard_id      = get_least_loaded_shard();
        $r = db_query_prepared("INSERT INTO user (email, shard_id, is_confirmed, oauth_provider, oauth_id, created_date)
                                VALUES (?, ?, 1, ?, ?, NOW())",
                               [(string)$userData['email'], $shard_id, 'saml:' . $slug, (string)$userData['name_id']]);

        if ($r) {
            $new_id = db_insert_id();

            prime_shard($shard_id);
            db_query_shard_prepared($shard_id, "INSERT INTO user_profile (user_id, first_name, last_name, created) VALUES (?, ?, ?, NOW())",
                                    [(int)$new_id, (string)($userData['first_name'] ?? ''), (string)($userData['last_name'] ?? '')]);

            $_SESSION['shard_id'] = $shard_id;
            create_home_dir_id($new_id);

            $user = get_user($new_id);
            load_user_session($user);

            $_SESSION['saml_session_index'] = $userData['session_index'] ?? null;
            $_SESSION['saml_name_id']       = $userData['name_id'] ?? null;
            $_SESSION['saml_provider_slug'] = $slug;

            // Link migration map for newly created SAML user
            if (function_exists('link_saml_migration_map')) {
                link_saml_migration_map($new_id, $userData['email'], $slug);
            }

            $_SESSION['success'] = 'Account created! Welcome.';
            header('Location: ../app/');
            exit;
        } else {
            $_SESSION['error'] = 'Could not create account. ' . db_error();
            header('Location: login.php');
            exit;
        }
    }
}

// ─── SLS (Single Logout Service callback) ──────────────────────────────────

if (isset($_GET['sls'])) {
    $slug = $_GET['sls'];
    $provider = get_saml_provider_by_slug($slug);

    if ($provider) {
        $settings = build_saml_settings($provider);
        $auth = new SamlAuth($settings);
        $auth->processSLO();
    }

    session_destroy();
    header('Location: login.php');
    exit;
}

// Fallback — no valid action
$_SESSION['error'] = 'Invalid SAML request.';
header('Location: login.php');
exit;
