<?php
declare(strict_types=1);
$slug = $argv[1] ?? 'demo';
$slugFs = str_replace('-', '_', $slug);
$cfg = require "/etc/hoaph-saas/tenants/hoaph_{$slugFs}.php";
$pdo = new PDO(
    "mysql:host=" . ($cfg['db_host'] ?? 'localhost') . ";dbname={$cfg['db_name']};charset=utf8mb4",
    $cfg['db_user'], $cfg['db_pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$max = (int)$pdo->query(
    "SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(invoice_number, '-', -1) AS UNSIGNED)), 0) FROM invoices"
)->fetchColumn();
echo "[{$slug}] max invoice number suffix = {$max}\n";
$pdo->prepare(
    "INSERT INTO settings (setting_key, setting_value) VALUES ('invoice_counter', ?)
     ON DUPLICATE KEY UPDATE setting_value = ?"
)->execute([(string)$max, (string)$max]);
echo "[{$slug}] invoice_counter seeded to {$max}\n";
