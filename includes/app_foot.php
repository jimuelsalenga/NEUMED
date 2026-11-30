<?php
// Loads the install (PWA), accessibility and inactivity scripts. Safe to include more than once: it only runs once per page.
// Needs includes/security.php to be loaded first.
if (defined('NEUMED_APP_FOOT')) {
    return;
}
define('NEUMED_APP_FOOT', true);

$__neumed = ['csrf' => csrf_token()];
if (isset($_SESSION['user_id'])) {
    $__neumed['idleTimeout'] = IDLE_TIMEOUT_SECONDS;
    $__neumed['idleWarn']    = IDLE_WARNING_SECONDS;
}
?>
<script>window.NEUMED = <?= json_encode($__neumed, JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
<script src="js/a11y.js"></script>
<script src="js/pwa.js"></script>
<?php if (isset($_SESSION['user_id'])): ?>
<script src="js/idle.js"></script>
<?php endif; ?>