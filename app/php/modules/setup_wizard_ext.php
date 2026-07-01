<?php
declare(strict_types=1);

/**
 * Setup Wizard Extensions — onboarding tasks added by the
 * 10-step redesign (#98 Setup Wizard Onboarding Overhaul).
 *
 * STRANGLER PATTERN: this file lives next to the original
 * `setup_wizard.php` so the legacy 7-step handlers keep working
 * unchanged. The wizard frontend calls these new endpoints for the
 * extra onboarding steps the legacy backend never covered:
 *
 *   • invite_admin_user           — Step 3: invite Treasurer / Secretary
 *   • seed_chart_of_accounts      — Step 8 helper: bootstrap COA
 *   • import_properties_csv       — Step 9: bulk-load lots from CSV
 *   • accept_terms_and_dpa        — Step 10: RA 10173 + Terms consent
 *   • get_wizard_extension_data   — read consolidated onboarding state
 *
 * SECURITY:
 *   • Every handler is RBAC-gated at the very top.
 *   • All multi-row inserts are wrapped in transactions.
 *   • All input is validated and sanitised before binding.
 *   • Audit log entries written for every privileged action.
 */

// ── Allowed extension settings keys (whitelist mirror) ─────────────────────
const WIZARD_EXTENSION_ALLOWED_KEYS = [
    'hoa_address_street', 'hoa_address_barangay', 'hoa_address_city',
    'hoa_address_province', 'hoa_address_zip',
    'hoa_fiscal_year_start_month', 'hoa_timezone',
    'dues_due_day_offset', 'penalty_effective_date',
    'smtp_from_name', 'smtp_reply_to', 'reminder_language',
    'dpa_consent_accepted_at', 'dpa_consent_accepted_by',
    'terms_accepted_at', 'terms_accepted_by', 'terms_version',
    'wizard_step_identity_completed_at', 'wizard_step_officers_completed_at',
    'wizard_step_team_completed_at', 'wizard_step_billing_completed_at',
    'wizard_step_penalties_completed_at', 'wizard_step_email_completed_at',
    'wizard_step_reminders_completed_at', 'wizard_step_modules_completed_at',
    'wizard_step_properties_completed_at', 'wizard_step_review_completed_at',
];

const WIZARD_TERMS_CURRENT_VERSION = '2026.04';

// ── Read consolidated onboarding state ─────────────────────────────────────

/**
 * Returns extended onboarding state used by the new wizard:
 *   - structured address values
 *   - per-step completion timestamps
 *   - officer count, admin count, property count, COA seeded?
 *   - DPA / Terms acceptance status
 *
 * @return array{status: string, data: array}
 */
function handle_get_wizard_extension_data(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    // I-1 fix (2026-04): see hoa_officers.php for full rationale.
    if (!$granted
        && $role !== 'superadmin'
        && !hasPermissionWithRoleFallback('settings',
            $_SESSION['custom_permissions'] ?? null, $role)) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Permission denied.'];
    }

    try {
        $all = get_all_settings($pdo);
        $ext = array_intersect_key($all, array_flip(WIZARD_EXTENSION_ALLOWED_KEYS));

        $officers   = (int)$pdo->query("SELECT COUNT(*) FROM hoa_officers WHERE is_active = 1")->fetchColumn();
        $admins     = (int)$pdo->query(
            "SELECT COUNT(*) FROM users WHERE status = 'active' AND role IN ('admin','superadmin','treasurer','auditor')"
        )->fetchColumn();
        $properties = (int)$pdo->query("SELECT COUNT(*) FROM properties")->fetchColumn();
        $coa_count  = (int)$pdo->query("SELECT COUNT(*) FROM chart_of_accounts")->fetchColumn();

        return [
            'status' => 'success',
            'data' => [
                'settings'   => $ext,
                'counts'     => [
                    'officers'   => $officers,
                    'admins'     => $admins,
                    'properties' => $properties,
                    'coa'        => $coa_count,
                ],
                'terms_current_version' => WIZARD_TERMS_CURRENT_VERSION,
                'dpa_accepted'          => !empty($ext['dpa_consent_accepted_at']),
                'terms_accepted'        => !empty($ext['terms_accepted_at'])
                                            && ($ext['terms_version'] ?? '') === WIZARD_TERMS_CURRENT_VERSION,
            ],
        ];
    } catch (\Throwable $e) {
        error_log('[setup_wizard_ext] get failed: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to load onboarding state.'];
    }
}

