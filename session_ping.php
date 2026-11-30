<?php
// Called by js/idle.js. Returns JSON only.
require_once 'includes/security.php';
require_once 'includes/db_conn.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

if (!isset($_SESSION['user_id']) || !enforce_idle_timeout(false) || !epoch_ok()) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'expired' => true]);
    exit();
}

// "extend" counts as activity; it must be a POST with the page's CSRF token
if (($_POST['act'] ?? '') === 'extend') {
    if (!csrf_valid()) {
        http_response_code(403);
        echo json_encode(['ok' => false]);
        exit();
    }
    $_SESSION['last_active'] = time();
}

echo json_encode([
    'ok'        => true,
    'remaining' => max(0, IDLE_TIMEOUT_SECONDS - (time() - ($_SESSION['last_active'] ?? time()))),
]);
