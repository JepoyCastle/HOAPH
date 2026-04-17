<?php
declare(strict_types=1);

/**
 * Payment Proofs module.
 *
 * Handles homeowner-submitted payment proof images:
 * listing, status update, and deletion.
 */

/**
 * Get all payment proofs with property/owner info.
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_payment_proofs(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $stmt = $pdo->query("
        SELECT pp.id, pp.property_id, pp.account_id, pp.amount,
               pp.reference_no, pp.payment_method, pp.notes,
               pp.image_path AS image_url, pp.status, pp.review_note,
               pp.submitted_at, pp.reviewed_at,
               CONCAT('Block ', p.block, ' · Lot ', p.lot) AS property_label,
               COALESCE(CONCAT(o.first_name, ' ', o.last_name), ha.username) AS owner_name,
               ha.username
        FROM payment_proofs pp
        LEFT JOIN properties p ON pp.property_id = p.id
        LEFT JOIN owners o ON p.owner_id = o.id
        LEFT JOIN homeowner_accounts ha ON pp.account_id = ha.id
        ORDER BY pp.submitted_at DESC
    ");

    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

/**
 * Update proof status (Pending/Verified/Rejected/Recorded).
 *
 * @return array{status: string, message: string}
 */
function handle_update_payment_proof(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $proofId   = (int)($data['proof_id'] ?? 0);
    $newStatus = $data['status'] ?? '';

    if ($proofId <= 0 || !in_array($newStatus, ['Pending', 'Verified', 'Rejected', 'Recorded'], true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid proof ID or status.'];
    }

    $reviewNote = trim($data['review_note'] ?? '');
    $pdo->prepare("UPDATE payment_proofs SET status = ?, review_note = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ?")
        ->execute([$newStatus, $reviewNote ?: null, $user_id, $proofId]);

    return ['status' => 'success', 'message' => "Payment proof updated to {$newStatus}."];
}

/**
 * Delete a payment proof and its uploaded image.
 *
 * @return array{status: string, message: string}
 */
function handle_delete_payment_proof(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($err = require_superadmin($role)) {
        return $err;
    }

    $proofId = (int)($data['proof_id'] ?? 0);
    if ($proofId <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid proof ID.'];
    }

    $stmt = $pdo->prepare("SELECT id, image_path FROM payment_proofs WHERE id = ?");
    $stmt->execute([$proofId]);
    $proof = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$proof) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Payment proof not found.'];
    }

    // Delete uploaded image file
    if (!empty($proof['image_path'])) {
        delete_uploaded_file($proof['image_path']);
    }

    $pdo->prepare("DELETE FROM payment_proofs WHERE id = ?")->execute([$proofId]);
    log_action($pdo, $user_id, 'PAYMENT_PROOF_DELETE', "Deleted payment proof #{$proofId}");

    return ['status' => 'success', 'message' => 'Payment proof deleted.'];
}
