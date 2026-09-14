<?php
declare(strict_types=1);

/**
 * Public map data endpoint — no authentication required.
 *
 * Returns lot status JSON for the marketing page map preview.
 * Only exposes lot_key → status (good/delinquent/on-terms/vacant) and concern count.
 * No homeowner names, PII, or financial data are included.
 *
 * Access: {slug}.hoaph.site/php/public_map_data.php
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=300');
header('Access-Control-Allow-Origin: https://hoaph.site');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

try {
    require_once __DIR__ . '/php/database.php';
    require_once __DIR__ . '/php/modules/neighborhood_map.php';

    $pdo = get_db_connection();
    $result = handle_get_map_data($pdo, [], 0, 'superadmin', true);

    if (($result['status'] ?? '') === 'success' && isset($result['data'])) {
        // Strip any PII — only expose lot_key, status, concerns count
        $safe_lots = [];
        foreach ($result['data'] as $key => $lot) {
            $safe_lots[(string)$key] = [
                'status'   => $lot['status']   ?? 'good',
                'concerns' => (int)($lot['concerns'] ?? 0),
            ];
        }
        echo json_encode(['status' => 'success', 'lots' => $safe_lots]);
    } else {
        echo json_encode(['status' => 'success', 'lots' => new stdClass()]);
    }
} catch (\Throwable $e) {
    error_log('public_map_data.php error: ' . $e->getMessage());
    echo json_encode(['status' => 'success', 'lots' => new stdClass()]);
}
