<?php
declare(strict_types=1);

/**
 * DHSUD reportorial packet builder.
 *
 * Builds the secretary's filing (master list, GIS, transmittal) and can
 * save the message to the HOA mailbox Drafts folder. It never sends mail.
 */

if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) {
    http_response_code(403);
    exit;
}

const DHSUD_PACKET_TYPES = ['inquiry', 'masterlist', 'annual', 'election'];
const DHSUD_DEFAULT_TO = '';
const DHSUD_DEFAULT_OFFICE = '';

require_once __DIR__ . '/dhsud_compliance.php';
require_once __DIR__ . '/dhsud_packet_docs.php';

function dhsud_table_exists(PDO $pdo, string $table): bool
{
    $stmt = $pdo->prepare(
        'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1'
    );
    $stmt->execute([$table]);
    return (bool) $stmt->fetchColumn();
}

function dhsud_column_exists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare(
        'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1'
    );
    $stmt->execute([$table, $column]);
    return (bool) $stmt->fetchColumn();
}

function dhsud_root_dir(): string
{
    return dirname(__DIR__, 2);
}

function dhsud_filings_dir(): string
{
    if (defined('TENANT_UPLOADS_DIR')) {
        return rtrim((string) TENANT_UPLOADS_DIR, "/\\") . DIRECTORY_SEPARATOR . 'dhsud_filings';
    }
    return dhsud_root_dir() . '/uploads/dhsud_filings';
}

function dhsud_settings(PDO $pdo): array
{
    $all = function_exists('get_all_settings') ? get_all_settings($pdo) : [];
    $secretary = trim((string) ($all['dhsud_secretary_name'] ?? ''));
    $president = trim((string) ($all['dhsud_president_name'] ?? ''));
    if ($secretary === '' || $president === '') {
        $officers = dhsud_officers($pdo);
        foreach ($officers as $row) {
            $name = trim($row['name']);
            if ($secretary === '' && $row['role'] === 'secretary') {
                $secretary = $name;
            }
            if ($president === '' && $row['role'] === 'president') {
                $president = $name;
            }
        }
    }
    return [
        'company_name' => (string) ($all['company_name'] ?? ($all['hoa_name'] ?? '')),
        'hoa_address' => (string) ($all['hoa_address'] ?? ''),
        'hoa_phone' => (string) ($all['hoa_phone'] ?? ($all['hoa_contact_phone'] ?? '')),
        'smtp_host' => (string) ($all['smtp_host'] ?? ''),
        'smtp_user' => (string) ($all['smtp_user'] ?? ''),
        'smtp_pass' => (string) ($all['smtp_pass'] ?? ''),
        'smtp_port' => (string) ($all['smtp_port'] ?? '587'),
        'smtp_secure' => (string) ($all['smtp_secure'] ?? 'tls'),
        'dhsud_to_email' => (string) ($all['dhsud_to_email'] ?? DHSUD_DEFAULT_TO),
        'dhsud_cc_email' => (string) ($all['dhsud_cc_email'] ?? ''),
        'dhsud_office_name' => (string) ($all['dhsud_office_name'] ?? DHSUD_DEFAULT_OFFICE),
        'dhsud_registration_number' => (string) ($all['dhsud_registration_number'] ?? ''),
        'dhsud_secretary_name' => $secretary,
        'dhsud_president_name' => $president,
        'imap_host' => (string) ($all['imap_host'] ?? ''),
        'imap_port' => (string) ($all['imap_port'] ?? ''),
        'dhsud_auto_send_enabled' => (string) ($all['dhsud_auto_send_enabled'] ?? '0'),
        'dhsud_election_date' => (string) ($all['dhsud_election_date'] ?? ''),
        'dhsud_fy_end_month' => (string) ($all['dhsud_fy_end_month'] ?? '12'),
        'dhsud_fy_end_day' => (string) ($all['dhsud_fy_end_day'] ?? '31'),
    ];
}

function dhsud_officers(PDO $pdo): array
{
    // Prefer hoa_officers (migration 022). Fall back to officer-like user roles.
    if (dhsud_table_exists($pdo, 'hoa_officers')) {
        try {
            $stmt = $pdo->query(
                "SELECT id, position, position_label, full_name, email, phone
                 FROM hoa_officers
                 WHERE is_active = 1
                 ORDER BY sort_order ASC, id ASC"
            );
            $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (Throwable $e) {
            error_log('dhsud_officers hoa_officers: ' . $e->getMessage());
            $rows = [];
        }
        $map = [
            'president' => 'president',
            'vice_president' => 'vp',
            'secretary' => 'secretary',
            'treasurer' => 'treasurer',
            'auditor' => 'auditor',
            'board_member' => 'board_member',
            'other' => 'other',
        ];
        $out = [];
        foreach ($rows as $row) {
            $pos = (string) ($row['position'] ?? '');
            $role = $map[$pos] ?? $pos;
            $label = trim((string) ($row['position_label'] ?? ''));
            if ($label === '') {
                $label = dhsud_role_label($role);
            }
            $out[] = [
                'id' => (int) $row['id'],
                'name' => trim((string) ($row['full_name'] ?? '')),
                'email' => (string) ($row['email'] ?? ''),
                'phone' => (string) ($row['phone'] ?? ''),
                'role' => $role,
                'position' => $label,
            ];
        }
        if ($out !== []) {
            return $out;
        }
    }

    if (!dhsud_table_exists($pdo, 'users')) {
        return [];
    }
    $roles = ['president', 'vp', 'secretary', 'treasurer', 'auditor', 'admin', 'superadmin'];
    $placeholders = implode(',', array_fill(0, count($roles), '?'));
    $sql = "SELECT id, first_name, last_name, email, phone, role
            FROM users
            WHERE role IN ($placeholders) AND (status IS NULL OR status = 'active')
            ORDER BY FIELD(role, 'president','vp','secretary','treasurer','auditor','admin','superadmin'), last_name, first_name";
    $stmt = $pdo->prepare($sql);
    try {
        $stmt->execute($roles);
    } catch (Throwable $e) {
        error_log('dhsud_officers users fallback: ' . $e->getMessage());
        return [];
    }
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[] = [
            'id' => (int) $row['id'],
            'name' => trim((string) ($row['first_name'] ?? '') . ' ' . (string) ($row['last_name'] ?? '')),
            'email' => (string) ($row['email'] ?? ''),
            'phone' => (string) ($row['phone'] ?? ''),
            'role' => (string) $row['role'],
            'position' => dhsud_role_label((string) $row['role']),
        ];
    }
    return $out;
}

