<?php
require_once 'includes/security.php';
require_once 'includes/db_conn.php';
require_once 'includes/helpers.php';
require_once 'includes/courses.php';
require_once 'includes/admin.php';
require_login(['Admin']);

$roles = ['Student', 'Medical Staff', 'Admin'];
$me = (int)$_SESSION['user_id'];
$photo_col = has_column($conn, 'users', 'photo_path');
$photo_sel = $photo_col ? "(u.photo_path IS NOT NULL AND u.photo_path <> '')" : "0";

function find_user(mysqli $conn, int $id): ?array {
    $stmt = $conn->prepare("SELECT id, fullname, email, role, student_number, course, year FROM users WHERE id = ?");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}
function email_taken(mysqli $conn, string $email, int $except = 0): bool {
    $stmt = $conn->prepare("SELECT id FROM users WHERE email = ? AND id <> ?");
    $stmt->bind_param('si', $email, $except);
    $stmt->execute();
    $found = $stmt->get_result()->num_rows > 0;
    $stmt->close();
    return $found;
}
function student_number_taken(mysqli $conn, string $sn, int $except = 0): bool {
    if ($sn === '' || !has_column($conn, 'users', 'student_number')) return false;
    $stmt = $conn->prepare("SELECT id FROM users WHERE student_number = ? AND id <> ?");
    $stmt->bind_param('si', $sn, $except);
    $stmt->execute();
    $found = $stmt->get_result()->num_rows > 0;
    $stmt->close();
    return $found;
}
function fail_flash(string $text): void { staff_flash_set('fa-triangle-exclamation', $text); }

