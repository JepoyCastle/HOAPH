<?php
declare(strict_types=1);

/**
 * Tenants module (legacy).
 *
 * CRUD for the legacy tenants table with property/owner joins.
 */

/**
 * Get tenants with property/owner info.
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_tenants(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $stmt = $pdo->query(
        "SELECT t.*, p.block, p.lot,
                CONCAT(o.last_name, ', ', o.first_name) AS owner_name
         FROM tenants t
         JOIN properties p ON t.property_id = p.id
         LEFT JOIN owners o ON p.owner_id = o.id
         ORDER BY t.id DESC"
    );
    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

/**
 * Save (insert/update) a tenant.
 *
 * @return array{status: string, message: string}
 */
function handle_save_tenant(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = $data['id'] ?? null;
    $params = [
        ':property_id' => (int)($data['property_id'] ?? 0),
        ':first_name'  => mb_strtoupper(trim($data['first_name'] ?? ''), 'UTF-8'),
        ':last_name'   => mb_strtoupper(trim($data['last_name'] ?? ''), 'UTF-8'),
        ':email'       => trim($data['email'] ?? '') ?: null,
        ':phone'       => trim($data['phone'] ?? '') ?: null,
        ':move_in_date' => $data['move_in_date'] ?? null,
        ':move_out_date'=> $data['move_out_date'] ?? null,
        ':status'      => $data['status'] ?? 'active',
    ];

    if ($id) {
        $params[':id'] = (int)$id;
        $pdo->prepare(
            "UPDATE tenants SET property_id=:property_id, first_name=:first_name, last_name=:last_name,
             email=:email, phone=:phone, move_in_date=:move_in_date, move_out_date=:move_out_date, status=:status
             WHERE id=:id"
        )->execute($params);
    } else {
        $pdo->prepare(
            "INSERT INTO tenants (property_id, first_name, last_name, email, phone, move_in_date, move_out_date, status)
             VALUES (:property_id, :first_name, :last_name, :email, :phone, :move_in_date, :move_out_date, :status)"
        )->execute($params);
    }

    log_action($pdo, $user_id, 'TENANT_SAVE', "Saved tenant: {$params[':last_name']}, {$params[':first_name']}");
    return ['status' => 'success', 'message' => 'Tenant saved.'];
}

/**
 * Delete a tenant.
 *
 * @return array{status: string, message: string}
 */
function handle_delete_tenant(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($data['id'] ?? 0);
    $pdo->prepare("DELETE FROM tenants WHERE id = ?")->execute([$id]);
    log_action($pdo, $user_id, 'TENANT_DELETE', "Deleted tenant ID: {$id}");
    return ['status' => 'success', 'message' => 'Tenant deleted.'];
}
