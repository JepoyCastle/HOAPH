<?php
declare(strict_types=1);

/**
 * SOA Templates Module
 *
 * CRUD handlers for customisable SOA payment-note and reminder text.
 * Each tenant may have up to three templates:
 *   - 'default'    — used for all SOAs unless overridden
 *   - 'delinquent' — used when the property standing is delinquent
 *   - 'on_terms'   — used when the property is on payment terms
 */

// ── Allowed standing types ───────────────────────────────────────────────────
define('SOA_TEMPLATE_STANDING_TYPES', ['default', 'delinquent', 'on_terms']);

// ── Get SOA Templates ────────────────────────────────────────────────────────

/**
 * Return all SOA templates for this tenant.
 *
 * @param PDO   $pdo     Tenant database handle
 * @param array $data    Request data (unused)
 * @param int   $user_id Authenticated user ID
 * @param string $role   User role
 * @param bool  $granted Whether custom permissions granted access
 * @return array{status: string, data?: list<array{id: int, standing_type: string,
 *               payment_note_line1: string, payment_note_line2: string,
 *               reminder_1: string, reminder_2: string, reminder_3: string,
 *               reminder_4: string, reminder_5: string, reminder_6: string,
 *               updated_at: string}>}
 */
function handle_get_soa_templates(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    try {
        $stmt = $pdo->query(
            "SELECT id, standing_type,
                    payment_note_line1, payment_note_line2,
                    reminder_1, reminder_2, reminder_3,
                    reminder_4, reminder_5, reminder_6,
                    updated_at
             FROM soa_templates
             ORDER BY FIELD(standing_type, 'default', 'delinquent', 'on_terms')"
        );
        return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
    } catch (\Throwable $e) {
        error_log('SOA Templates – get: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to load SOA templates.'];
    }
}

// ── Save (Upsert) SOA Template ───────────────────────────────────────────────

/**
 * Create or update an SOA template.
 *
 * Uses INSERT … ON DUPLICATE KEY UPDATE to ensure idempotency.
 *
 * @param PDO   $pdo     Tenant database handle
 * @param array $data    Request body with standing_type, payment_note_line1/2, reminder_1..6
 * @param int   $user_id Authenticated user ID
 * @param string $role   User role
 * @param bool  $granted Whether custom permissions granted access
 * @return array{status: string, message: string}
 */
function handle_save_soa_template(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    // --- Input validation ---------------------------------------------------
    $raw_standing = $data['standing_type'] ?? '';
    $standing_type = trim(is_scalar($raw_standing) ? (string)$raw_standing : '');
    if (!in_array($standing_type, SOA_TEMPLATE_STANDING_TYPES, true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid standing type. Allowed: default, delinquent, on_terms.'];
    }

    $fields = [
        'payment_note_line1' => 80,
        'payment_note_line2' => 80,
        'reminder_1'         => 500,
        'reminder_2'         => 500,
        'reminder_3'         => 500,
        'reminder_4'         => 500,
        'reminder_5'         => 500,
        'reminder_6'         => 500,
    ];

    $values = [];
    foreach ($fields as $key => $maxLen) {
        $raw = $data[$key] ?? '';
        $val = trim(is_scalar($raw) ? (string)$raw : '');
        if (mb_strlen($val) > $maxLen) {
            http_response_code(400);
            return [
                'status'  => 'error',
                'message' => "{$key} exceeds maximum length of {$maxLen} characters.",
            ];
        }
        $values[$key] = $val;
    }

    // --- Upsert -------------------------------------------------------------
    try {
        $sql = "INSERT INTO soa_templates
                    (standing_type,
                     payment_note_line1, payment_note_line2,
                     reminder_1, reminder_2, reminder_3,
                     reminder_4, reminder_5, reminder_6,
                     created_by, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
                ON DUPLICATE KEY UPDATE
                    payment_note_line1 = VALUES(payment_note_line1),
                    payment_note_line2 = VALUES(payment_note_line2),
                    reminder_1         = VALUES(reminder_1),
                    reminder_2         = VALUES(reminder_2),
                    reminder_3         = VALUES(reminder_3),
                    reminder_4         = VALUES(reminder_4),
                    reminder_5         = VALUES(reminder_5),
                    reminder_6         = VALUES(reminder_6),
                    updated_at         = NOW()";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            $standing_type,
            $values['payment_note_line1'],
            $values['payment_note_line2'],
            $values['reminder_1'],
            $values['reminder_2'],
            $values['reminder_3'],
            $values['reminder_4'],
            $values['reminder_5'],
            $values['reminder_6'],
            $user_id,
        ]);

        log_action($pdo, $user_id, 'soa_template_save', "Saved SOA template: {$standing_type}");

        return ['status' => 'success', 'message' => 'SOA template saved.'];
    } catch (\Throwable $e) {
        error_log('SOA Templates – save: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to save SOA template.'];
    }
}

