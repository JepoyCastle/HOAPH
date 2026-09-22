<?php
declare(strict_types=1);

/**
 * DHSUD compliance calendar, document matching, officer e-sign, and gated send.
 *
 * RA 9904 / 2021 Revised IRR:
 * - Annual reports within 90 days after FY close (GIS is notarized).
 * - Election reports within 15 days after an election (election minutes + GIS notarized).
 * - Master list is certified/attested, not notarized in the IRR.
 * - There is no monthly DHSUD reportorial filing.
 */

if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) {
    http_response_code(403);
    exit;
}

function dhsud_catalog(): array
{
    return [
        [
            'key' => 'annual',
            'label' => 'Annual reportorial requirements',
            'packet_type' => 'annual',
            'cadence' => 'yearly',
            'cadence_label' => 'Yearly - file within 90 days after fiscal year-end',
            'requires_notary' => true,
            'notary_items' => ['Notarized General Information Sheet (GIS)'],
            'signers' => ['secretary', 'president', 'treasurer'],
            'upload_slots' => [
                ['slot' => 'financial_statement', 'label' => 'Audited / certified financial statement', 'required' => true],
                ['slot' => 'ga_minutes', 'label' => 'Minutes of the General Assembly', 'required' => true],
                ['slot' => 'board_resolutions', 'label' => 'Board resolutions for the year', 'required' => true],
            ],
            'generated' => ['Master list of members', 'GIS of officers', 'Transmittal letter'],
            'auto_send_ok' => false,
        ],
        [
            'key' => 'election',
            'label' => 'Election reports',
            'packet_type' => 'election',
            'cadence' => 'after_election',
            'cadence_label' => 'Within 15 days after any regular or special election',
            'requires_notary' => true,
            'notary_items' => ['Notarized election minutes', 'Notarized updated GIS'],
            'signers' => ['secretary', 'treasurer'],
            'upload_slots' => [
                ['slot' => 'election_report', 'label' => 'Election minutes / ELECOM report', 'required' => true],
                ['slot' => 'election_notice', 'label' => 'Notice of election + proof of posting', 'required' => false],
            ],
            'generated' => ['Updated GIS', 'Qualified-voter / member list', 'Transmittal letter'],
            'auto_send_ok' => false,
        ],
        [
            'key' => 'masterlist',
            'label' => 'Updated master list of members',
            'packet_type' => 'masterlist',
            'cadence' => 'yearly',
            'cadence_label' => 'Yearly with the annual report. Keep current when owners change - DHSUD does not require a monthly filing.',
            'requires_notary' => false,
            'notary_items' => [],
            'signers' => ['secretary', 'president'],
            'upload_slots' => [],
            'generated' => ['Certified master list of members'],
            'auto_send_ok' => true,
        ],
        [
            'key' => 'keep_current',
            'label' => 'Keep the resident master file current',
            'packet_type' => null,
            'cadence' => 'ongoing',
            'cadence_label' => 'Internal only - not a monthly DHSUD submission. Update owners/lots anytime; yearly filings use this file.',
            'requires_notary' => false,
            'notary_items' => [],
            'signers' => [],
            'upload_slots' => [],
            'generated' => [],
            'auto_send_ok' => false,
            'is_internal' => true,
        ],
    ];
}

function dhsud_doc_slot_for(array $doc): ?string
{
    $cat = strtolower(trim((string) ($doc['category'] ?? '')));
    $title = strtolower(trim((string) ($doc['title'] ?? '') . ' ' . (string) ($doc['original_filename'] ?? '')));
    if ($cat === 'ga minutes' || str_contains($title, 'general assembly') || (str_contains($cat, 'meeting') && str_contains($title, 'ga'))) {
        return 'ga_minutes';
    }
    if ($cat === 'election report' || str_contains($title, 'election minute') || str_contains($title, 'elecom')) {
        return 'election_report';
    }
    if ($cat === 'notice' && str_contains($title, 'election')) {
        return 'election_notice';
    }
    if ($cat === 'resolution' || str_contains($title, 'board resolution')) {
        return 'board_resolutions';
    }
    if ($cat === 'financial' || str_contains($title, 'financial statement') || str_contains($title, 'audited')) {
        return 'financial_statement';
    }
    if ($cat === 'meeting minutes') {
        return 'ga_minutes';
    }
    return null;
}