function dhsud_role_label(string $role): string
{
    $map = [
        'president' => 'President',
        'vp' => 'Vice President',
        'secretary' => 'Secretary',
        'treasurer' => 'Treasurer',
        'auditor' => 'Auditor',
        'admin' => 'Administrator',
        'superadmin' => 'Administrator',
    ];
    return $map[$role] ?? ucfirst($role);
}

function dhsud_member_rows(PDO $pdo): array
{
    if (!dhsud_table_exists($pdo, 'properties')) {
        return [];
    }
    $hasModel = dhsud_column_exists($pdo, 'properties', 'model');
    $hasConsol = dhsud_column_exists($pdo, 'properties', 'consolidated_with_id');
    $hasPasalo = dhsud_column_exists($pdo, 'properties', 'is_pasalo');
    $hasAssumed = dhsud_column_exists($pdo, 'properties', 'assumed_by_name');
    $hasMembership = dhsud_column_exists($pdo, 'properties', 'membership_fee_paid');
    $hasAcceptance = dhsud_column_exists($pdo, 'properties', 'buyers_acceptance_date');
    $hasStatus = dhsud_column_exists($pdo, 'properties', 'status');
    $hasMoveIn = dhsud_column_exists($pdo, 'properties', 'move_in_date');
    $hasArrears = dhsud_table_exists($pdo, 'arrears');
    $hasTenants = dhsud_table_exists($pdo, 'tenants');

    $select = [
        'p.id',
        'p.block',
        'p.lot',
        'o.first_name',
        'o.last_name',
        'o.email',
        'o.phone',
    ];
    if ($hasStatus) {
        $select[] = 'p.status';
    }
    if ($hasPasalo) {
        $select[] = 'p.is_pasalo';
    }
    if ($hasAssumed) {
        $select[] = 'p.assumed_by_name';
    }
    if ($hasMembership) {
        $select[] = 'p.membership_fee_paid';
    }
    if ($hasAcceptance) {
        $select[] = 'p.buyers_acceptance_date';
    }
    if ($hasMoveIn) {
        $select[] = 'p.move_in_date';
    }
    if ($hasArrears) {
        $select[] = 'COALESCE(unpaid.unpaid_arrear_months, 0) AS unpaid_arrear_months';
    }

    $sql = 'SELECT ' . implode(', ', $select) . '
            FROM properties p
            LEFT JOIN owners o ON p.owner_id = o.id';
    if ($hasArrears) {
        $sql .= " LEFT JOIN (
                    SELECT property_id, COUNT(*) AS unpaid_arrear_months
                    FROM arrears
                    WHERE status = 'unpaid' AND COALESCE(type, 'dues') = 'dues'
                    GROUP BY property_id
                 ) unpaid ON unpaid.property_id = p.id";
    }

    $where = ['1=1'];
    if ($hasModel) {
        $where[] = "(p.model IS NULL OR p.model NOT LIKE '%CONSOLIDATED%')";
    }
    if ($hasConsol) {
        $where[] = '(p.consolidated_with_id IS NULL OR p.consolidated_with_id = 0)';
    }
    $sql .= ' WHERE ' . implode(' AND ', $where) . ' ORDER BY p.block, p.lot';

    $stmt = $pdo->query($sql);
    $raw = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

    $tenantsByProperty = [];
    if ($hasTenants && $raw) {
        $ids = array_map(static fn($r) => (int) $r['id'], $raw);
        $chunks = array_chunk($ids, 400);
        foreach ($chunks as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $tstmt = $pdo->prepare(
                "SELECT property_id, first_name, last_name
                 FROM tenants
                 WHERE property_id IN ($ph)
                 ORDER BY last_name, first_name"
            );
            $tstmt->execute($chunk);
            foreach ($tstmt->fetchAll(PDO::FETCH_ASSOC) as $trow) {
                $pid = (int) $trow['property_id'];
                $tname = trim((string) ($trow['first_name'] ?? '') . ' ' . (string) ($trow['last_name'] ?? ''));
                if ($tname === '') {
                    continue;
                }
                $tenantsByProperty[$pid][] = $tname;
            }
        }
    }

    $rows = [];
    $n = 0;
    foreach ($raw as $prop) {
        $n++;
        $isPasalo = $hasPasalo && (int) ($prop['is_pasalo'] ?? 0) === 1;
        $assumed = $hasAssumed ? trim((string) ($prop['assumed_by_name'] ?? '')) : '';
        if ($isPasalo && $assumed !== '') {
            $memberName = $assumed;
        } else {
            $memberName = trim((string) ($prop['first_name'] ?? '') . ' ' . (string) ($prop['last_name'] ?? ''));
        }
        if ($memberName === '') {
            $memberName = 'UNASSIGNED';
        }

        $unpaidMonths = $hasArrears ? (int) ($prop['unpaid_arrear_months'] ?? 0) : 0;
        $membershipUnpaid = $hasMembership && (empty($prop['membership_fee_paid']) || (int) $prop['membership_fee_paid'] === 0);
        $isNa = $hasAcceptance && (empty($prop['buyers_acceptance_date']) || $prop['buyers_acceptance_date'] === '0000-00-00');
        if ($isNa) {
            $standing = 'N/A';
        } elseif ($membershipUnpaid || $unpaidMonths >= 4) {
            $standing = 'Delinquent';
        } else {
            $standing = 'Good standing';
        }

        $pid = (int) $prop['id'];
        $rows[] = [
            'no' => $n,
            'property_id' => $pid,
            'block' => (string) ($prop['block'] ?? ''),
            'lot' => (string) ($prop['lot'] ?? ''),
            'member_name' => $memberName,
            'email' => (string) ($prop['email'] ?? ''),
            'phone' => (string) ($prop['phone'] ?? ''),
            'standing' => $standing,
            'occupants' => isset($tenantsByProperty[$pid]) ? implode('; ', $tenantsByProperty[$pid]) : '',
            'status' => $hasStatus ? (string) ($prop['status'] ?? '') : '',
            'moved_in' => $hasMoveIn ? (string) ($prop['move_in_date'] ?? '') : '',
        ];
    }
    return $rows;
}

