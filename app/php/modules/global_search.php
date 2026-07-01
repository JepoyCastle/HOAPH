<?php
declare(strict_types=1);

/**
 * Global Search (G8)
 *
 * Single endpoint that fans out to a whitelist of tenant tables and returns a
 * unified result list grouped by domain. Each hit carries a SPA route hint so
 * the frontend can navigate without additional lookups.
 *
 * Security:
 *   - $granted is checked first (action 'search_global' is mapped to ['dashboard']
 *     in api.php, i.e. any logged-in user).
 *   - Query string is length-capped and LIKE metacharacters are escaped.
 *   - All queries use positional PDO placeholders.
 *   - Per-domain LIMIT is small (default 5) and hard-capped (max 25).
 *   - Multi-tenant safe: queries run against $pdo (already the tenant DB).
 *
 * @param PDO    $pdo     Tenant PDO.
 * @param array  $data    Request payload. Recognized keys:
 *                          q        : string  (1..80 chars after trim)
 *                          domains  : string  comma-separated whitelist filter
 *                          limit    : int     1..25 per domain (default 5)
 * @param int    $user_id Authenticated user id.
 * @param string $role    Authenticated role.
 * @param bool   $granted Permission gate result from api.php.
 * @return array{status:string, data?:array, message?:string, meta?:array}
 */
