<?php
require_once 'includes/security.php';
require_once 'includes/db_conn.php';
require_once 'includes/helpers.php';
require_once 'includes/home_data.php';
require_once 'includes/admin.php';
require_login(['Admin']);

$day_names = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

function pretty_time(string $t): string {
    return date('g:i A', strtotime('2000-01-01 ' . $t));
}

/** "Monday to Friday, 8:00 AM to 5:00 PM" */
function hours_text_from(array $days, string $open, string $close, array $names): string {
    sort($days);
    if (!$days) return 'Closed';
    $range = pretty_time($open) . ' to ' . pretty_time($close);
    $first = $days[0];
    $last  = $days[count($days) - 1];
    if (count($days) >= 3 && ($last - $first + 1) === count($days)) {
        $label = $names[$first] . ' to ' . $names[$last];
    } else {
        $list = [];
        foreach ($days as $d) { $list[] = $names[$d]; }
        $label = count($list) === 1 ? $list[0] : implode(', ', array_slice($list, 0, -1)) . ' and ' . $list[count($list) - 1];
    }
    return $label . ', ' . $range;
}
function fail_flash(string $text): void { staff_flash_set('fa-triangle-exclamation', $text); }

$table_ok = table_exists($conn, 'app_settings');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid()) {
        fail_flash('Your session expired. Please try again.');
    } elseif (!$table_ok) {
        fail_flash('Run migration_06.sql first, then try again.');
    } else {
        try {
            if (isset($_POST['save_deadline']) || isset($_POST['clear_deadline'])) {
                $d = isset($_POST['clear_deadline']) ? '' : trim($_POST['deadline'] ?? '');
                $dt = ($d === '') ? null : DateTime::createFromFormat('Y-m-d', $d);
                if ($d !== '' && (!$dt || $dt->format('Y-m-d') !== $d)) {
                    fail_flash('Choose a valid date.');
                } else {
                    app_setting_set($conn, 'clearance_deadline', $d);
                    audit_log($conn, 'update_settings', $d === '' ? 'deadline removed' : "deadline $d");
                    staff_flash_set('fa-circle-check', $d === '' ? 'Deadline removed.' : 'Deadline saved. Students can see it on Home.');
                }
            } elseif (isset($_POST['save_clinic'])) {
                $name     = trim($_POST['clinic_name'] ?? '');
                $location = trim($_POST['clinic_location'] ?? '');
                $days     = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['days'] ?? [])), function ($d) { return $d >= 1 && $d <= 7; })));
                $open     = trim($_POST['open_time'] ?? '');
                $close    = trim($_POST['close_time'] ?? '');
                $hours    = trim($_POST['hours_text'] ?? '');
                $note     = trim($_POST['clinic_note'] ?? '');
                $lines    = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', (string)($_POST['bring'] ?? ''))), function ($l) { return $l !== ''; }));

                if ($name === '' || mb_strlen($name) > 100)                 fail_flash('Enter the clinic name.');
                elseif (mb_strlen($location) > 150)                          fail_flash('Keep the location under 150 characters.');
                elseif (!preg_match('/^\d{2}:\d{2}$/', $open) || !preg_match('/^\d{2}:\d{2}$/', $close)) fail_flash('Choose the opening and closing times.');
                elseif ($open >= $close)                                     fail_flash('The clinic must close after it opens.');
                elseif (count($lines) > 8)                                   fail_flash('List at most 8 things to bring.');
                elseif (mb_strlen($note) > 200 || mb_strlen($hours) > 120)   fail_flash('The note or the hours text is too long.');
                else {
                    foreach ($lines as $l) { if (mb_strlen($l) > 100) { fail_flash('Keep each "bring" line under 100 characters.'); header("Location: admin_settings.php"); exit(); } }
                    if ($hours === '') $hours = hours_text_from($days, $open, $close, $day_names);

                    $ok = app_setting_set($conn, 'clinic_name', $name)
                       && app_setting_set($conn, 'clinic_location', $location)
                       && app_setting_set($conn, 'clinic_open_days', implode(',', $days))
                       && app_setting_set($conn, 'clinic_open_time', $open)
                       && app_setting_set($conn, 'clinic_close_time', $close)
                       && app_setting_set($conn, 'clinic_hours_text', $hours)
                       && app_setting_set($conn, 'clinic_bring', implode("\n", $lines))
                       && app_setting_set($conn, 'clinic_note', $note);
                    if ($ok) {
                        audit_log($conn, 'update_settings', 'clinic details');
                        staff_flash_set('fa-circle-check', 'Clinic details saved. Students see them on Home.');
                    } else {
                        fail_flash("We couldn't save that. Please try again.");
                    }
                }
            } elseif (isset($_POST['save_contact'])) {
                $se = trim($_POST['support_email'] ?? '');
                $sh = trim($_POST['support_hours'] ?? '');
                $de = trim($_POST['dpo_email'] ?? '');
                $dp = trim($_POST['dpo_phone'] ?? '');
                if ($se !== '' && !filter_var($se, FILTER_VALIDATE_EMAIL))  fail_flash('The support email is not valid.');
                elseif ($de !== '' && !filter_var($de, FILTER_VALIDATE_EMAIL)) fail_flash('The privacy email is not valid.');
                elseif (mb_strlen($sh) > 60)                                 fail_flash('Keep the support hours under 60 characters.');
                elseif (!preg_match('/^[0-9+()\-\s]{0,30}$/', $dp))          fail_flash('The phone number may only use digits, spaces, + ( ) and -.');
                else {
                    $ok = app_setting_set($conn, 'support_email', $se) && app_setting_set($conn, 'support_hours', $sh)
                       && app_setting_set($conn, 'dpo_email', $de) && app_setting_set($conn, 'dpo_phone', $dp);
                    if ($ok) {
                        audit_log($conn, 'update_settings', 'contact details');
                        staff_flash_set('fa-circle-check', 'Contact details saved.');
                    } else {
                        fail_flash("We couldn't save that. Please try again.");
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('admin_settings: ' . $e->getMessage());
            fail_flash("That didn't work. Please try again.");
        }
    }
    header("Location: admin_settings.php");
    exit();
}
$flash = staff_flash_get();

