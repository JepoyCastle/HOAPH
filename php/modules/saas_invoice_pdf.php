<?php
declare(strict_types=1);
/**
 * saas_invoice_pdf.php — Server-generated invoice PDF for a single transaction.
 *
 * handle_saas_download_invoice streams a branded HOA PH invoice (TCPDF) for one
 * payment. On success it sends the PDF and exits; on any error it RETURNS a
 * normal JSON error array so the API dispatcher can emit it.
 */

/**
 * Locate and load TCPDF from the SaaS layer (or the tenant-app fallback on the
 * same host). Returns true if the TCPDF class is available.
 */
function saas_load_tcpdf(): bool
{
    if (class_exists('TCPDF')) {
        return true;
    }
    $candidates = [
        __DIR__ . '/../../tcpdf/tcpdf.php',      // /var/www/hoaph/tcpdf/tcpdf.php
        '/var/www/hoaph-app/tcpdf/tcpdf.php',    // shared host fallback
    ];
    foreach ($candidates as $path) {
        if (is_file($path)) {
            $cfg = dirname($path) . '/config/tcpdf_config.php';
            if (is_file($cfg)) {
                require_once $cfg;
            }
            require_once $path;
            return class_exists('TCPDF');
        }
    }
    return false;
}

/**
 * Stream a PDF invoice for a paid/pending transaction belonging to this tenant.
 *
 * @param PDO   $pdo
 * @param int   $tenant_id
 * @param array $data {payment_id?: int, invoice_id?: int}
 * @return array{status: string, message: string}  (only on error — success exits)
 */
