<?php
require_once 'includes/security.php';
require_once 'includes/db_conn.php';
require_once 'includes/helpers.php';
require_login();

$user_id = (int)$_SESSION['user_id'];
$role = $_SESSION['role'];

// The 10 standard System Usability Scale statements.
// Odd numbers are positive statements, even numbers are negative ones.
$questions = [
    1  => 'I think that I would like to use this system frequently.',
    2  => 'I found the system unnecessarily complex.',
    3  => 'I thought the system was easy to use.',
    4  => 'I think that I would need the support of a technical person to be able to use this system.',
    5  => 'I found the various functions in this system were well integrated.',
    6  => 'I thought there was too much inconsistency in this system.',
    7  => 'I would imagine that most people would learn to use this system very quickly.',
    8  => 'I found the system very cumbersome to use.',
    9  => 'I felt very confident using the system.',
    10 => 'I needed to learn a lot of things before I could get going with this system.',
];

// Earlier answer from this person (they can update it). false = table missing: run migration_09.sql
$existing = null;
$stmt = @$conn->prepare("SELECT * FROM feedback WHERE user_id = ? LIMIT 1");
$table_ok = (bool)$stmt;
if ($stmt) {
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $existing = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}

$errors = [];
$answers = [];
$comments = $existing['comments'] ?? '';
if ($existing) {
    foreach ($questions as $n => $_) { $answers[$n] = (int)$existing['q' . $n]; }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_feedback'])) {
    $answers = [];
    foreach ($questions as $n => $_) {
        $v = (int)($_POST['q' . $n] ?? 0);
        if ($v >= 1 && $v <= 5) { $answers[$n] = $v; }
    }
    $comments = trim($_POST['comments'] ?? '');

    if (!csrf_valid()) {
        $errors[] = 'Your session expired. Please try again.';
    } elseif (!$table_ok) {
        $errors[] = 'Feedback is not ready yet. Please try again later.';
    } elseif (count($answers) < count($questions)) {
        $errors[] = 'Please answer all 10 questions.';
    } elseif (mb_strlen($comments) > 1000) {
        $errors[] = 'Please keep your comment under 1000 characters.';
    } else {
        // SUS score: odd items count (answer - 1), even items count (5 - answer). Sum x 2.5 gives 0 to 100.
        $sum = 0;
        foreach ($answers as $n => $v) { $sum += ($n % 2 === 1) ? ($v - 1) : (5 - $v); }
        $sus = $sum * 2.5;
        $comment_db = $comments === '' ? null : $comments;

        $stmt = $conn->prepare(
            "INSERT INTO feedback (user_id, role, q1, q2, q3, q4, q5, q6, q7, q8, q9, q10, sus_score, comments)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE role = VALUES(role),
                q1 = VALUES(q1), q2 = VALUES(q2), q3 = VALUES(q3), q4 = VALUES(q4), q5 = VALUES(q5),
                q6 = VALUES(q6), q7 = VALUES(q7), q8 = VALUES(q8), q9 = VALUES(q9), q10 = VALUES(q10),
                sus_score = VALUES(sus_score), comments = VALUES(comments)"
        );
        $stmt->bind_param('is' . str_repeat('i', 10) . 'ds', $user_id, $role,
            $answers[1], $answers[2], $answers[3], $answers[4], $answers[5],
            $answers[6], $answers[7], $answers[8], $answers[9], $answers[10],
            $sus, $comment_db);

        if ($stmt->execute()) {
            $stmt->close();
            header("Location: profile.php?feedback=1");
            exit();
        }
        error_log("Feedback save failed: " . $stmt->error);
        $stmt->close();
        $errors[] = "We couldn't save your feedback. Please try again.";
    }
}

$back = ($role === 'Student') ? 'profile.php' : 'profile.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#137a3a">
    <title>Feedback | NEUMed</title>
    <?php include 'includes/pwa_head.php'; ?>
    <script src="js/theme.js"></script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="css/app.css">
