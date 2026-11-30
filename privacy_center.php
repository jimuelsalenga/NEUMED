<?php
require_once 'includes/security.php';
require_once 'includes/db_conn.php';
require_once 'includes/helpers.php';
require_login(['Student']);

$user_id = (int)$_SESSION['user_id'];
$toast = ['', ''];   // [icon, text]

// Message left by download_my_data.php
if (!empty($_SESSION['flash'])) {
    $toast = $_SESSION['flash'];
    unset($_SESSION['flash']);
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

/** Latest deletion request: array, null (none yet), or false (table missing: run migration_05.sql) */
function latest_deletion_request(mysqli $conn, int $user_id) {
    $stmt = @$conn->prepare("SELECT id, status, reason, requested_at, processed_at FROM deletion_requests WHERE user_id = ? ORDER BY id DESC LIMIT 1");
    if (!$stmt) return false;
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

$req = latest_deletion_request($conn, $user_id);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['request_deletion']) || isset($_POST['cancel_deletion']))) {
    if (!csrf_valid()) {
        $toast = ['fa-triangle-exclamation', 'Your session expired. Please try again.'];
    } elseif ($req === false) {
        $toast = ['fa-triangle-exclamation', 'This feature is not ready yet. Please try again later.'];
    } elseif (isset($_POST['cancel_deletion'])) {
        $stmt = $conn->prepare("UPDATE deletion_requests SET status = 'Cancelled', processed_at = NOW() WHERE user_id = ? AND status = 'Pending'");
        $stmt->bind_param('i', $user_id);
        $stmt->execute();
        $stmt->close();
        $toast = ['fa-circle-check', 'Your deletion request was cancelled.'];
        $req = latest_deletion_request($conn, $user_id);
    } elseif (($_SESSION['priv_lock'] ?? 0) > time()) {
        $toast = ['fa-triangle-exclamation', 'Too many wrong passwords. Please wait a few minutes.'];
    } elseif (!password_matches($user['password'], $_POST['password'] ?? '')) {
        $_SESSION['priv_fails'] = ($_SESSION['priv_fails'] ?? 0) + 1;
        if ($_SESSION['priv_fails'] >= 5) { $_SESSION['priv_lock'] = time() + 300; $_SESSION['priv_fails'] = 0; }
        $toast = ['fa-triangle-exclamation', 'That password is not correct.'];
    } elseif ($req && $req['status'] === 'Pending') {
        $toast = ['fa-circle-info', 'You already have a request waiting.'];
    } else {
        unset($_SESSION['priv_fails']);
        $reason = trim($_POST['reason'] ?? '');
        $reason = $reason === '' ? null : mb_substr($reason, 0, 500);
        $stmt = $conn->prepare("INSERT INTO deletion_requests (user_id, reason) VALUES (?, ?)");
        $stmt->bind_param('is', $user_id, $reason);
        if ($stmt->execute()) {
            audit_log($conn, 'deletion_request', 'student asked to delete their account');
            send_notice_email($conn, $user_id, 'We received your deletion request', 'Request received',
                "We received your request to delete your NEUMed account. The university will review it and let you know. You can cancel it any time from Privacy & my data.",
                'privacy_center.php', 'Open Privacy & my data', false);
            $toast = ['fa-circle-check', 'Request sent. We will review it.'];
        } else {
            $toast = ['fa-triangle-exclamation', "We couldn't send your request. Please try again."];
        }
        $stmt->close();
        $req = latest_deletion_request($conn, $user_id);
    }
}

$pending = $req && $req['status'] === 'Pending';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#137a3a">
    <title>Privacy &amp; my data | NEUMed</title>
    <?php include 'includes/pwa_head.php'; ?>
    <script src="js/theme.js"></script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="css/app.css">
