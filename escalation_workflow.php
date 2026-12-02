<?php
require_once 'includes/security.php';
require_once 'includes/db_conn.php';
require_once 'includes/helpers.php';
// The clinic staff follow up on documents that were sent back (Admin can too).
require_login(['Medical Staff', 'Admin']);

$back = home_for_role($_SESSION['role']);
$alert = null; // [type, text]

// "Remind student": sends the student an in-app notification
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['remind'])) {
    $sid = (int)($_POST['submission_id'] ?? 0);

    if (!csrf_valid()) {
        $alert = ['danger', 'Your session expired. Please try again.'];
    } else {
        $stmt = $conn->prepare(
            "SELECT s.student_id, s.document_type
               FROM submissions s
              WHERE s.id = ? AND s.status IN ('Resubmit Required', 'Rejected')"
        );
        $stmt->bind_param('i', $sid);
        $stmt->execute();
        $sub = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$sub) {
            $alert = ['warning', 'That case is no longer waiting for resubmission.'];
        } else {
            $message = "Reminder: your {$sub['document_type']} still needs to be resubmitted. Please upload a corrected file.";

            // Don't send the same reminder twice in one day
            $stmt = $conn->prepare(
                "SELECT id FROM notifications
                  WHERE user_id = ? AND message = ? AND created_at > (NOW() - INTERVAL 1 DAY) LIMIT 1"
            );
            $stmt->bind_param('is', $sub['student_id'], $message);
            $stmt->execute();
            $already = $stmt->get_result()->num_rows > 0;
            $stmt->close();

            if ($already) {
                $alert = ['info', 'A reminder was already sent to this student in the last 24 hours.'];
            } elseif (notify_user($conn, (int)$sub['student_id'], $message, 'Reminder')) {
                audit_log($conn, 'escalation_reminder', "submission #$sid");
                $alert = ['success', 'Reminder sent to the student.'];
            } else {
                $alert = ['danger', "We couldn't send the reminder. Please try again."];
            }
        }
    }
}

$cases = $conn->query(
    "SELECT s.id, s.document_type, s.remarks, s.uploaded_at, s.reviewed_at, u.fullname, u.course, u.year
       FROM submissions s
       JOIN users u ON s.student_id = u.id
      WHERE s.status IN ('Resubmit Required', 'Rejected')
      ORDER BY COALESCE(s.reviewed_at, s.uploaded_at) ASC"
)->fetch_all(MYSQLI_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Escalations | MediTrack</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <style>
        body { background: #fff5f5; }
        .escalate-card { border-left: 4px solid #dc3545; border-radius: 12px; }
    </style>
</head>
<body>
    <div class="p-3 bg-white border-bottom mb-3 d-flex align-items-center">
        <a href="<?= h($back) ?>" class="btn btn-light rounded-circle me-3 shadow-sm" aria-label="Back">
            <i class="fas fa-chevron-left"></i>
        </a>
        <h6 class="m-0 fw-bold">Escalations</h6>
    </div>

    <div class="container">
        <?php if ($alert): ?>
            <div class="alert alert-<?= $alert[0] ?> py-2 small shadow-sm border-0" style="border-radius:12px;" role="status"><?= h($alert[1]) ?></div>
        <?php endif; ?>

        <div class="alert alert-danger py-2 small shadow-sm mb-4" style="border-radius:12px;">
            <i class="fas fa-info-circle me-2"></i> These documents were sent back to students and are still waiting for a corrected file. The longest waits are listed first.
        </div>

        <?php if ($cases): ?>
            <?php foreach ($cases as $row):
                $since = $row['reviewed_at'] ?: $row['uploaded_at'];
                $days  = (int)floor((time() - strtotime($since)) / 86400);
                $wait  = $days < 1 ? 'Sent back today' : ($days === 1 ? 'Waiting 1 day' : "Waiting $days days");
            ?>
                <div class="card escalate-card shadow-sm mb-3 border-0">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-start">
                            <div class="pe-2">
                                <h6 class="fw-bold mb-0 small text-danger"><?= h($row['fullname']) ?></h6>
                                <p class="text-muted mb-1" style="font-size: 11px;"><?= h($row['course']) ?> - <?= h($row['year']) ?></p>
                                <p class="text-muted mb-2" style="font-size: 11px;">
                                    <strong><?= h($row['document_type']) ?></strong> needs resubmission.<br>
                                    Reason: <?= h($row['remarks'] ?: 'No reason recorded.') ?>
                                </p>
                                <span class="badge <?= $days >= 3 ? 'bg-danger' : 'bg-secondary' ?>" style="font-size: 10px;"><?= h($wait) ?></span>
                            </div>
                            <form method="POST" action="escalation_workflow.php">
                                <?= csrf_field() ?>
                                <input type="hidden" name="submission_id" value="<?= (int)$row['id'] ?>">
                                <button type="submit" name="remind" class="btn btn-sm btn-danger rounded-pill px-3" style="font-size: 10px;">
                                    Remind student
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="text-center py-5">
                <i class="fas fa-check-double fa-3x text-success mb-3 opacity-25"></i>
                <p class="text-muted">No unresolved escalations.</p>
            </div>
        <?php endif; ?>
    </div>
</body>
</html>