// ---------------------------------------------------------------- actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid()) {
        fail_flash('Your session expired. Please try again.');
    } else {
        try {
            if (isset($_POST['add_user'])) {
                $name   = trim($_POST['fullname'] ?? '');
                $email  = strtolower(trim($_POST['email'] ?? ''));
                $role   = $_POST['role'] ?? '';
                $pass   = $_POST['password'] ?? '';
                $sn     = trim($_POST['student_number'] ?? '');
                $course = $_POST['course'] ?? '';
                $year   = $_POST['year'] ?? '';

                if (mb_strlen($name) < 2 || mb_strlen($name) > 100)      fail_flash('Enter the full name.');
                elseif (!filter_var($email, FILTER_VALIDATE_EMAIL))       fail_flash('Enter a valid email address.');
                elseif (!in_array($role, $roles, true))                   fail_flash('Choose a role.');
                elseif (strlen($pass) < 8)                                fail_flash('The temporary password needs at least 8 characters.');
                elseif (email_taken($conn, $email))                       fail_flash('That email is already used by another account.');
                elseif ($role === 'Student' && student_number_taken($conn, $sn)) fail_flash('That student number is already used.');
                else {
                    $cols = ['fullname', 'email', 'role', 'password'];
                    $vals = [$name, $email, $role, password_hash($pass, PASSWORD_DEFAULT)];
                    if ($role === 'Student') {
                        if ($sn !== '' && has_column($conn, 'users', 'student_number')) { $cols[] = 'student_number'; $vals[] = $sn; }
                        if (in_array($course, $courses, true))     { $cols[] = 'course'; $vals[] = $course; }
                        if (in_array($year, $year_levels, true))   { $cols[] = 'year';   $vals[] = $year; }
                    }
                    $sql = "INSERT INTO users (" . implode(', ', $cols) . ") VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ")";
                    $stmt = $conn->prepare($sql);
                    $stmt->bind_param(str_repeat('s', count($vals)), ...$vals);
                    $stmt->execute();
                    $new_id = (int)$conn->insert_id;
                    $stmt->close();

                    // An account made by the Admin is already trusted, so it does not need to verify its email
                    if (has_column($conn, 'users', 'email_verified')) {
                        $stmt = $conn->prepare("UPDATE users SET email_verified = 1, email_verified_at = NOW() WHERE id = ?");
                        $stmt->bind_param('i', $new_id);
                        $stmt->execute();
                        $stmt->close();
                    }
                    audit_log($conn, 'create_user', "user #$new_id ($role)");
                    staff_flash_set('fa-circle-check', "Account created for $name. Share the temporary password with them privately.");
                }
            } elseif (isset($_POST['edit_user'])) {
                $uid    = (int)($_POST['user_id'] ?? 0);
                $u      = find_user($conn, $uid);
                $name   = trim($_POST['fullname'] ?? '');
                $email  = strtolower(trim($_POST['email'] ?? ''));
                $role   = $_POST['role'] ?? '';
                $sn     = trim($_POST['student_number'] ?? '');
                $course = $_POST['course'] ?? '';
                $year   = $_POST['year'] ?? '';

                if (!$u)                                                  fail_flash('That account was not found.');
                elseif (mb_strlen($name) < 2 || mb_strlen($name) > 100)   fail_flash('Enter the full name.');
                elseif (!filter_var($email, FILTER_VALIDATE_EMAIL))       fail_flash('Enter a valid email address.');
                elseif (!in_array($role, $roles, true))                   fail_flash('Choose a role.');
                elseif ($uid === $me && $role !== $u['role'])             fail_flash('You cannot change your own role.');
                elseif ($u['role'] === 'Admin' && $role !== 'Admin' && count_admins($conn) <= 1) fail_flash('There must always be at least one Admin.');
                elseif (email_taken($conn, $email, $uid))                 fail_flash('That email is already used by another account.');
                elseif ($role === 'Student' && student_number_taken($conn, $sn, $uid)) fail_flash('That student number is already used.');
                else {
                    $stmt = $conn->prepare("UPDATE users SET fullname = ?, email = ?, role = ? WHERE id = ?");
                    $stmt->bind_param('sssi', $name, $email, $role, $uid);
                    $stmt->execute();
                    $stmt->close();

                    if ($role === 'Student' && has_column($conn, 'users', 'student_number')) {
                        $snv    = ($sn === '') ? null : $sn;
                        $course = in_array($course, $courses, true) ? $course : (string)$u['course'];
                        $year   = in_array($year, $year_levels, true) ? $year : (string)$u['year'];
                        $stmt = $conn->prepare("UPDATE users SET student_number = ?, course = ?, year = ? WHERE id = ?");
                        $stmt->bind_param('sssi', $snv, $course, $year, $uid);
                        $stmt->execute();
                        $stmt->close();
                    }
                    if ($role !== $u['role']) bump_session_epoch($conn, $uid); // a new role takes effect at the next sign-in
                    audit_log($conn, 'edit_user', "user #$uid" . ($role !== $u['role'] ? " role {$u['role']} to $role" : ''));
                    staff_flash_set('fa-circle-check', 'Account updated.');
                }
            } elseif (isset($_POST['reset_pw'])) {
                $uid  = (int)($_POST['user_id'] ?? 0);
                $pass = $_POST['new_password'] ?? '';
                $u    = find_user($conn, $uid);
                if (!$u)                  fail_flash('That account was not found.');
                elseif (strlen($pass) < 8) fail_flash('The new password needs at least 8 characters.');
                else {
                    $hash = password_hash($pass, PASSWORD_DEFAULT);
                    $stmt = $conn->prepare("UPDATE users SET password = ? WHERE id = ?");
                    $stmt->bind_param('si', $hash, $uid);
                    $stmt->execute();
                    $stmt->close();
                    bump_session_epoch($conn, $uid);   // signs them out everywhere
                    audit_log($conn, 'reset_password', "user #$uid");
                    staff_flash_set('fa-circle-check', 'Password changed. Share the new password with them privately.');
                }
            } elseif (isset($_POST['delete_user'])) {
                $did = (int)($_POST['delete_id'] ?? 0);
                $u   = find_user($conn, $did);
                if (!$u)                                                     fail_flash('That account was not found.');
                elseif ($did === $me)                                        fail_flash('You cannot delete your own account.');
                elseif ($u['role'] === 'Admin' && count_admins($conn) <= 1) fail_flash('There must always be at least one Admin.');
                elseif (empty($_POST['confirm_delete']))                     fail_flash('Tick the box to confirm the deletion.');
                else {
                    audit_log($conn, 'delete_user', "user #$did ({$u['role']})");
                    if (delete_user_account($conn, $did)) staff_flash_set('fa-circle-check', 'Account deleted, with its documents and photo.');
                    else fail_flash('The account could not be deleted.');
                }
            }
        } catch (Throwable $e) {
            error_log('manage_users: ' . $e->getMessage());
            fail_flash("That didn't work. Please check the details and try again.");
        }
    }
    header("Location: manage_users.php");
    exit();
}
$flash = staff_flash_get();

