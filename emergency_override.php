<?php
require_once 'includes/security.php';
require_once 'includes/db_conn.php';
require_once 'includes/helpers.php';
require_once 'includes/status.php';
require_once 'includes/staff.php';
require_login(['Medical Staff']);

const EMERGENCY_WINDOW = 600; // seconds the access stays open after you state a reason

$reasons = [
    'Medical emergency',
    'Verifying clearance at the gate',
    'Request from the Dean or Registrar',
    'Other (explain below)',
];

$photo_col = has_column($conn, 'users', 'photo_path');
$photo_sel = $photo_col ? "(photo_path IS NOT NULL AND photo_path <> '')" : "0";
$error = '';

// ---- Start or end an emergency access window ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid()) {
        $error = 'Your session expired. Please try again.';
    } elseif (isset($_POST['end_access'])) {
        audit_log($conn, 'emergency_end', 'access window closed by staff');
        unset($_SESSION['emergency']);
        header("Location: emergency_override.php");
        exit();
    } elseif (isset($_POST['start_access'])) {
        $reason  = $_POST['reason'] ?? '';
        $details = trim($_POST['details'] ?? '');
        if (!in_array($reason, $reasons, true)) {
            $error = 'Choose a reason.';
        } elseif (mb_strlen($details) < 5) {
            $error = 'Add a short explanation (at least a few words).';
        } else {
            $full = $reason . ': ' . mb_substr($details, 0, 200);
            $_SESSION['emergency'] = ['reason' => $full, 'at' => time()];
            audit_log($conn, 'emergency_start', $full);
            header("Location: emergency_override.php");
            exit();
        }
    }
}

$active = !empty($_SESSION['emergency']) && (time() - (int)$_SESSION['emergency']['at'] < EMERGENCY_WINDOW);
if (!$active) unset($_SESSION['emergency']);
$left = $active ? EMERGENCY_WINDOW - (time() - (int)$_SESSION['emergency']['at']) : 0;

$q = trim($_GET['q'] ?? '');
$results = [];
$student = null;
$docs = [];

