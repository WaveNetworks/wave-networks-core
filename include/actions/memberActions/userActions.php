<?php
/**
 * User Actions
 * Actions: addUser, editUser, deleteUser, confirmUser
 */

// ─── ADD USER ────────────────────────────────────────────────────────────────

if (($action ?? null) == 'addUser') {
    $errs = array();

    if (!$_SESSION['user_id']) { $errs['auth'] = 'Login required.'; }
    if (!has_role('admin'))    { $errs['auth'] = 'Admin access required.'; }

    $email      = trim($_POST['email'] ?? '');
    $password   = $_POST['password'] ?? '';
    $first_name = trim($_POST['first_name'] ?? '');
    $last_name  = trim($_POST['last_name'] ?? '');
    $is_admin   = (int)($_POST['is_admin'] ?? 0);
    $is_manager = (int)($_POST['is_manager'] ?? 0);
    $is_employee = (int)($_POST['is_employee'] ?? 0);

    if (!valid_email($email))       { $errs['email'] = 'Valid email is required.'; }
    if (!valid_password($password))  { $errs['password'] = 'Password must be at least 8 characters.'; }

    if (count($errs) <= 0) {
        $existing = get_user_by_email($email);
        if ($existing) { $errs['email'] = 'An account with this email already exists.'; }
    }

    if (count($errs) <= 0) {
        $hashed   = hash_password($password);
        $shard_id = get_least_loaded_shard();
        $safe_email = sanitize($email, SQL);

        $r = db_query("INSERT INTO user (email, password, shard_id, is_admin, is_manager, is_employee, is_confirmed, created_date)
                        VALUES ('$safe_email', '$hashed', '$shard_id', '$is_admin', '$is_manager', '$is_employee', 1, NOW())");

        if ($r) {
            $new_id = db_insert_id();

            prime_shard($shard_id);
            db_query_shard($shard_id, "INSERT INTO user_profile (user_id, first_name, last_name, created)
                            VALUES ('$new_id', '" . sanitize($first_name, SQL) . "', '" . sanitize($last_name, SQL) . "', NOW())");

            $tmp_shard = $_SESSION['shard_id'];
            $_SESSION['shard_id'] = $shard_id;
            create_home_dir_id($new_id);
            $_SESSION['shard_id'] = $tmp_shard;

            $_SESSION['success'] = 'User added successfully.';
            $data['user_id'] = $new_id;
        } else {
            $_SESSION['error'] = db_error();
        }
    } else {
        $_SESSION['error'] = implode('<br>', $errs);
    }
}

// ─── EDIT USER ───────────────────────────────────────────────────────────────

if (($action ?? null) == 'editUser') {
    $errs = array();

    if (!$_SESSION['user_id']) { $errs['auth'] = 'Login required.'; }
    if (!has_role('admin'))    { $errs['auth'] = 'Admin access required.'; }

    $user_id     = (int)($_POST['user_id'] ?? 0);
    $email       = trim($_POST['email'] ?? '');
    $first_name  = trim($_POST['first_name'] ?? '');
    $last_name   = trim($_POST['last_name'] ?? '');
    $is_admin    = (int)($_POST['is_admin'] ?? 0);
    $is_manager  = (int)($_POST['is_manager'] ?? 0);
    $is_employee = (int)($_POST['is_employee'] ?? 0);
    $new_password = $_POST['new_password'] ?? '';

    if (!$user_id)            { $errs['user_id'] = 'User ID required.'; }
    if (!valid_email($email)) { $errs['email'] = 'Valid email is required.'; }

    if (count($errs) <= 0) {
        $user = get_user($user_id);
        if (!$user) { $errs['user_id'] = 'User not found.'; }
        // Task #2980 (#2779 rule): the owner and agent accounts are changed only by the owner.
        elseif (wn_protected_account($user) && !wn_is_owner_session()) {
            $errs['auth'] = 'Only the owner can change this account.';
        }
    }

    if (count($errs) <= 0) {
        // Check email uniqueness (if changed)
        if (strtolower($email) !== strtolower($user['email'])) {
            $existing = get_user_by_email($email);
            if ($existing) { $errs['email'] = 'Email already in use by another account.'; }
        }
    }

    if (count($errs) <= 0) {
        $safe_email = sanitize($email, SQL);
        $sql = "UPDATE user SET email = '$safe_email', is_admin = '$is_admin', is_manager = '$is_manager', is_employee = '$is_employee'";

        if ($new_password && valid_password($new_password)) {
            $hashed = hash_password($new_password);
            $sql .= ", password = '$hashed'";
        }

        $sql .= " WHERE user_id = '$user_id'";
        $r = db_query($sql);

        if ($r && $new_password && valid_password($new_password)) {
            wn_revoke_user_tokens($user_id);   // task #2980: tokens never outlive a password
        }

        if ($r) {
            // Update profile on shard
            prime_shard($user['shard_id']);
            db_query_shard($user['shard_id'], "UPDATE user_profile SET
                first_name = '" . sanitize($first_name, SQL) . "',
                last_name = '" . sanitize($last_name, SQL) . "'
                WHERE user_id = '$user_id'");

            $_SESSION['success'] = 'User updated successfully.';
        } else {
            $_SESSION['error'] = db_error();
        }
    } else {
        $_SESSION['error'] = implode('<br>', $errs);
    }
}

// ─── CRON RUNS (admin read) ──────────────────────────────────────────────────
// cron_log had no reader, so a scheduled job's result (the daily schema audit, the
// account-deletion sweep) could only be seen on the server. Admin session.

if (($action ?? null) == 'listCronRuns') {
    $errs = array();
    if (!$_SESSION['user_id']) { $errs['auth'] = 'Login required.'; }
    if (!has_role('admin'))    { $errs['auth'] = 'Admin access required.'; }
    if (count($errs) <= 0) {
        $limit = min(200, max(1, (int) ($_POST['limit'] ?? 50)));
        $job   = trim((string) ($_POST['job'] ?? ''));
        $rows  = [];
        $r = $job !== ''
            ? db_query_prepared("SELECT job, ran_at, result FROM cron_log WHERE job LIKE ? ORDER BY ran_at DESC LIMIT $limit", ['%' . like_escape($job) . '%'])
            : db_query("SELECT job, ran_at, result FROM cron_log ORDER BY ran_at DESC LIMIT $limit");
        while ($r && ($row = db_fetch($r))) { $rows[] = $row; }
        $data['items'] = $rows;
        $_SESSION['success'] = 'OK';
    } else {
        $_SESSION['error'] = implode('<br>', $errs);
    }
}

// ─── USER DELETION EVENTS (admin read) ───────────────────────────────────────
// Which erased users each child app has purged (gdprFunctions: user_deletion_event).
// Ids and statuses only — the users are gone. Admin session.

if (($action ?? null) == 'listUserDeletionEvents') {
    $errs = array();
    if (!$_SESSION['user_id']) { $errs['auth'] = 'Login required.'; }
    if (!has_role('admin'))    { $errs['auth'] = 'Admin access required.'; }
    if (count($errs) <= 0) {
        $limit = min(200, max(1, (int) ($_POST['limit'] ?? 50)));
        $r = db_query("SELECT event_id, user_id, source, created FROM user_deletion_event ORDER BY event_id DESC LIMIT $limit");
        $items = [];
        while ($r && ($row = db_fetch($r))) { $row['apps'] = []; $items[(int) $row['event_id']] = $row; }
        if ($items) {
            $ids = implode(',', array_keys($items));
            $a = db_query("SELECT event_id, app_slug, status, attempts, last_error, updated FROM user_deletion_event_app WHERE event_id IN ($ids)");
            while ($a && ($row = db_fetch($a))) { $items[(int) $row['event_id']]['apps'][] = $row; }
        }
        $data['items'] = array_values($items);
        $_SESSION['success'] = 'OK';
    } else {
        $_SESSION['error'] = implode('<br>', $errs);
    }
}

// ─── DELETE USER ─────────────────────────────────────────────────────────────

if (($action ?? null) == 'deleteUser') {
    $errs = array();

    if (!$_SESSION['user_id']) { $errs['auth'] = 'Login required.'; }
    if (!has_role('admin'))    { $errs['auth'] = 'Admin access required.'; }

    $user_id = (int)($_POST['user_id'] ?? 0);
    if (!$user_id) { $errs['user_id'] = 'User ID required.'; }

    if (count($errs) <= 0) {
        if ($user_id == $_SESSION['user_id']) {
            $errs['self'] = 'You cannot delete your own account.';
        }
    }

    if (count($errs) <= 0) {
        $user = get_user($user_id);
        if (!$user) { $errs['user_id'] = 'User not found.'; }
        elseif (wn_protected_account($user) && !wn_is_owner_session()) {
            $errs['auth'] = 'Only the owner can delete this account.';   // task #2980
        }
    }

    if (count($errs) <= 0) {
        // Single source of truth for what "delete" means — admin main + admin
        // shard + registered child-app hooks + on-disk homedir/exports.
        // See gdprFunctions.php::delete_user_data and its register_delete_user_data_hook.
        delete_user_data($user_id, 'admin_delete');

        $_SESSION['success'] = 'User deleted successfully.';

        // Plain-form POST from views/user_edit.php would otherwise re-render
        // that view, which then 404s and overwrites this success with
        // "User not found." Redirect to the list instead. AJAX/API callers
        // (script lives under /admin/api/) keep getting JSON unchanged.
        if (strpos($_SERVER['SCRIPT_NAME'] ?? '', '/api/') === false) {
            header('Location: index.php?page=users');
            exit;
        }
    } else {
        $_SESSION['error'] = implode('<br>', $errs);
    }
}

// ─── CONFIRM USER (manual admin confirmation) ───────────────────────────────

if (($action ?? null) == 'confirmUser') {
    $errs = array();

    if (!$_SESSION['user_id']) { $errs['auth'] = 'Login required.'; }
    if (!has_role('admin'))    { $errs['auth'] = 'Admin access required.'; }

    $user_id = (int)($_POST['user_id'] ?? 0);
    if (!$user_id) { $errs['user_id'] = 'User ID required.'; }

    if (count($errs) <= 0) {
        db_query("UPDATE user SET is_confirmed = 1, confirm_hash = NULL WHERE user_id = '$user_id'");
        $_SESSION['success'] = 'User confirmed successfully.';
    } else {
        $_SESSION['error'] = implode('<br>', $errs);
    }
}
