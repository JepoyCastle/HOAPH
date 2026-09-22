<?php
declare(strict_types=1);

/**
 * Letter Templates module.
 *
 * Manages reusable letter templates and handles single-email dispatch
 * for letters, announcements, and portal migration emails.
 */

// Letter templates table is provisioned by migration 042 (no runtime DDL).
function _ensure_letter_templates_table(PDO $pdo): void
{
    static $ok = null;
    if ($ok === true) {
        return;
    }
    try {
        $pdo->query('SELECT 1 FROM letter_templates LIMIT 1');
        $ok = true;
    } catch (\PDOException $e) {
        $ok = false;
        error_log('_ensure_letter_templates_table: missing table — apply migrations/042_runtime_ddl_tables.sql');
    }
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_get_letter_templates(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['admin', 'superadmin']) && !$granted) {
        return ['status' => 'error', 'message' => 'Forbidden.'];
    }
    _ensure_letter_templates_table($pdo);
    $stmt = $pdo->query("SELECT * FROM letter_templates ORDER BY updated_at DESC");
    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_save_letter_template(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['admin', 'superadmin']) && !$granted) {
        return ['status' => 'error', 'message' => 'Forbidden.'];
    }
    _ensure_letter_templates_table($pdo);
    $tpl_id    = !empty($data['id']) ? (int)$data['id'] : null;
    $name      = trim($data['name'] ?? '');
    $subject   = trim($data['subject'] ?? '');
    $body      = $data['body'] ?? '';
    $sign_name = trim($data['sign_name'] ?? '');
    $sign_title= trim($data['sign_title'] ?? '');

    if (empty($name)) {
        return ['status' => 'error', 'message' => 'Template name is required.'];
    }
    if ($tpl_id) {
        $pdo->prepare("UPDATE letter_templates SET name=?, subject=?, body=?, sign_name=?, sign_title=? WHERE id=?")
            ->execute([$name, $subject, $body, $sign_name, $sign_title, $tpl_id]);
        log_action($pdo, $user_id, 'LETTER_TEMPLATE_UPDATE', "Updated letter template: {$name}");
    } else {
        $pdo->prepare("INSERT INTO letter_templates (name, subject, body, sign_name, sign_title, created_by) VALUES (?,?,?,?,?,?)")
            ->execute([$name, $subject, $body, $sign_name, $sign_title, $user_id]);
        $tpl_id = (int)$pdo->lastInsertId();
        log_action($pdo, $user_id, 'LETTER_TEMPLATE_CREATE', "Created letter template: {$name}");
    }
    return ['status' => 'success', 'message' => 'Template saved.', 'id' => $tpl_id];
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_delete_letter_template(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['admin', 'superadmin']) && !$granted) {
        return ['status' => 'error', 'message' => 'Forbidden.'];
    }
    $tpl_id = (int)($data['id'] ?? 0);
    if (!$tpl_id) {
        return ['status' => 'error', 'message' => 'Template ID required.'];
    }
    $pdo->prepare("DELETE FROM letter_templates WHERE id = ?")->execute([$tpl_id]);
    log_action($pdo, $user_id, 'LETTER_TEMPLATE_DELETE', "Deleted letter template ID: {$tpl_id}");
    return ['status' => 'success', 'message' => 'Template deleted.'];
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_get_letter_homeowners(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['admin', 'superadmin']) && !$granted) {
        return ['status' => 'error', 'message' => 'Forbidden.'];
    }
    $stmt = $pdo->query("
        SELECT p.id AS property_id, p.block, p.lot, o.first_name, o.last_name, o.email
        FROM properties p LEFT JOIN owners o ON p.owner_id = o.id
        WHERE p.consolidated_with_id IS NULL
        ORDER BY CAST(p.block AS UNSIGNED), CAST(p.lot AS UNSIGNED)
    ");
    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_send_single_letter_email(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['admin', 'superadmin']) && !$granted) {
        return ['status' => 'error', 'message' => 'Forbidden.'];
    }
    $recipient   = trim($data['email'] ?? '');
    $property_id = (int)($data['property_id'] ?? 0);
    $body        = $data['body'] ?? '';
    $subject     = $data['subject'] ?? 'Letter from HOA';
    $sign_name   = $data['sign_name'] ?? '';
    $sign_title  = $data['sign_title'] ?? '';
    $letter_date = $data['letter_date'] ?? date('F j, Y');

    if (!$recipient || !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        return ['status' => 'error', 'message' => 'Invalid recipient email.'];
    }
    $settings = get_all_settings($pdo);
    $settings = array_merge($settings, get_effective_smtp_settings($pdo));
    if (empty($settings['smtp_host'])) {
        return ['status' => 'error', 'message' => 'SMTP not configured.'];
    }
    if (!ensure_phpmailer()) {
        return ['status' => 'error', 'message' => 'Email library unavailable.'];
    }

    $prop = null;
    if ($property_id > 0) {
        $stmt = $pdo->prepare("
            SELECT p.*, o.first_name, o.last_name, o.email, o.phone,
                   COALESCE(ch.total_charges,0) as total_charges,
                   COALESCE(pm.total_dues_payments,0) as total_dues_payments,
                   COALESCE(un.unpaid_arrear_months,0) as unpaid_arrear_months
            FROM properties p LEFT JOIN owners o ON p.owner_id=o.id
            LEFT JOIN (SELECT property_id, SUM(amount) total_charges FROM arrears WHERE status!='voided' GROUP BY property_id) ch ON ch.property_id=p.id
            LEFT JOIN (SELECT property_id, SUM(amount) total_dues_payments FROM payments WHERE LOWER(payment_type) IN ('monthly_dues','monthly dues') GROUP BY property_id) pm ON pm.property_id=p.id
            LEFT JOIN (SELECT property_id, COUNT(*) unpaid_arrear_months FROM arrears WHERE status='unpaid' GROUP BY property_id) un ON un.property_id=p.id
            WHERE p.id=?
        ");
        $stmt->execute([$property_id]);
        $prop = $stmt->fetch(PDO::FETCH_ASSOC);
    }

    if ($prop && function_exists('render_letter_placeholders')) {
        $body    = render_letter_placeholders($body, $prop, $letter_date);
        $subject = render_letter_placeholders($subject, $prop, $letter_date);
    }

    $full_body = $body;
    if ($sign_name)  { $full_body .= '<br><br>' . htmlspecialchars($sign_name); }
    if ($sign_title) { $full_body .= '<br>' . htmlspecialchars($sign_title); }

    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    $mail->setFrom($settings['smtp_user'], $settings['company_name'] ?? 'HOA Admin');
    $mail->addAddress($recipient);
    $mail->isHTML(true);
    $mail->Subject = $subject;
    $mail->Body    = function_exists('get_email_template') ? get_email_template($subject, $full_body, $settings) : $full_body;
    send_mail_with_fallback($mail, $settings);

    return ['status' => 'success'];
}

