<?php
declare(strict_types=1);

/**
 * Sample data (HOAPH-16): an optional, obviously fake HOA an officer can look around in, and remove again.
 *
 * Safety model
 *   - Every row the loader creates is recorded in `sample_data_rows` (table_name, row_id). Removal never
 *     guesses from names or numbers: it deletes registered rows, plus whatever hangs off a sample property or
 *     a sample homeowner (payments an officer recorded while exploring, tickets, tenants...), and nothing else.
 *     Real records that do not point at a sample property or homeowner are never touched.
 *   - Loading is only allowed into an empty HOA (no properties, payments, invoices or dues), so sample and real
 *     records never mix by accident. Everything is written in one transaction.
 *   - Removal is refused while a real property is still linked to a sample homeowner (it would be left
 *     pointing at a deleted person). Records the officer added to sample properties are listed first and need
 *     an explicit second confirmation.
 *   - Sample properties are not billed (php/modules/saas_billing.php skips registered ids) and do not tick the
 *     "Getting started" checklist (handle_get_onboarding_progress).
 *   - Sample homeowners get addresses on the reserved `.invalid` domain, so no email can ever reach a person.
 *   - Rows are inserted directly (no billing engine, no journal postings), so there is nothing to reverse.
 */

const SAMPLE_DATA_REGISTRY  = 'sample_data_rows';
const SAMPLE_DATA_BLOCK     = 900;     // "Block 900": far outside any real subdivision's numbering
const SAMPLE_DATA_DUES_RATE = 5.00;    // pesos per sqm per month, for the sample dues only
const SAMPLE_DATA_LOCK      = 'hoaph_sample_data';

/**
 * Child tables that hang off another table's row rather than off a property or homeowner:
 * [child table, child column, parent table]. Parents are always tables that are collected first.
 */
const SAMPLE_DATA_CHILD_LINKS = [
    ['invoice_items',                  'invoice_id',       'invoices'],
    ['invoice_payments',               'invoice_id',       'invoices'],
    ['invoice_payments',               'payment_id',       'payments'],
    ['concern_comments',               'concern_id',       'concerns'],
    ['construction_comments',          'permit_id',        'construction_permits'],
    ['construction_documents',         'permit_id',        'construction_permits'],
    ['construction_workers',           'permit_id',        'construction_permits'],
    ['event_rsvps',                    'event_id',         'events'],
    ['payment_reconciliation_details', 'payment_id',       'payments'],
    ['journal_lines',                  'journal_entry_id', 'journal_entries'],
];

const SAMPLE_DATA_LABELS = [
    'owners'         => 'Homeowners',
    'properties'     => 'Properties',
    'arrears'        => 'Dues records',
    'payments'       => 'Payments',
    'announcements'  => 'Announcements',
    'events'         => 'Events',
    'concerns'       => 'Homeowner concerns',
    'expenses'       => 'Expenses',
    'invoices'       => 'Invoices',
    'invoice_items'  => 'Invoice lines',
    'invoice_payments' => 'Invoice payments',
    'property_events'  => 'Property history entries',
    'delinquency_snapshots' => 'Delinquency snapshots',
    'journal_entries' => 'Journal entries',
    'journal_lines'   => 'Journal lines',
];

// ─────────────────────────────────────────────────────────────────────────────
// Schema and registry helpers
// ─────────────────────────────────────────────────────────────────────────────

/** @return array<string, string[]> table => lower-case column names, for the connected database */
function sample_data_schema(PDO $pdo): array
{
    $rows = $pdo->query(
        "SELECT table_name AS t, column_name AS c FROM information_schema.columns WHERE table_schema = DATABASE()"
    )->fetchAll(PDO::FETCH_ASSOC);
    $map = [];
    foreach ($rows as $r) {
        $map[strtolower((string) $r['t'])][] = strtolower((string) $r['c']);
    }
    return $map;
}

function sample_data_registry_ready(PDO $pdo): bool
{
    $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?");
    $st->execute([SAMPLE_DATA_REGISTRY]);
    return (int) $st->fetchColumn() > 0;
}

function sample_data_ensure_registry(PDO $pdo): void
{
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `" . SAMPLE_DATA_REGISTRY . "` (
            `table_name` VARCHAR(64) NOT NULL,
            `row_id`     INT NOT NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`table_name`, `row_id`)
         ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
}

