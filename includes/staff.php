<?php
// Shared helpers for the Medical Staff pages.
// Include AFTER security.php, db_conn.php and helpers.php.

/** Quick reasons the reviewer can tap when sending a document back. */
const REVIEW_REASONS = [
    'Blurry or hard to read',
    'Part of the document is cut off',
    'Wrong document',
    'Older than 6 months',
    "Missing doctor's signature or stamp",
    'Incomplete information',
];

/** Does this table have this column? (Lets pages keep working before a migration has been run.) */
function has_column(mysqli $conn, string $table, string $col): bool {
    static $cache = [];
    $key = $table . '.' . $col;
    if (!isset($cache[$key])) {
        $t = preg_replace('/[^a-z0-9_]/i', '', $table);
        $r = $conn->query("SHOW COLUMNS FROM `$t` LIKE '" . $conn->real_escape_string($col) . "'");
        $cache[$key] = ($r && $r->num_rows > 0);
    }
    return $cache[$key];
}

/** One-time message shown after a redirect. */
function staff_flash_set(string $icon, string $text): void {
    $_SESSION['flash'] = [$icon, $text];
}
function staff_flash_get(): ?array {
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

/** Recalculate everyone's clearance, at most once every 10 minutes per staff session. */
function staff_sync_clearance(mysqli $conn): void {
    if (empty($_SESSION['clr_sync']) || time() - (int)$_SESSION['clr_sync'] > 600) {
        sync_clearance($conn);
        $_SESSION['clr_sync'] = time();
    }
}

/** A fingerprint of a submission's state. If it changed while a reviewer had the page open, we refuse to overwrite. */
function sub_state(array $s): string {
    return md5(($s['status'] ?? '') . '|' . ($s['uploaded_at'] ?? '') . '|' . ($s['reviewed_at'] ?? ''));
}

/** "Waiting 3 days" + a tone (idle | wait | bad) that gets more urgent over time. */
function waiting_label(?string $ts): array {
    if (!$ts) return ['', 'idle'];
    $secs = max(0, time() - strtotime($ts));
    if ($secs < 3600)  return ['New', 'idle'];
    if ($secs < 86400) return ['Waiting ' . (int)floor($secs / 3600) . ' hr', 'idle'];
    $d = (int)floor($secs / 86400);
    return ['Waiting ' . $d . ($d === 1 ? ' day' : ' days'), $d >= 5 ? 'bad' : ($d >= 3 ? 'wait' : 'idle')];
}

/** Round avatar: the student's photo if they have one, otherwise their initial. */
function avatar_html(int $uid, string $name, bool $has_photo, int $size = 44): string {
    $style = 'width:' . $size . 'px;height:' . $size . 'px;font-size:' . round($size * 0.42) . 'px;';
    if ($has_photo) {
        return '<span class="n-avatar-sm" style="' . $style . '"><img src="view_photo.php?id=' . $uid . '" alt="" loading="lazy"></span>';
    }
    return '<span class="n-avatar-sm" style="' . $style . '" aria-hidden="true">' . h(mb_strtoupper(mb_substr(trim($name), 0, 1))) . '</span>';
}

/** The oldest waiting submission (not counting $exclude). Returns 0 if the queue is empty. */
function next_pending_id(mysqli $conn, int $exclude = 0): int {
    $stmt = $conn->prepare("SELECT id FROM submissions WHERE status = 'Pending' AND id <> ? ORDER BY uploaded_at ASC LIMIT 1");
    $stmt->bind_param('i', $exclude);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return (int)($row['id'] ?? 0);
}

/**
 * Approve or send back ONE document. This is the only place decisions are saved, so the review page and
 * batch approval behave the same: it checks the input, stamps the reviewer and their signature, recalculates
 * the student's clearance, notifies the student (app + email) and writes the audit log.
 *
 * $decision: 'approve' | 'reject'.   $expect: the state fingerprint the reviewer saw (null skips the check).
 * Returns [true, 'message'] or [false, 'why not'].
 */
function decide_submission(mysqli $conn, int $sub_id, string $decision, string $remarks, int $staff_id, ?string $expect = null): array {
    $remarks = trim($remarks);
    if (!in_array($decision, ['approve', 'reject'], true)) {
        return [false, 'Choose Approve or Send back.'];
    }

    $stmt = $conn->prepare("SELECT * FROM submissions WHERE id = ?");
    $stmt->bind_param('i', $sub_id);
    $stmt->execute();
    $sub = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$sub) return [false, 'That record no longer exists.'];

    if ($expect !== null && !hash_equals(sub_state($sub), $expect)) {
        return [false, 'Someone just changed this document. Reload the page to see the latest.'];
    }
    if ($decision === 'reject' && mb_strlen($remarks) < 5) {
        return [false, 'Tell the student what to fix (at least a few words).'];
    }
    if (mb_strlen($remarks) > 500) {
        return [false, 'Please keep the note under 500 characters.'];
    }

    $sig = null;
    if ($decision === 'approve') {
        $stmt = $conn->prepare("SELECT digital_signature FROM users WHERE id = ?");
        $stmt->bind_param('i', $staff_id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $sig = (string)($row['digital_signature'] ?? '');
        if (strpos($sig, 'data:image/') !== 0) {
            return [false, 'Add your digital signature first (Profile, then Update digital signature).'];
        }
    }

    $status = ($decision === 'approve') ? 'Approved' : 'Resubmit Required';
    $note   = ($remarks === '') ? null : $remarks;

    $stmt = $conn->prepare(
        "UPDATE submissions SET status = ?, remarks = ?, staff_signature = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ?"
    );
    $stmt->bind_param('sssii', $status, $note, $sig, $staff_id, $sub_id);
    if (!$stmt->execute()) {
        error_log('decide_submission failed: ' . $stmt->error);
        $stmt->close();
        return [false, "We couldn't save that decision. Please try again."];
    }
    $stmt->close();

    $student_id = (int)$sub['student_id'];
    $doc = $sub['document_type'];

    sync_clearance($conn, $student_id);
    audit_log($conn, $decision === 'approve' ? 'approve_document' : 'send_back_document', "submission #$sub_id ($doc), student #$student_id");

    if ($decision === 'approve') {
        $message = "Your $doc was approved.";
        $stmt = $conn->prepare("SELECT clearance_status FROM users WHERE id = ?");
        $stmt->bind_param('i', $student_id);
        $stmt->execute();
        $cleared = ($stmt->get_result()->fetch_assoc()['clearance_status'] ?? '') === 'Cleared';
        $stmt->close();
        if ($cleared) $message .= " You're now medically cleared!";
    } else {
        $message = "Your $doc needs to be resubmitted. Reason: $note";
    }
    notify_user($conn, $student_id, $message, 'Review');

    return [true, $decision === 'approve' ? 'Approved.' : 'Sent back to the student.'];
}

/** Bottom navigation for the staff and admin pages (also loads the install, accessibility and idle scripts). */
function staff_nav(): void {
    $page = basename($_SERVER['PHP_SELF']);
    if (($_SESSION['role'] ?? '') === 'Admin') {
        $tabs = [
            ['admin_dashboard.php', 'fa-shield-halved', 'Dashboard',    ['admin_dashboard.php', 'admin_settings.php', 'announcements_admin.php', 'deletion_requests.php', 'audit_viewer.php', 'system_maintenance.php', 'compliance_analytics.php', 'feedback_results.php']],
            ['manage_users.php',    'fa-users',         'Users',        ['manage_users.php', 'student_list.php', 'student_history.php']],
            ['policy_management.php', 'fa-file-medical', 'Requirements', ['policy_management.php']],
            ['profile.php',         'fa-user',          'Profile',      ['profile.php', 'feedback.php']],
        ];
    } else {
        $tabs = [
            ['staff_dashboard.php',    'fa-clipboard-list', 'Requests',  ['staff_dashboard.php', 'review_document.php', 'bulk_notifications.php', 'escalation_workflow.php']],
            ['student_list.php',       'fa-users',          'Students',  ['student_list.php', 'student_history.php']],
            ['batch_approval.php',     'fa-layer-group',    'Batch',     ['batch_approval.php']],
            ['emergency_override.php', 'fa-shield-halved',  'Emergency', ['emergency_override.php']],
            ['profile.php',            'fa-user',           'Profile',   ['profile.php', 'update_signature.php', 'feedback.php']],
        ];
    }
    $max = count($tabs) > 4 ? 520 : (count($tabs) > 3 ? 460 : 360);
    echo '<nav class="dock" aria-label="Main navigation" style="grid-template-columns: repeat(' . count($tabs) . ', 1fr); max-width: ' . $max . 'px;">';
    foreach ($tabs as [$href, $icon, $label, $match]) {
        $active = in_array($page, $match, true);
        echo '<a href="' . $href . '" class="' . ($active ? 'active' : '') . '"' . ($active ? ' aria-current="page"' : '') . '>'
           . '<span class="ico"><i class="fas ' . $icon . '" aria-hidden="true"></i></span><span>' . $label . '</span></a>';
    }
    echo '</nav>';
    include __DIR__ . '/app_foot.php';
}