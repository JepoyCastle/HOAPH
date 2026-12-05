<?php

declare(strict_types=1);

/******************************************************************************
 * PDF GENERATORS (Boot Module)
 *
 * Loaded at boot by api.php. Provides PDF generation for:
 *   - Statement of Account (SOA) — single & bulk
 *   - Bond / Payment Receipt — 80 mm thermal format
 *   - Delinquent Notice Letter — two-page with arrears breakdown
 *   - Bulk Letter Template — placeholder-driven, one page per property
 *   - General Letter — single-page, no recipient replacement
 *   - Attendance Sheet — dynamic columns with standing filter
 *   - PDF Merging — FPDI primary, Ghostscript fallback
 *
 * All PDF functions require the TCPDF class to be loaded beforehand.
 * Email template function lives in modules/email.php (not duplicated here).
 ******************************************************************************/

//=============================================================================
// SOA PDF
//=============================================================================

/**
 * Generate a Statement of Account PDF for a single property.
 *
 * @param array{property: array, period_covered: string, due_date: string} $soa_data
 * @return string|null Path to temporary PDF file, or null on failure
 */
function generate_soa_pdf(array $soa_data, array $settings, ?array $template = null): ?string
{
    if (!ensure_tcpdf()) {
        return null;
    }

    $pdf = new TCPDF(PDF_PAGE_ORIENTATION, PDF_UNIT, 'LETTER', true, 'UTF-8', false);
    $pdf->SetCreator('HOA Management System');
    $pdf->SetAuthor($settings['company_name'] ?? 'HOA');
    $pdf->SetTitle('Statement of Account');
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);

    _render_soa_page($pdf, $soa_data, $settings, $template);

    $block = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($soa_data['property']['block'] ?? '0'));
    $lot   = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($soa_data['property']['lot'] ?? '0'));

    $filepath = sys_get_temp_dir() . '/SOA_Blk' . $block . '_Lot' . $lot . '_' . time() . '.pdf';
    $pdf->Output($filepath, 'F');
    return $filepath;
}

//=============================================================================
// BOND RECEIPT PDF (80 mm thermal)
//=============================================================================

/**
 * Generate a compact bond payment receipt.
 *
 * @param array{owner_name: string, payment_type: string, amount: string|float} $payment_data
 * @return string|null Path to temporary PDF file
 */
function generate_bond_receipt_pdf(array $payment_data, array $settings): ?string
{
    if (!ensure_tcpdf()) {
        return null;
    }

    $pdf = new TCPDF('P', 'mm', [80, 200], true, 'UTF-8', false);
    $pdf->SetCreator('HOA Management System');
    $pdf->SetAuthor($settings['company_name'] ?? 'HOA');
    $pdf->SetTitle('Payment Receipt');
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->SetMargins(5, 5, 5);
    $pdf->SetAutoPageBreak(true, 5);
    $pdf->AddPage();

    // Logo
    $logo_path = !empty($settings['logo'])
        ? dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . $settings['logo']
        : '';
    if ($logo_path !== '' && file_exists($logo_path)) {
        try {
            $pdf->Image($logo_path, 28, 8, 25, 0, '', '', '', false, 300, '', false, false, 0);
            $pdf->SetY($pdf->getImageRBY() + 3);
        } catch (\Exception $e) {
            $pdf->SetY(10);
        }
    } else {
        $pdf->SetY(10);
    }

    // Company header
    $pdf->SetFont('helvetica', 'B', 10);
    $pdf->Cell(0, 5, strtoupper($settings['company_name'] ?? 'HOA'), 0, 1, 'C');
    $pdf->SetFont('helvetica', '', 7);
    $pdf->MultiCell(0, 3, $settings['hoa_address'] ?? '', 0, 'C');
    $pdf->Cell(0, 3, 'TIN: ' . ($settings['tin_id'] ?? 'N/A'), 0, 1, 'C');
    $pdf->Ln(2);

    // Receipt type
    $pay_type     = (string)($payment_data['payment_type'] ?? '');
    $receipt_type  = $payment_data['receipt_type']
        ?? (stripos($pay_type, 'bond') !== false ? 'AR' : 'OR');
    $receipt_label = $receipt_type === 'AR' ? 'ACKNOWLEDGEMENT RECEIPT' : 'PAYMENT RECEIPT';
    $pdf->SetFont('helvetica', 'B', 9);
    $pdf->Cell(0, 5, $receipt_label, 0, 1, 'C');
    $pdf->Ln(1);

    // Receipt details
    $pdf->SetFont('helvetica', '', 8);
    $pdf->Cell(0, 4, $receipt_type . ' #: ' . ($payment_data['or_number'] ?? 'N/A'), 0, 1);
    $pay_ts = strtotime((string)($payment_data['payment_date'] ?? 'now')) ?: time();
    $pdf->Cell(0, 4, 'Date: ' . date('F j, Y', $pay_ts), 0, 1);
    $pdf->Ln(1);

    // Recipient
    $pdf->Cell(0, 4, 'Received from:', 0, 1);
    $pdf->SetFont('helvetica', 'B', 8);
    $pdf->Cell(0, 4, strtoupper((string)($payment_data['owner_name'] ?? '')), 0, 1);
    $pdf->SetFont('helvetica', '', 8);
    $block = $payment_data['block'] ?? $payment_data['property']['block'] ?? 'N/A';
    $lot   = $payment_data['lot'] ?? $payment_data['property']['lot'] ?? 'N/A';
    $pdf->Cell(0, 4, 'Block ' . $block . ' Lot ' . $lot, 0, 1);
    $pdf->Ln(1);

    $pdf->Cell(0, 4, 'Payment Type: ' . ucwords(str_replace('_', ' ', $pay_type)), 0, 1);
    $pdf->Ln(1);

    // Amount
    $pdf->SetFont('helvetica', 'B', 10);
    $pdf->Cell(0, 5, 'Amount: PHP ' . number_format((float)($payment_data['amount'] ?? 0), 2), 0, 1);
    $pdf->Ln(2);

    $pdf->SetFont('helvetica', '', 7);
    $pdf->MultiCell(0, 3, 'Thank you for your payment!', 0, 'C');

    $filepath = sys_get_temp_dir() . '/Receipt_' . ($payment_data['or_number'] ?? time()) . '.pdf';
    $pdf->Output($filepath, 'F');
    return $filepath;
}

//=============================================================================
// PAYMENT RECEIPT PDF (80 mm thermal)
//=============================================================================

/**
 * Generate an official payment receipt with cashier info.
 *
 * @param array{owner_name: string, payment_type: string, amount: string|float, cashier_name?: string} $payment_data
 * @return string|null Path to temporary PDF file
 */