/** @return array<string, int[]> registered sample rows, whether or not they still exist */
function sample_data_registered(PDO $pdo): array
{
    if (!sample_data_registry_ready($pdo)) {
        return [];
    }
    $out = [];
    $rows = $pdo->query("SELECT table_name, row_id FROM `" . SAMPLE_DATA_REGISTRY . "` ORDER BY table_name, row_id")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $out[(string) $r['table_name']][] = (int) $r['row_id'];
    }
    return $out;
}

/**
 * SQL fragment that excludes registered sample rows of $table from a query on alias $alias, or '' when nothing is
 * registered. Used by counts that must reflect only the officer's own data.
 */
function sample_data_exclusion_sql(PDO $pdo, string $table, string $alias): string
{
    if (!preg_match('/^[a-z_]+$/', $table) || !preg_match('/^[a-z_]+$/i', $alias) || !sample_data_registry_ready($pdo)) {
        return '';
    }
    return " AND NOT EXISTS (SELECT 1 FROM `" . SAMPLE_DATA_REGISTRY . "` _sr WHERE _sr.table_name = '{$table}' AND _sr.row_id = {$alias}.id)";
}

/** @param int[] $values @return int[] ids of $table whose $col is in $values (identifiers must already be validated) */
function sample_data_ids_where(PDO $pdo, string $table, string $col, array $values): array
{
    $ids = [];
    foreach (array_chunk(array_values(array_unique($values)), 500) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        $st = $pdo->prepare("SELECT id FROM `{$table}` WHERE `{$col}` IN ({$in})");
        $st->execute($chunk);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $ids[] = (int) $id;
        }
    }
    return $ids;
}

/** @param int[] $ids @return int[] the ids of $table (validated) that still exist */
function sample_data_existing_ids(PDO $pdo, string $table, array $ids): array
{
    return sample_data_ids_where($pdo, $table, 'id', $ids);
}

/**
 * Work out exactly what removal would delete.
 *
 * @return array{tables: array<string, array{ids: int[], sample: int, attached: int}>, blockers: string[]}
 */
function sample_data_collect(PDO $pdo): array
{
    $schema = sample_data_schema($pdo);
    $has = static fn (string $t, string $c): bool => isset($schema[$t]) && in_array($c, $schema[$t], true);

    $all = [];      // table => [id => true]
    $sample = [];   // table => [id => true], registered rows that still exist
    foreach (sample_data_registered($pdo) as $table => $ids) {
        if (!$has($table, 'id') || $table === SAMPLE_DATA_REGISTRY) {
            continue; // never trust the registry for a table we cannot verify
        }
        foreach (sample_data_existing_ids($pdo, $table, $ids) as $id) {
            $sample[$table][$id] = true;
            $all[$table][$id]    = true;
        }
    }
    $add = static function (string $table, array $ids) use (&$all): void {
        foreach ($ids as $id) {
            $all[$table][$id] = true;
        }
    };

    $props  = array_keys($sample['properties'] ?? []);
    $owners = array_keys($sample['owners'] ?? []);

    foreach ($schema as $table => $cols) {
        if ($table === SAMPLE_DATA_REGISTRY || !in_array('id', $cols, true)) {
            continue;
        }
        if ($props && in_array('property_id', $cols, true)) {
            $add($table, sample_data_ids_where($pdo, $table, 'property_id', $props));
        }
        if ($owners && $table !== 'properties' && in_array('owner_id', $cols, true)) {
            $add($table, sample_data_ids_where($pdo, $table, 'owner_id', $owners));
        }
    }

    // Journal entries posted for payments or expenses that are going away.
    if (isset($schema['journal_entries'])) {
        foreach (['payments', 'expenses'] as $table) {
            if (empty($all[$table]) || !$has($table, 'journal_entry_id')) {
                continue;
            }
            foreach (array_chunk(array_keys($all[$table]), 500) as $chunk) {
                $in = implode(',', array_fill(0, count($chunk), '?'));
                $st = $pdo->prepare("SELECT DISTINCT journal_entry_id FROM `{$table}` WHERE id IN ({$in}) AND journal_entry_id IS NOT NULL");
                $st->execute($chunk);
                $add('journal_entries', array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));
            }
        }
    }

    foreach (SAMPLE_DATA_CHILD_LINKS as [$child, $col, $parent]) {
        if (empty($all[$parent]) || !$has($child, $col) || !$has($child, 'id')) {
            continue;
        }
        $add($child, sample_data_ids_where($pdo, $child, $col, array_keys($all[$parent])));
    }

    $tables = [];
    foreach ($all as $table => $idset) {
        $ids = array_keys($idset);   // a table only appears in $all once it has at least one id
        $nSample = count($sample[$table] ?? []);
        $tables[$table] = ['ids' => $ids, 'sample' => $nSample, 'attached' => count($ids) - $nSample];
    }

    // A real property still linked to a sample homeowner would be left pointing at nobody.
    $blockers = [];
    if ($owners && $has('properties', 'owner_id')) {
        $in  = implode(',', array_fill(0, count($owners), '?'));
        $sql = "SELECT COUNT(*) FROM properties WHERE (owner_id IN ({$in})" . ($has('properties', 'previous_owner_id') ? " OR previous_owner_id IN ({$in})" : '') . ')';
        $bind = $owners;
        if ($has('properties', 'previous_owner_id')) {
            $bind = array_merge($owners, $owners);
        }
        if ($props) {
            $sql .= ' AND id NOT IN (' . implode(',', array_fill(0, count($props), '?')) . ')';
            $bind = array_merge($bind, $props);
        }
        $st = $pdo->prepare($sql);
        $st->execute($bind);
        $n = (int) $st->fetchColumn();
        if ($n > 0) {
            $blockers[] = $n . ' of your own ' . ($n === 1 ? 'property is' : 'properties are')
                . ' still linked to a sample homeowner. Change the owner of ' . ($n === 1 ? 'it' : 'each') . ' first, then remove the sample data.';
        }
    }

    return ['tables' => $tables, 'blockers' => $blockers];
}

