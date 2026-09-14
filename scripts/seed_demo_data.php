<?php
declare(strict_types=1);

/**
 * ============================================================================
 *  Local test-data re-seeder  (hoaph_demo_db on XAMPP — not a public hostname)
 * ============================================================================
 *
 *  Purpose
 *  -------
 *  Wipe all owner + transactional data in the DEMO tenant and repopulate it
 *  with a realistic, fully-interconnected dataset that exercises every major
 *  module: owners, arrears, payments (with double-entry journal postings),
 *  SOA/standing, delinquency, construction bonds + refunds/forfeiture,
 *  membership fees, car stickers, discounts, payment terms, violations/fines,
 *  property transfers/pasalo, tenants, concerns, maintenance, facility
 *  bookings, operating expenses, budget, announcements/events, gate activity,
 *  homeowner portal accounts, property timelines and a tamper-evident audit log.
 *
 *  Scope (per user decision)
 *  -------------------------
 *   KEEP  : the lot map (properties block/lot/lot_area/model) + config tables
 *           (settings, lookup_values, chart_of_accounts, products_services,
 *            product_variants, users, schema_migrations, soa_templates,
 *            permit_document_requirements, permit_workflow_steps, facilities).
 *   WIPE  : owners + every transactional / content table, then rebuild.
 *
 *  Determinism
 *  -----------
 *  Uses a seeded LCG so repeated runs against the same schema produce the
 *  same dataset. "Now" is pinned to 2026-07-08; last fully-billed month is
 *  2026-06 (billing offset = prior), independent of the machine clock.
 *
 *  Usage
 *  -----
 *    HOAPH_APP_PHP=/var/www/hoaph-app/php \
 *    HOAPH_SEED_CONFIG=/etc/hoaph-saas/tenants/hoaph_demo.php \
 *    php seed_demo_data.php --yes
 *
 *  Locally:
 *    HOAPH_APP_PHP="C:/xampp/htdocs/hoaph/app/php" php seed_demo_data.php --yes
 *    (defaults to localhost/root/hoaph_demo_db when HOAPH_SEED_CONFIG unset)
 *
 *  Refuses to run unless --yes is passed AND the target DB name contains
 *  "demo" (guard against pointing at a live tenant by accident).
 * ============================================================================
 */

date_default_timezone_set('Asia/Manila');
error_reporting(E_ALL);
ini_set('display_errors', '1');

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script is CLI-only.\n");
}

// ─── Confirmation guard ─────────────────────────────────────────────────────
$argv = $_SERVER['argv'] ?? [];
if (!in_array('--yes', $argv, true)) {
    fwrite(STDERR, "Refusing to run without --yes (this wipes demo data).\n");
    exit(2);
}

// ─── Resolve app helper dir + DB config ─────────────────────────────────────
$APP_PHP = getenv('HOAPH_APP_PHP') ?: (__DIR__ . '/../app/php');
$APP_PHP = rtrim(str_replace('\\', '/', $APP_PHP), '/');
if (!is_dir($APP_PHP)) {
    fwrite(STDERR, "HOAPH_APP_PHP not found: {$APP_PHP}\n");
    exit(1);
}

$cfgPath = getenv('HOAPH_SEED_CONFIG') ?: '';
if ($cfgPath !== '' && is_file($cfgPath)) {
    $cfg = require $cfgPath;
} else {
    $cfg = [
        'db_host'    => '127.0.0.1',
        'db_name'    => 'hoaph_demo_db',
        'db_user'    => 'root',
        'db_pass'    => '',
        'db_charset' => 'utf8mb4',
    ];
}

if (stripos((string)$cfg['db_name'], 'demo') === false) {
    fwrite(STDERR, "SAFETY STOP: target DB '{$cfg['db_name']}' does not contain 'demo'. Aborting.\n");
    exit(1);
}

$dsn = sprintf('mysql:host=%s;dbname=%s;charset=%s', $cfg['db_host'], $cfg['db_name'], $cfg['db_charset'] ?? 'utf8mb4');
$pdo = new PDO($dsn, $cfg['db_user'], $cfg['db_pass'], [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
]);
$pdo->exec("SET time_zone = '+08:00'");

// ─── App helpers (reuse real billing + accounting logic) ────────────────────
require_once $APP_PHP . '/modules/billing_catalog.php';
require_once $APP_PHP . '/database.php';
require_once $APP_PHP . '/modules/calculations.php';
require_once $APP_PHP . '/audit_chain.php';

// database.php's get_db_connection() is unused here; we inject $pdo directly
// into the standalone helpers we call (all take $pdo as first arg).

fwrite(STDERR, "Target DB: {$cfg['db_name']} @ {$cfg['db_host']}\n");

// ============================================================================
//  Deterministic RNG + small helpers
// ============================================================================
$RNG_STATE = 20260708;
function rng(): float {
    global $RNG_STATE;
    $RNG_STATE = ($RNG_STATE * 1103515245 + 12345) & 0x7fffffff;
    return $RNG_STATE / 0x7fffffff;
}
function rint(int $a, int $b): int { return $a + (int) floor(rng() * ($b - $a + 1)); }
function pick(array $a) { return $a[rint(0, count($a) - 1)]; }
function chance(float $p): bool { return rng() < $p; }
function money($v): string { return number_format((float)$v, 2, '.', ''); }
function weighted(array $map): string {
    // $map: value => weight
    $total = array_sum($map); $r = rng() * $total; $acc = 0.0;
    foreach ($map as $k => $w) { $acc += $w; if ($r <= $acc) return (string)$k; }
    return (string) array_key_first($map);
}

// Reference "today" for the demo (mid-July 2026). Last billed month = 2026-06.
const REF_TODAY   = '2026-07-08';
const BILL_END_Y  = 2026;
const BILL_END_M  = 6;

// Demo staff user ids (kept table `users`)
$U = [];
foreach ($pdo->query("SELECT id, role FROM users") as $r) { $U[$r['role']][] = (int)$r['id']; }
$USER_ADMIN     = $U['superadmin'][0] ?? ($U['admin'][0] ?? 1);
$USER_CASHIER   = $U['cashier'][0]   ?? $USER_ADMIN;
$USER_STAFF     = $U['staff'][0]     ?? $USER_ADMIN;
$USER_GUARD     = $U['guard'][0]     ?? $USER_ADMIN;
$USER_AUDITOR   = $U['auditor'][0]   ?? $USER_ADMIN;
$USER_TREASURER = $U['treasurer'][0] ?? $USER_ADMIN;

// ============================================================================
//  Filipino name pools
// ============================================================================
$FIRST_M = ['Jose','Antonio','Ricardo','Miguel','Fernando','Carlos','Eduardo','Ramon','Manuel','Andres','Roberto','Danilo','Rodel','Emmanuel','Noel','Arturo','Benjamin','Cesar','Diego','Francisco','Gerardo','Hector','Ignacio','Joaquin','Leonardo','Marcelo','Nestor','Onofre','Rafael','Vicente'];
$FIRST_F = ['Elena','Sofia','Grace','Lourdes','Carla','Maria','Ana','Rosa','Teresa','Cristina','Divina','Angelica','Beatriz','Corazon','Dolores','Esperanza','Fe','Gloria','Imelda','Josefina','Katrina','Liza','Marites','Nenita','Olivia','Patricia','Regina','Susana','Trinidad','Yolanda'];
$LAST = ['Dela Cruz','Bautista','Villanueva','Ramos','Fernandez','Mendoza','Aquino','Lim','Reyes','Santos','Garcia','Torres','Gonzales','Rivera','Domingo','Castillo','Navarro','Salvador','Aguilar','Pascual','Del Rosario','Manalo','Ocampo','Padilla','Quinto','Rosales','Tolentino','Uy','Velasco','Yap','Abad','Bacani','Cabrera','Dizon','Espiritu','Flores','Galang','Hernandez','Ilagan','Jimenez'];
$STREETS = ['Sampaguita St','Ilang-Ilang Ave','Camia Rd','Dahlia Loop','Everlasting St','Gumamela Ave','Jasmine St','Kalachuchi Rd','Lantana Loop','Magnolia Ave','Narra St','Orchid Rd','Rosal St','Santan Ave'];

function make_name(bool $female = false): array {
    global $FIRST_M, $FIRST_F, $LAST;
    $fn = $female ? pick($FIRST_F) : pick($FIRST_M);
    return [$fn, pick($LAST)];
}

// ============================================================================
//  Journal posting (per-year sequential numbering; reuses COA resolvers)
// ============================================================================
$JE_SEQ = [];   // year => counter
$JE_STMT = $pdo->prepare(
    "INSERT INTO journal_entries (entry_no, entry_date, description, reference, entry_type,
        source_type, source_id, status, posted_at, posted_by, created_by, created_at)
     VALUES (?,?,?,?,?,?,?, 'posted', ?, ?, ?, ?)"
);
$JL_STMT = $pdo->prepare(
    "INSERT INTO journal_lines (journal_entry_id, account_id, debit, credit, description)
     VALUES (?,?,?,?,?)"
);
function post_je(PDO $pdo, string $date, string $desc, ?string $ref, string $entryType,
                 string $sourceType, ?int $sourceId, array $lines, int $userId): int {
    global $JE_SEQ, $JE_STMT, $JL_STMT;
    $year = (int) substr($date, 0, 4);
    $JE_SEQ[$year] = ($JE_SEQ[$year] ?? 0) + 1;
    $entryNo = sprintf('JE-%d-%04d', $year, $JE_SEQ[$year]);
    $ts = $date . ' ' . sprintf('%02d:%02d:00', rint(8, 16), rint(0, 59));
    $JE_STMT->execute([$entryNo, $date, $desc, $ref, $entryType, $sourceType, $sourceId, $ts, $userId, $userId, $ts]);
    $jeId = (int) $pdo->lastInsertId();
    foreach ($lines as $ln) {
        $JL_STMT->execute([$jeId, (int)$ln['account_id'], money($ln['debit'] ?? 0), money($ln['credit'] ?? 0), $ln['description'] ?? $desc]);
    }
    return $jeId;
}

// COA id cache
$COA = [];
foreach ($pdo->query("SELECT id, code FROM chart_of_accounts") as $r) { $COA[$r['code']] = (int)$r['id']; }
function acct(string $code): int { global $COA; return $COA[$code] ?? 0; }

// ============================================================================
//  Backdated audit log + property events (collected, flushed at end)
// ============================================================================
$AUDIT = [];   // [ts, user_id, action, details]
function audit(int $userId, string $action, string $details, string $ts): void {
    global $AUDIT;
    $AUDIT[] = [$ts, $userId, $action, $details];
}
$EV_STMT = null;
function prop_event(PDO $pdo, int $propId, string $type, string $desc, int $userId, ?int $refId, string $date): void {
    global $EV_STMT;
    if ($EV_STMT === null) {
        $EV_STMT = $pdo->prepare(
            "INSERT INTO property_events (property_id, event_date, event_type, description, user_id, reference_id)
             VALUES (?,?,?,?,?,?)"
        );
    }
    $ts = $date . ' ' . sprintf('%02d:%02d:00', rint(8, 17), rint(0, 59));
    $EV_STMT->execute([$propId, $ts, $type, $desc, $userId, $refId]);
}

// ============================================================================
//  Payment recorder (payment row + FIFO arrears allocation + JE + event + audit)
// ============================================================================
$OR_SEQ = 1000; $AR_SEQ = 5000;
$PAY_STMT = $pdo->prepare(
    "INSERT INTO payments (property_id, payment_type, amount, or_number, receipt_type, payment_method,
        reference_number, payment_date, due_date_month, due_date_year, cashier_id, processed_by_user_id, created_at, journal_entry_id)
     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
);
function next_or(): string { global $OR_SEQ; $OR_SEQ++; return 'OR-2026-' . str_pad((string)$OR_SEQ, 5, '0', STR_PAD_LEFT); }
function next_ar(): string { global $AR_SEQ; $AR_SEQ++; return 'AR-2026-' . str_pad((string)$AR_SEQ, 5, '0', STR_PAD_LEFT); }

function ref_for(string $method): ?string {
    if ($method === 'Cash') return null;
    if ($method === 'GCash') return 'GC' . rint(100000000, 999999999);
    if ($method === 'Check') return 'CHK' . rint(10000, 99999);
    if ($method === 'Bank Transfer' || $method === 'Online') return 'BT' . rint(10000000, 99999999);
    return null;
}

