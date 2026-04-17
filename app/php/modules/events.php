<?php
declare(strict_types=1);

/**
 * Events module.
 *
 * Community event CRUD, RSVPs, and attendance sheet generation.
 */

/**
 * Get all events (non-recurrence children) with RSVP counts.
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_events(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $stmt = $pdo->query(
        "SELECT e.*, u.first_name, u.last_name,
                (SELECT COUNT(*) FROM event_rsvps WHERE event_id = e.id) AS rsvp_count
         FROM events e
         LEFT JOIN users u ON e.created_by = u.id
         WHERE e.recurrence_parent_id IS NULL
         ORDER BY e.event_date ASC"
    );
    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

/**
 * Save (insert/update) an event.
 *
 * @return array{status: string, message: string, id?: int}
 */
function handle_save_event(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = $data['id'] ?? null;
    $params = [
        ':title'       => $data['title'] ?? '',
        ':description' => $data['description'] ?? null,
        ':event_date'  => $data['event_date'] ?? date('Y-m-d'),
        ':event_time'  => $data['event_time'] ?? null,
        ':location'    => $data['location'] ?? null,
        ':category'    => $data['category'] ?? 'general',
        ':status'      => $data['status'] ?? 'upcoming',
    ];

    if ($id) {
        $params[':id'] = (int)$id;
        $sql = "UPDATE events SET title=:title, description=:description, event_date=:event_date,
                event_time=:event_time, location=:location, category=:category, status=:status
                WHERE id=:id";
        $pdo->prepare($sql)->execute($params);
        log_action($pdo, $user_id, 'EVENT_UPDATE', "Updated event: {$data['title']}");
        $eventId = (int)$id;
    } else {
        $params[':created_by'] = $user_id;
        $sql = "INSERT INTO events (title, description, event_date, event_time, location, category, status, created_by)
                VALUES (:title, :description, :event_date, :event_time, :location, :category, :status, :created_by)";
        $pdo->prepare($sql)->execute($params);
        $eventId = (int)$pdo->lastInsertId();
        log_action($pdo, $user_id, 'EVENT_CREATE', "Created event: {$data['title']}");
    }

    return ['status' => 'success', 'message' => 'Event saved.', 'id' => $eventId];
}

/**
 * Delete an event.
 *
 * @return array{status: string, message: string}
 */
function handle_delete_event(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($data['id'] ?? 0);
    $pdo->prepare("DELETE FROM events WHERE id = ?")->execute([$id]);
    log_action($pdo, $user_id, 'EVENT_DELETE', "Deleted event ID: {$id}");
    return ['status' => 'success', 'message' => 'Event deleted.'];
}

/**
 * Get RSVPs for an event.
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_event_rsvps(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $eventId = (int)($_GET['event_id'] ?? $data['event_id'] ?? 0);
    if (!$eventId) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Event ID required.'];
    }

    $stmt = $pdo->prepare(
        "SELECT r.*, CONCAT(o.first_name, ' ', o.last_name) AS owner_name,
                CONCAT('Blk ', p.block, ' Lot ', p.lot) AS property_label
         FROM event_rsvps r
         LEFT JOIN owners o ON r.owner_id = o.id
         LEFT JOIN properties p ON r.property_id = p.id
         WHERE r.event_id = ?
         ORDER BY r.created_at ASC"
    );
    $stmt->execute([$eventId]);

    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

/**
 * Print attendance sheet PDF.
 *
 * This handler generates a TCPDF attendance sheet and streams it directly.
 * Supports prefilled (from property data) and blank modes.
 *
 * @return array{status: string, message: string}
 */
