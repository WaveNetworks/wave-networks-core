<?php
/**
 * Login Actions
 * Actions: login, logout, register, forgotPassword, resetPassword, confirmAccount, registerInvite
 */

// ─── LOGIN ───────────────────────────────────────────────────────────────────

if (($action ?? null) == 'login') {
    $errs = array();

    $email    = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $remember = $_POST['remember_me'] ?? '';

    if (!$email)    { $errs['email'] = 'Email is required.'; }
    if (!$password) { $errs['password'] = 'Password is required.'; }

    if (count($errs) <= 0) {
        // reCAPTCHA check
        if (recaptcha_enabled() && !recaptcha_verify($_POST['g-recaptcha-response'] ?? '')) {
            $errs['captcha'] = 'Please complete the reCAPTCHA.';
        }
    }

    if (count($errs) <= 0) {
        $user = get_user_by_email($email);
        $why  = wn_login_throttle_refusal($user['user_id'] ?? 0);

        if ($why !== '') {
            $errs['auth'] = $why;
        } elseif (!$user) {
            $errs['auth'] = 'Invalid email or password.';
        } elseif (!verify_password($password, $user['password'] ?? '')) {
            // Password check failed — try legacy password rehash for migrated users
            if (empty($user['password']) && function_exists('attempt_legacy_login')) {
                $legacy_user = attempt_legacy_login($email, $password);
                if ($legacy_user) {
                    // Legacy password verified and rehashed — reload user with new hash
                    $user = $legacy_user;
                } else {
                    $errs['auth'] = 'Invalid email or password.';
                }
            } else {
                $errs['auth'] = 'Invalid email or password.';
            }
        }

        // Rehash if PHP defaults have changed (cost upgrade, algorithm switch)
        if (count($errs) <= 0 && !empty($user['password']) && password_needs_upgrade($user['password'])) {
            $new_hash = hash_password($password);
            $uid = (int)$user['user_id'];
            db_query("UPDATE user SET password = '" . sanitize($new_hash, SQL) . "' WHERE user_id = '$uid'");
        }

        if (count($errs) <= 0 && !$user['is_confirmed']) {
            $errs['auth'] = 'Please confirm your email address before logging in.';
        }
    }

    if (count($errs) <= 0) {
        // Check for 2FA
        if ($user['totp_enabled']) {
            $_SESSION['2fa_pending'] = true;
            $_SESSION['2fa_user_id'] = $user['user_id'];
            unset($_SESSION['2fa_tries']);
            $_SESSION['2fa_first_factor'] = 'password';      // the email fallback may finish this one (twofaEmailFunctions.php)
            header('Location: 2fa.php');
            exit;
        }

        // Login successful
        load_user_session($user);

        // Associate device with this user (device was created on page load)
        if (function_exists('get_or_create_device')) {
            get_or_create_device();
        }

        // Record login history
        if (function_exists('record_login')) {
            record_login($user['user_id'], 'password', 'success');
        }

        // Remember me � reuse existing device from tracking cookie
        if ($remember === 'yes') {
            $device_id = $_SESSION['device_id'] ?? null;
            if (!$device_id) {
                $cookie_id = generateHashCode(64);
                $device_id = register_device($cookie_id, $user['user_id']);
            }
            $api_key = create_api_key($user['user_id'], $device_id, 'yes');
            wn_set_auto_login_cookie($api_key, time() + (86400 * 30));
        }

        // Check if user needs to re-consent to updated policies
        if (function_exists('check_reconsent_needed')) {
            $reconsent = function_exists('wn_legal_gate_needed') ? wn_legal_gate_needed($user['user_id']) : check_reconsent_needed($user['user_id']);
            if (!empty($reconsent)) {
                $_SESSION['reconsent_needed'] = $reconsent;
                header('Location: consent.php');
                exit;
            }
        }

        $_SESSION['success'] = 'Welcome back!';
        header('Location: ' . (function_exists('get_post_login_home') ? get_post_login_home() : '../app/'));
        exit;
    } else {
        // Record failed login attempt (an unknown email as user 0, so the IP lockout sees it)
        if (function_exists('record_login') && empty($errs['captcha']) && empty($why)) {
            record_login((int)($user['user_id'] ?? 0), 'password', 'failed');
        }
        $_SESSION['error'] = implode('<br>', $errs);
    }
}

