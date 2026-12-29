<?php
/**
 * Feedback API Actions
 * Actions: apiListFeedback, apiGetFeedback, apiSubmitFeedback, apiGetFeedbackStats,
 *          apiListChangeRequests, apiGetChangeRequest, apiCreateChangeRequest,
 *          apiUpdateChangeRequest, apiGroupFeedback, apiUpvoteFeedback, apiSetFeedbackType
 * Authenticated via service API key (Bearer token) with scope gating.
 */

// ── List feedback (paginated, filtered) ─────────────────────
if (($action ?? null) == 'apiListFeedback') {
    if (require_api_scope('feedback:read')) {
        $filters = [];
        if (!empty($_POST['feedback_type'])) $filters['feedback_type'] = $_POST['feedback_type'];
        if (!empty($_POST['source_app']))    $filters['source_app']    = $_POST['source_app'];
        if (!empty($_POST['type_source']))   $filters['type_source']   = $_POST['type_source'];
        if (!empty($_POST['status']))        $filters['status']        = $_POST['status'];
        if (!empty($_POST['search']))        $filters['search']        = $_POST['search'];
        if (isset($_POST['user_id']) && $_POST['user_id'] !== '') $filters['user_id'] = $_POST['user_id'];
        if (isset($_POST['change_request_id']) && $_POST['change_request_id'] !== '') $filters['change_request_id'] = $_POST['change_request_id'];
        if (!empty($_POST['page']))          $filters['page']          = $_POST['page'];
        if (!empty($_POST['per_page']))      $filters['per_page']      = $_POST['per_page'];

        $result = get_feedback_entries($filters);
        $data['items']    = $result['items'];
        $data['total']    = $result['total'];
        $data['page']     = $result['page'];
        $data['per_page'] = $result['per_page'];
        $_SESSION['success'] = 'OK';
    }
}

// ── Get single feedback entry ───────────────────────────────
if (($action ?? null) == 'apiGetFeedback') {
    if (require_api_scope('feedback:read')) {
        $fid = intval($_POST['feedback_id'] ?? 0);
        if ($fid <= 0) {
            $_SESSION['error'] = 'feedback_id is required.';
        } else {
            $entry = get_feedback_by_id($fid);
            if ($entry) {
                $data['feedback'] = $entry;
                $_SESSION['success'] = 'OK';
            } else {
                $_SESSION['error'] = 'Feedback not found.';
            }
        }
    }
}

// ── Submit new feedback ─────────────────────────────────────
if (($action ?? null) == 'apiSubmitFeedback') {
    if (require_api_scope('feedback:write')) {
        $errs = [];
        $message = trim($_POST['message'] ?? '');
        $type    = trim($_POST['feedback_type'] ?? 'general');

        if ($message === '') { $errs['message'] = 'message is required.'; }

        if (count($errs) <= 0) {
            $opts = [];
            if (!empty($_POST['source_app']))    $opts['source_app']    = $_POST['source_app'];
            if (!empty($_POST['page_url']))      $opts['page_url']      = $_POST['page_url'];
            if (isset($_POST['user_id']) && $_POST['user_id'] !== '') $opts['user_id'] = intval($_POST['user_id']);
            if (!empty($_POST['user_role']))     $opts['user_role']     = $_POST['user_role'];
            if (!empty($_POST['context_json']))  $opts['context_json']  = $_POST['context_json'];

            // dedupe_key: an importer's own id for this report (e.g. a TestFlight submission). The same
            // key twice returns the first row instead of a second one, so a re-run or a second ops box
            // never doubles the list. Stored in context_json.
            $dedupe = preg_replace('/[^A-Za-z0-9:._-]/', '', (string) ($_POST['dedupe_key'] ?? ''));
            $fid = false; $dup = false;
            if ($dedupe !== '') {
                $ctx = json_decode((string) ($opts['context_json'] ?? ''), true);
                $ctx = is_array($ctx) ? $ctx : [];
                $ctx['dedupe_key'] = $dedupe;
                $opts['context_json'] = json_encode($ctx);
                $like = sanitize('%"dedupe_key":"' . $dedupe . '"%', SQL);
                $hit = db_fetch(db_query("SELECT feedback_id, screenshot_path FROM feedback WHERE context_json LIKE '$like' LIMIT 1"));
                if ($hit) { $fid = (int) $hit['feedback_id']; $dup = true; }
            }
            // screenshot: base64 image (data: URL or bare), same checks and storage as the in-app widget's.
            $shot = (string) ($_POST['screenshot'] ?? '');
            if ($fid === false) {
                if ($shot !== '') $opts['screenshot_b64'] = $shot;
                $fid = submit_feedback($message, $type, $opts);
            } elseif ($shot !== '' && empty($hit['screenshot_path'])) {
                // A repeat that brings the screenshot the first one lacked fills it in.
                $rel = save_feedback_screenshot($fid, $shot);
                if ($rel) db_query("UPDATE feedback SET screenshot_path = '" . sanitize($rel, SQL) . "' WHERE feedback_id = '" . (int) $fid . "'");
            }
            if ($fid !== false) {
                $data['feedback_id'] = $fid;
                $data['duplicate'] = $dup ? 1 : 0;
                $row = db_fetch(db_query("SELECT screenshot_path FROM feedback WHERE feedback_id = '" . (int) $fid . "'"));
                $data['screenshot_saved'] = !empty($row['screenshot_path']) ? 1 : 0;
                $_SESSION['success'] = $dup ? 'Already submitted.' : 'Feedback submitted.';
            } else {
                $_SESSION['error'] = 'Failed to submit feedback.';
            }
        } else {
            $_SESSION['error'] = implode(' ', $errs);
        }
    }
}

