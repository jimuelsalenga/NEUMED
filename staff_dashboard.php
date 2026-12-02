<?php
require_once 'includes/security.php';
require_once 'includes/db_conn.php';
require_once 'includes/helpers.php';
require_once 'includes/status.php';
require_once 'includes/staff.php';
require_login(['Medical Staff']);

$me    = (int)$_SESSION['user_id'];
$first = explode(' ', trim($_SESSION['fullname']))[0];
staff_sync_clearance($conn);
$photo_col = has_column($conn, 'users', 'photo_path');
$flash = staff_flash_get();

// ---- Numbers for the tiles and tabs ----
$counts = ['pending' => 0, 'approved' => 0, 'resubmit' => 0];
$res = $conn->query("SELECT s.status, COUNT(*) AS c FROM submissions s JOIN users u ON u.id = s.student_id WHERE u.role = 'Student' GROUP BY s.status");
while ($r = $res->fetch_assoc()) {
    if ($r['status'] === 'Pending')       $counts['pending']  += (int)$r['c'];
    elseif ($r['status'] === 'Approved')  $counts['approved'] += (int)$r['c'];
    else                                  $counts['resubmit'] += (int)$r['c'];
}
$counts['all'] = $counts['pending'] + $counts['approved'] + $counts['resubmit'];

$oldest = $conn->query("SELECT MIN(uploaded_at) AS t FROM submissions WHERE status = 'Pending'")->fetch_assoc()['t'] ?? null;
[$oldest_text, $oldest_tone] = $oldest ? waiting_label($oldest) : ['None', 'idle'];
$oldest_text = $oldest ? str_replace('Waiting ', '', $oldest_text) : 'None';

$mine_today = 0;
if (has_column($conn, 'submissions', 'reviewed_by')) {
    $stmt = $conn->prepare("SELECT COUNT(*) AS c FROM submissions WHERE reviewed_by = ? AND DATE(reviewed_at) = CURDATE()");
    $stmt->bind_param('i', $me);
    $stmt->execute();
    $mine_today = (int)$stmt->get_result()->fetch_assoc()['c'];
    $stmt->close();
}

$next_id = next_pending_id($conn, 0);

// ---- Filters ----
$tabs = ['pending' => 'Pending', 'resubmit' => 'Sent back', 'approved' => 'Approved', 'all' => 'All'];
$tab  = $_GET['tab'] ?? 'pending';
if (!isset($tabs[$tab])) $tab = 'pending';
$q    = trim($_GET['q'] ?? '');
$type = trim($_GET['type'] ?? '');
$sort = $_GET['sort'] ?? ($tab === 'pending' ? 'oldest' : 'newest');
$sort = ($sort === 'oldest') ? 'oldest' : 'newest';
$page = max(1, (int)($_GET['page'] ?? 1));
$per  = 15;

$type_ok = [];
$res = $conn->query("SELECT req_name FROM requirements WHERE is_active = 1 ORDER BY id ASC");
while ($r = $res->fetch_assoc()) { $type_ok[$r['req_name']] = true; }
if ($type !== '' && !isset($type_ok[$type])) $type = '';

$where = ["u.role = 'Student'"];
$types = '';
$params = [];
if ($tab === 'pending')       $where[] = "s.status = 'Pending'";
elseif ($tab === 'approved')  $where[] = "s.status = 'Approved'";
elseif ($tab === 'resubmit')  $where[] = "s.status NOT IN ('Pending', 'Approved')";
if ($q !== '') {
    $where[] = "(u.fullname LIKE ? OR u.student_number LIKE ?)";
    $like = '%' . $q . '%';
    $types .= 'ss';
    array_push($params, $like, $like);
}
if ($type !== '') {
    $where[] = "s.document_type = ?";
    $types .= 's';
    $params[] = $type;
}

$order  = ($sort === 'oldest') ? 'ASC' : 'DESC';
$limit  = $per + 1;               // one extra row tells us if there is a next page
$offset = ($page - 1) * $per;
$photo_sel = $photo_col ? "(u.photo_path IS NOT NULL AND u.photo_path <> '')" : "0";

$sql = "SELECT s.id, s.document_type, s.status, s.uploaded_at, s.reviewed_at,
               u.id AS uid, u.fullname, u.student_number, u.course, u.year, $photo_sel AS has_photo
          FROM submissions s JOIN users u ON u.id = s.student_id
         WHERE " . implode(' AND ', $where) . "
         ORDER BY s.uploaded_at $order
         LIMIT $limit OFFSET $offset";