function dhsud_normalize_packet(string $type): string
{
    $type = strtolower(trim($type));
    return in_array($type, DHSUD_PACKET_TYPES, true) ? $type : 'inquiry';
}

function dhsud_default_subject(string $packet, string $hoa, int $year): string
{
    $hoa = trim($hoa) !== '' ? $hoa : 'HOA';
    switch ($packet) {
        case 'annual':
            return "Annual Reportorial Requirements - {$hoa} - FY {$year}";
        case 'election':
            return "Election Report - {$hoa}";
        case 'masterlist':
            return "Updated Master List of Members - {$hoa}";
        default:
            return "Request for current HOA reportorial checklist and filing requirements - {$hoa}";
    }
}

function dhsud_default_body(array $settings, string $packet, int $year, array $counts, string $secretaryName): string
{
    $hoa = $settings['company_name'];
    $office = $settings['dhsud_office_name'];
    $reg = trim((string) $settings['dhsud_registration_number']);
    $regLine = $reg !== '' ? "DHSUD / HLURB Registration No.: {$reg}\n" : '';
    $sec = $secretaryName !== '' ? $secretaryName : 'the Association Secretary';
    $members = (int) ($counts['members'] ?? 0);
    $lots = (int) ($counts['lots'] ?? 0);

    if ($packet === 'inquiry') {
        $email = trim((string) ($settings['smtp_user'] ?? ''));
        $phone = trim((string) ($settings['hoa_phone'] ?? ''));
        $emailLine = $email !== '' ? "Email: {$email}\n" : '';
        $phoneLine = $phone !== '' ? "Mobile: {$phone}\n" : '';
        return "Good day DHSUD,\n\n"
            . "I am {$sec} of {$hoa}. I am writing from our official association mailbox"
            . ($email !== '' ? " ({$email})" : '')
            . " to request the current official guidance for our reportorial filings.\n\n"
            . $regLine
            . "Kindly provide:\n"
            . "1. The updated list of reports and documents a registered HOA must submit to your office (annual, election, and any other regular secretary filings).\n"
            . "2. The requirements for each item - format (hard copy / PDF / email), number of copies, who must sign, and which documents must be notarized versus secretary certification and president attestation only.\n"
            . "3. What else we should prepare (transmittal / cover letter, proof of posting, list of qualified voters, board resolutions, General Assembly minutes, audited or certified financial statements, Picktime appointment, and any Region IV-A HOACDD forms).\n"
            . "4. How we should submit: (a) in person at your DHSUD regional office (in person by appointment), (b) by email/PDF, or (c) both.\n"
            . "5. Confirmation whether there is any monthly filing, or whether the updated master list of members is yearly with the annual reports and kept current internally when ownership changes.\n\n"
            . "From RA 9904 and the 2021 Revised IRR, we currently understand the following. Please confirm if this is still complete and current for Region IV-A, and advise of any additional items:\n"
            . "- Annual reports (within 90 days after fiscal year-end): notarized GIS, financial statements, master list of members, board resolutions, and minutes of the General Assembly\n"
            . "- Election reports (within 15 days after an election): notices and proof of posting, voter/member list, notarized election minutes, and notarized updated GIS\n"
            . "- Updated master list of members (certified by the Secretary and attested by the President)\n\n"
            . "This is a request for guidance only and is not yet our official filing.\n\n"
            . "Association: {$hoa}\n"
            . "Location: \n"
            . "Contact person: {$sec}, Association Secretary\n"
            . $phoneLine
            . $emailLine
            . "\nThank you.\n";
    }

    $kind = $packet === 'election' ? 'election report' : ($packet === 'annual' ? "annual reportorial requirements for FY {$year}" : 'updated master list of members');
    return "Good day {$office},\n\n"
        . "I am {$sec} of {$hoa}.\n\n"
        . $regLine
        . "Respectfully submitting the {$kind} of the association.\n\n"
        . "The attached master list covers {$lots} lot(s) / {$members} named member(s) as of "
        . date('F j, Y') . ".\n\n"
        . "Please find the documents attached for evaluation. Kindly advise if additional copies or notarization are required.\n\n"
        . "Thank you.\n";
}

function dhsud_csv_escape(string $value): string
{
    if (strpbrk($value, ",\"\n\r") === false) {
        return $value;
    }
    return '"' . str_replace('"', '""', $value) . '"';
}

function dhsud_masterlist_csv(array $rows, array $settings): string
{
    $lines = [];
    $lines[] = dhsud_csv_escape($settings['company_name']);
    $lines[] = 'Updated Master List of Members';
    $lines[] = 'As of,' . date('Y-m-d');
    $lines[] = 'Certified by (Secretary),' . $settings['dhsud_secretary_name'];
    $lines[] = 'Attested by (President),' . $settings['dhsud_president_name'];
    $lines[] = '';
    $lines[] = implode(',', [
        'No.',
        'Block',
        'Lot',
        'Member Name',
        'Membership Standing',
        'Occupant / Tenant',
        'Email',
        'Phone',
    ]);
    foreach ($rows as $row) {
        $lines[] = implode(',', [
            (string) $row['no'],
            dhsud_csv_escape((string) $row['block']),
            dhsud_csv_escape((string) $row['lot']),
            dhsud_csv_escape((string) $row['member_name']),
            dhsud_csv_escape((string) $row['standing']),
            dhsud_csv_escape((string) $row['occupants']),
            dhsud_csv_escape((string) $row['email']),
            dhsud_csv_escape((string) $row['phone']),
        ]);
    }
    return implode("\r\n", $lines) . "\r\n";
}

function dhsud_write_file(string $dir, string $name, string $contents): array
{
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        throw new RuntimeException('Unable to create DHSUD filing folder.');
    }
    $path = $dir . DIRECTORY_SEPARATOR . $name;
    if (file_put_contents($path, $contents) === false) {
        throw new RuntimeException('Unable to write ' . $name);
    }
    return [
        'filename' => $name,
        'bytes' => filesize($path) ?: strlen($contents),
        'mime' => dhsud_mime_for($name),
        'label' => dhsud_file_label($name),
    ];
}

