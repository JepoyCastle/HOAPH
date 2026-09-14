<?php
declare(strict_types=1);

/**
 * One-time POST exchange for homeowner impersonation.
 *
 * Officers POST the raw token here (never in a query string). This page
 * writes it to sessionStorage in the new tab and redirects to /portal/,
 * where the existing portal SPA restores the session as usual.
 */

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Method not allowed.';
    exit;
}

$rawToken = trim((string)($_POST['token'] ?? ''));
if (!preg_match('/^[a-f0-9]{64}$/', $rawToken)) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Invalid impersonation token.';
    exit;
}

$cfg = require __DIR__ . '/tenant_resolver.php';
try {
    $pdo = new PDO(
        "mysql:host={$cfg['db_host']};dbname={$cfg['db_name']};charset={$cfg['db_charset']}",
        $cfg['db_user'],
        $cfg['db_pass'],
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
} catch (PDOException $e) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Database unavailable.';
    exit;
}

$hash = hash('sha256', $rawToken);
try {
    $stmt = $pdo->prepare(
        "SELECT id FROM portal_impersonation_sessions
         WHERE token_hash = ? AND ended_at IS NULL AND expires_at > NOW()
         LIMIT 1"
    );
    $stmt->execute([$hash]);
    $ok = (bool)$stmt->fetchColumn();
} catch (PDOException $e) {
    $ok = false;
}

if (!$ok) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'This impersonation session is invalid or has expired.';
    exit;
}

$tokenJson = json_encode($rawToken, JSON_UNESCAPED_SLASHES);
header('Content-Type: text/html; charset=utf-8');
echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Opening portal…</title></head>';
echo '<body><p>Opening read-only portal preview…</p>';
echo '<noscript><p>JavaScript is required to open the homeowner portal.</p></noscript>';
echo '<script>';
echo 'sessionStorage.setItem("portal_token", ' . $tokenJson . ');';
echo 'location.replace("/portal/");';
echo '</script></body></html>';
