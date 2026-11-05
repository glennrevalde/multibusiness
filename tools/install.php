<?php
declare(strict_types=1);

/**
 * Command-line installer.
 *
 *   php tools/install.php            create the database (if missing), tables, triggers and master data
 *   php tools/install.php --demo     ... plus sample transactions
 *   php tools/install.php --drop     drop and recreate the database first (DESTROYS DATA)
 *   php tools/install.php --platform ... and switch multi-company on: master database, Super Admin
 *                                    (superadmin / Super@12345), this database registered as Company 1
 *
 * Database settings come from config/config.php (or DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS).
 */
if (PHP_SAPI !== 'cli') {
    exit('Run this from the command line.');
}

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/lib.php';
require __DIR__ . '/seed.php';

$opts = getopt('', ['demo', 'drop', 'platform']);
$name = $GLOBALS['CONFIG']['db']['name'];

$server = server_pdo();
if (isset($opts['drop'])) {
    out("Dropping database `$name` ...");
    $server->exec("DROP DATABASE IF EXISTS `$name`");
    if (isset($opts['platform'])) {
        $master = substr($name, 0, 57) . '_master';
        out("Dropping the platform database `$master` ...");
        $server->exec("DROP DATABASE IF EXISTS `$master`");
        @unlink(APP_ROOT . '/storage/platform/multi_company.json');
    }
}
$server->exec("CREATE DATABASE IF NOT EXISTS `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
// a fresh single-company install: the multi-company switch file of an earlier installation no longer applies
if (isset($opts['drop']) && !isset($opts['platform'])) {
    @unlink(APP_ROOT . '/storage/platform/multi_company.json');
}

$pdo = DB::pdo();
$existing = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'users'")->fetchColumn();
if ($existing && !isset($opts['drop'])) {
    out('The database already has tables. Use --drop to reinstall (this deletes all data).');
    exit(1);
}

out('Creating tables ...');
run_sql_file($pdo, APP_ROOT . '/database/schema.sql');
out('Creating the multi-business tables ...');
run_sql_file($pdo, APP_ROOT . '/database/mb_schema.sql');
out('Creating audit trail protection triggers ...');
run_sql_file($pdo, APP_ROOT . '/database/triggers.sql');

out('Loading master data ...');
DB::tx(function () {
    seed_master_data();
});

if (isset($opts['demo'])) {
    require __DIR__ . '/demo_data.php';
    out('Recording sample transactions ...');
    load_demo_data();
}

if (isset($opts['platform'])) {
    out('Switching multi-company on ...');
    $admin = (int)DB::value("SELECT id FROM users WHERE username = 'admin'");
    Auth::actAs($admin);
    $r = Provision::setupPrimary(['username' => 'superadmin', 'full_name' => 'Platform Super Admin', 'email' => 'superadmin@gsmart.local', 'password' => 'Super@12345'],
        ['name' => Settings::get('company_name'), 'address' => Settings::get('company_address'), 'contact_person' => 'Liza Mercado', 'phone' => Settings::get('company_phone'),
            'email' => Settings::get('company_email'), 'tin' => Settings::get('company_tin')], $admin, false);
    out('  master database ' . $r['master_db'] . ', Company 1 code ' . CompanyCode::display($r['code']) . '. Super Admin: superadmin / Super@12345 (platform.php).');
}

out('Done. Log in as admin / Admin@12345 (you will be asked to choose a new password).');
