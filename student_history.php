<?php
require_once 'includes/security.php';
require_once 'includes/db_conn.php';
require_once 'includes/helpers.php';
require_once 'includes/status.php';
require_once 'includes/staff.php';
require_login(['Medical Staff', 'Admin']);

$role = $_SESSION['role'];
$is_staff = ($role === 'Medical Staff');
$student_id = (int)($_GET['id'] ?? 0);
$photo_col = has_column($conn, 'users', 'photo_path');
$photo_sel = $photo_col ? "(photo_path IS NOT NULL AND photo_path <> '')" : "0";

$stmt = $conn->prepare(
    "SELECT id, fullname, student_number, email, course, year, clearance_status, $photo_sel AS has_photo
       FROM users WHERE id = ? AND role = 'Student'"
);
$stmt->bind_param('i', $student_id);
$stmt->execute();
$student = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$student) {
    header("Location: student_list.php");
    exit();
}

// ---- Send a reminder to this student ----
if ($is_staff && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_reminder'])) {
    if (!csrf_valid()) {
        staff_flash_set('fa-triangle-exclamation', 'Your session expired. Please try again.');
    } else {
        $msg = 'Reminder from the University Clinic: please submit or fix your pending medical requirements.';
        notify_user($conn, $student_id, $msg, 'Reminder');
        audit_log($conn, 'send_reminder', "student #$student_id");
        staff_flash_set('fa-circle-check', 'Reminder sent to ' . explode(' ', $student['fullname'])[0] . '.');
    }
    header("Location: student_history.php?id=$student_id");
    exit();
}
$flash = staff_flash_get();

// ---- Requirements with this student's submission ----
$stmt = $conn->prepare(
    "SELECT r.req_name, s.id AS sub_id, s.status, s.remarks, s.uploaded_at, s.reviewed_at
       FROM requirements r LEFT JOIN submissions s ON s.document_type = r.req_name AND s.student_id = ?
      WHERE r.is_active = 1 ORDER BY r.id ASC"
);
$stmt->bind_param('i', $student_id);
$stmt->execute();
$reqs = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$history = [];
$hs = @$conn->prepare(
    "SELECT document_type, status, remarks, uploaded_at, reviewed_at FROM submission_history
      WHERE student_id = ? ORDER BY archived_at DESC"
);
if ($hs) {
    $hs->bind_param('i', $student_id);
    $hs->execute();
    $hr = $hs->get_result();
    while ($r = $hr->fetch_assoc()) { $history[$r['document_type']][] = $r; }
    $hs->close();
}

$style_of = ['success' => 'ok', 'warning' => 'wait', 'danger' => 'bad', 'secondary' => 'idle'];
$cleared = ($student['clearance_status'] === 'Cleared');
function fdt($ts) { return $ts ? date('M j, Y g:i A', strtotime($ts)) : ''; }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#137a3a">
    <title>Student record | NEUMed</title>
    <?php include 'includes/pwa_head.php'; ?>
    <script src="js/theme.js"></script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="css/app.css">
