<?php
require_once 'includes/security.php';
require_once 'includes/db_conn.php';
require_once 'includes/helpers.php';
require_once 'includes/status.php';
require_once 'includes/staff.php';
require_login(['Medical Staff']);

$me = (int)$_SESSION['user_id'];
$id = (int)($_GET['id'] ?? 0);
if ($id < 1) {
    header("Location: staff_dashboard.php");
    exit();
}

$photo_col = has_column($conn, 'users', 'photo_path');
$photo_sel = $photo_col ? "(u.photo_path IS NOT NULL AND u.photo_path <> '')" : "0";

function load_submission(mysqli $conn, int $id, string $photo_sel): ?array {
    $stmt = $conn->prepare(
        "SELECT s.*, u.id AS uid, u.fullname, u.student_number, u.course, u.year, $photo_sel AS has_photo
           FROM submissions s JOIN users u ON u.id = s.student_id
          WHERE s.id = ? AND u.role = 'Student'"
    );
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

$data = load_submission($conn, $id, $photo_sel);
if (!$data) {
    staff_flash_set('fa-triangle-exclamation', 'That document was not found.');
    header("Location: staff_dashboard.php");
    exit();
}

// ---- Save a decision ----
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['decide'])) {
    if (!csrf_valid()) {
        $error = 'Your session expired. Please try again.';
    } else {
        [$ok, $msg] = decide_submission($conn, $id, $_POST['decision'] ?? '', $_POST['remarks'] ?? '', $me, $_POST['state'] ?? '');
        if ($ok) {
            staff_flash_set('fa-circle-check', $msg . ' ' . $data['fullname'] . ' was notified.');
            $next = next_pending_id($conn, $id);
            header("Location: " . ($next ? "review_document.php?id=$next" : "staff_dashboard.php"));
            exit();
        }
        $error = $msg;
        $data = load_submission($conn, $id, $photo_sel) ?: $data;   // show the latest state
    }
}
$flash = staff_flash_get();

// ---- Staff signature (needed to approve) ----
$stmt = $conn->prepare("SELECT digital_signature FROM users WHERE id = ?");
$stmt->bind_param('i', $me);
$stmt->execute();
$sig = (string)($stmt->get_result()->fetch_assoc()['digital_signature'] ?? '');
$stmt->close();
$has_sig = (strpos($sig, 'data:image/') === 0);

// ---- The student's other requirements ----
$sid = (int)$data['student_id'];
$others = [];
$stmt = $conn->prepare(
    "SELECT r.req_name, s.id AS sub_id, s.status
       FROM requirements r LEFT JOIN submissions s ON s.document_type = r.req_name AND s.student_id = ?
      WHERE r.is_active = 1 ORDER BY r.id ASC"
);
$stmt->bind_param('i', $sid);
$stmt->execute();
$others = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$total_req = count($others);
$approved_others = 0;
foreach ($others as $o) {
    if ($o['req_name'] !== $data['document_type'] && $o['status'] === 'Approved') $approved_others++;
}
$would_clear = ($data['status'] !== 'Approved') && $total_req > 0 && $approved_others === $total_req - 1;

// ---- Earlier attempts (needs migration_07.sql) ----
$earlier = [];
$hs = @$conn->prepare(
    "SELECT status, remarks, uploaded_at, reviewed_at FROM submission_history
      WHERE student_id = ? AND document_type = ? ORDER BY archived_at DESC"
);
if ($hs) {
    $hs->bind_param('is', $sid, $data['document_type']);
    $hs->execute();
    $earlier = $hs->get_result()->fetch_all(MYSQLI_ASSOC);
    $hs->close();
}