// ─────────────────────────────────────────────────────────────────────────────
// ANNOUNCEMENTS — recipient list + single-send
// ─────────────────────────────────────────────────────────────────────────────
function handle_get_recipients_for_announcement(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['admin', 'superadmin']) && !$granted) {
        return ['status' => 'error', 'message' => 'Forbidden.'];
    }
    $stmt = $pdo->query("
        SELECT p.id AS property_id, p.block, p.lot, o.first_name, o.last_name, o.email
        FROM properties p LEFT JOIN owners o ON p.owner_id = o.id
        WHERE o.email IS NOT NULL AND o.email != ''
          AND p.consolidated_with_id IS NULL
        ORDER BY CAST(p.block AS UNSIGNED), CAST(p.lot AS UNSIGNED)
    ");
    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

function handle_send_single_announcement_email(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['admin', 'superadmin']) && !$granted) {
        return ['status' => 'error', 'message' => 'Forbidden.'];
    }
    $recipient    = trim($data['email'] ?? '');
    $owner_name   = trim($data['owner_name'] ?? 'Homeowner');
    $subject_text = trim($data['subject'] ?? 'HOA Announcement');
    $body_html    = $data['body'] ?? '';

    if (!$recipient || !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        return ['status' => 'error', 'message' => 'Invalid recipient email.'];
    }
    $settings = get_all_settings($pdo);
    $settings = array_merge($settings, get_effective_smtp_settings($pdo));
    if (empty($settings['smtp_host'])) {
        return ['status' => 'error', 'message' => 'SMTP not configured.'];
    }
    if (!ensure_phpmailer()) {
        return ['status' => 'error', 'message' => 'Email library unavailable.'];
    }

    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    $mail->setFrom($settings['smtp_user'], $settings['company_name'] ?? 'HOA');
    $mail->addAddress($recipient, $owner_name);
    $mail->isHTML(true);
    $mail->Subject = $subject_text;
    $mail->Body    = function_exists('get_email_template') ? get_email_template($subject_text, $body_html, $settings) : $body_html;
    send_mail_with_fallback($mail, $settings);

    return ['status' => 'success'];
}

