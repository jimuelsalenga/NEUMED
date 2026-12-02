<?php
require_once 'includes/security.php';
require_once 'includes/db_conn.php';
require_once 'includes/helpers.php';
require_once 'includes/status.php';
require_once 'includes/staff.php';
require_login(['Medical Staff']);

const BATCH_MAX = 25;

$me = (int)$_SESSION['user_id'];
$photo_col = has_column($conn, 'users', 'photo_path');
$photo_sel = $photo_col ? "(u.photo_path IS NOT NULL AND u.photo_path <> '')" : "0";

// Do I have a signature? (approving needs one)
$stmt = $conn->prepare("SELECT digital_signature FROM users WHERE id = ?");
$stmt->bind_param('i', $me);
$stmt->execute();
$has_sig = strpos((string)($stmt->get_result()->fetch_assoc()['digital_signature'] ?? ''), 'data:image/') === 0;
$stmt->close();

$type_ok = [];
$res = $conn->query("SELECT req_name FROM requirements WHERE is_active = 1 ORDER BY id ASC");
while ($r = $res->fetch_assoc()) { $type_ok[$r['req_name']] = true; }
$type = trim($_GET['type'] ?? '');
if ($type !== '' && !isset($type_ok[$type])) $type = '';

// ---- Approve the selected documents ----
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bulk_approve'])) {
    if (!csrf_valid()) {
        staff_flash_set('fa-triangle-exclamation', 'Your session expired. Please try again.');
    } elseif (empty($_POST['confirm_checked'])) {
        staff_flash_set('fa-triangle-exclamation', 'Please confirm that you checked the documents.');
    } else {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['selected_ids'] ?? [])))));
        $ids = array_slice($ids, 0, BATCH_MAX);
        $done = 0; $failed = 0; $first_error = '';
        foreach ($ids as $sid) {
            [$ok, $msg] = decide_submission($conn, $sid, 'approve', '', $me, null);
            if ($ok) $done++; else { $failed++; $first_error = $first_error ?: $msg; }
        }
        if ($done && !$failed) staff_flash_set('fa-circle-check', "Approved $done document" . ($done === 1 ? '' : 's') . '. Students were notified.');
        elseif ($done)         staff_flash_set('fa-triangle-exclamation', "Approved $done, but $failed could not be saved. $first_error");
        else                   staff_flash_set('fa-triangle-exclamation', $first_error ?: 'Nothing was selected.');
    }
    header("Location: batch_approval.php" . ($type !== '' ? '?type=' . urlencode($type) : ''));
    exit();
}
$flash = staff_flash_get();

// ---- The waiting documents ----
$sql = "SELECT s.id, s.document_type, s.uploaded_at, u.id AS uid, u.fullname, u.student_number, u.course, u.year, $photo_sel AS has_photo
          FROM submissions s JOIN users u ON u.id = s.student_id
         WHERE s.status = 'Pending' AND u.role = 'Student'" . ($type !== '' ? " AND s.document_type = ?" : "") . "
         ORDER BY s.uploaded_at ASC LIMIT 100";
$stmt = $conn->prepare($sql);
if ($type !== '') $stmt->bind_param('s', $type);
$stmt->execute();
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#137a3a">
    <title>Batch approval | NEUMed</title>
    <?php include 'includes/pwa_head.php'; ?>
    <script src="js/theme.js"></script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="css/app.css">
