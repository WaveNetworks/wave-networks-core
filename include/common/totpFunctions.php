<?php
/**
 * totpFunctions.php
 * Two-factor authentication (TOTP) using robthree/twofactorauth.
 */

use RobThree\Auth\TwoFactorAuth;

/**
 * Get a TwoFactorAuth instance.
 *
 * @return TwoFactorAuth
 */
function totp_instance() {
    static $tfa = null;
    if ($tfa === null) {
        $tfa = new TwoFactorAuth(totp_issuer());
    }
    return $tfa;
}

/**
 * The name an authenticator app shows above the account: this site's own domain
 * (e.g. "example.com"), so a person with several sites on one platform can tell the
 * codes apart and never sees the platform's name. Falls back to the site name when
 * there is no host (CLI), then to "Account".
 *
 * @return string
 */
function totp_issuer() {
    $host = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
    $host = preg_replace('/:\d+$/', '', $host);
    $host = preg_replace('/^www\./', '', $host);
    $host = preg_replace('/[^a-z0-9.\-]/', '', $host);
    if ($host !== '' && $host !== 'localhost') {
        return $host;
    }
    $name = function_exists('site_name') ? trim((string) site_name()) : '';
    $name = str_replace(':', '', $name);
    return ($name !== '' && $name !== 'Admin') ? $name : 'Account';
}

/**
 * Generate a new TOTP secret.
 *
 * @return string
 */
function totp_generate_secret() {
    return totp_instance()->createSecret();
}

/**
 * Get the QR code data URI for provisioning.
 *
 * @param string $label   User-visible label (e.g. email)
 * @param string $secret
 * @return string          Data URI for QR code image
 */
function totp_qr_code($label, $secret) {
    return totp_instance()->getQRCodeImageAsDataUri($label, $secret);
}

/**
 * Verify a TOTP code against a secret.
 *
 * @param string $secret
 * @param string $code    6-digit code from authenticator app
 * @return bool
 */
function totp_verify($secret, $code) {
    // totp_secret is sealed at rest (task #2397); an unmarked legacy value opens as itself.
    return totp_instance()->verifyCode(wn_secret_open($secret), $code);
}

/**
 * Verify a SIGN-IN code for $user and spend it (task #2980 item 1): a code whose time-step
 * is not newer than the last one accepted for this account is refused, so a code seen over
 * a shoulder or in a log cannot be replayed inside its 90-second window.
 */
function totp_verify_login($user, $code) {
    $step = 0;
    if (!totp_instance()->verifyCode(wn_secret_open($user['totp_secret'] ?? ''), (string)$code, 1, null, $step)) {
        return false;
    }
    if (!totp_step_is_fresh($step, $user['totp_last_step'] ?? null)) { return false; }
    $uid = (int)$user['user_id'];
    $st  = (int)$step;
    // Conditional, so two requests racing with the same code cannot both win.
    $r = db_query("UPDATE user SET totp_last_step = '$st' WHERE user_id = '$uid' AND (totp_last_step IS NULL OR totp_last_step < '$st')");
    return $r && $r->rowCount() > 0;
}

/** Pure: is time-step $step newer than the last accepted one? */
function totp_step_is_fresh($step, $last) {
    return (int)$step > 0 && ($last === null || $last === '' || (int)$step > (int)$last);
}

/**
 * Why this user may NOT turn on a second factor yet, or '' if they may.
 * Owner rule (task #2658): 2FA needs a verified email first, because the verified
 * email is the way back in after a lost authenticator. Without it, one lost phone
 * is a locked account. Every enrol path (web, phone, any factor) asks this.
 */
function twofa_enrol_blocker($user_id) {
    $user = get_user((int)$user_id);
    if (!$user) { return 'Account not found.'; }
    if (empty($user['email']) || empty($user['is_confirmed'])) {
        return 'Verify your email address before turning on two-factor sign-in. '
             . 'It is how you get back in if you lose your phone.';
    }
    return '';
}


/**
 * Tell a person that support turned off one of their sign-in factors (task #2663): email +
 * security notification, so a reset nobody asked for is seen.
 */
function wn_factor_support_notice($user, $what) {
    $b    = function_exists('get_branding') ? get_branding() : [];
    $site = $b['site_name'] ?? 'your account';
    $line = 'Support turned off your ' . $what . ' for ' . $site . '.';
    $e    = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
    $body = '<h2>' . $e($line) . '</h2><p>On ' . $e(gmdate('j M Y, H:i')) . ' UTC. Sign in with your password and set it up again on your account security page.</p>'
          . '<p style="color:#666">If you did not ask for this, change your password now and reply to this email.</p>';
    if (!empty($user['email'])) {
        if (function_exists('send_email_now')) {
            send_email_now($user['email'], '', 'Sign-in method reset on ' . $site, $body, ['source_app' => 'core']);
        } elseif (function_exists('send_email')) {
            send_email($user['email'], '', 'Sign-in method reset on ' . $site, $body);
        }
    }
    if (function_exists('send_notification')) {
        $L = wn_user_locale($user);
        send_notification((int)$user['user_id'], $user['shard_id'] ?? null, 'security', wn_t('core.alert.reset_title', 'Sign-in method reset by support', [], $L),
            wn_t('core.alert.reset_body', 'Support turned off your authenticator app for {site}. If you did not ask for this, change your password.', ['site' => $site], $L), ['source_app' => 'core']);
    }
}
