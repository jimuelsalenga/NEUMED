<?php
// Include this FIRST on any page (before db_conn.php). It starts the session safely.

// ---- Settings you can change ----
const IDLE_TIMEOUT_SECONDS = 900;       // sign out after 15 minutes without activity
const IDLE_WARNING_SECONDS = 60;        // show the "Still there?" warning this long before that
const REQUIRE_EMAIL_VERIFICATION = false; // new students must confirm their email before signing in.
                                         // Set to false if emails can't be sent (for example, no internet at a demo).
// ---------------------------------

if (session_status() === PHP_SESSION_NONE) {
    // Keep the server's session files at least as long as our own idle limit
    ini_set('session.gc_maxlifetime', (string)(IDLE_TIMEOUT_SECONDS + 600));
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => !empty($_SERVER['HTTPS']),
    ]);
    session_start();
}

/** Escape text for safe output in HTML. Use: <?= h($value) ?> */
function h($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/** CSRF protection: put <?= csrf_field() ?> inside every POST form. */
function csrf_token(): string {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string {
    return '<input type="hidden" name="csrf" value="' . csrf_token() . '">';
}

function csrf_valid(): bool {
    return isset($_POST['csrf'], $_SESSION['csrf'])
        && hash_equals($_SESSION['csrf'], $_POST['csrf']);
}

/** Single place that decides where each role lands after login. */
function home_for_role(string $role): string {
    switch ($role) {
        case 'Student':            return 'student_dashboard.php';
        case 'Medical Staff':      return 'staff_dashboard.php';
        case 'Admin':              return 'admin_dashboard.php';
        default:                   return 'logout.php'; // an account with an unknown role is signed out, never looped
    }
}

/** True if $input matches the stored password (hashed, or legacy plain text). */
function password_matches(string $stored, string $input): bool {
    if (password_verify($input, $stored)) {
        return true;
    }
    return empty(password_get_info($stored)['algo']) && hash_equals($stored, $input);
}

/** Completely end the current session (and its cookie). */
function end_session(): void {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

/**
 * Idle timeout. Returns false (and ends the session) if the user was inactive too long.
 * Pass $touch = false to check without counting it as activity.
 */
function enforce_idle_timeout(bool $touch = true): bool {
    if (!isset($_SESSION['user_id'])) {
        return true;
    }
    $now  = time();
    $last = $_SESSION['last_active'] ?? $now;
    if ($now - $last > IDLE_TIMEOUT_SECONDS) {
        end_session();
        return false;
    }
    if ($touch) {
        $_SESSION['last_active'] = $now;
    }
    return true;
}

/** "Sign out of other devices" counter stored on the user. Returns 0 if the column doesn't exist yet. */
function session_epoch_for(mysqli $conn, int $user_id): int {
    $stmt = @$conn->prepare("SELECT session_epoch FROM users WHERE id = ?");
    if (!$stmt) return 0; // migration_04.sql not run yet
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return (int)($row['session_epoch'] ?? 0);
}

/** Signs this account out on EVERY device (database only). Use after a password reset. */
function bump_session_epoch(mysqli $conn, int $user_id): bool {
    $stmt = @$conn->prepare("UPDATE users SET session_epoch = session_epoch + 1 WHERE id = ?");
    if (!$stmt) return false;
    $stmt->bind_param('i', $user_id);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}

/** Signs this account out everywhere except the device making the request. */
function revoke_other_sessions(mysqli $conn, int $user_id): bool {
    $ok = bump_session_epoch($conn, $user_id);
    if ($ok) {
        $_SESSION['epoch'] = session_epoch_for($conn, $user_id); // this device stays signed in
    }
    return $ok;
}

/** False if the account was signed out of other devices since this session started. */
function epoch_ok(): bool {
    global $conn;
    if (!isset($conn) || !($conn instanceof mysqli)) {
        return true;
    }
    $db = session_epoch_for($conn, (int)$_SESSION['user_id']);
    if (!isset($_SESSION['epoch'])) {
        $_SESSION['epoch'] = $db; // sessions that started before this feature simply join in
        return true;
    }
    return (int)$_SESSION['epoch'] === $db;
}

/**
 * Block pages from people who aren't logged in (or have the wrong role).
 * Usage: require_login();                  // any logged-in user
 *        require_login(['Student']);       // students only
 */
function require_login(array $roles = []): void {
    if (!isset($_SESSION['user_id'], $_SESSION['role'])) {
        header("Location: index.php");
        exit();
    }
    if (!enforce_idle_timeout(true)) {
        header("Location: index.php?timeout=1");
        exit();
    }
    if (!epoch_ok()) {
        end_session();
        header("Location: index.php?revoked=1");
        exit();
    }
    if ($roles && !in_array($_SESSION['role'], $roles, true)) {
        header("Location: " . home_for_role($_SESSION['role']));
        exit();
    }
}