<?php
declare(strict_types=1);

/**
 * Shared helper functions used across multiple modules.
 *
 * Loaded early by api.php — available to all module handlers.
 */

// ═══════════════════════════════════════════════════════════════════════════
// PERMISSION GATES
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Gate that returns an error response if the current user is not superadmin.
 *
 * Usage: if ($err = require_superadmin($role)) return $err;
 *
 * @return array{status: string, message: string}|null  Error array or null if allowed
 */
if (!function_exists('require_superadmin')) {
    function require_superadmin(string $role): ?array {
        if ($role !== 'superadmin') {
            http_response_code(403);
            return ['status' => 'error', 'message' => 'Only superadmin can perform this action.'];
        }
        return null;
    }
}

/**
 * Gate that returns an error response if the role is not in the allowed list.
 *
 * Usage: if ($err = require_role($role, ['admin', 'superadmin'])) return $err;
 *
 * @param list<string> $allowed
 * @return array{status: string, message: string}|null
 */
if (!function_exists('require_role')) {
    function require_role(string $role, array $allowed): ?array {
        if (!in_array($role, $allowed, true)) {
            http_response_code(403);
            return ['status' => 'error', 'message' => 'Insufficient permissions.'];
        }
        return null;
    }
}

// ═══════════════════════════════════════════════════════════════════════════
// SESSION EPOCH (force-logout support)
// ═══════════════════════════════════════════════════════════════════════════
//
// Each user carries an integer session_epoch. On login the current epoch is
// stamped into the PHP session; a superadmin "force logout" bumps the DB epoch.
// api.php compares the two on every request and ends any session whose stamped
// epoch is stale. All helpers fail open — a missing column or DB error must
// never lock out a legitimate user.

if (!function_exists('ensure_session_epoch_column')) {
    /**
     * Confirm users.session_epoch exists (migration 042). Does not ALTER at runtime
     * so tenant DB users can drop DDL privileges.
     */
    function ensure_session_epoch_column(PDO $pdo): void {
        static $ok = null;
        if ($ok === true) {
            return;
        }
        try {
            $col = $pdo->query("SHOW COLUMNS FROM users LIKE 'session_epoch'")->fetch();
            if (!$col) {
                $ok = false;
                error_log('users.session_epoch missing — apply migrations/042_runtime_ddl_tables.sql');
                return;
            }
            $ok = true;
        } catch (\Throwable $e) {
            $ok = false;
            error_log('ensure_session_epoch_column: ' . $e->getMessage());
        }
    }
}

if (!function_exists('get_user_session_epoch')) {
    /**
     * Return a user's current session_epoch (0 if the column does not yet exist).
     */
    function get_user_session_epoch(PDO $pdo, int $user_id): int {
        try {
            $stmt = $pdo->prepare("SELECT session_epoch FROM users WHERE id = ?");
            $stmt->execute([$user_id]);
            $val = $stmt->fetchColumn();
            return $val === false ? 0 : (int)$val;
        } catch (\Throwable $e) {
            return 0; // column not present yet — treat as no forced logout
        }
    }
}

if (!function_exists('stamp_session_epoch')) {
    /**
     * Stamp the current user's session_epoch into the PHP session at login.
     */
    function stamp_session_epoch(PDO $pdo, int $user_id): void {
        $_SESSION['session_epoch'] = get_user_session_epoch($pdo, $user_id);
    }
}

// ═══════════════════════════════════════════════════════════════════════════
// PROPERTY LOOKUPS
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Fetch a single property row with owner info (lightweight).
 *
 * Returns block, lot, owner first/last name, email, phone, and all
 * property columns. Does NOT handle consolidated-lot redirection or
 * pasalo name override — use get_property_by_id() from database.php
 * for those scenarios.
 *
 * @return array<string, mixed>|null  Row or null if not found
 */