function handle_print_attendance_sheet(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!class_exists('TCPDF')) {
        http_response_code(500);
        echo 'TCPDF library not found.';
        exit;
    }

    $settings = get_all_settings($pdo);

    $sheetType       = $_GET['sheet_type'] ?? 'prefilled';
    $attTitle        = $_GET['title'] ?? 'Attendance Sheet';
    $attDate         = $_GET['date'] ?? '';
    $attTime         = $_GET['time'] ?? '';
    $attVenue        = $_GET['venue'] ?? '';
    $orientation     = in_array($_GET['orientation'] ?? '', ['P', 'L']) ? $_GET['orientation'] : 'P';
    $eventId         = (int)($_GET['event_id'] ?? 0);
    $blankRows       = max(10, min(500, (int)($_GET['blank_rows'] ?? 50)));
    $standingFilter  = $_GET['standing_filter'] ?? 'all';
    $snapshotDate    = $_GET['snapshot_date'] ?? '';
    $usePasalo       = ($_GET['use_pasalo'] ?? '1') === '1';
    $columnsCsv      = $_GET['columns'] ?? 'blocklot,name,signature';
    $columns         = array_filter(explode(',', $columnsCsv));
    if (empty($columns) && $sheetType === 'prefilled') {
        $columns = ['blocklot', 'name', 'signature'];
    }

    // Use event details if ID provided
    if ($eventId) {
        $ev = $pdo->prepare("SELECT title, event_date, event_time, location FROM events WHERE id = ?");
        $ev->execute([$eventId]);
        $event = $ev->fetch(PDO::FETCH_ASSOC);
        if ($event) {
            if (empty($attTitle) || $attTitle === 'Attendance Sheet') {
                $attTitle = $event['title'];
            }
            if (empty($attDate)) {
                $attDate = $event['event_date'];
            }
            if (empty($attTime)) {
                $attTime = $event['event_time'] ?? '';
            }
            if (empty($attVenue)) {
                $attVenue = $event['location'] ?? '';
            }
        }
    }

    // Fetch rows for pre-filled mode
    $attRows = [];
    if ($sheetType === 'prefilled') {
        if ($standingFilter !== 'all' && !empty($snapshotDate) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $snapshotDate)) {
            $standingData = calculate_standing_as_of($pdo, $snapshotDate);
            foreach ($standingData as $sr) {
                if ($sr['standing'] === $standingFilter) {
                    $parts = explode(',', $sr['owner_name'], 2);
                    $attRows[] = [
                        'block'            => $sr['block'],
                        'lot'              => $sr['lot'],
                        'first_name'       => trim($parts[1] ?? ''),
                        'last_name'        => trim($parts[0] ?? ''),
                        'is_pasalo'        => 0,
                        'assumed_by_name'  => null,
                    ];
                }
            }
        } else {
            $stmt = $pdo->query(
                "SELECT p.id, p.block, p.lot, o.first_name, o.last_name, p.is_pasalo, p.assumed_by_name
                 FROM properties p
                 LEFT JOIN owners o ON p.owner_id = o.id
                 WHERE p.buyers_acceptance_date IS NOT NULL
                   AND p.buyers_acceptance_date > '1970-01-01'
                   AND (p.model IS NULL OR p.model NOT LIKE '%CONSOLIDATED%')
                   AND p.consolidated_with_id IS NULL
                 ORDER BY CAST(p.block AS UNSIGNED), CAST(p.lot AS UNSIGNED)"
            );
            $attRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    }

    // Build PDF
    $pdf = new \TCPDF($orientation, 'mm', 'LETTER', true, 'UTF-8', false);
    $pdf->SetCreator('HOA Management System');
    $pdf->SetAuthor($settings['company_name'] ?? 'HOA');
    $pdf->SetTitle(htmlspecialchars($attTitle));
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->SetAutoPageBreak(true, 15);

    $pw       = $orientation === 'L' ? 279.4 : 215.9;
    $marginLR = 12;
    $usable   = $pw - ($marginLR * 2);
    $rowH     = 9;

    // Column definitions
    $colDefs = [['label' => '#', 'width' => 10, 'align' => 'C']];
    $fixedW  = 10;

    if ($sheetType === 'blank') {
        $colDefs[] = ['label' => 'NAME',      'width' => 0,  'align' => 'L'];
        $colDefs[] = ['label' => 'BLK / LOT', 'width' => 28, 'align' => 'C'];
        $colDefs[] = ['label' => 'SIGNATURE', 'width' => 50, 'align' => 'C'];
        $colDefs[1]['width'] = $usable - 10 - 28 - 50;
    } else {
        $flexCols = [];
        foreach ($columns as $c) {
            switch ($c) {
                case 'blocklot':  $colDefs[] = ['label' => 'BLK / LOT', 'width' => 28, 'align' => 'C']; $fixedW += 28; break;
                case 'name':      $colDefs[] = ['label' => 'HOMEOWNER NAME', 'width' => 0, 'align' => 'L']; $flexCols[] = count($colDefs) - 1; break;
                case 'signature': $colDefs[] = ['label' => 'SIGNATURE', 'width' => 0, 'align' => 'C']; $flexCols[] = count($colDefs) - 1; break;
                case 'timein':    $colDefs[] = ['label' => 'TIME IN', 'width' => 22, 'align' => 'C']; $fixedW += 22; break;
                case 'voting':    $colDefs[] = ['label' => 'VOTE / POLL', 'width' => 0, 'align' => 'C']; $flexCols[] = count($colDefs) - 1; break;
                case 'remarks':   $colDefs[] = ['label' => 'REMARKS', 'width' => 0, 'align' => 'L']; $flexCols[] = count($colDefs) - 1; break;
            }
        }
        $remaining = $usable - $fixedW;
        if (count($flexCols) > 0) {
            $each = $remaining / count($flexCols);
            foreach ($flexCols as $fi) {
                $colDefs[$fi]['width'] = $each;
            }
        }
    }

    // Renderers
    $renderHeader = function () use ($pdf, $settings, $attTitle, $attDate, $attTime, $attVenue) {
        $pdf->SetY(12);
        $pdf->SetFont('helvetica', 'B', 14);
        $pdf->Cell(0, 6, strtoupper($settings['company_name'] ?? 'Homeowners Association'), 0, 1, 'C');
        $pdf->SetFont('helvetica', '', 9);
        $pdf->Cell(0, 4, $settings['hoa_address'] ?? '', 0, 1, 'C');
        $pdf->Ln(2);
        $pdf->SetFont('helvetica', 'B', 13);
        $pdf->Cell(0, 6, strtoupper(htmlspecialchars($attTitle)), 0, 1, 'C');
        $meta = [];
        if (!empty($attDate)) {
            $meta[] = date('F j, Y', strtotime($attDate));
        }
        if (!empty($attTime)) {
            $meta[] = htmlspecialchars($attTime);
        }
        if (!empty($attVenue)) {
            $meta[] = htmlspecialchars($attVenue);
        }
        if ($meta) {
            $pdf->SetFont('helvetica', '', 9);
            $pdf->Cell(0, 4, implode('  |  ', $meta), 0, 1, 'C');
        }
        $pdf->Ln(3);
    };

    $renderTableHeader = function () use ($pdf, $colDefs, $rowH) {
        $pdf->SetFont('helvetica', 'B', 8);
        $pdf->SetFillColor(230, 230, 230);
        foreach ($colDefs as $i => $cd) {
            $nl = ($i === count($colDefs) - 1) ? 1 : 0;
            $pdf->Cell($cd['width'], $rowH, $cd['label'], 1, $nl, 'C', true);
        }
    };

    $pdf->SetMargins($marginLR, 8, $marginLR);
    $pdf->AddPage($orientation, 'LETTER');
    $renderHeader();
    $renderTableHeader();
    $pdf->SetFont('helvetica', '', 8);

    if ($sheetType === 'blank') {
        for ($n = 1; $n <= $blankRows; $n++) {
            if ($pdf->GetY() + $rowH > $pdf->getPageHeight() - 15) {
                $pdf->AddPage($orientation, 'LETTER');
                $renderHeader();
                $renderTableHeader();
                $pdf->SetFont('helvetica', '', 8);
            }
            foreach ($colDefs as $i => $cd) {
                $nl = ($i === count($colDefs) - 1) ? 1 : 0;
                $pdf->Cell($cd['width'], $rowH, ($i === 0) ? (string)$n : '', 1, $nl, $cd['align']);
            }
        }
    } else {
        $n = 0;
        foreach ($attRows as $row) {
            if ($pdf->GetY() + $rowH > $pdf->getPageHeight() - 15) {
                $pdf->AddPage($orientation, 'LETTER');
                $renderHeader();
                $renderTableHeader();
                $pdf->SetFont('helvetica', '', 8);
            }
            $n++;
            $displayName = ($usePasalo && !empty($row['is_pasalo']) && !empty($row['assumed_by_name']))
                ? $row['assumed_by_name'] . ' *'
                : trim(($row['last_name'] ?? '') . ', ' . ($row['first_name'] ?? ''));
            $blkLot = 'Blk ' . $row['block'] . ' Lot ' . $row['lot'];

            foreach ($colDefs as $i => $cd) {
                $nl = ($i === count($colDefs) - 1) ? 1 : 0;
                $val = '';
                switch ($cd['label']) {
                    case '#':               $val = (string)$n; break;
                    case 'BLK / LOT':       $val = $blkLot; break;
                    case 'HOMEOWNER NAME':  $val = $displayName; break;
                }
                $pdf->Cell($cd['width'], $rowH, $val, 1, $nl, $cd['align']);
            }
        }
    }

    // Page numbers
    $total = $pdf->getNumPages();
    for ($i = 1; $i <= $total; $i++) {
        $pdf->setPage($i);
        $pdf->SetFont('helvetica', 'I', 8);
        $pdf->SetXY($marginLR, $pdf->getPageHeight() - 12);
        $pdf->Cell(0, 8, "Page {$i} of {$total}", 0, 0, 'C');
    }

    $titleSlug = preg_replace('/[^A-Za-z0-9]+/', '_', $attTitle);
    $pdf->Output('Attendance_' . $titleSlug . '_' . date('Ymd') . '.pdf', 'I');
    exit;
}
