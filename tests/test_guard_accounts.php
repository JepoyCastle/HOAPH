<?php
/**
 * Unit tests for app/php/modules/guard_accounts.php
 *
 * Covers: get_guard_accounts, save_guard_account (create + reset),
 *         delete_guard_account, get_gate_log (all types)
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema patches: users ───────────────────────────────────────────────────
echo "=== PATCH: users schema ===\n";
$u_cols = [
    'full_name'   => "VARCHAR(200) DEFAULT NULL",
    'is_online'   => "TINYINT(1) DEFAULT 0",
    'last_active' => "DATETIME DEFAULT NULL",
    'password'    => "VARCHAR(255) DEFAULT NULL",
];
foreach ($u_cols as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM users LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE users ADD COLUMN {$col} {$def}");
        echo "  Added users.{$col}\n";
    }
}

// ── Schema patches: gate tables ─────────────────────────────────────────────
echo "=== PATCH: gate table schemas ===\n";
$gate_patches = [
    'gate_vehicle_logs' => [
        'logged_by_user_id' => "INT DEFAULT NULL",
    ],
    'gate_visitors' => [
        'property_id'    => "INT DEFAULT NULL",
        'guard_user_id'  => "INT DEFAULT NULL",
        'created_at'     => "DATETIME DEFAULT CURRENT_TIMESTAMP",
    ],
    'gate_incidents' => [
        'reported_by_user_id' => "INT DEFAULT NULL",
        'created_at'          => "DATETIME DEFAULT CURRENT_TIMESTAMP",
    ],
    'gate_delinquent_warnings' => [
        'issued_by_user_id' => "INT DEFAULT NULL",
        'warning_date'      => "DATE DEFAULT NULL",
    ],
    'gate_shift_notes' => [
        'guard_user_id' => "INT DEFAULT NULL",
    ],
    'gate_watchlist' => [
        'added_by_user_id' => "INT DEFAULT NULL",
    ],
    'gate_messages' => [
        'property_id'  => "INT DEFAULT NULL",
        'sender_type'  => "VARCHAR(20) DEFAULT 'guard'",
    ],
];
foreach ($gate_patches as $tbl => $cols) {
    foreach ($cols as $col => $def) {
        $chk = $pdo->query("SHOW COLUMNS FROM {$tbl} LIKE '{$col}'")->fetchAll();
        if (empty($chk)) {
            $pdo->exec("ALTER TABLE {$tbl} ADD COLUMN {$col} {$def}");
            echo "  Added {$tbl}.{$col}\n";
        }
    }
}

require_once __DIR__ . '/../app/php/modules/guard_accounts.php';

// ═══════════════════════════════════════════════════════════════════════════════
// TESTS
// ═══════════════════════════════════════════════════════════════════════════════

// ── 1. Get guard accounts (empty) ───────────────────────────────────────────
$r = handle_get_guard_accounts($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'get_guards: status');
assert_eq(0, count($r['data']), 'get_guards: empty');

// ── 2. Create guard account ────────────────────────────────────────────────
$r = handle_save_guard_account($pdo, [
    'username'  => 'guard_juan',
    'full_name' => 'Juan Dela Cruz',
    'password'  => 'secure123',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'save_guard: create');
assert_contains('guard_juan', $r['message'], 'save_guard: msg has username');

// ── 3. Get guard accounts (1 result) ────────────────────────────────────────
$r = handle_get_guard_accounts($pdo, [], 1, 'superadmin', true);
assert_eq(1, count($r['data']), 'get_guards: 1 guard');
$guard_id = (int)$r['data'][0]['uuid'];

// ── 4. Create guard — duplicate username ────────────────────────────────────
$r = handle_save_guard_account($pdo, [
    'username'  => 'guard_juan',
    'full_name' => 'Another Juan',
    'password'  => 'pass1234',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'save_guard: duplicate username');
assert_contains('already exists', $r['message'], 'save_guard: duplicate msg');

// ── 5. Create guard — missing username ──────────────────────────────────────
$r = handle_save_guard_account($pdo, [
    'username'  => '',
    'full_name' => 'No Username',
    'password'  => 'pass1234',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'save_guard: empty username');

// ── 6. Create guard — missing full_name ─────────────────────────────────────
$r = handle_save_guard_account($pdo, [
    'username'  => 'guard_test2',
    'full_name' => '',
    'password'  => 'pass1234',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'save_guard: empty full_name');

// ── 7. Create guard — short password ────────────────────────────────────────
$r = handle_save_guard_account($pdo, [
    'username'  => 'guard_test3',
    'full_name' => 'Short Pass',
    'password'  => '12345',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'save_guard: short password');

// ── 8. Create guard — invalid username chars ────────────────────────────────
$r = handle_save_guard_account($pdo, [
    'username'  => 'guard@bad!',
    'full_name' => 'Bad Chars',
    'password'  => 'pass1234',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'save_guard: invalid username chars');

// ── 9. Reset guard password ────────────────────────────────────────────────
$r = handle_save_guard_account($pdo, [
    '_reset_only' => true,
    'uuid'        => $guard_id,
    'password'    => 'newpass123',
], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'save_guard: reset password');

// Verify password was hashed and updated
$pw_row = $pdo->prepare("SELECT password FROM users WHERE id = ?");
$pw_row->execute([$guard_id]);
$hash = $pw_row->fetchColumn();
assert_true(password_verify('newpass123', $hash), 'save_guard: new password verifies');

// ── 10. Reset password — short password ────────────────────────────────────
$r = handle_save_guard_account($pdo, [
    '_reset_only' => true,
    'uuid'        => $guard_id,
    'password'    => 'abc',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'save_guard: reset short password');

// ── 11. Reset password — missing uuid ──────────────────────────────────────
$r = handle_save_guard_account($pdo, [
    '_reset_only' => true,
    'password'    => 'newpass123',
], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'save_guard: reset missing uuid');

// ── 12. Delete guard account ───────────────────────────────────────────────
// Create another guard to delete
handle_save_guard_account($pdo, [
    'username'  => 'guard_del',
    'full_name' => 'Delete Me',
    'password'  => 'delpass123',
], 1, 'superadmin', true);
$r = handle_get_guard_accounts($pdo, [], 1, 'superadmin', true);
$del_id = null;
foreach ($r['data'] as $g) {
    if ($g['username'] === 'guard_del') { $del_id = (int)$g['uuid']; break; }
}

$r = handle_delete_guard_account($pdo, ['uuid' => $del_id], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'delete_guard: success');

// Verify deleted
$chk = $pdo->prepare("SELECT COUNT(*) FROM users WHERE id = ?");
$chk->execute([$del_id]);
assert_eq(0, (int)$chk->fetchColumn(), 'delete_guard: verified');

// ── 13. Delete guard — missing id ──────────────────────────────────────────
$r = handle_delete_guard_account($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'delete_guard: missing id');

// ── 14. Get gate log — vehicle_logs (empty) ────────────────────────────────
$_GET = ['type' => 'vehicle_logs'];
$r = handle_get_gate_log($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'gate_log: vehicle_logs');
assert_true(isset($r['total']), 'gate_log: has total');
reset_get();

// ── 15. Get gate log — visitors ────────────────────────────────────────────
$_GET = ['type' => 'visitors'];
$r = handle_get_gate_log($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'gate_log: visitors');
reset_get();

// ── 16. Get gate log — incidents ───────────────────────────────────────────
$_GET = ['type' => 'incidents'];
$r = handle_get_gate_log($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'gate_log: incidents');
reset_get();

// ── 17. Get gate log — warnings ────────────────────────────────────────────
$_GET = ['type' => 'warnings'];
$r = handle_get_gate_log($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'gate_log: warnings');
reset_get();

// ── 18. Get gate log — shift_notes ─────────────────────────────────────────
$_GET = ['type' => 'shift_notes'];
$r = handle_get_gate_log($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'gate_log: shift_notes');
reset_get();

// ── 19. Get gate log — watchlist ───────────────────────────────────────────
$_GET = ['type' => 'watchlist'];
$r = handle_get_gate_log($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'gate_log: watchlist');
reset_get();

// ── 20. Get gate log — messages (overview) ─────────────────────────────────
$_GET = ['type' => 'messages'];
$r = handle_get_gate_log($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'gate_log: messages overview');
reset_get();

// ── 21. Get gate log — messages (by property) ──────────────────────────────
$_GET = ['type' => 'messages', 'property_id' => '1'];
$r = handle_get_gate_log($pdo, [], 1, 'superadmin', true);
assert_eq('success', $r['status'], 'gate_log: messages by property');
reset_get();

// ── 22. Get gate log — invalid type ────────────────────────────────────────
$_GET = ['type' => 'bogus'];
$r = handle_get_gate_log($pdo, [], 1, 'superadmin', true);
assert_eq('error', $r['status'], 'gate_log: invalid type');
reset_get();

// ── 23. Audit trail ─────────────────────────────────────────────────────────
$audit = $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'GUARD%'")->fetchColumn();
assert_true((int)$audit >= 2, 'guards: audit entries recorded');

print_results();
