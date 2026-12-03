<?php
require_once 'includes/security.php';
require_once 'includes/db_conn.php';
require_once 'includes/helpers.php';
require_once 'includes/admin.php';
require_login(['Admin']);

$me = (int)$_SESSION['user_id'];
$table_ok = table_exists($conn, 'deletion_requests');
function fail_flash(string $text): void { staff_flash_set('fa-triangle-exclamation', $text); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid()) {
        fail_flash('Your session expired. Please try again.');
    } elseif (!$table_ok) {
        fail_flash('Run migration_05.sql first.');
    } else {
        try {
            $rid = (int)($_POST['request_id'] ?? 0);
            $stmt = $conn->prepare(
                "SELECT d.id, d.user_id, d.status, u.fullname, u.role FROM deletion_requests d
                   JOIN users u ON u.id = d.user_id WHERE d.id = ?"
            );
            $stmt->bind_param('i', $rid);
            $stmt->execute();
            $req = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$req || $req['status'] !== 'Pending') {
                fail_flash('That request was already handled or no longer exists.');
            } elseif (isset($_POST['approve'])) {
                if (empty($_POST['confirm'])) {
                    fail_flash('Tick the box to confirm the deletion.');
                } elseif ($req['role'] !== 'Student') {
                    fail_flash('Only student accounts can be deleted from here.');
                } else {
                    // The request row disappears together with the account, so the audit log is the permanent record
                    audit_log($conn, 'deletion_approved', "request #$rid, student #{$req['user_id']}");
                    if (delete_user_account($conn, (int)$req['user_id'])) {
                        staff_flash_set('fa-circle-check', 'Account deleted, with its documents and photo.');
                    } else {
                        fail_flash('The account could not be deleted.');
                    }
                }
            } elseif (isset($_POST['decline'])) {
                $note = trim($_POST['note'] ?? '');
                if (mb_strlen($note) < 5) {
                    fail_flash('Tell the student why (at least a few words).');
                } elseif (mb_strlen($note) > 300) {
                    fail_flash('Please keep the reason under 300 characters.');
                } else {
                    $stmt = $conn->prepare("UPDATE deletion_requests SET status = 'Declined', processed_at = NOW(), processed_by = ? WHERE id = ?");
                    $stmt->bind_param('ii', $me, $rid);
                    $stmt->execute();
                    $stmt->close();
                    notify_user($conn, (int)$req['user_id'], 'Your request to delete your account was declined. Reason: ' . $note, 'Info');
                    audit_log($conn, 'deletion_declined', "request #$rid, student #{$req['user_id']}");
                    staff_flash_set('fa-circle-check', 'Request declined. The student was notified.');
                }
            }
        } catch (Throwable $e) {
            error_log('deletion_requests: ' . $e->getMessage());
            fail_flash("That didn't work. Please try again.");
        }
    }
    header("Location: deletion_requests.php");
    exit();
}
$flash = staff_flash_get();