function dhsud_mime_for(string $name): string
{
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    return match ($ext) {
        'pdf' => 'application/pdf',
        'csv' => 'text/csv',
        'eml' => 'message/rfc822',
        'html' => 'text/html; charset=UTF-8',
        'txt' => 'text/plain',
        default => 'application/octet-stream',
    };
}

function dhsud_file_label(string $name): string
{
    if (str_contains($name, 'master_list')) {
        return 'Updated Master List of Members';
    }
    if (str_contains($name, 'gis')) {
        return 'General Information Sheet (print and notarize)';
    }
    if (str_contains($name, 'election_minutes')) {
        return 'Election minutes (print and notarize)';
    }
    if (str_contains($name, 'qualified_voters')) {
        return 'List of qualified voters / members in good standing';
    }
    if (str_contains($name, 'transmittal')) {
        return 'Transmittal / cover letter';
    }
    if (str_contains($name, 'certification')) {
        return 'Secretary certification';
    }
    if (str_ends_with($name, '.eml')) {
        return 'Email draft (.eml)';
    }
    return $name;
}

function dhsud_simple_pdf(string $title, string $subtitle, array $lines, array $table, array $headers, array $settings, array $signatures = []): string
{
    if (function_exists('ensure_tcpdf')) { ensure_tcpdf(); }
    if (!class_exists('TCPDF')) {
        $out = $title . "\r\n" . $subtitle . "\r\n\r\n" . implode("\r\n", $lines) . "\r\n\r\n";
        if ($headers && $table) {
            $out .= implode("\t", $headers) . "\r\n";
            foreach ($table as $row) {
                $out .= implode("\t", $row) . "\r\n";
            }
        }
        return $out;
    }

    $pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
    $pdf->SetCreator($settings['company_name']);
    $pdf->SetAuthor($settings['dhsud_secretary_name'] ?: $settings['company_name']);
    $pdf->SetTitle($title);
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->SetMargins(12, 12, 12);
    $pdf->SetAutoPageBreak(true, 16);
    $pdf->AddPage();
    $pdf->SetFont('helvetica', 'B', 12);
    $pdf->Cell(0, 6, strtoupper($settings['company_name']), 0, 1, 'C');
    $pdf->SetFont('helvetica', '', 9);
    $pdf->Cell(0, 5, $settings['hoa_address'], 0, 1, 'C');
    $pdf->Ln(2);
    $pdf->SetFont('helvetica', 'B', 11);
    $pdf->Cell(0, 6, $title, 0, 1, 'C');
    $pdf->SetFont('helvetica', '', 9);
    $pdf->Cell(0, 5, $subtitle, 0, 1, 'C');
    $pdf->Ln(3);
    foreach ($lines as $line) {
        $pdf->MultiCell(0, 5, $line, 0, 'L', false, 1);
    }
    if ($headers && $table) {
        $pdf->Ln(2);
        $widths = [];
        $usable = 186;
        $count = count($headers);
        foreach ($headers as $i => $h) {
            $widths[$i] = $i === 3 ? $usable * 0.28 : ($usable / max($count, 1));
        }
        $sum = array_sum($widths) ?: 1;
        foreach ($widths as $i => $w) {
            $widths[$i] = $usable * ($w / $sum);
        }
        $pdf->SetFont('helvetica', 'B', 8);
        $pdf->SetFillColor(232, 245, 233);
        foreach ($headers as $i => $h) {
            $pdf->Cell($widths[$i], 6, $h, 1, $i === $count - 1 ? 1 : 0, 'C', true);
        }
        $pdf->SetFont('helvetica', '', 7.5);
        foreach ($table as $row) {
            foreach ($headers as $i => $h) {
                $val = (string) ($row[$i] ?? '');
                $pdf->Cell($widths[$i], 5, $val, 1, $i === $count - 1 ? 1 : 0, $i <= 1 ? 'C' : 'L');
            }
        }
    }
    $pdf->Ln(8);
    $pdf->SetFont('helvetica', 'B', 9);
    $pdf->Cell(0, 5, 'CERTIFICATION', 0, 1, 'L');
    $pdf->SetFont('helvetica', '', 8);
    $pdf->MultiCell(
        0,
        5,
        'I hereby certify that this document is true and correct based on the official records of the association as of ' . date('F j, Y') . '.',
        0,
        'L'
    );
    $pdf->Ln(8);
    $col = 90;
    $secPath = $signatures['secretary'] ?? '';
    $presPath = $signatures['president'] ?? '';
    if ($secPath !== '' && is_file($secPath)) {
        $pdf->Image($secPath, $pdf->GetX(), $pdf->GetY(), 40, 16, 'PNG');
    }
    if ($presPath !== '' && is_file($presPath)) {
        $pdf->Image($presPath, $pdf->GetX() + $col, $pdf->GetY(), 40, 16, 'PNG');
    }
    $pdf->Ln(18);
    $pdf->Cell($col, 5, str_repeat('_', 32), 0, 0, 'L');
    $pdf->Cell($col, 5, str_repeat('_', 32), 0, 1, 'L');
    $pdf->SetFont('helvetica', 'B', 8);
    $pdf->Cell($col, 4, $settings['dhsud_secretary_name'] ?: 'Association Secretary', 0, 0, 'L');
    $pdf->Cell($col, 4, $settings['dhsud_president_name'] ?: 'Association President', 0, 1, 'L');
    $pdf->SetFont('helvetica', '', 8);
    $pdf->Cell($col, 4, 'Association Secretary (e-signed)', 0, 0, 'L');
    $pdf->Cell($col, 4, 'Association President (e-signed / attested)', 0, 1, 'L');
    return $pdf->Output('', 'S');
}

function dhsud_token(): string
{
    return bin2hex(random_bytes(16));
}

function dhsud_packet_dir(string $token): string
{
    if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
        throw new InvalidArgumentException('Invalid packet token.');
    }
    return dhsud_filings_dir() . '/' . $token;
}

