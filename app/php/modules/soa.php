<?php
declare(strict_types=1);

/**
 * SOA (Statement of Account) Module
 *
 * Handles: SOA PDF generation (single & bulk), recipient retrieval,
 * SOA email sending with test mode support.
 */

require_once __DIR__ . '/soa_templates.php';

// ── Generate SOA PDF ─────────────────────────────────────────────────────────

function handle_generate_soa_pdf(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $property_id = (int)($_GET['id'] ?? 0);
    if ($property_id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Property ID is required.'];
    }

    $soa_data = get_soa_data_for_property($pdo, $property_id);
    if (!$soa_data) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Property not found or no SOA data.'];
    }

    $settings = get_all_settings($pdo);

    // Resolve SOA template for this property's standing
    $template = null;
    if (function_exists('resolve_soa_template')) {
        $template = resolve_soa_template($pdo, $soa_data['property']);
    }

    $pdf_path = generate_soa_pdf($soa_data, $settings, $template);

    if (!$pdf_path || !file_exists($pdf_path)) {
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to generate SOA PDF.'];
    }

    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="SOA-Blk' . (int)($soa_data['property']['block'] ?? 0) . '-Lot' . (int)($soa_data['property']['lot'] ?? 0) . '.pdf"');
    header('Content-Length: ' . filesize($pdf_path));
    readfile($pdf_path);
    @unlink($pdf_path);
    exit;
}

// ── Generate Bulk SOA PDF ────────────────────────────────────────────────────

function handle_generate_bulk_soa_pdf_filtered(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $stmt = $pdo->query(
        "SELECT p.* FROM properties p
         JOIN owners o ON p.owner_id = o.id
         WHERE p.buyers_acceptance_date IS NOT NULL
           AND p.buyers_acceptance_date > '1970-01-01'
           AND (p.model IS NULL OR p.model NOT LIKE '%CONSOLIDATED%')
           AND (p.consolidated_with_id IS NULL OR p.consolidated_with_id = 0)
         ORDER BY p.block + 0, p.lot + 0"
    );
    $properties = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($properties)) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'No eligible properties found.'];
    }

    $settings = get_all_settings($pdo);
    if (!ensure_tcpdf()) {
        http_response_code(500);
        return ['status' => 'error', 'message' => 'PDF library is not available on this server.'];
    }
    $pdf = new TCPDF('P', 'mm', array(215.9, 139.7), true, 'UTF-8', false);
    $pdf->SetCreator('HOA Management System');
    $pdf->SetTitle('Bulk Statement of Account');
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->SetAutoPageBreak(false, 0);

    $first = true;
    foreach ($properties as $prop) {
        $soa_data = get_soa_data_for_property($pdo, (int)$prop['id']);
        if (!$soa_data) {
            continue;
        }

        // Resolve SOA template per property standing
        $template = null;
        if (function_exists('resolve_soa_template')) {
            $template = resolve_soa_template($pdo, $soa_data['property']);
        }

        if (!$first) {
            $pdf->AddPage();
        }
        _render_soa_page($pdf, $soa_data, $settings, $template);
        $first = false;
    }

    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="Bulk-SOA-' . date('Y-m-d') . '.pdf"');
    $pdf->Output('Bulk-SOA-' . date('Y-m-d') . '.pdf', 'I');
    exit;
}

// ── Get Recipients for Bulk SOA ──────────────────────────────────────────────

