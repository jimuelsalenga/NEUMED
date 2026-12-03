<?php
require_once 'includes/security.php';
require_once 'includes/db_conn.php';
require_once 'includes/helpers.php';
require_once 'includes/home_data.php';
require_once 'includes/admin.php';
require_login(['Admin']);

$me = (int)$_SESSION['user_id'];
$table_ok = table_exists($conn, 'announcements');
function fail_flash(string $text): void { staff_flash_set('fa-triangle-exclamation', $text); }

/** An empty date means "never expires". Otherwise the announcement is shown through the end of that day. */
function expiry_from_post(string $d): ?string {
    $d = trim($d);
    if ($d === '') return null;
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    return ($dt && $dt->format('Y-m-d') === $d) ? $d . ' 23:59:59' : '';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid()) {
        fail_flash('Your session expired. Please try again.');
    } elseif (!$table_ok) {
        fail_flash('Run migration_06.sql first, then try again.');
    } else {
        try {
            if (isset($_POST['add_ann']) || isset($_POST['edit_ann'])) {
                $title = trim($_POST['title'] ?? '');
                $body  = trim($_POST['body'] ?? '');
                $exp   = expiry_from_post($_POST['expires'] ?? '');

                if (mb_strlen($title) < 3 || mb_strlen($title) > 120) fail_flash('Enter a title (3 to 120 characters).');
                elseif (mb_strlen($body) < 3 || mb_strlen($body) > 1000) fail_flash('Enter the message (up to 1000 characters).');
                elseif ($exp === '')                                  fail_flash('Choose a valid expiry date, or leave it empty.');
                elseif (isset($_POST['add_ann'])) {
                    $stmt = $conn->prepare("INSERT INTO announcements (title, body, is_active, expires_at, created_by) VALUES (?, ?, 1, ?, ?)");
                    $stmt->bind_param('sssi', $title, $body, $exp, $me);
                    $stmt->execute();
                    $stmt->close();

                    if (!empty($_POST['notify_all'])) {
                        $msg = 'Clinic announcement: ' . $title;
                        $stmt = $conn->prepare("INSERT INTO notifications (user_id, message, type) SELECT id, ?, 'Info' FROM users WHERE role = 'Student'");
                        $stmt->bind_param('s', $msg);
                        $stmt->execute();
                        $stmt->close();
                    }
                    audit_log($conn, 'post_announcement', mb_substr($title, 0, 100));
                    staff_flash_set('fa-circle-check', 'Announcement posted. Students see it on Home.');
                } else {
                    $id = (int)($_POST['ann_id'] ?? 0);
                    $stmt = $conn->prepare("UPDATE announcements SET title = ?, body = ?, expires_at = ? WHERE id = ?");
                    $stmt->bind_param('sssi', $title, $body, $exp, $id);
                    $stmt->execute();
                    $stmt->close();
                    audit_log($conn, 'edit_announcement', "announcement #$id");
                    staff_flash_set('fa-circle-check', 'Announcement updated.');
                }
            } elseif (isset($_POST['toggle_ann'])) {
                $id = (int)($_POST['ann_id'] ?? 0);
                $stmt = $conn->prepare("UPDATE announcements SET is_active = 1 - is_active WHERE id = ?");
                $stmt->bind_param('i', $id);
                $stmt->execute();
                $stmt->close();
                staff_flash_set('fa-circle-check', 'Announcement updated.');
            } elseif (isset($_POST['delete_ann'])) {
                $id = (int)($_POST['ann_id'] ?? 0);
                $stmt = $conn->prepare("DELETE FROM announcements WHERE id = ?");
                $stmt->bind_param('i', $id);
                $stmt->execute();
                $stmt->close();
                audit_log($conn, 'delete_announcement', "announcement #$id");
                staff_flash_set('fa-circle-check', 'Announcement deleted.');
            }
        } catch (Throwable $e) {
            error_log('announcements_admin: ' . $e->getMessage());
            fail_flash("That didn't work. Please try again.");
        }
    }
    header("Location: announcements_admin.php");
    exit();
}
$flash = staff_flash_get();

