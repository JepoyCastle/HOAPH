<?php
declare(strict_types=1);

/******************************************************************************
 * HOA MANAGEMENT SYSTEM - PDF & EMAIL GENERATORS
 *
 * Functions for generating:
 *   - Email HTML templates
 *   - Statement of Account (SOA) PDFs
 *   - Bond / Payment Receipt PDFs
 *   - Delinquent Notice Letters
 *   - Bulk SOA PDFs
 *
 * All PDF functions require the TCPDF library to be loaded.
 ******************************************************************************/

//=============================================================================
// EMAIL TEMPLATE
//=============================================================================

/**
 * Wrap HTML content in a styled email template.
 *
 * @param string $title         Email subject / header title
 * @param string $body_content  HTML body content
 * @param array  $settings      System settings (company_name, hoa_address, etc.)
 * @return string  Complete HTML email
 */
if (!function_exists('get_email_template')) {
function get_email_template($title, $body_content, $settings) {
    $company_name = htmlspecialchars($settings['company_name'] ?? 'HOA Management');
    $hoa_address = htmlspecialchars($settings['hoa_address'] ?? '');
    $smtp_user = htmlspecialchars($settings['smtp_user'] ?? '');
    $hoa_phone = htmlspecialchars($settings['hoa_phone'] ?? '(123) 456-7890');
    
    // Build logo HTML — use external URL for maximum email client compatibility
    $logo_html = '';
    $logo_url = $settings['logo_url'] ?? '';
    if (!empty($logo_url)) {
        $logo_html = '<img src="' . htmlspecialchars($logo_url) . '" alt="' . $company_name . '" style="max-width:220px;height:auto;margin-bottom:15px;" />';
    }
    
    $template = '
    <!DOCTYPE html>
    <html>
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
    </head>
    <body style="margin:0;padding:0;background-color:#f4f4f4;font-family:Arial,Helvetica,sans-serif;line-height:1.6;color:#333;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f4f4f4;padding:20px 0;">
            <tr><td align="center">
                <table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background-color:#ffffff;border-radius:8px;overflow:hidden;box-shadow:0 2px 8px rgba(0,0,0,0.08);">
                    <!-- Logo Header -->
                    <tr>
                        <td align="center" style="padding:30px 30px 15px 30px;background-color:#ffffff;border-bottom:3px solid #2e7d32;">
                            ' . $logo_html . '
                        </td>
                    </tr>
                    <!-- Title -->
                    <tr>
                        <td style="padding:25px 30px 5px 30px;">
                            <h1 style="margin:0;font-size:22px;color:#1a1a1a;border-bottom:1px solid #e0e0e0;padding-bottom:12px;">' . htmlspecialchars($title) . '</h1>
                        </td>
                    </tr>
                    <!-- Body Content -->
                    <tr>
                        <td style="padding:15px 30px 30px 30px;font-size:15px;color:#333333;line-height:1.7;">
                            ' . $body_content . '
                        </td>
                    </tr>
                    <!-- Footer -->
                    <tr>
                        <td style="background-color:#f8f8f8;padding:20px 30px;border-top:1px solid #e0e0e0;text-align:center;">
                            <p style="margin:0 0 5px 0;font-size:13px;color:#555;font-weight:bold;">Have questions? Contact us:</p>
                            <p style="margin:0;font-size:12px;color:#666;">
                                Email: <a href="mailto:' . $smtp_user . '" style="color:#2e7d32;text-decoration:none;">' . $smtp_user . '</a>' . (!empty($hoa_phone) ? ' | Phone: ' . $hoa_phone : '') . '
                            </p>
                            <p style="margin:8px 0 0 0;font-size:12px;color:#666;">' . $company_name . (!empty($hoa_address) ? ', ' . $hoa_address : '') . '</p>
                        </td>
                    </tr>
                    <!-- Disclaimer -->
                    <tr>
                        <td style="padding:15px 30px;background-color:#fff3e0;border-top:1px solid #ffe0b2;">
                            <p style="margin:0;font-size:10px;color:#8d6e63;line-height:1.5;text-align:center;">
                                <strong>Confidentiality Notice:</strong> ' . htmlspecialchars($settings['legal_email_confidentiality'] ?? 'This message and any attachments are intended only for the use of the addressee and may contain confidential information. If you are not the intended recipient, any dissemination or copying is strictly prohibited.') . '
                            </p>
                            <p style="margin:6px 0 0 0;font-size:10px;color:#8d6e63;line-height:1.5;text-align:center;">
                                <strong>Data Privacy:</strong> ' . htmlspecialchars($settings['legal_dpa_notice'] ?? 'In compliance with the Data Privacy Act of 2012 (RA 10173), this system collects and processes personal information solely for the purpose of subdivision management, billing, and security.') . '
                            </p>
                        </td>
                    </tr>
                </table>
            </td></tr>
        </table>
    </body>
    </html>';
    
    return $template;
}
}

//=============================================================================
// SOA PDF
//=============================================================================

/**
 * Generate a Statement of Account PDF for a single property.
 *
 * @param array $soa_data  From get_soa_data_for_property()
 * @param array $settings  System settings
 * @return string|null  Path to temporary PDF file, or null on failure
 */
function generate_soa_pdf($soa_data, $settings) {
    if (!class_exists('TCPDF')) return null;
    
    $pdf = new TCPDF(PDF_PAGE_ORIENTATION, PDF_UNIT, 'LETTER', true, 'UTF-8', false);
    $pdf->SetCreator('HOA Management System');
    $pdf->SetAuthor($settings['company_name'] ?? 'HOA');
    $pdf->SetTitle('Statement of Account');
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    
    _render_soa_page($pdf, $soa_data, $settings);
    
    $temp_dir = sys_get_temp_dir();
    $filename = 'SOA_Blk' . $soa_data['property']['block'] . '_Lot' . $soa_data['property']['lot'] . '_' . time() . '.pdf';
    $filepath = $temp_dir . '/' . $filename;
    $pdf->Output($filepath, 'F');
    return $filepath;
}

//=============================================================================
// BOND RECEIPT PDF
//=============================================================================

/**
 * Generate a compact bond payment receipt PDF (80mm receipt format).
 *
 * @param array $payment_data  Payment row with owner_name, property block/lot, etc.
 * @param array $settings      System settings
 * @return string|null  Path to temporary PDF file
 */
