<?php
// Idempotent performance-index applier (fixes broken migration 005).
// For each tenant DB: create each index only if its columns exist AND the index
// is absent. Uses online DDL (ALGORITHM=INPLACE, LOCK=NONE). Safe to re-run.
// Usage: php apply_perf_indexes.php            (dry-run: report only)
//        php apply_perf_indexes.php --apply    (actually create indexes)
$APPLY = in_array('--apply', $argv, true);

$indexes = [
  ['properties','idx_prop_status',['status']],
  ['properties','idx_prop_consolidated',['consolidated_with_id']],
  ['properties','idx_prop_block_lot',['block','lot']],
  ['payments','idx_pay_date_prop',['payment_date','property_id']],
  ['payments','idx_pay_type',['payment_type']],
  ['payments','idx_pay_due',['due_date_year','due_date_month']],
  ['arrears','idx_arr_prop_status',['property_id','status']],
  ['arrears','idx_arr_prop_type_status',['property_id','type','status']],
  ['arrears','idx_arr_period',['year','month']],
  ['arrears','idx_arr_source',['source_arrear_id']],
  ['audit_log','idx_audit_date',['created_at']],
  ['audit_log','idx_audit_user_action',['user_id','action']],
  ['maintenance_requests','idx_maint_status_priority',['status','priority']],
  ['maintenance_requests','idx_maint_prop',['property_id']],
  ['bookings','idx_book_time',['start_time','end_time']],
  ['bookings','idx_book_facility_status',['facility_id','status']],
  ['bookings','idx_book_amenity_time',['amenity','start_time']],
  ['concerns','idx_concern_status',['status']],
  ['concerns','idx_concern_prop',['property_id']],
  ['violations','idx_viol_prop',['property_id']],
  ['violations','idx_viol_status',['status']],
  ['expenses','idx_exp_date',['expense_date']],
  ['expenses','idx_exp_category',['category']],
  ['journal_entries','idx_je_date',['entry_date']],
  ['journal_entries','idx_je_status',['status']],
];

$dir = '/etc/hoaph-saas/tenants';
$configs = glob("$dir/hoaph_*.php");
echo ($APPLY ? "APPLY MODE\n" : "DRY-RUN (use --apply to create)\n");
$grand = ['created'=>0,'skipped'=>0,'nocol'=>0,'failed'=>0];

foreach ($configs as $cfgFile) {
  $c = require $cfgFile;
  $slug = basename($cfgFile, '.php');
  echo "\n=== $slug ({$c['db_name']}) ===\n";
  try {
    $p = new PDO("mysql:host={$c['db_host']};dbname={$c['db_name']};charset=utf8mb4", $c['db_user'], $c['db_pass'], [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
  } catch (Throwable $e) { echo "  CONNECT FAIL: {$e->getMessage()}\n"; continue; }
  $db = $c['db_name'];
  foreach ($indexes as [$t,$idx,$cols]) {
    $te = $p->prepare("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=?");
    $te->execute([$db,$t]);
    if (!$te->fetchColumn()) { echo "  nocol  $t.$idx (no table)\n"; $grand['nocol']++; continue; }
    $missing = [];
    foreach ($cols as $col) {
      $ce = $p->prepare("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND COLUMN_NAME=?");
      $ce->execute([$db,$t,$col]);
      if (!$ce->fetchColumn()) $missing[] = $col;
    }
    if ($missing) { echo "  nocol  $t.$idx (missing: ".implode(',',$missing).")\n"; $grand['nocol']++; continue; }
    $ie = $p->prepare("SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND INDEX_NAME=?");
    $ie->execute([$db,$t,$idx]);
    if ($ie->fetchColumn()) { echo "  skip   $t.$idx (exists)\n"; $grand['skipped']++; continue; }
    // Build column spec, adding a prefix length for TEXT/BLOB columns (which
    // cannot be indexed without one).
    $specs = [];
    foreach ($cols as $col) {
      $dtStmt = $p->prepare("SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND COLUMN_NAME=?");
      $dtStmt->execute([$db,$t,$col]);
      $dt = strtolower((string)$dtStmt->fetchColumn());
      $specs[] = in_array($dt, ['text','tinytext','mediumtext','longtext','blob','tinyblob','mediumblob','longblob'], true)
        ? "`$col`(32)" : "`$col`";
    }
    $colList = implode(',', $specs);
    $sql = "ALTER TABLE `$t` ADD INDEX `$idx` ($colList), ALGORITHM=INPLACE, LOCK=NONE";
    if (!$APPLY) { echo "  WOULD  $t.$idx ($colList)\n"; continue; }
    try { $p->exec($sql); echo "  CREATE $t.$idx ($colList)\n"; $grand['created']++; }
    catch (Throwable $e) {
      // Retry without online-DDL hints in case the table/engine rejects them.
      try { $p->exec("ALTER TABLE `$t` ADD INDEX `$idx` ($colList)"); echo "  CREATE $t.$idx (plain)\n"; $grand['created']++; }
      catch (Throwable $e2) { echo "  FAIL   $t.$idx: {$e2->getMessage()}\n"; $grand['failed']++; }
    }
  }
}
echo "\n=== TOTAL: created={$grand['created']} skipped={$grand['skipped']} nocol={$grand['nocol']} failed={$grand['failed']} ===\n";
