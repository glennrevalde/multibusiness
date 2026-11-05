<?php
declare(strict_types=1);

/**
 * Reports of the three businesses, the shared billing, customers, staff and stock. Every report keeps to the businesses
 * the user is assigned to (Staff Business Access). Sales are invoices dated on the service date; collections are
 * payments by the day received; receivables are open balances: three different things, never mixed.
 */

/** The business filter of a report, limited to what the user may see */
function mbr_biz(array $f, string $col, array &$p, string $tag = 'rb'): string
{
    $sql = MB::bizCond($col, $p, $tag . 'x');
    $b = (string)($f['biz'] ?? '');
    if ($b !== '' && MB::can($b)) {
        $sql .= " AND $col = :$tag";
        $p[$tag] = $b;
    }
    return $sql;
}

function mbr_bizfilter(): array
{
    return ['biz' => ['Business', fn() => MB::bizOptions(), 'All businesses']];
}

function mbr_dt(array $f): array
{
    return ['a' => $f['from'] . ' 00:00:00', 'b' => $f['to'] . ' 23:59:59'];
}

/** Rows grouped by a key with sums: $rows of arrays, $key column, $sum columns */
function mbr_sum(array $rows, array $cols): array
{
    $t = [];
    foreach ($cols as $c) {
        $t[$c] = 0.0;
        foreach ($rows as $r) {
            $t[$c] += (float)($r[$c] ?? 0);
        }
    }
    return $t;
}

// ====================================================================== pickleball

Report::define('pb_bookings', [
    'filters' => ['range'], 'default_dates' => 'this_month',
    'extra_filters' => ['status' => ['Status', fn() => ['live' => 'Booked or played', 'completed' => 'Completed', 'cancelled' => 'Cancelled', 'no_show' => 'No show'], 'Every status']],
    'run' => function (array $f): array {
        MB::requireBiz('pb');
        $p = mbr_dt($f);
        $w = 'r.starts_at BETWEEN :a AND :b';
        if (($f['status'] ?? '') === 'live') {
            $w .= " AND r.status IN ('confirmed','checked_in','in_progress','completed','pending_payment','held')";
        } elseif (($f['status'] ?? '') !== '') {
            $w .= ' AND r.status = :st';
            $p['st'] = $f['status'];
        }
        $rows = [];
        foreach (DB::all("SELECT r.*, c.name AS customer, ct.name AS court FROM pb_reservations r JOIN customers c ON c.id = r.customer_id JOIN pb_courts ct ON ct.id = r.court_id WHERE $w ORDER BY r.starts_at", $p) as $r) {
            $rows[] = ['ref' => $r['ref_no'], 'date' => substr($r['starts_at'], 0, 10), 'time' => MB::time($r['starts_at']) . ' - ' . MB::time($r['ends_at']), 'court' => $r['court'],
                'customer' => $r['customer'], 'channel' => ucfirst($r['channel']), 'hours' => (strtotime($r['ends_at']) - strtotime($r['starts_at'])) / 3600, 'status' => MB::statusText($r['status']),
                'total' => (float)$r['total'], '_links' => ['ref' => url('pb.reservations', ['a' => 'view', 'id' => $r['id']])]];
        }
        return ['columns' => [['key' => 'ref', 'label' => 'Booking'], ['key' => 'date', 'label' => 'Date', 'type' => 'date'], ['key' => 'time', 'label' => 'Time'], ['key' => 'court', 'label' => 'Court'],
            ['key' => 'customer', 'label' => 'Customer'], ['key' => 'channel', 'label' => 'Channel'], ['key' => 'hours', 'label' => 'Hours', 'type' => 'qty'], ['key' => 'status', 'label' => 'Status'],
            ['key' => 'total', 'label' => 'Amount', 'type' => 'money']],
            'rows' => $rows, 'totals' => ['ref' => 'TOTAL'] + mbr_sum($rows, ['hours', 'total'])];
    },
]);