function dhsud_matched_documents(PDO $pdo, int $year): array
{
    $docs = dhsud_documents_library($pdo);
    $bySlot = [];
    foreach ($docs as $doc) {
        $slot = dhsud_doc_slot_for($doc);
        if ($slot === null) {
            continue;
        }
        $uploaded = substr((string) ($doc['uploaded_at'] ?? ''), 0, 4);
        if ($uploaded !== '' && $uploaded !== (string) $year && $uploaded !== (string) ($year + 1)) {
            // Still allow latest file if year is missing/older; prefer current year first.
            if (isset($bySlot[$slot])) {
                continue;
            }
        }
        if (!isset($bySlot[$slot])) {
            $bySlot[$slot] = $doc;
            $bySlot[$slot]['slot'] = $slot;
        }
    }
    return $bySlot;
}

function dhsud_catalog_item(string $packetType): ?array
{
    foreach (dhsud_catalog() as $item) {
        if (($item['packet_type'] ?? null) === $packetType) {
            return $item;
        }
    }
    return null;
}

function dhsud_due_window(array $item, array $settings, int $year): array
{
    $today = new DateTimeImmutable('today');
    $fyEndMonth = (int) ($settings['dhsud_fy_end_month'] ?? 12);
    $fyEndDay = (int) ($settings['dhsud_fy_end_day'] ?? 31);
    if ($fyEndMonth < 1 || $fyEndMonth > 12) {
        $fyEndMonth = 12;
    }
    $fyEndDay = max(1, min($fyEndDay, 31));

    if (($item['cadence'] ?? '') === 'yearly') {
        $fyEnd = DateTimeImmutable::createFromFormat('Y-n-j', $year . '-' . $fyEndMonth . '-' . $fyEndDay);
        if (!$fyEnd || (int) $fyEnd->format('n') !== $fyEndMonth) {
            $fyEnd = (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $fyEndMonth)))->modify('last day of this month');
        }
        $due = $fyEnd->modify('+90 days');
        $open = $fyEnd->modify('+1 day');
        $state = 'upcoming';
        if ($today > $due) {
            $state = 'overdue';
        } elseif ($today >= $open) {
            $state = 'due';
        }
        return [
            'due_on' => $due->format('Y-m-d'),
            'window_start' => $open->format('Y-m-d'),
            'state' => $state,
        ];
    }

    if (($item['cadence'] ?? '') === 'after_election') {
        $election = trim((string) ($settings['dhsud_election_date'] ?? ''));
        if ($election === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $election)) {
            return [
                'due_on' => null,
                'window_start' => null,
                'state' => 'set_election_date',
            ];
        }
        $start = new DateTimeImmutable($election);
        $due = $start->modify('+15 days');
        $state = 'upcoming';
        if ($today > $due) {
            $state = 'overdue';
        } elseif ($today >= $start) {
            $state = 'due';
        }
        return [
            'due_on' => $due->format('Y-m-d'),
            'window_start' => $start->format('Y-m-d'),
            'state' => $state,
        ];
    }

    return ['due_on' => null, 'window_start' => null, 'state' => 'ongoing'];
}

