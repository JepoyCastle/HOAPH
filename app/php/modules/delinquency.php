<?php
declare(strict_types=1);

/**
 * Delinquency Module
 *
 * Handles: Delinquent list, standing snapshots/trends, property standing history,
 * delinquency snapshot PDF, bulk delinquent letter PDF+ZIP, delinquent recipients, email.
 */

// L1: load gate-pass revocation helper when available (may already be loaded)
if (!function_exists('revoke_gate_passes_for_delinquent_property')) {
    $gp_module = __DIR__ . '/gate_passes.php';
    if (file_exists($gp_module)) {
        require_once $gp_module;
    }
}

// ── Get Delinquents List ─────────────────────────────────────────────────────

/**
 * Build delinquent property rows from canonical standing calculation.
 *
 * @return array<int, array<string,mixed>>
 */
function get_canonical_delinquent_rows(PDO $pdo, ?string $as_of_date = null): array {
    $as_of_date = $as_of_date ?? date('Y-m-d');
    $standing_data = calculate_standing_as_of($pdo, $as_of_date);

    $delinquent = array_values(array_filter(
        $standing_data,
        static fn(array $row): bool => (($row['standing'] ?? '') === 'delinquent')
    ));

    if (empty($delinquent)) {
        return [];
    }

    $byProperty = [];
    foreach ($delinquent as $row) {
        $byProperty[(int)$row['property_id']] = $row;
    }

    $ids = array_keys($byProperty);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));

    $stmt = $pdo->prepare(
        "SELECT p.id AS property_id, p.block, p.lot,
                o.first_name, o.last_name, o.email, o.phone
         FROM properties p
         LEFT JOIN owners o ON p.owner_id = o.id
         WHERE p.id IN ({$placeholders})"
    );
    $stmt->execute($ids);

    $rows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $meta) {
        $pid = (int)$meta['property_id'];
        $s = $byProperty[$pid] ?? null;
        if (!$s) {
            continue;
        }

        $rows[] = [
            'id' => $pid,
            'property_id' => $pid,
            'block' => $meta['block'] ?? '',
            'lot' => $meta['lot'] ?? '',
            'first_name' => $meta['first_name'] ?? '',
            'last_name' => $meta['last_name'] ?? '',
            'email' => $meta['email'] ?? '',
            'phone' => $meta['phone'] ?? '',
            'unpaid_months' => (int)($s['unpaid_months'] ?? 0),
            'current_balance' => (float)($s['balance'] ?? 0),
            'total_arrears' => (float)($s['total_arrears'] ?? 0),
            'standing' => $s['standing'] ?? 'delinquent',
        ];
    }

    usort($rows, static function (array $a, array $b): int {
        $ab = (float)($a['block'] ?? 0);
        $bb = (float)($b['block'] ?? 0);
        if ($ab === $bb) {
            return (float)($a['lot'] ?? 0) <=> (float)($b['lot'] ?? 0);
        }
        return $ab <=> $bb;
    });

    return $rows;
}

function handle_get_delinquents_list(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    return ['status' => 'success', 'data' => get_canonical_delinquent_rows($pdo)];
}

// ── Get Delinquency Snapshot Dates (legacy) ──────────────────────────────────

function handle_get_delinquency_snapshot_dates(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    return ['status' => 'success', 'data' => []];
}

// ── Get Delinquency Snapshot ─────────────────────────────────────────────────

function handle_get_delinquency_snapshot(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $date = $_GET['date'] ?? date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid date format.'];
    }

    $standing_data = calculate_standing_as_of($pdo, $date);

    $summary = ['delinquent' => 0, 'good_standing' => 0, 'on_terms' => 0, 'total' => 0];
    foreach ($standing_data as $row) {
        $s = $row['standing'] ?? 'good_standing';
        if (isset($summary[$s])) {
            $summary[$s]++;
        }
        $summary['total']++;
    }

    return ['status' => 'success', 'data' => $standing_data, 'summary' => $summary, 'snapshot_date' => $date];
}

// ── Generate Delinquency Snapshot ────────────────────────────────────────────

