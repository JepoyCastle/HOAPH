<?php
declare(strict_types=1);

/**
 * Printable / downloadable DHSUD reports with officer e-sign and notary jurat.
 */

if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) {
    http_response_code(403);
    exit;
}

// Packet printables need settings / member helpers from the filing module.
require_once __DIR__ . '/dhsud_filing.php';

function dhsud_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function dhsud_report_ext(): string
{
    if (function_exists('ensure_tcpdf')) { ensure_tcpdf(); }
    return class_exists('TCPDF') ? 'pdf' : 'html';
}

function dhsud_report_requires_notary(string $kind): bool
{
    return in_array($kind, ['gis', 'election_minutes'], true);
}

function dhsud_report_kind_from_filename(string $name): ?string
{
    if (str_starts_with($name, 'gis_officers_')) {
        return 'gis';
    }
    if (str_starts_with($name, 'election_minutes_')) {
        return 'election_minutes';
    }
    if (str_starts_with($name, 'qualified_voters_')) {
        return 'voter_list';
    }
    if (str_starts_with($name, 'master_list_of_members_') && !str_ends_with($name, '.csv')) {
        return 'masterlist';
    }
    if (str_starts_with($name, 'transmittal_letter_')) {
        return 'transmittal';
    }
    return null;
}

function dhsud_report_context(PDO $pdo, string $packet, int $year, string $token): array
{
    $settings = dhsud_settings($pdo);
    $rows = dhsud_member_rows($pdo);
    $officers = dhsud_officers($pdo);
    $named = 0;
    foreach ($rows as $row) {
        if ($row['member_name'] !== '' && $row['member_name'] !== 'UNASSIGNED') {
            $named++;
        }
    }
    $voters = array_values(array_filter($rows, static fn($r) => ($r['standing'] ?? '') === 'Good standing'));
    return [
        'packet_type' => $packet,
        'fiscal_year' => $year,
        'token' => $token,
        'settings' => $settings,
        'members' => $rows,
        'voters' => $voters,
        'officers' => $officers,
        'signatures' => dhsud_signature_files($token),
        'election_date' => (string) ($settings['dhsud_election_date'] ?? ''),
        'counts' => [
            'lots' => count($rows),
            'members' => $named,
            'good_standing' => count($voters),
            'delinquent' => count(array_filter($rows, static fn($r) => ($r['standing'] ?? '') === 'Delinquent')),
            'officers' => count($officers),
        ],
    ];
}

function dhsud_annotate_report_file(array $file, string $kind): array
{
    $file['print_kind'] = $kind;
    $file['requires_notary'] = dhsud_report_requires_notary($kind);
    $file['printable'] = true;
    return $file;
}

function dhsud_sig_img_html(array $signatures, string $role, bool $forPdf): string
{
    $path = (string) ($signatures[$role] ?? '');
    if ($path === '' || !is_file($path)) {
        return '';
    }
    if ($forPdf) {
        $src = str_replace('\\', '/', $path);
        return '<img src="' . dhsud_h($src) . '" width="130" height="42" />';
    }
    $raw = @file_get_contents($path);
    if ($raw === false) {
        return '';
    }
    return '<img alt="' . dhsud_h($role) . ' signature" src="data:image/png;base64,' . base64_encode($raw) . '" style="height:42px;max-width:160px" />';
}

function dhsud_officer_name(array $ctx, string $role, string $fallback): string
{
    foreach ($ctx['officers'] as $off) {
        if (($off['role'] ?? '') === $role && trim((string) $off['name']) !== '') {
            return trim((string) $off['name']);
        }
    }
    $settings = $ctx['settings'];
    if ($role === 'secretary' && trim((string) $settings['dhsud_secretary_name']) !== '') {
        return $settings['dhsud_secretary_name'];
    }
    if ($role === 'president' && trim((string) $settings['dhsud_president_name']) !== '') {
        return $settings['dhsud_president_name'];
    }
    return $fallback;
}