</head>
<body class="app">

    <header class="n-sticky">
        <div class="n-topbar">
            <a href="student_list.php" class="n-iconbtn" aria-label="Back to the student list"><i class="fas fa-arrow-left" aria-hidden="true"></i></a>
            <h1 class="title">Student record</h1>
        </div>
    </header>

    <main class="n-page pt-3">

        <section class="n-card p-4 text-center mb-3 rise">
            <div class="d-flex justify-content-center mb-3"><?= avatar_html((int)$student['id'], $student['fullname'], (bool)$student['has_photo'], 84) ?></div>
            <h2 class="fw-bold m-0" style="font-size:1.3rem;"><?= h($student['fullname']) ?></h2>
            <div class="muted small mt-1"><?= h($student['student_number'] ?: 'No student number') ?></div>
            <div class="muted small"><?= h($student['course']) ?> &middot; <?= h($student['year']) ?></div>
            <div class="mt-3"><span class="n-pill <?= $cleared ? 'ok' : 'wait' ?>"><i class="fas <?= $cleared ? 'fa-circle-check' : 'fa-clock' ?>" aria-hidden="true"></i> <?= $cleared ? 'Cleared' : 'Not cleared yet' ?></span></div>
            <div class="small mt-3"><a href="mailto:<?= h($student['email']) ?>" class="n-link"><i class="fas fa-envelope me-1" aria-hidden="true"></i><?= h($student['email']) ?></a></div>

            <?php if ($is_staff && !$cleared): ?>
                <form method="POST" action="student_history.php?id=<?= $student_id ?>" class="mt-3" onsubmit="return confirm('Send this student a reminder?');">
                    <?= csrf_field() ?>
                    <button type="submit" name="send_reminder" class="n-btn n-btn-ghost n-btn-sm"><i class="fas fa-bell" aria-hidden="true"></i> Send a reminder</button>
                </form>
            <?php endif; ?>
        </section>

        <h2 class="n-section-title">Requirements</h2>

        <?php foreach ($reqs as $i => $r):
            $st = $r['status'];
            $ss = $style_of[status_color($st)] ?? 'idle';
            $earlier = $history[$r['req_name']] ?? [];
        ?>
            <div class="n-card mb-3 rise" style="--i: <?= min($i + 1, 6) ?>">
                <div class="n-item">
                    <div class="n-bubble <?= $ss ?>"><i class="fas <?= $st === 'Approved' ? 'fa-check' : ($st ? ($st === 'Pending' ? 'fa-hourglass-half' : 'fa-rotate-right') : 'fa-file-arrow-up') ?>" aria-hidden="true"></i></div>
                    <div class="flex-fill">
                        <div class="title"><?= h($r['req_name']) ?></div>
                        <div class="sub"><?= $r['uploaded_at'] ? 'Uploaded ' . h(fdt($r['uploaded_at'])) : 'Not uploaded yet' ?></div>
                        <span class="n-pill <?= $ss ?>"><?= h(status_label($st)) ?></span>
                    </div>
                    <?php if ($r['sub_id'] && $is_staff): ?><a href="review_document.php?id=<?= (int)$r['sub_id'] ?>" class="n-btn n-btn-ghost n-btn-sm"><?= $st === 'Pending' ? 'Review' : 'Open' ?></a>
                    <?php elseif ($r['sub_id']): ?><a href="view_file.php?id=<?= (int)$r['sub_id'] ?>" target="_blank" rel="noopener" class="n-btn n-btn-ghost n-btn-sm">View</a><?php endif; ?>
                </div>
                <?php if ($st && $st !== 'Pending' && !empty($r['remarks'])): ?><div class="n-note"><strong>Note:</strong> <?= h($r['remarks']) ?></div><?php endif; ?>

                <?php if ($earlier): ?>
                    <details class="n-tl">
                        <summary><i class="fas fa-clock-rotate-left" aria-hidden="true"></i> <?= count($earlier) ?> earlier <?= count($earlier) === 1 ? 'attempt' : 'attempts' ?><i class="fas fa-chevron-down chev" aria-hidden="true"></i></summary>
                        <div class="n-tl-body"><div class="n-tl-earlier" style="margin-top:0; border-top:0; padding-top:0;">
                            <?php foreach ($earlier as $e): ?>
                                <div class="item"><strong>Uploaded <?= h(fdt($e['uploaded_at'])) ?></strong><br>
                                    <?php if (is_resubmit($e['status'])): ?>Sent back<?= !empty($e['remarks']) ? ': ' . h($e['remarks']) : '' ?>
                                    <?php elseif ($e['status'] === 'Pending'): ?>Replaced before it was reviewed
                                    <?php else: ?><?= h(status_label($e['status'])) ?><?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div></div>
                    </details>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>

    </main>

    <?php if ($flash): ?><span data-toast="<?= h($flash[1]) ?>" data-toast-icon="<?= h($flash[0]) ?>" hidden></span><?php endif; ?>

    <?php staff_nav(); ?>
    <script src="js/app.js"></script>
</body>
</html>