function dhsud_safe_filename(string $name): string
{
    $base = basename(str_replace(['\\', '/'], '', $name));
    if ($base === '' || $base === '.' || $base === '..' || str_contains($base, '..') || !preg_match('/^[A-Za-z0-9._-]+$/', $base)) {
        throw new InvalidArgumentException('Invalid attachment name.');
    }
    return $base;
}

function dhsud_build_packet(PDO $pdo, string $packet, int $year): array
{
    $token = dhsud_token();
    $ctx = dhsud_report_context($pdo, $packet, $year, $token);
    $settings = $ctx['settings'];
    $rows = $ctx['members'];
    $officers = $ctx['officers'];
    $counts = $ctx['counts'];
    $dir = dhsud_packet_dir($token);
    $files = dhsud_write_packet_reports($dir, $ctx);

    $meta = [
        'token' => $token,
        'packet_type' => $packet,
        'fiscal_year' => $year,
        'created_at' => date('c'),
        'files' => $files,
        'counts' => $counts,
    ];
    file_put_contents($dir . '/packet.json', json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    return [
        'token' => $token,
        'packet_type' => $packet,
        'fiscal_year' => $year,
        'settings' => [
            'to' => $settings['dhsud_to_email'] ?: DHSUD_DEFAULT_TO,
            'cc' => $settings['dhsud_cc_email'],
            'office' => $settings['dhsud_office_name'],
            'company_name' => $settings['company_name'],
            'registration_number' => $settings['dhsud_registration_number'],
            'secretary_name' => $settings['dhsud_secretary_name'],
            'president_name' => $settings['dhsud_president_name'],
            'smtp_user' => $settings['smtp_user'],
            'imap_ready' => dhsud_imap_host($settings) !== '',
        ],
        'subject' => dhsud_default_subject($packet, $settings['company_name'], $year),
        'body' => dhsud_default_body($settings, $packet, $year, $counts, $settings['dhsud_secretary_name']),
        'counts' => $counts,
        'officers' => $officers,
        'members_preview' => array_slice($rows, 0, 40),
        'members_total' => count($rows),
        'files' => $files,
        'print_kinds' => array_values(array_filter(array_map(
            static fn($f) => $f['print_kind'] ?? dhsud_report_kind_from_filename((string) ($f['filename'] ?? '')),
            $files
        ))),
        'never_sends' => true,
    ];
}

function dhsud_load_meta(string $token): array
{
    $dir = dhsud_packet_dir($token);
    $metaFile = $dir . '/packet.json';
    if (!is_file($metaFile)) {
        throw new RuntimeException('Prepared packet not found. Generate the packet again.');
    }
    $meta = json_decode((string) file_get_contents($metaFile), true);
    if (!is_array($meta)) {
        throw new RuntimeException('Prepared packet is unreadable.');
    }
    $meta['dir'] = $dir;
    return $meta;
}

function dhsud_restamp_packet_pdfs(PDO $pdo, string $token): void
{
    $meta = dhsud_load_meta($token);
    $ctx = dhsud_report_context(
        $pdo,
        (string) ($meta['packet_type'] ?? 'masterlist'),
        (int) ($meta['fiscal_year'] ?? date('Y')),
        $token
    );
    $files = $meta['files'] ?? [];
    foreach ($files as $idx => $file) {
        $name = (string) ($file['filename'] ?? '');
        $kind = dhsud_report_kind_from_filename($name);
        if ($kind === null) {
            continue;
        }
        $files[$idx] = dhsud_annotate_report_file(
            dhsud_write_file($meta['dir'], $name, dhsud_report_bytes($kind, $ctx)),
            $kind
        );
    }
    $meta['files'] = $files;
    unset($meta['dir']);
    file_put_contents(dhsud_packet_dir($token) . '/packet.json', json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

function dhsud_imap_host(array $settings): string
{
    $explicit = trim((string) ($settings['imap_host'] ?? ''));
    if ($explicit !== '') {
        return $explicit;
    }
    $smtp = strtolower(trim((string) ($settings['smtp_host'] ?? '')));
    if ($smtp === '') {
        return '';
    }
    if ($smtp === 'smtp.gmail.com') {
        return 'imap.gmail.com';
    }
    if (in_array($smtp, ['smtp.office365.com', 'smtp.outlook.com', 'smtp-mail.outlook.com'], true)) {
        return 'outlook.office365.com';
    }
    if (str_starts_with($smtp, 'smtp.')) {
        return 'imap.' . substr($smtp, 5);
    }
    return $smtp;
}

function dhsud_imap_quote(string $value): string
{
    return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
}

/**
 * IMAP APPEND into Drafts. Does not send.
 *
 * @return array{folder:string, response:string}
 */
function dhsud_imap_append_draft(string $host, int $port, string $user, string $pass, string $rawMime): array
{
    $errno = 0;
    $errstr = '';
    $fp = @stream_socket_client(
        'ssl://' . $host . ':' . $port,
        $errno,
        $errstr,
        20,
        STREAM_CLIENT_CONNECT
    );
    if (!is_resource($fp)) {
        throw new RuntimeException('Cannot connect to IMAP (' . $host . ':' . $port . '): ' . $errstr);
    }
    stream_set_timeout($fp, 20);

    $read = static function () use ($fp): string {
        $line = fgets($fp, 8192);
        if ($line === false) {
            throw new RuntimeException('IMAP connection closed.');
        }
        return $line;
    };
    $write = static function (string $cmd) use ($fp): void {
        fwrite($fp, $cmd . "\r\n");
    };
    $expectOk = static function (string $tag) use ($read): string {
        $buf = '';
        while (true) {
            $line = $read();
            $buf .= $line;
            if (str_starts_with($line, $tag . ' ')) {
                if (!preg_match('/^' . preg_quote($tag, '/') . ' OK/i', $line)) {
                    throw new RuntimeException(trim($line));
                }
                return $buf;
            }
        }
    };

    $greeting = $read();
    if (!preg_match('/^\* (OK|PREAUTH)/i', $greeting)) {
        fclose($fp);
        throw new RuntimeException('Unexpected IMAP greeting: ' . trim($greeting));
    }

    $write('A1 LOGIN ' . dhsud_imap_quote($user) . ' ' . dhsud_imap_quote($pass));
    try {
        $expectOk('A1');
    } catch (RuntimeException $e) {
        fclose($fp);
        throw new RuntimeException(
            'IMAP login failed. Use the same mailbox as SMTP (Gmail App Password) and enable IMAP. ' . $e->getMessage()
        );
    }

    $write('A2 LIST "" "*"');
    $list = $expectOk('A2');
    $folder = 'Drafts';
    if (preg_match('/\\\\Drafts[^)]*\)\s+"[^"]*"\s+("(?:\\\\.|[^"])+"|[^\\s]+)/i', $list, $m)) {
        $folder = trim($m[1], '"');
        $folder = str_replace('\\"', '"', $folder);
    } elseif (stripos($list, '[Gmail]/Drafts') !== false) {
        $folder = '[Gmail]/Drafts';
    }

    $size = strlen($rawMime);
    $write('A3 APPEND ' . dhsud_imap_quote($folder) . ' (\\Draft \\Seen) {' . $size . '}');
    $go = $read();
    if (!str_starts_with(ltrim($go), '+')) {
        fclose($fp);
        throw new RuntimeException('IMAP APPEND rejected: ' . trim($go));
    }
    fwrite($fp, $rawMime . "\r\n");
    $appendResp = $expectOk('A3');
    $write('A4 LOGOUT');
    fclose($fp);

    return ['folder' => $folder, 'response' => trim($appendResp)];
}

function dhsud_phpmailer_available(): bool
{
    if (class_exists('PHPMailer\\PHPMailer\\PHPMailer')) {
        return true;
    }
    $base = dhsud_root_dir() . '/PHPMailer';
    if (is_file($base . '/PHPMailer.php')) {
        require_once $base . '/Exception.php';
        require_once $base . '/PHPMailer.php';
        require_once $base . '/SMTP.php';
    }
    return class_exists('PHPMailer\\PHPMailer\\PHPMailer');
}

/**
 * Build a MIME message. Never calls send().
 */
function dhsud_build_mime(
    array $settings,
    string $to,
    string $cc,
    string $subject,
    string $body,
    array $attachments
): string {
    if (!dhsud_phpmailer_available()) {
        throw new RuntimeException('PHPMailer is not installed.');
    }
    $mail = new PHPMailer\PHPMailer\PHPMailer(true);
    $mail->CharSet = 'UTF-8';
    $mail->isHTML(false);
    $from = $settings['smtp_user'] ?: $to;
    $fromName = $settings['company_name'] ?: 'HOA Secretary';
    $mail->setFrom($from, $fromName);
    $mail->addAddress($to);
    $cc = trim($cc);
    if ($cc !== '' && filter_var($cc, FILTER_VALIDATE_EMAIL)) {
        $mail->addCC($cc);
    }
    $mail->Subject = $subject;
    $mail->Body = $body;
    $mail->addCustomHeader('X-Unsent', '1');
    foreach ($attachments as $att) {
        $mail->addAttachment($att['path'], $att['filename']);
    }
    $mail->preSend();
    return $mail->getSentMIMEMessage();
}

function dhsud_selected_attachments(array $meta, array $includeNames): array
{
    $dir = $meta['dir'];
    $available = [];
    foreach ($meta['files'] as $file) {
        $available[$file['filename']] = $file;
    }
    if ($includeNames === []) {
        $includeNames = array_keys($available);
    }
    $out = [];
    foreach ($includeNames as $name) {
        $name = dhsud_safe_filename((string) $name);
        if (!isset($available[$name])) {
            continue;
        }
        $path = $dir . '/' . $name;
        if (!is_file($path)) {
            continue;
        }
        $out[] = [
            'filename' => $name,
            'path' => $path,
            'bytes' => filesize($path) ?: 0,
            'label' => $available[$name]['label'] ?? dhsud_file_label($name),
        ];
    }
    return $out;
}

function dhsud_extra_documents(PDO $pdo, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($id) => $id > 0)));
    if ($ids === [] || !dhsud_table_exists($pdo, 'documents')) {
        return [];
    }
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $cols = 'id, title, original_filename';
    $hasPath = dhsud_column_exists($pdo, 'documents', 'file_path');
    if ($hasPath) {
        $cols .= ', file_path';
    }
    $stmt = $pdo->prepare("SELECT {$cols} FROM documents WHERE id IN ($ph)");
    $stmt->execute($ids);
    $uploadRoot = defined('TENANT_UPLOADS_DIR')
        ? rtrim((string) TENANT_UPLOADS_DIR, "/\\")
        : (dhsud_root_dir() . '/uploads');
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $doc) {
        $rel = $hasPath ? (string) ($doc['file_path'] ?? '') : '';
        if ($rel === '') {
            continue;
        }
        $rel = preg_replace('#^uploads[/\\\\]#', '', $rel) ?? $rel;
        $path = $uploadRoot . DIRECTORY_SEPARATOR . ltrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $rel), "/\\");
        if (!is_file($path)) {
            $alt = dhsud_root_dir() . '/' . ltrim((string) ($doc['file_path'] ?? ''), '/');
            if (!is_file($alt)) {
                continue;
            }
            $path = $alt;
        }
        $out[] = [
            'filename' => basename((string) ($doc['original_filename'] ?: $rel)),
            'path' => $path,
            'bytes' => filesize($path) ?: 0,
            'label' => (string) ($doc['title'] ?: 'HOA document'),
        ];
    }
    return $out;
}