/** @return array<int, array{table: string, label: string, sample: int, attached: int}> */
function sample_data_summary(array $plan): array
{
    $out = [];
    foreach ($plan['tables'] as $table => $info) {
        $out[] = [
            'table'    => $table,
            'label'    => SAMPLE_DATA_LABELS[$table] ?? ucfirst(str_replace('_', ' ', $table)),
            'sample'   => $info['sample'],
            'attached' => $info['attached'],
        ];
    }
    usort($out, static fn (array $a, array $b): int => ($b['sample'] + $b['attached']) <=> ($a['sample'] + $a['attached']));
    return $out;
}

/** Why sample data cannot be loaded right now, or null when it can. */
function sample_data_load_blocker(PDO $pdo): ?string
{
    $schema = sample_data_schema($pdo);
    foreach (['properties' => 'properties', 'payments' => 'payments', 'invoices' => 'invoices', 'arrears' => 'dues records'] as $table => $label) {
        if (!isset($schema[$table])) {
            continue;
        }
        if ((int) $pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn() > 0) {
            return "This HOA already has {$label}. Sample data can only be loaded into an empty HOA, so it never mixes with your real records.";
        }
    }
    return null;
}

function sample_data_error(string $code, string $message, array $extra = []): array
{
    return ['status' => 'error', 'code' => $code, 'message' => $message] + $extra;
}

function sample_data_audit(PDO $pdo, int $user_id, string $action, string $details): void
{
    if (function_exists('audit_chain_insert')) {
        try {
            audit_chain_insert($pdo, $user_id, $action, $details);
        } catch (\Throwable $e) {
            error_log('sample_data audit failed: ' . $e->getMessage());
        }
    }
}

