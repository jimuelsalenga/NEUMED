<?php
require_once 'includes/security.php';
require_once 'includes/db_conn.php';
require_once 'includes/helpers.php';
require_once 'includes/admin.php';
require_login(['Admin']);

$has_valid = has_column($conn, 'requirements', 'valid_months');

function req_name_taken(mysqli $conn, string $name, int $except = 0): bool {
    $stmt = $conn->prepare("SELECT id FROM requirements WHERE req_name = ? AND id <> ?");
    $stmt->bind_param('si', $name, $except);
    $stmt->execute();
    $found = $stmt->get_result()->num_rows > 0;
    $stmt->close();
    return $found;
}
function fail_flash(string $text): void { staff_flash_set('fa-triangle-exclamation', $text); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid()) {
        fail_flash('Your session expired. Please try again.');
    } else {
        try {
            $changed = false;

            if (isset($_POST['add_req'])) {
                $name   = trim($_POST['req_name'] ?? '');
                $desc   = trim($_POST['description'] ?? '');
                $months = max(0, min(60, (int)($_POST['valid_months'] ?? 0)));

                if (mb_strlen($name) < 2 || mb_strlen($name) > 100) fail_flash('Enter the requirement name.');
                elseif (mb_strlen($desc) > 255)                      fail_flash('Keep the description under 255 characters.');
                elseif (req_name_taken($conn, $name))                fail_flash('A requirement with that name already exists.');
                else {
                    if ($has_valid) {
                        $stmt = $conn->prepare("INSERT INTO requirements (req_name, description, is_active, valid_months) VALUES (?, ?, 1, NULLIF(?, 0))");
                        $stmt->bind_param('ssi', $name, $desc, $months);
                    } else {
                        $stmt = $conn->prepare("INSERT INTO requirements (req_name, description, is_active) VALUES (?, ?, 1)");
                        $stmt->bind_param('ss', $name, $desc);
                    }
                    $stmt->execute();
                    $stmt->close();
                    audit_log($conn, 'add_requirement', $name);
                    staff_flash_set('fa-circle-check', 'Requirement added. Students must now submit it to be cleared.');
                    $changed = true;
                }
            } elseif (isset($_POST['edit_req'])) {
                $id     = (int)($_POST['req_id'] ?? 0);
                $name   = trim($_POST['req_name'] ?? '');
                $desc   = trim($_POST['description'] ?? '');
                $months = max(0, min(60, (int)($_POST['valid_months'] ?? 0)));

                $stmt = $conn->prepare("SELECT req_name FROM requirements WHERE id = ?");
                $stmt->bind_param('i', $id);
                $stmt->execute();
                $old = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                if (!$old)                                           fail_flash('That requirement was not found.');
                elseif (mb_strlen($name) < 2 || mb_strlen($name) > 100) fail_flash('Enter the requirement name.');
                elseif (mb_strlen($desc) > 255)                      fail_flash('Keep the description under 255 characters.');
                elseif (req_name_taken($conn, $name, $id))           fail_flash('A requirement with that name already exists.');
                else {
                    $conn->begin_transaction();
                    try {
                        if ($has_valid) {
                            $stmt = $conn->prepare("UPDATE requirements SET req_name = ?, description = ?, valid_months = NULLIF(?, 0) WHERE id = ?");
                            $stmt->bind_param('ssii', $name, $desc, $months, $id);
                        } else {
                            $stmt = $conn->prepare("UPDATE requirements SET req_name = ?, description = ? WHERE id = ?");
                            $stmt->bind_param('ssi', $name, $desc, $id);
                        }
                        $stmt->execute();
                        $stmt->close();

                        // Documents are linked to a requirement by its name, so a rename must follow them
                        if ($name !== $old['req_name']) {
                            $stmt = $conn->prepare("UPDATE submissions SET document_type = ? WHERE document_type = ?");
                            $stmt->bind_param('ss', $name, $old['req_name']);
                            $stmt->execute();
                            $stmt->close();
                            if (table_exists($conn, 'submission_history')) {
                                $stmt = $conn->prepare("UPDATE submission_history SET document_type = ? WHERE document_type = ?");
                                $stmt->bind_param('ss', $name, $old['req_name']);
                                $stmt->execute();
                                $stmt->close();
                            }
                        }
                        $conn->commit();
                    } catch (Throwable $e) {
                        $conn->rollback();
                        throw $e;
                    }
                    audit_log($conn, 'edit_requirement', $old['req_name'] . ($name !== $old['req_name'] ? " renamed to $name" : ''));
                    staff_flash_set('fa-circle-check', 'Requirement updated.');
                    $changed = true;
                }
            } elseif (isset($_POST['toggle_req'])) {
                $id = (int)($_POST['req_id'] ?? 0);
                $stmt = $conn->prepare("UPDATE requirements SET is_active = 1 - is_active WHERE id = ?");
                $stmt->bind_param('i', $id);
                $stmt->execute();
                $stmt->close();
                audit_log($conn, 'toggle_requirement', "requirement #$id");
                staff_flash_set('fa-circle-check', 'Requirement updated. Everyone\'s clearance was recalculated.');
                $changed = true;
            } elseif (isset($_POST['delete_req'])) {
                $id = (int)($_POST['req_id'] ?? 0);
                $stmt = $conn->prepare("SELECT req_name, (SELECT COUNT(*) FROM submissions s WHERE s.document_type = requirements.req_name) AS uses FROM requirements WHERE id = ?");
                $stmt->bind_param('i', $id);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if (!$row)                    fail_flash('That requirement was not found.');
                elseif ((int)$row['uses'] > 0) fail_flash('Students already submitted this one, so it cannot be deleted. Hide it instead.');
                else {
                    $stmt = $conn->prepare("DELETE FROM requirements WHERE id = ?");
                    $stmt->bind_param('i', $id);
                    $stmt->execute();
                    $stmt->close();
                    audit_log($conn, 'delete_requirement', $row['req_name']);
                    staff_flash_set('fa-circle-check', 'Requirement deleted.');
                    $changed = true;
                }
            }

            if ($changed) sync_clearance($conn);   // who is cleared depends on the list of requirements
        } catch (Throwable $e) {
            error_log('policy_management: ' . $e->getMessage());
            fail_flash("That didn't work. Please check the details and try again.");
        }
    }
    header("Location: policy_management.php");
    exit();
}
$flash = staff_flash_get();

