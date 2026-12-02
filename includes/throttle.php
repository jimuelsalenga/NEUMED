<?php
// Login limit: 5 wrong passwords for the same email from the same device in 15 minutes locks sign-in for the rest of that time.
// Needs migration_11.sql. If the table is missing, nothing is limited (the site keeps working).
const LOGIN_MAX_FAILS  = 5;
const LOGIN_WINDOW_MIN = 15;

function throttle_key(string $email): string {
    return mb_substr(mb_strtolower(trim($email)), 0, 150);
}

function login_locked(mysqli $conn, string $email): bool {
    $key = throttle_key($email);
    $ip  = $_SERVER['REMOTE_ADDR'] ?? '';
    $stmt = @$conn->prepare(
        "SELECT COUNT(*) AS c FROM login_attempts
          WHERE email = ? AND ip_address = ? AND created_at > (NOW() - INTERVAL " . LOGIN_WINDOW_MIN . " MINUTE)"
    );
    if (!$stmt) return false;
    $stmt->bind_param('ss', $key, $ip);
    $stmt->execute();
    $count = (int)$stmt->get_result()->fetch_assoc()['c'];
    $stmt->close();
    return $count >= LOGIN_MAX_FAILS;
}

function login_fail(mysqli $conn, string $email): void {
    $key = throttle_key($email);
    $ip  = $_SERVER['REMOTE_ADDR'] ?? '';
    $stmt = @$conn->prepare("INSERT INTO login_attempts (email, ip_address) VALUES (?, ?)");
    if (!$stmt) return;
    $stmt->bind_param('ss', $key, $ip);
    @$stmt->execute();
    $stmt->close();
}

function login_clear(mysqli $conn, string $email): void {
    $key = throttle_key($email);
    $ip  = $_SERVER['REMOTE_ADDR'] ?? '';
    $stmt = @$conn->prepare("DELETE FROM login_attempts WHERE email = ? AND ip_address = ?");
    if (!$stmt) return;
    $stmt->bind_param('ss', $key, $ip);
    @$stmt->execute();
    $stmt->close();
}