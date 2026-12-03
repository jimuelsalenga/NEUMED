<?php
require_once 'includes/security.php';
require_once 'includes/db_conn.php';
require_once 'includes/helpers.php';
require_once 'includes/admin.php';
require_login(['Admin']);

$first = explode(' ', trim($_SESSION['fullname']))[0];
staff_sync_clearance($conn);
$flash = staff_flash_get();

// ---- People ----
$roles = ['Student' => 0, 'Medical Staff' => 0, 'Admin' => 0];
$res = $conn->query("SELECT role, COUNT(*) AS c FROM users GROUP BY role");
while ($r = $res->fetch_assoc()) {
    if (isset($roles[$r['role']])) $roles[$r['role']] = (int)$r['c'];
}

$cleared = (int)$conn->query("SELECT COUNT(*) AS c FROM users WHERE role = 'Student' AND clearance_status = 'Cleared'")->fetch_assoc()['c'];
$cleared_pct = $roles['Student'] > 0 ? (int)round($cleared / $roles['Student'] * 100) : 0;

// ---- Documents ----
$pending = (int)$conn->query("SELECT COUNT(*) AS c FROM submissions WHERE status = 'Pending'")->fetch_assoc()['c'];
$stale   = (int)$conn->query("SELECT COUNT(*) AS c FROM submissions WHERE status = 'Pending' AND uploaded_at < (NOW() - INTERVAL 5 DAY)")->fetch_assoc()['c'];

// ---- Things that need the Admin ----
$del_pending = 0;
$res = @$conn->query("SELECT COUNT(*) AS c FROM deletion_requests WHERE status = 'Pending'");
if ($res) $del_pending = (int)$res->fetch_assoc()['c'];

$sus_avg = null;
$sus_n = 0;
$res = @$conn->query("SELECT COUNT(*) AS n, AVG(sus_score) AS a FROM feedback");
if ($res) {
    $row = $res->fetch_assoc();
    $sus_n = (int)$row['n'];
    $sus_avg = $sus_n > 0 ? round((float)$row['a'], 1) : null;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#137a3a">
    <title>Admin | NEUMed</title>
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

    <header class="n-appbar">
        <div class="brand">
            <img src="img/logo.png" alt="">
            <span class="wordmark">NEU<em>Med</em></span>
            <span class="n-pill bad ms-1">Admin</span>
        </div>
    </header>

    <main class="n-page">

        <section class="pt-4 pb-3 rise">
            <p class="muted small fw-bold mb-1">System administration</p>
            <h1 class="fw-bold m-0" style="font-size: 1.7rem;">Hi, <?= h($first) ?> 👋</h1>
        </section>

        <?php if ($del_pending > 0 || $stale > 0): ?>
            <h2 class="n-section-title" style="margin-top:6px;">Needs your attention</h2>
            <?php if ($del_pending > 0): ?>
                <a href="deletion_requests.php" class="n-card d-flex align-items-center gap-3 p-3 mb-2 rise">
                    <div class="n-bubble bad"><i class="fas fa-user-xmark" aria-hidden="true"></i></div>
                    <div class="flex-fill"><div class="fw-bold small"><?= $del_pending ?> account deletion request<?= $del_pending === 1 ? '' : 's' ?></div><div class="muted" style="font-size:.75rem;">Students asked to delete their data.</div></div>
                    <i class="fas fa-chevron-right muted small" aria-hidden="true"></i>
                </a>
            <?php endif; ?>
            <?php if ($stale > 0): ?>
                <div class="n-card d-flex align-items-center gap-3 p-3 mb-2 rise">
                    <div class="n-bubble wait"><i class="fas fa-hourglass-half" aria-hidden="true"></i></div>
                    <div class="flex-fill"><div class="fw-bold small"><?= $stale ?> document<?= $stale === 1 ? '' : 's' ?> waiting more than 5 days</div><div class="muted" style="font-size:.75rem;">The clinic staff may need a reminder.</div></div>
                </div>
            <?php endif; ?>
        <?php endif; ?>

        <h2 class="n-section-title">At a glance</h2>
        <section class="n-stats rise">
            <div class="n-card n-stat"><div class="v"><?= $roles['Student'] ?></div><div class="l">Students</div></div>
            <div class="n-card n-stat"><div class="v"><?= $cleared_pct ?>%</div><div class="l">Cleared (<?= $cleared ?> students)</div></div>
            <div class="n-card n-stat"><div class="v"><?= $pending ?></div><div class="l">Documents waiting</div></div>
            <div class="n-card n-stat"><div class="v"><?= $roles['Medical Staff'] ?> / <?= $roles['Admin'] ?></div><div class="l">Staff / Admins</div></div>
        </section>

        <h2 class="n-section-title">Manage</h2>
        <section class="n-tools rise" style="--i:1">
            <a href="manage_users.php" class="n-card n-tool"><span class="n-bubble ok"><i class="fas fa-users-gear" aria-hidden="true"></i></span><span class="t">Users &amp; roles</span></a>
            <a href="policy_management.php" class="n-card n-tool"><span class="n-bubble ok"><i class="fas fa-file-medical" aria-hidden="true"></i></span><span class="t">Requirements</span></a>
            <a href="admin_settings.php" class="n-card n-tool"><span class="n-bubble wait"><i class="fas fa-sliders" aria-hidden="true"></i></span><span class="t">Clinic &amp; settings</span></a>
            <a href="announcements_admin.php" class="n-card n-tool"><span class="n-bubble wait"><i class="fas fa-bullhorn" aria-hidden="true"></i></span><span class="t">Announcements</span></a>
            <a href="deletion_requests.php" class="n-card n-tool"><span class="n-bubble bad"><i class="fas fa-user-xmark" aria-hidden="true"></i></span><span class="t">Deletion requests<?= $del_pending ? ' (' . $del_pending . ')' : '' ?></span></a>
            <a href="audit_viewer.php" class="n-card n-tool"><span class="n-bubble idle"><i class="fas fa-clipboard-list" aria-hidden="true"></i></span><span class="t">Activity log</span></a>
            <a href="compliance_analytics.php" class="n-card n-tool"><span class="n-bubble ok"><i class="fas fa-chart-column" aria-hidden="true"></i></span><span class="t">Reports</span></a>
            <a href="system_maintenance.php" class="n-card n-tool"><span class="n-bubble idle"><i class="fas fa-screwdriver-wrench" aria-hidden="true"></i></span><span class="t">Backup &amp; system</span></a>
        </section>

        <a href="feedback_results.php" class="n-card d-flex align-items-center gap-3 p-3 mt-3 rise" style="--i:2">
            <div class="n-bubble ok"><i class="fas fa-comment-dots" aria-hidden="true"></i></div>
            <div class="flex-fill">
                <div class="fw-bold small">User feedback (SUS)</div>
                <div class="muted" style="font-size:.75rem;"><?= $sus_avg !== null ? 'Average ' . $sus_avg . ' out of 100 from ' . $sus_n . ' response' . ($sus_n === 1 ? '' : 's') : 'No responses yet' ?></div>
            </div>
            <i class="fas fa-chevron-right muted small" aria-hidden="true"></i>
        </a>

    </main>

    <?php if ($flash): ?><span data-toast="<?= h($flash[1]) ?>" data-toast-icon="<?= h($flash[0]) ?>" hidden></span><?php endif; ?>

    <?php staff_nav(); ?>
    <script src="js/app.js"></script>
</body>
</html>