// ─────────────────────────────────────────────────────────────────────────────
// PORTAL MIGRATION EMAILS
// ─────────────────────────────────────────────────────────────────────────────
function handle_get_portal_migration_recipients(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($role !== 'superadmin') {
        return ['status' => 'error', 'message' => 'Superadmin only.'];
    }
    $mode       = $data['mode'] ?? 'test';
    $test_email = trim($data['test_email'] ?? '');

    $recipients = [];
    if ($mode === 'test') {
        if (empty($test_email) || !filter_var($test_email, FILTER_VALIDATE_EMAIL)) {
            return ['status' => 'error', 'message' => 'A valid test email address is required.'];
        }
        $recipients[] = ['email' => $test_email, 'display_name' => 'Valued Homeowner'];
    } else {
        $stmt = $pdo->query("
            SELECT o.first_name, o.last_name, o.email, p.is_pasalo, p.assumed_by_name
            FROM owners o INNER JOIN properties p ON p.owner_id = o.id
            WHERE o.email IS NOT NULL AND o.email != '' AND p.status != 'vacant'
            ORDER BY o.last_name, o.first_name
        ");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $seen = [];
        foreach ($rows as $r) {
            $key = strtolower(trim($r['email']));
            if (isset($seen[$key])) { continue; }
            $seen[$key] = true;
            $display = ($r['is_pasalo'] && !empty($r['assumed_by_name']))
                ? trim($r['assumed_by_name'])
                : trim($r['first_name'] . ' ' . $r['last_name']);
            $recipients[] = ['email' => $r['email'], 'display_name' => $display];
        }
        if (empty($recipients)) {
            return ['status' => 'error', 'message' => 'No homeowners with email addresses found.'];
        }
    }
    return ['status' => 'success', 'data' => $recipients, 'total' => count($recipients)];
}

function handle_send_single_portal_migration_email(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($role !== 'superadmin') {
        return ['status' => 'error', 'message' => 'Superadmin only.'];
    }
    $settings = get_all_settings($pdo);
    $settings = array_merge($settings, get_effective_smtp_settings($pdo));
    if (empty($settings['smtp_host'])) {
        return ['status' => 'error', 'message' => 'SMTP not configured.'];
    }
    if (!ensure_phpmailer()) {
        return ['status' => 'error', 'message' => 'Email library unavailable.'];
    }

    $email        = trim($data['email'] ?? '');
    $display_name = trim($data['display_name'] ?? '');
    if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['status' => 'error', 'message' => 'Invalid recipient email.'];
    }

    $company_name = htmlspecialchars($settings['company_name'] ?? 'HOA Management');
    $logo_url     = $settings['logo_url'] ?? '';
    $portal_url   = tenant_portal_url($pdo);
    $qr_path      = __DIR__ . '/../../resources/portal_qr.png';
    $has_qr       = file_exists($qr_path);
    $logo_html    = !empty($logo_url) ? '<img src="' . htmlspecialchars($logo_url) . '" alt="' . $company_name . '" style="max-width:180px;height:auto;margin-bottom:10px;" />' : '';
    $qr_html      = $has_qr ? '<img src="cid:portalqr" alt="QR Code" width="160" height="160" style="display:block;margin:0 auto;" />' : '';
    $greeting     = !empty($display_name) ? 'Dear <strong>' . htmlspecialchars($display_name) . '</strong>,' : 'Dear Homeowner,';
    $subject      = "\xF0\x9F\x9A\x80 We're Moving to Our Official Portal!";

    $body = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body style="margin:0;padding:0;background:#1a1a2e;font-family:Arial,sans-serif;">
<table width="100%" cellpadding="0" cellspacing="0" style="background:#1a1a2e;padding:30px 10px;">
<tr><td align="center"><table width="560" cellpadding="0" cellspacing="0" style="max-width:560px;background:linear-gradient(135deg,#16213e,#1a1a2e,#0f3460);border-radius:16px;overflow:hidden;border:1px solid #2a2a4a;">
<tr><td align="center" style="padding:30px 30px 10px">' . $logo_html . '</td></tr>
<tr><td align="center" style="padding:10px 30px 5px">
<h1 style="margin:0;font-size:24px;color:#fff;">' . "\xF0\x9F\x9A\x80" . " We're Moving to Our Official Portal!</h1>
<p style='margin:8px 0 0;font-size:14px;color:#b0b0d0;'>The HOA Portal has a new permanent home</p></td></tr>
<tr><td style='padding:20px 30px;'>
<p style='margin:0 0 5px;font-size:15px;color:#fff;font-weight:bold;'>" . "\xF0\x9F\x93\x8B" . " What You Need to Do</p>
<p style='margin:0 0 12px;font-size:13px;color:#fff;'>" . $greeting . "</p>
<table width='100%' cellpadding='0' cellspacing='0'>
<tr><td style='padding:6px 0;font-size:13px;color:#d0d0e8;'><strong style='color:#7c8aff;'>1.</strong> Go to <a href='" . $portal_url . "' style='color:#7c8aff;'>" . $portal_url . "</a></td></tr>
<tr><td style='padding:6px 0;font-size:13px;color:#d0d0e8;'><strong style='color:#7c8aff;'>2.</strong> Use your existing username and password, or click <strong style='color:#fff;'>Register</strong> if you're new.</td></tr>
<tr><td style='padding:6px 0;font-size:13px;color:#d0d0e8;'><strong style='color:#7c8aff;'>3.</strong> New registration needs: <strong style='color:#fff;'>Block, Lot, Area (sqm), and Last Name</strong>.</td></tr>
</table></td></tr>" .
    ($has_qr ? "<tr><td align='center' style='padding:10px 30px;'><p style='margin:0 0 10px;font-size:12px;color:#8888aa;'>Scan to visit the portal:</p><table cellpadding='0' cellspacing='0' style='background:#fff;border-radius:12px;margin:0 auto;'><tr><td style='padding:12px;'>" . $qr_html . "</td></tr></table></td></tr>" : '') . "
<tr><td align='center' style='padding:20px 30px;'>
<table cellpadding='0' cellspacing='0' style='margin:0 auto;'><tr><td style='background:linear-gradient(135deg,#7c3aed,#6d28d9);border-radius:30px;padding:14px 40px;'>
<a href='" . $portal_url . "' style='color:#fff;text-decoration:none;font-size:16px;font-weight:bold;'>Go to New Portal &rarr;</a></td></tr></table></td></tr>
<tr><td align='center' style='padding:15px 30px 25px;border-top:1px solid #2a2a4a;'>
<p style='margin:0;font-size:12px;color:#6a6a8a;'>" . $company_name . "</p></td></tr>
</table></td></tr></table></body></html>";

    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    $mail->setFrom($settings['smtp_user'], $company_name);
    $mail->addAddress($email, $display_name);
    $mail->isHTML(true);
    $mail->Subject  = $subject;
    $mail->Body     = $body;
    $mail->CharSet  = 'UTF-8';
    $mail->Encoding = 'base64';
    if ($has_qr) {
        $mail->addEmbeddedImage($qr_path, 'portalqr', 'portal_qr.png', 'base64', 'image/png');
    }
    send_mail_with_fallback($mail, $settings);
    log_action($pdo, $user_id, 'PORTAL_MIGRATION_EMAIL', "Sent to: {$email}");
    return ['status' => 'success', 'message' => "Sent to {$email}"];
}