// ── Delete SOA Template Override ─────────────────────────────────────────────

/**
 * Delete a standing-type override template.
 *
 * The 'default' template cannot be deleted — only its content can be updated.
 *
 * @param PDO   $pdo     Tenant database handle
 * @param array $data    Request body with standing_type
 * @param int   $user_id Authenticated user ID
 * @param string $role   User role
 * @param bool  $granted Whether custom permissions granted access
 * @return array{status: string, message: string}
 */
function handle_delete_soa_template(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $raw_standing = $data['standing_type'] ?? '';
    $standing_type = trim(is_scalar($raw_standing) ? (string)$raw_standing : '');
    if (!in_array($standing_type, SOA_TEMPLATE_STANDING_TYPES, true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid standing type.'];
    }

    if ($standing_type === 'default') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'The default template cannot be deleted. Update it instead.'];
    }

    try {
        $stmt = $pdo->prepare("DELETE FROM soa_templates WHERE standing_type = ?");
        $stmt->execute([$standing_type]);

        log_action($pdo, $user_id, 'soa_template_delete', "Deleted SOA template override: {$standing_type}");

        return ['status' => 'success', 'message' => 'SOA template override removed.'];
    } catch (\Throwable $e) {
        error_log('SOA Templates – delete: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to delete SOA template.'];
    }
}

// ── Preview SOA Template ─────────────────────────────────────────────────────

/**
 * Generate a sample SOA PDF using the specified template data.
 *
 * Renders dummy billing data so the user can preview payment note and reminders
 * without needing a real property.
 *
 * @param PDO   $pdo     Tenant database handle
 * @param array $data    Request body with template fields (same shape as save)
 * @param int   $user_id Authenticated user ID
 * @param string $role   User role
 * @param bool  $granted Whether custom permissions granted access
 * @return array{status: string, message?: string}
 */
function handle_preview_soa_template(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    // Build a template array from the request data (same validation as save)
    $fields = [
        'payment_note_line1' => 80,
        'payment_note_line2' => 80,
        'reminder_1'         => 500,
        'reminder_2'         => 500,
        'reminder_3'         => 500,
        'reminder_4'         => 500,
        'reminder_5'         => 500,
        'reminder_6'         => 500,
    ];

    $template = [];
    foreach ($fields as $key => $maxLen) {
        $raw = $data[$key] ?? '';
        $val = trim(is_scalar($raw) ? (string)$raw : '');
        if (mb_strlen($val) > $maxLen) {
            http_response_code(400);
            return [
                'status'  => 'error',
                'message' => "{$key} exceeds maximum length of {$maxLen} characters.",
            ];
        }
        $template[$key] = $val;
    }

    // Dummy SOA data for preview
    $settings = get_all_settings($pdo);
    $today = new \DateTime();

    $soa_data = [
        'property' => [
            'block'      => '1',
            'lot'        => '1',
            'first_name' => 'Juan',
            'last_name'  => 'Dela Cruz',
            'model'      => 'Sample Model',
            'status'     => 'Occupied',
        ],
        'current_bill'        => '1500.00',
        'previous_balance'    => '3000.00',
        'payments_this_month' => '1500.00',
        'total_due'           => '3000.00',
        'period_covered'      => $today->format('F') . ' 1-' . $today->format('t, Y'),
        'due_date'            => $today->format('F t, Y'),
        'statement_date'      => $today->format('F j, Y'),
        'current_bill_period' => $today->format('F Y'),
        'current_bill_months' => $today->format('M Y'),
        'payment_period_label'=> 'Sample Period',
        'payment_cutoff_date' => $today->format('M j, Y'),
    ];

    $pdf_path = generate_soa_pdf($soa_data, $settings, $template);

    if (!$pdf_path || !file_exists($pdf_path)) {
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to generate preview PDF.'];
    }

    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="SOA-Template-Preview.pdf"');
    header('Content-Length: ' . filesize($pdf_path));
    readfile($pdf_path);
    @unlink($pdf_path);
    exit;
}

