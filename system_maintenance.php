<?php
require_once 'includes/security.php';
require_once 'includes/db_conn.php';
require_once 'includes/helpers.php';
require_once 'includes/admin.php';
require_login(['Admin']);

$uploads = __DIR__ . '/uploads';
const MAX_ZIP_BYTES = 314572800; // 300 MB
function fail_flash(string $text): void { staff_flash_set('fa-triangle-exclamation', $text); }

/** Sends the whole database as one .sql file. Written in PHP, so it needs no outside program. */
function stream_sql_backup(mysqli $conn): void {
    @set_time_limit(300);
    while (ob_get_level() > 0) { ob_end_clean(); }
    header('Content-Type: application/sql; charset=utf-8');
    header('Content-Disposition: attachment; filename="neumed-backup-' . date('Y-m-d_H-i') . '.sql"');
    header('Cache-Control: private, no-store');

    echo "-- NEUMed database backup, " . date('c') . "\n";
    echo "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n";

    $tables = [];
    $res = $conn->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'");
    while ($row = $res->fetch_row()) { $tables[] = $row[0]; }

    foreach ($tables as $t) {
        $q = '`' . str_replace('`', '``', $t) . '`';
        $create = $conn->query("SHOW CREATE TABLE $q")->fetch_row();
        echo "DROP TABLE IF EXISTS $q;\n" . $create[1] . ";\n\n";

        $data = $conn->query("SELECT * FROM $q", MYSQLI_USE_RESULT);
        while ($row = $data->fetch_row()) {
            $vals = [];
            foreach ($row as $v) {
                $vals[] = ($v === null) ? 'NULL' : "'" . $conn->real_escape_string((string)$v) . "'";
            }
            echo "INSERT INTO $q VALUES (" . implode(',', $vals) . ");\n";
        }
        $data->free();
        echo "\n";
    }
    echo "SET FOREIGN_KEY_CHECKS = 1;\n";
}

/** Last lines of a (possibly huge) log file without reading all of it. */
function tail_lines(string $file, int $lines = 30, int $bytes = 65536): array {
    $size = @filesize($file);
    $fh = @fopen($file, 'rb');
    if (!$fh || !$size) return [];
    fseek($fh, max(0, $size - $bytes));
    $chunk = stream_get_contents($fh);
    fclose($fh);
    $all = preg_split('/\r\n|\r|\n/', trim((string)$chunk));
    return array_slice($all, -$lines);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid()) {
        fail_flash('Your session expired. Please try again.');
    } elseif (isset($_POST['backup_sql'])) {
        audit_log($conn, 'backup_database', 'SQL backup downloaded');
        stream_sql_backup($conn);
        exit();
    } elseif (isset($_POST['backup_files'])) {
        $stats = folder_stats($uploads);
        if (!class_exists('ZipArchive'))            fail_flash('The zip extension is not turned on in PHP. Copy the uploads folder by hand instead.');
        elseif ($stats['count'] === 0)               fail_flash('There are no uploaded documents yet.');
        elseif ($stats['size'] > MAX_ZIP_BYTES)      fail_flash('The documents are over 300 MB. Copy the uploads folder by hand instead.');
        else {
            @set_time_limit(300);
            $tmp = tempnam(sys_get_temp_dir(), 'neumed');
            $zip = new ZipArchive();
            if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
                fail_flash("We couldn't create the zip file.");
            } else {
                $root = realpath($uploads);
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
                foreach ($it as $f) {
                    if ($f->isFile() && $f->getFilename() !== '.htaccess') {
                        $zip->addFile($f->getPathname(), str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1)));
                    }
                }
                $zip->close();
                audit_log($conn, 'backup_documents', $stats['count'] . ' files');
                while (ob_get_level() > 0) { ob_end_clean(); }
                header('Content-Type: application/zip');
                header('Content-Disposition: attachment; filename="neumed-documents-' . date('Y-m-d_H-i') . '.zip"');
                header('Content-Length: ' . filesize($tmp));
                header('Cache-Control: private, no-store');
                readfile($tmp);
                @unlink($tmp);
                exit();
            }
        }
    }
    header("Location: system_maintenance.php");
    exit();
}
$flash = staff_flash_get();

// ---- Health numbers ----
$stats = folder_stats($uploads);
$db_name = $conn->query("SELECT DATABASE() AS d")->fetch_assoc()['d'];
$db_size = (int)($conn->query("SELECT COALESCE(SUM(data_length + index_length), 0) AS s FROM information_schema.tables WHERE table_schema = DATABASE()")->fetch_assoc()['s'] ?? 0);
$users_n = (int)$conn->query("SELECT COUNT(*) AS c FROM users")->fetch_assoc()['c'];
$docs_n  = (int)$conn->query("SELECT COUNT(*) AS c FROM submissions")->fetch_assoc()['c'];

function ini_bytes(string $v): int {
    $v = trim($v);
    $n = (int)$v;
    $u = strtolower(substr($v, -1));
    if ($u === 'g') return $n * 1073741824;
    if ($u === 'm') return $n * 1048576;
    if ($u === 'k') return $n * 1024;
    return $n;
}
$upload_max = ini_get('upload_max_filesize');
$post_max   = ini_get('post_max_size');
$limits_ok  = ini_bytes($upload_max) >= 6 * 1048576 && ini_bytes($post_max) >= 6 * 1048576;

