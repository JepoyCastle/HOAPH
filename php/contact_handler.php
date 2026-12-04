<?php
/**
 * Contact Form Handler
 * Receives POST from contact.html and emails the HOA PH team through the shared
 * platform mailer (modules/saas_mail.php). The visitor is only ever the Reply-To,
 * never the From address. Credentials are loaded from /etc/hoaph-saas/config.php
 * (outside webroot).
 */

declare(strict_types=1);

// --- Helpers -------------------------------------------------------------------

function json_response(bool $success, string $message = ''): never
{
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => $success, 'message' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

// --- Gate: POST only ----------------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    json_response(false, 'Method not allowed.');
}

// --- Load credentials ---------------------------------------------------------

$configPath = '/etc/hoaph-saas/config.php';
if (!file_exists($configPath)) {
    error_log('[contact_handler] Server config not found: ' . $configPath);
    json_response(false, 'Server configuration error.');
}

$cfg = require $configPath;

$saasMail = __DIR__ . '/modules/saas_mail.php';
if (!is_file($saasMail)) {
    error_log('[contact_handler] modules/saas_mail.php is missing.');
    json_response(false, 'Mailer not available.');
}
require_once $saasMail;

$conf = saas_mail_config(is_array($cfg) ? $cfg : []);
// The "log" transport (tests) needs no SMTP login; a real send does.
if ($conf['transport'] === 'smtp' && ($conf['user'] === '' || $conf['pass'] === '')) {
    error_log('[contact_handler] SMTP credentials missing in server config.');
    json_response(false, 'Server configuration error.');
}
if ($conf['contact_to'] === '') {
    error_log('[contact_handler] no destination address (contact_form_to / support_email / mail_from / smtp_user).');
    json_response(false, 'Server configuration error.');
}
$supportAddress = $conf['reply_to'] !== '' ? $conf['reply_to'] : 'us';

// --- Validate inputs ----------------------------------------------------------

$name    = trim((string)($_POST['contactName']    ?? ''));
$email   = trim((string)($_POST['contactEmail']   ?? ''));
$subject = trim((string)($_POST['contactSubject'] ?? ''));
$message = trim((string)($_POST['contactMessage'] ?? ''));

if ($name === '' || $email === '' || $message === '') {
    json_response(false, 'Please fill in all required fields.');
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    json_response(false, 'Please enter a valid email address.');
}

if (strlen($name) > 200 || strlen($subject) > 300 || strlen($message) > 10000) {
    json_response(false, 'One or more fields exceed the maximum allowed length.');
}

$allowedSubjects = [
    'General Inquiry',
    'Feature Suggestion',
    'Partnership',
    'Technical Support',
    'Billing',
    'Other',
    '',
];
if (!in_array($subject, $allowedSubjects, true)) {
    json_response(false, 'Invalid subject selection.');
}

// Honeypot — bots fill hidden fields; humans never see this input.
$honeypot = trim((string)($_POST['company_website'] ?? ''));
if ($honeypot !== '') {
    json_response(true, 'Your message has been sent. We\'ll get back to you soon!');
}

$ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
$rateFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hoaph_contact_' . hash('sha256', (string)$ip) . '.json';
$now = time();
$hits = ['start' => $now, 'n' => 0];
if (is_file($rateFile)) {
    $raw = @file_get_contents($rateFile);
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    if (is_array($decoded) && isset($decoded['start'], $decoded['n']) && ($now - (int)$decoded['start']) < 3600) {
        $hits = ['start' => (int)$decoded['start'], 'n' => (int)$decoded['n']];
    }
}
if ($hits['n'] >= 8) {
    json_response(false, 'Too many messages from this network. Please email ' . $supportAddress . ' directly.');
}
$hits['n']++;
@file_put_contents($rateFile, json_encode($hits), LOCK_EX);

// --- Send ---------------------------------------------------------------------

$displaySubject = $subject !== '' ? $subject : 'General Inquiry';

$escapedName    = htmlspecialchars($name,    ENT_QUOTES, 'UTF-8');
$escapedEmail   = htmlspecialchars($email,   ENT_QUOTES, 'UTF-8');
$escapedSubject = htmlspecialchars($displaySubject, ENT_QUOTES, 'UTF-8');
$escapedMessage = nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8'));

$html = <<<HTML
<div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;border:1px solid #e5e7eb;border-radius:8px;overflow:hidden;">
  <div style="background:linear-gradient(135deg,#064e3b,#065f46,#059669);padding:24px 32px;">
    <h2 style="color:#fff;margin:0;font-size:20px;">New Contact Form Submission</h2>
    <p style="color:#a7f3d0;margin:4px 0 0;">hoaph.site</p>
  </div>
  <div style="padding:32px;">
    <table style="width:100%;border-collapse:collapse;margin-bottom:24px;">
      <tr><td style="padding:8px 0;color:#6b7280;width:120px;vertical-align:top;">Name</td><td style="padding:8px 0;font-weight:600;">{$escapedName}</td></tr>
      <tr><td style="padding:8px 0;color:#6b7280;vertical-align:top;">Email</td><td style="padding:8px 0;"><a href="mailto:{$escapedEmail}" style="color:#065f46;">{$escapedEmail}</a></td></tr>
      <tr><td style="padding:8px 0;color:#6b7280;vertical-align:top;">Subject</td><td style="padding:8px 0;">{$escapedSubject}</td></tr>
    </table>
    <div style="background:#f9fafb;border-left:4px solid #065f46;padding:16px 20px;border-radius:0 4px 4px 0;">
      <p style="margin:0 0 8px;color:#6b7280;font-size:13px;text-transform:uppercase;letter-spacing:.05em;">Message</p>
      <p style="margin:0;line-height:1.6;">{$escapedMessage}</p>
    </div>
  </div>
  <div style="background:#f3f4f6;padding:16px 32px;font-size:12px;color:#9ca3af;">
    Sent from the hoaph.site contact form &middot; Reply directly to respond to {$escapedName}
  </div>
</div>
HTML;

$sent = saas_send_mail(
    $conf['contact_to'],
    'HOA PH Team',
    [
        'subject' => '[hoaph.site] ' . $displaySubject . ' — from ' . $name,
        'html'    => $html,
        'text'    => "Name: {$name}\nEmail: {$email}\nSubject: {$displaySubject}\n\nMessage:\n{$message}",
    ],
    [
        'conf'           => $conf,
        'from_name'      => 'hoaph.site Contact Form',
        'reply_to'       => [$email, $name],   // the visitor is never the From address
        'auto_submitted' => false,              // a person wrote this; do not mark it auto-generated
    ]
);

if ($sent) {
    json_response(true, 'Your message has been sent. We\'ll get back to you soon!');
}

error_log('[contact_handler] message could not be sent');
json_response(false, 'Failed to send message. Please try again or email us directly at ' . $supportAddress . '.');