function generate_bond_receipt_pdf($payment_data, $settings) {
    if (!class_exists('TCPDF')) return null;
    
    $pdf = new TCPDF('P', 'mm', array(80, 200), true, 'UTF-8', false);
    $pdf->SetCreator('HOA Management System');
    $pdf->SetAuthor($settings['company_name'] ?? 'HOA');
    $pdf->SetTitle('Payment Receipt');
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->SetMargins(5, 5, 5);
    $pdf->SetAutoPageBreak(TRUE, 5);
    $pdf->AddPage();
    
    $logo_path = !empty($settings['logo']) ? dirname(__DIR__) . DIRECTORY_SEPARATOR . $settings['logo'] : '';
    if (file_exists($logo_path)) {
        try {
            $pdf->Image($logo_path, 28, 8, 25, 0, '', '', '', false, 300, '', false, false, 0);
            $pdf->SetY($pdf->getImageRBY() + 3);
        } catch (Exception $e) {
            $pdf->SetY(10);
        }
    } else {
        $pdf->SetY(10);
    }
    
    $pdf->SetFont('helvetica', 'B', 10);
    $pdf->Cell(0, 5, strtoupper($settings['company_name'] ?? 'HOA'), 0, 1, 'C');
    $pdf->SetFont('helvetica', '', 7);
    $pdf->MultiCell(0, 3, $settings['hoa_address'] ?? '', 0, 'C');
    $pdf->Cell(0, 3, 'TIN: ' . ($settings['tin_id'] ?? 'N/A'), 0, 1, 'C');
    $pdf->Ln(2);
    
    $receipt_type = $payment_data['receipt_type'] ?? (stripos($payment_data['payment_type'], 'bond') !== false ? 'AR' : 'OR');
    $receipt_label = $receipt_type === 'AR' ? 'ACKNOWLEDGEMENT RECEIPT' : 'PAYMENT RECEIPT';
    $pdf->SetFont('helvetica', 'B', 9);
    $pdf->Cell(0, 5, $receipt_label, 0, 1, 'C');
    $pdf->Ln(1);
    
    $pdf->SetFont('helvetica', '', 8);
    $pdf->Cell(0, 4, $receipt_type . ' #: ' . ($payment_data['or_number'] ?? 'N/A'), 0, 1);
    $pdf->Cell(0, 4, 'Date: ' . date('F j, Y', strtotime($payment_data['payment_date'])), 0, 1);
    $pdf->Ln(1);
    
    $pdf->Cell(0, 4, 'Received from:', 0, 1);
    $pdf->SetFont('helvetica', 'B', 8);
    $pdf->Cell(0, 4, strtoupper($payment_data['owner_name']), 0, 1);
    $pdf->SetFont('helvetica', '', 8);
    $block = $payment_data['block'] ?? $payment_data['property']['block'] ?? 'N/A';
    $lot = $payment_data['lot'] ?? $payment_data['property']['lot'] ?? 'N/A';
    $pdf->Cell(0, 4, 'Block ' . $block . ' Lot ' . $lot, 0, 1);
    $pdf->Ln(1);
    
    $pdf->Cell(0, 4, 'Payment Type: ' . ucwords(str_replace('_', ' ', $payment_data['payment_type'])), 0, 1);
    $pdf->Ln(1);
    
    $pdf->SetFont('helvetica', 'B', 10);
    $pdf->Cell(0, 5, 'Amount: PHP ' . number_format($payment_data['amount'], 2), 0, 1);
    $pdf->Ln(2);
    
    $pdf->SetFont('helvetica', '', 7);
    $pdf->MultiCell(0, 3, 'Thank you for your payment!', 0, 'C');
    
    $temp_dir = sys_get_temp_dir();
    $filename = 'Receipt_' . ($payment_data['or_number'] ?? time()) . '.pdf';
    $filepath = $temp_dir . '/' . $filename;
    $pdf->Output($filepath, 'F');
    return $filepath;
}

//=============================================================================
// PAYMENT RECEIPT PDF
//=============================================================================

/**
 * Generate an official payment receipt PDF (80mm receipt format).
 *
 * @param array $payment_data  Payment row with owner_name, property data, cashier_name
 * @param array $settings      System settings
 * @return string|null  Path to temporary PDF file
 */
function generate_payment_receipt_pdf($payment_data, $settings) {
    if (!class_exists('TCPDF')) return null;
    
    $pdf = new TCPDF('P', 'mm', array(80, 200), true, 'UTF-8', false);
    $pdf->SetCreator('HOA Management System');
    $pdf->SetAuthor($settings['company_name'] ?? 'HOA');
    $pdf->SetTitle('Official Payment Receipt');
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->SetMargins(5, 5, 5);
    $pdf->SetAutoPageBreak(TRUE, 5);
    $pdf->AddPage();
    
    $logo_path = !empty($settings['logo']) ? dirname(__DIR__) . DIRECTORY_SEPARATOR . $settings['logo'] : '';
    if (file_exists($logo_path)) {
        try {
            $pdf->Image($logo_path, 28, 8, 25, 0, '', '', '', false, 300, '', false, false, 0);
            $pdf->SetY($pdf->getImageRBY() + 3);
        } catch (Exception $e) {
            $pdf->SetY(10);
        }
    } else {
        $pdf->SetY(10);
    }
    
    $pdf->SetFont('helvetica', 'B', 10);
    $pdf->Cell(0, 5, strtoupper($settings['company_name'] ?? 'HOA'), 0, 1, 'C');
    $pdf->SetFont('helvetica', '', 7);
    $pdf->MultiCell(0, 3, $settings['hoa_address'] ?? '', 0, 'C');
    $pdf->Cell(0, 3, 'TIN: ' . ($settings['tin_id'] ?? 'N/A'), 0, 1, 'C');
    $pdf->Ln(2);
    
    $receipt_type = $payment_data['receipt_type'] ?? (stripos($payment_data['payment_type'], 'bond') !== false ? 'AR' : 'OR');
    $receipt_label = $receipt_type === 'AR' ? 'ACKNOWLEDGEMENT RECEIPT' : 'OFFICIAL RECEIPT';
    $pdf->SetFont('helvetica', 'B', 9);
    $pdf->Cell(0, 5, $receipt_label, 0, 1, 'C');
    $pdf->Ln(1);
    
    $pdf->SetFont('helvetica', '', 8);
    $pdf->Cell(0, 4, $receipt_type . ' #: ' . ($payment_data['or_number'] ?? 'N/A'), 0, 1);
    $pdf->Cell(0, 4, 'Date: ' . date('F j, Y', strtotime($payment_data['payment_date'])), 0, 1);
    $pdf->Ln(1);
    
    $pdf->Cell(0, 4, 'Received from:', 0, 1);
    $pdf->SetFont('helvetica', 'B', 8);
    $pdf->Cell(0, 4, strtoupper($payment_data['owner_name']), 0, 1);
    $pdf->SetFont('helvetica', '', 8);
    $block = $payment_data['block'] ?? $payment_data['property']['block'] ?? 'N/A';
    $lot = $payment_data['lot'] ?? $payment_data['property']['lot'] ?? 'N/A';
    $pdf->Cell(0, 4, 'Block ' . $block . ' Lot ' . $lot, 0, 1);
    $pdf->Ln(1);
    
    $pdf->Cell(0, 4, 'Payment Type: ' . ucwords(str_replace('_', ' ', $payment_data['payment_type'])), 0, 1);
    $pdf->Ln(1);
    
    $pdf->SetFont('helvetica', 'B', 10);
    $pdf->Cell(0, 5, 'Amount: PHP ' . number_format($payment_data['amount'], 2), 0, 1);
    $pdf->Ln(1);
    
    $pdf->SetFont('helvetica', '', 7);
    $pdf->Cell(0, 4, 'Received by: ' . ($payment_data['cashier_name'] ?? 'N/A'), 0, 1);
    $pdf->Ln(2);
    
    $pdf->SetFont('helvetica', '', 7);
    $pdf->MultiCell(0, 3, 'Thank you for your payment! Please keep this receipt for your records.', 0, 'C');
    
    $temp_dir = sys_get_temp_dir();
    $filename = 'Receipt_' . ($payment_data['or_number'] ?? time()) . '.pdf';
    $filepath = $temp_dir . '/' . $filename;
    $pdf->Output($filepath, 'F');
    return $filepath;
}