</head>
<body class="app no-dock">

    <header class="n-sticky">
        <div class="n-topbar">
            <a href="<?= h($back) ?>" class="n-iconbtn" aria-label="Back"><i class="fas fa-arrow-left" aria-hidden="true"></i></a>
            <h1 class="title">Feedback</h1>
        </div>
    </header>

    <main class="n-page pt-4">

        <section class="mb-4 rise">
            <h2 class="fw-bold m-0" style="font-size: 1.5rem;">How was NEUMed?</h2>
            <p class="muted small mt-1 mb-0">Ten quick statements, about two minutes. For each one, choose how much you agree.
                <?= $existing ? 'You already answered. You can change your answers and send again.' : '' ?></p>
        </section>

        <?php if (!$table_ok): ?>
            <div class="n-notice warn"><i class="fas fa-triangle-exclamation mt-1" aria-hidden="true"></i><span>Feedback isn't ready yet. Please try again later.</span></div>
        <?php endif; ?>
        <?php if ($errors): ?>
            <div class="n-notice bad" role="alert">
                <i class="fas fa-circle-exclamation mt-1" aria-hidden="true"></i>
                <div><?php foreach ($errors as $e): ?><div><?= h($e) ?></div><?php endforeach; ?></div>
            </div>
        <?php endif; ?>

        <form method="POST" action="feedback.php" id="fbForm">
            <?= csrf_field() ?>

            <?php foreach ($questions as $n => $text): ?>
                <fieldset class="n-card n-q rise" style="--i: <?= min($n, 6) ?>">
                    <legend><span class="num"><?= $n ?>.</span><?= h($text) ?></legend>
                    <div class="n-scale" role="radiogroup">
                        <?php for ($v = 1; $v <= 5; $v++): $id = "q{$n}_{$v}"; ?>
                            <input type="radio" name="q<?= $n ?>" id="<?= $id ?>" value="<?= $v ?>" <?= (($answers[$n] ?? 0) === $v) ? 'checked' : '' ?> required>
                            <label for="<?= $id ?>" aria-label="<?= $v ?> out of 5"><?= $v ?></label>
                        <?php endfor; ?>
                    </div>
                    <div class="n-scale-ends" aria-hidden="true"><span>Strongly disagree</span><span>Strongly agree</span></div>
                </fieldset>
            <?php endforeach; ?>

            <div class="n-card p-3 mb-3 rise">
                <label for="comments" class="fw-bold small mb-2 d-block">Anything else you'd like to tell us? (optional)</label>
                <textarea id="comments" name="comments" class="form-control n-control" rows="3" maxlength="1000"
                          style="height:auto;" placeholder="What did you like? What should we improve?"><?= h($comments) ?></textarea>
            </div>

            <div class="n-fb-bar">
                <div class="n-card p-3">
                    <div class="d-flex justify-content-between small fw-bold mb-2">
                        <span id="fbCount" aria-live="polite">0 of 10 answered</span>
                    </div>
                    <div class="n-progress mt-0 mb-3"><div id="fbBar" style="width:0%"></div></div>
                    <button type="submit" name="send_feedback" id="fbSend" class="n-btn n-btn-primary n-btn-block" disabled>
                        <i class="fas fa-paper-plane" aria-hidden="true"></i> <?= $existing ? 'Update my feedback' : 'Send feedback' ?>
                    </button>
                </div>
            </div>
        </form>
    </main>

    <script src="js/app.js"></script>
    <script>
    (function () {
        var form = document.getElementById('fbForm'),
            count = document.getElementById('fbCount'),
            bar = document.getElementById('fbBar'),
            send = document.getElementById('fbSend');

        function update() {
            var done = 0;
            for (var n = 1; n <= 10; n++) {
                if (form.querySelector('input[name="q' + n + '"]:checked')) done++;
            }
            count.textContent = done + ' of 10 answered';
            bar.style.width = (done * 10) + '%';
            send.disabled = (done < 10);
        }
        form.addEventListener('change', update);
        update();

        form.addEventListener('submit', function () {
            send.disabled = true;
            send.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Sending...';
        });
    })();
    </script>
    <?php include 'includes/app_foot.php'; ?>
</body>
</html>