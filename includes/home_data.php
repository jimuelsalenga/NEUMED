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

/** Save one setting (creates it if it doesn't exist yet). Needs migration_06.sql. */
function app_setting_set(mysqli $conn, string $key, string $value): bool {
    $stmt = @$conn->prepare(
        "INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
    );
    if (!$stmt) return false;
    $stmt->bind_param('ss', $key, $value);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}

/** Clinic details for students: the defaults in includes/clinic_config.php, replaced by anything the Admin saved. */
function clinic_info(mysqli $conn): array {
    $c = require __DIR__ . '/clinic_config.php';

    $map = ['name' => 'clinic_name', 'location' => 'clinic_location', 'hours_text' => 'clinic_hours_text',
            'open_time' => 'clinic_open_time', 'close_time' => 'clinic_close_time'];
    foreach ($map as $field => $key) {
        $v = trim(app_setting($conn, $key, ''));
        if ($v !== '') $c[$field] = $v;
    }

    $days = trim(app_setting($conn, 'clinic_open_days', ''));
    if ($days !== '') {
        $c['open_days'] = array_values(array_filter(array_map('intval', explode(',', $days)), function ($d) { return $d >= 1 && $d <= 7; }));
    }

    $bring = trim(app_setting($conn, 'clinic_bring', ''));
    if ($bring !== '') {
        $lines = array_map('trim', preg_split('/\r\n|\r|\n/', $bring));
        $c['bring'] = array_values(array_filter($lines, function ($l) { return $l !== ''; }));
    }

    $c['note'] = app_setting($conn, 'clinic_note', $c['note'] ?? '');
    return $c;
}

/** Contact details shown on Help and in the Privacy Policy. */
function site_contact(mysqli $conn): array {
    $support_email = trim(app_setting($conn, 'support_email', ''));
    $support_hours = trim(app_setting($conn, 'support_hours', ''));
    $dpo_email     = trim(app_setting($conn, 'dpo_email', ''));
    return [
        'support_email' => $support_email !== '' ? $support_email : 'clinic@neu.edu.ph',
        'support_hours' => $support_hours !== '' ? $support_hours : '8 AM - 5 PM',
        'dpo_email'     => $dpo_email !== '' ? $dpo_email : 'privacy@neu.edu.ph',
        'dpo_phone'     => trim(app_setting($conn, 'dpo_phone', '')),
    ];
}