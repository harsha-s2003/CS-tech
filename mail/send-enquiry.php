<?php

declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require __DIR__ . '/../PHPMailer/src/Exception.php';
require __DIR__ . '/../PHPMailer/src/PHPMailer.php';
require __DIR__ . '/../PHPMailer/src/SMTP.php';

header('Content-Type: text/plain; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

function finish(string $text, int $status = 200): void
{
    http_response_code($status);
    echo $text;
    exit;
}

// Settings: Google Sheet URL + secret (and the old email settings) - unchanged: mail/mail-config.php,
// or the file named by CSTECH_MAIL_CONFIG. Not in git, blocked from the browser.
$configFile = getenv('CSTECH_MAIL_CONFIG') ?: __DIR__ . '/mail-config.php';
$config = is_file($configFile) ? require $configFile : [];
$config = is_array($config) ? $config : [];

// Email (SMTP) settings: mail/smtp-config.php (copy smtp-config.example.php). Not in git, blocked from the
// browser. Only email keys are taken from it, so it can never change the Google Sheet settings above.
// Without the file, no email is sent and everything else works as before.
$smtpFile = __DIR__ . '/smtp-config.php';
if (is_file($smtpFile)) {
    $smtp = require $smtpFile;
    if (is_array($smtp)) {
        unset($smtp['sheet_url'], $smtp['sheet_secret']);
        $config = array_replace($config, $smtp);
    } else {
        error_log('CS TECH website form: mail/smtp-config.php is invalid (it must return an array) - email settings ignored');
    }
}
if ($config === []) {
    error_log('CS TECH website form: no settings - add mail/mail-config.php (sheet) and/or mail/smtp-config.php (email)');
    finish('error', 500);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    finish('error', 405);
}

if (trim((string)($_POST['website'] ?? '')) !== '') {
    finish('success');
}

function field(string $name, int $max = 300): string
{
    $value = trim((string)($_POST[$name] ?? ''));
    $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';
    return function_exists('mb_substr') ? mb_substr($value, 0, $max) : substr($value, 0, $max);
}


function save_to_sheet(string $url, string $secret, array $fields): bool
{
    if (!function_exists('curl_init')) {
        error_log('CS TECH website form: not saved to Google Sheet - the PHP curl extension is not enabled');
        return false;
    }
    $fields['secret'] = $secret;

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,   // Google answers the POST with a redirect to the script's reply
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 30,
    ]);
    $body   = curl_exec($ch);
    $failed = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

    $reply = is_string($body) ? json_decode($body, true) : null;
    if (is_array($reply) && ($reply['success'] ?? false) === true) {
        return true;
    }

    if ($failed !== '') {
        $why = $failed;                                            // e.g. the server cannot reach Google
    } elseif (is_array($reply)) {
        $why = (string)($reply['error'] ?? 'no reason given');     // the script's own answer
    } else {
        $why = 'HTTP ' . $status . ', the answer did not come from the script (Deploy > Manage deployments: Who has access must be "Anyone")';
    }
    error_log('CS TECH website form: not saved to Google Sheet - ' . $why);
    return false;
}

// ---------- Email helpers (the Google Sheet code above does not use them) ----------

// One line of plain text for a mail header (subject, display name): no CR/LF, so no header injection
function header_safe(string $value, int $max = 150): string
{
    $value = trim(preg_replace('/[\r\n\t\x00-\x1F\x7F]+/u', ' ', $value) ?? '');
    return function_exists('mb_substr') ? mb_substr($value, 0, $max) : substr($value, 0, $max);
}

// Duplicate guard: the same enquiry (same fields) is emailed at most once within $window seconds,
// even if the visitor submits it twice. Claims the slot under a file lock; release_email_slot() undoes
// the claim when sending fails, so a retry can send it.
function email_slot_file(): string
{
    return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cstech-enquiry-emails.json';
}