</head>
<body class="app" style="padding-bottom: calc(210px + env(safe-area-inset-bottom));">

    <header class="n-sticky">
        <div class="n-topbar">
            <a href="staff_dashboard.php" class="n-iconbtn" aria-label="Back"><i class="fas fa-arrow-left" aria-hidden="true"></i></a>
            <h1 class="title">Batch approval</h1>
        </div>
    </header>

    <main class="n-page pt-3">

        <div class="n-notice warn rise"><i class="fas fa-circle-info mt-1" aria-hidden="true"></i>
            <span>Open each document with <strong>View</strong> before you select it. Up to <?= BATCH_MAX ?> can be approved at once, and each student is notified.</span>
        </div>

        <?php if (!$has_sig): ?>
            <div class="n-notice bad"><i class="fas fa-signature mt-1" aria-hidden="true"></i>
                <span>You need a digital signature to approve. <a href="update_signature.php" class="n-link">Add yours now</a>.</span>
            </div>
        <?php endif; ?>

        <form method="GET" action="batch_approval.php" class="n-filter">
            <select name="type" class="form-select n-control" aria-label="Document type" onchange="this.form.submit()">
                <option value="">All documents</option>
                <?php foreach ($type_ok as $name => $_): ?><option value="<?= h($name) ?>" <?= $type === $name ? 'selected' : '' ?>><?= h($name) ?></option><?php endforeach; ?>
            </select>
        </form>

        <form method="POST" action="batch_approval.php<?= $type !== '' ? '?type=' . h(urlencode($type)) : '' ?>" id="batchForm">
            <?= csrf_field() ?>

            <?php if ($rows): ?>
                <label class="d-flex align-items-center gap-2 small fw-bold mb-2 px-1" style="cursor:pointer;">
                    <input type="checkbox" id="selectAll" style="width:20px;height:20px;accent-color:var(--brand);"> Select all shown
                    <span class="muted ms-auto"><?= count($rows) ?> waiting</span>
                </label>

                <?php foreach ($rows as $i => $r): [$wtext, $wtone] = waiting_label($r['uploaded_at']); ?>
                    <div class="n-card mb-2 rise" style="--i: <?= min($i, 6) ?>">
                        <div class="n-pick">
                            <input type="checkbox" name="selected_ids[]" value="<?= (int)$r['id'] ?>" class="pick" id="p<?= (int)$r['id'] ?>" aria-label="Select <?= h($r['fullname']) ?>, <?= h($r['document_type']) ?>">
                            <label for="p<?= (int)$r['id'] ?>" class="d-flex align-items-center gap-3 flex-fill" style="min-width:0; cursor:pointer;">
                                <?= avatar_html((int)$r['uid'], $r['fullname'], (bool)$r['has_photo'], 42) ?>
                                <span style="min-width:0;">
                                    <span class="d-block fw-bold small"><?= h($r['fullname']) ?></span>
                                    <span class="d-block muted" style="font-size:.72rem;"><?= h($r['document_type']) ?> &middot; <?= h($r['course']) ?> <?= h($r['year']) ?></span>
                                    <span class="n-pill <?= $wtone ?> mt-1"><?= h($wtext) ?></span>
                                </span>
                            </label>
                            <a href="review_document.php?id=<?= (int)$r['id'] ?>" class="n-btn n-btn-ghost n-btn-sm">View</a>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php else: ?>
                <div class="n-empty">
                    <div class="bubble"><i class="fas fa-check" aria-hidden="true"></i></div>
                    <h2>Nothing waiting</h2>
                    <p class="small mb-0">There are no pending documents<?= $type !== '' ? ' of this type' : '' ?>.</p>
                </div>
            <?php endif; ?>

            <?php if ($rows): ?>
            <div class="n-card n-batchbar">
                <label class="d-flex align-items-start gap-2 small mb-2" style="cursor:pointer;">
                    <input type="checkbox" name="confirm_checked" value="1" id="confirmBox" style="width:20px;height:20px;accent-color:var(--brand);flex:none;">
                    <span>I have checked the selected documents.</span>
                </label>
                <button type="submit" name="bulk_approve" id="approveBtn" class="n-btn n-btn-primary n-btn-block" disabled>
                    <i class="fas fa-check" aria-hidden="true"></i> <span id="approveLabel">Select documents to approve</span>
                </button>
            </div>
            <?php endif; ?>
        </form>
    </main>

    <?php if ($flash): ?><span data-toast="<?= h($flash[1]) ?>" data-toast-icon="<?= h($flash[0]) ?>" hidden></span><?php endif; ?>

    <?php staff_nav(); ?>
    <script src="js/app.js"></script>
    <script>
    (function () {
        var form = document.getElementById('batchForm');
        if (!form) return;
        var picks = form.querySelectorAll('.pick'), all = document.getElementById('selectAll'),
            box = document.getElementById('confirmBox'), btn = document.getElementById('approveBtn'),
            label = document.getElementById('approveLabel'), MAX = <?= BATCH_MAX ?>, canSign = <?= $has_sig ? 'true' : 'false' ?>;
        if (!btn) return;

        function refresh() {
            var n = 0;
            picks.forEach(function (p) { if (p.checked) n++; });
            label.textContent = !canSign ? 'Add your signature to approve'
                : n === 0 ? 'Select documents to approve'
                : 'Approve ' + n + ' document' + (n === 1 ? '' : 's');
            btn.disabled = !(canSign && n > 0 && n <= MAX && box.checked);
        }
        if (all) all.addEventListener('change', function () {
            var count = 0;
            picks.forEach(function (p) { p.checked = all.checked && count < MAX; if (p.checked) count++; });
            refresh();
        });
        picks.forEach(function (p) {
            p.addEventListener('change', function () {
                var n = 0; picks.forEach(function (x) { if (x.checked) n++; });
                if (n > MAX) { p.checked = false; if (window.NeuUI) NeuUI.toast('You can approve up to ' + MAX + ' at a time.', 'fa-triangle-exclamation'); }
                refresh();
            });
        });
        box.addEventListener('change', refresh);
        form.addEventListener('submit', function () { btn.disabled = true; label.textContent = 'Approving...'; });
        refresh();
    })();
    </script>
</body>
</html>