$rows = $conn->query(
    "SELECT r.*, (SELECT COUNT(*) FROM submissions s WHERE s.document_type = r.req_name) AS uses
       FROM requirements r ORDER BY r.is_active DESC, r.id ASC"
)->fetch_all(MYSQLI_ASSOC);
$active_n = 0;
foreach ($rows as $r) { if ((int)$r['is_active'] === 1) $active_n++; }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#137a3a">
    <title>Requirements | NEUMed</title>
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
            <h1 class="title">Requirements</h1>
            <span class="n-pill ok"><?= $active_n ?> active</span>
        </div>
    </header>

    <main class="n-page pt-3">

        <div class="n-notice warn rise"><i class="fas fa-circle-info mt-1" aria-hidden="true"></i>
            <span>Students are <strong>cleared only when every active requirement is approved</strong>. Adding or showing a requirement can make cleared students "not cleared" again.</span>
        </div>

        <details class="n-card n-clinic mb-3 rise" style="--i:1">
            <summary>
                <span class="n-bubble ok"><i class="fas fa-plus" aria-hidden="true"></i></span>
                <div class="fw-bold" style="font-size:.95rem;">Add a requirement</div>
                <i class="fas fa-chevron-down chev" aria-hidden="true"></i>
            </summary>
            <div class="detail">
                <form method="POST" action="policy_management.php" class="pt-3">
                    <?= csrf_field() ?>
                    <label class="n-label" for="n_name">Name</label>
                    <input type="text" id="n_name" name="req_name" class="form-control n-control mb-3" maxlength="100" placeholder="For example: Dental Certificate" required>
                    <label class="n-label" for="n_desc">Short description (students see this)</label>
                    <textarea id="n_desc" name="description" class="form-control n-control mb-3" rows="2" maxlength="255" style="height:auto;"></textarea>
                    <?php if ($has_valid): ?>
                        <label class="n-label" for="n_months">Counts for how many months? (0 = no limit)</label>
                        <input type="number" id="n_months" name="valid_months" class="form-control n-control mb-3" min="0" max="60" value="0">
                    <?php endif; ?>
                    <button type="submit" name="add_req" class="n-btn n-btn-primary n-btn-block"><i class="fas fa-plus" aria-hidden="true"></i> Add requirement</button>
                </form>
            </div>
        </details>

        <?php foreach ($rows as $i => $r): $on = ((int)$r['is_active'] === 1); ?>
            <div class="n-card mb-3 rise" style="--i: <?= min($i + 2, 6) ?>">
                <div class="n-item">
                    <div class="n-bubble <?= $on ? 'ok' : 'idle' ?>"><i class="fas fa-file-medical" aria-hidden="true"></i></div>
                    <div class="flex-fill" style="min-width:0;">
                        <div class="title"><?= h($r['req_name']) ?></div>
                        <?php if (!empty($r['description'])): ?><div class="sub"><?= h($r['description']) ?></div><?php endif; ?>
                        <span class="n-pill <?= $on ? 'ok' : 'idle' ?>"><?= $on ? 'Required' : 'Hidden' ?></span>
                        <span class="n-pill idle"><?= (int)$r['uses'] ?> submitted</span>
                        <?php if ($has_valid && !empty($r['valid_months'])): ?><span class="n-pill wait">Counts <?= (int)$r['valid_months'] ?> months</span><?php endif; ?>
                    </div>
                </div>
                <details class="n-tl">
                    <summary><i class="fas fa-gear" aria-hidden="true"></i> Manage<i class="fas fa-chevron-down chev" aria-hidden="true"></i></summary>
                    <div class="n-tl-body">
                        <form method="POST" action="policy_management.php" class="mb-3">
                            <?= csrf_field() ?>
                            <input type="hidden" name="req_id" value="<?= (int)$r['id'] ?>">
                            <label class="n-label" for="rn<?= (int)$r['id'] ?>">Name</label>
                            <input type="text" id="rn<?= (int)$r['id'] ?>" name="req_name" class="form-control n-control mb-2" value="<?= h($r['req_name']) ?>" maxlength="100" required>
                            <label class="n-label" for="rd<?= (int)$r['id'] ?>">Description</label>
                            <textarea id="rd<?= (int)$r['id'] ?>" name="description" class="form-control n-control mb-2" rows="2" maxlength="255" style="height:auto;"><?= h($r['description']) ?></textarea>
                            <?php if ($has_valid): ?>
                                <label class="n-label" for="rm<?= (int)$r['id'] ?>">Counts for how many months? (0 = no limit)</label>
                                <input type="number" id="rm<?= (int)$r['id'] ?>" name="valid_months" class="form-control n-control mb-2" min="0" max="60" value="<?= (int)($r['valid_months'] ?? 0) ?>">
                            <?php endif; ?>
                            <button type="submit" name="edit_req" class="n-btn n-btn-primary n-btn-sm mt-1"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save</button>
                        </form>

                        <div class="d-flex gap-2" style="border-top:1px solid var(--border); padding-top:14px;">
                            <form method="POST" action="policy_management.php" onsubmit="return confirm('<?= $on ? 'Hide this requirement? Students will no longer need it.' : 'Show this requirement again? Students will need it to be cleared.' ?>');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="req_id" value="<?= (int)$r['id'] ?>">
                                <button type="submit" name="toggle_req" class="n-btn n-btn-ghost n-btn-sm"><i class="fas <?= $on ? 'fa-eye-slash' : 'fa-eye' ?>" aria-hidden="true"></i> <?= $on ? 'Hide' : 'Show again' ?></button>
                            </form>
                            <?php if ((int)$r['uses'] === 0): ?>
                            <form method="POST" action="policy_management.php" onsubmit="return confirm('Delete this requirement?');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="req_id" value="<?= (int)$r['id'] ?>">
                                <button type="submit" name="delete_req" class="n-btn n-btn-danger n-btn-sm"><i class="fas fa-trash" aria-hidden="true"></i> Delete</button>
                            </form>
                            <?php endif; ?>
                        </div>
                    </div>
                </details>
            </div>
        <?php endforeach; ?>

        <?php if (!$rows): ?>
            <div class="n-empty"><div class="bubble"><i class="fas fa-file-circle-plus" aria-hidden="true"></i></div><h2>No requirements yet</h2><p class="small mb-0">Add the first one above.</p></div>
        <?php endif; ?>
    </main>

    <?php if ($flash): ?><span data-toast="<?= h($flash[1]) ?>" data-toast-icon="<?= h($flash[0]) ?>" hidden></span><?php endif; ?>

    <?php staff_nav(); ?>
    <script src="js/app.js"></script>
</body>
</html>