//=============================================================================
// DELINQUENT NOTICE LETTER PDF
//=============================================================================

/**
 * Generate a two-page delinquent notice letter with arrears breakdown.
 *
 * @param PDO   $pdo       Database connection (used to fetch unpaid arrears)
 * @param array $data      Full property details from get_full_property_details()
 * @param array $settings  System settings
 * @return string|null  Path to temporary PDF file
 */
function generate_delinquent_letter_pdf($pdo, $data, $settings) {
    if (!class_exists('TCPDF')) return null;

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

    // Header Section (Logo centered + Company Info)
    $logo_path = !empty($settings['logo']) ? dirname(__DIR__) . DIRECTORY_SEPARATOR . $settings['logo'] : '';
    $logoWidth = 38;
    $logoX = ($pageWidth - $logoWidth) / 2;
    if (file_exists($logo_path)) {
        try {
            $pdf->Image($logo_path, $logoX, 10, $logoWidth, 0, '', '', '', false, 300, '', false, false, 0);
            $pdf->SetY($pdf->getImageRBY() + 1);
        } catch (Exception $e) {
            $pdf->SetY(12);
        }
    } else {
        $pdf->SetY(12);
    }

    $pdf->SetFont('helvetica', 'B', 11);
    $pdf->Cell(0, 6, strtoupper($settings['company_name'] ?? 'Homeowners Association'), 0, 1, 'C');
    $pdf->SetFont('helvetica', '', 8);
    $pdf->Cell(0, 4, $settings['hoa_address'] ?? 'Greenfield Heights Subdivision, Brgy. San Lucas, Lipa City, Batangas', 0, 1, 'C');
    $pdf->Cell(0, 4, 'TIN: ' . ($settings['tin_id'] ?? 'N/A'), 0, 1, 'C');

    // Thin separator line under header
    $pdf->Ln(2);
    $pdf->SetDrawColor(180, 180, 180);
    $pdf->Line(18, $pdf->GetY(), $pageWidth - 18, $pdf->GetY());
    $pdf->Ln(3);

    // Date (right-aligned)
    $pdf->SetFont('helvetica', '', 10);
    $pdf->Cell(0, 5, date('F j, Y'), 0, 1, 'R');
    $pdf->Ln(2);

    // Recipient Info
    $pdf->SetFont('helvetica', 'B', 10);
    $pdf->Cell(0, 5, strtoupper($data['owner_name']), 0, 1);
    $pdf->SetFont('helvetica', '', 10);
    $pdf->Cell(0, 5, 'Block ' . $data['property']['block'] . ' Lot ' . $data['property']['lot'], 0, 1);
    $pdf->Cell(0, 5, $settings['hoa_address'] ?? '', 0, 1);
    $pdf->Ln(3);

    // Title
    $pdf->SetFont('helvetica', 'B', 12);
    $pdf->Cell(0, 7, 'NOTICE OF DELINQUENCY', 0, 1, 'C');
    $pdf->Ln(2);

    // Letter Body
    $pdf->SetFont('helvetica', '', 10);
    $pdf->MultiCell(0, 5, 'Dear Mr./Ms. ' . htmlspecialchars($data['owner_last_name']) . ',', 0, 'L');
    $pdf->Ln(1);

    $block = htmlspecialchars($data['property']['block']);
    $lot = htmlspecialchars($data['property']['lot']);
    $balance = number_format($data['total_arrears'], 2);
    $companyName = htmlspecialchars($settings['company_name'] ?? 'Homeowners Association');
    $hoaEmail = htmlspecialchars($settings['hoa_contact_email'] ?? $settings['smtp_user'] ?? '');

    $body_html = '
    <p style="line-height: 1.3; text-align: justify;">
        We hope this letter finds you well. Based on our records, the account for your property at 
        <strong>Block ' . $block . ' Lot ' . $lot . '</strong> currently reflects an 
        <strong>outstanding balance of PHP ' . $balance . '</strong> in unpaid monthly association dues. 
        A detailed breakdown is provided on the following page for your reference.
    </p>';

    // Insert configurable delinquency notice if set
    $delinquency_notice = $settings['legal_delinquency_notice'] ?? '';
    if ($delinquency_notice !== '') {
        $body_html .= '
    <p style="line-height: 1.3; text-align: justify; background-color: #fff3e0; padding: 6px 8px; border-left: 3px solid #e65100;">
        <strong>Important:</strong> ' . htmlspecialchars($delinquency_notice) . '
    </p>';
    }

    $body_html .= '
    <p style="line-height: 1.3; text-align: justify;">
        As a valued member of <strong>' . $companyName . '</strong>, your monthly dues directly support 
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
    $pdf->Cell(0, 4, $companyName, 0, 1);
    $pdf->Ln(3);

    // Payment & Contact Info
    $pdf->SetDrawColor(180, 180, 180);
    $pdf->Line(18, $pdf->GetY(), $pageWidth - 18, $pdf->GetY());
    $pdf->Ln(2);
    $contact_html = '
    <p style="line-height: 1.3; font-size: 8.5pt; text-align: center;">
        <strong>Payment Options:</strong> Pay at the Greenfield Heights HOA Office (right side of Clubhouse) 
        or thru <strong>HOA GCash # 0912-345 6789</strong> (JA***E RO****N V.).<br/>
        For GCash payments, please send your confirmation screenshot to HOA Viber.<br/>
        <strong>Email:</strong> ' . $hoaEmail . '
    </p>';
    $pdf->writeHTML($contact_html, true, false, true, false, '');

    // --- PAGE 2: THE ATTACHMENT ---
    $pdf->AddPage();
    $pdf->SetMargins(20, 25, 20);
    
    // Title and Intro Text
    $pdf->SetFont('helvetica', 'B', 11);
    $pdf->Cell(0, 10, 'Attachment: Breakdown of Outstanding Dues', 0, 1, 'C');
    $pdf->Ln(5);
    $pdf->SetFont('helvetica', '', 11);
    $pdf->setCellHeightRatio(1.5);
    $pdf->Write(5, 'The following table provides a detailed breakdown of the unpaid monthly dues contributing to the total outstanding balance mentioned in the notice.');
    $pdf->Ln(10);

    // Arrears Table
    $unpaid_arrears_for_attachment = get_unpaid_arrears($pdo, $data['property']['id']);

    $arrears_html = '
    <table cellpadding="5" border="1" style="border-collapse: collapse;">
        <thead>
            <tr style="background-color: #f0f0f0; font-weight: bold;">
                <td style="width: 55%;">Month/Year</td>
                <td style="width: 45%; text-align: right;">Amount</td>
            </tr>
        </thead>
        <tbody>';
    
    foreach ($unpaid_arrears_for_attachment as $arrear) {
        $month_name = date('F Y', strtotime($arrear['year'] . '-' . $arrear['month'] . '-01'));
        $arrears_html .= '<tr><td style="width: 55%;">' . htmlspecialchars($month_name) . '</td><td style="width: 45%; text-align: right;">PHP ' . number_format($arrear['amount'], 2) . '</td></tr>';
    }
    
    $arrears_html .= '<tr style="background-color: #f0f0f0; font-weight: bold;">
        <td style="width: 55%;">TOTAL</td>
        <td style="width: 45%; text-align: right; color: #cc0000;">PHP ' . number_format($data['total_arrears'], 2) . '</td>
    </tr>';
    $arrears_html .= '</tbody></table>';
    
    $pdf->writeHTML($arrears_html, true, false, true, false, '');
    $pdf->Ln(5);

    // Output to a temporary file
    $temp_dir = sys_get_temp_dir();
    $filename = 'DelinquentLetter_Blk' . $data['property']['block'] . '_Lot' . $data['property']['lot'] . '_' . time() . '.pdf';
    $filepath = $temp_dir . '/' . $filename;
    $pdf->Output($filepath, 'F');
    return $filepath;
}

