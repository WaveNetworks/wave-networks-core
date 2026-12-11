<?php
/**
 * emailChangeFunctions.php
 * Changing a signed-in user's email address safely (security #2979 pattern 3).
 *
 * The address is the key to the account (Forgot password mails it), so a session alone must
 * never be enough to move it: whoever borrowed a session could point it at their own inbox
 * and then reset the password. So:
 *   1. the caller checks the current password (wn_email_change_check_password);
 *   2. wn_email_change_request() mails a signed link to the NEW address (or, for an account
 *      with no password, to the CURRENT address, so the mailbox owner approves) and tells the
 *      current address a change was asked for;
 *   3. the link lands on auth/confirm.php?hash=ec.<token> (confirmAccount in loginActions
 *      hands it to wn_email_change_apply), which moves the address only if it is still the
 *      one the request was made from, so the link works once.
 * The token is stateless: HMAC over uid|old|new|expiry with a key derived from the current
 * pepper (rotating the pepper voids pending links, which is fine for a 24-hour link).
 */

define('WN_EMAIL_CHANGE_TTL', 86400);

function wn_email_change_key() {
    if (!function_exists('wn_pepper_ring')) { return ''; }
    $ring = wn_pepper_ring();
    $k = $ring['keys'][$ring['current']] ?? '';
    return $k === '' ? '' : hash('sha256', 'wn-email-change|' . $k, true);
}

/** b64url(json) . '.' . hmac — '' when no key is available. */
function wn_email_change_token($uid, $old_email, $new_email, $exp = null) {
    $key = wn_email_change_key();
    if ($key === '') { return ''; }
    $exp  = $exp ?? (time() + WN_EMAIL_CHANGE_TTL);
    $blob = rtrim(strtr(base64_encode(json_encode([
        'u' => (int) $uid, 'o' => strtolower((string) $old_email), 'n' => (string) $new_email, 'x' => (int) $exp,
    ])), '+/', '-_'), '=');
    return $blob . '.' . hash_hmac('sha256', $blob, $key);
}

/** The decoded payload of a valid, unexpired token, else null. */
function wn_email_change_verify($token) {
    $key = wn_email_change_key();
    if ($key === '' || !is_string($token) || substr_count($token, '.') !== 1) { return null; }
    [$blob, $sig] = explode('.', $token, 2);
    if (!hash_equals(hash_hmac('sha256', $blob, $key), $sig)) { return null; }
    $d = json_decode(base64_decode(strtr($blob, '-_', '+/')), true);
    if (!is_array($d) || (int) ($d['x'] ?? 0) < time() || empty($d['u']) || empty($d['n'])) { return null; }
    return $d;
}

/** True when the user has no password (OAuth-only) or $password matches it. */
function wn_email_change_check_password($user, $password) {
    if (empty($user['password'])) { return true; }
    return is_string($password) && $password !== '' && verify_password($password, $user['password']);
}

/**
 * Mail the confirmation link and the heads-up. Returns '' on success or an error message.
 * $user is get_user() output; $new_email is already validated and checked unused.
 */
function wn_email_change_request($user, $new_email) {
    $old = (string) ($user['email'] ?? '');
    $token = wn_email_change_token($user['user_id'], $old, $new_email);
    $origin = function_exists('wn_public_origin') ? wn_public_origin() : '';
    if ($token === '' || $origin === '') { return 'Email changes are unavailable right now. Please try again later.'; }

    $base = rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/app/index.php')), '/');
    $link = $origin . $base . '/auth/confirm.php?hash=' . urlencode('ec.' . $token);
    $site = function_exists('site_name') ? (string) site_name() : '';
    $site = $site !== '' ? $site : 'your account';
    $e = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); };

    // No password to check: the current mailbox approves instead of the new one.
    $confirm_to = empty($user['password']) ? $old : $new_email;
    $body = '<h2>Confirm your new email address</h2>'
          . '<p>Someone signed in to ' . $e($site) . ' asked to change the account email from <strong>'
          . $e($old) . '</strong> to <strong>' . $e($new_email) . '</strong>.</p>'
          . '<p><a href="' . $e($link) . '">Confirm the change</a></p>'
          . '<p>This link works once and expires in 24 hours. If you did not ask for this, ignore this email; nothing changes.</p>';
    $send = function_exists('send_email_now') ? 'send_email_now' : null;
    $ok = $send
        ? $send($confirm_to, '', 'Confirm your new email address', $body, ['source_app' => 'core'])
        : send_email($confirm_to, '', 'Confirm your new email address', $body);
    if (!$ok) { return 'We could not send the confirmation email. Please try again later.'; }

    if ($confirm_to !== $old && $old !== '') {
        $note = '<h2>Email change requested</h2>'
              . '<p>Someone signed in to ' . $e($site) . ' asked to change this account\'s email to <strong>'
              . $e($new_email) . '</strong>. It changes only when that address confirms.</p>'
              . '<p>If this was not you, change your password now and sign out other sessions from your profile.</p>';
        $send ? $send($old, '', 'Email change requested', $note, ['source_app' => 'core'])
              : send_email($old, '', 'Email change requested', $note);
    }
    return '';
}

/** Apply a confirmed change. Returns '' on success or an error message. */
function wn_email_change_apply($token) {
    $d = wn_email_change_verify($token);
    if (!$d) { return 'This email change link is invalid or has expired.'; }
    $user = get_user((int) $d['u']);
    if (!$user || strtolower((string) $user['email']) !== $d['o']) {
        return 'This email change link has already been used.';
    }
    $new = (string) $d['n'];
    if (!valid_email($new)) { return 'This email change link is invalid or has expired.'; }
    $other = get_user_by_email($new);
    if ($other && (int) $other['user_id'] !== (int) $user['user_id']) { return 'That email address is already in use.'; }

    $s_new = sanitize($new, SQL);
    db_query("UPDATE user SET email = '$s_new' WHERE user_id = '" . (int) $user['user_id'] . "'");
    if (session_status() === PHP_SESSION_ACTIVE && (int) ($_SESSION['user_id'] ?? 0) === (int) $user['user_id']) {
        $_SESSION['email'] = $new;
    }
    return '';
}