// ─── LOGOUT ──────────────────────────────────────────────────────────────────

if (($action ?? null) == 'logout') {
    logout();
    // Behind proxy sign-in, the proxy's own session would sign them straight back in.
    $proxy_logout = function_exists('wn_proxy_auth_logout_url') ? wn_proxy_auth_logout_url() : '';
    header('Location: ' . ($proxy_logout !== '' ? $proxy_logout : '../auth/login.php'));
    exit;
}

// ─── REGISTER ────────────────────────────────────────────────────────────────

if (($action ?? null) == 'register') {
    // What a valid sign-up is, and what an account is made of, live in
    // registrationFunctions.php — shared with the mobile deviceRegister action. This
    // block owns only what is specific to the web: reCAPTCHA and the redirects.
    $in = [
        'email'            => trim($_POST['email'] ?? ''),
        'password'         => $_POST['password'] ?? '',
        'confirm_password' => $_POST['confirm_password'] ?? '',
        'first_name'       => trim($_POST['first_name'] ?? ''),
        'last_name'        => trim($_POST['last_name'] ?? ''),
        'agree_terms'      => $_POST['agree_terms'] ?? '',
        'consent_source'   => 'signup_web',
        'legal_version_ids'=> (string) ($_POST['legal_version_ids'] ?? ''),
    ];

    $mode = wn_registration_mode();
    $errs = wn_registration_validate($in, $mode);

    if (count($errs) <= 0) {
        if (recaptcha_enabled() && !recaptcha_verify($_POST['g-recaptcha-response'] ?? '')) {
            $errs['captcha'] = 'Please complete the reCAPTCHA.';
        }
    }

    if (count($errs) <= 0) {
        $created = wn_registration_create($in, $mode);

        if (!empty($created['errors'])) {
            $errs = $created['errors'];
        } else {
            // Send confirmation email if needed (sent by wn_registration_create)
            if ($created['needs_confirm']) {
                $_SESSION['pending_confirm_email'] = $created['email'];
                // Prefer a dedicated "check your email" page if the app ships one;
                // otherwise fall back to login + flash (keeps other apps working).
                $authdir = dirname($_SERVER['SCRIPT_FILENAME'] ?? '');
                if ($authdir !== '' && is_file($authdir . '/confirm-pending.php')) {
                    header('Location: confirm-pending.php');
                    exit;
                }
                $_SESSION['success'] = 'Account created! Please check your email to confirm.';
                header('Location: login.php');
                exit;
            }
            $_SESSION['success'] = 'Account created! You can now log in.';
            header('Location: login.php');
            exit;
        }
    }

    if (count($errs) > 0) {
        $_SESSION['error'] = implode('<br>', $errs);
    }
}

// ─── FORGOT PASSWORD ────────────────────────────────────────────────────────

if (($action ?? null) == 'forgotPassword') {
    $errs = array();
    $email = trim($_POST['email'] ?? '');

    if (!valid_email($email)) { $errs['email'] = 'Valid email is required.'; }

    if (count($errs) <= 0) {
        $user = get_user_by_email($email);

        // Always show success message (prevent email enumeration)
        if ($user) {
            $token = generateHashCode(100);
            // Only the hash is stored (task #2397); the link carries the token itself.
            $token_hash = wn_token_hash($token);
            db_query("INSERT INTO forgot (user_id, forgot_token, created) VALUES ('{$user['user_id']}', '$token_hash', NOW())");
            send_reset_email($email, $token);
        }

        $_SESSION['success'] = 'If an account exists with that email, a reset link has been sent.';
        header('Location: login.php');
        exit;
    } else {
        $_SESSION['error'] = implode('<br>', $errs);
    }
}

// ─── RESET PASSWORD ─────────────────────────────────────────────────────────