function dhsud_documents_library(PDO $pdo): array
{
    if (!dhsud_table_exists($pdo, 'documents')) {
        return [];
    }
    $stmt = $pdo->query(
        'SELECT id, title, category, original_filename, uploaded_at FROM documents ORDER BY uploaded_at DESC LIMIT 80'
    );
    return $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
}

function dhsud_ensure_history_table(PDO $pdo): void
{
    // Tables come from migration 044. Never CREATE/ALTER at runtime.
    if (!dhsud_table_exists($pdo, 'dhsud_filings')) {
        error_log('dhsud_filings table missing - apply migrations/044_dhsud_filing.sql');
    }
}

function dhsud_log_history(
    PDO $pdo,
    int $userId,
    string $packet,
    int $year,
    string $to,
    string $cc,
    string $subject,
    array $attachments,
    string $status,
    string $folder
): void {
    dhsud_ensure_history_table($pdo);
    if (!dhsud_table_exists($pdo, 'dhsud_filings')) {
        return;
    }
    $names = array_map(static fn($a) => $a['filename'] ?? $a['label'] ?? '', $attachments);
    $stmt = $pdo->prepare(
        'INSERT INTO dhsud_filings (packet_type, fiscal_year, to_email, cc_email, subject, attachments_json, status, mailbox_folder, created_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $packet,
        $year,
        $to,
        $cc !== '' ? $cc : null,
        $subject,
        json_encode($names, JSON_UNESCAPED_UNICODE),
        $status,
        $folder !== '' ? $folder : null,
        $userId,
    ]);
}

