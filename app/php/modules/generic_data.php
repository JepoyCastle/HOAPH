<?php
declare(strict_types=1);

/**
 * Generic Data module.
 *
 * Provides the universal get_data dispatcher, property details,
 * POS data, global search, distinct blocks, users list, and bulk delete.
 */

// ─────────────────────────────────────────────────────────────────────────────
// GET DATA — universal dispatcher by ?type=
// ─────────────────────────────────────────────────────────────────────────────
function handle_get_data(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $type   = $_GET['type'] ?? '';
    $month  = $_GET['month'] ?? null;
    $year   = $_GET['year'] ?? null;
    $search = trim($_GET['search'] ?? '');
    $limit  = isset($_GET['limit']) ? (int)$_GET['limit'] : null;

    switch ($type) {
        case 'properties':
            $stmt = $pdo->query("
                SELECT p.*, CONCAT(o.first_name,' ',o.last_name) AS owner_name, o.email AS owner_email,
                    (SELECT COALESCE(SUM(a.amount),0) FROM arrears a WHERE a.property_id = p.id AND a.status != 'voided') AS total_charges,
                    (SELECT COALESCE(SUM(py.amount),0) FROM payments py WHERE py.property_id = p.id AND LOWER(py.payment_type) IN ('monthly_dues','monthly dues')) AS total_dues_payments,
                    (SELECT COUNT(*) FROM arrears a WHERE a.property_id = p.id AND a.status = 'unpaid') AS unpaid_months
                FROM properties p LEFT JOIN owners o ON p.owner_id = o.id
                WHERE (p.model IS NULL OR p.model NOT LIKE '%CONSOLIDATED%') AND p.consolidated_with_id IS NULL
                ORDER BY CAST(p.block AS UNSIGNED), CAST(p.lot AS UNSIGNED)
            ");
            return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];

        case 'properties_for_forms':
            $stmt = $pdo->query("
                SELECT p.id, p.block, p.lot, p.status, CONCAT(COALESCE(o.first_name,''),' ',COALESCE(o.last_name,'')) AS owner_name
                FROM properties p LEFT JOIN owners o ON p.owner_id = o.id
                WHERE (p.model IS NULL OR p.model NOT LIKE '%CONSOLIDATED%') AND p.consolidated_with_id IS NULL
                ORDER BY CAST(p.block AS UNSIGNED), CAST(p.lot AS UNSIGNED)
            ");
            return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];

        case 'lots_without_owner':
            // The lot picker on Add Owner: lots that can still take an owner, with what the dues preview needs.
            $stmt = $pdo->query("
                SELECT p.id, p.block, p.lot, p.lot_area, p.status, p.buyers_acceptance_date
                FROM properties p
                WHERE p.owner_id IS NULL AND p.consolidated_with_id IS NULL
                  AND (p.model IS NULL OR p.model NOT LIKE '%CONSOLIDATED%')
                ORDER BY CAST(p.block AS UNSIGNED), CAST(p.lot AS UNSIGNED)
            ");
            return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];

        case 'owners':
            $stmt = $pdo->query("
                SELECT o.*, (SELECT COUNT(*) FROM properties p WHERE p.owner_id = o.id) AS property_count
                FROM owners o ORDER BY o.last_name, o.first_name
            ");
            return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];

        case 'tenants':
            $stmt = $pdo->query(
                "SELECT t.*, CONCAT('Blk ', p.block, ' Lot ', p.lot) AS property_label,
                        o.first_name AS owner_first_name, o.last_name AS owner_last_name
                 FROM tenants t
                 JOIN properties p ON t.property_id = p.id
                 LEFT JOIN owners o ON p.owner_id = o.id
                 ORDER BY t.last_name, t.first_name"
            );
            return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];

        case 'users':
            $stmt = $pdo->query("SELECT id, username, first_name, last_name, role, status, email FROM users ORDER BY last_name, first_name");
            return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];

        case 'inventory':
            $stmt = $pdo->query("SELECT * FROM inventory ORDER BY equipment_name");
            return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];

        case 'payments':
            $sql = "SELECT py.*, p.block, p.lot,
                           CONCAT('Blk ',p.block,' Lot ',p.lot) AS property_label,
                           o.first_name AS owner_first_name, o.last_name AS owner_last_name,
                           CONCAT(o.first_name,' ',o.last_name) AS owner_name,
                           cu.first_name AS cashier_first_name, cu.last_name AS cashier_last_name
                    FROM payments py JOIN properties p ON py.property_id = p.id LEFT JOIN owners o ON p.owner_id = o.id
                    LEFT JOIN users cu ON py.processed_by_user_id = cu.id WHERE 1=1";
            $params = [];
            if ($year) {
                if ($month) {
                    [$rangeStart, $rangeEnd] = hoa_month_range((int)$year, (int)$month);
                } else {
                    [$rangeStart, $rangeEnd] = hoa_year_range((int)$year);
                }
                $sql .= " AND py.payment_date >= ? AND py.payment_date < ?";
                $params[] = $rangeStart;
                $params[] = $rangeEnd;
            } elseif ($month) {
                $sql .= " AND MONTH(py.payment_date) = ?";
                $params[] = (int)$month;
            }
            if ($search) { $sql .= " AND (py.or_number LIKE ? OR CONCAT(o.first_name,' ',o.last_name) LIKE ?)"; $params[] = "%{$search}%"; $params[] = "%{$search}%"; }
            $sql .= " ORDER BY py.payment_date DESC, py.id DESC LIMIT 1000";
            $stmt = $pdo->prepare($sql); $stmt->execute($params);
            return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];

        case 'expenses':
            $sql = "SELECT * FROM expenses WHERE COALESCE(status,'') != 'void'";
            $params = [];
            if ($year) {
                if ($month) {
                    [$rangeStart, $rangeEnd] = hoa_month_range((int)$year, (int)$month);
                } else {
                    [$rangeStart, $rangeEnd] = hoa_year_range((int)$year);
                }
                $sql .= " AND expense_date >= ? AND expense_date < ?";
                $params[] = $rangeStart;
                $params[] = $rangeEnd;
            } elseif ($month) {
                $sql .= " AND MONTH(expense_date) = ?";
                $params[] = (int)$month;
            }
            $sql .= " ORDER BY expense_date DESC LIMIT 1000";
            $stmt = $pdo->prepare($sql); $stmt->execute($params);
            return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];

        case 'announcements':
            // Drafts only for the Announcements page (include_drafts=1); the dashboard and everything else never see them.
            // LEFT JOIN users so the "Posted By" column has a name (the page used to show it blank here).
            $draftFilter = ((string)($_GET['include_drafts'] ?? '')) === '1' ? '' : announcements_published_only_sql($pdo, 'a');
            $sql = "SELECT a.*, u.first_name, u.last_name FROM announcements a
                    LEFT JOIN users u ON a.user_id = u.id
                    WHERE 1=1{$draftFilter} ORDER BY a.created_at DESC";
            if ($limit) { $sql .= " LIMIT " . $limit; }
            return ['status' => 'success', 'data' => $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC)];

        case 'events':
            $stmt = $pdo->query("SELECT * FROM events ORDER BY event_date DESC");
            return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];

        case 'violations':
            $stmt = $pdo->query("
                SELECT v.*, CONCAT('Blk ',p.block,' Lot ',p.lot) AS property_label, CONCAT(o.first_name,' ',o.last_name) AS owner_name
                FROM violations v JOIN properties p ON v.property_id = p.id LEFT JOIN owners o ON p.owner_id = o.id
                ORDER BY v.violation_date DESC
            ");
            return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];

        case 'documents':
            $stmt = $pdo->query("SELECT * FROM documents ORDER BY uploaded_at DESC");
            return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];

        case 'stickers':
            $stmt = $pdo->query("
                SELECT cs.*, CONCAT('Blk ',p.block,' Lot ',p.lot) AS property_label
                FROM car_stickers cs LEFT JOIN properties p ON cs.property_id = p.id
                ORDER BY cs.id DESC
            ");
            return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];

        case 'audit_log':
            $stmt = $pdo->query("
                SELECT al.*, CONCAT(u.first_name,' ',u.last_name) AS user_name
                FROM audit_log al LEFT JOIN users u ON al.user_id = u.id
                ORDER BY al.created_at DESC LIMIT 500
            ");
            return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];

        case 'budget':
            $sql = "SELECT * FROM budget";
            $params = [];
            if ($year) { $sql .= " WHERE year = ?"; $params[] = (int)$year; }
            $sql .= " ORDER BY category";
            $stmt = $pdo->prepare($sql); $stmt->execute($params);
            return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];

        case 'property_history':
            $pid = (int)($_GET['id'] ?? 0);
            if (!$pid) { return ['status' => 'error', 'message' => 'Property ID required.']; }
            $stmt = $pdo->prepare("
                SELECT pe.*, u.username FROM property_events pe
                LEFT JOIN users u ON pe.user_id = u.id
                WHERE pe.property_id = ? ORDER BY pe.event_date DESC
            ");
            $stmt->execute([$pid]);
            return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];

        default:
            return ['status' => 'error', 'message' => 'Unknown data type: ' . htmlspecialchars($type)];
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// GET PROPERTY DETAILS — full detail view for property page
// ─────────────────────────────────────────────────────────────────────────────
function handle_get_property_details(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $prop_id = (int)($_GET['id'] ?? 0);
    if (!$prop_id) {
        return ['status' => 'error', 'message' => 'Property ID required.'];
    }
    if (!function_exists('get_full_property_details')) {
        require_once __DIR__ . '/helpers.php';
    }
    $details = get_full_property_details($pdo, $prop_id);
    if ($details) {
        return ['status' => 'success', 'data' => $details];
    }
    return ['status' => 'error', 'message' => 'Property not found.'];
}