function dhsud_acknowledgment_html(array $ctx, string $documentTitle): string
{
    $sec = dhsud_officer_name($ctx, 'secretary', 'Association Secretary');
    $pres = dhsud_officer_name($ctx, 'president', 'Association President');
    $hoa = dhsud_h($ctx['settings']['company_name']);
    $year = date('Y');
    return '<div class="notary">'
        . '<p style="text-align:center;font-weight:bold;margin:12px 0 6px">REPUBLIC OF THE PHILIPPINES)<br>CITY / MUNICIPALITY OF _______________) S.S.</p>'
        . '<h3 style="text-align:center;margin:8px 0">ACKNOWLEDGMENT</h3>'
        . '<p>BEFORE ME, a Notary Public for and in ________________________, this _____ day of ____________________, '
        . $year
        . ', personally appeared:</p>'
        . '<table border="1" cellpadding="4" cellspacing="0" width="100%">'
        . '<tr><th align="left">Name / Position</th><th align="left">Government-issued ID</th><th align="left">Date / Place issued</th></tr>'
        . '<tr><td>' . dhsud_h($sec) . '<br>Association Secretary</td><td></td><td></td></tr>'
        . '<tr><td>' . dhsud_h($pres) . '<br>Association President</td><td></td><td></td></tr>'
        . '</table>'
        . '<p>known to me and to me known to be the same persons who executed the foregoing <strong>'
        . dhsud_h($documentTitle)
        . '</strong> of <strong>' . $hoa
        . '</strong> and they acknowledged that the same is their free and voluntary act and deed and that of the association they represent.</p>'
        . '<p>WITNESS MY HAND AND NOTARIAL SEAL on the date and place first above written.</p>'
        . '<p style="margin-top:28px">_________________________________<br>Notary Public</p>'
        . '<p>Doc. No. ______;<br>Page No. ______;<br>Book No. ______;<br>Series of ' . $year . '.</p>'
        . '<p style="font-size:10px;color:#444">Officer e-signatures above are the association certification/attestation. This acknowledgment is for the notary to complete. An e-signature is not a notarization.</p>'
        . '</div>';
}

function dhsud_signature_block_html(array $ctx, bool $forPdf, bool $includeTreasurer = false): string
{
    $sec = dhsud_officer_name($ctx, 'secretary', 'Association Secretary');
    $pres = dhsud_officer_name($ctx, 'president', 'Association President');
    $treas = dhsud_officer_name($ctx, 'treasurer', 'Association Treasurer');
    $sigs = $ctx['signatures'] ?? [];
    $html = '<h3>CERTIFICATION</h3>'
        . '<p>I hereby certify that the information in this document is true and correct based on the official records of the association as of '
        . dhsud_h(date('F j, Y')) . '.</p>'
        . '<table width="100%" cellpadding="6" cellspacing="0"><tr>'
        . '<td width="50%" valign="top">' . dhsud_sig_img_html($sigs, 'secretary', $forPdf)
        . '<br>_________________________________<br><strong>' . dhsud_h($sec) . '</strong><br>Association Secretary<br><em>Certified / e-signed</em></td>'
        . '<td width="50%" valign="top">' . dhsud_sig_img_html($sigs, 'president', $forPdf)
        . '<br>_________________________________<br><strong>' . dhsud_h($pres) . '</strong><br>Association President<br><em>Attested / e-signed</em></td>'
        . '</tr>';
    if ($includeTreasurer) {
        $html .= '<tr><td valign="top">' . dhsud_sig_img_html($sigs, 'treasurer', $forPdf)
            . '<br>_________________________________<br><strong>' . dhsud_h($treas) . '</strong><br>Association Treasurer<br><em>Certified / e-signed</em></td><td></td></tr>';
    }
    $html .= '</table>';
    return $html;
}

function dhsud_letterhead_html(array $ctx, string $title, string $subtitle): string
{
    $s = $ctx['settings'];
    return '<div style="text-align:center">'
        . '<div style="font-size:13px;font-weight:bold">' . dhsud_h(strtoupper($s['company_name'])) . '</div>'
        . '<div style="font-size:10px">' . dhsud_h($s['hoa_address']) . '</div>'
        . '<div style="font-size:10px">DHSUD / HLURB Reg. No.: ' . dhsud_h($s['dhsud_registration_number'] !== '' ? $s['dhsud_registration_number'] : '________________') . '</div>'
        . '<h2 style="margin:10px 0 4px;font-size:14px">' . dhsud_h($title) . '</h2>'
        . '<div style="font-size:10px;margin-bottom:10px">' . dhsud_h($subtitle) . '</div>'
        . '</div>';
}

