<?php
declare(strict_types=1);

/**
 * Approval Inbox Module — G7 (cross-module)
 *
 * Single read-only endpoint that aggregates every "pending officer action"
 * across modules into a unified queue. Approve/reject still happens via the
 * source module's existing handler — this is a *router* page, not a new
 * approval engine.
 *
 * Aggregated sources (each is opt-in: missing tables are silently skipped):
 *   • discount_applications  WHERE status = 'pending_approval'
 *   • gate_passes            WHERE status = 'pending'
 *   • construction_permits   WHERE status IN ('awaiting_docs','awaiting_payment')
 *
 * Each row is returned with a normalized envelope so the frontend can render
 * one table:
 *   { type, id, summary, requestor, requested_at, route, route_id,
 *     amount?, severity }
 *
 * Permissions: 'approval_inbox' (mapped to admin-equivalent role template).
 *
 * Multi-tenant safe: all queries against $pdo only.
 */

function handle_get_approval_inbox(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        throw new Exception('Permission denied.');
    }

    $type   = isset($data['type']) ? (string)$data['type'] : 'all';
    $allowed= ['all', 'discount', 'gate_pass', 'permit'];
    if (!in_array($type, $allowed, true)) {
        $type = 'all';
    }

    $limit = (int)($data['limit'] ?? 100);
    if ($limit < 1)   { $limit = 1; }
    if ($limit > 500) { $limit = 500; }

    $rows   = [];
    $counts = ['discount' => 0, 'gate_pass' => 0, 'permit' => 0];

    // ── Discount applications ────────────────────────────────────────────
    if ($type === 'all' || $type === 'discount') {
        try {
            $sql = "SELECT da.id, da.discount_amount, da.notes, da.created_at,
                           dr.name AS rule_name, dr.code AS rule_code,
                           p.id AS payment_id,
                           pr.id AS property_id, pr.block, pr.lot,
                           CONCAT(COALESCE(o.first_name,''),' ',COALESCE(o.last_name,'')) AS owner_name,
                           u.username AS requested_by
                    FROM discount_applications da
                    LEFT JOIN discount_rules  dr ON dr.id = da.discount_rule_id
                    LEFT JOIN payments        p  ON p.id  = da.payment_id
                    LEFT JOIN properties      pr ON pr.id = da.property_id
                    LEFT JOIN owners          o  ON o.id  = pr.owner_id
                    LEFT JOIN users           u  ON u.id  = da.applied_by
                    WHERE da.status = 'pending_approval'
                    ORDER BY da.created_at DESC
                    LIMIT ?";
            $stmt = $pdo->prepare($sql);
            $stmt->bindValue(1, $limit, PDO::PARAM_INT);
            $stmt->execute();
            foreach ($stmt->fetchAll() as $r) {
                $rows[] = [
                    'type'         => 'discount',
                    'id'           => (int)$r['id'],
                    'summary'      => sprintf(
                        'Discount %s — Blk %s Lot %s%s',
                        (string)($r['rule_code'] ?: $r['rule_name'] ?: 'rule'),
                        (string)($r['block'] ?? '?'),
                        (string)($r['lot']   ?? '?'),
                        $r['payment_id'] ? ' (Payment #' . (int)$r['payment_id'] . ')' : ''
                    ),
                    'requestor'    => trim((string)$r['requested_by']) ?: 'system',
                    'requested_at' => (string)$r['created_at'],
                    'amount'       => isset($r['discount_amount']) ? (string)$r['discount_amount'] : null,
                    'route'        => 'payments',
                    'route_id'     => $r['payment_id'] ? (int)$r['payment_id'] : null,
                    'severity'     => 'normal',
                    'owner_name'   => trim((string)$r['owner_name']),
                    'property_id'  => $r['property_id'] ? (int)$r['property_id'] : null,
                ];
                $counts['discount']++;
            }
        } catch (PDOException $e) {
            // Table absent on this tenant — skip.
        }
    }

    // ── Gate passes pending approval ─────────────────────────────────────
    if ($type === 'all' || $type === 'gate_pass') {
        try {
            $sql = "SELECT gp.id, gp.pass_code, gp.purpose, gp.requested_at,
                           gp.valid_from, gp.valid_until,
                           pr.id AS property_id, pr.block, pr.lot,
                           u.username AS requested_by
                    FROM gate_passes gp
                    LEFT JOIN properties pr ON pr.id = gp.property_id
                    LEFT JOIN users      u  ON u.id  = gp.requested_by
                    WHERE gp.status = 'pending'
                    ORDER BY gp.requested_at DESC
                    LIMIT ?";
            $stmt = $pdo->prepare($sql);
            $stmt->bindValue(1, $limit, PDO::PARAM_INT);
            $stmt->execute();
            foreach ($stmt->fetchAll() as $r) {
                $rows[] = [
                    'type'         => 'gate_pass',
                    'id'           => (int)$r['id'],
                    'summary'      => sprintf(
                        'Gate Pass %s — %s (Blk %s Lot %s)',
                        (string)($r['pass_code'] ?? '?'),
                        (string)($r['purpose']   ?? 'visit'),
                        (string)($r['block']     ?? '?'),
                        (string)($r['lot']       ?? '?')
                    ),
                    'requestor'    => trim((string)$r['requested_by']) ?: 'portal',
                    'requested_at' => (string)$r['requested_at'],
                    'amount'       => null,
                    'route'        => 'gate_passes',
                    'route_id'     => (int)$r['id'],
                    'severity'     => 'normal',
                    'property_id'  => $r['property_id'] ? (int)$r['property_id'] : null,
                ];
                $counts['gate_pass']++;
            }
        } catch (PDOException $e) {
            // OK
        }
    }

    // ── Construction permits in officer-action stages ────────────────────
    if ($type === 'all' || $type === 'permit') {
        try {
            $sql = "SELECT cp.id, cp.permit_number, cp.status, cp.bond_amount,
                           cp.permit_type, cp.created_at,
                           pr.id AS property_id, pr.block, pr.lot,
                           CONCAT(COALESCE(o.first_name,''),' ',COALESCE(o.last_name,'')) AS owner_name,
                           u.username AS requested_by
                    FROM construction_permits cp
                    LEFT JOIN properties pr ON pr.id = cp.property_id
                    LEFT JOIN owners     o  ON o.id  = pr.owner_id
                    LEFT JOIN users      u  ON u.id  = cp.created_by
                    WHERE cp.status IN ('awaiting_docs','awaiting_payment','submitted','under_review')
                    ORDER BY cp.created_at DESC
                    LIMIT ?";
            $stmt = $pdo->prepare($sql);
            $stmt->bindValue(1, $limit, PDO::PARAM_INT);
            $stmt->execute();
            foreach ($stmt->fetchAll() as $r) {
                // 'awaiting_payment' is the most actionable — bump severity.
                $sev = ($r['status'] === 'awaiting_payment') ? 'high' : 'normal';
                $rows[] = [
                    'type'         => 'permit',
                    'id'           => (int)$r['id'],
                    'summary'      => sprintf(
                        'Permit %s [%s] — Blk %s Lot %s%s',
                        (string)($r['permit_number'] ?? '?'),
                        (string)$r['status'],
                        (string)($r['block'] ?? '?'),
                        (string)($r['lot']   ?? '?'),
                        $r['permit_type'] ? ' (' . (string)$r['permit_type'] . ')' : ''
                    ),
                    'requestor'    => trim((string)$r['requested_by']) ?: 'system',
                    'requested_at' => (string)$r['created_at'],
                    'amount'       => isset($r['bond_amount']) ? (string)$r['bond_amount'] : null,
                    'route'        => 'construction_permits',
                    'route_id'     => (int)$r['id'],
                    'severity'     => $sev,
                    'owner_name'   => trim((string)$r['owner_name']),
                    'property_id'  => $r['property_id'] ? (int)$r['property_id'] : null,
                ];
                $counts['permit']++;
            }
        } catch (PDOException $e) {
            // OK
        }
    }

    // Sort newest first across types.
    usort($rows, static fn(array $a, array $b): int => strcmp(
        (string)$b['requested_at'],
        (string)$a['requested_at']
    ));

    return [
        'status' => 'success',
        'data'   => $rows,
        'meta'   => [
            'counts'      => $counts,
            'total'       => array_sum($counts),
            'type'        => $type,
            'generated_at'=> date('c'),
        ],
    ];
}
