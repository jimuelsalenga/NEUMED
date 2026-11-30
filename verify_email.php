<?php
require_once 'includes/security.php';
require_once 'includes/db_conn.php';
require_once 'includes/helpers.php';

$token  = (string)($_GET['token'] ?? '');
$resend = isset($_GET['resend']) || isset($_POST['resend']);
$state  = '';   // verified | invalid | resent | form
$prefill = trim($_GET['email'] ?? $_POST['email'] ?? '');
$error = '';

if ($token !== '') {
    // ---- The student opened the link from their email ----
    $state = 'invalid';
    if (preg_match('/^[a-f0-9]{64}$/', $token)) {
        $hash = hash('sha256', $token);
        $stmt = $conn->prepare(
            "SELECT v.id, v.user_id, v.used_at, (v.expires_at > NOW()) AS still_valid, u.email_verified
               FROM email_verifications v JOIN users u ON u.id = v.user_id
              WHERE v.token_hash = ? LIMIT 1"
        );
        $stmt->bind_param('s', $hash);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($row) {
            if ($row['used_at'] === null && (int)$row['still_valid'] === 1) {
                $uid = (int)$row['user_id'];
                $stmt = $conn->prepare("UPDATE users SET email_verified = 1, email_verified_at = NOW() WHERE id = ?");
                $stmt->bind_param('i', $uid);
                $stmt->execute();
                $stmt->close();
                $stmt = $conn->prepare("UPDATE email_verifications SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL");
                $stmt->bind_param('i', $uid);
                $stmt->execute();
                $stmt->close();
                $state = 'verified';
            } elseif ((int)$row['email_verified'] === 1) {
                $state = 'verified'; // already confirmed (for example, an email scanner opened the link first)
            }
        }
    }
} elseif ($resend && $_SERVER['REQUEST_METHOD'] === 'POST') {
    // ---- The student asked for a new link ----
    if (!csrf_valid()) {
        $error = 'Your session expired. Please try again.';
        $state = 'form';
    } elseif (!filter_var($prefill, FILTER_VALIDATE_EMAIL)) {
        $error = 'Enter a valid email address.';
        $state = 'form';
    } else {
        $stmt = $conn->prepare("SELECT id FROM users WHERE email = ? AND role = 'Student' AND email_verified = 0 LIMIT 1");
        $stmt->bind_param('s', $prefill);
        $stmt->execute();
        $u = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($u) {
            send_verification_email($conn, (int)$u['id']); // limited to 3 per 15 minutes
        }
        $state = 'resent'; // same answer whether or not the account exists
    }
} elseif ($resend) {
    $state = 'form';
} else {
    $state = 'invalid';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#137a3a">
    <meta name="robots" content="noindex, nofollow">
    <title>Verify Email | NEUMed</title>
    <?php include 'includes/pwa_head.php'; ?>
    <script src="js/theme.js"></script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="css/app.css">
</head>
<body class="auth">

<header class="auth-hero sm">
    <img class="auth-logo" src="img/logo.png" alt="New Era University seal">
    <div class="auth-brand" style="font-size:1.7rem;">NEU<span>Med</span></div>
</header>

<main class="auth-sheet">

<?php if ($state === 'verified'): ?>

    <div class="n-success">
        <div class="big"><i class="fas fa-check"></i></div>
        <h1>Email verified 🎉</h1>
        <p class="muted mb-4">Your account is active. You can sign in now.</p>
        <a href="index.php?verified=1" class="n-btn n-btn-primary n-btn-block">Sign in</a>
    </div>

<?php elseif ($state === 'resent'): ?>

    <div class="n-success">
        <div class="big"><i class="fas fa-envelope-circle-check"></i></div>
        <h1>Check your email</h1>
        <p class="muted mb-4">If that account still needs verifying, we've sent a new link. It works for 24 hours.</p>
        <a href="index.php" class="n-btn n-btn-primary n-btn-block">Back to sign in</a>
    </div>

<?php elseif ($state === 'form'): ?>

    <a href="index.php" class="n-back"><i class="fas fa-arrow-left me-1"></i> Sign in</a>
    <h1 class="mt-3">Send the link again</h1>
    <p class="muted small mb-4">Enter the email you signed up with and we'll send a new verification link.</p>

    <?php if ($error): ?>
        <div class="n-notice bad" role="alert"><i class="fas fa-circle-exclamation mt-1"></i><span><?= h($error) ?></span></div>
    <?php endif; ?>

    <form action="verify_email.php" method="POST">
        <?= csrf_field() ?>
        <input type="hidden" name="resend" value="1">
        <div class="mb-4">
            <label class="n-label" for="email">Institutional email</label>
            <div class="n-input has-icon">
                <i class="fas fa-envelope lead"></i>
                <input type="email" id="email" name="email" class="form-control n-control" placeholder="name@neu.edu.ph"
                       autocapitalize="none" inputmode="email" value="<?= h($prefill) ?>" required>
            </div>
        </div>
        <button type="submit" class="n-btn n-btn-primary n-btn-block"><i class="fas fa-paper-plane"></i> Send verification link</button>
    </form>

<?php else: ?>

    <div class="n-success">
        <div class="big" style="background: linear-gradient(135deg, #d62839, #9d1320); box-shadow: 0 0 0 8px var(--red-soft);"><i class="fas fa-link-slash"></i></div>
        <h1>This link doesn't work</h1>
        <p class="muted mb-4">It may have expired. Verification links last 24 hours.</p>
        <a href="verify_email.php?resend=1" class="n-btn n-btn-primary n-btn-block">Get a new link</a>
    </div>

<?php endif; ?>

</main>
<?php include 'includes/app_foot.php'; ?>
</body>
</html>