function dhsud_html_table(array $headers, array $rows): string
{
    $html = '<table border="1" cellpadding="3" cellspacing="0" width="100%"><tr>';
    foreach ($headers as $h) {
        $html .= '<th align="left">' . dhsud_h($h) . '</th>';
    }
    $html .= '</tr>';
    foreach ($rows as $row) {
        $html .= '<tr>';
        foreach ($headers as $i => $_h) {
            $html .= '<td>' . dhsud_h((string) ($row[$i] ?? '')) . '</td>';
        }
        $html .= '</tr>';
    }
    if ($rows === []) {
        $html .= '<tr><td colspan="' . count($headers) . '">No records found.</td></tr>';
    }
    $html .= '</table>';
    return $html;
}

function dhsud_report_inner_html(string $kind, array $ctx, bool $forPdf): string
{
    $s = $ctx['settings'];
    $c = $ctx['counts'];
    $year = (int) $ctx['fiscal_year'];
    $election = trim((string) $ctx['election_date']);
    $electionLabel = $election !== '' ? date('F j, Y', strtotime($election)) : '________________';

    if ($kind === 'gis') {
        $officerRows = [];
        $i = 0;
        foreach ($ctx['officers'] as $off) {
            $i++;
            $officerRows[] = [(string) $i, $off['position'], $off['name'], $off['email'], $off['phone']];
        }
        return dhsud_letterhead_html($ctx, 'GENERAL INFORMATION SHEET', 'Board of Directors / Officers — print and notarize')
            . '<p><strong>Association:</strong> ' . dhsud_h($s['company_name']) . '<br>'
            . '<strong>Principal office:</strong> ' . dhsud_h($s['hoa_address']) . '<br>'
            . '<strong>Contact:</strong> ' . dhsud_h($s['hoa_phone'] !== '' ? $s['hoa_phone'] : $s['smtp_user']) . '<br>'
            . '<strong>Fiscal year:</strong> ' . $year . '<br>'
            . '<strong>Date of last election:</strong> ' . dhsud_h($electionLabel) . '<br>'
            . '<strong>Lots / named members / good standing:</strong> ' . (int) $c['lots'] . ' / ' . (int) $c['members'] . ' / ' . (int) $c['good_standing'] . '</p>'
            . '<p>This General Information Sheet is submitted pursuant to RA 9904 and the 2021 Revised IRR. It must be <strong>notarized</strong> before filing with DHSUD.</p>'
            . dhsud_html_table(['No.', 'Position', 'Name', 'Email', 'Phone'], $officerRows)
            . dhsud_signature_block_html($ctx, $forPdf, true)
            . dhsud_acknowledgment_html($ctx, 'General Information Sheet');
    }

    if ($kind === 'election_minutes') {
        $officerRows = [];
        foreach ($ctx['officers'] as $off) {
            $officerRows[] = [$off['position'], $off['name'], 'Elected / incumbent as recorded'];
        }
        return dhsud_letterhead_html($ctx, 'MINUTES OF THE ELECTION OF OFFICERS', 'Print and notarize — submit within 15 days after the election')
            . '<p><strong>Date of election:</strong> ' . dhsud_h($electionLabel) . '<br>'
            . '<strong>Venue:</strong> _______________________________________________<br>'
            . '<strong>Time started / ended:</strong> ______________ / ______________</p>'
            . '<p>A regular/special election of the Board of Directors / officers of ' . dhsud_h($s['company_name'])
            . ' was conducted. Members in good standing as of the voter list: <strong>' . (int) $c['good_standing'] . '</strong>.</p>'
            . '<p><strong>1. Call to order and quorum.</strong> The meeting was called to order. A quorum of members in good standing was / was not (circle one) present.</p>'
            . '<p><strong>2. Election committee (ELECOM).</strong> _______________________________________________</p>'
            . '<p><strong>3. Officers / directors declared elected</strong> (from association records; amend by hand if needed):</p>'
            . dhsud_html_table(['Position', 'Name', 'Remarks'], $officerRows)
            . '<p><strong>4. Other matters.</strong> ________________________________________________________________</p>'
            . '<p>These minutes, together with the updated GIS, must be <strong>notarized</strong> before filing with DHSUD.</p>'
            . dhsud_signature_block_html($ctx, $forPdf, true)
            . dhsud_acknowledgment_html($ctx, 'Minutes of the Election of Officers');
    }

    if ($kind === 'masterlist') {
        $rows = [];
        foreach ($ctx['members'] as $row) {
            $rows[] = [
                (string) $row['no'],
                $row['block'],
                $row['lot'],
                $row['member_name'],
                $row['standing'],
                $row['occupants'],
            ];
        }
        return dhsud_letterhead_html($ctx, 'UPDATED MASTER LIST OF MEMBERS', 'As of ' . date('F j, Y') . ' — secretary certifies, president attests (not notarized in the IRR)')
            . '<p>This roster is generated from association records. Occupants/tenants are listed for operations only and are not automatically members unless the bylaws so provide. Lots: '
            . (int) $c['lots'] . '. Named members: ' . (int) $c['members'] . '. Good standing: ' . (int) $c['good_standing'] . '.</p>'
            . dhsud_html_table(['No.', 'Blk', 'Lot', 'Member', 'Standing', 'Occupant'], $rows)
            . dhsud_signature_block_html($ctx, $forPdf, false);
    }

    if ($kind === 'voter_list') {
        $rows = [];
        $n = 0;
        foreach ($ctx['voters'] as $row) {
            $n++;
            $rows[] = [(string) $n, $row['block'], $row['lot'], $row['member_name']];
        }
        return dhsud_letterhead_html($ctx, 'LIST OF QUALIFIED VOTERS / MEMBERS IN GOOD STANDING', 'For the election held on ' . $electionLabel)
            . '<p>Members in good standing who may vote under the association bylaws, as of ' . dhsud_h(date('F j, Y')) . '. Total: ' . (int) $c['good_standing'] . '.</p>'
            . dhsud_html_table(['No.', 'Blk', 'Lot', 'Member'], $rows)
            . dhsud_signature_block_html($ctx, $forPdf, false);
    }

    $cover = nl2br(dhsud_h(dhsud_default_body($s, (string) $ctx['packet_type'], $year, $c, $s['dhsud_secretary_name'])));
    return dhsud_letterhead_html($ctx, 'TRANSMITTAL LETTER', date('F j, Y'))
        . '<p><strong>To:</strong> ' . dhsud_h($s['dhsud_office_name']) . '<br>'
        . '<strong>Email:</strong> ' . dhsud_h($s['dhsud_to_email']) . '<br>'
        . '<strong>From:</strong> ' . dhsud_h($s['company_name']) . '</p>'
        . '<p>' . $cover . '</p>'
        . dhsud_signature_block_html($ctx, $forPdf, false);
}

