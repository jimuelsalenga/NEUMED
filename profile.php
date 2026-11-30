<?php
require_once 'includes/security.php';
require_once 'includes/db_conn.php';
require_once 'includes/helpers.php';
require_login();

$user_id = (int)$_SESSION['user_id'];
$role = $_SESSION['role'];

// "Sign out of other devices"
$toast = ['', ''];   // [icon, text]
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['signout_others'])) {
    if (csrf_valid() && revoke_other_sessions($conn, $user_id)) {
        $toast = ['fa-circle-check', 'Signed out of all your other devices.'];
    } else {
        $toast = ['fa-triangle-exclamation', "We couldn't do that right now. Please try again."];
    }
}

// "Email me about my documents" switch
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['set_email_notifications'])) {
    $on = !empty($_POST['email_notifications']) ? 1 : 0;
    $up = @$conn->prepare("UPDATE users SET email_notifications = ? WHERE id = ?");
    if (csrf_valid() && $up) {
        $up->bind_param('ii', $on, $user_id);
        $up->execute();
        $up->close();
        $toast = $on ? ['fa-circle-check', 'Email notifications are on.'] : ['fa-circle-check', 'Email notifications are off.'];
    } else {
        $toast = ['fa-triangle-exclamation', "We couldn't save that. Please try again."];
    }
}

if ($role === 'Student') {
    sync_clearance($conn, $user_id);
}

$stmt = $conn->prepare("SELECT * FROM users WHERE id = ?");
$stmt->bind_param('i', $user_id);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$user) {
    header("Location: logout.php");
    exit();
}

$fullname = $user['fullname'];
$email_on = (int)($user['email_notifications'] ?? 1) === 1;
$has_photo = !empty($user['photo_path']);
$photo_v = $has_photo ? substr(md5($user['photo_path']), 0, 8) : '';
$is_cleared = ($user['clearance_status'] ?? '') === 'Cleared';

// Message after saving or removing the photo (profile_photo.php sends the student back here)
if ($toast[0] === '' && isset($_GET['photo'])) {
    $toast = ['fa-circle-check', $_GET['photo'] === 'removed' ? 'Photo removed.' : 'Photo updated!'];
}
if ($toast[0] === '' && isset($_GET['feedback'])) {
    $toast = ['fa-circle-check', 'Thank you for your feedback!'];
}
$_SESSION['fullname'] = $fullname;

// Subtitle under the name: real info instead of a placeholder
if ($role === 'Student') {
    $subtitle = trim(($user['course'] ?: '') . ($user['course'] && $user['year'] ? ' • ' : '') . ($user['year'] ?: ''));
    $subtitle = $subtitle ?: 'Student';
} else {
    $depts = ['Medical Staff' => 'University Clinic', 'Enrollment Officer' => 'Enrollment Office', 'Admin' => 'Administration'];
    $subtitle = $role . ' • ' . ($depts[$role] ?? 'NEUMed');
}

