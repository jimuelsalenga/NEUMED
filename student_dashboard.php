<?php
require_once 'includes/security.php';
require_once 'includes/db_conn.php';
require_once 'includes/status.php';
require_once 'includes/home_data.php';
require_login(['Student']);

$student_id = (int)$_SESSION['user_id'];
$first_name = explode(' ', trim($_SESSION['fullname']))[0];

// This student's submissions, keyed by requirement name
$subs = [];
$stmt = $conn->prepare("SELECT * FROM submissions WHERE student_id = ?");
$stmt->bind_param('i', $student_id);
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) {
    $subs[$row['document_type']] = $row;
}
$stmt->close();

// Active requirements
$requirements = [];
$res = $conn->query("SELECT * FROM requirements WHERE is_active = 1 ORDER BY id ASC");
while ($row = $res->fetch_assoc()) {
    $requirements[] = $row;
}

// Progress numbers + the next thing the student should do
$total = count($requirements);
$approved = $pending = $resubmit = 0;
$next = null;
foreach ($requirements as $req) {
    $st = $subs[$req['req_name']]['status'] ?? null;
    if ($st === 'Approved')      $approved++;
    elseif (is_resubmit($st))    $resubmit++;
    elseif ($st)                 $pending++;

    if ($next === null && (!$st || is_resubmit($st))) {
        $next = ['name' => $req['req_name'], 'resubmit' => is_resubmit($st)];
    }
}
$progress = $total ? (int)round($approved / $total * 100) : 0;
$cleared  = $total > 0 && $approved === $total;
$ring_off = round(264 * (1 - $progress / 100), 1);

if ($cleared) {
    $hero_title = "You're medically cleared";
    $hero_sub   = 'All requirements are approved. Show your Medical ID when you need it.';
} elseif ($resubmit > 0) {
    $hero_title = 'Action needed';
    $hero_sub   = ($resubmit === 1 ? '1 document needs' : "$resubmit documents need") . ' to be resubmitted.';
} elseif ($total > 0 && $pending === $total - $approved && $pending > 0) {
    $hero_title = 'Sit tight';
    $hero_sub   = 'The clinic is reviewing your documents.';
} else {
    $hero_title = 'Almost there';
    $hero_sub   = "$approved of $total requirements approved" . ($pending > 0 ? ", $pending in review." : '.');
}

// Unread notifications
$stmt = $conn->prepare("SELECT COUNT(*) AS c FROM notifications WHERE user_id = ? AND is_read = 0");
$stmt->bind_param('i', $student_id);
$stmt->execute();
$unread = (int)$stmt->get_result()->fetch_assoc()['c'];
$stmt->close();

// Deadline (only while the student is not cleared yet) and clinic info
$deadline    = $cleared ? null : deadline_info($conn);
$clinic      = require __DIR__ . '/includes/clinic_config.php';
$clinic_open = clinic_open_now($clinic);

