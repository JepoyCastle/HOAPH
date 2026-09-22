<?php
declare(strict_types=1);

/**
 * Bookings module.
 *
 * Amenity/facility booking CRUD with recurring support and email notifications.
 */

/**
 * Get bookings for a specific amenity and date range.
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_bookings(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $amenity = $_GET['amenity'] ?? 'clubhouse';
    $start   = $_GET['start'] ?? date('Y-m-01');
    $end     = $_GET['end'] ?? date('Y-m-t');

    // Validate date formats
    if (!preg_match('/^\d{4}-\d{2}-\d{2}/', $start)) {
        $start = date('Y-m-01');
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}/', $end)) {
        $end = date('Y-m-t');
    }

    // Sanitize amenity against allowed values
    $amenity = preg_replace('/[^a-zA-Z0-9_]/', '', $amenity);

    $sql = "SELECT b.id, b.start_time, b.end_time, b.amenity, b.title, b.remarks, b.status,
                b.payment_amount, b.is_recurring, b.recurring_pattern,
                CONCAT('Blk ', p.block, ' Lot ', p.lot) AS property_label,
                o.first_name, o.last_name
         FROM bookings b
         JOIN properties p ON b.property_id = p.id
         LEFT JOIN owners o ON p.owner_id = o.id
         WHERE b.amenity = ? AND b.start_time BETWEEN ? AND ? AND b.status = 'confirmed'";
    $params = [$amenity, $start, $end];

    // Homeowner scoping: non-staff roles see only their own bookings
    if (!in_array($role, ['superadmin', 'admin', 'staff'], true) && !$granted) {
        $sql .= ' AND b.user_id = ?';
        $params[] = $user_id;
    }

    $sql .= ' ORDER BY b.start_time ASC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

/**
 * Save a booking (supports single and recurring).
 *
 * @return array{status: string, message: string, bookings_created?: int, conflicts_skipped?: int, email_sent?: bool}
 */
