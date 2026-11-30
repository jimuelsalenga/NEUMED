<?php
require_once 'includes/security.php';
require_once 'includes/db_conn.php';
require_once 'includes/helpers.php';
require_login();

$me = (int)$_SESSION['user_id'];
$id = isset($_GET['id']) ? (int)$_GET['id'] : $me;   // students see their own; staff can ask for a student's

$role    = $_SESSION['role'];
$isOwner = ($id === $me);
$isStaff = in_array($role, ['Medical Staff', 'Admin'], true);

if (!$isOwner && !$isStaff) {
    http_response_code(403);
    exit('You do not have permission to view this photo.');
}

$stmt = @$conn->prepare("SELECT photo_path FROM users WHERE id = ?");
if (!$stmt) {
    http_response_code(404);
    exit('No photo.');
}
$stmt->bind_param('i', $id);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$row || empty($row['photo_path'])) {
    http_response_code(404);
    exit('No photo.');
}

// The path must point inside /uploads
$uploadsDir = realpath(__DIR__ . '/uploads');
$full       = realpath(__DIR__ . '/' . $row['photo_path']);
if (!$uploadsDir || !$full || strpos($full, $uploadsDir . DIRECTORY_SEPARATOR) !== 0 || !is_file($full)) {
    http_response_code(404);
    exit('No photo.');
}

$mime = (new finfo(FILEINFO_MIME_TYPE))->file($full);
if (!in_array($mime, ['image/jpeg', 'image/png'], true)) {
    http_response_code(415);
    exit('Unsupported file type.');
}

if (!$isOwner) {
    audit_log($conn, 'view_photo', "profile photo of user #$id");
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($full));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($full);
exit;