$ext = strtolower(pathinfo($data['file_path'], PATHINFO_EXTENSION));
$is_pdf = ($ext === 'pdf');
$style_of = ['success' => 'ok', 'warning' => 'wait', 'danger' => 'bad', 'secondary' => 'idle'];
$style = $style_of[status_color($data['status'])] ?? 'idle';
[$wtext, $wtone] = waiting_label($data['uploaded_at']);
$decided = ($data['status'] !== 'Pending');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#137a3a">
    <title>Review | NEUMed</title>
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
            <a href="staff_dashboard.php" class="n-iconbtn" aria-label="Back to the queue"><i class="fas fa-arrow-left" aria-hidden="true"></i></a>
            <h1 class="title">Review</h1>
            <span class="n-pill <?= $style ?>"><?= h(status_label($data['status'])) ?></span>
        </div>
    </header>

    <main class="n-page pt-3">

        <?php if ($error): ?>
            <div class="n-notice bad" role="alert"><i class="fas fa-circle-exclamation mt-1" aria-hidden="true"></i><span><?= h($error) ?></span></div>
        <?php endif; ?>

        <!-- Who and what -->
        <section class="n-card p-3 mb-3 rise">
            <div class="d-flex align-items-center gap-3">
                <?= avatar_html((int)$data['uid'], $data['fullname'], (bool)$data['has_photo'], 60) ?>
                <div class="flex-fill" style="min-width:0;">
                    <div class="fw-bold" style="font-size:1.05rem;"><?= h($data['fullname']) ?></div>
                    <div class="muted small"><?= h($data['student_number'] ?: 'No student number') ?> &middot; <?= h($data['course']) ?> <?= h($data['year']) ?></div>
                </div>
                <a href="student_history.php?id=<?= (int)$data['uid'] ?>" class="n-btn n-btn-ghost n-btn-sm">History</a>
            </div>
            <div class="d-flex flex-wrap gap-2 mt-3">
                <span class="n-pill ok"><i class="fas fa-file-medical" aria-hidden="true"></i> <?= h($data['document_type']) ?></span>
                <span class="n-pill idle">Uploaded <?= h(date('M j, g:i A', strtotime($data['uploaded_at']))) ?></span>
                <?php if (!$decided): ?><span class="n-pill <?= $wtone ?>"><?= h($wtext) ?></span><?php endif; ?>
            </div>
        </section>

        <!-- Document -->
        <section class="n-viewer mb-3 rise" style="--i:1" aria-label="Document">
            <?php if (!$is_pdf): ?>
                <div class="n-viewer-bar">
                    <button type="button" data-view="out" aria-label="Zoom out"><i class="fas fa-magnifying-glass-minus" aria-hidden="true"></i></button>
                    <button type="button" data-view="in" aria-label="Zoom in"><i class="fas fa-magnifying-glass-plus" aria-hidden="true"></i></button>
                    <button type="button" data-view="rotate" aria-label="Rotate"><i class="fas fa-rotate-right" aria-hidden="true"></i></button>
                    <button type="button" data-view="reset" aria-label="Reset view"><i class="fas fa-expand" aria-hidden="true"></i></button>
                    <span class="sp"></span>
                    <button type="button" data-view="full" aria-label="Full screen"><i class="fas fa-up-right-and-down-left-from-center" aria-hidden="true"></i></button>
                    <a href="view_file.php?id=<?= $id ?>" target="_blank" rel="noopener" aria-label="Open in a new tab"><i class="fas fa-arrow-up-right-from-square" aria-hidden="true"></i></a>
                </div>
                <div class="n-stage" id="stage"><img id="docImg" src="view_file.php?id=<?= $id ?>" alt="<?= h($data['document_type']) ?> uploaded by <?= h($data['fullname']) ?>"></div>
            <?php else: ?>
                <div class="n-viewer-bar">
                    <span class="sp"></span>
                    <a href="view_file.php?id=<?= $id ?>" target="_blank" rel="noopener" aria-label="Open the PDF in a new tab"><i class="fas fa-arrow-up-right-from-square" aria-hidden="true"></i></a>
                </div>
                <iframe class="n-pdf" src="view_file.php?id=<?= $id ?>" title="<?= h($data['document_type']) ?> (PDF)"></iframe>
            <?php endif; ?>
        </section>
        <?php if ($is_pdf): ?><p class="muted small text-center mb-3">If the PDF doesn't show on your phone, tap the button above to open it.</p><?php endif; ?>

        <!-- Their other requirements -->
        <section class="n-card p-3 mb-3 rise" style="--i:2">
            <div class="fw-bold small mb-2">This student's requirements</div>
            <?php foreach ($others as $o):
                $st = $o['status'];
                $ss = $style_of[status_color($st)] ?? 'idle';
                $this_one = ($o['req_name'] === $data['document_type']);
            ?>
                <div class="d-flex justify-content-between align-items-center py-2" style="border-top: 1px solid var(--border);">
                    <span class="small fw-bold"><?= h($o['req_name']) ?><?= $this_one ? ' <span class="muted">(this one)</span>' : '' ?></span>
                    <span>
                        <span class="n-pill <?= $ss ?>"><?= h(status_label($st)) ?></span>
                        <?php if (!$this_one && $o['sub_id']): ?><a href="review_document.php?id=<?= (int)$o['sub_id'] ?>" class="n-link small ms-2">Open</a><?php endif; ?>
                    </span>
                </div>
            <?php endforeach; ?>
        </section>

        <?php if ($earlier): ?>
        <details class="n-card n-clinic mb-3 rise" style="--i:3">
            <summary>
                <span class="n-bubble idle"><i class="fas fa-clock-rotate-left" aria-hidden="true"></i></span>
                <div class="fw-bold" style="font-size:.92rem;"><?= count($earlier) ?> earlier <?= count($earlier) === 1 ? 'attempt' : 'attempts' ?></div>
                <i class="fas fa-chevron-down chev" aria-hidden="true"></i>
            </summary>
            <div class="detail">
                <?php foreach ($earlier as $e): ?>
                    <div class="row" style="display:block;">
                        <strong>Uploaded <?= h(date('M j, Y g:i A', strtotime($e['uploaded_at']))) ?></strong><br>
                        <span class="muted">
                            <?php if (is_resubmit($e['status'])): ?>Sent back<?= !empty($e['remarks']) ? ': ' . h($e['remarks']) : '' ?>
                            <?php elseif ($e['status'] === 'Pending'): ?>Replaced before it was reviewed
                            <?php else: ?><?= h(status_label($e['status'])) ?><?php endif; ?>
                        </span>
                    </div>
                <?php endforeach; ?>
            </div>
        </details>
        <?php endif; ?>

        <!-- Decision -->
        <section class="n-card p-4 mb-3 rise" style="--i:4">
            <h2 class="fw-bold mb-3" style="font-size:1.05rem;"><?= $decided ? 'Change the decision' : 'Your decision' ?></h2>

            <?php if ($decided): ?>
                <div class="n-notice warn"><i class="fas fa-circle-info mt-1" aria-hidden="true"></i>
                    <span>This is already <strong><?= h(strtolower(status_label($data['status']))) ?></strong><?= $data['reviewed_at'] ? ' (' . h(date('M j, Y', strtotime($data['reviewed_at']))) . ')' : '' ?>. If you change it, the student is notified again.</span>
                </div>
            <?php endif; ?>

            <?php if (!$has_sig): ?>
                <div class="n-notice warn"><i class="fas fa-signature mt-1" aria-hidden="true"></i>
                    <span>To approve a document you need a digital signature. <a href="update_signature.php" class="n-link">Add yours now</a>. You can still send documents back.</span>
                </div>
            <?php endif; ?>

            <form method="POST" action="review_document.php?id=<?= $id ?>" id="decideForm">
                <?= csrf_field() ?>
                <input type="hidden" name="decide" value="1">
                <input type="hidden" name="state" value="<?= h(sub_state($data)) ?>">

                <div class="n-decide mb-3">
                    <div>
                        <input type="radio" name="decision" id="d_ok" value="approve" <?= $has_sig ? '' : 'disabled' ?>>
                        <label for="d_ok" class="ok"><i class="fas fa-circle-check" aria-hidden="true"></i> Approve</label>
                    </div>
                    <div>
                        <input type="radio" name="decision" id="d_bad" value="reject">
                        <label for="d_bad" class="bad"><i class="fas fa-rotate-right" aria-hidden="true"></i> Send back</label>
                    </div>
                </div>

                <div id="approveNote" class="d-none">
                    <?php if ($would_clear): ?>
                        <div class="n-notice good"><i class="fas fa-award mt-1" aria-hidden="true"></i><span>This is the last requirement. Approving it will mark <?= h(explode(' ', $data['fullname'])[0]) ?> as <strong>medically cleared</strong>.</span></div>
                    <?php endif; ?>
                    <label class="n-label" for="remarks">Note for the student (optional)</label>
                </div>

                <div id="reasonBox" class="d-none">
                    <label class="n-label">Tap what's wrong, then add details</label>
                    <div class="n-reasons">
                        <?php foreach (REVIEW_REASONS as $reason): ?>
                            <button type="button" data-reason="<?= h($reason) ?>"><?= h($reason) ?></button>
                        <?php endforeach; ?>
                    </div>
                    <label class="n-label" for="remarks">What should the student fix? (required)</label>
                </div>

                <textarea id="remarks" name="remarks" class="form-control n-control mb-3" rows="3" maxlength="500" style="height:auto;"
                          placeholder="Write a short, clear note"><?= $data['status'] !== 'Pending' ? h($data['remarks']) : '' ?></textarea>

                <!-- Whose signature will be attached -->
                <div class="n-sigprev mb-3">
                    <small class="muted d-block mb-2 fw-bold text-uppercase" style="font-size:.65rem; letter-spacing:.6px;">Signing as</small>
                    <?php if ($has_sig): ?><img src="<?= h($sig) ?>" alt="Your signature"><?php endif; ?>
                    <div class="fw-bold small text-dark"><?= h($_SESSION['fullname']) ?></div>
                </div>

                <button type="submit" id="decideBtn" class="n-btn n-btn-primary n-btn-block" disabled>Choose a decision</button>
            </form>
        </section>

    </main>

    <?php if ($flash): ?><span data-toast="<?= h($flash[1]) ?>" data-toast-icon="<?= h($flash[0]) ?>" hidden></span><?php endif; ?>

    <?php staff_nav(); ?>
    <script src="js/app.js"></script>
    <script src="js/review.js"></script>
</body>
</html>