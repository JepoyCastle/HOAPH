<?php
declare(strict_types=1);

/**
 * Neighborhood Map Module
 *
 * Handles: Map data (lot status derivation), lot annotations CRUD.
 * NOTE: Map is hidden from UI/module management but backend handlers remain active.
 */

// ── Get Map Data ─────────────────────────────────────────────────────────────

function handle_get_map_data(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $stmt = $pdo->query(" 
        SELECT
            p.id, p.block, p.lot,
            p.status AS db_status,
            o.first_name, o.last_name,
            COALESCE(concerns.open_concerns, 0) AS open_concerns
        FROM properties p
        LEFT JOIN owners o ON p.owner_id = o.id
        LEFT JOIN (
            SELECT property_id, COUNT(*) AS open_concerns
            FROM maintenance_requests WHERE status IN ('open','in_progress') GROUP BY property_id
        ) concerns ON p.id = concerns.property_id
        WHERE (p.model IS NULL OR p.model NOT LIKE '%CONSOLIDATED%')
          AND (p.consolidated_with_id IS NULL OR p.consolidated_with_id = 0)
        ORDER BY p.block + 0, p.lot + 0
    ");
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $standing_rows = calculate_standing_as_of($pdo, date('Y-m-d'));
    $standing_by_property = [];
    foreach ($standing_rows as $standing) {
        $standing_by_property[(int)$standing['property_id']] = $standing;
    }

    $map_result = [];
    foreach ($rows as $row) {
        $property_id = (int)$row['id'];
        $block   = (int)$row['block'];
        $lot_val = $row['lot'];
        $key     = 'b' . $block . '-l' . $lot_val;
        $standing = $standing_by_property[$property_id] ?? null;
        $balance = (float)($standing['balance'] ?? 0);
        $unpaid  = (int)($standing['unpaid_months'] ?? 0);
        $db_status = strtolower(trim($row['db_status'] ?? ''));
        $standing_key = (string)($standing['standing'] ?? 'na');
        $is_na = ($standing_key === 'na');
        $is_no_owner = empty($row['first_name']) && empty($row['last_name']);

        if ($db_status === 'occupied') {
            $effectively_vacant = false;
        } elseif (in_array($db_status, ['vacant', 'for sale', 'lot only'], true)) {
            $effectively_vacant = true;
        } else {
            $effectively_vacant = ($is_na || $is_no_owner);
        }

        $is_delinquent = !$effectively_vacant && $standing_key === 'delinquent';
        $is_on_terms = !$effectively_vacant && $standing_key === 'on_terms';

        if ($effectively_vacant) {
            $map_status = 'vacant';
        } elseif ($is_on_terms) {
            $map_status = 'on-terms';
        } elseif ($is_delinquent) {
            $map_status = 'delinquent';
        } else {
            $map_status = 'good';
        }

        $owner_name = null;
        if (!empty($row['last_name']) || !empty($row['first_name'])) {
            $owner_name = strtoupper(trim(($row['last_name'] ?? '') . ', ' . ($row['first_name'] ?? '')));
        }

        $map_result[$key] = [
            'property_id' => $property_id,
            'block'       => $block,
            'lot'         => $lot_val,
            'owner'       => $owner_name,
            'status'      => $map_status,
            'balance'     => max(0.0, round($balance, 2)),
            'unpaid'      => $unpaid,
            'concerns'    => (int)$row['open_concerns'],
        ];
    }

    // Build alias keys for consolidated lots
    $cons_stmt = $pdo->query("
        SELECT p1.block, p1.lot AS secondary_lot, p2.lot AS primary_lot
        FROM properties p1
        JOIN properties p2 ON p1.consolidated_with_id = p2.id
        WHERE p1.consolidated_with_id IS NOT NULL AND p1.consolidated_with_id != 0
    ");
    foreach ($cons_stmt->fetchAll(PDO::FETCH_ASSOC) as $pair) {
        $b = (int)$pair['block'];
        $sec_lot = $pair['secondary_lot'];
        $pri_lot = $pair['primary_lot'];
        $primary_key = 'b' . $b . '-l' . $pri_lot;
        if (!isset($map_result[$primary_key])) {
            continue;
        }

        $lots = [(int)$sec_lot, (int)$pri_lot];
        sort($lots);
        $alias_key = 'b' . $b . '-l' . $lots[0] . '-' . $lots[1];
        $map_result[$alias_key] = $map_result[$primary_key];
        $map_result[$alias_key]['lot'] = $lots[0] . '-' . $lots[1];

        $sec_key = 'b' . $b . '-l' . $sec_lot;
        if (!isset($map_result[$sec_key])) {
            $map_result[$sec_key] = $map_result[$primary_key];
            $map_result[$sec_key]['lot'] = $sec_lot;
        }
    }

    return ['status' => 'success', 'data' => $map_result];
}

// ── Get Lot Annotations ─────────────────────────────────────────────────────

function handle_get_lot_annotations(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $stmt = $pdo->query("
        SELECT la.id, la.lot_key, la.note, la.pin_type, la.created_by, la.created_at,
               u.username, CONCAT(u.first_name, ' ', u.last_name) AS author
        FROM lot_annotations la
        LEFT JOIN users u ON la.created_by = u.id
        WHERE la.is_active = 1
        ORDER BY la.created_at DESC
    ");
    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

// ── Save Lot Annotation ─────────────────────────────────────────────────────

function handle_save_lot_annotation(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $lot_key  = trim($data['lot_key'] ?? '');
    $note     = trim($data['note'] ?? '');
    $pin_type = trim($data['pin_type'] ?? 'note');
    $id       = (int)($data['id'] ?? 0);

    if (!$lot_key || !$note) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Lot key and note are required.'];
    }
    if (!in_array($pin_type, ['note', 'flag', 'warning', 'follow-up'], true)) {
        $pin_type = 'note';
    }

    if ($id > 0) {
        $stmt = $pdo->prepare("UPDATE lot_annotations SET note = ?, pin_type = ? WHERE id = ?");
        $stmt->execute([$note, $pin_type, $id]);
    } else {
        $stmt = $pdo->prepare("INSERT INTO lot_annotations (lot_key, note, pin_type, created_by) VALUES (?, ?, ?, ?)");
        $stmt->execute([$lot_key, $note, $pin_type, $user_id]);
    }

    return ['status' => 'success', 'message' => 'Annotation saved.'];
}

// ── Delete Lot Annotation ────────────────────────────────────────────────────

function handle_delete_lot_annotation(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $id = (int)($data['id'] ?? 0);
    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Missing annotation ID.'];
    }

    $stmt = $pdo->prepare("UPDATE lot_annotations SET is_active = 0 WHERE id = ?");
    $stmt->execute([$id]);
    return ['status' => 'success', 'message' => 'Annotation removed.'];
}