function dhsud_compliance_status(PDO $pdo, int $year): array
{
    $settings = dhsud_settings($pdo);
    $matched = dhsud_matched_documents($pdo, $year);
    $rows = [];
    foreach (dhsud_catalog() as $item) {
        $window = dhsud_due_window($item, $settings, $year);
        $missingUploads = [];
        $foundUploads = [];
        foreach ($item['upload_slots'] as $slot) {
            if (isset($matched[$slot['slot']])) {
                $foundUploads[] = [
                    'slot' => $slot['slot'],
                    'label' => $slot['label'],
                    'document' => $matched[$slot['slot']],
                    'required' => (bool) $slot['required'],
                ];
            } elseif (!empty($slot['required'])) {
                $missingUploads[] = $slot['label'];
            }
        }
        $packetType = $item['packet_type'];
        $packet = $packetType ? dhsud_packet_row($pdo, (string) $packetType, $year) : null;
        $signStatus = $packetType ? dhsud_signature_progress($pdo, (string) $packetType, $year, $item['signers']) : ['signed' => [], 'missing' => $item['signers']];
        $rows[] = [
            'key' => $item['key'],
            'label' => $item['label'],
            'packet_type' => $packetType,
            'cadence' => $item['cadence'],
            'cadence_label' => $item['cadence_label'],
            'requires_notary' => (bool) $item['requires_notary'],
            'notary_items' => $item['notary_items'],
            'signers' => $item['signers'],
            'generated' => $item['generated'],
            'auto_send_ok' => (bool) $item['auto_send_ok'],
            'is_internal' => !empty($item['is_internal']),
            'due' => $window,
            'missing_uploads' => $missingUploads,
            'found_uploads' => $foundUploads,
            'signatures' => $signStatus,
            'packet' => $packet,
            'can_auto_send' => dhsud_can_auto_send($item, $missingUploads, $signStatus, $settings),
        ];
    }
    return [
        'year' => $year,
        'auto_send_enabled' => (($settings['dhsud_auto_send_enabled'] ?? '0') === '1'),
        'election_date' => (string) ($settings['dhsud_election_date'] ?? ''),
        'items' => $rows,
    ];
}

function dhsud_can_auto_send(array $item, array $missingUploads, array $signStatus, array $settings): bool
{
    if (empty($item['auto_send_ok']) || !empty($item['requires_notary'])) {
        return false;
    }
    if (($settings['dhsud_auto_send_enabled'] ?? '0') !== '1') {
        return false;
    }
    if ($missingUploads !== []) {
        return false;
    }
    return ($signStatus['missing'] ?? []) === [];
}