if (!function_exists('fetch_property_row')) {
    function fetch_property_row(PDO $pdo, int $property_id): ?array {
        if ($property_id <= 0) {
            return null;
        }
        $stmt = $pdo->prepare(
            "SELECT p.*, o.first_name AS owner_first_name, o.last_name AS owner_last_name,
                    o.email AS owner_email, o.phone AS owner_phone
             FROM properties p
             LEFT JOIN owners o ON p.owner_id = o.id
             WHERE p.id = ?"
        );
        $stmt->execute([$property_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }
}

/**
 * Resolve a property ID from block + lot numbers.
 *
 * @return int|null  Property ID or null if not found
 */
if (!function_exists('resolve_property_id')) {
    function resolve_property_id(PDO $pdo, int $block, int $lot): ?int {
        $stmt = $pdo->prepare("SELECT id FROM properties WHERE block = ? AND lot = ? LIMIT 1");
        $stmt->execute([$block, $lot]);
        $id = $stmt->fetchColumn();
        return $id !== false ? (int)$id : null;
    }
}

/**
 * Format a block/lot pair as a human-readable label.
 */
if (!function_exists('format_block_lot')) {
    function format_block_lot(int|string $block, int|string $lot): string {
        return "Blk {$block} Lot {$lot}";
    }
}

// ═══════════════════════════════════════════════════════════════════════════
// FILE UPLOADS
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Validate and move an uploaded file.
 *
 * Checks MIME type against an allowed list, enforces optional max size,
 * creates the destination directory if needed, and moves the file with
 * a unique timestamped filename.
 *
 * @param string        $field_name    Key in $_FILES (e.g. 'photo', 'document_file')
 * @param list<string>  $allowed_mimes MIME types (e.g. ['image/jpeg', 'image/png'])
 * @param string        $dest_subdir   Relative path from uploads root (e.g. 'violations')
 * @param string        $prefix        Filename prefix (e.g. 'violation_', 'avatar_')
 * @param int|null      $max_bytes     Max file size in bytes (null = no limit)
 * @return array{status: string, path?: string, filename?: string, original?: string, message?: string}
 */
if (!function_exists('validate_and_upload_file')) {
    function validate_and_upload_file(
        string $field_name,
        array $allowed_mimes,
        string $dest_subdir,
        string $prefix = '',
        ?int $max_bytes = null
    ): array {
    if (!isset($_FILES[$field_name]) || $_FILES[$field_name]['error'] !== UPLOAD_ERR_OK) {
        $code = $_FILES[$field_name]['error'] ?? UPLOAD_ERR_NO_FILE;
        $msg = match ($code) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'File exceeds maximum upload size.',
            UPLOAD_ERR_NO_FILE                        => 'No file was uploaded.',
            default                                   => 'File upload failed.',
        };
        return ['status' => 'error', 'message' => $msg];
    }

    $tmpPath = $_FILES[$field_name]['tmp_name'];

    // MIME validation via finfo (not user-supplied Content-Type)
    $finfo = new \finfo(FILEINFO_MIME_TYPE);
    $mime  = $finfo->file($tmpPath);
    if (!in_array($mime, $allowed_mimes, true)) {
        return ['status' => 'error', 'message' => 'Invalid file type.'];
    }

    // Size check
    if ($max_bytes !== null && $_FILES[$field_name]['size'] > $max_bytes) {
        $maxMb = round($max_bytes / 1_048_576, 1);
        return ['status' => 'error', 'message' => "File exceeds maximum size of {$maxMb} MB."];
    }

    // Build safe filename
    $originalFilename = basename($_FILES[$field_name]['name']);
    $ext              = strtolower(pathinfo($originalFilename, PATHINFO_EXTENSION));
    $safeFilename     = $prefix . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;

    // Ensure destination directory exists
    $uploadRoot = defined('TENANT_UPLOADS_DIR')
        ? rtrim(TENANT_UPLOADS_DIR, '/\\')
        : rtrim(__DIR__ . '/../../uploads', '/\\');
    $destDir = $uploadRoot . '/' . trim($dest_subdir, '/\\');
    if (!is_dir($destDir)) {
        mkdir($destDir, 0755, true);
    }

    // Move file
    $destPath = $destDir . '/' . $safeFilename;
    if (!move_uploaded_file($tmpPath, $destPath)) {
        return ['status' => 'error', 'message' => 'Failed to save uploaded file.'];
    }

    // Return relative path for DB storage
    $relativePath = 'uploads/' . trim($dest_subdir, '/\\') . '/' . $safeFilename;

    return [
        'status'   => 'success',
        'path'     => $relativePath,
        'filename' => $safeFilename,
        'original' => $originalFilename,
    ];
    }
} // end validate_and_upload_file

if (!function_exists('allowed_image_mimes')) {
    function allowed_image_mimes(): array {
        return ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    }
}

if (!function_exists('allowed_document_mimes')) {
    function allowed_document_mimes(): array {
    return [
        'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'text/csv',
        'text/plain',
        'image/jpeg',
        'image/png',
    ];
    }
} // end allowed_document_mimes

if (!function_exists('delete_uploaded_file')) {
    function delete_uploaded_file(string $relative_path): bool {
    if (empty($relative_path)) {
        return false;
    }
    $uploadRoot = defined('TENANT_UPLOADS_DIR')
        ? rtrim(TENANT_UPLOADS_DIR, '/\\')
        : rtrim(__DIR__ . '/../../uploads', '/\\');

    // Strip leading 'uploads/' from relative_path since upload root already points there
    $stripped = preg_replace('#^uploads[/\\\\]#', '', $relative_path);
    $fullPath = $uploadRoot . '/' . $stripped;

    if (file_exists($fullPath)) {
        return @unlink($fullPath);
    }
    return false;
    }
} // end delete_uploaded_file

// ═══════════════════════════════════════════════════════════════════════════
// BULK OPERATIONS
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Perform a bulk UPDATE on a table with field-whitelist validation.
 *
 * @param string        $table          Table name (must be a-z, underscores only)
 * @param list<int>     $ids            Row IDs to update
 * @param string        $field          Column name to update
 * @param mixed         $value          New value
 * @param list<string>  $allowed_fields Whitelist of allowed column names
 * @return array{status: string, message: string, count?: int}
 */
if (!function_exists('bulk_update_by_ids')) {
    function bulk_update_by_ids(
        PDO $pdo,
        string $table,
        array $ids,
        string $field,
        mixed $value,
        array $allowed_fields
    ): array {
        if (empty($ids)) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'No IDs provided for bulk update.'];
        }
        if (!in_array($field, $allowed_fields, true)) {
            http_response_code(400);
            return ['status' => 'error', 'message' => "Field '{$field}' is not allowed for bulk update."];
        }
        // Validate table name to prevent injection (only alphanumeric + underscores)
        if (!preg_match('/^[a-z_]+$/i', $table)) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Invalid table name.'];
        }

        $intIds       = array_map('intval', $ids);
        $placeholders = implode(',', array_fill(0, count($intIds), '?'));
        $sql          = "UPDATE `{$table}` SET `{$field}` = ? WHERE id IN ({$placeholders})";

        $pdo->prepare($sql)->execute(array_merge([$value], $intIds));

        $count = count($intIds);
        return ['status' => 'success', 'message' => "{$count} record(s) updated.", 'count' => $count];
    }
} // end bulk_update_by_ids