function handle_global_search(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        throw new Exception('Permission denied.');
    }

    // ── Input validation ───────────────────────────────────────────────────
    $q = isset($data['q']) ? trim((string)$data['q']) : '';
    if ($q === '') {
        return ['status' => 'success', 'data' => [], 'meta' => ['q' => '', 'total' => 0]];
    }
    if (mb_strlen($q) > 80) {
        $q = mb_substr($q, 0, 80);
    }
    if (mb_strlen($q) < 2) {
        return ['status' => 'success', 'data' => [], 'meta' => ['q' => $q, 'total' => 0]];
    }

    $allowedDomains = ['properties', 'owners', 'payments', 'permits', 'concerns'];

    // Per-domain RBAC. A user with only `dashboard` access (e.g. cashier or guard)
    // must not see owner PII or payment OR numbers via the search side-channel.
    // Maps domain → permission key(s) (any-of). Falls back to role template.
    $domainPerms = [
        'properties' => 'properties',
        'owners'     => 'owners',
        'payments'   => ['payments', 'pos'],
        'permits'    => 'construction_permits',
        'concerns'   => 'concerns',
    ];
    $custom_perms = $_SESSION['custom_permissions'] ?? null;
    $allowedDomains = array_values(array_filter(
        $allowedDomains,
        static fn(string $d): bool => hasPermissionWithRoleFallback(
            $domainPerms[$d],
            $custom_perms,
            $role
        )
    ));
    if (empty($allowedDomains)) {
        return ['status' => 'success', 'data' => [], 'meta' => ['q' => $q, 'total' => 0]];
    }

    $domains = $allowedDomains;
    if (!empty($data['domains'])) {
        $requested = is_array($data['domains'])
            ? $data['domains']
            : array_map('trim', explode(',', (string)$data['domains']));
        $filtered = array_values(array_intersect($allowedDomains, $requested));
        if (!empty($filtered)) {
            $domains = $filtered;
        }
    }

    $limit = isset($data['limit']) ? (int)$data['limit'] : 5;
    if ($limit < 1) { $limit = 1; }
    if ($limit > 25) { $limit = 25; }

    // Escape LIKE metacharacters and build the parameterized pattern
    $qEsc = addcslashes($q, '\\%_');
    $like = '%' . $qEsc . '%';

    $results = [];

    try {
        // ── Properties ─────────────────────────────────────────────────────
        if (in_array('properties', $domains, true)) {
            $sql = "SELECT p.id, p.block, p.lot,
                           CONCAT(COALESCE(o.first_name,''), ' ', COALESCE(o.last_name,'')) AS owner_name
                    FROM properties p
                    LEFT JOIN owners o ON o.id = p.owner_id
                    WHERE p.block LIKE ? ESCAPE '\\\\'
                       OR p.lot   LIKE ? ESCAPE '\\\\'
                       OR CONCAT('Blk ', p.block, ' Lot ', p.lot) LIKE ? ESCAPE '\\\\'
                    ORDER BY p.block, p.lot
                    LIMIT ?";
            $stmt = $pdo->prepare($sql);
            $stmt->bindValue(1, $like);
            $stmt->bindValue(2, $like);
            $stmt->bindValue(3, $like);
            $stmt->bindValue(4, $limit, PDO::PARAM_INT);
            $stmt->execute();
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $results[] = [
                    'domain'   => 'properties',
                    'id'       => (int)$r['id'],
                    'label'    => 'Blk ' . $r['block'] . ' Lot ' . $r['lot'],
                    'sublabel' => trim((string)$r['owner_name']) ?: 'No owner',
                    'route'    => 'properties',
                    'icon'     => 'bi-house',
                ];
            }
        }

        // ── Owners ─────────────────────────────────────────────────────────
        if (in_array('owners', $domains, true)) {
            $sql = "SELECT id, first_name, last_name, email, phone
                    FROM owners
                    WHERE first_name LIKE ? ESCAPE '\\\\'
                       OR last_name  LIKE ? ESCAPE '\\\\'
                       OR email      LIKE ? ESCAPE '\\\\'
                       OR phone      LIKE ? ESCAPE '\\\\'
                       OR CONCAT(first_name,' ',last_name) LIKE ? ESCAPE '\\\\'
                    ORDER BY last_name, first_name
                    LIMIT ?";
            $stmt = $pdo->prepare($sql);
            $stmt->bindValue(1, $like);
            $stmt->bindValue(2, $like);
            $stmt->bindValue(3, $like);
            $stmt->bindValue(4, $like);
            $stmt->bindValue(5, $like);
            $stmt->bindValue(6, $limit, PDO::PARAM_INT);
            $stmt->execute();
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $name = trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? ''));
                $results[] = [
                    'domain'   => 'owners',
                    'id'       => (int)$r['id'],
                    'label'    => $name !== '' ? $name : '(no name)',
                    'sublabel' => (string)($r['email'] ?? $r['phone'] ?? ''),
                    'route'    => 'owners',
                    'icon'     => 'bi-person',
                ];
            }
        }

        // ── Payments (OR number) ───────────────────────────────────────────
        if (in_array('payments', $domains, true)) {
            $sql = "SELECT pay.id, pay.or_number, pay.amount, pay.payment_date,
                           p.block, p.lot
                    FROM payments pay
                    LEFT JOIN properties p ON p.id = pay.property_id
                    WHERE pay.or_number LIKE ? ESCAPE '\\\\'
                    ORDER BY pay.payment_date DESC
                    LIMIT ?";
            $stmt = $pdo->prepare($sql);
            $stmt->bindValue(1, $like);
            $stmt->bindValue(2, $limit, PDO::PARAM_INT);
            $stmt->execute();
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $results[] = [
                    'domain'   => 'payments',
                    'id'       => (int)$r['id'],
                    'label'    => 'OR ' . $r['or_number'],
                    'sublabel' => 'Blk ' . ($r['block'] ?? '?') . ' Lot ' . ($r['lot'] ?? '?')
                                . ' — ₱' . number_format((float)$r['amount'], 2),
                    'route'    => 'payments',
                    'icon'     => 'bi-receipt',
                ];
            }
        }

        // ── Construction Permits ───────────────────────────────────────────
        if (in_array('permits', $domains, true)) {
            $sql = "SELECT cp.id, cp.permit_number, cp.project_description, cp.status,
                           p.block, p.lot
                    FROM construction_permits cp
                    LEFT JOIN properties p ON p.id = cp.property_id
                    WHERE cp.permit_number      LIKE ? ESCAPE '\\\\'
                       OR cp.project_description LIKE ? ESCAPE '\\\\'
                    ORDER BY cp.id DESC
                    LIMIT ?";
            $stmt = $pdo->prepare($sql);
            $stmt->bindValue(1, $like);
            $stmt->bindValue(2, $like);
            $stmt->bindValue(3, $limit, PDO::PARAM_INT);
            $stmt->execute();
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $desc = (string)($r['project_description'] ?? '');
                if (mb_strlen($desc) > 60) { $desc = mb_substr($desc, 0, 60) . '…'; }
                $results[] = [
                    'domain'   => 'permits',
                    'id'       => (int)$r['id'],
                    'label'    => (string)$r['permit_number'],
                    'sublabel' => $desc !== '' ? $desc : ('Blk ' . ($r['block'] ?? '?') . ' Lot ' . ($r['lot'] ?? '?')),
                    'route'    => 'construction_permits',
                    'icon'     => 'bi-hammer',
                ];
            }
        }

        // ── Concerns ───────────────────────────────────────────────────────
        if (in_array('concerns', $domains, true)) {
            $sql = "SELECT c.id, c.ticket_number, c.title, c.status,
                           p.block, p.lot
                    FROM concerns c
                    LEFT JOIN properties p ON p.id = c.property_id
                    WHERE c.ticket_number LIKE ? ESCAPE '\\\\'
                       OR c.title         LIKE ? ESCAPE '\\\\'
                       OR c.description   LIKE ? ESCAPE '\\\\'
                    ORDER BY c.id DESC
                    LIMIT ?";
            $stmt = $pdo->prepare($sql);
            $stmt->bindValue(1, $like);
            $stmt->bindValue(2, $like);
            $stmt->bindValue(3, $like);
            $stmt->bindValue(4, $limit, PDO::PARAM_INT);
            $stmt->execute();
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $results[] = [
                    'domain'   => 'concerns',
                    'id'       => (int)$r['id'],
                    'label'    => ($r['ticket_number'] ?? ('#' . $r['id'])) . ' — ' . ($r['title'] ?? ''),
                    'sublabel' => 'Blk ' . ($r['block'] ?? '?') . ' Lot ' . ($r['lot'] ?? '?')
                                . ' · ' . ($r['status'] ?? ''),
                    'route'    => 'concerns',
                    'icon'     => 'bi-chat-left-dots',
                ];
            }
        }
    } catch (Throwable $e) {
        error_log('[global_search] ' . $e->getMessage());
        return ['status' => 'error', 'message' => 'Search failed.'];
    }

    return [
        'status' => 'success',
        'data'   => $results,
        'meta'   => [
            'q'       => $q,
            'domains' => $domains,
            'limit'   => $limit,
            'total'   => count($results),
        ],
    ];
}