function generate_payment_receipt_pdf(array $payment_data, array $settings): ?string
{
    if (!ensure_tcpdf()) {
        return null;
    }

    $pdf = new TCPDF('P', 'mm', [80, 200], true, 'UTF-8', false);
    $pdf->SetCreator('HOA Management System');
    $pdf->SetAuthor($settings['company_name'] ?? 'HOA');
    $pdf->SetTitle('Official Payment Receipt');
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->SetMargins(5, 5, 5);
    $pdf->SetAutoPageBreak(true, 5);
    $pdf->AddPage();

    // Logo
    $logo_path = !empty($settings['logo'])
        ? dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . $settings['logo']
        : '';
    if ($logo_path !== '' && file_exists($logo_path)) {
        try {
            $pdf->Image($logo_path, 28, 8, 25, 0, '', '', '', false, 300, '', false, false, 0);
            $pdf->SetY($pdf->getImageRBY() + 3);
        } catch (\Exception $e) {
            $pdf->SetY(10);
        }
    } else {
        $pdf->SetY(10);
    }

    // Company header
    $pdf->SetFont('helvetica', 'B', 10);
    $pdf->Cell(0, 5, strtoupper($settings['company_name'] ?? 'HOA'), 0, 1, 'C');
    $pdf->SetFont('helvetica', '', 7);
    $pdf->MultiCell(0, 3, $settings['hoa_address'] ?? '', 0, 'C');
    $pdf->Cell(0, 3, 'TIN: ' . ($settings['tin_id'] ?? 'N/A'), 0, 1, 'C');
    $pdf->Ln(2);

    // Receipt type
    $pay_type     = (string)($payment_data['payment_type'] ?? '');
    $receipt_type  = $payment_data['receipt_type']
        ?? (stripos($pay_type, 'bond') !== false ? 'AR' : 'OR');
    $receipt_label = $receipt_type === 'AR' ? 'ACKNOWLEDGEMENT RECEIPT' : 'OFFICIAL RECEIPT';
    $pdf->SetFont('helvetica', 'B', 9);
    $pdf->Cell(0, 5, $receipt_label, 0, 1, 'C');
    $pdf->Ln(1);

    // Receipt details
    $pdf->SetFont('helvetica', '', 8);
    $pdf->Cell(0, 4, $receipt_type . ' #: ' . ($payment_data['or_number'] ?? 'N/A'), 0, 1);
    $pay_ts = strtotime((string)($payment_data['payment_date'] ?? 'now')) ?: time();
    $pdf->Cell(0, 4, 'Date: ' . date('F j, Y', $pay_ts), 0, 1);
    $pdf->Ln(1);

    // Recipient
    $pdf->Cell(0, 4, 'Received from:', 0, 1);
    $pdf->SetFont('helvetica', 'B', 8);
    $pdf->Cell(0, 4, strtoupper((string)($payment_data['owner_name'] ?? '')), 0, 1);
    $pdf->SetFont('helvetica', '', 8);
    $block = $payment_data['block'] ?? $payment_data['property']['block'] ?? 'N/A';
    $lot   = $payment_data['lot'] ?? $payment_data['property']['lot'] ?? 'N/A';
    $pdf->Cell(0, 4, 'Block ' . $block . ' Lot ' . $lot, 0, 1);
    $pdf->Ln(1);

    $pdf->Cell(0, 4, 'Payment Type: ' . ucwords(str_replace('_', ' ', $pay_type)), 0, 1);
    $pdf->Ln(1);

    // Amount
    $pdf->SetFont('helvetica', 'B', 10);
    $pdf->Cell(0, 5, 'Amount: PHP ' . number_format((float)($payment_data['amount'] ?? 0), 2), 0, 1);
    $pdf->Ln(1);

    // Cashier
    $pdf->SetFont('helvetica', '', 7);
    $pdf->Cell(0, 4, 'Received by: ' . ($payment_data['cashier_name'] ?? 'N/A'), 0, 1);
    $pdf->Ln(2);

    $pdf->SetFont('helvetica', '', 7);
    $pdf->MultiCell(0, 3, 'Thank you for your payment! Please keep this receipt for your records.', 0, 'C');

    $filepath = sys_get_temp_dir() . '/Receipt_' . ($payment_data['or_number'] ?? time()) . '.pdf';
    $pdf->Output($filepath, 'F');
    return $filepath;
}

//=============================================================================
// DELINQUENT NOTICE LETTER PDF
//=============================================================================

/**
 * Generate a two-page delinquent notice letter with arrears breakdown.
 *
 * Page 1: formal notice letter.
 * Page 2: attachment table of unpaid monthly dues.
 *
 * @param array{owner_name: string, owner_last_name: string, property: array, total_arrears: string|float} $data
 * @return string|null Path to temporary PDF file
 */
