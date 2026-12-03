<?php
// Helpers for the Admin pages. Include AFTER security.php, db_conn.php and helpers.php.
require_once __DIR__ . '/staff.php';

function format_bytes(int $b): string {
    if ($b >= 1073741824) return round($b / 1073741824, 1) . ' GB';
    if ($b >= 1048576)    return round($b / 1048576, 1) . ' MB';
    if ($b >= 1024)       return round($b / 1024) . ' KB';
    return $b . ' B';
}

/** Size and number of the files in a folder (ignores the .htaccess guard file). */
function folder_stats(string $dir): array {
    $size = 0;
    $count = 0;
    if (is_dir($dir)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile() && $f->getFilename() !== '.htaccess') {
                $size += $f->getSize();
                $count++;
            }
        }
    }
    return ['size' => $size, 'count' => $count];
}

function count_admins(mysqli $conn): int {
    $r = $conn->query("SELECT COUNT(*) AS c FROM users WHERE role = 'Admin'");
    return (int)$r->fetch_assoc()['c'];
}

function table_exists(mysqli $conn, string $table): bool {
    $t = preg_replace('/[^a-z0-9_]/i', '', $table);
    $r = $conn->query("SHOW TABLES LIKE '" . $conn->real_escape_string($t) . "'");
    return $r && $r->num_rows > 0;
}

/**
 * Permanently delete an account. The database row goes first (its documents, notifications and history go with it),
 * and only if that worked are the uploaded files and the photo removed from the disk.
 */
function delete_user_account(mysqli $conn, int $uid): bool {
    $paths = [];

    $stmt = $conn->prepare("SELECT file_path FROM submissions WHERE student_id = ?");
    $stmt->bind_param('i', $uid);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($r = $res->fetch_assoc()) { $paths[] = $r['file_path']; }
    $stmt->close();

    if (has_column($conn, 'users', 'photo_path')) {
        $stmt = $conn->prepare("SELECT photo_path FROM users WHERE id = ?");
        $stmt->bind_param('i', $uid);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!empty($row['photo_path'])) $paths[] = $row['photo_path'];
    }

    $stmt = $conn->prepare("DELETE FROM users WHERE id = ?");
    $stmt->bind_param('i', $uid);
    $ok = $stmt->execute();
    $stmt->close();

    if ($ok) {
        $root = realpath(__DIR__ . '/../uploads');
        foreach ($paths as $p) {
            $full = realpath(__DIR__ . '/../' . $p);
            if ($root && $full && strpos($full, $root . DIRECTORY_SEPARATOR) === 0 && is_file($full)) {
                @unlink($full);
            }
        }
    }
    return $ok;
}