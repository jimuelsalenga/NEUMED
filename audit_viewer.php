<?php
require_once 'includes/security.php';
require_once 'includes/db_conn.php';
require_once 'includes/helpers.php';
require_once 'includes/admin.php';
require_login(['Admin']);

$table_ok = table_exists($conn, 'audit_log');

$action = trim($_GET['action'] ?? '');
$q      = trim($_GET['q'] ?? '');
$from   = trim($_GET['from'] ?? '');
$to     = trim($_GET['to'] ?? '');
if ($from !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) $from = '';
if ($to !== ''   && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to))   $to = '';
$page = max(1, (int)($_GET['page'] ?? 1));
$per  = 30;

$actions = [];
$rows = [];
$has_more = false;

if ($table_ok) {
    $res = $conn->query("SELECT DISTINCT action FROM audit_log ORDER BY action ASC");
    while ($r = $res->fetch_assoc()) { $actions[] = $r['action']; }
    if ($action !== '' && !in_array($action, $actions, true)) $action = '';

    $where = ['1 = 1'];
    $types = '';
    $params = [];
    if ($action !== '') { $where[] = 'a.action = ?'; $types .= 's'; $params[] = $action; }
    if ($q !== '') {
        $where[] = '(u.fullname LIKE ? OR u.email LIKE ? OR a.details LIKE ?)';
        $like = '%' . $q . '%';
        $types .= 'sss';
        array_push($params, $like, $like, $like);
    }
    if ($from !== '') { $where[] = 'a.created_at >= ?'; $types .= 's'; $params[] = $from . ' 00:00:00'; }
    if ($to !== '')   { $where[] = 'a.created_at <= ?'; $types .= 's'; $params[] = $to . ' 23:59:59'; }

    $base = "SELECT a.id, a.action, a.details, a.ip_address, a.created_at, u.fullname, u.role
               FROM audit_log a LEFT JOIN users u ON u.id = a.user_id
              WHERE " . implode(' AND ', $where) . " ORDER BY a.id DESC";

    // ---- CSV download ----
    if (isset($_GET['export'])) {
        audit_log($conn, 'export_audit_log', 'activity log downloaded');
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="neumed-activity-log-' . date('Y-m-d') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Time', 'Person', 'Role', 'Action', 'Details', 'IP address']);
        $stmt = $conn->prepare($base . " LIMIT 5000");
        if ($types !== '') $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($r = $result->fetch_assoc()) {
            fputcsv($out, [$r['created_at'], $r['fullname'] ?: 'Deleted or system', $r['role'], $r['action'], $r['details'], $r['ip_address']]);
        }
        fclose($out);
        exit();
    }

    $stmt = $conn->prepare($base . " LIMIT " . ($per + 1) . " OFFSET " . (($page - 1) * $per));
    if ($types !== '') $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $has_more = count($rows) > $per;
    $rows = array_slice($rows, 0, $per);
}

function log_url(array $over = []): string {
    global $action, $q, $from, $to;
    $base = array_filter(['action' => $action, 'q' => $q, 'from' => $from, 'to' => $to], function ($v) { return $v !== ''; });
    return 'audit_viewer.php?' . http_build_query(array_merge($base, $over));
}
function action_tone(string $a): string {
    if (strpos($a, 'emergency') === 0 || strpos($a, 'delet') !== false || $a === 'reset_password') return 'bad';
    if ($a === 'view_document' || strpos($a, 'send_back') === 0 || strpos($a, 'export') === 0) return 'wait';
    if (strpos($a, 'approve') === 0 || $a === 'login') return 'ok';
    return 'idle';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#137a3a">
    <title>Activity log | NEUMed</title>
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
            <h1 class="title">Activity log</h1>
        </div>
    </header>

    <main class="n-page pt-3">

        <?php if (!$table_ok): ?>
            <div class="n-notice bad"><i class="fas fa-triangle-exclamation mt-1" aria-hidden="true"></i><span>Run <strong>migration_02.sql</strong> in phpMyAdmin first.</span></div>
        <?php else: ?>

        <p class="muted small mb-3">A record of who opened medical documents, who approved or sent back documents, and what the Admin changed.</p>

        <form method="GET" action="audit_viewer.php" class="n-filter">
            <div class="n-search">
                <i class="fas fa-magnifying-glass" aria-hidden="true"></i>
                <input type="search" name="q" value="<?= h($q) ?>" class="form-control n-control" placeholder="Search a person or detail" aria-label="Search the log">
            </div>
            <select name="action" class="form-select n-control" aria-label="Action" onchange="this.form.submit()">
                <option value="">All actions</option>
                <?php foreach ($actions as $a): ?><option value="<?= h($a) ?>" <?= $action === $a ? 'selected' : '' ?>><?= h(ucfirst(str_replace('_', ' ', $a))) ?></option><?php endforeach; ?>
            </select>
            <div class="two">
                <div><label class="n-label" for="from">From</label><input type="date" id="from" name="from" value="<?= h($from) ?>" class="form-control n-control"></div>
                <div><label class="n-label" for="to">To</label><input type="date" id="to" name="to" value="<?= h($to) ?>" class="form-control n-control"></div>
            </div>
            <button type="submit" class="n-btn n-btn-primary">Apply</button>
        </form>

        <a href="<?= h(log_url(['export' => 1])) ?>" class="n-btn n-btn-ghost n-btn-sm n-btn-block mb-3"><i class="fas fa-file-csv" aria-hidden="true"></i> Download CSV</a>

        <?php foreach ($rows as $i => $r): ?>
            <div class="n-card p-3 mb-2 rise" style="--i: <?= min($i, 6) ?>">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <span class="n-pill <?= action_tone($r['action']) ?>"><?= h(ucfirst(str_replace('_', ' ', $r['action']))) ?></span>
                    <span class="muted" style="font-size:.72rem; text-align:right;"><?= h(date('M j, Y g:i A', strtotime($r['created_at']))) ?></span>
                </div>
                <div class="fw-bold small mt-2"><?= h($r['fullname'] ?: 'Deleted account or system') ?><?= $r['role'] ? ' <span class="muted">(' . h($r['role']) . ')</span>' : '' ?></div>
                <?php if (!empty($r['details'])): ?><div class="muted small mt-1"><?= h($r['details']) ?></div><?php endif; ?>
                <?php if (!empty($r['ip_address'])): ?><div class="muted" style="font-size:.7rem;" ><i class="fas fa-network-wired me-1" aria-hidden="true"></i><?= h($r['ip_address']) ?></div><?php endif; ?>
            </div>
        <?php endforeach; ?>

        <?php if (!$rows): ?>
            <div class="n-empty"><div class="bubble"><i class="fas fa-clipboard-list" aria-hidden="true"></i></div><h2>Nothing found</h2><p class="small mb-0">Try a different filter.</p></div>
        <?php endif; ?>

        <?php if ($page > 1 || $has_more): ?>
            <div class="d-flex gap-2 mb-4 mt-3">
                <?php if ($page > 1): ?><a href="<?= h(log_url(['page' => $page - 1])) ?>" class="n-btn n-btn-ghost flex-fill"><i class="fas fa-arrow-left" aria-hidden="true"></i> Newer</a><?php endif; ?>
                <?php if ($has_more): ?><a href="<?= h(log_url(['page' => $page + 1])) ?>" class="n-btn n-btn-ghost flex-fill">Older <i class="fas fa-arrow-right" aria-hidden="true"></i></a><?php endif; ?>
            </div>
        <?php endif; ?>

        <?php endif; ?>
    </main>

    <?php staff_nav(); ?>
    <script src="js/app.js"></script>
</body>
</html>