// ─────────────────────────────────────────────────────────────────────────────
function handle_generate_bulk_letters(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array {
    $tpl_body      = $data['body'] ?? '';
    $tpl_subject   = $data['subject'] ?? '';
    $tpl_sign_name = $data['sign_name'] ?? '';
    $tpl_sign_title = $data['sign_title'] ?? '';
    $tpl_date      = $data['letter_date'] ?? date('F j, Y');
    $filter        = $data['filter'] ?? 'all';
    $property_ids  = $data['property_ids'] ?? [];
    $bulk_blocks   = $data['blocks'] ?? [];
    if (!is_array($bulk_blocks)) {
        $bulk_blocks = [];
    }
    $bulk_blocks = array_values(array_filter(array_map('trim', $bulk_blocks)));
    $attach_attendance = !empty($data['attach_attendance']);
    $attendance_opts   = $data['attendance'] ?? [];

    if (empty($tpl_body)) {
        return ['status' => 'error', 'message' => 'Letter body is required.'];
    }

    if (!function_exists('generate_general_letter_pdf')
        || !function_exists('generate_bulk_letter_pdf')
        || !function_exists('generate_attendance_for_letter')
        || !function_exists('merge_pdfs')) {
        require_once __DIR__ . '/pdf_generators.php';
    }

    $settings = get_all_settings($pdo);

    // ── General letter mode: single page, no recipient ──
    if ($filter === 'general') {
        $filepath = generate_general_letter_pdf($tpl_body, $tpl_subject, $tpl_sign_name, $tpl_sign_title, $tpl_date, $settings);
        if (!$filepath || !file_exists($filepath)) {
            return ['status' => 'error', 'message' => 'PDF generation failed.'];
        }
        if ($attach_attendance && !empty($attendance_opts)) {
            $att_filepath = generate_attendance_for_letter($pdo, $attendance_opts, $settings, $tpl_date);
            if ($att_filepath && file_exists($att_filepath)) {
                $filepath = merge_pdfs($filepath, $att_filepath);
            }
        }
        log_action($pdo, $user_id, 'BULK_LETTER_GENERATE', "Generated general letter (no recipient)" . ($attach_attendance ? " with attendance sheet" : ""));
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="GeneralLetter_' . date('Ymd') . '.pdf"');
        header('Content-Length: ' . filesize($filepath));
        readfile($filepath);
        unlink($filepath);
        exit;
    }

    // ── Per-homeowner letter mode ──
    $sql = "SELECT p.*, o.first_name, o.last_name, o.email, o.phone,
            COALESCE(charges.total_charges, 0) as total_charges,
            COALESCE(payments_sum.total_dues_payments, 0) as total_dues_payments,
            COALESCE(unpaid.unpaid_arrear_months, 0) as unpaid_arrear_months
            FROM properties p
            LEFT JOIN owners o ON p.owner_id = o.id
            LEFT JOIN (SELECT property_id, SUM(amount) as total_charges FROM arrears WHERE status != 'voided' GROUP BY property_id) charges ON p.id = charges.property_id
            LEFT JOIN (SELECT property_id, SUM(amount) as total_dues_payments FROM payments WHERE LOWER(payment_type) IN ('monthly_dues','monthly dues') GROUP BY property_id) payments_sum ON p.id = payments_sum.property_id
            LEFT JOIN (SELECT property_id, COUNT(*) as unpaid_arrear_months FROM arrears WHERE status = 'unpaid' GROUP BY property_id) unpaid ON p.id = unpaid.property_id
            WHERE (p.model IS NULL OR p.model NOT LIKE '%CONSOLIDATED%') AND p.consolidated_with_id IS NULL";
    $params = [];

    if (!empty($property_ids) && is_array($property_ids)) {
        $placeholders = implode(',', array_fill(0, count($property_ids), '?'));
        $sql .= " AND p.id IN ({$placeholders})";
        $params = array_map('intval', $property_ids);
    } elseif (!empty($bulk_blocks)) {
        $bPH = implode(',', array_fill(0, count($bulk_blocks), '?'));
        $sql .= " AND p.block IN ({$bPH})";
        $params = $bulk_blocks;
    }

    $sql .= " ORDER BY p.block, p.lot";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $all_props = $stmt->fetchAll();

    $filtered = [];
    foreach ($all_props as $prop) {
        $balance = (float)$prop['total_charges'] - (float)$prop['total_dues_payments'];
        $unpaid_months = (int)$prop['unpaid_arrear_months'];
        $is_na = empty($prop['buyers_acceptance_date']) || $prop['buyers_acceptance_date'] === '0000-00-00';
        $is_membership_unpaid = empty($prop['membership_fee_paid']) || $prop['membership_fee_paid'] == 0;
        $is_delinquent = !$is_na && (($unpaid_months >= 4 && $balance > 0.01) || $is_membership_unpaid);
        $is_good = !$is_na && !$is_delinquent;

        if ($filter === 'good_standing' && !$is_good) {
            continue;
        }
        if ($filter === 'delinquent' && !$is_delinquent) {
            continue;
        }
        if ($filter === 'not_na' && $is_na) {
            continue;
        }

        $filtered[] = $prop;
    }

    if (empty($filtered)) {
        return ['status' => 'error', 'message' => 'No properties match the selected filter.'];
    }

    $filepath = generate_bulk_letter_pdf($tpl_body, $tpl_subject, $tpl_sign_name, $tpl_sign_title, $tpl_date, $filtered, $settings);

    if (!$filepath || !file_exists($filepath)) {
        return ['status' => 'error', 'message' => 'PDF generation failed.'];
    }

    if ($attach_attendance && !empty($attendance_opts)) {
        $att_filepath = generate_attendance_for_letter($pdo, $attendance_opts, $settings, $tpl_date);
        if ($att_filepath && file_exists($att_filepath)) {
            $filepath = merge_pdfs($filepath, $att_filepath);
        }
    }

    log_action($pdo, $user_id, 'BULK_LETTER_GENERATE', "Generated bulk letters for " . count($filtered) . " properties (filter: {$filter})" . ($attach_attendance ? " with attendance sheet" : ""));

    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="BulkLetters_' . date('Ymd') . '.pdf"');
    header('Content-Length: ' . filesize($filepath));
    readfile($filepath);
    unlink($filepath);
    exit;
}
