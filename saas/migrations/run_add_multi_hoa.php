<?php
/**
 * Migration: Multi-HOA support
 * Adds parent_tenant_id + is_child_hoa to saas_tenants
 * Adds max_linked_hoas to saas_subscriptions
 */
declare(strict_types=1);

$cfg = require '/etc/hoaph-saas/config.php';
$pdo = new PDO(
    sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4',
        $cfg['db_host'] ?? 'localhost',
        $cfg['db_name'] ?? 'hoaph_saas_db'),
    $cfg['db_user'],
    $cfg['db_pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

function columnExists(PDO $pdo, string $table, string $column): bool {
    $s = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
    $s->execute([$table, $column]);
    return (bool) $s->fetchColumn();
}

function indexExists(PDO $pdo, string $table, string $index): bool {
    $s = $pdo->prepare("SELECT COUNT(*) FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?");
    $s->execute([$table, $index]);
    return (bool) $s->fetchColumn();
}

$applied = [];

// saas_tenants: parent_tenant_id
if (!columnExists($pdo, 'saas_tenants', 'parent_tenant_id')) {
    $pdo->exec("ALTER TABLE saas_tenants
        ADD COLUMN parent_tenant_id INT NULL DEFAULT NULL
        COMMENT 'Enterprise parent tenant ID; NULL = top-level account'");
    $applied[] = 'saas_tenants.parent_tenant_id added';
} else {
    $applied[] = 'saas_tenants.parent_tenant_id already exists (skip)';
}

// saas_tenants: is_child_hoa
if (!columnExists($pdo, 'saas_tenants', 'is_child_hoa')) {
    $pdo->exec("ALTER TABLE saas_tenants
        ADD COLUMN is_child_hoa TINYINT(1) NOT NULL DEFAULT 0
        COMMENT '1 = provisioned as a linked HOA under a parent Enterprise account'");
    $applied[] = 'saas_tenants.is_child_hoa added';
} else {
    $applied[] = 'saas_tenants.is_child_hoa already exists (skip)';
}

// Index on parent_tenant_id
if (!indexExists($pdo, 'saas_tenants', 'idx_tenant_parent')) {
    $pdo->exec("ALTER TABLE saas_tenants ADD INDEX idx_tenant_parent (parent_tenant_id)");
    $applied[] = 'idx_tenant_parent index added';
} else {
    $applied[] = 'idx_tenant_parent already exists (skip)';
}

// saas_subscriptions: max_linked_hoas
if (!columnExists($pdo, 'saas_subscriptions', 'max_linked_hoas')) {
    $pdo->exec("ALTER TABLE saas_subscriptions
        ADD COLUMN max_linked_hoas TINYINT NOT NULL DEFAULT 0
        COMMENT '0 = single HOA; Enterprise gets up to 5'");
    $applied[] = 'saas_subscriptions.max_linked_hoas added';
} else {
    $applied[] = 'saas_subscriptions.max_linked_hoas already exists (skip)';
}

echo "Migration complete:\n";
foreach ($applied as $msg) echo "  - $msg\n";
