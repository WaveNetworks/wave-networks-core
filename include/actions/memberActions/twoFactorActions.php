<?php
/**
 * Two-Factor Authentication Actions
 * Actions: enable2FA, disable2FA, verify2FASetup
 */

// ─── ENABLE 2FA (generate secret) ───────────────────────────────────────────

if (($action ?? null) == 'enable2FA') {
    $errs = array();

    if (!$_SESSION['user_id']) { $errs['auth'] = 'Login required.'; }
    // POST only, and never over a live secret: a GET or a forged request used to replace the
    // secret of an account that already had 2FA on (task #2979). Turn it off first to re-enrol.
    if (count($errs) <= 0 && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { $errs['method'] = 'Start two-factor setup from the Sign-in & security page.'; }
    if (count($errs) <= 0) {
        $uid_chk = (int)$_SESSION['user_id'];
        $row_chk = db_fetch(db_query("SELECT totp_enabled FROM user WHERE user_id = '$uid_chk'"));
        if ($row_chk && (int)$row_chk['totp_enabled'] === 1) { $errs['enabled'] = 'Two-factor sign-in is already on. Turn it off first to set up a new authenticator.'; }
    }
    if (count($errs) <= 0 && ($why = twofa_enrol_blocker((int)$_SESSION['user_id'])) !== '') { $errs['email'] = $why; }

    if (count($errs) <= 0) {
        $secret = totp_generate_secret();
        $user_id = (int)$_SESSION['user_id'];

        $sealed_secret = sanitize(wn_secret_seal($secret), SQL); // sealed at rest, task #2397
        db_query("UPDATE user SET totp_secret = '$sealed_secret' WHERE user_id = '$user_id'");

        $qr = totp_qr_code($_SESSION['email'], $secret);

        $_SESSION['success'] = 'Scan the QR code with your authenticator app, then type the 6-digit code it shows.';
        $data['secret'] = $secret;
        $data['qr']     = $qr;
    } else {
        $_SESSION['error'] = implode('<br>', $errs);
    }
}

// ─── VERIFY 2FA SETUP (confirm code, then enable) ───────────────────────────

if (($action ?? null) == 'verify2FASetup') {
    $errs = array();

    if (!$_SESSION['user_id']) { $errs['auth'] = 'Login required.'; }

    $code = trim($_POST['totp_code'] ?? '');
    if (!$code) { $errs['code'] = 'Authentication code required.'; }

    if (count($errs) <= 0) {
        $user_id = (int)$_SESSION['user_id'];
        $user = get_user($user_id);

        if (($why = twofa_enrol_blocker($user_id)) !== '') {
            $errs['email'] = $why;
        } elseif (!$user || !$user['totp_secret']) {
            $errs['setup'] = 'Start the authenticator app set-up again.';
        } elseif (!totp_verify($user['totp_secret'], $code)) {
            $errs['code'] = 'That code is not right. Check the time on your phone and try the newest code.';
        }
    }

    if (count($errs) <= 0) {
        db_query("UPDATE user SET totp_enabled = 1 WHERE user_id = '$user_id'");
        $_SESSION['success'] = 'Authenticator app on. After your password, sign-in now asks for its 6-digit code.';
    } else {
        $_SESSION['error'] = implode('<br>', $errs);
    }
}

// ─── DISABLE 2FA ─────────────────────────────────────────────────────────────

if (($action ?? null) == 'disable2FA') {
    $errs = array();

    if (!$_SESSION['user_id']) { $errs['auth'] = 'Login required.'; }

    $password = $_POST['password'] ?? '';
    if (!$password) { $errs['password'] = 'Enter your password to confirm.'; }

    if (count($errs) <= 0) {
        $user_id = (int)$_SESSION['user_id'];
        $user = get_user($user_id);

        if (!$user || !verify_password($password, $user['password'])) {
            $errs['password'] = 'Incorrect password.';
        }
    }

    if (count($errs) <= 0) {
        db_query("UPDATE user SET totp_enabled = 0, totp_secret = NULL WHERE user_id = '$user_id'");
        $_SESSION['success'] = 'Authenticator app turned off. It no longer signs in to this account.';
    } else {
        $_SESSION['error'] = implode('<br>', $errs);
    }
}