function handle_generate_delinquency_snapshot(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $date = $data['date'] ?? date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid date format.'];
    }

    $standing_data = calculate_standing_as_of($pdo, $date);

    $summary = ['delinquent' => 0, 'good_standing' => 0, 'on_terms' => 0, 'total' => 0];
    $revoked_total = 0;

    foreach ($standing_data as $row) {
        $s = $row['standing'] ?? 'good_standing';
        if (isset($summary[$s])) {
            $summary[$s]++;
        }
        $summary['total']++;

        // L1 fix: revoke active contractor/move_in passes for delinquent properties
        if ($s === 'delinquent') {
            $pid = (int)($row['property_id'] ?? 0);
            if ($pid > 0 && function_exists('revoke_gate_passes_for_delinquent_property')) {
                try {
                    $revoked_total += revoke_gate_passes_for_delinquent_property($pdo, $pid, $user_id);
                } catch (\Throwable $e) {
                    error_log("[L1] Gate pass revoke failed for property {$pid}: " . $e->getMessage());
                }
            }
        }
    }

    return [
        'status'        => 'success',
        'summary'       => $summary,
        'snapshot_date' => $date,
        'passes_revoked'=> $revoked_total,
    ];
}

// ── Get Property Standing History ────────────────────────────────────────────

function handle_get_property_standing_history(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $property_id = (int)($_GET['property_id'] ?? 0);
    if ($property_id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Property ID is required.'];
    }

    $ledger = hoa_load_property_standing_ledger($pdo, $property_id);
    if ($ledger === null) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Property not found.'];
    }

    $arr_stmt = $pdo->prepare(
        "SELECT DISTINCT CONCAT(year, '-', LPAD(month, 2, '0'), '-01') AS event_date
         FROM arrears WHERE property_id = ? AND status != 'voided' ORDER BY event_date"
    );
    $arr_stmt->execute([$property_id]);
    $arrears_dates = $arr_stmt->fetchAll(PDO::FETCH_COLUMN);

    $pay_stmt = $pdo->prepare(
        "SELECT DISTINCT payment_date AS event_date FROM payments
         WHERE property_id = ? AND LOWER(payment_type) IN ('monthly_dues','monthly dues')
         ORDER BY payment_date"
    );
    $pay_stmt->execute([$property_id]);
    $payment_dates = $pay_stmt->fetchAll(PDO::FETCH_COLUMN);

    $all_dates = array_unique(array_merge($arrears_dates, $payment_dates));
    sort($all_dates);

    if (empty($all_dates)) {
        return ['status' => 'success', 'data' => [], 'property_id' => $property_id];
    }

    $history = [];
    $last_standing = null;

    foreach ($all_dates as $date) {
        $row = calculate_standing_for_property($pdo, $property_id, (string)$date, $ledger);
        if ($row === null) {
            continue;
        }

        $standing = (string)($row['standing'] ?? 'good_standing');
        if ($standing === $last_standing) {
            continue;
        }

        $history[] = [
            'snapshot_date'       => $date,
            'standing'            => $standing,
            'unpaid_months'       => (int)($row['unpaid_months'] ?? 0),
            'total_arrears'       => max(0, (float)($row['total_arrears'] ?? 0)),
            'membership_fee_paid' => (int)($row['membership_fee_paid'] ?? 1),
            'has_payment_terms'   => (int)($row['has_payment_terms'] ?? 0),
        ];
        $last_standing = $standing;
    }

    $today = date('Y-m-d');
    if (empty($history) || end($history)['snapshot_date'] !== $today) {
        $row = calculate_standing_for_property($pdo, $property_id, $today, $ledger);
        $current_standing = (string)($row['standing'] ?? 'good_standing');
        if ($current_standing !== $last_standing) {
            $history[] = [
                'snapshot_date'       => $today,
                'standing'            => $current_standing,
                'unpaid_months'       => (int)($row['unpaid_months'] ?? 0),
                'total_arrears'       => max(0, (float)($row['total_arrears'] ?? 0)),
                'membership_fee_paid' => (int)($row['membership_fee_paid'] ?? 1),
                'has_payment_terms'   => (int)($row['has_payment_terms'] ?? 0),
            ];
        }
    }

    return ['status' => 'success', 'data' => $history, 'property_id' => $property_id];
}

// ── Get Standing Trend ───────────────────────────────────────────────────────

