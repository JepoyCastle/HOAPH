<?php
declare(strict_types=1);

/**
 * H3 — Tamper-evident audit log via SHA-256 hash chain.
 *
 * Contract:
 *   audit_chain_insert(PDO $pdo, int $user_id, string $action, string $details): int
 *     Appends one row to audit_log with prev_hash + row_hash set.
 *     Serialized via GET_LOCK so concurrent inserts can't fork the chain.
 *     Returns the new row id, or 0 on failure (never throws — audit
 *     failures must not break business writes).
 *
 *   audit_chain_verify(PDO $pdo, ?int $start_id = null, int $limit = 0): array
 *     Re-derives row_hash for each row in id order and reports breaks.
 *     Returns ['ok' => bool, 'checked' => int, 'breaks' => [{id, expected, actual}]].
 *
 * Canonical form (must mirror migration 030 backfill exactly):
 *   SHA2(prev_hash || '|' || id || '|' || user_id || '|' || action ||
 *        '|' || (details??'') || '|' || created_at_str, 256)
 * with created_at formatted as 'Y-m-d H:i:s'.
 *
 * Tenant isolation: this file holds no per-tenant state. The $pdo
 * argument is the only connection a caller sees, guaranteeing scope.
 */

const AUDIT_CHAIN_GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

/**
 * Compute the canonical row_hash for an audit row.
 */
function audit_chain_compute_row_hash(
    string $prev_hash,
    int $id,
    int $user_id,
    string $action,
    string $details,
    string $created_at_str
): string {
    $canon = $prev_hash . '|' . $id . '|' . $user_id . '|' . $action
        . '|' . $details . '|' . $created_at_str;
    return hash('sha256', $canon);
}

/**
 * Atomically append one row to audit_log with a chained row_hash.
 *
 * Returns the new row id, or 0 on failure. NEVER throws.
 */
function audit_chain_insert(PDO $pdo, int $user_id, string $action, string $details): int
{
    $had_lock = false;
    try {
        // Pin session timezone to UTC for the duration of this call so the
        // canonical timestamp is timezone-independent regardless of server or
        // application timezone setting. Saved and restored so we don't pollute
        // the caller's session.
        $prev_tz = $pdo->query("SELECT @@session.time_zone")->fetchColumn();
        $pdo->exec("SET time_zone = '+00:00'");
        // Serialize chain writers tenant-wide. 5s timeout is generous;
        // a saturated lock means we degrade to a non-chained insert
        // rather than fail the caller's primary write.
        $lockStmt = $pdo->prepare("SELECT GET_LOCK('hoaph_audit_chain', 5)");
        $lockStmt->execute();
        $got = (int)$lockStmt->fetchColumn();
        if ($got !== 1) {
            // Could not serialize — fall back to a plain insert with NULL hashes.
            // The verify CLI will flag the gap; better that than a stuck request.
            $ins = $pdo->prepare(
                "INSERT INTO audit_log (user_id, action, details, created_at)
                 VALUES (?, ?, ?, NOW())"
            );
            $ins->execute([$user_id, $action, $details]);
            return (int)$pdo->lastInsertId();
        }
        $had_lock = true;

        // Read chain tail.
        $prev = $pdo->query(
            "SELECT row_hash FROM audit_log
             WHERE row_hash IS NOT NULL
             ORDER BY id DESC LIMIT 1"
        )->fetchColumn();
        $prev_hash = is_string($prev) && strlen($prev) === 64 ? $prev : AUDIT_CHAIN_GENESIS;

        // Insert with prev_hash; row_hash filled in step 2.
        $ins = $pdo->prepare(
            "INSERT INTO audit_log (user_id, action, details, created_at, prev_hash)
             VALUES (?, ?, ?, NOW(), ?)"
        );
        $ins->execute([$user_id, $action, $details, $prev_hash]);
        $new_id = (int)$pdo->lastInsertId();

        // Re-read created_at exactly as MySQL stored it (timezone safe).
        $row = $pdo->prepare(
            "SELECT DATE_FORMAT(created_at, '%Y-%m-%d %H:%i:%s') AS ts
             FROM audit_log WHERE id = ? LIMIT 1"
        );
        $row->execute([$new_id]);
        $created_at_str = (string)$row->fetchColumn();
        if ($created_at_str === '') {
            return $new_id; // shouldn't happen; leave row_hash NULL
        }

        $row_hash = audit_chain_compute_row_hash(
            $prev_hash, $new_id, $user_id, $action, $details, $created_at_str
        );
        $upd = $pdo->prepare("UPDATE audit_log SET row_hash = ? WHERE id = ?");
        $upd->execute([$row_hash, $new_id]);

        return $new_id;
    } catch (\Throwable $e) {
        error_log('[audit_chain_insert] ' . $e->getMessage());
        return 0;
    } finally {
        if ($had_lock) {
            try { $pdo->query("SELECT RELEASE_LOCK('hoaph_audit_chain')"); }
            catch (\Throwable $ignored) {}
        }
        // Restore original session timezone, even on exception.
        if (isset($prev_tz) && is_string($prev_tz)) {
            try { $pdo->exec("SET time_zone = " . $pdo->quote($prev_tz)); }
            catch (\Throwable $ignored) {}
        }
    }
}