function dhsud_ensure_packet_tables(PDO $pdo): void
{
    // Tables come from migration 044. Never CREATE/ALTER at runtime.
    if (!dhsud_table_exists($pdo, 'dhsud_packets') || !dhsud_table_exists($pdo, 'dhsud_packet_signatures')) {
        error_log('dhsud_packets / dhsud_packet_signatures missing - apply migrations/044_dhsud_filing.sql');
    }
}
function dhsud_packet_row(PDO $pdo, string $packetType, int $year): ?array
{
    if (!dhsud_table_exists($pdo, 'dhsud_packets')) {
        return null;
    }
    $stmt = $pdo->prepare(
        'SELECT * FROM dhsud_packets WHERE packet_type = ? AND fiscal_year = ? ORDER BY id DESC LIMIT 1'
    );
    $stmt->execute([$packetType, $year]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function dhsud_packet_by_token(PDO $pdo, string $token): ?array
{
    if (!dhsud_table_exists($pdo, 'dhsud_packets')) {
        return null;
    }
    $stmt = $pdo->prepare('SELECT * FROM dhsud_packets WHERE token = ? LIMIT 1');
    $stmt->execute([$token]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function dhsud_upsert_packet(PDO $pdo, array $built, int $userId): array
{
    dhsud_ensure_packet_tables($pdo);
    if (!dhsud_table_exists($pdo, 'dhsud_packets')) {
        return [];
    }
    $item = dhsud_catalog_item((string) $built['packet_type']);
    $requiresNotary = (int) ($item['requires_notary'] ?? 0);
    $autoSendOk = (int) ($item['auto_send_ok'] ?? 0);
    $existing = dhsud_packet_row($pdo, (string) $built['packet_type'], (int) $built['fiscal_year']);
    $status = 'awaiting_signatures';
    if ($existing && in_array((string) $existing['status'], ['sent'], true)) {
        $status = 'sent';
    }
    $stmt = $pdo->prepare(
        'INSERT INTO dhsud_packets
            (token, packet_type, fiscal_year, status, to_email, cc_email, subject, body_text, auto_send_ok, requires_notary, created_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
            packet_type = VALUES(packet_type),
            fiscal_year = VALUES(fiscal_year),
            to_email = VALUES(to_email),
            cc_email = VALUES(cc_email),
            subject = VALUES(subject),
            body_text = VALUES(body_text),
            auto_send_ok = VALUES(auto_send_ok),
            requires_notary = VALUES(requires_notary),
            updated_at = CURRENT_TIMESTAMP'
    );
    $stmt->execute([
        $built['token'],
        $built['packet_type'],
        (int) $built['fiscal_year'],
        $status,
        $built['settings']['to'] ?? DHSUD_DEFAULT_TO,
        $built['settings']['cc'] ?? '',
        $built['subject'] ?? '',
        $built['body'] ?? '',
        $autoSendOk,
        $requiresNotary,
        $userId,
    ]);
    $row = dhsud_packet_by_token($pdo, (string) $built['token']);
    return is_array($row) ? $row : [];
}

function dhsud_signature_progress(PDO $pdo, string $packetType, int $year, array $requiredRoles): array
{
    return dhsud_signatures_on_packet($pdo, dhsud_packet_row($pdo, $packetType, $year), $requiredRoles);
}

function dhsud_signatures_on_packet(PDO $pdo, ?array $packet, array $requiredRoles): array
{
    $signed = [];
    if ($packet && dhsud_table_exists($pdo, 'dhsud_packet_signatures')) {
        $stmt = $pdo->prepare(
            'SELECT role, signer_name, signer_title, signed_at, file_path FROM dhsud_packet_signatures WHERE packet_id = ?'
        );
        $stmt->execute([(int) $packet['id']]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $signed[$row['role']] = $row;
        }
    }
    $missing = [];
    foreach ($requiredRoles as $role) {
        if (!isset($signed[$role])) {
            $missing[] = $role;
        }
    }
    return ['signed' => $signed, 'missing' => $missing, 'required' => $requiredRoles];
}

function dhsud_decode_png_signature(string $dataUri): string
{
    if (!preg_match('/^data:image\/png;base64,/', $dataUri)) {
        throw new InvalidArgumentException('Signature must be a PNG drawing.');
    }
    if (strlen($dataUri) > 700000) {
        throw new InvalidArgumentException('Signature image is too large.');
    }
    $raw = base64_decode(substr($dataUri, strlen('data:image/png;base64,')), true);
    if ($raw === false || strlen($raw) < 32) {
        throw new InvalidArgumentException('Signature image is invalid.');
    }
    return $raw;
}

function dhsud_refresh_packet_status(PDO $pdo, array $packet): string
{
    $item = dhsud_catalog_item((string) $packet['packet_type']);
    if (!$item) {
        return (string) $packet['status'];
    }
    $progress = dhsud_signatures_on_packet($pdo, $packet, $item['signers']);
    if (($packet['status'] ?? '') === 'sent') {
        return 'sent';
    }
    if ($progress['missing'] !== []) {
        $status = 'awaiting_signatures';
    } elseif (!empty($item['requires_notary'])) {
        $status = 'blocked_notary';
    } else {
        $status = 'ready';
    }
    $pdo->prepare('UPDATE dhsud_packets SET status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
        ->execute([$status, (int) $packet['id']]);
    return $status;
}

function handle_dhsud_compliance(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'You do not have permission to view DHSUD compliance.'];
    }
    $year = (int) ($data['fiscal_year'] ?? date('Y'));
    if ($year < 2000 || $year > 2100) {
        $year = (int) date('Y');
    }
    return ['status' => 'success', 'data' => dhsud_compliance_status($pdo, $year)];
}

function dhsud_resolve_sign_role(string $accountRole, array $item, array $data): string
{
    $signers = $item['signers'] ?? [];
    if (in_array($accountRole, $signers, true)) {
        return $accountRole;
    }
    $requested = strtolower(trim((string) ($data['sign_as'] ?? '')));
    if (in_array($accountRole, ['superadmin', 'admin'], true) && in_array($requested, $signers, true)) {
        return $requested;
    }
    return '';
}

function handle_dhsud_sign_packet(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'You do not have permission to sign this packet.'];
    }
    $allowedRoles = ['secretary', 'president', 'treasurer', 'vp', 'auditor', 'superadmin', 'admin'];
    if (!in_array($role, $allowedRoles, true)) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Only an association officer can e-sign this packet.'];
    }
    try {
        dhsud_ensure_packet_tables($pdo);
        $token = (string) ($data['token'] ?? '');
        $packet = dhsud_packet_by_token($pdo, $token);
        if (!$packet) {
            http_response_code(404);
            return ['status' => 'error', 'message' => 'Prepare the packet first, then sign.'];
        }
        $item = dhsud_catalog_item((string) $packet['packet_type']);
        $signRole = $item ? dhsud_resolve_sign_role($role, $item, $data) : '';
        if ($signRole === '') {
            http_response_code(403);
            return ['status' => 'error', 'message' => 'Choose the officer capacity to sign as (Secretary, President, or Treasurer). Staff accounts cannot e-sign.'];
        }
        $png = dhsud_decode_png_signature((string) ($data['signature_data'] ?? ''));
        $dir = dhsud_packet_dir($token);
        $filename = 'sig_' . $signRole . '.png';
        dhsud_write_file($dir, $filename, $png);
        $rel = 'dhsud_filings/' . $token . '/' . $filename;
        $name = trim((string) ($data['signer_name'] ?? ''));
        if ($name === '') {
            $name = dhsud_role_label($signRole);
        }
        $title = trim((string) ($data['signer_title'] ?? dhsud_role_label($signRole)));
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $stmt = $pdo->prepare(
            'INSERT INTO dhsud_packet_signatures (packet_id, role, user_id, signer_name, signer_title, file_path, ip_address)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), signer_name = VALUES(signer_name),
                signer_title = VALUES(signer_title), file_path = VALUES(file_path), signed_at = CURRENT_TIMESTAMP, ip_address = VALUES(ip_address)'
        );
        $stmt->execute([(int) $packet['id'], $signRole, $user_id, $name, $title, $rel, $ip]);
        dhsud_stamp_signatures_on_packet($token, $signRole);
        if (function_exists('dhsud_restamp_packet_pdfs')) {
            dhsud_restamp_packet_pdfs($pdo, $token);
        }
        dhsud_write_signature_page($token, dhsud_settings($pdo));
        $status = dhsud_refresh_packet_status($pdo, $packet);
        if (function_exists('log_action')) {
            log_action($pdo, $user_id, 'DHSUD_ESIGN', "E-signed {$packet['packet_type']} as {$signRole} (account role {$role})");
        }
        $auto = null;
        if ($status === 'ready') {
            $auto = dhsud_try_auto_send($pdo, $token, $user_id);
        }
        return [
            'status' => 'success',
            'message' => 'Signature saved for ' . dhsud_role_label($signRole) . '.',
            'data' => [
                'packet_status' => $status,
                'role' => $signRole,
                'auto_send' => $auto,
            ],
        ];
    } catch (InvalidArgumentException $e) {
        http_response_code(400);
        return ['status' => 'error', 'message' => $e->getMessage()];
    } catch (Throwable $e) {
        error_log('dhsud_sign_packet: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Could not save the signature.'];
    }
}

function dhsud_write_signature_page(string $token, array $settings): ?array
{
    $sigs = dhsud_signature_files($token);
    if ($sigs === []) {
        return null;
    }
    $lines = [
        'Officer digital signatures captured in the HOA system for this packet.',
        'An e-signature is the officer certification/attestation. It is not a notarization.',
    ];
    foreach ($sigs as $role => $_path) {
        $lines[] = dhsud_role_label($role) . ' has signed this packet.';
    }
    $pdf = dhsud_simple_pdf('Officer e-signatures', date('F j, Y'), $lines, [], [], $settings, $sigs);
    $meta = dhsud_load_meta($token);
    $ext = class_exists('TCPDF') ? 'pdf' : 'txt';
    $file = dhsud_write_file($meta['dir'], 'officer_esignatures.' . $ext, $pdf);
    $files = array_values(array_filter(
        $meta['files'] ?? [],
        static fn($f) => !str_starts_with((string) ($f['filename'] ?? ''), 'officer_esignatures.')
    ));
    $files[] = $file;
    $meta['files'] = $files;
    file_put_contents($meta['dir'] . '/packet.json', json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    return $file;
}

function dhsud_stamp_signatures_on_packet(string $token, string $justSignedRole): void
{
    try {
        $meta = dhsud_load_meta($token);
        $dir = $meta['dir'];
        $sigFile = $dir . '/sig_' . $justSignedRole . '.png';
        if (!is_file($sigFile)) {
            return;
        }
        $note = $dir . '/signatures.json';
        $map = is_file($note) ? (json_decode((string) file_get_contents($note), true) ?: []) : [];
        $map[$justSignedRole] = 'sig_' . $justSignedRole . '.png';
        file_put_contents($note, json_encode($map, JSON_UNESCAPED_SLASHES));
    } catch (Throwable $e) {
        error_log('dhsud_stamp_signatures_on_packet: ' . $e->getMessage());
    }
}

function dhsud_signature_files(string $token): array
{
    try {
        $dir = dhsud_packet_dir($token);
    } catch (Throwable $e) {
        return [];
    }
    $out = [];
    foreach (['secretary', 'president', 'treasurer', 'vp', 'auditor'] as $role) {
        $path = $dir . '/sig_' . $role . '.png';
        if (is_file($path)) {
            $out[$role] = $path;
        }
    }
    return $out;
}

function handle_dhsud_send_packet(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'You do not have permission to send this packet.'];
    }
    $token = (string) ($data['token'] ?? '');
    $forceDraft = !empty($data['save_draft']);
    return dhsud_deliver_packet($pdo, $token, $user_id, $forceDraft, is_array($data) ? $data : []);
}

