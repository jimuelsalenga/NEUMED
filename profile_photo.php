<?php
require_once 'includes/security.php';
require_once 'includes/db_conn.php';
require_once 'includes/helpers.php';

const MAX_PHOTO_BYTES = 2 * 1024 * 1024; // 2MB (the browser sends a small, cropped version)

$ajax = (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest');

function json_out(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data);
    exit();
}

if ($ajax && (!isset($_SESSION['user_id']) || !enforce_idle_timeout(false))) {
    json_out(['ok' => false, 'message' => 'Your session expired. Please sign in again.'], 401);
}
require_login(['Student']);

$user_id = (int)$_SESSION['user_id'];
$message = '';

$stmt = $conn->prepare("SELECT * FROM users WHERE id = ?");
$stmt->bind_param('i', $user_id);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$user) {
    header("Location: logout.php");
    exit();
}
$has_column = array_key_exists('photo_path', $user);

$dir = __DIR__ . '/uploads/photos/';

/** Delete a photo file that belongs to this app (never anything outside /uploads/photos). */
function delete_photo_file(string $dir, ?string $path): void {
    if (!$path) return;
    $file = $dir . basename($path);
    if (is_file($file)) { @unlink($file); }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid()) {
        $message = 'Your session expired. Please try again.';
    } elseif (!$has_column) {
        $message = 'Photos are not ready yet. Please try again later.';
    } elseif (isset($_POST['remove_photo'])) {
        $stmt = $conn->prepare("UPDATE users SET photo_path = NULL WHERE id = ?");
        $stmt->bind_param('i', $user_id);
        $stmt->execute();
        $stmt->close();
        delete_photo_file($dir, $user['photo_path'] ?? null);
        if ($ajax) json_out(['ok' => true, 'redirect' => 'profile.php?photo=removed']);
        header("Location: profile.php?photo=removed");
        exit();
    } else {
        $f = $_FILES['photo'] ?? null;
        if (!$f || $f['error'] === UPLOAD_ERR_NO_FILE) {
            $message = 'Choose a photo first.';
        } elseif ($f['error'] !== UPLOAD_ERR_OK || $f['size'] > MAX_PHOTO_BYTES) {
            $message = 'That photo is too large or did not upload. Please try again.';
        } else {
            $img = @getimagesize($f['tmp_name']);
            if (!$img || !in_array($img[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true) || ($img[0] * $img[1]) > 25000000) {
                $message = 'Please choose a JPG or PNG photo.';
            } elseif (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) {
                $message = 'This server cannot process photos yet.';
            } else {
                // Re-draw the picture as a clean 400x400 square JPEG. This also removes hidden data (like location).
                $src = @imagecreatefromstring(file_get_contents($f['tmp_name']));
                if (!$src) {
                    $message = 'We could not read that photo.';
                } else {
                    $w = imagesx($src); $h = imagesy($src); $side = min($w, $h);
                    $dst = imagecreatetruecolor(400, 400);
                    imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
                    imagecopyresampled($dst, $src, 0, 0, intdiv($w - $side, 2), intdiv($h - $side, 2), 400, 400, $side, $side);

                    if (!is_dir($dir)) { mkdir($dir, 0755, true); }
                    $name = $user_id . '_' . bin2hex(random_bytes(8)) . '.jpg';
                    $saved = imagejpeg($dst, $dir . $name, 85);
                    imagedestroy($src);
                    imagedestroy($dst);

                    if ($saved) {
                        $path = 'uploads/photos/' . $name;
                        $stmt = $conn->prepare("UPDATE users SET photo_path = ? WHERE id = ?");
                        $stmt->bind_param('si', $path, $user_id);
                        if ($stmt->execute()) {
                            delete_photo_file($dir, $user['photo_path'] ?? null);
                            if ($ajax) json_out(['ok' => true, 'redirect' => 'profile.php?photo=1']);
                            header("Location: profile.php?photo=1");
                            exit();
                        }
                        @unlink($dir . $name);
                    }
                    $message = "We couldn't save your photo. Please try again.";
                }
            }
        }
    }
    if ($ajax) json_out(['ok' => false, 'message' => $message], 422);
}