function generate_delinquent_letter_pdf(PDO $pdo, array $data, array $settings): ?string
{
    if (!ensure_tcpdf()) {
        return null;
    }

    $pdf = new TCPDF(PDF_PAGE_ORIENTATION, PDF_UNIT, 'LETTER', true, 'UTF-8', false);
    $pdf->SetCreator('HOA Management System');
    $pdf->SetAuthor($settings['company_name'] ?? 'HOA');
    $pdf->SetTitle('Notice of Delinquency');
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);

    // --- PAGE 1: THE LETTER ---
    $pdf->AddPage();
    $pdf->SetMargins(18, 12, 18);
    $pageWidth = $pdf->getPageWidth();

    // Header (logo centred + company info)
    $logo_path = !empty($settings['logo'])
        ? dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . $settings['logo']
        : '';
    $logoWidth = 38;
    $logoX = ($pageWidth - $logoWidth) / 2;
    if ($logo_path !== '' && file_exists($logo_path)) {
        try {
            $pdf->Image($logo_path, $logoX, 10, $logoWidth, 0, '', '', '', false, 300, '', false, false, 0);
            $pdf->SetY($pdf->getImageRBY() + 1);
        } catch (\Exception $e) {
            $pdf->SetY(12);
        }
    } else {
        $pdf->SetY(12);
    }

    $companyName = htmlspecialchars($settings['company_name'] ?? 'Homeowners Association');
    $pdf->SetFont('helvetica', 'B', 11);
    $pdf->Cell(0, 6, strtoupper($settings['company_name'] ?? 'Homeowners Association'), 0, 1, 'C');
    $pdf->SetFont('helvetica', '', 8);
    $pdf->Cell(
        0,
        4,
        $settings['hoa_address'] ?? '',
        0,
        1,
        'C'
    );
    $pdf->Cell(0, 4, 'TIN: ' . ($settings['tin_id'] ?? 'N/A'), 0, 1, 'C');

    // Separator
    $pdf->Ln(2);
    $pdf->SetDrawColor(180, 180, 180);
    $pdf->Line(18, $pdf->GetY(), $pageWidth - 18, $pdf->GetY());
    $pdf->Ln(3);

    // Date (right-aligned)
    $pdf->SetFont('helvetica', '', 10);
    $pdf->Cell(0, 5, date('F j, Y'), 0, 1, 'R');
    $pdf->Ln(2);

    // Recipient
    $pdf->SetFont('helvetica', 'B', 10);
    $pdf->Cell(0, 5, strtoupper((string)($data['owner_name'] ?? '')), 0, 1);
    $pdf->SetFont('helvetica', '', 10);
    $pdf->Cell(0, 5, 'Block ' . ($data['property']['block'] ?? '') . ' Lot ' . ($data['property']['lot'] ?? ''), 0, 1);
    $pdf->Cell(0, 5, $settings['hoa_address'] ?? '', 0, 1);
    $pdf->Ln(3);

    // Title
    $pdf->SetFont('helvetica', 'B', 12);
    $pdf->Cell(0, 7, 'NOTICE OF DELINQUENCY', 0, 1, 'C');
    $pdf->Ln(2);

    // Letter body
    $pdf->SetFont('helvetica', '', 10);
    $pdf->MultiCell(0, 5, 'Dear Mr./Ms. ' . htmlspecialchars((string)($data['owner_last_name'] ?? '')) . ',', 0, 'L');
    $pdf->Ln(1);

    $block   = htmlspecialchars((string)($data['property']['block'] ?? ''));
    $lot     = htmlspecialchars((string)($data['property']['lot'] ?? ''));
    $balance = number_format((float)($data['total_arrears'] ?? 0), 2);
    $hoaName = htmlspecialchars($settings['company_name'] ?? 'Homeowners Association');
    $hoaEmail = htmlspecialchars($settings['hoa_contact_email'] ?? $settings['smtp_user'] ?? '');

    $body_html = '
    <p style="line-height: 1.3; text-align: justify;">
        We hope this letter finds you well. Based on our records, the account for your property at
        <strong>Block ' . $block . ' Lot ' . $lot . '</strong> currently reflects an
        <strong>outstanding balance of PHP ' . $balance . '</strong> in unpaid monthly association dues.
        A detailed breakdown is provided on the following page for your reference.
    </p>
    <p style="line-height: 1.3; text-align: justify;">
        As a valued member of <strong>' . $hoaName . '</strong>, your monthly dues directly support
        the upkeep, security, and improvement of our shared community — including road maintenance, common area care,
        street lighting, waste management, and other essential services that benefit all homeowners.
    </p>
    <p style="line-height: 1.3; text-align: justify;">
        We respectfully remind you that the obligation to pay association dues is established under
        <strong>Republic Act No. 9904</strong> (Magna Carta for Homeowners and Homeowners\' Associations),
        which recognizes the duty of every member to contribute to the common expenses of the association.
        This obligation is likewise reflected in the <strong>Deed of Restrictions</strong> and the membership
        agreements executed upon acquisition of your property within the subdivision.
    </p>
    <p style="line-height: 1.3; text-align: justify;">
        We understand that circumstances may sometimes make timely payments challenging. Should you need assistance,
        we are open to discussing a <strong>payment arrangement</strong> that works for your situation.
        Please do not hesitate to visit or contact the HOA office so we can find a workable solution together.
    </p>
    <p style="line-height: 1.3; text-align: justify;">
        If you have already settled this balance, we sincerely apologize for any inconvenience and kindly ask
        that you present your proof of payment to our office so we may update our records accordingly.
    </p>
    <p style="line-height: 1.3; text-align: justify;">
        Your cooperation and continued partnership in building a well-maintained and harmonious community are
        deeply appreciated. Thank you for your prompt attention to this matter.
    </p>';
    $pdf->writeHTML($body_html, true, false, true, false, '');
    $pdf->Ln(6);

    // Closing
    $pdf->SetFont('helvetica', '', 10);
    $pdf->MultiCell(0, 5, 'Respectfully yours,', 0, 'L');
    $pdf->Ln(1);
    $pdf->SetFont('helvetica', 'B', 10);
    $pdf->Cell(0, 5, 'HOA Administration', 0, 1);
    $pdf->SetFont('helvetica', '', 8);
    $pdf->Cell(0, 4, $settings['company_name'] ?? 'Homeowners Association', 0, 1);
    $pdf->Ln(3);

    // Payment & contact info
    $pdf->SetDrawColor(180, 180, 180);
    $pdf->Line(18, $pdf->GetY(), $pageWidth - 18, $pdf->GetY());
    $pdf->Ln(2);
    $contact_html = '
    <p style="line-height: 1.3; font-size: 8.5pt; text-align: center;">
        <strong>Payment Options:</strong> Pay only through the official channels published by your homeowners association.<br/>
        Do not give cash or transfers to anyone who is not an authorized officer.<br/>
        <strong>Email:</strong> ' . $hoaEmail . '
    </p>';
    $pdf->writeHTML($contact_html, true, false, true, false, '');

    // --- PAGE 2: ARREARS ATTACHMENT ---
    $pdf->AddPage();
    $pdf->SetMargins(20, 25, 20);

    $pdf->SetFont('helvetica', 'B', 11);
    $pdf->Cell(0, 10, 'Attachment: Breakdown of Outstanding Dues', 0, 1, 'C');
    $pdf->Ln(5);
    $pdf->SetFont('helvetica', '', 11);
    $pdf->setCellHeightRatio(1.5);
    $pdf->Write(
        5,
        'The following table provides a detailed breakdown of the unpaid monthly dues '
        . 'contributing to the total outstanding balance mentioned in the notice.'
    );
    $pdf->Ln(10);

    // Build arrears table
    $unpaid = get_unpaid_arrears($pdo, (int)($data['property']['id'] ?? 0));

    $arrears_html = '
    <table cellpadding="5" border="1" style="border-collapse: collapse;">
        <thead>
            <tr style="background-color: #f0f0f0; font-weight: bold;">
                <td style="width: 55%;">Month/Year</td>
                <td style="width: 45%; text-align: right;">Amount</td>
            </tr>
        </thead>
        <tbody>';

    foreach ($unpaid as $arrear) {
        $month_ts = strtotime(($arrear['year'] ?? '2000') . '-' . ($arrear['month'] ?? '1') . '-01') ?: 0;
        $month_name = date('F Y', $month_ts);
        $arrears_html .= '<tr>'
            . '<td style="width: 55%;">' . htmlspecialchars($month_name) . '</td>'
            . '<td style="width: 45%; text-align: right;">PHP '
            . number_format((float)($arrear['amount'] ?? 0), 2) . '</td>'
            . '</tr>';
    }

    $arrears_html .= '<tr style="background-color: #f0f0f0; font-weight: bold;">'
        . '<td style="width: 55%;">TOTAL</td>'
        . '<td style="width: 45%; text-align: right; color: #cc0000;">PHP '
        . number_format((float)($data['total_arrears'] ?? 0), 2) . '</td>'
        . '</tr>';
    $arrears_html .= '</tbody></table>';

    $pdf->writeHTML($arrears_html, true, false, true, false, '');
    $pdf->Ln(5);

    // Output
    $prop_block = $data['property']['block'] ?? '0';
    $prop_lot   = $data['property']['lot'] ?? '0';
    $filepath = sys_get_temp_dir()
        . '/DelinquentLetter_Blk' . $prop_block . '_Lot' . $prop_lot . '_' . time() . '.pdf';
    $pdf->Output($filepath, 'F');
    return $filepath;
}

//=============================================================================
// BULK SOA PDF
//=============================================================================

/**
 * Generate a multi-page PDF with one SOA page per property.
 *
 * @param array[] $soa_data_array Array of SOA data sets from get_soa_data_for_property()
 * @return string|null Path to temporary PDF file
 */
function generate_bulk_soa_pdf(array $soa_data_array, array $settings): ?string
{
    if (!ensure_tcpdf()) {
        return null;
    }

    $pdf = new TCPDF(PDF_PAGE_ORIENTATION, PDF_UNIT, 'LETTER', true, 'UTF-8', false);
    $pdf->SetCreator('HOA Management System');
    $pdf->SetAuthor($settings['company_name'] ?? 'HOA');
    $pdf->SetTitle('Bulk Statement of Accounts');
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);

    foreach ($soa_data_array as $soa_data) {
        _render_soa_page($pdf, $soa_data, $settings);
    }

    $filepath = sys_get_temp_dir() . '/BulkSOA_' . time() . '.pdf';
    $pdf->Output($filepath, 'F');
    return $filepath;
}

//=============================================================================
// SOA PAGE RENDERER (Internal Helper)
//=============================================================================

/**
 * Render a single SOA page into an existing TCPDF instance.
 *
 * Uses custom Calibri fonts (must be installed in TCPDF fonts directory).
 * Falls back gracefully if fonts are missing.
 *
 * @param TCPDF      $pdf      TCPDF instance to render into
 * @param array      $soa_data SOA billing data from get_soa_data_for_property()
 * @param array      $settings Tenant settings row
 * @param array|null $template Optional template override (payment_note_line1/2, reminder_1..6)
 */