//=============================================================================
// BULK SOA PDF
//=============================================================================

/**
 * Generate a multi-page PDF with one SOA page per property.
 *
 * @param array $soa_data_array  Array of SOA data sets from get_soa_data_for_property()
 * @param array $settings        System settings
 * @return string|null  Path to temporary PDF file
 */
function generate_bulk_soa_pdf($soa_data_array, $settings) {
    if (!class_exists('TCPDF')) return null;
    
    $pdf = new TCPDF(PDF_PAGE_ORIENTATION, PDF_UNIT, 'LETTER', true, 'UTF-8', false);
    $pdf->SetCreator('HOA Management System');
    $pdf->SetAuthor($settings['company_name'] ?? 'HOA');
    $pdf->SetTitle('Bulk Statement of Accounts');
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    
    foreach ($soa_data_array as $index => $soa_data) {
        _render_soa_page($pdf, $soa_data, $settings);
    }
    
    $temp_dir = sys_get_temp_dir();
    $filename = 'BulkSOA_' . time() . '.pdf';
    $filepath = $temp_dir . '/' . $filename;
    $pdf->Output($filepath, 'F');
    return $filepath;
}

//=============================================================================
// SOA PAGE RENDERER (Internal Helper)
//=============================================================================

/**
 * Render a single SOA page into an existing TCPDF instance.
 *
 * @param TCPDF $pdf       Active TCPDF document
 * @param array $soa_data  SOA data for one property
 * @param array $settings  System settings
 */
function _render_soa_page($pdf, $soa_data, $settings) {
    $pdf->AddPage();
    $pdf->SetMargins(8, 4, 8);
    $pdf->SetAutoPageBreak(FALSE, 0);

    // Header Section (Logo and Company Info)
    $logo_path = !empty($settings['logo']) ? dirname(__DIR__) . DIRECTORY_SEPARATOR . $settings['logo'] : '';
    // Fall back to downloading logo_url if local file is missing
    if (empty($logo_path) || !file_exists($logo_path)) {
        $logo_url = $settings['logo_url'] ?? '';
        if (!empty($logo_url)) {
            $tmp_logo = sys_get_temp_dir() . '/hoa_logo_' . md5($logo_url) . '.png';
            if (!file_exists($tmp_logo)) {
                $img_data = @file_get_contents($logo_url);
                if ($img_data) { @file_put_contents($tmp_logo, $img_data); }
            }
            if (file_exists($tmp_logo)) { $logo_path = $tmp_logo; }
        }
    }
    if (!empty($logo_path) && file_exists($logo_path)) {
        $page_width = $pdf->getPageWidth();
        $image_width = 75;
        $image_x = ($page_width - $image_width) / 2;
        $pdf->Image($logo_path, $image_x, 4, $image_width, 0, '', '', 'T', false, 300, '', false, false, 0, false, false, false);
        $pdf->SetY($pdf->getImageRBY() + 1);
    } else {
        $pdf->SetY(28);
    }
    
    $pdf->SetFont('calibrib', '', 18);
    $pdf->Cell(0, 5, strtoupper($settings['company_name'] ?? 'Homeowners Association'), 0, 1, 'C');
    $pdf->SetFont('calibri', '', 11);
    $pdf->Cell(0, 3.5, 'Greenfield Heights Subdivision, Brgy. San Lucas, Lipa City, Batangas', 0, 1, 'C');
    $pdf->Cell(0, 3.5, 'NON VAT Reg TIN: ' . ($settings['tin_id'] ?? 'N/A'), 0, 1, 'C');
    $pdf->Ln(1);
    
    $prop = $soa_data['property'];
    $details_html = '
    <table cellpadding="0" border="0" width="92%" align="left" style="font-size: 16pt; padding-left: 40%;">
        <tr>
            <td width="32%"><b>NAME OF OWNER:</b></td>
            <td width="68%">' . strtoupper(($prop['last_name'] ?? '') . ', ' . ($prop['first_name'] ?? '')) . '</td>
        </tr>
        <tr>
            <td width="32%"><b>BLK and LOT:</b></td>
            <td width="68%"><b>Blk </b>' . str_pad($prop['block'], 3, '0', STR_PAD_LEFT) . ' <b>Lot </b>' . str_pad($prop['lot'], 4, '0', STR_PAD_LEFT) . '</td>
        </tr>
        <tr>
            <td width="32%"><b>LOT AREA:</b></td>
            <td width="68%">' . number_format($prop['lot_area'], 2) . ' sqm</td>
        </tr>
        <tr><td colspan="2" style="font-size:2pt;">&nbsp;</td></tr>
        <tr>
            <td width="32%"><b>PERIOD COVERED:</b></td>
            <td width="68%"><b style="font-size:16pt;">' . strtoupper($soa_data['period_covered']) . '</b></td>
        </tr>
        <tr>
            <td width="32%"><b>DUE DATE:</b></td>
            <td width="68%"><b>' . strtoupper($soa_data['due_date']) . '</b></td>
        </tr>
    </table>';
    $pdf->writeHTML($details_html, true, false, true, false, '');

    $pdf->SetFont('calibrib', '', 22);
    $pdf->Cell(0, 7, 'STATEMENT OF ACCOUNT', 0, 1, 'C');
   
    $payment_label = 'LESS: PAYMENT (' . ($soa_data['payment_period_label'] ?? '') . ')';

    $pdf->SetFont('calibri', '', 11);
    $billing_table_html = '
    <table cellpadding="7" cellspacing="0" style="font-size:18pt; border-collapse: collapse;" border="1">
        <tr style="background-color:#f2f2f2;">
            <th width="70%" align="center"><b>CURRENT BILLING</b></th>
            <th width="30%" align="center"><b>AMOUNT</b></th>
        </tr>
        <tr style="font-size:17pt;">
            <td><b>MONTHLY ASSOCIATION DUE for ' . strtoupper($soa_data['current_bill_months']) . '</b></td>
            <td><table border="0" cellpadding="0" cellspacing="0"><tr><td width="25%">Php</td><td width="75%" align="right"><b>' . number_format($soa_data['current_bill'], 2) . '</b></td></tr></table></td>
        </tr>
        <tr style="font-size:17pt;">
            <td><b>BALANCE FROM PREVIOUS STATEMENT</b></td>
            <td><table border="0" cellpadding="0" cellspacing="0"><tr><td width="25%">Php</td><td width="75%" align="right"><b>' . number_format($soa_data['previous_balance'], 2) . '</b></td></tr></table></td>
        </tr>
        <tr style="font-size:17pt;">
            <td><b>' . $payment_label . '</b></td>
            <td><table border="0" cellpadding="0" cellspacing="0"><tr><td width="25%">Php</td><td width="75%" align="right"><b>( ' . number_format($soa_data['payments_this_month'], 2) . ')</b></td></tr></table></td>
        </tr>
        <tr style="background-color:#f2f2f2; font-size:18pt; border-top:8px solid #000;">
            <td align="left"><b style="font-size: 20pt;">TOTAL AMOUNT DUE</b></td>
            <td><table border="0" cellpadding="0" cellspacing="0"><tr><td width="25%"><b style="font-size: 16pt;">Php</b></td><td width="75%" align="right"><b style="font-size: 16pt;">' . number_format($soa_data['total_due'], 2) . '</b></td></tr></table></td>
        </tr>
    </table>';
    $pdf->writeHTML($billing_table_html, true, false, true, false, '');
    
    $payment_cutoff_date = $soa_data['payment_cutoff_date'] ?? date('M j, Y');
    $reminders_html = '
    <div style="font-family: calibri; font-size: 17pt; text-align: center;">
        <b>Note: Pay at Greenfield Heights HOA Office</b> <b><span style="color:#cc0000;">(Tue &amp; Thurs 2pm-6pm, Sat 8am-12nn)</span></b><br/>
        <b>Or thru <span style="color:#cc0000;">HOA GCASH # 0912-345 6789</span> <span style="color:#cc0000;">(Maria Santos - Treasurer)</span></b>
    </div>
    <div style="font-family: calibri; font-size: 17pt;">
        <b>Important Reminder:</b><br/>
        <table cellpadding="1" cellspacing="0" border="0" style="font-size:16pt; width:96%; margin-left:7%;">
            <tr><td width="5%" valign="top">&nbsp;&nbsp;<b>1.</b></td><td width="95%" valign="top" style="text-align:left;"><b>This statement includes payments made until ' . $payment_cutoff_date . '.</b></td></tr>
            <tr><td valign="top">&nbsp;&nbsp;<b>2.</b></td><td valign="top" style="text-align:left;"><b>In this statement, a negative balance ( ) reflects an advance payment.</b></td></tr>
            <tr><td valign="top">&nbsp;&nbsp;<b>3.</b></td><td valign="top" style="text-align:left;"><b>Payment should be made on or before due date to avoid penalties of 1%/annum.</b></td></tr>
            <tr><td valign="top">&nbsp;&nbsp;<b>4.</b></td><td valign="top" style="text-align:left;"><b>For GCASH Payment, send your confirmation screenshot to HOA Viber.</b></td></tr>
            <tr><td valign="top">&nbsp;&nbsp;<b>5.</b></td><td valign="top" style="text-align:left;"><b>Accounts with TOTAL AMOUNT DUE equivalent to 4 or more months of the Monthly Association Due are considered DELINQUENT. Accounts with 3 months or less of unpaid dues remain in Good Standing.</b></td></tr>
            <tr><td valign="top">&nbsp;&nbsp;<b>6.</b></td><td valign="top" style="text-align:left;"><b>Contact the Treasurer to avail Payment Terms for Delinquent Accounts.</b></td></tr>
        </table>
    </div>';
    $pdf->writeHTML($reminders_html, true, false, true, false, '');

    // Legal SOA disclaimer
    $soa_disclaimer = $settings['legal_soa_disclaimer'] ?? '';
    if ($soa_disclaimer !== '') {
        $disclaimer_html = '
        <div style="font-family: calibri; font-size: 13pt; text-align: justify; margin-top: 8px; color: #666;">
            <b>Disclaimer:</b> ' . htmlspecialchars($soa_disclaimer) . '
        </div>';
        $pdf->writeHTML($disclaimer_html, true, false, true, false, '');
    }
}