function dhsud_try_auto_send(PDO $pdo, string $token, int $userId): ?array
{
    $settings = dhsud_settings($pdo);
    if (($settings['dhsud_auto_send_enabled'] ?? '0') !== '1') {
        return null;
    }
    $packet = dhsud_packet_by_token($pdo, $token);
    if (!$packet || (int) $packet['auto_send_ok'] !== 1 || (int) $packet['requires_notary'] === 1) {
        return null;
    }
    if (($packet['status'] ?? '') !== 'ready') {
        return null;
    }
    $result = dhsud_deliver_packet($pdo, $token, $userId, false, []);
    return $result;
}

function dhsud_deliver_packet(PDO $pdo, string $token, int $userId, bool $forceDraft, array $overrides): array
{
    try {
        $meta = dhsud_load_meta($token);
        $packet = dhsud_packet_by_token($pdo, $token);
        $item = dhsud_catalog_item((string) ($packet['packet_type'] ?? $meta['packet_type'] ?? ''));
        $settings = dhsud_settings($pdo);
        $to = trim((string) ($overrides['to'] ?? $packet['to_email'] ?? $settings['dhsud_to_email'] ?? DHSUD_DEFAULT_TO));
        $cc = trim((string) ($overrides['cc'] ?? $packet['cc_email'] ?? $settings['dhsud_cc_email'] ?? ''));
        $subject = trim((string) ($overrides['subject'] ?? $packet['subject'] ?? ''));
        $body = (string) ($overrides['body'] ?? $packet['body_text'] ?? '');
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Destination email is invalid.'];
        }
        $include = $overrides['include'] ?? array_column($meta['files'] ?? [], 'filename');
        $docIds = $overrides['document_ids'] ?? [];
        if ($docIds === [] && $item) {
            $matched = dhsud_matched_documents($pdo, (int) ($meta['fiscal_year'] ?? date('Y')));
            foreach ($item['upload_slots'] as $slot) {
                if (isset($matched[$slot['slot']]['id'])) {
                    $docIds[] = (int) $matched[$slot['slot']]['id'];
                }
            }
        }
        $attachments = dhsud_collect_attachments($pdo, $meta, ['include' => $include, 'document_ids' => $docIds]);
        if ($attachments === []) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'No attachments to send.'];
        }

        if (($packet['status'] ?? '') === 'sent' && !$forceDraft) {
            return [
                'status' => 'success',
                'never_sends' => false,
                'message' => 'This packet was already emailed to DHSUD.',
                'data' => ['mode' => 'sent', 'to' => $to, 'attachments' => array_column($attachments, 'filename')],
            ];
        }
        $requiresNotary = !empty($item['requires_notary']);
        $progress = $item
            ? dhsud_signatures_on_packet($pdo, $packet, $item['signers'])
            : ['missing' => ['unsigned']];
        $catalogOk = $item && !empty($item['auto_send_ok']) && !$requiresNotary;
        $wantSend = !$forceDraft && $catalogOk && ($progress['missing'] ?? []) === [];

        if ($wantSend) {
            dhsud_smtp_send($settings, $to, $cc, $subject, $body, $attachments);
            if ($packet) {
                $pdo->prepare('UPDATE dhsud_packets SET status = ?, sent_at = NOW(), to_email = ?, cc_email = ?, subject = ?, body_text = ? WHERE id = ?')
                    ->execute(['sent', $to, $cc, $subject, $body, (int) $packet['id']]);
            }
            dhsud_log_history($pdo, $userId, (string) ($meta['packet_type'] ?? ''), (int) ($meta['fiscal_year'] ?? 0), $to, $cc, $subject, $attachments, 'sent', '');
            if (function_exists('log_action')) {
                log_action($pdo, $userId, 'DHSUD_SENT', "Sent {$meta['packet_type']} packet to {$to}");
            }
            return [
                'status' => 'success',
                'never_sends' => false,
                'message' => 'Email sent to ' . $to . '. It did not need notarization, and required officer e-signs were complete.',
                'data' => ['mode' => 'sent', 'to' => $to, 'attachments' => array_column($attachments, 'filename')],
            ];
        }

        if ($requiresNotary && !$forceDraft) {
            $forceDraft = true;
        }
        $raw = dhsud_build_mime($settings, $to, $cc, $subject, $body, $attachments);
        $emlName = 'dhsud_draft_' . date('Ymd_His') . '.eml';
        $emlMeta = dhsud_write_file($meta['dir'], $emlName, $raw);
        $folder = '';
        $mode = 'eml';
        $imapError = '';
        $host = ''; // v1: no IMAP - .eml download only
        $imapSkip = dhsud_imap_host($settings); // preserved for future
        if ($host !== '' && ($settings['smtp_user'] ?? '') !== '' && ($settings['smtp_pass'] ?? '') !== '') {
            try {
                $imap = dhsud_imap_append_draft($host, (int) (($settings['imap_port'] ?? '') !== '' ? $settings['imap_port'] : 993), (string) $settings['smtp_user'], (string) $settings['smtp_pass'], $raw);
                $folder = $imap['folder'];
                $mode = 'mailbox_draft';
            } catch (Throwable $e) {
                $imapError = $e->getMessage();
            }
        }
        $why = $requiresNotary
            ? 'This packet includes documents the IRR requires to be notarized (GIS and/or election minutes). A mailbox draft was saved so you can notarize, then send.'
            : (($progress['missing'] ?? []) !== []
                ? 'Required officer e-signs are still missing. Draft saved for review.'
                : 'Draft saved for review.');
        if ($packet) {
            $status = $requiresNotary ? 'blocked_notary' : ((($progress['missing'] ?? []) !== []) ? 'awaiting_signatures' : 'draft_saved');
            $pdo->prepare('UPDATE dhsud_packets SET status = ?, to_email = ?, cc_email = ?, subject = ?, body_text = ? WHERE id = ?')
                ->execute([$status, $to, $cc, $subject, $body, (int) $packet['id']]);
        }
        dhsud_log_history($pdo, $userId, (string) ($meta['packet_type'] ?? ''), (int) ($meta['fiscal_year'] ?? 0), $to, $cc, $subject, $attachments, $mode === 'mailbox_draft' ? 'draft_saved' : 'eml_downloaded', $folder);
        return [
            'status' => 'success',
            'never_sends' => true,
            'message' => $why,
            'data' => [
                'mode' => $mode,
                'folder' => $folder,
                'imap_error' => $imapError,
                'to' => $to,
                'eml_file' => $emlMeta['filename'],
                'token' => $token,
                'requires_notary' => $requiresNotary,
                'missing_signers' => $progress['missing'] ?? [],
            ],
        ];
    } catch (Throwable $e) {
        error_log('dhsud_deliver_packet: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => $e->getMessage()];
    }
}

