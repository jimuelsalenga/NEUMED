<?php
require_once 'includes/security.php';
require_once 'includes/db_conn.php';
require_once 'includes/helpers.php';
require_once 'includes/courses.php';
require_once 'includes/staff.php';
require_login(['Medical Staff', 'Admin']);

staff_sync_clearance($conn);
$photo_col = has_column($conn, 'users', 'photo_path');
$photo_sel = $photo_col ? "(u.photo_path IS NOT NULL AND u.photo_path <> '')" : "0";

// ---- Filters ----
$q       = trim($_GET['q'] ?? '');
$program = trim($_GET['program'] ?? '');
$year    = trim($_GET['year'] ?? '');
$status  = $_GET['status'] ?? 'all';
if (!in_array($status, ['all', 'cleared', 'pending'], true)) $status = 'all';
if ($program !== '' && !in_array($program, $courses, true)) $program = '';
if ($year !== '' && !in_array($year, $year_levels, true)) $year = '';

$where = ["u.role = 'Student'"];
$types = '';
$params = [];
if ($q !== '') {
    $where[] = "(u.fullname LIKE ? OR u.student_number LIKE ?)";
    $like = '%' . $q . '%';
    $types .= 'ss';
    array_push($params, $like, $like);
}
if ($program !== '') { $where[] = "u.course = ?"; $types .= 's'; $params[] = $program; }
if ($year !== '')    { $where[] = "u.year = ?";   $types .= 's'; $params[] = $year; }
if ($status === 'cleared') $where[] = "u.clearance_status = 'Cleared'";
if ($status === 'pending') $where[] = "u.clearance_status <> 'Cleared'";
$where_sql = implode(' AND ', $where);

function run(mysqli $conn, string $sql, string $types, array $params): mysqli_result {
    $stmt = $conn->prepare($sql);
    if ($types !== '') $stmt->bind_param($types, ...$params);
    $stmt->execute();
    return $stmt->get_result();
}

$cleared_on_sql = "(SELECT MAX(COALESCE(s.reviewed_at, s.uploaded_at)) FROM submissions s
                     JOIN requirements r ON r.req_name = s.document_type AND r.is_active = 1
                    WHERE s.student_id = u.id AND s.status = 'Approved')";
$base_select = "SELECT u.id, u.fullname, u.student_number, u.course, u.year, u.clearance_status, $photo_sel AS has_photo,
                       IF(u.clearance_status = 'Cleared', $cleared_on_sql, NULL) AS cleared_on
                  FROM users u WHERE $where_sql ORDER BY u.course ASC, u.year ASC, u.fullname ASC";

// ---- CSV download for the enrollment office ----
if (isset($_GET['export'])) {
    audit_log($conn, 'export_students', "status=$status program=$program year=$year");
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="neumed-students-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Student number', 'Name', 'Program', 'Year', 'Clearance', 'Cleared on']);
    $res = run($conn, $base_select, $types, $params);
    while ($r = $res->fetch_assoc()) {
        fputcsv($out, [$r['student_number'], $r['fullname'], $r['course'], $r['year'], $r['clearance_status'] === 'Cleared' ? 'Cleared' : 'Not cleared', $r['cleared_on'] ? date('Y-m-d', strtotime($r['cleared_on'])) : '']);
    }
    fclose($out);
    exit();
}

$print = isset($_GET['print']);
$page  = max(1, (int)($_GET['page'] ?? 1));
$per   = 25;

$summary = run($conn, "SELECT COUNT(*) AS total, COALESCE(SUM(u.clearance_status = 'Cleared'), 0) AS cleared FROM users u WHERE $where_sql", $types, $params)->fetch_assoc();
$total   = (int)$summary['total'];
$cleared_n = (int)$summary['cleared'];

$limit_sql = $print ? " LIMIT 3000" : " LIMIT " . ($per + 1) . " OFFSET " . (($page - 1) * $per);
$rows = run($conn, $base_select . $limit_sql, $types, $params)->fetch_all(MYSQLI_ASSOC);
$has_more = !$print && count($rows) > $per;
if (!$print) $rows = array_slice($rows, 0, $per);

function list_url(array $over = []): string {
    global $q, $program, $year, $status;
    $base = array_filter(['q' => $q, 'program' => $program, 'year' => $year, 'status' => $status === 'all' ? '' : $status], function ($v) { return $v !== ''; });
    return 'student_list.php?' . http_build_query(array_merge($base, $over));
}
$filters_text = trim(($program ?: 'All programs') . ' / ' . ($year ?: 'All years') . ' / ' . ($status === 'cleared' ? 'Cleared only' : ($status === 'pending' ? 'Not cleared only' : 'All students')));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#137a3a">
    <title>Students | NEUMed</title>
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

<?php if ($print): ?>
    <main class="n-page pt-3" style="max-width: 900px;">
        <div class="d-flex align-items-center gap-3 mb-3">
            <img src="img/logo.png" alt="" style="width:56px;height:56px;">
            <div>
                <div class="fw-bold" style="font-size:1.2rem;">New Era University: Student clearance list</div>
                <div class="small muted"><?= h($filters_text) ?> &middot; <?= $total ?> students, <?= $cleared_n ?> cleared &middot; Printed <?= h(date('F j, Y')) ?></div>
            </div>
        </div>
        <table class="table table-sm">
            <thead><tr><th>Student no.</th><th>Name</th><th>Program</th><th>Year</th><th>Clearance</th><th>Cleared on</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): ?>
                <tr><td><?= h($r['student_number']) ?></td><td><?= h($r['fullname']) ?></td><td><?= h($r['course']) ?></td><td><?= h($r['year']) ?></td>
                    <td><?= $r['clearance_status'] === 'Cleared' ? 'Cleared' : 'Not cleared' ?></td>
                    <td><?= $r['cleared_on'] ? h(date('M j, Y', strtotime($r['cleared_on']))) : '' ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <p class="no-print"><button class="n-btn n-btn-primary" onclick="window.print()"><i class="fas fa-print"></i> Print</button> <a class="n-btn n-btn-ghost" href="<?= h(list_url()) ?>">Back</a></p>
    </main>
    <script>window.addEventListener('load', function () { setTimeout(function () { window.print(); }, 400); });</script>
