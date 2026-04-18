<?php
declare(strict_types=1);

/**
 * Unit tests for app/php/modules/documents.php
 *
 * Covers: get, save (upload), delete.
 * Note: save always fails in tests because validate_and_upload_file stub returns error.
 * We test the upload-error path and exercise get/delete with pre-inserted data.
 */

require_once __DIR__ . '/test_bootstrap.php';

// ── Schema patches ───────────────────────────────────────────────
echo "=== PATCH: documents schema ===\n";
foreach ([
    'original_filename' => "VARCHAR(255) DEFAULT NULL",
    'is_public'         => "TINYINT(1) DEFAULT 1",
    'uploaded_at'       => "DATETIME DEFAULT CURRENT_TIMESTAMP",
] as $col => $def) {
    $chk = $pdo->query("SHOW COLUMNS FROM documents LIKE '{$col}'")->fetchAll();
    if (empty($chk)) {
        $pdo->exec("ALTER TABLE documents ADD COLUMN {$col} {$def}");
    }
}
echo "  Done.\n\n";

require_once __DIR__ . '/../app/php/modules/documents.php';

$ADMIN = 1;

// ── 1. Get documents (empty) ─────────────────────────────────────
$r = handle_get_documents($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Get documents empty');
assert_count(0, $r['data'], 'No documents yet');

// ── 2. Save without file fails gracefully ────────────────────────
$r = handle_save_document($pdo, [], $ADMIN, 'superadmin', true);
assert_eq('error', $r['status'], 'Upload without file returns error');

// ── 3. Seed a document directly for get/delete tests ─────────────
$pdo->exec("INSERT INTO documents (title, category, file_path, original_filename, is_public)
            VALUES ('HOA Rules', 'governance', '/docs/rules.pdf', 'rules.pdf', 1)");
$docId = (int)$pdo->lastInsertId();

$r = handle_get_documents($pdo, [], $ADMIN, 'superadmin', true);
assert_count(1, $r['data'], 'One document after insert');
assert_eq('HOA Rules', $r['data'][0]['title'], 'Title matches');
assert_eq('rules.pdf', $r['data'][0]['original_filename'], 'Original filename matches');

// ── 4. Delete document ───────────────────────────────────────────
$r = handle_delete_document($pdo, ['id' => $docId], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Delete document');

$r = handle_get_documents($pdo, [], $ADMIN, 'superadmin', true);
assert_count(0, $r['data'], 'No documents after delete');

// ── 5. Delete non-existent (no error, just silently deletes 0 rows) ──
$r = handle_delete_document($pdo, ['id' => 9999], $ADMIN, 'superadmin', true);
assert_eq('success', $r['status'], 'Delete non-existent is silent');

// ── 6. Audit trail ──────────────────────────────────────────────
$log = $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'DOCUMENT%'")->fetchColumn();
assert_true((int)$log >= 1, 'Document audit trail exists');

print_results();
