<?php
require_once 'includes/security.php';
require_once 'includes/db_conn.php';
require_once 'includes/status.php';

const MAX_UPLOAD_BYTES = 5 * 1024 * 1024; // 5MB (photos are shrunk in the browser first)

// The upload screen sends the file with JavaScript (so it can show progress) and expects JSON back
$ajax = (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest');

function json_out(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data);
    exit();
}

if ($ajax && (!isset($_SESSION['user_id']) || !enforce_idle_timeout(false))) {
    json_out(['ok' => false, 'expired' => true, 'message' => 'Your session expired. Please sign in again.'], 401);
}
require_login(['Student']);

$student_id = (int)$_SESSION['user_id'];
$type = trim($_GET['type'] ?? '');
$message = "";

// Active requirements, keyed by name (so ?type= can only be a real requirement)
$requirements = [];
$res = $conn->query("SELECT req_name, description FROM requirements WHERE is_active = 1 ORDER BY id ASC");
while ($row = $res->fetch_assoc()) {
    $requirements[$row['req_name']] = $row;
}

if ($type !== '' && !isset($requirements[$type])) {
    if ($ajax) json_out(['ok' => false, 'message' => 'That requirement does not exist.'], 404);
    header("Location: upload.php");
    exit();
}

// This student's current submissions
$subs = [];
$stmt = $conn->prepare("SELECT * FROM submissions WHERE student_id = ?");
$stmt->bind_param('i', $student_id);
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) {
    $subs[$row['document_type']] = $row;
}
$stmt->close();

$existing = ($type !== '') ? ($subs[$type] ?? null) : null;
$locked = $existing && $existing['status'] === 'Approved';

// A file above the server's limit makes PHP drop the whole form, so nothing seems to happen
if ($type !== '' && $_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    $message = "That file is too large for the server. Please choose a smaller one (max 5MB).";
}

if ($type !== '' && $locked && $_SERVER['REQUEST_METHOD'] === 'POST' && $ajax) {
    json_out(['ok' => false, 'message' => 'This requirement is already approved.'], 409);
}

if ($type !== '' && !$locked && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['upload'])) {
    $f = $_FILES['fileToUpload'] ?? null;

    if (!csrf_valid()) {
        $message = "Your session expired. Please try again.";
    } elseif (!$f || $f['error'] === UPLOAD_ERR_NO_FILE) {
        $message = "Choose a file first.";
    } elseif ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE || $f['size'] > MAX_UPLOAD_BYTES) {
        $message = "That file is too large. The maximum is 5MB.";
    } elseif ($f['error'] !== UPLOAD_ERR_OK) {
        $message = "The upload didn't finish. Please try again.";
    } else {
        // Check what the file really is, not just its extension
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
        $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'application/pdf' => 'pdf'];

        if (!isset($allowed[$mime])) {
            $message = "Only JPG, PNG, or PDF files are allowed.";
        } else {
            $dir = __DIR__ . '/uploads/';
            if (!is_dir($dir)) { mkdir($dir, 0755, true); }

            // Random name: nobody's personal file name ends up on the server
            $name = $student_id . '_' . bin2hex(random_bytes(8)) . '.' . $allowed[$mime];

            if (move_uploaded_file($f['tmp_name'], $dir . $name)) {
                $path = 'uploads/' . $name;
                $stmt = $conn->prepare(
                    "INSERT INTO submissions (student_id, document_type, file_path, status)
                     VALUES (?, ?, ?, 'Pending')
                     ON DUPLICATE KEY UPDATE
                        file_path = VALUES(file_path), status = 'Pending', remarks = NULL,
                        staff_signature = NULL, reviewed_by = NULL, reviewed_at = NULL,
                        uploaded_at = NOW()"
                );
                $stmt->bind_param('iss', $student_id, $type, $path);

                if ($stmt->execute()) {
                    // Keep a note of the earlier attempt for the timeline on Records
                    if ($existing) {
                        $h = @$conn->prepare(
                            "INSERT INTO submission_history (student_id, document_type, status, remarks, uploaded_at, reviewed_at, reviewed_by)
                             VALUES (?, ?, ?, ?, ?, ?, ?)"
                        );
                        if ($h) {
                            $old_remarks  = $existing['remarks'] ?? null;
                            $old_uploaded = $existing['uploaded_at'] ?? null;
                            $old_reviewed = $existing['reviewed_at'] ?? null;
                            $old_by       = $existing['reviewed_by'] ?? null;
                            $h->bind_param('isssssi', $student_id, $type, $existing['status'], $old_remarks, $old_uploaded, $old_reviewed, $old_by);
                            $h->execute();
                            $h->close();
                        }
                    }
                    if ($existing && !empty($existing['file_path'])) {
                        $old = $dir . basename($existing['file_path']);
                        if (is_file($old)) { @unlink($old); } // remove the replaced file
                    }
                    if ($ajax) json_out(['ok' => true, 'redirect' => 'student_dashboard.php?success=1']);
                    header("Location: student_dashboard.php?success=1");
                    exit();
                }
                error_log("Upload DB error: " . $stmt->error);
                @unlink($dir . $name);
                $message = "We couldn't save your submission. Please try again.";
            } else {
                $message = "Error uploading file to the server.";
            }
        }
    }
}