</body></html>
<?php exit(); endif; ?>

    <header class="n-sticky">
        <div class="n-topbar">
            <a href="<?= h(home_for_role($_SESSION['role'])) ?>" class="n-iconbtn" aria-label="Back"><i class="fas fa-arrow-left" aria-hidden="true"></i></a>
            <h1 class="title">Students</h1>
            <span class="n-pill ok"><?= $total ?></span>
        </div>
    </header>

    <main class="n-page pt-3">

        <form method="GET" action="student_list.php" class="n-filter">
            <div class="n-search">
                <i class="fas fa-magnifying-glass" aria-hidden="true"></i>
                <input type="search" name="q" value="<?= h($q) ?>" class="form-control n-control" placeholder="Search name or student number" aria-label="Search students">
            </div>
            <select name="program" class="form-select n-control" aria-label="Program" onchange="this.form.submit()">
                <option value="">All programs</option>
                <?php foreach ($courses as $c): ?><option value="<?= h($c) ?>" <?= $program === $c ? 'selected' : '' ?>><?= h($c) ?></option><?php endforeach; ?>
            </select>
            <div class="two">
                <select name="year" class="form-select n-control" aria-label="Year level" onchange="this.form.submit()">
                    <option value="">All years</option>
                    <?php foreach ($year_levels as $y): ?><option value="<?= h($y) ?>" <?= $year === $y ? 'selected' : '' ?>><?= h($y) ?></option><?php endforeach; ?>
                </select>
                <select name="status" class="form-select n-control" aria-label="Clearance" onchange="this.form.submit()">
                    <option value="all" <?= $status === 'all' ? 'selected' : '' ?>>Everyone</option>
                    <option value="cleared" <?= $status === 'cleared' ? 'selected' : '' ?>>Cleared</option>
                    <option value="pending" <?= $status === 'pending' ? 'selected' : '' ?>>Not cleared</option>
                </select>
            </div>
        </form>

        <div class="d-flex gap-2 mb-3">
            <a href="<?= h(list_url(['export' => 1])) ?>" class="n-btn n-btn-ghost n-btn-sm flex-fill"><i class="fas fa-file-csv" aria-hidden="true"></i> Download CSV</a>
            <a href="<?= h(list_url(['print' => 1])) ?>" target="_blank" rel="noopener" class="n-btn n-btn-ghost n-btn-sm flex-fill"><i class="fas fa-print" aria-hidden="true"></i> Print list</a>
        </div>
        <p class="muted small text-center mb-3"><?= $cleared_n ?> of <?= $total ?> cleared<?= $total ? ' (' . round($cleared_n / $total * 100) . '%)' : '' ?></p>

        <?php if ($rows): foreach ($rows as $i => $r): $ok = ($r['clearance_status'] === 'Cleared'); ?>
            <a href="student_history.php?id=<?= (int)$r['id'] ?>" class="n-card n-item mb-3 rise" style="--i: <?= min($i, 6) ?>">
                <?= avatar_html((int)$r['id'], $r['fullname'], (bool)$r['has_photo'], 46) ?>
                <div class="flex-fill" style="min-width:0;">
                    <div class="title"><?= h($r['fullname']) ?></div>
                    <div class="sub"><?= h($r['student_number'] ?: 'No number') ?> &middot; <?= h($r['course']) ?> <?= h($r['year']) ?></div>
                    <span class="n-pill <?= $ok ? 'ok' : 'wait' ?>"><i class="fas <?= $ok ? 'fa-circle-check' : 'fa-clock' ?>" aria-hidden="true"></i> <?= $ok ? 'Cleared' : 'Not cleared' ?></span>
                </div>
                <i class="fas fa-chevron-right muted small" aria-hidden="true"></i>
            </a>
        <?php endforeach; else: ?>
            <div class="n-empty"><div class="bubble"><i class="fas fa-users" aria-hidden="true"></i></div><h2>No students found</h2><p class="small mb-0">Try a different search or filter.</p></div>
        <?php endif; ?>

        <?php if ($page > 1 || $has_more): ?>
            <div class="d-flex gap-2 mb-4">
                <?php if ($page > 1): ?><a href="<?= h(list_url(['page' => $page - 1])) ?>" class="n-btn n-btn-ghost flex-fill"><i class="fas fa-arrow-left" aria-hidden="true"></i> Previous</a><?php endif; ?>
                <?php if ($has_more): ?><a href="<?= h(list_url(['page' => $page + 1])) ?>" class="n-btn n-btn-ghost flex-fill">Next <i class="fas fa-arrow-right" aria-hidden="true"></i></a><?php endif; ?>
            </div>
        <?php endif; ?>
    </main>

    <?php staff_nav(); ?>
    <script src="js/app.js"></script>
</body>
</html>