<?php
declare(strict_types=1);

/**
 * Carwash: services priced by vehicle class, job orders from arrival to release, the queue, the bays, attendants,
 * materials and the quality check.
 *
 * A bay holds at most one job: the job that occupies a bay carries the bay in active_bay_id, which has a unique key,
 * and the bay row is locked while it is assigned. A bay's own state (available, cleaning, maintenance) is kept apart
 * from the job's state (queued, washing, quality check ...).
 *
 * Materials: a job starts with the standard materials of its services for its vehicle class; the attendant records
 * what was actually used (a difference above 10% needs an explanation, above 25% a manager's approval); finalizing
 * takes the stock once (StockUse) and gives the job its material cost.
 */
final class CW
{
    public const ACTIVE = ['assigned', 'washing', 'paused', 'detailing', 'quality_check', 'rework', 'completed'];
    public const OPEN = ['appointment', 'queued', 'assigned', 'washing', 'paused', 'detailing', 'quality_check', 'rework', 'completed'];
    public const CHECKLIST = ['Exterior rinsed and dried, no soap marks', 'Windows and mirrors streak-free', 'Wheels and tires cleaned, tire black applied',
        'Interior vacuumed (if included)', 'Dashboard and panels wiped (if included)', 'No damage found / customer items in place'];

    public static function classes(): array
    {
        return DB::pairs('SELECT id, name FROM cw_vehicle_classes WHERE is_active = 1 ORDER BY sort_order, id');
    }