function dhsud_view_existing_packet(PDO $pdo, string $token): array
{
    $meta = dhsud_load_meta($token);
    $packet = dhsud_normalize_packet((string) ($meta['packet_type'] ?? 'inquiry'));
    $year = (int) ($meta['fiscal_year'] ?? date('Y'));
    $settings = dhsud_settings($pdo);
    $rows = dhsud_member_rows($pdo);
    $officers = dhsud_officers($pdo);
    $counts = is_array($meta['counts'] ?? null) ? $meta['counts'] : [
        'lots' => count($rows),
        'members' => 0,
        'good_standing' => 0,
        'delinquent' => 0,
        'officers' => count($officers),
    ];
    return [
        'token' => $token,
        'packet_type' => $packet,
        'fiscal_year' => $year,
        'settings' => [
            'to' => $settings['dhsud_to_email'] ?: DHSUD_DEFAULT_TO,
            'cc' => $settings['dhsud_cc_email'],
            'office' => $settings['dhsud_office_name'],
            'company_name' => $settings['company_name'],
            'registration_number' => $settings['dhsud_registration_number'],
            'secretary_name' => $settings['dhsud_secretary_name'],
            'president_name' => $settings['dhsud_president_name'],
            'smtp_user' => $settings['smtp_user'],
            'imap_ready' => dhsud_imap_host($settings) !== '',
        ],
        'subject' => dhsud_default_subject($packet, $settings['company_name'], $year),
        'body' => dhsud_default_body($settings, $packet, $year, $counts, $settings['dhsud_secretary_name']),
        'counts' => $counts,
        'officers' => $officers,
        'members_preview' => array_slice($rows, 0, 40),
        'members_total' => count($rows),
        'files' => $meta['files'] ?? [],
        'never_sends' => true,
    ];
}

function handle_dhsud_preview_packet(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'You do not have permission to prepare DHSUD filings.'];
    }
    try {
        $reuseToken = (string) ($data['token'] ?? '');
        if ($reuseToken !== '' && preg_match('/^[a-f0-9]{32}$/', $reuseToken)) {
            $built = dhsud_view_existing_packet($pdo, $reuseToken);
            $packet = (string) $built['packet_type'];
            $year = (int) $built['fiscal_year'];
        } else {
            $packet = dhsud_normalize_packet((string) ($data['packet_type'] ?? 'inquiry'));
            $year = (int) ($data['fiscal_year'] ?? date('Y'));
            if ($year < 2000 || $year > 2100) {
                $year = (int) date('Y');
            }
            $built = dhsud_build_packet($pdo, $packet, $year);
        }
        $built['documents'] = dhsud_documents_library($pdo);
        $catalog = dhsud_catalog_item($packet);
        $matched = dhsud_matched_documents($pdo, $year);
        $suggested = [];
        if ($catalog) {
            foreach ($catalog['upload_slots'] as $slot) {
                if (isset($matched[$slot['slot']]['id'])) {
                    $suggested[] = (int) $matched[$slot['slot']]['id'];
                }
            }
        }
        $built['suggested_document_ids'] = $suggested;
        $built['matched_documents'] = array_values($matched);
        $built['rules'] = $catalog ? [
            'requires_notary' => (bool) $catalog['requires_notary'],
            'notary_items' => $catalog['notary_items'],
            'signers' => $catalog['signers'],
            'auto_send_ok' => (bool) $catalog['auto_send_ok'],
            'cadence' => $catalog['cadence'],
            'cadence_label' => $catalog['cadence_label'],
        ] : [
            'requires_notary' => false,
            'notary_items' => [],
            'signers' => [],
            'auto_send_ok' => false,
            'cadence' => 'adhoc',
            'cadence_label' => 'Inquiry / ad hoc',
        ];
        $row = dhsud_upsert_packet($pdo, $built, $user_id);
        $built['packet_row'] = $row;
        $built['signatures'] = $catalog
            ? dhsud_signatures_on_packet($pdo, $row ?: dhsud_packet_by_token($pdo, (string) $built['token']), $catalog['signers'])
            : ['signed' => [], 'missing' => [], 'required' => []];
        $built['compliance'] = dhsud_compliance_status($pdo, $year);
        if (function_exists('log_action')) {
            log_action($pdo, $user_id, 'DHSUD_PACKET_PREVIEW', "Prepared {$packet} packet for review (not sent)");
        }
        return ['status' => 'success', 'data' => $built];
    } catch (Throwable $e) {
        error_log('dhsud_preview_packet: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Could not prepare the DHSUD packet.'];
    }
}

function handle_dhsud_save_settings(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'You do not have permission to update DHSUD filing settings.'];
    }
    $allowed = [
        'dhsud_to_email',
        'dhsud_cc_email',
        'dhsud_office_name',
        'dhsud_registration_number',
        'dhsud_secretary_name',
        'dhsud_president_name',
        'dhsud_auto_send_enabled',
        'dhsud_election_date',
        'dhsud_fy_end_month',
        'dhsud_fy_end_day',
    ];
    $stmt = $pdo->prepare(
        'INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = ?'
    );
    $saved = [];
    foreach ($allowed as $key) {
        if (!array_key_exists($key, $data)) {
            continue;
        }
        $value = trim((string) $data[$key]);
        if ($key === 'dhsud_auto_send_enabled') {
            $value = $value === '1' ? '1' : '0';
        }
        if ($key === 'dhsud_election_date' && $value !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Election date must be YYYY-MM-DD.'];
        }
        if (in_array($key, ['dhsud_to_email', 'dhsud_cc_email'], true) && $value !== '' && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Invalid email for ' . $key . '.'];
        }
        $stmt->execute([$key, $value, $value]);
        $saved[$key] = $value;
    }
    if (function_exists('log_action')) {
        log_action($pdo, $user_id, 'DHSUD_SETTINGS_SAVE', 'Updated DHSUD filing destination settings');
    }
    return ['status' => 'success', 'message' => 'DHSUD filing settings saved.', 'data' => $saved];
}

