<?php
declare(strict_types=1);

/**
 * Same-origin status probes for status.html.
 *
 * Returns HTTP reachability for the marketing host and one live tenant host.
 * This is not an SLA, not a 30-day uptime chart, and not a claim about
 * every microservice (database, email, PayMongo, etc.).
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'GET only']);
    exit;
}

$cacheFile = sys_get_temp_dir() . '/hoaph_status_probe.json';
$now = time();
if (is_file($cacheFile) && ($now - (int)filemtime($cacheFile)) < 30) {
    $cached = file_get_contents($cacheFile);
    if (is_string($cached) && $cached !== '') {
        echo $cached;
        exit;
    }
}

/**
 * @return array{ok: bool, http: int, ms: int}
 */
function hoaph_probe_url(string $url): array
{
    $started = microtime(true);
    $http = 0;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_NOBODY         => false,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 6,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 2,
            CURLOPT_USERAGENT      => 'HOAPH-status-probe',
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
    } else {
        $ctx = stream_context_create([
            'http' => ['method' => 'GET', 'timeout' => 6, 'ignore_errors' => true, 'header' => "User-Agent: HOAPH-status-probe\r\n"],
            'ssl'  => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $headers = @get_headers($url, true, $ctx);
        if (is_array($headers) && isset($headers[0]) && preg_match('/\s(\d{3})\s/', (string)$headers[0], $m)) {
            $http = (int)$m[1];
        }
    }
    $ms = (int)round((microtime(true) - $started) * 1000);
    return [
        'ok'   => $http >= 200 && $http < 400,
        'http' => $http,
        'ms'   => $ms,
    ];
}

$checks = [
    'marketing' => array_merge(
        ['label' => 'Marketing site (hoaph.site)', 'url' => 'https://hoaph.site/'],
        hoaph_probe_url('https://hoaph.site/')
    ),
    'tenant' => array_merge(
        ['label' => 'Tenant app (elizabeth.hoaph.site)', 'url' => 'https://elizabeth.hoaph.site/'],
        hoaph_probe_url('https://elizabeth.hoaph.site/')
    ),
];

$allOk = true;
foreach ($checks as $row) {
    if (empty($row['ok'])) {
        $allOk = false;
        break;
    }
}

$payload = json_encode([
    'ok'            => $allOk,
    'overall'       => $allOk ? 'operational' : 'degraded',
    'checked_at'    => gmdate('c'),
    'timezone'      => 'Asia/Manila',
    'note'          => 'Live HTTP probes of the public marketing host and one tenant host. Other rows on this page are not independently monitored.',
    'checks'        => $checks,
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

@file_put_contents($cacheFile, $payload);
echo $payload;