function handle_save_booking(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $propertyId    = (int)($data['property_id'] ?? 0);
    $amenity       = $data['amenity'] ?? '';
    $startTime     = $data['start_time'] ?? '';
    $endTime       = $data['end_time'] ?? '';
    $title         = $data['title'] ?? null;
    $remarks       = $data['remarks'] ?? null;
    $paymentAmount = $data['payment_amount'] ?? 0;
    $isRecurring   = (int)($data['is_recurring'] ?? 0);
    $sendEmail     = (int)($data['send_email'] ?? 0);

    if (!$propertyId || !$amenity || !$startTime || !$endTime) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Property, amenity, start and end time are required.'];
    }

    // ─── M3: Standing & prior-fee gate ──────────────────────────────────────
    // Block bookings when the host property is delinquent (per
    // mod_good_standing_max_arrears_months) OR has unpaid prior booking fees
    // exceeding the deposit_paid amount. Admins/staff bypass.
    $bypassStanding = in_array($role, ['superadmin', 'admin', 'staff'], true);
    $standingEnforced = get_setting($pdo, 'mod_bookings_require_good_standing') !== '0'; // default ON
    if (!$bypassStanding && $standingEnforced) {
        $threshold = (int)(get_setting($pdo, 'mod_good_standing_max_arrears_months') ?: 0);
        if ($threshold <= 0) {
            $threshold = (int)(get_setting($pdo, 'delinquency_unpaid_months_threshold') ?: 4);
        }
        // Delinquency month count must count only unpaid 'dues' rows, matching the
        // canonical calculate_standing_as_of() in database.php (penalties/fines add
        // to balance but are NOT months). Counting them inflated unpaid_months and
        // falsely blocked properties current on dues.
        $arrChk = $pdo->prepare(
            "SELECT COUNT(CASE WHEN type = 'dues' THEN 1 END) AS unpaid_months,
                    COALESCE(SUM(amount), 0) AS balance
               FROM arrears
              WHERE property_id = ?
                AND status = 'unpaid'
                AND type IN ('dues','penalty','fine')"
        );
        $arrChk->execute([$propertyId]);
        $arrRow = $arrChk->fetch(PDO::FETCH_ASSOC) ?: [];
        if ((int)($arrRow['unpaid_months'] ?? 0) >= $threshold
            && bccomp((string)($arrRow['balance'] ?? '0'), '0.01', 2) >= 0) {
            http_response_code(403);
            return [
                'status'  => 'error',
                'message' => 'This property is delinquent. Settle outstanding HOA arrears before booking facilities.',
            ];
        }

        // Unpaid prior booking fees: bookings with payment_amount > 0
        // that are confirmed/used but not marked paid.
        try {
            $hasPaidCol = (bool)$pdo->query(
                "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings'
                    AND COLUMN_NAME = 'payment_status' LIMIT 1"
            )->fetchColumn();
        } catch (\Throwable $e) {
            $hasPaidCol = false;
        }
        if ($hasPaidCol) {
            $feeChk = $pdo->prepare(
                "SELECT COUNT(*) FROM bookings
                  WHERE property_id = ?
                    AND payment_amount > 0
                    AND status IN ('confirmed','completed','used')
                    AND (payment_status IS NULL OR payment_status <> 'paid')"
            );
            $feeChk->execute([$propertyId]);
            if ((int)$feeChk->fetchColumn() > 0) {
                http_response_code(403);
                return [
                    'status'  => 'error',
                    'message' => 'Settle unpaid fees from previous bookings before reserving another facility.',
                ];
            }
        }
    }

    // ─── Behavior settings (mod_bookings_*) ───────────────────────────────
    $maxAdvanceDays   = (int)(get_setting($pdo, 'mod_bookings_advance_days') ?: 60);
    $allowSameDay     = get_setting($pdo, 'mod_bookings_allow_same_day') !== '0';
    $autoApprove      = get_setting($pdo, 'mod_bookings_auto_approve') !== '0';
    $maxDurationHours = (int)(get_setting($pdo, 'mod_bookings_max_duration_hours') ?: 8);
    $minAdvanceHours  = (int)(get_setting($pdo, 'mod_bookings_min_advance_hours') ?: 0);

    $startTs = strtotime((string)$startTime);
    $endTs   = strtotime((string)$endTime);
    $nowTs   = time();
    if ($startTs && $endTs) {
        if (!$allowSameDay && date('Y-m-d', $startTs) === date('Y-m-d', $nowTs)) {
            http_response_code(400);
            return ['status' => 'error', 'message' => 'Same-day bookings are disabled. Please book at least one day in advance.'];
        }
        if ($maxAdvanceDays > 0) {
            $cap = strtotime("+{$maxAdvanceDays} days");
            if ($startTs > $cap) {
                http_response_code(400);
                return ['status' => 'error', 'message' => "Bookings can only be made up to {$maxAdvanceDays} days in advance."];
            }
        }
        if ($minAdvanceHours > 0 && ($startTs - $nowTs) < ($minAdvanceHours * 3600)) {
            http_response_code(400);
            return ['status' => 'error', 'message' => "Bookings require at least {$minAdvanceHours} hours advance notice."];
        }
        if ($maxDurationHours > 0 && ($endTs - $startTs) > ($maxDurationHours * 3600)) {
            http_response_code(400);
            return ['status' => 'error', 'message' => "Booking duration cannot exceed {$maxDurationHours} hours."];
        }
    }
    $bookingStatus = $autoApprove ? 'confirmed' : 'pending';

    $bookingsCreated  = 0;
    $conflictsSkipped = 0;
    $parentBookingId  = null;

    // Conflict-check + create helper
    $createBooking = function (string $start, string $end, ?int $parentId = null) use (
        $pdo, $propertyId, $user_id, $amenity, $title, $remarks,
        $paymentAmount, $bookingStatus, &$conflictsSkipped, &$bookingsCreated
    ): ?int {
        // H9: a named lock serializes check+insert per amenity, closing the
        // TOCTOU race that let two concurrent requests double-book one slot.
        $lockName = 'hoa_booking_' . substr(md5((string)$amenity), 0, 24);
        $pdo->prepare("SELECT GET_LOCK(?, 5)")->execute([$lockName]);
        try {
            $check = $pdo->prepare(
                "SELECT id FROM bookings WHERE amenity = ? AND status = 'confirmed'
                 AND (? < end_time AND ? > start_time)"
            );
            $check->execute([$amenity, $start, $end]);
            if ($check->fetch()) {
                $conflictsSkipped++;
                return null;
            }

            $pdo->prepare(
                "INSERT INTO bookings (property_id, user_id, amenity, title, remarks, payment_amount,
                 start_time, end_time, parent_booking_id, is_recurring, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            )->execute([
                $propertyId, $user_id, $amenity, $title, $remarks, $paymentAmount,
                $start, $end, $parentId, $parentId !== null ? 1 : 0, $bookingStatus,
            ]);
            $bookingsCreated++;
            return (int)$pdo->lastInsertId();
        } finally {
            $pdo->prepare("SELECT RELEASE_LOCK(?)")->execute([$lockName]);
        }
    };

    // Recurring booking logic
    if ($isRecurring && !empty($data['recurring_pattern']) && !empty($data['recurring_end_date'])) {
        $pattern = $data['recurring_pattern'];
        $endDate = $data['recurring_end_date'];

        $parentBookingId = $createBooking($startTime, $endTime);
        if ($parentBookingId) {
            $pdo->prepare("UPDATE bookings SET is_recurring = 1, recurring_pattern = ?, recurring_end_date = ? WHERE id = ?")
                ->execute([$pattern, $endDate, $parentBookingId]);

            $intervalMap = ['daily' => 'P1D', 'weekly' => 'P7D', 'monthly' => 'P1M'];
            if (isset($intervalMap[$pattern])) {
                $curStart    = new \DateTime($startTime);
                $curEnd      = new \DateTime($endTime);
                $recurEnd    = new \DateTime($endDate . ' 23:59:59');
                $interval    = new \DateInterval($intervalMap[$pattern]);

                while ($bookingsCreated < 100) {
                    $curStart->add($interval);
                    $curEnd->add($interval);
                    if ($curStart > $recurEnd) {
                        break;
                    }
                    $createBooking($curStart->format('Y-m-d H:i:s'), $curEnd->format('Y-m-d H:i:s'), $parentBookingId);
                }
            }
        }
    } else {
        $parentBookingId = $createBooking($startTime, $endTime);
    }

    if ($bookingsCreated === 0) {
        http_response_code(409);
        return ['status' => 'error', 'message' => 'The selected time slot is already booked. Please choose another time.'];
    }

    log_action($pdo, $user_id, 'BOOKING_CREATE',
        "Created {$bookingsCreated} booking(s) for {$amenity}" . ($isRecurring ? ' (recurring)' : ''));

    // Email confirmation
    $emailSent = false;
    if ($sendEmail && $parentBookingId) {
        $prop = $pdo->prepare(
            "SELECT p.block, p.lot, o.first_name, o.last_name, o.email
             FROM properties p LEFT JOIN owners o ON p.owner_id = o.id WHERE p.id = ?"
        );
        $prop->execute([$propertyId]);
        $propData = $prop->fetch(PDO::FETCH_ASSOC);

        if ($propData && !empty($propData['email'])) {
            $facilityName = ucwords(str_replace('_', ' ', $amenity));
            $body = "<h2>Facility Booking Confirmation</h2>
                <p>Dear {$propData['first_name']} {$propData['last_name']},</p>
                <p>Your booking has been confirmed:</p>
                <ul>
                    <li><strong>Property:</strong> Blk {$propData['block']} Lot {$propData['lot']}</li>
                    <li><strong>Facility:</strong> {$facilityName}</li>
                    <li><strong>Start:</strong> " . date('F j, Y g:i A', strtotime($startTime)) . "</li>
                    <li><strong>End:</strong> " . date('F j, Y g:i A', strtotime($endTime)) . "</li>
                </ul>";

            try {
                $sent = send_notification_email($pdo, "Booking Confirmation - {$facilityName}", $body, [
                    'email' => $propData['email'],
                    'name' => trim(($propData['first_name'] ?? '') . ' ' . ($propData['last_name'] ?? '')),
                    'property_id' => (int)$propertyId,
                ]);
                if ($sent) {
                    $pdo->prepare("UPDATE bookings SET email_sent = 1, email_sent_at = NOW() WHERE id = ? OR parent_booking_id = ?")
                        ->execute([$parentBookingId, $parentBookingId]);
                    $emailSent = true;
                }
            } catch (\Exception $e) {
                error_log('Booking email failed: ' . $e->getMessage());
            }
        }
    }

    return [
        'status'            => 'success',
        'message'           => 'Booking saved successfully.',
        'bookings_created'  => $bookingsCreated,
        'conflicts_skipped' => $conflictsSkipped,
        'email_sent'        => $emailSent,
    ];
}