// ═══════════════════════════════════════════════════════════════════════════
// POST-PAYMENT AUTOMATION
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Run post-payment automation for a property.
 *
 * Recalculates arrear statuses and syncs if needed.
 * Called after payment create/update/delete operations.
 */
if (!function_exists('run_post_payment_automation')) {
    function run_post_payment_automation(PDO $pdo, int $property_id, int $user_id, string $trigger): void {
        try {
            // Sync arrear statuses based on current balance
            if (function_exists('sync_arrear_statuses')) {
                sync_arrear_statuses($pdo, $property_id);
            }
        } catch (\Throwable $e) {
            error_log("post_payment_automation ({$trigger}) failed for property {$property_id}: " . $e->getMessage());
        }
    }
}

/**
 * Record a voided/skipped OR or AR number in the BIR audit trail (L5 fix).
 *
 * Silently no-ops if the voided_or_numbers table doesn't exist yet (pre-migration).
 *
 * @param string $or_number  The OR/AR number being voided (e.g. "OR-2026-00123").
 * @param int    $payment_id Original payments.id.
 * @param int    $voided_by  User ID performing the void/delete.
 * @param string $reason     Short reason code ('payment_deleted', 'payment_voided', etc.).
 */
function log_voided_or_number(
    PDO $pdo,
    string $or_number,
    int $payment_id,
    int $voided_by,
    string $reason = 'payment_deleted'
): void {
    if (empty($or_number)) {
        return;
    }

    // Derive prefix: everything before the first digit run (e.g. "OR-2026-00123" → "OR").
    $prefix = preg_replace('/[\d\-]+$/', '', $or_number);
    $prefix = trim($prefix, '- ');
    if ($prefix === '') {
        $prefix = str_contains(strtoupper($or_number), 'AR') ? 'AR' : 'OR';
    }

    try {
        $pdo->prepare(
            "INSERT INTO voided_or_numbers (prefix, or_number, reason, payment_id, voided_by)
             VALUES (?, ?, ?, ?, ?)"
        )->execute([substr($prefix, 0, 20), substr($or_number, 0, 50), substr($reason, 0, 100), $payment_id, $voided_by]);
    } catch (\Throwable $e) {
        // Table may not exist on older tenants; never block the delete.
        error_log('[log_voided_or_number] ' . $e->getMessage());
    }
}

// ═══════════════════════════════════════════════════════════════════════════
// LAZY LIBRARY LOADERS
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Load TCPDF only when a PDF is actually generated.
 */
function ensure_tcpdf(): bool {
    if (class_exists('TCPDF', false)) {
        return true;
    }
    $root = dirname(__DIR__);
    $cfg  = $root . '/tcpdf/config/tcpdf_config.php';
    $lib  = $root . '/tcpdf/tcpdf.php';
    if (is_file($cfg)) {
        require_once $cfg;
    }
    if (!is_file($lib)) {
        return false;
    }
    require_once $lib;
    return class_exists('TCPDF', false);
}

/**
 * Load PHPMailer only when mail is actually sent.
 */