// ── Get feedback stats ──────────────────────────────────────
if (($action ?? null) == 'apiGetFeedbackStats') {
    if (require_api_scope('feedback:read')) {
        $data['stats']       = get_feedback_stats();
        $data['source_apps'] = get_feedback_source_apps();
        $_SESSION['success'] = 'OK';
    }
}

// ── List change requests ────────────────────────────────────
if (($action ?? null) == 'apiListChangeRequests') {
    if (require_api_scope('feedback:read')) {
        $filters = [];
        if (!empty($_POST['status']))       $filters['status']       = $_POST['status'];
        if (!empty($_POST['request_type'])) $filters['request_type'] = $_POST['request_type'];
        if (!empty($_POST['priority']))     $filters['priority']     = $_POST['priority'];
        if (!empty($_POST['source_app']))   $filters['source_app']   = $_POST['source_app'];
        if (!empty($_POST['search']))       $filters['search']       = $_POST['search'];
        if (!empty($_POST['page']))         $filters['page']         = $_POST['page'];
        if (!empty($_POST['per_page']))     $filters['per_page']     = $_POST['per_page'];

        $result = get_change_requests($filters);
        $data['items']    = $result['items'];
        $data['total']    = $result['total'];
        $data['page']     = $result['page'];
        $data['per_page'] = $result['per_page'];
        $_SESSION['success'] = 'OK';
    }
}

// ── Get single change request with grouped feedback ─────────
if (($action ?? null) == 'apiGetChangeRequest') {
    if (require_api_scope('feedback:read')) {
        $crid = intval($_POST['change_request_id'] ?? 0);
        if ($crid <= 0) {
            $_SESSION['error'] = 'change_request_id is required.';
        } else {
            $cr = get_change_request_detail($crid);
            if ($cr) {
                $data['change_request'] = $cr;
                $_SESSION['success'] = 'OK';
            } else {
                $_SESSION['error'] = 'Change request not found.';
            }
        }
    }
}