function _render_soa_page(TCPDF $pdf, array $soa_data, array $settings, ?array $template = null): void
{
    $pdf->AddPage();
    $pdf->SetMargins(8, 4, 8);
    $pdf->SetAutoPageBreak(false, 0);

    // --- Header: Logo + Company Info ---
    $logo_path = !empty($settings['logo'])
        ? dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . $settings['logo']
        : '';

    // Fall back to downloading logo_url if local file is missing
    if (empty($logo_path) || !file_exists($logo_path)) {
        $logo_url = $settings['logo_url'] ?? '';
        if (!empty($logo_url)) {
            $tmp_logo = sys_get_temp_dir() . '/hoa_logo_' . md5($logo_url) . '.png';
            if (!file_exists($tmp_logo)) {
                $img_data = (filter_var($logo_url, FILTER_VALIDATE_URL) && preg_match('/^https?:\/\//i', $logo_url))
                    ? @file_get_contents($logo_url)
                    : false;
                if ($img_data !== false) {
                    @file_put_contents($tmp_logo, $img_data);
                }
            }
            if (file_exists($tmp_logo)) {
                $logo_path = $tmp_logo;
            }
        }
    }

    if (!empty($logo_path) && file_exists($logo_path)) {
        // Fixed-size logo box: scale the image proportionally to fit within a
        // fixed width x height and center it, so tall/portrait logos no longer
        // balloon down the page. The header height stays constant regardless
        // of the source image's aspect ratio.
        $page_width = $pdf->getPageWidth();
        $logo_box_w = 48;  // max width  (mm)
        $logo_box_h = 16;  // fixed height (mm) — kept small & proportional to the title
        $logo_y     = 6;
        $logo_x     = ($page_width - $logo_box_w) / 2;
        $pdf->Image(
            $logo_path,
            $logo_x,
            $logo_y,
            $logo_box_w,
            $logo_box_h,
            '',
            '',
            'T',
            false,
            300,
            '',
            false,
            false,
            0,
            'CM',   // fitbox: scale proportionally, center within the box
            false,
            false
        );
        $pdf->SetY($logo_y + $logo_box_h + 1);
    } else {
        $pdf->SetY(28);
    }

    $pdf->SetFont('calibrib', '', 18);
    $pdf->Cell(0, 5, strtoupper($settings['company_name'] ?? 'Homeowners Association'), 0, 1, 'C');
    $pdf->SetFont('calibri', '', 11);
    $pdf->Cell(0, 3.5, $settings['hoa_address'] ?? '', 0, 1, 'C');
    $pdf->Cell(0, 3.5, 'NON VAT Reg TIN: ' . ($settings['tin_id'] ?? 'N/A'), 0, 1, 'C');
    $pdf->Ln(1);

    // --- Owner / Property details ---
    $prop = $soa_data['property'];
    $details_html = '
    <table cellpadding="0" border="0" width="92%" align="left" style="font-size: 16pt; padding-left: 40%;">
        <tr>
            <td width="32%"><b>NAME OF OWNER:</b></td>
            <td width="68%">'
                . strtoupper(htmlspecialchars(($prop['last_name'] ?? '') . ', ' . ($prop['first_name'] ?? ''), ENT_QUOTES, 'UTF-8'))
            . '</td>
        </tr>
        <tr>
            <td width="32%"><b>BLK and LOT:</b></td>
            <td width="68%"><b>Blk </b>'
                . str_pad((string)($prop['block'] ?? ''), 3, '0', STR_PAD_LEFT)
                . ' <b>Lot </b>'
                . str_pad((string)($prop['lot'] ?? ''), 4, '0', STR_PAD_LEFT)
            . '</td>
        </tr>
        <tr>
            <td width="32%"><b>LOT AREA:</b></td>
            <td width="68%">' . number_format((float)($prop['lot_area'] ?? 0), 2) . ' sqm</td>
        </tr>
        <tr><td colspan="2" style="font-size:2pt;">&nbsp;</td></tr>
        <tr>
            <td width="32%"><b>PERIOD COVERED:</b></td>
            <td width="68%"><b style="font-size:16pt;">'
                . strtoupper((string)($soa_data['period_covered'] ?? ''))
            . '</b></td>
        </tr>
        <tr>
            <td width="32%"><b>DUE DATE:</b></td>
            <td width="68%"><b>' . strtoupper((string)($soa_data['due_date'] ?? '')) . '</b></td>
        </tr>
    </table>';
    $pdf->writeHTML($details_html, true, false, true, false, '');

    // --- SOA title ---
    $pdf->SetFont('calibrib', '', 22);
    $pdf->Cell(0, 7, 'STATEMENT OF ACCOUNT', 0, 1, 'C');

    // --- Billing table ---
    $payment_label = 'LESS: PAYMENT (' . ($soa_data['payment_period_label'] ?? '') . ')';

    $pdf->SetFont('calibri', '', 11);
    $billing_table_html = '
    <table cellpadding="7" cellspacing="0" style="font-size:18pt; border-collapse: collapse;" border="1">
        <tr style="background-color:#f2f2f2;">
            <th width="70%" align="center"><b>CURRENT BILLING</b></th>
            <th width="30%" align="center"><b>AMOUNT</b></th>
        </tr>
        <tr style="font-size:17pt;">
            <td><b>MONTHLY ASSOCIATION DUE for '
                . strtoupper((string)($soa_data['current_bill_months'] ?? ''))
            . '</b></td>
            <td><table border="0" cellpadding="0" cellspacing="0"><tr>'
                . '<td width="25%">Php</td>'
                . '<td width="75%" align="right"><b>'
                . number_format((float)($soa_data['current_bill'] ?? 0), 2)
                . '</b></td></tr></table></td>
        </tr>
        <tr style="font-size:17pt;">
            <td><b>BALANCE FROM PREVIOUS STATEMENT</b></td>
            <td><table border="0" cellpadding="0" cellspacing="0"><tr>'
                . '<td width="25%">Php</td>'
                . '<td width="75%" align="right"><b>'
                . number_format((float)($soa_data['previous_balance'] ?? 0), 2)
                . '</b></td></tr></table></td>
        </tr>
        <tr style="font-size:17pt;">
            <td><b>' . htmlspecialchars($payment_label) . '</b></td>
            <td><table border="0" cellpadding="0" cellspacing="0"><tr>'
                . '<td width="25%">Php</td>'
                . '<td width="75%" align="right"><b>( '
                . number_format((float)($soa_data['payments_this_month'] ?? 0), 2)
                . ')</b></td></tr></table></td>
        </tr>
        <tr style="background-color:#f2f2f2; font-size:18pt; border-top:8px solid #000;">
            <td align="left"><b style="font-size: 20pt;">TOTAL AMOUNT DUE</b></td>
            <td><table border="0" cellpadding="0" cellspacing="0"><tr>'
                . '<td width="25%"><b style="font-size: 16pt;">Php</b></td>'
                . '<td width="75%" align="right"><b style="font-size: 16pt;">'
                . number_format((float)($soa_data['total_due'] ?? 0), 2)
                . '</b></td></tr></table></td>
        </tr>
    </table>';
    $pdf->writeHTML($billing_table_html, true, false, true, false, '');

    // A lot whose first dues month is still ahead: say when billing starts instead of leaving a bare zero.
    if (!empty($soa_data['no_charges_note'])) {
        $pdf->SetFont('calibri', '', 11);
        $pdf->writeHTML(
            '<p style="font-size:15pt; text-align:center;"><b>'
                . htmlspecialchars((string)$soa_data['no_charges_note'], ENT_QUOTES, 'UTF-8')
                . '</b></p>',
            true, false, true, false, ''
        );
    }

    // --- Reminders ---
    $payment_cutoff_date = $soa_data['payment_cutoff_date'] ?? date('M j, Y');

    // Resolve template text — use provided template, or fall back to hardcoded defaults
    $pn1 = $template['payment_note_line1']
        ?? 'Pay only through your HOA official payment channels.';
    $pn2 = $template['payment_note_line2']
        ?? 'Do not pay anyone who is not an authorized officer.';

    $default_reminders = [
        'This statement includes payments made until [payment_cutoff_date].',
        'In this statement, a negative balance ( ) reflects an advance payment.',
        'Payment should be made on or before due date to avoid penalties of 1%/annum.',
        'For GCASH Payment, send your confirmation screenshot to HOA Viber.',
        'Accounts with TOTAL AMOUNT DUE equivalent to 4 or more months of the Monthly Association Due are considered DELINQUENT. Accounts with 3 months or less of unpaid dues remain in Good Standing.',
        'Contact the Treasurer to avail Payment Terms for Delinquent Accounts.',
    ];

    $reminders = [];
    for ($i = 1; $i <= 6; $i++) {
        $text = $template['reminder_' . $i] ?? $default_reminders[$i - 1] ?? '';
        if ($text !== '') {
            // Replace placeholder with actual cutoff date
            $text = str_replace('[payment_cutoff_date]', (string)$payment_cutoff_date, $text);
            $reminders[] = $text;
        }
    }

    // Payment note section
    $reminders_html = '
    <div style="font-family: calibri; font-size: 17pt; text-align: center;">
        <b>' . htmlspecialchars($pn1) . '</b><br/>'
        . '<b><span style="color:#cc0000;">' . htmlspecialchars($pn2) . '</span></b>
    </div>';

    // Numbered reminder items (auto-numbered, skipping blanks)
    if (!empty($reminders)) {
        $reminders_html .= '
    <div style="font-family: calibri; font-size: 17pt;">
        <b>Important Reminder:</b><br/>
        <table cellpadding="1" cellspacing="0" border="0" style="font-size:16pt; width:96%; margin-left:7%;">';

        $num = 1;
        foreach ($reminders as $reminder_text) {
            $reminders_html .= '
            <tr>
                <td width="5%" valign="top">&nbsp;&nbsp;<b>' . $num . '.</b></td>
                <td width="95%" valign="top" style="text-align:left;"><b>'
                    . htmlspecialchars($reminder_text) . '</b></td>
            </tr>';
            $num++;
        }

        $reminders_html .= '
        </table>
    </div>';
    }

    $pdf->writeHTML($reminders_html, true, false, true, false, '');
}

