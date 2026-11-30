<?php
// Shared logic used by the student, staff, officer and admin pages.
// Include AFTER security.php and db_conn.php.

/**
 * Recalculate users.clearance_status from the real data.
 * A student is "Cleared" only when EVERY active requirement has an Approved submission.
 * Pass a student id to update one student, or nothing to update everyone.
 */
function sync_clearance(mysqli $conn, ?int $student_id = null): void {
    $sql = "UPDATE users u
               SET u.clearance_status = CASE
                   WHEN (SELECT COUNT(*) FROM requirements r WHERE r.is_active = 1) > 0
                    AND (SELECT COUNT(*) FROM requirements r
                          WHERE r.is_active = 1
                            AND EXISTS (SELECT 1 FROM submissions s
                                         WHERE s.student_id = u.id
                                           AND s.document_type = r.req_name
                                           AND s.status = 'Approved'))
                      = (SELECT COUNT(*) FROM requirements r WHERE r.is_active = 1)
                   THEN 'Cleared' ELSE 'Not Cleared' END
             WHERE u.role = 'Student'";

    if ($student_id === null) {
        $conn->query($sql);
        return;
    }
    $stmt = $conn->prepare($sql . " AND u.id = ?");
    $stmt->bind_param('i', $student_id);
    $stmt->execute();
    $stmt->close();
}

/** Cleared % per program + year. Returns rows: label, total, cleared, pct */
function compliance_heatmap(mysqli $conn): array {
    $res = $conn->query(
        "SELECT COALESCE(NULLIF(u.course, ''), 'No program') AS program,
                COALESCE(NULLIF(u.year, ''), '') AS year_level,
                COUNT(*) AS total,
                SUM(u.clearance_status = 'Cleared') AS cleared
           FROM users u
          WHERE u.role = 'Student'
          GROUP BY u.course, u.year
          ORDER BY program, year_level"
    );
    $rows = [];
    while ($r = $res->fetch_assoc()) {
        $total   = (int)$r['total'];
        $cleared = (int)$r['cleared'];
        $rows[] = [
            'label'   => $r['program'] . ($r['year_level'] !== '' ? ' - ' . $r['year_level'] : ''),
            'total'   => $total,
            'cleared' => $cleared,
            'pct'     => $total > 0 ? (int)round($cleared / $total * 100) : 0,
        ];
    }
    return $rows;
}

/** Record who did what (needed because this app handles medical records). */
function audit_log(mysqli $conn, string $action, string $details = ''): void {
    $uid = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
    $ip  = $_SERVER['REMOTE_ADDR'] ?? null;
    $stmt = @$conn->prepare("INSERT INTO audit_log (user_id, action, details, ip_address) VALUES (?, ?, ?, ?)");
    if (!$stmt) return; // audit_log table not created yet (run migration_02.sql)
    $details = mb_substr($details, 0, 255);
    $stmt->bind_param('isss', $uid, $action, $details, $ip);
    @$stmt->execute();
    $stmt->close();
}

/* ------------------------------------------------------------------
   Emails
   ------------------------------------------------------------------ */

/**
 * Email one user. Does nothing (returns false) if mail isn't set up, the user turned
 * emails off ($respectPrefs), or their address isn't verified yet.
 */
function send_notice_email(mysqli $conn, int $user_id, string $subject, string $heading, string $message,
                           string $path = '', string $button = '', bool $respectPrefs = true): bool {
    $stmt = @$conn->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
    if (!$stmt) return false;
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $u = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$u || empty($u['email'])) return false;
    if ($respectPrefs && (int)($u['email_notifications'] ?? 1) !== 1) return false;
    if ((int)($u['email_verified'] ?? 1) !== 1) return false;

    require_once __DIR__ . '/mailer.php';
    $first = htmlspecialchars(explode(' ', trim($u['fullname']))[0], ENT_QUOTES, 'UTF-8');
    $body  = "<p>Hi <b>$first</b>,</p><p>" . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . "</p>";
    $url   = $path !== '' ? app_url($path) : null;
    $foot  = $respectPrefs ? 'You can turn these emails off in Profile.' : '';

    return send_mail($u['email'], $u['fullname'], $subject, email_shell($heading, $body, $url, $button, $foot));
}

/** Add one in-app notification. Review decisions are also emailed (if the student allows it). */
function notify_user(mysqli $conn, int $user_id, string $message, string $type = 'Info'): bool {
    $stmt = $conn->prepare("INSERT INTO notifications (user_id, message, type) VALUES (?, ?, ?)");
    if (!$stmt) return false;
    $stmt->bind_param('iss', $user_id, $message, $type);
    $ok = $stmt->execute();
    $stmt->close();

    if ($ok && $type === 'Review') {
        // The email only says what happened. The reviewer's note stays inside the app.
        $short = trim(preg_split('/\s*Reason:/', $message)[0]);
        send_notice_email($conn, $user_id, 'An update on your medical document', 'Document update',
                          $short . ' Open NEUMed for the details.', 'student_dashboard.php', 'Open NEUMed');
    }
    return $ok;
}

/** Makes a one-time email verification link token (valid 24 hours). Returns null if asked too often. */
function create_email_verification(mysqli $conn, int $user_id): ?string {
    $stmt = @$conn->prepare(
        "SELECT COUNT(*) AS c FROM email_verifications WHERE user_id = ? AND created_at > (NOW() - INTERVAL 15 MINUTE)"
    );
    if (!$stmt) return null; // migration_05.sql not run yet
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $recent = (int)$stmt->get_result()->fetch_assoc()['c'];
    $stmt->close();
    if ($recent >= 3) return null;

    $token = bin2hex(random_bytes(32));
    $hash  = hash('sha256', $token); // only the hash is saved
    $stmt = $conn->prepare(
        "INSERT INTO email_verifications (user_id, token_hash, expires_at)
         VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 24 HOUR))"
    );
    $stmt->bind_param('is', $user_id, $hash);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok ? $token : null;
}

/** Emails the "verify your email" link. */
function send_verification_email(mysqli $conn, int $user_id): bool {
    $stmt = $conn->prepare("SELECT email, fullname FROM users WHERE id = ? LIMIT 1");
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $u = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$u) return false;

    $token = create_email_verification($conn, $user_id);
    if (!$token) return false;

    require_once __DIR__ . '/mailer.php';
    $first = htmlspecialchars(explode(' ', trim($u['fullname']))[0], ENT_QUOTES, 'UTF-8');
    $body  = "<p>Hi <b>$first</b>,</p><p>Welcome to NEUMed! Tap the button to confirm your email and activate your account. This link works for 24 hours.</p>";

    return send_mail(
        $u['email'], $u['fullname'], 'Verify your NEUMed email',
        email_shell('Verify your email', $body, app_url('verify_email.php?token=' . $token), 'Verify my email',
                    "Didn't create an account? You can ignore this email.")
    );
}