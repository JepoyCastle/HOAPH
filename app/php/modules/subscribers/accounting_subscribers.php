<?php
declare(strict_types=1);

/**
 * Accounting subscribers.
 *
 * Currently fixes loophole L2: when a payment row is voided/deleted,
 * any auto-generated journal entry must be reversed so the books stay
 * balanced. The legacy inline reversal in handle_delete_payment is
 * preserved (defense-in-depth); this subscriber catches voids that go
 * through other paths (handle_save_payment status changes, future
 * channels) and is idempotent against double-execution.
 */

EventBus::on(
    'payment.voided',
    'reverse_je_on_payment_voided',
    static function (PDO $pdo, array $payload, array $meta): void {
        $payment_id = (int)($payload['payment_id'] ?? 0);
        $actor      = (int)($meta['actor_user_id'] ?? 0);
        if ($payment_id <= 0) {
            return;
        }

        // Look up the payment's linked JE. Tenant scope is implicit:
        // $pdo is the tenant connection.
        $stmt = $pdo->prepare(
            "SELECT journal_entry_id FROM payments WHERE id = ? LIMIT 1"
        );
        $stmt->execute([$payment_id]);
        $je_id = $stmt->fetchColumn();
        if (!$je_id) {
            return; // no JE attached, nothing to do
        }

        // Idempotency: don't reverse a JE that already has a reversal.
        $check = $pdo->prepare(
            "SELECT status, reversed_by_id
             FROM journal_entries WHERE id = ? LIMIT 1"
        );
        $check->execute([(int)$je_id]);
        $row = $check->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return;
        }
        if (($row['status'] ?? '') === 'reversed' || !empty($row['reversed_by_id'])) {
            return;
        }

        if (!function_exists('create_reversing_auto_journal_entry')) {
            error_log('[subscribers] create_reversing_auto_journal_entry not loaded');
            return;
        }
        create_reversing_auto_journal_entry($pdo, (int)$je_id, $actor);
    }
);

EventBus::on(
    'payment.deleted',
    'reverse_je_on_payment_deleted',
    static function (PDO $pdo, array $payload, array $meta): void {
        // Defensive duplicate of the inline reversal in handle_delete_payment.
        // Idempotent: returns immediately if JE already reversed.
        $je_id = (int)($payload['journal_entry_id'] ?? 0);
        if ($je_id <= 0) {
            return;
        }
        $check = $pdo->prepare(
            "SELECT status, reversed_by_id
             FROM journal_entries WHERE id = ? LIMIT 1"
        );
        $check->execute([$je_id]);
        $row = $check->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return;
        }
        if (($row['status'] ?? '') === 'reversed' || !empty($row['reversed_by_id'])) {
            return;
        }
        if (!function_exists('create_reversing_auto_journal_entry')) {
            return;
        }
        create_reversing_auto_journal_entry($pdo, $je_id, (int)($meta['actor_user_id'] ?? 0));
    }
);
