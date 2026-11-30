<?php
require_once 'includes/security.php';
require_once 'includes/db_conn.php';
require_once 'includes/medical_id.php';
require_login(['Student']);

header('Cache-Control: no-store');

$student_id = (int)$_SESSION['user_id'];
$info = medical_id_info($conn, $student_id);

if (!$info) {
    header("Location: logout.php");
    exit();
}
if (!$info['cleared']) {
    header("Location: medical_id.php"); // that screen shows what is still missing
    exit();
}

// The approved requirements, and who reviewed them
$docs = [];
$sql = "SELECT s.document_type, s.reviewed_at, s.uploaded_at, s.staff_signature, u.fullname AS reviewer
          FROM submissions s
          JOIN requirements r ON r.req_name = s.document_type AND r.is_active = 1
          LEFT JOIN users u ON u.id = s.reviewed_by
         WHERE s.student_id = ? AND s.status = 'Approved'
         ORDER BY r.id ASC";
$stmt = @$conn->prepare($sql);
if (!$stmt) { // older database without the reviewer column
    $stmt = $conn->prepare(
        "SELECT s.document_type, s.reviewed_at, s.uploaded_at, s.staff_signature, NULL AS reviewer
           FROM submissions s JOIN requirements r ON r.req_name = s.document_type AND r.is_active = 1
          WHERE s.student_id = ? AND s.status = 'Approved' ORDER BY r.id ASC"
    );
}
$stmt->bind_param('i', $student_id);
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) {
    $docs[] = $row;
}
$stmt->close();

// Up to two signature blocks (the staff who approved the documents)
$signers = [];
foreach ($docs as $d) {
    $sig = (strpos((string)$d['staff_signature'], 'data:image/') === 0 && strlen($d['staff_signature']) < 700000) ? $d['staff_signature'] : null;
    $key = $d['reviewer'] ?: 'clinic';
    if (!isset($signers[$key])) {
        $signers[$key] = ['name' => $d['reviewer'], 'sig' => $sig];
    } elseif (!$signers[$key]['sig'] && $sig) {
        $signers[$key]['sig'] = $sig;
    }
}
$signers = array_slice(array_values($signers), 0, 2);
if (!$signers) $signers = [['name' => null, 'sig' => null]];