/**
 * Delete a booking.
 *
 * @return array{status: string, message: string}
 */
function handle_delete_booking(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($data['id'] ?? 0);
    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Booking ID required.'];
    }

    // Non-admin: can only delete own bookings
    if (!in_array($role, ['superadmin', 'admin'], true) && !$granted) {
        $chk = $pdo->prepare("SELECT user_id FROM bookings WHERE id = ?");
        $chk->execute([$id]);
        $booking = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$booking) {
            http_response_code(404);
            return ['status' => 'error', 'message' => 'Booking not found.'];
        }
        if ((int)$booking['user_id'] !== $user_id) {
            http_response_code(403);
            return ['status' => 'error', 'message' => 'Permission denied.'];
        }
    }

    // Also remove recurring child occurrences that reference this parent, so
    // deleting a recurring parent does not orphan confirmed children that keep
    // blocking their weekly slots (no ON DELETE CASCADE exists on parent_booking_id).
    $pdo->prepare("DELETE FROM bookings WHERE id = ? OR parent_booking_id = ?")->execute([$id, $id]);
    log_action($pdo, $user_id, 'BOOKING_DELETE', "Deleted booking ID: {$id}");
    return ['status' => 'success', 'message' => 'Booking deleted successfully.'];
}

/**
 * Cancel a booking (soft-cancel via status change).
 *
 * @return array{status: string, message: string}
 */
