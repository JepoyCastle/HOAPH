<?php
declare(strict_types=1);

/**
 * Communications Module
 *
 * Handles: Message sync stub, admin replies, thread deletion.
 */

// ── Sync Communications (stub) ──────────────────────────────────────────────

function handle_sync_communications(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    // Google Sheets sync removed — messages now come directly via portal API
    return ['status' => 'success', 'message' => '0 new message(s) synced.', 'new_count' => 0];
}

// ── Reply Communication ─────────────────────────────────────────────────────

function handle_reply_communication(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $property_id = (int)($data['property_id'] ?? 0);
    $reply_message = trim($data['message'] ?? '');

    if (empty($reply_message) || $property_id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Property ID and message are required.'];
    }

    $officer_name = trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''));
    $sender_name = 'HOA Admin' . ($officer_name !== '' ? " - {$officer_name}" : '');

    $new_id = bin2hex(random_bytes(16));
    $stmt = $pdo->prepare(
        "INSERT INTO communications (sheet_id, property_id, sender, message, is_admin, is_read, created_at, synced_at)
         VALUES (?, ?, ?, ?, 1, 1, NOW(), NOW())"
    );
    $stmt->execute([$new_id, $property_id, $sender_name, $reply_message]);

    log_action(
        $pdo,
        $user_id,
        'COMM_REPLY',
        "Replied to property #{$property_id}: " . mb_substr($reply_message, 0, 100)
    );

    return ['status' => 'success', 'message' => 'Reply sent.'];
}

// ── Delete Communication Thread ─────────────────────────────────────────────

function handle_delete_communication_thread(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    if ($err = require_superadmin($role)) {
        return $err;
    }

    $property_id = (int)($data['property_id'] ?? 0);
    if ($property_id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid property ID.'];
    }

    $stmt = $pdo->prepare("DELETE FROM communications WHERE property_id = ?");
    $stmt->execute([$property_id]);
    $deleted = $stmt->rowCount();

    log_action(
        $pdo,
        $user_id,
        'COMM_DELETE_THREAD',
        "Deleted conversation thread for property #{$property_id} ({$deleted} messages)"
    );

    return ['status' => 'success', 'message' => "Thread deleted ({$deleted} messages)."];
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_get_communications(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    // Auto-cleanup old messages >7 days
    try {
        $pdo->exec("DELETE FROM communications WHERE created_at < DATE_SUB(NOW(), INTERVAL 7 DAY) AND LOWER(message) NOT LIKE '[auto-%' AND LOWER(message) NOT LIKE '[soa request%'");
    } catch (\Throwable $e) {}

    $property_id = isset($data['property_id']) ? (int)$data['property_id'] : null;
    $sql = "SELECT c.*, p.block, p.lot FROM communications c JOIN properties p ON c.property_id = p.id
            WHERE c.message NOT LIKE '[AUTO-%' AND c.message NOT LIKE '[SOA REQUEST%'";
    $params = [];
    if ($property_id) { $sql .= " AND c.property_id = ?"; $params[] = $property_id; }
    $sql .= " ORDER BY c.created_at DESC";
    $s = $pdo->prepare($sql); $s->execute($params);
    $msgs = $s->fetchAll(PDO::FETCH_ASSOC);

    $unread_count = (int)$pdo->query("SELECT COUNT(*) FROM communications WHERE is_admin=0 AND is_read=0")->fetchColumn();
    return ['status' => 'success', 'data' => $msgs, 'unread_count' => $unread_count];
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_mark_communication_read(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($data['id'] ?? 0);
    if (!$id) { return ['status' => 'error', 'message' => 'ID required.']; }
    $pdo->prepare("UPDATE communications SET is_read = 1 WHERE id = ?")->execute([$id]);
    return ['status' => 'success'];
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_mark_all_communications_read(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $pdo->exec("UPDATE communications SET is_read = 1 WHERE is_admin = 0 AND is_read = 0");
    return ['status' => 'success'];
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_get_notification_prefs(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $raw  = get_setting($pdo, "notif_prefs_{$user_id}");
    $prefs = $raw ? (json_decode($raw, true) ?: []) : [];
    return ['status' => 'success', 'data' => $prefs];
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_save_notification_prefs(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $allowed_keys = ['maintenance','fines','bookings','violations','messages','soa_reminders','arrears_unpaid','delinquent','car_stickers','payment_proofs','guard_incidents','guard_visitors','portal_registrations','announcements','gate_messages','collection_agents','property_transfers'];
    $prefs = [];
    foreach ($allowed_keys as $k) {
        if (array_key_exists($k, $data)) { $prefs[$k] = (bool)$data[$k]; }
    }
    $key = "notif_prefs_{$user_id}";
    $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=?")->execute([$key, json_encode($prefs), json_encode($prefs)]);
    return ['status' => 'success', 'message' => 'Notification preferences saved.'];
}