</head>
<body class="app no-dock">

    <header class="n-sticky">
        <div class="n-topbar">
            <a href="profile.php" class="n-iconbtn" aria-label="Back"><i class="fas fa-arrow-left"></i></a>
            <h1 class="title">Privacy &amp; my data</h1>
        </div>
    </header>

    <main class="n-page pt-4">

        <p class="muted small mb-3">You are in control of your information. These tools follow your rights under the Data Privacy Act.</p>

        <!-- Consent -->
        <section class="n-card p-4 mb-3 rise">
            <div class="d-flex align-items-center gap-3 mb-2">
                <span class="n-bubble ok"><i class="fas fa-file-signature"></i></span>
                <h2 class="fw-bold m-0" style="font-size: 1.05rem;">Your consent</h2>
            </div>
            <?php if (!empty($user['consent_at'])): ?>
                <p class="small mb-2">You agreed to the Privacy Policy on <strong><?= h(date('F j, Y \a\t g:i A', strtotime($user['consent_at']))) ?></strong>.</p>
            <?php else: ?>
                <p class="small mb-2">No consent date is recorded for your account.</p>
            <?php endif; ?>
            <a href="privacy_policy.php" class="n-link small">Read the Privacy Policy <i class="fas fa-arrow-right ms-1"></i></a>
        </section>

        <!-- Download -->
        <section class="n-card p-4 mb-3 rise" style="--i:1">
            <div class="d-flex align-items-center gap-3 mb-2">
                <span class="n-bubble idle"><i class="fas fa-download"></i></span>
                <h2 class="fw-bold m-0" style="font-size: 1.05rem;">Download my data</h2>
            </div>
            <p class="muted small">Get a copy of your profile, your submission records, your notifications, and the documents you uploaded, in one file.</p>
            <form method="POST" action="download_my_data.php">
                <?= csrf_field() ?>
                <label class="n-label" for="dl_password">Confirm your password</label>
                <div class="n-input has-icon mb-3">
                    <i class="fas fa-lock lead"></i>
                    <input type="password" id="dl_password" name="password" class="form-control n-control" autocomplete="current-password" required>
                </div>
                <button type="submit" class="n-btn n-btn-primary n-btn-block"><i class="fas fa-file-zipper"></i> Download my data</button>
            </form>
        </section>

        <!-- Deletion -->
        <section class="n-card p-4 mb-3 rise" style="--i:2">
            <div class="d-flex align-items-center gap-3 mb-2">
                <span class="n-bubble bad"><i class="fas fa-user-xmark"></i></span>
                <h2 class="fw-bold m-0" style="font-size: 1.05rem;">Delete my account</h2>
            </div>

            <?php if ($req === false): ?>
                <p class="muted small mb-0">This isn't available yet. Please check back soon.</p>

            <?php elseif ($pending): ?>
                <div class="n-notice warn" role="status">
                    <i class="fas fa-hourglass-half mt-1"></i>
                    <span>Your request from <strong><?= h(date('M j, Y', strtotime($req['requested_at']))) ?></strong> is waiting for review.</span>
                </div>
                <form method="POST" action="privacy_center.php">
                    <?= csrf_field() ?>
                    <button type="submit" name="cancel_deletion" value="1" class="n-btn n-btn-ghost n-btn-block">Cancel my request</button>
                </form>

            <?php else: ?>
                <p class="muted small">This asks the university to remove your profile and the documents you uploaded. Some records may have to be kept if university rules require it, and we'll tell you what was kept. A person reviews every request.</p>

                <?php if ($req && $req['status'] === 'Declined'): ?>
                    <p class="small mb-3" style="color: var(--amber);"><i class="fas fa-circle-info me-1"></i> Your last request (<?= h(date('M j, Y', strtotime($req['requested_at']))) ?>) was declined.</p>
                <?php endif; ?>

                <form method="POST" action="privacy_center.php" id="deleteForm">
                    <?= csrf_field() ?>
                    <label class="n-label" for="reason">Reason (optional)</label>
                    <textarea id="reason" name="reason" class="form-control n-control mb-3" rows="2" maxlength="500" style="height: auto;"></textarea>

                    <label class="n-label" for="del_password">Confirm your password</label>
                    <div class="n-input has-icon mb-3">
                        <i class="fas fa-lock lead"></i>
                        <input type="password" id="del_password" name="password" class="form-control n-control" autocomplete="current-password" required>
                    </div>
                    <button type="submit" name="request_deletion" value="1" class="n-btn n-btn-danger n-btn-block">Request deletion</button>
                </form>
            <?php endif; ?>
        </section>

    </main>

    <?php if ($toast[0] !== ''): ?>
        <span data-toast="<?= h($toast[1]) ?>" data-toast-icon="<?= h($toast[0]) ?>" hidden></span>
    <?php endif; ?>

    <script src="js/app.js"></script>
    <script>
        var del = document.getElementById('deleteForm');
        if (del) del.addEventListener('submit', function (e) {
            if (!confirm('Send a request to delete your NEUMed account?')) e.preventDefault();
        });
    </script>
    <?php include 'includes/app_foot.php'; ?>
</body>
</html>