$pending = [];
$history = [];
if ($table_ok) {
    $pending = $conn->query(
        "SELECT d.id, d.reason, d.requested_at, u.fullname, u.student_number, u.course, u.year, u.email
           FROM deletion_requests d JOIN users u ON u.id = d.user_id
          WHERE d.status = 'Pending' ORDER BY d.requested_at ASC"
    )->fetch_all(MYSQLI_ASSOC);
    $history = $conn->query(
        "SELECT d.status, d.requested_at, d.processed_at, u.fullname
           FROM deletion_requests d JOIN users u ON u.id = d.user_id
          WHERE d.status <> 'Pending' ORDER BY COALESCE(d.processed_at, d.requested_at) DESC LIMIT 20"
    )->fetch_all(MYSQLI_ASSOC);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#137a3a">
    <title>Deletion requests | NEUMed</title>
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
            <a href="admin_dashboard.php" class="n-iconbtn" aria-label="Back"><i class="fas fa-arrow-left" aria-hidden="true"></i></a>
            <h1 class="title">Deletion requests</h1>
            <?php if ($pending): ?><span class="n-pill bad"><?= count($pending) ?></span><?php endif; ?>
        </div>
    </header>

    <main class="n-page pt-3">

        <?php if (!$table_ok): ?>
            <div class="n-notice bad"><i class="fas fa-triangle-exclamation mt-1" aria-hidden="true"></i><span>Run <strong>migration_05.sql</strong> in phpMyAdmin first.</span></div>
        <?php else: ?>
            <div class="n-notice warn rise"><i class="fas fa-circle-info mt-1" aria-hidden="true"></i>
                <span>Under the Data Privacy Act, students may ask to have their data deleted. <strong>Approving permanently removes the account, its documents, and its photo.</strong> Schools may need to keep some records by law, so decline if the university's records policy says so.</span>
            </div>
        <?php endif; ?>

        <?php foreach ($pending as $i => $p): ?>
            <section class="n-card p-4 mb-3 rise" style="--i: <?= min($i, 6) ?>">
                <div class="fw-bold" style="font-size:1.05rem;"><?= h($p['fullname']) ?></div>
                <div class="muted small"><?= h($p['student_number'] ?: 'No student number') ?> &middot; <?= h($p['course']) ?> <?= h($p['year']) ?></div>
                <div class="muted small mb-3">Asked on <?= h(date('M j, Y g:i A', strtotime($p['requested_at']))) ?></div>
                <?php if (!empty($p['reason'])): ?>
                    <div class="n-notice warn mb-3"><span><strong>Their reason:</strong> <?= h($p['reason']) ?></span></div>
                <?php endif; ?>

                <form method="POST" action="deletion_requests.php" class="mb-3" onsubmit="return confirm('Permanently delete this student and all their data?');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="request_id" value="<?= (int)$p['id'] ?>">
                    <label class="d-flex align-items-start gap-2 small mb-2" style="cursor:pointer;">
                        <input type="checkbox" name="confirm" value="1" style="width:20px;height:20px;accent-color:var(--red);flex:none;">
                        <span>I understand this cannot be undone.</span>
                    </label>
                    <button type="submit" name="approve" class="n-btn n-btn-danger n-btn-sm"><i class="fas fa-trash" aria-hidden="true"></i> Approve and delete</button>
                </form>

                <form method="POST" action="deletion_requests.php" style="border-top:1px solid var(--border); padding-top:14px;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="request_id" value="<?= (int)$p['id'] ?>">
                    <label class="n-label" for="note<?= (int)$p['id'] ?>">Or decline, and tell the student why</label>
                    <input type="text" id="note<?= (int)$p['id'] ?>" name="note" class="form-control n-control mb-2" maxlength="300" placeholder="For example: We must keep clearance records for 5 years.">
                    <button type="submit" name="decline" class="n-btn n-btn-ghost n-btn-sm">Decline request</button>
                </form>
            </section>
        <?php endforeach; ?>

        <?php if ($table_ok && !$pending): ?>
            <div class="n-empty"><div class="bubble"><i class="fas fa-check" aria-hidden="true"></i></div><h2>No requests waiting</h2><p class="small mb-0">Students can ask from Profile, then Privacy &amp; my data.</p></div>
        <?php endif; ?>

        <?php if ($history): ?>
            <h2 class="n-section-title">Earlier requests</h2>
            <section class="n-card p-3 mb-3">
                <?php foreach ($history as $hrow): ?>
                    <div class="d-flex justify-content-between align-items-center py-2 small" style="border-top:1px solid var(--border);">
                        <span class="fw-bold"><?= h($hrow['fullname']) ?></span>
                        <span><span class="n-pill <?= $hrow['status'] === 'Declined' ? 'bad' : 'idle' ?>"><?= h($hrow['status']) ?></span> <span class="muted"><?= h(date('M j', strtotime($hrow['processed_at'] ?: $hrow['requested_at']))) ?></span></span>
                    </div>
                <?php endforeach; ?>
                <p class="muted small mt-2 mb-0">Approved requests are not listed here because the account no longer exists. They are recorded in the Activity log.</p>
            </section>
        <?php endif; ?>
    </main>

    <?php if ($flash): ?><span data-toast="<?= h($flash[1]) ?>" data-toast-icon="<?= h($flash[0]) ?>" hidden></span><?php endif; ?>

    <?php staff_nav(); ?>
    <script src="js/app.js"></script>
</body>
</html>