function handle_saas_download_invoice(PDO $pdo, int $tenant_id, array $data): array
{
    $payment_id = (int) ($data['payment_id'] ?? 0);
    $invoice_id = (int) ($data['invoice_id'] ?? 0);

    if ($payment_id <= 0 && $invoice_id <= 0) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'A payment or invoice ID is required.'];
    }

    // Resolve the payment (+ its invoice) or a standalone invoice, tenant-scoped.
    if ($payment_id > 0) {
        $stmt = $pdo->prepare(
            'SELECT p.id AS payment_id, p.amount AS paid_amount, p.currency, p.payment_method,
                    p.status AS payment_status, p.gateway_payment_id, p.paid_at, p.created_at AS payment_created,
                    i.id AS invoice_id, i.invoice_number, i.description, i.amount AS invoice_amount,
                    i.status AS invoice_status, i.property_count,
                    i.billing_period_start, i.billing_period_end, i.due_date
             FROM saas_payments p
             LEFT JOIN saas_invoices i ON i.id = p.invoice_id
             WHERE p.id = ? AND p.tenant_id = ? LIMIT 1'
        );
        $stmt->execute([$payment_id, $tenant_id]);
    } else {
        $stmt = $pdo->prepare(
            'SELECT NULL AS payment_id, i.amount AS paid_amount, i.currency, NULL AS payment_method,
                    i.status AS payment_status, NULL AS gateway_payment_id, i.paid_at, i.created_at AS payment_created,
                    i.id AS invoice_id, i.invoice_number, i.description, i.amount AS invoice_amount,
                    i.status AS invoice_status, i.property_count,
                    i.billing_period_start, i.billing_period_end, i.due_date
             FROM saas_invoices i
             WHERE i.id = ? AND i.tenant_id = ? LIMIT 1'
        );
        $stmt->execute([$invoice_id, $tenant_id]);
    }
    $row = $stmt->fetch();

    if (!$row || empty($row['invoice_number'])) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Invoice not found.'];
    }

    // Tenant / issuer details.
    $t_stmt = $pdo->prepare('SELECT hoa_name, slug FROM saas_tenants WHERE id = ? LIMIT 1');
    $t_stmt->execute([$tenant_id]);
    $tenant = $t_stmt->fetch() ?: ['hoa_name' => 'HOA', 'slug' => ''];

    if (!saas_load_tcpdf()) {
        http_response_code(503);
        error_log('saas_download_invoice: TCPDF not available on the SaaS layer.');
        return ['status' => 'error', 'message' => 'Invoice PDF is temporarily unavailable. Please try again later.'];
    }

    // ── Build values ──────────────────────────────────────────────────────
    $currency   = $row['currency'] ?: 'PHP';
    $amount     = number_format((float) ($row['paid_amount'] ?? $row['invoice_amount'] ?? 0), 2);
    $inv_no     = (string) $row['invoice_number'];
    $desc       = (string) ($row['description'] ?? 'HOA PH subscription');
    $status     = strtoupper((string) ($row['payment_status'] ?? 'PENDING'));
    $paid_at    = $row['paid_at'] ? date('M j, Y g:i A', strtotime($row['paid_at'])) : '—';
    $issued     = $row['payment_created'] ? date('M j, Y', strtotime($row['payment_created'])) : date('M j, Y');
    $ref        = $row['gateway_payment_id'] ?: ('PAY-' . str_pad((string) ($row['payment_id'] ?? 0), 6, '0', STR_PAD_LEFT));
    $method_map = [
        'card' => 'Card', 'gcash' => 'GCash', 'maya' => 'Maya', 'grab_pay' => 'GrabPay',
        'qrph' => 'QR Ph', 'bank_transfer' => 'Bank transfer', 'over_the_counter' => 'Over the counter',
        'manual' => 'Manual', 'migration_credit' => 'Migration credit',
    ];
    $method     = $method_map[$row['payment_method'] ?? ''] ?? ucfirst((string) ($row['payment_method'] ?? '—'));
    $props      = $row['property_count'] !== null ? (int) $row['property_count'] : null;
    $period     = ($row['billing_period_start'] && $row['billing_period_end'])
        ? date('M j, Y', strtotime($row['billing_period_start'])) . ' – ' . date('M j, Y', strtotime($row['billing_period_end']))
        : '—';

    $e = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $props_row = $props !== null
        ? '<tr><td style="color:#64748b;">Properties covered</td><td align="right"><strong>' . $props . '</strong></td></tr>'
        : '';

    $html = '
    <table cellpadding="6" style="width:100%;">
      <tr>
        <td style="font-size:22px;font-weight:bold;color:#0d6efd;">HOA PH</td>
        <td align="right" style="font-size:20px;font-weight:bold;color:#0f172a;">INVOICE</td>
      </tr>
      <tr>
        <td style="color:#64748b;font-size:10px;">HOA PH — HOA Management System<br/>hoaph.site</td>
        <td align="right" style="font-size:10px;color:#334155;">
          Invoice&nbsp;<strong>' . $e($inv_no) . '</strong><br/>
          Issued ' . $e($issued) . '<br/>
          Status: <strong>' . $e($status) . '</strong>
        </td>
      </tr>
    </table>
    <br/>
    <table cellpadding="6" style="width:100%;border:1px solid #e2e8f0;">
      <tr style="background-color:#f8fafc;"><td style="font-weight:bold;color:#0f172a;">Billed to</td></tr>
      <tr><td>' . $e($tenant['hoa_name']) . '</td></tr>
    </table>
    <br/>
    <table cellpadding="8" style="width:100%;border:1px solid #e2e8f0;">
      <tr style="background-color:#f8fafc;">
        <td style="font-weight:bold;color:#0f172a;">Description</td>
        <td align="right" style="font-weight:bold;color:#0f172a;">Amount</td>
      </tr>
      <tr>
        <td>' . $e($desc) . '<br/><span style="color:#64748b;font-size:9px;">Billing period: ' . $e($period) . '</span></td>
        <td align="right">' . $e($currency) . ' ' . $e($amount) . '</td>
      </tr>
    </table>
    <br/>
    <table cellpadding="5" style="width:100%;">
      ' . $props_row . '
      <tr><td style="color:#64748b;">Payment method</td><td align="right">' . $e($method) . '</td></tr>
      <tr><td style="color:#64748b;">Reference no.</td><td align="right">' . $e($ref) . '</td></tr>
      <tr><td style="color:#64748b;">Paid at</td><td align="right">' . $e($paid_at) . '</td></tr>
      <tr><td style="border-top:2px solid #0f172a;font-weight:bold;font-size:13px;">Total</td>
          <td align="right" style="border-top:2px solid #0f172a;font-weight:bold;font-size:13px;color:#0d6efd;">' . $e($currency) . ' ' . $e($amount) . '</td></tr>
    </table>
    <br/><br/>
    <span style="color:#94a3b8;font-size:9px;">This invoice was generated by HOA PH. For questions, contact hoamsph@gmail.com.</span>
    ';

    try {
        $pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->SetCreator('HOA PH');
        $pdf->SetAuthor('HOA PH');
        $pdf->SetTitle('Invoice ' . $inv_no);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(15, 15, 15);
        $pdf->SetAutoPageBreak(true, 15);
        $pdf->AddPage();
        $pdf->writeHTML($html, true, false, true, false, '');
        $out = $pdf->Output('invoice_' . preg_replace('/[^A-Za-z0-9_-]/', '', $inv_no) . '.pdf', 'S');
    } catch (\Throwable $ex) {
        http_response_code(500);
        error_log('saas_download_invoice: TCPDF render failed: ' . $ex->getMessage());
        return ['status' => 'error', 'message' => 'Could not generate the invoice PDF.'];
    }

    // Stream the file and stop before the JSON dispatcher runs.
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="invoice_' . preg_replace('/[^A-Za-z0-9_-]/', '', $inv_no) . '.pdf"');
    header('Content-Length: ' . strlen($out));
    header('Cache-Control: private, no-store');
    echo $out;
    exit;
}
