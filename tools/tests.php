<?php
declare(strict_types=1);

/**
 * Automated tests of the multi-business system (spec Module P: P1 Pickleball, P2 Carwash, P3 Coffee, P4 Integrated and
 * Security). Every test works on real records in a database of its own and checks what was stored, never a message.
 *
 *   php tools/tests.php                 builds <database>_test from the clean install, runs every test, then drops it
 *   php tools/tests.php --keep          ... and keeps the test database to look at
 *   php tools/tests.php --only=P2       one group
 *
 * The concurrency tests start several PHP processes that try the same thing at the same instant (same court slot,
 * same bay, same payment). The security tests start a PHP web server on the test database and use the real pages
 * with real logins. Nothing touches the main database.
 */
if (PHP_SAPI !== 'cli') {
    exit('Run this from the command line.');
}
$opts = getopt('', ['keep', 'only:', 'worker:', 'arg:', 'at:']);
$base = (require __DIR__ . '/../config/config.php')['db']['name'];
$testDb = getenv('TEST_DB') ?: $base . '_test';
putenv('DB_NAME=' . $testDb);
$_ENV['DB_NAME'] = $testDb;

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/lib.php';
require __DIR__ . '/../views/layout.php';
require __DIR__ . '/../modules/txn/_common.php';

// -------------------------------------------------------------------- worker processes (concurrency tests)
if (isset($opts['worker'])) {
    $arg = json_decode((string)($opts['arg'] ?? '{}'), true);
    MB::setClock((int)$arg['clock']);
    Auth::actAs((int)$arg['user']);
    $at = (float)($opts['at'] ?? 0);
    while (microtime(true) < $at) {
        usleep(500);
    }
    try {
        switch ($opts['worker']) {
            case 'book':
                [$id] = PB::book(['court_id' => $arg['court'], 'customer_id' => $arg['customer'], 'start' => $arg['start'], 'minutes' => 60, 'channel' => 'walk_in', 'confirm' => true]);
                echo "OK $id";
                break;
            case 'pay':
                $id = Billing::collect(['customer_id' => $arg['customer'], 'allocations' => [$arg['invoice'] => $arg['amount']], 'idem' => $arg['idem'],
                    'tenders' => [['method_id' => $arg['method'], 'amount' => $arg['amount'], 'reference' => 'T' . getmypid()]]]);
                echo "OK $id";
                break;
            case 'assign':
                CW::assign($arg['job'], $arg['bay'], [$arg['staff']]);
                echo 'OK ' . $arg['job'];
                break;
            case 'consume':
                $t = StockUse::consume('cf', 'test_source', 777, 'recipe', [[$arg['item'], 0.01, 'test']], 'Concurrent consume', null, true);
                echo 'OK ' . (int)$t;
                break;
        }
    } catch (Throwable $e) {
        echo 'FAIL ' . str_replace("\n", ' ', $e->getMessage());
    }
    exit(0);
}