Report::define('pb_cancellations', [
    'filters' => ['range'], 'default_dates' => 'this_month',
    'run' => function (array $f): array {
        MB::requireBiz('pb');
        $rows = [];
        foreach (DB::all("SELECT r.*, c.name AS customer, ct.name AS court, u.full_name AS by_name,
                                 (SELECT COALESCE(SUM(amount),0) FROM pb_reservation_charges WHERE reservation_id = r.id AND kind IN ('cancel_fee','no_show_fee') AND is_void = 0) AS fee
                            FROM pb_reservations r JOIN customers c ON c.id = r.customer_id JOIN pb_courts ct ON ct.id = r.court_id LEFT JOIN users u ON u.id = r.cancelled_by
                           WHERE r.status IN ('cancelled','no_show','expired') AND r.starts_at BETWEEN :a AND :b ORDER BY r.starts_at", mbr_dt($f)) as $r) {
            $rows[] = ['ref' => $r['ref_no'], 'date' => substr($r['starts_at'], 0, 10), 'court' => $r['court'], 'customer' => $r['customer'], 'status' => MB::statusText($r['status']),
                'reason' => $r['cancel_reason'] ?? '', 'notice' => $r['cancelled_at'] ? max(0, (strtotime($r['starts_at']) - strtotime($r['cancelled_at'])) / 3600) : null, 'fee' => (float)$r['fee'],
                'by' => $r['by_name'] ?? '', '_links' => ['ref' => url('pb.reservations', ['a' => 'view', 'id' => $r['id']])]];
        }
        return ['columns' => [['key' => 'ref', 'label' => 'Booking'], ['key' => 'date', 'label' => 'Date', 'type' => 'date'], ['key' => 'court', 'label' => 'Court'], ['key' => 'customer', 'label' => 'Customer'],
            ['key' => 'status', 'label' => 'Outcome'], ['key' => 'reason', 'label' => 'Reason'], ['key' => 'notice', 'label' => 'Hours of notice', 'type' => 'qty'], ['key' => 'fee', 'label' => 'Fee charged', 'type' => 'money'], ['key' => 'by', 'label' => 'By']],
            'rows' => $rows, 'totals' => ['ref' => 'TOTAL (' . count($rows) . ')', 'fee' => array_sum(array_column($rows, 'fee'))]];
    },
]);

Report::define('pb_utilization', [
    'filters' => ['range'], 'default_dates' => 'this_month',
    'run' => function (array $f): array {
        MB::requireBiz('pb');
        $days = max(1, (int)round((strtotime($f['to']) - strtotime($f['from'])) / 86400) + 1);
        $open = (strtotime('2000-01-01 ' . (DB::value('SELECT close_time FROM mb_branches ORDER BY id LIMIT 1') ?: '22:00:00')) - strtotime('2000-01-01 ' . (DB::value('SELECT open_time FROM mb_branches ORDER BY id LIMIT 1') ?: '06:00:00'))) / 3600;
        $rows = [];
        $chart = [];
        foreach (DB::all("SELECT ct.id, ct.code, ct.name, COUNT(r.id) AS n,
                                 COALESCE(SUM(TIMESTAMPDIFF(MINUTE, r.starts_at, r.ends_at)),0) / 60 AS hours, COALESCE(SUM(r.court_amount),0) AS amount
                            FROM pb_courts ct LEFT JOIN pb_reservations r ON r.court_id = ct.id AND r.status IN ('confirmed','checked_in','in_progress','completed') AND r.starts_at BETWEEN :a AND :b
                           WHERE ct.status <> 'inactive' GROUP BY ct.id, ct.code, ct.name ORDER BY ct.sort_order, ct.code", mbr_dt($f)) as $r) {
            $avail = $days * $open;
            $rows[] = ['court' => $r['code'] . ' ' . $r['name'], 'n' => (int)$r['n'], 'hours' => (float)$r['hours'], 'avail' => $avail, 'pct' => $avail > 0 ? (float)$r['hours'] / $avail * 100 : 0,
                'amount' => (float)$r['amount'], 'per_hour' => (float)$r['hours'] > 0 ? (float)$r['amount'] / (float)$r['hours'] : 0];
            $chart[$r['code']] = round($avail > 0 ? (float)$r['hours'] / $avail * 100 : 0, 1);
        }
        $t = mbr_sum($rows, ['n', 'hours', 'avail', 'amount']);
        return ['columns' => [['key' => 'court', 'label' => 'Court'], ['key' => 'n', 'label' => 'Bookings', 'type' => 'int'], ['key' => 'hours', 'label' => 'Hours booked', 'type' => 'qty'],
            ['key' => 'avail', 'label' => 'Hours open', 'type' => 'qty'], ['key' => 'pct', 'label' => 'Utilization', 'type' => 'pct'], ['key' => 'amount', 'label' => 'Court fees', 'type' => 'money'], ['key' => 'per_hour', 'label' => 'Per hour booked', 'type' => 'money']],
            'rows' => $rows, 'totals' => ['court' => 'TOTAL'] + $t + ['pct' => $t['avail'] > 0 ? $t['hours'] / $t['avail'] * 100 : 0, 'per_hour' => $t['hours'] > 0 ? $t['amount'] / $t['hours'] : 0],
            'chart' => ['bars' => $chart, 'bars_title' => 'Utilization % by court'], 'notes' => 'Hours open are the branch hours times the days in the period.'];
    },
]);

Report::define('pb_peak', [
    'filters' => ['range'], 'default_dates' => 'this_month',
    'run' => function (array $f): array {
        MB::requireBiz('pb');
        $grid = [];
        foreach (DB::all("SELECT s.slot_at FROM pb_court_slots s JOIN pb_reservations r ON r.id = s.reservation_id WHERE r.status IN ('confirmed','checked_in','in_progress','completed') AND s.slot_at BETWEEN :a AND :b", mbr_dt($f)) as $s) {
            $h = (int)date('G', strtotime($s['slot_at']));
            $d = (int)date('N', strtotime($s['slot_at']));
            $grid[$h][$d] = ($grid[$h][$d] ?? 0) + MB::settingNum('pb_slot_minutes') / 60;
        }
        ksort($grid);
        $rows = [];
        $bars = [];
        foreach ($grid as $h => $byDay) {
            $row = ['hour' => date('g A', mktime($h, 0, 0))];
            for ($d = 1; $d <= 7; $d++) {
                $row['d' . $d] = $byDay[$d] ?? 0;
            }
            $row['total'] = array_sum($byDay);
            $rows[] = $row;
            $bars[$row['hour']] = round($row['total'], 1);
        }
        $cols = [['key' => 'hour', 'label' => 'Hour']];
        foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $i => $n) {
            $cols[] = ['key' => 'd' . ($i + 1), 'label' => $n, 'type' => 'qty'];
        }
        $cols[] = ['key' => 'total', 'label' => 'Court hours', 'type' => 'qty'];
        return ['columns' => $cols, 'rows' => $rows, 'sortable' => false, 'chart' => ['bars' => $bars, 'bars_title' => 'Court hours booked by hour of day'],
            'notes' => 'Court hours booked in each hour, by day of the week.'];
    },
]);

/** Sales of a business from its invoice lines (net of VAT), grouped by income account / charge */
function mbr_sales(array $f, string $biz, callable $label): array
{
    MB::requireBiz($biz);
    $rows = [];
    foreach (DB::all("SELECT tl.description, tl.amount, tl.account_id, a.name AS account, i.invoice_date, i.source_type
                        FROM bl_invoices i JOIN transaction_lines tl ON tl.txn_id = i.txn_id AND tl.line_kind IN ('item','account','charge')
                        LEFT JOIN accounts a ON a.id = tl.account_id
                       WHERE i.business = :bz AND i.status <> 'void' AND i.invoice_date BETWEEN :a AND :b", ['bz' => $biz, 'a' => $f['from'], 'b' => $f['to']]) as $l) {
        $k = $label($l);
        $rows[$k]['name'] = $k;
        $rows[$k]['n'] = ($rows[$k]['n'] ?? 0) + 1;
        $rows[$k]['amount'] = ($rows[$k]['amount'] ?? 0) + (float)$l['amount'];
    }
    ksort($rows);
    $rows = array_values($rows);
    $tot = array_sum(array_column($rows, 'amount'));
    foreach ($rows as &$r) {
        $r['share'] = $tot > 0 ? $r['amount'] / $tot * 100 : 0;
    }
    unset($r);
    return ['columns' => [['key' => 'name', 'label' => 'Income'], ['key' => 'n', 'label' => 'Lines', 'type' => 'int'], ['key' => 'amount', 'label' => 'Sales before VAT', 'type' => 'money'], ['key' => 'share', 'label' => 'Share', 'type' => 'pct']],
        'rows' => $rows, 'totals' => ['name' => 'TOTAL', 'amount' => $tot, 'share' => 100], 'chart' => ['pie' => array_column($rows, 'amount', 'name'), 'pie_title' => 'Sales by income account'],
        'notes' => 'Invoices dated on the service date, net of VAT and discounts. Cancelled (void) invoices are not counted.'];
}

Report::define('pb_sales', ['filters' => ['range'], 'default_dates' => 'this_month', 'run' => fn(array $f) => mbr_sales($f, 'pb', fn($l) => $l['account'] ?? 'Other')]);

Report::define('pb_rentals', [
    'filters' => ['range'], 'default_dates' => 'this_month',
    'run' => function (array $f): array {
        MB::requireBiz('pb');
        $rows = [];
        foreach (DB::all("SELECT e.name, COUNT(r.id) AS n, COALESCE(SUM(r.qty),0) AS qty, COALESCE(SUM(r.fee),0) AS fee, COALESCE(SUM(r.damage_fee),0) AS dmg,
                                 SUM(r.status = 'damaged') AS damaged, SUM(r.status = 'lost') AS lost, SUM(r.status = 'out') AS still_out
                            FROM pb_equipment e LEFT JOIN pb_equipment_rentals r ON r.equipment_id = e.id AND r.out_at BETWEEN :a AND :b GROUP BY e.id, e.name ORDER BY fee DESC", mbr_dt($f)) as $r) {
            $rows[] = ['name' => $r['name'], 'n' => (int)$r['n'], 'qty' => (float)$r['qty'], 'fee' => (float)$r['fee'], 'dmg' => (float)$r['dmg'], 'damaged' => (int)$r['damaged'], 'lost' => (int)$r['lost'], 'out' => (int)$r['still_out']];
        }
        return ['columns' => [['key' => 'name', 'label' => 'Equipment'], ['key' => 'n', 'label' => 'Rentals', 'type' => 'int'], ['key' => 'qty', 'label' => 'Units', 'type' => 'qty'], ['key' => 'fee', 'label' => 'Rental fees', 'type' => 'money'],
            ['key' => 'dmg', 'label' => 'Damage / loss charged', 'type' => 'money'], ['key' => 'damaged', 'label' => 'Damaged', 'type' => 'int'], ['key' => 'lost', 'label' => 'Lost', 'type' => 'int'], ['key' => 'out', 'label' => 'Still out', 'type' => 'int']],
            'rows' => $rows, 'totals' => ['name' => 'TOTAL'] + mbr_sum($rows, ['n', 'qty', 'fee', 'dmg', 'damaged', 'lost', 'out'])];
    },
]);

Report::define('pb_membership', [
    'filters' => ['range'], 'default_dates' => 'this_month',
    'run' => function (array $f): array {
        MB::requireBiz('pb');
        $rows = [];
        foreach (DB::all("SELECT m.*, p.name AS plan, c.name AS customer,
                                 (SELECT COALESCE(SUM(u.hours),0) FROM pb_membership_usage u JOIN pb_reservations r ON r.id = u.reservation_id WHERE u.membership_id = m.id AND r.starts_at BETWEEN :a AND :b) AS used_period
                            FROM pb_memberships m JOIN pb_membership_plans p ON p.id = m.plan_id JOIN customers c ON c.id = m.customer_id
                           WHERE m.starts_on <= :b2 AND m.ends_on >= :a2 ORDER BY p.price DESC, c.name", mbr_dt($f) + ['a2' => $f['from'], 'b2' => $f['to']]) as $m) {
            $rows[] = ['member' => $m['member_no'], 'customer' => $m['customer'], 'plan' => $m['plan'], 'period' => fdate($m['starts_on']) . ' - ' . fdate($m['ends_on']), 'status' => MB::statusText($m['status']),
                'price' => (float)$m['price'], 'included' => (float)$m['hours_included'], 'used' => (float)$m['hours_used'], 'used_period' => (float)$m['used_period'],
                'left' => max(0, (float)$m['hours_included'] - (float)$m['hours_used'])];
        }
        return ['columns' => [['key' => 'member', 'label' => 'Member no.'], ['key' => 'customer', 'label' => 'Member'], ['key' => 'plan', 'label' => 'Plan'], ['key' => 'period', 'label' => 'Valid'], ['key' => 'status', 'label' => 'Status'],
            ['key' => 'price', 'label' => 'Price', 'type' => 'money'], ['key' => 'included', 'label' => 'Hours included', 'type' => 'qty'], ['key' => 'used', 'label' => 'Used to date', 'type' => 'qty'],
            ['key' => 'used_period', 'label' => 'Used in period', 'type' => 'qty'], ['key' => 'left', 'label' => 'Left', 'type' => 'qty']],
            'rows' => $rows, 'totals' => ['member' => 'TOTAL (' . count($rows) . ')'] + mbr_sum($rows, ['price', 'included', 'used', 'used_period', 'left'])];
    },
]);

/** Open invoices of one business or of all: the receivables report */
function mbr_open(array $f, ?string $only): array
{
    $p = ['d' => $f['asof'] ?? today()];
    $w = $only ? 'i.business = :ob' : mbr_biz($f, 'i.business', $p);
    if ($only) {
        MB::requireBiz($only);
        $p['ob'] = $only;
    }
    $rows = [];
    foreach (DB::all("SELECT i.*, c.name AS customer, c.mobile FROM bl_invoices i JOIN customers c ON c.id = i.customer_id WHERE $w AND i.status IN ('open','partial') AND i.invoice_date <= :d ORDER BY c.name, i.invoice_date", $p) as $i) {
        $age = (int)floor((strtotime($p['d']) - strtotime($i['due_date'] ?: $i['invoice_date'])) / 86400);
        $rows[] = ['customer' => $i['customer'], 'mobile' => $i['mobile'] ?? '', 'business' => MB::name($i['business']), 'invoice' => $i['invoice_no'], 'ref' => $i['source_ref'], 'date' => $i['invoice_date'],
            'total' => (float)$i['total'], 'paid' => (float)$i['paid'], 'balance' => (float)$i['balance'], 'age' => max(0, $age),
            '_links' => ['invoice' => Txn::url(['id' => (int)$i['txn_id'], 'txn_type' => 'invoice']), 'customer' => url('bill.checkout', ['customer' => $i['customer_id']])]];
    }
    return ['columns' => [['key' => 'customer', 'label' => 'Customer'], ['key' => 'mobile', 'label' => 'Mobile'], ['key' => 'business', 'label' => 'Business'], ['key' => 'invoice', 'label' => 'Invoice'],
        ['key' => 'ref', 'label' => 'For'], ['key' => 'date', 'label' => 'Date', 'type' => 'date'], ['key' => 'total', 'label' => 'Total', 'type' => 'money'], ['key' => 'paid', 'label' => 'Paid', 'type' => 'money'],
        ['key' => 'balance', 'label' => 'Balance', 'type' => 'money'], ['key' => 'age', 'label' => 'Days past due', 'type' => 'int']],
        'rows' => $rows, 'totals' => ['customer' => 'TOTAL'] + mbr_sum($rows, ['total', 'paid', 'balance'])];
}

Report::define('pb_unpaid', ['filters' => ['asof'], 'run' => fn(array $f) => mbr_open($f, 'pb')]);

// ====================================================================== carwash

Report::define('cw_daily', [
    'filters' => ['range'], 'default_dates' => 'this_month',
    'run' => function (array $f): array {
        MB::requireBiz('cw');
        $rows = [];
        foreach (DB::all("SELECT DATE(j.arrived_at) AS d, COUNT(*) AS n, SUM(j.status = 'released') AS done, SUM(j.status = 'cancelled') AS cancelled,
                                 SUM(CASE WHEN j.status <> 'cancelled' THEN j.total ELSE 0 END) AS amount, SUM(j.material_cost) AS cost,
                                 AVG(CASE WHEN j.completed_at IS NOT NULL THEN TIMESTAMPDIFF(MINUTE, j.arrived_at, j.completed_at) END) AS mins
                            FROM cw_jobs j WHERE j.arrived_at BETWEEN :a AND :b GROUP BY DATE(j.arrived_at) ORDER BY d", mbr_dt($f)) as $r) {
            $rows[] = ['date' => $r['d'], 'n' => (int)$r['n'], 'done' => (int)$r['done'], 'cancelled' => (int)$r['cancelled'], 'amount' => (float)$r['amount'], 'cost' => (float)$r['cost'],
                'margin' => (float)$r['amount'] / 1.12 - (float)$r['cost'], 'mins' => (float)$r['mins']];
        }
        return ['columns' => [['key' => 'date', 'label' => 'Day', 'type' => 'date'], ['key' => 'n', 'label' => 'Vehicles', 'type' => 'int'], ['key' => 'done', 'label' => 'Released', 'type' => 'int'],
            ['key' => 'cancelled', 'label' => 'Cancelled', 'type' => 'int'], ['key' => 'amount', 'label' => 'Billed (VAT incl.)', 'type' => 'money'], ['key' => 'cost', 'label' => 'Materials', 'type' => 'money', 'sensitive' => 'cost'],
            ['key' => 'margin', 'label' => 'Margin before VAT', 'type' => 'money', 'sensitive' => 'cost'], ['key' => 'mins', 'label' => 'Avg minutes on site', 'type' => 'qty']],
            'rows' => $rows, 'totals' => ['date' => 'TOTAL'] + mbr_sum($rows, ['n', 'done', 'cancelled', 'amount', 'cost', 'margin']),
            'chart' => ['bars' => array_column(array_map(fn($r) => ['k' => date('M j', strtotime($r['date'])), 'v' => $r['n']], $rows), 'v', 'k'), 'bars_title' => 'Vehicles per day']];
    },
]);

Report::define('cw_service_mix', [
    'filters' => ['range'], 'default_dates' => 'this_month',
    'run' => function (array $f): array {
        MB::requireBiz('cw');
        $rows = [];
        foreach (DB::all("SELECT s.name, k.name AS class_name, COUNT(*) AS n, SUM(s.price) AS amount FROM cw_job_services s JOIN cw_jobs j ON j.id = s.job_id JOIN cw_vehicle_classes k ON k.id = j.vehicle_class_id
                           WHERE s.is_void = 0 AND j.status <> 'cancelled' AND j.arrived_at BETWEEN :a AND :b GROUP BY s.name, k.name ORDER BY s.name, k.name", mbr_dt($f)) as $r) {
            $rows[] = ['service' => $r['name'], 'class' => $r['class_name'], 'n' => (int)$r['n'], 'amount' => (float)$r['amount'], 'avg' => (float)$r['amount'] / max(1, (int)$r['n'])];
        }
        $pie = [];
        foreach ($rows as $r) {
            $pie[$r['service']] = ($pie[$r['service']] ?? 0) + $r['n'];
        }
        return ['columns' => [['key' => 'service', 'label' => 'Service'], ['key' => 'class', 'label' => 'Vehicle class'], ['key' => 'n', 'label' => 'Times sold', 'type' => 'int'], ['key' => 'amount', 'label' => 'Amount', 'type' => 'money'],
            ['key' => 'avg', 'label' => 'Average price', 'type' => 'money']], 'rows' => $rows, 'totals' => ['service' => 'TOTAL'] + mbr_sum($rows, ['n', 'amount']),
            'chart' => ['pie' => $pie, 'pie_title' => 'Services sold']];
    },
]);

Report::define('cw_revenue', ['filters' => ['range'], 'default_dates' => 'this_month', 'run' => fn(array $f) => mbr_sales($f, 'cw', fn($l) => $l['account'] ?? 'Other')]);

Report::define('cw_job_profit', [
    'filters' => ['range'], 'default_dates' => 'this_month',
    'run' => function (array $f): array {
        MB::requireBiz('cw');
        $rows = [];
        foreach (DB::all("SELECT j.*, k.name AS class_name, (SELECT GROUP_CONCAT(name SEPARATOR ', ') FROM cw_job_services WHERE job_id = j.id AND is_void = 0) AS services,
                                 (SELECT COALESCE(SUM(m.std_qty * m.unit_cost),0) FROM cw_job_materials m WHERE m.job_id = j.id) AS std_cost
                            FROM cw_jobs j JOIN cw_vehicle_classes k ON k.id = j.vehicle_class_id WHERE j.status = 'released' AND j.arrived_at BETWEEN :a AND :b ORDER BY j.arrived_at", mbr_dt($f)) as $j) {
            $net = (float)$j['total'] / (MB::setting('vat_registered') === '1' ? 1.12 : 1);
            $rows[] = ['job' => $j['job_no'], 'date' => substr($j['arrived_at'], 0, 10), 'plate' => $j['plate_no'], 'class' => $j['class_name'], 'services' => $j['services'] ?? '',
                'net' => $net, 'std' => (float)$j['std_cost'], 'cost' => (float)$j['material_cost'], 'variance' => (float)$j['material_cost'] - (float)$j['std_cost'],
                'margin' => $net - (float)$j['material_cost'], 'pct' => $net > 0 ? ($net - (float)$j['material_cost']) / $net * 100 : 0,
                '_links' => ['job' => url('cw.jobs', ['a' => 'view', 'id' => $j['id']])]];
        }
        $t = mbr_sum($rows, ['net', 'std', 'cost', 'variance', 'margin']);
        return ['columns' => [['key' => 'job', 'label' => 'Job'], ['key' => 'date', 'label' => 'Date', 'type' => 'date'], ['key' => 'plate', 'label' => 'Plate'], ['key' => 'class', 'label' => 'Class'],
            ['key' => 'services', 'label' => 'Services'], ['key' => 'net', 'label' => 'Sales before VAT', 'type' => 'money'], ['key' => 'std', 'label' => 'Standard materials', 'type' => 'money', 'sensitive' => 'cost'],
            ['key' => 'cost', 'label' => 'Actual materials', 'type' => 'money', 'sensitive' => 'cost'], ['key' => 'variance', 'label' => 'Over standard', 'type' => 'money', 'sensitive' => 'cost'],
            ['key' => 'margin', 'label' => 'Margin', 'type' => 'money', 'sensitive' => 'cost'], ['key' => 'pct', 'label' => 'Margin %', 'type' => 'pct', 'sensitive' => 'cost']],
            'rows' => $rows, 'totals' => ['job' => 'TOTAL'] + $t + ['pct' => $t['net'] > 0 ? $t['margin'] / $t['net'] * 100 : 0],
            'notes' => 'Material cost is the actual use posted to stock at average cost. Labor is not allocated per job.'];
    },
]);

Report::define('cw_staff', [
    'filters' => ['range'], 'default_dates' => 'this_month',
    'run' => function (array $f): array {
        MB::requireBiz('cw');
        $rows = [];
        foreach (DB::all("SELECT e.full_name, e.commission_pct, COUNT(DISTINCT st.job_id) AS jobs, COALESCE(SUM(j.total / (SELECT COUNT(*) FROM cw_job_staff x WHERE x.job_id = j.id)),0) AS share,
                                 AVG(TIMESTAMPDIFF(MINUTE, j.started_at, j.wash_done_at)) AS mins, SUM(j.rework_count) AS rework
                            FROM cw_job_staff st JOIN cw_jobs j ON j.id = st.job_id JOIN mb_employees e ON e.id = st.employee_id
                           WHERE j.status = 'released' AND j.arrived_at BETWEEN :a AND :b GROUP BY e.id, e.full_name, e.commission_pct ORDER BY jobs DESC", mbr_dt($f)) as $r) {
            $rows[] = ['name' => $r['full_name'], 'jobs' => (int)$r['jobs'], 'share' => (float)$r['share'], 'mins' => (float)$r['mins'], 'rework' => (int)$r['rework'],
                'pct' => (float)$r['commission_pct'], 'commission' => (float)$r['share'] / 1.12 * (float)$r['commission_pct'] / 100];
        }
        return ['columns' => [['key' => 'name', 'label' => 'Attendant'], ['key' => 'jobs', 'label' => 'Jobs', 'type' => 'int'], ['key' => 'share', 'label' => 'Share of sales', 'type' => 'money'],
            ['key' => 'mins', 'label' => 'Avg wash minutes', 'type' => 'qty'], ['key' => 'rework', 'label' => 'Reworks', 'type' => 'int'], ['key' => 'pct', 'label' => 'Commission %', 'type' => 'pct'],
            ['key' => 'commission', 'label' => 'Commission', 'type' => 'money']], 'rows' => $rows, 'totals' => ['name' => 'TOTAL'] + mbr_sum($rows, ['jobs', 'share', 'rework', 'commission']),
            'notes' => 'A job worked by two attendants counts for both; its amount is shared equally. Commission is on the share before VAT.'];
    },
]);

Report::define('cw_durations', [
    'filters' => ['range'], 'default_dates' => 'this_month',
    'run' => function (array $f): array {
        MB::requireBiz('cw');
        $rows = [];
        foreach (DB::all("SELECT s.name, COUNT(*) AS n, AVG(s.est_minutes) AS est, AVG(TIMESTAMPDIFF(MINUTE, j.arrived_at, j.started_at)) AS wait,
                                 AVG(TIMESTAMPDIFF(MINUTE, j.started_at, j.wash_done_at) - j.paused_seconds / 60) AS work, AVG(TIMESTAMPDIFF(MINUTE, j.arrived_at, j.released_at)) AS total
                            FROM cw_jobs j JOIN cw_job_services s ON s.job_id = j.id AND s.is_void = 0 AND s.is_extra = 0
                           WHERE j.status = 'released' AND j.arrived_at BETWEEN :a AND :b AND s.id = (SELECT MIN(id) FROM cw_job_services WHERE job_id = j.id AND is_void = 0)
                           GROUP BY s.name ORDER BY n DESC", mbr_dt($f)) as $r) {
            $rows[] = ['service' => $r['name'], 'n' => (int)$r['n'], 'est' => (float)$r['est'], 'wait' => (float)$r['wait'], 'work' => (float)$r['work'], 'over' => (float)$r['work'] - (float)$r['est'], 'total' => (float)$r['total']];
        }
        return ['columns' => [['key' => 'service', 'label' => 'Main service'], ['key' => 'n', 'label' => 'Jobs', 'type' => 'int'], ['key' => 'est', 'label' => 'Planned min', 'type' => 'qty'],
            ['key' => 'wait', 'label' => 'Waited min', 'type' => 'qty'], ['key' => 'work', 'label' => 'Worked min', 'type' => 'qty'], ['key' => 'over', 'label' => 'Over plan', 'type' => 'qty'],
            ['key' => 'total', 'label' => 'Arrival to release', 'type' => 'qty']], 'rows' => $rows, 'notes' => 'Averages per job, in minutes; worked time excludes pauses.'];
    },
]);

Report::define('cw_bay_util', [
    'filters' => ['range'], 'default_dates' => 'this_month',
    'run' => function (array $f): array {
        MB::requireBiz('cw');
        $days = max(1, (int)round((strtotime($f['to']) - strtotime($f['from'])) / 86400) + 1);
        $open = (strtotime('2000-01-01 ' . (DB::value('SELECT close_time FROM mb_branches ORDER BY id LIMIT 1') ?: '20:00:00')) - strtotime('2000-01-01 ' . (DB::value('SELECT open_time FROM mb_branches ORDER BY id LIMIT 1') ?: '07:00:00'))) / 60;
        $rows = [];
        foreach (DB::all("SELECT b.code, b.name, b.bay_type, COUNT(j.id) AS n, COALESCE(SUM(TIMESTAMPDIFF(MINUTE, j.started_at, COALESCE(j.qc_at, j.wash_done_at, j.completed_at))),0) AS mins
                            FROM cw_bays b LEFT JOIN cw_jobs j ON j.bay_id = b.id AND j.started_at BETWEEN :a AND :b AND j.status IN ('released','completed')
                           GROUP BY b.id, b.code, b.name, b.bay_type ORDER BY b.sort_order", mbr_dt($f)) as $r) {
            $rows[] = ['bay' => $r['code'] . ' ' . $r['name'], 'type' => ucfirst($r['bay_type']), 'n' => (int)$r['n'], 'hours' => (float)$r['mins'] / 60, 'pct' => (float)$r['mins'] / ($days * $open) * 100];
        }
        return ['columns' => [['key' => 'bay', 'label' => 'Bay'], ['key' => 'type', 'label' => 'Kind'], ['key' => 'n', 'label' => 'Jobs', 'type' => 'int'], ['key' => 'hours', 'label' => 'Hours in use', 'type' => 'qty'],
            ['key' => 'pct', 'label' => 'Utilization', 'type' => 'pct']], 'rows' => $rows, 'chart' => ['bars' => array_column($rows, 'pct', 'bay'), 'bars_title' => 'Bay utilization %']];
    },
]);

Report::define('cw_pending', [
    'filters' => [],
    'run' => function (array $f): array {
        MB::requireBiz('cw');
        $rows = [];
        foreach (DB::all("SELECT j.*, c.name AS customer, b.name AS bay, i.balance, i.status AS pay FROM cw_jobs j JOIN customers c ON c.id = j.customer_id LEFT JOIN cw_bays b ON b.id = j.bay_id
                            LEFT JOIN bl_invoices i ON i.source_type = 'cw_job' AND i.source_id = j.id
                           WHERE j.status NOT IN ('released','cancelled') ORDER BY j.arrived_at") as $j) {
            $rows[] = ['job' => $j['job_no'], 'queue' => $j['queue_no'], 'plate' => $j['plate_no'], 'customer' => $j['customer'], 'status' => MB::statusText($j['status']), 'bay' => $j['bay'] ?? '',
                'since' => (int)floor((MB::ts() - strtotime($j['arrived_at'])) / 60), 'balance' => (float)($j['balance'] ?? $j['total']), '_links' => ['job' => url('cw.jobs', ['a' => 'view', 'id' => $j['id']])]];
        }
        return ['columns' => [['key' => 'job', 'label' => 'Job'], ['key' => 'queue', 'label' => 'Queue'], ['key' => 'plate', 'label' => 'Plate'], ['key' => 'customer', 'label' => 'Customer'], ['key' => 'status', 'label' => 'Status'],
            ['key' => 'bay', 'label' => 'Bay'], ['key' => 'since', 'label' => 'Minutes since arrival', 'type' => 'int'], ['key' => 'balance', 'label' => 'Unpaid', 'type' => 'money']],
            'rows' => $rows, 'totals' => ['job' => 'TOTAL (' . count($rows) . ')', 'balance' => array_sum(array_column($rows, 'balance'))]];
    },
]);

// ====================================================================== coffee shop

Report::define('cf_sales', [
    'filters' => ['range'], 'default_dates' => 'this_month',
    'extra_filters' => ['by' => ['Group by', fn() => ['day' => 'Day', 'hour' => 'Hour of day', 'type' => 'Order type', 'source' => 'Channel'], null]],
    'run' => function (array $f): array {
        MB::requireBiz('cf');
        $by = $f['by'] ?: 'day';
        $expr = ['day' => 'DATE(o.created_at)', 'hour' => 'HOUR(o.created_at)', 'type' => 'o.order_type', 'source' => 'o.source'][$by] ?? 'DATE(o.created_at)';
        $rows = [];
        foreach (DB::all("SELECT $expr AS k, COUNT(*) AS n, SUM(o.subtotal) AS gross, SUM(o.discount) AS disc, SUM(o.delivery_fee) AS fee, SUM(o.total) AS total
                            FROM cf_orders o WHERE o.status NOT IN ('cancelled','parked') AND o.created_at BETWEEN :a AND :b GROUP BY k ORDER BY k", mbr_dt($f)) as $r) {
            $label = match ($by) { 'hour' => date('g A', mktime((int)$r['k'], 0, 0)), 'type' => CF::ORDER_TYPES[$r['k']] ?? $r['k'], 'source' => ucfirst((string)$r['k']), default => $r['k'] };
            $rows[] = ['k' => $label, 'n' => (int)$r['n'], 'gross' => (float)$r['gross'], 'disc' => (float)$r['disc'], 'fee' => (float)$r['fee'], 'total' => (float)$r['total'], 'avg' => (float)$r['total'] / max(1, (int)$r['n'])];
        }
        $t = mbr_sum($rows, ['n', 'gross', 'disc', 'fee', 'total']);
        return ['columns' => [['key' => 'k', 'label' => ['day' => 'Day', 'hour' => 'Hour', 'type' => 'Order type', 'source' => 'Channel'][$by] ?? 'Day', 'type' => $by === 'day' ? 'date' : 'text'],
            ['key' => 'n', 'label' => 'Orders', 'type' => 'int'], ['key' => 'gross', 'label' => 'Items', 'type' => 'money'], ['key' => 'disc', 'label' => 'Discounts', 'type' => 'money'],
            ['key' => 'fee', 'label' => 'Delivery fees', 'type' => 'money'], ['key' => 'total', 'label' => 'Total (VAT incl.)', 'type' => 'money'], ['key' => 'avg', 'label' => 'Average order', 'type' => 'money']],
            'rows' => $rows, 'totals' => ['k' => 'TOTAL'] + $t + ['avg' => $t['total'] / max(1, $t['n'])],
            'chart' => ['bars' => array_column($rows, 'total', 'k'), 'bars_title' => 'Sales']];
    },
]);

Report::define('cf_products', [
    'filters' => ['range'], 'default_dates' => 'this_month',
    'run' => function (array $f): array {
        MB::requireBiz('cf');
        $rows = [];
        foreach (DB::all("SELECT it.name, c.name AS cat, SUM(it.qty) AS qty, SUM(it.amount) AS amount, SUM(CASE WHEN it.consumed = 1 THEN it.recipe_cost ELSE 0 END) AS cost
                            FROM cf_order_items it JOIN cf_orders o ON o.id = it.order_id LEFT JOIN cf_categories c ON c.id = it.category_id
                           WHERE it.status <> 'cancelled' AND o.status NOT IN ('cancelled','parked') AND o.created_at BETWEEN :a AND :b GROUP BY it.name, c.name ORDER BY amount DESC", mbr_dt($f)) as $r) {
            $net = (float)$r['amount'] / 1.12;
            $rows[] = ['name' => $r['name'], 'cat' => $r['cat'] ?? '', 'qty' => (float)$r['qty'], 'amount' => (float)$r['amount'], 'cost' => (float)$r['cost'], 'pct' => $net > 0 ? (float)$r['cost'] / $net * 100 : 0];
        }
        return ['columns' => [['key' => 'name', 'label' => 'Item'], ['key' => 'cat', 'label' => 'Category'], ['key' => 'qty', 'label' => 'Sold', 'type' => 'qty'], ['key' => 'amount', 'label' => 'Sales (VAT incl.)', 'type' => 'money'],
            ['key' => 'cost', 'label' => 'Recipe cost', 'type' => 'money', 'sensitive' => 'cost'], ['key' => 'pct', 'label' => 'Food cost %', 'type' => 'pct', 'sensitive' => 'cost']],
            'rows' => $rows, 'totals' => ['name' => 'TOTAL'] + mbr_sum($rows, ['qty', 'amount', 'cost']), 'chart' => ['bars' => array_slice(array_column($rows, 'qty', 'name'), 0, 10), 'bars_title' => 'Best sellers (cups and pieces)']];
    },
]);

Report::define('cf_discounts', [
    'filters' => ['range'], 'default_dates' => 'this_month',
    'run' => function (array $f): array {
        MB::requireBiz('cf');
        $rows = [];
        foreach (DB::all("SELECT COALESCE(p.name, o.promo_note, 'Manual discount') AS name, p.code, COUNT(*) AS n, SUM(o.discount) AS disc, SUM(o.total) AS total
                            FROM cf_orders o LEFT JOIN cf_promotions p ON p.id = o.promo_id WHERE o.discount > 0 AND o.status NOT IN ('cancelled','parked') AND o.created_at BETWEEN :a AND :b
                           GROUP BY name, p.code ORDER BY disc DESC", mbr_dt($f)) as $r) {
            $rows[] = ['name' => $r['name'], 'code' => $r['code'] ?? '', 'n' => (int)$r['n'], 'disc' => (float)$r['disc'], 'total' => (float)$r['total']];
        }
        return ['columns' => [['key' => 'name', 'label' => 'Promotion or reason'], ['key' => 'code', 'label' => 'Code'], ['key' => 'n', 'label' => 'Orders', 'type' => 'int'],
            ['key' => 'disc', 'label' => 'Discount given', 'type' => 'money'], ['key' => 'total', 'label' => 'Orders total after discount', 'type' => 'money']],
            'rows' => $rows, 'totals' => ['name' => 'TOTAL'] + mbr_sum($rows, ['n', 'disc', 'total'])];
    },
]);

/** Materials used by a business from its stock postings, by material */
function mbr_materials(array $f, array $bizs): array
{
    [$in, $p] = DB::in('mbz', $bizs);
    $rows = [];
    foreach (DB::all("SELECT i.name, i.unit, b.code AS biz, SUM(-tl.qty) AS qty, SUM(-tl.cost_amount) AS cost,
                             SUM(CASE WHEN m.purpose = 'wastage' THEN -tl.cost_amount ELSE 0 END) AS waste
                        FROM mb_postings m JOIN transaction_lines tl ON tl.txn_id = m.txn_id AND tl.item_id IS NOT NULL JOIN items i ON i.id = tl.item_id
                        JOIN transactions t ON t.id = m.txn_id AND t.is_voided = 0
                        JOIN mb_businesses b ON b.class_id = t.class_id
                       WHERE b.code IN $in AND t.txn_date BETWEEN :a AND :b GROUP BY i.name, i.unit, b.code ORDER BY cost DESC", $p + ['a' => $f['from'], 'b' => $f['to']]) as $r) {
        $rows[] = ['name' => $r['name'], 'biz' => MB::name($r['biz']), 'qty' => (float)$r['qty'], 'unit' => $r['unit'], 'cost' => (float)$r['cost'], 'waste' => (float)$r['waste']];
    }
    return ['columns' => [['key' => 'name', 'label' => 'Material'], ['key' => 'biz', 'label' => 'Business'], ['key' => 'qty', 'label' => 'Used', 'type' => 'qty'], ['key' => 'unit', 'label' => 'Unit'],
        ['key' => 'cost', 'label' => 'Cost', 'type' => 'money', 'sensitive' => 'cost'], ['key' => 'waste', 'label' => 'Of which wastage', 'type' => 'money', 'sensitive' => 'cost']],
        'rows' => $rows, 'totals' => ['name' => 'TOTAL'] + mbr_sum($rows, ['cost', 'waste']), 'notes' => 'Stock taken out by jobs, recipes and wastage, at average cost (inventory adjustments in the books).'];
}

Report::define('cf_ingredients', ['filters' => ['range'], 'default_dates' => 'this_month', 'run' => function (array $f) {
    MB::requireBiz('cf');
    return mbr_materials($f, ['cf']);
}]);

Report::define('cf_delivery', [
    'filters' => ['range'], 'default_dates' => 'this_month',
    'run' => function (array $f): array {
        MB::requireBiz('cf');
        $rows = [];
        foreach (DB::all("SELECT COALESCE(e.full_name, d.third_party, 'Not assigned') AS rider, COUNT(*) AS n, SUM(d.status = 'delivered') AS ok, SUM(d.status = 'failed') AS failed,
                                 AVG(CASE WHEN d.delivered_at IS NOT NULL THEN TIMESTAMPDIFF(MINUTE, o.created_at, d.delivered_at) END) AS mins, SUM(o.delivery_fee) AS fees,
                                 SUM(d.cod_collected) AS cod, SUM(CASE WHEN d.remittance_id IS NULL THEN d.cod_collected ELSE 0 END) AS unremitted
                            FROM cf_deliveries d JOIN cf_orders o ON o.id = d.order_id LEFT JOIN mb_employees e ON e.id = d.rider_id
                           WHERE o.created_at BETWEEN :a AND :b GROUP BY rider ORDER BY n DESC", mbr_dt($f)) as $r) {
            $rows[] = ['rider' => $r['rider'], 'n' => (int)$r['n'], 'ok' => (int)$r['ok'], 'failed' => (int)$r['failed'], 'mins' => (float)$r['mins'], 'fees' => (float)$r['fees'], 'cod' => (float)$r['cod'], 'unremitted' => (float)$r['unremitted']];
        }
        return ['columns' => [['key' => 'rider', 'label' => 'Rider'], ['key' => 'n', 'label' => 'Deliveries', 'type' => 'int'], ['key' => 'ok', 'label' => 'Delivered', 'type' => 'int'], ['key' => 'failed', 'label' => 'Failed', 'type' => 'int'],
            ['key' => 'mins', 'label' => 'Avg minutes order to door', 'type' => 'qty'], ['key' => 'fees', 'label' => 'Delivery fees', 'type' => 'money'], ['key' => 'cod', 'label' => 'COD collected', 'type' => 'money'],
            ['key' => 'unremitted', 'label' => 'COD not remitted', 'type' => 'money']], 'rows' => $rows, 'totals' => ['rider' => 'TOTAL'] + mbr_sum($rows, ['n', 'ok', 'failed', 'fees', 'cod', 'unremitted'])];
    },
]);

Report::define('cf_returning', [
    'filters' => ['range'], 'default_dates' => 'this_month',
    'run' => function (array $f): array {
        MB::requireBiz('cf');
        $walk = MB::walkInId();
        $rows = [];
        foreach (DB::all("SELECT c.id, c.name, COUNT(*) AS n, SUM(o.total) AS total, MIN(o.created_at) AS first_at, MAX(o.created_at) AS last_at,
                                 (SELECT MIN(created_at) FROM cf_orders WHERE customer_id = c.id AND status NOT IN ('cancelled','parked')) AS ever
                            FROM cf_orders o JOIN customers c ON c.id = o.customer_id WHERE o.customer_id <> :w AND o.status NOT IN ('cancelled','parked') AND o.created_at BETWEEN :a AND :b
                           GROUP BY c.id, c.name ORDER BY n DESC, total DESC", mbr_dt($f) + ['w' => $walk]) as $r) {
            $rows[] = ['name' => $r['name'], 'kind' => $r['ever'] < $f['from'] . ' 00:00:00' ? 'Returning' : 'New', 'n' => (int)$r['n'], 'total' => (float)$r['total'], 'avg' => (float)$r['total'] / max(1, (int)$r['n']),
                'last' => substr($r['last_at'], 0, 10), '_links' => ['name' => url('crm.customers', ['a' => 'view', 'id' => $r['id']])]];
        }
        $ret = count(array_filter($rows, fn($r) => $r['kind'] === 'Returning'));
        return ['columns' => [['key' => 'name', 'label' => 'Customer'], ['key' => 'kind', 'label' => 'New or returning'], ['key' => 'n', 'label' => 'Orders', 'type' => 'int'], ['key' => 'total', 'label' => 'Spent', 'type' => 'money'],
            ['key' => 'avg', 'label' => 'Average order', 'type' => 'money'], ['key' => 'last', 'label' => 'Last order', 'type' => 'date']], 'rows' => $rows,
            'totals' => ['name' => 'TOTAL', 'kind' => $ret . ' returning, ' . (count($rows) - $ret) . ' new'] + mbr_sum($rows, ['n', 'total']), 'chart' => ['pie' => ['Returning' => $ret, 'New' => count($rows) - $ret], 'pie_title' => 'Named customers'],
            'notes' => 'Orders under the shared walk-in profile are not counted.'];
    },
]);

// ====================================================================== billing

Report::define('bl_collections', [
    'filters' => ['range'], 'default_dates' => 'today', 'extra_filters' => mbr_bizfilter(),
    'run' => function (array $f): array {
        $p = mbr_dt($f);
        $w = mbr_biz($f, 'i.business', $p);
        $grid = [];
        foreach (DB::all("SELECT pm.name AS method, i.business, SUM(a.amount) AS amt FROM bl_allocations a JOIN bl_tenders t ON t.id = a.tender_id JOIN bl_receipts r ON r.id = t.receipt_id
                            JOIN bl_invoices i ON i.id = a.invoice_id JOIN payment_methods pm ON pm.id = t.payment_method_id
                           WHERE t.status = 'posted' AND r.status <> 'void' AND r.created_at BETWEEN :a AND :b AND $w GROUP BY pm.name, i.business", $p) as $r) {
            $grid[$r['method']][$r['business']] = (float)$r['amt'];
        }
        $bizs = array_values(array_filter(array_keys(MB::businesses()), fn($b) => MB::can($b) && (!($f['biz'] ?? '') || $f['biz'] === $b)));
        $rows = [];
        foreach ($grid as $m => $by) {
            $row = ['method' => $m];
            foreach ($bizs as $b) {
                $row[$b] = $by[$b] ?? 0;
            }
            $row['total'] = array_sum($by);
            $rows[] = $row;
        }
        $cols = [['key' => 'method', 'label' => 'Payment method']];
        foreach ($bizs as $b) {
            $cols[] = ['key' => $b, 'label' => MB::name($b), 'type' => 'money'];
        }
        $cols[] = ['key' => 'total', 'label' => 'Total', 'type' => 'money'];
        return ['columns' => $cols, 'rows' => $rows, 'totals' => ['method' => 'TOTAL'] + mbr_sum($rows, array_merge($bizs, ['total'])),
            'chart' => ['pie' => array_column($rows, 'total', 'method'), 'pie_title' => 'Collections by method'],
            'notes' => 'Money received and posted in the period, by the day it was received, split by the business of the invoices it paid. Payments waiting for verification are not counted.'];
    },
]);

Report::define('bl_consolidated', [
    'filters' => ['range'], 'default_dates' => 'this_month',
    'run' => function (array $f): array {
        $rows = [];
        $chart = [];
        foreach (MB::businesses() as $b => $biz) {
            if (!MB::can($b)) {
                continue;
            }
            $sales = DB::row("SELECT COUNT(*) AS n, COALESCE(SUM(total),0) AS total, COALESCE(SUM(tax),0) AS tax, COALESCE(SUM(discount),0) AS disc FROM bl_invoices WHERE business = :b AND status <> 'void' AND invoice_date BETWEEN :a AND :c",
                ['b' => $b, 'a' => $f['from'], 'c' => $f['to']]);
            $coll = (float)DB::value("SELECT COALESCE(SUM(a.amount),0) FROM bl_allocations a JOIN bl_tenders t ON t.id = a.tender_id JOIN bl_receipts r ON r.id = t.receipt_id JOIN bl_invoices i ON i.id = a.invoice_id
                                      WHERE i.business = :b AND t.status = 'posted' AND r.status <> 'void' AND r.created_at BETWEEN :a AND :c", ['b' => $b, 'a' => $f['from'] . ' 00:00:00', 'c' => $f['to'] . ' 23:59:59']);
            $open = (float)DB::value("SELECT COALESCE(SUM(balance),0) FROM bl_invoices WHERE business = :b AND status IN ('open','partial') AND invoice_date <= :c", ['b' => $b, 'c' => $f['to']]);
            $cost = (float)DB::value("SELECT COALESCE(SUM(-tl.cost_amount),0) FROM mb_postings m JOIN transactions t ON t.id = m.txn_id AND t.is_voided = 0 JOIN transaction_lines tl ON tl.txn_id = t.id AND tl.item_id IS NOT NULL
                                      WHERE t.class_id = :c AND t.txn_date BETWEEN :a AND :d", ['c' => $biz['class_id'], 'a' => $f['from'], 'd' => $f['to']]);
            $net = (float)$sales['total'] - (float)$sales['tax'];
            $rows[] = ['biz' => $biz['name'], 'n' => (int)$sales['n'], 'gross' => (float)$sales['total'], 'net' => $net, 'coll' => $coll, 'open' => $open, 'cost' => $cost, 'margin' => $net - $cost,
                '_links' => ['biz' => url('rpt.income_statement_class', ['dates' => 'custom', 'from' => $f['from'], 'to' => $f['to']])]];
            $chart[$biz['name']] = round($net, 2);
        }
        return ['columns' => [['key' => 'biz', 'label' => 'Business'], ['key' => 'n', 'label' => 'Invoices', 'type' => 'int'], ['key' => 'gross', 'label' => 'Sales (VAT incl.)', 'type' => 'money'],
            ['key' => 'net', 'label' => 'Sales before VAT', 'type' => 'money'], ['key' => 'coll', 'label' => 'Collected in period', 'type' => 'money'], ['key' => 'open', 'label' => 'Receivable at end', 'type' => 'money'],
            ['key' => 'cost', 'label' => 'Materials used', 'type' => 'money', 'sensitive' => 'cost'], ['key' => 'margin', 'label' => 'Gross margin', 'type' => 'money', 'sensitive' => 'cost']],
            'rows' => $rows, 'totals' => ['biz' => 'ALL BUSINESSES'] + mbr_sum($rows, ['n', 'gross', 'net', 'coll', 'open', 'cost', 'margin']),
            'chart' => ['bars' => $chart, 'bars_title' => 'Sales before VAT by business'],
            'notes' => 'Sales are invoices by service date; collections are payments by the day received (they may pay earlier sales); receivables are what is still owed. The full profit and loss of each business is the Income Statement by Class.'];
    },
]);

Report::define('bl_receivables', ['filters' => ['asof'], 'extra_filters' => mbr_bizfilter(), 'run' => fn(array $f) => mbr_open($f, null)]);

Report::define('bl_sessions', [
    'filters' => ['range'], 'default_dates' => 'this_month',
    'run' => function (array $f): array {
        $rows = [];
        foreach (DB::all("SELECT s.*, u.full_name FROM bl_sessions s JOIN users u ON u.id = s.cashier_id WHERE s.opened_at BETWEEN :a AND :b ORDER BY s.opened_at", mbr_dt($f)) as $s) {
            $sum = Billing::sessionSummary((int)$s['id']);
            $rows[] = ['no' => $s['session_no'], 'date' => substr($s['opened_at'], 0, 10), 'cashier' => $s['full_name'], 'status' => MB::statusText($s['status']), 'float' => (float)$s['opening_float'],
                'cash' => $sum['cash_sales'], 'other' => $sum['total'] - $sum['cash_sales'], 'refunds' => $sum['cash_refunds'], 'expected' => $s['status'] === 'open' ? $sum['expected_cash'] : (float)$s['expected_cash'],
                'counted' => $s['status'] === 'open' ? null : (float)$s['counted_cash'], 'os' => $s['status'] === 'open' ? null : (float)$s['over_short'],
                '_links' => ['no' => url('bill.sessions', ['a' => 'view', 'id' => $s['id']])]];
        }
        return ['columns' => [['key' => 'no', 'label' => 'Session'], ['key' => 'date', 'label' => 'Date', 'type' => 'date'], ['key' => 'cashier', 'label' => 'Cashier'], ['key' => 'status', 'label' => 'Status'],
            ['key' => 'float', 'label' => 'Opening cash', 'type' => 'money'], ['key' => 'cash', 'label' => 'Cash payments', 'type' => 'money'], ['key' => 'other', 'label' => 'Other methods', 'type' => 'money'],
            ['key' => 'refunds', 'label' => 'Cash refunds', 'type' => 'money'], ['key' => 'expected', 'label' => 'Expected cash', 'type' => 'money'], ['key' => 'counted', 'label' => 'Counted', 'type' => 'money'],
            ['key' => 'os', 'label' => 'Over / short', 'type' => 'money']], 'rows' => $rows, 'totals' => ['no' => 'TOTAL'] + mbr_sum($rows, ['cash', 'other', 'refunds', 'os'])];
    },
]);

// ====================================================================== customers, staff, stock

Report::define('crm_activity', [
    'filters' => ['range'], 'default_dates' => 'this_month',
    'run' => function (array $f): array {
        $allowed = MB::allowed();
        $rows = [];
        $p = ['a' => $f['from'], 'b' => $f['to'], 'w' => MB::walkInId()];
        foreach (DB::all("SELECT c.id, c.name, i.business, COUNT(*) AS n, SUM(i.total) AS total FROM bl_invoices i JOIN customers c ON c.id = i.customer_id
                           WHERE i.status <> 'void' AND i.invoice_date BETWEEN :a AND :b AND i.customer_id <> :w GROUP BY c.id, c.name, i.business", $p) as $r) {
            if (!in_array($r['business'], $allowed, true)) {
                continue;
            }
            $rows[$r['id']]['name'] = $r['name'];
            $rows[$r['id']]['_links'] = ['name' => url('crm.customers', ['a' => 'view', 'id' => $r['id']])];
            $rows[$r['id']][$r['business']] = (float)$r['total'];
            $rows[$r['id']]['visits'] = ($rows[$r['id']]['visits'] ?? 0) + (int)$r['n'];
        }
        foreach ($rows as &$r) {
            $r['uses'] = count(array_filter(['pb', 'cw', 'cf'], fn($b) => !empty($r[$b])));
            $r['total'] = ($r['pb'] ?? 0) + ($r['cw'] ?? 0) + ($r['cf'] ?? 0);
        }
        unset($r);
        usort($rows, fn($a, $b) => [$b['uses'], $b['total']] <=> [$a['uses'], $a['total']]);
        $cols = [['key' => 'name', 'label' => 'Customer'], ['key' => 'uses', 'label' => 'Businesses used', 'type' => 'int'], ['key' => 'visits', 'label' => 'Invoices', 'type' => 'int']];
        foreach ($allowed as $b) {
            $cols[] = ['key' => $b, 'label' => MB::name($b), 'type' => 'money'];
        }
        $cols[] = ['key' => 'total', 'label' => 'Total', 'type' => 'money'];
        $multi = count(array_filter($rows, fn($r) => $r['uses'] > 1));
        return ['columns' => $cols, 'rows' => array_values($rows), 'totals' => ['name' => 'TOTAL (' . count($rows) . ' customers, ' . $multi . ' used more than one business)'] + mbr_sum(array_values($rows), array_merge($allowed, ['visits', 'total'])),
            'notes' => 'Named customers only (the shared walk-in profile is left out). Cross-business customers come first.'];
    },
]);

Report::define('hr_attendance', [
    'filters' => ['range'], 'default_dates' => 'this_month',
    'run' => function (array $f): array {
        $grace = (int)MB::setting('hr_late_grace');
        $rows = [];
        foreach (DB::all("SELECT e.id, e.full_name, e.position,
                                 (SELECT COUNT(*) FROM mb_shifts s WHERE s.employee_id = e.id AND s.shift_date BETWEEN :a AND :b) AS shifts,
                                 (SELECT COALESCE(SUM(TIME_TO_SEC(TIMEDIFF(s.end_time, s.start_time))),0) / 3600 FROM mb_shifts s WHERE s.employee_id = e.id AND s.shift_date BETWEEN :a2 AND :b2) AS sched
                            FROM mb_employees e WHERE e.status <> 'resigned' ORDER BY e.full_name", ['a' => $f['from'], 'b' => $f['to'], 'a2' => $f['from'], 'b2' => $f['to']]) as $e) {
            $logs = DB::all('SELECT t.*, s.start_time FROM mb_time_logs t LEFT JOIN mb_shifts s ON s.employee_id = t.employee_id AND s.shift_date = DATE(t.time_in) WHERE t.employee_id = :e AND t.time_in BETWEEN :a AND :b',
                ['e' => $e['id'], 'a' => $f['from'] . ' 00:00:00', 'b' => $f['to'] . ' 23:59:59']);
            $worked = 0.0;
            $late = 0;
            $lateMin = 0;
            $days = [];
            foreach ($logs as $l) {
                $days[substr($l['time_in'], 0, 10)] = true;
                if ($l['time_out']) {
                    $worked += (strtotime($l['time_out']) - strtotime($l['time_in'])) / 3600;
                }
                if ($l['start_time']) {
                    $m = (int)floor((strtotime($l['time_in']) - strtotime(substr($l['time_in'], 0, 10) . ' ' . $l['start_time'])) / 60);
                    if ($m > $grace) {
                        $late++;
                        $lateMin += $m;
                    }
                }
            }
            if (!(int)$e['shifts'] && !$logs) {
                continue;
            }
            $rows[] = ['name' => $e['full_name'], 'pos' => $e['position'] ?? '', 'shifts' => (int)$e['shifts'], 'present' => count($days), 'absent' => max(0, (int)$e['shifts'] - count($days)),
                'sched' => (float)$e['sched'], 'worked' => $worked, 'late' => $late, 'late_min' => $lateMin];
        }
        return ['columns' => [['key' => 'name', 'label' => 'Employee'], ['key' => 'pos', 'label' => 'Position'], ['key' => 'shifts', 'label' => 'Shifts', 'type' => 'int'], ['key' => 'present', 'label' => 'Days present', 'type' => 'int'],
            ['key' => 'absent', 'label' => 'Absent', 'type' => 'int'], ['key' => 'sched', 'label' => 'Hours scheduled', 'type' => 'qty'], ['key' => 'worked', 'label' => 'Hours worked', 'type' => 'qty'],
            ['key' => 'late', 'label' => 'Late arrivals', 'type' => 'int'], ['key' => 'late_min', 'label' => 'Minutes late', 'type' => 'int']],
            'rows' => $rows, 'totals' => ['name' => 'TOTAL'] + mbr_sum($rows, ['shifts', 'present', 'absent', 'sched', 'worked', 'late', 'late_min']),
            'notes' => 'Late means clocking in more than ' . $grace . ' minutes after the shift start (Operations Settings).'];
    },
]);

Report::define('hr_performance', [
    'filters' => ['range'], 'default_dates' => 'this_month',
    'run' => function (array $f): array {
        $p = mbr_dt($f);
        $rows = [];
        foreach (DB::all("SELECT e.id, e.full_name, e.position, e.user_id, e.commission_pct, e.is_rider FROM mb_employees e WHERE e.status <> 'resigned' ORDER BY e.full_name") as $e) {
            $cw = DB::row("SELECT COUNT(DISTINCT st.job_id) AS n, COALESCE(SUM(j.total / (SELECT COUNT(*) FROM cw_job_staff x WHERE x.job_id = j.id)),0) AS share FROM cw_job_staff st JOIN cw_jobs j ON j.id = st.job_id
                            WHERE st.employee_id = :e AND j.status = 'released' AND j.arrived_at BETWEEN :a AND :b", $p + ['e' => $e['id']]);
            $cf = $e['user_id'] ? (int)DB::value("SELECT COUNT(DISTINCT order_id) FROM cf_order_events WHERE user_id = :u AND new_status = 'ready' AND created_at BETWEEN :a AND :b", $p + ['u' => $e['user_id']]) : 0;
            $pb = $e['user_id'] ? (int)DB::value("SELECT COUNT(*) FROM pb_status_log WHERE user_id = :u AND new_status = 'checked_in' AND created_at BETWEEN :a AND :b", $p + ['u' => $e['user_id']]) : 0;
            $dl = $e['is_rider'] ? (int)DB::value("SELECT COUNT(*) FROM cf_deliveries d JOIN cf_orders o ON o.id = d.order_id WHERE d.rider_id = :e AND d.status = 'delivered' AND o.created_at BETWEEN :a AND :b", $p + ['e' => $e['id']]) : 0;
            $coll = $e['user_id'] ? (float)DB::value("SELECT COALESCE(SUM(amount),0) FROM bl_receipts WHERE created_by = :u AND status <> 'void' AND created_at BETWEEN :a AND :b", $p + ['u' => $e['user_id']]) : 0;
            if (!(int)$cw['n'] && !$cf && !$pb && !$dl && $coll <= 0) {
                continue;
            }
            $rows[] = ['name' => $e['full_name'], 'pos' => $e['position'] ?? '', 'pb' => $pb, 'cw' => (int)$cw['n'], 'cf' => $cf, 'dl' => $dl, 'coll' => $coll,
                'commission' => (float)$cw['share'] / 1.12 * (float)$e['commission_pct'] / 100];
        }
        return ['columns' => [['key' => 'name', 'label' => 'Employee'], ['key' => 'pos', 'label' => 'Position'], ['key' => 'pb', 'label' => 'Court check-ins', 'type' => 'int'], ['key' => 'cw', 'label' => 'Cars washed', 'type' => 'int'],
            ['key' => 'cf', 'label' => 'Orders prepared', 'type' => 'int'], ['key' => 'dl', 'label' => 'Deliveries', 'type' => 'int'], ['key' => 'coll', 'label' => 'Collections taken', 'type' => 'money'],
            ['key' => 'commission', 'label' => 'Carwash commission', 'type' => 'money']], 'rows' => $rows, 'totals' => ['name' => 'TOTAL'] + mbr_sum($rows, ['pb', 'cw', 'cf', 'dl', 'coll', 'commission'])];
    },
]);

Report::define('ops_low_stock', [
    'filters' => [], 'extra_filters' => mbr_bizfilter(),
    'run' => function (array $f): array {
        $rows = [];
        foreach (StockUse::lowStock(($f['biz'] ?? '') && MB::can($f['biz']) ? $f['biz'] : null) as $r) {
            if (!MB::can($r['business'])) {
                continue;
            }
            $rows[] = ['name' => $r['name'], 'code' => $r['code'], 'biz' => MB::name($r['business']), 'on_hand' => (float)$r['on_hand'], 'level' => (float)$r['level'], 'unit' => $r['unit'],
                'short' => max(0, (float)$r['level'] * 2 - (float)$r['on_hand']), '_links' => ['name' => url('ops.ledger', ['item' => $r['id']])]];
        }
        return ['columns' => [['key' => 'name', 'label' => 'Material'], ['key' => 'code', 'label' => 'Code'], ['key' => 'biz', 'label' => 'Business'], ['key' => 'on_hand', 'label' => 'On hand', 'type' => 'qty'],
            ['key' => 'level', 'label' => 'Reorder at', 'type' => 'qty'], ['key' => 'unit', 'label' => 'Unit'], ['key' => 'short', 'label' => 'Suggested order', 'type' => 'qty']],
            'rows' => $rows, 'notes' => 'At the business\'s own stock location. Suggested order brings it to twice the reorder level.'];
    },
]);

Report::define('ops_consumption', ['filters' => ['range'], 'default_dates' => 'this_month', 'extra_filters' => mbr_bizfilter(), 'run' => function (array $f) {
    $b = ($f['biz'] ?? '') && MB::can($f['biz']) ? [$f['biz']] : (MB::allowed() ?: ['--']);
    return mbr_materials($f, $b);
}]);
