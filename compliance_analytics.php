<?php
require_once 'includes/security.php';
require_once 'includes/db_conn.php';
require_once 'includes/helpers.php';
require_once 'includes/admin.php';
require_login(['Admin']);

staff_sync_clearance($conn);

$students = (int)$conn->query("SELECT COUNT(*) AS c FROM users WHERE role = 'Student'")->fetch_assoc()['c'];
$cleared  = (int)$conn->query("SELECT COUNT(*) AS c FROM users WHERE role = 'Student' AND clearance_status = 'Cleared'")->fetch_assoc()['c'];
$rate     = $students > 0 ? (int)round($cleared / $students * 100) : 0;

// Programs and years, best first
$groups = compliance_heatmap($conn);
usort($groups, function ($a, $b) { return $b['pct'] <=> $a['pct'] ?: strcmp($a['label'], $b['label']); });

// ---- CSV download ----
if (isset($_GET['export'])) {
    audit_log($conn, 'export_report', 'compliance report downloaded');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="neumed-compliance-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Program and year', 'Students', 'Cleared', 'Cleared %']);
    foreach ($groups as $g) { fputcsv($out, [$g['label'], $g['total'], $g['cleared'], $g['pct']]); }
    fputcsv($out, ['All students', $students, $cleared, $rate]);
    fclose($out);
    exit();
}

// ---- Documents ----
$status = ['Pending' => 0, 'Approved' => 0, 'Sent back' => 0];
$res = $conn->query("SELECT status, COUNT(*) AS c FROM submissions GROUP BY status");
while ($r = $res->fetch_assoc()) {
    if ($r['status'] === 'Pending')       $status['Pending']  += (int)$r['c'];
    elseif ($r['status'] === 'Approved')  $status['Approved'] += (int)$r['c'];
    else                                  $status['Sent back'] += (int)$r['c'];
}
$stale = (int)$conn->query("SELECT COUNT(*) AS c FROM submissions WHERE status = 'Pending' AND uploaded_at < (NOW() - INTERVAL 3 DAY)")->fetch_assoc()['c'];

$avg_min = null;
if (has_column($conn, 'submissions', 'reviewed_at')) {
    $r = $conn->query("SELECT AVG(TIMESTAMPDIFF(MINUTE, uploaded_at, reviewed_at)) AS m FROM submissions WHERE reviewed_at IS NOT NULL AND reviewed_at >= uploaded_at");
    $m = $r->fetch_assoc()['m'];
    if ($m !== null) $avg_min = (float)$m;
}
function human_minutes(float $m): string {
    if ($m < 60)   return round($m) . ' min';
    if ($m < 1440) return round($m / 60, 1) . ' hr';
    return round($m / 1440, 1) . ' days';
}

// ---- Per requirement ----
$reqs = $conn->query(
    "SELECT r.req_name,
            COUNT(s.id) AS uploaded,
            COALESCE(SUM(s.status = 'Approved'), 0) AS approved,
            COALESCE(SUM(s.status = 'Pending'), 0) AS pending
       FROM requirements r LEFT JOIN submissions s ON s.document_type = r.req_name
      WHERE r.is_active = 1 GROUP BY r.id, r.req_name ORDER BY r.id ASC"
)->fetch_all(MYSQLI_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#137a3a">
    <title>Reports | NEUMed</title>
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
            <h1 class="title">Reports</h1>
        </div>
    </header>

    <main class="n-page pt-3">

        <div class="print-only mb-3">
            <div class="fw-bold" style="font-size:1.2rem;">New Era University: Medical clearance report</div>
            <div class="small">Printed <?= h(date('F j, Y')) ?></div>
        </div>

        <section class="n-card p-4 text-center mb-3 rise">
            <div class="n-score"><strong><?= $rate ?>%</strong><span>cleared</span></div>
            <div class="fw-bold"><?= $cleared ?> of <?= $students ?> students are medically cleared</div>
        </section>

        <section class="n-stats rise" style="--i:1">
            <div class="n-card n-stat"><div class="v"><?= $status['Pending'] ?></div><div class="l">Waiting for review</div></div>
            <div class="n-card n-stat <?= $stale > 0 ? 'alert-wait' : '' ?>"><div class="v"><?= $stale ?></div><div class="l">Waiting more than 3 days</div></div>
            <div class="n-card n-stat"><div class="v"><?= $avg_min !== null ? h(human_minutes($avg_min)) : '-' ?></div><div class="l">Average time to review</div></div>
            <div class="n-card n-stat"><div class="v"><?= $status['Sent back'] ?></div><div class="l">Sent back to students</div></div>
        </section>

        <h2 class="n-section-title">By requirement</h2>
        <section class="n-card p-4 mb-3 rise" style="--i:2">
            <?php foreach ($reqs as $r): $up = (int)$r['uploaded']; $ap = (int)$r['approved']; $pct = $students > 0 ? (int)round($ap / $students * 100) : 0; ?>
                <div class="mb-3">
                    <div class="d-flex justify-content-between small fw-bold mb-1"><span><?= h($r['req_name']) ?></span><span><?= $ap ?> approved</span></div>
                    <div class="n-meter"><div style="width: <?= $pct ?>%"></div></div>
                    <div class="muted" style="font-size:.72rem; margin-top:4px;"><?= $up ?> uploaded &middot; <?= (int)$r['pending'] ?> waiting &middot; <?= max(0, $students - $up) ?> students have not uploaded it</div>
                </div>
            <?php endforeach; ?>
            <?php if (!$reqs): ?><p class="muted small mb-0">No active requirements.</p><?php endif; ?>
        </section>

        <h2 class="n-section-title">By program and year</h2>
        <section class="n-card p-4 mb-3 rise" style="--i:3">
            <?php foreach ($groups as $g): ?>
                <div class="mb-3">
                    <div class="d-flex justify-content-between small fw-bold mb-1"><span><?= h($g['label']) ?></span><span><?= $g['cleared'] ?>/<?= $g['total'] ?> &middot; <?= $g['pct'] ?>%</span></div>
                    <div class="n-meter"><div style="width: <?= $g['pct'] ?>%"></div></div>
                </div>
            <?php endforeach; ?>
            <?php if (!$groups): ?><p class="muted small mb-0">No students yet.</p><?php endif; ?>
        </section>

        <div class="d-flex gap-2 no-print mb-4">
            <button type="button" class="n-btn n-btn-primary flex-fill" onclick="window.print()"><i class="fas fa-print" aria-hidden="true"></i> Print</button>
            <a href="compliance_analytics.php?export=1" class="n-btn n-btn-ghost flex-fill"><i class="fas fa-file-csv" aria-hidden="true"></i> CSV</a>
        </div>
    </main>

    <?php staff_nav(); ?>
    <script src="js/app.js"></script>
</body>
</html>