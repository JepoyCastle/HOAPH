<?php
declare(strict_types=1);

/**
 * Central Event Bus — Outbox pattern, tenant-scoped, in-request dispatch.
 *
 * Design contract (do not violate):
 *  - emit() writes to `event_log` and is safe to call inside an active
 *    transaction. It performs ONLY a single INSERT and never dispatches.
 *  - dispatch_pending() must be called AFTER the originating
 *    transaction has been committed. It runs subscribers in isolated
 *    try/catch blocks so a single failure never bubbles to the caller.
 *  - Subscribers are registered at boot via subscribers.php using on().
 *    They receive (PDO $pdo, array $payload, array $meta) and must be
 *    re-entrant + idempotent (at-least-once delivery).
 *  - Multi-tenant safety: this file holds NO per-tenant state. The $pdo
 *    passed to dispatch_pending() is the only connection a subscriber
 *    sees, guaranteeing tenant scope.
 *
 * Feature flag: tenant setting `mod_event_bus_enabled` ('1' to activate).
 * When disabled, emit() and dispatch_pending() are silent no-ops so the
 * legacy inline behavior is preserved exactly.
 */

final class EventBus
{
    /** @var array<string, array<string, callable>> event_name => [subscriber_key => callable] */
    private static array $listeners = [];

    /** @var int Recursion guard. Refuses emits beyond this depth. */
    private const MAX_DISPATCH_DEPTH = 3;

    /** @var int */
    private static int $dispatchDepth = 0;

    /** @var bool|null cached per request */
    private static ?bool $enabledCache = null;

    /** Whitelist of event names accepted in v1. Unknown names are rejected. */
    private const KNOWN_EVENTS = [
        'payment.approved',
        'payment.voided',
        'payment.deleted',
        'arrear.created',
        'arrear.status_changed',
        'penalty.generated',
        'journal_entry.reversed',
    ];

    /**
     * Register a subscriber for an event.
     *
     * @param string   $event_name     One of KNOWN_EVENTS.
     * @param string   $subscriber_key Unique key used for idempotency
     *                                 (recommended: snake_case verb_on_event).
     * @param callable $callable       function(PDO,array,array):void
     */
    public static function on(string $event_name, string $subscriber_key, callable $callable): void
    {
        if (!in_array($event_name, self::KNOWN_EVENTS, true)) {
            error_log("[EventBus] refused listener for unknown event: {$event_name}");
            return;
        }
        if (!preg_match('/^[a-z][a-z0-9_]{2,118}$/', $subscriber_key)) {
            error_log("[EventBus] refused listener with invalid key: {$subscriber_key}");
            return;
        }
        self::$listeners[$event_name][$subscriber_key] = $callable;
    }

    /**
     * Check whether the bus is enabled for the current tenant.
     * Cached for the duration of the request.
     */
    public static function is_enabled(PDO $pdo): bool
    {
        if (self::$enabledCache !== null) {
            return self::$enabledCache;
        }
        try {
            $stmt = $pdo->prepare(
                "SELECT setting_value FROM settings WHERE setting_key = ? LIMIT 1"
            );
            $stmt->execute(['mod_event_bus_enabled']);
            $val = $stmt->fetchColumn();
            self::$enabledCache = ($val === '1' || $val === 1);
        } catch (\Throwable $e) {
            // settings table missing or unreadable → treat as disabled
            self::$enabledCache = false;
        }
        return self::$enabledCache;
    }

    /**
     * Append an event to the outbox. Safe inside a transaction.
     * Returns the event_log.id (or 0 if the bus is disabled / write failed).
     *
     * @param string   $event_name     Whitelisted event name.
     * @param array    $payload        Strictly scalar/array, JSON-serializable.
     * @param string   $source_module  Originating module short name.
     * @param ?string  $source_action  Originating API action (optional).
     * @param ?int     $actor_user_id  Authenticated user id (optional).
     */
    public static function emit(
        PDO $pdo,
        string $event_name,
        array $payload,
        string $source_module,
        ?string $source_action = null,
        ?int $actor_user_id = null
    ): int {
        if (!self::is_enabled($pdo)) {
            return 0;
        }
        if (!in_array($event_name, self::KNOWN_EVENTS, true)) {
            error_log("[EventBus] emit() rejected unknown event: {$event_name}");
            return 0;
        }
        if (self::$dispatchDepth >= self::MAX_DISPATCH_DEPTH) {
            error_log("[EventBus] emit() refused — recursion depth {$event_name}");
            return 0;
        }
        // Guard: actor_user_id must be NULL or a positive integer.
        // event_log.actor_user_id is now a signed INT NULL (migration 032),
        // but negative values have no meaning and indicate a caller bug.
        if ($actor_user_id !== null && $actor_user_id < 0) {
            error_log("[EventBus] emit() rejected negative actor_user_id={$actor_user_id} for {$event_name}");
            $actor_user_id = null;
        }

        // Defensive serialization. Money values must already be strings.
        $payload_json = json_encode(
            $payload,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR
        );
        if ($payload_json === false || strlen($payload_json) > 65000) {
            error_log("[EventBus] emit() payload not serializable for {$event_name}");
            return 0;
        }

        try {
            $correlation_id = bin2hex(random_bytes(16));
            $stmt = $pdo->prepare(
                "INSERT INTO event_log
                 (event_name, payload_json, source_module, source_action,
                  actor_user_id, correlation_id, dispatch_status)
                 VALUES (?, ?, ?, ?, ?, ?, 'pending')"
            );
            $stmt->execute([
                $event_name,
                $payload_json,
                $source_module,
                $source_action,
                $actor_user_id,
                $correlation_id,
            ]);
            return (int)$pdo->lastInsertId();
        } catch (\Throwable $e) {
            // Do NOT re-throw — bus failures must not break business writes.
            error_log("[EventBus] emit() insert failed: " . $e->getMessage());
            return 0;
        }
    }