// ── Step 3: Invite Admin / Officer-User ────────────────────────────────────

/**
 * Create a new admin/treasurer/secretary/auditor user with a
 * one-time temp password and `must_change_password = 1`. Sends an
 * invite email when SMTP is already configured.
 *
 * Why a dedicated handler (and not just `save_user`)?
 *   • Tighter input contract (only these 4 roles)
 *   • Auto-generates a strong temp password — wizard UI never has
 *     to surface it as plain text
 *   • Audited as a wizard event (different action code)
 *
 * @return array{status: string, message: string, user_id?: int, username?: string}
 */
function handle_invite_admin_user(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($role !== 'superadmin' && !$granted) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Permission denied.'];
    }

    $allowed_roles = ['admin', 'treasurer', 'auditor', 'staff'];
    $first_name = mb_strtoupper(trim((string)($data['first_name'] ?? '')), 'UTF-8');
    $last_name  = mb_strtoupper(trim((string)($data['last_name']  ?? '')), 'UTF-8');
    $email      = trim((string)($data['email']    ?? ''));
    $username   = trim((string)($data['username'] ?? ''));
    $invite_role = strtolower(trim((string)($data['role'] ?? 'admin')));
    $phone      = trim((string)($data['phone'] ?? ''));

    if ($first_name === '' || $last_name === '') {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'First and last name are required.'];
    }
    if (mb_strlen($first_name) > 50 || mb_strlen($last_name) > 50) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Names must be 50 characters or fewer.'];
    }
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 255) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'A valid email address is required.'];
    }
    if (!in_array($invite_role, $allowed_roles, true)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Invited user must be admin, treasurer, auditor, or staff.'];
    }
    if ($phone !== '' && mb_strlen($phone) > 50) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Phone is too long.'];
    }
    if ($username === '') {
        // Derive a username from email local-part, ensure uniqueness.
        $username = strtolower(preg_replace('/[^a-z0-9_.]/i', '', explode('@', $email)[0]));
        if ($username === '') $username = 'user' . random_int(1000, 9999);
    }
    // L-1 fix (2026-04): require an alphanumeric leading character so usernames
    // cannot start with `.`, `-`, or `_` (which break shell scripts, log
    // parsers, and visually impersonate CLI flags such as `-rm`).
    if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.\-]{2,49}$/', $username)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Username must start with a letter or digit and be 3-50 chars total (letters/digits/._- only).'];
    }

    $pdo->beginTransaction();
    try {
        // M-4 fix (2026-04): resolve the suffix in ONE batched query rather than
        // up to 98 sequential `SELECT … FOR UPDATE` round-trips. The UNIQUE
        // constraint on `username` remains the source of truth.
        $check = $pdo->prepare("SELECT username FROM users WHERE username = ? LIMIT 1");
        $check->execute([$username]);
        if ($check->fetchColumn()) {
            $base = $username;
            $candidates = [];
            for ($i = 2; $i <= 99; $i++) $candidates[] = $base . $i;
            $placeholders = implode(',', array_fill(0, count($candidates), '?'));
            $bulk = $pdo->prepare("SELECT username FROM users WHERE username IN ($placeholders)");
            $bulk->execute($candidates);
            $taken = array_flip($bulk->fetchAll(PDO::FETCH_COLUMN, 0));
            $username = null;
            foreach ($candidates as $c) {
                if (!isset($taken[$c])) { $username = $c; break; }
            }
            if ($username === null) {
                $pdo->rollBack();
                http_response_code(409);
                return ['status' => 'error', 'message' => 'No available username variant — please specify one explicitly.'];
            }
        }

        // H-1 fix (2026-04): suppress the email-enumeration oracle. We still
        // refuse to create a duplicate row (the UNIQUE index would do that
        // anyway), but the public response is identical to the success path.
        // The collision is recorded internally for incident review.
        $check_email = $pdo->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
        $check_email->execute([$email]);
        if ($check_email->fetchColumn()) {
            $safe_email_for_log = preg_replace('/[\x00-\x1F\x7F]/u', '',
                mb_substr($email, 0, 120));
            log_action(
                $pdo,
                $user_id,
                'WIZARD_INVITE_ADMIN_DUP',
                "Duplicate-email invite suppressed: {$safe_email_for_log}"
            );
            $pdo->commit();
            return [
                'status'  => 'success',
                'message' => 'If the email address is new, an invitation has been sent.',
            ];
        }

        // Strong temp password the user must change on first login.
        $temp_password = _wizard_generate_temp_password(14);
        $hash = password_hash($temp_password, PASSWORD_DEFAULT);

        $stmt = $pdo->prepare(
            "INSERT INTO users
                (username, password, first_name, last_name, email, phone, role,
                 status, must_change_password, password_changed_at, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, 'active', 1, NULL, NOW())"
        );
        $stmt->execute([
            $username, $hash, $first_name, $last_name, $email,
            $phone !== '' ? $phone : null, $invite_role,
        ]);
        $new_id = (int)$pdo->lastInsertId();

        $safe_username = preg_replace('/[\x00-\x1F\x7F]/u', '', mb_substr($username, 0, 50));
        $safe_email    = preg_replace('/[\x00-\x1F\x7F]/u', '', mb_substr($email, 0, 120));
        log_action(
            $pdo,
            $user_id,
            'WIZARD_INVITE_ADMIN',
            "Invited {$invite_role} user '{$safe_username}' ({$safe_email})"
        );

        $pdo->commit();
    } catch (\Throwable $e) {
        $pdo->rollBack();
        error_log('[setup_wizard_ext] invite_admin failed: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to create the account.'];
    }

    // Best-effort invite email (NEVER fails the request — the user is created).
    if (function_exists('send_notification_email')) {
        try {
            // M-6 fix (2026-04): defense-in-depth — strip CR/LF/NUL from the
            // tenant name BEFORE htmlspecialchars so a corrupted setting cannot
            // become a Subject-header injection vector even if downstream
            // PHPMailer encoding ever regresses.
            $hoa_name_raw = (string)(get_setting($pdo, 'company_name') ?: 'your HOA');
            $hoa_name_raw = preg_replace('/[\r\n\x00]+/u', ' ', $hoa_name_raw);
            $hoa_name = htmlspecialchars($hoa_name_raw, ENT_QUOTES, 'UTF-8');
            $body = "<h2>You have been invited to {$hoa_name}</h2>"
                  . "<p>Hello " . htmlspecialchars($first_name, ENT_QUOTES, 'UTF-8') . ",</p>"
                  . "<p>An account has been created for you on the {$hoa_name} management system.</p>"
                  . "<p><strong>Username:</strong> " . htmlspecialchars($username, ENT_QUOTES, 'UTF-8') . "<br>"
                  . "<strong>Temporary password:</strong> "
                  . htmlspecialchars($temp_password, ENT_QUOTES, 'UTF-8') . "</p>"
                  . "<p>You will be required to change this password on first sign-in.</p>";
            send_notification_email($pdo, "Welcome to {$hoa_name}", $body, ['email' => $email]);
        } catch (\Throwable $e) {
            error_log('[setup_wizard_ext] invite email failed: ' . $e->getMessage());
        }
    }

    return [
        'status'   => 'success',
        'message'  => 'Invitation created. The temporary password has been emailed to the new user.',
        'user_id'  => $new_id,
        'username' => $username,
        // Temp password is intentionally NOT returned in the JSON response.
        // It is delivered via the welcome email above.
    ];
}