if (($action ?? null) == 'resetPassword') {
    $errs = array();

    $token    = $_POST['token'] ?? '';
    $password = $_POST['password'] ?? '';
    $confirm  = $_POST['confirm_password'] ?? '';

    if (!$token)                     { $errs['token'] = 'Invalid reset token.'; }
    if (!valid_password($password))  { $errs['password'] = 'Password must be at least 8 characters.'; }
    if ($password !== $confirm)      { $errs['confirm'] = 'Passwords do not match.'; }

    if (count($errs) <= 0) {
        $safe_token = sanitize(wn_token_hash($token), SQL);
        $r = db_query("SELECT * FROM forgot WHERE forgot_token = '$safe_token' AND used = 0 AND created > DATE_SUB(NOW(), INTERVAL 24 HOUR)");
        $forgot = db_fetch($r);

        if (!$forgot) {
            $errs['token'] = 'Invalid or expired reset token.';
        }
    }

    if (count($errs) <= 0) {
        $hashed = hash_password($password);
        db_query("UPDATE user SET password = '$hashed' WHERE user_id = '{$forgot['user_id']}'");
        // Task #2980: this reset spends EVERY outstanding reset link for the account, and signs
        // out every remember-me cookie and device token (whoever held them, the password changed).
        db_query("UPDATE forgot SET used = 1 WHERE user_id = '" . (int) $forgot['user_id'] . "'");
        wn_revoke_user_tokens((int) $forgot['user_id']);

        $_SESSION['success'] = 'Password reset successfully. You can now log in.';
        header('Location: login.php');
        exit;
    } else {
        $_SESSION['error'] = implode('<br>', $errs);
    }
}

// ─── CONFIRM ACCOUNT ─────────────────────────────────────────────────────────

