<?php
declare(strict_types=1);

/**
 * Backup & Export Module
 *
 * Handles: Database backup creation, listing, deletion, and CSV table export.
 * All operations are superadmin-only.
 */

// ── Create Backup ────────────────────────────────────────────────────────────

function handle_create_backup(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    if ($err = require_superadmin($role)) {
        return $err;
    }

    $backup_dir = dirname(__DIR__, 2) . '/uploads/backups';
    if (!is_dir($backup_dir)) {
        mkdir($backup_dir, 0750, true);
    }
    if (!file_exists($backup_dir . '/.htaccess')) {
        file_put_contents($backup_dir . '/.htaccess', "Deny from all\n");
    }

    $db_conf = require dirname(__DIR__) . '/config.php';
    $db_name = $db_conf['db_name'] ?? 'hoaph';
    $db_user = $db_conf['db_user'] ?? 'root';
    $db_pass = $db_conf['db_pass'] ?? '';
    $db_host = $db_conf['db_host'] ?? 'localhost';

    $ts = date('Y-m-d_His');
    $filename = "backup_{$db_name}_{$ts}.sql.gz";
    $filepath = $backup_dir . '/' . $filename;

    $pass_arg = $db_pass !== '' ? '--password=' . escapeshellarg($db_pass) : '';
    $cmd = sprintf(
        'mysqldump -h %s -u %s %s --single-transaction --routines --triggers --events %s | gzip > %s 2>&1',
        escapeshellarg($db_host),
        escapeshellarg($db_user),
        $pass_arg,
        escapeshellarg($db_name),
        escapeshellarg($filepath)
    );

    exec($cmd, $output, $returnCode);

    if ($returnCode === 0 && file_exists($filepath) && filesize($filepath) > 0) {
        log_action($pdo, $user_id, 'BACKUP_CREATE', "Database backup created: {$filename}");
        return ['status' => 'success', 'message' => 'Backup created.', 'file' => $filename];
    }

    @unlink($filepath);
    return ['status' => 'error', 'message' => 'Backup failed. Check server permissions.'];
}

// ── List Backups ─────────────────────────────────────────────────────────────

function handle_list_backups(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    if ($err = require_superadmin($role)) {
        return $err;
    }

    $backup_dir = dirname(__DIR__, 2) . '/uploads/backups';
    $backups = [];

    if (is_dir($backup_dir)) {
        $files = glob($backup_dir . '/backup_*.sql*');
        if ($files === false) {
            $files = [];
        }
        foreach ($files as $f) {
            $sz = filesize($f);
            $backups[] = [
                'name'       => basename($f),
                'size'       => $sz,
                'size_human' => $sz > 1048576
                    ? round($sz / 1048576, 1) . ' MB'
                    : round($sz / 1024, 1) . ' KB',
                'created'    => date('Y-m-d H:i:s', filemtime($f)),
            ];
        }
        usort($backups, fn($a, $b) => strcmp($b['created'], $a['created']));
    }

    return ['status' => 'success', 'backups' => $backups];
}

// ── Delete Backup ────────────────────────────────────────────────────────────

function handle_delete_backup(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    if ($err = require_superadmin($role)) {
        return $err;
    }

    $file = basename($data['file'] ?? '');
    if (!preg_match('/^backup_[a-zA-Z0-9_\-]+\.sql(\.gz)?$/', $file)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid filename.'];
    }

    $path = dirname(__DIR__, 2) . '/uploads/backups/' . $file;
    if (!file_exists($path)) {
        return ['status' => 'error', 'message' => 'File not found.'];
    }

    unlink($path);
    log_action($pdo, $user_id, 'BACKUP_DELETE', "Deleted backup: {$file}");
    return ['status' => 'success', 'message' => 'Backup deleted.'];
}

function handle_download_backup(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    if ($err = require_superadmin($role)) {
        return $err;
    }

    $file = basename((string)($_GET['file'] ?? $data['file'] ?? ''));
    if (!preg_match('/^backup_[a-zA-Z0-9_\-]+\.sql(\.gz)?$/', $file)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid filename.'];
    }

    $path = dirname(__DIR__, 2) . '/uploads/backups/' . $file;
    if (!is_file($path)) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'File not found.'];
    }

    log_action($pdo, $user_id, 'BACKUP_DOWNLOAD', "Downloaded backup: {$file}");
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $file . '"');
    header('Content-Length: ' . (string)filesize($path));
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    exit;
}

// ── Export Table CSV ─────────────────────────────────────────────────────────

function handle_export_table_csv(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    if ($err = require_superadmin($role)) {
        return $err;
    }

    $table = $_GET['table'] ?? '';
    $allowed_tables = [
        'properties', 'owners', 'payments', 'expenses', 'budget_items',
        'arrears', 'violations', 'announcements', 'events', 'inventory',
        'bookings', 'maintenance_requests', 'bond_payments', 'car_stickers',
        'homeowner_accounts',
    ];

    if (!in_array($table, $allowed_tables, true)) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Invalid table.']);
        exit;
    }

    $stmt = $pdo->query("SELECT * FROM `{$table}`");
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $table . '_export_' . date('Ymd') . '.csv"');

    // CSV/formula-injection guard: prefix cells that begin with a spreadsheet
    // formula trigger (= + - @) or a leading tab/CR with an apostrophe so
    // Excel/LibreOffice treat them as text, not live formulas/DDE.
    $csv_neutralize = static function ($v) {
        if (!is_string($v)) {
            return $v;
        }
        if (preg_match('/^[=+\-@\t\r]/', $v)) {
            return "'" . $v;
        }
        return $v;
    };

    $out = fopen('php://output', 'w');
    if (!empty($rows)) {
        fputcsv($out, array_map($csv_neutralize, array_keys($rows[0])));
        foreach ($rows as $row) {
            fputcsv($out, array_map($csv_neutralize, $row));
        }
    }
    fclose($out);

    log_action($pdo, $user_id, 'CSV_EXPORT', "Exported table: {$table} (" . count($rows) . ' rows)');
    exit;
}