//=============================================================================
// BULK LETTER TEMPLATE PDF
//=============================================================================

/**
 * Build the placeholder replacement map for a single property row.
 * Used by both generate_bulk_letter_pdf() and send_single_letter_email API action.
 */
function build_letter_replacements(array $prop, string $letterDate): array {
    $blockLot = 'Blk ' . ($prop['block'] ?? '') . ' Lot ' . ($prop['lot'] ?? '');
    $fullName  = trim(($prop['first_name'] ?? '') . ' ' . ($prop['last_name'] ?? ''));
    $balance   = (float)($prop['total_charges'] ?? 0) - (float)($prop['total_dues_payments'] ?? 0);
    $outstanding = $balance > 0 ? $balance : 0;
    $advance     = $balance < 0 ? abs($balance) : 0;
    $unpaid      = (int)($prop['unpaid_arrear_months'] ?? 0);
    $isNA        = empty($prop['buyers_acceptance_date']) || $prop['buyers_acceptance_date'] === '0000-00-00';
    $isMemUnpaid = empty($prop['membership_fee_paid']) || $prop['membership_fee_paid'] == 0;
    $delinquent  = !$isNA && (($unpaid >= 4 && $outstanding > 0.01) || $isMemUnpaid);
    $standing    = $isNA ? 'N/A' : ($delinquent ? 'Delinquent' : 'Good Standing');
    $moveIn      = $prop['move_in_date'] ?? '';
    $bad         = $prop['buyers_acceptance_date'] ?? '';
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
        '[Lot Area]'            => !empty($prop['lot_area']) ? number_format((float)$prop['lot_area'], 2) . ' sqm' : 'N/A',
        '[Model]'               => !empty($prop['model']) ? $prop['model'] : 'N/A',
        '[Move In Date]'        => $moveIn && $moveIn !== '0000-00-00' ? date('F j, Y', strtotime($moveIn)) : 'N/A',
        '[Acceptance Date]'     => $bad && $bad !== '0000-00-00' ? date('F j, Y', strtotime($bad)) : 'N/A',
        '[Email]'               => $prop['email'] ?? '',
        '[Phone]'               => $prop['phone'] ?? '',
        '[Date]'                => $letterDate ?: date('F j, Y'),
        '[Advance Payment]'     => 'PHP ' . number_format($advance, 2),
        '[Property ID]'         => (string)($prop['id'] ?? ''),
    ];
}

/**
 * Replace all letter placeholders in an HTML string for a given property.
 * Exposed as a top-level function so api.php can call it without instantiating TCPDF.
 */
function render_letter_placeholders(string $html, array $prop, string $letterDate = ''): string {
    $replacements = build_letter_replacements($prop, $letterDate);
    $htmlReplacements = array_map('htmlspecialchars', $replacements);
    $htmlReplacements['[Blk&amp;Lot]'] = htmlspecialchars($replacements['[Blk&Lot]']);
    $result = str_replace(array_keys($htmlReplacements), array_values($htmlReplacements), $html);
    return str_replace('[Blk&Lot]', htmlspecialchars($replacements['[Blk&Lot]']), $result);
}

/**
 * Generate a multi-page PDF from a letter template, one page per property.
 * Replaces placeholders like [Full Name], [Block and Lot], etc. with actual data.
 *
 * @param string $bodyHtml   HTML body content with placeholders
 * @param string $subject    Letter subject line
 * @param string $signName   Signatory name
 * @param string $signTitle  Signatory title
 * @param string $letterDate Date string for the letter
 * @param array  $properties Array of property data rows
 * @param array  $settings   System settings
 * @return string|null       Path to temporary PDF file
 */
