<?php
// For your capstone data: the System Usability Scale results. Admin only. No names are shown or exported.
require_once 'includes/security.php';
require_once 'includes/db_conn.php';
require_login(['Admin']);

$questions = [
    1  => 'I would like to use this system frequently.',
    2  => 'I found the system unnecessarily complex.',
    3  => 'I thought the system was easy to use.',
    4  => 'I would need a technical person to use it.',
    5  => 'The functions were well integrated.',
    6  => 'There was too much inconsistency.',
    7  => 'Most people would learn it very quickly.',
    8  => 'I found it very cumbersome to use.',
    9  => 'I felt very confident using it.',
    10 => 'I needed to learn a lot before I could start.',
];

$rows = [];
$res = @$conn->query("SELECT * FROM feedback ORDER BY created_at DESC");
$table_ok = (bool)$res;
if ($res) {
    while ($r = $res->fetch_assoc()) { $rows[] = $r; }
}

// ---- CSV download (no names, no emails) ----
if ($table_ok && isset($_GET['export'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="neumed-sus-feedback.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // so Excel reads it correctly
    fputcsv($out, array_merge(['role', 'date'], array_map(function ($n) { return "Q$n"; }, array_keys($questions)), ['SUS score', 'comments']));
    foreach ($rows as $r) {
        $line = [$r['role'], $r['created_at']];
        foreach ($questions as $n => $_) { $line[] = $r['q' . $n]; }
        $line[] = $r['sus_score'];
        $line[] = $r['comments'];
        fputcsv($out, $line);
    }
    fclose($out);
    exit();
}

$count = count($rows);
$avg = $count ? array_sum(array_column($rows, 'sus_score')) / $count : 0;
$perQ = [];
foreach ($questions as $n => $_) {
    $perQ[$n] = $count ? array_sum(array_column($rows, 'q' . $n)) / $count : 0;
}
$byRole = [];
foreach ($rows as $r) { $byRole[$r['role']][] = (float)$r['sus_score']; }

function sus_label(float $s): string {
    if ($s >= 80.3) return 'Excellent';
    if ($s >= 68)   return 'Good (above the usual average)';
    if ($s >= 51)   return 'OK (below the usual average)';
    return 'Poor';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#137a3a">
    <title>Feedback results | NEUMed</title>
    <?php include 'includes/pwa_head.php'; ?>
    <script src="js/theme.js"></script>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="css/app.css">
</head>
<body class="app no-dock">

    <header class="n-sticky">
        <div class="n-topbar">
            <a href="admin_dashboard.php" class="n-iconbtn" aria-label="Back"><i class="fas fa-arrow-left" aria-hidden="true"></i></a>
            <h1 class="title">Feedback results</h1>
        </div>
    </header>

    <main class="n-page pt-4">

    <?php if (!$table_ok): ?>
        <div class="n-notice warn"><i class="fas fa-triangle-exclamation mt-1" aria-hidden="true"></i><span>Run <strong>migration_09.sql</strong> first.</span></div>
    <?php elseif (!$count): ?>
        <div class="n-empty">
            <div class="bubble"><i class="fas fa-comments" aria-hidden="true"></i></div>
            <h2>No feedback yet</h2>
            <p class="small mb-0">Ask your testers to open <strong>Profile, then Give feedback</strong>.</p>
        </div>
    <?php else: ?>

        <section class="n-card p-4 text-center mb-3 rise">
            <div class="n-score"><strong><?= number_format($avg, 1) ?></strong><span>out of 100</span></div>
            <div class="fw-bold"><?= h(sus_label($avg)) ?></div>
            <div class="muted small mt-1">Average SUS score from <?= $count ?> response<?= $count === 1 ? '' : 's' ?></div>
            <p class="muted small mt-3 mb-0">The SUS is a score from 0 to 100, <strong>not a percentage</strong>. Around 68 is the usual average for software.</p>
        </section>

        <?php if (count($byRole) > 1): ?>
        <section class="n-card p-4 mb-3 rise" style="--i:1">
            <h2 class="fw-bold mb-3" style="font-size: 1.05rem;">By role</h2>
            <?php foreach ($byRole as $roleName => $scores): $a = array_sum($scores) / count($scores); ?>
                <div class="d-flex justify-content-between small fw-bold mb-1"><span><?= h($roleName) ?> (<?= count($scores) ?>)</span><span><?= number_format($a, 1) ?></span></div>
                <div class="n-meter mb-3"><div style="width: <?= round($a) ?>%"></div></div>
            <?php endforeach; ?>
        </section>
        <?php endif; ?>

        <section class="n-card p-4 mb-3 rise" style="--i:2">
            <h2 class="fw-bold mb-1" style="font-size: 1.05rem;">Average answer per statement</h2>
            <p class="muted small">From 1 (strongly disagree) to 5 (strongly agree). On the odd statements higher is better, on the even statements lower is better.</p>
            <?php foreach ($questions as $n => $text): ?>
                <div class="mb-3">
                    <div class="d-flex justify-content-between small fw-bold mb-1">
                        <span><?= $n ?>. <?= h($text) ?></span><span><?= number_format($perQ[$n], 1) ?></span>
                    </div>
                    <div class="n-meter"><div style="width: <?= round($perQ[$n] / 5 * 100) ?>%"></div></div>
                </div>
            <?php endforeach; ?>
        </section>

        <section class="n-card p-4 mb-3 rise" style="--i:3">
            <h2 class="fw-bold mb-3" style="font-size: 1.05rem;">Comments</h2>
            <?php $any = false; foreach ($rows as $r): if (trim((string)$r['comments']) === '') continue; $any = true; ?>
                <div class="py-2" style="border-top: 1px solid var(--border);">
                    <div style="white-space: pre-line; font-size: .9rem;"><?= h($r['comments']) ?></div>
                    <small class="muted"><?= h($r['role']) ?> &middot; <?= h(date('M j, Y', strtotime($r['created_at']))) ?> &middot; SUS <?= h($r['sus_score']) ?></small>
                </div>
            <?php endforeach; ?>
            <?php if (!$any): ?><p class="muted small mb-0">No written comments yet.</p><?php endif; ?>
        </section>

        <a href="feedback_results.php?export=csv" class="n-btn n-btn-primary n-btn-block"><i class="fas fa-file-csv" aria-hidden="true"></i> Download as CSV (for Excel)</a>
        <p class="muted small text-center mt-2">The file has no names or emails, only the role, answers, score and comment.</p>

    <?php endif; ?>
    </main>

    <?php include 'includes/app_foot.php'; ?>
</body>
</html>