// ── Template Resolution (used by SOA generators) ─────────────────────────────

/**
 * Resolve the best-matching SOA template for a given property.
 *
 * Resolution order:
 *   1. Standing-specific override (delinquent / on_terms) if it exists
 *   2. 'default' template
 *   3. null (caller falls back to hardcoded text)
 *
 * @param PDO   $pdo      Tenant database handle
 * @param array $property Property row (must include has_payment_terms, membership_fee_paid,
 *                        buyers_acceptance_date, and unpaid arrears info)
 * @return array|null Template row or null if table doesn't exist / is empty
 */
function resolve_soa_template(PDO $pdo, array $property): ?array
{
    try {
        $stmt = $pdo->query(
            "SELECT standing_type,
                    payment_note_line1, payment_note_line2,
                    reminder_1, reminder_2, reminder_3,
                    reminder_4, reminder_5, reminder_6
             FROM soa_templates"
        );
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        // Table may not exist yet (migration not run); silently fall back
        return null;
    }

    if (empty($rows)) {
        return null;
    }

    // Index by standing_type
    $templates = [];
    foreach ($rows as $row) {
        $templates[$row['standing_type']] = $row;
    }

    // Determine property standing
    $standing = determine_property_standing_for_soa($pdo, $property);

    // Return override if it exists, else default
    if ($standing !== 'default' && isset($templates[$standing])) {
        return $templates[$standing];
    }

    return $templates['default'] ?? null;
}

/**
 * Determine property standing for SOA template resolution.
 *
 * Mirrors the canonical standing logic in database.php → calculate_standing_as_of().
 *
 * @param PDO   $pdo      Tenant database handle
 * @param array $property Property row from the properties table (p.*)
 * @return string 'default' | 'delinquent' | 'on_terms'
 */
function determine_property_standing_for_soa(PDO $pdo, array $property): string
{
    $pid = (int)($property['id'] ?? 0);
    if ($pid <= 0) {
        return 'default';
    }

    // N/A properties (no buyers_acceptance_date) always use default template
    $bad = (string)($property['buyers_acceptance_date'] ?? '');
    if (empty($bad) || $bad === '0000-00-00') {
        return 'default';
    }

    // Check membership fee
    $is_membership_unpaid = empty($property['membership_fee_paid'])
        || (int)$property['membership_fee_paid'] === 0;

    // Count unpaid arrear months
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM arrears WHERE property_id = ? AND status = 'unpaid'"
    );
    $stmt->execute([$pid]);
    $unpaid_months = (int)$stmt->fetchColumn();

    // Get delinquency threshold from settings
    $threshold_stmt = $pdo->prepare(
        "SELECT setting_value FROM settings WHERE setting_key = 'delinquency_threshold'"
    );
    $threshold_stmt->execute();
    $threshold = (int)($threshold_stmt->fetchColumn() ?: 4);

    // Balance check (sum of unpaid arrears)
    $balance_stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(amount), 0) FROM arrears WHERE property_id = ? AND status = 'unpaid'"
    );
    $balance_stmt->execute([$pid]);
    $balance = (float)$balance_stmt->fetchColumn();

    $is_delinquent = ($unpaid_months >= $threshold && $balance > 0.01) || $is_membership_unpaid;

    if (!$is_delinquent) {
        return 'default';
    }

    // Check for active payment terms
    $terms_stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM payment_terms
         WHERE property_id = ? AND status = 'active'"
    );
    $terms_stmt->execute([$pid]);
    $has_terms = (int)$terms_stmt->fetchColumn() > 0;

    return $has_terms ? 'on_terms' : 'delinquent';
}