function generate_bulk_letter_pdf($bodyHtml, $subject, $signName, $signTitle, $letterDate, $properties, $settings) {
    if (!class_exists('TCPDF')) return null;

    $pdf = new TCPDF(PDF_PAGE_ORIENTATION, PDF_UNIT, 'LETTER', true, 'UTF-8', false);
    $pdf->SetCreator('HOA Management System');
    $pdf->SetAuthor($settings['company_name'] ?? 'HOA');
    $pdf->SetTitle($subject ?: 'HOA Letter');
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);

    $logo_path = !empty($settings['logo']) ? dirname(__DIR__) . DIRECTORY_SEPARATOR . $settings['logo'] : '';
    $pageWidth = 215.9; // LETTER width in mm
    $companyName = $settings['company_name'] ?? 'Homeowners Association';

    foreach ($properties as $prop) {
        $pdf->AddPage();
        $pdf->SetMargins(18, 12, 18);
        $pdf->SetAutoPageBreak(false);

        // --- LOGO ---
        $logoWidth = 38;
        $logoX = $pageWidth - 18 - $logoWidth; // right-aligned
        if (file_exists($logo_path)) {
            try {
                $pdf->Image($logo_path, $logoX, 10, $logoWidth, 0, '', '', '', false, 300, '', false, false, 0);
            } catch (Exception $e) { /* skip */ }
        }
        $pdf->SetY(15);

        // --- TO / FROM / DATE / SUBJECT block ---
        $blockLot = 'Blk ' . ($prop['block'] ?? '') . ' Lot ' . ($prop['lot'] ?? '');
        $fullName = trim(($prop['first_name'] ?? '') . ' ' . ($prop['last_name'] ?? ''));
        // Format date to readable format if it looks like Y-m-d
        if ($letterDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $letterDate)) {
            $dateFormatted = date('F j, Y', strtotime($letterDate));
        } else {
            $dateFormatted = $letterDate ?: date('F j, Y');
        }

        // Use shared helper for all placeholder values
        $replacements = build_letter_replacements($prop, $dateFormatted);

        // Helper: replace placeholders in a plain-text field
        $replacePlain = function(string $text) use ($replacements): string {
            return str_replace(array_keys($replacements), array_values($replacements), $text);
        };

        // Helper: replace placeholders in an HTML body (HTML-escape values)
        $replaceHtml = function(string $html) use ($replacements): string {
            $htmlReplacements = array_map('htmlspecialchars', $replacements);
            $htmlReplacements['[Blk&amp;Lot]'] = htmlspecialchars($replacements['[Blk&Lot]']);
            $result = str_replace(array_keys($htmlReplacements), array_values($htmlReplacements), $html);
            return str_replace('[Blk&Lot]', htmlspecialchars($replacements['[Blk&Lot]']), $result);
        };

        // Derived values still needed for layout below
        $balance           = (float)($prop['total_charges'] ?? 0) - (float)($prop['total_dues_payments'] ?? 0);
        $outstandingBalance = $balance > 0 ? $balance : 0;

        // Apply to subject, sign name, and sign title (plain text)
        $resolvedSubject   = $replacePlain($subject);
        $resolvedSignName  = $replacePlain($signName);
        $resolvedSignTitle = $replacePlain($signTitle);

        // Header table — constrain width to avoid logo overlap
        $headerWidth = $pageWidth - 18 - 18 - $logoWidth - 8;
        $labelW = 22;
        $contentW = $headerWidth - $labelW;
        $pdf->SetFont('helvetica', '', 10);
        $header_html = '
        <table cellpadding="2" cellspacing="0" style="font-size:10pt;">
            <tr><td width="' . $labelW . 'mm"><b>To:</b></td><td width="' . $contentW . 'mm">' . htmlspecialchars($blockLot) . '</td></tr>
            <tr><td width="' . $labelW . 'mm"><b>From:</b></td><td width="' . $contentW . 'mm">' . htmlspecialchars($companyName) . '</td></tr>
            <tr><td width="' . $labelW . 'mm"><b>Date:</b></td><td width="' . $contentW . 'mm">' . htmlspecialchars($dateFormatted) . '</td></tr>
            <tr><td width="' . $labelW . 'mm"><b>Subject:</b></td><td width="' . $contentW . 'mm"><b>' . htmlspecialchars($resolvedSubject) . '</b></td></tr>
        </table>';
        $pdf->writeHTML($header_html, true, false, true, false, '');
        $pdf->Ln(3);

        // --- Thin separator ---
        $pdf->SetDrawColor(180, 180, 180);
        $pdf->Line(18, $pdf->GetY(), $pageWidth - 18, $pdf->GetY());
        $pdf->Ln(4);

        // --- BODY with placeholder replacement ---

        $letterBody = $replaceHtml($bodyHtml);

        $pdf->SetFont('helvetica', '', 10);
        $body_wrapped = '<div style="line-height:1.4; text-align:justify;">' . $letterBody . '</div>';
        $pdf->writeHTML($body_wrapped, true, false, true, false, '');
        $pdf->Ln(6);

        // --- SIGNATURE block ---
        if ($resolvedSignName) {
            $pdf->SetFont('helvetica', '', 10);
            $pdf->Cell(0, 5, 'Sincerely,', 0, 1);
            $pdf->Ln(8);
            $pdf->SetFont('helvetica', 'B', 10);
            $pdf->Cell(0, 5, $resolvedSignName, 0, 1);
            if ($resolvedSignTitle) {
                $pdf->SetFont('helvetica', '', 9);
                $pdf->Cell(0, 5, $resolvedSignTitle, 0, 1);
            }
            $pdf->SetFont('helvetica', '', 8);
            $pdf->Cell(0, 4, $companyName, 0, 1);
        }
    }

    $temp_dir = sys_get_temp_dir();
    $filename = 'BulkLetter_' . date('Ymd_His') . '.pdf';
    $filepath = $temp_dir . '/' . $filename;
    $pdf->Output($filepath, 'F');
    return $filepath;
}

/**
 * Generate a single-page general letter (no recipient/placeholder replacement).
 */