/**
 * Generate a cryptographically strong temporary password that
 * mixes letters/digits/symbols and avoids ambiguous characters.
 */
function _wizard_generate_temp_password(int $length = 14): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ' // no I, O
              . 'abcdefghijkmnopqrstuvwxyz' // no l
              . '23456789'                   // no 0, 1
              . '!@#$%^&*';
    $max = strlen($alphabet) - 1;
    $out = '';
    for ($i = 0; $i < $length; $i++) {
        $out .= $alphabet[random_int(0, $max)];
    }
    return $out;
}

// ── Step 8 helper: Seed Chart of Accounts ──────────────────────────────────

/**
 * Idempotently seed an RA 9904-aligned starter chart of accounts.
 * Skips any account whose `code` already exists. Returns the number
 * of new rows inserted so the wizard UI can show "Added 14 accounts".
 *
 * @return array{status: string, message: string, inserted: int}
 */
function handle_seed_chart_of_accounts(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($role !== 'superadmin' && !$granted) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Permission denied.'];
    }

    // [code, name, type, normal_balance, sort_order, description]
    $starter = [
        // ── ASSETS (1xxx) ──
        ['1000', 'Operating Cash on Hand',     'asset',     'debit',  10,  'Petty cash and undeposited collections.'],
        ['1100', 'Bank — Operating Account',   'asset',     'debit',  20,  'Primary HOA bank account.'],
        ['1200', 'Reserve Fund',               'asset',     'debit',  30,  'Funds set aside for capital projects (RA 9904).'],
        ['1300', 'Dues Receivable',            'asset',     'debit',  40,  'Outstanding monthly dues from homeowners.'],
        ['1400', 'Bond Receivable',            'asset',     'debit',  50,  'Construction bonds collected and refundable.'],
        ['1500', 'Prepaid Expenses',           'asset',     'debit',  60,  'Insurance, retainer fees, and similar prepayments.'],
        // ── LIABILITIES (2xxx) ──
        ['2000', 'Accounts Payable',           'liability', 'credit', 110, 'Outstanding vendor and contractor bills.'],
        ['2100', 'Construction Bond Liability','liability', 'credit', 120, 'Refundable construction bonds held in trust.'],
        ['2200', 'Withheld Taxes Payable',     'liability', 'credit', 130, 'BIR creditable withholding tax owed.'],
        ['2300', 'Tenant Deposits',            'liability', 'credit', 140, 'Refundable deposits from tenants/lessees.'],
        // ── EQUITY (3xxx) ──
        ['3000', 'Homeowners Equity',          'equity',    'credit', 210, 'Accumulated members equity.'],
        ['3100', 'Retained Surplus',           'equity',    'credit', 220, 'Cumulative surplus carried over from prior years.'],
        // ── REVENUE (4xxx) ──
        ['4000', 'Dues Revenue',               'revenue',   'credit', 310, 'Monthly homeowner dues collected.'],
        ['4100', 'Penalty Revenue',            'revenue',   'credit', 320, 'Late-payment penalties collected.'],
        ['4200', 'Membership Fee Revenue',     'revenue',   'credit', 330, 'One-time membership fees collected.'],
        ['4300', 'Facility Booking Revenue',   'revenue',   'credit', 340, 'Clubhouse / amenity booking fees.'],
        ['4400', 'Sticker / Permit Revenue',   'revenue',   'credit', 350, 'Vehicle stickers and construction permits.'],
        ['4900', 'Other Income',               'revenue',   'credit', 390, 'Bank interest and miscellaneous income.'],
        // ── EXPENSES (5xxx) ──
        ['5000', 'Security Services Expense',  'expense',   'debit',  410, 'Guard contracts and security operations.'],
        ['5100', 'Maintenance & Repairs',      'expense',   'debit',  420, 'Facilities, roads, drainage and equipment upkeep.'],
        ['5200', 'Utilities Expense',          'expense',   'debit',  430, 'Electricity, water and internet for common areas.'],
        ['5300', 'Office & Administrative',    'expense',   'debit',  440, 'Supplies, printing, software subscriptions.'],
        ['5400', 'Professional Fees',          'expense',   'debit',  450, 'Legal, audit, and consultancy retainers.'],
        ['5500', 'Bank & Payment Charges',     'expense',   'debit',  460, 'Bank fees and online payment processing.'],
        ['5600', 'Beautification & Greenery',  'expense',   'debit',  470, 'Landscaping, planting, and common-area aesthetics.'],
    ];

    $inserted = 0;
    $pdo->beginTransaction();
    try {
        // M-1 fix (2026-04): use INSERT IGNORE so a concurrent superadmin race
        // does not abort the entire transaction on a UNIQUE(code) collision.
        // `$stmt->rowCount()` returns 0 for an ignored insert and 1 for a real
        // one — that is now the source of truth for the inserted counter.
        $stmt = $pdo->prepare(
            "INSERT IGNORE INTO chart_of_accounts
                (code, name, account_type, normal_balance, is_header, is_active,
                 is_system, opening_balance, description, sort_order)
             VALUES (?, ?, ?, ?, 0, 1, 0, '0.00', ?, ?)"
        );

        foreach ($starter as [$code, $name, $type, $balance, $sort, $desc]) {
            $stmt->execute([$code, $name, $type, $balance, $desc, $sort]);
            $inserted += $stmt->rowCount();
        }

        log_action(
            $pdo,
            $user_id,
            'WIZARD_SEED_COA',
            "Seeded chart of accounts: {$inserted} new account(s)."
        );
        $pdo->commit();
    } catch (\Throwable $e) {
        $pdo->rollBack();
        error_log('[setup_wizard_ext] seed_coa failed: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to seed chart of accounts.'];
    }

    return [
        'status'   => 'success',
        'message'  => $inserted > 0
            ? "Added {$inserted} starter account(s)."
            : 'Chart of accounts already populated — nothing to seed.',
        'inserted' => $inserted,
    ];
}

