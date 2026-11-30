<?php
require_once 'includes/security.php';

$timedOut = isset($_GET['timeout']);
end_session();

header("Location: index.php?" . ($timedOut ? 'timeout=1' : 'loggedout=1'));
exit();