function generate_general_letter_pdf($bodyHtml, $subject, $signName, $signTitle, $letterDate, $settings) {
    if (!class_exists('TCPDF')) return null;

    $pdf = new TCPDF(PDF_PAGE_ORIENTATION, PDF_UNIT, 'LETTER', true, 'UTF-8', false);
    $pdf->SetCreator('HOA Management System');
    $pdf->SetAuthor($settings['company_name'] ?? 'HOA');
    $pdf->SetTitle($subject ?: 'HOA Letter');
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);

    $logo_path = !empty($settings['logo']) ? dirname(__DIR__) . DIRECTORY_SEPARATOR . $settings['logo'] : '';
    $pageWidth = 215.9;
    $companyName = $settings['company_name'] ?? 'Homeowners Association';
    // Format date to readable format if it looks like Y-m-d
    if ($letterDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $letterDate)) {
        $dateFormatted = date('F j, Y', strtotime($letterDate));
    } else {
        $dateFormatted = $letterDate ?: date('F j, Y');
    }

    $pdf->AddPage();
    $pdf->SetMargins(18, 12, 18);
    $pdf->SetAutoPageBreak(true, 20);

    // Logo
    $logoWidth = 38;
    $logoX = $pageWidth - 18 - $logoWidth;
    if (file_exists($logo_path)) {
        try { $pdf->Image($logo_path, $logoX, 10, $logoWidth, 0, '', '', '', false, 300, '', false, false, 0); } catch (Exception $e) {}
    }
    $pdf->SetY(15);

    // From / Date / Subject (no "To:" line) — constrain width to avoid logo overlap
    $headerWidth = $pageWidth - 18 - 18 - $logoWidth - 8;
    $labelW = 22;
    $contentW = $headerWidth - $labelW;
    $pdf->SetFont('helvetica', '', 10);
    $header_html = '
    <table cellpadding="2" cellspacing="0" style="font-size:10pt;">
        <tr><td width="' . $labelW . 'mm"><b>From:</b></td><td width="' . $contentW . 'mm">' . htmlspecialchars($companyName) . '</td></tr>
        <tr><td width="' . $labelW . 'mm"><b>Date:</b></td><td width="' . $contentW . 'mm">' . htmlspecialchars($dateFormatted) . '</td></tr>
        <tr><td width="' . $labelW . 'mm"><b>Subject:</b></td><td width="' . $contentW . 'mm"><b>' . htmlspecialchars($subject) . '</b></td></tr>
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
    if ($signName) {
        $pdf->SetFont('helvetica', '', 10);
        $pdf->Cell(0, 5, 'Sincerely,', 0, 1);
        $pdf->Ln(8);
        $pdf->SetFont('helvetica', 'B', 10);
        $pdf->Cell(0, 5, $signName, 0, 1);
        if ($signTitle) {
            $pdf->SetFont('helvetica', '', 9);
            $pdf->Cell(0, 5, $signTitle, 0, 1);
        }
        $pdf->SetFont('helvetica', '', 8);
        $pdf->Cell(0, 4, $companyName, 0, 1);
    }

    $temp_dir = sys_get_temp_dir();
    $filepath = $temp_dir . '/GeneralLetter_' . date('Ymd_His') . '.pdf';
    $pdf->Output($filepath, 'F');
    return $filepath;
}

/**
 * Generate an attendance sheet PDF to be appended to a letter.
 * Returns path to temp PDF file.
 */