if ($ajax && $message !== '') {
    json_out(['ok' => false, 'message' => $message], 422);
}

// Status color (from status.php) -> pill/bubble style
$style_of = ['success' => 'ok', 'warning' => 'wait', 'danger' => 'bad', 'secondary' => 'idle'];
$icon_of  = ['ok' => 'fa-check', 'wait' => 'fa-hourglass-half', 'bad' => 'fa-rotate-right', 'idle' => 'fa-file-arrow-up'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#137a3a">
    <title><?= $type !== '' ? 'Upload ' . h($type) : 'Upload' ?> | NEUMed</title>
    <?php include 'includes/pwa_head.php'; ?>
    <script src="js/theme.js"></script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="css/app.css">
</head>
<body class="app<?= $type !== '' ? ' no-dock' : '' ?>">

<?php if ($type === ''): /* ---------- Chooser: which document are you uploading? ---------- */ ?>

    <header class="n-sticky">
        <div class="n-topbar center"><h1 class="title">Upload</h1></div>
    </header>

    <main class="n-page pt-4">
        <p class="muted small fw-bold mb-3">What are you submitting today?</p>

        <?php $i = 0; foreach ($requirements as $name => $req):
            $st = $subs[$name]['status'] ?? null;
            $style = $style_of[status_color($st)] ?? 'idle';
        ?>
            <a href="upload.php?type=<?= urlencode($name) ?>" class="n-card n-item mb-3 rise" style="--i: <?= $i++ ?>">
                <div class="n-bubble <?= $style ?>"><i class="fas <?= $icon_of[$style] ?>"></i></div>
                <div class="flex-fill">
                    <div class="title"><?= h($name) ?></div>
                    <?php if (!empty($req['description'])): ?><div class="sub"><?= h($req['description']) ?></div><?php endif; ?>
                    <span class="n-pill <?= $style ?>"><?= h(status_label($st)) ?></span>
                </div>
                <i class="fas fa-chevron-right muted small"></i>
            </a>
        <?php endforeach; ?>

        <?php if (!$requirements): ?>
            <div class="n-empty">
                <div class="bubble"><i class="fas fa-clipboard-list"></i></div>
                <h2>Nothing to upload yet</h2>
                <p class="small mb-0">No requirements have been set up.</p>
            </div>
        <?php endif; ?>
    </main>

    <?php include('includes/navbar.php'); ?>

<?php else: /* ---------- Upload form for one requirement ---------- */ ?>

    <header class="n-sticky">
        <div class="n-topbar">
            <a href="student_dashboard.php" class="n-iconbtn" aria-label="Back"><i class="fas fa-arrow-left"></i></a>
            <h1 class="title">Upload</h1>
        </div>
    </header>

    <main class="n-page pt-4">

        <section class="mb-4 rise">
            <h2 class="fw-bold m-0" style="font-size: 1.5rem;"><?= h($type) ?></h2>
            <?php if (!empty($requirements[$type]['description'])): ?>
                <p class="muted small mt-1 mb-0"><?= h($requirements[$type]['description']) ?></p>
            <?php endif; ?>
        </section>

        <?php if ($message): ?>
            <div class="n-notice bad" role="alert"><i class="fas fa-circle-exclamation mt-1"></i><span><?= h($message) ?></span></div>
        <?php endif; ?>

        <?php if ($existing && is_resubmit($existing['status']) && !empty($existing['remarks'])): ?>
            <div class="n-notice warn">
                <i class="fas fa-circle-info mt-1"></i>
                <span><strong>Why this was sent back:</strong> <?= h($existing['remarks']) ?></span>
            </div>
        <?php endif; ?>

        <?php if ($locked): ?>
            <div class="n-card text-center p-4 rise">
                <div class="n-bubble ok mx-auto mb-3" style="width:72px;height:72px;border-radius:50%;font-size:1.8rem;"><i class="fas fa-check"></i></div>
                <h3 class="fw-bold" style="font-size:1.15rem;">Already approved</h3>
                <p class="muted small">You don't need to upload this requirement again.</p>
                <a href="student_dashboard.php" class="n-btn n-btn-primary n-btn-block">Back to Home</a>
            </div>
        <?php else: ?>

        <form action="upload.php?type=<?= urlencode($type) ?>" method="POST" enctype="multipart/form-data" id="uploadForm">
            <?= csrf_field() ?>
            <input type="hidden" name="upload" value="1">

            <div id="editArea">
                <div class="n-drop mb-3 rise" style="--i:1" id="dropZone" role="button" tabindex="0" aria-label="Choose files or take photos">
                    <div class="icon"><i class="fas fa-cloud-arrow-up"></i></div>
                    <p class="fw-bold mb-1" id="dropTitle" style="font-size:1.05rem;">Tap to choose files or take photos</p>
                    <p class="muted small mb-0" id="dropSub">Several photos become one PDF. Up to 5MB.</p>
                    <input type="file" name="fileToUpload" id="fileInput" class="d-none" multiple accept=".jpg,.jpeg,.png,.pdf,image/*">
                </div>

                <div id="pageList" class="n-pages"></div>
                <div id="pageSummary" class="n-summary d-none"></div>

                <!-- Shown when a PDF file is chosen -->
                <div id="file-info" class="n-preview mb-3 d-none">
                    <div class="meta">
                        <i class="fas fa-file-pdf"></i>
                        <div class="flex-fill" style="min-width:0;">
                            <div class="name" id="file-name-display"></div>
                            <div class="size" id="file-size-display"></div>
                        </div>
                        <button type="button" class="n-iconbtn" id="removeFile" aria-label="Remove file"><i class="fas fa-xmark"></i></button>
                    </div>
                </div>

                <button type="submit" id="submitBtn" class="n-btn n-btn-primary n-btn-block" disabled>
                    <i class="fas fa-paper-plane"></i> Submit for review
                </button>
            </div>

            <!-- Progress, shown while preparing and uploading -->
            <div id="sendBox" class="n-card n-send p-3 mt-3 d-none" role="status" aria-live="polite">
                <div class="d-flex align-items-center gap-3">
                    <span class="n-bubble ok" id="sendIcon"><i class="fas fa-cloud-arrow-up"></i></span>
                    <div class="flex-fill">
                        <div class="fw-bold small" id="sendTitle">Uploading...</div>
                        <div class="muted" style="font-size:.75rem;" id="sendSub">0%</div>
                    </div>
                    <button type="button" class="n-btn n-btn-ghost n-btn-sm" id="sendCancel">Cancel</button>
                </div>
                <div class="n-progress mt-3 mb-0"><div id="sendBar" style="width:0%"></div></div>
                <div class="d-flex gap-2 mt-3 d-none" id="sendActions">
                    <button type="button" class="n-btn n-btn-primary flex-fill" id="sendRetry"><i class="fas fa-rotate-right"></i> Try again</button>
                    <button type="button" class="n-btn n-btn-ghost" id="sendEdit">Change files</button>
                </div>
                <a href="index.php" class="n-btn n-btn-primary n-btn-block mt-3 d-none" id="sendSignin">Sign in again</a>
            </div>
        </form>

        <div class="n-tips mt-4 rise" style="--i:2">
            <h3><i class="fas fa-lightbulb me-1" style="color: var(--sun);"></i> For a quick approval</h3>
            <ul>
                <li>Make sure the whole document is visible and readable.</li>
                <li>More than one page? Add each page as a photo. We'll combine them into one PDF.</li>
                <li>Avoid blurry photos and dark lighting.</li>
            </ul>
        </div>
        <?php endif; ?>
    </main>

    <script src="js/app.js"></script>
    <script>
    (function () {
        var form = document.getElementById('uploadForm');
        if (!form) return;

        var input = document.getElementById('fileInput'),
            zone = document.getElementById('dropZone'),
            dropTitle = document.getElementById('dropTitle'),
            dropSub = document.getElementById('dropSub'),
            pageList = document.getElementById('pageList'),
            summary = document.getElementById('pageSummary'),
            info = document.getElementById('file-info'),
            nameEl = document.getElementById('file-name-display'),
            sizeEl = document.getElementById('file-size-display'),
            btn = document.getElementById('submitBtn'),
            editArea = document.getElementById('editArea'),
            sendBox = document.getElementById('sendBox'),
            sendIcon = document.getElementById('sendIcon'),
            sendTitle = document.getElementById('sendTitle'),
            sendSub = document.getElementById('sendSub'),
            sendBar = document.getElementById('sendBar'),
            sendCancel = document.getElementById('sendCancel'),
            sendActions = document.getElementById('sendActions'),
            sendSignin = document.getElementById('sendSignin'),
            csrf = form.querySelector('input[name="csrf"]').value,
            MAX = 5 * 1024 * 1024,
            MAX_PAGES = 10;

        var pages = [];      // photos: { blob, url, rot, size }
        var pdfFile = null;  // a PDF chosen directly
        var busy = false, xhr = null, lastFile = null;

        function toast(msg, icon) { if (window.NeuUI) NeuUI.toast(msg, icon || 'fa-triangle-exclamation'); }
        function fmt(b) { return b > 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB'; }
        function isImage(f) { return /^image\/(jpeg|png|webp|heic|heif)$/i.test(f.type) || /\.(jpe?g|png|webp|heic)$/i.test(f.name); }
        function isPdf(f) { return f.type === 'application/pdf' || /\.pdf$/i.test(f.name); }

        /* ---------- picking files ---------- */
        zone.addEventListener('click', function () { if (!busy) input.click(); });
        zone.addEventListener('keydown', function (e) { if ((e.key === 'Enter' || e.key === ' ') && !busy) { e.preventDefault(); input.click(); } });
        ['dragenter', 'dragover'].forEach(function (ev) { zone.addEventListener(ev, function (e) { e.preventDefault(); zone.classList.add('drag'); }); });
        ['dragleave', 'drop'].forEach(function (ev) { zone.addEventListener(ev, function (e) { e.preventDefault(); zone.classList.remove('drag'); }); });
        zone.addEventListener('drop', function (e) {
            if (!busy && e.dataTransfer && e.dataTransfer.files.length) handleFiles(Array.prototype.slice.call(e.dataTransfer.files));
        });
        input.addEventListener('change', function () {
            var files = Array.prototype.slice.call(input.files);
            input.value = '';
            handleFiles(files);
        });

        async function handleFiles(files) {
            if (!files.length) return;
            var imgs = files.filter(isImage), pdfs = files.filter(isPdf);

            if (pdfs.length) {
                if (imgs.length || pages.length) { toast("A PDF can't be combined with photos. Choose one or the other."); return; }
                var pdf = pdfs[0];
                if (pdf.size > MAX) { toast('That PDF is larger than 5MB. Please choose a smaller one.'); return; }
                pdfFile = pdf;
                render();
                return;
            }
            if (!imgs.length) { toast('Only photos (JPG, PNG) and PDF files can be uploaded.'); return; }

            pdfFile = null;
            for (var i = 0; i < imgs.length; i++) {
                if (pages.length >= MAX_PAGES) { toast('You can add up to ' + MAX_PAGES + ' pages.'); break; }
                try { pages.push(await processImage(imgs[i])); }
                catch (e) { toast("We couldn't read one of those photos."); }
            }
            render();
        }

        /* ---------- photos: read, shrink, rotate ---------- */
        async function loadBitmap(source) {
            try { return await createImageBitmap(source); }
            catch (e) {
                return await new Promise(function (resolve, reject) {
                    var img = new Image(), u = URL.createObjectURL(source);
                    img.onload = function () { resolve(img); };
                    img.onerror = reject;
                    img.src = u;
                });
            }
        }
        function toCanvas(src, maxSide, rot) {
            var sw = src.width || src.naturalWidth, sh = src.height || src.naturalHeight;
            var scale = Math.min(1, maxSide / Math.max(sw, sh));
            var w = Math.round(sw * scale), h = Math.round(sh * scale);
            var swap = (rot % 180) !== 0;
            var c = document.createElement('canvas');
            c.width = swap ? h : w; c.height = swap ? w : h;
            var ctx = c.getContext('2d');
            ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, c.width, c.height);
            ctx.translate(c.width / 2, c.height / 2);
            ctx.rotate(rot * Math.PI / 180);
            ctx.drawImage(src, -w / 2, -h / 2, w, h);
            return c;
        }
        function canvasBlob(c, q) { return new Promise(function (r) { c.toBlob(r, 'image/jpeg', q); }); }

        async function processImage(file) {
            var bmp = await loadBitmap(file);
            var blob = await canvasBlob(toCanvas(bmp, 1600, 0), 0.85);
            if (bmp.close) bmp.close();
            return { blob: blob, url: URL.createObjectURL(blob), rot: 0, size: blob.size };
        }
        async function renderPage(p, side) {
            var bmp = await loadBitmap(p.blob);
            var c = toCanvas(bmp, side, p.rot);
            if (bmp.close) bmp.close();
            return c;
        }

        /* ---------- the list of pages ---------- */
        function render() {
            pageList.innerHTML = '';
            pages.forEach(function (p, i) {
                var row = document.createElement('div'); row.className = 'n-pg';

                var thumb = document.createElement('div'); thumb.className = 'thumb';
                var img = document.createElement('img'); img.alt = 'Page ' + (i + 1); img.src = p.url;
                img.style.transform = 'rotate(' + p.rot + 'deg)';
                thumb.appendChild(img);

                var inf = document.createElement('div'); inf.className = 'info';
                inf.textContent = 'Page ' + (i + 1);
                var sm = document.createElement('small'); sm.textContent = fmt(p.size);
                inf.appendChild(sm);

                var tools = document.createElement('div'); tools.className = 'tools';
                function tool(icon, label, fn, disabled, cls) {
                    var b = document.createElement('button'); b.type = 'button';
                    b.setAttribute('aria-label', label); b.innerHTML = '<i class="fas ' + icon + '"></i>';
                    if (cls) b.className = cls;
                    b.disabled = !!disabled; b.addEventListener('click', fn);
                    tools.appendChild(b);
                }
                tool('fa-arrow-up', 'Move page up', function () { move(i, -1); }, i === 0);
                tool('fa-arrow-down', 'Move page down', function () { move(i, 1); }, i === pages.length - 1);
                tool('fa-rotate-right', 'Rotate page', function () { p.rot = (p.rot + 90) % 360; render(); });
                tool('fa-trash', 'Remove page', function () { URL.revokeObjectURL(p.url); pages.splice(i, 1); render(); }, false, 'del');

                row.appendChild(thumb); row.appendChild(inf); row.appendChild(tools);
                pageList.appendChild(row);
            });

            // PDF chosen directly
            if (pdfFile) {
                nameEl.textContent = pdfFile.name;
                sizeEl.textContent = fmt(pdfFile.size);
            }
            info.classList.toggle('d-none', !pdfFile);

            // Text under the pages
            if (pages.length > 1) { summary.textContent = pages.length + ' pages. They will be combined into one PDF.'; }
            else if (pages.length === 1) { summary.textContent = '1 photo. Add more pages if your document has them.'; }
            summary.classList.toggle('d-none', pages.length === 0);

            // The choose button becomes "add another page"
            var has = pages.length > 0 || !!pdfFile;
            zone.classList.toggle('compact', has);
            dropTitle.textContent = pages.length ? 'Add another page' : (pdfFile ? 'Choose a different file' : 'Tap to choose files or take photos');
            dropSub.classList.toggle('d-none', has);

            btn.disabled = !has || busy;
            if (pages.length >= 2) loadJsPdf().catch(function () {}); // get the PDF maker ready
        }
        function move(i, d) {
            var j = i + d;
            if (j < 0 || j >= pages.length) return;
            var t = pages[i]; pages[i] = pages[j]; pages[j] = t;
            render();
        }
        document.getElementById('removeFile').addEventListener('click', function () { pdfFile = null; render(); });

        /* ---------- building the file to send ---------- */
        var pdfLib = null;
        function loadJsPdf() {
            if (window.jspdf) return Promise.resolve();
            if (!pdfLib) {
                pdfLib = new Promise(function (resolve, reject) {
                    var s = document.createElement('script');
                    s.src = 'https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js';
                    s.onload = resolve;
                    s.onerror = function () { pdfLib = null; reject(new Error('pdf-lib')); };
                    document.head.appendChild(s);
                });
            }
            return pdfLib;
        }

        async function makePdf(side, quality) {
            await loadJsPdf();
            var JsPDF = window.jspdf.jsPDF, doc = null;
            for (var i = 0; i < pages.length; i++) {
                var c = await renderPage(pages[i], side);
                var orient = c.width > c.height ? 'l' : 'p';
                if (!doc) doc = new JsPDF({ orientation: orient, unit: 'pt', format: 'a4', compress: true });
                else doc.addPage('a4', orient);
                var pw = doc.internal.pageSize.getWidth(), ph = doc.internal.pageSize.getHeight(), m = 18;
                var s = Math.min((pw - 2 * m) / c.width, (ph - 2 * m) / c.height);
                var iw = c.width * s, ih = c.height * s;
                doc.addImage(c.toDataURL('image/jpeg', quality), 'JPEG', (pw - iw) / 2, (ph - ih) / 2, iw, ih, undefined, 'FAST');
            }
            return doc.output('blob');
        }

        async function buildFinal() {
            if (pdfFile) return pdfFile;
            if (pages.length === 1) {
                var blob = await canvasBlob(await renderPage(pages[0], 1600), 0.85);
                return new File([blob], 'photo.jpg', { type: 'image/jpeg' });
            }
            var side = 1500, q = 0.8, out = null;
            for (var attempt = 0; attempt < 3; attempt++) {
                out = await makePdf(side, q);
                if (out.size <= MAX) break;
                side -= 250; q -= 0.15; // too big: try again a little smaller
            }
            if (out.size > MAX) throw new Error('too-big');
            return new File([out], 'document.pdf', { type: 'application/pdf' });
        }

        /* ---------- progress box ---------- */
        function setBusy(on) {
            busy = on;
            editArea.classList.toggle('n-busy', on);
            btn.hidden = on;
            if (!on) { render(); }
        }
        function showSend(state, title, sub) {
            sendBox.classList.remove('d-none', 'error', 'done');
            sendBox.classList.add(state === 'error' ? 'error' : (state === 'done' ? 'done' : 'x'));
            sendIcon.className = 'n-bubble ' + (state === 'error' ? 'bad' : 'ok');
            sendIcon.innerHTML = '<i class="fas ' + (state === 'error' ? 'fa-triangle-exclamation' : (state === 'done' ? 'fa-check' : 'fa-cloud-arrow-up')) + '"></i>';
            sendTitle.textContent = title;
            sendSub.textContent = sub || '';
            sendCancel.classList.toggle('d-none', state === 'error' || state === 'done');
            sendActions.classList.add('d-none');
            sendSignin.classList.add('d-none');
        }
        function setProgress(p) { sendBar.style.width = p + '%'; sendSub.textContent = p + '%'; }
        function showError(msg, opts) {
            opts = opts || {};
            showSend('error', "Upload didn't finish", msg);
            sendBar.style.width = '100%';
            if (opts.signin) sendSignin.classList.remove('d-none');
            else sendActions.classList.remove('d-none');
            if (window.NeuUI) NeuUI.haptic('error');
        }

        window.addEventListener('beforeunload', function (e) {
            if (busy && xhr) { e.preventDefault(); e.returnValue = ''; }
        });

        /* ---------- sending ---------- */
        function upload(file) {
            showSend('upload', 'Uploading...', '0%');
            setProgress(0);

            var fd = new FormData();
            fd.append('csrf', csrf);
            fd.append('upload', '1');
            fd.append('fileToUpload', file, file.name);

            xhr = new XMLHttpRequest();
            xhr.open('POST', form.getAttribute('action'));
            xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
            xhr.timeout = 180000;

            xhr.upload.onprogress = function (e) { if (e.lengthComputable) setProgress(Math.round(e.loaded / e.total * 100)); };
            xhr.onload = function () {
                var data = null;
                try { data = JSON.parse(xhr.responseText); } catch (e) {}
                if (data && data.ok) {
                    setProgress(100);
                    showSend('done', 'Uploaded!', 'Taking you back...');
                    sendBar.style.width = '100%';
                    if (window.NeuUI) NeuUI.haptic('success');
                    setTimeout(function () { window.location.href = data.redirect || 'student_dashboard.php?success=1'; }, 500);
                } else if (xhr.status === 401 || (data && data.expired) || /index\.php/.test(xhr.responseURL || '')) {
                    showError('Your session expired. Please sign in again.', { signin: true });
                } else {
                    showError((data && data.message) || 'Something went wrong. Please try again.');
                }
                xhr = null;
            };
            xhr.onerror = function () { showError('Network problem. Check your connection and try again.'); xhr = null; };
            xhr.ontimeout = function () { showError('This is taking too long. Check your connection and try again.'); xhr = null; };
            xhr.onabort = function () { xhr = null; };
            xhr.send(fd);
        }

        form.addEventListener('submit', async function (e) {
            e.preventDefault();
            if (busy || (!pdfFile && !pages.length)) return;
            if (!navigator.onLine) { toast("You're offline. Connect to the internet and try again.", 'fa-triangle-exclamation'); return; }

            setBusy(true);
            showSend('upload', pages.length > 1 ? 'Preparing your PDF...' : 'Preparing...', '');
            sendBar.style.width = '8%';
            try {
                lastFile = await buildFinal();
            } catch (err) {
                var m = err && err.message === 'too-big' ? 'The combined PDF is over 5MB. Remove a page or two and try again.'
                      : err && err.message === 'pdf-lib' ? "We couldn't prepare the PDF. Check your connection and try again."
                      : "We couldn't prepare your file. Please try again.";
                showError(m);
                return;
            }
            upload(lastFile);
        });

        sendCancel.addEventListener('click', function () {
            if (xhr) xhr.abort();
            sendBox.classList.add('d-none');
            setBusy(false);
        });
        document.getElementById('sendRetry').addEventListener('click', function () { if (lastFile) upload(lastFile); else form.requestSubmit(); });
        document.getElementById('sendEdit').addEventListener('click', function () {
            sendBox.classList.add('d-none');
            setBusy(false);
        });

        render();
    })();
    </script>

<?php endif; ?>
</body>
</html>