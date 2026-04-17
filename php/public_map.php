<?php
declare(strict_types=1);

/**
 * Same-origin public map endpoint for hoaph.site marketing page.
 * Proxies map data from demo environments to avoid browser CORS issues.
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=300');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$upstreams = [
    'https://demo.hoaph.site/public-map.php',
    'https://nuvista-lipa-la-belle.hoaph.site/public-map.php',
];

$fetch_json = static function (string $url): ?array {
    $context = stream_context_create([
        'http' => [
            'method'  => 'GET',
            'timeout' => 6,
            'header'  => "Accept: application/json\r\nUser-Agent: HOAPH-PublicMap/1.0\r\n",
        ],
        'ssl' => [
            'verify_peer'      => true,
            'verify_peer_name' => true,
        ],
    ]);

    $raw = @file_get_contents($url, false, $context);
    if (!is_string($raw) || $raw === '') {
        return null;
    }

    $json = json_decode($raw, true);
    if (!is_array($json)) {
        return null;
    }

    return $json;
};

$fetch_local_map = static function (): ?array {
    try {
        require_once dirname(__DIR__) . '/app/php/database.php';
        require_once dirname(__DIR__) . '/app/php/modules/neighborhood_map.php';

        $pdo_connections = [];

        try {
            $pdo_connections[] = get_db_connection();
        } catch (\Throwable $ignore) {
        }

        $options = [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ];

        $candidate_dsns = [
            'mysql:host=localhost;dbname=nllbhoainc;charset=utf8mb4',
            'mysql:host=localhost;dbname=hoaph_demo_db;charset=utf8mb4',
        ];

        foreach ($candidate_dsns as $dsn) {
            try {
                $pdo_connections[] = new \PDO($dsn, 'root', '', $options);
            } catch (\Throwable $ignore) {
            }
        }

        foreach ($pdo_connections as $pdo) {
            $result = handle_get_map_data($pdo, [], 0, 'superadmin', true);
            if (($result['status'] ?? '') !== 'success' || !isset($result['data']) || !is_array($result['data'])) {
                continue;
            }

            if (count($result['data']) === 0) {
                continue;
            }

            return [
                'status' => 'success',
                'lots'   => $result['data'],
            ];
        }

        return null;
    } catch (\Throwable $e) {
        error_log('public_map local fallback failed: ' . $e->getMessage());
        return null;
    }
};

foreach ($upstreams as $url) {
    $payload = $fetch_json($url);
    if (is_array($payload) && ($payload['status'] ?? '') === 'success' && isset($payload['lots']) && is_array($payload['lots'])) {
        echo json_encode([
            'status' => 'success',
            'lots'   => $payload['lots'],
        ]);
        exit;
    }
}

$local_payload = $fetch_local_map();
if (is_array($local_payload) && ($local_payload['status'] ?? '') === 'success' && isset($local_payload['lots']) && is_array($local_payload['lots'])) {
    echo json_encode($local_payload);
    exit;
}

// Soft-fail: keep preview functional with empty dataset.
echo json_encode([
    'status' => 'success',
    'lots'   => new stdClass(),
]);