function handle_cancel_booking(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $id = (int)($data['id'] ?? 0);
    if (!$id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Booking ID required.'];
    }

    // Non-admin: can only cancel own bookings
    if (!in_array($role, ['superadmin', 'admin'], true) && !$granted) {
        $chk = $pdo->prepare("SELECT user_id FROM bookings WHERE id = ?");
        $chk->execute([$id]);
        $booking = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$booking) {
            http_response_code(404);
            return ['status' => 'error', 'message' => 'Booking not found.'];
        }
        if ((int)$booking['user_id'] !== $user_id) {
            http_response_code(403);
            return ['status' => 'error', 'message' => 'Permission denied.'];
        }
    }

    $pdo->prepare("UPDATE bookings SET status = 'cancelled' WHERE id = ?")->execute([$id]);
    log_action($pdo, $user_id, 'BOOKING_CANCEL', "Cancelled booking ID: {$id}");
    return ['status' => 'success', 'message' => 'Booking cancelled successfully.'];
}

/**
 * Get comprehensive booking statistics for dashboard.
 *
 * @return array{status: string, data: array}
 */
function handle_get_booking_statistics(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!$granted && !in_array($role, ['superadmin', 'admin', 'staff'], true)) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Insufficient permissions for booking statistics.'];
    }

    $stats = [];

    $stats['total_bookings']         = (int)$pdo->query("SELECT COUNT(*) FROM bookings")->fetchColumn();
    $stats['active_bookings']        = (int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE status = 'confirmed' AND start_time >= NOW()")->fetchColumn();
    $stats['current_month_bookings'] = (int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE start_time >= DATE_FORMAT(CURRENT_DATE(), '%Y-%m-01') AND start_time < DATE_FORMAT(CURRENT_DATE(), '%Y-%m-01') + INTERVAL 1 MONTH")->fetchColumn();

    $popular = $pdo->query("SELECT amenity, COUNT(*) AS count FROM bookings GROUP BY amenity ORDER BY count DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $stats['most_popular_facility'] = $popular ? ucwords(str_replace('_', ' ', $popular['amenity'])) : 'N/A';
    $stats['most_popular_count']    = $popular ? (int)$popular['count'] : 0;

    $stats['facility_breakdown'] = $pdo->query("SELECT amenity, COUNT(*) AS count FROM bookings GROUP BY amenity")->fetchAll(PDO::FETCH_ASSOC);

    $stats['monthly_trend'] = $pdo->query(
        "SELECT DATE_FORMAT(start_time, '%Y-%m') AS month,
                DATE_FORMAT(start_time, '%b') AS month_name,
                YEAR(start_time) AS year, COUNT(*) AS count
         FROM bookings
         WHERE start_time >= DATE_SUB(CURRENT_DATE(), INTERVAL 6 MONTH)
         GROUP BY month, month_name, year ORDER BY month ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    return ['status' => 'success', 'data' => $stats];
}

// ═══════════════════════════════════════════════════════════════════════════════
// FACILITY CALENDAR EXTENSIONS  (Feature #64)
// ═══════════════════════════════════════════════════════════════════════════════

// ─── Get Facilities ───────────────────────────────────────────────────────────

/**
 * Returns all facilities (active only unless admin requests all).
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_facilities(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $include_inactive = ($data['include_inactive'] ?? false)
        && in_array($role, ['superadmin', 'admin'], true);

    $sql    = "SELECT * FROM facilities";
    $params = [];

    if (!$include_inactive) {
        $sql   .= " WHERE is_active = 1";
    }
    $sql .= " ORDER BY name";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return ['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
}

// ─── Manage Facility (Create / Update) ───────────────────────────────────────

/**
 * Upsert a facility record.  id present → update; id absent → create.
 *
 * @return array{status: string, message: string, id?: int}
 */
function handle_manage_facility(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['superadmin', 'admin'], true) && !$granted) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Only admins may manage facilities.'];
    }

    $id                  = (int)($data['id'] ?? 0);
    $name                = trim($data['name'] ?? '');
    $description         = trim($data['description'] ?? '');
    $capacity            = (int)($data['capacity'] ?? 0);
    $hourly_rate         = $data['hourly_rate'] ?? '0.00';
    $half_day_rate       = $data['half_day_rate'] ?? '0.00';
    $full_day_rate       = $data['full_day_rate'] ?? '0.00';
    $deposit_amount      = $data['deposit_amount'] ?? '0.00';
    $min_advance_hours   = (int)($data['min_advance_hours'] ?? 24);
    $operating_from      = trim($data['operating_hours_from'] ?? '');
    $operating_to        = trim($data['operating_hours_to'] ?? '');
    $color               = trim($data['color'] ?? '#10B981');
    $rules               = trim($data['rules'] ?? '');
    $is_active           = isset($data['is_active']) ? (int)(bool)$data['is_active'] : 1;

    if ($name === '') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Facility name is required.'];
    }

    if (strlen($name) > 150) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Facility name exceeds 150 characters.'];
    }

    // Validate color hex
    if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $color)) {
        $color = '#10B981';
    }

    // Validate time fields
    $time_re = '/^\d{2}:\d{2}(:\d{2})?$/';
    if ($operating_from !== '' && !preg_match($time_re, $operating_from)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'operating_hours_from must be HH:MM.'];
    }
    if ($operating_to !== '' && !preg_match($time_re, $operating_to)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'operating_hours_to must be HH:MM.'];
    }

    // Money — coerce to bcmath strings
    $hourly_rate    = number_format((float)$hourly_rate, 2, '.', '');
    $half_day_rate  = number_format((float)$half_day_rate, 2, '.', '');
    $full_day_rate  = number_format((float)$full_day_rate, 2, '.', '');
    $deposit_amount = number_format((float)$deposit_amount, 2, '.', '');

    if ($id) {
        // Update existing
        $chk = $pdo->prepare("SELECT id FROM facilities WHERE id = ?");
        $chk->execute([$id]);
        if (!$chk->fetchColumn()) {
            http_response_code(404);
            return ['status' => 'error', 'message' => 'Facility not found.'];
        }

        $pdo->prepare(
            "UPDATE facilities
             SET name = ?, description = ?, capacity = ?, hourly_rate = ?,
                 half_day_rate = ?, full_day_rate = ?, deposit_amount = ?,
                 min_advance_hours = ?, operating_hours_from = ?, operating_hours_to = ?,
                 color = ?, rules = ?, is_active = ?, updated_at = NOW()
             WHERE id = ?"
        )->execute([
            $name,
            $description !== '' ? $description : null,
            $capacity,
            $hourly_rate,
            $half_day_rate,
            $full_day_rate,
            $deposit_amount,
            $min_advance_hours,
            $operating_from !== '' ? $operating_from : null,
            $operating_to   !== '' ? $operating_to   : null,
            $color,
            $rules !== '' ? $rules : null,
            $is_active,
            $id,
        ]);

        log_action($pdo, $user_id, 'FACILITY_UPDATE', "Updated facility #{$id}: {$name}");
        return ['status' => 'success', 'message' => 'Facility updated.', 'id' => $id];
    }

    // Create new
    $pdo->prepare(
        "INSERT INTO facilities
             (name, description, capacity, hourly_rate, half_day_rate, full_day_rate,
              deposit_amount, min_advance_hours, operating_hours_from, operating_hours_to,
              color, rules, is_active)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    )->execute([
        $name,
        $description !== '' ? $description : null,
        $capacity,
        $hourly_rate,
        $half_day_rate,
        $full_day_rate,
        $deposit_amount,
        $min_advance_hours,
        $operating_from !== '' ? $operating_from : null,
        $operating_to   !== '' ? $operating_to   : null,
        $color,
        $rules !== '' ? $rules : null,
        $is_active,
    ]);
    $new_id = (int)$pdo->lastInsertId();

    log_action($pdo, $user_id, 'FACILITY_CREATE', "Created facility #{$new_id}: {$name}");

    return ['status' => 'success', 'message' => 'Facility created.', 'id' => $new_id];
}

