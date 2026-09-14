<?php
declare(strict_types=1);

/**
 * Same-origin public map endpoint for hoaph.site marketing.
 * The public demo product has been removed; this returns an empty lot set.
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=300');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

echo json_encode([
    'status' => 'success',
    'lots'   => new stdClass(),
]);