// ── Step 9: Bulk import properties from CSV rows ──────────────────────────

/**
 * Insert many properties in a single transaction. The frontend parses
 * the CSV client-side and posts validated rows here as JSON to avoid
 * server-side file handling surface area.
 *
 * Expected $data['rows'] = [
 *   ['block'=>1,'lot'=>2,'lot_area'=>120.50,'model'=>'STD','status'=>'occupied'],
 *   ...
 * ]
 *
 * Hard cap: 2000 rows per request to bound memory / lock duration.
 *
 * @return array{status: string, message: string, inserted: int, skipped: int, errors: array}
 */
function handle_import_properties_csv(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    // I-1 fix (2026-04): properties_edit can also be granted via role template.
    if (!$granted
        && $role !== 'superadmin'
        && !hasPermissionWithRoleFallback('properties_edit',
            $_SESSION['custom_permissions'] ?? null, $role)) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Permission denied.'];
    }

    $rows = $data['rows'] ?? null;
    if (!is_array($rows) || empty($rows)) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'No rows provided.'];
    }
    if (count($rows) > 2000) {
        http_response_code(400);
        return ['status' => 'error', 'message' => 'Maximum 2000 rows per import. Split your file and retry.'];
    }

    $inserted = 0;
    $skipped  = 0;
    $errors   = [];

    $pdo->beginTransaction();
    try {
        // Pull existing block/lot pairs once to skip duplicates without an extra
        // SELECT per row (avoids N+1).
        $existing = $pdo->query("SELECT CONCAT(block, '/', lot) FROM properties")
                        ->fetchAll(PDO::FETCH_COLUMN, 0);
        $existing_set = array_flip($existing);

        $stmt = $pdo->prepare(
            "INSERT INTO properties
                (block, lot, lot_area, model, owner_id, status,
                 buyers_acceptance_date, move_in_date, is_pasalo,
                 assumed_by_name, acquired_by_developer, sync_status)
             VALUES (?, ?, ?, ?, NULL, ?, ?, ?, 0, NULL, 0, 0)"
        );

        foreach ($rows as $idx => $row) {
            $line = $idx + 2; // header is row 1 in the user's CSV

            if (!is_array($row)) {
                $errors[] = "Row {$line}: malformed row.";
                continue;
            }

            $block = isset($row['block']) ? (int)$row['block'] : 0;
            $lot   = isset($row['lot'])   ? (int)$row['lot']   : 0;
            $area  = isset($row['lot_area']) ? (float)$row['lot_area'] : 0.0;
            // M-5 fix (2026-04): strip control chars / RTL overrides / zero-width
            // joiners from `model` and prefix with `'` if it begins with a CSV
            // formula trigger (`= + - @`). This protects DHSUD CSV exports and
            // Google-Sheets sync from formula-injection attacks.
            $model = preg_replace('/[\x00-\x1F\x7F\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}]/u', '',
                trim((string)($row['model'] ?? ''))) ?? '';
            if ($model !== '' && preg_match('/^[=+\-@]/', $model)) {
                $model = "'" . $model;
            }
            $status_in = trim((string)($row['status'] ?? 'occupied'));
            $bad   = trim((string)($row['buyers_acceptance_date'] ?? ''));
            $movein = trim((string)($row['move_in_date'] ?? ''));

            if ($block <= 0 || $lot <= 0) {
                $errors[] = "Row {$line}: block and lot are required positive integers.";
                continue;
            }
            if ($area <= 0 || $area > 100000) {
                $errors[] = "Row {$line}: lot_area must be between 0 and 100,000 sqm.";
                continue;
            }
            if ($model === '' || mb_strlen($model) > 100) {
                $errors[] = "Row {$line}: model is required (max 100 chars).";
                continue;
            }
            $key = $block . '/' . $lot;
            if (isset($existing_set[$key])) {
                $skipped++;
                continue;
            }
            // Validate dates if provided.
            foreach (['buyers_acceptance_date' => $bad, 'move_in_date' => $movein] as $field => $val) {
                if ($val !== '') {
                    $d = DateTime::createFromFormat('Y-m-d', $val);
                    if (!$d || $d->format('Y-m-d') !== $val) {
                        $errors[] = "Row {$line}: {$field} must be YYYY-MM-DD.";
                        continue 2;
                    }
                }
            }
            // Conservative status whitelist (M-6 fix: reject instead of silently coercing).
            $allowed_status = ['occupied', 'unoccupied', 'for_sale', 'foreclosed', 'turnover_pending'];
            if (!in_array($status_in, $allowed_status, true)) {
                $errors[] = "Row {$line}: status '{$status_in}' is invalid. Use one of: "
                    . implode(', ', $allowed_status) . '.';
                continue;
            }

            try {
                $stmt->execute([
                    $block,
                    $lot,
                    $area,
                    $model,
                    $status_in,
                    $bad !== '' ? $bad : null,
                    $movein !== '' ? $movein : null,
                ]);
                $inserted++;
                $existing_set[$key] = true;
            } catch (\Throwable $e) {
                $errors[] = "Row {$line}: insert failed.";
                error_log('[setup_wizard_ext] csv row insert: ' . $e->getMessage());
            }
        }

        log_action(
            $pdo,
            $user_id,
            'WIZARD_IMPORT_PROPERTIES',
            "Imported {$inserted} new property/properties; skipped {$skipped}; errors " . count($errors)
        );
        $pdo->commit();
    } catch (\Throwable $e) {
        $pdo->rollBack();
        error_log('[setup_wizard_ext] import_properties failed: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Bulk import failed.'];
    }

    return [
        'status'   => 'success',
        'message'  => "Imported {$inserted}; skipped {$skipped} duplicate(s); "
                      . count($errors) . ' error(s).',
        'inserted' => $inserted,
        'skipped'  => $skipped,
        'errors'   => array_slice($errors, 0, 100), // cap response payload
    ];
}