//=============================================================================
// LETTER PLACEHOLDER HELPERS
//=============================================================================

/**
 * Build the placeholder replacement map for a single property row.
 *
 * Used by generate_bulk_letter_pdf() and send_single_letter_email API action.
 *
 * @return array<string, string> Placeholder => value map
 */
function build_letter_replacements(array $prop, string $letterDate): array
{
    $blockLot = 'Blk ' . ($prop['block'] ?? '') . ' Lot ' . ($prop['lot'] ?? '');
    $fullName = trim(($prop['first_name'] ?? '') . ' ' . ($prop['last_name'] ?? ''));
    $balance  = (float)($prop['total_charges'] ?? 0) - (float)($prop['total_dues_payments'] ?? 0);

    $outstanding = $balance > 0 ? $balance : 0.0;
    $advance     = $balance < 0 ? abs($balance) : 0.0;
    $unpaid      = (int)($prop['unpaid_arrear_months'] ?? 0);

    $is_na       = empty($prop['buyers_acceptance_date'])
        || $prop['buyers_acceptance_date'] === '0000-00-00';
    $is_mem_unpaid = empty($prop['membership_fee_paid'])
        || (int)$prop['membership_fee_paid'] === 0;
    $is_delinquent = !$is_na && (($unpaid >= 4 && $outstanding > 0.01) || $is_mem_unpaid);
    $standing    = $is_na ? 'N/A' : ($is_delinquent ? 'Delinquent' : 'Good Standing');

    $moveIn = (string)($prop['move_in_date'] ?? '');
    $bad    = (string)($prop['buyers_acceptance_date'] ?? '');

    return [
        '[Full Name]'           => $fullName,
        '[Name]'                => $fullName,
        '[First Name]'          => $prop['first_name'] ?? '',
        '[Last Name]'           => $prop['last_name'] ?? '',
        '[Block and Lot]'       => $blockLot,
        '[Blk&Lot]'             => $blockLot,
        '[Block]'               => $prop['block'] ?? '',
        '[Lot]'                 => $prop['lot'] ?? '',
        '[Outstanding Balance]' => 'PHP ' . number_format($outstanding, 2),
        '[NoOfUnpaidMonths]'    => (string)$unpaid,
        '[Standing]'            => $standing,
        '[Lot Area]'            => !empty($prop['lot_area'])
            ? number_format((float)$prop['lot_area'], 2) . ' sqm'
            : 'N/A',
        '[Model]'               => !empty($prop['model']) ? (string)$prop['model'] : 'N/A',
        '[Move In Date]'        => ($moveIn !== '' && $moveIn !== '0000-00-00')
            ? date('F j, Y', strtotime($moveIn) ?: time())
            : 'N/A',
        '[Acceptance Date]'     => ($bad !== '' && $bad !== '0000-00-00')
            ? date('F j, Y', strtotime($bad) ?: time())
            : 'N/A',
        '[Email]'               => $prop['email'] ?? '',
        '[Phone]'               => $prop['phone'] ?? '',
        '[Date]'                => $letterDate !== '' ? $letterDate : date('F j, Y'),
        '[Advance Payment]'     => 'PHP ' . number_format($advance, 2),
        '[Property ID]'         => (string)($prop['id'] ?? ''),
    ];
}

/**
 * Replace all letter placeholders in an HTML string for a given property.
 *
 * Exposed as a top-level function so handler modules can call it without TCPDF.
 */
function render_letter_placeholders(string $html, array $prop, string $letterDate = ''): string
{
    $replacements     = build_letter_replacements($prop, $letterDate);
    $htmlReplacements = array_map('htmlspecialchars', $replacements);
    // Handle the ampersand variant produced by htmlspecialchars on keys
    $htmlReplacements['[Blk&amp;Lot]'] = htmlspecialchars($replacements['[Blk&Lot]']);

    $result = str_replace(array_keys($htmlReplacements), array_values($htmlReplacements), $html);
    return str_replace('[Blk&Lot]', htmlspecialchars($replacements['[Blk&Lot]']), $result);
}

//=============================================================================
// BULK LETTER PDF (one page per property, placeholder-driven)
//=============================================================================

/**
 * Generate a multi-page letter PDF — one page per property with placeholder replacement.
 *
 * @param string $bodyHtml   HTML body with placeholders like [Full Name], [Block and Lot], etc.
 * @param string $subject    Letter subject (may contain placeholders)
 * @param string $signName   Signatory name (may contain placeholders)
 * @param string $signTitle  Signatory title (may contain placeholders)
 * @param string $letterDate Date for the letter header
 * @param array  $properties Array of property data rows
 * @return string|null Path to temporary PDF file
 */