function handle_get_recipients_for_bulk_soa(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $stmt = $pdo->query(
        "SELECT p.id, p.block, p.lot,
                o.first_name, o.last_name, o.email,
                ha.soa_email_opt_in
         FROM properties p
         JOIN owners o ON p.owner_id = o.id
         LEFT JOIN homeowner_accounts ha ON ha.property_id = p.id
         WHERE o.email IS NOT NULL AND o.email != ''
           AND p.buyers_acceptance_date IS NOT NULL
           AND p.buyers_acceptance_date > '1970-01-01'
           AND (p.model IS NULL OR p.model NOT LIKE '%CONSOLIDATED%')
           AND (p.consolidated_with_id IS NULL OR p.consolidated_with_id = 0)
           AND (ha.soa_email_opt_in IS NULL OR ha.soa_email_opt_in = 1)
         ORDER BY p.block + 0, p.lot + 0"
    );
    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

// ── Get Recipients for Bulk SOA by Month ─────────────────────────────────────

function handle_get_recipients_for_bulk_soa_by_month(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $month = (int)($_GET['month'] ?? 0);
    $year  = (int)($_GET['year'] ?? 0);

    if ($month < 1 || $month > 12 || $year < 2000) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Valid month and year are required.'];
    }

    $stmt = $pdo->prepare(
        "SELECT DISTINCT p.id, p.block, p.lot,
                o.first_name, o.last_name, o.email,
                ha.soa_email_opt_in
         FROM properties p
         JOIN owners o ON p.owner_id = o.id
         JOIN arrears a ON a.property_id = p.id
         LEFT JOIN homeowner_accounts ha ON ha.property_id = p.id
         WHERE o.email IS NOT NULL AND o.email != ''
           AND a.status = 'unpaid' AND a.month = ? AND a.year = ?
           AND (p.model IS NULL OR p.model NOT LIKE '%CONSOLIDATED%')
           AND (p.consolidated_with_id IS NULL OR p.consolidated_with_id = 0)
           AND (ha.soa_email_opt_in IS NULL OR ha.soa_email_opt_in = 1)
         ORDER BY p.block + 0, p.lot + 0"
    );
    $stmt->execute([$month, $year]);
    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

// ── Send SOA Email ───────────────────────────────────────────────────────────

function handle_send_soa_email(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $property_id = (int)($data['property_id'] ?? 0);
    $message     = trim($data['message'] ?? '');
    $test_email  = trim($data['test_email'] ?? '');

    if ($property_id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Property ID is required.'];
    }

    // Resolve email address
    if (!empty($test_email)) {
        if (!filter_var($test_email, FILTER_VALIDATE_EMAIL)) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Invalid test email address.'];
        }
        $to_email = $test_email;
        $is_test  = true;
    } else {
        $email_stmt = $pdo->prepare(
            "SELECT o.email FROM properties p
             JOIN owners o ON p.owner_id = o.id WHERE p.id = ?"
        );
        $email_stmt->execute([$property_id]);
        $to_email = $email_stmt->fetchColumn();
        if (empty($to_email) || !filter_var($to_email, FILTER_VALIDATE_EMAIL)) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'No valid email address on file for this property.'];
        }
        $is_test = false;
    }

    // Generate SOA PDF
    $soa_data = get_soa_data_for_property($pdo, $property_id);
    if (!$soa_data) {
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to generate SOA data.'];
    }

    $settings = get_all_settings($pdo);

    // Resolve SOA template for this property's standing
    $template = null;
    if (function_exists('resolve_soa_template')) {
        $template = resolve_soa_template($pdo, $soa_data['property']);
    }

    $pdf_path = generate_soa_pdf($soa_data, $settings, $template);
    if (!$pdf_path || !file_exists($pdf_path)) {
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to generate SOA PDF.'];
    }

    // Build email
    $hoa_name   = $settings['website_title'] ?? 'HOA Management';
    $block      = (string)($soa_data['property']['block'] ?? '');
    $lot        = (string)($soa_data['property']['lot'] ?? '');
    $owner_name = trim(($soa_data['property']['first_name'] ?? '') . ' ' . ($soa_data['property']['last_name'] ?? ''));
    $subject    = ($is_test ? '[TEST] ' : '') . "Statement of Account - Blk {$block} Lot {$lot}";

    $body_parts = [];
    $body_parts[] = "Dear " . htmlspecialchars($owner_name, ENT_QUOTES) . ",";
    $body_parts[] = "";
    $body_parts[] = "Please find attached your Statement of Account for Blk {$block} Lot {$lot}.";
    if (!empty($soa_data['no_charges_note'])) {
        // First dues month is still ahead: say when billing starts so a zero balance is not a surprise.
        $body_parts[] = htmlspecialchars((string)$soa_data['no_charges_note'], ENT_QUOTES);
    }
    if (!empty($message)) {
        $body_parts[] = "";
        $body_parts[] = nl2br(htmlspecialchars($message, ENT_QUOTES));
    }
    $body_parts[] = "";
    $body_parts[] = "<div style='background:#fff3cd;border:1px solid #ffc107;padding:12px;border-radius:6px;margin:10px 0;'>";
    $body_parts[] = "<strong>⚠ Payment Reminder:</strong> Please ensure your monthly dues are settled on or before the due date to avoid penalties.";
    $body_parts[] = "</div>";
    $body_parts[] = "";
    $body_parts[] = "Best regards,<br>" . htmlspecialchars($hoa_name, ENT_QUOTES);
    $html_body = implode("<br>", $body_parts);

    $settings = array_merge($settings, get_effective_smtp_settings($pdo));
    if (!ensure_phpmailer() || empty($settings['smtp_host']) || empty($settings['smtp_user'])) {
        @unlink($pdf_path);
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Email is not configured.'];
    }

    try {
        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        $mail->setFrom($settings['smtp_user'], $settings['company_name'] ?? $hoa_name);
        $mail->addAddress($to_email, $owner_name);
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = get_email_template($subject, $html_body, $settings);
        $mail->addAttachment($pdf_path, "SOA-Blk{$block}-Lot{$lot}.pdf");
        send_mail_with_fallback($mail, $settings);
    } catch (\Throwable $e) {
        @unlink($pdf_path);
        error_log('SOA email failed: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to send email.'];
    }

    @unlink($pdf_path);

    log_action($pdo, $user_id, 'SOA_EMAIL_SEND', "SOA email sent for Blk {$block} Lot {$lot} to {$to_email}" . ($is_test ? ' (TEST)' : ''));
    return ['status' => 'success', 'message' => 'SOA email sent successfully.'];
}