$log_file  = (string)ini_get('error_log');
$log_lines = ($log_file !== '' && is_readable($log_file)) ? tail_lines($log_file) : [];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#137a3a">
    <title>Backup &amp; system | NEUMed</title>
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

    <header class="n-sticky">
        <div class="n-topbar">
            <a href="admin_dashboard.php" class="n-iconbtn" aria-label="Back"><i class="fas fa-arrow-left" aria-hidden="true"></i></a>
            <h1 class="title">Backup &amp; system</h1>
        </div>
    </header>

    <main class="n-page pt-3">

        <?php if (!$limits_ok): ?>
            <div class="n-notice warn rise"><i class="fas fa-triangle-exclamation mt-1" aria-hidden="true"></i>
                <span>Your server only allows uploads up to <strong><?= h($upload_max) ?></strong> (post limit <?= h($post_max) ?>), but NEUMed accepts files up to 5 MB. Raise <code>upload_max_filesize</code> and <code>post_max_size</code> to at least 6M in <code>php.ini</code>.</span>
            </div>
        <?php endif; ?>

        <section class="n-card p-4 mb-3 rise">
            <div class="d-flex align-items-center gap-3 mb-3">
                <span class="n-bubble wait"><i class="fas fa-database" aria-hidden="true"></i></span>
                <div><h2 class="fw-bold m-0" style="font-size:1.05rem;">Database backup</h2><div class="muted small">Accounts, statuses, settings and logs (not the document files).</div></div>
            </div>
            <form method="POST" action="system_maintenance.php">
                <?= csrf_field() ?>
                <button type="submit" name="backup_sql" class="n-btn n-btn-primary n-btn-block"><i class="fas fa-download" aria-hidden="true"></i> Download database backup (.sql)</button>
            </form>
        </section>

        <section class="n-card p-4 mb-3 rise" style="--i:1">
            <div class="d-flex align-items-center gap-3 mb-3">
                <span class="n-bubble ok"><i class="fas fa-folder-open" aria-hidden="true"></i></span>
                <div><h2 class="fw-bold m-0" style="font-size:1.05rem;">Documents backup</h2><div class="muted small"><?= $stats['count'] ?> files, <?= h(format_bytes($stats['size'])) ?></div></div>
            </div>
            <form method="POST" action="system_maintenance.php">
                <?= csrf_field() ?>
                <button type="submit" name="backup_files" class="n-btn n-btn-ghost n-btn-block"><i class="fas fa-file-zipper" aria-hidden="true"></i> Download documents (.zip)</button>
            </form>
        </section>

        <div class="n-notice warn rise" style="--i:2"><i class="fas fa-lock mt-1" aria-hidden="true"></i>
            <span>Backups contain private student information. Keep them somewhere safe, never in a shared folder or email.</span>
        </div>

        <h2 class="n-section-title">System</h2>
        <section class="n-card p-3 mb-3 rise" style="--i:3">
            <?php
            $info = [
                'PHP version'      => PHP_VERSION,
                'Database'         => $db_name . ' (MySQL ' . $conn->server_info . ')',
                'Database size'    => format_bytes($db_size),
                'Accounts'         => $users_n,
                'Documents'        => $docs_n,
                'Upload limit'     => $upload_max . ' per file (post limit ' . $post_max . ')',
            ];
            foreach ($info as $label => $value): ?>
                <div class="d-flex justify-content-between gap-3 py-2 small" style="border-top:1px solid var(--border);">
                    <span class="muted"><?= h($label) ?></span><strong style="text-align:right;"><?= h((string)$value) ?></strong>
                </div>
            <?php endforeach; ?>
        </section>

        <details class="n-card n-clinic mb-3 rise" style="--i:4">
            <summary>
                <span class="n-bubble idle"><i class="fas fa-terminal" aria-hidden="true"></i></span>
                <div><div class="fw-bold" style="font-size:.95rem;">Recent server errors</div><div class="muted" style="font-size:.75rem;">Last <?= count($log_lines) ?> lines of the PHP error log</div></div>
                <i class="fas fa-chevron-down chev" aria-hidden="true"></i>
            </summary>
            <div class="detail">
                <?php if ($log_lines): ?>
                    <div style="font-family:monospace; font-size:.7rem; max-height:300px; overflow:auto; padding-top:10px;">
                        <?php foreach ($log_lines as $line): ?><div class="mb-1" style="word-break:break-word;"><?= h(mb_substr($line, 0, 400)) ?></div><?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <p class="muted small mt-3 mb-0">No readable error log was found<?= $log_file !== '' ? ' at ' . h($log_file) : '' ?>.</p>
                <?php endif; ?>
            </div>
        </details>
    </main>

    <?php if ($flash): ?><span data-toast="<?= h($flash[1]) ?>" data-toast-icon="<?= h($flash[0]) ?>" hidden></span><?php endif; ?>

    <?php staff_nav(); ?>
    <script src="js/app.js"></script>
</body>
</html>