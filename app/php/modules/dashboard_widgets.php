<?php
declare(strict_types=1);

/**
 * Dashboard Designer — per-user widget layout persistence.
 *
 * The catalog of available widgets lives in the frontend (App.dashboardWidgets);
 * the server only persists chosen keys + sizes to keep schema stable.
 * Server validates: keys must match [a-z0-9_]+ and size must be a Bootstrap col.
 *
 * Endpoints:
 *   list_dashboard_widgets   (GET)        — server-known widget keys
 *   get_dashboard_layout     (GET)        — current user's layout
 *   save_dashboard_layout    (POST)       — replace user's layout
 *   reset_dashboard_layout   (POST)       — drop layout (revert to default)
 *
 * Permission key: 'dashboard' (anyone with dashboard access can customize their own).
 */

const DASHBOARD_MAX_WIDGETS = 24;
const DASHBOARD_VALID_SIZES = ['col-12', 'col-md-6', 'col-md-4', 'col-md-3', 'col-lg-4', 'col-lg-3'];
const DASHBOARD_KNOWN_WIDGETS = [
    'kpi_collections', 'kpi_arrears', 'kpi_occupancy', 'kpi_open_concerns',
    'recent_payments', 'recent_expenses', 'pending_approvals',
    'maintenance_open', 'gate_today', 'announcements_pinned',
    'overdue_summary', 'cashflow_chart', 'budget_vs_actual',
];

function _dashboard_validate_layout(array $layout): array
{
    if (count($layout) > DASHBOARD_MAX_WIDGETS) {
        throw new InvalidArgumentException('Too many widgets (max ' . DASHBOARD_MAX_WIDGETS . ').');
    }
    $clean = [];
    foreach ($layout as $w) {
        if (!is_array($w) || empty($w['key']) || !is_string($w['key'])) {
            throw new InvalidArgumentException('Widget missing key.');
        }
        $key = $w['key'];
        if (!preg_match('/^[a-z0-9_]{2,40}$/', $key)) {
            throw new InvalidArgumentException('Invalid widget key: ' . $key);
        }
        if (!in_array($key, DASHBOARD_KNOWN_WIDGETS, true)) {
            throw new InvalidArgumentException('Unknown widget key: ' . $key);
        }
        $size = (string)($w['size'] ?? 'col-md-6');
        if (!in_array($size, DASHBOARD_VALID_SIZES, true)) {
            $size = 'col-md-6';
        }
        $clean[] = ['key' => $key, 'size' => $size];
    }
    return $clean;
}

function handle_list_dashboard_widgets(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        throw new Exception('Permission denied.');
    }
    return [
        'status' => 'success',
        'data'   => [
            'widgets' => DASHBOARD_KNOWN_WIDGETS,
            'sizes'   => DASHBOARD_VALID_SIZES,
            'max'     => DASHBOARD_MAX_WIDGETS,
        ],
    ];
}

function handle_get_dashboard_layout(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        throw new Exception('Permission denied.');
    }
    $stmt = $pdo->prepare("SELECT layout_json, updated_at FROM user_dashboard_layouts WHERE user_id = ?");
    $stmt->execute([$user_id]);
    $row = $stmt->fetch();
    $layout = [];
    if ($row && !empty($row['layout_json'])) {
        $decoded = json_decode((string)$row['layout_json'], true);
        if (is_array($decoded)) {
            $layout = $decoded;
        }
    }
    return [
        'status' => 'success',
        'data'   => [
            'layout'     => $layout,
            'updated_at' => $row['updated_at'] ?? null,
        ],
    ];
}

function handle_save_dashboard_layout(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        throw new Exception('Permission denied.');
    }
    $layout = $data['layout'] ?? null;
    if (!is_array($layout)) {
        return ['status' => 'error', 'message' => 'layout array is required.'];
    }
    try {
        $clean = _dashboard_validate_layout($layout);
    } catch (InvalidArgumentException $e) {
        return ['status' => 'error', 'message' => $e->getMessage()];
    }

    $json = json_encode($clean, JSON_UNESCAPED_UNICODE);
    $pdo->prepare(
        "INSERT INTO user_dashboard_layouts (user_id, layout_json)
         VALUES (?, ?)
         ON DUPLICATE KEY UPDATE layout_json = VALUES(layout_json), updated_at = CURRENT_TIMESTAMP"
    )->execute([$user_id, $json]);

    log_action($pdo, $user_id, 'DASHBOARD_LAYOUT_SAVE', 'widgets=' . count($clean));
    return ['status' => 'success', 'message' => 'Layout saved.', 'data' => ['layout' => $clean]];
}

function handle_reset_dashboard_layout(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        throw new Exception('Permission denied.');
    }
    $pdo->prepare("DELETE FROM user_dashboard_layouts WHERE user_id = ?")->execute([$user_id]);
    log_action($pdo, $user_id, 'DASHBOARD_LAYOUT_RESET', '');
    return ['status' => 'success', 'message' => 'Layout reset to default.'];
}