// Status color (from status.php) -> pill/bubble style
$style_of = ['success' => 'ok', 'warning' => 'wait', 'danger' => 'bad', 'secondary' => 'idle'];
$icon_of  = ['ok' => 'fa-check', 'wait' => 'fa-hourglass-half', 'bad' => 'fa-rotate-right', 'idle' => 'fa-file-arrow-up'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#137a3a">
    <title>Home | NEUMed</title>
    <?php include 'includes/pwa_head.php'; ?>
    <script src="js/theme.js"></script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="css/app.css">
    <noscript><style>#annTitle, #annList { display: none; }</style></noscript>
</head>
<body class="app" data-uid="<?= $student_id ?>" data-cleared="<?= $cleared ? '1' : '0' ?>">

    <div id="sync-status" class="d-none text-center py-2 small fw-bold" style="background: var(--text); color: var(--surface);" role="status">
        <i class="fas fa-triangle-exclamation me-1"></i> You're offline. Uploads won't work until you reconnect.
    </div>

    <header class="n-appbar">
        <div class="brand">
            <img src="img/logo.png" alt="">
            <span class="wordmark">NEU<em>Med</em></span>
        </div>
        <a href="notifications.php" class="n-iconbtn" aria-label="Notifications">
            <i class="fas fa-bell"></i>
            <?php if ($unread > 0): ?><span class="count"><?= $unread > 9 ? '9+' : $unread ?></span><?php endif; ?>
        </a>
    </header>

    <main class="n-page">

        <section class="pt-4 pb-3 rise">
            <p class="muted small fw-bold mb-1">Welcome back</p>
            <h1 class="fw-bold m-0" style="font-size: 1.9rem;">Hi, <?= h($first_name) ?> 👋</h1>
        </section>

        <!-- Install banners: js/pwa.js shows one only when it applies, and "Not now" hides it for good -->
        <div class="n-card p-3 mb-3" data-install-banner hidden>
            <div class="d-flex align-items-center gap-3">
                <span class="n-bubble ok"><i class="fas fa-download"></i></span>
                <div class="flex-fill">
                    <div class="fw-bold small">Install NEUMed</div>
                    <div class="muted" style="font-size: .75rem;">Open it from your home screen, like an app.</div>
                </div>
                <div class="d-flex flex-column gap-1">
                    <button type="button" class="n-btn n-btn-primary n-btn-sm" data-install>Install</button>
                    <button type="button" class="btn btn-link btn-sm text-decoration-none muted p-0" data-install-dismiss>Not now</button>
                </div>
            </div>
        </div>

        <div class="n-card p-3 mb-3" data-ios-banner hidden>
            <div class="d-flex align-items-center gap-3">
                <span class="n-bubble ok"><i class="fas fa-arrow-up-from-bracket"></i></span>
                <div class="flex-fill">
                    <div class="fw-bold small">Add NEUMed to your Home Screen</div>
                    <div class="muted" style="font-size: .75rem;">Tap <strong>Share</strong>, then <strong>Add to Home Screen</strong>.</div>
                </div>
                <button type="button" class="btn btn-link btn-sm text-decoration-none muted p-0" data-install-dismiss>Got it</button>
            </div>
        </div>

        <?php if ($deadline): ?>
        <!-- Deadline -->
        <div class="n-card n-deadline <?= $deadline['tone'] === 'ok' ? '' : $deadline['tone'] ?> mb-3 rise">
            <div class="n-bubble <?= $deadline['tone'] ?>"><i class="fas fa-calendar-day"></i></div>
            <div>
                <div class="when">Complete by <?= h($deadline['date']) ?></div>
                <div class="left">
                    <?php if ($deadline['days'] < 0): ?>
                        Overdue by <?= abs($deadline['days']) ?> day<?= abs($deadline['days']) === 1 ? '' : 's' ?>
                    <?php elseif ($deadline['days'] === 0): ?>
                        Due today
                    <?php else: ?>
                        <?= $deadline['days'] ?> day<?= $deadline['days'] === 1 ? '' : 's' ?> left
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($total > 0): ?>
        <!-- Progress hero -->
        <section class="n-hero-card <?= ($resubmit > 0 && !$cleared) ? 'bad' : '' ?> rise" style="--i:1">
            <div class="d-flex align-items-center gap-3">
                <div class="n-ring <?= $cleared ? 'done' : '' ?>" style="--off: <?= $ring_off ?>">
                    <svg width="96" height="96" viewBox="0 0 96 96" aria-hidden="true">
                        <circle class="track" cx="48" cy="48" r="42" fill="none" stroke-width="8"/>
                        <circle class="bar" cx="48" cy="48" r="42" fill="none" stroke-width="8"/>
                    </svg>
                    <div class="num" aria-label="<?= $approved ?> of <?= $total ?> requirements approved">
                        <span><?= $approved ?>/<?= $total ?></span><small>approved</small>
                    </div>
                </div>
                <div>
                    <div class="fw-bold" style="font-size: 1.15rem; line-height: 1.2;"><?= h($hero_title) ?></div>
                    <div class="small mt-1" style="opacity: .88;"><?= h($hero_sub) ?></div>
                </div>
            </div>

            <?php if ($cleared): ?>
                <a href="medical_id.php" class="n-btn n-btn-light n-btn-block mt-4"><i class="fas fa-id-card"></i> Show my Medical ID</a>
            <?php elseif ($next): ?>
                <a href="upload.php?type=<?= urlencode($next['name']) ?>" class="n-btn n-btn-light n-btn-block mt-4">
                    <i class="fas <?= $next['resubmit'] ? 'fa-rotate-right' : 'fa-cloud-arrow-up' ?>"></i>
                    <?= $next['resubmit'] ? 'Resubmit' : 'Upload' ?> <?= h($next['name']) ?>
                </a>
            <?php endif; ?>
        </section>

        <?php if ($cleared): ?>
        <a href="certificate.php" class="n-card d-flex align-items-center gap-3 p-3 mt-3 rise" style="--i:2">
            <div class="n-bubble ok"><i class="fas fa-award"></i></div>
            <div class="flex-fill">
                <div class="fw-bold small">Clearance certificate</div>
                <div class="muted" style="font-size: .75rem;">View, print, or save it as a PDF.</div>
            </div>
            <i class="fas fa-chevron-right muted small"></i>
        </a>
        <?php endif; ?>

        <?php if (!$cleared): ?>
        <a href="medical_id.php" class="n-card d-flex align-items-center gap-3 p-3 mt-3 rise" style="--i:2">
            <div class="n-bubble idle"><i class="fas fa-lock"></i></div>
            <div class="flex-fill">
                <div class="fw-bold small">Medical ID</div>
                <div class="muted" style="font-size: .75rem;">Unlocks when all requirements are approved.</div>
            </div>
            <i class="fas fa-chevron-right muted small"></i>
        </a>
        <?php endif; ?>
        <?php endif; ?>

        <h2 class="n-section-title">Your requirements</h2>

        <?php if ($total > 0): ?>
            <?php foreach ($requirements as $i => $req):
                $name  = $req['req_name'];
                $sub   = $subs[$name] ?? null;
                $st    = $sub['status'] ?? null;
                $style = $style_of[status_color($st)] ?? 'idle';
                $valid = ($st === 'Approved') ? validity_info(isset($req['valid_months']) ? (int)$req['valid_months'] : null, $sub['reviewed_at'] ?? $sub['uploaded_at'] ?? null) : null;
            ?>
                <div class="n-card mb-3 rise" style="--i: <?= $i + 3 ?>">
                    <div class="n-item">
                        <div class="n-bubble <?= $style ?>"><i class="fas <?= $icon_of[$style] ?>"></i></div>
                        <div class="flex-fill">
                            <div class="title"><?= h($name) ?></div>
                            <?php if (!empty($req['description'])): ?><div class="sub"><?= h($req['description']) ?></div><?php endif; ?>
                            <span class="n-pill <?= $style ?>"><?= h(status_label($st)) ?></span>
                            <?php if ($valid): ?>
                                <?php if ($valid['days'] <= 0): ?>
                                    <div class="n-valid warn"><i class="fas fa-triangle-exclamation me-1"></i> Approved more than <?= $valid['months'] ?> months ago. The clinic may ask for a new one.</div>
                                <?php elseif ($valid['days'] <= 30): ?>
                                    <div class="n-valid warn"><i class="fas fa-hourglass-half me-1"></i> Counts for <?= $valid['days'] ?> more day<?= $valid['days'] === 1 ? '' : 's' ?> (until <?= h($valid['until']) ?>)</div>
                                <?php else: ?>
                                    <div class="n-valid"><i class="fas fa-calendar-check me-1"></i> Counts for <?= $valid['months'] ?> months, until <?= h($valid['until']) ?></div>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>

                        <?php if ($st === 'Approved'): ?>
                            <a href="view_file.php?id=<?= (int)$sub['id'] ?>" target="_blank" class="n-btn n-btn-ghost n-btn-sm">View</a>
                        <?php else: ?>
                            <a href="upload.php?type=<?= urlencode($name) ?>"
                               class="n-btn <?= is_resubmit($st) ? 'n-btn-danger' : 'n-btn-primary' ?> n-btn-sm"
                               aria-label="<?= is_resubmit($st) ? 'Resubmit' : 'Upload' ?> <?= h($name) ?>">
                                <?= is_resubmit($st) ? 'Fix' : ($st ? 'Replace' : 'Upload') ?>
                            </a>
                        <?php endif; ?>
                    </div>

                    <?php if (is_resubmit($st) && !empty($sub['remarks'])): ?>
                        <div class="n-note"><strong>Reviewer's note:</strong> <?= h($sub['remarks']) ?></div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="n-card text-center p-4 muted small">No requirements have been set up yet.</div>
        <?php endif; ?>

        <!-- Clinic announcements: loaded after the page opens (home.js fills this in) -->
        <h2 class="n-section-title" id="annTitle">From the clinic</h2>
        <div id="annList" aria-live="polite">
            <?php for ($k = 0; $k < 2; $k++): ?>
                <div class="n-card n-ann" aria-hidden="true">
                    <div class="d-flex align-items-center gap-3">
                        <span class="n-skel" style="width:46px;height:46px;border-radius:15px;"></span>
                        <div class="flex-fill">
                            <div class="n-skel mb-2" style="height:12px;width:55%;"></div>
                            <div class="n-skel" style="height:10px;width:30%;"></div>
                        </div>
                    </div>
                    <div class="n-skel mt-3" style="height:10px;width:92%;"></div>
                    <div class="n-skel mt-2" style="height:10px;width:70%;"></div>
                </div>
            <?php endfor; ?>
        </div>

        <!-- Clinic info -->
        <h2 class="n-section-title">Visit the clinic</h2>
        <details class="n-card n-clinic mb-3">
            <summary>
                <span class="n-bubble ok"><i class="fas fa-house-medical"></i></span>
                <div>
                    <div class="fw-bold" style="font-size: .95rem;"><?= h($clinic['name']) ?></div>
                    <span class="n-pill <?= $clinic_open ? 'ok' : 'idle' ?>"><?= $clinic_open ? 'Open now' : 'Closed now' ?></span>
                </div>
                <i class="fas fa-chevron-down chev"></i>
            </summary>
            <div class="detail">
                <div class="row"><i class="fas fa-location-dot"></i><div><strong>Where</strong><br><?= h($clinic['location']) ?></div></div>
                <div class="row"><i class="fas fa-clock"></i><div><strong>Hours</strong><br><?= h($clinic['hours_text']) ?></div></div>
                <div class="row"><i class="fas fa-folder-open"></i>
                    <div><strong>Bring</strong>
                        <ul>
                            <?php foreach ($clinic['bring'] as $item): ?><li><?= h($item) ?></li><?php endforeach; ?>
                        </ul>
                        <?php if (!empty($clinic['note'])): ?><div class="muted mt-2"><?= h($clinic['note']) ?></div><?php endif; ?>
                    </div>
                </div>
            </div>
        </details>

    </main>

    <?php if (isset($_GET['success'])): ?>
        <span data-toast="Submitted! The clinic will review it soon." data-toast-icon="fa-circle-check" hidden></span>
    <?php endif; ?>

    <?php include('includes/navbar.php'); ?>

    <script src="js/app.js"></script>
    <script src="js/home.js"></script>
    <script>
        var bar = document.getElementById('sync-status');
        function sync() { bar.classList.toggle('d-none', navigator.onLine); }
        window.addEventListener('offline', sync);
        window.addEventListener('online', sync);
        sync();
    </script>
</body>
</html>