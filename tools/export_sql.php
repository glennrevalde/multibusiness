<?php
declare(strict_types=1);

/**
 * Writes one importable .sql file from the current installation:
 *   1. the company database (accounting + multi-business tables, all their rows, the audit trail triggers);
 *   2. when multi-company is on, the platform (master) database: companies, their databases and codes, Super Admins,
 *      which company each username belongs to.
 *
 *   php tools/export_sql.php --out=database/gsmart_multibusiness.sql --title="..."
 *   php tools/export_sql.php --no-create-db          leave out CREATE DATABASE / USE (import into a database you chose)
 *
 * Import with phpMyAdmin (Import tab), Navicat (Execute SQL File) or:  mysql -u root -p < file.sql
 * Importing it replaces every table of both databases. Use it for backups too.
 */
if (PHP_SAPI !== 'cli') {
    exit('Run this from the command line.');
}

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/lib.php';

$opts = getopt('', ['out::', 'no-create-db', 'title::', 'note::']);
$out = $opts['out'] ?? (APP_ROOT . '/database/gsmart_multibusiness.sql');
$name = $GLOBALS['CONFIG']['db']['name'];
$pdo = DB::pdo();

$strip = function (string $sql): string {
    $sql = preg_replace('/^SET FOREIGN_KEY_CHECKS\s*=\s*[01];\s*$/mi', '', $sql);
    return trim(preg_replace('/^SET NAMES utf8mb4;\s*$/mi', '', $sql));
};
$schema = $strip(file_get_contents(APP_ROOT . '/database/schema.sql'));
$mbSchema = $strip(file_get_contents(APP_ROOT . '/database/mb_schema.sql'));
$triggers = file_get_contents(APP_ROOT . '/database/triggers.sql');
$tables = array_merge(schema_tables(APP_ROOT . '/database/schema.sql'), schema_tables(APP_ROOT . '/database/mb_schema.sql'));
$counts = [];
foreach ($tables as $t) {
    $counts[$t] = (int)$pdo->query("SELECT COUNT(*) FROM `$t`")->fetchColumn();
}
$title = $opts['title'] ?? 'G-SMaRT Multi-Business System - complete database';
$txns = $counts['transactions'] ?? 0;
$master = Master::enabled() ? Master::dbName() : null;

$head = "-- =====================================================================\n"
    . "--  $title\n"
    . '--  Generated ' . date('Y-m-d H:i:s P') . "\n"
    . "--  Company database `$name`: " . count($tables) . ' tables, ' . array_sum($counts) . " rows ($txns accounting transactions)\n"
    . ($master ? "--  Platform database `$master`: companies, Super Admins, usernames (multi-company on)\n" : '')
    . (isset($opts['note']) ? '--  ' . str_replace("\n", "\n--  ", (string)$opts['note']) . "\n" : '')
    . "--\n"
    . "--  Import:  phpMyAdmin > Import > choose this file > Go   (or Navicat: Execute SQL File)\n"
    . "--      or:  mysql -u root -p < " . basename($out) . "\n"
    . "--  Works on MySQL 5.5.3 or newer (5.5, 5.6, 5.7, 8.x) and MariaDB 5.5 or newer.\n"
    . "--  Import as root (or a user with CREATE, INSERT, REFERENCES and TRIGGER privileges).\n"
    . "--  WARNING: importing drops and recreates every table of the databases below.\n"
    . "-- =====================================================================\n\n"
    . "SET NAMES utf8mb4;\n"
    . "SET FOREIGN_KEY_CHECKS = 0;\n"
    . "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n"
    . "SET time_zone = '" . date('P') . "';\n\n";
if (!isset($opts['no-create-db'])) {
    $head .= "CREATE DATABASE IF NOT EXISTS `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\n"
        . "USE `$name`;\n\n";
}

$sql = $head
    . "-- ---------------------------------------------------------------------\n"
    . "--  1. TABLES: accounting\n"
    . "-- ---------------------------------------------------------------------\n"
    . $schema . "\n\n"
    . "-- ---------------------------------------------------------------------\n"
    . "--  2. TABLES: multi-business (courts, carwash, coffee shop, billing, customers, staff, stock)\n"
    . "-- ---------------------------------------------------------------------\n"
    . $mbSchema . "\n\n"
    . "-- ---------------------------------------------------------------------\n"
    . "--  3. DATA\n"
    . "-- ---------------------------------------------------------------------\n"
    . export_data($pdo, $tables) . "\n"
    . "-- ---------------------------------------------------------------------\n"
    . "--  4. AUDIT TRAIL PROTECTION (created after the data is loaded)\n"
    . "-- ---------------------------------------------------------------------\n"
    . trim($triggers) . "\n\n";

if ($master && !isset($opts['no-create-db'])) {
    $mpdo = Master::sql()->pdo;
    $mTables = schema_tables(APP_ROOT . '/database/master_schema.sql');
    $mSchema = $strip(file_get_contents(APP_ROOT . '/database/master_schema.sql'));
    $drops = implode("\n", array_map(fn($t) => "DROP TABLE IF EXISTS `$t`;", array_reverse($mTables)));
    $sql .= "-- ---------------------------------------------------------------------\n"
        . "--  5. PLATFORM DATABASE (multi-company: Super Admin, companies, codes, usernames)\n"
        . "--     The program finds it through storage/platform/multi_company.json.\n"
        . "-- ---------------------------------------------------------------------\n"
        . "CREATE DATABASE IF NOT EXISTS `$master` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\n"
        . "USE `$master`;\n"
        . $drops . "\n" . $mSchema . "\n"
        . export_data($mpdo, $mTables) . "\n"
        . "USE `$name`;\n\n";
}
$sql .= "SET FOREIGN_KEY_CHECKS = 1;\n";

file_put_contents($out, $sql);
out(sprintf('Wrote %s (%s KB, %d tables, %d rows%s).', $out, number_format(strlen($sql) / 1024), count($tables), array_sum($counts), $master ? ", platform database $master" : ''));