function handle_get_standing_trend(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $months = (int)($_GET['months'] ?? 12);
    $months = max(3, min(24, $months));

    $trend = calculate_standing_trend($pdo, $months);
    return ['status' => 'success', 'data' => $trend];
}

// ── Print Delinquency Snapshot PDF ───────────────────────────────────────────

function handle_print_delinquency_snapshot_pdf(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $date    = $_GET['date'] ?? date('Y-m-d');
    $filter  = $_GET['standing'] ?? 'all';

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invalid date format.'];
    }
    if (!in_array($filter, ['delinquent', 'good_standing', 'on_terms', 'all'], true)) {
        $filter = 'all';
    }

    $standing_data = calculate_standing_as_of($pdo, $date);
    if ($filter !== 'all') {
        $standing_data = array_filter($standing_data, fn($r) => ($r['standing'] ?? 'good_standing') === $filter);
        $standing_data = array_values($standing_data);
    }

    $settings = get_all_settings($pdo);
    $hoa_name = $settings['website_title'] ?? 'HOA Management';
    $logo_path = dirname(__DIR__, 2) . '/uploads/logo.png';

    if (!ensure_tcpdf()) {
        http_response_code(500);
        return ['status' => 'error', 'message' => 'PDF library is not available on this server.'];
    }
    $pdf = new TCPDF('L', 'mm', 'A4', true, 'UTF-8', false);
    $pdf->SetCreator('HOA Management System');
    $pdf->SetTitle('Delinquency Snapshot - ' . $date);
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->SetAutoPageBreak(true, 15);
    $pdf->SetMargins(10, 10, 10);

    $label_map = [
        'delinquent' => 'DELINQUENT', 'good_standing' => 'GOOD STANDING',
        'on_terms' => 'ON PAYMENT TERMS', 'all' => 'ALL PROPERTIES',
    ];
    $filter_label = $label_map[$filter] ?? 'ALL';

    $pdf->AddPage();

    // Header with logo
    if (file_exists($logo_path)) {
        $pdf->Image($logo_path, 10, 5, 20, 20, '', '', '', true, 300);
    }
    $pdf->SetFont('helvetica', 'B', 14);
    $pdf->SetXY(35, 8);
    $pdf->Cell(0, 8, $hoa_name, 0, 1);
    $pdf->SetFont('helvetica', '', 10);
    $pdf->SetXY(35, 16);
    $pdf->Cell(0, 6, "Delinquency Snapshot as of {$date} - {$filter_label}", 0, 1);
    $pdf->Ln(10);

    // Table header
    $col_widths = [10, 30, 60, 30, 45, 40, 55];
    $headers = ['#', 'BLK/LOT', 'HOMEOWNER', 'UNPAID MOS.', 'TOTAL ARREARS', 'STANDING', 'CONTACT'];

    $pdf->SetFont('helvetica', 'B', 8);
    $pdf->SetFillColor(51, 51, 51);
    $pdf->SetTextColor(255, 255, 255);
    foreach ($headers as $i => $h) {
        $pdf->Cell($col_widths[$i], 7, $h, 1, 0, 'C', true);
    }
    $pdf->Ln();
    $pdf->SetTextColor(0, 0, 0);
    $pdf->SetFont('helvetica', '', 7);

    $row_num = 0;
    foreach ($standing_data as $row) {
        $row_num++;
        if ($pdf->GetY() > 180) {
            $pdf->AddPage();
            $pdf->SetFont('helvetica', 'B', 8);
            $pdf->SetFillColor(51, 51, 51);
            $pdf->SetTextColor(255, 255, 255);
            foreach ($headers as $i => $h) {
                $pdf->Cell($col_widths[$i], 7, $h, 1, 0, 'C', true);
            }
            $pdf->Ln();
            $pdf->SetTextColor(0, 0, 0);
            $pdf->SetFont('helvetica', '', 7);
        }

        $fill = ($row_num % 2 === 0);
        if ($fill) {
            $pdf->SetFillColor(245, 245, 245);
        }

        $block_lot = 'Blk ' . ($row['block'] ?? '') . ' Lot ' . ($row['lot'] ?? '');
        $owner_name = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
        $unpaid = (string)($row['unpaid_months'] ?? 0);
        $arrears = number_format((float)($row['total_arrears'] ?? $row['balance'] ?? 0), 2);
        $standing_label = strtoupper(str_replace('_', ' ', $row['standing'] ?? 'GOOD STANDING'));
        $contact = $row['email'] ?? $row['phone'] ?? '';

        $pdf->Cell($col_widths[0], 6, (string)$row_num, 1, 0, 'C', $fill);
        $pdf->Cell($col_widths[1], 6, $block_lot, 1, 0, 'C', $fill);
        $pdf->Cell($col_widths[2], 6, $owner_name, 1, 0, 'L', $fill);
        $pdf->Cell($col_widths[3], 6, $unpaid, 1, 0, 'C', $fill);
        $pdf->Cell($col_widths[4], 6, $arrears, 1, 0, 'R', $fill);
        $pdf->Cell($col_widths[5], 6, $standing_label, 1, 0, 'C', $fill);
        $pdf->Cell($col_widths[6], 6, $contact, 1, 0, 'L', $fill);
        $pdf->Ln();
    }

    // Page numbers
    $page_count = $pdf->getNumPages();
    for ($i = 1; $i <= $page_count; $i++) {
        $pdf->setPage($i);
        $pdf->SetFont('helvetica', '', 7);
        $pdf->SetXY(250, 200);
        $pdf->Cell(0, 5, "Page {$i} of {$page_count}", 0, 0, 'R');
    }

    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="Delinquency-Snapshot-' . $date . '.pdf"');
    $pdf->Output('Delinquency-Snapshot-' . $date . '.pdf', 'I');
    exit;
}