function dhsud_smtp_send(array $settings, string $to, string $cc, string $subject, string $body, array $attachments): void
{
    if (!dhsud_phpmailer_available()) {
        throw new RuntimeException('PHPMailer is not installed.');
    }
    $host = (string) ($settings['smtp_host'] ?? '');
    $user = (string) ($settings['smtp_user'] ?? '');
    $pass = (string) ($settings['smtp_pass'] ?? '');
    if ($host === '' || $user === '' || $pass === '') {
        throw new RuntimeException('SMTP is not configured. Save a draft instead, or set email settings.');
    }
    $mail = new PHPMailer\PHPMailer\PHPMailer(true);
    $mail->CharSet = 'UTF-8';
    $mail->isSMTP();
    $mail->Host = $host;
    $mail->SMTPAuth = true;
    $mail->Username = $user;
    $mail->Password = $pass;
    $mail->SMTPSecure = (string) ($settings['smtp_secure'] ?? 'tls');
    $mail->Port = (int) ($settings['smtp_port'] ?? 587);
    $mail->setFrom($user, (string) ($settings['company_name'] ?? 'HOA Secretary'));
    $mail->addAddress($to);
    if ($cc !== '' && filter_var($cc, FILTER_VALIDATE_EMAIL)) {
        $mail->addCC($cc);
    }
    $mail->Subject = $subject;
    $mail->Body = $body;
    $mail->isHTML(false);
    foreach ($attachments as $att) {
        $mail->addAttachment($att['path'], $att['filename']);
    }
    $mail->send();
}

