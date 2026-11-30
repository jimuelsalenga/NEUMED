<?php
// Small helpers for the student Home page. Include AFTER security.php and db_conn.php.

/** Read one setting from app_settings. Returns $default if the table or key doesn't exist yet. */
function app_setting(mysqli $conn, string $key, string $default = ''): string {
    $stmt = @$conn->prepare("SELECT setting_value FROM app_settings WHERE setting_key = ? LIMIT 1");
    if (!$stmt) return $default;
    $stmt->bind_param('s', $key);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ? (string)$row['setting_value'] : $default;
}

/** Deadline card data, or null when no deadline is set. tone: ok | wait | bad */
function deadline_info(mysqli $conn): ?array {
    $value = trim(app_setting($conn, 'clearance_deadline', ''));
    if ($value === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) return null;

    $today = new DateTime('today');
    $due   = new DateTime($value);
    $days  = (int)$today->diff($due)->format('%r%a');

    return [
        'date' => $due->format('F j, Y'),
        'days' => $days,
        'tone' => $days < 0 ? 'bad' : ($days <= 14 ? 'wait' : 'ok'),
    ];
}

/** Is the clinic open right now (Philippine time)? Uses includes/clinic_config.php. */
function clinic_open_now(array $c): bool {
    $now = new DateTime('now', new DateTimeZone('Asia/Manila'));
    if (!in_array((int)$now->format('N'), $c['open_days'] ?? [], true)) return false;
    $t = $now->format('H:i');
    return $t >= ($c['open_time'] ?? '08:00') && $t < ($c['close_time'] ?? '17:00');
}

/** How long an approved document counts. Returns null when there's no rule for it. */
function validity_info(?int $months, ?string $approved_at): ?array {
    if (!$months || !$approved_at) return null;
    $until = strtotime("+$months months", strtotime($approved_at));
    return [
        'months' => $months,
        'until'  => date('M j, Y', $until),
        'days'   => (int)ceil(($until - time()) / 86400),
    ];
}

/** "5 min ago", "2 days ago", or a date for older ones */
function time_ago_text(string $ts): string {
    $diff = time() - strtotime($ts);
    if ($diff < 60)     return 'Just now';
    if ($diff < 3600)   return floor($diff / 60) . ' min ago';
    if ($diff < 86400)  return floor($diff / 3600) . ' hr ago';
    if ($diff < 604800) { $d = (int)floor($diff / 86400); return $d . ($d === 1 ? ' day' : ' days') . ' ago'; }
    return date('M j, Y', strtotime($ts));
}