<?php
require_once 'includes/security.php';
require_once 'includes/db_conn.php';
require_once 'includes/helpers.php';
require_once 'includes/staff.php';
require_login(['Medical Staff']);

$me = (int)$_SESSION['user_id'];
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid()) {
        $error = 'Your session expired. Please try again.';
    } elseif (isset($_POST['remove_signature'])) {
        $stmt = $conn->prepare("UPDATE users SET digital_signature = NULL WHERE id = ?");
        $stmt->bind_param('i', $me);
        $stmt->execute();
        $stmt->close();
        audit_log($conn, 'signature_removed', '');
        staff_flash_set('fa-circle-check', 'Signature removed.');
        header("Location: update_signature.php");
        exit();
    } elseif (isset($_POST['save_signature'])) {
        $data = (string)($_POST['signature_image'] ?? '');

        // Only a real, small PNG picture is accepted. Anything else is refused.
        $valid = false;
        if (preg_match('#^data:image/png;base64,([A-Za-z0-9+/=]+)$#', $data, $m) && strlen($data) <= 300000) {
            $bin  = base64_decode($m[1], true);
            $info = $bin ? @getimagesizefromstring($bin) : false;
            $valid = $info && $info[2] === IMAGETYPE_PNG && $info[0] <= 2400 && $info[1] <= 1200;
        }

        if (!$valid) {
            $error = 'That signature could not be saved. Please draw it again.';
        } else {
            $stmt = $conn->prepare("UPDATE users SET digital_signature = ? WHERE id = ?");
            $stmt->bind_param('si', $data, $me);
            if ($stmt->execute()) {
                $stmt->close();
                audit_log($conn, 'signature_updated', '');
                staff_flash_set('fa-circle-check', 'Signature saved. It will be attached to your approvals.');
                header("Location: update_signature.php");
                exit();
            }
            $stmt->close();
            $error = "We couldn't save your signature. Please try again.";
        }
    }
}
$flash = staff_flash_get();

$stmt = $conn->prepare("SELECT digital_signature FROM users WHERE id = ?");
$stmt->bind_param('i', $me);
$stmt->execute();
$current = (string)($stmt->get_result()->fetch_assoc()['digital_signature'] ?? '');
$stmt->close();
$has_sig = (strpos($current, 'data:image/') === 0);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#137a3a">
    <title>Digital signature | NEUMed</title>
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
            <a href="profile.php" class="n-iconbtn" aria-label="Back"><i class="fas fa-arrow-left" aria-hidden="true"></i></a>
            <h1 class="title">Digital signature</h1>
        </div>
    </header>

    <main class="n-page pt-4">

        <?php if ($error): ?><div class="n-notice bad" role="alert"><i class="fas fa-circle-exclamation mt-1" aria-hidden="true"></i><span><?= h($error) ?></span></div><?php endif; ?>

        <?php if ($has_sig): ?>
            <section class="n-card p-3 mb-3 rise">
                <div class="fw-bold small mb-2">Your current signature</div>
                <div class="n-sigprev"><img src="<?= h($current) ?>" alt="Your current signature"></div>
                <form method="POST" action="update_signature.php" class="mt-3" onsubmit="return confirm('Remove your signature? You will not be able to approve documents until you add a new one.');">
                    <?= csrf_field() ?>
                    <button type="submit" name="remove_signature" class="btn btn-link text-decoration-none p-0" style="color: var(--red); font-weight:700; font-size:.85rem;">Remove signature</button>
                </form>
            </section>
        <?php else: ?>
            <div class="n-notice warn"><i class="fas fa-signature mt-1" aria-hidden="true"></i><span>You haven't added a signature yet. You need one to approve documents.</span></div>
        <?php endif; ?>

        <section class="n-card p-3 rise" style="--i:1">
            <div class="fw-bold small mb-2"><?= $has_sig ? 'Draw a new signature' : 'Draw your signature' ?></div>
            <div class="n-sigpad"><canvas id="pad" aria-label="Signature drawing area"></canvas></div>
            <p class="muted small mt-2 mb-3">Use your finger or a mouse. Sign the way you sign on paper.</p>

            <form method="POST" action="update_signature.php" id="sigForm">
                <?= csrf_field() ?>
                <input type="hidden" name="signature_image" id="sigImage">
                <div class="d-flex gap-2">
                    <button type="button" id="clearBtn" class="n-btn n-btn-ghost flex-fill">Clear</button>
                    <button type="submit" name="save_signature" class="n-btn n-btn-primary flex-fill"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save</button>
                </div>
            </form>
        </section>

        <p class="muted small text-center mt-3"><i class="fas fa-circle-info me-1" aria-hidden="true"></i> This signature is attached to every document you approve, and appears on the student's clearance certificate.</p>
    </main>

    <?php if ($flash): ?><span data-toast="<?= h($flash[1]) ?>" data-toast-icon="<?= h($flash[0]) ?>" hidden></span><?php endif; ?>

    <?php staff_nav(); ?>
    <script src="js/app.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/signature_pad@4.0.0/dist/signature_pad.umd.min.js"></script>
    <script>
        var canvas = document.getElementById('pad');
        var pad = new SignaturePad(canvas, { backgroundColor: 'rgba(255,255,255,0)', penColor: 'rgb(0,0,0)' });

        function resize() {
            var ratio = Math.max(window.devicePixelRatio || 1, 1);
            canvas.width = canvas.offsetWidth * ratio;
            canvas.height = canvas.offsetHeight * ratio;
            canvas.getContext('2d').scale(ratio, ratio);
            pad.clear();
        }
        window.addEventListener('resize', resize);
        resize();

        document.getElementById('clearBtn').addEventListener('click', function () { pad.clear(); });
        document.getElementById('sigForm').addEventListener('submit', function (e) {
            if (pad.isEmpty()) {
                e.preventDefault();
                if (window.NeuUI) NeuUI.toast('Please draw your signature first.', 'fa-triangle-exclamation');
                return;
            }
            document.getElementById('sigImage').value = pad.toDataURL('image/png');
        });
    </script>
</body>
</html>