    /**
     * Dispatch all pending events for the current tenant.
     * MUST be called AFTER the originating transaction is committed.
     *
     * Each subscriber runs in its own try/catch with its own short
     * transaction (if it needs one). Subscriber idempotency is enforced
     * by the UNIQUE(event_log_id, subscriber_key) constraint on
     * `event_subscriber_runs`.
     *
     * @return int number of events dispatched
     */
    public static function dispatch_pending(PDO $pdo): int
    {
        if (!self::is_enabled($pdo)) {
            return 0;
        }
        if (self::$dispatchDepth >= self::MAX_DISPATCH_DEPTH) {
            error_log("[EventBus] dispatch_pending() refused — recursion depth");
            return 0;
        }
        if ($pdo->inTransaction()) {
            // Defensive: never dispatch while a tx is open. Defer to next call.
            error_log("[EventBus] dispatch_pending() called while transaction open — skipped");
            return 0;
        }

        self::$dispatchDepth++;
        $count = 0;
        try {
            // Pull a bounded batch to avoid runaway requests.
            $rows = $pdo->query(
                "SELECT id, event_name, payload_json, source_module, source_action,
                        actor_user_id, correlation_id
                 FROM event_log
                 WHERE dispatch_status = 'pending'
                 ORDER BY id ASC
                 LIMIT 50"
            )->fetchAll(PDO::FETCH_ASSOC);

            foreach ($rows as $row) {
                $count++;
                self::dispatch_one($pdo, $row);
            }
        } catch (\Throwable $e) {
            error_log("[EventBus] dispatch_pending() outer error: " . $e->getMessage());
        } finally {
            self::$dispatchDepth--;
        }
        return $count;
    }

    /**
     * Run all registered subscribers for one event row, isolating failures.
     *
     * @param array{id:int,event_name:string,payload_json:string,source_module:string,
     *              source_action:?string,actor_user_id:?int,correlation_id:string} $row
     */
    private static function dispatch_one(PDO $pdo, array $row): void
    {
        $event_id   = (int)$row['id'];
        $event_name = (string)$row['event_name'];
        $payload    = json_decode((string)$row['payload_json'], true);
        if (!is_array($payload)) {
            $payload = [];
        }
        $meta = [
            'event_id'       => $event_id,
            'event_name'     => $event_name,
            'source_module'  => $row['source_module'],
            'source_action'  => $row['source_action'],
            'actor_user_id'  => $row['actor_user_id'] !== null ? (int)$row['actor_user_id'] : null,
            'correlation_id' => $row['correlation_id'],
        ];

        $listeners = self::$listeners[$event_name] ?? [];
        $any_failed = false;
        $any_ok = false;

        foreach ($listeners as $key => $callable) {
            $started = microtime(true);
            $status = 'ok';
            $error  = null;
            try {
                // Reserve idempotency slot first; UNIQUE constraint guards against
                // double-execution on dispatcher retry / crash recovery.
                $reserve = $pdo->prepare(
                    "INSERT INTO event_subscriber_runs
                     (event_log_id, subscriber_key, status, started_at)
                     VALUES (?, ?, 'ok', CURRENT_TIMESTAMP(3))"
                );
                try {
                    $reserve->execute([$event_id, $key]);
                } catch (\PDOException $dup) {
                    // Already attempted; skip silently.
                    continue;
                }
                $run_id = (int)$pdo->lastInsertId();

                $callable($pdo, $payload, $meta);
                $any_ok = true;

                $duration = (int) round((microtime(true) - $started) * 1000);
                $pdo->prepare(
                    "UPDATE event_subscriber_runs
                     SET status = 'ok', duration_ms = ?
                     WHERE id = ?"
                )->execute([$duration, $run_id]);
            } catch (\Throwable $e) {
                $status = 'failed';
                $error  = $e->getMessage();
                $any_failed = true;
                $duration = (int) round((microtime(true) - $started) * 1000);
                error_log(
                    "[EventBus] subscriber '{$key}' failed for event '{$event_name}' "
                    . "(event_id={$event_id}): {$error}"
                );
                try {
                    $pdo->prepare(
                        "UPDATE event_subscriber_runs
                         SET status = 'failed', error_message = ?, duration_ms = ?
                         WHERE event_log_id = ? AND subscriber_key = ?"
                    )->execute([substr($error, 0, 4000), $duration, $event_id, $key]);
                } catch (\Throwable $logErr) {
                    error_log("[EventBus] failed to record subscriber error: " . $logErr->getMessage());
                }
            }
        }

        $final_status = 'dispatched';
        if ($any_failed && $any_ok) {
            $final_status = 'partial';
        } elseif ($any_failed && !$any_ok) {
            $final_status = 'failed';
        }
        try {
            $pdo->prepare(
                "UPDATE event_log
                 SET dispatch_status = ?, dispatched_at = CURRENT_TIMESTAMP(3)
                 WHERE id = ?"
            )->execute([$final_status, $event_id]);
        } catch (\Throwable $e) {
            error_log("[EventBus] failed to update event_log status: " . $e->getMessage());
        }
    }

    /**
     * Test/diagnostic helper: clear in-memory state.
     * Not used in production code paths.
     */
    public static function _reset_for_tests(): void
    {
        self::$listeners = [];
        self::$dispatchDepth = 0;
        self::$enabledCache = null;
    }
}