// -------------------------------------------------------------------- the test database
out("Test database: $testDb");
$server = server_pdo();
$server->exec("DROP DATABASE IF EXISTS `$testDb`");
$server->exec("CREATE DATABASE `$testDb` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo = DB::pdo();
run_sql_file($pdo, APP_ROOT . '/database/schema.sql');
run_sql_file($pdo, APP_ROOT . '/database/mb_schema.sql');
run_sql_file($pdo, APP_ROOT . '/database/triggers.sql');
require __DIR__ . '/seed.php';
DB::tx(fn() => seed_master_data());
DB::run("UPDATE users SET must_change_password = 0");
MB::reset();
out('Clean install loaded (' . (int)DB::value("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()") . ' tables).');

// a fixed clock two days ahead, 08:00: every booking and order is in the future, whatever the time the tests run
$day = date('Y-m-d', time() + 2 * 86400);
$clock0 = strtotime("$day 08:00:00");
MB::setClock($clock0);
$uid = fn(string $u) => (int)DB::value('SELECT id FROM users WHERE username = :u', ['u' => $u]);
$item = fn(string $code) => (int)DB::value('SELECT id FROM items WHERE code = :c', ['c' => $code]);
$pm = fn(string $name) => (int)DB::value('SELECT id FROM payment_methods WHERE name = :n', ['n' => $name]);
$court = fn(string $code) => (int)DB::value('SELECT id FROM pb_courts WHERE code = :c', ['c' => $code]);
$bay = fn(string $code) => (int)DB::value('SELECT id FROM cw_bays WHERE code = :c', ['c' => $code]);
$svc = fn(string $code) => (int)DB::value('SELECT id FROM cw_services WHERE code = :c', ['c' => $code]);
$emp = fn(string $no) => (int)DB::value('SELECT id FROM mb_employees WHERE employee_no = :n', ['n' => $no]);
$at = fn(string $hm) => strtotime("$day $hm:00");
/** the default choices of the option groups an item requires (sweetness ...) */
$req = fn(int $menuItem) => array_map('intval', DB::column('SELECT o.id FROM cf_modifier_options o JOIN cf_item_modifier_groups ig ON ig.group_id = o.group_id JOIN cf_modifier_groups g ON g.id = o.group_id
                                                           WHERE ig.item_id = :i AND g.min_pick > 0 AND o.is_default = 1 AND o.is_active = 1', ['i' => $menuItem]));
$clock = fn(string $hm) => MB::setClock(strtotime("$day $hm:00"));

// -------------------------------------------------------------------- the runner
$results = [];
$fails = 0;
function check(bool $ok, string $what): void
{
    if (!$ok) {
        throw new RuntimeException($what);
    }
}
function refuses(callable $fn, string $what): string
{
    try {
        $fn();
    } catch (UserError $e) {
        return $e->getMessage();
    }
    throw new RuntimeException("$what was accepted but must be refused");
}
$test = function (string $id, string $name, callable $fn) use (&$results, &$fails, $opts) {
    if (isset($opts['only']) && !str_starts_with($id, (string)$opts['only'])) {
        return;
    }
    $t = microtime(true);
    try {
        $note = $fn();
        $results[] = [$id, $name, 'PASS', is_string($note) ? $note : ''];
        out(sprintf('  PASS  %-6s %s%s', $id, $name, is_string($note) && $note !== '' ? "  ($note)" : ''));
    } catch (Throwable $e) {
        if (DB::inTransaction()) {
            DB::rollBack();
        }
        $fails++;
        $results[] = [$id, $name, 'FAIL', $e->getMessage()];
        out(sprintf('  FAIL  %-6s %s: %s', $id, $name, $e->getMessage() . ($e instanceof UserError ? '' : ' @' . basename($e->getFile()) . ':' . $e->getLine())));
    }
    $results[count($results) - 1][] = round((microtime(true) - $t) * 1000);
};
/** Runs $n workers that all start at the same instant; returns their outputs */
$race = function (string $worker, array $args) use ($testDb): array {
    $at = microtime(true) + 1.2;
    $procs = [];
    foreach ($args as $a) {
        $cmd = [PHP_BINARY, __FILE__, '--worker=' . $worker, '--arg=' . json_encode($a), '--at=' . $at];
        $procs[] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['DB_NAME' => $testDb, 'TEST_DB' => $testDb] + getenv());
        $GLOBALS['_pipes'][] = $pipes;
    }
    $out = [];
    foreach ($procs as $i => $p) {
        $out[] = trim(stream_get_contents($GLOBALS['_pipes'][$i][1]) . stream_get_contents($GLOBALS['_pipes'][$i][2]));
        proc_close($p);
    }
    $GLOBALS['_pipes'] = [];
    return $out;
};
$journalBalanced = fn() => abs((float)DB::value('SELECT COALESCE(SUM(debit) - SUM(credit), 0) FROM journal_lines')) < 0.005;
$tbBalanced = fn() => abs((float)DB::value('SELECT COALESCE(SUM(jl.debit) - SUM(jl.credit), 0) FROM journal_lines jl JOIN transactions t ON t.id = jl.txn_id WHERE t.is_voided = 0')) < 0.005;

// stock comes in through the books: one supplier bill per business location
$vendor = DB::insert('vendors', ['name' => 'Test Supplies Co.']);
$vat = (int)DB::value("SELECT id FROM tax_codes WHERE code = 'VAT12'");
$buy = function (array $lines, string $siteCode) use ($vendor, $vat, $item) {
    Auth::actAs((int)DB::value("SELECT id FROM users WHERE username = 'admin'"));
    $site = (int)DB::value('SELECT id FROM sites WHERE code = :c', ['c' => $siteCode]);
    $rows = [];
    foreach ($lines as [$code, $q]) {
        $rows[] = ['item_id' => $item($code), 'qty' => $q, 'rate' => (float)DB::value('SELECT cost FROM items WHERE code = :c', ['c' => $code]), 'tax_code_id' => $vat, 'site_id' => $site];
    }
    return Txn::save('bill', ['txn_date' => today(), 'vendor_id' => $vendor, 'ref_no' => 'T-' . mt_rand(1000, 9999), 'account_id' => Accts::get('ap'), 'due_date' => today(), 'memo' => 'Test stock'],
        parse_item_lines($rows, 'purchase'));
};
$onHand = fn(string $code, string $siteCode) => Stock::onHand($item($code), (int)DB::value('SELECT id FROM sites WHERE code = :c', ['c' => $siteCode]));

Auth::actAs($uid('cashier1'));
$session = Billing::openNewSession(2000, 'Test counter');

// ====================================================================== P1 Pickleball
out("\nP1 Pickleball");
$ctx = [];
$test('P1.1', 'Create a court, its rate and availability; create a customer', function () use (&$ctx, $uid, $at) {
    Auth::actAs($uid('admin'));
    $ctx['court'] = DB::insert('pb_courts', ['code' => 'T1', 'name' => 'Test Court', 'branch_id' => MB::defaultBranch(), 'setting' => 'indoor', 'surface' => 'Acrylic', 'capacity' => 4, 'status' => 'active', 'sort_order' => 9]);
    DB::insert('pb_court_rates', ['court_id' => $ctx['court'], 'name' => 'All day', 'days' => '1,2,3,4,5,6,7', 'start_time' => '06:00:00', 'end_time' => '22:00:00', 'hourly_rate' => 500, 'member_rate' => 400, 'priority' => 50, 'is_active' => 1]);
    $slots = PB::daySlots($ctx['court'], date('Y-m-d', $at('08:00')));
    check(($slots['10:00']['state'] ?? '') === 'free', 'The new court is not free at 10:00');
    $ctx['cust'] = MB::findOrCreateCustomer('Paula Tester', '09170000001', 'paula@test.local');
    check($ctx['cust'] === MB::findOrCreateCustomer('Paula T.', '09170000001'), 'The same mobile made a second customer');
    $p = PB::price($ctx['court'], date('Y-m-d H:i:s', $at('10:00')), date('Y-m-d H:i:s', $at('11:00')), $ctx['cust']);
    check(abs($p['net'] - 500) < 0.01, 'Price of one hour is ' . $p['net'] . ', expected 500');
    return 'court T1 at P500/hour, ' . count($slots) . ' slots';
});
$test('P1.2', 'Reserve an open court; refuse an overlapping booking', function () use (&$ctx, $uid, $at) {
    Auth::actAs($uid('pbattendant'));
    [$ctx['res']] = PB::book(['court_id' => $ctx['court'], 'customer_id' => $ctx['cust'], 'start' => date('Y-m-d H:i', $at('10:00')), 'minutes' => 60, 'channel' => 'walk_in']);
    $r = PB::get($ctx['res']);
    check($r['status'] === 'pending_payment' && (float)$r['total'] === 500.0 && (float)$r['deposit_required'] === 250.0, 'Booking stored wrong: ' . $r['status'] . ' ' . $r['total']);
    check((int)DB::value('SELECT COUNT(*) FROM pb_court_slots WHERE reservation_id = :r', ['r' => $ctx['res']]) === 2, 'Two 30-minute slots were not taken');
    $why = refuses(fn() => PB::book(['court_id' => $ctx['court'], 'customer_id' => $ctx['cust'], 'start' => date('Y-m-d H:i', $at('10:30')), 'minutes' => 60, 'channel' => 'walk_in']), 'An overlapping booking');
    check((int)DB::value("SELECT COUNT(*) FROM pb_reservations WHERE court_id = :c AND status <> 'cancelled'", ['c' => $ctx['court']]) === 1, 'The refused booking left a record');
    return 'refused: ' . mb_strimwidth($why, 0, 60, '...');
});
$test('P1.3', 'Concurrent booking attempts on one slot: only one wins', function () use (&$ctx, $uid, $at, $race, $clock0) {
    $args = [];
    for ($i = 0; $i < 5; $i++) {
        $args[] = ['clock' => $clock0, 'user' => $uid('pbattendant'), 'court' => $ctx['court'], 'customer' => $ctx['cust'], 'start' => date('Y-m-d H:i', $at('14:00'))];
    }
    $out = $race('book', $args);
    $ok = count(array_filter($out, fn($o) => str_starts_with($o, 'OK')));
    check($ok === 1, "$ok of 5 simultaneous bookings went through: " . implode(' | ', $out));
    check((int)DB::value('SELECT COUNT(*) FROM pb_court_slots WHERE court_id = :c AND slot_at = :s', ['c' => $ctx['court'], 's' => date('Y-m-d H:i:s', $at('14:00'))]) === 1, 'The slot is held twice');
    return '5 processes at once, 1 booked, 4 refused';
});
$test('P1.4', 'Deposit and remaining balance; payment applied to the booking invoice', function () use (&$ctx, $uid, $pm) {
    Auth::actAs($uid('cashier1'));
    $inv = Billing::invoiceFor('pb_reservation', $ctx['res']);
    $rid = Billing::collect(['customer_id' => $ctx['cust'], 'allocations' => [(int)$inv['id'] => 250], 'tenders' => [['method_id' => $pm('Cash'), 'amount' => 300]], 'idem' => MB::newKey()]);
    $r = DB::row('SELECT * FROM bl_receipts WHERE id = :id', ['id' => $rid]);
    $inv = Billing::refresh((int)$inv['id']);
    check((float)$r['change_given'] === 50.0, 'Change should be 50, is ' . $r['change_given']);
    check($inv['status'] === 'partial' && (float)$inv['balance'] === 250.0, 'Invoice should be partly paid with 250 left: ' . $inv['status'] . ' ' . $inv['balance']);
    check(PB::get($ctx['res'])['status'] === 'confirmed', 'The deposit did not confirm the booking');
    $applied = (float)DB::value("SELECT COALESCE(SUM(a.amount),0) FROM payment_applications a JOIN bl_tenders t ON t.txn_id = a.payment_txn_id WHERE t.receipt_id = :r", ['r' => $rid]);
    check(abs($applied - 250) < 0.01, 'The accounting payment is not applied to the invoice (' . $applied . ')');
    return 'deposit 250 of 500, change 50, balance 250';
});
$test('P1.5', 'Check in and out; extend when free; refuse a conflicting extension', function () use (&$ctx, $uid, $at, $clock) {
    Auth::actAs($uid('pbattendant'));
    $clock('09:50');
    PB::checkIn($ctx['res']);
    PB::extend($ctx['res'], 30);
    check(PB::get($ctx['res'])['ends_at'] === date('Y-m-d H:i:s', $at('11:30')), 'The extension did not move the end to 11:30');
    [$other] = PB::book(['court_id' => $ctx['court'], 'customer_id' => MB::walkInId(), 'start' => date('Y-m-d H:i', $at('11:30')), 'minutes' => 60, 'channel' => 'walk_in', 'confirm' => true]);
    refuses(fn() => PB::extend($ctx['res'], 30), 'An extension into the next booking');
    $clock('11:28');
    PB::checkOut($ctx['res']);
    $r = PB::get($ctx['res']);
    check($r['status'] === 'completed' && abs((float)$r['total'] - 750) < 0.01, 'Checked out with total ' . $r['total'] . ' (expected 750 after the extension)');
    check(DB::value('SELECT floor_state FROM pb_courts WHERE id = :c', ['c' => $ctx['court']]) === 'cleaning', 'The court did not go to cleaning');
    $ctx['next'] = $other;
    return 'extended to 11:30, second extension refused, total 750';
});
$test('P1.6', 'Cancellation, no-show and refund; occupancy and the books follow', function () use (&$ctx, $uid, $at, $clock, $pm) {
    Auth::actAs($uid('pbattendant'));
    $clock('08:10');
    [$c1] = PB::book(['court_id' => $ctx['court'], 'customer_id' => $ctx['cust'], 'start' => date('Y-m-d H:i', $at('18:00')), 'minutes' => 60, 'channel' => 'walk_in']);
    Auth::actAs($uid('cashier1'));
    $inv = Billing::invoiceFor('pb_reservation', $c1);
    Billing::collect(['customer_id' => $ctx['cust'], 'allocations' => [(int)$inv['id'] => 500], 'tenders' => [['method_id' => $pm('Cash'), 'amount' => 500]], 'idem' => MB::newKey()]);
    Auth::actAs($uid('pbmanager'));
    PB::cancel($c1, 'Rain', true);
    check(PB::get($c1)['status'] === 'cancelled', 'Not cancelled');
    check(!DB::value('SELECT COUNT(*) FROM pb_court_slots WHERE reservation_id = :r', ['r' => $c1]), 'The cancelled booking still holds its slots');
    check((PB::daySlots($ctx['court'], date('Y-m-d', $at('18:00')))['18:00']['state'] ?? '') === 'free', 'The court is not free again at 18:00');
    $credit = Billing::creditOf($ctx['cust']);
    check($credit >= 500 - 0.01, 'The payment did not become credit (' . $credit . ')');
    Auth::actAs($uid('cashier1'));
    $rf = Billing::requestRefund(['customer_id' => $ctx['cust'], 'amount' => 500, 'reason' => 'Cancelled for rain', 'method_id' => $pm('Cash'), 'business' => 'pb']);
    refuses(fn() => Billing::payRefund($rf), 'A cashier paying a refund nobody approved');
    Auth::actAs($uid('pbmanager'));
    Billing::approveRefund($rf, true);
    Auth::actAs($uid('cashier1'));
    Billing::payRefund($rf);
    $f = DB::row('SELECT * FROM bl_refunds WHERE id = :id', ['id' => $rf]);
    check($f['status'] === 'paid' && $f['txn_id'] && DB::value('SELECT txn_type FROM transactions WHERE id = :t', ['t' => $f['txn_id']]) === 'refund', 'The refund is not a Refund in the books');
    // a no-show is charged its fee
    Auth::actAs($uid('pbattendant'));
    $clock('12:45');
    PB::noShow($ctx['next']);
    $fee = (float)DB::value("SELECT COALESCE(SUM(amount),0) FROM pb_reservation_charges WHERE reservation_id = :r AND kind = 'no_show_fee' AND is_void = 0", ['r' => $ctx['next']]);
    check(PB::get($ctx['next'])['status'] === 'no_show' && $fee > 0, 'No-show fee missing');
    return 'refund 500 paid after approval, no-show fee ' . money($fee);
});
$test('P1.7', 'Reservation, collection, utilization and membership/rental reports agree with the records', function () use (&$ctx, $uid, $day, $pm, $clock) {
    Auth::actAs($uid('admin'));
    $f = ['from' => $day, 'to' => $day, 'status' => '', 'biz' => '', 'by' => ''];
    $rows = Report::get('pb_bookings')['run']($f)['rows'];
    check(in_array(PB::get($ctx['res'])['ref_no'], array_column($rows, 'ref'), true), 'The booking is missing from the bookings report');
    $util = Report::get('pb_utilization')['run']($f);
    $t1 = array_values(array_filter($util['rows'], fn($r) => str_starts_with($r['court'], 'T1')))[0] ?? null;
    check($t1 && $t1['hours'] >= 2.0, 'Utilization of T1 should count at least 2 hours');
    $coll = Report::get('bl_collections')['run']($f);
    $posted = (float)DB::value("SELECT COALESCE(SUM(a.amount),0) FROM bl_allocations a JOIN bl_tenders t ON t.id = a.tender_id JOIN bl_receipts r ON r.id = t.receipt_id WHERE t.status = 'posted' AND r.status <> 'void' AND DATE(r.created_at) = :d", ['d' => $day]);
    check(abs($coll['totals']['total'] - $posted) < 0.01, 'Collections report ' . $coll['totals']['total'] . ' vs records ' . $posted);
    $clock('13:00');
    Auth::actAs($uid('pbattendant'));
    $mid = PB::sellMembership($ctx['cust'], (int)DB::value("SELECT id FROM pb_membership_plans WHERE code = 'MON-BASIC'"), $day);
    $rent = PB::rent($ctx['cust'], (int)DB::value("SELECT id FROM pb_equipment ORDER BY id LIMIT 1"), 2);
    PB::returnRental($rent, 2, 0, 0, 0, '');
    $mem = Report::get('pb_membership')['run']($f);
    $rent = Report::get('pb_rentals')['run']($f);
    check(in_array(DB::value('SELECT member_no FROM pb_memberships WHERE id = :m', ['m' => $mid]), array_column($mem['rows'], 'member'), true), 'Membership missing from its report');
    check($rent['totals']['n'] >= 1, 'Rental missing from its report');
    return 'bookings, utilization, collections (' . money($posted) . '), membership and rentals reports match';
});

// ====================================================================== P2 Carwash
out("\nP2 Carwash");
$test('P2.1', 'Create a bay, a package, vehicle classes, materials and opening stock', function () use (&$ctx, $uid, $buy, $onHand, $svc) {
    Auth::actAs($uid('admin'));
    $sedan = (int)DB::value("SELECT id FROM cw_vehicle_classes WHERE code = 'SEDAN'");
    $ctx['bayT'] = DB::insert('cw_bays', ['code' => 'BT', 'name' => 'Test Bay', 'branch_id' => MB::defaultBranch(), 'bay_type' => 'wash', 'vehicle_classes' => (string)$sedan, 'status' => 'available', 'sort_order' => 9]);
    $ctx['pkg'] = DB::insert('cw_services', ['code' => 'PKG-T', 'name' => 'Test Package', 'category' => 'package', 'est_minutes' => 50, 'attendants' => 1, 'is_package' => 1,
        'package_items' => $svc('BASIC') . ',' . $svc('VACUUM'), 'is_active' => 1]);
    DB::insert('cw_service_prices', ['service_id' => $ctx['pkg'], 'vehicle_class_id' => $sedan, 'price' => 448, 'est_minutes' => 50]);
    $buy([['CW-SHAMPOO', 10], ['CW-TIREBLK', 5], ['CW-GLASS', 5], ['CW-WAX', 2], ['CW-SCENT', 20], ['CW-INTERIOR', 5], ['CW-WATERTX', 20], ['CW-DEGREASER', 4], ['CW-POLISH', 1]], 'CW-SUP');
    check($onHand('CW-SHAMPOO', 'CW-SUP') >= 10, 'Shampoo did not reach the carwash supply room');
    check(count(CW::standardMaterials($ctx['pkg'], $sedan)) > 0, 'The package brings no standard materials');
    $ctx['sedan'] = $sedan;
    return 'bay BT, package of Basic + Vacuum, stock received by bill';
});
$test('P2.2', 'Register a new and a returning vehicle; job, queue and a suitable bay', function () use (&$ctx, $uid, $bay, $emp) {
    Auth::actAs($uid('cwattendant'));
    $ctx['cwcust'] = MB::findOrCreateCustomer('Carl Tester', '09170000002');
    $v1 = CW::vehicle('TST 1001', $ctx['sedan'], $ctx['cwcust'], ['brand' => 'Toyota', 'model' => 'Vios']);
    check($v1 === CW::vehicle('tst  1001', $ctx['sedan'], $ctx['cwcust']), 'The same plate made a second vehicle');
    $ctx['job'] = CW::create(['customer_id' => $ctx['cwcust'], 'vehicle_id' => $v1, 'services' => [$ctx['pkg']]]);
    check(CW::job($ctx['job'])['status'] === 'queued', 'The job is not in the queue');
    $moto = $bay('B3');
    refuses(fn() => CW::assign($ctx['job'], $moto, [$emp('EMP-010')]), 'A sedan in the motorcycle bay');
    CW::assign($ctx['job'], $ctx['bayT'], [$emp('EMP-010')]);
    check(CW::job($ctx['job'])['status'] === 'assigned', 'Not assigned');
    return 'plate normalized, unsuitable bay refused';
});
$test('P2.3', 'Refuse a conflicting bay assignment; record the start time and the staff', function () use (&$ctx, $uid, $emp, $race, $clock0) {
    Auth::actAs($uid('cwattendant'));
    $v2 = CW::vehicle('TST 1002', $ctx['sedan'], $ctx['cwcust']);
    $j2 = CW::create(['customer_id' => $ctx['cwcust'], 'vehicle_id' => $v2, 'services' => [(int)DB::value("SELECT id FROM cw_services WHERE code = 'BASIC'")]]);
    refuses(fn() => CW::assign($j2, $ctx['bayT'], [$emp('EMP-013')]), 'A second car in a busy bay');
    // two attendants put two cars in the same free bay at the same instant: one bay, one car
    $b2 = (int)DB::value("SELECT id FROM cw_bays WHERE code = 'B2'");
    $v3 = CW::vehicle('TST 1003', $ctx['sedan'], $ctx['cwcust']);
    $j3 = CW::create(['customer_id' => $ctx['cwcust'], 'vehicle_id' => $v3, 'services' => [(int)DB::value("SELECT id FROM cw_services WHERE code = 'BASIC'")]]);
    $out = $race('assign', [['clock' => $clock0, 'user' => $uid('cwattendant'), 'job' => $j2, 'bay' => $b2, 'staff' => $emp('EMP-013')],
        ['clock' => $clock0, 'user' => $uid('cwattendant'), 'job' => $j3, 'bay' => $b2, 'staff' => $emp('EMP-014')]]);
    $ok = count(array_filter($out, fn($o) => str_starts_with($o, 'OK')));
    check($ok === 1, "$ok of 2 simultaneous assignments to bay B2 went through: " . implode(' | ', $out));
    check((int)DB::value('SELECT COUNT(*) FROM cw_jobs WHERE active_bay_id = :b', ['b' => $b2]) === 1, 'Bay B2 holds more than one job');
    CW::step($ctx['job'], 'start');
    $j = CW::job($ctx['job']);
    check($j['status'] === 'washing' && $j['started_at'] === MB::now(), 'Start time not recorded');
    check((int)DB::value('SELECT COUNT(*) FROM cw_job_staff WHERE job_id = :j AND employee_id = :e', ['j' => $ctx['job'], 'e' => $emp('EMP-010')]) === 1, 'The attendant is not on the job');
    return 'busy bay refused; 2 processes on one bay: 1 assigned';
});
$test('P2.4', 'Actual materials, an extra service and the quality check', function () use (&$ctx, $uid, $item, $svc, $clock) {
    Auth::actAs($uid('cwattendant'));
    $clock('08:40');
    CW::addService($ctx['job'], $svc('WAX'));
    $mats = DB::all('SELECT * FROM cw_job_materials WHERE job_id = :j', ['j' => $ctx['job']]);
    check((bool)$mats, 'No standard materials on the job');
    $sh = array_values(array_filter($mats, fn($m) => (int)$m['item_id'] === $item('CW-SHAMPOO')))[0];
    refuses(fn() => CW::saveMaterials($ctx['job'], [(int)$sh['item_id'] => [(float)$sh['std_qty'] * 1.2, '']]), 'Using 20% more shampoo without a note');
    CW::saveMaterials($ctx['job'], [(int)$sh['item_id'] => [(float)$sh['std_qty'] * 1.2, 'Muddy undercarriage']]);
    CW::step($ctx['job'], 'qc');
    CW::qualityCheck($ctx['job'], [1, 1, 1, 1, 1, 1], true, '');
    $j = CW::job($ctx['job']);
    check($j['status'] === 'completed' && abs((float)$j['total'] - (448 + (float)DB::value('SELECT price FROM cw_service_prices WHERE service_id = :s AND vehicle_class_id = :c', ['s' => $svc('WAX'), 'c' => $ctx['sedan']]))) < 0.01, 'Job total or status wrong: ' . $j['status'] . ' ' . $j['total']);
    return 'wax added, +20% shampoo with a note, QC passed';
});
$test('P2.5', 'Collect, release, clear the bay; materials leave stock exactly once', function () use (&$ctx, $uid, $onHand, $pm, $item) {
    $before = $onHand('CW-SHAMPOO', 'CW-SUP');
    $actual = (float)DB::value('SELECT actual_qty FROM cw_job_materials WHERE job_id = :j AND item_id = :i', ['j' => $ctx['job'], 'i' => $item('CW-SHAMPOO')]);
    Auth::actAs($uid('cwattendant'));
    refuses(fn() => CW::release($ctx['job']), 'Releasing an unpaid car');
    Auth::actAs($uid('cashier1'));
    $inv = Billing::invoiceFor('cw_job', $ctx['job']);
    Billing::collect(['customer_id' => $ctx['cwcust'], 'allocations' => [(int)$inv['id'] => (float)$inv['balance']], 'tenders' => [['method_id' => $pm('GCash'), 'amount' => (float)$inv['balance'], 'reference' => 'GC555']], 'idem' => MB::newKey()]);
    Auth::actAs($uid('cwattendant'));
    CW::release($ctx['job']);
    CW::finalizeMaterials($ctx['job']);
    $after = $onHand('CW-SHAMPOO', 'CW-SUP');
    check(abs(($before - $after) - $actual) < 0.0001, 'Shampoo went down by ' . ($before - $after) . ', used ' . $actual);
    check((int)DB::value("SELECT COUNT(*) FROM mb_postings WHERE source_type = 'cw_job' AND source_id = :j AND purpose = 'materials'", ['j' => $ctx['job']]) === 1, 'Materials posted more than once');
    check(DB::value('SELECT status FROM cw_bays WHERE id = :b', ['b' => $ctx['bayT']]) === 'cleaning' && !DB::value('SELECT active_bay_id FROM cw_jobs WHERE id = :j', ['j' => $ctx['job']]), 'The bay was not cleared');
    return 'shampoo out once (' . qty($actual) . ' L), bay to cleaning';
});
$test('P2.6', 'Job cost, gross profit, utilization and productivity are computed from the records', function () use (&$ctx, $uid, $day) {
    Auth::actAs($uid('admin'));
    $f = ['from' => $day, 'to' => $day, 'biz' => '', 'by' => ''];
    $j = CW::job($ctx['job']);
    $row = array_values(array_filter(Report::get('cw_job_profit')['run']($f)['rows'], fn($r) => $r['job'] === $j['job_no']))[0] ?? null;
    $posted = abs((float)DB::value('SELECT COALESCE(SUM(cost_amount),0) FROM transaction_lines WHERE txn_id = (SELECT txn_id FROM mb_postings WHERE source_type = \'cw_job\' AND source_id = :j AND purpose = \'materials\')', ['j' => $ctx['job']]));
    check($row && abs($row['cost'] - $posted) < 0.01, 'Job cost ' . ($row['cost'] ?? 'missing') . ' differs from the stock posting ' . $posted);
    check(abs($row['margin'] - ((float)$j['total'] / 1.12 - $posted)) < 0.02, 'Gross profit is not sales before VAT less materials');
    $bays = Report::get('cw_bay_util')['run']($f)['rows'];
    $staff = Report::get('cw_staff')['run']($f)['rows'];
    check(in_array('Rey Navarro', array_column($staff, 'name'), true), 'The attendant is missing from productivity');
    check(count($bays) >= 5, 'Bay utilization does not list the bays');
    return 'materials ' . money($posted) . ', margin ' . money($row['margin']);
});

// ====================================================================== P3 Coffee
out("\nP3 Coffee Shop");
$test('P3.1', 'Category, menu item, size, option, price and recipe: create, change and remove', function () use (&$ctx, $uid, $item) {
    Auth::actAs($uid('cfmanager'));
    $cat = DB::insert('cf_categories', ['name' => 'Test Drinks', 'sort_order' => 9, 'is_active' => 1]);
    $ctx['mi'] = DB::insert('cf_items', ['sku' => 'T-LAT', 'name' => 'Test Latte', 'category_id' => $cat, 'price' => 120, 'tax_class' => 'vat', 'temps' => 'hot,iced', 'status' => 'available', 'online' => 1]);
    $ctx['vS'] = DB::insert('cf_variants', ['item_id' => $ctx['mi'], 'name' => 'Small', 'price' => 120, 'sort_order' => 0, 'is_active' => 1]);
    $ctx['vL'] = DB::insert('cf_variants', ['item_id' => $ctx['mi'], 'name' => 'Large', 'price' => 160, 'sort_order' => 1, 'is_active' => 1]);
    DB::insert('cf_item_modifier_groups', ['item_id' => $ctx['mi'], 'group_id' => (int)DB::value("SELECT id FROM cf_modifier_groups WHERE name = 'Extra shots'")]);
    foreach ([[null, '', 'CF-BEANS', 0.018], [$ctx['vS'], '', 'CF-MILK', 0.15], [$ctx['vL'], '', 'CF-MILK', 0.22], [null, 'iced', 'CF-ICE', 0.15]] as [$v, $t, $code, $q]) {
        DB::insert('cf_recipe_lines', ['menu_item_id' => $ctx['mi'], 'variant_id' => $v, 'temp' => $t, 'item_id' => $item($code), 'qty' => $q, 'qty_base' => $q]);
    }
    DB::update('cf_variants', ['price' => 125], 'id = :id', ['id' => $ctx['vS']]);
    $tmp = DB::insert('cf_categories', ['name' => 'Remove Me', 'sort_order' => 99, 'is_active' => 1]);
    DB::run('DELETE FROM cf_categories WHERE id = :id', ['id' => $tmp]);
    $r = CF::recipe($ctx['mi'], $ctx['vL'], 'iced', []);
    check(abs(($r[$item('CF-MILK')] ?? 0) - 0.22) < 1e-6 && isset($r[$item('CF-ICE')]), 'The large iced recipe is wrong');
    check(!DB::value('SELECT id FROM cf_categories WHERE id = :id', ['id' => $tmp]), 'Category not removed');
    return 'Large iced uses 220 mL milk + ice; small repriced to 125';
});
$test('P3.2', 'Receive ingredients; walk-in order paid in cash with the right change', function () use (&$ctx, $uid, $buy, $pm) {
    $buy([['CF-BEANS', 3], ['CF-MILK', 20], ['CF-ICE', 20], ['CF-CUP-H', 100], ['CF-CUP-C', 100], ['CF-LID', 100], ['CF-STRAW', 100], ['CF-SUGAR', 5], ['CF-SYR-VAN', 2], ['CF-OATMILK', 5]], 'CF-BAR');
    Auth::actAs($uid('cashier1'));
    $ctx['o1'] = CF::create(['customer_id' => MB::walkInId(), 'source' => 'pos', 'order_type' => 'walk_in', 'payment_mode' => 'now',
        'lines' => [['item_id' => $ctx['mi'], 'variant_id' => $ctx['vL'], 'temp' => 'iced', 'qty' => 2, 'options' => []]]]);
    $o = DB::row('SELECT * FROM cf_orders WHERE id = :id', ['id' => $ctx['o1']]);
    check((float)$o['total'] === 320.0, 'Two large lattes should cost 320, cost ' . $o['total']);
    $inv = Billing::invoiceFor('cf_order', $ctx['o1']);
    $rid = Billing::collect(['customer_id' => MB::walkInId(), 'allocations' => [(int)$inv['id'] => 320], 'tenders' => [['method_id' => $pm('Cash'), 'amount' => 500]], 'idem' => MB::newKey()]);
    check((float)DB::value('SELECT change_given FROM bl_receipts WHERE id = :r', ['r' => $rid]) === 180.0, 'Change should be 180');
    check(DB::value('SELECT status FROM cf_orders WHERE id = :id', ['id' => $ctx['o1']]) === 'accepted', 'The paid order did not go to the bar');
    return 'total 320, tendered 500, change 180';
});
$test('P3.3', 'Items move through the bar; the order status follows the items', function () use (&$ctx, $uid, $clock) {
    Auth::actAs($uid('barista1'));
    $clock('08:20');
    $it = (int)DB::value('SELECT id FROM cf_order_items WHERE order_id = :o', ['o' => $ctx['o1']]);
    CF::itemStatus($it, 'preparing');
    check(DB::value('SELECT status FROM cf_orders WHERE id = :o', ['o' => $ctx['o1']]) === 'preparing', 'Order not preparing');
    CF::itemStatus($it, 'ready');
    check(DB::value('SELECT status FROM cf_orders WHERE id = :o', ['o' => $ctx['o1']]) === 'ready', 'Order not ready');
    return 'waiting > preparing > ready';
});
$test('P3.4', 'Recipe quantities leave stock once; stock and sales reports agree', function () use (&$ctx, $uid, $onHand, $item, $day) {
    $it = (int)DB::value('SELECT id FROM cf_order_items WHERE order_id = :o', ['o' => $ctx['o1']]);
    $milk = $onHand('CF-MILK', 'CF-BAR');
    CF::consume($it);
    CF::consume($it);
    check(abs($milk - $onHand('CF-MILK', 'CF-BAR')) < 1e-6, 'Consuming again took more milk');
    $used = (float)DB::value("SELECT COALESCE(SUM(-tl.qty),0) FROM mb_postings m JOIN transaction_lines tl ON tl.txn_id = m.txn_id WHERE m.source_type = 'cf_order_item' AND m.source_id = :i AND tl.item_id = :m", ['i' => $it, 'm' => $item('CF-MILK')]);
    check(abs($used - 0.44) < 1e-6, 'Two large lattes should use 0.44 L milk, used ' . $used);
    Auth::actAs($uid('admin'));
    $rows = Report::get('cf_products')['run'](['from' => $day, 'to' => $day])['rows'];
    $r = array_values(array_filter($rows, fn($x) => $x['name'] === 'Test Latte'))[0] ?? null;
    check($r && (float)$r['qty'] === 2.0 && abs($r['amount'] - 320) < 0.01, 'Product sales report wrong');
    return 'milk 0.44 L once; products report 2 sold, 320';
});
$test('P3.5', 'Pickup and delivery; rider assigned; cash on delivery remitted', function () use (&$ctx, $uid, $emp, $clock) {
    Auth::actAs($uid('cashier1'));
    $clock('10:00');
    CF::orderStep($ctx['o1'], 'served');
    CF::complete($ctx['o1']);
    check(DB::value('SELECT status FROM cf_orders WHERE id = :o', ['o' => $ctx['o1']]) === 'completed', 'Pickup order not completed');
    $cust = MB::findOrCreateCustomer('Dina Tester', '09170000003');
    $zone = (int)DB::value('SELECT id FROM cf_delivery_zones WHERE is_active = 1 ORDER BY fee LIMIT 1');
    $o = CF::create(['customer_id' => $cust, 'source' => 'online', 'order_type' => 'delivery', 'payment_mode' => 'cod',
        'lines' => [['item_id' => $ctx['mi'], 'variant_id' => $ctx['vL'], 'temp' => 'hot', 'qty' => 3]],
        'delivery' => ['zone_id' => $zone, 'address' => '1 Test St.', 'contact_name' => 'Dina', 'contact_phone' => '09170000003']]);
    Auth::actAs($uid('cfmanager'));
    CF::accept($o);
    Auth::actAs($uid('barista1'));
    CF::orderStep($o, 'ready');
    Auth::actAs($uid('cfmanager'));
    CF::deliveryStep($o, 'assigned', ['rider_id' => $emp('EMP-012')]);
    Auth::actAs($uid('rider1'));
    CF::deliveryStep($o, 'picked_up');
    CF::deliveryStep($o, 'out_for_delivery');
    $total = (float)DB::value('SELECT total FROM cf_orders WHERE id = :o', ['o' => $o]);
    CF::deliveryStep($o, 'delivered', ['cod_collected' => $total, 'proof_name' => 'Dina']);
    check((float)DB::value('SELECT cod_collected FROM cf_deliveries WHERE order_id = :o', ['o' => $o]) === $total, 'COD not recorded');
    Auth::actAs($uid('cashier1'));
    $held = CF::riderCash($emp('EMP-012'));
    $rm = CF::remit($emp('EMP-012'), $total, 'End of trip', MB::newKey());
    $inv = Billing::invoiceFor('cf_order', $o);
    check($inv['status'] === 'paid', 'The COD remittance did not pay the order invoice (' . $inv['status'] . ')');
    check(DB::value('SELECT remittance_id FROM cf_deliveries WHERE order_id = :o', ['o' => $o]) == $rm, 'Delivery not linked to the remittance');
    return 'delivered by EMP-012, COD ' . money($total) . ' remitted';
});
$test('P3.6', 'Cancel before and after preparation: materials used only when prepared', function () use (&$ctx, $uid, $onHand, $clock) {
    Auth::actAs($uid('cashier1'));
    $clock('11:00');
    $beans = $onHand('CF-BEANS', 'CF-BAR');
    $a = CF::create(['customer_id' => MB::walkInId(), 'source' => 'pos', 'order_type' => 'walk_in', 'payment_mode' => 'later', 'lines' => [['item_id' => $ctx['mi'], 'variant_id' => $ctx['vS'], 'temp' => 'hot']]]);
    CF::cancel($a, 'Customer left');
    check(abs($beans - $onHand('CF-BEANS', 'CF-BAR')) < 1e-6, 'Cancelling before preparation took beans');
    $b = CF::create(['customer_id' => MB::walkInId(), 'source' => 'pos', 'order_type' => 'walk_in', 'payment_mode' => 'later', 'lines' => [['item_id' => $ctx['mi'], 'variant_id' => $ctx['vS'], 'temp' => 'hot']]]);
    Auth::actAs($uid('barista1'));
    CF::itemStatus((int)DB::value('SELECT id FROM cf_order_items WHERE order_id = :o', ['o' => $b]), 'preparing');
    Auth::actAs($uid('cashier1'));
    CF::cancel($b, 'Wrong drink');
    check(abs(($beans - $onHand('CF-BEANS', 'CF-BAR')) - 0.018) < 1e-6, 'A prepared then cancelled drink should keep its beans used');
    check(DB::value('SELECT status FROM bl_invoices WHERE source_type = \'cf_order\' AND source_id = :o', ['o' => $b]) === 'void', 'The cancelled order is still billed');
    return 'not prepared: nothing used; prepared: 18 g beans stay used';
});
$test('P3.7', 'Size pricing, promotion rules, out-of-stock refusal and the receipt', function () use (&$ctx, $uid, $item, $onHand) {
    Auth::actAs($uid('cashier1'));
    check(CF::priceLine($ctx['mi'], $ctx['vL'], 'hot', [], 1)['unit_price'] == 160 && CF::priceLine($ctx['mi'], $ctx['vS'], 'hot', [], 1)['unit_price'] == 125, 'Size prices wrong');
    $cust = MB::findOrCreateCustomer('Vic Voucher', '09170000004');
    refuses(fn() => CF::create(['customer_id' => $cust, 'source' => 'pos', 'order_type' => 'walk_in', 'payment_mode' => 'later', 'promo_code' => 'NOPE',
        'lines' => [['item_id' => $ctx['mi'], 'variant_id' => $ctx['vS'], 'temp' => 'hot']]]), 'An unknown voucher');
    $o = CF::create(['customer_id' => $cust, 'source' => 'pos', 'order_type' => 'walk_in', 'payment_mode' => 'later', 'promo_code' => 'WELCOME50',
        'lines' => [['item_id' => $ctx['mi'], 'variant_id' => $ctx['vL'], 'temp' => 'hot', 'qty' => 2]]]);
    check((float)DB::value('SELECT discount FROM cf_orders WHERE id = :o', ['o' => $o]) === 50.0, 'WELCOME50 not applied on a 320 order');
    refuses(fn() => CF::create(['customer_id' => $cust, 'source' => 'pos', 'order_type' => 'walk_in', 'payment_mode' => 'later', 'promo_code' => 'WELCOME50',
        'lines' => [['item_id' => $ctx['mi'], 'variant_id' => $ctx['vL'], 'temp' => 'hot', 'qty' => 2]]]), 'WELCOME50 twice for one customer');
    // ingredients gone: the order is refused before anything is sold
    $site = (int)DB::value("SELECT id FROM sites WHERE code = 'CF-BAR'");
    $milk = $onHand('CF-MILK', 'CF-BAR');
    DB::run('UPDATE mb_item_profiles SET allow_negative = 0 WHERE item_id = :i', ['i' => $item('CF-MILK')]);
    StockUse::consume('cf', 'test_drain', 1, 'drain', [[$item('CF-MILK'), $milk, 'drain']], 'Test: milk spoiled', null, true);
    refuses(fn() => CF::create(['customer_id' => $cust, 'source' => 'pos', 'order_type' => 'walk_in', 'payment_mode' => 'later', 'lines' => [['item_id' => $ctx['mi'], 'variant_id' => $ctx['vL'], 'temp' => 'hot']]]), 'An order with no milk in stock');
    return 'sizes 125/160, voucher once per customer, no-milk order refused';
});

// ====================================================================== P4 Integrated and security
out("\nP4 Integrated and Security");
$test('P4.1', 'One customer in every business: every history links to the same profile', function () use (&$ctx, $uid, $at, $clock, $court) {
    Auth::actAs($uid('pbattendant'));
    $clock('12:00');
    $ctx['p4'] = MB::findOrCreateCustomer('Ivy Integrated', '09170000005');
    [$ctx['p4res']] = PB::book(['court_id' => $court('C1'), 'customer_id' => $ctx['p4'], 'start' => date('Y-m-d H:i', $at('15:00')), 'minutes' => 60, 'channel' => 'walk_in', 'confirm' => true]);
    Auth::actAs($uid('cwattendant'));
    $v = CW::vehicle('IVY 0005', $ctx['sedan'], $ctx['p4']);
    $ctx['p4job'] = CW::create(['customer_id' => $ctx['p4'], 'vehicle_id' => $v, 'services' => [(int)DB::value("SELECT id FROM cw_services WHERE code = 'BASIC'")]]);
    $bizs = DB::column('SELECT DISTINCT business FROM bl_invoices WHERE customer_id = :c ORDER BY business', ['c' => $ctx['p4']]);
    check($bizs === ['cw', 'pb'], 'Invoices of the customer: ' . implode(',', $bizs));
    return 'booking and wash on one profile';
});
$test('P4.2', 'Court booking plus coffee ordered on the court: one visit, two invoices, one payment split by invoice', function () use (&$ctx, $uid, $pm, $court, $at, $req) {
    Auth::actAs($uid('cashier1'));
    $mi = (int)DB::value("SELECT id FROM cf_items WHERE sku = 'CF-AMR'");
    $v = (int)DB::value('SELECT id FROM cf_variants WHERE item_id = :i ORDER BY price DESC LIMIT 1', ['i' => $mi]);
    $ctx['p4o'] = CF::create(['customer_id' => MB::walkInId(), 'source' => 'court', 'order_type' => 'takeout', 'payment_mode' => 'later', 'link_type' => 'pb_reservation', 'link_id' => $ctx['p4res'],
        'lines' => [['item_id' => $mi, 'variant_id' => $v, 'temp' => 'hot', 'qty' => 1, 'options' => $req($mi)]]]);
    $o = DB::row('SELECT * FROM cf_orders WHERE id = :o', ['o' => $ctx['p4o']]);
    $r = PB::get($ctx['p4res']);
    check((int)$o['customer_id'] === $ctx['p4'] && (int)$o['visit_id'] === (int)$r['visit_id'] && $r['visit_id'], 'The coffee did not join the court visit');
    $ip = Billing::invoiceFor('pb_reservation', $ctx['p4res']);
    $ic = Billing::invoiceFor('cf_order', $ctx['p4o']);
    check($ip['id'] !== $ic['id'] && DB::value('SELECT class_id FROM transactions WHERE id = :t', ['t' => $ip['txn_id']]) !== DB::value('SELECT class_id FROM transactions WHERE id = :t', ['t' => $ic['txn_id']]), 'Court and coffee are not two invoices of two classes');
    $sum = (float)$ip['balance'] + (float)$ic['balance'];
    $rid = Billing::collect(['customer_id' => $ctx['p4'], 'allocations' => [(int)$ip['id'] => (float)$ip['balance'], (int)$ic['id'] => (float)$ic['balance']],
        'tenders' => [['method_id' => $pm('Cash'), 'amount' => $sum]], 'idem' => MB::newKey()]);
    $alloc = DB::pairs('SELECT i.business, SUM(a.amount) FROM bl_allocations a JOIN bl_tenders t ON t.id = a.tender_id JOIN bl_invoices i ON i.id = a.invoice_id WHERE t.receipt_id = :r GROUP BY i.business', ['r' => $rid]);
    check(abs($alloc['pb'] - (float)$ip['total']) < 0.01 && abs($alloc['cf'] - (float)$ic['total']) < 0.01, 'The payment was not split by invoice');
    $ctx['p4rid'] = $rid;
    return 'one payment of ' . money($sum) . ': ' . money($alloc['pb']) . ' Pickleball + ' . money($alloc['cf']) . ' Coffee';
});
$test('P4.3', 'Carwash job plus coffee in the lounge: separate revenue and separate material costs', function () use (&$ctx, $uid, $buy, $req) {
    Auth::actAs($uid('cashier1'));
    $mi = (int)DB::value("SELECT id FROM cf_items WHERE sku = 'CF-AMR'");
    $v = (int)DB::value('SELECT id FROM cf_variants WHERE item_id = :i ORDER BY price LIMIT 1', ['i' => $mi]);
    $buy([['CF-MILK', 5]], 'CF-BAR');
    $o = CF::create(['customer_id' => MB::walkInId(), 'source' => 'carwash', 'order_type' => 'dine_in', 'payment_mode' => 'later', 'link_type' => 'cw_job', 'link_id' => $ctx['p4job'],
        'lines' => [['item_id' => $mi, 'variant_id' => $v, 'temp' => 'hot', 'options' => $req($mi)]]]);
    Auth::actAs($uid('barista1'));
    CF::itemStatus((int)DB::value('SELECT id FROM cf_order_items WHERE order_id = :o', ['o' => $o]), 'preparing');
    $cf = MB::biz('cf');
    $cw = MB::biz('cw');
    $ic = Billing::invoiceFor('cf_order', $o);
    $ij = Billing::invoiceFor('cw_job', $ctx['p4job']);
    $incC = DB::column('SELECT DISTINCT account_id FROM transaction_lines WHERE txn_id = :t AND line_kind = \'item\'', ['t' => $ic['txn_id']]);
    $incJ = DB::column('SELECT DISTINCT account_id FROM transaction_lines WHERE txn_id = :t AND line_kind = \'item\'', ['t' => $ij['txn_id']]);
    check(!array_intersect($incC, $incJ), 'Coffee and carwash share an income account');
    $costTxn = (int)DB::value("SELECT m.txn_id FROM mb_postings m JOIN cf_order_items i ON i.id = m.source_id WHERE m.source_type = 'cf_order_item' AND i.order_id = :o", ['o' => $o]);
    check((int)DB::value('SELECT account_id FROM transactions WHERE id = :t', ['t' => $costTxn]) === (int)$cf['cost_account_id'] && (int)DB::value('SELECT class_id FROM transactions WHERE id = :t', ['t' => $costTxn]) === (int)$cf['class_id'],
        'The coffee ingredients were not charged to the Coffee Shop cost and class');
    return 'coffee income/cost/class apart from carwash';
});
$test('P4.4', 'Consolidated payment reconciles: collections by business equal the invoice allocations', function () use (&$ctx, $uid, $day) {
    Auth::actAs($uid('admin'));
    $rep = Report::get('bl_collections')['run'](['from' => $day, 'to' => $day, 'biz' => '']);
    $alloc = DB::pairs("SELECT i.business, SUM(a.amount) FROM bl_allocations a JOIN bl_tenders t ON t.id = a.tender_id JOIN bl_receipts r ON r.id = t.receipt_id JOIN bl_invoices i ON i.id = a.invoice_id
                         WHERE t.status = 'posted' AND r.status <> 'void' AND DATE(r.created_at) = :d GROUP BY i.business", ['d' => $day]);
    foreach (['pb', 'cw', 'cf'] as $b) {
        check(abs(($rep['totals'][$b] ?? 0) - (float)($alloc[$b] ?? 0)) < 0.01, MB::name($b) . ' collections ' . ($rep['totals'][$b] ?? 0) . ' vs allocations ' . ($alloc[$b] ?? 0));
    }
    $books = (float)DB::value("SELECT COALESCE(SUM(t.total),0) FROM transactions t JOIN bl_tenders bt ON bt.txn_id = t.id WHERE t.is_voided = 0 AND t.txn_type = 'payment'");
    $tenders = (float)DB::value("SELECT COALESCE(SUM(amount),0) FROM bl_tenders WHERE status = 'posted'");
    check(abs($books - $tenders) < 0.01, 'Payments in the books ' . $books . ' vs tenders ' . $tenders);
    return 'report = allocations = payments in the books';
});
$test('P4.5', 'Duplicate and simultaneous requests: payment, stock posting, bay, booking', function () use (&$ctx, $uid, $pm, $race, $clock0, $item) {
    Auth::actAs($uid('cashier1'));
    $ij = Billing::invoiceFor('cw_job', $ctx['p4job']);
    $key = MB::newKey();
    $args = [];
    for ($i = 0; $i < 3; $i++) {
        $args[] = ['clock' => $clock0, 'user' => $uid('cashier1'), 'customer' => $ctx['p4'], 'invoice' => (int)$ij['id'], 'amount' => 50.0, 'method' => $pm('GCash'), 'idem' => $key];
    }
    $out = $race('pay', $args);
    check((int)DB::value('SELECT COUNT(*) FROM bl_receipts WHERE idem_key = :k', ['k' => $key]) === 1, 'The same payment was recorded more than once: ' . implode(' | ', $out));
    check(abs((float)Billing::refresh((int)$ij['id'])['paid'] - 50) < 0.01, 'The invoice was paid more than once');
    $again = Billing::collect(['customer_id' => $ctx['p4'], 'allocations' => [(int)$ij['id'] => 50], 'tenders' => [['method_id' => $pm('GCash'), 'amount' => 50, 'reference' => 'X']], 'idem' => $key]);
    check($again === (int)DB::value('SELECT id FROM bl_receipts WHERE idem_key = :k', ['k' => $key]), 'A resubmitted form made a new receipt');
    $out2 = $race('consume', [['clock' => $clock0, 'user' => $uid('barista1'), 'item' => $item('CF-SUGAR')], ['clock' => $clock0, 'user' => $uid('barista1'), 'item' => $item('CF-SUGAR')]]);
    check((int)DB::value("SELECT COUNT(*) FROM transactions t JOIN mb_postings m ON m.txn_id = t.id WHERE m.source_type = 'test_source'") === 1, 'One stock use was posted twice: ' . implode(' | ', $out2));
    return '3 identical payments at once: 1 receipt; 2 identical stock postings at once: 1 adjustment';
});
$test('P4.6', 'Refund out of the drawer, drawer closed short, accountant postings and totals', function () use (&$ctx, $uid, $pm, $session, $tbBalanced, $day) {
    Auth::actAs($uid('pbattendant'));
    PB::cancel($ctx['p4res'], 'Moved to next week', true);
    Auth::actAs($uid('cashier1'));
    $credit = Billing::creditOf($ctx['p4']);
    check($credit > 0, 'Cancelling the paid booking left no credit');
    $refundedBefore = Billing::sessionSummary($session)['cash_refunds'];
    $rf = Billing::requestRefund(['customer_id' => $ctx['p4'], 'amount' => $credit, 'reason' => 'Booking moved', 'method_id' => $pm('Cash'), 'business' => 'pb']);
    Auth::actAs($uid('pbmanager'));
    Billing::approveRefund($rf, true);
    Auth::actAs($uid('cashier1'));
    Billing::payRefund($rf);
    $sum = Billing::sessionSummary($session);
    check(abs($sum['cash_refunds'] - $refundedBefore - $credit) < 0.01, 'The cash refund is not out of the drawer');
    Billing::closeSession($session, $sum['expected_cash'] - 20, 'Twenty short');
    $s = DB::row('SELECT * FROM bl_sessions WHERE id = :id', ['id' => $session]);
    check((float)$s['over_short'] === -20.0 && $s['over_short_txn_id'], 'Short not recorded');
    $os = (float)DB::value('SELECT COALESCE(SUM(jl.debit),0) FROM journal_lines jl WHERE jl.txn_id = :t AND jl.account_id = :a', ['t' => $s['over_short_txn_id'], 'a' => Accts::get('cash_over_short')]);
    check(abs($os - 20) < 0.01, 'Cash Over and Short not debited 20');
    check($tbBalanced(), 'The trial balance does not balance');
    Auth::actAs($uid('admin'));
    $rep = Report::get('bl_sessions')['run'](['from' => $day, 'to' => $day]);
    check(abs($rep['totals']['os'] + 20) < 0.01, 'The session report shows ' . $rep['totals']['os']);
    return 'refund ' . money($credit) . ' in cash, drawer 20 short posted, books balanced';
});

// ---------------------------------------------------------------- the web pages, on the test database
$port = 8099;
$srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', APP_ROOT], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $p, APP_ROOT, ['DB_NAME' => $testDb] + getenv());
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}
$http = function (string $user, string $pass) use ($port) {
    $jar = tempnam(sys_get_temp_dir(), 'ck');
    $req = function (string $path, ?array $post = null) use ($jar, $port, &$csrf): array {
        $c = curl_init("http://127.0.0.1:$port/$path");
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 30]);
        if ($post !== null) {
            curl_setopt($c, CURLOPT_POST, true);
            curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post + ['_csrf' => $csrf]));
        }
        $body = (string)curl_exec($c);
        $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
        curl_close($c);
        if (preg_match('/name="csrf-token" content="([^"]+)"/', $body, $m) || preg_match('/name="_csrf" value="([^"]+)"/', $body, $m)) {
            $csrf = $m[1];
        }
        return [$code, $body];
    };
    $req('login.php');
    $req('login.php', ['username' => $user, 'password' => $pass]);
    return $req;
};
$test('P4.7', 'Unauthorized users are stopped at other businesses and at approvals (real logins, real pages)', function () use ($http, $uid) {
    $cw = $http('cwmanager', 'Demo@12345');
    [$code] = $cw('index.php?p=cw.board');
    check($code === 200, 'The carwash manager cannot open the bay board (' . $code . ')');
    [$code] = $cw('index.php?p=pb.board');
    check($code === 403, 'The carwash manager opened the court board (' . $code . ')');
    [$code] = $cw('index.php?p=rpt.cf_sales');
    check($code === 403, 'The carwash manager opened coffee sales (' . $code . ')');
    $cash = $http('cashier1', 'Demo@12345');
    [$code] = $cash('index.php?p=bill.refunds', ['act' => 'approve', 'id' => 1, 'ok' => 1]);
    check($code === 403, 'A cashier reached the refund approval (' . $code . ')');
    [$code] = $cash('index.php?p=mbs.settings');
    check($code === 403, 'A cashier opened the business settings (' . $code . ')');
    $rider = $http('rider1', 'Demo@12345');
    [$code] = $rider('index.php?p=bill.checkout');
    check($code === 403, 'A rider opened the checkout (' . $code . ')');
    [$code, $body] = $rider('index.php');
    check($code === 200 && str_contains($body, 'My Deliveries'), 'The rider does not land on his deliveries');
    $denied = (int)DB::value("SELECT COUNT(*) FROM audit_trail WHERE action = 'access_denied'");
    check($denied >= 5, 'Denied attempts are not in the audit trail (' . $denied . ')');
    return 'cwmanager, cashier and rider refused 5 times, each logged';
});
$test('P4.8', 'Pages and records are real: pages render the stored records; gateway callback once; books balance', function () use (&$ctx, $http, $port, $journalBalanced) {
    $adm = $http('admin', 'Admin@12345');
    [$code, $body] = $adm('index.php?p=bill.print&doc=receipt&id=' . $ctx['p4rid']);
    $no = (string)DB::value('SELECT receipt_no FROM bl_receipts WHERE id = :r', ['r' => $ctx['p4rid']]);
    check($code === 200 && str_contains($body, $no), 'The printed receipt does not show ' . $no);
    foreach (['home.dashboard', 'pb.board', 'cw.board', 'cf.kitchen', 'bill.invoices', 'crm.customers', 'rpt.bl_consolidated'] as $pg) {
        [$code, $body] = $adm('index.php?p=' . $pg);
        check($code === 200 && !preg_match('/Fatal error|Warning:|Something went wrong/', $body), "Page $pg failed ($code)");
    }
    // a signed payment gateway callback, sent twice
    Settings::set('mb_gateway_enabled', '1');
    Settings::set('mb_gateway_secret', 'test-secret');
    $inv = DB::row("SELECT * FROM bl_invoices WHERE status IN ('open','partial') AND balance > 0 ORDER BY id LIMIT 1");
    $body = json_encode(['provider' => 'testpay', 'event_id' => 'evt_1', 'reference' => $inv['source_ref'], 'amount' => (float)$inv['balance'], 'status' => 'paid', 'method' => 'gcash']);
    $send = function (string $sig) use ($port, $body) {
        $c = curl_init("http://127.0.0.1:$port/gateway.php");
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Signature: ' . $sig]]);
        $r = curl_exec($c);
        $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
        curl_close($c);
        return [$code, json_decode((string)$r, true)];
    };
    [$c0] = $send('forged');
    $good = hash_hmac('sha256', $body, 'test-secret');
    [$c1, $r1] = $send($good);
    [$c2, $r2] = $send($good);
    check($c0 === 401, 'A forged callback was not refused');
    check($c1 === 200 && ($r1['result'] ?? '') === 'posted' && !empty($r2['duplicate']), 'Callback results: ' . json_encode([$r1, $r2]));
    check((int)DB::value("SELECT COUNT(*) FROM bl_receipts WHERE channel = 'gateway'") === 1, 'The callback was recorded twice');
    check(DB::value('SELECT status FROM bl_invoices WHERE id = :i', ['i' => $inv['id']]) === 'paid', 'The gateway payment did not pay the invoice');
    check($journalBalanced(), 'Debits and credits differ');
    $n = (int)DB::value('SELECT COUNT(*) FROM transactions');
    return "receipt page shows $no; forged callback 401, signed callback posted once; $n transactions, books balance";
});

proc_terminate($srv);
proc_close($srv);
MB::setClock(null);

// -------------------------------------------------------------------- summary
$pass = count(array_filter($results, fn($r) => $r[2] === 'PASS'));
out(sprintf("\n%d tests: %d passed, %d failed.", count($results), $pass, $fails));
$md = "# Test results\n\nRun " . date('Y-m-d H:i') . ' on a fresh test database (`' . $testDb . "`), clean install, clock set to $day 08:00.\n\n| Test | What is checked | Result | Details | ms |\n|---|---|---|---|---|\n";
foreach ($results as [$id, $name, $res, $note, $ms]) {
    $md .= "| $id | " . str_replace('|', '/', $name) . " | $res | " . str_replace(['|', "\n"], ['/', ' '], $note) . " | $ms |\n";
}
$md .= "\n**$pass of " . count($results) . " passed.**\n";
@file_put_contents(APP_ROOT . '/docs/TEST_RESULTS.md', $md);
if (!isset($opts['keep'])) {
    $server->exec("DROP DATABASE IF EXISTS `$testDb`");
}
exit($fails ? 1 : 0);