function generate_bulk_letter_pdf(
    string $bodyHtml,
    string $subject,
    string $signName,
    string $signTitle,
    string $letterDate,
    array $properties,
    array $settings
): ?string {
    if (!ensure_tcpdf()) {
        return null;
    }

    $pdf = new TCPDF(PDF_PAGE_ORIENTATION, PDF_UNIT, 'LETTER', true, 'UTF-8', false);
    $pdf->SetCreator('HOA Management System');
    $pdf->SetAuthor($settings['company_name'] ?? 'HOA');
    $pdf->SetTitle($subject ?: 'HOA Letter');
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);

    $logo_path = !empty($settings['logo'])
        ? dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . $settings['logo']
        : '';
    $pageWidth   = 215.9; // LETTER width in mm
    $companyName = $settings['company_name'] ?? 'Homeowners Association';

    foreach ($properties as $prop) {
        $pdf->AddPage();
        $pdf->SetMargins(18, 12, 18);
        $pdf->SetAutoPageBreak(false);

        // Logo (right-aligned)
        $logoWidth = 38;
        $logoX     = $pageWidth - 18 - $logoWidth;
        if ($logo_path !== '' && file_exists($logo_path)) {
            try {
                $pdf->Image($logo_path, $logoX, 10, $logoWidth, 0, '', '', '', false, 300, '', false, false, 0);
            } catch (\Exception $e) {
                // skip
            }
        }
        $pdf->SetY(15);

        // Format date
        if ($letterDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $letterDate)) {
            $dateFormatted = date('F j, Y', strtotime($letterDate) ?: time());
        } else {
            $dateFormatted = $letterDate !== '' ? $letterDate : date('F j, Y');
        }

        // Replacement helpers
        $replacements = build_letter_replacements($prop, $dateFormatted);

        $replacePlain = static function (string $text) use ($replacements): string {
            return str_replace(array_keys($replacements), array_values($replacements), $text);
        };

        $replaceHtml = static function (string $html) use ($replacements): string {
            $htmlR = array_map('htmlspecialchars', $replacements);
            $htmlR['[Blk&amp;Lot]'] = htmlspecialchars($replacements['[Blk&Lot]']);
            $result = str_replace(array_keys($htmlR), array_values($htmlR), $html);
            return str_replace('[Blk&Lot]', htmlspecialchars($replacements['[Blk&Lot]']), $result);
        };

        $resolvedSubject   = $replacePlain($subject);
        $resolvedSignName  = $replacePlain($signName);
        $resolvedSignTitle = $replacePlain($signTitle);

        $blockLot = 'Blk ' . ($prop['block'] ?? '') . ' Lot ' . ($prop['lot'] ?? '');

        // Header table (constrained to avoid logo overlap)
        $headerWidth = $pageWidth - 18 - 18 - $logoWidth - 8;
        $labelW      = 22;
        $contentW    = $headerWidth - $labelW;
        $pdf->SetFont('helvetica', '', 10);
        $header_html = '
        <table cellpadding="2" cellspacing="0" style="font-size:10pt;">
            <tr><td width="' . $labelW . 'mm"><b>To:</b></td>'
                . '<td width="' . $contentW . 'mm">' . htmlspecialchars($blockLot) . '</td></tr>
            <tr><td width="' . $labelW . 'mm"><b>From:</b></td>'
                . '<td width="' . $contentW . 'mm">' . htmlspecialchars($companyName) . '</td></tr>
            <tr><td width="' . $labelW . 'mm"><b>Date:</b></td>'
                . '<td width="' . $contentW . 'mm">' . htmlspecialchars($dateFormatted) . '</td></tr>
            <tr><td width="' . $labelW . 'mm"><b>Subject:</b></td>'
                . '<td width="' . $contentW . 'mm"><b>' . htmlspecialchars($resolvedSubject) . '</b></td></tr>
        </table>';
        $pdf->writeHTML($header_html, true, false, true, false, '');
        $pdf->Ln(3);

        // Separator
        $pdf->SetDrawColor(180, 180, 180);
        $pdf->Line(18, $pdf->GetY(), $pageWidth - 18, $pdf->GetY());
        $pdf->Ln(4);

        // Body with placeholders replaced
        $letterBody = $replaceHtml($bodyHtml);
        $pdf->SetFont('helvetica', '', 10);
        $body_wrapped = '<div style="line-height:1.4; text-align:justify;">' . $letterBody . '</div>';
        $pdf->writeHTML($body_wrapped, true, false, true, false, '');
        $pdf->Ln(6);

        // Signature block
        if ($resolvedSignName !== '') {
            $pdf->SetFont('helvetica', '', 10);
            $pdf->Cell(0, 5, 'Sincerely,', 0, 1);
            $pdf->Ln(8);
            $pdf->SetFont('helvetica', 'B', 10);
            $pdf->Cell(0, 5, $resolvedSignName, 0, 1);
            if ($resolvedSignTitle !== '') {
                $pdf->SetFont('helvetica', '', 9);
                $pdf->Cell(0, 5, $resolvedSignTitle, 0, 1);
            }
            $pdf->SetFont('helvetica', '', 8);
            $pdf->Cell(0, 4, $companyName, 0, 1);
        }
    }

    $filepath = sys_get_temp_dir() . '/BulkLetter_' . date('Ymd_His') . '.pdf';
    $pdf->Output($filepath, 'F');
    return $filepath;
}

//=============================================================================
// GENERAL LETTER PDF (single page, no recipient replacement)
//=============================================================================

/**
 * Generate a single-page general letter (no per-property placeholder replacement).
 */
function generate_general_letter_pdf(
    string $bodyHtml,
    string $subject,
    string $signName,
    string $signTitle,
    string $letterDate,
    array $settings
): ?string {
    if (!ensure_tcpdf()) {
        return null;
    }

    $pdf = new TCPDF(PDF_PAGE_ORIENTATION, PDF_UNIT, 'LETTER', true, 'UTF-8', false);
    $pdf->SetCreator('HOA Management System');
    $pdf->SetAuthor($settings['company_name'] ?? 'HOA');
    $pdf->SetTitle($subject ?: 'HOA Letter');
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);

    $logo_path = !empty($settings['logo'])
        ? dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . $settings['logo']
        : '';
    $pageWidth   = 215.9;
    $companyName = $settings['company_name'] ?? 'Homeowners Association';

    if ($letterDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $letterDate)) {
        $dateFormatted = date('F j, Y', strtotime($letterDate) ?: time());
    } else {
        $dateFormatted = $letterDate !== '' ? $letterDate : date('F j, Y');
    }

    $pdf->AddPage();
    $pdf->SetMargins(18, 12, 18);
    $pdf->SetAutoPageBreak(true, 20);

    // Logo (right-aligned)
    $logoWidth = 38;
    $logoX     = $pageWidth - 18 - $logoWidth;
    if ($logo_path !== '' && file_exists($logo_path)) {
        try {
            $pdf->Image($logo_path, $logoX, 10, $logoWidth, 0, '', '', '', false, 300, '', false, false, 0);
        } catch (\Exception $e) {
            // skip
        }
    }
    $pdf->SetY(15);

    // Header (no "To:" line)
    $headerWidth = $pageWidth - 18 - 18 - $logoWidth - 8;
    $labelW      = 22;
    $contentW    = $headerWidth - $labelW;
    $pdf->SetFont('helvetica', '', 10);
    $header_html = '
    <table cellpadding="2" cellspacing="0" style="font-size:10pt;">
        <tr><td width="' . $labelW . 'mm"><b>From:</b></td>'
            . '<td width="' . $contentW . 'mm">' . htmlspecialchars($companyName) . '</td></tr>
        <tr><td width="' . $labelW . 'mm"><b>Date:</b></td>'
            . '<td width="' . $contentW . 'mm">' . htmlspecialchars($dateFormatted) . '</td></tr>
        <tr><td width="' . $labelW . 'mm"><b>Subject:</b></td>'
            . '<td width="' . $contentW . 'mm"><b>' . htmlspecialchars($subject) . '</b></td></tr>
    </table>';
    $pdf->writeHTML($header_html, true, false, true, false, '');
    $pdf->Ln(2);

    // Separator
    $pdf->SetDrawColor(180, 180, 180);
    $pdf->Line(18, $pdf->GetY(), $pageWidth - 18, $pdf->GetY());
    $pdf->Ln(2);

    // Body
    $pdf->SetFont('helvetica', '', 10);
    $body_wrapped = '<div style="line-height:1.4; text-align:justify;">' . $bodyHtml . '</div>';
    $pdf->writeHTML($body_wrapped, true, false, true, false, '');
    $pdf->Ln(2);

    // Signature
    if ($signName !== '') {
        $pdf->SetFont('helvetica', '', 10);
        $pdf->Cell(0, 5, 'Sincerely,', 0, 1);
        $pdf->Ln(8);
        $pdf->SetFont('helvetica', 'B', 10);
        $pdf->Cell(0, 5, $signName, 0, 1);
        if ($signTitle !== '') {
            $pdf->SetFont('helvetica', '', 9);
            $pdf->Cell(0, 5, $signTitle, 0, 1);
        }
        $pdf->SetFont('helvetica', '', 8);
        $pdf->Cell(0, 4, $companyName, 0, 1);
    }

    $filepath = sys_get_temp_dir() . '/GeneralLetter_' . date('Ymd_His') . '.pdf';
    $pdf->Output($filepath, 'F');
    return $filepath;
}

//=============================================================================
// ATTENDANCE SHEET PDF
//=============================================================================

/**
 * Generate an attendance sheet PDF to be appended to a letter.
 *
 * Supports dynamic columns (blocklot, name, signature, timein, voting,
 * voting_yesno, remarks, blank) and property standing filters.
 *
 * @param array{title?: string, filter?: string, orientation?: string, columns?: string[], blocks?: array, property_ids?: array} $opts
 * @return string|null Path to temporary PDF file
 */