$has_photo = !empty($user['photo_path']);
$initial   = mb_strtoupper(mb_substr(trim($user['fullname']), 0, 1));
$photo_v   = $has_photo ? substr(md5($user['photo_path']), 0, 8) : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#137a3a">
    <title>Profile photo | NEUMed</title>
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
            <a href="profile.php" class="n-iconbtn" aria-label="Back"><i class="fas fa-arrow-left"></i></a>
            <h1 class="title">Profile photo</h1>
        </div>
    </header>

    <main class="n-page pt-4">

        <?php if (!$has_column): ?>
            <div class="n-notice warn"><i class="fas fa-triangle-exclamation mt-1"></i><span>Photos aren't ready yet. Please try again later.</span></div>
        <?php endif; ?>
        <?php if ($message): ?>
            <div class="n-notice bad" role="alert"><i class="fas fa-circle-exclamation mt-1"></i><span><?= h($message) ?></span></div>
        <?php endif; ?>

        <div class="n-card p-4 text-center rise">

            <!-- Step 1: current photo and the buttons to change it -->
            <div id="stepPick">
                <div class="n-photo-now">
                    <?php if ($has_photo): ?><img src="view_photo.php?v=<?= h($photo_v) ?>" alt="Your current photo"><?php else: ?><?= h($initial) ?><?php endif; ?>
                </div>
                <p class="muted small mb-4">This photo appears on your Medical ID so your professor can match it to you. Use a clear, front-facing photo.</p>

                <button type="button" class="n-btn n-btn-primary n-btn-block mb-2" id="pickBtn"><i class="fas fa-image"></i> Choose a photo</button>
                <button type="button" class="n-btn n-btn-ghost n-btn-block mb-2" id="cameraBtn"><i class="fas fa-camera"></i> Take a selfie</button>
                <input type="file" id="pickInput" class="d-none" accept="image/*">
                <input type="file" id="cameraInput" class="d-none" accept="image/*" capture="user">

                <?php if ($has_photo): ?>
                    <form method="POST" action="profile_photo.php" id="removeForm" class="mt-3">
                        <?= csrf_field() ?>
                        <input type="hidden" name="remove_photo" value="1">
                        <button type="submit" class="btn btn-link text-decoration-none" style="color: var(--red); font-weight: 700;">Remove my photo</button>
                    </form>
                <?php endif; ?>
            </div>

            <!-- Step 2: crop -->
            <div id="stepCrop" class="d-none">
                <p class="fw-bold mb-3">Drag to position, then zoom</p>
                <div class="n-crop"><canvas id="cropCanvas" aria-label="Photo cropper"></canvas></div>
                <div class="n-zoom">
                    <i class="fas fa-image small"></i>
                    <input type="range" id="zoom" min="1" max="3" step="0.01" value="1" aria-label="Zoom">
                    <i class="fas fa-image"></i>
                </div>
                <button type="button" class="n-btn n-btn-primary n-btn-block mb-2" id="saveBtn"><i class="fas fa-check"></i> Save photo</button>
                <button type="button" class="n-btn n-btn-ghost n-btn-block" id="againBtn">Choose a different photo</button>
            </div>
        </div>

        <div class="n-tips mt-4 rise" style="--i:1">
            <h3><i class="fas fa-lightbulb me-1" style="color: var(--sun);"></i> Tips</h3>
            <ul>
                <li>Face the camera in good light, with nothing covering your face.</li>
                <li>Only you should be in the photo.</li>
                <li>You can change or remove it any time.</li>
            </ul>
        </div>
    </main>

    <script src="js/app.js"></script>
    <script>
    (function () {
        var csrf = document.querySelector('input[name="csrf"]');
        csrf = csrf ? csrf.value : <?= json_encode(csrf_token()) ?>;

        var stepPick = document.getElementById('stepPick'), stepCrop = document.getElementById('stepCrop'),
            pickInput = document.getElementById('pickInput'), cameraInput = document.getElementById('cameraInput'),
            canvas = document.getElementById('cropCanvas'), zoomEl = document.getElementById('zoom'),
            saveBtn = document.getElementById('saveBtn'), ctx = canvas.getContext('2d');

        document.getElementById('pickBtn').addEventListener('click', function () { pickInput.click(); });
        document.getElementById('cameraBtn').addEventListener('click', function () { cameraInput.click(); });
        document.getElementById('againBtn').addEventListener('click', function () { stepCrop.classList.add('d-none'); stepPick.classList.remove('d-none'); });
        pickInput.addEventListener('change', function () { if (this.files[0]) start(this.files[0]); this.value = ''; });
        cameraInput.addEventListener('change', function () { if (this.files[0]) start(this.files[0]); this.value = ''; });

        var bmp = null, SIZE = 300, minScale = 1, z = 1, ox = 0, oy = 0, dpr = window.devicePixelRatio || 1;

        function scale() { return minScale * z; }
        function clamp() {
            var s = scale();
            ox = Math.min(0, Math.max(SIZE - bmp.width * s, ox));
            oy = Math.min(0, Math.max(SIZE - bmp.height * s, oy));
        }
        function draw() {
            ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
            ctx.fillStyle = '#000'; ctx.fillRect(0, 0, SIZE, SIZE);
            var s = scale();
            ctx.drawImage(bmp, ox, oy, bmp.width * s, bmp.height * s);
        }

        async function start(file) {
            try {
                bmp = await createImageBitmap(file); // respects the phone's photo rotation
            } catch (e) {
                if (window.NeuUI) NeuUI.toast("We couldn't read that photo. Try a JPG or PNG.", 'fa-triangle-exclamation');
                return;
            }
            stepPick.classList.add('d-none');
            stepCrop.classList.remove('d-none');

            SIZE = Math.round(canvas.getBoundingClientRect().width) || 300;
            canvas.width = SIZE * dpr; canvas.height = SIZE * dpr;
            minScale = Math.max(SIZE / bmp.width, SIZE / bmp.height);
            z = 1; zoomEl.value = 1;
            ox = (SIZE - bmp.width * minScale) / 2;
            oy = (SIZE - bmp.height * minScale) / 2;
            clamp(); draw();
        }

        // Drag to move
        var dragging = false, lx = 0, ly = 0;
        canvas.addEventListener('pointerdown', function (e) { dragging = true; lx = e.clientX; ly = e.clientY; canvas.setPointerCapture(e.pointerId); });
        canvas.addEventListener('pointermove', function (e) {
            if (!dragging || !bmp) return;
            ox += e.clientX - lx; oy += e.clientY - ly; lx = e.clientX; ly = e.clientY;
            clamp(); draw();
        });
        ['pointerup', 'pointercancel'].forEach(function (ev) { canvas.addEventListener(ev, function () { dragging = false; }); });

        // Zoom keeps the middle of the picture in place
        function setZoom(nz) {
            var s0 = scale();
            var cx = (SIZE / 2 - ox) / s0, cy = (SIZE / 2 - oy) / s0;
            z = nz;
            var s1 = scale();
            ox = SIZE / 2 - cx * s1; oy = SIZE / 2 - cy * s1;
            clamp(); draw();
        }
        zoomEl.addEventListener('input', function () { if (bmp) setZoom(parseFloat(this.value)); });
        canvas.addEventListener('wheel', function (e) {
            if (!bmp) return;
            e.preventDefault();
            var nz = Math.min(3, Math.max(1, z - e.deltaY * 0.002));
            zoomEl.value = nz; setZoom(nz);
        }, { passive: false });

        // Save: cut out the visible square at 400x400 and send it
        saveBtn.addEventListener('click', function () {
            if (!bmp) return;
            var s = scale(), out = document.createElement('canvas');
            out.width = 400; out.height = 400;
            out.getContext('2d').drawImage(bmp, -ox / s, -oy / s, SIZE / s, SIZE / s, 0, 0, 400, 400);

            saveBtn.disabled = true;
            saveBtn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving...';

            out.toBlob(function (blob) {
                var fd = new FormData();
                fd.append('csrf', csrf);
                fd.append('photo', blob, 'photo.jpg');
                fetch('profile_photo.php', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                    .then(function (r) { return r.json().catch(function () { return { ok: false, message: 'Something went wrong. Please try again.' }; }); })
                    .then(function (data) {
                        if (data.ok) { window.location.href = data.redirect || 'profile.php?photo=1'; return; }
                        throw new Error(data.message || 'Something went wrong.');
                    })
                    .catch(function (err) {
                        saveBtn.disabled = false;
                        saveBtn.innerHTML = '<i class="fas fa-check"></i> Save photo';
                        if (window.NeuUI) NeuUI.toast(err.message === 'Failed to fetch' ? 'Network problem. Please try again.' : err.message, 'fa-triangle-exclamation');
                    });
            }, 'image/jpeg', 0.88);
        });

        var rf = document.getElementById('removeForm');
        if (rf) rf.addEventListener('submit', function (e) { if (!confirm('Remove your profile photo?')) e.preventDefault(); });
    })();
    </script>
    <?php include 'includes/app_foot.php'; ?>
</body>
</html>