function claim_email_slot(string $key, int $window = 600): bool
{
    $fh = @fopen(email_slot_file(), 'c+');
    if ($fh === false) {
        error_log('CS TECH website form: duplicate check unavailable (temp folder not writable) - email sent anyway');
        return true;
    }
    flock($fh, LOCK_EX);
    $sent = json_decode((string)stream_get_contents($fh), true);
    $sent = is_array($sent) ? $sent : [];
    $now = time();
    $sent = array_filter($sent, fn($at): bool => is_int($at) && $at > $now - $window);
    $isNew = !isset($sent[$key]);
    if ($isNew) {
        $sent[$key] = $now;
    }
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, (string)json_encode($sent));
    flock($fh, LOCK_UN);
    fclose($fh);
    return $isNew;
}

function release_email_slot(string $key): void
{
    $fh = @fopen(email_slot_file(), 'c+');
    if ($fh === false) {
        return;
    }
    flock($fh, LOCK_EX);
    $sent = json_decode((string)stream_get_contents($fh), true);
    if (is_array($sent) && isset($sent[$key])) {
        unset($sent[$key]);
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, (string)json_encode($sent));
    }
    flock($fh, LOCK_UN);
    fclose($fh);
}

// The HTML notification: contact details, the enquiry itself, then where and when it was sent
function enquiry_email_html(array $data, array $labels, string $name, bool $isTicket, string $submittedAt, string $reference): string
{
    $e = fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $notGiven = '<span style="color:#9aa0ae;">Not provided</span>';

    $row = function (string $label, string $html): string {
        return '<tr>'
            . '<td style="padding:10px 14px;width:38%;vertical-align:top;border-bottom:1px solid #e7e9f0;color:#5b6275;font-size:13px;font-weight:bold;">' . $label . '</td>'
            . '<td style="padding:10px 14px;vertical-align:top;border-bottom:1px solid #e7e9f0;color:#1d2133;font-size:14px;line-height:1.5;word-break:break-word;">' . $html . '</td>'
            . '</tr>';
    };
    $section = function (string $title, string $rows): string {
        return '<tr><td style="padding:22px 28px 6px;font-family:Arial,Helvetica,sans-serif;">'
            . '<div style="font-size:12px;letter-spacing:1px;text-transform:uppercase;color:#c8102e;font-weight:bold;margin-bottom:8px;">' . $title . '</div>'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;border:1px solid #e7e9f0;border-radius:6px;font-family:Arial,Helvetica,sans-serif;">' . $rows . '</table>'
            . '</td></tr>';
    };
    $value = function (string $key) use ($data, $e, $notGiven): string {
        return isset($data[$key]) ? $e($data[$key]) : $notGiven;
    };

    // Contact details: always shown, "Not provided" when an optional field was left empty
    $email = $data['emailAddress'] ?? '';
    $contact = $row('Full Name', $name !== '' ? $e($name) : $notGiven)
        . $row('Email Address', '<a href="mailto:' . $e($email) . '" style="color:#1a2a8c;">' . $e($email) . '</a>')
        . $row('Phone Number', $value('phoneNumber'))
        . $row('Company / Organization', $value('companyOrganization'))
        . $row('Job Title', $value('jobTitle'));
    if (isset($data['country'])) {
        $contact .= $row($e($labels['country']), $e($data['country']));
    }

    // The enquiry: the message, plus any other fields this form sent
    $message = $data['comments'] ?? ($data['problemObserved'] ?? '');
    $enquiry = '';
    foreach (['purpose', 'ticketType', 'ticketSubject', 'priority', 'dueDate'] as $key) {
        if (isset($data[$key])) {
            $enquiry .= $row($e($labels[$key]), $e($data[$key]));
        }
    }
    if (isset($data['comments'], $data['problemObserved'])) {
        $enquiry .= $row($e($labels['problemObserved']), nl2br($e($data['problemObserved'])));
    }
    $enquiry .= $row('Comments / Message', $message !== '' ? nl2br($e($message)) : $notGiven);

    // Submission details
    $details = $row('Form', $e($data['formName'] ?? 'Website enquiry'))
        . $row('Submitted on', $e($submittedAt))
        . $row('Sent from page', $value('pageTitle'));
    if (isset($data['pageUrl'])) {
        $details .= $row('Page address', '<a href="' . $e($data['pageUrl']) . '" style="color:#1a2a8c;">' . $e($data['pageUrl']) . '</a>');
    }
    $details .= $row('Reference', $e($reference));

    $kind = $isTicket ? 'support ticket' : 'enquiry';
    $title = $isTicket ? 'New Support Ticket' : 'New Website Enquiry';

    return '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $title . '</title></head>'
        . '<body style="margin:0;padding:0;background:#f3f4f8;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f3f4f8;"><tr><td align="center" style="padding:24px 12px;">'
        . '<table role="presentation" width="640" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:640px;background:#ffffff;border-radius:8px;overflow:hidden;">'
        . '<tr><td style="background:#1a2a8c;padding:24px 28px;font-family:Arial,Helvetica,sans-serif;">'
        . '<div style="color:#ffffff;font-size:20px;font-weight:bold;">' . $title . '</div>'
        . '<div style="color:#c9cff5;font-size:13px;margin-top:4px;">CS TECH Ai website &middot; ' . $e($submittedAt) . '</div>'
        . '</td></tr>'
        . '<tr><td style="padding:22px 28px 0;font-family:Arial,Helvetica,sans-serif;color:#1d2133;font-size:14px;line-height:1.6;">'
        . 'Hello,<br>You have received a new ' . $kind . ' from <strong>' . ($name !== '' ? $e($name) : $e($email)) . '</strong>. '
        . 'Reply to this email to respond directly to the sender.'
        . '</td></tr>'
        . $section('Contact details', $contact)
        . $section($isTicket ? 'Ticket' : 'Enquiry', $enquiry)
        . $section('Submission details', $details)
        . '<tr><td style="padding:22px 28px 26px;font-family:Arial,Helvetica,sans-serif;color:#9aa0ae;font-size:12px;line-height:1.5;">'
        . 'This email was sent automatically from the CS TECH Ai website form. The enquiry is also saved in the website leads sheet.'
        . '</td></tr>'
        . '</table></td></tr></table></body></html>';
}