// ── Step 10: Accept Terms + DPA (RA 10173) ─────────────────────────────────

/**
 * Records that the operating board has accepted the platform Terms of
 * Service and acknowledged its role as the personal-information
 * controller under the Philippine Data Privacy Act (RA 10173).
 *
 * @return array{status: string, message: string}
 */
function handle_accept_terms_and_dpa(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if ($role !== 'superadmin' && !$granted) {
        http_response_code(403);
        return ['status' => 'error', 'message' => 'Permission denied.'];
    }

    $terms = !empty($data['accept_terms']);
    $dpa   = !empty($data['accept_dpa']);

    if (!$terms || !$dpa) {
        http_response_code(400);
        return [
            'status'  => 'error',
            'message' => 'Both the Terms of Service and the Data Privacy Act acknowledgement are required.',
        ];
    }

    $now = date('Y-m-d H:i:s');

    // M-3 fix (2026-04): RA 10173 / Terms acceptance must be evidentially
    // anchored — capture client IP and user-agent in the audit trail so a
    // future repudiation challenge can be substantiated. We sanitize both
    // values defensively (the audit_log column is TEXT but SIEM tools
    // tokenize on whitespace/control chars).
    $client_ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $client_ip = preg_replace('/[^0-9a-fA-F:.]/', '', $client_ip) ?? '';
    $client_ua = mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255, 'UTF-8');
    $client_ua = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $client_ua) ?? '';

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            "INSERT INTO settings (setting_key, setting_value)
             VALUES (?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
        );
        $stmt->execute(['terms_accepted_at',       $now]);
        $stmt->execute(['terms_accepted_by',       (string)$user_id]);
        $stmt->execute(['terms_version',           WIZARD_TERMS_CURRENT_VERSION]);
        $stmt->execute(['dpa_consent_accepted_at', $now]);
        $stmt->execute(['dpa_consent_accepted_by', (string)$user_id]);

        log_action(
            $pdo,
            $user_id,
            'WIZARD_ACCEPT_TERMS_DPA',
            sprintf(
                'Terms v%s and DPA acknowledgement accepted by user=%d ip=%s ua=%s',
                WIZARD_TERMS_CURRENT_VERSION,
                $user_id,
                $client_ip !== '' ? $client_ip : 'unknown',
                $client_ua !== '' ? $client_ua : 'unknown'
            )
        );
        $pdo->commit();
    } catch (\Throwable $e) {
        $pdo->rollBack();
        error_log('[setup_wizard_ext] accept_terms failed: ' . $e->getMessage());
        http_response_code(500);
        return ['status' => 'error', 'message' => 'Failed to record consent.'];
    }

    return ['status' => 'success', 'message' => 'Acknowledgement recorded.'];
}
