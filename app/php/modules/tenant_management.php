<?php
declare(strict_types=1);

/**
 * Tenant Management module.
 *
 * Property-level tenant (renter) tracking using tenant_tracking table.
 */

/**
 * Get tenant records with property info.
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_tenant_records(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $propertyId = isset($data['property_id']) ? (int)$data['property_id'] : null;

    $sql = "SELECT tt.*, p.block, p.lot,
                   CONCAT(o.last_name, ', ', o.first_name) AS owner_name
            FROM tenant_tracking tt
            JOIN properties p ON tt.property_id = p.id
            LEFT JOIN owners o ON p.owner_id = o.id";
    $params = [];
    if ($propertyId) {
        $sql .= " WHERE tt.property_id = ?";
        $params[] = $propertyId;
    }
    $sql .= " ORDER BY tt.move_in_date DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

/**
 * Add a tenant tracking record.
 *
 * @return array{status: string, message: string, id?: int}
 */
function handle_add_tenant_record(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $propertyId = (int)($data['property_id'] ?? 0);
    if (!$propertyId) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Property ID is required.'];
    }

    $params = [
        ':property_id'  => $propertyId,
        ':tenant_name'  => mb_strtoupper(trim($data['tenant_name'] ?? ''), 'UTF-8'),
        ':contact_info' => trim($data['contact_info'] ?? '') ?: null,
        ':move_in_date' => $data['move_in_date'] ?? date('Y-m-d'),
        ':move_out_date'=> !empty($data['move_out_date']) ? $data['move_out_date'] : null,
        ':monthly_rent' => $data['monthly_rent'] ?? null,
        ':notes'        => trim($data['notes'] ?? '') ?: null,
        ':created_by'   => $user_id,
    ];

    $pdo->prepare(
        "INSERT INTO tenant_tracking (property_id, tenant_name, contact_info, move_in_date, move_out_date, monthly_rent, notes, created_by)
         VALUES (:property_id, :tenant_name, :contact_info, :move_in_date, :move_out_date, :monthly_rent, :notes, :created_by)"
    )->execute($params);

    $id = (int)$pdo->lastInsertId();
    log_property_event($pdo, $propertyId, 'TENANT_ADDED', "Tenant added: {$params[':tenant_name']}", $user_id, $id);
    log_action($pdo, $user_id, 'TENANT_RECORD_ADD', "Added tenant '{$params[':tenant_name']}' to property #{$propertyId}");

    return ['status' => 'success', 'message' => 'Tenant record added.', 'id' => $id];
}

/**
 * Delete a tenant tracking record (superadmin only).
 *
 * @return array{status: string, message: string}
 */
function handle_delete_tenant_record(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($err = require_superadmin($role)) {
        return $err;
    }

    $recId = (int)($data['id'] ?? 0);
    $pdo->prepare("DELETE FROM tenant_tracking WHERE id = ?")->execute([$recId]);
    log_action($pdo, $user_id, 'TENANT_RECORD_DELETE', "Deleted tenant tracking record #{$recId}");

    return ['status' => 'success', 'message' => 'Tenant record deleted.'];
}