// ─── Block Facility Dates ─────────────────────────────────────────────────────

/**
 * Add or remove a block-out date for a specific facility.
 * action = 'add' | 'remove'
 *
 * @return array{status: string, message: string}
 */
function handle_block_facility_dates(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (!in_array($role, ['superadmin', 'admin'], true) && !$granted) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Only admins may block facility dates.'];
    }

    $facility_id = (int)($data['facility_id'] ?? 0);
    $blocked_date = trim($data['blocked_date'] ?? '');
    $reason      = trim($data['reason'] ?? '');
    $action      = trim($data['action'] ?? 'add');

    if (!$facility_id) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'facility_id is required.'];
    }

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $blocked_date)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'blocked_date must be YYYY-MM-DD.'];
    }

    if (!in_array($action, ['add', 'remove'], true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'action must be add or remove.'];
    }

    // Verify facility exists
    $chk = $pdo->prepare("SELECT id FROM facilities WHERE id = ?");
    $chk->execute([$facility_id]);
    if (!$chk->fetchColumn()) {
        http_response_code(404);
        return ['status' => 'error', 'message' => 'Facility not found.'];
    }

    if ($action === 'remove') {
        $pdo->prepare(
            "DELETE FROM facility_blocked_dates WHERE facility_id = ? AND blocked_date = ?"
        )->execute([$facility_id, $blocked_date]);
        log_action($pdo, $user_id, 'FACILITY_UNBLOCK', "Unblocked {$blocked_date} for facility #{$facility_id}");
        return ['status' => 'success', 'message' => 'Block removed.'];
    }

    // Insert (IGNORE for idempotency)
    $pdo->prepare(
        "INSERT IGNORE INTO facility_blocked_dates (facility_id, blocked_date, reason, created_by)
         VALUES (?, ?, ?, ?)"
    )->execute([
        $facility_id,
        $blocked_date,
        $reason !== '' ? $reason : null,
        $user_id,
    ]);

    log_action($pdo, $user_id, 'FACILITY_BLOCK',
        "Blocked {$blocked_date} for facility #{$facility_id}" . ($reason !== '' ? " – {$reason}" : ''));

    return ['status' => 'success', 'message' => 'Date blocked.'];
}