function sample_data_release_lock(PDO $pdo): void
{
    try {
        $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([SAMPLE_DATA_LOCK]);
    } catch (\Throwable $e) {
        // The lock goes away with the connection anyway.
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// Handlers
// ─────────────────────────────────────────────────────────────────────────────

function handle_get_sample_data_status(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $registered = sample_data_registered($pdo);
    $loaded     = $registered !== [];
    $out = ['loaded' => $loaded, 'can_load' => false, 'blocked_reason' => null, 'summary' => [], 'attached_total' => 0, 'blockers' => []];

    if ($loaded) {
        $plan = sample_data_collect($pdo);
        $summary = sample_data_summary($plan);
        $out['summary']        = $summary;
        $out['attached_total'] = array_sum(array_column($summary, 'attached'));
        $out['blockers']       = $plan['blockers'];
        $at = get_setting($pdo, 'sample_data_loaded_at');
        $out['loaded_at'] = $at === false ? null : (string) $at;
    } else {
        $reason = sample_data_load_blocker($pdo);
        $out['can_load']       = $reason === null;
        $out['blocked_reason'] = $reason;
    }
    return ['status' => 'success', 'data' => $out];
}

function handle_load_sample_data(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    $got = (int) $pdo->query("SELECT GET_LOCK('" . SAMPLE_DATA_LOCK . "', 10)")->fetchColumn();
    if ($got !== 1) {
        return sample_data_error('busy', 'Sample data is being changed by someone else. Try again in a moment.');
    }
    try {
        if (sample_data_registered($pdo) !== []) {
            return sample_data_error('already_loaded', 'Sample data is already loaded.');
        }
        if (($reason = sample_data_load_blocker($pdo)) !== null) {
            return sample_data_error('not_empty', $reason);
        }

        sample_data_ensure_registry($pdo);   // DDL commits implicitly: do it before the transaction
        $pdo->beginTransaction();
        try {
            $counts = sample_data_insert($pdo, $user_id);
            $stamp  = $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
            $stamp->execute(['sample_data_loaded_at', date('Y-m-d H:i:s')]);
            $stamp->execute(['sample_data_loaded_by', (string) $user_id]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('load_sample_data failed: ' . $e->getMessage());
            return sample_data_error('load_failed', 'Could not load the sample data. Nothing was changed.');
        }

        $total = array_sum($counts);
        sample_data_audit($pdo, $user_id, 'SAMPLE_DATA_LOADED', "Loaded sample data ({$total} records). Every sample record is labelled SAMPLE and can be removed from the dashboard.");
        return [
            'status'  => 'success',
            'message' => "Sample data loaded ({$total} records). Everything is labelled SAMPLE; remove it any time from the dashboard.",
            'data'    => ['records' => $total, 'tables' => $counts],
        ];
    } finally {
        sample_data_release_lock($pdo);
    }
}

function handle_remove_sample_data(PDO $pdo, array $data, int $user_id, string $role, bool $granted): array
{
    if (empty($data['confirm'])) {
        return sample_data_error('confirm_required', 'Please confirm that you want to remove the sample data.');
    }
    $got = (int) $pdo->query("SELECT GET_LOCK('" . SAMPLE_DATA_LOCK . "', 10)")->fetchColumn();
    if ($got !== 1) {
        return sample_data_error('busy', 'Sample data is being changed by someone else. Try again in a moment.');
    }
    try {
        if (sample_data_registered($pdo) === []) {
            return sample_data_error('not_loaded', 'There is no sample data to remove.');
        }
        $plan = sample_data_collect($pdo);
        if ($plan['blockers']) {
            return sample_data_error('blocked', $plan['blockers'][0], ['blockers' => $plan['blockers']]);
        }
        $summary  = sample_data_summary($plan);
        $attached = array_sum(array_column($summary, 'attached'));
        if ($attached > 0 && empty($data['confirm_attached'])) {
            return sample_data_error(
                'attached_confirm_required',
                "{$attached} record(s) you added to sample properties will be removed too. Confirm to continue.",
                ['summary' => $summary, 'attached_total' => $attached]
            );
        }

        $removed = 0;
        $pdo->beginTransaction();
        try {
            foreach ($plan['tables'] as $table => $info) {
                foreach (array_chunk($info['ids'], 500) as $chunk) {
                    $in = implode(',', array_fill(0, count($chunk), '?'));
                    $st = $pdo->prepare("DELETE FROM `{$table}` WHERE id IN ({$in})");
                    $st->execute($chunk);
                    $removed += $st->rowCount();
                }
            }
            $pdo->exec("DELETE FROM `" . SAMPLE_DATA_REGISTRY . "`");
            $pdo->exec("DELETE FROM settings WHERE setting_key IN ('sample_data_loaded_at', 'sample_data_loaded_by')");
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('remove_sample_data failed: ' . $e->getMessage());
            return sample_data_error('remove_failed', 'Could not remove the sample data. Nothing was changed.');
        }

        sample_data_audit($pdo, $user_id, 'SAMPLE_DATA_REMOVED', "Removed sample data ({$removed} records, of which {$attached} were added to sample properties after loading).");
        return [
            'status'  => 'success',
            'message' => "Sample data removed ({$removed} records).",
            'data'    => ['removed' => $removed, 'attached' => $attached],
        ];
    } finally {
        sample_data_release_lock($pdo);
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// The sample HOA itself
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Insert the sample HOA and register every row. Runs inside the caller's transaction.
 *
 * @return array<string, int> rows created per table
 */
function sample_data_insert(PDO $pdo, int $user_id): array
{
    $counts = [];
    $reg = $pdo->prepare("INSERT IGNORE INTO `" . SAMPLE_DATA_REGISTRY . "` (table_name, row_id) VALUES (?, ?)");
    $made = static function (string $table) use ($pdo, $reg, &$counts): int {
        $id = (int) $pdo->lastInsertId();
        $reg->execute([$table, $id]);
        $counts[$table] = ($counts[$table] ?? 0) + 1;
        return $id;
    };

    $today = new DateTimeImmutable('today');
    $money = static fn (float $v): string => number_format($v, 2, '.', '');

    // Ten owners, twelve lots: two lots are unsold.
    $areas = [120, 150, 180, 200, 100, 160, 140, 220, 130, 170, 110, 190];
    $insOwner = $pdo->prepare("INSERT INTO owners (first_name, last_name, email, phone) VALUES (?, ?, ?, ?)");
    $insProp  = $pdo->prepare(
        "INSERT INTO properties (block, lot, lot_area, model, owner_id, buyers_acceptance_date, move_in_date, status)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $accepted = $today->modify('-8 months')->format('Y-m-d');
    $movedIn  = $today->modify('-7 months')->format('Y-m-d');

    $propertyIds = [];   // lot number => property id
    $ownerOf     = [];   // lot number => owner id
    foreach ($areas as $i => $area) {
        $lot = $i + 1;
        $vacant = $lot > 10;
        $ownerId = null;
        if (!$vacant) {
            $insOwner->execute(['SAMPLE', sprintf('Homeowner %02d', $lot), sprintf('sample%02d@sample.invalid', $lot), sprintf('0900 000 %04d', $lot)]);
            $ownerId = $made('owners');
        }
        $insProp->execute([
            SAMPLE_DATA_BLOCK, $lot, $money((float) $area), 'SAMPLE Model A', $ownerId,
            $vacant ? null : $accepted, $vacant ? null : $movedIn,
            $vacant ? ($lot === 12 ? 'For Sale' : 'Vacant') : 'Occupied',
        ]);
        $propertyIds[$lot] = $made('properties');
        $ownerOf[$lot]     = $ownerId;
    }

    // Three billed months. Lots 1-6 are paid up, 7-8 owe the latest month, 9-10 owe all three.
    $months = [];
    foreach ([3, 2, 1] as $back) {
        $d = $today->modify('first day of this month')->modify("-{$back} months");
        $months[] = ['m' => (int) $d->format('n'), 'y' => (int) $d->format('Y'), 'next' => $d->modify('+1 month')];
    }
    $insArrear = $pdo->prepare("INSERT INTO arrears (type, property_id, month, year, amount, status, notes) VALUES ('dues', ?, ?, ?, ?, ?, 'SAMPLE DATA')");
    $insPay = $pdo->prepare(
        "INSERT INTO payments (property_id, payment_type, amount, or_number, receipt_type, payment_method, reference_number,
                               payment_date, due_date_month, due_date_year, cashier_id, processed_by_user_id)
         VALUES (?, 'monthly_dues', ?, ?, 'OR', ?, ?, ?, ?, ?, ?, ?)"
    );
    $orSeq = 0;
    for ($lot = 1; $lot <= 10; $lot++) {
        $amount = (float) $areas[$lot - 1] * SAMPLE_DATA_DUES_RATE;
        foreach ($months as $idx => $mo) {
            $paid = $lot <= 6 || ($lot <= 8 && $idx < 2);
            $insArrear->execute([$propertyIds[$lot], $mo['m'], $mo['y'], $money($amount), $paid ? 'paid' : 'unpaid']);
            $made('arrears');
            if (!$paid) {
                continue;
            }
            $orSeq++;
            $payDate = $mo['next']->modify('+9 days');
            if ($payDate > $today) {
                $payDate = $today;
            }
            $method = $orSeq % 2 === 0 ? 'GCash' : 'Cash';
            $insPay->execute([
                $propertyIds[$lot], $money($amount), sprintf('SAMPLE-%04d', $orSeq), $method,
                $method === 'GCash' ? sprintf('SAMPLE-GC-%04d', $orSeq) : null,
                $payDate->format('Y-m-d'), $mo['m'], $mo['y'], $user_id, $user_id,
            ]);
            $made('payments');
        }
    }

    $insAnn = $pdo->prepare("INSERT INTO announcements (user_id, title, content, priority, category, is_pinned) VALUES (?, ?, ?, ?, 'general', ?)");
    foreach ([
        ['SAMPLE: Welcome to your HOA system', 'This is a sample announcement. Homeowners see announcements like this in their portal. Remove all sample data from the dashboard when you are ready to start with your own records.', 'normal', 1],
        ['SAMPLE: Water interruption notice', 'This is a sample notice. The water supply will be interrupted on Saturday from 8:00 AM to 12:00 NN for pipe repair.', 'high', 0],
    ] as [$title, $body, $priority, $pinned]) {
        $insAnn->execute([$user_id, $title, $body, $priority, $pinned]);
        $made('announcements');
    }

    $insEvent = $pdo->prepare("INSERT INTO events (title, description, event_date, event_time, location, category, created_by) VALUES (?, ?, ?, ?, ?, 'general', ?)");
    $insEvent->execute([
        'SAMPLE: Annual General Assembly', 'A sample event. Members can RSVP from the homeowner portal.',
        $today->modify('+30 days')->format('Y-m-d'), '9:00 AM', 'Clubhouse (sample)', $user_id,
    ]);
    $made('events');

    $insConcern = $pdo->prepare(
        "INSERT INTO concerns (ticket_number, property_id, owner_id, title, description, category, priority, status, resolution_notes, submitted_via, created_by, resolved_at)
         VALUES (?, ?, ?, ?, ?, 'maintenance', ?, ?, ?, 'admin', ?, ?)"
    );
    $insConcern->execute(['SAMPLE-0001', $propertyIds[2], $ownerOf[2], 'SAMPLE: Street light is out', 'A sample homeowner concern. Officers assign, comment on and resolve tickets like this.', 'medium', 'open', null, $user_id, null]);
    $made('concerns');
    $insConcern->execute(['SAMPLE-0002', $propertyIds[4], $ownerOf[4], 'SAMPLE: Garbage pick-up missed', 'A resolved sample ticket.', 'low', 'resolved', 'Sample resolution: collection rescheduled.', $user_id, $today->modify('-5 days')->format('Y-m-d H:i:s')]);
    $made('concerns');

    $insExp = $pdo->prepare(
        "INSERT INTO expenses (expense_date, category, amount, description, vendor, receipt_number, status, created_by_user_id)
         VALUES (?, ?, ?, ?, ?, ?, 'active', ?)"
    );
    foreach ([
        [-40, 'Security', 18000.00, 'SAMPLE: Security guard service', 'SAMPLE Security Agency', 'SAMPLE-EXP-0001'],
        [-25, 'Landscaping', 6500.00, 'SAMPLE: Grounds maintenance', 'SAMPLE Landscaping Co.', 'SAMPLE-EXP-0002'],
        [-10, 'Utilities', 4200.00, 'SAMPLE: Common-area electricity', 'SAMPLE Power Co.', 'SAMPLE-EXP-0003'],
    ] as [$offset, $category, $amt, $desc, $vendor, $receipt]) {
        $insExp->execute([$today->modify("{$offset} days")->format('Y-m-d'), $category, $money($amt), $desc, $vendor, $receipt, $user_id]);
        $made('expenses');
    }

    return $counts;
}
