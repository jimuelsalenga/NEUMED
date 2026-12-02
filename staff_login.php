<?php
require_once 'includes/security.php';
require_once 'includes/db_conn.php';
require_once 'includes/helpers.php';
require_once 'includes/throttle.php';

if (isset($_SESSION['role'])) {
    header("Location: " . home_for_role($_SESSION['role']));
    exit();
}

$error = "";
$email = "";

if (isset($_POST['staff_login'])) {
    $email    = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    if (!csrf_valid()) {
        $error = "Your session expired. Please try again.";
    } elseif (login_locked($conn, $email)) {
        $error = "Too many wrong attempts. Please wait " . LOGIN_WINDOW_MIN . " minutes and try again.";
    } else {
        $stmt = $conn->prepare("SELECT * FROM users WHERE email = ? AND role IN ('Medical Staff', 'Admin')");
        $stmt->bind_param('s', $email);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($user && password_matches($user['password'], $password)) {
            login_clear($conn, $email);

            // An old plain-text password is upgraded to a safe hash the first time it is used
            if (empty(password_get_info($user['password'])['algo'])) {
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $up = $conn->prepare("UPDATE users SET password = ? WHERE id = ?");
                $up->bind_param('si', $hash, $user['id']);
                $up->execute();
                $up->close();
            }

            session_regenerate_id(true);
            $_SESSION['user_id']     = (int)$user['id'];
            $_SESSION['role']        = $user['role'];
            $_SESSION['fullname']    = $user['fullname'];
            $_SESSION['last_active'] = time();
            $_SESSION['epoch']       = session_epoch_for($conn, (int)$user['id']);

            audit_log($conn, 'login', 'staff portal');
            header("Location: " . home_for_role($user['role']));
            exit();
        }

        login_fail($conn, $email);
        $error = "That email or password isn't right.";
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#0b3d20">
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
<body class="auth">

    <header class="auth-hero">
        <img src="img/logo.png" alt="New Era University seal" class="auth-logo">
        <div class="auth-brand">NEU<span>Med</span></div>
        <p class="auth-tag">Staff &amp; Admin portal</p>
    </header>

    <main class="auth-sheet">
        <h1>Sign in</h1>
        <p class="muted small mb-4">For University Clinic staff and system administrators only.</p>

        <?php if ($error): ?>
            <div class="n-notice bad" role="alert"><i class="fas fa-circle-exclamation mt-1" aria-hidden="true"></i><span><?= h($error) ?></span></div>
        <?php endif; ?>

        <form action="staff_login.php" method="POST" novalidate>
            <?= csrf_field() ?>

            <div class="mb-3">
                <label class="n-label" for="email">Email address</label>
                <div class="n-input has-icon">
                    <i class="fas fa-envelope lead" aria-hidden="true"></i>
                    <input type="email" id="email" name="email" class="form-control n-control" autocomplete="username"
                           value="<?= h($email) ?>" placeholder="name@neu.edu.ph" required>
                </div>
            </div>

            <div class="mb-4">
                <label class="n-label" for="password">Password</label>
                <div class="n-input has-icon">
                    <i class="fas fa-lock lead" aria-hidden="true"></i>
                    <input type="password" id="password" name="password" class="form-control n-control" autocomplete="current-password"
                           placeholder="Your password" required>
                    <button type="button" class="n-toggle" id="togglePw" aria-label="Show password"><i class="fas fa-eye" aria-hidden="true"></i></button>
                </div>
            </div>

            <button type="submit" name="staff_login" class="n-btn n-btn-primary n-btn-block">
                <i class="fas fa-right-to-bracket" aria-hidden="true"></i> Sign in
            </button>
        </form>

        <p class="text-center small mt-4 mb-1"><a href="forgot_password.php" class="n-link">Forgot your password?</a></p>
        <p class="text-center small mb-0"><a href="index.php" class="n-link"><i class="fas fa-arrow-left me-1" aria-hidden="true"></i> Student sign in</a></p>
    </main>

    <script>
        var pw = document.getElementById('password'), t = document.getElementById('togglePw');
        t.addEventListener('click', function () {
            var show = pw.type === 'password';
            pw.type = show ? 'text' : 'password';
            t.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
            t.firstElementChild.className = show ? 'fas fa-eye-slash' : 'fas fa-eye';
        });
    </script>
</body>
</html>