function run_dhsud_compliance_cron(PDO $pdo): array
{
    $year = (int) date('Y');
    $settings = dhsud_settings($pdo);
    $status = dhsud_compliance_status($pdo, $year);
    $actions = [];
    foreach ($status['items'] as $item) {
        if (!empty($item['is_internal']) || empty($item['packet_type'])) {
            continue;
        }
        if (($item['due']['state'] ?? '') !== 'due' && ($item['due']['state'] ?? '') !== 'overdue') {
            continue;
        }
        $packet = $item['packet'];
        if (!$packet) {
            $built = dhsud_build_packet($pdo, (string) $item['packet_type'], $year);
            dhsud_upsert_packet($pdo, $built, 0);
            $actions[] = 'Prepared ' . $item['packet_type'] . ' packet for FY ' . $year . ' (awaiting e-sign; not sent).';
            continue;
        }
        if (!empty($item['can_auto_send']) && ($packet['status'] ?? '') === 'ready') {
            $send = dhsud_try_auto_send($pdo, (string) $packet['token'], 0);
            if (($send['status'] ?? '') === 'success' && ($send['data']['mode'] ?? '') === 'sent') {
                $actions[] = 'Auto-sent master list to DHSUD.';
            }
        }
    }
    if (($settings['dhsud_auto_send_enabled'] ?? '0') !== '1') {
        $actions[] = 'Auto-send to DHSUD is off. Packets stay in draft until an officer sends a non-notarized packet or saves a draft.';
    }
    return ['year' => $year, 'actions' => $actions];
}