/**
 * Walk audit_log in id order and verify each row_hash.
 *
 * @return array{ok: bool, checked: int, breaks: array<int, array{id:int, expected:string, actual:?string}>}
 */
function audit_chain_verify(PDO $pdo, ?int $start_id = null, int $limit = 0): array
{
    // Pin UTC so canonical timestamps match what audit_chain_insert wrote.
    $prev_tz_v = $pdo->query("SELECT @@session.time_zone")->fetchColumn();
    $pdo->exec("SET time_zone = '+00:00'");
    try {
        return _audit_chain_verify_inner($pdo, $start_id, $limit);
    } finally {
        if (is_string($prev_tz_v)) {
            try { $pdo->exec("SET time_zone = " . $pdo->quote($prev_tz_v)); }
            catch (\Throwable $ignored) {}
        }
    }
}

/** @internal */
function _audit_chain_verify_inner(PDO $pdo, ?int $start_id, int $limit): array
{
    $where  = '';
    $params = [];
    if ($start_id !== null && $start_id > 0) {
        $where = ' WHERE id >= ? ';
        $params[] = $start_id;
    }
    $sql = "SELECT id, user_id, action, IFNULL(details,'') AS details,
                   DATE_FORMAT(created_at, '%Y-%m-%d %H:%i:%s') AS ts,
                   prev_hash, row_hash
            FROM audit_log{$where}
            ORDER BY id ASC";
    if ($limit > 0) {
        $sql .= ' LIMIT ' . (int)$limit;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    // Seed prev from row before $start_id (or genesis).
    $prev_hash = AUDIT_CHAIN_GENESIS;
    if ($start_id !== null && $start_id > 1) {
        $seed = $pdo->prepare(
            "SELECT row_hash FROM audit_log
             WHERE id < ? AND row_hash IS NOT NULL
             ORDER BY id DESC LIMIT 1"
        );
        $seed->execute([$start_id]);
        $val = $seed->fetchColumn();
        if (is_string($val) && strlen($val) === 64) {
            $prev_hash = $val;
        }
    }

    $checked = 0;
    $breaks  = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $checked++;
        $expected = audit_chain_compute_row_hash(
            $prev_hash,
            (int)$row['id'],
            (int)$row['user_id'],
            (string)$row['action'],
            (string)$row['details'],
            (string)$row['ts']
        );
        $actual = $row['row_hash'];
        $prev_recorded = $row['prev_hash'];

        $prev_mismatch = ($prev_recorded !== null && !hash_equals($prev_hash, (string)$prev_recorded));
        $row_mismatch  = ($actual === null || !hash_equals($expected, (string)$actual));

        if ($prev_mismatch || $row_mismatch) {
            $breaks[] = [
                'id'       => (int)$row['id'],
                'expected' => $expected,
                'actual'   => $actual !== null ? (string)$actual : null,
            ];
        }

        // Advance chain using the *recorded* row_hash if present, so
        // a single tampered row doesn't cascade-fail every successor.
        // A NULL-hash gap row (lock-timeout / CLI plain-insert fallback) is
        // skipped by the insert tail read (WHERE row_hash IS NOT NULL), so the
        // next legit row chains to the PRE-gap hash. Keep $prev_hash unchanged
        // here for such gap rows instead of advancing to $expected, otherwise
        // the following correctly-chained row is falsely flagged as tampered.
        if (is_string($actual) && strlen($actual) === 64) {
            $prev_hash = $actual;
        } elseif ($actual !== null) {
            // Non-NULL but malformed/tampered hash: advance to recomputed value.
            $prev_hash = $expected;
        }
        // else: NULL-hash gap row -> leave $prev_hash at the last valid hash.
    }

    return [
        'ok'      => empty($breaks),
        'checked' => $checked,
        'breaks'  => $breaks,
    ];
}
