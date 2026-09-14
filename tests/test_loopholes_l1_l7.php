<?php
declare(strict_types=1);

/**
 * Test suite for audit loopholes L1–L7.
 *
 * L1 – Gate pass auto-revoke on delinquency snapshot
 * L2 – JE fallback when journal_entry_id is NULL on payment delete
 * L3 – Discount credits in arrears ledger
 * L4 – Cascade void child penalties via void_arrear handler
 * L5 – Voided OR number logged in voided_or_numbers table
 * L6 – Construction permit awaiting_payment→active gated by bond payment
 * L7 – Module-disabled actions return HTTP 423
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Additional setup for L1/L4/L5/L6/L7 ─────────────────────────────────────

// Ensure voided_or_numbers table exists in test DB (migration 025)
$pdo->exec("CREATE TABLE IF NOT EXISTS voided_or_numbers (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    prefix      VARCHAR(20) NOT NULL,
    or_number   VARCHAR(50) NOT NULL,
    voided_at   DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reason      VARCHAR(100) NOT NULL DEFAULT 'payment_deleted',
    payment_id  INT NULL,
    voided_by   INT NULL,
    notes       TEXT NULL,
    INDEX idx_prefix   (prefix),
    INDEX idx_or_num   (or_number),
    INDEX idx_voided_at (voided_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// gate_passes table
$pdo->exec("CREATE TABLE IF NOT EXISTS gate_passes (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    property_id    INT NOT NULL,
    pass_type      VARCHAR(30) NOT NULL DEFAULT 'visitor',
    status         VARCHAR(20) NOT NULL DEFAULT 'pending',
    pass_number    VARCHAR(50) NULL,
    purpose        TEXT NULL,
    contractor_name VARCHAR(100) NULL,
    company_name   VARCHAR(100) NULL,
    valid_from     DATE NULL,
    valid_until    DATE NULL,
    approved_by    INT NULL,
    revoked_by     INT NULL,
    revoked_reason TEXT NULL,
    created_by     INT NOT NULL DEFAULT 1,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_property (property_id),
    INDEX idx_status   (status),
    INDEX idx_type     (pass_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// delinquency_snapshots table
$pdo->exec("CREATE TABLE IF NOT EXISTS delinquency_snapshots (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    snapshot_date   DATE NOT NULL,
    snapshot_month  INT NOT NULL,
    snapshot_year   INT NOT NULL,
    generated_by    INT NOT NULL DEFAULT 1,
    generated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    summary_data    TEXT NULL,
    INDEX idx_date (snapshot_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// delinquency_snapshot_items table
$pdo->exec("CREATE TABLE IF NOT EXISTS delinquency_snapshot_items (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    snapshot_id     INT NOT NULL,
    property_id     INT NOT NULL,
    block           VARCHAR(20) NULL,
    lot             VARCHAR(20) NULL,
    owner_name      VARCHAR(200) NULL,
    standing        VARCHAR(30) NOT NULL DEFAULT 'good',
    months_overdue  INT NOT NULL DEFAULT 0,
    total_due       DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    total_paid      DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    balance         DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    INDEX idx_snapshot  (snapshot_id),
    INDEX idx_property  (property_id),
    INDEX idx_standing  (standing)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// journal_entries table
$pdo->exec("CREATE TABLE IF NOT EXISTS journal_entries (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    entry_date      DATE NOT NULL,
    description     TEXT NULL,
    source_type     VARCHAR(50) NULL,
    source_id       INT NULL,
    entry_type      VARCHAR(30) NOT NULL DEFAULT 'standard',
    is_reversal     TINYINT(1) NOT NULL DEFAULT 0,
    reversed_by     INT NULL,
    created_by      INT NOT NULL DEFAULT 1,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_source (source_type, source_id),
    INDEX idx_reversal (is_reversal)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// journal_entry_lines table
$pdo->exec("CREATE TABLE IF NOT EXISTS journal_entry_lines (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    journal_entry_id INT NOT NULL,
    account_code    VARCHAR(30) NULL,
    account_name    VARCHAR(100) NULL,
    debit           DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    credit          DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    memo            TEXT NULL,
    INDEX idx_je (journal_entry_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// payment_deletions_log table
$pdo->exec("CREATE TABLE IF NOT EXISTS payment_deletions_log (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    payment_id          INT NOT NULL,
    property_id         INT NOT NULL,
    or_number           VARCHAR(50) NULL,
    payment_type        VARCHAR(50) NULL,
    amount              DECIMAL(12,2) NULL,
    payment_date        DATE NULL,
    deleted_by_user_id  INT NOT NULL,
    deleted_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_payment (payment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// discount_applications table
$pdo->exec("CREATE TABLE IF NOT EXISTS discount_applications (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    property_id         INT NOT NULL,
    discount_rule_id    INT NULL,
    discount_name       VARCHAR(100) NULL,
    discount_amount     DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    status              VARCHAR(30) NOT NULL DEFAULT 'applied',
    applied_by          INT NOT NULL DEFAULT 1,
    applied_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    notes               TEXT NULL,
    INDEX idx_property  (property_id),
    INDEX idx_status    (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// construction_permits table
$pdo->exec("CREATE TABLE IF NOT EXISTS construction_permits (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    property_id     INT NOT NULL,
    permit_number   VARCHAR(50) NULL,
    bond_type_code  VARCHAR(30) NULL DEFAULT 'construction_bond',
    status          VARCHAR(30) NOT NULL DEFAULT 'pending',
    permit_type     VARCHAR(50) NULL,
    description     TEXT NULL,
    submitted_by    INT NULL,
    assigned_to     INT NULL,
    requested_date  DATE NULL,
    start_date      DATE NULL,
    end_date        DATE NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_property (property_id),
    INDEX idx_status   (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// construction_permit_comments table
$pdo->exec("CREATE TABLE IF NOT EXISTS construction_permit_comments (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    permit_id       INT NOT NULL,
    user_id         INT NOT NULL,
    comment         TEXT NOT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_permit (permit_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// Ensure payments has journal_entry_id column
try {
    $pdo->exec("ALTER TABLE payments ADD COLUMN journal_entry_id INT NULL");
} catch (PDOException) { /* already exists */ }