$items = [];
if ($table_ok) {
    $items = $conn->query("SELECT * FROM announcements ORDER BY created_at DESC LIMIT 50")->fetch_all(MYSQLI_ASSOC);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#137a3a">
    <title>Announcements | NEUMed</title>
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
            <h1 class="title">Announcements</h1>
        </div>
    </header>

    <main class="n-page pt-3">

        <?php if (!$table_ok): ?>
            <div class="n-notice bad"><i class="fas fa-triangle-exclamation mt-1" aria-hidden="true"></i><span>Run <strong>migration_06.sql</strong> in phpMyAdmin first.</span></div>
        <?php endif; ?>

        <section class="n-card p-4 mb-3 rise">
            <h2 class="fw-bold mb-3" style="font-size:1.05rem;">Post an announcement</h2>
            <form method="POST" action="announcements_admin.php">
                <?= csrf_field() ?>
                <label class="n-label" for="title">Title</label>
                <input type="text" id="title" name="title" class="form-control n-control mb-3" maxlength="120" required placeholder="For example: Clinic closed on Friday">
                <label class="n-label" for="body">Message</label>
                <textarea id="body" name="body" class="form-control n-control mb-3" rows="3" maxlength="1000" style="height:auto;" required></textarea>
                <label class="n-label" for="expires">Hide it after this date (optional)</label>
                <input type="date" id="expires" name="expires" class="form-control n-control mb-3">
                <label class="d-flex align-items-start gap-2 small mb-3" style="cursor:pointer;">
                    <input type="checkbox" name="notify_all" value="1" style="width:20px;height:20px;accent-color:var(--brand);flex:none;">
                    <span>Also send every student a notification in the app.</span>
                </label>
                <button type="submit" name="add_ann" class="n-btn n-btn-primary n-btn-block"><i class="fas fa-bullhorn" aria-hidden="true"></i> Post announcement</button>
            </form>
        </section>

        <h2 class="n-section-title">Posted</h2>
        <?php foreach ($items as $i => $a):
            $expired = !empty($a['expires_at']) && strtotime($a['expires_at']) < time();
            $live = ((int)$a['is_active'] === 1) && !$expired;
        ?>
            <div class="n-card mb-3 rise" style="--i: <?= min($i, 6) ?>">
                <div class="n-item">
                    <div class="n-bubble <?= $live ? 'ok' : 'idle' ?>"><i class="fas fa-bullhorn" aria-hidden="true"></i></div>
                    <div class="flex-fill" style="min-width:0;">
                        <div class="title"><?= h($a['title']) ?></div>
                        <div class="sub">Posted <?= h(date('M j, Y', strtotime($a['created_at']))) ?><?= !empty($a['expires_at']) ? ' &middot; until ' . h(date('M j', strtotime($a['expires_at']))) : '' ?></div>
                        <span class="n-pill <?= $live ? 'ok' : 'idle' ?>"><?= $expired ? 'Expired' : ((int)$a['is_active'] === 1 ? 'Showing' : 'Hidden') ?></span>
                    </div>
                </div>
                <details class="n-tl">
                    <summary><i class="fas fa-gear" aria-hidden="true"></i> Manage<i class="fas fa-chevron-down chev" aria-hidden="true"></i></summary>
                    <div class="n-tl-body">
                        <form method="POST" action="announcements_admin.php" class="mb-3">
                            <?= csrf_field() ?>
                            <input type="hidden" name="ann_id" value="<?= (int)$a['id'] ?>">
                            <label class="n-label" for="t<?= (int)$a['id'] ?>">Title</label>
                            <input type="text" id="t<?= (int)$a['id'] ?>" name="title" class="form-control n-control mb-2" value="<?= h($a['title']) ?>" maxlength="120" required>
                            <label class="n-label" for="b<?= (int)$a['id'] ?>">Message</label>
                            <textarea id="b<?= (int)$a['id'] ?>" name="body" class="form-control n-control mb-2" rows="3" maxlength="1000" style="height:auto;" required><?= h($a['body']) ?></textarea>
                            <label class="n-label" for="x<?= (int)$a['id'] ?>">Hide it after</label>
                            <input type="date" id="x<?= (int)$a['id'] ?>" name="expires" class="form-control n-control mb-2" value="<?= !empty($a['expires_at']) ? h(date('Y-m-d', strtotime($a['expires_at']))) : '' ?>">
                            <button type="submit" name="edit_ann" class="n-btn n-btn-primary n-btn-sm mt-1"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save</button>
                        </form>
                        <div class="d-flex gap-2" style="border-top:1px solid var(--border); padding-top:14px;">
                            <form method="POST" action="announcements_admin.php">
                                <?= csrf_field() ?>
                                <input type="hidden" name="ann_id" value="<?= (int)$a['id'] ?>">
                                <button type="submit" name="toggle_ann" class="n-btn n-btn-ghost n-btn-sm"><i class="fas <?= (int)$a['is_active'] === 1 ? 'fa-eye-slash' : 'fa-eye' ?>" aria-hidden="true"></i> <?= (int)$a['is_active'] === 1 ? 'Hide' : 'Show' ?></button>
                            </form>
                            <form method="POST" action="announcements_admin.php" onsubmit="return confirm('Delete this announcement?');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="ann_id" value="<?= (int)$a['id'] ?>">
                                <button type="submit" name="delete_ann" class="n-btn n-btn-danger n-btn-sm"><i class="fas fa-trash" aria-hidden="true"></i> Delete</button>
                            </form>
                        </div>
                    </div>
                </details>
            </div>
        <?php endforeach; ?>

        <?php if ($table_ok && !$items): ?>
            <div class="n-empty"><div class="bubble"><i class="fas fa-bullhorn" aria-hidden="true"></i></div><h2>Nothing posted yet</h2><p class="small mb-0">Your announcements will appear here.</p></div>
        <?php endif; ?>
    </main>

    <?php if ($flash): ?><span data-toast="<?= h($flash[1]) ?>" data-toast-icon="<?= h($flash[0]) ?>" hidden></span><?php endif; ?>

    <?php staff_nav(); ?>
    <script src="js/app.js"></script>
</body>
</html>