// ── Generate Bulk Delinquent Letters PDF (ZIP) ───────────────────────────────

function handle_generate_bulk_delinquent_pdf(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    return _generate_delinquent_zip($pdo, $user_id);
}

function handle_generate_bulk_delinquent_letters_pdf(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    return _generate_delinquent_zip($pdo, $user_id);
}

/**
 * Shared logic for bulk delinquent letter generation into ZIP archive.
 */
function _generate_delinquent_zip(PDO $pdo, int $user_id): array {
        $delinquents = get_canonical_delinquent_rows($pdo);

    if (empty($delinquents)) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'No delinquent properties found.'];
    }

    $tmp_dir = sys_get_temp_dir() . '/hoa_delinquent_' . uniqid();
    mkdir($tmp_dir, 0755, true);
    $zip_path = $tmp_dir . '/delinquent_letters.zip';

    $zip = new \ZipArchive();
    if ($zip->open($zip_path, \ZipArchive::CREATE) !== true) {
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to create ZIP archive.'];
    }

    $settings = get_all_settings($pdo);
    foreach ($delinquents as $d) {
        $details = get_full_property_details($pdo, (int)$d['id']);
        if (!$details) {
            continue;
        }
        // Fix: generator signature is (PDO $pdo, array $data, array $settings) — pass $pdo first
        $pdf_path = generate_delinquent_letter_pdf($pdo, $details, $settings);
        if ($pdf_path && file_exists($pdf_path)) {
            $filename = "Delinquent-Letter-Blk{$d['block']}-Lot{$d['lot']}.pdf";
            $zip->addFile($pdf_path, $filename);
        }
    }

    $zip->close();

    if (!file_exists($zip_path)) {
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to generate ZIP.'];
    }

    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="Delinquent-Letters-' . date('Y-m-d') . '.zip"');
    header('Content-Length: ' . filesize($zip_path));
    readfile($zip_path);

    // Cleanup temp files
    array_map('unlink', glob($tmp_dir . '/*'));
    @rmdir($tmp_dir);
    exit;
}

// ── Generate Single Delinquent Letter PDF ────────────────────────────────────

function handle_generate_delinquent_letter_pdf(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $property_id = (int)($_GET['id'] ?? 0);
    if ($property_id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Property ID is required.'];
    }

    $details = get_full_property_details($pdo, $property_id);
    if (!$details || (float)($details['total_arrears'] ?? 0) <= 0) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Property not found or has no outstanding arrears.'];
    }

    $settings = get_all_settings($pdo);
    // Fix: generator signature is (PDO $pdo, array $data, array $settings) — pass $pdo first
    $pdf_path = generate_delinquent_letter_pdf($pdo, $details, $settings);

    if (!$pdf_path || !file_exists($pdf_path)) {
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to generate delinquent letter PDF.'];
    }

    $block = $details['block'] ?? '';
    $lot   = $details['lot'] ?? '';
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="Delinquent-Letter-Blk' . $block . '-Lot' . $lot . '.pdf"');
    header('Content-Length: ' . filesize($pdf_path));
    readfile($pdf_path);
    @unlink($pdf_path);
    exit;
}