// ── Create change request ───────────────────────────────────
if (($action ?? null) == 'apiCreateChangeRequest') {
    if (require_api_scope('feedback:admin')) {
        $errs = [];
        $title       = trim($_POST['title'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $type        = trim($_POST['request_type'] ?? '');

        if ($title === '') { $errs['title'] = 'title is required.'; }
        if (!in_array($type, ['change', 'addition'])) { $errs['type'] = 'request_type must be change or addition.'; }

        if (count($errs) <= 0) {
            $opts = [];
            if (!empty($_POST['priority']))    $opts['priority']    = $_POST['priority'];
            if (!empty($_POST['source_app']))  $opts['source_app']  = $_POST['source_app'];
            if (!empty($_POST['assigned_to'])) $opts['assigned_to'] = intval($_POST['assigned_to']);

            // For API calls, use 0 as created_by (system/API)
            $created_by = intval($_POST['created_by'] ?? 0);

            $crid = create_change_request($title, $description, $type, $created_by, $opts);
            if ($crid !== false) {
                $data['change_request_id'] = $crid;
                $_SESSION['success'] = 'Change request created.';
            } else {
                $_SESSION['error'] = 'Failed to create change request.';
            }
        } else {
            $_SESSION['error'] = implode(' ', $errs);
        }
    }
}

// ── Update change request ───────────────────────────────────
if (($action ?? null) == 'apiUpdateChangeRequest') {
    if (require_api_scope('feedback:admin')) {
        $crid = intval($_POST['change_request_id'] ?? 0);
        if ($crid <= 0) {
            $_SESSION['error'] = 'change_request_id is required.';
        } else {
            $fields = [];
            if (isset($_POST['title']))        $fields['title']        = $_POST['title'];
            if (isset($_POST['description']))  $fields['description']  = $_POST['description'];
            if (isset($_POST['status']))       $fields['status']       = $_POST['status'];
            if (isset($_POST['priority']))     $fields['priority']     = $_POST['priority'];
            if (isset($_POST['assigned_to']))  $fields['assigned_to']  = $_POST['assigned_to'];
            if (isset($_POST['request_type'])) $fields['request_type'] = $_POST['request_type'];
            if (isset($_POST['source_app']))   $fields['source_app']   = $_POST['source_app'];

            if (empty($fields)) {
                $_SESSION['error'] = 'No fields to update.';
            } elseif (update_change_request($crid, $fields)) {
                $_SESSION['success'] = 'Change request updated.';
            } else {
                $_SESSION['error'] = 'Failed to update change request.';
            }
        }
    }
}

// ── Group feedback with change request ──────────────────────
if (($action ?? null) == 'apiGroupFeedback') {
    if (require_api_scope('feedback:admin')) {
        $fid  = intval($_POST['feedback_id'] ?? 0);
        $crid = intval($_POST['change_request_id'] ?? 0);

        if ($fid <= 0 || $crid <= 0) {
            $_SESSION['error'] = 'feedback_id and change_request_id are required.';
        } elseif (group_feedback_with_request($fid, $crid)) {
            $_SESSION['success'] = 'Feedback grouped with change request.';
        } else {
            $_SESSION['error'] = 'Failed to group feedback.';
        }
    }
}

// ── Bulk update change requests ─────────────────────────────
// Accepts a JSON array of change_request_ids and applies the same status
// (and optionally description) to all of them in one DB round-trip.
// Designed for cleanup operations (bulk reject, bulk complete, etc.)
// that would otherwise require N individual apiUpdateChangeRequest calls.
if (($action ?? null) == 'apiBulkUpdateChangeRequests') {
    if (require_api_scope('feedback:admin')) {
        $errs = [];
        $ids_raw = $_POST['change_request_ids'] ?? '';
        $status  = trim($_POST['status'] ?? '');
        $desc    = isset($_POST['description']) ? trim($_POST['description']) : null;

        $ids = json_decode($ids_raw, true);
        if (!is_array($ids) || empty($ids)) {
            $errs['ids'] = 'change_request_ids must be a JSON array of integers.';
        } else {
            $ids = array_values(array_filter(array_map('intval', $ids)));
            if (empty($ids)) $errs['ids'] = 'No valid IDs after parsing.';
            if (count($ids) > 500) $errs['ids'] = 'Max 500 IDs per call.';
        }

        $valid_statuses = ['proposed','approved','in_progress','completed','paused','rejected'];
        if (!in_array($status, $valid_statuses)) {
            $errs['status'] = 'status must be one of: ' . implode(', ', $valid_statuses);
        }

        if (count($errs) <= 0) {
            $s_status = sanitize($status, SQL);
            $placeholders = implode(',', array_fill(0, count($ids), '?'));

            // Build SET clause
            $set_parts = ["status = '$s_status'"];
            if ($status === 'completed') {
                $set_parts[] = "completed_at = NOW()";
            } elseif ($status !== 'completed') {
                $set_parts[] = "completed_at = NULL";
            }
            if ($desc !== null) {
                $s_desc = sanitize($desc, SQL);
                $set_parts[] = "description = '$s_desc'";
            }
            $set_sql = implode(', ', $set_parts);

            $r = db_query_prepared(
                "UPDATE change_request SET $set_sql WHERE change_request_id IN ($placeholders)",
                $ids
            );

            $affected = $r ? $r->rowCount() : 0;

            // Same feedback cascade as update_change_request(). This is the path
            // the control plane's CR sync uses, so without it shipped feedback sat on 'grouped'.
            if ($r) {
                if ($status === 'completed') {
                    $fb_from = "'grouped','new','reviewed'";
                    $fb_to   = 'resolved';
                } elseif ($status === 'rejected') {
                    $fb_from = "'grouped','new','reviewed'";
                    $fb_to   = 'dismissed';
                } else {
                    $fb_from = "'resolved','dismissed'";
                    $fb_to   = 'grouped';
                }
                db_query_prepared(
                    "UPDATE feedback SET status = '$fb_to'
                     WHERE change_request_id IN ($placeholders) AND status IN ($fb_from)",
                    $ids
                );
            }

            $_SESSION['success'] = "Bulk-updated {$affected} change request(s) to status '{$status}'.";
            $data['updated']   = $affected;
            $data['requested'] = count($ids);
        } else {
            $_SESSION['error'] = implode(' ', $errs);
        }
    }
}

// ── Bulk cascade feedback status from their change-request ──
//
// One-shot reconciliation: for every CR that's already in a terminal
// status (completed / rejected), flip the linked feedback rows to the
// matching feedback state. Used to back-fill rows linked BEFORE the
// update_change_request cascade landed (493386b).
//
// CR completed → feedback 'resolved'
// CR rejected  → feedback 'dismissed'
// Only touches feedback.status in {'grouped','new','reviewed'} so we
// don't clobber rows that were manually reclassified.
//
// Idempotent — re-runs are no-ops once a row is already resolved/dismissed.
if (($action ?? null) == 'apiBulkCascadeFeedbackFromCR') {
    if (require_api_scope('feedback:admin')) {
        $r1 = db_query(
            "UPDATE feedback f
             JOIN change_request cr ON cr.change_request_id = f.change_request_id
             SET f.status = 'resolved'
             WHERE cr.status = 'completed'
               AND f.status IN ('grouped','new','reviewed')"
        );
        $resolved = $r1 ? $r1->rowCount() : 0;

        $r2 = db_query(
            "UPDATE feedback f
             JOIN change_request cr ON cr.change_request_id = f.change_request_id
             SET f.status = 'dismissed'
             WHERE cr.status = 'rejected'
               AND f.status IN ('grouped','new','reviewed')"
        );
        $dismissed = $r2 ? $r2->rowCount() : 0;

        $_SESSION['success'] = "Cascaded CR status: {$resolved} feedback resolved, {$dismissed} dismissed.";
        $data['resolved']  = $resolved;
        $data['dismissed'] = $dismissed;
    }
}

// ── Mark feedback shipped (reconcile-on-ship) ───────────────
//
// The control plane's reconcile-on-ship pass (feedback pipeline) calls
// this when an EARLIER piece of feedback is judged to ask for the same thing a
// now-shipped change request delivered. One atomic remote step: link the
// feedback to the shipped CR, flip it to 'resolved', and notify the submitter
// that something they asked for just shipped — "You shipped this". Generic:
// every monitored app's feedback author gets the credit notification for free.
//
// Never closes feedback without a link — change_request_id is required and the
// CR must exist and be completed (a low-confidence match is parked in the control
// plane's owner queue instead, and never reaches here).
if (($action ?? null) == 'apiMarkFeedbackShipped') {
    if (require_api_scope('feedback:admin')) {
        $errs = [];
        $fid  = intval($_POST['feedback_id'] ?? 0);
        $crid = intval($_POST['change_request_id'] ?? 0);
        if ($fid <= 0)  { $errs['feedback_id'] = 'feedback_id is required.'; }
        if ($crid <= 0) { $errs['change_request_id'] = 'change_request_id is required (feedback is never closed without a link).'; }

        $feedback = $fid > 0 ? get_feedback_by_id($fid) : null;
        $cr = $crid > 0 ? db_fetch(db_query("SELECT change_request_id, title, status, source_app
                                             FROM change_request WHERE change_request_id = '$crid'")) : null;
        if (count($errs) <= 0 && !$feedback) { $errs['feedback'] = 'Feedback not found.'; }
        if (count($errs) <= 0 && !$cr)       { $errs['cr'] = 'Change request not found.'; }
        if (count($errs) <= 0 && $cr['status'] !== 'completed') {
            $errs['status'] = 'Change request is not completed — nothing shipped to credit.';
        }

        if (count($errs) <= 0) {
            // Link (sets status='grouped', enriches CR, notifies "being acted on")
            // only when not already pointed at this CR, then flip to resolved.
            if ((int) ($feedback['change_request_id'] ?? 0) !== $crid) {
                group_feedback_with_request($fid, $crid);
            }
            $already_resolved = ($feedback['status'] ?? '') === 'resolved';
            db_query("UPDATE feedback SET status = 'resolved', change_request_id = '$crid' WHERE feedback_id = '$fid'");

            // "You shipped this" — credit notification to the submitter.
            if (!$already_resolved && !empty($feedback['user_id'])) {
                _notify_feedback_user((int) $feedback['user_id'], 'feedback_update',
                    wn_t('core.alert.shipped_title', 'Something you asked for just shipped', [], wn_user_locale($feedback['user_id'])),
                    wn_t('core.alert.shipped_body', 'Feedback you sent has been delivered in: "{title}". Thanks for helping improve the platform!', ['title' => $cr['title'] ?? 'a change request'], wn_user_locale($feedback['user_id'])),
                    // Same CR row as "being acted on"/"completed": one notification per item (task #2502).
                    ['source_app' => $feedback['source_app'] ?? ($cr['source_app'] ?? null), 'thread' => $cr['title'] ?? '']
                );
            }

            $data['feedback_id']       = $fid;
            $data['change_request_id'] = $crid;
            $data['user_id']           = (int) ($feedback['user_id'] ?? 0);
            $data['source_app']        = $feedback['source_app'] ?? null;
            $data['notified']          = (!$already_resolved && !empty($feedback['user_id']));
            $_SESSION['success'] = 'Feedback marked shipped.';
        } else {
            $_SESSION['error'] = implode(' ', $errs);
        }
    }
}

// ── Correct a feedback entry's type ─────────────────────────
// feedback_id, feedback_type (bug|suggestion|general), source (ai|admin, default ai), note (the reason).
// The ops server's classifier reads entries still type_source=user (apiListFeedback type_source=user)
// and sends one call each. An admin-set type is never overridden by source=ai.
if (($action ?? null) == 'apiSetFeedbackType') {
    if (require_api_scope('feedback:admin')) {
        [$ok, $msg, $changed] = set_feedback_type($_POST['feedback_id'] ?? 0, trim((string) ($_POST['feedback_type'] ?? '')),
                                                  trim((string) ($_POST['source'] ?? 'ai')), (string) ($_POST['note'] ?? ''));
        if ($ok) {
            $data['feedback_id'] = intval($_POST['feedback_id'] ?? 0);
            $data['changed']     = $changed;
            $_SESSION['success'] = $msg;
        } else {
            $_SESSION['error'] = $msg;
        }
    }
}

// ── Upvote feedback ─────────────────────────────────────────
if (($action ?? null) == 'apiUpvoteFeedback') {
    if (require_api_scope('feedback:write')) {
        $fid = intval($_POST['feedback_id'] ?? 0);
        $uid = intval($_POST['user_id'] ?? 0);

        if ($fid <= 0) {
            $_SESSION['error'] = 'feedback_id is required.';
        } else {
            if ($uid <= 0) $uid = 0; // API-created upvote
            $result = upvote_feedback($fid, $uid);
            $data['upvoted'] = $result['upvoted'];
            $data['upvotes'] = $result['upvotes'];
            $_SESSION['success'] = $result['upvoted'] ? 'Upvoted.' : 'Upvote removed.';
        }
    }
}

// ── Who may be thanked by first name (task #2725) ───────────
// emails: JSON array. Answers only for those addresses, with the current decision.
// email_hashes: JSON array of sha256 of the lowercased address → by_hash, only those allowed now.
if (($action ?? null) == 'apiGetThanksConsents') {
    if (require_api_scope('feedback:read')) {
        $emails = json_decode((string) ($_POST['emails'] ?? '[]'), true);
        $people = [];
        foreach (array_slice(is_array($emails) ? $emails : [], 0, 500) as $e) {
            $row = wn_thanks_get($e);
            $people[strtolower(trim((string) $e))] = ['allowed' => (bool) ($row && (int) $row['allowed'] === 1),
                'first_name' => ($row && (int) $row['allowed'] === 1) ? (string) $row['first_name'] : ''];
        }
        $data['people'] = $people;
        $hashes = json_decode((string) ($_POST['email_hashes'] ?? '[]'), true);
        $data['by_hash'] = (object) wn_thanks_allowed_by_hash(array_slice(is_array($hashes) ? $hashes : [], 0, 500));
    }
}