/**
 * Record a payment and post its journal entry. Returns payment id.
 * $receipt: 'OR' or 'AR'. $revenueCode overrides the resolved revenue account.
 */
function record_payment(PDO $pdo, int $propId, string $type, float $amount, string $date,
                        string $method, string $receipt, string $recNum, int $cashierId,
                        string $desc, ?string $revenueOverride = null, ?int $dueM = null, ?int $dueY = null): int {
    global $PAY_STMT;
    $ref = ref_for($method);
    $PAY_STMT->execute([$propId, $type, money($amount), $recNum, $receipt, $method, $ref, $date, $dueM, $dueY, $cashierId, $cashierId, $date . ' 12:00:00', null]);
    $payId = (int) $pdo->lastInsertId();

    // Journal entry: debit cash/bank, credit revenue/liability
    $cashId = get_cash_account_id($pdo, $method) ?: acct('1100');
    $revId  = $revenueOverride ? acct($revenueOverride) : (get_revenue_account_for_payment_type($pdo, $type) ?: acct('4500'));
    $jeId = post_je($pdo, $date, $desc, $recNum, 'auto', 'payment', $payId, [
        ['account_id' => $cashId, 'debit' => $amount, 'credit' => 0, 'description' => $desc],
        ['account_id' => $revId,  'debit' => 0, 'credit' => $amount, 'description' => $desc],
    ], $cashierId);
    $pdo->prepare("UPDATE payments SET journal_entry_id = ? WHERE id = ?")->execute([$jeId, $payId]);
    return $payId;
}

echo "Connected. Beginning re-seed of {$cfg['db_name']}...\n";

// ============================================================================
//  PHASE 1 — WIPE (keep lot map + config; truncate everything else)
// ============================================================================
$KEEP = [
    'properties', 'settings', 'lookup_values', 'chart_of_accounts',
    'products_services', 'product_variants', 'users', 'schema_migrations',
    'soa_templates', 'permit_document_requirements', 'permit_workflow_steps',
    'facilities',
];
$allTables = $pdo->query(
    "SELECT table_name FROM information_schema.tables
     WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'"
)->fetchAll(PDO::FETCH_COLUMN);

$pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
$wiped = 0;
foreach ($allTables as $t) {
    if (in_array($t, $KEEP, true)) continue;
    $pdo->exec("TRUNCATE TABLE `{$t}`");
    $wiped++;
}
// Reset owner + transactional columns on the retained lot map
$pdo->exec("
    UPDATE properties SET
        owner_id = NULL, previous_owner_id = NULL,
        buyers_acceptance_date = NULL, move_in_date = NULL,
        status = 'Vacant', is_pasalo = 0, assumed_by_name = NULL,
        consolidated_with_id = NULL,
        membership_fee_paid = 0, membership_fee_paid_date = NULL, membership_fee_or_number = NULL,
        acquired_by_developer = 0
");
$pdo->exec("SET FOREIGN_KEY_CHECKS = 1");
echo "  Wiped {$wiped} tables; kept " . count($KEEP) . " (lot map + config).\n";

// Everything below runs in one transaction for speed + atomicity.
$pdo->beginTransaction();

// ============================================================================
//  PHASE 2 — OWNERS + PROFILES over the retained lot map
// ============================================================================
$props = $pdo->query("SELECT id, block, lot, lot_area FROM properties ORDER BY CAST(block AS UNSIGNED), CAST(lot AS UNSIGNED)")->fetchAll();
$nProps = count($props);
echo "  Lot map: {$nProps} properties.\n";

$insOwner = $pdo->prepare("INSERT INTO owners (first_name, last_name, email, phone, created_at) VALUES (?,?,?,?,?)");
$insArr   = $pdo->prepare("INSERT INTO arrears (type, property_id, month, year, amount, status, notes) VALUES ('dues', ?, ?, ?, ?, 'unpaid', ?)");

// Dues product (per_sqm x 8.00)
$duesProd = get_active_dues_product($pdo);
$duesType = $duesProd['pricing_type'];
$duesRate = (string)$duesProd['unit_amount'];

/** Generate dues arrears from acceptance month..2026-06 (deterministic). Returns [[id,month,year,amount],...] oldest first. */
function gen_arrears(PDO $pdo, int $propId, string $acceptDate, string $lotArea): array {
    global $insArr, $duesType, $duesRate;
    $dt = new DateTime($acceptDate);
    $m = (int)$dt->format('n'); $y = (int)$dt->format('Y'); $accDay = (int)$dt->format('j');
    // HOA billing starts 2024-01
    if ($y < 2024) { $y = 2024; $m = 1; $accDay = 1; }
    $full = calculate_dues_amount($duesType, $duesRate, $lotArea);
    $rows = [];
    while ($y < BILL_END_Y || ($y === BILL_END_Y && $m <= BILL_END_M)) {
        $amt = $full; $note = null;
        if ($m === (int)(new DateTime($acceptDate))->format('n') && $y === (int)(new DateTime($acceptDate))->format('Y') && $accDay > 1) {
            $dim = (int)date('t', mktime(0, 0, 0, $m, 1, $y));
            $rem = $dim - $accDay + 1;
            $amt = bcdiv(bcmul($full, (string)$rem, 4), (string)$dim, 2);
            $note = "Pro-rated: {$rem}/{$dim} days";
        }
        $insArr->execute([$propId, $m, $y, $amt, $note]);
        $rows[] = ['id' => (int)$pdo->lastInsertId(), 'month' => $m, 'year' => $y, 'amount' => $amt];
        $m++; if ($m > 12) { $m = 1; $y++; }
    }
    return $rows;
}

/** Pay the oldest $count arrears of a property (marks them paid) in realistic batches; posts payments+JE+events+audit. */
function pay_arrears(PDO $pdo, int $propId, array $arrears, int $payCount, string $blk, string $lot): array {
    global $USER_CASHIER;
    $paid = array_slice($arrears, 0, max(0, $payCount));
    $i = 0; $lastDate = null; $total = 0.0;
    while ($i < count($paid)) {
        $chunk = min(pick([1, 1, 2, 2, 3]), count($paid) - $i);
        $batch = array_slice($paid, $i, $chunk);
        $sum = 0.0; $lastM = 1; $lastY = 2024;
        foreach ($batch as $a) {
            $sum += (float)$a['amount'];
            $pdo->prepare("UPDATE arrears SET status='paid' WHERE id=?")->execute([$a['id']]);
            $lastM = $a['month']; $lastY = $a['year'];
        }
        // Payment date: shortly after the last covered month, clamped to <= ref today
        $payTs = mktime(0, 0, 0, $lastM, rint(3, 26), $lastY);
        if ($lastM === 12) { $payTs = mktime(0, 0, 0, 12, rint(3, 26), $lastY); }
        else { $payTs = mktime(0, 0, 0, $lastM + 1, rint(2, 15), $lastY); }
        $pd = date('Y-m-d', $payTs);
        if ($pd > REF_TODAY) $pd = REF_TODAY;
        $method = weighted(['Cash' => 45, 'GCash' => 35, 'Bank Transfer' => 12, 'Check' => 5, 'Online' => 3]);
        $or = next_or();
        $desc = "Payment received: Monthly Dues - Blk {$blk} Lot {$lot} (OR# {$or})";
        $payId = record_payment($pdo, $propId, 'monthly_dues', $sum, $pd, $method, 'OR', $or, $USER_CASHIER, $desc, '4100', $lastM, $lastY);
        prop_event($pdo, $propId, 'PAYMENT_RECEIVED', 'Payment of ' . money($sum) . " received for dues (OR# {$or})", $USER_CASHIER, $payId, $pd);
        audit($USER_CASHIER, 'PAYMENT_PROCESS', "Processed payment of " . money($sum) . " for property ID: {$propId} (OR# {$or})", $pd . ' 12:05:00');
        $lastDate = $pd; $total += $sum;
        $i += $chunk;
    }
    return ['last_date' => $lastDate, 'total' => $total];
}

// Reserve a spread of lots for featured, story-driven scenarios
$FEATURED_COUNT = 26;
$featuredIdx = [];
$step = max(1, intdiv($nProps, $FEATURED_COUNT));
for ($k = 0; $k < $FEATURED_COUNT; $k++) { $featuredIdx[$k * $step] = true; }

// Standing profiles for the bulk of owners
$PROFILE_W = ['paid_full' => 42, 'paid_advance' => 8, 'behind_1_2' => 20, 'delinquent' => 15, 'on_terms' => 5, 'new_2026' => 10];

$ownedProps = [];   // property_id => ['owner_id','block','lot','lot_area','profile','arrears','accept']
$stats = ['owned' => 0, 'vacant' => 0, 'arrears' => 0, 'payments_before' => 0];

$emailSeq = 0;
foreach ($props as $idx => $p) {
    $pid = (int)$p['id']; $blk = (string)$p['block']; $lot = (string)$p['lot']; $area = money($p['lot_area']);
    $isFeatured = isset($featuredIdx[$idx]);

    // Vacancy: ~16% of non-featured lots stay unsold/developer/for-sale
    if (!$isFeatured && chance(0.16)) {
        $st = weighted(['Vacant' => 55, 'Lot Only' => 25, 'For Sale' => 12, 'Under Construction' => 8]);
        if ($st === 'Vacant' && chance(0.4)) {
            $pdo->prepare("UPDATE properties SET status='Vacant', acquired_by_developer=1 WHERE id=?")->execute([$pid]);
        } else {
            $pdo->prepare("UPDATE properties SET status=? WHERE id=?")->execute([$st, $pid]);
        }
        $stats['vacant']++;
        continue;
    }

    // Owner
    $female = chance(0.5);
    [$fn, $ln] = make_name($female);
    $emailSeq++;
    $email = strtolower(str_replace([' ', "'"], ['.', ''], "{$fn}.{$ln}")) . $emailSeq . '@demomail.hoaph.site';
    $phone = '09' . rint(150000000, 999999999);
    // acceptance date created before arrears
    $insOwner->execute([$fn, $ln, $email, $phone, '2023-06-01 09:00:00']);
    $oid = (int)$pdo->lastInsertId();

    $profile = $isFeatured ? 'featured' : weighted($PROFILE_W);

    // Acceptance date by profile
    if ($profile === 'new_2026') {
        $accept = sprintf('2026-%02d-%02d', rint(1, 5), rint(1, 27));
    } elseif ($isFeatured) {
        $accept = sprintf('2024-%02d-%02d', rint(1, 6), rint(1, 27));  // featured have long history
    } else {
        $yy = weighted(['2024' => 34, '2025' => 45, '2026' => 21]);
        if ($yy === '2026') $accept = sprintf('2026-%02d-%02d', rint(1, 4), rint(1, 27));
        elseif ($yy === '2025') $accept = sprintf('2025-%02d-%02d', rint(1, 12), rint(1, 27));
        else $accept = sprintf('2024-%02d-%02d', rint(1, 12), rint(1, 27));
    }
    $moveIn = date('Y-m-d', strtotime($accept . ' +' . rint(5, 40) . ' days'));

    $status = 'Occupied';
    $pdo->prepare("UPDATE properties SET owner_id=?, buyers_acceptance_date=?, move_in_date=?, status=? WHERE id=?")
        ->execute([$oid, $accept, $moveIn, $status, $pid]);
    prop_event($pdo, $pid, 'OWNERSHIP', "Lot acquired by {$fn} {$ln} (buyer's acceptance {$accept})", $USER_ADMIN, $oid, $accept);
    audit($USER_ADMIN, 'PROPERTY_UPDATE', "Assigned owner {$fn} {$ln} to Blk {$blk} Lot {$lot}", $accept . ' 10:00:00');

    // Arrears
    $arr = gen_arrears($pdo, $pid, $accept, $area);
    $stats['arrears'] += count($arr);
    $n = count($arr);

    // Decide how many months to pay for this profile
    $prof = $isFeatured ? 'featured' : $profile;
    if ($prof === 'featured') {
        // featured handled below; default to fully-paid baseline here, overridden later
        $payN = $n;
    } elseif ($prof === 'paid_full' || $prof === 'paid_advance') {
        $payN = $n;
    } elseif ($prof === 'new_2026') {
        $payN = max(0, $n - rint(0, 1));
    } elseif ($prof === 'behind_1_2') {
        $payN = max(0, $n - rint(1, 2));
    } elseif ($prof === 'delinquent') {
        $payN = max(0, $n - rint(3, min($n, 9)));
    } elseif ($prof === 'on_terms') {
        $payN = max(0, $n - rint(3, min($n, 8)));
    } else {
        $payN = $n;
    }

    $ownedProps[$pid] = [
        'owner_id' => $oid, 'block' => $blk, 'lot' => $lot, 'lot_area' => $area,
        'profile' => $prof, 'arrears' => $arr, 'accept' => $accept, 'first' => $fn, 'last' => $ln,
        'email' => $email, 'phone' => $phone, 'female' => $female, 'payN' => $payN, 'n' => $n,
    ];
    $stats['owned']++;
}
echo "  Owners: {$stats['owned']} owned, {$stats['vacant']} vacant/other. Dues arrears rows: {$stats['arrears']}.\n";
$ANY_PROP = array_key_first($ownedProps);   // representative lot for common-area maintenance

// ============================================================================
//  PHASE 3 — DUES PAYMENTS for the bulk (non-featured) owners
// ============================================================================
$payCountTotal = 0;
foreach ($ownedProps as $pid => $o) {
    if ($o['profile'] === 'featured') continue;
    $res = pay_arrears($pdo, $pid, $o['arrears'], $o['payN'], $o['block'], $o['lot']);

    // paid_advance: extra overpayment beyond billed months -> advance credit
    if ($o['profile'] === 'paid_advance') {
        $months = rint(2, 4);
        $full = calculate_dues_amount($duesType, $duesRate, $o['lot_area']);
        $adv = (float)$full * $months;
        $pd = REF_TODAY;
        $or = next_or();
        $desc = "Advance dues ({$months} mo) - Blk {$o['block']} Lot {$o['lot']} (OR# {$or})";
        $payId = record_payment($pdo, $pid, 'monthly_dues', $adv, $pd, weighted(['GCash' => 5, 'Bank Transfer' => 3, 'Cash' => 2]), 'OR', $or, $USER_CASHIER, $desc, '4100');
        prop_event($pdo, $pid, 'PAYMENT_RECEIVED', "Advance dues payment of " . money($adv) . " ({$months} months) received (OR# {$or})", $USER_CASHIER, $payId, $pd);
        audit($USER_CASHIER, 'PAYMENT_PROCESS', "Advance dues " . money($adv) . " for property ID: {$pid}", $pd . ' 11:00:00');
    }
    $payCountTotal++;
}
echo "  Bulk dues payments simulated for {$payCountTotal} owners.\n";

// ============================================================================
//  PHASE 4 — Reusable scenario helpers
// ============================================================================
$CP_SEQ = 0; $TKT_SEQ = 0; $MR_SEQ = 0; $STK_SEQ = 0;

function membership_payment(PDO $pdo, int $pid, array $o, string $date): void {
    global $USER_CASHIER;
    $amt = bcmul($o['lot_area'], '32.00', 2);   // MEMBERSHIP_FEE per_sqm x 32
    $or = next_or();
    $desc = "Payment received: Membership Fee - Blk {$o['block']} Lot {$o['lot']} (OR# {$or})";
    $payId = record_payment($pdo, $pid, 'membership_fee', (float)$amt, $date, weighted(['Cash' => 5, 'GCash' => 4, 'Bank Transfer' => 2]), 'OR', $or, $USER_CASHIER, $desc, '4300');
    $pdo->prepare("UPDATE properties SET membership_fee_paid=1, membership_fee_paid_date=?, membership_fee_or_number=? WHERE id=?")
        ->execute([$date, $or, $pid]);
    prop_event($pdo, $pid, 'MEMBERSHIP_FEE_PAID', "Membership fee paid (OR# {$or})", $USER_CASHIER, $payId, $date);
    audit($USER_CASHIER, 'PAYMENT_PROCESS', "Membership fee " . $amt . " for property ID: {$pid} (OR# {$or})", $date . ' 11:30:00');
}

function car_sticker(PDO $pdo, int $pid, array $o, string $kind /* 4wheel|2wheel */, string $date): void {
    global $USER_CASHIER, $STK_SEQ, $FIRST_M;
    $amt = $kind === '4wheel' ? 200.00 : 150.00;
    $STK_SEQ++;
    $makes = ['Toyota Vios','Honda City','Mitsubishi Mirage','Toyota Fortuner','Ford Ranger','Honda Click','Yamaha Mio','Suzuki Raider','Nissan Navara','Toyota Innova'];
    $colors = ['White','Silver','Black','Red','Blue','Grey'];
    $plate = strtoupper(substr(pick(['ABC','NBM','DAX','GHK','TRP','WXY']), 0, 3)) . ' ' . rint(1000, 9999);
    $stickerNo = 'CS-2026-' . str_pad((string)$STK_SEQ, 4, '0', STR_PAD_LEFT);
    $pdo->prepare("INSERT INTO car_stickers (property_id, sticker_number, plate_number, vehicle_make_model, vehicle_color, year_issued, created_at) VALUES (?,?,?,?,?,?,?)")
        ->execute([$pid, $stickerNo, $plate, pick($makes), pick($colors), 2026, $date . ' 10:00:00']);
    $ptype = 'car_sticker_' . $kind;
    $or = next_or();
    $desc = "Payment received: Car Sticker ({$kind}) - Blk {$o['block']} Lot {$o['lot']} (OR# {$or})";
    $payId = record_payment($pdo, $pid, $ptype, $amt, $date, weighted(['Cash' => 7, 'GCash' => 3]), 'OR', $or, $USER_CASHIER, $desc, '4500');
    prop_event($pdo, $pid, 'CAR_STICKER_PAID', "Car sticker ({$kind}) {$stickerNo} issued (OR# {$or})", $USER_CASHIER, $payId, $date);
}

/** Create a construction permit for $bondType at a given pipeline $status. Handles bond payment, refund, forfeiture. */
function bond_permit(PDO $pdo, int $pid, array $o, string $bondType, string $status, string $startDate, array $opts = []): array {
    global $USER_ADMIN, $USER_STAFF, $CP_SEQ;
    $CP_SEQ++;
    $permitNo = 'CP-2026-' . str_pad((string)$CP_SEQ, 3, '0', STR_PAD_LEFT);
    $bondAmt = $bondType === 'interior' ? 10000.00 : 25000.00;
    $permitType = $bondType === 'interior' ? pick(['minor_renovation', 'minor_renovation', 'major_renovation']) : pick(['major_renovation', 'new_construction']);
    $projects = [
        'interior' => ['Interior bathroom retiling and waterproofing', 'Kitchen cabinetry and interior partition', 'Interior repainting and flooring upgrade', 'Master bedroom interior renovation'],
        'exterior' => ['Perimeter fence and gate construction', 'Two-storey house extension', 'Carport and facade renovation', 'Roof deck and exterior wall works'],
    ];
    $contractors = ['JRC Builders', 'Vista Construction Services', 'MRB Contractors', 'Pinnacle Homes Dev', 'Solid Ground Builders'];
    $endDate = date('Y-m-d', strtotime($startDate . ' +' . rint(30, 120) . ' days'));
    $approvedBy = null; $approvedAt = null; $paymentId = null; $refundId = null;
    $st = $status;
    $delinqClear = 1;

    // Bond payment happens once the permit reaches awaiting_payment-cleared stages
    $paidStages = ['active', 'bond_released'];
    $forfeit = !empty($opts['forfeit']);
    $payDate = date('Y-m-d', strtotime($startDate . ' +' . rint(2, 10) . ' days'));

    if (in_array($st, $paidStages, true) || $forfeit) {
        $ar = next_ar();
        $ptype = 'construction_bond_' . $bondType;
        $desc = "Bond received: " . ucfirst($bondType) . " construction bond - Blk {$o['block']} Lot {$o['lot']} (AR# {$ar})";
        $paymentId = record_payment($pdo, $pid, $ptype, $bondAmt, $payDate, weighted(['Cash' => 4, 'Bank Transfer' => 4, 'Check' => 2]), 'AR', $ar, $USER_ADMIN, $desc, null);
        prop_event($pdo, $pid, 'BOND_PAID', ucfirst($bondType) . " construction bond paid (AR# {$ar})", $USER_ADMIN, $paymentId, $payDate);
        audit($USER_ADMIN, 'BOND_PAYMENT', "Construction bond ({$bondType}) " . money($bondAmt) . " received for property ID: {$pid} (AR# {$ar})", $payDate . ' 14:00:00');
        $approvedBy = $USER_ADMIN;
        $approvedAt = date('Y-m-d H:i:s', strtotime($payDate . ' +' . rint(1, 5) . ' days'));
    }

    $pdo->prepare(
        "INSERT INTO construction_permits
         (permit_number, property_id, bond_type_code, permit_type, project_description, contractor_name, contractor_contact,
          estimated_start_date, estimated_end_date, status, approved_by, approved_at, payment_id, bond_amount,
          delinquency_clear, neighbor_consent_required, neighbor_consent_received, gate_passes_generated,
          working_hours_start, working_hours_end, working_days, completion_inspected, submitted_via, created_by, created_at)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?, '07:00:00','17:00:00','Mon,Tue,Wed,Thu,Fri,Sat', ?, 'admin', ?, ?)"
    )->execute([
        $permitNo, $pid, $bondType, $permitType, pick($projects[$bondType]), pick($contractors), '0917' . rint(1000000, 9999999),
        $startDate, $endDate, $st, $approvedBy, $approvedAt, $paymentId, money($bondAmt),
        $delinqClear, ($bondType === 'exterior' ? 1 : 0), ($bondType === 'exterior' ? 1 : 0), (in_array($st, $paidStages, true) ? 1 : 0),
        ($st === 'bond_released' ? 1 : 0), $USER_ADMIN, $startDate . ' 09:00:00',
    ]);
    $permitId = (int)$pdo->lastInsertId();
    audit($USER_ADMIN, 'PERMIT_CREATE', "Construction permit {$permitNo} ({$bondType}, {$permitType}) created for property ID: {$pid} — status {$st}", $startDate . ' 09:05:00');

    // Bond released (completed + refunded)
    if ($st === 'bond_released' && $paymentId) {
        $deduct = pick([0, 0, 200, 300, 500, 600]);
        $refundAmt = $bondAmt - $deduct;
        $refDate = date('Y-m-d', strtotime($endDate . ' +' . rint(3, 20) . ' days'));
        if ($refDate > REF_TODAY) $refDate = REF_TODAY;
        $note = $deduct > 0
            ? "Released after final inspection; PHP {$deduct} deducted for site cleanup/repainting."
            : "Released in full after works passed final inspection.";
        $pdo->prepare("INSERT INTO refunds (payment_id, property_id, refund_amount, type, processed_by_user_id, refund_date, notes) VALUES (?,?,?,?,?,?,?)")
            ->execute([$paymentId, $pid, money($refundAmt), 'refund', $USER_ADMIN, $refDate, $note]);
        $refundId = (int)$pdo->lastInsertId();
        $cashCode = weighted(['1100' => 3, '1200' => 7]);
        post_je($pdo, $refDate, "Bond refund: " . ucfirst($bondType) . " - Blk {$o['block']} Lot {$o['lot']} (permit {$permitNo})", 'REFUND-' . $refundId, 'standard', 'manual', $refundId, [
            ['account_id' => acct('2200'), 'debit' => $refundAmt, 'credit' => 0, 'description' => 'Refundable bond released'],
            ['account_id' => acct($cashCode), 'debit' => 0, 'credit' => $refundAmt, 'description' => 'Bond refund disbursed'],
        ], $USER_ADMIN);
        if ($deduct > 0) {
            // small deduction recognized as other revenue
            post_je($pdo, $refDate, "Bond deduction (cleanup) - permit {$permitNo}", 'REFUND-' . $refundId, 'standard', 'manual', $refundId, [
                ['account_id' => acct('2200'), 'debit' => $deduct, 'credit' => 0, 'description' => 'Bond deduction'],
                ['account_id' => acct('4500'), 'debit' => 0, 'credit' => $deduct, 'description' => 'Bond deduction income'],
            ], $USER_ADMIN);
        }
        $pdo->prepare("UPDATE construction_permits SET refund_id=?, completion_inspected=1, completion_inspected_at=?, actual_end_date=? WHERE id=?")
            ->execute([$refundId, $refDate . ' 10:00:00', $endDate, $permitId]);
        prop_event($pdo, $pid, 'BOND_REFUNDED', "Construction bond refund of " . money($refundAmt) . " released (permit {$permitNo})", $USER_ADMIN, $refundId, $refDate);
        audit($USER_ADMIN, 'BOND_REFUND', "Bond refund " . money($refundAmt) . " released for property ID: {$pid} (permit {$permitNo})", $refDate . ' 10:05:00');
    }

    // Forfeiture (bond kept as income, permit cancelled)
    if ($forfeit && $paymentId) {
        $fdate = date('Y-m-d', strtotime($endDate . ' +' . rint(10, 40) . ' days'));
        if ($fdate > REF_TODAY) $fdate = REF_TODAY;
        post_je($pdo, $fdate, "Bond FORFEITED (abandoned works) - Blk {$o['block']} Lot {$o['lot']} (permit {$permitNo})", 'FORFEIT-' . $permitId, 'standard', 'manual', $permitId, [
            ['account_id' => acct('2200'), 'debit' => $bondAmt, 'credit' => 0, 'description' => 'Forfeited bond liability cleared'],
            ['account_id' => acct('4500'), 'debit' => 0, 'credit' => $bondAmt, 'description' => 'Forfeited bond recognized as income'],
        ], $USER_ADMIN);
        $pdo->prepare("UPDATE construction_permits SET status='cancelled', rejection_reason=? WHERE id=?")
            ->execute(['Works abandoned; bond forfeited per HOA construction guidelines.', $permitId]);
        prop_event($pdo, $pid, 'BOND_FORFEITED', "Construction bond of " . money($bondAmt) . " forfeited — works abandoned (permit {$permitNo})", $USER_ADMIN, $permitId, $fdate);
        audit($USER_ADMIN, 'BOND_FORFEIT', "Bond forfeited " . money($bondAmt) . " for property ID: {$pid} (permit {$permitNo})", $fdate . ' 15:00:00');
        if ($status === 'active') { /* left as building then abandoned */ }
    }
    return ['permit_id' => $permitId, 'permit_no' => $permitNo, 'payment_id' => $paymentId, 'bond_amount' => $bondAmt];
}