function generate_attendance_for_letter(PDO $pdo, array $opts, array $settings, string $letterDate): ?string
{
    if (!ensure_tcpdf()) {
        return null;
    }

    $att_title    = $opts['title'] ?? 'Homeowners List';
    $att_filter   = $opts['filter'] ?? 'all';
    $orientation  = in_array($opts['orientation'] ?? 'L', ['P', 'L'], true)
        ? $opts['orientation']
        : 'L';
    $columns      = $opts['columns'] ?? ['blocklot', 'name', 'signature'];
    $att_blocks   = $opts['blocks'] ?? [];
    $att_prop_ids = $opts['property_ids'] ?? [];
    if (!is_array($columns)) {
        $columns = ['blocklot', 'name', 'signature'];
    }

    // Fetch properties with standing data
    $att_sql = "
        SELECT p.id, p.block, p.lot, o.first_name, o.last_name,
               p.is_pasalo, p.assumed_by_name,
               p.buyers_acceptance_date, p.membership_fee_paid,
               COALESCE(charges.total_charges, 0) AS total_charges,
               COALESCE(payments.total_dues_payments, 0) AS total_dues_payments,
               COALESCE(unpaid.unpaid_arrear_months, 0) AS unpaid_arrear_months
        FROM properties p
        LEFT JOIN owners o ON p.owner_id = o.id
        LEFT JOIN (
            SELECT property_id, SUM(amount) AS total_charges
            FROM arrears WHERE status != 'voided'
            GROUP BY property_id
        ) charges ON p.id = charges.property_id
        LEFT JOIN (
            SELECT property_id, SUM(amount) AS total_dues_payments
            FROM payments
            WHERE LOWER(payment_type) IN ('monthly_dues','monthly dues')
            GROUP BY property_id
        ) payments ON p.id = payments.property_id
        LEFT JOIN (
            SELECT property_id, COUNT(*) AS unpaid_arrear_months
            FROM arrears WHERE status = 'unpaid'
            GROUP BY property_id
        ) unpaid ON p.id = unpaid.property_id
        WHERE p.buyers_acceptance_date IS NOT NULL
          AND p.buyers_acceptance_date > '1970-01-01'
          AND (p.model IS NULL OR p.model NOT LIKE '%CONSOLIDATED%')
          AND p.consolidated_with_id IS NULL";
    $params = [];

    if (!empty($att_prop_ids) && is_array($att_prop_ids)) {
        $ph = implode(',', array_fill(0, count($att_prop_ids), '?'));
        $att_sql .= " AND p.id IN ({$ph})";
        $params = array_map('intval', $att_prop_ids);
    } elseif (!empty($att_blocks) && is_array($att_blocks)) {
        $ph = implode(',', array_fill(0, count($att_blocks), '?'));
        $att_sql .= " AND p.block IN ({$ph})";
        $params = $att_blocks;
    }

    $att_sql .= " ORDER BY CAST(p.block AS UNSIGNED), CAST(p.lot AS UNSIGNED)";
    $stmt = $pdo->prepare($att_sql);
    $stmt->execute($params);
    $all_props = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Load active payment terms for on_terms detection
    $termsMap = [];
    foreach ($pdo->query("SELECT property_id FROM payment_terms WHERE status = 'active'")->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $termsMap[(int)$t['property_id']] = true;
    }
    $pt_gs = get_setting($pdo, 'payment_terms_good_standing') === '1';

    // Apply standing filter
    $att_rows = [];
    foreach ($all_props as $prop) {
        $bal       = (float)$prop['total_charges'] - (float)$prop['total_dues_payments'];
        $um        = (int)$prop['unpaid_arrear_months'];
        $is_na     = empty($prop['buyers_acceptance_date']);
        $is_mu     = empty($prop['membership_fee_paid']);
        $is_del    = !$is_na && (($um >= 4 && $bal > 0.01) || $is_mu);
        $has_terms = isset($termsMap[(int)($prop['id'] ?? 0)]);
        $is_ot     = $is_del && $has_terms;
        if ($is_ot && $pt_gs) {
            $is_del = false;
        }

        $standing = $is_na
            ? 'na'
            : ($is_ot ? 'on_terms' : ($is_del ? 'delinquent' : 'good_standing'));

        if (in_array($att_filter, ['all', 'general', 'not_na', 'by_block', 'custom'], true)) {
            $att_rows[] = $prop;
        } elseif ($att_filter === $standing) {
            $att_rows[] = $prop;
        }
    }

    if (empty($att_rows)) {
        return null;
    }

    // --- Build PDF ---
    $pdf = new TCPDF($orientation, 'mm', 'LETTER', true, 'UTF-8', false);
    $pdf->SetCreator('HOA Management System');
    $pdf->SetAuthor($settings['company_name'] ?? 'HOA');
    $pdf->SetTitle(htmlspecialchars($att_title));
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->SetAutoPageBreak(true, 15);

    $pw        = $orientation === 'L' ? 279.4 : 215.9;
    $margin_lr = 12;
    $usable    = $pw - ($margin_lr * 2);
    $row_h     = 9;

    // --- Column definitions ---
    /** @var array{label: string, width: float, align: string, flex?: bool}[] $col_defs */
    $col_defs  = [['label' => '#', 'width' => 10, 'align' => 'C']];
    $fixed_w   = 10.0;
    $flex_cols = [];

    foreach ($columns as $c) {
        switch ($c) {
            case 'blocklot':
                $col_defs[] = ['label' => 'BLK / LOT', 'width' => 28, 'align' => 'C'];
                $fixed_w += 28;
                break;
            case 'name':
                $col_defs[] = ['label' => 'HOMEOWNER NAME', 'width' => 0, 'align' => 'L', 'flex' => true];
                $flex_cols[] = count($col_defs) - 1;
                break;
            case 'signature':
                $col_defs[] = ['label' => 'SIGNATURE', 'width' => 0, 'align' => 'C', 'flex' => true];
                $flex_cols[] = count($col_defs) - 1;
                break;
            case 'timein':
                $col_defs[] = ['label' => 'TIME IN', 'width' => 22, 'align' => 'C'];
                $fixed_w += 22;
                break;
            case 'voting':
                $col_defs[] = ['label' => 'VOTE / POLL', 'width' => 0, 'align' => 'C', 'flex' => true];
                $flex_cols[] = count($col_defs) - 1;
                break;
            case 'voting_yesno':
                $col_defs[] = ['label' => 'YES', 'width' => 18, 'align' => 'C'];
                $fixed_w += 18;
                $col_defs[] = ['label' => 'NO', 'width' => 18, 'align' => 'C'];
                $fixed_w += 18;
                break;
            case 'remarks':
                $col_defs[] = ['label' => 'REMARKS', 'width' => 0, 'align' => 'L', 'flex' => true];
                $flex_cols[] = count($col_defs) - 1;
                break;
            case 'blank':
                $col_defs[] = ['label' => '', 'width' => 0, 'align' => 'C', 'flex' => true];
                $flex_cols[] = count($col_defs) - 1;
                break;
        }
    }

    // Distribute remaining width among flex columns
    $remaining = $usable - $fixed_w;
    if (count($flex_cols) > 0) {
        $name_idx = null;
        foreach ($flex_cols as $fi) {
            if ($col_defs[$fi]['label'] === 'HOMEOWNER NAME') {
                $name_idx = $fi;
            }
        }
        if ($name_idx !== null && count($flex_cols) > 1) {
            $name_w = min($remaining * 0.45, 80);
            $col_defs[$name_idx]['width'] = $name_w;
            $others_w = ($remaining - $name_w) / (count($flex_cols) - 1);
            foreach ($flex_cols as $fi) {
                if ($fi !== $name_idx) {
                    $col_defs[$fi]['width'] = $others_w;
                }
            }
        } else {
            $each = $remaining / count($flex_cols);
            foreach ($flex_cols as $fi) {
                $col_defs[$fi]['width'] = $each;
            }
        }
    } elseif ($remaining > 0) {
        $col_defs[] = ['label' => '', 'width' => $remaining, 'align' => 'C'];
    }

    // --- Page header renderer ---
    $companyName = $settings['company_name'] ?? 'Homeowners Association';
    $att_date_str = $letterDate !== '' ? $letterDate : date('Y-m-d');

    $renderHeader = static function () use ($pdf, $settings, $att_title, $att_date_str, $companyName): void {
        $logo_path = !empty($settings['logo'])
            ? dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . $settings['logo']
            : '';
        if (!empty($logo_path) && file_exists($logo_path)) {
            $iw = 55;
            $pdf->Image(
                $logo_path,
                ($pdf->getPageWidth() - $iw) / 2,
                8,
                $iw,
                0,
                '',
                '',
                'T',
                false,
                300
            );
            $pdf->SetY($pdf->getImageRBY() + 1);
        } else {
            $pdf->SetY(12);
        }

        $pdf->SetFont('helvetica', 'B', 14);
        $pdf->Cell(0, 6, strtoupper($companyName), 0, 1, 'C');
        $pdf->SetFont('helvetica', '', 9);
        $pdf->Cell(0, 4, $settings['hoa_address'] ?? '', 0, 1, 'C');
        $pdf->Ln(2);

        // Auto-shrink title if too wide
        $titleText = strtoupper(htmlspecialchars_decode($att_title));
        $titleFont = 13.0;
        $margins   = $pdf->getMargins();
        $maxW      = $pdf->getPageWidth() - ($margins['left'] + $margins['right']);
        $pdf->SetFont('helvetica', 'B', $titleFont);
        while ($titleFont > 8 && $pdf->GetStringWidth($titleText) > $maxW) {
            $titleFont -= 0.5;
            $pdf->SetFont('helvetica', 'B', $titleFont);
        }
        $pdf->MultiCell(0, 6, $titleText, 0, 'C', false, 1);

        $dateF = date('F j, Y', strtotime($att_date_str) ?: time());
        $pdf->SetFont('helvetica', '', 9);
        $pdf->Cell(0, 4, $dateF, 0, 1, 'C');
        $pdf->Ln(3);
    };

    // --- Table header renderer ---
    $renderTableHeader = static function () use ($pdf, $col_defs, $row_h): void {
        $pdf->SetFont('helvetica', 'B', 8);
        $pdf->SetFillColor(230, 230, 230);
        foreach ($col_defs as $i => $cd) {
            $nl = ($i === count($col_defs) - 1) ? 1 : 0;
            $pdf->Cell($cd['width'], $row_h, $cd['label'], 1, $nl, 'C', true);
        }
    };

    // --- Render pages ---
    $pdf->SetMargins($margin_lr, 8, $margin_lr);
    $pdf->AddPage($orientation, 'LETTER');
    $renderHeader();
    $renderTableHeader();
    $pdf->SetFont('helvetica', '', 8);

    $n = 0;
    foreach ($att_rows as $row) {
        if ($pdf->GetY() + $row_h > $pdf->getPageHeight() - 15) {
            $pdf->AddPage($orientation, 'LETTER');
            $renderHeader();
            $renderTableHeader();
            $pdf->SetFont('helvetica', '', 8);
        }
        $n++;
        $display_name = trim(($row['last_name'] ?? '') . ', ' . ($row['first_name'] ?? ''));
        if (!empty($row['is_pasalo']) && !empty($row['assumed_by_name'])) {
            $display_name = $row['assumed_by_name'] . ' *';
        }
        $blk_lot = 'Blk ' . ($row['block'] ?? '') . ' Lot ' . ($row['lot'] ?? '');

        foreach ($col_defs as $i => $cd) {
            $nl  = ($i === count($col_defs) - 1) ? 1 : 0;
            $val = '';
            switch ($cd['label']) {
                case '#':
                    $val = (string)$n;
                    break;
                case 'BLK / LOT':
                    $val = $blk_lot;
                    break;
                case 'HOMEOWNER NAME':
                    $val = $display_name;
                    break;
                default:
                    $val = '';
                    break;
            }
            $pdf->Cell($cd['width'], $row_h, $val, 1, $nl, $cd['align']);
        }
    }

    // --- Page numbers ---
    $total = $pdf->getNumPages();
    for ($i = 1; $i <= $total; $i++) {
        $pdf->setPage($i);
        $pdf->SetFont('helvetica', 'I', 8);
        $pdf->SetXY($margin_lr, $pdf->getPageHeight() - 12);
        $pdf->Cell(0, 8, "Page {$i} of {$total}", 0, 0, 'C');
    }

    $filepath = sys_get_temp_dir() . '/Attendance_' . date('Ymd_His') . '.pdf';
    $pdf->Output($filepath, 'F');
    return $filepath;
}