// ---------------------------------------------------------------- list
$counts = ['Student' => 0, 'Medical Staff' => 0, 'Admin' => 0];
$res = $conn->query("SELECT role, COUNT(*) AS c FROM users GROUP BY role");
while ($r = $res->fetch_assoc()) { if (isset($counts[$r['role']])) $counts[$r['role']] = (int)$r['c']; }
$counts['all'] = array_sum($counts);

$tabs = ['all' => 'All', 'Student' => 'Students', 'Medical Staff' => 'Staff', 'Admin' => 'Admins'];
$tab  = $_GET['role'] ?? 'all';
if (!isset($tabs[$tab])) $tab = 'all';
$q    = trim($_GET['q'] ?? '');
$page = max(1, (int)($_GET['page'] ?? 1));
$per  = 20;

$where = ['1 = 1'];
$types = '';
$params = [];
if ($tab !== 'all') { $where[] = 'u.role = ?'; $types .= 's'; $params[] = $tab; }
if ($q !== '') {
    $where[] = '(u.fullname LIKE ? OR u.email LIKE ? OR u.student_number LIKE ?)';
    $like = '%' . $q . '%';
    $types .= 'sss';
    array_push($params, $like, $like, $like);
}
$sql = "SELECT u.id, u.fullname, u.email, u.role, u.student_number, u.course, u.year, u.clearance_status, $photo_sel AS has_photo
          FROM users u WHERE " . implode(' AND ', $where) . "
         ORDER BY FIELD(u.role, 'Admin', 'Medical Staff', 'Student'), u.fullname ASC
         LIMIT " . ($per + 1) . " OFFSET " . (($page - 1) * $per);
$stmt = $conn->prepare($sql);
if ($types !== '') $stmt->bind_param($types, ...$params);
$stmt->execute();
$users = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();
$has_more = count($users) > $per;
$users = array_slice($users, 0, $per);