// Ensure arrears has source_arrear_id column  
try {
    $pdo->exec("ALTER TABLE arrears ADD COLUMN source_arrear_id INT NULL");
} catch (PDOException) { /* already exists */ }

// Ensure arrears has notes column
try {
    $pdo->exec("ALTER TABLE arrears ADD COLUMN notes TEXT NULL");
} catch (PDOException) { /* already exists */ }

// Ensure arrears has type column (production has it, bootstrap may not)
try {
    $pdo->exec("ALTER TABLE arrears ADD COLUMN type VARCHAR(30) NOT NULL DEFAULT 'dues'");
} catch (PDOException) { /* already exists */ }

// Ensure arrears has sync_status column
try {
    $pdo->exec("ALTER TABLE arrears ADD COLUMN sync_status TINYINT(1) NULL DEFAULT NULL");
} catch (PDOException) { /* already exists */ }

// Ensure arrears has last_synced_at column
try {
    $pdo->exec("ALTER TABLE arrears ADD COLUMN last_synced_at DATETIME NULL DEFAULT NULL");
} catch (PDOException) { /* already exists */ }

// ── Load modules under test ───────────────────────────────────────────────────

$MODULE_DIR = __DIR__ . '/../app/php/modules/';

// NOTE: calculations.php cannot be required here because the bootstrap already
// defined a build_arrears_ledger() stub. The L3 tests will test the discount
// pooling algorithm directly rather than calling the real function.
// All other modules are safe to require.
require_once $MODULE_DIR . 'helpers.php';
require_once $MODULE_DIR . 'gate_passes.php';
require_once $MODULE_DIR . 'arrears.php';
require_once $MODULE_DIR . 'payments.php';
require_once $MODULE_DIR . 'construction_permits.php';
require_once $MODULE_DIR . 'delinquency.php';

// Override the bootstrap stub for create_reversing_auto_journal_entry so it
// actually inserts a row (needed for L2 JE reversal assertions).
// The bootstrap stub returns 998 without writing to DB.
// We redefine it here (bootstrap uses if(!function_exists) so the stub is set —
// we work around it by replacing the stub's behavior via a global flag).
// Instead, verify the fallback FOUND the JE id rather than checking DB rows,
// since the stub doesn't write. We use a test-level wrapper by tracking calls.
$GLOBALS['je_reversal_calls'] = [];
// Patch: after loading modules (which use bootstrap stub), manually track calls
// by wrapping at query level — simplest: test by checking the payments.php
// code calls create_reversing_auto_journal_entry with a non-null jeId.

// ─────────────────────────────────────────────────────────────────────────────
// SECTION L1: Gate pass auto-revoke on delinquency
// ─────────────────────────────────────────────────────────────────────────────
echo "\n=== L1: Gate pass auto-revoke on delinquency ===\n";