// ── Get Delinquent Recipients ────────────────────────────────────────────────

function handle_get_delinquent_recipients(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $rows = array_values(array_filter(
        get_canonical_delinquent_rows($pdo),
        static fn(array $row): bool => !empty($row['email'])
    ));

    return ['status' => 'success', 'data' => $rows];
}

// ── Send Delinquent Letter Email ─────────────────────────────────────────────

function handle_send_delinquent_letter_email(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $property_id = (int)($data['property_id'] ?? 0);
    $message     = trim($data['message'] ?? '');

    if ($property_id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Property ID is required.'];
    }

    $details = get_full_property_details($pdo, $property_id);
    if (!$details) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Property not found.'];
    }
    $row = calculate_standing_for_property($pdo, $property_id, date('Y-m-d'));
    $isDelinquent = (($row['standing'] ?? '') === 'delinquent');

    if (!$isDelinquent) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Property is not delinquent.'];
    }

    $email = $details['email'] ?? '';
    if (empty($email)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'No email address on file.'];
    }

    // Generate SOA PDF for attachment
    $soa_data = get_soa_data_for_property($pdo, $property_id);
    $settings = get_all_settings($pdo);
    $pdf_path = generate_soa_pdf($soa_data, $settings);

    if (!$pdf_path || !file_exists($pdf_path)) {
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to generate SOA PDF.'];
    }

    $hoa_name   = $settings['website_title'] ?? 'HOA Management';
    $block      = $details['block'] ?? '';
    $lot        = $details['lot'] ?? '';
    $owner_name = trim(($details['first_name'] ?? '') . ' ' . ($details['last_name'] ?? ''));
    $subject    = "Notice of Delinquency - Blk {$block} Lot {$lot}";
    $total      = number_format((float)($details['total_arrears'] ?? 0), 2);
    $unpaid     = $details['unpaid_months'] ?? 0;

    $body = "Dear " . htmlspecialchars($owner_name, ENT_QUOTES) . ",<br><br>";
    $body .= "This is to formally inform you that your account for <strong>Blk {$block} Lot {$lot}</strong> ";
    $body .= "has an outstanding balance of <strong>PHP {$total}</strong> covering <strong>{$unpaid} month(s)</strong> of unpaid dues.<br><br>";
    if (!empty($message)) {
        $body .= nl2br(htmlspecialchars($message, ENT_QUOTES)) . "<br><br>";
    }
    $body .= "Please settle your obligations at your earliest convenience to avoid further penalties.<br><br>";
    $body .= "Attached is your Statement of Account for your reference.<br><br>";
    $body .= "Best regards,<br>" . htmlspecialchars($hoa_name, ENT_QUOTES);

    $settings = array_merge($settings, get_effective_smtp_settings($pdo));
    if (!ensure_phpmailer() || empty($settings['smtp_host']) || empty($settings['smtp_user'])) {
        @unlink($pdf_path);
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Email is not configured.'];
    }

    try {
        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        $mail->setFrom($settings['smtp_user'], $settings['company_name'] ?? $hoa_name);
        $mail->addAddress($email, $owner_name);
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = get_email_template($subject, $body, $settings);
        $mail->addAttachment($pdf_path, "SOA-Blk{$block}-Lot{$lot}.pdf");
        send_mail_with_fallback($mail, $settings);
    } catch (\Throwable $e) {
        @unlink($pdf_path);
        error_log('Delinquency email failed: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to send email.'];
    }

    @unlink($pdf_path);

    log_action($pdo, $user_id, 'DELINQUENT_EMAIL_SEND', "Delinquency notice sent for Blk {$block} Lot {$lot} to {$email}");
    return ['status' => 'success', 'message' => 'Delinquency notice sent successfully.'];
}
