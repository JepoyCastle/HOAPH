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

    $stmt = $pdo->prepare(
        "SELECT b.id, b.start_time, b.end_time, b.amenity, b.title, b.remarks, b.status,
                b.payment_amount, b.is_recurring, b.recurring_pattern,
                CONCAT('Blk ', p.block, ' Lot ', p.lot) AS property_label,
                o.first_name, o.last_name
         FROM bookings b
         JOIN properties p ON b.property_id = p.id
         LEFT JOIN owners o ON p.owner_id = o.id
         WHERE b.amenity = ? AND b.start_time BETWEEN ? AND ? AND b.status = 'confirmed'
         ORDER BY b.start_time ASC"
    );
    $stmt->execute([$amenity, $start, $end]);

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

    $bookingsCreated  = 0;
    $conflictsSkipped = 0;
    $parentBookingId  = null;

    // Conflict-check + create helper
    $createBooking = function (string $start, string $end, ?int $parentId = null) use (
        $pdo, $propertyId, $user_id, $amenity, $title, $remarks,
        $paymentAmount, &$conflictsSkipped, &$bookingsCreated
    ): ?int {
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
             start_time, end_time, parent_booking_id, is_recurring)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        )->execute([
            $propertyId, $user_id, $amenity, $title, $remarks, $paymentAmount,
            $start, $end, $parentId, $parentId !== null ? 1 : 0,
        ]);
        $bookingsCreated++;
        return (int)$pdo->lastInsertId();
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
                send_notification_email($pdo, "Booking Confirmation - {$facilityName}", $body, ['email' => $propData['email']]);
                $pdo->prepare("UPDATE bookings SET email_sent = 1, email_sent_at = NOW() WHERE id = ? OR parent_booking_id = ?")
                    ->execute([$parentBookingId, $parentBookingId]);
                $emailSent = true;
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
    $pdo->prepare("DELETE FROM bookings WHERE id = ?")->execute([$id]);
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
    $stats = [];

    $stats['total_bookings']         = (int)$pdo->query("SELECT COUNT(*) FROM bookings")->fetchColumn();
    $stats['active_bookings']        = (int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE status = 'confirmed' AND start_time >= NOW()")->fetchColumn();
    $stats['current_month_bookings'] = (int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE MONTH(start_time) = MONTH(CURRENT_DATE()) AND YEAR(start_time) = YEAR(CURRENT_DATE())")->fetchColumn();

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