if (($action ?? null) == 'confirmAccount') {
    $hash = $_GET['hash'] ?? $_POST['hash'] ?? '';

    if (is_string($hash) && strncmp($hash, 'ec.', 3) === 0) {
        // An email-change confirmation (emailChangeFunctions.php), not a new account.
        $why = wn_email_change_apply(substr($hash, 3));
        if ($why === '') { $_SESSION['success'] = 'Your email address has been changed.'; }
        else { $_SESSION['error'] = $why; }
    } elseif ($hash) {
        $safe_hash = sanitize($hash, SQL);
        // A link older than WN_CONFIRM_HASH_DAYS is refused; the resend form issues a fresh one (task #2980 item 7).
        $confirm_days = defined('WN_CONFIRM_HASH_DAYS') ? (int)WN_CONFIRM_HASH_DAYS : 7;
        $r = db_query("SELECT user_id, (COALESCE(confirm_hash_created, created_date) < NOW() - INTERVAL $confirm_days DAY) AS expired
                       FROM user WHERE confirm_hash = '$safe_hash' AND is_confirmed = 0");
        $user = db_fetch($r);

        if ($user && !empty($user['expired'])) {
            $_SESSION['error'] = 'This confirmation link has expired. Sign in with your email and password and you will be offered a new one.';
        } elseif ($user) {
            db_query("UPDATE user SET is_confirmed = 1, confirm_hash = NULL WHERE user_id = '{$user['user_id']}'");
            $_SESSION['success'] = 'Email confirmed! You can now log in.';
        } else {
            $_SESSION['error'] = 'Invalid or already used confirmation link.';
        }
    } else {
        $_SESSION['error'] = 'Missing confirmation token.';
    }
}

// ─── REGISTER VIA INVITE ────────────────────────────────────────────────────

if (($action ?? null) == 'registerInvite') {
    $errs = array();

    $token      = $_POST['invite_token'] ?? '';
    $email      = trim($_POST['email'] ?? '');
    $password   = $_POST['password'] ?? '';
    $confirm    = $_POST['confirm_password'] ?? '';
    $first_name = trim($_POST['first_name'] ?? '');
    $last_name  = trim($_POST['last_name'] ?? '');

    if (!$token) { $errs['token'] = 'Invalid invite token.'; }
    if (!valid_email($email))       { $errs['email'] = 'Valid email is required.'; }
    if (!valid_password($password))  { $errs['password'] = 'Password must be at least 8 characters.'; }
    if ($password !== $confirm)      { $errs['confirm'] = 'Passwords do not match.'; }
    if ($first_name === '' && function_exists('wn_registration_requires_first_name') && wn_registration_requires_first_name()) {
        $errs['first_name'] = 'Please add your first name.';
    }

    if (count($errs) <= 0) {
        // Hashed at rest (migration main/5.9); a raw row written by older child code still matches.
        $safe_token = sanitize(wn_token_hash($token), SQL);
        $safe_raw   = sanitize($token, SQL);
        $r = db_query("SELECT * FROM invite WHERE invite_token IN ('$safe_token', '$safe_raw') AND used = 0");
        $invite = db_fetch($r);

        if (!$invite) {
            $errs['token'] = 'Invalid or already used invite token.';
        } elseif ($invite['email'] && strtolower($invite['email']) !== strtolower($email)) {
            $errs['email'] = 'Email does not match the invite.';
        }
    }

    if (count($errs) <= 0) {
        $existing = get_user_by_email($email);
        if ($existing) {
            $errs['email'] = 'An account with this email already exists.';
        }
    }

    if (count($errs) <= 0) {
        $hashed   = hash_password($password);
        $shard_id = get_least_loaded_shard();

        $r = db_query("INSERT INTO user (email, password, shard_id, is_confirmed, created_date)
                        VALUES ('" . sanitize($email, SQL) . "', '$hashed', '$shard_id', 1, NOW())");

        if ($r) {
            $new_id = db_insert_id();

            prime_shard($shard_id);
            db_query_shard($shard_id, "INSERT INTO user_profile (user_id, first_name, last_name, created)
                            VALUES ('$new_id', '" . sanitize($first_name, SQL) . "', '" . sanitize($last_name, SQL) . "', NOW())");

            $_SESSION['shard_id'] = $shard_id;
            create_home_dir_id($new_id);
            unset($_SESSION['shard_id']);

            // Mark invite as used
            db_query("UPDATE invite SET used = 1 WHERE invite_id = '{$invite['invite_id']}'");

            // Claim anonymous A/B experiment assignments to the new user (Task #795).
            if (function_exists('claim_experiment_assignments') && function_exists('current_device_id')) {
                $cdid = current_device_id();
                if ($cdid) { claim_experiment_assignments($cdid, (int)$new_id); }
            }

            $_SESSION['success'] = 'Account created! You can now log in.';
            header('Location: login.php');
            exit;
        } else {
            $errs['db'] = db_error();
        }
    }

    if (count($errs) > 0) {
        $_SESSION['error'] = implode('<br>', $errs);
    }
}

// ─── RESEND CONFIRMATION ─────────────────────────────────────────────────────

if (($action ?? null) == 'resendConfirmation') {
    $email = trim($_POST['email'] ?? '');
    $generic_msg = 'If an account exists for that address and needs confirmation, a new email has been sent.';

    if (!valid_email($email)) {
        $_SESSION['error'] = 'Please enter a valid email address.';
    } else {
        // Throttle: at most 1 resend per email per 5 minutes
        $safe_email = sanitize($email, SQL);
        $tr = db_fetch(db_query("SELECT last_sent_at FROM confirmation_resend_throttle WHERE email = '$safe_email'"));
        if ($tr && strtotime($tr['last_sent_at']) > (time() - 300)) {
            $_SESSION['error'] = 'Please wait a few minutes before requesting another email.';
        } else {
            // Look up user; only act on unconfirmed accounts. Always show generic
            // message so callers can't enumerate which addresses are pending.
            $user = get_user_by_email($email);
            if ($user && empty($user['is_confirmed'])) {
                $newHash = generateHashCode(100);
                $uid = (int)$user['user_id'];
                db_query("UPDATE user SET confirm_hash = '" . sanitize($newHash, SQL) . "', confirm_hash_created = NOW() WHERE user_id = '$uid'");
                send_confirmation_email($email, $newHash);
            }

            // Record throttle for valid + unknown alike — keeps timing equal and
            // prevents enumeration via differing rate-limit behavior.
            db_query("INSERT INTO confirmation_resend_throttle (email, last_sent_at) VALUES ('$safe_email', NOW())
                      ON DUPLICATE KEY UPDATE last_sent_at = NOW()");

            $_SESSION['success'] = $generic_msg;
        }
    }

    // Stay on the "check your email" page if the resend came from there.
    if (($_POST['return'] ?? '') === 'pending' && is_file(dirname($_SERVER['SCRIPT_FILENAME'] ?? '') . '/confirm-pending.php')) {
        header('Location: confirm-pending.php');
        exit;
    }
    header('Location: login.php');
    exit;
}

// ─── VERIFY 2FA ──────────────────────────────────────────────────────────────

if (($action ?? null) == 'verify2FA') {
    $errs = array();
    $code = trim($_POST['totp_code'] ?? '');

    if (!$_SESSION['2fa_pending'] || !$_SESSION['2fa_user_id']) {
        $errs['auth'] = 'No pending 2FA verification.';
    }

    if (!$code) { $errs['code'] = 'Please enter your authentication code.'; }

    $user = null;
    if (count($errs) <= 0) {
        $user = get_user($_SESSION['2fa_user_id']);
        // Task #2980 item 1: account/IP lockout, then at most WN_2FA_MAX_TRIES codes per
        // pending sign-in, and a code is spent once used (totp_verify_login).
        $why = $user ? wn_login_throttle_refusal($user['user_id']) : '';
        if ($why !== '') {
            $errs['code'] = $why;
        } elseif (!$user || !totp_verify_login($user, $code)) {
            $_SESSION['2fa_tries'] = (int)($_SESSION['2fa_tries'] ?? 0) + 1;
            if ($user) { record_login($user['user_id'], '2fa', 'failed'); }
            if ($_SESSION['2fa_tries'] >= WN_2FA_MAX_TRIES) {
                unset($_SESSION['2fa_pending'], $_SESSION['2fa_user_id'], $_SESSION['2fa_first_factor'], $_SESSION['2fa_tries']);
                $errs['code'] = 'Too many wrong codes. Sign in with your password again.';
            } else {
                $errs['code'] = 'Invalid authentication code.';
            }
        }
    }

    if (count($errs) <= 0) {
        unset($_SESSION['2fa_tries']);
        wn_2fa_finish($user, '2fa');
    } else {
        $_SESSION['error'] = implode('<br>', $errs);
    }
}

// ─── 2FA LAST RESORT: A CODE TO THE VERIFIED EMAIL (task #2660) ──────────────
// "Can't use any of these?" on 2fa.php. Replaces the second factor only, and only
// after a password: the rules live in twofaEmailFunctions.php (wn_2fa_email_refusal).

if (($action ?? null) == 'send2FAEmail') {
    $errs = array();
    if (empty($_SESSION['2fa_pending']) || empty($_SESSION['2fa_user_id'])) {
        $errs['auth'] = 'No pending 2FA verification.';
    }
    if (count($errs) <= 0) {
        $user = get_user($_SESSION['2fa_user_id']);
        $why  = wn_2fa_email_request($user, $_SESSION['2fa_first_factor'] ?? '');
        if ($why !== '') { $errs['email'] = $why; }
    }
    if (count($errs) <= 0) {
        $_SESSION['2fa_email_sent'] = time();
        $_SESSION['success'] = 'We sent a code to ' . wn_2fa_email_masked($user['email']) . '. It works for ' . WN_2FA_EMAIL_TTL_MIN . ' minutes.';
    } else {
        $_SESSION['error'] = implode('<br>', $errs);
    }
}

if (($action ?? null) == 'verify2FAEmail') {
    $errs = array();
    $user = null;
    if (empty($_SESSION['2fa_pending']) || empty($_SESSION['2fa_user_id'])) {
        $errs['auth'] = 'No pending 2FA verification.';
    }
    if (count($errs) <= 0) {
        $user = get_user($_SESSION['2fa_user_id']);
        // Re-checked here, not only when sending: the rule is about THIS sign-in.
        $why = wn_2fa_email_refusal($user, $_SESSION['2fa_first_factor'] ?? '');
        if ($why !== '') { $errs['email'] = $why; }
    }
    if (count($errs) <= 0) {
        $r = wn_2fa_email_verify($user['user_id'], $_POST['email_code'] ?? '');
        if (!empty($r['error'])) { $errs['code'] = $r['error']; }
    }
    if (count($errs) <= 0) {
        unset($_SESSION['2fa_email_sent']);
        wn_2fa_email_used_notice($user);
        wn_2fa_finish($user, '2fa_email');
    } else {
        $_SESSION['error'] = implode('<br>', $errs);
    }
}