    public static function job(int $id): ?array
    {
        return DB::row('SELECT j.*, cu.name AS customer_name, cu.mobile AS customer_mobile, vc.name AS class_name, b.name AS bay_name,
                               v.brand, v.model, v.color
                          FROM cw_jobs j JOIN customers cu ON cu.id = j.customer_id JOIN cw_vehicle_classes vc ON vc.id = j.vehicle_class_id
                          JOIN cw_vehicles v ON v.id = j.vehicle_id LEFT JOIN cw_bays b ON b.id = j.bay_id WHERE j.id = :id', ['id' => $id]);
    }

    /** Services with their price for a vehicle class */
    public static function services(?int $classId = null): array
    {
        $rows = DB::all('SELECT s.*, p.price, COALESCE(p.est_minutes, s.est_minutes) AS minutes FROM cw_services s
                           LEFT JOIN cw_service_prices p ON p.service_id = s.id AND p.vehicle_class_id = :c
                          WHERE s.is_active = 1 ORDER BY s.is_addon, s.sort_order, s.name', ['c' => (int)$classId]);
        return array_values(array_filter($rows, fn($r) => !$classId || $r['price'] !== null));
    }

    public static function servicePrice(int $serviceId, int $classId): ?array
    {
        return DB::row('SELECT s.id, s.code, s.name, s.is_package, s.package_items, p.price, COALESCE(p.est_minutes, s.est_minutes) AS minutes
                          FROM cw_services s JOIN cw_service_prices p ON p.service_id = s.id AND p.vehicle_class_id = :c WHERE s.id = :s AND s.is_active = 1',
            ['s' => $serviceId, 'c' => $classId]);
    }

    /** Standard materials of a service for a class: [item_id => qty base] (a package brings those of the services in it) */
    public static function standardMaterials(int $serviceId, int $classId): array
    {
        $out = [];
        $ids = [$serviceId];
        $pk = DB::value('SELECT package_items FROM cw_services WHERE id = :s AND is_package = 1', ['s' => $serviceId]);
        if ($pk) {
            $ids = array_merge($ids, array_filter(array_map('intval', explode(',', (string)$pk))));
        }
        foreach ($ids as $sid) {
            $rows = DB::all('SELECT item_id, qty_base, vehicle_class_id FROM cw_service_materials WHERE service_id = :s AND (vehicle_class_id = :c OR vehicle_class_id IS NULL)
                              ORDER BY vehicle_class_id IS NULL', ['s' => $sid, 'c' => $classId]);
            $specific = array_filter($rows, fn($r) => $r['vehicle_class_id'] !== null);
            foreach (($specific ?: $rows) as $r) {
                $out[(int)$r['item_id']] = ($out[(int)$r['item_id']] ?? 0) + (float)$r['qty_base'];
            }
        }
        return $out;
    }

    /** A vehicle by plate, made when it is new */
    public static function vehicle(string $plate, int $classId, ?int $customerId, array $info = []): int
    {
        $plate = strtoupper(preg_replace('/\s+/', ' ', trim($plate)));
        if ($plate === '' || !preg_match('/^[A-Z0-9 \-]{2,16}$/', $plate)) {
            fail('Enter the plate number (letters and numbers).');
        }
        $v = DB::row('SELECT * FROM cw_vehicles WHERE plate_no = :p', ['p' => $plate]);
        if ($v) {
            $upd = [];
            if ($customerId && !$v['customer_id']) {
                $upd['customer_id'] = $customerId;
            }
            if ((int)$v['vehicle_class_id'] !== $classId && $classId) {
                $upd['vehicle_class_id'] = $classId;
            }
            foreach (['brand', 'model', 'color', 'year'] as $k) {
                if (!empty($info[$k]) && empty($v[$k])) {
                    $upd[$k] = $info[$k];
                }
            }
            if ($upd) {
                DB::update('cw_vehicles', $upd, 'id = :id', ['id' => $v['id']]);
            }
            return (int)$v['id'];
        }
        return DB::insert('cw_vehicles', ['plate_no' => $plate, 'vehicle_class_id' => $classId, 'customer_id' => $customerId,
            'brand' => $info['brand'] ?? null, 'model' => $info['model'] ?? null, 'color' => $info['color'] ?? null,
            'year' => !empty($info['year']) ? (int)$info['year'] : null]);
    }

    // ================================================================== job orders

    /**
     * $d: customer_id, vehicle_id, services [ids], discount, discount_note, channel, appointment_at, priority, notes,
     *     charge_to_account, complimentary, visit_id, arrived_at (sample data)
     */
    public static function create(array $d): int
    {
        MB::requireEnabled('cw');
        return DB::tx(function () use ($d) {
            $v = DB::row('SELECT * FROM cw_vehicles WHERE id = :id', ['id' => (int)$d['vehicle_id']]);
            if (!$v) {
                fail('Choose or enter the vehicle.');
            }
            $classId = (int)$v['vehicle_class_id'];
            $svc = array_values(array_unique(array_filter(array_map('intval', (array)($d['services'] ?? [])))));
            if (!$svc) {
                fail('Choose at least one service.');
            }
            $customerId = (int)($d['customer_id'] ?: ($v['customer_id'] ?: MB::walkInId()));
            if ($open = DB::value("SELECT job_no FROM cw_jobs WHERE vehicle_id = :v AND status IN ('queued','assigned','washing','paused','detailing','quality_check','rework')", ['v' => $v['id']])) {
                fail('This vehicle already has an open job (' . $open . ').');
            }
            $fleet = !empty($d['charge_to_account']) ? DB::row("SELECT * FROM cw_fleet_accounts WHERE customer_id = :c AND status = 'active'", ['c' => $customerId]) : null;
            if (!empty($d['charge_to_account']) && !$fleet) {
                fail('Only an approved, active fleet account can wash on credit.');
            }
            $arrived = $d['arrived_at'] ?? MB::now();
            $appt = !empty($d['appointment_at']) ? date('Y-m-d H:i:s', strtotime($d['appointment_at'])) : null;
            $day = substr($arrived, 0, 10);
            $qn = 1 + (int)DB::value('SELECT COUNT(*) FROM cw_jobs WHERE DATE(arrived_at) = :d', ['d' => $day]);
            $id = DB::insert('cw_jobs', [
                'job_no' => Seq::next('cw_job'), 'queue_no' => 'Q' . str_pad((string)$qn, 3, '0', STR_PAD_LEFT), 'branch_id' => $d['branch_id'] ?? MB::defaultBranch(),
                'customer_id' => $customerId, 'vehicle_id' => (int)$v['id'], 'vehicle_class_id' => $classId, 'plate_no' => $v['plate_no'],
                'channel' => $fleet ? 'fleet' : ($appt ? 'appointment' : ($d['channel'] ?? 'walk_in')), 'appointment_at' => $appt,
                'priority' => (int)($d['priority'] ?? 0), 'status' => $appt && strtotime($appt) > MB::ts() + 15 * 60 ? 'appointment' : 'queued',
                'arrived_at' => $arrived, 'discount' => max(0, r2((float)($d['discount'] ?? 0))), 'discount_note' => mb_substr((string)($d['discount_note'] ?? ''), 0, 80) ?: null,
                'is_complimentary' => !empty($d['complimentary']) ? 1 : 0, 'charge_to_account' => $fleet ? 1 : 0, 'visit_id' => $d['visit_id'] ?? null,
                'notes' => mb_substr((string)($d['notes'] ?? ''), 0, 255) ?: null, 'created_by' => Auth::id(),
            ]);
            foreach ($svc as $sid) {
                self::attachService($id, $sid, $classId, false);
            }
            self::recalc($id);
            $j = DB::row('SELECT * FROM cw_jobs WHERE id = :id', ['id' => $id]);
            self::event($id, 'created', null, $j['status'], null, 'Queue ' . $j['queue_no'] . ($j['priority'] ? ', priority' : ''));
            Billing::sync('cw_job', $id);
            Audit::log('create', 'cw', 'job', $id, $j['job_no'], ['page_key' => 'cw.jobs', 'amount' => $j['total'],
                'after' => ['plate' => $j['plate_no'], 'customer' => MB::customerName($customerId), 'services' => implode(', ', DB::column('SELECT name FROM cw_job_services WHERE job_id = :j', ['j' => $id]))]]);
            return $id;
        });
    }

    private static function attachService(int $jobId, int $serviceId, int $classId, bool $extra): void
    {
        $p = self::servicePrice($serviceId, $classId);
        if (!$p || $p['price'] === null) {
            fail('That service has no price for this vehicle class. Set it in Services, Packages & Materials.');
        }
        DB::insert('cw_job_services', ['job_id' => $jobId, 'service_id' => $serviceId, 'name' => $p['name'], 'price' => $p['price'], 'est_minutes' => (int)$p['minutes'],
            'is_extra' => $extra ? 1 : 0, 'created_by' => Auth::id()]);
        foreach (self::standardMaterials($serviceId, $classId) as $itemId => $q) {
            $m = DB::row('SELECT id FROM cw_job_materials WHERE job_id = :j AND item_id = :i', ['j' => $jobId, 'i' => $itemId]);
            if ($m) {
                DB::run('UPDATE cw_job_materials SET std_qty = std_qty + :q, actual_qty = actual_qty + :q2 WHERE id = :id', ['q' => $q, 'q2' => $q, 'id' => $m['id']]);
            } else {
                DB::insert('cw_job_materials', ['job_id' => $jobId, 'item_id' => $itemId, 'std_qty' => $q, 'actual_qty' => $q]);
            }
        }
    }

    public static function recalc(int $jobId): void
    {
        $sub = (float)DB::value('SELECT COALESCE(SUM(price),0) FROM cw_job_services WHERE job_id = :j AND is_void = 0', ['j' => $jobId]);
        $mins = (int)DB::value('SELECT COALESCE(SUM(est_minutes),0) FROM cw_job_services WHERE job_id = :j AND is_void = 0', ['j' => $jobId]);
        $j = DB::row('SELECT discount, is_complimentary FROM cw_jobs WHERE id = :id', ['id' => $jobId]);
        $disc = (int)$j['is_complimentary'] ? $sub : min($sub, (float)$j['discount']);
        DB::update('cw_jobs', ['subtotal' => r2($sub), 'discount' => r2($disc), 'total' => r2($sub - $disc), 'est_minutes' => $mins], 'id = :id', ['id' => $jobId]);
    }

    public static function event(int $jobId, string $event, ?string $old, ?string $new, ?int $bayId = null, string $note = ''): void
    {
        DB::insert('cw_job_events', ['job_id' => $jobId, 'event' => $event, 'old_status' => $old, 'new_status' => $new, 'bay_id' => $bayId,
            'note' => $note !== '' ? mb_substr($note, 0, 255) : null, 'user_id' => Auth::id()]);
    }

    private static function lockJob(int $id): array
    {
        $j = DB::row('SELECT * FROM cw_jobs WHERE id = :id FOR UPDATE', ['id' => $id]);
        if (!$j) {
            fail('Job not found.');
        }
        return $j;
    }

    private static function setStatus(array $j, string $new, array $extra = [], string $event = '', string $note = ''): void
    {
        DB::update('cw_jobs', ['status' => $new] + $extra, 'id = :id', ['id' => $j['id']]);
        self::event((int)$j['id'], $event ?: $new, $j['status'], $new, isset($extra['bay_id']) ? (int)$extra['bay_id'] : ($j['active_bay_id'] ? (int)$j['active_bay_id'] : null), $note);
    }

    /** What a job bills (Billing provider) */
    public static function billing(int $id): ?array
    {
        $j = self::job($id);
        if (!$j) {
            return null;
        }
        $charges = [];
        $acct = (int)(MB::biz('cw')['income_account_id'] ?? 0);
        $detail = DB::value("SELECT id FROM accounts WHERE code = '4220'");
        foreach (DB::all('SELECT js.*, s.category FROM cw_job_services js JOIN cw_services s ON s.id = js.service_id WHERE js.job_id = :j AND js.is_void = 0 ORDER BY js.id', ['j' => $id]) as $s) {
            $charges[] = ['desc' => $s['name'] . ' (' . $j['class_name'] . ', ' . $j['plate_no'] . ')' . ($s['is_extra'] ? ', added' : ''), 'qty' => 1, 'price' => (float)$s['price'],
                'account' => $s['category'] === 'detailing' && $detail ? (int)$detail : ($acct ?: null)];
        }
        if ((float)$j['discount'] > 0) {
            $charges[] = ['kind' => 'discount', 'desc' => (int)$j['is_complimentary'] ? 'Complimentary wash' . ($j['discount_note'] ? ': ' . $j['discount_note'] : '') : 'Discount' . ($j['discount_note'] ? ': ' . $j['discount_note'] : ''),
                'qty' => 1, 'price' => -(float)$j['discount']];
        }
        $billable = !in_array($j['status'], ['cancelled', 'no_show'], true);
        $fleet = (int)$j['charge_to_account'] === 1;
        $terms = $fleet ? (int)DB::value('SELECT net_days FROM terms t JOIN customers c ON c.terms_id = t.id WHERE c.id = :c', ['c' => $j['customer_id']]) : 0;
        $date = substr($j['arrived_at'], 0, 10);
        return ['business' => 'cw', 'branch_id' => $j['branch_id'], 'customer_id' => (int)$j['customer_id'], 'date' => $date,
            'due_date' => date('Y-m-d', strtotime($date . ' +' . max(0, $terms) . ' days')), 'ref' => $j['job_no'],
            'memo' => 'Carwash ' . $j['job_no'] . ': ' . $j['plate_no'] . ' (' . $j['class_name'] . ')', 'billable' => $billable, 'charges' => $charges, 'visit_id' => $j['visit_id']];
    }

    // ------------------------------------------------------------------ bays

    /** Puts a queued job in a bay with its attendants; the bay is locked and can hold only this job */
    public static function assign(int $jobId, int $bayId, array $staffIds): void
    {
        DB::tx(function () use ($jobId, $bayId, $staffIds) {
            $j = self::lockJob($jobId);
            if (!in_array($j['status'], ['queued', 'appointment'], true)) {
                fail('Only a queued job can be put in a bay.');
            }
            $bay = DB::row('SELECT * FROM cw_bays WHERE id = :id FOR UPDATE', ['id' => $bayId]);
            if (!$bay || $bay['status'] !== 'available' || $bay['current_job_id']) {
                fail(($bay['name'] ?? 'That bay') . ' is not free (' . MB::statusText($bay['status'] ?? 'inactive') . ').');
            }
            $allowed = array_filter(array_map('intval', explode(',', (string)$bay['vehicle_classes'])));
            if ($allowed && !in_array((int)$j['vehicle_class_id'], $allowed, true)) {
                fail($bay['name'] . ' does not take ' . DB::value('SELECT name FROM cw_vehicle_classes WHERE id = :c', ['c' => $j['vehicle_class_id']]) . ' vehicles.');
            }
            $staff = array_values(array_unique(array_filter(array_map('intval', $staffIds))));
            if (!$staff) {
                fail('Choose at least one attendant.');
            }
            try {
                DB::update('cw_jobs', ['status' => 'assigned', 'bay_id' => $bayId, 'active_bay_id' => $bayId, 'assigned_at' => MB::now()], 'id = :id', ['id' => $jobId]);
            } catch (PDOException $e) {
                if ((string)($e->errorInfo[1] ?? '') === '1062') {
                    fail($bay['name'] . ' was just given to another job.');
                }
                throw $e;
            }
            DB::update('cw_bays', ['current_job_id' => $jobId, 'status_at' => MB::now()], 'id = :id', ['id' => $bayId]);
            foreach ($staff as $eid) {
                DB::insert('cw_job_staff', ['job_id' => $jobId, 'employee_id' => $eid, 'role' => 'washer', 'assigned_at' => MB::now()]);
            }
            self::event($jobId, 'assigned', $j['status'], 'assigned', $bayId, $bay['name'] . ', ' . implode(', ', DB::column('SELECT full_name FROM mb_employees WHERE id IN (' . implode(',', $staff) . ')')));
            Notify::send('cw', 'job_assigned', $j['plate_no'] . ' to ' . $bay['name'], 'Job ' . $j['job_no'], 'cw.board');
        });
    }

    /** Moves the attendants of a job (the ones taken off keep their time on it) */
    public static function reassign(int $jobId, array $staffIds): void
    {
        DB::tx(function () use ($jobId, $staffIds) {
            $j = self::lockJob($jobId);
            if (!in_array($j['status'], self::ACTIVE, true)) {
                fail('Attendants can be changed while the job is in a bay.');
            }
            $staff = array_values(array_unique(array_filter(array_map('intval', $staffIds))));
            if (!$staff) {
                fail('Choose at least one attendant.');
            }
            $now = MB::now();
            $current = array_map('intval', DB::column('SELECT employee_id FROM cw_job_staff WHERE job_id = :j AND released_at IS NULL', ['j' => $jobId]));
            foreach (array_diff($current, $staff) as $off) {
                DB::run('UPDATE cw_job_staff SET released_at = :n WHERE job_id = :j AND employee_id = :e AND released_at IS NULL', ['n' => $now, 'j' => $jobId, 'e' => $off]);
            }
            foreach (array_diff($staff, $current) as $on) {
                DB::insert('cw_job_staff', ['job_id' => $jobId, 'employee_id' => $on, 'role' => 'washer', 'assigned_at' => $now]);
            }
            self::event($jobId, 'reassigned', $j['status'], $j['status'], null, 'Attendants: ' . implode(', ', DB::column('SELECT full_name FROM mb_employees WHERE id IN (' . implode(',', $staff) . ')')));
        });
    }

    public static function step(int $jobId, string $action, string $note = ''): void
    {
        DB::tx(function () use ($jobId, $action, $note) {
            $j = self::lockJob($jobId);
            $now = MB::now();
            switch ($action) {
                case 'start':
                    if (!in_array($j['status'], ['assigned', 'rework'], true)) {
                        fail('Put the job in a bay first.');
                    }
                    self::setStatus($j, 'washing', ['started_at' => $j['started_at'] ?: $now], $j['status'] === 'rework' ? 'rework_started' : 'started', $note);
                    break;
                case 'pause':
                    if (!in_array($j['status'], ['washing', 'detailing'], true)) {
                        fail('Only a running job can be paused.');
                    }
                    self::setStatus($j, 'paused', ['paused_at' => $now], 'paused', $note ?: 'Paused');
                    break;
                case 'resume':
                    if ($j['status'] !== 'paused') {
                        fail('This job is not paused.');
                    }
                    $back = DB::value("SELECT old_status FROM cw_job_events WHERE job_id = :j AND event = 'paused' ORDER BY id DESC LIMIT 1", ['j' => $jobId]) ?: 'washing';
                    self::setStatus($j, $back, ['paused_at' => null, 'paused_seconds' => (int)$j['paused_seconds'] + max(0, MB::ts() - strtotime((string)$j['paused_at']))], 'resumed', $note);
                    break;
                case 'detailing':
                    if ($j['status'] !== 'washing') {
                        fail('Detailing follows the wash.');
                    }
                    self::setStatus($j, 'detailing', ['wash_done_at' => $now], 'detailing', $note);
                    break;
                case 'qc':
                    if (!in_array($j['status'], ['washing', 'detailing'], true)) {
                        fail('Finish washing first.');
                    }
                    self::setStatus($j, 'quality_check', ['wash_done_at' => $j['wash_done_at'] ?: $now], 'wash_done', $note);
                    break;
                default:
                    fail('Unknown step.');
            }
        });
    }

    /** The quality check: passed = completed (ready for the customer), failed = rework */
    public static function qualityCheck(int $jobId, array $ticks, bool $passed, string $notes): void
    {
        DB::tx(function () use ($jobId, $ticks, $passed, $notes) {
            $j = self::lockJob($jobId);
            if ($j['status'] !== 'quality_check') {
                fail('The job is not at the quality check.');
            }
            $lines = [];
            foreach (self::CHECKLIST as $i => $point) {
                $lines[] = $point . '=' . (!empty($ticks[$i]) ? '1' : '0');
            }
            if (!$passed && trim($notes) === '') {
                fail('Say what has to be redone.');
            }
            DB::insert('cw_quality_checks', ['job_id' => $jobId, 'checklist' => implode("\n", $lines), 'passed' => $passed ? 1 : 0, 'notes' => mb_substr($notes, 0, 255) ?: null, 'checked_by' => Auth::id()]);
            if ($passed) {
                self::setStatus($j, 'completed', ['qc_at' => MB::now(), 'completed_at' => MB::now()], 'qc_passed', $notes);
                Notify::send('cw', 'job_ready', $j['plate_no'] . ' is ready for release', 'Job ' . $j['job_no'] . ' passed the quality check. Collect the balance and release the vehicle.', 'cw.jobs', ['a' => 'view', 'id' => $jobId]);
            } else {
                self::setStatus($j, 'rework', ['rework_count' => (int)$j['rework_count'] + 1], 'qc_failed', $notes);
            }
        });
    }

    public static function addService(int $jobId, int $serviceId): void
    {
        DB::tx(function () use ($jobId, $serviceId) {
            $j = self::lockJob($jobId);
            if (!in_array($j['status'], array_diff(self::OPEN, ['completed']), true)) {
                fail('Services can be added until the job is completed.');
            }
            if ((int)$j['materials_posted']) {
                fail('The materials of this job were already finalized.');
            }
            self::attachService($jobId, $serviceId, (int)$j['vehicle_class_id'], in_array($j['status'], self::ACTIVE, true));
            self::recalc($jobId);
            self::event($jobId, 'service_added', $j['status'], $j['status'], null, (string)DB::value('SELECT name FROM cw_services WHERE id = :s', ['s' => $serviceId]));
            Billing::sync('cw_job', $jobId, 'Service added');
        });
    }

    public static function voidService(int $jobId, int $jsId, string $reason): void
    {
        DB::tx(function () use ($jobId, $jsId, $reason) {
            $j = self::lockJob($jobId);
            $s = DB::row('SELECT * FROM cw_job_services WHERE id = :id AND job_id = :j', ['id' => $jsId, 'j' => $jobId]);
            if (!$s || (int)$s['is_void']) {
                fail('Service not found.');
            }
            if ((int)DB::value('SELECT COUNT(*) FROM cw_job_services WHERE job_id = :j AND is_void = 0', ['j' => $jobId]) < 2) {
                fail('A job keeps at least one service. Cancel the job instead.');
            }
            if ((int)$j['materials_posted']) {
                fail('The materials of this job were already finalized.');
            }
            DB::update('cw_job_services', ['is_void' => 1], 'id = :id', ['id' => $jsId]);
            foreach (self::standardMaterials((int)$s['service_id'], (int)$j['vehicle_class_id']) as $itemId => $q) {
                DB::run('UPDATE cw_job_materials SET std_qty = GREATEST(0, std_qty - :q), actual_qty = GREATEST(0, actual_qty - :q2) WHERE job_id = :j AND item_id = :i',
                    ['q' => $q, 'q2' => $q, 'j' => $jobId, 'i' => $itemId]);
            }
            self::recalc($jobId);
            self::event($jobId, 'service_removed', $j['status'], $j['status'], null, $s['name'] . ': ' . $reason);
            Billing::sync('cw_job', $jobId, 'Service removed: ' . $reason);
        });
    }

    // ------------------------------------------------------------------ materials

    /** The attendant's actual usage: [item_id => [qty, note]] (base units) */
    public static function saveMaterials(int $jobId, array $actual, bool $managerOk = false): void
    {
        DB::tx(function () use ($jobId, $actual, $managerOk) {
            $j = self::lockJob($jobId);
            if ((int)$j['materials_posted']) {
                fail('The materials of this job were already finalized.');
            }
            foreach ($actual as $itemId => [$q, $note]) {
                $q = max(0, round((float)$q, 6));
                $m = DB::row('SELECT * FROM cw_job_materials WHERE job_id = :j AND item_id = :i', ['j' => $jobId, 'i' => (int)$itemId]);
                $std = $m ? (float)$m['std_qty'] : 0.0;
                $dev = $std > 0 ? abs($q - $std) / $std : ($q > 0 ? 1 : 0);
                $note = trim((string)$note);
                if ($dev > 0.10 && $note === '') {
                    fail('Explain why ' . DB::value('SELECT name FROM items WHERE id = :i', ['i' => $itemId]) . ' differs from the standard by more than 10%.');
                }
                $approver = null;
                if ($dev > 0.25) {
                    if (!$managerOk) {
                        fail(DB::value('SELECT name FROM items WHERE id = :i', ['i' => $itemId]) . ' is more than 25% off the standard: a manager has to approve it.');
                    }
                    $approver = Auth::id();
                }
                if ($m) {
                    DB::update('cw_job_materials', ['actual_qty' => $q, 'variance_note' => $note !== '' ? mb_substr($note, 0, 160) : null, 'approved_by' => $approver], 'id = :id', ['id' => $m['id']]);
                } elseif ($q > 0) {
                    DB::insert('cw_job_materials', ['job_id' => $jobId, 'item_id' => (int)$itemId, 'std_qty' => 0, 'actual_qty' => $q,
                        'variance_note' => $note !== '' ? mb_substr($note, 0, 160) : null, 'approved_by' => $approver]);
                }
            }
            self::event($jobId, 'materials', $j['status'], $j['status'], null, 'Actual materials recorded');
        });
    }

    /** Takes the job's actual materials from stock, once */
    public static function finalizeMaterials(int $jobId, bool $allowNegative = false): void
    {
        DB::tx(function () use ($jobId, $allowNegative) {
            $j = self::lockJob($jobId);
            if ((int)$j['materials_posted']) {
                return;
            }
            $rows = DB::all('SELECT m.*, i.name FROM cw_job_materials m JOIN items i ON i.id = m.item_id WHERE m.job_id = :j', ['j' => $jobId]);
            $lines = array_map(fn($m) => [(int)$m['item_id'], (float)$m['actual_qty'], $j['job_no'] . ' ' . $m['name']], $rows);
            $txnId = StockUse::consume('cw', 'cw_job', $jobId, 'materials', $lines, 'Carwash ' . $j['job_no'] . ' materials (' . $j['plate_no'] . ')',
                substr((string)($j['completed_at'] ?: $j['arrived_at']), 0, 10), $allowNegative);
            $total = 0.0;
            if ($txnId) {
                $costs = StockUse::costs($txnId);
                foreach ($rows as $m) {
                    $c = r2($costs[(int)$m['item_id']] ?? 0);
                    $q = (float)$m['actual_qty'];
                    DB::update('cw_job_materials', ['cost' => $c, 'unit_cost' => $q > 0 ? round($c / $q, 4) : 0], 'id = :id', ['id' => $m['id']]);
                    $total += $c;
                }
            }
            DB::update('cw_jobs', ['materials_posted' => 1, 'material_cost' => r2($total)], 'id = :id', ['id' => $jobId]);
            self::event($jobId, 'materials_posted', $j['status'], $j['status'], null, 'Materials taken from stock: ' . money($total));
        });
    }

    // ------------------------------------------------------------------ release

    /** The customer takes the vehicle: paid (or charged to an approved fleet account, or complimentary); the bay goes to cleaning */
    public static function release(int $jobId, bool $allowNegative = false): void
    {
        DB::tx(function () use ($jobId, $allowNegative) {
            $j = self::lockJob($jobId);
            if ($j['status'] !== 'completed') {
                fail('A vehicle is released after it passes the quality check.');
            }
            Billing::sync('cw_job', $jobId);
            $inv = Billing::invoiceFor('cw_job', $jobId);
            $balance = $inv ? (float)Billing::refresh((int)$inv['id'])['balance'] : 0.0;
            if ($balance > 0.004) {
                if (!(int)$j['charge_to_account']) {
                    fail('The job still has ' . money($balance) . ' to pay. Collect it at Checkout first.');
                }
                $fleet = DB::row("SELECT * FROM cw_fleet_accounts WHERE customer_id = :c AND status = 'active'", ['c' => $j['customer_id']]);
                if (!$fleet) {
                    fail('The fleet account is on hold. Collect the payment instead.');
                }
                $owed = Balances::customerBalance((int)$j['customer_id']);
                if ((float)$fleet['credit_limit'] > 0 && $owed > (float)$fleet['credit_limit'] + 0.004) {
                    fail('The fleet account is over its credit limit (' . money($owed) . ' of ' . money($fleet['credit_limit']) . '). Collect the payment instead.');
                }
            }
            self::finalizeMaterials($jobId, $allowNegative);
            $bay = $j['active_bay_id'] ? (int)$j['active_bay_id'] : null;
            self::setStatus($j, 'released', ['released_at' => MB::now(), 'active_bay_id' => null], 'released', $balance > 0 ? 'Charged to fleet account' : 'Paid');
            DB::run('UPDATE cw_job_staff SET released_at = :n WHERE job_id = :j AND released_at IS NULL', ['n' => MB::now(), 'j' => $jobId]);
            if ($bay) {
                DB::update('cw_bays', ['current_job_id' => null, 'status' => 'cleaning', 'status_at' => MB::now()], 'id = :id', ['id' => $bay]);
            }
        });
    }

    public static function bayState(int $bayId, string $state, string $note = ''): void
    {
        DB::tx(function () use ($bayId, $state, $note) {
            $b = DB::row('SELECT * FROM cw_bays WHERE id = :id FOR UPDATE', ['id' => $bayId]);
            if (!$b) {
                fail('Bay not found.');
            }
            if (!in_array($state, ['available', 'cleaning', 'maintenance', 'inactive'], true)) {
                fail('Unknown bay state.');
            }
            if ($b['current_job_id'] && $state !== $b['status']) {
                fail($b['name'] . ' has a job in it. Release or move the job first.');
            }
            DB::update('cw_bays', ['status' => $state, 'status_at' => MB::now()], 'id = :id', ['id' => $bayId]);
            Audit::log('status', 'cw', 'bay', $bayId, $b['name'], ['page_key' => 'cw.board', 'changes' => [['field' => 'status', 'old' => $b['status'], 'new' => $state]], 'reason' => $note ?: null]);
        });
    }

    public static function cancel(int $jobId, string $reason, bool $noShow = false): void
    {
        DB::tx(function () use ($jobId, $reason, $noShow) {
            $j = self::lockJob($jobId);
            if (!in_array($j['status'], ['appointment', 'queued', 'assigned'], true)) {
                fail('A job can be cancelled before the wash starts. A started job is completed and discounted instead.');
            }
            if (trim($reason) === '') {
                fail('Enter the reason.');
            }
            if ($j['active_bay_id']) {
                DB::update('cw_bays', ['current_job_id' => null, 'status_at' => MB::now()], 'id = :id', ['id' => $j['active_bay_id']]);
            }
            self::setStatus($j, $noShow ? 'no_show' : 'cancelled', ['active_bay_id' => null, 'cancel_reason' => mb_substr($reason, 0, 255)], $noShow ? 'no_show' : 'cancelled', $reason);
            Billing::sync('cw_job', $jobId, 'Cancelled: ' . $reason);
        });
    }

    // ------------------------------------------------------------------ the board

    public static function board(?int $branchId = null): array
    {
        $p = [];
        $sql = "SELECT * FROM cw_bays WHERE status <> 'inactive'";
        if ($branchId) {
            $sql .= ' AND branch_id = :b';
            $p['b'] = $branchId;
        }
        $bays = [];
        foreach (DB::all($sql . ' ORDER BY sort_order, code', $p) as $b) {
            $job = $b['current_job_id'] ? self::job((int)$b['current_job_id']) : null;
            if ($job) {
                $job['staff'] = DB::column('SELECT e.full_name FROM cw_job_staff s JOIN mb_employees e ON e.id = s.employee_id WHERE s.job_id = :j AND s.released_at IS NULL', ['j' => $job['id']]);
                $job['services'] = DB::column('SELECT name FROM cw_job_services WHERE job_id = :j AND is_void = 0', ['j' => $job['id']]);
                $inv = Billing::invoiceFor('cw_job', (int)$job['id']);
                $job['balance'] = $inv ? (float)$inv['balance'] : (float)$job['total'];
                $job['pay_status'] = $inv ? $inv['status'] : 'open';
            }
            $bays[] = ['bay' => $b, 'job' => $job];
        }
        $queue = DB::all("SELECT j.*, vc.name AS class_name, cu.name AS customer_name FROM cw_jobs j JOIN cw_vehicle_classes vc ON vc.id = j.vehicle_class_id
                           JOIN customers cu ON cu.id = j.customer_id WHERE j.status IN ('queued','appointment')
                          ORDER BY j.status = 'appointment', j.priority DESC, COALESCE(j.appointment_at, j.arrived_at), j.id");
        // waiting time: the minutes still to go on the bays, shared over the wash bays, plus the jobs ahead in the queue
        $wash = max(1, count(array_filter($bays, fn($x) => $x['bay']['status'] !== 'maintenance')));
        $ahead = 0;
        foreach ($bays as $x) {
            if ($x['job']) {
                $done = $x['job']['started_at'] ? (MB::ts() - strtotime($x['job']['started_at'])) / 60 : 0;
                $ahead += max(0, (int)$x['job']['est_minutes'] - $done);
            }
        }
        foreach ($queue as &$q) {
            $q['eta_minutes'] = (int)round($ahead / $wash);
            $ahead += (int)$q['est_minutes'];
        }
        unset($q);
        $done = DB::all("SELECT j.*, vc.name AS class_name FROM cw_jobs j JOIN cw_vehicle_classes vc ON vc.id = j.vehicle_class_id
                          WHERE j.status = 'completed' ORDER BY j.completed_at");
        return ['bays' => $bays, 'queue' => $queue, 'ready' => $done];
    }

    /** Attendants who can be put on a job (carwash staff, active) */
    public static function attendants(): array
    {
        return DB::pairs("SELECT e.id, e.full_name FROM mb_employees e JOIN mb_employee_assignments a ON a.employee_id = e.id AND a.business = 'cw'
                           WHERE e.status = 'active' GROUP BY e.id, e.full_name ORDER BY e.full_name");
    }
}