function handle_dhsud_list_filings(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'You do not have permission to view DHSUD filings.'];
    }
    if (!dhsud_table_exists($pdo, 'dhsud_filings')) {
        return ['status' => 'success', 'data' => []];
    }
    $stmt = $pdo->query(
        'SELECT id, packet_type, fiscal_year, to_email, cc_email, subject, attachments_json, status, mailbox_folder, created_at
         FROM dhsud_filings
         ORDER BY id DESC
         LIMIT 40'
    );
    $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    foreach ($rows as &$row) {
        $row['attachments'] = $row['attachments_json'] ? json_decode((string) $row['attachments_json'], true) : [];
        unset($row['attachments_json']);
    }
    unset($row);
    return ['status' => 'success', 'data' => $rows];
}

function handle_dhsud_download_file(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'You do not have permission to download this file.'];
    }
    try {
        $token = (string) ($data['token'] ?? '');
        $name = dhsud_safe_filename((string) ($data['file'] ?? ''));
        $meta = dhsud_load_meta($token);
        $path = $meta['dir'] . '/' . $name;
        if (!is_file($path)) {
            http_response_code(404);
            return ['status' => 'error', 'message' => 'File not found in this packet.'];
        }
        $mime = dhsud_mime_for($name);
        $inline = !empty($data['inline']) || !empty($data['print']);
        $disposition = $inline ? 'inline' : 'attachment';
        header_remove('Content-Type');
        header('Content-Type: ' . $mime);
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: ' . $disposition . '; filename="' . $name . '"');
        header('Content-Length: ' . (string) filesize($path));
        readfile($path);
        exit;
    } catch (Throwable $e) {
        http_response_code(400);
        return ['status' => 'error', 'message' => $e->getMessage()];
    }
}

function dhsud_collect_attachments(PDO $pdo, array $meta, array $data): array
{
    $include = $data['include'] ?? [];
    if (!is_array($include)) {
        $include = [];
    }
    $attachments = dhsud_selected_attachments($meta, $include);
    $docIds = $data['document_ids'] ?? [];
    if (!is_array($docIds)) {
        $docIds = [];
    }
    return array_merge($attachments, dhsud_extra_documents($pdo, $docIds));
}

function handle_dhsud_save_email_draft(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'You do not have permission to save a DHSUD draft.'];
    }
    try {
        $token = (string) ($data['token'] ?? '');
        $meta = dhsud_load_meta($token);
        $settings = dhsud_settings($pdo);
        $to = trim((string) ($data['to'] ?? $settings['dhsud_to_email']));
        $cc = trim((string) ($data['cc'] ?? $settings['dhsud_cc_email']));
        $subject = trim((string) ($data['subject'] ?? ''));
        $body = (string) ($data['body'] ?? '');
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Destination email is invalid.'];
        }
        if ($subject === '') {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Subject is required.'];
        }
        $attachments = dhsud_collect_attachments($pdo, $meta, $data);
        if ($attachments === []) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Select at least one attachment to include in the draft.'];
        }

        $raw = dhsud_build_mime($settings, $to, $cc, $subject, $body, $attachments);
        $emlName = 'dhsud_draft_' . date('Ymd_His') . '.eml';
        $emlMeta = dhsud_write_file($meta['dir'], $emlName, $raw);

        $preferEml = true; // v1: no IMAP
        $imapError = '';
        $folder = '';
        $mode = 'eml';

        if (!$preferEml) {
            $host = dhsud_imap_host($settings);
            $user = (string) $settings['smtp_user'];
            $pass = (string) $settings['smtp_pass'];
            $port = (int) ($settings['imap_port'] !== '' ? $settings['imap_port'] : 993);
            if ($host !== '' && $user !== '' && $pass !== '') {
                try {
                    $imap = dhsud_imap_append_draft($host, $port, $user, $pass, $raw);
                    $folder = $imap['folder'];
                    $mode = 'mailbox_draft';
                } catch (Throwable $e) {
                    $imapError = $e->getMessage();
                    error_log('dhsud IMAP draft: ' . $imapError);
                }
            } else {
                $imapError = 'Mailbox IMAP is not configured. The .eml draft was saved instead so you can open it in Gmail/Outlook and review attachments before sending.';
            }
        }

        $status = $mode === 'mailbox_draft' ? 'draft_saved' : 'eml_downloaded';
        dhsud_log_history(
            $pdo,
            $user_id,
            (string) $meta['packet_type'],
            (int) $meta['fiscal_year'],
            $to,
            $cc,
            $subject,
            $attachments,
            $status,
            $folder
        );
        if (function_exists('log_action')) {
            log_action(
                $pdo,
                $user_id,
                'DHSUD_DRAFT_SAVED',
                $mode === 'mailbox_draft'
                    ? "Saved DHSUD draft in mailbox folder {$folder} (not sent)"
                    : 'Saved DHSUD .eml draft for review (not sent)'
            );
        }

        return [
            'status' => 'success',
            'never_sends' => true,
            'data' => [
                'mode' => $mode,
                'folder' => $folder,
                'imap_error' => $imapError,
                'to' => $to,
                'subject' => $subject,
                'attachments' => array_map(static fn($a) => [
                    'filename' => $a['filename'],
                    'label' => $a['label'],
                    'bytes' => $a['bytes'],
                ], $attachments),
                'eml_file' => $emlMeta['filename'],
                'token' => $token,
            ],
            'message' => $mode === 'mailbox_draft'
                ? 'Draft saved in your mailbox (' . $folder . '). It was not sent. Open Drafts, recheck the attachments, then send if everything is correct.'
                : 'Draft was not sent. Download the .eml, open it in Gmail/Outlook as a draft, recheck the attachments, then send from your mailbox.',
        ];
    } catch (Throwable $e) {
        error_log('dhsud_save_email_draft: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => $e->getMessage()];
    }
}
