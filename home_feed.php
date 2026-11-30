<?php
// Gives the Home page its clinic announcements as JSON, so Home opens instantly. Students only.
require_once 'includes/security.php';
require_once 'includes/db_conn.php';
require_once 'includes/home_data.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'Student' || !enforce_idle_timeout(false)) {
    http_response_code(401);
    echo json_encode(['ok' => false]);
    exit();
}

$items = [];
$stmt = @$conn->prepare(
    "SELECT title, body, created_at FROM announcements
      WHERE is_active = 1 AND (expires_at IS NULL OR expires_at > NOW())
      ORDER BY created_at DESC LIMIT 3"
);
if ($stmt) {
    $stmt->execute();
    $res = $stmt->get_result();
    while ($r = $res->fetch_assoc()) {
        $items[] = ['title' => $r['title'], 'body' => $r['body'], 'ago' => time_ago_text($r['created_at'])];
    }
    $stmt->close();
}

echo json_encode(['ok' => true, 'announcements' => $items]);