// ─── Check Booking Availability ───────────────────────────────────────────────

/**
 * Returns a list of existing confirmed bookings that conflict with the
 * requested time window for a given facility or amenity.
 *
 * @return array{status: string, available: bool, conflicts: list<array>}
 */
function handle_check_booking_availability(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $facility_id = isset($data['facility_id']) ? (int)$data['facility_id'] : null;
    $amenity     = trim($data['amenity'] ?? '');
    $start_time  = trim($data['start_time'] ?? '');
    $end_time    = trim($data['end_time'] ?? '');
    $exclude_id  = isset($data['exclude_id']) ? (int)$data['exclude_id'] : null;

    if ((!$facility_id && $amenity === '') || $start_time === '' || $end_time === '') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'facility_id (or amenity), start_time, and end_time are required.'];
    }

    // Normalise T → space
    $start_time = str_replace('T', ' ', $start_time);
    $end_time   = str_replace('T', ' ', $end_time);

    if ($end_time <= $start_time) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'end_time must be after start_time.'];
    }

    // Check facility block-out dates
    $blocked_dates = [];
    if ($facility_id) {
        $stmt = $pdo->prepare(
            "SELECT blocked_date FROM facility_blocked_dates
             WHERE facility_id = ?
               AND blocked_date BETWEEN DATE(?) AND DATE(?)"
        );
        $stmt->execute([$facility_id, $start_time, $end_time]);
        $blocked_dates = $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    // Check booking conflicts: new [start, end) overlaps existing [start, end)
    $sql = "SELECT b.id, b.start_time, b.end_time, b.title,
                   CONCAT('Blk ', p.block, ' Lot ', p.lot) AS property_label
            FROM bookings b
            JOIN properties p ON b.property_id = p.id
            WHERE b.status IN ('confirmed', 'pending')
              AND b.start_time < ?
              AND b.end_time   > ?";
    $params = [$end_time, $start_time];

    if ($facility_id) {
        $sql    .= ' AND b.facility_id = ?';
        $params[] = $facility_id;
    } else {
        $sql    .= ' AND b.amenity = ?';
        $params[] = $amenity;
    }

    if ($exclude_id) {
        $sql    .= ' AND b.id != ?';
        $params[] = $exclude_id;
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $conflicts = $stmt->fetchAll(PDO::FETCH_ASSOC);

    return [
        'status'        => 'success',
        'available'     => empty($conflicts) && empty($blocked_dates),
        'conflicts'     => $conflicts,
        'blocked_dates' => $blocked_dates,
    ];
}

// ─── Get Calendar Events ──────────────────────────────────────────────────────

/**
 * Returns bookings formatted for FullCalendar, keyed by facility colour.
 *
 * @return array{status: string, data: list<array>}
 */
function handle_get_calendar_events(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $start      = trim($data['start'] ?? $_GET['start'] ?? date('Y-m-01'));
    $end        = trim($data['end']   ?? $_GET['end']   ?? date('Y-m-t'));
    $facility_id = isset($data['facility_id']) ? (int)$data['facility_id'] : null;

    // Validate date formats — fall back to defaults on bad input
    if (!preg_match('/^\d{4}-\d{2}-\d{2}/', $start)) {
        $start = date('Y-m-01');
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}/', $end)) {
        $end = date('Y-m-t');
    }

    $sql = "SELECT b.id, b.start_time, b.end_time, b.title, b.amenity,
                   b.facility_id, b.status, b.payment_amount, b.booking_type,
                   COALESCE(f.name, b.amenity) AS facility_name,
                   COALESCE(f.color, '#6B7280')  AS color,
                   CONCAT('Blk ', p.block, ' Lot ', p.lot) AS property_label,
                   CONCAT(o.first_name, ' ', o.last_name)  AS owner_name
            FROM bookings b
            JOIN properties p ON b.property_id = p.id
            LEFT JOIN owners o ON p.owner_id = o.id
            LEFT JOIN facilities f ON b.facility_id = f.id
            WHERE b.start_time < ? AND b.end_time > ?
              AND b.status IN ('confirmed', 'pending')";

    $params = [$end, $start];

    if ($facility_id) {
        $sql    .= ' AND b.facility_id = ?';
        $params[] = $facility_id;
    }

    $sql .= ' ORDER BY b.start_time ASC LIMIT 500';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // FullCalendar-compatible shape
    $events = [];
    foreach ($rows as $row) {
        $events[] = [
            'id'             => (int)$row['id'],
            'title'          => ($row['title'] ?: $row['owner_name']) . ' – ' . $row['facility_name'],
            'start'          => $row['start_time'],
            'end'            => $row['end_time'],
            'backgroundColor' => $row['color'],
            'extendedProps'  => [
                'property'      => $row['property_label'],
                'owner'         => $row['owner_name'],
                'facility'      => $row['facility_name'],
                'facility_id'   => $row['facility_id'] ? (int)$row['facility_id'] : null,
                'status'        => $row['status'],
                'booking_type'  => $row['booking_type'],
                'payment_amount' => $row['payment_amount'],
            ],
        ];
    }

    return ['status' => 'success', 'data' => $events];
}
