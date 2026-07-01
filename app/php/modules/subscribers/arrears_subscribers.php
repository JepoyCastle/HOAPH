<?php
declare(strict_types=1);

/**
 * Arrears subscribers.
 *
 * Fixes loophole L4: when a `dues` arrear is voided/cancelled/waived,
 * cascade the same status to its child penalty arrears so they don't
 * keep accruing in compound mode.
 *
 * Idempotent: the UPDATE only touches rows still 'unpaid'.
 */

EventBus::on(
    'arrear.status_changed',
    'cascade_void_child_penalties',
    static function (PDO $pdo, array $payload, array $meta): void {
        $arrear_id  = (int)($payload['arrear_id'] ?? 0);
        $type       = (string)($payload['type'] ?? '');
        $new_status = (string)($payload['new_status'] ?? '');

        if ($arrear_id <= 0 || $type !== 'dues') {
            return;
        }
        $cascade_targets = ['voided', 'cancelled', 'waived', 'writeoff'];
        if (!in_array($new_status, $cascade_targets, true)) {
            return;
        }

        // Cascade to child penalty arrears that are still unpaid.
        // Tenant-scoped via $pdo. source_arrear_id is the FK link.
        $upd = $pdo->prepare(
            "UPDATE arrears
             SET status = ?, sync_status = 0, last_synced_at = NULL
             WHERE source_arrear_id = ?
               AND type = 'penalty'
               AND status = 'unpaid'"
        );
        try {
            $upd->execute([$new_status, $arrear_id]);
        } catch (\PDOException $e) {
            // source_arrear_id column may not exist on legacy tenants
            // (migration 001 not yet applied). Treat as no-op.
            if (str_contains($e->getMessage(), 'source_arrear_id')) {
                return;
            }
            throw $e;
        }
    }
);