function dhsud_report_bytes(string $kind, array $ctx): string
{
    $inner = dhsud_report_inner_html($kind, $ctx, true);
    if (function_exists('ensure_tcpdf')) { ensure_tcpdf(); }
    if (!class_exists('TCPDF')) {
        return $inner;
    }
    $pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
    $pdf->SetCreator($ctx['settings']['company_name']);
    $pdf->SetAuthor($ctx['settings']['dhsud_secretary_name'] ?: $ctx['settings']['company_name']);
    $pdf->SetTitle($kind);
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->SetMargins(12, 12, 12);
    $pdf->SetAutoPageBreak(true, 16);
    $pdf->AddPage();
    $pdf->SetFont('helvetica', '', 9);
    $pdf->writeHTML($inner, true, false, true, false, '');
    return $pdf->Output('', 'S');
}

function dhsud_print_document_html(string $kind, array $ctx, bool $autoPrint = false): string
{
    $title = match ($kind) {
        'gis' => 'General Information Sheet',
        'election_minutes' => 'Election minutes',
        'masterlist' => 'Master list of members',
        'voter_list' => 'Qualified voter list',
        'notary_pack' => 'DHSUD notary print set',
        default => 'Transmittal letter',
    };
    $notary = dhsud_report_requires_notary($kind) || $kind === 'notary_pack';
    $body = '';
    if ($kind === 'notary_pack') {
        $body .= dhsud_report_inner_html('gis', $ctx, false);
        if (in_array((string) $ctx['packet_type'], ['election', 'annual'], true)) {
            $body .= '<div style="page-break-before:always"></div>';
        }
        if ((string) $ctx['packet_type'] === 'election') {
            $body .= dhsud_report_inner_html('election_minutes', $ctx, false);
        }
    } else {
        $body = dhsud_report_inner_html($kind, $ctx, false);
    }
    $banner = $notary
        ? '<div class="screen-only banner">Print this set and bring it to a notary. Officer e-signatures print on the page. The notary completes the Acknowledgment. Then file with DHSUD.</div>'
        : '<div class="screen-only banner">Print or download. This report is certified by officer e-sign; it does not need a notary under the IRR.</div>';
    $script = $autoPrint ? '<script>window.addEventListener("load", function () { window.print(); });</script>' : '';
    return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>' . dhsud_h($title) . '</title>'
        . '<style>
            body{font-family:Georgia,serif;color:#111;margin:24px;font-size:13px;line-height:1.4}
            table{border-collapse:collapse;width:100%;margin:8px 0 14px;font-size:12px}
            th,td{border:1px solid #333;padding:4px 6px;vertical-align:top}
            th{background:#f3f3f3}
            .banner{background:#fff3cd;border:1px solid #f0c36d;padding:10px 12px;margin-bottom:16px}
            .toolbar{margin-bottom:16px}
            .toolbar button{margin-right:8px;padding:8px 14px;font-size:14px}
            @media print{
                .screen-only,.toolbar{display:none !important}
                body{margin:12mm}
                a{text-decoration:none;color:#000}
            }
            @page{size:A4;margin:12mm}
        </style></head><body>'
        . '<div class="toolbar screen-only"><button type="button" onclick="window.print()">Print</button>'
        . '<span>' . dhsud_h($title) . ($notary ? ' — for notarization' : '') . '</span></div>'
        . $banner
        . $body
        . $script
        . '</body></html>';
}

function dhsud_write_packet_reports(string $dir, array $ctx): array
{
    $packet = (string) $ctx['packet_type'];
    $asOf = date('Y-m-d');
    $ext = dhsud_report_ext();
    $files = [];
    $kinds = [];
    if (in_array($packet, ['inquiry', 'masterlist', 'annual', 'election'], true)) {
        $files[] = dhsud_write_file($dir, 'master_list_of_members_' . $asOf . '.csv', dhsud_masterlist_csv($ctx['members'], $ctx['settings']));
        $kinds[] = 'masterlist';
    }
    if (in_array($packet, ['inquiry', 'annual', 'election'], true)) {
        $kinds[] = 'gis';
    }
    if ($packet === 'election') {
        $kinds[] = 'election_minutes';
        $kinds[] = 'voter_list';
    }
    $kinds[] = 'transmittal';
    $names = [
        'masterlist' => 'master_list_of_members_' . $asOf . '.' . $ext,
        'gis' => 'gis_officers_' . $asOf . '.' . $ext,
        'election_minutes' => 'election_minutes_' . $asOf . '.' . $ext,
        'voter_list' => 'qualified_voters_' . $asOf . '.' . $ext,
        'transmittal' => 'transmittal_letter_' . $asOf . '.' . $ext,
    ];
    foreach ($kinds as $kind) {
        $files[] = dhsud_annotate_report_file(
            dhsud_write_file($dir, $names[$kind], dhsud_report_bytes($kind, $ctx)),
            $kind
        );
    }
    return $files;
}

function handle_dhsud_print_report(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'You do not have permission to print this report.'];
    }
    try {
        $token = (string) ($data['token'] ?? '');
        $kind = (string) ($data['kind'] ?? 'gis');
        $allowed = ['gis', 'election_minutes', 'masterlist', 'voter_list', 'transmittal', 'notary_pack'];
        if (!in_array($kind, $allowed, true)) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Unknown report to print.'];
        }
        $meta = dhsud_load_meta($token);
        $ctx = dhsud_report_context(
            $pdo,
            (string) ($meta['packet_type'] ?? 'annual'),
            (int) ($meta['fiscal_year'] ?? date('Y')),
            $token
        );
        $html = dhsud_print_document_html($kind, $ctx, !empty($data['print']));
        header_remove('Content-Type');
        header('Content-Type: text/html; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: inline; filename="dhsud_' . $kind . '.html"');
        echo $html;
        exit;
    } catch (Throwable $e) {
        http_response_code(400);
        return ['status' => 'error', 'message' => $e->getMessage()];
    }
}
