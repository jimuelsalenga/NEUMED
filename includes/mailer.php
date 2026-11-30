<?php
// Sends emails with PHPMailer. Settings come from includes/mail_config.php (kept private).
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require_once __DIR__ . '/../phpmailer/src/Exception.php';
require_once __DIR__ . '/../phpmailer/src/PHPMailer.php';
require_once __DIR__ . '/../phpmailer/src/SMTP.php';

function mail_config(): array {
    static $cfg = null;
    if ($cfg === null) {
        $loaded = @include __DIR__ . '/mail_config.php';
        $cfg = is_array($loaded) ? $loaded : [];
    }
    return $cfg;
}

/**
 * Full web address for a page, used inside emails.
 * Uses 'base_url' from mail_config.php so nobody can fake the host name to poison the link.
 */
function app_url(string $path): string {
    $base = rtrim((string)(mail_config()['base_url'] ?? ''), '/');
    if ($base === '') {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
        $base = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir;
    }
    return $base . '/' . ltrim($path, '/');
}

/**
 * The look shared by every NEUMed email.
 * $bodyHtml must already be safe HTML (escape any user text with htmlspecialchars first).
 */
function email_shell(string $heading, string $bodyHtml, ?string $buttonUrl = null, string $buttonText = '', string $footer = ''): string {
    $heading = htmlspecialchars($heading, ENT_QUOTES, 'UTF-8');

    $button = '';
    if ($buttonUrl) {
        $u = htmlspecialchars($buttonUrl, ENT_QUOTES, 'UTF-8');
        $t = htmlspecialchars($buttonText !== '' ? $buttonText : 'Open NEUMed', ENT_QUOTES, 'UTF-8');
        $button = "
        <p style='text-align:center; margin: 26px 0;'>
            <a href='$u' style='background:#137a3a; color:#ffffff; text-decoration:none; padding:14px 28px; border-radius:14px; font-weight:bold; display:inline-block;'>$t</a>
        </p>
        <p style='font-size:12px; color:#5b6b62;'>If the button doesn't work, copy this link into your browser:<br><span style='word-break:break-all;'>$u</span></p>";
    }

    $foot = $footer !== '' ? "<p style='font-size:12px; color:#5b6b62;'>" . htmlspecialchars($footer, ENT_QUOTES, 'UTF-8') . "</p>" : '';

    return "
    <div style='font-family: Arial, sans-serif; max-width: 480px; margin: auto; padding: 28px; border: 1px solid #e1eae4; border-radius: 20px; color:#10231a;'>
        <h2 style='color:#137a3a; margin: 0 0 4px;'>NEU<span style='color:#d4a600;'>Med</span></h2>
        <p style='color:#5b6b62; margin: 0 0 20px; font-size: 13px;'>$heading</p>
        $bodyHtml
        $button
        <hr style='border:0; border-top:1px solid #eee; margin: 20px 0;'>
        $foot
        <p style='font-size:11px; color:#9db3a8;'>This is an automated message from NEUMed. Please don't reply.</p>
    </div>";
}

/** Returns true if the email was handed to the mail server. Problems are written to the PHP error log. */
function send_mail(string $to, string $toName, string $subject, string $html, string $text = ''): bool {
    $cfg = mail_config();
    if (empty($cfg['username']) || empty($cfg['password'])) {
        error_log('NEUMed mail is not set up: fill in includes/mail_config.php');
        return false;
    }

    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = $cfg['host'] ?? 'smtp.gmail.com';
        $mail->SMTPAuth   = true;
        $mail->Username   = $cfg['username'];
        $mail->Password   = str_replace(' ', '', (string)$cfg['password']);
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        $mail->Port       = (int)($cfg['port'] ?? 465);
        $mail->CharSet    = 'UTF-8';
        $mail->Timeout    = 10; // give up after 10 seconds so a slow mail server can't freeze a page

        $mail->setFrom($cfg['from_email'] ?: $cfg['username'], $cfg['from_name'] ?? 'NEUMed Support');
        $mail->addAddress($to, $toName);
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = $html;
        $mail->AltBody = $text !== '' ? $text : trim(strip_tags($html));

        return $mail->send();
    } catch (Exception $e) {
        error_log('NEUMed mail error: ' . $mail->ErrorInfo);
        return false;
    }
}