// Bottom nav for staff roles (each role gets its own pages; students use includes/navbar.php)
$staff_tabs = [
    'Medical Staff' => [
        ['staff_dashboard.php',    'fa-clipboard-list', 'Requests'],
        ['batch_approval.php',     'fa-layer-group',    'Batch'],
        ['emergency_override.php', 'fa-shield-halved',  'Emergency'],
        ['profile.php',            'fa-user',           'Profile'],
    ],
    'Enrollment Officer' => [
        ['officer_dashboard.php',  'fa-chart-pie',      'Heatmap'],
        ['student_list.php',       'fa-users',          'Students'],
        ['profile.php',            'fa-user',           'Profile'],
    ],
    'Admin' => [
        ['admin_dashboard.php',    'fa-shield-halved',  'Dashboard'],
        ['manage_users.php',       'fa-users',          'Users'],
        ['profile.php',            'fa-user',           'Profile'],
    ],
];
$tabs = $staff_tabs[$role] ?? [];
$idle_minutes = (int)(IDLE_TIMEOUT_SECONDS / 60);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#137a3a">
    <title>Profile | NEUMed</title>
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

    <header class="n-profile-hero">
        <div class="n-avatar">
            <?php if ($has_photo): ?>
                <img src="view_photo.php?v=<?= h($photo_v) ?>" alt="Your photo">
            <?php else: ?>
                <?= h(mb_strtoupper(mb_substr($fullname, 0, 1))) ?>
            <?php endif; ?>
            <?php if ($role === 'Student'): ?>
                <a href="profile_photo.php" class="n-avatar-edit" aria-label="Change your photo"><i class="fas fa-camera"></i></a>
            <?php endif; ?>
        </div>
        <h1 class="fw-bold m-0" style="font-size: 1.5rem; letter-spacing: -.4px;"><?= h($fullname) ?></h1>
        <p class="small mb-0 mt-1" style="opacity: .85;"><?= h($subtitle) ?></p>
        <?php if ($role === 'Student' && $user['student_number']): ?>
            <span class="n-chip-w"><i class="fas fa-id-card me-1"></i> <?= h($user['student_number']) ?></span>
        <?php endif; ?>
    </header>

    <main class="n-page">

        <h2 class="n-section-title">Account</h2>
        <nav class="n-card n-menu rise" aria-label="Account">
            <?php if ($role === 'Student'): ?>
                <a href="medical_id.php">
                    <span class="n-bubble ok"><i class="fas fa-id-card"></i></span> Medical ID <i class="fas fa-chevron-right chev"></i>
                </a>
                <a href="<?= $is_cleared ? 'certificate.php' : 'medical_id.php' ?>">
                    <span class="n-bubble <?= $is_cleared ? 'ok' : 'idle' ?>"><i class="fas <?= $is_cleared ? 'fa-award' : 'fa-lock' ?>"></i></span>
                    <span class="flex-fill">Clearance certificate<?php if (!$is_cleared): ?><br><small class="muted" style="font-weight:500;">Unlocks when you're cleared</small><?php endif; ?></span>
                    <i class="fas fa-chevron-right chev"></i>
                </a>
            <?php endif; ?>
            <a href="edit_profile.php">
                <span class="n-bubble idle"><i class="fas fa-user-pen"></i></span> Edit profile <i class="fas fa-chevron-right chev"></i>
            </a>
            <a href="change_password.php">
                <span class="n-bubble idle"><i class="fas fa-key"></i></span> Change password <i class="fas fa-chevron-right chev"></i>
            </a>
            <?php if ($role === 'Student'): ?>
                <a href="privacy_center.php">
                    <span class="n-bubble idle"><i class="fas fa-user-shield"></i></span> Privacy &amp; my data <i class="fas fa-chevron-right chev"></i>
                </a>
            <?php endif; ?>
            <?php if ($role === 'Medical Staff'): ?>
                <a href="update_signature.php">
                    <span class="n-bubble ok"><i class="fas fa-signature"></i></span> Update digital signature <i class="fas fa-chevron-right chev"></i>
                </a>
            <?php endif; ?>
        </nav>

        <?php if ($role === 'Student'): ?>
        <h2 class="n-section-title">Notifications</h2>
        <form method="POST" action="profile.php" id="emailPref" class="n-card p-3 rise" style="--i:1">
            <?= csrf_field() ?>
            <input type="hidden" name="set_email_notifications" value="1">
            <div class="d-flex align-items-center gap-3">
                <span class="n-bubble ok"><i class="fas fa-envelope"></i></span>
                <div class="flex-fill">
                    <label for="emailNotif" class="fw-bold" style="font-size: .92rem;">Email me about my documents</label>
                    <div class="muted" style="font-size: .75rem;">When one is approved or sent back.</div>
                </div>
                <div class="form-check form-switch m-0">
                    <input class="form-check-input" type="checkbox" role="switch" id="emailNotif" name="email_notifications" value="1"
                           style="width: 2.6em; height: 1.4em;" <?= $email_on ? 'checked' : '' ?>>
                </div>
            </div>
        </form>
        <?php endif; ?>

        <h2 class="n-section-title">Security</h2>
        <div class="n-card n-menu rise" style="--i:1">
            <form method="POST" action="profile.php" id="signoutOthers">
                <?= csrf_field() ?>
                <input type="hidden" name="signout_others" value="1">
                <button type="submit">
                    <span class="n-bubble bad"><i class="fas fa-laptop"></i></span> Sign out of other devices <i class="fas fa-chevron-right chev"></i>
                </button>
            </form>
        </div>
        <p class="muted small mt-2 mb-0 px-2"><i class="fas fa-clock me-1"></i> For your privacy, you're signed out automatically after <?= $idle_minutes ?> minutes of inactivity.</p>

        <h2 class="n-section-title" data-app-title hidden>App</h2>

        <!-- Shown by js/pwa.js only when the phone can install the app -->
        <div class="n-card n-menu rise" style="--i:2" data-install-wrap hidden>
            <button type="button" data-install>
                <span class="n-bubble ok"><i class="fas fa-download"></i></span> Install NEUMed on this phone <i class="fas fa-chevron-right chev"></i>
            </button>
        </div>

        <!-- iPhone has no install button, so we show the steps -->
        <div class="n-card p-3 rise" style="--i:2" data-ios-help hidden>
            <div class="d-flex gap-3">
                <span class="n-bubble ok flex-none"><i class="fas fa-arrow-up-from-bracket"></i></span>
                <div>
                    <div class="fw-bold small">Add NEUMed to your Home Screen</div>
                    <div class="muted small mt-1">In Safari, tap the <strong>Share</strong> button, then <strong>Add to Home Screen</strong>.</div>
                </div>
            </div>
        </div>

        <div class="n-notice good rise" style="--i:2" data-installed hidden>
            <i class="fas fa-circle-check mt-1"></i><span>NEUMed is installed on this phone.</span>
        </div>

        <h2 class="n-section-title">Appearance</h2>
        <div class="n-card p-3 rise" style="--i:3">
            <div class="n-seg" role="group" aria-label="Theme">
                <button type="button" data-mode="light"><i class="fas fa-sun"></i> Light</button>
                <button type="button" data-mode="dark"><i class="fas fa-moon"></i> Dark</button>
                <button type="button" data-mode="auto"><i class="fas fa-mobile-screen"></i> Auto</button>
            </div>
            <p class="muted small mt-2 mb-0 px-1">Auto follows your phone's setting.</p>
        </div>

        <div class="n-card p-3 rise mt-3" style="--i:3">
            <div class="fw-bold small mb-2" id="textSizeLabel">Text size</div>
            <div class="n-seg" role="group" aria-labelledby="textSizeLabel" id="textSeg">
                <button type="button" data-size="normal">Normal</button>
                <button type="button" data-size="large">Large</button>
                <button type="button" data-size="xlarge">Larger</button>
            </div>
        </div>

        <h2 class="n-section-title">About</h2>
        <nav class="n-card n-menu rise" style="--i:4" aria-label="About">
            <a href="feedback.php">
                <span class="n-bubble ok"><i class="fas fa-comment-dots" aria-hidden="true"></i></span> Give feedback <i class="fas fa-chevron-right chev" aria-hidden="true"></i>
            </a>
            <?php if ($role === 'Admin'): ?>
                <a href="feedback_results.php">
                    <span class="n-bubble idle"><i class="fas fa-chart-simple" aria-hidden="true"></i></span> Feedback results <i class="fas fa-chevron-right chev" aria-hidden="true"></i>
                </a>
            <?php endif; ?>
            <a href="privacy_policy.php">
                <span class="n-bubble idle"><i class="fas fa-shield-halved"></i></span> Privacy policy <i class="fas fa-chevron-right chev"></i>
            </a>
        </nav>

        <nav class="n-card n-menu danger mt-3 rise" style="--i:5" aria-label="Log out">
            <a href="logout.php">
                <span class="n-bubble bad"><i class="fas fa-right-from-bracket"></i></span> Log out
            </a>
        </nav>

    </main>

    <?php if ($toast[0] !== ''): ?>
        <span data-toast="<?= h($toast[1]) ?>" data-toast-icon="<?= h($toast[0]) ?>" hidden></span>
    <?php endif; ?>

    <?php if ($role === 'Student'): ?>
        <?php include('includes/navbar.php'); ?>
    <?php elseif ($tabs): ?>
        <nav class="dock" aria-label="Main navigation"
             style="grid-template-columns: repeat(<?= count($tabs) ?>, 1fr); max-width: <?= count($tabs) > 3 ? 460 : 360 ?>px;">
            <?php foreach ($tabs as [$href, $icon, $label]): $active = ($href === 'profile.php'); ?>
                <a href="<?= $href ?>" class="<?= $active ? 'active' : '' ?>" <?= $active ? 'aria-current="page"' : '' ?>>
                    <span class="ico"><i class="fas <?= $icon ?>"></i></span>
                    <span><?= $label ?></span>
                </a>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>

    <script src="js/app.js"></script>
    <script>
    (function () {
        var buttons = document.querySelectorAll('.n-seg button');
        function mark() {
            var m = NeuTheme.mode();
            buttons.forEach(function (b) { b.classList.toggle('active', b.getAttribute('data-mode') === m); });
        }
        buttons.forEach(function (b) {
            b.addEventListener('click', function () { NeuTheme.setMode(this.getAttribute('data-mode')); mark(); });
        });
        mark();

        var sizeBtns = document.querySelectorAll('#textSeg button');
        function markSize() {
            var s = NeuTheme.textSize();
            sizeBtns.forEach(function (b) {
                var on = b.getAttribute('data-size') === s;
                b.classList.toggle('active', on);
                b.setAttribute('aria-pressed', on ? 'true' : 'false');
            });
        }
        sizeBtns.forEach(function (b) {
            b.addEventListener('click', function () { NeuTheme.setTextSize(this.getAttribute('data-size')); markSize(); });
        });
        markSize();

        var pref = document.getElementById('emailNotif');
        if (pref) pref.addEventListener('change', function () { document.getElementById('emailPref').submit(); });

        document.getElementById('signoutOthers').addEventListener('submit', function (e) {
            if (!confirm('Sign out of every other phone or computer where you are signed in? This device stays signed in.')) e.preventDefault();
        });
    })();
    </script>
    <?php include 'includes/app_foot.php'; ?>
</body>
</html>