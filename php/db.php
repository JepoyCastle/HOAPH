<?php
declare(strict_types=1);
/**
 * SaaS database connection — connects to hoaph_saas_db.
 */

/**
 * Create and return a PDO connection to the SaaS registry database.
 *
 * @return PDO
 * @throws \RuntimeException if the config file is missing
 */
function get_saas_db_connection(): PDO
{
    date_default_timezone_set('Asia/Manila');

    $cfg_path = '/etc/hoaph-saas/config.php';
    if (!file_exists($cfg_path)) {
        throw new \RuntimeException('SaaS config not found at ' . $cfg_path);
    }
    $cfg = require $cfg_path;

    $dsn = sprintf(
        'mysql:host=%s;dbname=%s;charset=%s',
        $cfg['db_host']    ?? 'localhost',
        $cfg['db_name']    ?? 'hoaph_saas_db',
        $cfg['db_charset'] ?? 'utf8mb4'
    );

    return new PDO($dsn, $cfg['db_user'] ?? 'root', $cfg['db_pass'] ?? '', [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
}