if ($active) {
    if (isset($_GET['student'])) {
        $sid = (int)$_GET['student'];
        $stmt = $conn->prepare("SELECT id, fullname, student_number, course, year, clearance_status, $photo_sel AS has_photo FROM users WHERE id = ? AND role = 'Student'");
        $stmt->bind_param('i', $sid);
        $stmt->execute();
        $student = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($student) {
            audit_log($conn, 'emergency_access', "student #$sid. " . $_SESSION['emergency']['reason']);
            $stmt = $conn->prepare("SELECT id, document_type, status, uploaded_at FROM submissions WHERE student_id = ? ORDER BY document_type ASC");
            $stmt->bind_param('i', $sid);
            $stmt->execute();
            $docs = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
        }
    } elseif ($q !== '') {
        $like = '%' . $q . '%';
        $stmt = $conn->prepare(
            "SELECT id, fullname, student_number, course, year, clearance_status, $photo_sel AS has_photo
               FROM users WHERE role = 'Student' AND (fullname LIKE ? OR student_number LIKE ?)
              ORDER BY fullname ASC LIMIT 10"
        );
        $stmt->bind_param('ss', $like, $like);
        $stmt->execute();
        $results = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    }
}
$style_of = ['success' => 'ok', 'warning' => 'wait', 'danger' => 'bad', 'secondary' => 'idle'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#137a3a">
    <title>Emergency access | NEUMed</title>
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
            <a href="staff_dashboard.php" class="n-iconbtn" aria-label="Back"><i class="fas fa-arrow-left" aria-hidden="true"></i></a>
            <h1 class="title">Emergency access</h1>
        </div>
    </header>

    <main class="n-page pt-3">

        <?php if ($error): ?><div class="n-notice bad" role="alert"><i class="fas fa-circle-exclamation mt-1" aria-hidden="true"></i><span><?= h($error) ?></span></div><?php endif; ?>

        <?php if (!$active): ?>

            <section class="n-hero-card bad mb-3 rise">
                <div class="fw-bold" style="font-size:1.2rem;"><i class="fas fa-bolt me-2" aria-hidden="true"></i>Emergency access</div>
                <p class="small mt-2 mb-0" style="opacity:.9;">Use this only when you must see a student's records right away. Your reason is recorded, and the access closes after 10 minutes.</p>
            </section>

            <form method="POST" action="emergency_override.php" class="n-card p-4 rise" style="--i:1">
                <?= csrf_field() ?>
                <label class="n-label" for="reason">Why do you need access?</label>
                <select id="reason" name="reason" class="form-select n-control mb-3" required>
                    <option value="" selected disabled>Choose a reason</option>
                    <?php foreach ($reasons as $r): ?><option value="<?= h($r) ?>"><?= h($r) ?></option><?php endforeach; ?>
                </select>
                <label class="n-label" for="details">Explain briefly</label>
                <textarea id="details" name="details" class="form-control n-control mb-4" rows="3" maxlength="200" style="height:auto;" placeholder="For example: student fainted at the gym" required></textarea>
                <button type="submit" name="start_access" class="n-btn n-btn-danger n-btn-block"><i class="fas fa-unlock" aria-hidden="true"></i> Open access for 10 minutes</button>
            </form>

        <?php else: ?>

            <div class="n-notice warn d-flex justify-content-between align-items-center" role="status">
                <span><i class="fas fa-bolt me-1" aria-hidden="true"></i> Access open. Closes in <strong id="left"><?= gmdate('i:s', $left) ?></strong></span>
                <form method="POST" action="emergency_override.php" class="m-0">
                    <?= csrf_field() ?>
                    <button type="submit" name="end_access" class="n-btn n-btn-ghost n-btn-sm">Close now</button>
                </form>
            </div>

            <?php if ($student): ?>
                <section class="n-card p-4 text-center mb-3 rise">
                    <div class="d-flex justify-content-center mb-3"><?= avatar_html((int)$student['id'], $student['fullname'], (bool)$student['has_photo'], 84) ?></div>
                    <h2 class="fw-bold m-0" style="font-size:1.25rem;"><?= h($student['fullname']) ?></h2>
                    <div class="muted small mt-1"><?= h($student['student_number'] ?: 'No student number') ?> &middot; <?= h($student['course']) ?> <?= h($student['year']) ?></div>
                    <div class="mt-3"><span class="n-pill <?= $student['clearance_status'] === 'Cleared' ? 'ok' : 'wait' ?>"><?= $student['clearance_status'] === 'Cleared' ? 'Cleared' : 'Not cleared yet' ?></span></div>
                </section>

                <h2 class="n-section-title">Documents</h2>
                <?php foreach ($docs as $d): $ss = $style_of[status_color($d['status'])] ?? 'idle'; ?>
                    <div class="n-card mb-3"><div class="n-item">
                        <div class="n-bubble <?= $ss ?>"><i class="fas fa-file-medical" aria-hidden="true"></i></div>
                        <div class="flex-fill"><div class="title"><?= h($d['document_type']) ?></div><span class="n-pill <?= $ss ?>"><?= h(status_label($d['status'])) ?></span></div>
                        <a href="view_file.php?id=<?= (int)$d['id'] ?>" target="_blank" rel="noopener" class="n-btn n-btn-danger n-btn-sm">View</a>
                    </div></div>
                <?php endforeach; ?>
                <?php if (!$docs): ?><div class="n-card p-4 text-center muted small">This student has not uploaded anything yet.</div><?php endif; ?>
                <a href="emergency_override.php" class="n-btn n-btn-ghost n-btn-block mt-2">Search again</a>

            <?php else: ?>
                <form method="GET" action="emergency_override.php" class="n-filter">
                    <div class="n-search">
                        <i class="fas fa-magnifying-glass" aria-hidden="true"></i>
                        <input type="search" name="q" value="<?= h($q) ?>" class="form-control n-control" placeholder="Student name or number" aria-label="Search students" autofocus>
                    </div>
                    <button type="submit" class="n-btn n-btn-primary n-btn-block">Search</button>
                </form>

                <?php foreach ($results as $r): ?>
                    <a href="emergency_override.php?student=<?= (int)$r['id'] ?>" class="n-card n-item mb-3">
                        <?= avatar_html((int)$r['id'], $r['fullname'], (bool)$r['has_photo'], 46) ?>
                        <div class="flex-fill">
                            <div class="title"><?= h($r['fullname']) ?></div>
                            <div class="sub"><?= h($r['student_number'] ?: 'No number') ?> &middot; <?= h($r['course']) ?> <?= h($r['year']) ?></div>
                            <span class="n-pill <?= $r['clearance_status'] === 'Cleared' ? 'ok' : 'wait' ?>"><?= $r['clearance_status'] === 'Cleared' ? 'Cleared' : 'Not cleared yet' ?></span>
                        </div>
                        <i class="fas fa-chevron-right muted small" aria-hidden="true"></i>
                    </a>
                <?php endforeach; ?>
                <?php if ($q !== '' && !$results): ?><div class="n-empty"><div class="bubble"><i class="fas fa-user-slash" aria-hidden="true"></i></div><h2>No student found</h2><p class="small mb-0">Check the spelling or try the student number.</p></div><?php endif; ?>
            <?php endif; ?>

            <script>
                (function () {
                    var el = document.getElementById('left'), s = <?= (int)$left ?>;
                    setInterval(function () {
                        s--;
                        if (s <= 0) { window.location.reload(); return; }
                        el.textContent = ('0' + Math.floor(s / 60)).slice(-2) + ':' + ('0' + (s % 60)).slice(-2);
                    }, 1000);
                })();
            </script>

        <?php endif; ?>
    </main>

    <?php staff_nav(); ?>
    <script src="js/app.js"></script>
</body>
</html>