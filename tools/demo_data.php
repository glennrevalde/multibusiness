<?php
declare(strict_types=1);

/**
 * Sample data for G-SMaRT Multi-Business: suppliers, customers, vehicles, fleet accounts and members, then about a
 * month of daily operations recorded through the same engines the screens use (PB, CW, CF, Billing, StockUse),
 * with the clock moved to the moment of each step. Every booking, job, order, payment, refund, cash drawer and
 * stock movement is therefore an ordinary accounting transaction, balanced and in the audit trail.
 *
 * Dates are relative to the day the data is loaded; the last day ("today") is left in progress: courts in use,
 * cars in the bays, drinks at the bar, a delivery on the road, a payment waiting to be verified, the drawer open.
 */
require_once APP_ROOT . '/views/layout.php';
require_once APP_ROOT . '/modules/txn/_common.php';

function demo_rand(array $a)
{
    return $a[mt_rand(0, count($a) - 1)];
}

function load_demo_data(): void
{
    mt_srand(20261105);
    PB::$allowPast = true;
    $real = time();
    $today0 = strtotime(date('Y-m-d', $real));
    $DAYS = 30;
    $at = fn(int $ago, string $hm) => strtotime(date('Y-m-d', strtotime("-$ago days", $today0)) . ' ' . $hm);
    $clock = function (int $ts) use ($real) {
        MB::setClock(min($ts, $real - 60));
    };
    $uid = fn(string $u) => (int)DB::value('SELECT id FROM users WHERE username = :u', ['u' => $u]);
    $as = function (string $u) use ($uid) {
        Auth::actAs($uid($u));
    };
    $acct = fn(string $c) => (int)DB::value('SELECT id FROM accounts WHERE code = :c', ['c' => $c]);
    $item = fn(string $c) => (int)DB::value('SELECT id FROM items WHERE code = :c', ['c' => $c]);
    $site = fn(string $c) => (int)DB::value('SELECT id FROM sites WHERE code = :c', ['c' => $c]);
    $pm = fn(string $n) => (int)DB::value('SELECT id FROM payment_methods WHERE name = :n', ['n' => $n]);
    $class = fn(string $n) => (int)DB::value('SELECT id FROM classes WHERE name = :n', ['n' => $n]);
    $vat = (int)DB::value("SELECT id FROM tax_codes WHERE code = 'VAT12'");
    $emp = fn(string $no) => (int)DB::value('SELECT id FROM mb_employees WHERE employee_no = :n', ['n' => $no]);
    $roster = [
        ['EMP-008', 'pb', '06:30', '15:30'], ['EMP-009', 'pb', '06:00', '15:00'], ['EMP-015', 'pb', '13:00', '22:00'], ['EMP-002', 'pb', '09:00', '18:00'],
        ['EMP-010', 'cw', '07:00', '16:00'], ['EMP-013', 'cw', '07:00', '16:00'], ['EMP-014', 'cw', '11:00', '20:00'], ['EMP-003', 'cw', '09:00', '18:00'],
        ['EMP-011', 'cf', '06:30', '15:30'], ['EMP-016', 'cf', '13:00', '22:00'], ['EMP-012', 'cf', '10:00', '19:00'], ['EMP-017', 'cf', '12:00', '21:00'], ['EMP-004', 'cf', '09:00', '18:00'],
    ];

    $as('admin');
    $clock($at($DAYS + 5, '08:00'));

    // ---------------------------------------------------------------- opening balances
    Txn::save('opening_balance', ['txn_date' => date('Y-m-d', $at($DAYS + 5, '08:00')), 'memo' => 'Opening balances', 'txn_no' => 'OB-0001'], [
        ['line_kind' => 'journal', 'account_id' => $acct('1010'), 'amount' => 1800000, 'description' => 'BDO current account opening balance'],
        ['line_kind' => 'journal', 'account_id' => $acct('1020'), 'amount' => 350000, 'description' => 'BPI savings opening balance'],
        ['line_kind' => 'journal', 'account_id' => $acct('1005'), 'amount' => 10000, 'description' => 'Petty cash fund'],
        ['line_kind' => 'journal', 'account_id' => $acct('1600'), 'amount' => 180000, 'description' => 'Lease security deposit'],
        ['line_kind' => 'journal', 'account_id' => $acct('3000'), 'amount' => -2340000, 'description' => "Owner's capital"],
    ]);

    // ---------------------------------------------------------------- suppliers
    $vend = [];
    foreach ([
        ['Prime Auto Chemicals Supply', 'Rico Lim', '(02) 8641-1101', 'Pasig City', 'Net 30', null],
        ['Bean Hub Roasters', 'Maya Torres', '(02) 8641-2202', 'Quezon City', 'Net 15', null],
        ['Dairy Fresh PH', 'Gino Ramos', '(02) 8641-3303', 'Taguig City', 'Net 15', null],
        ['Bakery Partners Inc.', 'Liza Go', '(02) 8641-4404', 'Mandaluyong City', 'Due on receipt', null],
        ['PackRight Packaging', 'Tony Chua', '(02) 8641-5505', 'Valenzuela City', 'Net 30', null],
        ['SportsGear PH', 'Ian Dela Cruz', '(02) 8641-6606', 'Makati City', 'Net 30', null],
        ['Meralco', 'Customer Service', '16211', 'Pasig City', 'Due on receipt', '6020'],
        ['Manila Water', 'Customer Service', '1627', 'Quezon City', 'Due on receipt', '6025'],
        ['Metro Property Leasing', 'Leasing Office', '(02) 8641-7707', 'Pasig City', 'Due on receipt', '6010'],
        ['CleanPro Equipment', 'Sales', '(02) 8641-8808', 'Caloocan City', 'Net 30', null],
    ] as [$n, $contact, $phone, $addr, $t, $exp]) {
        $vend[$n] = DB::insert('vendors', ['name' => $n, 'company_name' => $n, 'contact_person' => $contact, 'phone' => $phone, 'address' => $addr,
            'tin' => sprintf('%03d-%03d-%03d-000', mt_rand(100, 999), mt_rand(100, 999), mt_rand(100, 999)),
            'terms_id' => DB::value('SELECT id FROM terms WHERE name = :n', ['n' => $t]), 'default_expense_account_id' => $exp ? $acct($exp) : null, 'tax_code_id' => $vat]);
    }
    foreach (['CW-' => 'Prime Auto Chemicals Supply', 'CF-BEANS' => 'Bean Hub Roasters', 'CF-MATCHA' => 'Bean Hub Roasters', 'CF-TEA' => 'Bean Hub Roasters',
        'CF-MILK' => 'Dairy Fresh PH', 'CF-OATMILK' => 'Dairy Fresh PH', 'CF-CREAM' => 'Dairy Fresh PH', 'CF-CROISSANT' => 'Bakery Partners Inc.', 'CF-CAKE' => 'Bakery Partners Inc.',
        'CF-SANDBREAD' => 'Bakery Partners Inc.', 'CF-CUP' => 'PackRight Packaging', 'CF-STRAW' => 'PackRight Packaging', 'CF-BAG' => 'PackRight Packaging'] as $prefix => $v) {
        DB::run('UPDATE items SET preferred_vendor_id = :v WHERE code LIKE :p', ['v' => $vend[$v], 'p' => $prefix . '%']);
    }
    DB::run("UPDATE items SET preferred_vendor_id = :v WHERE code LIKE 'CF-%' AND preferred_vendor_id IS NULL", ['v' => $vend['Bean Hub Roasters']]);

    // ---------------------------------------------------------------- fixed assets bought before opening
    $assets = [
        ['Machinery and Equipment', 'Commercial pressure washers (2 units)', 'CleanPro Equipment', 185000, 'cw'],
        ['Machinery and Equipment', 'Wet and dry vacuum and steam cleaner', 'CleanPro Equipment', 64000, 'cw'],
        ['Machinery and Equipment', 'Espresso machine, 2-group, with grinder', 'CleanPro Equipment', 248000, 'cf'],
        ['Leasehold Improvements', 'Court surfacing, nets and LED lighting (4 courts)', 'SportsGear PH', 920000, 'pb'],
        ['Computer and POS Equipment', 'POS terminals, printers and tablets', 'CleanPro Equipment', 96000, null],
    ];
    foreach ($assets as [$catName, $desc, $v, $cost, $biz]) {
        $cat = DB::row('SELECT * FROM asset_categories WHERE name = :n', ['n' => $catName]);
        $txn = Txn::save('check', ['txn_date' => date('Y-m-d', $at($DAYS + 4, '10:00')), 'account_id' => $acct('1010'), 'vendor_id' => $vend[$v], 'memo' => 'Purchase of ' . $desc,
            'class_id' => $biz ? MB::classId($biz) : null], [
            ['line_kind' => 'expense', 'account_id' => (int)$cat['asset_account_id'], 'amount' => $cost, 'description' => $desc, 'class_id' => $biz ? MB::classId($biz) : null],
        ]);
        $locId = DB::value('SELECT id FROM asset_locations WHERE name = :n', ['n' => 'Pasig Main']) ?: DB::insert('asset_locations', ['name' => 'Pasig Main']);
        DB::insert('fixed_assets', ['asset_no' => Seq::next('asset'), 'description' => $desc, 'category_id' => $cat['id'], 'location' => 'Pasig Main', 'location_id' => (int)$locId,
            'vendor_id' => $vend[$v], 'acquisition_date' => date('Y-m-d', $at($DAYS + 4, '10:00')), 'cost' => $cost, 'salvage_value' => 0,
            'useful_life_years' => (int)$cat['default_life_years'], 'method' => $cat['default_method'], 'acquisition_txn_id' => $txn,
            'class_id' => $biz ? MB::classId($biz) : null]);
    }

    // ---------------------------------------------------------------- stock: bills straight into the carwash supply room and the coffee bar
    $buy = function (int $ago, array $lines, string $vendor, string $ref) use ($at, $clock, $vend, $item, $site, $vat) {
        $clock($at($ago, '09:15'));
        $rows = [];
        foreach ($lines as [$code, $q]) {
            $cost = (float)DB::value('SELECT cost FROM items WHERE code = :c', ['c' => $code]);
            $rows[] = ['item_id' => $item($code), 'qty' => $q, 'rate' => $cost, 'tax_code_id' => $vat, 'site_id' => $site(str_starts_with($code, 'CW-') ? 'CW-SUP' : 'CF-BAR')];
        }
        $terms = DB::row('SELECT t.* FROM vendors v LEFT JOIN terms t ON t.id = v.terms_id WHERE v.id = :v', ['v' => $vend[$vendor]]);
        return Txn::save('bill', ['txn_date' => date('Y-m-d', $at($ago, '09:15')), 'vendor_id' => $vend[$vendor], 'ref_no' => $ref, 'account_id' => Accts::get('ap'),
            'terms_id' => $terms['id'] ?? null, 'due_date' => date('Y-m-d', strtotime('+' . (int)($terms['net_days'] ?? 0) . ' days', $at($ago, '09:15'))),
            'memo' => 'Stock delivery'], parse_item_lines($rows, 'purchase'));
    };
    $stockRound = function (int $ago, int $n) use ($buy) {
        $k = $n === 0 ? 1.6 : 1.0;
        $buy($ago, [['CW-SHAMPOO', 25 * $k], ['CW-DEGREASER', 8 * $k], ['CW-TIREBLK', 8 * $k], ['CW-GLASS', 6 * $k], ['CW-INTERIOR', 8 * $k], ['CW-WAX', 2 * $k],
            ['CW-POLISH', 1.5 * $k], ['CW-WATERTX', 40 * $k], ['CW-SCENT', 80 * $k]], 'Prime Auto Chemicals Supply', 'PACS-' . (4100 + $n));
        $buy($ago, [['CF-BEANS', 7 * $k], ['CF-MATCHA', 1 * $k], ['CF-TEA', 1 * $k], ['CF-PEARLS', 4 * $k], ['CF-FRAPPE', 3 * $k], ['CF-ICE', 60 * $k],
            ['CF-SYR-VAN', 2 * $k], ['CF-SYR-CAR', 2 * $k], ['CF-SAUCE-CHO', 2.5 * $k], ['CF-SUGAR', 6 * $k]], 'Bean Hub Roasters', 'BHR-' . (880 + $n));
        $buy($ago, [['CF-MILK', 60 * $k], ['CF-OATMILK', 8 * $k], ['CF-CREAM', 3 * $k]], 'Dairy Fresh PH', 'DF-' . (2210 + $n));
        $buy($ago, [['CF-CROISSANT', 40 * $k], ['CF-CAKE', 20 * $k], ['CF-SANDBREAD', 30 * $k], ['CF-HAM', 2 * $k], ['CF-CHEESE', 1 * $k]], 'Bakery Partners Inc.', 'BPI-' . (510 + $n));
        $buy($ago, [['CF-CUP-H', 300 * $k], ['CF-CUP-C', 400 * $k], ['CF-STRAW', 400 * $k], ['CF-BAG', 200 * $k]], 'PackRight Packaging', 'PR-' . (7700 + $n));
    };
    $stockRound($DAYS + 3, 0);

    // ---------------------------------------------------------------- customers, vehicles, fleet accounts, members
    $clock($at($DAYS + 3, '11:00'));
    $people = ['Miguel Ramos', 'Andrea Lim', 'Paolo Garcia', 'Bianca Cruz', 'Jerome Tan', 'Katrina Reyes', 'Luis Mendoza', 'Sofia Navarro', 'Daniel Aquino', 'Patricia Santos',
        'Rafael Villanueva', 'Camille Torres', 'Joshua Dizon', 'Nicole Bautista', 'Marco Fernandez', 'Isabel Castro', 'Adrian Morales', 'Hannah Uy', 'Carlo de Leon', 'Trisha Gomez',
        'Vince Salazar', 'Erika Chua', 'Gabriel Ong', 'Lara Pascual'];
    $cust = [];
    foreach ($people as $i => $n) {
        $cid = MB::findOrCreateCustomer($n, sprintf('0917%07d', 3100000 + $i * 731), strtolower(str_replace(' ', '.', $n)) . '@mail.test');
        DB::update('customers', ['customer_type_id' => DB::value("SELECT id FROM customer_types WHERE name = 'Individual'"),
            'billing_address' => demo_rand(['Santolan, Pasig City', 'Rosario, Pasig City', 'Kapitolyo, Pasig City', 'Concepcion, Marikina City', 'Ugong, Pasig City'])], 'id = :id', ['id' => $cid]);
        if ($i % 5 === 0) {
            DB::update('mb_customer_profiles', ['birthday' => date('Y') . '-' . sprintf('%02d-%02d', 1 + $i % 12, 3 + $i), 'consent_marketing' => 1], 'customer_id = :c', ['c' => $cid]);
        }
        $cust[] = $cid;
    }
    // a customer with a portal log-in (lowest level of access)
    DB::insert('mb_customer_accounts', ['customer_id' => $cust[0], 'email' => 'miguel.ramos@mail.test', 'password_hash' => password_hash('Demo@12345', PASSWORD_DEFAULT)]);
    $netTerms = DB::value("SELECT id FROM terms WHERE name = 'Net 30'");
    $fleet = [];
    foreach ([['Metro Logistics Fleet', 'Ops Supervisor Ramon Dy', 60000], ['GreenRide Transport Co.', 'Fleet Officer Jenny Sy', 40000]] as [$n, $contact, $limit]) {
        $cid = MB::findOrCreateCustomer($n, '', strtolower(str_replace([' ', '.'], '', $n)) . '@corp.test');
        DB::update('customers', ['company_name' => $n, 'contact_person' => $contact, 'terms_id' => $netTerms, 'credit_limit' => $limit,
            'customer_type_id' => DB::value("SELECT id FROM customer_types WHERE name = 'Corporate / Fleet'"), 'billing_address' => 'Ortigas Center, Pasig City'], 'id = :id', ['id' => $cid]);
        DB::update('mb_customer_profiles', ['classification' => 'fleet'], 'customer_id = :c', ['c' => $cid]);
        DB::insert('cw_fleet_accounts', ['customer_id' => $cid, 'credit_limit' => $limit, 'billing_cycle' => 'monthly', 'contact_person' => $contact, 'approved_by' => $uid('admin'), 'approved_at' => MB::now()]);
        $fleet[$n] = $cid;
    }
    $classes = DB::pairs('SELECT code, id FROM cw_vehicle_classes');
    $cars = [['Toyota', 'Vios', 'SEDAN'], ['Honda', 'City', 'SEDAN'], ['Mitsubishi', 'Montero Sport', 'SUV'], ['Toyota', 'Fortuner', 'SUV'], ['Suzuki', 'Swift', 'HATCH'],
        ['Ford', 'Ranger', 'PICKUP'], ['Nissan', 'Navara', 'PICKUP'], ['Toyota', 'HiAce', 'VAN'], ['Honda', 'Click 125', 'MC'], ['Yamaha', 'NMAX', 'MC'], ['Hyundai', 'Accent', 'SEDAN'],
        ['Kia', 'Picanto', 'HATCH']];
    $vehicles = [];
    foreach ($cust as $i => $cid) {
        if ($i % 3 === 2) {
            continue;
        }
        [$brand, $model, $cc] = $cars[$i % count($cars)];
        $plate = $cc === 'MC' ? sprintf('%s %04d', demo_rand(['MC', 'NB', 'PQ']), 1000 + $i * 37) : sprintf('%s%s%s %04d', chr(65 + $i % 26), chr(66 + ($i * 7) % 24), chr(67 + ($i * 3) % 23), 1100 + $i * 53);
        $vehicles[] = CW::vehicle($plate, (int)$classes[$cc], $cid, ['brand' => $brand, 'model' => $model, 'color' => demo_rand(['White', 'Silver', 'Black', 'Red', 'Gray', 'Blue']), 'year' => 2015 + $i % 9]);
    }
    $fleetVehicles = [];
    foreach ($fleet as $n => $cid) {
        for ($k = 0; $k < 3; $k++) {
            $fleetVehicles[] = CW::vehicle(sprintf('%s %04d', $n[0] === 'M' ? 'NFL' : 'GRT', 2100 + $k * 11), (int)$classes[$k === 2 ? 'VAN' : 'SEDAN'], $cid, ['brand' => $k === 2 ? 'Toyota' : 'Toyota',
                'model' => $k === 2 ? 'HiAce' : 'Vios', 'color' => 'White', 'year' => 2022]);
        }
    }
    // members
    $plans = DB::pairs('SELECT code, id FROM pb_membership_plans');
    $as('pbattendant');
    $members = [];
    foreach ([[$cust[1], 'MON-BASIC', $DAYS + 2], [$cust[4], 'MON-PLUS', $DAYS - 5], [$cust[7], 'ANNUAL', $DAYS + 1], [$cust[10], 'MON-BASIC', $DAYS - 12], [$cust[13], 'MON-BASIC', 8]] as [$cid, $plan, $ago]) {
        $clock($at($ago, '10:00'));
        $mid = PB::sellMembership($cid, (int)$plans[$plan], date('Y-m-d', $at($ago, '10:00')));
        $members[] = $mid;
        $inv = Billing::invoiceFor('pb_membership', $mid);
        Billing::collect(['customer_id' => $cid, 'allocations' => [(int)$inv['id'] => (float)$inv['balance']], 'channel' => 'counter', 'idem' => MB::newKey(),
            'tenders' => [['method_id' => $pm('Credit/Debit Card'), 'amount' => (float)$inv['balance'], 'reference' => 'APV' . mt_rand(100000, 999999)]]]);
    }

    // ---------------------------------------------------------------- the days
    $courts = DB::pairs('SELECT code, id FROM pb_courts');
    $equip = DB::pairs('SELECT code, id FROM pb_equipment');
    $bays = DB::pairs("SELECT code, id FROM cw_bays");
    $svc = DB::pairs('SELECT code, id FROM cw_services');
    $menu = [];
    foreach (DB::all("SELECT i.id, i.sku, i.temps FROM cf_items i") as $r) {
        $menu[$r['sku']] = $r;
    }
    $variants = [];
    foreach (DB::all('SELECT id, item_id, name FROM cf_variants') as $v) {
        $variants[(int)$v['item_id']][$v['name']] = (int)$v['id'];
    }
    $optId = DB::pairs("SELECT CONCAT(g.name, ':', o.name), o.id FROM cf_modifier_options o JOIN cf_modifier_groups g ON g.id = o.group_id");
    $zones = array_map('intval', DB::column('SELECT id FROM cf_delivery_zones'));
    $riders = [$emp('EMP-012'), $emp('EMP-017')];
    $washers = [$emp('EMP-010'), $emp('EMP-013'), $emp('EMP-014')];
    $cash = $pm('Cash');
    $gcash = $pm('GCash');
    $maya = $pm('Maya');
    $card = $pm('Credit/Debit Card');

    // one coffee line: [sku, size, temp, options]
    $drink = function () use ($menu, $variants, $optId) {
        $sku = demo_rand(['CF-LAT', 'CF-LAT', 'CF-AMR', 'CF-SPL', 'CF-CML', 'CF-CAP', 'CF-MAT', 'CF-MTEA', 'CF-FRP', 'CF-MOC', 'CF-CRO', 'CF-HCS', 'CF-CAKE']);
        $m = $menu[$sku];
        $temps = array_values(array_filter(explode(',', (string)$m['temps'])));
        $temp = $temps ? demo_rand($temps) : '';
        $size = isset($variants[(int)$m['id']]) ? demo_rand(['Small', 'Medium', 'Medium', 'Large']) : null;
        $opts = [];
        $groups = DB::column('SELECT g.name FROM cf_item_modifier_groups ig JOIN cf_modifier_groups g ON g.id = ig.group_id WHERE ig.item_id = :i', ['i' => $m['id']]);
        if (in_array('Sweetness', $groups, true)) {
            $opts[] = $optId['Sweetness:' . demo_rand(['25%', '50%', '50%', '75%', '100%'])];
        }
        if (in_array('Milk', $groups, true) && mt_rand(1, 6) === 1) {
            $opts[] = $optId['Milk:Oat milk'];
        }
        if (in_array('Extra shots', $groups, true) && mt_rand(1, 7) === 1) {
            $opts[] = $optId['Extra shots:Extra espresso shot'];
        }
        if (in_array('Toppings', $groups, true) && mt_rand(1, 5) === 1) {
            $opts[] = $optId[$sku === 'CF-MTEA' ? 'Toppings:Tapioca pearls' : 'Toppings:Whipped cream'];
        }
        return ['item_id' => (int)$m['id'], 'variant_id' => $size ? $variants[(int)$m['id']][$size] : null, 'temp' => $temp, 'options' => $opts, 'qty' => mt_rand(1, 6) === 1 ? 2 : 1];
    };
    $payOne = function (int $customerId, array $invIds, array $tenders, string $note = '') {
        $alloc = [];
        $due = 0.0;
        foreach ($invIds as $iid) {
            $inv = Billing::refresh($iid);
            if ($inv && (float)$inv['balance'] > 0) {
                $alloc[$iid] = (float)$inv['balance'];
                $due += (float)$inv['balance'];
            }
        }
        if (!$alloc) {
            return null;
        }
        $t = [];
        foreach ($tenders as [$method, $share, $ref]) {
            $amt = $share === 'rest' ? $due - array_sum(array_column($t, 'amount')) : $share;
            if ($method === 'cash' && $share === 'rest') {
                $amt = ceil(($due - array_sum(array_column($t, 'amount'))) / 50) * 50 + (mt_rand(0, 2) ? 0 : 50);
            }
            $t[] = ['method_id' => $method === 'cash' ? (int)DB::value("SELECT id FROM payment_methods WHERE name = 'Cash'") : $method, 'amount' => r2($amt), 'reference' => $ref];
        }
        return Billing::collect(['customer_id' => $customerId, 'allocations' => $alloc, 'tenders' => $t, 'note' => $note, 'idem' => MB::newKey()]);
    };
    $pickTender = function () use ($gcash, $maya, $card) {
        $r = mt_rand(1, 10);
        if ($r <= 5) {
            return [['cash', 'rest', '']];
        }
        if ($r <= 8) {
            return [[demo_rand([$gcash, $maya]), 'rest', 'REF' . mt_rand(10000000, 99999999)]];
        }
        return [[$card, 'rest', 'APV' . mt_rand(100000, 999999)]];
    };

    for ($ago = $DAYS; $ago >= 0; $ago--) {
        $isToday = $ago === 0;
        $dow = (int)date('N', $at($ago, '12:00'));
        $weekend = $dow >= 6;
        $nowCut = $isToday ? $real - 60 : PHP_INT_MAX;

        if (in_array($ago, [22, 15, 8, 2], true)) {
            $as('invclerk');
            $stockRound($ago, $ago);
        }

        // the drawer opens
        $as('cashier1');
        $clock($at($ago, '06:30'));
        $session = Billing::openNewSession(3000, 'Front counter');
        // the roster of the day: each person has a weekly day off; time in and out around the shift, a few late arrivals
        foreach ($roster as $k => [$no, $b, $from, $to]) {
            $dayTs = $at($ago, '00:00');
            if ((int)date('N', $dayTs) === ($k % 7) + 1) {
                continue;
            }
            $e = $emp($no);
            DB::insert('mb_shifts', ['employee_id' => $e, 'business' => $b, 'branch_id' => 1, 'shift_date' => date('Y-m-d', $dayTs), 'start_time' => $from . ':00', 'end_time' => $to . ':00', 'created_by' => $uid('admin')]);
            $in = $at($ago, $from) + (mt_rand(1, 12) === 1 ? mt_rand(16, 35) : mt_rand(-12, 6)) * 60;
            if ($in > $real - 60) {
                continue;
            }
            $out = $at($ago, $to) + mt_rand(0, 25) * 60;
            DB::insert('mb_time_logs', ['employee_id' => $e, 'business' => $b, 'time_in' => date('Y-m-d H:i:s', $in),
                'time_out' => $out < $real - 60 ? date('Y-m-d H:i:s', $out) : null, 'source' => 'self', 'created_by' => $uid('admin')]);
        }

        // ------------------------------------------------ pickleball
        $slots = $weekend ? ['07:00', '08:00', '09:00', '10:00', '16:00', '17:00', '18:00', '19:00', '20:00'] : ['06:30', '07:00', '17:00', '18:00', '19:00', '20:00'];
        $nBook = $weekend ? mt_rand(6, 9) : mt_rand(3, 6);
        $bookings = [];
        for ($b = 0; $b < $nBook; $b++) {
            $start = demo_rand($slots);
            $court = demo_rand(array_keys($courts));
            $mins = demo_rand([60, 60, 90, 120]);
            $startTs = $at($ago, $start);
            $customer = demo_rand($cust);
            $online = mt_rand(1, 3) === 1;
            $as('pbattendant');
            $clock($startTs - mt_rand(1, 3) * 3600 * ($online ? 24 : 1));
            try {
                [$rid] = PB::book(['court_id' => (int)$courts[$court], 'customer_id' => $customer, 'start' => date('Y-m-d H:i', $startTs), 'minutes' => $mins,
                    'players' => mt_rand(1, 8) === 1 ? 6 : 4, 'channel' => $online ? 'online' : 'walk_in', 'confirm' => !$online,
                    'coaching_hours' => mt_rand(1, 9) === 1 ? 1 : 0, 'equipment' => mt_rand(1, 3) === 1 ? [(int)$equip['PDL-STD'] => 2, (int)$equip['BALL-IN'] => 1] : []]);
            } catch (UserError $e) {
                continue;
            }
            $bookings[] = ['id' => $rid, 'start' => $startTs, 'end' => $startTs + $mins * 60, 'customer' => $customer, 'online' => $online];
            if ($online && (float)DB::value('SELECT deposit_required FROM pb_reservations WHERE id = :id', ['id' => $rid]) > 0) {
                // the customer pays the deposit online; the cashier verifies the reference
                $inv = Billing::invoiceFor('pb_reservation', $rid);
                $dep = (float)DB::value('SELECT deposit_required FROM pb_reservations WHERE id = :id', ['id' => $rid]);
                Auth::actAs($uid('admin'));
                $rcpt = Billing::collect(['customer_id' => $customer, 'allocations' => [(int)$inv['id'] => $dep], 'channel' => 'online', 'idem' => MB::newKey(),
                    'tenders' => [['method_id' => demo_rand([$gcash, $maya]), 'amount' => $dep, 'reference' => 'GC' . mt_rand(100000000, 999999999), 'review' => true]]]);
                $as('cashier1');
                $clock(min($startTs - 1800, MB::ts() + 600));
                Billing::verify((int)DB::value('SELECT id FROM bl_tenders WHERE receipt_id = :r', ['r' => $rcpt]), true, 'Reference matched in the GCash/Maya app');
            }
        }
        // ------------------------------------------------ carwash
        $nJobs = $weekend ? mt_rand(7, 10) : mt_rand(4, 7);
        $jobs = [];
        for ($j = 0; $j < $nJobs; $j++) {
            $arrive = $at($ago, sprintf('%02d:%02d', 7 + intdiv($j * 11, $nJobs), mt_rand(0, 50)));
            $isFleet = mt_rand(1, 6) === 1;
            $vehicle = $isFleet ? demo_rand($fleetVehicles) : demo_rand($vehicles);
            $v = DB::row('SELECT * FROM cw_vehicles WHERE id = :id', ['id' => $vehicle]);
            $mc = (int)$v['vehicle_class_id'] === (int)$classes['MC'];
            $services = $mc ? [(int)$svc['MOTO']] : [(int)$svc[demo_rand(['BASIC', 'BASIC', 'INOUT', 'INOUT', 'PREMIUM', 'PREMIUM'])]];
            if (!$mc && mt_rand(1, 4) === 1) {
                $services[] = (int)$svc[demo_rand(['UNDER', 'ENGINE', 'WAX', 'VACUUM'])];
            }
            if (!$mc && mt_rand(1, 18) === 1) {
                $services = [(int)$svc[demo_rand(['DETAIL-INT', 'DETAIL-EXT'])]];
            }
            $as('cwattendant');
            $clock($arrive);
            try {
                $jid = CW::create(['customer_id' => (int)$v['customer_id'], 'vehicle_id' => $vehicle, 'services' => $services, 'charge_to_account' => $isFleet,
                    'complimentary' => mt_rand(1, 40) === 1, 'discount_note' => 'Owner\'s guest', 'arrived_at' => date('Y-m-d H:i:s', $arrive)]);
            } catch (UserError $e) {
                continue;
            }
            $jobs[] = ['id' => $jid, 'arrive' => $arrive, 'mc' => $mc, 'customer' => (int)$v['customer_id'], 'detail' => count($services) === 1 && in_array($services[0], [(int)$svc['DETAIL-INT'], (int)$svc['DETAIL-EXT']], true)];
        }
        // ------------------------------------------------ coffee (counter, courtside, lounge, online)
        $nOrders = $weekend ? mt_rand(12, 16) : mt_rand(8, 12);
        $orders = [];
        for ($o = 0; $o < $nOrders; $o++) {
            $t = $at($ago, sprintf('%02d:%02d', 7 + intdiv($o * 13, $nOrders), mt_rand(0, 59)));
            $kind = demo_rand(['walk', 'walk', 'walk', 'dine', 'online', 'delivery']);
            $lines = [$drink()];
            if (mt_rand(1, 3) === 1) {
                $lines[] = $drink();
            }
            $orders[] = ['t' => $t, 'kind' => $kind, 'lines' => $lines, 'customer' => mt_rand(1, 3) === 1 ? MB::walkInId() : demo_rand($cust)];
        }

        // events of the day in time order
        $events = [];
        foreach ($bookings as $bk) {
            $events[] = [$bk['start'] - 600, 'pb_in', $bk];
            $events[] = [$bk['end'] + (mt_rand(1, 8) === 1 ? 25 * 60 : -2 * 60), 'pb_out', $bk];
        }
        foreach ($jobs as $jb) {
            $events[] = [$jb['arrive'] + 300, 'cw_run', $jb];
        }
        foreach ($orders as $od) {
            $events[] = [$od['t'], 'cf', $od];
        }
        usort($events, fn($a, $b) => $a[0] <=> $b[0]);
        $deliveredToday = [];
        foreach ($events as [$ts, $type, $e]) {
            if ($ts > $nowCut) {
                break;
            }
            try {
                switch ($type) {
                    case 'pb_in':
                        $r = PB::get($e['id']);
                        if (!in_array($r['status'], ['confirmed', 'pending_payment'], true)) {
                            break;
                        }
                        if (mt_rand(1, 20) === 1 && !$isToday) {
                            $as('pbattendant');
                            $clock($e['start'] + 20 * 60);
                            PB::noShow($e['id']);
                            $as('cashier1');
                            $inv = Billing::invoiceFor('pb_reservation', $e['id']);
                            if ($inv) {
                                $payOne((int)$r['customer_id'], [(int)$inv['id']], [['cash', 'rest', '']], 'No-show fee');
                            }
                            break;
                        }
                        if (mt_rand(1, 18) === 1) {
                            $as('pbattendant');
                            $clock($e['start'] - 5 * 3600);
                            PB::cancel($e['id'], demo_rand(['Rain forecast, rebooking next week', 'Player injured', 'Schedule conflict']));
                            $as('cashier1');
                            $credit = Billing::creditOf((int)$r['customer_id']);
                            if ($credit > 0) {
                                $rf = Billing::requestRefund(['customer_id' => (int)$r['customer_id'], 'amount' => $credit, 'reason' => 'Refund after cancellation of ' . $r['ref_no'],
                                    'business' => 'pb', 'source_type' => 'pb_reservation', 'source_id' => $e['id'], 'method_id' => $cash]);
                                $as('pbmanager');
                                Billing::payRefund($rf, false, 'Customer will rebook: credit kept');
                                $as('cashier1');
                            }
                            break;
                        }
                        $as('pbattendant');
                        $clock($ts);
                        // the group before ran over: the attendant checks them out first
                        $busy = DB::value("SELECT id FROM pb_reservations WHERE court_id = :c AND id <> :id AND status IN ('checked_in','in_progress')", ['c' => $r['court_id'], 'id' => $e['id']]);
                        if ($busy) {
                            PB::checkOut((int)$busy);
                        }
                        PB::checkIn($e['id']);
                        // drinks for the court, settled together with the court at the end
                        if (mt_rand(1, 3) === 1) {
                            $as('cashier1');
                            CF::create(['customer_id' => (int)$r['customer_id'], 'source' => 'court', 'order_type' => 'takeout', 'lines' => [$drink(), $drink()],
                                'payment_mode' => 'later', 'link_type' => 'pb_reservation', 'link_id' => $e['id'], 'customer_name' => explode(' ', $r['customer_name'])[0] . ', ' . $r['court_name']]);
                        }
                        break;
                    case 'pb_out':
                        $r = PB::get($e['id']);
                        if (!in_array($r['status'], ['checked_in', 'in_progress', 'completed'], true)) {
                            break;
                        }
                        $as('pbattendant');
                        $clock($ts);
                        if ($ts > $nowCut - 1800 && $isToday) {
                            break;
                        }
                        // equipment comes back when the group leaves (also when the next group already had them checked out)
                        foreach (DB::column("SELECT id FROM pb_equipment_rentals WHERE reservation_id = :r AND status = 'out'", ['r' => $e['id']]) as $rent) {
                            $q = (int)DB::value('SELECT qty FROM pb_equipment_rentals WHERE id = :i', ['i' => $rent]);
                            mt_rand(1, 25) === 1 ? PB::returnRental((int)$rent, $q - 1, 1, 0, 300, 'Cracked edge guard') : PB::returnRental((int)$rent, $q, 0, 0, 0, '');
                        }
                        if ($r['status'] !== 'completed') {
                            PB::checkOut($e['id']);
                        }
                        // serve the court's drinks, then settle everything of the visit in one payment
                        $as('barista1');
                        foreach (DB::column("SELECT id FROM cf_orders WHERE link_type = 'pb_reservation' AND link_id = :r AND status IN ('accepted','preparing','ready')", ['r' => $e['id']]) as $oid) {
                            CF::orderStep((int)$oid, 'served');
                        }
                        $as('cashier1');
                        $clock($ts + 180);
                        $r = PB::get($e['id']);
                        $invs = DB::column("SELECT id FROM bl_invoices WHERE status IN ('open','partial') AND ((source_type = 'pb_reservation' AND source_id = :r)
                                            OR (visit_id IS NOT NULL AND visit_id = :v))", ['r' => $e['id'], 'v' => (int)$r['visit_id']]);
                        $payOne((int)$r['customer_id'], array_map('intval', $invs), $pickTender(), count($invs) > 1 ? 'Court and coffee together' : '');
                        break;
                    case 'cw_run':
                        $jb = $e;
                        $j = CW::job($jb['id']);
                        $as('cwattendant');
                        $clock($ts);
                        $bayId = $jb['mc'] ? (int)$bays['B3'] : ($jb['detail'] ? (int)$bays['B4'] : (int)demo_rand([$bays['B1'], $bays['B2']]));
                        // a bay still busy from an earlier car: give the car another one or wait in the queue
                        if (DB::value('SELECT current_job_id FROM cw_bays WHERE id = :b', ['b' => $bayId])) {
                            $bayId = (int)DB::value("SELECT id FROM cw_bays WHERE current_job_id IS NULL AND status = 'available' AND bay_type = :t ORDER BY id LIMIT 1",
                                ['t' => $jb['detail'] ? 'detailing' : 'wash']);
                        }
                        if (!$bayId || DB::value("SELECT status FROM cw_bays WHERE id = :b", ['b' => $bayId]) !== 'available') {
                            DB::run("UPDATE cw_bays SET status = 'available' WHERE status = 'cleaning' AND current_job_id IS NULL");
                            $bayId = (int)DB::value("SELECT id FROM cw_bays WHERE current_job_id IS NULL AND status = 'available' AND bay_type = :t ORDER BY id LIMIT 1",
                                ['t' => $jb['detail'] ? 'detailing' : 'wash']);
                        }
                        if (!$bayId) {
                            break;
                        }
                        CW::assign($jb['id'], $bayId, array_slice($washers, mt_rand(0, 1), $jb['detail'] ? 2 : mt_rand(1, 2)));
                        $clock($ts + 180);
                        CW::step($jb['id'], 'start');
                        $mins = (int)$j['est_minutes'];
                        $doneTs = $ts + 180 + ($mins + mt_rand(-5, 12)) * 60;
                        if ($isToday && $doneTs > $nowCut) {
                            // still in the bay: leave it washing (and a car in the lounge ordering coffee)
                            if (mt_rand(1, 2) === 1) {
                                $as('cashier1');
                                $clock(min($ts + 600, $nowCut));
                                CF::create(['customer_id' => $jb['customer'], 'source' => 'carwash', 'order_type' => 'dine_in', 'table_id' => (int)DB::value("SELECT id FROM cf_tables WHERE code = 'L1'"),
                                    'lines' => [$drink()], 'payment_mode' => 'later', 'link_type' => 'cw_job', 'link_id' => $jb['id']]);
                            }
                            break;
                        }
                        // the customer has a coffee in the lounge while waiting
                        if (mt_rand(1, 4) === 1) {
                            $as('cashier1');
                            $clock($ts + 600);
                            $oid = CF::create(['customer_id' => $jb['customer'], 'source' => 'carwash', 'order_type' => 'dine_in', 'table_id' => (int)DB::value("SELECT id FROM cf_tables WHERE code = :c", ['c' => demo_rand(['L1', 'L2'])]),
                                'lines' => [$drink()], 'payment_mode' => 'later', 'link_type' => 'cw_job', 'link_id' => $jb['id']]);
                            $as('barista1');
                            $clock($ts + 900);
                            CF::orderStep($oid, 'served');
                        }
                        $as('cwattendant');
                        $clock($doneTs);
                        // what was actually used (a little more shampoo on muddy days, explained)
                        if (mt_rand(1, 6) === 1) {
                            $sh = DB::row("SELECT m.* FROM cw_job_materials m JOIN items i ON i.id = m.item_id WHERE m.job_id = :j AND i.code = 'CW-SHAMPOO'", ['j' => $jb['id']]);
                            if ($sh) {
                                CW::saveMaterials($jb['id'], [(int)$sh['item_id'] => [(float)$sh['std_qty'] * 1.2, 'Very muddy after the rain, second foam pass']]);
                            }
                        }
                        CW::step($jb['id'], 'qc');
                        if (mt_rand(1, 15) === 1) {
                            CW::qualityCheck($jb['id'], [1, 0, 1, 1, 1, 1], false, 'Water spots on the windshield');
                            CW::step($jb['id'], 'start', 'Rework');
                            $clock($doneTs + 600);
                            CW::step($jb['id'], 'qc');
                        }
                        CW::qualityCheck($jb['id'], [1, 1, 1, 1, 1, 1], true, '');
                        $j = CW::job($jb['id']);
                        $as('cashier1');
                        $clock($doneTs + 300);
                        if (!(int)$j['charge_to_account']) {
                            $invs = DB::column("SELECT id FROM bl_invoices WHERE status IN ('open','partial') AND ((source_type = 'cw_job' AND source_id = :j) OR (visit_id IS NOT NULL AND visit_id = :v))",
                                ['j' => $jb['id'], 'v' => (int)$j['visit_id']]);
                            $payOne((int)$j['customer_id'], array_map('intval', $invs), $pickTender(), count($invs) > 1 ? 'Wash and coffee together' : '');
                        }
                        $as('cwattendant');
                        $clock($doneTs + 420);
                        CW::release($jb['id']);
                        $clock($doneTs + 900);
                        CW::bayState((int)$j['bay_id'], 'available', 'Bay cleaned');
                        break;
                    case 'cf':
                        $od = $e;
                        $as('cashier1');
                        $clock($od['t']);
                        if ($od['kind'] === 'online' || $od['kind'] === 'delivery') {
                            $del = $od['kind'] === 'delivery';
                            $cid = $od['customer'] === MB::walkInId() ? demo_rand($cust) : $od['customer'];
                            $c = DB::row('SELECT * FROM customers WHERE id = :id', ['id' => $cid]);
                            $hour = (int)date('G', $od['t']);
                            if ($del && ($hour < 8 || $hour >= 20)) {
                                $del = false;
                            }
                            if ($del) {
                                // a delivery is a bigger order (the areas have a minimum)
                                $od['lines'] = [$drink(), $drink(), $drink(), $drink()];
                            }
                            $orderData = ['customer_id' => $cid, 'source' => 'online', 'order_type' => $del ? 'delivery' : 'pickup', 'lines' => $od['lines'],
                                'payment_mode' => $del && mt_rand(1, 2) === 1 ? 'cod' : 'online', 'pickup_at' => $del ? null : date('Y-m-d H:i', $od['t'] + 1200),
                                'delivery' => $del ? ['zone_id' => $zones[0], 'address' => $c['billing_address'] ?: 'Santolan, Pasig City', 'contact_name' => $c['name'],
                                    'contact_phone' => $c['mobile'] ?: '0917-000-0000', 'instructions' => 'Call on arrival'] : [], 'promo_code' => mt_rand(1, 6) === 1 ? 'WELCOME50' : null];
                            try {
                                $oid = CF::create($orderData);
                            } catch (UserError $ve) {
                                $orderData['promo_code'] = null;
                                $oid = CF::create($orderData);
                            }
                            $o = DB::row('SELECT * FROM cf_orders WHERE id = :id', ['id' => $oid]);
                            $inv = Billing::invoiceFor('cf_order', $oid);
                            if ($o['payment_mode'] === 'online') {
                                $rc = Billing::collect(['customer_id' => $cid, 'allocations' => [(int)$inv['id'] => (float)$inv['balance']], 'channel' => 'online', 'idem' => MB::newKey(),
                                    'tenders' => [['method_id' => demo_rand([$gcash, $maya]), 'amount' => (float)$inv['balance'], 'reference' => 'MY' . mt_rand(100000000, 999999999), 'review' => true]]]);
                                if ($isToday && $od['t'] > $nowCut - 900) {
                                    break; // still waiting to be verified
                                }
                                $clock($od['t'] + 120);
                                Billing::verify((int)DB::value('SELECT id FROM bl_tenders WHERE receipt_id = :r', ['r' => $rc]), true, 'Reference matched');
                            }
                            $clock($od['t'] + 180);
                            CF::accept($oid);
                            if ($isToday && $od['t'] > $nowCut - 600) {
                                break;
                            }
                            $as('barista1');
                            $clock($od['t'] + 300);
                            CF::orderStep($oid, 'preparing');
                            $clock($od['t'] + 600);
                            CF::orderStep($oid, 'ready');
                            if ($del) {
                                $as('cfmanager');
                                $rider = demo_rand($riders);
                                CF::deliveryStep($oid, 'assigned', ['rider_id' => $rider]);
                                $as('rider1');
                                $clock($od['t'] + 720);
                                CF::deliveryStep($oid, 'picked_up');
                                CF::deliveryStep($oid, 'out_for_delivery');
                                if ($isToday && $od['t'] + 2400 > $nowCut) {
                                    break; // on the road
                                }
                                $clock($od['t'] + 2400);
                                if (mt_rand(1, 25) === 1) {
                                    CF::deliveryStep($oid, 'failed', ['reason' => 'Customer not reachable at the address']);
                                } else {
                                    $codAmt = (float)DB::value('SELECT cod_amount FROM cf_deliveries WHERE order_id = :o', ['o' => $oid]);
                                    CF::deliveryStep($oid, 'delivered', ['proof_name' => explode(' ', (string)$c['name'])[0] . ' (customer)', 'cod_collected' => $codAmt]);
                                    if ($codAmt > 0) {
                                        $deliveredToday[$rider] = true;
                                    }
                                }
                            } else {
                                $clock($od['t'] + 1500);
                                CF::orderStep($oid, 'served');
                            }
                            break;
                        }
                        $dine = $od['kind'] === 'dine';
                        $oid = CF::create(['customer_id' => $od['customer'], 'source' => 'pos', 'order_type' => $dine ? 'dine_in' : 'walk_in', 'lines' => $od['lines'],
                            'table_id' => $dine ? (int)DB::value("SELECT id FROM cf_tables WHERE code = :c", ['c' => demo_rand(['T1', 'T2', 'T3', 'T4', 'T5'])]) : null,
                            'payment_mode' => 'now', 'customer_name' => $od['customer'] === MB::walkInId() ? demo_rand(['Mark', 'Joy', 'Rica', 'Ben', 'Aya', 'Leo']) : null]);
                        $inv = Billing::invoiceFor('cf_order', $oid);
                        $payOne($od['customer'], [(int)$inv['id']], $pickTender());
                        if (mt_rand(1, 30) === 1) {
                            CF::cancel($oid, 'Customer changed their mind before the bar started');
                            $credit = Billing::creditOf($od['customer']);
                            if ($credit > 0) {
                                $rf = Billing::requestRefund(['customer_id' => $od['customer'], 'amount' => $credit, 'reason' => 'Order cancelled before preparation', 'business' => 'cf',
                                    'source_type' => 'cf_order', 'source_id' => $oid, 'method_id' => $cash]);
                                $as('cfmanager');
                                Billing::approveRefund($rf, true, 'Cancelled before preparation');
                                $as('cashier1');
                                Billing::payRefund($rf);
                            }
                            break;
                        }
                        if ($isToday && $od['t'] > $nowCut - 400) {
                            break; // at the bar now
                        }
                        $as('barista1');
                        $clock($od['t'] + 240);
                        CF::orderStep($oid, 'ready');
                        if ($isToday && $od['t'] > $nowCut - 700) {
                            break;
                        }
                        $clock($od['t'] + 360);
                        CF::orderStep($oid, 'served');
                        if ($dine) {
                            DB::run("UPDATE cf_tables SET status = 'open' WHERE status = 'clearing'");
                        }
                        break;
                }
            } catch (UserError $ex) {
                // a step the rules refuse (a court still busy, stock short) is simply skipped in the sample
                fwrite(STDERR, '  skipped ' . $type . ' on day -' . $ago . ': ' . $ex->getMessage() . PHP_EOL);
            }
        }

        if (!$isToday) {
            // riders remit their cash on delivery
            $as('cashier1');
            $clock($at($ago, '20:40'));
            foreach (array_keys($deliveredToday) as $rider) {
                $due = array_sum(array_column(CF::riderCash($rider), 'cod_collected'));
                if ($due > 0) {
                    CF::remit($rider, mt_rand(1, 12) === 1 ? $due - 20 : $due, '', MB::newKey());
                }
            }
            // expenses and payables now and then
            $as('accountant');
            $clock($at($ago, '16:00'));
            if ((int)date('j', $at($ago, '12:00')) === 1 || $ago === $DAYS) {
                Txn::save('check', ['txn_date' => date('Y-m-d', $at($ago, '16:00')), 'account_id' => $acct('1010'), 'vendor_id' => $vend['Metro Property Leasing'], 'memo' => 'Monthly rent'], [
                    ['line_kind' => 'expense', 'account_id' => $acct('6010'), 'amount' => 90000, 'description' => 'Rent: courts and hall', 'class_id' => $class('Pickleball')],
                    ['line_kind' => 'expense', 'account_id' => $acct('6010'), 'amount' => 45000, 'description' => 'Rent: carwash area', 'class_id' => $class('Carwash')],
                    ['line_kind' => 'expense', 'account_id' => $acct('6010'), 'amount' => 35000, 'description' => 'Rent: coffee shop', 'class_id' => $class('Coffee Shop')],
                ]);
            }
            if (in_array((int)date('j', $at($ago, '12:00')), [15, 30], true) || $ago === 16 || $ago === 1) {
                Txn::save('check', ['txn_date' => date('Y-m-d', $at($ago, '16:00')), 'account_id' => $acct('1010'), 'payee_name' => 'Payroll', 'memo' => 'Semi-monthly payroll'], [
                    ['line_kind' => 'expense', 'account_id' => $acct('6000'), 'amount' => 38000, 'description' => 'Court staff and coach', 'class_id' => $class('Pickleball')],
                    ['line_kind' => 'expense', 'account_id' => $acct('6000'), 'amount' => 52000, 'description' => 'Washers and detailers', 'class_id' => $class('Carwash')],
                    ['line_kind' => 'expense', 'account_id' => $acct('6000'), 'amount' => 41000, 'description' => 'Baristas and riders', 'class_id' => $class('Coffee Shop')],
                    ['line_kind' => 'expense', 'account_id' => $acct('6000'), 'amount' => 46000, 'description' => 'Management, cashier and admin'],
                ]);
            }
            if ($ago === 20 || $ago === 6) {
                foreach ([['Meralco', '6020', [14500, 9800, 8700]], ['Manila Water', '6025', [1800, 14200, 2600]]] as [$v, $a, $split]) {
                    Txn::save('bill', ['txn_date' => date('Y-m-d', $at($ago, '16:00')), 'vendor_id' => $vend[$v], 'ref_no' => strtoupper(substr($v, 0, 3)) . '-' . date('Ym', $at($ago, '16:00')) . '-' . $ago,
                        'account_id' => Accts::get('ap'), 'due_date' => date('Y-m-d', $at($ago - 10 > 0 ? $ago - 10 : 0, '16:00'))], [
                        ['line_kind' => 'expense', 'account_id' => $acct($a), 'amount' => $split[0], 'description' => 'Courts', 'class_id' => $class('Pickleball'), 'tax_code_id' => $vat],
                        ['line_kind' => 'expense', 'account_id' => $acct($a), 'amount' => $split[1], 'description' => 'Carwash', 'class_id' => $class('Carwash'), 'tax_code_id' => $vat],
                        ['line_kind' => 'expense', 'account_id' => $acct($a), 'amount' => $split[2], 'description' => 'Coffee shop', 'class_id' => $class('Coffee Shop'), 'tax_code_id' => $vat],
                    ]);
                }
            }
            // wastage now and then
            if ($ago % 9 === 4) {
                $as('cfmanager');
                $clock($at($ago, '21:00'));
                StockUseDemo::waste('cf', [['CF-MILK', 1.5], ['CF-CROISSANT', 3]], 'expired', 'Milk past date; unsold croissants');
            }
            // the drawer is counted and closed
            $as('cashier1');
            $clock($at($ago, '21:30'));
            $sum = Billing::sessionSummary($session);
            $counted = $sum['expected_cash'] + (mt_rand(1, 6) === 1 ? demo_rand([-50, -20, 10, -100]) : 0);
            Billing::closeSession($session, $counted, $counted != $sum['expected_cash'] ? 'Counted twice' : '');
            if ($counted != $sum['expected_cash']) {
                $as('admin');
                DB::update('bl_sessions', ['status' => 'reviewed', 'reviewed_by' => $uid('admin'), 'reviewed_at' => MB::now(), 'review_note' => 'Shortage noted with the cashier'], 'id = :id', ['id' => $session]);
            }
            // a weekly deposit of the cash and checks
            if ($dow === 1 || $ago === 1) {
                $as('accountant');
                $clock($at($ago, '21:45'));
                $uf = Accts::get('undeposited_funds');
                $toDeposit = DB::all("SELECT * FROM transactions WHERE txn_type = 'payment' AND account_id = :uf AND is_voided = 0 AND txn_date <= :d
                                       AND id NOT IN (SELECT ref_txn_id FROM transaction_lines WHERE ref_txn_id IS NOT NULL)", ['uf' => $uf, 'd' => date('Y-m-d', $at($ago, '12:00'))]);
                if ($toDeposit) {
                    $lines = array_map(fn($t) => ['line_kind' => 'deposit', 'account_id' => $uf, 'amount' => (float)$t['total'], 'ref_txn_id' => $t['id'], 'customer_id' => $t['customer_id'],
                        'description' => Txn::ref($t)], $toDeposit);
                    // what the drawers were short or over is taken out of the deposit
                    $os = (float)DB::value("SELECT COALESCE(SUM(amount),0) FROM mb_postings WHERE purpose = 'over_short' AND created_at <= :d AND created_at > :f",
                        ['d' => date('Y-m-d H:i:s', $at($ago, '21:45')), 'f' => date('Y-m-d H:i:s', $at($ago + 7, '21:45'))]);
                    if (abs($os) >= 0.01) {
                        $lines[] = ['line_kind' => 'deposit', 'account_id' => $uf, 'amount' => r2($os), 'description' => 'Drawer over / short of the week'];
                    }
                    Txn::save('deposit', ['txn_date' => date('Y-m-d', $at($ago, '21:45')), 'account_id' => $acct('1010'), 'ref_no' => 'DS-' . date('md', $at($ago, '12:00')), 'memo' => 'Weekly cash deposit', 'status' => 'open'], $lines);
                }
                // e-wallet and card collections settled by the providers into the bank
                foreach (['1065' => 'GCash / Maya settlement', '1060' => 'Card settlement'] as $code => $memo) {
                    $bal = Accts::balance($acct((string)$code), date('Y-m-d', $at($ago, '12:00')));
                    if ($bal > 1) {
                        Txn::save('transfer', ['txn_date' => date('Y-m-d', $at($ago, '21:45')), 'account_id' => $acct((string)$code), 'account2_id' => $acct('1010'), 'total' => r2($bal),
                            'memo' => $memo, 'status' => 'open'], [], null, ['keep_totals' => true]);
                    }
                }
            }
        }
    }

    // ---------------------------------------------------------------- today, live: a held booking, an online booking waiting for verification, a car queued
    $clock($real - 120);
    $as('pbattendant');
    foreach (['C3' => 3, 'C2' => 5] as $court => $hrs) {
        $start = strtotime(date('Y-m-d H:00', $real + $hrs * 3600));
        if ((int)date('G', $start) < 21) {
            try {
                PB::book(['court_id' => (int)$courts[$court], 'customer_id' => demo_rand($cust), 'start' => date('Y-m-d H:i', $start), 'minutes' => 60, 'players' => 4,
                    'channel' => $court === 'C3' ? 'walk_in' : 'online', 'confirm' => $court === 'C3']);
            } catch (UserError $e) {
            }
        }
    }
    $as('cwattendant');
    if ((int)date('G', $real) >= 7 && (int)date('G', $real) < 20) {
        try {
            CW::create(['customer_id' => $cust[2], 'vehicle_id' => $vehicles[2], 'services' => [(int)$svc['PREMIUM']]]);
        } catch (UserError $e) {
        }
    }
    // ------------------------------------------------ right now: the boards always show work in progress
    // (whatever hour the sample data is built at: a game on a court, cars in the bays, drinks at the bar, a delivery on the road)
    $nowTs = $real - 60;
    $slot30 = (int)(floor($nowTs / 1800) * 1800);
    $as('pbattendant');
    $clock($slot30 - 1800);
    foreach (['C1', 'C2', 'C4'] as $court) {
        try {
            [$rid] = PB::book(['court_id' => (int)$courts[$court], 'customer_id' => demo_rand(array_slice($cust, 0, 12)), 'start' => date('Y-m-d H:i', $slot30 - 1800), 'minutes' => 120,
                'players' => 4, 'channel' => 'walk_in', 'confirm' => true]);
            $clock($slot30 - 1500);
            PB::checkIn($rid);
            break;
        } catch (UserError $e) {
            continue;
        }
    }
    $clock($nowTs - 300);
    foreach ([[3600, 'C3', 'walk_in'], [5400, 'C1', 'online'], [7200, 'C2', 'walk_in'], [86400 + 3600, 'C1', 'online'], [86400 * 2 + 7200, 'C4', 'walk_in']] as [$ahead, $court, $ch]) {
        try {
            [$rid] = PB::book(['court_id' => (int)$courts[$court], 'customer_id' => demo_rand(array_slice($cust, 0, 16)), 'start' => date('Y-m-d H:i', $slot30 + $ahead), 'minutes' => demo_rand([60, 90]),
                'players' => 4, 'channel' => $ch, 'confirm' => $ch === 'walk_in']);
            if ($ch === 'online') {
                // the customer sent the deposit reference: it waits for the cashier to verify
                $inv = Billing::invoiceFor('pb_reservation', $rid);
                $dep = (float)DB::value('SELECT deposit_required FROM pb_reservations WHERE id = :id', ['id' => $rid]);
                if ($inv && $dep > 0) {
                    Billing::collect(['customer_id' => (int)$inv['customer_id'], 'allocations' => [(int)$inv['id'] => $dep], 'channel' => 'online', 'idem' => MB::newKey(),
                        'tenders' => [['method_id' => $gcash, 'amount' => $dep, 'reference' => 'GC' . mt_rand(100000000, 999999999), 'review' => true]]]);
                }
            }
        } catch (UserError $e) {
        }
    }
    // carwash: one car in a bay, one waiting, one done and waiting for its owner to pay and drive off
    $as('cwattendant');
    $liveCars = [[$vehicles[3], 'PREMIUM', 'washing'], [$vehicles[5], 'INOUT', 'queued'], [$vehicles[7], 'BASIC', 'ready']];
    foreach ($liveCars as $k => [$veh, $code, $want]) {
        try {
            $v = DB::row('SELECT * FROM cw_vehicles WHERE id = :id', ['id' => $veh]);
            if ((int)$v['vehicle_class_id'] === (int)$classes['MC']) {
                $code = 'MOTO';
            }
            $clock($nowTs - [1500, 600, 3000][$k]);
            $jid = CW::create(['customer_id' => (int)($v['customer_id'] ?: $cust[$k + 3]), 'vehicle_id' => $veh, 'services' => [(int)$svc[$code]]]);
            if ($want === 'queued') {
                continue;
            }
            $bay = (int)DB::value("SELECT id FROM cw_bays WHERE current_job_id IS NULL AND status IN ('available','cleaning') AND bay_type = 'wash' ORDER BY id LIMIT 1");
            DB::run("UPDATE cw_bays SET status = 'available' WHERE id = :b AND status = 'cleaning'", ['b' => $bay]);
            CW::assign($jid, $bay, [$washers[$k % 2]]);
            $clock($nowTs - [1380, 0, 2880][$k]);
            CW::step($jid, 'start');
            if ($want === 'ready') {
                $clock($nowTs - 900);
                CW::step($jid, 'qc');
                CW::qualityCheck($jid, [1, 1, 1, 1, 1, 1], true, '');
            }
        } catch (UserError $e) {
        }
    }
    // coffee: an order being made, one waiting at the bar, an online pickup to accept, a delivery on the road
    $as('cashier1');
    try {
        $clock($nowTs - 420);
        $o1 = CF::create(['customer_id' => $cust[9], 'source' => 'pos', 'order_type' => 'walk_in', 'lines' => [$drink(), $drink()], 'payment_mode' => 'later', 'customer_name' => 'Jo']);
        $clock($nowTs - 180);
        $o2 = CF::create(['customer_id' => MB::walkInId(), 'source' => 'pos', 'order_type' => 'takeout', 'lines' => [$drink(), $drink(), $drink()], 'payment_mode' => 'later', 'customer_name' => 'Rey']);
        $as('barista1');
        $clock($nowTs - 240);
        foreach (DB::column('SELECT id FROM cf_order_items WHERE order_id = :o ORDER BY id LIMIT 1', ['o' => $o1]) as $it) {
            CF::itemStatus((int)$it, 'preparing');
        }
        $clock($nowTs - 150);
        $o3 = CF::create(['customer_id' => $cust[11], 'source' => 'online', 'order_type' => 'pickup', 'lines' => [$drink()], 'payment_mode' => 'later',
            'pickup_at' => date('Y-m-d H:i', $nowTs + 1800), 'customer_name' => 'Bianca']);
        $clock($nowTs - 1500);
        $zone = (int)DB::value('SELECT id FROM cf_delivery_zones WHERE is_active = 1 ORDER BY fee LIMIT 1');
        $o4 = CF::create(['customer_id' => $cust[13], 'source' => 'online', 'order_type' => 'delivery', 'lines' => [$drink(), $drink(), $drink(), $drink()], 'payment_mode' => 'cod',
            'delivery' => ['zone_id' => $zone, 'address' => '12 Caruncho Ave., Brgy. San Nicolas, Pasig', 'contact_name' => MB::customerName($cust[13]), 'contact_phone' => '09175550199'],
            'created_at' => date('Y-m-d H:i:s', $nowTs - 1500)]);
        CF::accept($o4);
        $clock($nowTs - 1300);
        CF::orderStep($o4, 'ready');
        CF::deliveryStep($o4, 'assigned', ['rider_id' => $emp('EMP-012')]);
        $clock($nowTs - 900);
        CF::deliveryStep($o4, 'picked_up');
        CF::deliveryStep($o4, 'out_for_delivery');
    } catch (UserError $e) {
        fwrite(STDERR, 'Live coffee orders: ' . $e->getMessage() . PHP_EOL);
    }
    // the closed drawers of earlier days were reviewed by the manager
    DB::run("UPDATE bl_sessions SET status = 'reviewed', reviewed_by = :u, reviewed_at = DATE_ADD(closed_at, INTERVAL 10 HOUR), review_note = COALESCE(review_note, 'Matched the deposit slip')
              WHERE status = 'closed' AND closed_at < :d", ['u' => $uid('admin'), 'd' => date('Y-m-d', $real - 2 * 86400)]);
    // notifications older than three hours were seen
    foreach (DB::column('SELECT id FROM users') as $u) {
        DB::run('INSERT IGNORE INTO mb_notification_reads (notification_id, user_id, read_at) SELECT id, :u, NOW() FROM mb_notifications WHERE created_at < :d', ['u' => $u, 'd' => date('Y-m-d H:i:s', $real - 3 * 3600)]);
    }
    // the coming week is already scheduled
    for ($d = 1; $d <= 7; $d++) {
        $dayTs = $today0 + $d * 86400;
        foreach ($roster as $k => [$no, $b, $from, $to]) {
            if ((int)date('N', $dayTs) !== ($k % 7) + 1) {
                DB::insert('mb_shifts', ['employee_id' => $emp($no), 'business' => $b, 'branch_id' => 1, 'shift_date' => date('Y-m-d', $dayTs), 'start_time' => $from . ':00', 'end_time' => $to . ':00', 'created_by' => $uid('admin')]);
            }
        }
    }
    // purchase request waiting for approval, and one turned into a purchase order
    $as('invclerk');
    $pr = DB::insert('ops_purchase_requests', ['pr_no' => Seq::next('ops_pr'), 'business' => 'cf', 'site_id' => $site('CF-BAR'), 'vendor_id' => $vend['Dairy Fresh PH'],
        'needed_by' => date('Y-m-d', $real + 2 * 86400), 'purpose' => 'Weekend milk and cream', 'status' => 'submitted', 'est_total' => 0, 'requested_by' => $uid('invclerk')]);
    foreach ([['CF-MILK', 40], ['CF-OATMILK', 6], ['CF-CREAM', 2]] as [$c, $q]) {
        DB::insert('ops_purchase_request_lines', ['request_id' => $pr, 'item_id' => $item($c), 'qty' => $q, 'est_cost' => (float)DB::value('SELECT cost FROM items WHERE code = :c', ['c' => $c])]);
    }
    DB::run('UPDATE ops_purchase_requests SET est_total = (SELECT SUM(qty * est_cost) FROM ops_purchase_request_lines WHERE request_id = :r) WHERE id = :r2', ['r' => $pr, 'r2' => $pr]);
    // feedback over the month: ratings, compliments, complaints (some resolved) and suggestions
    $fb = [
        [3, 'cw', 'complaint', 'Water spots on the hood after the wash', 2, 'open', 1, null],
        [5, 'cf', 'suggestion', 'Please make oat milk the default for the Spanish latte', 5, 'resolved', 3, 'Added to the menu board as a free swap for members'],
        [8, 'pb', 'complaint', 'Court 4 lights flicker after 8 PM', 3, 'open', 2, null],
        [1, 'pb', 'compliment', 'Courts are always clean and the booking is quick', 5, 'resolved', 9, null],
        [11, 'cf', 'complaint', 'Delivery came 20 minutes late, drinks were watery', 2, 'resolved', 12, 'Apology call; P100 voucher given for the next order'],
        [6, 'cw', 'compliment', 'Interior detailing was excellent', 5, 'resolved', 15, null],
        [14, 'cw', 'complaint', 'Tire black splashed on the side panels', 3, 'resolved', 18, 'Rewashed the panels for free; attendants briefed'],
        [2, 'cf', 'rating', 'Quick service at the counter', 4, 'resolved', 21, null],
        [9, 'pb', 'suggestion', 'Sell grip tape at the front desk', 4, 'open', 6, null],
        [12, 'cf', 'rating', 'Caramel macchiato too sweet', 3, 'resolved', 25, 'Barista retrained on syrup pumps'],
    ];
    foreach ($fb as [$ci, $b, $k, $sub, $rate, $st, $daysAgo, $res]) {
        $fat = date('Y-m-d H:i:s', $real - $daysAgo * 86400 - mt_rand(2, 9) * 3600);
        DB::insert('mb_feedback', ['customer_id' => $cust[$ci], 'business' => $b, 'kind' => $k, 'rating' => $rate, 'subject' => $sub, 'status' => $st,
            'resolution' => $st === 'resolved' ? $res : null, 'resolved_by' => $st === 'resolved' && $res ? $uid($b . 'manager') : null,
            'resolved_at' => $st === 'resolved' && $res ? date('Y-m-d H:i:s', strtotime($fat) + 86400) : null, 'created_by' => $uid('cashier1'), 'created_at' => $fat]);
    }
    foreach ([['TL-TOWEL', 'Microfiber towels', 'cw', 120, 'Supply room shelves'], ['TL-BUFFER', 'Dual-action polisher', 'cw', 2, 'Detailing bay'], ['TL-PITCHER', 'Milk pitchers', 'cf', 6, 'Coffee bar'],
        ['TL-SQUEEGEE', 'Court squeegees', 'pb', 4, 'Court storage']] as [$c, $n, $b, $q, $loc]) {
        DB::insert('ops_tools', ['code' => $c, 'name' => $n, 'business' => $b, 'qty' => $q, 'qty_in_use' => (int)floor($q / 3), 'location' => $loc, 'unit_value' => 0]);
    }
    PB::expireMemberships();
    MB::setClock(null);
    PB::$allowPast = false;
}

/** Wastage recorded the way the Wastage page records it */
final class StockUseDemo
{
    public static function waste(string $business, array $lines, string $reason, string $note): void
    {
        StockUse::recordUsage($business, array_map(fn($l) => [(int)DB::value('SELECT id FROM items WHERE code = :c', ['c' => $l[0]]), $l[1], null], $lines), $reason, $note);
    }
}
