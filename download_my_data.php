<?php
// Gives a student a copy of their own data. Needs the password again, because phones get borrowed.
require_once 'includes/security.php';
require_once 'includes/db_conn.php';
require_once 'includes/helpers.php';
require_login(['Student']);

$user_id = (int)$_SESSION['user_id'];

function back_with(string $icon, string $text): void {
    $_SESSION['flash'] = [$icon, $text];
    header("Location: privacy_center.php");
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: privacy_center.php");
    exit();
}
if (!csrf_valid()) {
    back_with('fa-triangle-exclamation', 'Your session expired. Please try again.');
}
if (($_SESSION['priv_lock'] ?? 0) > time()) {
    back_with('fa-triangle-exclamation', 'Too many wrong passwords. Please wait a few minutes.');
}

$stmt = $conn->prepare("SELECT * FROM users WHERE id = ?");
$stmt->bind_param('i', $user_id);
$stmt->execute();
$u = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$u) {
    header("Location: logout.php");
    exit();
}

if (!password_matches($u['password'], $_POST['password'] ?? '')) {
    $_SESSION['priv_fails'] = ($_SESSION['priv_fails'] ?? 0) + 1;
    if ($_SESSION['priv_fails'] >= 5) { $_SESSION['priv_lock'] = time() + 300; $_SESSION['priv_fails'] = 0; }
    back_with('fa-triangle-exclamation', 'That password is not correct.');
}
unset($_SESSION['priv_fails']);

// ---- Collect the data (never the password or the signature image) ----
$profile = [];
foreach (['fullname', 'student_number', 'email', 'course', 'year', 'clearance_status', 'created_at', 'consent_at', 'email_verified', 'email_notifications'] as $k) {
    if (array_key_exists($k, $u)) $profile[$k] = $u[$k];
}

$subs = [];
$stmt = $conn->prepare("SELECT * FROM submissions WHERE student_id = ? ORDER BY uploaded_at ASC");
$stmt->bind_param('i', $user_id);
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) {
    $subs[] = $row;
}
$stmt->close();

$submissions = [];
foreach ($subs as $s) {
    $submissions[] = [
        'document_type' => $s['document_type'],
        'status'        => $s['status'],
        'reviewer_note' => $s['remarks'],
        'uploaded_at'   => $s['uploaded_at'],
        'reviewed_at'   => $s['reviewed_at'] ?? null,
    ];
}

$notifications = [];
$stmt = $conn->prepare("SELECT message, type, is_read, created_at FROM notifications WHERE user_id = ? ORDER BY created_at ASC");
$stmt->bind_param('i', $user_id);
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) {
    $notifications[] = $row;
}
$stmt->close();

$flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
$stamp = date('F j, Y g:i A');

audit_log($conn, 'export_data', 'student downloaded their own data');

header('Cache-Control: no-store');

// ---- Zip with the documents, when PHP's zip support is on (it is in XAMPP) ----
if (class_exists('ZipArchive')) {
    $tmp = tempnam(sys_get_temp_dir(), 'neumed');
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
        $zip->addFromString('README.txt',
            "NEUMed - a copy of your data\r\nCreated: $stamp\r\n\r\n" .
            "profile.json        your account details\r\n" .
            "submissions.json    your document records and the reviewer's notes\r\n" .
            "notifications.json  the messages you received\r\n" .
            "documents/          the files you uploaded\r\n");
        $zip->addFromString('profile.json', json_encode($profile, $flags));
        $zip->addFromString('submissions.json', json_encode($submissions, $flags));
        $zip->addFromString('notifications.json', json_encode($notifications, $flags));

        $uploads = realpath(__DIR__ . '/uploads');
        foreach ($subs as $s) {
            $real = realpath(__DIR__ . '/' . $s['file_path']);
            if ($real && $uploads && strpos($real, $uploads . DIRECTORY_SEPARATOR) === 0 && is_file($real)) {
                $name = preg_replace('/[^A-Za-z0-9]+/', '_', $s['document_type']) . '.' . pathinfo($real, PATHINFO_EXTENSION);
                $zip->addFile($real, 'documents/' . $name);
            }
        }
        // Profile photo
        if (!empty($u['photo_path'])) {
            $pReal = realpath(__DIR__ . '/' . $u['photo_path']);
            if ($pReal && $uploads && strpos($pReal, $uploads . DIRECTORY_SEPARATOR) === 0 && is_file($pReal)) {
                $zip->addFile($pReal, 'profile-photo.jpg');
            }
        }
        $zip->close();

        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="neumed-my-data.zip"');
        header('Content-Length: ' . filesize($tmp));
        readfile($tmp);
        @unlink($tmp);
        exit();
    }
    @unlink($tmp);
}

// ---- Fallback: one JSON file (no documents) ----
header('Content-Type: application/json; charset=utf-8');
header('Content-Disposition: attachment; filename="neumed-my-data.json"');
echo json_encode([
    'created'       => $stamp,
    'profile'       => $profile,
    'submissions'   => $submissions,
    'notifications' => $notifications,
], $flags);