$deadline = trim(app_setting($conn, 'clearance_deadline', ''));
$clinic   = clinic_info($conn);
$contact  = site_contact($conn);
$sel_days = $clinic['open_days'] ?? [];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#137a3a">
    <title>Clinic &amp; settings | NEUMed</title>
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
            <h1 class="title">Clinic &amp; settings</h1>
        </div>
    </header>

    <main class="n-page pt-3">

        <?php if (!$table_ok): ?>
            <div class="n-notice bad"><i class="fas fa-triangle-exclamation mt-1" aria-hidden="true"></i><span>Run <strong>migration_06.sql</strong> in phpMyAdmin first. Saving won't work until then.</span></div>
        <?php endif; ?>

        <!-- Deadline -->
        <section class="n-card p-4 mb-3 rise">
            <div class="d-flex align-items-center gap-3 mb-3">
                <span class="n-bubble wait"><i class="fas fa-calendar-day" aria-hidden="true"></i></span>
                <div><h2 class="fw-bold m-0" style="font-size:1.05rem;">Clearance deadline</h2><div class="muted small">Shown on each student's Home until they are cleared.</div></div>
            </div>
            <form method="POST" action="admin_settings.php">
                <?= csrf_field() ?>
                <label class="n-label" for="deadline">Last day to complete the requirements</label>
                <input type="date" id="deadline" name="deadline" class="form-control n-control mb-3" value="<?= h($deadline) ?>">
                <div class="d-flex gap-2">
                    <button type="submit" name="save_deadline" class="n-btn n-btn-primary flex-fill">Save deadline</button>
                    <?php if ($deadline !== ''): ?><button type="submit" name="clear_deadline" class="n-btn n-btn-ghost">Remove</button><?php endif; ?>
                </div>
            </form>
        </section>

        <!-- Clinic -->
        <section class="n-card p-4 mb-3 rise" style="--i:1">
            <div class="d-flex align-items-center gap-3 mb-3">
                <span class="n-bubble ok"><i class="fas fa-house-medical" aria-hidden="true"></i></span>
                <div><h2 class="fw-bold m-0" style="font-size:1.05rem;">Visit the clinic</h2><div class="muted small">Shown to students on Home.</div></div>
            </div>
            <form method="POST" action="admin_settings.php">
                <?= csrf_field() ?>
                <label class="n-label" for="clinic_name">Clinic name</label>
                <input type="text" id="clinic_name" name="clinic_name" class="form-control n-control mb-3" value="<?= h($clinic['name']) ?>" maxlength="100" required>

                <label class="n-label" for="clinic_location">Where is it? (building and room)</label>
                <input type="text" id="clinic_location" name="clinic_location" class="form-control n-control mb-3" value="<?= h($clinic['location']) ?>" maxlength="150" placeholder="For example: Room 105, Main Building">

                <div class="n-label">Open on</div>
                <div class="d-flex flex-wrap gap-2 mb-3">
                    <?php foreach ($day_names as $n => $dn): ?>
                        <label class="n-pill idle" style="cursor:pointer; padding:8px 12px;">
                            <input type="checkbox" name="days[]" value="<?= $n ?>" <?= in_array($n, $sel_days, true) ? 'checked' : '' ?> style="accent-color:var(--brand);"> <?= h(substr($dn, 0, 3)) ?>
                        </label>
                    <?php endforeach; ?>
                </div>

                <div class="row g-2 mb-3">
                    <div class="col-6"><label class="n-label" for="open_time">Opens</label><input type="time" id="open_time" name="open_time" class="form-control n-control" value="<?= h($clinic['open_time']) ?>" required></div>
                    <div class="col-6"><label class="n-label" for="close_time">Closes</label><input type="time" id="close_time" name="close_time" class="form-control n-control" value="<?= h($clinic['close_time']) ?>" required></div>
                </div>

                <label class="n-label" for="hours_text">Hours as students read them (leave empty to fill in automatically)</label>
                <input type="text" id="hours_text" name="hours_text" class="form-control n-control mb-3" value="" maxlength="120" placeholder="Now: <?= h($clinic['hours_text']) ?>">

                <label class="n-label" for="bring">What should students bring? (one per line)</label>
                <textarea id="bring" name="bring" class="form-control n-control mb-3" rows="3" style="height:auto;"><?= h(implode("\n", $clinic['bring'])) ?></textarea>

                <label class="n-label" for="clinic_note">Extra note (optional)</label>
                <input type="text" id="clinic_note" name="clinic_note" class="form-control n-control mb-3" value="<?= h($clinic['note'] ?? '') ?>" maxlength="200" placeholder="For example: Bring a valid school ID.">

                <button type="submit" name="save_clinic" class="n-btn n-btn-primary n-btn-block"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save clinic details</button>
            </form>
        </section>

        <!-- Contacts -->
        <section class="n-card p-4 mb-3 rise" style="--i:2">
            <div class="d-flex align-items-center gap-3 mb-3">
                <span class="n-bubble idle"><i class="fas fa-envelope" aria-hidden="true"></i></span>
                <div><h2 class="fw-bold m-0" style="font-size:1.05rem;">Contact details</h2><div class="muted small">Used on the Help page and the Privacy Policy.</div></div>
            </div>
            <form method="POST" action="admin_settings.php">
                <?= csrf_field() ?>
                <label class="n-label" for="support_email">Clinic email (Help page)</label>
                <input type="email" id="support_email" name="support_email" class="form-control n-control mb-3" value="<?= h($contact['support_email']) ?>">
                <label class="n-label" for="support_hours">Clinic reply hours (Help page)</label>
                <input type="text" id="support_hours" name="support_hours" class="form-control n-control mb-3" value="<?= h($contact['support_hours']) ?>" maxlength="60">
                <label class="n-label" for="dpo_email">Data Privacy Office email (Privacy Policy)</label>
                <input type="email" id="dpo_email" name="dpo_email" class="form-control n-control mb-3" value="<?= h($contact['dpo_email']) ?>">
                <label class="n-label" for="dpo_phone">Data Privacy Office phone (optional)</label>
                <input type="text" id="dpo_phone" name="dpo_phone" class="form-control n-control mb-3" value="<?= h($contact['dpo_phone']) ?>" maxlength="30">
                <button type="submit" name="save_contact" class="n-btn n-btn-primary n-btn-block"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save contact details</button>
            </form>
        </section>
    </main>

    <?php if ($flash): ?><span data-toast="<?= h($flash[1]) ?>" data-toast-icon="<?= h($flash[0]) ?>" hidden></span><?php endif; ?>

    <?php staff_nav(); ?>
    <script src="js/app.js"></script>
</body>
</html>