function add_violation_fine(PDO $pdo, int $pid, array $o, string $type, string $vdate, bool $withFine, bool $finePaid): void {
    global $USER_GUARD, $USER_STAFF, $USER_ADMIN;
    $descs = [
        'unkempt_lawn' => 'Overgrown lawn and uncut grass reported by neighbors.',
        'improper_parking' => 'Vehicle parked on the street blocking access.',
        'noise_complaint' => 'Loud videoke past curfew hours (10PM).',
        'unauthorized_construction' => 'Construction works without an approved permit.',
        'pet_violation' => 'Dog roaming off-leash in common areas.',
        'garbage_disposal' => 'Improper garbage segregation and disposal.',
    ];
    $resolved = $finePaid || chance(0.4);
    $rdate = $resolved ? date('Y-m-d', strtotime($vdate . ' +' . rint(5, 30) . ' days')) : null;
    $pdo->prepare("INSERT INTO violations (property_id, user_id, violation_type, description, status, violation_date, resolved_date, created_at) VALUES (?,?,?,?,?,?,?,?)")
        ->execute([$pid, $USER_GUARD, $type, $descs[$type] ?? 'HOA rule violation.', $resolved ? 'resolved' : 'open', $vdate, $rdate, $vdate . ' 08:00:00']);
    $vid = (int)$pdo->lastInsertId();
    prop_event($pdo, $pid, 'VIOLATION', "Violation logged: " . str_replace('_', ' ', $type), $USER_GUARD, $vid, $vdate);
    audit($USER_GUARD, 'VIOLATION_CREATE', "Violation ({$type}) recorded for property ID: {$pid}", $vdate . ' 08:10:00');

    if ($withFine) {
        $amt = pick([300, 500, 500, 1000]);
        $issue = date('Y-m-d', strtotime($vdate . ' +2 days'));
        $due = date('Y-m-d', strtotime($issue . ' +15 days'));
        $paidDate = $finePaid ? date('Y-m-d', strtotime($issue . ' +' . rint(3, 20) . ' days')) : null;
        $pdo->prepare("INSERT INTO fines (violation_id, property_id, fine_type, description, amount, status, issued_date, due_date, paid_date, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([$vid, $pid, 'violation', 'Fine for ' . str_replace('_', ' ', $type), money($amt), $finePaid ? 'paid' : 'pending', $issue, $due, $paidDate, $USER_STAFF, $issue . ' 09:00:00']);
        $fid = (int)$pdo->lastInsertId();
        // Post fine to the ledger (arrears) so it reflects in the SOA balance
        $pdo->prepare("INSERT INTO arrears (type, property_id, month, year, amount, status, notes, source_fine_id) VALUES ('fine', ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$pid, (int)date('n', strtotime($issue)), (int)date('Y', strtotime($issue)), money($amt), $finePaid ? 'paid' : 'unpaid', 'Violation fine: ' . str_replace('_', ' ', $type), $fid]);
        if ($finePaid) {
            $or = next_or();
            $payId = record_payment($pdo, $pid, 'fine', (float)$amt, $paidDate, weighted(['Cash' => 6, 'GCash' => 4]), 'OR', $or, $USER_ADMIN, "Fine payment - Blk {$o['block']} Lot {$o['lot']} (OR# {$or})", '4500');
            prop_event($pdo, $pid, 'FINE_PAID', "Violation fine of " . money($amt) . " paid (OR# {$or})", $USER_ADMIN, $payId, $paidDate);
        }
        audit($USER_STAFF, 'FINE_ISSUE', "Fine " . money($amt) . " issued for property ID: {$pid} ({$type})", $issue . ' 09:05:00');
    }
}

function add_payment_terms(PDO $pdo, int $pid, array $o, float $perPeriod): void {
    global $USER_TREASURER;
    $start = sprintf('2026-%02d-01', rint(1, 4));
    $end = date('Y-m-d', strtotime($start . ' +9 months'));
    $pdo->prepare("INSERT INTO payment_terms (property_id, term_type, custom_months, start_date, end_date, amount_per_period, status, notes, created_by, created_at) VALUES (?, 'quarterly', NULL, ?, ?, ?, 'active', ?, ?, ?)")
        ->execute([$pid, $start, $end, money($perPeriod), 'Structured catch-up plan for arrears (quarterly).', $USER_TREASURER, $start . ' 10:00:00']);
    prop_event($pdo, $pid, 'PAYMENT_TERM', "Entered quarterly payment plan (" . money($perPeriod) . "/quarter)", $USER_TREASURER, (int)$pdo->lastInsertId(), $start);
    audit($USER_TREASURER, 'PAYMENT_TERM_CREATE', "Payment plan created for property ID: {$pid}", $start . ' 10:05:00');
}

function add_homeowner_account(PDO $pdo, int $pid, array $o): void {
    $username = 'b' . $o['block'] . 'l' . $o['lot'];
    $hash = password_hash('HomeownerDemo1', PASSWORD_BCRYPT);
    $display = $o['first'] . ' ' . $o['last'];
    try {
        $pdo->prepare(
            "INSERT INTO homeowner_accounts
             (property_id, username, password_hash, email, soa_email_opt_in, otp_login_enabled, notify_login,
              notify_announcements, notify_events, notify_payments, notify_bookings, status, account_type,
              display_name, must_change_password, failed_attempts, created_at)
             VALUES (?,?,?,?, 1,0,1,1,1,1,1, 'active','owner', ?, 0, 0, ?)"
        )->execute([$pid, $username, $hash, $o['email'], $display, '2026-01-15 09:00:00']);
    } catch (PDOException $e) { /* unique username clash — skip */ }
}

function add_tenant(PDO $pdo, int $pid, array $o): void {
    global $USER_STAFF;
    $female = chance(0.5);
    [$tf, $tl] = make_name($female);
    $rent = pick([7000, 8500, 9000, 10000, 12000, 15000]);
    $ls = sprintf('2025-%02d-01', rint(1, 12));
    $le = date('Y-m-d', strtotime($ls . ' +1 year'));
    $pdo->prepare("INSERT INTO tenants (first_name, last_name, email, phone, property_id, lease_start, lease_end, monthly_rent, status, notes, created_at) VALUES (?,?,?,?,?,?,?,?, 'active', ?, ?)")
        ->execute([$tf, $tl, strtolower("{$tf}.{$tl}") . rint(1, 999) . '@tenantmail.hoaph.site', '09' . rint(150000000, 999999999), $pid, $ls, $le, money($rent), 'Unit leased; owner remains liable for HOA dues.', $ls . ' 09:00:00']);
    $pdo->prepare("INSERT INTO tenant_tracking (property_id, tenant_name, tenant_phone, tenant_email, relationship_to_owner, move_in_date, rental_fee, deposit_amount, security_deposit_paid, notes, created_at, updated_at) VALUES (?,?,?,?, 'renting', ?, ?, ?, 1, ?, ?, ?)")
        ->execute([$pid, "{$tf} {$tl}", '09' . rint(150000000, 999999999), strtolower("{$tf}.{$tl}") . '@tenantmail.hoaph.site', $ls, money($rent), money($rent * 2), 'Registered renter; 2-month deposit on file.', $ls . ' 09:00:00', $ls . ' 09:00:00']);
    prop_event($pdo, $pid, 'TENANT_REGISTERED', "Renter {$tf} {$tl} registered (lease {$ls} to {$le})", $USER_STAFF, null, $ls);
    audit($USER_STAFF, 'TENANT_CREATE', "Tenant {$tf} {$tl} registered for property ID: {$pid}", $ls . ' 09:10:00');
}

function add_concern(PDO $pdo, int $pid, array $o, bool $resolved): void {
    global $USER_STAFF, $TKT_SEQ;
    $TKT_SEQ++;
    $topics = [
        ['Water leak on common pathway', 'There is a persistent water leak along the pathway near our block.', 'maintenance', 'high'],
        ['Streetlight not working', 'The streetlight in front of our lot has been out for a week.', 'maintenance', 'medium'],
        ['Request for tree trimming', 'Overhanging branches from the park are reaching our roof.', 'general', 'low'],
        ['Stray dogs concern', 'Several stray dogs have been entering through the back gate.', 'security', 'medium'],
        ['Clarification on billing', 'Requesting a breakdown of my last statement of account.', 'billing', 'medium'],
    ];
    $t = pick($topics);
    $tkt = 'TKT-2026-' . str_pad((string)$TKT_SEQ, 3, '0', STR_PAD_LEFT);
    $created = sprintf('2026-%02d-%02d', rint(1, 6), rint(1, 27));
    $status = $resolved ? 'resolved' : pick(['open', 'in_progress']);
    $resAt = $resolved ? date('Y-m-d H:i:s', strtotime($created . ' +' . rint(2, 12) . ' days')) : null;
    $pdo->prepare("INSERT INTO concerns (ticket_number, property_id, owner_id, title, description, category, priority, status, assigned_to, resolution_notes, submitted_via, created_by, resolved_at, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?, 'portal', ?, ?, ?, ?)")
        ->execute([$tkt, $pid, $o['owner_id'], $t[0], $t[1], $t[2], $t[3], $status, $USER_STAFF, $resolved ? 'Attended to by maintenance team; homeowner notified of resolution.' : null, $o['owner_id'], $resAt, $created . ' 08:30:00', $created . ' 08:30:00']);
    $cid = (int)$pdo->lastInsertId();
    // A staff comment (author_type enum is admin|homeowner)
    $pdo->prepare("INSERT INTO concern_comments (concern_id, author_type, author_id, author_name, comment, created_at) VALUES (?, 'admin', ?, 'Admin Office', ?, ?)")
        ->execute([$cid, $USER_STAFF, $resolved ? 'Dispatched maintenance crew; issue addressed.' : 'Acknowledged — scheduled for inspection this week.', $created . ' 10:00:00']);
    audit($USER_STAFF, 'CONCERN_UPDATE', "Concern {$tkt} ({$status}) for property ID: {$pid}", $created . ' 10:05:00');
}

/** Maintenance request; if $withExpense, records the actual cost as an HOA expense and links it. */
function add_maintenance(PDO $pdo, string $title, string $category, ?int $pid, bool $withExpense): void {
    global $USER_STAFF, $USER_TREASURER, $MR_SEQ, $ANY_PROP;
    $pid = $pid ?? $ANY_PROP;   // property_id is NOT NULL; common-area work is filed against a representative lot
    $MR_SEQ++;
    $rid = 'MR-2026-' . str_pad((string)$MR_SEQ, 3, '0', STR_PAD_LEFT);
    $req = sprintf('2026-%02d-%02d', rint(1, 6), rint(1, 27));
    $est = pick([3000, 5000, 8000, 12000, 20000]);
    $completed = chance(0.6);
    $actual = $completed ? $est + pick([-500, 0, 0, 800, 1500]) : null;
    $status = $completed ? 'completed' : pick(['open', 'in_progress']);
    $done = $completed ? date('Y-m-d', strtotime($req . ' +' . rint(2, 15) . ' days')) : null;
    $linkedExpense = null;
    if ($withExpense && $completed) {
        $linkedExpense = post_expense($pdo, 'Repairs & Maintenance', (float)$actual, $done, 'In-house Maintenance', "Maintenance: {$title}", $USER_TREASURER);
    }
    $pdo->prepare("INSERT INTO maintenance_requests (request_id, property_id, title, description, category, priority, status, assigned_to_user_id, requested_date, actual_completion_date, estimated_cost, actual_cost, created_by, linked_expense_id, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
        ->execute([$rid, $pid, $title, "Work order: {$title}.", $category, pick(['medium', 'high', 'low']), $status, $USER_STAFF, $req . ' 08:00:00', $done, money($est), $actual !== null ? money($actual) : null, $USER_STAFF, $linkedExpense, $req . ' 08:00:00', $req . ' 08:00:00']);
    audit($USER_STAFF, 'MAINTENANCE_UPDATE', "Maintenance {$rid} ({$status}): {$title}", $req . ' 08:05:00');
}

function add_booking(PDO $pdo, int $pid, array $o, string $amenity, string $title, float $fee, string $date): void {
    global $USER_STAFF;
    $startH = rint(9, 14);
    $start = "{$date} " . sprintf('%02d:00:00', $startH);
    $end = "{$date} " . sprintf('%02d:00:00', min(22, $startH + rint(3, 6)));
    $bookingType = pick(['hourly', 'half_day', 'full_day']);
    $pdo->prepare("INSERT INTO bookings (property_id, user_id, amenity, title, remarks, payment_amount, is_recurring, email_sent, start_time, end_time, status, computed_fee, deposit_paid, deposit_refunded, booking_type, created_at) VALUES (?,?,?,?,?,?,0,0,?,?, 'confirmed', ?, ?, 0, ?, ?)")
        ->execute([$pid, $USER_STAFF, $amenity, $title, 'Reserved and confirmed with amenity fee settled.', money($fee), $start, $end, money($fee), money($fee), $bookingType, date('Y-m-d H:i:s', strtotime($date . ' -' . rint(2, 20) . ' days'))]);
    // Facility revenue JE (fee collected in cash)
    if ($fee > 0) {
        post_je($pdo, $date, "Facility fee: " . ucfirst(str_replace('_', ' ', $amenity)) . " - Blk {$o['block']} Lot {$o['lot']}", 'BOOK-' . $pid, 'auto', 'payment', null, [
            ['account_id' => acct('1100'), 'debit' => $fee, 'credit' => 0, 'description' => 'Amenity fee received'],
            ['account_id' => acct('4400'), 'debit' => 0, 'credit' => $fee, 'description' => 'Facility & amenity revenue'],
        ], $USER_STAFF);
    }
    prop_event($pdo, $pid, 'FACILITY_BOOKING', "{$amenity} booked: {$title} (" . money($fee) . ")", $USER_STAFF, null, $date);
}

function add_gate_visitor(PDO $pdo, int $pid, string $date): void {
    global $USER_GUARD;
    $female = chance(0.5);
    [$vf, $vl] = make_name($female);
    $purposes = ['Family visit', 'Food delivery', 'Home service (aircon cleaning)', 'Furniture delivery', 'Guest / friend'];
    $status = weighted(['checked_out' => 5, 'checked_in' => 2, 'expected' => 2, 'cancelled' => 1]);
    $ci = in_array($status, ['checked_in', 'checked_out'], true) ? $date . ' ' . sprintf('%02d:%02d:00', rint(8, 18), rint(0, 59)) : null;
    $co = $status === 'checked_out' && $ci ? date('Y-m-d H:i:s', strtotime($ci . ' +' . rint(1, 5) . ' hours')) : null;
    $pdo->prepare("INSERT INTO gate_visitors (property_id, visitor_name, visitor_plate, visitor_contact, purpose, expected_date, expected_time, status, registered_by, guard_user_id, checked_in_at, checked_out_at, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)")
        ->execute([$pid, "{$vf} {$vl}", (chance(0.6) ? strtoupper(pick(['ABC', 'NBM', 'DAX'])) . ' ' . rint(1000, 9999) : null), '09' . rint(150000000, 999999999), pick($purposes), $date, sprintf('%02d:00:00', rint(9, 17)), $status, weighted(['homeowner' => 6, 'guard' => 4]), $USER_GUARD, $ci, $co, $date . ' 07:30:00']);
}

// ============================================================================
//  PHASE 5 — Discount rules (used by senior/early-payment applications)
// ============================================================================
$DR = [];
$insDR = $pdo->prepare("INSERT INTO discount_rules (name, description, discount_type, calculation_method, discount_value, applies_to, min_months_advance, valid_from, valid_until, requires_approval, max_uses_per_property, status, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?, 'active', ?, ?)");
$drDefs = [
    ['Early Payment Discount', 'Pay on or before the due date and get 5% off your monthly dues.', 'early_payment', 'percentage', '5.0000', 'MONTHLY_DUES', null, 0],
    ['Senior Citizen Discount', '8% discount on dues for registered senior-citizen homeowners.', 'senior_citizen', 'percentage', '8.0000', 'MONTHLY_DUES', null, 0],
    ['Advance Payment Discount', 'Settle 6 months in advance and enjoy a 3% discount.', 'advance_payment', 'percentage', '3.0000', 'MONTHLY_DUES', 6, 1],
    ['Anniversary Promo', 'Flat P250 promo credit during the subdivision anniversary month.', 'promo', 'fixed_amount', '250.0000', 'MONTHLY_DUES', null, 0],
];
foreach ($drDefs as $d) {
    $insDR->execute([$d[0], $d[1], $d[2], $d[3], $d[4], $d[5], $d[6], '2026-01-01', '2026-12-31', $d[7], null, '2026-01-01 09:00:00', '2026-01-01 09:00:00']);
    $DR[$d[2]] = (int)$pdo->lastInsertId();
}

function apply_discount(PDO $pdo, int $pid, string $type, float $orig, float $lotArea): void {
    global $DR, $USER_CASHIER, $USER_ADMIN;
    if (!isset($DR[$type])) return;
    $rule = $DR[$type];
    $pct = ['early_payment' => 0.05, 'senior_citizen' => 0.08, 'advance_payment' => 0.03][$type] ?? 0.05;
    $disc = round($orig * $pct, 2);
    $final = $orig - $disc;
    $pdo->prepare("INSERT INTO discount_applications (discount_rule_id, property_id, payment_id, original_amount, discount_amount, final_amount, applied_by, approved_by, status, notes, created_at) VALUES (?,?,?,?,?,?,?,?, 'applied', ?, ?)")
        ->execute([$rule, $pid, null, money($orig), money($disc), money($final), $USER_CASHIER, $USER_ADMIN, ucfirst(str_replace('_', ' ', $type)) . ' applied on monthly dues.', sprintf('2026-%02d-10 10:00:00', rint(1, 6))]);
}

/** Add penalty arrears against the oldest unpaid dues months (2% of dues each). */
function add_penalties(PDO $pdo, int $pid, int $count): void {
    $unpaid = $pdo->prepare("SELECT id, amount FROM arrears WHERE property_id=? AND type='dues' AND status='unpaid' ORDER BY year ASC, month ASC LIMIT ?");
    $unpaid->bindValue(1, $pid, PDO::PARAM_INT);
    $unpaid->bindValue(2, $count, PDO::PARAM_INT);
    $unpaid->execute();
    $rows = $unpaid->fetchAll();
    $ins = $pdo->prepare("INSERT INTO arrears (type, property_id, month, year, amount, status, notes, source_arrear_id) VALUES ('penalty', ?, ?, ?, ?, 'unpaid', ?, ?)");
    $pm = BILL_END_M; $py = BILL_END_Y;
    foreach ($rows as $r) {
        $pen = bcdiv(bcmul((string)$r['amount'], '2.00', 4), '100', 2);
        try {
            $ins->execute([$pid, $pm, $py, $pen, 'Late payment penalty (2%)', (int)$r['id']]);
        } catch (PDOException $e) { /* unique penalty per source/month */ }
    }
}

// ============================================================================
//  PHASE 6 — FEATURED, story-driven homeowners
// ============================================================================
$featIds = [];
foreach ($ownedProps as $pid => $o) { if ($o['profile'] === 'featured') $featIds[] = $pid; }

$ROLES = ['model', 'delinquent_penalty', 'on_terms', 'under_construction', 'pasalo_transfer',
          'senior_discount', 'rented', 'concern_maintenance', 'forfeiture', 'new_prepaid'];
$featStats = [];

foreach ($featIds as $i => $pid) {
    $o = $ownedProps[$pid];
    $role = $ROLES[$i % count($ROLES)];
    $featStats[$role] = ($featStats[$role] ?? 0) + 1;
    $blk = $o['block']; $lot = $o['lot']; $area = $o['lot_area'];
    $arr = $o['arrears']; $n = count($arr);
    $dueMonthly = calculate_dues_amount($duesType, $duesRate, $area);

    switch ($role) {
        case 'model':
            pay_arrears($pdo, $pid, $arr, $n, $blk, $lot);
            membership_payment($pdo, $pid, $o, $o['accept']);
            car_sticker($pdo, $pid, $o, '4wheel', '2025-02-14');
            car_sticker($pdo, $pid, $o, '2wheel', '2025-08-03');
            bond_permit($pdo, $pid, $o, 'interior', 'bond_released', '2025-03-05');
            add_booking($pdo, $pid, $o, 'clubhouse', 'Birthday celebration - ' . $o['last'] . ' Family', 2500.00, '2026-05-16');
            add_homeowner_account($pdo, $pid, $o);
            add_gate_visitor($pdo, $pid, '2026-06-20');
            break;

        case 'delinquent_penalty':
            pay_arrears($pdo, $pid, $arr, max(0, $n - rint(4, 8)), $blk, $lot);
            add_penalties($pdo, $pid, rint(2, 3));
            add_violation_fine($pdo, $pid, $o, pick(['unkempt_lawn', 'improper_parking', 'garbage_disposal']), sprintf('2026-%02d-%02d', rint(1, 5), rint(1, 27)), true, false);
            // Delinquency notice
            $notice = sprintf('2026-%02d-18', rint(2, 6));
            prop_event($pdo, $pid, 'NOTICE_SENT', 'Delinquency notice (Final) sent to homeowner for overdue HOA dues.', $USER_ADMIN, null, $notice);
            audit($USER_ADMIN, 'DELINQUENCY_NOTICE', "Delinquency notice sent for property ID: {$pid}", $notice . ' 09:00:00');
            add_homeowner_account($pdo, $pid, $o);
            break;

        case 'on_terms':
            pay_arrears($pdo, $pid, $arr, max(0, $n - rint(4, 7)), $blk, $lot);
            add_payment_terms($pdo, $pid, $o, (float)$dueMonthly * 3);
            // one catch-up payment under the plan
            $unpaidNow = $pdo->prepare("SELECT id, amount FROM arrears WHERE property_id=? AND type='dues' AND status='unpaid' ORDER BY year,month LIMIT 2");
            $unpaidNow->execute([$pid]);
            $catch = $unpaidNow->fetchAll();
            if ($catch) {
                $sum = 0.0; foreach ($catch as $c) { $sum += (float)$c['amount']; $pdo->prepare("UPDATE arrears SET status='paid' WHERE id=?")->execute([$c['id']]); }
                $or = next_or();
                $payId = record_payment($pdo, $pid, 'monthly_dues', $sum, '2026-04-05', 'GCash', 'OR', $or, $USER_CASHIER, "Catch-up payment (payment plan) - Blk {$blk} Lot {$lot} (OR# {$or})", '4100');
                prop_event($pdo, $pid, 'PAYMENT_RECEIVED', "Catch-up payment of " . money($sum) . " under payment plan (OR# {$or})", $USER_CASHIER, $payId, '2026-04-05');
            }
            break;

        case 'under_construction':
            pay_arrears($pdo, $pid, $arr, $n, $blk, $lot);
            $pdo->prepare("UPDATE properties SET status='Under Construction' WHERE id=?")->execute([$pid]);
            bond_permit($pdo, $pid, $o, 'exterior', 'active', '2026-04-10');
            add_gate_visitor($pdo, $pid, '2026-06-25');
            break;

        case 'pasalo_transfer':
            // Original owner sells/pasalo to current (assumed) owner mid-2025 with outstanding arrears.
            [$pf, $pl] = make_name(chance(0.5));
            $insOwner->execute([$pf, $pl, strtolower("{$pf}.{$pl}") . rint(1, 999) . '@demomail.hoaph.site', '09' . rint(150000000, 999999999), '2023-06-01 09:00:00']);
            $prevOwner = (int)$pdo->lastInsertId();
            $tdate = sprintf('2025-%02d-15', rint(3, 9));
            // Pay months up to transfer, leave the rest (assumed) unpaid
            $paidBefore = 0; foreach ($arr as $a) { if (sprintf('%04d%02d', $a['year'], $a['month']) < substr(str_replace('-', '', $tdate), 0, 6)) $paidBefore++; }
            $paidBefore = max(0, $paidBefore - rint(2, 4));  // leave a couple unpaid at transfer
            pay_arrears($pdo, $pid, $arr, $paidBefore, $blk, $lot);
            // Outstanding at transfer = remaining unpaid dues as of transfer month
            $outStmt = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM arrears WHERE property_id=? AND type='dues' AND status='unpaid' AND (year*100+month) <= ?");
            $outStmt->execute([$pid, 2025 * 100 + (int)date('n', strtotime($tdate))]);
            $outstanding = (float)$outStmt->fetchColumn();
            $pdo->prepare("UPDATE properties SET previous_owner_id=?, is_pasalo=1, assumed_by_name=? WHERE id=?")
                ->execute([$prevOwner, $o['first'] . ' ' . $o['last'], $pid]);
            $pdo->prepare("INSERT INTO property_transfers (property_id, from_owner_id, to_owner_id, transfer_date, remarks, created_by, created_at, assumed_by_buyer, outstanding_at_transfer) VALUES (?,?,?,?,?,?,?,1,?)")
                ->execute([$pid, $prevOwner, $o['owner_id'], $tdate, 'Rights transfer (pasalo). Buyer assumes outstanding HOA dues.', $USER_ADMIN, $tdate . ' 10:00:00', money($outstanding)]);
            $transferId = (int)$pdo->lastInsertId();
            // Tag the assumed arrears with the transfer
            $pdo->prepare("UPDATE arrears SET transfer_id=? WHERE property_id=? AND type='dues' AND status='unpaid' AND (year*100+month) <= ?")
                ->execute([$transferId, $pid, 2025 * 100 + (int)date('n', strtotime($tdate))]);
            prop_event($pdo, $pid, 'OWNERSHIP_TRANSFER', "Pasalo transfer from {$pf} {$pl} to {$o['first']} {$o['last']}; buyer assumed " . money($outstanding) . " in arrears.", $USER_ADMIN, $transferId, $tdate);
            audit($USER_ADMIN, 'PROPERTY_TRANSFER', "Pasalo transfer recorded for property ID: {$pid} (assumed " . money($outstanding) . ")", $tdate . ' 10:05:00');
            // Buyer pays some of the assumed arrears afterwards
            pay_arrears($pdo, $pid, array_slice($arr, $paidBefore), rint(1, 3), $blk, $lot);
            break;

        case 'senior_discount':
            pay_arrears($pdo, $pid, $arr, $n, $blk, $lot);
            membership_payment($pdo, $pid, $o, $o['accept']);
            for ($d = 0; $d < 4; $d++) { apply_discount($pdo, $pid, 'senior_citizen', (float)$dueMonthly, (float)$area); }
            add_homeowner_account($pdo, $pid, $o);
            break;

        case 'rented':
            pay_arrears($pdo, $pid, $arr, $n, $blk, $lot);
            add_tenant($pdo, $pid, $o);
            add_homeowner_account($pdo, $pid, $o);
            break;

        case 'concern_maintenance':
            pay_arrears($pdo, $pid, $arr, max(0, $n - rint(0, 1)), $blk, $lot);
            add_concern($pdo, $pid, $o, true);
            add_maintenance($pdo, 'Repair perimeter drainage near Blk ' . $blk, 'structural', $pid, true);
            break;

        case 'forfeiture':
            pay_arrears($pdo, $pid, $arr, max(0, $n - rint(0, 2)), $blk, $lot);
            bond_permit($pdo, $pid, $o, 'exterior', 'active', '2025-09-12', ['forfeit' => true]);
            break;

        case 'new_prepaid':
            // recent owner pays everything + a few months advance, plus membership
            pay_arrears($pdo, $pid, $arr, $n, $blk, $lot);
            $adv = (float)$dueMonthly * rint(3, 6);
            $or = next_or();
            $payId = record_payment($pdo, $pid, 'monthly_dues', $adv, REF_TODAY, 'Bank Transfer', 'OR', $or, $USER_CASHIER, "Advance dues (new homeowner) - Blk {$blk} Lot {$lot} (OR# {$or})", '4100');
            prop_event($pdo, $pid, 'PAYMENT_RECEIVED', "Advance dues of " . money($adv) . " received (OR# {$or})", $USER_CASHIER, $payId, REF_TODAY);
            membership_payment($pdo, $pid, $o, $o['accept']);
            add_homeowner_account($pdo, $pid, $o);
            break;
    }
}
echo "  Featured scenarios: " . json_encode($featStats) . "\n";

// ============================================================================
//  PHASE 7 — Spread extra module activity across random bulk owners
// ============================================================================
$ownedIds = array_keys($ownedProps);
function some_owned(array $ownedProps, int $count, callable $filter = null): array {
    $ids = array_keys($ownedProps);
    $out = [];
    $guard = 0;
    while (count($out) < $count && $guard++ < $count * 20) {
        $pid = $ids[rint(0, count($ids) - 1)];
        if (in_array($pid, $out, true)) continue;
        if ($filter && !$filter($ownedProps[$pid])) continue;
        $out[] = $pid;
    }
    return $out;
}

// Membership paid for ~45% of bulk owners
foreach (some_owned($ownedProps, (int)round($stats['owned'] * 0.40)) as $pid) {
    $o = $ownedProps[$pid];
    if ($o['profile'] === 'featured') continue;
    if ((int)$pdo->query("SELECT membership_fee_paid FROM properties WHERE id={$pid}")->fetchColumn() === 1) continue;
    membership_payment($pdo, $pid, $o, date('Y-m-d', strtotime($o['accept'] . ' +' . rint(0, 60) . ' days')));
}
// Car stickers for ~30%
foreach (some_owned($ownedProps, (int)round($stats['owned'] * 0.28)) as $pid) {
    $o = $ownedProps[$pid];
    car_sticker($pdo, $pid, $o, weighted(['4wheel' => 6, '2wheel' => 4]), sprintf('2026-%02d-%02d', rint(1, 6), rint(1, 27)));
    if (chance(0.25)) car_sticker($pdo, $pid, $o, '2wheel', sprintf('2026-%02d-%02d', rint(1, 6), rint(1, 27)));
}
// Portal accounts for ~25%
foreach (some_owned($ownedProps, (int)round($stats['owned'] * 0.22)) as $pid) {
    add_homeowner_account($pdo, $pid, $ownedProps[$pid]);
}
// A handful more construction permits at various pipeline stages (no bond yet)
$stageDefs = ['draft', 'pre_clearance', 'awaiting_docs', 'awaiting_payment'];
foreach (some_owned($ownedProps, 10) as $k => $pid) {
    $o = $ownedProps[$pid];
    bond_permit($pdo, $pid, $o, weighted(['interior' => 6, 'exterior' => 4]), $stageDefs[$k % count($stageDefs)], sprintf('2026-%02d-%02d', rint(3, 6), rint(1, 27)));
}
// Some more delinquent-side violations/fines
foreach (some_owned($ownedProps, 10, fn($x) => $x['profile'] === 'delinquent') as $pid) {
    $o = $ownedProps[$pid];
    add_violation_fine($pdo, $pid, $o, pick(['unkempt_lawn', 'noise_complaint', 'pet_violation', 'garbage_disposal']), sprintf('2026-%02d-%02d', rint(1, 6), rint(1, 27)), chance(0.6), chance(0.4));
}
// More payment terms for some delinquents (become on_terms)
foreach (some_owned($ownedProps, 6, fn($x) => $x['profile'] === 'delinquent') as $pid) {
    $o = $ownedProps[$pid];
    add_payment_terms($pdo, $pid, $o, (float)calculate_dues_amount($duesType, $duesRate, $o['lot_area']) * 3);
}
// Tenants across ~8%
foreach (some_owned($ownedProps, (int)round($stats['owned'] * 0.08)) as $pid) {
    if ($ownedProps[$pid]['profile'] === 'featured') continue;
    add_tenant($pdo, $pid, $ownedProps[$pid]);
}
// Concerns
foreach (some_owned($ownedProps, 14) as $pid) { add_concern($pdo, $pid, $ownedProps[$pid], chance(0.6)); }
// Facility bookings
$amenityFees = ['clubhouse' => [2000, 3500], 'basketball_court' => [400, 800], 'function_hall' => [4000, 6000]];
foreach (some_owned($ownedProps, 22) as $pid) {
    $o = $ownedProps[$pid];
    $am = weighted(['clubhouse' => 5, 'basketball_court' => 4, 'function_hall' => 2]);
    $fee = (float)rint($amenityFees[$am][0], $amenityFees[$am][1]);
    $titles = ['clubhouse' => 'Family gathering', 'basketball_court' => 'Weekend basketball', 'function_hall' => 'Reception event'];
    add_booking($pdo, $pid, $o, $am, $titles[$am] . ' - ' . $o['last'], $fee, sprintf('2026-%02d-%02d', rint(1, 6), rint(1, 27)));
}
// Gate visitors
foreach (some_owned($ownedProps, 28) as $pid) { add_gate_visitor($pdo, $pid, sprintf('2026-%02d-%02d', rint(5, 7), rint(1, 28))); }
// Discounts (early payment) for some good-standing owners
foreach (some_owned($ownedProps, 18, fn($x) => in_array($x['profile'], ['paid_full', 'paid_advance'], true)) as $pid) {
    $o = $ownedProps[$pid];
    apply_discount($pdo, $pid, weighted(['early_payment' => 7, 'advance_payment' => 3]), (float)calculate_dues_amount($duesType, $duesRate, $o['lot_area']), (float)$o['lot_area']);
}
echo "  Spread extras applied.\n";

// ============================================================================
//  PHASE 8 — HOA operations: opening balance, expenses, budget, content
// ============================================================================

// Opening fund balance (established HOA cash position as of end of 2023)
post_je($pdo, '2023-12-31', 'Opening balance — HOA fund carried forward', 'OPENING-2024', 'standard', 'opening', null, [
    ['account_id' => acct('1200'), 'debit' => 500000, 'credit' => 0, 'description' => 'Opening cash in bank'],
    ['account_id' => acct('3100'), 'debit' => 0, 'credit' => 500000, 'description' => 'Opening HOA fund balance'],
], $USER_TREASURER);

$EXP_CAT_COA = [
    'Salaries & Wages' => '5100', 'Utilities' => '5200', 'Security Services' => '5300',
    'Repairs & Maintenance' => '5400', 'Landscaping' => '5400', 'Office Supplies' => '5500',
    'Insurance' => '5600', 'Professional Fees' => '5700', 'Miscellaneous' => '5900',
];
$insExp = $pdo->prepare("INSERT INTO expenses (expense_date, category, amount, description, vendor, receipt_number, journal_entry_id, status, created_by_user_id, created_at) VALUES (?,?,?,?,?,?,?, 'active', ?, ?)");
$EXP_RCPT = 2000;
function post_expense(PDO $pdo, string $category, float $amount, string $date, ?string $vendor, string $desc, int $userId): int {
    global $insExp, $EXP_CAT_COA, $EXP_RCPT;
    if ($date > REF_TODAY) $date = REF_TODAY;
    $EXP_RCPT++;
    $rcpt = 'EXP-' . substr($date, 0, 4) . '-' . str_pad((string)$EXP_RCPT, 5, '0', STR_PAD_LEFT);
    $insExp->execute([$date, $category, money($amount), $desc, $vendor, $rcpt, null, $userId, $date . ' 09:00:00']);
    $expId = (int)$pdo->lastInsertId();
    $coa = $EXP_CAT_COA[$category] ?? '5900';
    $jeId = post_je($pdo, $date, "Expense: {$category}" . ($vendor ? " - {$vendor}" : ''), $rcpt, 'auto', 'expense', $expId, [
        ['account_id' => acct($coa), 'debit' => $amount, 'credit' => 0, 'description' => $desc],
        ['account_id' => acct('1200'), 'debit' => 0, 'credit' => $amount, 'description' => 'Paid from operating bank account'],
    ], $userId);
    $pdo->prepare("UPDATE expenses SET journal_entry_id=? WHERE id=?")->execute([$jeId, $expId]);
    return $expId;
}

// Monthly operating expenses: 2025-01 .. 2026-06
$expCount = 0;
for ($ym = 2025 * 12 + 0; $ym <= 2026 * 12 + 5; $ym++) {
    $yy = intdiv($ym, 12); $mm = ($ym % 12) + 1;
    $mkDate = fn(int $d) => sprintf('%04d-%02d-%02d', $yy, $mm, min($d, (int)date('t', mktime(0, 0, 0, $mm, 1, $yy))));
    post_expense($pdo, 'Salaries & Wages', 45000, $mkDate(28), 'HOA Staff Payroll', 'Monthly salaries — admin & utility personnel', $USER_TREASURER); $expCount++;
    post_expense($pdo, 'Utilities', rint(15000, 22000), $mkDate(10), 'Meralco / Maynilad', 'Common-area electricity & water', $USER_TREASURER); $expCount++;
    post_expense($pdo, 'Security Services', rint(58000, 62000), $mkDate(5), 'Sentinel Security Agency', 'Contracted security guards (3 posts)', $USER_TREASURER); $expCount++;
    post_expense($pdo, 'Landscaping', rint(8000, 12000), $mkDate(12), 'GreenScape Services', 'Grounds maintenance & grasscutting', $USER_TREASURER); $expCount++;
    post_expense($pdo, 'Office Supplies', rint(2000, 4000), $mkDate(15), 'National Bookstore', 'Admin office supplies', $USER_STAFF); $expCount++;
    if (chance(0.6)) { post_expense($pdo, 'Repairs & Maintenance', rint(3000, 28000), $mkDate(rint(8, 22)), 'Various', 'Ad-hoc repairs (pumps, lighting, roads)', $USER_TREASURER); $expCount++; }
    if (in_array($mm, [3, 6, 9, 12], true)) { post_expense($pdo, 'Professional Fees', 15000, $mkDate(20), 'Reyes & Co. CPAs', 'Quarterly external audit & bookkeeping', $USER_TREASURER); $expCount++; }
    if ($mm === 1) { post_expense($pdo, 'Insurance', 40000, $mkDate(18), 'Prudential Guarantee', 'Annual common-area insurance premium', $USER_TREASURER); $expCount++; }
}
// A couple of audit rows for expense postings (sample)
audit($USER_TREASURER, 'EXPENSE_CREATE', 'Recorded monthly operating expenses (payroll, utilities, security).', '2026-06-05 09:00:00');
audit($USER_AUDITOR, 'REPORT_VIEW', 'Reviewed Q2 2026 income statement and trial balance.', '2026-07-01 10:00:00');
echo "  Operating expenses posted: {$expCount} (with journal entries).\n";

// Quarterly cash-deposit sweep: move cash-on-hand collections to the bank,
// retaining a small petty-cash float. Keeps Cash on Hand (1100) realistic (positive).
$sweep = $pdo->query(
    "SELECT MAX(je.entry_date) AS d, ROUND(SUM(jl.debit),2) AS cash_in
     FROM journal_lines jl JOIN journal_entries je ON jl.journal_entry_id = je.id
     WHERE jl.account_id = " . acct('1100') . " AND jl.debit > 0
     GROUP BY YEAR(je.entry_date), QUARTER(je.entry_date)
     ORDER BY YEAR(je.entry_date), QUARTER(je.entry_date)"
)->fetchAll();
$depTotal = 0;
foreach ($sweep as $s) {
    $deposit = round((float)$s['cash_in'] * 0.95, 2);   // retain ~5% float
    if ($deposit < 1) continue;
    $dd = $s['d'] > REF_TODAY ? REF_TODAY : $s['d'];
    post_je($pdo, $dd, 'Cash deposit to operating bank account (collections)', 'DEP-' . str_replace('-', '', $dd), 'standard', 'transfer', null, [
        ['account_id' => acct('1200'), 'debit' => $deposit, 'credit' => 0, 'description' => 'Deposit of cash collections'],
        ['account_id' => acct('1100'), 'debit' => 0, 'credit' => $deposit, 'description' => 'Cash collections deposited'],
    ], $USER_TREASURER);
    $depTotal++;
}
echo "  Cash-deposit sweeps posted: {$depTotal}.\n";

// Budget for 2025 & 2026
$insBudget = $pdo->prepare("INSERT INTO budget (year, category, budgeted_amount, sync_status) VALUES (?,?,?,0)");
$budgetLines = [
    'Salaries & Wages' => 560000, 'Utilities' => 240000, 'Security Services' => 730000,
    'Repairs & Maintenance' => 300000, 'Landscaping' => 130000, 'Office Supplies' => 40000,
    'Insurance' => 45000, 'Professional Fees' => 60000, 'Events & Activities' => 120000,
];
foreach ([2025, 2026] as $by) {
    foreach ($budgetLines as $cat => $amt) {
        $insBudget->execute([$by, $cat, money($by === 2026 ? $amt * 1.05 : $amt)]);
    }
}

// Announcements
$insAnn = $pdo->prepare("INSERT INTO announcements (user_id, title, content, priority, category, expires_at, is_pinned, is_recalled, created_at) VALUES (?,?,?,?,?,?,?,0,?)");
$anns = [
    ['Monthly Dues Reminder', "Friendly reminder to settle your HOA dues on or before the 15th to avoid penalties. Pay via GCash, bank transfer, or at the admin office. Early payers enjoy a 5% discount!", 'high', 'billing', 1, '2026-06-01 09:00:00'],
    ['General Assembly — July 2026', "The Annual General Assembly will be held on July 26, 2026, 2:00 PM at the Clubhouse. Quorum is required; please attend. Financial statements will be presented.", 'high', 'event', 1, '2026-06-20 09:00:00'],
    ['Security Advisory', "Please always register your visitors through the homeowner portal or at the guardhouse. Gate passes are now QR-based for faster entry.", 'normal', 'safety', 0, '2026-05-10 09:00:00'],
    ['Clubhouse Maintenance Schedule', "The clubhouse pool will be closed for maintenance from June 3-5, 2026. We apologize for the inconvenience.", 'normal', 'maintenance', 0, '2026-05-28 09:00:00'],
    ['Construction Permit Reminder', "All renovation and construction works require an approved permit and posted bond. Please coordinate with the admin office before starting any works.", 'normal', 'general', 0, '2026-04-15 09:00:00'],
];
foreach ($anns as $a) { $insAnn->execute([$USER_ADMIN, $a[0], $a[1], $a[2], $a[3], date('Y-m-d', strtotime($a[5] . ' +90 days')), $a[4], $a[5]]); }

// Events
$insEvt = $pdo->prepare("INSERT INTO events (title, description, event_date, event_time, location, category, max_rsvp, recurrence_type, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?, 'none', ?, ?, ?)");
$events = [
    ['Annual General Assembly', 'Presentation of financial statements and election of officers.', '2026-07-26', '2:00 PM', 'Clubhouse', 'meeting', 300],
    ['Community Clean-Up Drive', 'Join us for a neighborhood clean-up and tree-planting activity.', '2026-08-09', '6:00 AM', 'Main Park', 'general', 100],
    ['Fire & Earthquake Drill', 'Mandatory safety drill in coordination with the local BFP.', '2026-09-14', '9:00 AM', 'Open Grounds', 'safety', 200],
    ['Christmas Community Party', 'Annual Christmas celebration with games, food, and raffle.', '2026-12-14', '5:00 PM', 'Clubhouse', 'social', 400],
    ['Summer Fun Day', 'Kids pool party and family fun activities.', '2026-04-27', '3:00 PM', 'Pool Area', 'social', 150],
];
foreach ($events as $e) { $insEvt->execute([$e[0], $e[1], $e[2], $e[3], $e[4], $e[5], $e[6], $USER_STAFF, $e[2] . ' 08:00:00', $e[2] . ' 08:00:00']); }

// Letter templates
$insTpl = $pdo->prepare("INSERT INTO letter_templates (name, subject, body, sign_name, sign_title, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?)");
$tpls = [
    ['Delinquency Notice', 'Outstanding HOA Dues — Payment Reminder', "Dear Homeowner,\n\nOur records indicate an outstanding balance of {{balance}} on your HOA account for {{property}}. Please settle within seven (7) days to avoid further penalties and possible suspension of privileges.\n\nThank you for your prompt attention."],
    ['Construction Permit Approval', 'Construction Permit Approved', "Dear Homeowner,\n\nYour construction permit {{permit_no}} for {{property}} has been APPROVED, subject to HOA construction guidelines. Approved working hours are 7:00 AM to 5:00 PM, Monday to Saturday.\n\nPlease coordinate with the guardhouse for worker gate passes."],
    ['Bond Refund Release', 'Construction Bond Refund', "Dear Homeowner,\n\nFollowing the satisfactory completion inspection of your project at {{property}}, your construction bond refund of {{amount}} is ready for release at the admin office.\n\nThank you for complying with the community guidelines."],
    ['Welcome Letter', 'Welcome to Nuvista La Belle!', "Dear {{owner_name}},\n\nWelcome to the community! We are delighted to have you at {{property}}. Enclosed are your homeowner portal credentials and a copy of the community guidelines.\n\nWelcome home!"],
];
foreach ($tpls as $t) { $insTpl->execute([$t[0], $t[1], $t[2], 'Rosa Mendoza', 'HOA Treasurer', $USER_ADMIN, '2026-01-05 09:00:00', '2026-01-05 09:00:00']); }

// Inventory (equipment)
$insInv = $pdo->prepare("INSERT INTO inventory (equipment_name, description, acquisition_date, purchase_price, vendor, location, is_rentable, status, serial_number, quantity, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)");
$inv = [
    ['Water Pump (3HP)', 'Booster pump for water tank', '2024-05-10', 45000, 'Davies', 'Pump House', 0, 'in_use', 'WP-3HP-001', 1],
    ['CCTV Camera Set', '16-channel CCTV system with DVR', '2024-08-22', 120000, 'Hikvision Dealer', 'Guardhouse', 0, 'in_use', 'CCTV-16CH-001', 1],
    ['Grass Cutter', 'Heavy-duty brush cutter', '2025-01-15', 18000, 'Honda Power', 'Maintenance Shed', 0, 'in_use', 'GC-BC-002', 3],
    ['Folding Tables', 'For clubhouse events', '2024-11-03', 24000, 'SM Home', 'Clubhouse Storage', 1, 'available', 'TBL-FLD-010', 20],
    ['Monoblock Chairs', 'Event chairs', '2024-11-03', 30000, 'SM Home', 'Clubhouse Storage', 1, 'available', 'CHR-MB-200', 200],
    ['Portable Generator', 'Backup generator for clubhouse', '2025-06-18', 85000, 'Firman', 'Clubhouse', 0, 'in_use', 'GEN-PT-001', 1],
];
foreach ($inv as $it) { $insInv->execute([$it[0], $it[1], $it[2], money($it[3]), $it[4], $it[5], $it[6], $it[7], $it[8], $it[9], $it[2] . ' 09:00:00']); }

// Gate messages (guard/admin advisories to some properties)
$insMsg = $pdo->prepare("INSERT INTO gate_messages (property_id, sender_type, sender_name, message, message_type, is_read, created_at) VALUES (?,?,?,?,?,?,?)");
foreach (some_owned($ownedProps, 24) as $pid) {
    $sender = weighted(['guard' => 6, 'admin' => 4]);
    $msgs = ['A visitor is at the gate requesting entry. Please confirm.', 'Your registered visitor has arrived and been logged in.', 'Reminder: please claim your parcel at the guardhouse.', 'Gate pass for your worker is ready for pickup.'];
    $insMsg->execute([$pid, $sender, $sender === 'guard' ? 'Guardhouse' : 'Admin Office', pick($msgs), 'visitor', (int)chance(0.5), sprintf('2026-%02d-%02d 08:%02d:00', rint(4, 7), rint(1, 28), rint(0, 59))]);
}

// Collection logs (follow-ups on delinquent accounts)
$insColl = $pdo->prepare("INSERT INTO collection_logs (property_id, collection_date, total_arrears, amount_collected, remaining_balance, collection_method, notes, follow_up_date, collector_user_id, created_at) VALUES (?,?,?,?,?,?,?,?,?,?)");
foreach (some_owned($ownedProps, 16, fn($x) => in_array($x['profile'], ['delinquent', 'on_terms'], true) || $x['profile'] === 'featured') as $pid) {
    $bal = (float)$pdo->query("SELECT COALESCE(SUM(amount),0) FROM arrears WHERE property_id={$pid} AND status='unpaid' AND type IN ('dues','penalty','fine')")->fetchColumn();
    if ($bal < 1) continue;
    $collected = chance(0.4) ? round($bal * (rng() * 0.4), 2) : 0.0;
    $cdate = sprintf('2026-%02d-%02d', rint(2, 6), rint(1, 27));
    $method = weighted(['letter' => 4, 'call' => 3, 'visit' => 2, 'sms' => 1]);
    $insColl->execute([$pid, $cdate, money($bal), money($collected), money($bal - $collected), $method, 'Collection follow-up on overdue dues; homeowner advised of balance and payment options.', date('Y-m-d', strtotime($cdate . ' +30 days')), $USER_TREASURER, $cdate . ' 10:00:00']);
}

// Login history for demo staff
$insLogin = $pdo->prepare("INSERT INTO login_history (user_id, login_at, ip_address, user_agent, status) VALUES (?,?,?,?, 'success')");
$agents = ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/126.0', 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5) Safari/604.1', 'Mozilla/5.0 (Linux; Android 14) Chrome/126.0'];
foreach ([$USER_ADMIN, $USER_CASHIER, $USER_STAFF, $USER_TREASURER, $USER_GUARD, $USER_AUDITOR] as $uid) {
    for ($l = 0; $l < rint(4, 9); $l++) {
        $day = sprintf('2026-%02d-%02d %02d:%02d:00', rint(5, 7), rint(1, 28), rint(7, 19), rint(0, 59));
        $insLogin->execute([$uid, $day, '112.198.' . rint(1, 250) . '.' . rint(1, 250), pick($agents)]);
    }
}
echo "  HOA operations, budget, content, collections & logins seeded.\n";

// General (common-area) maintenance requests, not tied to a single lot
add_maintenance($pdo, 'Repaint clubhouse interior', 'paint', null, true);
add_maintenance($pdo, 'Service the water booster pump', 'plumbing', null, true);
add_maintenance($pdo, 'Fix flickering streetlights along main road', 'electrical', null, true);
add_maintenance($pdo, 'Replace basketball court ring & net', 'amenity', null, true);
add_maintenance($pdo, 'Declog perimeter drainage before rainy season', 'structural', null, true);
add_maintenance($pdo, 'CCTV camera realignment at Gate 2', 'security', null, false);
add_maintenance($pdo, 'Trim acacia trees near the park', 'landscaping', null, true);

// ============================================================================
//  PHASE 8b — Invoices (formal billing docs) for the June 2026 period
// ============================================================================
$duesProdId = (int)$pdo->query("SELECT id FROM products_services WHERE code='MONTHLY_DUES' LIMIT 1")->fetchColumn();
$insInv = $pdo->prepare(
    "INSERT INTO invoices (invoice_number, property_id, owner_id, issue_date, due_date, period_start, period_end,
        subtotal, discount_amount, penalty_amount, total_amount, amount_paid, balance_due, status, source, notes, created_by, created_at, paid_at)
     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
);
$insItem = $pdo->prepare(
    "INSERT INTO invoice_items (invoice_id, product_service_id, arrear_id, description, item_type, quantity, unit_price, amount, sort_order, created_at)
     VALUES (?,?,?,?,?,?,?,?,?,?)"
);
$invSeq = 0; $invCount = 0;
foreach (some_owned($ownedProps, 120) as $pid) {
    $o = $ownedProps[$pid];
    // Most recent billed (June 2026) dues arrear for this property
    $ar = $pdo->prepare("SELECT id, amount, status FROM arrears WHERE property_id=? AND type='dues' AND month=? AND year=? LIMIT 1");
    $ar->execute([$pid, BILL_END_M, BILL_END_Y]);
    $row = $ar->fetch();
    if (!$row) continue;
    $invSeq++;
    $invNo = 'INV-2026-' . str_pad((string)$invSeq, 4, '0', STR_PAD_LEFT);
    $subtotal = (float)$row['amount'];
    $paid = $row['status'] === 'paid';
    $issue = '2026-06-17'; $due = '2026-07-02';
    $status = $paid ? 'paid' : 'overdue';
    $amountPaid = $paid ? $subtotal : 0.0;
    $balance = $subtotal - $amountPaid;
    $paidAt = $paid ? '2026-06-28 12:00:00' : null;
    $insInv->execute([
        $invNo, $pid, $o['owner_id'], $issue, $due, '2026-06-01', '2026-06-30',
        money($subtotal), '0.00', '0.00', money($subtotal), money($amountPaid), money($balance),
        $status, 'auto_dues', 'Monthly dues billing for June 2026.', $USER_TREASURER, $issue . ' 09:00:00', $paidAt,
    ]);
    $invId = (int)$pdo->lastInsertId();
    $insItem->execute([$invId, $duesProdId, (int)$row['id'], 'Monthly Dues - June 2026 (Blk ' . $o['block'] . ' Lot ' . $o['lot'] . ')', 'dues', '1.00', money($subtotal), money($subtotal), 1, $issue . ' 09:00:00']);
    $invCount++;
}
echo "  Invoices generated: {$invCount} (June 2026 period, linked to arrears).\n";

// ============================================================================
//  PHASE 9 — Delinquency snapshots (monthly standing trend, Jan–Jun 2026)
// ============================================================================
$insSnap = $pdo->prepare("INSERT INTO delinquency_snapshots (snapshot_date, property_id, block, lot, owner_name, unpaid_months, total_arrears, standing, membership_fee_paid, has_payment_terms, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)");
$snapMonths = ['2026-01-31', '2026-02-28', '2026-03-31', '2026-04-30', '2026-05-31', '2026-06-30'];
$snapTotal = 0;
foreach ($snapMonths as $sd) {
    $standings = calculate_standing_as_of($pdo, $sd);
    foreach ($standings as $s) {
        $insSnap->execute([$sd, $s['property_id'], (string)$s['block'], (string)$s['lot'], $s['owner_name'], (int)$s['unpaid_months'], money($s['total_arrears']), $s['standing'], (int)$s['membership_fee_paid'], (int)$s['has_payment_terms'], $sd . ' 23:00:00']);
        $snapTotal++;
    }
}
echo "  Delinquency snapshots: {$snapTotal} rows across " . count($snapMonths) . " month-ends.\n";

// ============================================================================
//  PHASE 10 — Flush audit log + rebuild tamper-evident hash chain
// ============================================================================
// Add a few config/system audit rows to round out the trail.
audit($USER_ADMIN, 'SETTINGS_UPDATE', 'Updated billing settings (dues rate, cutoff day).', '2024-01-05 09:00:00');
audit($USER_ADMIN, 'LOGIN', 'Administrator signed in.', '2026-07-06 08:30:00');
audit($USER_CASHIER, 'LOGIN', 'Cashier signed in.', '2026-07-06 08:35:00');
audit($USER_AUDITOR, 'AUDIT_VERIFY', 'Ran audit-log integrity verification — chain intact.', '2026-07-07 16:00:00');

usort($AUDIT, fn($a, $b) => strcmp($a[0], $b[0]));
$insAudit = $pdo->prepare("INSERT INTO audit_log (user_id, action, details, created_at) VALUES (?,?,?,?)");
foreach ($AUDIT as $row) {
    [$ts, $uid, $action, $details] = $row;
    $insAudit->execute([$uid, $action, $details, $ts]);
}
$auditCount = count($AUDIT);

$pdo->commit();
echo "  Audit rows inserted: {$auditCount}. Rebuilding hash chain...\n";

// Rebuild the SHA-256 hash chain under UTC (mirrors audit_chain_verify()).
$pdo->exec("SET time_zone = '+00:00'");
$rows = $pdo->query("SELECT id, user_id, action, IFNULL(details,'') AS details, DATE_FORMAT(created_at,'%Y-%m-%d %H:%i:%s') AS ts FROM audit_log ORDER BY id ASC")->fetchAll();
$prev = AUDIT_CHAIN_GENESIS;
$updHash = $pdo->prepare("UPDATE audit_log SET prev_hash=?, row_hash=? WHERE id=?");
$pdo->beginTransaction();
foreach ($rows as $r) {
    $rowHash = audit_chain_compute_row_hash($prev, (int)$r['id'], (int)$r['user_id'], (string)$r['action'], (string)$r['details'], (string)$r['ts']);
    $updHash->execute([$prev, $rowHash, (int)$r['id']]);
    $prev = $rowHash;
}
$pdo->commit();
$pdo->exec("SET time_zone = '+08:00'");

$verify = audit_chain_verify($pdo);
echo "  Audit chain: checked {$verify['checked']}, ok=" . ($verify['ok'] ? 'YES' : 'NO') . ", breaks=" . count($verify['breaks']) . "\n";

// ============================================================================
//  SUMMARY
// ============================================================================
function ct(PDO $pdo, string $t): int { return (int)$pdo->query("SELECT COUNT(*) FROM {$t}")->fetchColumn(); }
echo "\n=== RE-SEED COMPLETE — {$cfg['db_name']} ===\n";
foreach (['owners', 'properties', 'arrears', 'payments', 'journal_entries', 'journal_lines',
          'invoices', 'construction_permits', 'refunds', 'violations', 'fines', 'payment_terms',
          'car_stickers', 'discount_applications', 'tenants', 'concerns', 'maintenance_requests',
          'bookings', 'expenses', 'budget', 'announcements', 'events', 'homeowner_accounts',
          'delinquency_snapshots', 'collection_logs', 'gate_visitors', 'gate_messages',
          'property_events', 'audit_log', 'login_history'] as $t) {
    printf("  %-24s %6d\n", $t, ct($pdo, $t));
}
$occ = calculate_standing_as_of($pdo, REF_TODAY);
$byStanding = array_count_values(array_column($occ, 'standing'));
echo "  standing (today): " . json_encode($byStanding) . "\n";

// Trial balance check
$tb = $pdo->query("SELECT ROUND(SUM(debit),2) dr, ROUND(SUM(credit),2) cr FROM journal_lines")->fetch();
echo "  trial balance: DR={$tb['dr']} CR={$tb['cr']} (balanced=" . ($tb['dr'] === $tb['cr'] ? 'YES' : 'NO') . ")\n";
echo "Done.\n";