$cleared_on = $info['cleared_on'] ?: date('Y-m-d H:i:s');
$cert_no = 'NM-' . date('Y', strtotime($cleared_on)) . '-'
         . strtoupper(substr(hash_hmac('sha256', $student_id . '|' . $cleared_on, id_secret()), 0, 8));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#137a3a">
    <title>Clearance Certificate | NEUMed</title>
    <?php include 'includes/pwa_head.php'; ?>
    <script src="js/theme.js"></script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="css/app.css">
    <style>
        /* The certificate is always a white paper, even in dark mode, so it prints correctly */
        .paper { max-width: 800px; margin: 0 auto 24px; padding: 14px; background: #fff; color: #10231a; border-radius: 18px; box-shadow: 0 18px 50px rgba(0,0,0,.18); }
        .frame { border: 3px solid #137a3a; border-radius: 10px; padding: 3px; }
        .frame-in { border: 1px solid #c9d8cf; padding: 30px 28px 24px; position: relative; }
        .stripe { height: 6px; background: linear-gradient(90deg, #137a3a, #ffcf1f, #d62839); border-radius: 3px; margin: 0 0 22px; }
        .cert-head { text-align: center; }
        .cert-head img.seal { width: 78px; height: 78px; }
        .cert-head .uni { font-size: 1.05rem; font-weight: 800; letter-spacing: 2px; margin-top: 8px; }
        .cert-head .clinic { font-size: .78rem; color: #5b6b62; letter-spacing: 1px; text-transform: uppercase; }
        .cert-title { text-align: center; font-size: 1.45rem; font-weight: 800; letter-spacing: 1.5px; color: #0b5a2a; margin: 22px 0 6px; }
        .cert-sub { text-align: center; color: #5b6b62; font-size: .9rem; }
        .cert-name { text-align: center; font-size: 1.8rem; font-weight: 800; margin: 14px 0 2px; letter-spacing: .5px; }
        .cert-meta { text-align: center; color: #3a4a41; font-size: .95rem; }
        .cert-text { text-align: center; margin: 18px auto 20px; max-width: 560px; font-size: .95rem; line-height: 1.6; }
        .status-pill { display: inline-block; padding: 7px 20px; border: 2px solid #137a3a; color: #0b5a2a; border-radius: 999px; font-weight: 800; letter-spacing: 1.2px; font-size: .82rem; }
        table.reqs { width: 100%; border-collapse: collapse; margin: 6px 0 22px; font-size: .9rem; }
        table.reqs th { text-align: left; font-size: .7rem; letter-spacing: .8px; text-transform: uppercase; color: #5b6b62; padding: 8px 6px; border-bottom: 2px solid #137a3a; }
        table.reqs td { padding: 10px 6px; border-bottom: 1px solid #e1eae4; }
        table.reqs td.ok { color: #137a3a; font-weight: 700; text-align: right; }
        table.reqs th:last-child { text-align: right; }
        .sigs { display: flex; justify-content: space-around; gap: 24px; margin-top: 26px; flex-wrap: wrap; }
        .sig { text-align: center; min-width: 190px; }
        .sig .line { border-top: 1px solid #10231a; margin-top: 6px; padding-top: 6px; font-weight: 700; font-size: .85rem; }
        .sig .role { font-size: .72rem; color: #5b6b62; }
        .sig img { max-height: 64px; display: block; margin: 0 auto -4px; }
        .sig .blank { height: 56px; }
        .cert-foot { display: flex; justify-content: space-between; gap: 12px; margin-top: 26px; padding-top: 12px; border-top: 1px dashed #c9d8cf; font-size: .72rem; color: #5b6b62; flex-wrap: wrap; }
        .cert-photo { position: absolute; top: 28px; right: 28px; width: 84px; height: 84px; border-radius: 10px; object-fit: cover; border: 2px solid #137a3a; }

        @media (max-width: 575px) { .frame-in { padding: 22px 16px 18px; } .cert-photo { position: static; display: block; margin: 0 auto 12px; } }

        @page { size: A4; margin: 12mm; }
        @media print {
            html, body { background: #fff !important; padding: 0 !important; }
            .no-print { display: none !important; }
            .paper { box-shadow: none; max-width: none; padding: 0; margin: 0; border-radius: 0; }
            * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        }
    </style>
</head>
<body class="app no-dock">

    <header class="n-sticky no-print">
        <div class="n-topbar">
            <a href="medical_id.php" class="n-iconbtn" aria-label="Back"><i class="fas fa-arrow-left"></i></a>
            <h1 class="title">Clearance certificate</h1>
        </div>
    </header>

    <main class="n-page pt-4" style="max-width: 860px;">

        <div class="no-print mb-3">
            <button type="button" class="n-btn n-btn-primary n-btn-block" id="printBtn"><i class="fas fa-print"></i> Print or save as PDF</button>
            <p class="muted small text-center mt-2 mb-0">In the print window, choose <strong>Save as PDF</strong> to keep a copy on your phone.</p>
        </div>

        <div class="paper">
            <div class="frame"><div class="frame-in">
                <?php if ($info['has_photo']): ?>
                    <img class="cert-photo" src="view_photo.php?v=<?= h($info['photo_v']) ?>" alt="Photo of <?= h($info['fullname']) ?>">
                <?php endif; ?>

                <div class="stripe"></div>

                <div class="cert-head">
                    <img class="seal" src="img/logo.png" alt="New Era University seal">
                    <div class="uni">NEW ERA UNIVERSITY</div>
                    <div class="clinic">University Clinic</div>
                </div>

                <div class="cert-title">MEDICAL CLEARANCE CERTIFICATE</div>
                <div class="cert-sub">This is to certify that</div>

                <div class="cert-name"><?= h(mb_strtoupper($info['fullname'])) ?></div>
                <div class="cert-meta">
                    <?= h($info['student_number'] ?: 'No student number on file') ?><br>
                    <?= h($info['course']) ?> &middot; <?= h($info['year']) ?>
                </div>

                <p class="cert-text">
                    has submitted the medical requirements listed below, and each one has been reviewed and approved by the University Clinic.
                </p>

                <div class="text-center mb-3"><span class="status-pill">MEDICALLY CLEARED</span></div>

                <table class="reqs">
                    <thead><tr><th>Requirement</th><th>Approved on</th></tr></thead>
                    <tbody>
                    <?php foreach ($docs as $d): $when = $d['reviewed_at'] ?: $d['uploaded_at']; ?>
                        <tr>
                            <td><?= h($d['document_type']) ?></td>
                            <td class="ok"><?= h(date('F j, Y', strtotime($when))) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>

                <div class="text-center" style="font-size:.9rem;">
                    Date cleared: <strong><?= h(date('F j, Y', strtotime($cleared_on))) ?></strong>
                </div>

                <div class="sigs">
                    <?php foreach ($signers as $s): ?>
                        <div class="sig">
                            <?php if ($s['sig']): ?><img src="<?= h($s['sig']) ?>" alt="Signature"><?php else: ?><div class="blank"></div><?php endif; ?>
                            <div class="line"><?= h($s['name'] ?: 'University Clinic staff') ?></div>
                            <div class="role">Reviewed for the University Clinic</div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="cert-foot">
                    <span>Certificate no. <strong><?= h($cert_no) ?></strong></span>
                    <span>Generated by NEUMed on <?= h(date('F j, Y')) ?></span>
                </div>
            </div></div>
        </div>

        <div class="n-notice warn no-print">
            <i class="fas fa-circle-info mt-1"></i>
            <span>This is a copy of your clearance status from NEUMed. Ask the University Clinic or the Enrollment Office whether this copy is accepted in place of the paper form.</span>
        </div>
    </main>

    <script src="js/app.js"></script>
    <script>
        document.getElementById('printBtn').addEventListener('click', function () {
            // Inside the Android app, ask the app to print. Everywhere else, use the browser.
            if (window.NeuApp && typeof NeuApp.print === 'function') NeuApp.print(); else window.print();
        });
    </script>
    <?php include 'includes/app_foot.php'; ?>
</body>
</html>