$labels = [
    'formName'            => 'Form',
    'fullName'            => 'Full Name',
    'firstName'           => 'First Name',
    'lastName'            => 'Last Name',
    'emailAddress'        => 'Email Address',
    'phoneNumber'         => 'Phone Number',
    'companyOrganization' => 'Company/Organization',
    'jobTitle'            => 'Job Title',
    'country'             => 'Country',
    'purpose'             => 'Purpose of Inquiry',
    'ticketType'          => 'Ticket Type',
    'ticketSubject'       => 'Ticket Subject',
    'priority'            => 'Priority',
    'dueDate'             => 'Due Date',
    'comments'            => 'How we can help',
    'problemObserved'     => 'Problem Observed',
    // 'consent'             => 'Consent',
    'pageTitle'           => 'Sent from page',
    'pageUrl'             => 'Page address',
];
$long = ['comments', 'problemObserved', 'pageUrl'];

$data = [];
foreach ($labels as $name => $label) {
    $value = field($name, in_array($name, $long, true) ? 5000 : 300);
    if ($value !== '') {
        $data[$name] = $value;
    }
}

$email = $data['emailAddress'] ?? '';
$name = trim(($data['fullName'] ?? '') !== '' ? $data['fullName'] : trim(($data['firstName'] ?? '') . ' ' . ($data['lastName'] ?? '')));
if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || ($name === '' && !isset($data['ticketSubject']))) {
    finish('error', 400);
}
if ($name === '') {
    $name = $data['companyOrganization'] ?? $email;
}

// ---------- 1. Google Sheet: 'sheet_url' / 'sheet_secret' in mail-config.php ----------
$savedToSheet = false;
if (!empty($config['sheet_url'])) {
    $row = $data;
    $row['consent'] = field('consent');   // left out of the email, but kept in the sheet
    $savedToSheet = save_to_sheet((string)$config['sheet_url'], (string)($config['sheet_secret'] ?? ''), $row);
}