function generate_attendance_for_letter($pdo, $opts, $settings, $letterDate) {
    if (!class_exists('TCPDF')) return null;

    $att_title   = $opts['title'] ?? 'Homeowners List';
    $att_filter  = $opts['filter'] ?? 'all';
    $orientation = in_array($opts['orientation'] ?? 'L', ['P','L']) ? $opts['orientation'] : 'L';
    $columns     = $opts['columns'] ?? ['blocklot','name','signature'];
    $att_blocks  = $opts['blocks'] ?? [];
    $att_prop_ids = $opts['property_ids'] ?? [];
    if (!is_array($columns)) $columns = ['blocklot','name','signature'];

    // Fetch properties with standing data
    $att_sql = "
        SELECT p.id, p.block, p.lot, o.first_name, o.last_name, p.is_pasalo, p.assumed_by_name,
               p.buyers_acceptance_date, p.membership_fee_paid,
               COALESCE(charges.total_charges, 0) as total_charges,
               COALESCE(payments.total_dues_payments, 0) as total_dues_payments,
               COALESCE(unpaid.unpaid_arrear_months, 0) as unpaid_arrear_months
        FROM properties p
        LEFT JOIN owners o ON p.owner_id = o.id
        LEFT JOIN (SELECT property_id, SUM(amount) as total_charges FROM arrears WHERE status != 'voided' GROUP BY property_id) charges ON p.id = charges.property_id
        LEFT JOIN (SELECT property_id, SUM(amount) as total_dues_payments FROM payments WHERE LOWER(payment_type) IN ('monthly_dues','monthly dues') GROUP BY property_id) payments ON p.id = payments.property_id
        LEFT JOIN (SELECT property_id, COUNT(*) as unpaid_arrear_months FROM arrears WHERE status = 'unpaid' GROUP BY property_id) unpaid ON p.id = unpaid.property_id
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
    $all_props = $stmt->fetchAll();

    // Load payment terms for on_terms detection
    $termsMap = [];
    foreach ($pdo->query("SELECT property_id FROM payment_terms WHERE status = 'active'")->fetchAll() as $t) {
        $termsMap[(int)$t['property_id']] = true;
    }
    $pt_gs = get_setting($pdo, 'payment_terms_good_standing') === '1';

    // Apply standing filter
    $att_rows = [];
    foreach ($all_props as $prop) {
        $bal = (float)$prop['total_charges'] - (float)$prop['total_dues_payments'];
        $um = (int)$prop['unpaid_arrear_months'];
        $is_na = empty($prop['buyers_acceptance_date']);
        $is_mu = empty($prop['membership_fee_paid']);
        $is_del = !$is_na && (($um >= 4 && $bal > 0.01) || $is_mu);
        $has_terms = isset($termsMap[(int)($prop['id'] ?? 0)]);
        $is_ot = $is_del && $has_terms;
        if ($is_ot && $pt_gs) $is_del = false;
        $is_good = !$is_na && !$is_del && !$is_ot;

        $standing = $is_na ? 'na' : ($is_ot ? 'on_terms' : ($is_del ? 'delinquent' : 'good_standing'));

        if ($att_filter === 'all' || $att_filter === 'general' || $att_filter === 'not_na' || $att_filter === 'by_block' || $att_filter === 'custom') {
            $att_rows[] = $prop;
        } elseif ($att_filter === $standing) {
            $att_rows[] = $prop;
        }
    }

    if (empty($att_rows)) return null;

    // Build PDF
    $pdf = new TCPDF($orientation, 'mm', 'LETTER', true, 'UTF-8', false);
    $pdf->SetCreator('HOA Management System');
    $pdf->SetAuthor($settings['company_name'] ?? 'HOA');
    $pdf->SetTitle(htmlspecialchars($att_title));
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->SetAutoPageBreak(true, 15);

    $pw = $orientation === 'L' ? 279.4 : 215.9;
    $margin_lr = 12;
    $usable = $pw - ($margin_lr * 2);
    $row_h = 9;

    // Column definitions — order comes from frontend (user drag-and-drop)
    $col_defs = [['label' => '#', 'width' => 10, 'align' => 'C']];
    $fixed_w = 10;
    $flex_cols = [];
    foreach ($columns as $c) {
        switch ($c) {
            case 'blocklot':      $col_defs[] = ['label' => 'BLK / LOT', 'width' => 28, 'align' => 'C']; $fixed_w += 28; break;
            case 'name':          $col_defs[] = ['label' => 'HOMEOWNER NAME', 'width' => 0, 'align' => 'L', 'flex' => true]; $flex_cols[] = count($col_defs) - 1; break;
            case 'signature':     $col_defs[] = ['label' => 'SIGNATURE', 'width' => 0, 'align' => 'C', 'flex' => true]; $flex_cols[] = count($col_defs) - 1; break;
            case 'timein':        $col_defs[] = ['label' => 'TIME IN', 'width' => 22, 'align' => 'C']; $fixed_w += 22; break;
            case 'voting':        $col_defs[] = ['label' => 'VOTE / POLL', 'width' => 0, 'align' => 'C', 'flex' => true]; $flex_cols[] = count($col_defs) - 1; break;
            case 'voting_yesno':
                $col_defs[] = ['label' => 'YES', 'width' => 18, 'align' => 'C']; $fixed_w += 18;
                $col_defs[] = ['label' => 'NO', 'width' => 18, 'align' => 'C']; $fixed_w += 18;
                break;
            case 'remarks':       $col_defs[] = ['label' => 'REMARKS', 'width' => 0, 'align' => 'L', 'flex' => true]; $flex_cols[] = count($col_defs) - 1; break;
            case 'blank':         $col_defs[] = ['label' => '', 'width' => 0, 'align' => 'C', 'flex' => true]; $flex_cols[] = count($col_defs) - 1; break;
        }
    }
    $remaining = $usable - $fixed_w;
    if (count($flex_cols) > 0) {
        $name_idx = null;
        foreach ($flex_cols as $fi) { if ($col_defs[$fi]['label'] === 'HOMEOWNER NAME') $name_idx = $fi; }
        if ($name_idx !== null && count($flex_cols) > 1) {
            $name_w = min($remaining * 0.45, 80);
            $col_defs[$name_idx]['width'] = $name_w;
            $others_w = ($remaining - $name_w) / (count($flex_cols) - 1);
            foreach ($flex_cols as $fi) { if ($fi !== $name_idx) $col_defs[$fi]['width'] = $others_w; }
        } else {
            $each = $remaining / count($flex_cols);
            foreach ($flex_cols as $fi) { $col_defs[$fi]['width'] = $each; }
        }
    } elseif ($remaining > 0) {
        // No columns selected — add one blank column to fill the row
        $col_defs[] = ['label' => '', 'width' => $remaining, 'align' => 'C'];
    }

    // Header renderer
    $companyName = $settings['company_name'] ?? 'Homeowners Association';
    $att_date_str = $letterDate ?: date('Y-m-d');
    $renderHeader = function() use ($pdf, $settings, $att_title, $att_date_str, $companyName) {
        $logo_path = !empty($settings['logo']) ? dirname(__DIR__) . DIRECTORY_SEPARATOR . $settings['logo'] : '';
        if (!empty($logo_path) && file_exists($logo_path)) {
            $iw = 55;
            $pdf->Image($logo_path, ($pdf->getPageWidth() - $iw) / 2, 8, $iw, 0, '', '', 'T', false, 300);
            $pdf->SetY($pdf->getImageRBY() + 1);
        } else {
            $pdf->SetY(12);
        }
        $pdf->SetFont('helvetica', 'B', 14);
        $pdf->Cell(0, 6, strtoupper($companyName), 0, 1, 'C');
        $pdf->SetFont('helvetica', '', 9);
        $pdf->Cell(0, 4, $settings['hoa_address'] ?? '', 0, 1, 'C');
        $pdf->Ln(2);
        // Auto-shrink title font if text is too wide for the page
        $titleText = strtoupper(htmlspecialchars_decode($att_title));
        $titleFont = 13;
        $maxW = $pdf->getPageWidth() - ($pdf->getMargins()['left'] + $pdf->getMargins()['right']);
        $pdf->SetFont('helvetica', 'B', $titleFont);
        while ($titleFont > 8 && $pdf->GetStringWidth($titleText) > $maxW) {
            $titleFont -= 0.5;
            $pdf->SetFont('helvetica', 'B', $titleFont);
        }
        $pdf->MultiCell(0, 6, $titleText, 0, 'C', false, 1);
        $dateF = date('F j, Y', strtotime($att_date_str));
        $pdf->SetFont('helvetica', '', 9);
        $pdf->Cell(0, 4, $dateF, 0, 1, 'C');
        $pdf->Ln(3);
    };

    $renderTableHeader = function() use ($pdf, $col_defs, $row_h) {
        $pdf->SetFont('helvetica', 'B', 8);
        $pdf->SetFillColor(230, 230, 230);
        foreach ($col_defs as $i => $cd) {
            $nl = ($i === count($col_defs) - 1) ? 1 : 0;
            $pdf->Cell($cd['width'], $row_h, $cd['label'], 1, $nl, 'C', true);
        }
    };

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
        $blk_lot = 'Blk ' . $row['block'] . ' Lot ' . $row['lot'];

        foreach ($col_defs as $i => $cd) {
            $nl = ($i === count($col_defs) - 1) ? 1 : 0;
            $val = '';
            switch ($cd['label']) {
                case '#': $val = $n; break;
                case 'BLK / LOT': $val = $blk_lot; break;
                case 'HOMEOWNER NAME': $val = $display_name; break;
                default: $val = ''; break;
            }
            $pdf->Cell($cd['width'], $row_h, $val, 1, $nl, $cd['align']);
        }
    }

    // Page numbers
    $total = $pdf->getNumPages();
    for ($i = 1; $i <= $total; $i++) {
        $pdf->setPage($i);
        $pdf->SetFont('helvetica', 'I', 8);
        $pdf->SetXY($margin_lr, $pdf->getPageHeight() - 12);
        $pdf->Cell(0, 8, "Page $i of $total", 0, 0, 'C');
    }

    $temp_dir = sys_get_temp_dir();
    $filepath = $temp_dir . '/Attendance_' . date('Ymd_His') . '.pdf';
    $pdf->Output($filepath, 'F');
    return $filepath;
}

/**
 * Merge two TCPDF-generated PDF files by importing pages from the second into the first.
 * Returns path to the merged file (the first file is replaced).
 */
function merge_pdfs($file1, $file2) {
    if (!class_exists('TCPDF')) return $file1;

    // Load FPDI — try composer autoload first, then FPDI's own autoloader
    $vendor_autoload = dirname(__DIR__) . '/vendor/autoload.php';
    $fpdi_autoload = dirname(__DIR__) . '/vendor/setasign/fpdi/src/autoload.php';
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
            $size = $merger->getTemplateSize($tplId);
            $merger->AddPage($size['orientation'], [$size['width'], $size['height']]);
            $merger->useTemplate($tplId);
        }

        // Import file2 pages
        $pageCount2 = $merger->setSourceFile($file2);
        for ($i = 1; $i <= $pageCount2; $i++) {
            $tplId = $merger->importPage($i);
            $size = $merger->getTemplateSize($tplId);
            $merger->AddPage($size['orientation'], [$size['width'], $size['height']]);
            $merger->useTemplate($tplId);
        }

        $merged_path = sys_get_temp_dir() . '/MergedLetter_' . date('Ymd_His') . '.pdf';
        $merger->Output($merged_path, 'F');
        @unlink($file1);
        @unlink($file2);
        return $merged_path;
    }

    // Fallback: simple binary concatenation approach using raw PDF append
    // Read both files, use GS (ghostscript) if available
    $gs = '/usr/bin/gs';
    if (file_exists($gs) || (strtoupper(substr(PHP_OS, 0, 3)) !== 'WIN' && shell_exec('which gs 2>/dev/null'))) {
        $merged_path = sys_get_temp_dir() . '/MergedLetter_' . date('Ymd_His') . '.pdf';
        $cmd = escapeshellarg($gs) . ' -dBATCH -dNOPAUSE -q -sDEVICE=pdfwrite -sOutputFile='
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

    // Last fallback: just return file1 (attendance not appended)
    @unlink($file2);
    return $file1;
}