function ensure_phpmailer(): bool {
    if (class_exists(\PHPMailer\PHPMailer\PHPMailer::class, false)) {
        return true;
    }
    $dir = dirname(__DIR__) . '/PHPMailer';
    $ex  = $dir . '/Exception.php';
    $pm  = $dir . '/PHPMailer.php';
    $sm  = $dir . '/SMTP.php';
    if (!is_file($ex) || !is_file($pm) || !is_file($sm)) {
        return false;
    }
    require_once $ex;
    require_once $pm;
    require_once $sm;
    return class_exists(\PHPMailer\PHPMailer\PHPMailer::class, false);
}

/**
 * Public origin of the current tenant host (officer/portal/guard).
 */
function tenant_public_origin(): string {
    $https  = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $scheme = $https ? 'https' : 'http';
    $host   = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? '')));
    if ($host === '') {
        $host = 'localhost';
    }
    return $scheme . '://' . $host;
}

/**
 * Homeowner portal URL for the current tenant. Never falls back to another HOA.
 */
function tenant_portal_url(?PDO $pdo = null): string {
    if ($pdo instanceof PDO && function_exists('get_setting')) {
        $stored = get_setting($pdo, 'portal_url');
        if (is_string($stored) && $stored !== '' && !str_contains(strtolower($stored), 'nllbhoainc.site')) {
            return rtrim($stored, '/') . '/';
        }
    }
    return rtrim(tenant_public_origin(), '/') . '/portal/';
}

/**
 * Allowlist sanitizer for officer-authored rich HTML (announcements, letters).
 * Strips scripts/event handlers/javascript: URLs. Display path also uses DOMPurify.
 */
function hoa_sanitize_rich_html(string $html): string
{
    $html = trim($html);
    if ($html === '') {
        return '';
    }
    if (strlen($html) > 100000) {
        $html = substr($html, 0, 100000);
    }

    $allowed = '<p><br><strong><b><em><i><u><s><ul><ol><li><a><img><h1><h2><h3><h4><h5><h6>'
        . '<table><thead><tbody><tr><td><th><span><div><blockquote><hr><sub><sup>';
    $html = strip_tags($html, $allowed);
    $html = preg_replace('/\son[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html) ?? $html;
    $html = preg_replace(
        '/\s(href|src|xlink:href)\s*=\s*(["\'])\s*(javascript|vbscript|data):/i',
        ' $1=$2#blocked:',
        $html
    ) ?? $html;
    return $html;
}

/**
 * Days since the password was set. A null password_changed_at means the
 * password was set when the account was created (created_at), not "999 days".
 * Unknown timestamps do not nag a brand-new account.
 */
function officer_password_age_days(mixed $changedAt, mixed $createdAt = null): int
{
    $stamp = (is_string($changedAt) && $changedAt !== '') ? $changedAt
        : ((is_string($createdAt) && $createdAt !== '') ? $createdAt : '');
    if ($stamp === '') {
        return 0;
    }
    $ts = strtotime($stamp);
    if ($ts === false) {
        return 0;
    }
    $days = (int) floor((time() - $ts) / 86400);
    return $days > 0 ? $days : 0;
}

// -- Announcement drafts (migration 050) ------------------------------------------------------
// Shared here, not in modules/announcements.php, because the homeowner portal and the dashboard
// must hide drafts too and they do not load that module.
/**
 * Does announcements.is_draft exist on this database? (Migration 050; the app user has no DDL rights.)
 * Asked every time (one cheap information_schema lookup) so applying or rolling back the migration takes effect
 * at once. If the check itself fails the answer is "yes" (fail closed, see the catch below).
 */
if (!function_exists('announcements_drafts_available')) {
function announcements_drafts_available(PDO $pdo): bool
{
    try {
        $st = $pdo->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'announcements' AND COLUMN_NAME = 'is_draft'"
        );
        return $st !== false && (int) $st->fetchColumn() > 0;
    } catch (\Throwable $e) {
        // Cannot tell. Assume the column is there: the worst outcome is a loud SQL error on a pre-migration
        // database, never a draft shown to homeowners or a "draft" that quietly goes out as published.
        return true;
    }
}
}

/**
 * SQL fragment that keeps drafts out of anything homeowners or the dashboard can see.
 * Empty when the column does not exist (then no draft can exist either).
 *
 * @param string $alias table alias, or '' for none
 */
if (!function_exists('announcements_published_only_sql')) {
function announcements_published_only_sql(PDO $pdo, string $alias = ''): string
{
    if (!announcements_drafts_available($pdo)) {
        return '';
    }
    $col = ($alias !== '' ? $alias . '.' : '') . 'is_draft';
    return " AND COALESCE({$col}, 0) = 0";
}
}
