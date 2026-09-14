<?php
declare(strict_types=1);

/**
 * Documents module.
 *
 * Upload, list, and delete HOA documents.
 */

/**
 * Get all documents.
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_documents(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    // authz fix: defense-in-depth — deny read to roles lacking the 'documents'
    // permission so private (is_public=0) docs and file paths are not exposed.
    if (!$granted && $role !== 'superadmin') {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'You do not have permission to perform this action.'];
    }

    $stmt = $pdo->query(
        "SELECT id, title, category, description, file_path, original_filename, is_public, uploaded_at
         FROM documents ORDER BY title ASC"
    );
    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

/**
 * Save (upload) a new document.
 *
 * @return array{status: string, message: string}
 */
function handle_save_document(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $upload = validate_and_upload_file('document_file', allowed_document_mimes(), 'documents');
    if ($upload['status'] !== 'success') {
        http_response_code(400);
        return $upload;
    }

    $isPublic    = (int)($_POST['is_public'] ?? 1);
    $description = trim($_POST['description'] ?? '');

    $pdo->prepare(
        "INSERT INTO documents (title, category, description, file_path, original_filename, is_public)
         VALUES (?, ?, ?, ?, ?, ?)"
    )->execute([
        $_POST['title'] ?? $upload['original'],
        $_POST['category'] ?? 'general',
        $description ?: null,
        $upload['path'],
        $upload['original'],
        $isPublic,
    ]);

    log_action($pdo, $user_id, 'DOCUMENT_UPLOAD', "Uploaded document: " . ($_POST['title'] ?? $upload['original']));
    return ['status' => 'success', 'message' => 'Document uploaded.'];
}

/**
 * Delete a document and its file.
 *
 * @return array{status: string, message: string}
 */
function handle_delete_document(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($data['id'] ?? 0);

    $stmt = $pdo->prepare("SELECT file_path FROM documents WHERE id = ?");
    $stmt->execute([$id]);
    $filePath = $stmt->fetchColumn();
    if ($filePath) {
        delete_uploaded_file($filePath);
    }

    $pdo->prepare("DELETE FROM documents WHERE id = ?")->execute([$id]);
    log_action($pdo, $user_id, 'DOCUMENT_DELETE', "Deleted document ID: {$id}");
    return ['status' => 'success', 'message' => 'Document deleted.'];
}