// ---------- 2. Email: only when 'send_email' => true in mail-config.php ----------
// Runs after the sheet, on its own: an email problem never stops or undoes the sheet save.
$emailed = false;
$duplicateEmail = false;
if (!empty($config['send_email'])) {
    // Subject and display name are put in mail headers: one line only (no header injection)
    $mailName = header_safe($name);
    $isTicket = isset($data['ticketSubject']) || isset($data['ticketType']);

    $submittedAt = (new DateTimeImmutable('now'))->format('d M Y, H:i T');
    $dedupeData = $data;
    unset($dedupeData['pageTitle'], $dedupeData['pageUrl']);
    $dedupeKey = hash('sha256', strtolower((string)json_encode($dedupeData, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)));
    $reference = 'ENQ-' . date('Ymd') . '-' . strtoupper(substr($dedupeKey, 0, 6));

    // Plain-text version for mail apps that do not show HTML
    $text = ($isTicket ? 'New support ticket' : 'New website enquiry') . " - CS TECH Ai website\n\n";
    foreach ($data as $key => $value) {
        $text .= $labels[$key] . ': ' . $value . "\n";
    }
    $text .= 'Submitted on: ' . $submittedAt . "\nReference: " . $reference . "\n";

    $body = enquiry_email_html($data, $labels, $mailName, $isTicket, $submittedAt, $reference);

    if (!claim_email_slot($dedupeKey)) {
        // Same enquiry already emailed in the last 10 minutes (double submit): do not send it again
        $duplicateEmail = true;
        error_log('CS TECH website form: duplicate enquiry ' . $reference . ' - email not sent again');
    }
}

if (!empty($config['send_email']) && !$duplicateEmail) {
    $mail = new PHPMailer(true);
    try {
        // Subject from the templates in the settings. Inside try: a broken template (wrong number of %s)
        // only stops the email, never the sheet save or the visitor's success page
        $subject = header_safe($isTicket
            ? sprintf((string)($config['subject_ticket'] ?? 'Support ticket "%s" from %s'), $data['ticketSubject'] ?? '', $mailName)
            : sprintf((string)($config['subject_enquiry'] ?? 'Website enquiry from %s'), $mailName), 250);

        $mail->isSMTP();

        // Each server needs tls:// (STARTTLS, port 587) or ssl:// (port 465) in front. Without one the
        // password would travel unencrypted (SMTPAutoTLS is off), so a server without a prefix gets tls://
        $servers = array_map(
            fn(string $server): string => preg_match('~^(tls|ssl)://~i', $server) ? $server : 'tls://' . $server,
            (array)$config['smtp_servers']
        );
        $mail->Host        = implode(';', $servers);
        $mail->SMTPAuth    = (bool)$config['smtp_auth'];
        $mail->Username    = $config['smtp_username'];
        $mail->Password    = $config['smtp_password'];
        $mail->SMTPAutoTLS = false;
        $mail->Timeout     = 15;      // seconds per server (an SSL connection can take ~6s); then the next one
        $mail->CharSet     = PHPMailer::CHARSET_UTF8;

        $mail->setFrom($config['from_email'], $config['from_name']);
        foreach ((array)$config['to'] as $address => $label) {
            $mail->addAddress($address, $label);
        }
        foreach ((array)($config['bcc'] ?? []) as $address => $label) {
            $mail->addBCC($address, $label);
        }
        // The visitor's address (validated above) - "Reply" in the inbox answers the visitor directly
        $mail->addReplyTo($email, $mailName);

        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = $body;
        $mail->AltBody = $text;

        $mail->send();
        $emailed = true;
    } catch (\Throwable $ex) {
        release_email_slot($dedupeKey);   // not sent: a retry may send it
        // PHPMailer's ErrorInfo holds the SMTP reason only (never the password); the visitor sees just "error"
        $why = $ex instanceof Exception ? $mail->ErrorInfo : get_class($ex) . ': ' . $ex->getMessage();
        error_log('CS TECH website form: email not sent (' . $reference . ') - ' . $why);
    }
}
if ($duplicateEmail) {
    $emailed = true;   // the first submission was already emailed
}

// "success" (the visitor goes to the Thank You page) once the lead is in the sheet or in the inbox
if ($savedToSheet || $emailed) {
    finish('success');
}
if (empty($config['sheet_url']) && empty($config['send_email'])) {
    error_log('CS TECH website form: not saved - set sheet_url (or send_email) in mail-config.php');
}
finish('error', 500);