//=============================================================================
// PDF MERGING
//=============================================================================

/**
 * Merge two PDF files into one.
 *
 * Primary: FPDI (setasign\Fpdi\Tcpdf\Fpdi) — imports pages from both files.
 * Fallback: Ghostscript (gs) — binary merge on Linux.
 * Last resort: returns file1 unmodified.
 *
 * @return string Path to the merged PDF (or file1 on failure)
 */
function merge_pdfs(string $file1, string $file2): string
{
    if (!ensure_tcpdf()) {
        return $file1;
    }

    // Load FPDI — try composer autoload first, then standalone
    $vendor_autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
    $fpdi_autoload   = dirname(__DIR__, 2) . '/vendor/setasign/fpdi/src/autoload.php';
    if (file_exists($vendor_autoload)) {
        require_once $vendor_autoload;
    }
    if (!class_exists('setasign\\Fpdi\\Tcpdf\\Fpdi') && file_exists($fpdi_autoload)) {
        require_once $fpdi_autoload;
    }

    if (class_exists('setasign\\Fpdi\\Tcpdf\\Fpdi')) {
        $merger = new \setasign\Fpdi\Tcpdf\Fpdi();
        $merger->setPrintHeader(false);
        $merger->setPrintFooter(false);

        // Import file1 pages
        $pageCount1 = $merger->setSourceFile($file1);
        for ($i = 1; $i <= $pageCount1; $i++) {
            $tplId = $merger->importPage($i);
            $size  = $merger->getTemplateSize($tplId);
            $merger->AddPage($size['orientation'], [$size['width'], $size['height']]);
            $merger->useTemplate($tplId);
        }

        // Import file2 pages
        $pageCount2 = $merger->setSourceFile($file2);
        for ($i = 1; $i <= $pageCount2; $i++) {
            $tplId = $merger->importPage($i);
            $size  = $merger->getTemplateSize($tplId);
            $merger->AddPage($size['orientation'], [$size['width'], $size['height']]);
            $merger->useTemplate($tplId);
        }

        $merged_path = sys_get_temp_dir() . '/MergedLetter_' . date('Ymd_His') . '.pdf';
        $merger->Output($merged_path, 'F');
        @unlink($file1);
        @unlink($file2);
        return $merged_path;
    }

    // Fallback: Ghostscript
    $gs = '/usr/bin/gs';
    if (file_exists($gs) || (strtoupper(substr(PHP_OS, 0, 3)) !== 'WIN' && shell_exec('which gs 2>/dev/null'))) {
        $merged_path = sys_get_temp_dir() . '/MergedLetter_' . date('Ymd_His') . '.pdf';
        $cmd = escapeshellarg($gs)
            . ' -dBATCH -dNOPAUSE -q -sDEVICE=pdfwrite -sOutputFile='
            . escapeshellarg($merged_path) . ' '
            . escapeshellarg($file1) . ' '
            . escapeshellarg($file2);
        exec($cmd, $output, $retval);
        if ($retval === 0 && file_exists($merged_path)) {
            @unlink($file1);
            @unlink($file2);
            return $merged_path;
        }
    }

    // Last fallback: return file1 unmerged
    @unlink($file2);
    return $file1;
}