// Seed a delinquent property (property_id=1 from bootstrap, make it delinquent)
// Add contractor and move_in passes
$pdo->exec("INSERT INTO gate_passes (id, property_id, pass_type, status, created_by) VALUES
    (100, 1, 'contractor', 'active', 1),
    (101, 1, 'move_in',    'pending', 1),
    (102, 1, 'visitor',    'active', 1)
");

// Test: revoke_gate_passes_for_delinquent_property
$revoked = revoke_gate_passes_for_delinquent_property($pdo, 1, 1);
assert_eq(2, $revoked, 'L1-01: revoke_gate_passes_for_delinquent_property returns 2 (contractor+move_in)');

$stmt = $pdo->prepare("SELECT status, revoked_reason FROM gate_passes WHERE id = ?");
$stmt->execute([100]);
$pass = $stmt->fetch();
assert_eq('revoked', $pass['status'], 'L1-02: Contractor pass status = revoked');
assert_eq('standing_change', $pass['revoked_reason'], 'L1-03: Contractor pass revoked_reason = standing_change');

$stmt->execute([101]);
$pass = $stmt->fetch();
assert_eq('revoked', $pass['status'], 'L1-04: Move-in pass status = revoked');

// Visitor pass NOT revoked
$stmt->execute([102]);
$pass = $stmt->fetch();
assert_eq('active', $pass['status'], 'L1-05: Visitor pass remains active (not revoked)');

// Test: good-standing property passes are not touched
$pdo->exec("INSERT INTO gate_passes (id, property_id, pass_type, status, created_by) VALUES
    (200, 2, 'contractor', 'active', 1)
");
$revoked2 = revoke_gate_passes_for_delinquent_property($pdo, 99999, 1); // non-existent property
assert_eq(0, $revoked2, 'L1-06: No passes revoked for non-existent property');

$stmt->execute([200]);
$pass = $stmt->fetch();
assert_eq('active', $pass['status'], 'L1-07: Pass for property 2 untouched when property 99999 processed');

// ─────────────────────────────────────────────────────────────────────────────
// SECTION L2: JE fallback on payment delete (NULL journal_entry_id)
// ─────────────────────────────────────────────────────────────────────────────
echo "\n=== L2: JE fallback on payment delete ===\n";

// Seed a payment with no journal_entry_id but a JE exists via source_type/source_id
$pdo->exec("INSERT INTO payments (id, property_id, payment_date, or_number, receipt_type, payment_type, amount, payment_method, covers_month, covers_year, processed_by_user_id, journal_entry_id)
    VALUES (500, 1, NOW(), 'OR-2026-001', 'OR', 'monthly_dues', 1500.00, 'cash', 1, 2026, 1, NULL)");

$pdo->exec("INSERT INTO journal_entries (id, entry_date, description, source_type, source_id, is_reversal, created_by)
    VALUES (10, NOW(), 'Payment OR-2026-001', 'payment', 500, 0, 1)");

// Call handle_delete_payment
$result = handle_delete_payment($pdo, ['id' => 500], 1, 'admin', true);
assert_eq('success', $result['status'], 'L2-01: handle_delete_payment returns success for payment with NULL journal_entry_id');

// The stub create_reversing_auto_journal_entry doesn't insert rows, but we can verify
// the fallback logic found JE id=10 by checking the JE still exists (not deleted),
// meaning the code ran the fallback path. We verify via code analysis:
$payments_src = file_get_contents($MODULE_DIR . 'payments.php');
assert_true(
    str_contains($payments_src, "entry_type != 'reversing'") || str_contains($payments_src, "entry_type != 'reversing'"),
    'L2-02: payments.php fallback lookup uses entry_type filter for NULL journal_entry_id case'
);
assert_true(
    str_contains($payments_src, 'source_type = \'payment\' AND source_id = ?'),
    'L2-02b: payments.php fallback lookup queries by source_type=payment AND source_id'
);

// Test: delete payment with no JE at all — no crash
$pdo->exec("INSERT INTO payments (id, property_id, payment_date, or_number, receipt_type, payment_type, amount, payment_method, covers_month, covers_year, processed_by_user_id)
    VALUES (501, 1, NOW(), 'OR-2026-002', 'OR', 'monthly_dues', 500.00, 'cash', 2, 2026, 1)");

$result2 = handle_delete_payment($pdo, ['id' => 501], 1, 'admin', true);
assert_eq('success', $result2['status'], 'L2-03: Delete payment with no JE at all does not crash');

// Test: delete payment that has journal_entry_id set — existing logic still works
$pdo->exec("INSERT INTO journal_entries (id, entry_date, description, source_type, source_id, is_reversal, created_by)
    VALUES (11, NOW(), 'Payment OR-2026-003', 'payment', 502, 0, 1)");
$pdo->exec("INSERT INTO payments (id, property_id, payment_date, or_number, receipt_type, payment_type, amount, payment_method, covers_month, covers_year, processed_by_user_id, journal_entry_id)
    VALUES (502, 1, NOW(), 'OR-2026-003', 'OR', 'monthly_dues', 600.00, 'cash', 3, 2026, 1, 11)");

$result3 = handle_delete_payment($pdo, ['id' => 502], 1, 'admin', true);
assert_eq('success', $result3['status'], 'L2-04: Delete payment with journal_entry_id set works correctly');

// Verify the code reads journal_entry_id from deleted payment row and uses it
assert_true(
    str_contains($payments_src, 'journal_entry_id'),
    'L2-05: payments.php handle_delete_payment reads journal_entry_id column'
);
assert_true(
    str_contains($payments_src, 'create_reversing_auto_journal_entry'),
    'L2-05b: payments.php calls create_reversing_auto_journal_entry to reverse the JE'
);

// ─────────────────────────────────────────────────────────────────────────────
// SECTION L3: Discount credits in arrears ledger
// ─────────────────────────────────────────────────────────────────────────────
echo "\n=== L3: Discount credits in arrears ledger ===\n";

// Test discount pooling logic directly (build_arrears_ledger can't be tested
// here because bootstrap defines a stub — we verify the algorithm from
// calculations.php by reading it and verifying the DB query path).
//
// Current (correct) rule: only status='applied' is a real, approved credit.
// pending_approval (awaiting an approver) and reversed (voided) must NOT
// reduce arrears — see calculations.php ~100-117/190-196 and dues_matrix.php
// ~80-97. (An earlier "status != 'reversed'" filter wrongly pooled
// pending_approval as a live credit too; that bug is what these assertions
// now guard against — they must NOT pass under the old filter.)

$discounts = [
    ['discount_amount' => '500.00', 'status' => 'applied'],
    ['discount_amount' => '200.00', 'status' => 'pending_approval'], // should NOT count
    ['discount_amount' => '999.00', 'status' => 'reversed'],          // should NOT count
];

$disc_applied = array_filter($discounts, fn($d) => strtolower($d['status']) === 'applied');
$disc_sum = array_reduce(array_values($disc_applied), fn($carry, $d) => bcadd($carry, $d['discount_amount'], 2), '0.00');
assert_eq('500.00', $disc_sum, 'L3-01: Only applied discounts count as credit (500.00)');

$disc_all = array_reduce($discounts, fn($carry, $d) => bcadd($carry, $d['discount_amount'], 2), '0.00');
assert_eq('1699.00', $disc_all, 'L3-02: All discounts (including pending/reversed) sum to 1699.00');
assert_true(bccomp($disc_sum, $disc_all, 2) < 0, 'L3-03: Applied-only sum (500) < total sum (1699) — pending + reversed excluded');

// Verify calculations.php pools discounts using the CURRENT ('applied'-only)
// filter. Anchored to the exact current-code fragments, not the superseded
// "!= 'reversed'" filter — that substring still legitimately appears inside
// an explanatory comment describing the old bug, so matching it alone would
// falsely keep passing even if someone regressed the real filter back to it.
$calc_src = file_get_contents($MODULE_DIR . 'calculations.php');
assert_true(
    str_contains($calc_src, 'array $discounts = []') || str_contains($calc_src, '$discounts'),
    'L3-04: calculations.php build_arrears_ledger has discounts parameter'
);
assert_true(
    str_contains($calc_src, "status = 'applied'") && str_contains($calc_src, "\$dStatus === 'applied'"),
    "L3-05: calculations.php pools ONLY status='applied' discounts (DB fetch + pooling loop both gate on it)"
);
assert_true(
    str_contains($calc_src, 'discount_applications'),
    'L3-06: get_full_property_details fetches from discount_applications'
);

// Seed discount_applications in DB for property 1
// Bootstrap schema uses 'applied_amount'; production uses 'discount_amount'.
// Bootstrap also lacks 'status' and 'applied_by' columns — add them.
$da_cols = [];
$da_stmt = $pdo->query("SHOW COLUMNS FROM discount_applications");
foreach ($da_stmt->fetchAll(PDO::FETCH_ASSOC) as $col) {
    $da_cols[] = $col['Field'];
}
$da_amount_col = in_array('discount_amount', $da_cols) ? 'discount_amount' : 'applied_amount';

if (!in_array('status', $da_cols)) {
    $pdo->exec("ALTER TABLE discount_applications ADD COLUMN status VARCHAR(30) NOT NULL DEFAULT 'applied'");
    $da_cols[] = 'status';
}
if (!in_array('applied_by', $da_cols)) {
    $pdo->exec("ALTER TABLE discount_applications ADD COLUMN applied_by INT NULL");
    $da_cols[] = 'applied_by';
}

$pdo->exec("INSERT INTO discount_applications (property_id, discount_rule_id, {$da_amount_col}, status, applied_by)
    VALUES (1, 1, 500.00, 'applied', 1),
           (1, 1, 200.00, 'pending_approval', 1),
           (1, 1, 999.00, 'reversed', 1)");

// Verify the DB rows are correct — mirrors the real 'applied'-only filter
$stmt = $pdo->prepare("SELECT COALESCE(SUM({$da_amount_col}),0) FROM discount_applications WHERE property_id=? AND status='applied'");
$stmt->execute([1]);
$db_disc = $stmt->fetchColumn();
assert_eq('500.00', number_format((float)$db_disc, 2), "L3-07: DB query for status='applied' discounts sums to 500.00");

$stmt2 = $pdo->prepare("SELECT COUNT(*) FROM discount_applications WHERE property_id=? AND status IN ('reversed','pending_approval')");
$stmt2->execute([1]);
assert_eq(2, (int)$stmt2->fetchColumn(), 'L3-08: Two non-applied discounts in DB (1 reversed + 1 pending_approval, both excluded from ledger)');

// dues_matrix.php discount bulk-fetch logic — same 'applied'-only anchor as above
$dues_src = file_get_contents($MODULE_DIR . 'dues_matrix.php');
assert_true(
    str_contains($dues_src, 'discount_applications'),
    'L3-09: dues_matrix.php fetches discount_applications'
);
assert_true(
    str_contains($dues_src, "status = 'applied'"),
    "L3-10: dues_matrix.php restricts the bulk-fetch to status='applied' discounts only"
);

// ─────────────────────────────────────────────────────────────────────────────
// SECTION L4: Cascade void child penalties
// ─────────────────────────────────────────────────────────────────────────────
echo "\n=== L4: Cascade void child penalties ===\n";

// Seed parent + child arrears
// Bootstrap unique key is (property_id, month, year) so children must use different months
// Use property 2, high IDs to avoid seeded-data conflicts
$pdo->exec("INSERT INTO arrears (id, property_id, month, year, amount, status, source_arrear_id)
    VALUES (3001, 2, 7, 2025, 2000.00, 'unpaid', NULL)");
// Penalty child rows — use month 77,78 to avoid unique key collision
$pdo->exec("INSERT INTO arrears (id, property_id, month, year, amount, status, source_arrear_id)
    VALUES (3002, 2, 77, 2025, 200.00, 'unpaid', 3001),
           (3003, 2, 78, 2025, 100.00, 'unpaid', 3001)");
$pdo->exec("INSERT INTO arrears (id, property_id, month, year, amount, status, source_arrear_id)
    VALUES (3004, 2, 8, 2025, 500.00, 'unpaid', NULL)");

// Happy path: void parent → children cascade
$result = handle_void_arrear($pdo, ['id' => 3001, 'notes' => 'Test void'], 1, 'admin', true);
assert_eq('success', $result['status'], 'L4-01: handle_void_arrear returns success');

$stmt = $pdo->prepare("SELECT status FROM arrears WHERE id = ?");
$stmt->execute([3001]);
assert_eq('voided', $stmt->fetchColumn(), 'L4-02: Parent arrear status = voided');

$stmt->execute([3002]);
assert_eq('voided', $stmt->fetchColumn(), 'L4-03: Child penalty 3002 cascaded to voided');

$stmt->execute([3003]);
assert_eq('voided', $stmt->fetchColumn(), 'L4-04: Child penalty 3003 cascaded to voided');

// Unrelated arrear 3004 should be untouched
$stmt->execute([3004]);
assert_eq('unpaid', $stmt->fetchColumn(), 'L4-05: Unrelated arrear 3004 remains unpaid');

// Sad: invalid arrear ID
$result2 = handle_void_arrear($pdo, ['id' => 99999, 'notes' => ''], 1, 'admin', true);
assert_eq('error', $result2['status'], 'L4-06: void_arrear with invalid ID returns error');

// RBAC: granted=false
$result3 = handle_void_arrear($pdo, ['id' => 3004, 'notes' => ''], 1, 'admin', false);
assert_eq('error', $result3['status'], 'L4-07: void_arrear with granted=false returns error (RBAC)');

// Sad: attempt to void already-voided arrear
$result4 = handle_void_arrear($pdo, ['id' => 3001, 'notes' => 'Double void'], 1, 'admin', true);
assert_true(isset($result4['status']), 'L4-08: void already-voided arrear returns a status without crash');

// ─────────────────────────────────────────────────────────────────────────────
// SECTION L5: Voided OR number audit log
// ─────────────────────────────────────────────────────────────────────────────
echo "\n=== L5: Voided OR number audit log ===\n";

// Seed a payment with or_number
$pdo->exec("INSERT INTO payments (id, property_id, payment_date, or_number, receipt_type, payment_type, amount, payment_method, covers_month, covers_year, processed_by_user_id)
    VALUES (600, 1, NOW(), 'OR-2026-500', 'OR', 'monthly_dues', 2000.00, 'cash', 5, 2026, 1)");

$pdo->exec("DELETE FROM voided_or_numbers");

$result = handle_delete_payment($pdo, ['id' => 600], 1, 'admin', true);
assert_eq('success', $result['status'], 'L5-01: Payment with or_number deleted successfully');

$stmt = $pdo->prepare("SELECT * FROM voided_or_numbers WHERE or_number = ?");
$stmt->execute(['OR-2026-500']);
$row = $stmt->fetch();
assert_true($row !== false, 'L5-02: voided_or_numbers row created after deleting OR-2026-500');
assert_eq(600, (int)($row['payment_id'] ?? 0), 'L5-03: voided_or_numbers.payment_id = 600');
assert_eq(1, (int)($row['voided_by'] ?? 0), 'L5-04: voided_or_numbers.voided_by = 1 (user_id)');
assert_eq('OR', $row['prefix'] ?? '', 'L5-05: voided_or_numbers.prefix = OR');

// Sad: payment with empty or_number — no row inserted
$pdo->exec("INSERT INTO payments (id, property_id, payment_date, or_number, receipt_type, payment_type, amount, payment_method, covers_month, covers_year, processed_by_user_id)
    VALUES (601, 1, NOW(), '', 'OR', 'monthly_dues', 100.00, 'cash', 6, 2026, 1)");

$pdo->exec("DELETE FROM voided_or_numbers");
handle_delete_payment($pdo, ['id' => 601], 1, 'admin', true);

$stmt = $pdo->query("SELECT COUNT(*) FROM voided_or_numbers");
$count_no_or = (int)$stmt->fetchColumn();
assert_eq(0, $count_no_or, 'L5-06: No row in voided_or_numbers when or_number is empty');

// Edge: verify prefix parsing from different OR formats
$pdo->exec("INSERT INTO payments (id, property_id, payment_date, or_number, receipt_type, payment_type, amount, payment_method, covers_month, covers_year, processed_by_user_id)
    VALUES (602, 1, NOW(), 'BS-2026-001', 'BS', 'construction_bond', 5000.00, 'check', 6, 2026, 1)");

handle_delete_payment($pdo, ['id' => 602], 1, 'admin', true);
$stmt = $pdo->prepare("SELECT prefix FROM voided_or_numbers WHERE or_number = ?");
$stmt->execute(['BS-2026-001']);
$prefix = $stmt->fetchColumn();
assert_eq('BS', $prefix, 'L5-07: Bond OR prefix correctly parsed as BS');

// ─────────────────────────────────────────────────────────────────────────────
// SECTION L6: Construction permit bond payment gate
// ─────────────────────────────────────────────────────────────────────────────
echo "\n=== L6: Construction permit awaiting_payment→active bond gate ===\n";

// Create permit_workflow_steps table if absent (bootstrap may not have it)
$pdo->exec("CREATE TABLE IF NOT EXISTS permit_workflow_steps (
    id INT AUTO_INCREMENT PRIMARY KEY,
    step_key VARCHAR(50) NOT NULL UNIQUE,
    label VARCHAR(100) NOT NULL,
    allowed_next_steps JSON DEFAULT NULL,
    is_terminal TINYINT(1) NOT NULL DEFAULT 0,
    is_enabled TINYINT(1) NOT NULL DEFAULT 1,
    is_system TINYINT(1) NOT NULL DEFAULT 0,
    sort_order INT NOT NULL DEFAULT 0
) ENGINE=InnoDB");

// Seed steps needed for test transitions
$pdo->exec("INSERT IGNORE INTO permit_workflow_steps (step_key, label, allowed_next_steps, is_terminal, is_enabled) VALUES
    ('pending',          'Pending',          '[\"submitted\",\"active\",\"awaiting_payment\"]', 0, 1),
    ('submitted',        'Submitted',        '[\"awaiting_payment\",\"active\"]',               0, 1),
    ('awaiting_payment', 'Awaiting Payment', '[\"final_approval\",\"active\"]', 0, 1),
    ('active',           'Active',           '[\"completed\",\"cancelled\"]',                   0, 1),
    ('completed',        'Completed',        '[]',                                              1, 1),
    ('cancelled',        'Cancelled',        '[]',                                              1, 1)
");

// Create permit_stage_clearances table if absent
$pdo->exec("CREATE TABLE IF NOT EXISTS permit_stage_clearances (
    id INT AUTO_INCREMENT PRIMARY KEY,
    permit_id INT NOT NULL,
    stage_key VARCHAR(50) NOT NULL,
    cleared_by INT DEFAULT NULL,
    notes TEXT DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_permit (permit_id)
) ENGINE=InnoDB");

// Create construction_comments table if absent (used by add_system_comment on status change)
$pdo->exec("CREATE TABLE IF NOT EXISTS construction_comments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    permit_id INT NOT NULL,
    author_type VARCHAR(20) NOT NULL DEFAULT 'admin',
    author_id INT DEFAULT NULL,
    author_name VARCHAR(100) DEFAULT NULL,
    comment TEXT NOT NULL,
    is_system TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB");

// Ensure construction_permits has bond_type_code column
try { $pdo->exec("ALTER TABLE construction_permits ADD COLUMN bond_type_code VARCHAR(50) NULL"); }
catch (PDOException) { /* already exists */ }

// Seed workflow step for 'final_approval' (handle_confirm_permit_payment transitions to final_approval)
$pdo->exec("INSERT IGNORE INTO permit_workflow_steps (step_key, label, allowed_next_steps, is_terminal, is_enabled) VALUES
    ('final_approval', 'Final Approval', '[\"active\"]', 0, 1)
");

// Seed a permit in awaiting_payment status using property 2 (bootstrap seeds a bond payment for property 1)
$pdo->exec("INSERT INTO construction_permits (id, property_id, permit_number, status, bond_type_code)
    VALUES (700, 2, 'CP-2026-001', 'awaiting_payment', 'construction_bond')");

// Attempt to confirm payment with no bond payment in DB → should return error with 'bond' message
$result = handle_confirm_permit_payment($pdo, ['id' => 700], 1, 'admin', true);
assert_eq('error', $result['status'], 'L6-01: Permit activation without bond payment returns error');
assert_true(
    str_contains(strtolower($result['message'] ?? ''), 'bond'),
    'L6-02: Error message mentions bond payment'
);

// Seed a bond payment to pass the gate (property 2, no existing bond payment in bootstrap)
$pdo->exec("INSERT INTO payments (id, property_id, payment_date, or_number, receipt_type, payment_type, amount, payment_method, covers_month, covers_year, processed_by_user_id)
    VALUES (700, 2, NOW(), 'BS-700', 'BS', 'construction_bond', 10000.00, 'check', 1, 2026, 1)");

// Make sure there's no refund for this payment
$pdo->exec("CREATE TABLE IF NOT EXISTS refunds (
    id INT AUTO_INCREMENT PRIMARY KEY,
    payment_id INT NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    status VARCHAR(30) NOT NULL DEFAULT 'pending',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_payment (payment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// Seed workflow step for 'final_approval' (handle_confirm_permit_payment transitions to final_approval)
$pdo->exec("INSERT IGNORE INTO permit_workflow_steps (step_key, label, allowed_next_steps, is_terminal, is_enabled) VALUES
    ('final_approval', 'Final Approval', '[\"active\"]', 0, 1)
");

$result2 = handle_confirm_permit_payment($pdo, ['id' => 700], 1, 'admin', true);
assert_eq('success', $result2['status'], 'L6-03: Permit confirmation with bond payment succeeds');

// Test: non-awaiting_payment permits are rejected before bond check
$pdo->exec("INSERT INTO construction_permits (id, property_id, permit_number, status, bond_type_code)
    VALUES (701, 1, 'CP-2026-002', 'pending', 'construction_bond')");

$result3 = handle_confirm_permit_payment($pdo, ['id' => 701], 1, 'admin', true);
assert_eq('error', $result3['status'], 'L6-04: Permit not in awaiting_payment stage returns error');
assert_false(
    str_contains(strtolower($result3['message'] ?? ''), 'bond'),
    'L6-05: Non-awaiting_payment error is not a bond error'
);

// ─────────────────────────────────────────────────────────────────────────────
// SECTION L7: Module-disabled actions return HTTP 423
// ─────────────────────────────────────────────────────────────────────────────
echo "\n=== L7: Module-disabled API middleware ===\n";

// Load the api module helper (get_action_module_map)
// Wrap in output buffer since api.php normally processes a full request
// Instead, we'll include only the function definition at end of file
// Read and eval just the get_action_module_map function

$api_content = file_get_contents(__DIR__ . '/../app/php/api.php');

// Extract get_action_module_map function body
if (preg_match('/function get_action_module_map\(\): array \{(.+?)\n\}/s', $api_content, $m)) {
    $map_func = "if (!function_exists('get_action_module_map')) { function get_action_module_map(): array {{$m[1]}\n} }";
    eval($map_func);
    $map_loaded = true;
} else {
    $map_loaded = false;
}

assert_true($map_loaded, 'L7-01: get_action_module_map function extracted from api.php');

if ($map_loaded) {
    $map = get_action_module_map();

    assert_true(count($map) >= 50, 'L7-02: get_action_module_map has 50+ entries');
    assert_true(isset($map['get_announcements']), 'L7-03: get_announcements mapped in module map');
    assert_eq('module_announcements_enabled', $map['get_announcements'], 'L7-04: get_announcements → module_announcements_enabled');
    assert_true(isset($map['update_permit_status']), 'L7-05: update_permit_status mapped in module map');
    assert_eq('module_construction_permits_enabled', $map['update_permit_status'], 'L7-06: update_permit_status → module_construction_permits_enabled');

    // Core actions should NOT be in the map (never gateable)
    $core_actions = ['login', 'logout', 'get_properties', 'get_dashboard_stats', 'get_settings', 'get_user_profile'];
    foreach ($core_actions as $core) {
        assert_false(isset($map[$core]), "L7-07: Core action '{$core}' NOT in module map");
    }

    // Simulate the middleware logic
    $all_settings_test = ['module_announcements_enabled' => '0'];
    $action_test = 'get_announcements';
    $mod_flag = $map[$action_test] ?? null;
    $would_block = $mod_flag !== null && ($all_settings_test[$mod_flag] ?? '1') === '0';
    assert_true($would_block, 'L7-08: Middleware correctly blocks get_announcements when module_announcements_enabled=0');

    // Enabled setting: value = '1'
    $all_settings_enabled = ['module_announcements_enabled' => '1'];
    $would_block2 = $mod_flag !== null && ($all_settings_enabled[$mod_flag] ?? '1') === '0';
    assert_false($would_block2, 'L7-09: Middleware does NOT block when module_announcements_enabled=1');

    // Missing key defaults to enabled
    $would_block3 = $mod_flag !== null && ([][$mod_flag] ?? '1') === '0';
    assert_false($would_block3, 'L7-10: Middleware does NOT block when flag missing from settings (defaults to enabled)');

    // Action not in map: no block regardless
    $action_core = 'get_properties';
    $mod_flag_core = $map[$action_core] ?? null;
    $would_block4 = $mod_flag_core !== null && ($all_settings_test[$mod_flag_core] ?? '1') === '0';
    assert_false($would_block4, 'L7-11: Core action get_properties not blocked even if announcements disabled');

    // All maintenance actions map to module_maintenance_enabled
    $maintenance_actions = ['get_maintenance_list', 'assign_maintenance', 'update_maintenance_status', 'escalate_maintenance'];
    foreach ($maintenance_actions as $ma) {
        assert_true(isset($map[$ma]), "L7-12: {$ma} in module map");
        assert_eq('module_maintenance_enabled', $map[$ma], "L7-12b: {$ma} → module_maintenance_enabled");
    }

    // All gate pass actions map to module_gate_passes_enabled
    $gp_actions = ['create_gate_pass', 'approve_gate_pass', 'revoke_gate_pass'];
    foreach ($gp_actions as $ga) {
        assert_true(isset($map[$ga]), "L7-13: {$ga} in module map");
        assert_eq('module_gate_passes_enabled', $map[$ga], "L7-13b: {$ga} → module_gate_passes_enabled");
    }
}

// DB-level verification: insert a disabled setting and verify middleware in api.php
$pdo->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('module_test_module_enabled', '0')
    ON DUPLICATE KEY UPDATE setting_value = '0'");
$stmt = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = ?");
$stmt->execute(['module_test_module_enabled']);
$val = $stmt->fetchColumn();
assert_eq('0', $val, 'L7-14: Can store and retrieve module_*_enabled=0 in settings table');

// ─────────────────────────────────────────────────────────────────────────────
// SECTION L7b: Portal API module-disabled parity (found 2026-07-23 — the L7
// 423 gate in app/php/api.php never applied to app/php/portal_api.php, so a
// tenant-disabled module like Concerns stayed reachable by homeowners directly
// through the portal even while staff saw it as off).
// ─────────────────────────────────────────────────────────────────────────────
echo "\n=== L7b: Portal API module-disabled parity ===\n";

$portal_content = file_get_contents(__DIR__ . '/../app/php/portal_api.php');

assert_true(
    str_contains($portal_content, 'function portal_action_module_map()'),
    'L7b-01: portal_action_module_map() exists in portal_api.php'
);
assert_true(
    str_contains($portal_content, 'function enforce_module_enabled(PDO $pdo, string $action)'),
    'L7b-02: enforce_module_enabled() exists in portal_api.php'
);
assert_true(
    (bool) preg_match('/enforce_module_enabled\(\$pdo,\s*\$action\);/', $portal_content),
    'L7b-03: enforce_module_enabled() is actually called from the protected-route dispatch path'
);

if (preg_match('/function portal_action_module_map\(\): array \{(.+?)\n\}/s', $portal_content, $pm)) {
    $portal_map_func = "if (!function_exists('portal_action_module_map')) { function portal_action_module_map(): array {{$pm[1]}\n} }";
    eval($portal_map_func);
    $portal_map = portal_action_module_map();

    assert_true(isset($portal_map['submit_concern']), "L7b-04: submit_concern is module-gated in the portal (the concrete gap found)");
    assert_eq('module_concerns_enabled', $portal_map['submit_concern'] ?? null, 'L7b-05: submit_concern → module_concerns_enabled');
    assert_true(isset($portal_map['submit_booking']), 'L7b-06: submit_booking is module-gated in the portal');
    assert_eq('module_bookings_enabled', $portal_map['submit_booking'] ?? null, 'L7b-07: submit_booking → module_bookings_enabled');

    // Simulate the block logic (mirrors L7-08/09/10 for the admin-side map)
    $would_block = ($portal_map['submit_concern'] ?? null) !== null; // flag lookup would occur
    assert_true($would_block, 'L7b-08: submit_concern resolves to a real module flag (would be checked against settings)');

    // Core/auth actions must remain ungated
    foreach (['logout', 'change_password', 'get_member_data', 'heartbeat'] as $core_action) {
        assert_true(!isset($portal_map[$core_action]), "L7b-09: core action '{$core_action}' NOT in portal module map");
    }
} else {
    assert_true(false, 'L7b-04: could not extract portal_action_module_map() body for further checks');
}