function users_url(array $over = []): string {
    global $tab, $q;
    $base = array_filter(['role' => $tab === 'all' ? '' : $tab, 'q' => $q], function ($v) { return $v !== ''; });
    return 'manage_users.php?' . http_build_query(array_merge($base, $over));
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#137a3a">
    <title>Users | NEUMed</title>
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
            <h1 class="title">Users &amp; roles</h1>
        </div>
    </header>

    <main class="n-page pt-3">

        <details class="n-card n-clinic mb-3 rise">
            <summary>
                <span class="n-bubble ok"><i class="fas fa-user-plus" aria-hidden="true"></i></span>
                <div><div class="fw-bold" style="font-size:.95rem;">Add a user</div><div class="muted" style="font-size:.75rem;">Only Admins can create accounts</div></div>
                <i class="fas fa-chevron-down chev" aria-hidden="true"></i>
            </summary>
            <div class="detail">
                <form method="POST" action="manage_users.php" class="pt-3">
                    <?= csrf_field() ?>
                    <label class="n-label" for="a_name">Full name</label>
                    <input type="text" id="a_name" name="fullname" class="form-control n-control mb-3" required maxlength="100">
                    <label class="n-label" for="a_email">Email</label>
                    <input type="email" id="a_email" name="email" class="form-control n-control mb-3" required>
                    <label class="n-label" for="a_role">Role</label>
                    <select id="a_role" name="role" class="form-select n-control mb-3">
                        <?php foreach ($roles as $r): ?><option value="<?= h($r) ?>"><?= h($r) ?></option><?php endforeach; ?>
                    </select>
                    <div id="studentFields">
                        <label class="n-label" for="a_sn">Student number (students only)</label>
                        <input type="text" id="a_sn" name="student_number" class="form-control n-control mb-3" maxlength="30">
                        <label class="n-label" for="a_course">Program (students only)</label>
                        <select id="a_course" name="course" class="form-select n-control mb-3">
                            <option value="">Not set</option>
                            <?php foreach ($courses as $c): ?><option value="<?= h($c) ?>"><?= h($c) ?></option><?php endforeach; ?>
                        </select>
                        <label class="n-label" for="a_year">Year level (students only)</label>
                        <select id="a_year" name="year" class="form-select n-control mb-3">
                            <option value="">Not set</option>
                            <?php foreach ($year_levels as $y): ?><option value="<?= h($y) ?>"><?= h($y) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <label class="n-label" for="a_pw">Temporary password (at least 8 characters)</label>
                    <input type="text" id="a_pw" name="password" class="form-control n-control mb-3" required minlength="8" autocomplete="off">
                    <button type="submit" name="add_user" class="n-btn n-btn-primary n-btn-block"><i class="fas fa-user-plus" aria-hidden="true"></i> Create account</button>
                </form>
            </div>
        </details>

        <nav class="n-tabs mb-2" aria-label="Filter by role">
            <?php foreach ($tabs as $key => $label): $active = ($key === $tab); ?>
                <a href="<?= h(users_url(['role' => $key === 'all' ? '' : $key, 'page' => 1])) ?>" class="n-tab<?= $active ? ' active' : '' ?>" <?= $active ? 'aria-current="true"' : '' ?>>
                    <?= h($label) ?> <span class="tc">(<?= $counts[$key] ?>)</span>
                </a>
            <?php endforeach; ?>
        </nav>

        <form method="GET" action="manage_users.php" class="n-filter">
            <?php if ($tab !== 'all'): ?><input type="hidden" name="role" value="<?= h($tab) ?>"><?php endif; ?>
            <div class="n-search">
                <i class="fas fa-magnifying-glass" aria-hidden="true"></i>
                <input type="search" name="q" value="<?= h($q) ?>" class="form-control n-control" placeholder="Search name, email or student number" aria-label="Search users">
            </div>
        </form>

        <?php foreach ($users as $i => $u): $is_me = ((int)$u['id'] === $me); ?>
            <div class="n-card mb-3 rise" style="--i: <?= min($i, 6) ?>">
                <div class="n-item">
                    <?= avatar_html((int)$u['id'], $u['fullname'], (bool)$u['has_photo'], 46) ?>
                    <div class="flex-fill" style="min-width:0;">
                        <div class="title"><?= h($u['fullname']) ?><?= $is_me ? ' <span class="muted">(you)</span>' : '' ?></div>
                        <div class="sub"><?= h($u['email']) ?></div>
                        <span class="n-pill <?= $u['role'] === 'Admin' ? 'bad' : ($u['role'] === 'Medical Staff' ? 'wait' : 'ok') ?>"><?= h($u['role']) ?></span>
                        <?php if ($u['role'] === 'Student'): ?><span class="n-pill <?= $u['clearance_status'] === 'Cleared' ? 'ok' : 'idle' ?>"><?= $u['clearance_status'] === 'Cleared' ? 'Cleared' : 'Not cleared' ?></span><?php endif; ?>
                    </div>
                </div>

                <?php if (!$is_me): ?>
                <details class="n-tl">
                    <summary><i class="fas fa-gear" aria-hidden="true"></i> Manage<i class="fas fa-chevron-down chev" aria-hidden="true"></i></summary>
                    <div class="n-tl-body">

                        <form method="POST" action="manage_users.php" class="mb-4">
                            <?= csrf_field() ?>
                            <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                            <label class="n-label" for="n<?= (int)$u['id'] ?>">Full name</label>
                            <input type="text" id="n<?= (int)$u['id'] ?>" name="fullname" class="form-control n-control mb-2" value="<?= h($u['fullname']) ?>" required maxlength="100">
                            <label class="n-label" for="e<?= (int)$u['id'] ?>">Email</label>
                            <input type="email" id="e<?= (int)$u['id'] ?>" name="email" class="form-control n-control mb-2" value="<?= h($u['email']) ?>" required>
                            <label class="n-label" for="r<?= (int)$u['id'] ?>">Role</label>
                            <select id="r<?= (int)$u['id'] ?>" name="role" class="form-select n-control mb-2">
                                <?php foreach ($roles as $r): ?><option value="<?= h($r) ?>" <?= $u['role'] === $r ? 'selected' : '' ?>><?= h($r) ?></option><?php endforeach; ?>
                            </select>
                            <?php if ($u['role'] === 'Student'): ?>
                                <label class="n-label" for="s<?= (int)$u['id'] ?>">Student number</label>
                                <input type="text" id="s<?= (int)$u['id'] ?>" name="student_number" class="form-control n-control mb-2" value="<?= h($u['student_number']) ?>" maxlength="30">
                                <label class="n-label" for="c<?= (int)$u['id'] ?>">Program</label>
                                <select id="c<?= (int)$u['id'] ?>" name="course" class="form-select n-control mb-2">
                                    <?php foreach ($courses as $c): ?><option value="<?= h($c) ?>" <?= $u['course'] === $c ? 'selected' : '' ?>><?= h($c) ?></option><?php endforeach; ?>
                                </select>
                                <label class="n-label" for="y<?= (int)$u['id'] ?>">Year level</label>
                                <select id="y<?= (int)$u['id'] ?>" name="year" class="form-select n-control mb-2">
                                    <?php foreach ($year_levels as $y): ?><option value="<?= h($y) ?>" <?= $u['year'] === $y ? 'selected' : '' ?>><?= h($y) ?></option><?php endforeach; ?>
                                </select>
                            <?php endif; ?>
                            <button type="submit" name="edit_user" class="n-btn n-btn-primary n-btn-sm mt-2"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save changes</button>
                            <?php if ($u['role'] === 'Student'): ?><a href="student_history.php?id=<?= (int)$u['id'] ?>" class="n-btn n-btn-ghost n-btn-sm mt-2">Records</a><?php endif; ?>
                        </form>

                        <form method="POST" action="manage_users.php" class="mb-4" style="border-top:1px solid var(--border); padding-top:14px;">
                            <?= csrf_field() ?>
                            <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                            <label class="n-label" for="p<?= (int)$u['id'] ?>">Set a new password (at least 8 characters)</label>
                            <input type="text" id="p<?= (int)$u['id'] ?>" name="new_password" class="form-control n-control mb-2" minlength="8" autocomplete="off" required>
                            <button type="submit" name="reset_pw" class="n-btn n-btn-ghost n-btn-sm" onclick="return confirm('Change this password? They will be signed out of all devices.');"><i class="fas fa-key" aria-hidden="true"></i> Change password</button>
                        </form>

                        <form method="POST" action="manage_users.php" style="border-top:1px solid var(--border); padding-top:14px;" onsubmit="return confirm('Delete this account for good? This cannot be undone.');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="delete_id" value="<?= (int)$u['id'] ?>">
                            <label class="d-flex align-items-start gap-2 small mb-2" style="cursor:pointer;">
                                <input type="checkbox" name="confirm_delete" value="1" style="width:20px;height:20px;accent-color:var(--red);flex:none;">
                                <span>I understand this permanently deletes the account, its documents and its photo.</span>
                            </label>
                            <button type="submit" name="delete_user" class="n-btn n-btn-danger n-btn-sm"><i class="fas fa-trash" aria-hidden="true"></i> Delete account</button>
                        </form>
                    </div>
                </details>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>

        <?php if (!$users): ?>
            <div class="n-empty"><div class="bubble"><i class="fas fa-users-slash" aria-hidden="true"></i></div><h2>No users found</h2><p class="small mb-0">Try a different search.</p></div>
        <?php endif; ?>

        <?php if ($page > 1 || $has_more): ?>
            <div class="d-flex gap-2 mb-4">
                <?php if ($page > 1): ?><a href="<?= h(users_url(['page' => $page - 1])) ?>" class="n-btn n-btn-ghost flex-fill"><i class="fas fa-arrow-left" aria-hidden="true"></i> Previous</a><?php endif; ?>
                <?php if ($has_more): ?><a href="<?= h(users_url(['page' => $page + 1])) ?>" class="n-btn n-btn-ghost flex-fill">Next <i class="fas fa-arrow-right" aria-hidden="true"></i></a><?php endif; ?>
            </div>
        <?php endif; ?>
    </main>

    <?php if ($flash): ?><span data-toast="<?= h($flash[1]) ?>" data-toast-icon="<?= h($flash[0]) ?>" hidden></span><?php endif; ?>

    <?php staff_nav(); ?>
    <script src="js/app.js"></script>
    <script>
        // Student-only fields in the "Add a user" form
        (function () {
            var role = document.getElementById('a_role'), box = document.getElementById('studentFields');
            if (!role) return;
            function sync() { box.style.display = role.value === 'Student' ? '' : 'none'; }
            role.addEventListener('change', sync);
            sync();
        })();
    </script>
</body>
</html>