$stmt = $conn->prepare($sql);
if ($types !== '') $stmt->bind_param($types, ...$params);
$stmt->execute();
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();
$has_more = count($rows) > $per;
$rows = array_slice($rows, 0, $per);

function dash_url(array $over = []): string {
    global $tab, $q, $type, $sort;
    $base = array_filter(['tab' => $tab, 'q' => $q, 'type' => $type, 'sort' => $sort], function ($v) { return $v !== '' && $v !== null; });
    return 'staff_dashboard.php?' . http_build_query(array_merge($base, $over));
}

$heat = compliance_heatmap($conn);
$style_of = ['success' => 'ok', 'warning' => 'wait', 'danger' => 'bad', 'secondary' => 'idle'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#137a3a">
    <title>Staff Portal | NEUMed</title>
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
            <span class="n-pill ok ms-1">Staff</span>
        </div>
    </header>

    <main class="n-page">

        <section class="pt-4 pb-3 rise">
            <p class="muted small fw-bold mb-1">University Clinic</p>
            <h1 class="fw-bold m-0" style="font-size: 1.7rem;">Hi, <?= h($first) ?> 👋</h1>
        </section>

        <!-- Numbers -->
        <section class="n-stats rise" style="--i:1">
            <div class="n-card n-stat"><div class="v"><?= $counts['pending'] ?></div><div class="l">Waiting for review</div></div>
            <div class="n-card n-stat <?= $oldest_tone === 'bad' ? 'alert-bad' : ($oldest_tone === 'wait' ? 'alert-wait' : '') ?>"><div class="v"><?= h($oldest_text) ?></div><div class="l">Longest wait</div></div>
            <div class="n-card n-stat"><div class="v"><?= $mine_today ?></div><div class="l">Reviewed by you today</div></div>
            <div class="n-card n-stat"><div class="v"><?= $counts['resubmit'] ?></div><div class="l">Sent back to students</div></div>
        </section>

        <?php if ($next_id): ?>
            <a href="review_document.php?id=<?= $next_id ?>" class="n-btn n-btn-primary n-btn-block mt-3 rise" style="--i:2">
                <i class="fas fa-forward" aria-hidden="true"></i> Review next in queue
            </a>
        <?php endif; ?>

        <!-- Tools -->
        <h2 class="n-section-title">Tools</h2>
        <section class="n-tools rise" style="--i:3">
            <a href="bulk_notifications.php" class="n-card n-tool"><span class="n-bubble wait"><i class="fas fa-bell" aria-hidden="true"></i></span><span class="t">Send reminders</span></a>
            <a href="escalation_workflow.php" class="n-card n-tool"><span class="n-bubble bad"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i></span><span class="t">Follow up</span></a>
            <a href="student_list.php" class="n-card n-tool"><span class="n-bubble ok"><i class="fas fa-users" aria-hidden="true"></i></span><span class="t">Student list</span></a>
            <a href="emergency_override.php" class="n-card n-tool"><span class="n-bubble bad"><i class="fas fa-bolt" aria-hidden="true"></i></span><span class="t">Emergency access</span></a>
        </section>

        <!-- Heatmap -->
        <h2 class="n-section-title">Who is cleared</h2>
        <details class="n-card n-clinic rise" style="--i:4">
            <summary>
                <span class="n-bubble ok"><i class="fas fa-chart-simple" aria-hidden="true"></i></span>
                <div><div class="fw-bold" style="font-size:.95rem;">Clearance by program</div><div class="muted" style="font-size:.75rem;">Tap to see each program and year</div></div>
                <i class="fas fa-chevron-down chev" aria-hidden="true"></i>
            </summary>
            <div class="detail">
                <?php if ($heat): foreach ($heat as $h): ?>
                    <div class="mt-3">
                        <div class="d-flex justify-content-between small fw-bold mb-1"><span><?= h($h['label']) ?></span><span><?= $h['cleared'] ?>/<?= $h['total'] ?> &middot; <?= $h['pct'] ?>%</span></div>
                        <div class="n-meter"><div style="width: <?= $h['pct'] ?>%"></div></div>
                    </div>
                <?php endforeach; else: ?>
                    <p class="muted small mt-3 mb-0">No students yet.</p>
                <?php endif; ?>
            </div>
        </details>

        <!-- Queue -->
        <h2 class="n-section-title">Documents</h2>

        <nav class="n-tabs mb-2" aria-label="Filter by status">
            <?php foreach ($tabs as $key => $label): $active = ($key === $tab); ?>
                <a href="<?= h(dash_url(['tab' => $key, 'page' => 1, 'sort' => ''])) ?>" class="n-tab<?= $active ? ' active' : '' ?>" data-key="<?= $key ?>" <?= $active ? 'aria-current="true"' : '' ?>>
                    <?= h($label) ?> <span class="tc">(<?= $counts[$key] ?>)</span>
                </a>
            <?php endforeach; ?>
        </nav>

        <form method="GET" action="staff_dashboard.php" class="n-filter">
            <input type="hidden" name="tab" value="<?= h($tab) ?>">
            <div class="n-search">
                <i class="fas fa-magnifying-glass" aria-hidden="true"></i>
                <input type="search" name="q" value="<?= h($q) ?>" class="form-control n-control" placeholder="Search name or student number" aria-label="Search students">
            </div>
            <div class="two">
                <select name="type" class="form-select n-control" aria-label="Document type" onchange="this.form.submit()">
                    <option value="">All documents</option>
                    <?php foreach ($type_ok as $name => $_): ?><option value="<?= h($name) ?>" <?= $type === $name ? 'selected' : '' ?>><?= h($name) ?></option><?php endforeach; ?>
                </select>
                <select name="sort" class="form-select n-control" aria-label="Sort" onchange="this.form.submit()">
                    <option value="oldest" <?= $sort === 'oldest' ? 'selected' : '' ?>>Oldest first</option>
                    <option value="newest" <?= $sort === 'newest' ? 'selected' : '' ?>>Newest first</option>
                </select>
            </div>
        </form>

        <?php if ($rows): foreach ($rows as $i => $r):
            $style = $style_of[status_color($r['status'])] ?? 'idle';
            [$wtext, $wtone] = waiting_label($r['uploaded_at']);
        ?>
            <div class="n-card mb-3 rise" style="--i: <?= min($i, 6) ?>">
                <div class="n-item">
                    <?= avatar_html((int)$r['uid'], $r['fullname'], (bool)$r['has_photo'], 46) ?>
                    <div class="flex-fill" style="min-width:0;">
                        <div class="title"><?= h($r['fullname']) ?></div>
                        <div class="sub"><?= h($r['document_type']) ?> &middot; <?= h($r['course']) ?> <?= h($r['year']) ?></div>
                        <span class="n-pill <?= $style ?>"><?= h(status_label($r['status'])) ?></span>
                        <?php if ($r['status'] === 'Pending'): ?><span class="n-pill <?= $wtone ?>"><?= h($wtext) ?></span><?php endif; ?>
                    </div>
                    <a href="review_document.php?id=<?= (int)$r['id'] ?>" class="n-btn <?= $r['status'] === 'Pending' ? 'n-btn-primary' : 'n-btn-ghost' ?> n-btn-sm"><?= $r['status'] === 'Pending' ? 'Review' : 'Open' ?></a>
                </div>
            </div>
        <?php endforeach; else: ?>
            <div class="n-empty">
                <div class="bubble"><i class="fas fa-<?= $tab === 'pending' && !$q && !$type ? 'check' : 'folder-open' ?>" aria-hidden="true"></i></div>
                <h2><?= $tab === 'pending' && !$q && !$type ? "You're all caught up" : 'Nothing found' ?></h2>
                <p class="small mb-0"><?= $tab === 'pending' && !$q && !$type ? 'No documents are waiting for review.' : 'Try a different search or filter.' ?></p>
            </div>
        <?php endif; ?>

        <?php if ($page > 1 || $has_more): ?>
            <div class="d-flex gap-2 mb-4">
                <?php if ($page > 1): ?><a href="<?= h(dash_url(['page' => $page - 1])) ?>" class="n-btn n-btn-ghost flex-fill"><i class="fas fa-arrow-left" aria-hidden="true"></i> Newer</a><?php endif; ?>
                <?php if ($has_more): ?><a href="<?= h(dash_url(['page' => $page + 1])) ?>" class="n-btn n-btn-ghost flex-fill">More <i class="fas fa-arrow-right" aria-hidden="true"></i></a><?php endif; ?>
            </div>
        <?php endif; ?>

    </main>

    <?php if ($flash): ?><span data-toast="<?= h($flash[1]) ?>" data-toast-icon="<?= h($flash[0]) ?>" hidden></span><?php endif; ?>

    <?php staff_nav(); ?>
    <script src="js/app.js"></script>
</body>
</html>