// ─────────────────────────────────────────────────────────────────────────────
// GET POS DATA — Point of Sale page loader
// ─────────────────────────────────────────────────────────────────────────────
function handle_get_pos_data(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $prop_id = (int)($_GET['property_id'] ?? 0);

    if (!$prop_id) {
        // When the caller (e.g. POS or "New Payment" modal) asks for
        // billable_only, exclude properties that are not yet billable —
        // i.e. those without an owner or without a buyer's acceptance date.
        // Edit Payment intentionally omits the flag so previously-paid
        // non-billable units still appear in the dropdown.
        $billableOnly = !empty($_GET['billable_only']) && $_GET['billable_only'] !== '0';

        $billableClause = $billableOnly
            ? " AND p.owner_id IS NOT NULL
                AND p.buyers_acceptance_date IS NOT NULL
                AND p.buyers_acceptance_date <> '0000-00-00' "
            : '';

        $stmt = $pdo->query("
            SELECT p.id, p.block, p.lot, p.acquired_by_developer,
                   o.first_name, o.last_name
            FROM properties p LEFT JOIN owners o ON p.owner_id = o.id
            WHERE (p.model IS NULL OR p.model NOT LIKE '%CONSOLIDATED%')
              AND (p.consolidated_with_id IS NULL OR p.consolidated_with_id = 0)
              AND (o.id IS NULL OR o.id <> 1)
              {$billableClause}
            ORDER BY CAST(p.block AS UNSIGNED), CAST(p.lot AS UNSIGNED)
        ");
        return ['status' => 'success', 'properties' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
    }

    $stmt = $pdo->prepare("SELECT p.*, o.first_name, o.last_name FROM properties p LEFT JOIN owners o ON p.owner_id = o.id WHERE p.id = ?");
    $stmt->execute([$prop_id]);
    $property = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$property) {
        return ['status' => 'error', 'message' => 'Property not found.'];
    }

    $settings = get_all_settings($pdo);

    // Read pricing from products_services catalog (single source of truth)
    $dues_product = get_active_dues_product($pdo);
    if ($dues_product['pricing_type'] === 'fixed') {
        $monthly_due = (float)$dues_product['unit_amount'];
    } else {
        $monthly_due = (float)$property['lot_area'] * (float)$dues_product['unit_amount'];
    }

    $stmt = $pdo->prepare("SELECT month, year, amount FROM arrears WHERE property_id = ? AND status = 'unpaid' ORDER BY year, month");
    $stmt->execute([$prop_id]);
    $unpaid_raw = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $unpaid_arrears = [];
    $total_arrears = 0.0;
    foreach ($unpaid_raw as $arrear) {
        $dateObj = DateTime::createFromFormat('!m', (string)$arrear['month']);
        $unpaid_arrears[] = [
            'month_name' => $dateObj ? $dateObj->format('F') : '?',
            'year' => $arrear['year'],
            'amount' => (float)$arrear['amount'],
        ];
        $total_arrears += (float)$arrear['amount'];
    }

    $stmt = $pdo->prepare("SELECT payment_type FROM payments WHERE property_id = ? AND payment_type LIKE 'construction_bond%'");
    $stmt->execute([$prop_id]);
    $paid_bonds = $stmt->fetchAll(PDO::FETCH_COLUMN);

    $membership_due = function_exists('get_membership_fee_details')
        ? get_membership_fee_details($pdo, $property)
        : null;
    $has_acceptance = !empty($property['buyers_acceptance_date']) && $property['buyers_acceptance_date'] !== '0000-00-00';
    $membership_balance = $membership_due ? (float)($membership_due['balance'] ?? 0) : 0;

    $next_or = function_exists('get_next_receipt_number') ? get_next_receipt_number($pdo, 'OR') : null;
    $next_ar = function_exists('get_next_receipt_number') ? get_next_receipt_number($pdo, 'AR') : null;
    // Apply tenant OR/AR formatting (prefix + zero-pad width).
    $orPrefix = (string)(get_setting($pdo, 'mod_payments_or_prefix') ?: 'OR-');
    $arPrefix = (string)(get_setting($pdo, 'mod_payments_ar_prefix') ?: 'AR-');
    $padWidth = max(1, min(10, (int)(get_setting($pdo, 'mod_payments_or_pad_width') ?: 6)));
    $next_or_formatted = $next_or !== null ? $orPrefix . str_pad((string)$next_or, $padWidth, '0', STR_PAD_LEFT) : null;
    $next_ar_formatted = $next_ar !== null ? $arPrefix . str_pad((string)$next_ar, $padWidth, '0', STR_PAD_LEFT) : null;
    $recent_payments = function_exists('get_recent_property_payments') ? get_recent_property_payments($pdo, $prop_id, 5) : [];

    return ['status' => 'success', 'data' => [
        'property_details' => [
            'owner_name'             => trim($property['first_name'] . ' ' . $property['last_name']),
            'block'                  => $property['block'],
            'lot'                    => $property['lot'],
            'lot_area'               => $property['lot_area'],
            'status'                 => $property['status'],
            'total_arrears'          => $total_arrears,
            'monthly_due'            => $monthly_due,
            'acquired_by_developer'  => (int)($property['acquired_by_developer'] ?? 0),
        ],
        'unpaid_arrears'    => $unpaid_arrears,
        'bond_status'       => [
            'has_interior' => in_array('construction_bond_interior', $paid_bonds),
            'has_exterior' => in_array('construction_bond_exterior', $paid_bonds),
        ],
        'membership_due'          => $membership_due,
        'monthly_due_amount'      => $monthly_due,
        'is_new_owner_scenario'   => (count($unpaid_arrears) === 0 && $membership_due !== null && $membership_balance > 0.01 && !$has_acceptance),
        'next_or'                 => $next_or,
        'next_ar'                 => $next_ar,
        'next_or_formatted'       => $next_or_formatted,
        'next_ar_formatted'       => $next_ar_formatted,
        'recent_payments'         => $recent_payments,
    ]];
}

// ─────────────────────────────────────────────────────────────────────────────
// GLOBAL SEARCH
// ─────────────────────────────────────────────────────────────────────────────
function handle_global_search(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $q = trim($_GET['q'] ?? '');
    if (strlen($q) < 2) {
        return ['status' => 'success', 'data' => []];
    }
    $like = '%' . $q . '%';
    $results = [];

    try {
        $stmt = $pdo->prepare("
            SELECT p.id, p.block, p.lot, p.status, CONCAT(o.first_name,' ',o.last_name) as owner_name
            FROM properties p LEFT JOIN owners o ON p.owner_id = o.id
            WHERE (CONCAT(p.block,' ',p.lot) LIKE ? OR CONCAT(o.first_name,' ',o.last_name) LIKE ? OR p.block LIKE ? OR p.lot LIKE ?)
              AND p.consolidated_with_id IS NULL LIMIT 8
        ");
        $stmt->execute([$like, $like, $like, $like]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $results[] = ['type' => 'property', 'icon' => 'building', 'title' => 'Blk '.$row['block'].' Lot '.$row['lot'], 'subtitle' => ($row['owner_name'] ?: 'No owner').' - '.$row['status'], 'url' => '#/property/'.$row['id']];
        }
    } catch (\Throwable $e) {}

    try {
        $stmt = $pdo->prepare("
            SELECT o.id, o.first_name, o.last_name, o.email, CONCAT('Blk ',p.block,' Lot ',p.lot) as property_label
            FROM owners o LEFT JOIN properties p ON o.id = p.owner_id
            WHERE CONCAT(o.first_name,' ',o.last_name) LIKE ? OR o.email LIKE ? OR o.phone LIKE ? LIMIT 6
        ");
        $stmt->execute([$like, $like, $like]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $results[] = ['type' => 'owner', 'icon' => 'person', 'title' => trim($row['first_name'].' '.$row['last_name']), 'subtitle' => ($row['property_label'] ?: 'No property').($row['email'] ? ' - '.$row['email'] : ''), 'url' => '#/owners'];
        }
    } catch (\Throwable $e) {}

    try {
        $stmt = $pdo->prepare("
            SELECT py.id, py.or_number, py.amount, py.payment_date, py.payment_type,
                   CONCAT('Blk ',pr.block,' Lot ',pr.lot) as property_label, CONCAT(o.first_name,' ',o.last_name) as owner_name
            FROM payments py JOIN properties pr ON py.property_id = pr.id LEFT JOIN owners o ON pr.owner_id = o.id
            WHERE py.or_number LIKE ? OR CONCAT(pr.block,' ',pr.lot) LIKE ? OR CONCAT(o.first_name,' ',o.last_name) LIKE ?
            ORDER BY py.id DESC LIMIT 5
        ");
        $stmt->execute([$like, $like, $like]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $results[] = ['type' => 'payment', 'icon' => 'receipt', 'title' => 'OR#'.($row['or_number'] ?: 'N/A').' - ₱'.number_format((float)$row['amount'],2), 'subtitle' => $row['property_label'].' - '.$row['owner_name'].' - '.$row['payment_date'], 'url' => '#/payments'];
        }
    } catch (\Throwable $e) {}

    return ['status' => 'success', 'data' => $results];
}

// ─────────────────────────────────────────────────────────────────────────────
// GET DISTINCT BLOCKS
// ─────────────────────────────────────────────────────────────────────────────
function handle_get_distinct_blocks(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $stmt = $pdo->query("SELECT DISTINCT block FROM properties WHERE consolidated_with_id IS NULL AND block IS NOT NULL AND block != '' ORDER BY CAST(block AS UNSIGNED)");
    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_COLUMN)];
}

// ─────────────────────────────────────────────────────────────────────────────
// GET USERS LIST — lightweight list for dropdowns / assignments
// ─────────────────────────────────────────────────────────────────────────────
function handle_get_users_list(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $stmt = $pdo->query("SELECT id, first_name, last_name, role FROM users WHERE status = 'active' ORDER BY last_name, first_name");
    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

// ─────────────────────────────────────────────────────────────────────────────
// BULK DELETE
// ─────────────────────────────────────────────────────────────────────────────
function handle_bulk_delete(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($role !== 'superadmin' && !$granted) {
        return ['status' => 'error', 'message' => 'Superadmin only.'];
    }
    $ids  = $data['ids']  ?? [];
    $type = $data['type'] ?? '';
    if (empty($ids) || empty($type)) {
        return ['status' => 'error', 'message' => 'IDs and type are required.'];
    }

    $allowed_tables = [
        'owners'      => 'owners',
        'inventory'   => 'inventory',
        'users'       => 'users',
        'payments'    => 'payments',
        'expenses'    => 'expenses',
        'budget'      => 'budget',
        'announcements' => 'announcements',
        'violations'  => 'violations',
        'documents'   => 'documents',
        'stickers'    => 'car_stickers',
    ];
    if (!isset($allowed_tables[$type])) {
        return ['status' => 'error', 'message' => 'Invalid module type for bulk delete.'];
    }
    $table = $allowed_tables[$type];

    // Payments are deleted one by one through the single-payment handler so a bulk delete leaves the same trail as
    // deleting each payment on its own: invoice applications reversed, journal entry reversed, deletion log + voided
    // OR number recorded, membership flag reverted, arrears recalculated, post-payment automation run.
    if ($type === 'payments' && function_exists('handle_delete_payment')) {
        $removed = 0;
        $failed  = 0;
        $exists  = $pdo->prepare("SELECT 1 FROM payments WHERE id = ?");
        foreach ($ids as $raw_id) {
            $payment_id = (int)$raw_id;
            if ($payment_id <= 0) {
                continue;
            }
            $exists->execute([$payment_id]);
            if (!$exists->fetchColumn()) {
                continue;
            }
            try {
                $r = handle_delete_payment($pdo, ['id' => $payment_id], $user_id, $role, $granted);
                if ($r['status'] === 'success') {
                    $removed++;
                } else {
                    $failed++;
                }
            } catch (\Throwable $e) {
                $failed++;
                error_log("bulk delete payment {$payment_id} failed: " . $e->getMessage());
            }
        }
        if (function_exists('log_action')) {
            log_action($pdo, $user_id, 'BULK_DELETE', "Deleted {$removed} items from {$table}" . ($failed ? " ({$failed} failed)." : '.'));
        }
        $message = "Successfully deleted {$removed} items.";
        if ($failed > 0) {
            $message .= " {$failed} could not be deleted.";
        }
        return ['status' => $failed > 0 && $removed === 0 ? 'error' : 'success', 'message' => $message];
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));

    $affected_properties = [];
    if ($type === 'payments') {
        $s = $pdo->prepare("SELECT DISTINCT property_id, payment_type FROM payments WHERE id IN ({$placeholders})");
        $s->execute($ids);
        $affected_properties = $s->fetchAll(PDO::FETCH_ASSOC);
    }

    $pdo->beginTransaction();
    try {
        $s = $pdo->prepare("DELETE FROM `{$table}` WHERE id IN ({$placeholders})");
        $s->execute($ids);
        $deleted = $s->rowCount();

        if ($type === 'payments' && !empty($affected_properties) && function_exists('recalculate_property_arrears')) {
            $recalced = [];
            foreach ($affected_properties as $ap) {
                $pid = $ap['property_id'];
                if (in_array(strtolower($ap['payment_type']), ['monthly_dues','monthly dues']) && !in_array($pid, $recalced)) {
                    recalculate_property_arrears($pdo, $pid);
                    $recalced[] = $pid;
                }
            }
        }
        $pdo->commit();
    } catch (\Exception $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }

    if (function_exists('log_action')) {
        log_action($pdo, $user_id, 'BULK_DELETE', "Deleted {$deleted} items from {$table}.");
    }
    return ['status' => 'success', 'message' => "Successfully deleted {$deleted} items."];
}

// ─────────────────────────────────────────────────────────────────────────────
// GET ALL BOND TYPES
// ─────────────────────────────────────────────────────────────────────────────
function handle_get_all_bond_types(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    try {
        $stmt = $pdo->query(
            "SELECT ps.id,
                    LOWER(REPLACE(ps.code, 'BOND_', '')) AS code,
                    ps.name AS display_name,
                    ps.unit_amount AS total_amount,
                    COALESCE(nr.unit_amount, 0.00) AS non_refundable_amount,
                    CASE ps.status WHEN 'active' THEN 1 ELSE 0 END AS active,
                    ps.created_at
             FROM products_services ps
             LEFT JOIN products_services nr
                 ON nr.code = CONCAT('BOND_NR_', REPLACE(ps.code, 'BOND_', ''))
             WHERE ps.code IN ('BOND_INTERIOR', 'BOND_EXTERIOR')
             ORDER BY ps.name ASC"
        );
        return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
    } catch (\Throwable $e) {
        return ['status' => 'error', 'message' => 'Failed to load bond types.'];
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// GET ALL BOOKINGS — list view with filters
// ─────────────────────────────────────────────────────────────────────────────
function handle_get_all_bookings(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $amenity = $_GET['amenity'] ?? 'clubhouse';
    $status  = $_GET['status']  ?? '';
    $sql = "SELECT b.id, b.start_time, b.end_time, b.amenity, b.status, b.created_at,
                   b.title, b.remarks, b.payment_amount, b.is_recurring, b.recurring_pattern, b.parent_booking_id,
                   CONCAT('Blk ',p.block,' Lot ',p.lot) as property_label, o.first_name, o.last_name
            FROM bookings b JOIN properties p ON b.property_id = p.id LEFT JOIN owners o ON p.owner_id = o.id
            WHERE b.amenity = ?";
    $params = [$amenity];
    if ($status !== '') { $sql .= " AND b.status = ?"; $params[] = $status; }
    $sql .= " ORDER BY b.start_time DESC LIMIT 500";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

// ─────────────────────────────────────────────────────────────────────────────
// GET PAYMENT YEARS
// ─────────────────────────────────────────────────────────────────────────────
function handle_get_payment_years(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    try {
        $stmt = $pdo->query("SELECT DISTINCT YEAR(payment_date) AS yr FROM payments WHERE payment_date IS NOT NULL ORDER BY yr DESC");
        return ['status' => 'success', 'data' => array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'yr')];
    } catch (\Throwable $e) {
        return ['status' => 'error', 'message' => 'Could not load payment years.'];
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// GET DATA HEALTH REPORT — superadmin data quality checks
// ─────────────────────────────────────────────────────────────────────────────
function handle_get_data_health_report(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($role !== 'superadmin') {
        return ['status' => 'error', 'message' => 'Forbidden.'];
    }
    $issues = [];
    $issues['properties_no_owner']   = (int)$pdo->query("SELECT COUNT(*) FROM properties WHERE (owner_id IS NULL OR owner_id=0) AND (model IS NULL OR model NOT LIKE '%CONSOLIDATED%') AND consolidated_with_id IS NULL")->fetchColumn();
    $issues['properties_no_lot_area']= (int)$pdo->query("SELECT COUNT(*) FROM properties WHERE (lot_area IS NULL OR lot_area=0) AND (model IS NULL OR model NOT LIKE '%CONSOLIDATED%') AND consolidated_with_id IS NULL")->fetchColumn();
    $issues['properties_no_bad']     = (int)$pdo->query("SELECT COUNT(*) FROM properties WHERE (buyers_acceptance_date IS NULL OR buyers_acceptance_date='0000-00-00') AND (model IS NULL OR model NOT LIKE '%CONSOLIDATED%') AND consolidated_with_id IS NULL")->fetchColumn();
    $issues['owners_no_email']       = (int)$pdo->query("SELECT COUNT(*) FROM owners WHERE email IS NULL OR email=''")->fetchColumn();
    $issues['owners_no_phone']       = (int)$pdo->query("SELECT COUNT(*) FROM owners WHERE phone IS NULL OR phone=''")->fetchColumn();
    $issues['payments_no_or']        = (int)$pdo->query("SELECT COUNT(*) FROM payments WHERE or_number IS NULL OR or_number=''")->fetchColumn();
    $issues['duplicate_or_numbers']  = (int)$pdo->query("SELECT COUNT(*) FROM (SELECT or_number FROM payments WHERE or_number IS NOT NULL AND or_number!='' GROUP BY or_number HAVING COUNT(*)>1) d")->fetchColumn();
    $issues['orphan_payments']       = (int)$pdo->query("SELECT COUNT(*) FROM payments pm WHERE NOT EXISTS (SELECT 1 FROM properties p WHERE p.id=pm.property_id)")->fetchColumn();
    $issues['movein_no_bad']         = (int)$pdo->query("SELECT COUNT(*) FROM properties WHERE move_in_date IS NOT NULL AND move_in_date!='0000-00-00' AND (buyers_acceptance_date IS NULL OR buyers_acceptance_date='0000-00-00') AND (model IS NULL OR model NOT LIKE '%CONSOLIDATED%')")->fetchColumn();
    $issues['total_active_properties']= (int)$pdo->query("SELECT COUNT(*) FROM properties WHERE (model IS NULL OR model NOT LIKE '%CONSOLIDATED%') AND consolidated_with_id IS NULL")->fetchColumn();
    $issues['total_owners']          = (int)$pdo->query("SELECT COUNT(*) FROM owners")->fetchColumn();
    $issues['total_payments']        = (int)$pdo->query("SELECT COUNT(*) FROM payments")->fetchColumn();
    $issues['total_arrears']         = (int)$pdo->query("SELECT COUNT(*) FROM arrears")->fetchColumn();
    return ['status' => 'success', 'data' => $issues];
}

// ─────────────────────────────────────────────────────────────────────────────
// GET SYSTEM OVERVIEW — superadmin system stats
// ─────────────────────────────────────────────────────────────────────────────
function handle_get_system_overview(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($role !== 'superadmin') {
        return ['status' => 'error', 'message' => 'Forbidden.'];
    }
    $overview = [];
    $current_db = $pdo->query('SELECT DATABASE()')->fetchColumn();
    $stmt = $pdo->query("SELECT table_name, table_rows, ROUND(data_length/1024/1024,2) as data_mb FROM information_schema.tables WHERE table_schema='" . $current_db . "' ORDER BY data_length DESC");
    $overview['tables'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $stmt = $pdo->query("SELECT log_value, created_at FROM system_log WHERE log_key='last_arrears_generation' ORDER BY created_at DESC LIMIT 1");
    $overview['last_arrears_gen'] = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    $stmt = $pdo->query("SELECT al.action, al.details, al.created_at, CONCAT(u.first_name,' ',u.last_name) as user_name FROM audit_log al JOIN users u ON al.user_id=u.id ORDER BY al.created_at DESC LIMIT 10");
    $overview['recent_activity'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $stmt = $pdo->query("SELECT role, COUNT(*) as count FROM users GROUP BY role ORDER BY count DESC");
    $overview['users_by_role'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $overview['settings_count'] = (int)$pdo->query("SELECT COUNT(*) FROM settings")->fetchColumn();
    return ['status' => 'success', 'data' => $overview];
}
