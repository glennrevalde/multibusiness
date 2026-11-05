<?php
declare(strict_types=1);

/**
 * Pickleball courts: rates, availability, bookings and their life, the floor of each court, equipment rentals and
 * memberships.
 *
 * A live booking holds its court time as rows of pb_court_slots (one per slot, primary key court + slot start).
 * Two bookings of the same slot can therefore never both be saved, even when they arrive at the same instant:
 * the court row is locked first (SELECT ... FOR UPDATE), the overlap is checked again, and the unique key stops
 * whatever could still slip through. Slots are released when a booking is cancelled, expires or is moved.
 *
 * A booking's state (pending payment, held, confirmed, checked in, in progress, completed, cancelled, expired,
 * no show) is kept apart from what the court is doing now (available, reserved, occupied, cleaning, maintenance,
 * closed): a booking later today does not make the court occupied now.
 */
final class PB
{
    public const LIVE = ['pending_payment', 'held', 'confirmed', 'checked_in', 'in_progress'];
    /** sample data and the tests may book past times; the screens never do */
    public static bool $allowPast = false;
    public const ACTIVE = ['checked_in', 'in_progress'];
    public const CHARGE_ACCOUNTS = [
        'court' => '4110', 'extension' => '4110', 'overtime' => '4110', 'extra_player' => '4110', 'coaching' => '4120',
        'equipment' => '4130', 'damage' => '4130', 'membership' => '4140', 'cancel_fee' => '4150', 'no_show_fee' => '4150', 'other' => '4110',
    ];

    public static function slot(): int
    {
        return max(15, (int)MB::setting('pb_slot_minutes'));
    }

    public static function account(string $kind): ?int
    {
        static $cache = [];
        $code = self::CHARGE_ACCOUNTS[$kind] ?? '4110';
        if (!array_key_exists($code, $cache)) {
            $id = DB::value('SELECT id FROM accounts WHERE code = :c', ['c' => $code]);
            $cache[$code] = $id ? (int)$id : null;
        }
        return $cache[$code];
    }

    public static function courts(?int $branchId = null, bool $activeOnly = true): array
    {
        $p = [];
        $sql = 'SELECT * FROM pb_courts WHERE 1 = 1';
        if ($activeOnly) {
            $sql .= " AND status <> 'inactive'";
        }
        if ($branchId) {
            $sql .= ' AND branch_id = :b';
            $p['b'] = $branchId;
        }
        return DB::all($sql . ' ORDER BY sort_order, code', $p);
    }

    public static function court(int $id): ?array
    {
        return DB::row('SELECT * FROM pb_courts WHERE id = :id', ['id' => $id]);
    }

    public static function get(int $id): ?array
    {
        return DB::row('SELECT r.*, c.name AS court_name, c.code AS court_code, c.capacity, cu.name AS customer_name, cu.mobile AS customer_mobile
                          FROM pb_reservations r JOIN pb_courts c ON c.id = r.court_id JOIN customers cu ON cu.id = r.customer_id WHERE r.id = :id', ['id' => $id]);
    }

    // ================================================================== rates

    /** The rate that applies to a court at a moment (court-specific beats general, then priority) */
    public static function rateAt(int $courtId, string $dt): ?array
    {
        $date = substr($dt, 0, 10);
        $time = substr($dt, 11, 8);
        $dow = (int)date('N', strtotime($date));
        $holiday = (bool)DB::value('SELECT 1 FROM pb_holidays WHERE holiday_date = :d', ['d' => $date]);
        $rows = DB::all('SELECT * FROM pb_court_rates WHERE is_active = 1 AND (court_id = :c OR court_id IS NULL)
                           AND (effective_from IS NULL OR effective_from <= :d) AND (effective_to IS NULL OR effective_to >= :d2)
                           AND start_time <= :t AND end_time > :t2
                         ORDER BY (court_id IS NULL), is_holiday DESC, priority DESC, id', ['c' => $courtId, 'd' => $date, 'd2' => $date, 't' => $time, 't2' => $time]);
        foreach ($rows as $r) {
            if ((int)$r['is_holiday'] === 1 && !$holiday) {
                continue;
            }
            if ((int)$r['is_holiday'] === 0 && !in_array((string)$dow, explode(',', (string)$r['days']), true)) {
                continue;
            }
            return $r;
        }
        return null;
    }

    /**
     * Price of court time. With a membership: its included hours first (free), then the member rate or discount.
     * Returns gross (regular rates), discount (member savings), rate names, member hours used.
     */
    public static function price(int $courtId, string $start, string $end, ?int $customerId = null, ?int $excludeResId = null): array
    {
        $slot = self::slot();
        $t = strtotime($start);
        $e = strtotime($end);
        $gross = 0.0;
        $memberPrice = 0.0;
        $names = [];
        $mem = $customerId ? self::membership($customerId, substr($start, 0, 10)) : null;
        $hoursLeft = $mem ? max(0, (float)$mem['hours_included'] - (float)$mem['hours_used'] + ($excludeResId ? (float)DB::value('SELECT COALESCE(SUM(hours),0) FROM pb_membership_usage WHERE reservation_id = :r', ['r' => $excludeResId]) : 0)) : 0;
        $freeHours = 0.0;
        while ($t < $e) {
            $dt = date('Y-m-d H:i:s', $t);
            $r = self::rateAt($courtId, $dt);
            if (!$r) {
                fail('No court rate covers ' . date('D M j, g:i A', $t) . '. Set the rates in Courts, Rates & Closures.');
            }
            $piece = (float)$r['hourly_rate'] * $slot / 60;
            $gross += $piece;
            $names[$r['name']] = true;
            if ($mem) {
                if ($hoursLeft >= $slot / 60 - 0.0001) {
                    $hoursLeft -= $slot / 60;
                    $freeHours += $slot / 60;
                } elseif ($r['member_rate'] !== null) {
                    $memberPrice += (float)$r['member_rate'] * $slot / 60;
                } else {
                    $memberPrice += $piece * (1 - (float)$mem['discount_pct'] / 100);
                }
            }
            $t += $slot * 60;
        }
        $gross = r2($gross);
        $disc = $mem ? r2($gross - $memberPrice) : 0.0;
        return ['gross' => $gross, 'discount' => max(0, $disc), 'net' => r2($gross - max(0, $disc)), 'rate_name' => implode(' + ', array_keys($names)),
            'member_hours' => $freeHours, 'membership' => $mem, 'hours' => ($e - strtotime($start)) / 3600];
    }

    public static function membership(int $customerId, string $date): ?array
    {
        return DB::row("SELECT m.*, p.discount_pct, p.coffee_discount_pct, p.advance_days, p.name AS plan_name FROM pb_memberships m JOIN pb_membership_plans p ON p.id = m.plan_id
                         WHERE m.customer_id = :c AND m.status = 'active' AND m.starts_on <= :d AND m.ends_on >= :d2 ORDER BY m.ends_on DESC LIMIT 1",
            ['c' => $customerId, 'd' => $date, 'd2' => $date]);
    }

    // ================================================================== availability

    /** Why a court cannot be booked for a period ('' = it can) */
    public static function problem(int $courtId, string $start, string $end, ?int $excludeResId = null, bool $staff = true, ?int $customerId = null, bool $extension = false): string
    {
        $court = self::court($courtId);
        if (!$court || $court['status'] === 'inactive') {
            return 'That court is not in service.';
        }
        $s = strtotime($start);
        $e = strtotime($end);
        $slot = self::slot();
        if ($e <= $s) {
            return 'The end must be after the start.';
        }
        $mins = ($e - $s) / 60;
        if ((int)date('i', $s) % $slot !== 0 || (int)$mins % $slot !== 0) {
            return 'Bookings start on the ' . $slot . '-minute marks and last a multiple of ' . $slot . ' minutes.';
        }
        if ($mins < (int)MB::setting('pb_min_minutes') && !$extension) {
            return 'The shortest booking is ' . MB::minutes((int)MB::setting('pb_min_minutes')) . '.';
        }
        if ($mins > (int)MB::setting('pb_max_minutes') && !$staff) {
            return 'The longest booking online is ' . MB::minutes((int)MB::setting('pb_max_minutes')) . '. Call us for longer events.';
        }
        if (!$excludeResId && !self::$allowPast && $s < MB::ts() - 60 * $slot) {
            return 'That time has already passed.';
        }
        $advance = (int)MB::setting('pb_advance_days');
        if ($customerId && ($m = self::membership($customerId, today()))) {
            $advance = max($advance, (int)$m['advance_days']);
        }
        if (!$staff && $s > strtotime('+' . $advance . ' days', MB::ts())) {
            return 'Bookings open ' . $advance . ' days ahead.';
        }
        $branch = $court['branch_id'] ? DB::row('SELECT open_time, close_time FROM mb_branches WHERE id = :b', ['b' => $court['branch_id']]) : null;
        if ($branch) {
            $open = strtotime(date('Y-m-d', $s) . ' ' . $branch['open_time']);
            $close = strtotime(date('Y-m-d', $s) . ' ' . $branch['close_time']);
            if ($s < $open || $e > $close) {
                return 'The courts are open from ' . date('g:i A', $open) . ' to ' . date('g:i A', $close) . '.';
            }
        }
        if ($court['status'] === 'maintenance' && $s < MB::ts() + 86400) {
            return 'That court is under maintenance.';
        }
        $cl = DB::row('SELECT * FROM pb_court_closures WHERE (court_id = :c OR court_id IS NULL) AND starts_at < :e AND ends_at > :s LIMIT 1',
            ['c' => $courtId, 's' => $start, 'e' => $end]);
        if ($cl) {
            return 'The court is closed then (' . $cl['reason'] . ', ' . MB::time($cl['starts_at']) . ' to ' . MB::time($cl['ends_at']) . ').';
        }
        $p = ['c' => $courtId, 's' => $start, 'e' => $end];
        $ex = '';
        if ($excludeResId) {
            $ex = ' AND reservation_id <> :x';
            $p['x'] = $excludeResId;
        }
        $taken = DB::value("SELECT reservation_id FROM pb_court_slots WHERE court_id = :c AND slot_at >= :s AND slot_at < :e $ex LIMIT 1", $p);
        if ($taken) {
            return 'Another booking (' . DB::value('SELECT ref_no FROM pb_reservations WHERE id = :id', ['id' => $taken]) . ') already has part of that time.';
        }
        return '';
    }

    /** The slots of a day for one court: [time => [state, ref, reservation id]] */
    public static function daySlots(int $courtId, string $date): array
    {
        $slot = self::slot();
        $court = self::court($courtId);
        $branch = $court && $court['branch_id'] ? DB::row('SELECT open_time, close_time FROM mb_branches WHERE id = :b', ['b' => $court['branch_id']]) : null;
        $open = strtotime($date . ' ' . ($branch['open_time'] ?? '06:00:00'));
        $close = strtotime($date . ' ' . ($branch['close_time'] ?? '22:00:00'));
        $taken = [];
        foreach (DB::all('SELECT s.slot_at, r.id, r.ref_no, r.status FROM pb_court_slots s JOIN pb_reservations r ON r.id = s.reservation_id
                           WHERE s.court_id = :c AND s.slot_at >= :a AND s.slot_at < :b', ['c' => $courtId, 'a' => $date . ' 00:00:00', 'b' => date('Y-m-d', strtotime($date . ' +1 day')) . ' 00:00:00']) as $r) {
            $taken[substr($r['slot_at'], 11, 5)] = $r;
        }
        $closures = DB::all('SELECT * FROM pb_court_closures WHERE (court_id = :c OR court_id IS NULL) AND starts_at < :b AND ends_at > :a',
            ['c' => $courtId, 'a' => $date . ' 00:00:00', 'b' => date('Y-m-d', strtotime($date . ' +1 day')) . ' 00:00:00']);
        $out = [];
        for ($t = $open; $t < $close; $t += $slot * 60) {
            $k = date('H:i', $t);
            $state = 'free';
            $res = $taken[$k] ?? null;
            if ($res) {
                $state = 'booked';
            } else {
                foreach ($closures as $c) {
                    if (strtotime($c['starts_at']) < $t + $slot * 60 && strtotime($c['ends_at']) > $t) {
                        $state = 'closed';
                    }
                }
                if ($t < MB::ts() - 60 * 5) {
                    $state = $state === 'free' ? 'past' : $state;
                }
            }
            $out[$k] = ['state' => $state, 'res' => $res];
        }
        return $out;
    }

    // ================================================================== booking

    /**
     * Books a court. $d: court_id, customer_id, start (Y-m-d H:i), minutes, players, channel, kind, notes,
     * confirm (staff: confirm now), coaching_hours, equipment [id => qty], discount, discount_note, visit_id, recurring_weeks.
     * Returns the reservation ids (one, or one per week of a recurring booking: all or none are saved).
     */
    public static function book(array $d): array
    {
        MB::requireEnabled('pb');
        $weeks = max(1, min(26, (int)($d['recurring_weeks'] ?? 1)));
        return DB::tx(function () use ($d, $weeks) {
            $ids = [];
            $group = $weeks > 1 ? 'RG-' . strtoupper(bin2hex(random_bytes(3))) : null;
            for ($w = 0; $w < $weeks; $w++) {
                $start = date('Y-m-d H:i:s', strtotime($d['start'] . ' +' . $w . ' week'));
                $ids[] = self::bookOne($d, $start, $group);
            }
            return $ids;
        });
    }

    private static function bookOne(array $d, string $start, ?string $group): int
    {
        $courtId = (int)$d['court_id'];
        $mins = (int)$d['minutes'];
        $end = date('Y-m-d H:i:s', strtotime($start) + $mins * 60);
        $staff = ($d['channel'] ?? 'walk_in') !== 'online';
        $customerId = (int)$d['customer_id'];
        // the court row is locked: two bookings of one court are worked out one after the other
        $court = DB::row('SELECT * FROM pb_courts WHERE id = :id FOR UPDATE', ['id' => $courtId]);
        if (!$court) {
            fail('Choose a court.');
        }
        if ($why = self::problem($courtId, $start, $end, null, $staff, $customerId)) {
            fail($court['name'] . ', ' . date('D M j g:i A', strtotime($start)) . ': ' . $why);
        }
        $players = max(1, (int)($d['players'] ?? 4));
        $price = self::price($courtId, $start, $end, $customerId);
        $hold = (int)MB::setting('pb_hold_minutes');
        $confirmNow = $staff && !empty($d['confirm']);
        $status = $confirmNow ? 'confirmed' : ($staff ? 'pending_payment' : 'held');
        $refNo = Seq::next('pb_reservation');
        $discount = r2($price['discount'] + max(0, (float)($d['discount'] ?? 0)));
        $depositPct = (float)MB::setting('pb_deposit_pct');
        $id = DB::insert('pb_reservations', [
            'ref_no' => $refNo, 'court_id' => $courtId, 'branch_id' => $court['branch_id'], 'customer_id' => $customerId,
            'channel' => $d['channel'] ?? 'walk_in', 'kind' => $d['kind'] ?? 'regular', 'starts_at' => $start, 'ends_at' => $end, 'players' => $players,
            'status' => $status, 'hold_expires_at' => $confirmNow ? null : date('Y-m-d H:i:s', MB::ts() + $hold * 60),
            'rate_name' => $price['rate_name'], 'court_amount' => $price['gross'], 'discount' => $discount,
            'discount_note' => trim(($price['discount'] > 0 ? 'Member (' . $price['membership']['plan_name'] . ')' : '') . (!empty($d['discount']) ? ' ' . ($d['discount_note'] ?? 'Discount') : '')) ?: null,
            'membership_id' => $price['membership']['id'] ?? null, 'visit_id' => $d['visit_id'] ?? null, 'recurring_group' => $group,
            'notes' => mb_substr((string)($d['notes'] ?? ''), 0, 255) ?: null, 'created_by' => Auth::id(),
        ]);
        // the slots: the unique key is the last word on double bookings
        $slot = self::slot();
        try {
            for ($t = strtotime($start); $t < strtotime($end); $t += $slot * 60) {
                DB::insert('pb_court_slots', ['court_id' => $courtId, 'slot_at' => date('Y-m-d H:i:s', $t), 'reservation_id' => $id]);
            }
        } catch (PDOException $e) {
            if ((string)($e->errorInfo[1] ?? '') === '1062') {
                fail($court['name'] . ' was just booked by someone else for part of that time. Choose another time.');
            }
            throw $e;
        }
        if ($price['member_hours'] > 0) {
            DB::insert('pb_membership_usage', ['membership_id' => $price['membership']['id'], 'reservation_id' => $id, 'hours' => $price['member_hours']]);
            DB::run('UPDATE pb_memberships SET hours_used = hours_used + :h WHERE id = :m', ['h' => $price['member_hours'], 'm' => $price['membership']['id']]);
        }
        // add-ons
        $extra = max(0, $players - (int)$court['capacity']);
        if ($extra > 0) {
            self::addCharge($id, 'extra_player', 'Extra players above ' . (int)$court['capacity'], $extra, MB::settingNum('pb_extra_player_fee'));
        }
        if (($ch = (float)($d['coaching_hours'] ?? 0)) > 0) {
            self::addCharge($id, 'coaching', 'Coaching', $ch, MB::settingNum('pb_coach_rate'));
        }
        foreach ((array)($d['equipment'] ?? []) as $eqId => $q) {
            if ((int)$q > 0) {
                self::rent($customerId, (int)$eqId, (int)$q, $id, false);
            }
        }
        self::recalc($id);
        $r = DB::row('SELECT total FROM pb_reservations WHERE id = :id', ['id' => $id]);
        DB::update('pb_reservations', ['deposit_required' => r2((float)$r['total'] * $depositPct / 100)], 'id = :id', ['id' => $id]);
        if ((float)$r['total'] <= 0.004 && $status !== 'confirmed') {
            // nothing to pay (membership hours): confirmed at once
            $status = 'confirmed';
            DB::update('pb_reservations', ['status' => 'confirmed', 'hold_expires_at' => null], 'id = :id', ['id' => $id]);
        }
        self::log(null, $id, null, $status, 'Booked (' . ($d['channel'] ?? 'walk_in') . ')');
        Billing::sync('pb_reservation', $id);
        Notify::send('pb', 'booking_new', 'New booking ' . $refNo . ': ' . $court['name'], MB::customerName($customerId) . ', ' . date('D M j, g:i A', strtotime($start)) . ' (' . MB::minutes($mins) . ')', 'pb.reservations', ['a' => 'view', 'id' => $id]);
        Audit::log('create', 'pb', 'reservation', $id, $refNo, ['page_key' => 'pb.reservations', 'amount' => $price['net'],
            'after' => ['court' => $court['name'], 'start' => $start, 'end' => $end, 'customer' => MB::customerName($customerId), 'status' => $status]]);
        return $id;
    }

    public static function addCharge(int $resId, string $kind, string $desc, float $qty, float $price): int
    {
        $id = DB::insert('pb_reservation_charges', ['reservation_id' => $resId, 'kind' => $kind, 'description' => mb_substr($desc, 0, 120), 'qty' => $qty,
            'unit_price' => r2($price), 'amount' => r2($qty * $price), 'created_by' => Auth::id()]);
        return $id;
    }

    /** Recomputes the totals of a booking from its court time and live charges */
    public static function recalc(int $resId): void
    {
        $r = DB::row('SELECT * FROM pb_reservations WHERE id = :id', ['id' => $resId]);
        $addons = (float)DB::value("SELECT COALESCE(SUM(amount),0) FROM pb_reservation_charges WHERE reservation_id = :r AND is_void = 0 AND kind IN ('coaching','equipment','extra_player','extension')", ['r' => $resId]);
        $fees = (float)DB::value("SELECT COALESCE(SUM(amount),0) FROM pb_reservation_charges WHERE reservation_id = :r AND is_void = 0 AND kind IN ('overtime','cancel_fee','no_show_fee','damage','other')", ['r' => $resId]);
        $courtPart = in_array($r['status'], ['cancelled', 'no_show', 'expired'], true) ? 0.0 : (float)$r['court_amount'] - (float)$r['discount'];
        if (in_array($r['status'], ['cancelled', 'no_show'], true)) {
            $addons = 0.0;
            $fees = (float)DB::value("SELECT COALESCE(SUM(amount),0) FROM pb_reservation_charges WHERE reservation_id = :r AND is_void = 0 AND kind IN ('cancel_fee','no_show_fee','damage')", ['r' => $resId]);
        }
        DB::update('pb_reservations', ['addons_amount' => r2($addons), 'fees_amount' => r2($fees), 'total' => r2($courtPart + $addons + $fees)], 'id = :id', ['id' => $resId]);
    }

    /** What a booking bills (Billing provider) */
    public static function billing(int $resId): ?array
    {
        $r = self::get($resId);
        if (!$r) {
            return null;
        }
        $when = date('M j, g:i A', strtotime($r['starts_at'])) . '-' . date('g:i A', strtotime($r['ends_at']));
        $hours = (strtotime($r['ends_at']) - strtotime($r['starts_at'])) / 3600;
        $charges = [];
        $feeOnly = in_array($r['status'], ['cancelled', 'no_show'], true);
        $billable = !in_array($r['status'], ['expired'], true);
        if (!$feeOnly && (float)$r['court_amount'] > 0) {
            $charges[] = ['desc' => $r['court_name'] . ' court time, ' . $when . ($r['rate_name'] ? ' (' . $r['rate_name'] . ')' : ''), 'qty' => round($hours, 2),
                'price' => round((float)$r['court_amount'] / $hours, 4), 'account' => self::account('court'), 'unit' => 'hr'];
            if ((float)$r['discount'] > 0) {
                $charges[] = ['kind' => 'discount', 'desc' => 'Discount' . ($r['discount_note'] ? ': ' . $r['discount_note'] : ''), 'qty' => 1, 'price' => -(float)$r['discount']];
            }
        }
        foreach (DB::all('SELECT * FROM pb_reservation_charges WHERE reservation_id = :r AND is_void = 0 ORDER BY id', ['r' => $resId]) as $c) {
            if ($feeOnly && !in_array($c['kind'], ['cancel_fee', 'no_show_fee', 'damage'], true)) {
                continue;
            }
            $charges[] = ['desc' => $c['description'], 'qty' => (float)$c['qty'], 'price' => (float)$c['unit_price'], 'account' => self::account($c['kind'])];
        }
        return ['business' => 'pb', 'branch_id' => $r['branch_id'], 'customer_id' => (int)$r['customer_id'], 'date' => substr($r['starts_at'], 0, 10),
            'ref' => $r['ref_no'], 'memo' => 'Booking ' . $r['ref_no'] . ': ' . $r['court_name'] . ', ' . $when, 'billable' => $billable, 'charges' => $charges,
            'deposit' => (float)$r['deposit_required'], 'refundable' => (int)MB::setting('pb_deposit_refundable'), 'visit_id' => $r['visit_id']];
    }

    /** Money came in: a held booking whose deposit is paid is confirmed */
    public static function afterPayment(int $resId): void
    {
        $r = DB::row('SELECT * FROM pb_reservations WHERE id = :id FOR UPDATE', ['id' => $resId]);
        if (!$r || !in_array($r['status'], ['held', 'pending_payment'], true)) {
            return;
        }
        $paid = Billing::paidOn('pb_reservation', $resId);
        $need = max(0.01, min((float)$r['deposit_required'], (float)$r['total']));
        if ($paid + 0.004 >= $need) {
            DB::update('pb_reservations', ['status' => 'confirmed', 'hold_expires_at' => null], 'id = :id', ['id' => $resId]);
            self::log(null, $resId, $r['status'], 'confirmed', 'Deposit received (' . money($paid) . ')');
            Notify::send('pb', 'booking_confirmed', 'Booking ' . $r['ref_no'] . ' confirmed', 'Deposit of ' . money($paid) . ' received.', 'pb.reservations', ['a' => 'view', 'id' => $resId]);
        }
    }

    // ================================================================== the life of a booking

    public static function log(?int $courtId, ?int $resId, ?string $old, string $new, string $note = ''): void
    {
        if (!$courtId && $resId) {
            $courtId = (int)DB::value('SELECT court_id FROM pb_reservations WHERE id = :id', ['id' => $resId]);
        }
        DB::insert('pb_status_log', ['court_id' => $courtId, 'reservation_id' => $resId, 'old_status' => $old, 'new_status' => $new,
            'note' => $note !== '' ? mb_substr($note, 0, 160) : null, 'user_id' => Auth::id()]);
    }

    private static function lockRes(int $id): array
    {
        $r = DB::row('SELECT * FROM pb_reservations WHERE id = :id FOR UPDATE', ['id' => $id]);
        if (!$r) {
            fail('Booking not found.');
        }
        return $r;
    }

    private static function setStatus(array $r, string $new, array $extra = [], string $note = ''): void
    {
        DB::update('pb_reservations', ['status' => $new] + $extra, 'id = :id', ['id' => $r['id']]);
        self::log((int)$r['court_id'], (int)$r['id'], $r['status'], $new, $note);
        Audit::log('status', 'pb', 'reservation', (int)$r['id'], $r['ref_no'], ['page_key' => 'pb.reservations',
            'changes' => [['field' => 'status', 'old' => $r['status'], 'new' => $new]], 'reason' => $note ?: null]);
    }

    public static function confirm(int $id): void
    {
        DB::tx(function () use ($id) {
            $r = self::lockRes($id);
            if (!in_array($r['status'], ['pending_payment', 'held'], true)) {
                fail('Only a booking waiting for payment can be confirmed.');
            }
            self::setStatus($r, 'confirmed', ['hold_expires_at' => null], 'Confirmed by staff (to be paid at the counter)');
            Billing::sync('pb_reservation', $id);
        });
    }

    public static function checkIn(int $id): void
    {
        DB::tx(function () use ($id) {
            $r = self::lockRes($id);
            if (!in_array($r['status'], ['confirmed', 'pending_payment'], true)) {
                fail('Only a confirmed booking can be checked in.');
            }
            if (strtotime($r['starts_at']) > MB::ts() + 45 * 60) {
                fail('Check-in opens 45 minutes before the start (' . MB::time($r['starts_at']) . ').');
            }
            if (strtotime($r['ends_at']) < MB::ts()) {
                fail('This booking has already ended.');
            }
            // someone still on the court (overtime) blocks the next check-in
            $busy = DB::value("SELECT ref_no FROM pb_reservations WHERE court_id = :c AND id <> :id AND status IN ('checked_in','in_progress')", ['c' => $r['court_id'], 'id' => $id]);
            if ($busy) {
                fail('Booking ' . $busy . ' is still on the court. Check it out first.');
            }
            $new = strtotime($r['starts_at']) <= MB::ts() ? 'in_progress' : 'checked_in';
            self::setStatus($r, $new, ['checked_in_at' => MB::now(), 'hold_expires_at' => null], 'Players arrived');
            DB::update('pb_courts', ['floor_state' => 'ready', 'floor_state_at' => MB::now()], 'id = :id', ['id' => $r['court_id']]);
            Billing::sync('pb_reservation', $id);
        });
    }

    /** Booked time starts: a checked-in booking becomes "in progress" (done by the board and on opening the booking) */
    public static function tick(): void
    {
        foreach (DB::all("SELECT * FROM pb_reservations WHERE status = 'checked_in' AND starts_at <= NOW()") as $r) {
            DB::update('pb_reservations', ['status' => 'in_progress'], 'id = :id AND status = :s', ['id' => $r['id'], 's' => 'checked_in']);
            self::log((int)$r['court_id'], (int)$r['id'], 'checked_in', 'in_progress', 'Booked time started');
        }
        DB::run("UPDATE pb_courts SET floor_state = 'ready' WHERE floor_state = 'cleaning' AND floor_state_at < NOW() - INTERVAL " . (int)MB::setting('pb_turnover_minutes') . ' MINUTE');
    }

    /** More time on the court, only when the next slots are free */
    public static function extend(int $id, int $minutes): void
    {
        DB::tx(function () use ($id, $minutes) {
            $r = self::lockRes($id);
            DB::row('SELECT id FROM pb_courts WHERE id = :c FOR UPDATE', ['c' => $r['court_id']]);
            if (!in_array($r['status'], ['confirmed', 'checked_in', 'in_progress'], true)) {
                fail('Only a confirmed or running booking can be extended.');
            }
            $slot = self::slot();
            if ($minutes <= 0 || $minutes % $slot !== 0) {
                fail('Extend by ' . $slot . ', ' . ($slot * 2) . ' or more minutes in steps of ' . $slot . '.');
            }
            $from = $r['ends_at'];
            $to = date('Y-m-d H:i:s', strtotime($from) + $minutes * 60);
            if ($why = self::problem((int)$r['court_id'], $from, $to, $id, true, null, true)) {
                fail('Cannot extend: ' . $why);
            }
            try {
                for ($t = strtotime($from); $t < strtotime($to); $t += $slot * 60) {
                    DB::insert('pb_court_slots', ['court_id' => $r['court_id'], 'slot_at' => date('Y-m-d H:i:s', $t), 'reservation_id' => $id]);
                }
            } catch (PDOException $e) {
                if ((string)($e->errorInfo[1] ?? '') === '1062') {
                    fail('Cannot extend: the next slot was just booked.');
                }
                throw $e;
            }
            $price = self::price((int)$r['court_id'], $from, $to, (int)$r['customer_id']);
            self::addCharge($id, 'extension', 'Extension ' . date('g:i', strtotime($from)) . '-' . date('g:i A', strtotime($to)) . ' (' . $price['rate_name'] . ')',
                round($minutes / 60, 2), round($price['net'] / ($minutes / 60), 4));
            DB::update('pb_reservations', ['ends_at' => $to], 'id = :id', ['id' => $id]);
            self::recalc($id);
            self::log((int)$r['court_id'], $id, $r['status'], $r['status'], 'Extended by ' . MB::minutes($minutes));
            Billing::sync('pb_reservation', $id, 'Extended by ' . MB::minutes($minutes));
        });
    }

    /** Players leave: overtime past the grace period is charged, the court goes to cleaning */
    public static function checkOut(int $id, bool $waiveOvertime = false): void
    {
        DB::tx(function () use ($id, $waiveOvertime) {
            $r = self::lockRes($id);
            if (!in_array($r['status'], ['checked_in', 'in_progress'], true)) {
                fail('Only a booking on the court can be checked out.');
            }
            $over = (int)floor((MB::ts() - strtotime($r['ends_at'])) / 60);
            $grace = (int)MB::setting('pb_overtime_grace');
            $slot = self::slot();
            $otMins = 0;
            if ($over > $grace && !$waiveOvertime) {
                $otMins = (int)(ceil($over / $slot) * $slot);
                $rate = self::rateAt((int)$r['court_id'], $r['ends_at']);
                $hourly = $rate ? (float)$rate['hourly_rate'] : 0;
                self::addCharge($id, 'overtime', 'Overtime ' . $over . ' min (charged ' . MB::minutes($otMins) . ')', round($otMins / 60, 2), $hourly);
            }
            // time not used is given back to the schedule
            DB::run('DELETE FROM pb_court_slots WHERE reservation_id = :r AND slot_at >= :n', ['r' => $id, 'n' => date('Y-m-d H:i:s', (int)(ceil(MB::ts() / ($slot * 60)) * $slot * 60))]);
            self::setStatus($r, 'completed', ['checked_out_at' => MB::now(), 'overtime_minutes' => max(0, $over)],
                'Checked out' . ($otMins ? ', overtime charged' : ($over > $grace ? ', overtime waived' : '')));
            DB::update('pb_courts', ['floor_state' => 'cleaning', 'floor_state_at' => MB::now()], 'id = :id', ['id' => $r['court_id']]);
            self::log((int)$r['court_id'], null, 'occupied', 'cleaning', 'Turnover after ' . $r['ref_no']);
            foreach (DB::column("SELECT id FROM pb_equipment_rentals WHERE reservation_id = :r AND status = 'out'", ['r' => $id]) as $rid) {
                Notify::send('pb', 'rental_open', 'Equipment still out after ' . $r['ref_no'], 'Record the return of rental ' . DB::value('SELECT rental_no FROM pb_equipment_rentals WHERE id = :i', ['i' => $rid]), 'pb.rentals');
            }
            self::recalc($id);
            Billing::sync('pb_reservation', $id, 'Checked out');
            if ($otMins) {
                Notify::send('pb', 'overtime', $r['ref_no'] . ' ran ' . $over . ' min over', 'Overtime added to the invoice.', 'pb.reservations', ['a' => 'view', 'id' => $id]);
            }
        });
    }

    /** The cancellation fee under the policy */
    public static function cancelFee(array $r): float
    {
        $hours = (strtotime($r['starts_at']) - MB::ts()) / 3600;
        if ($hours >= (float)MB::setting('pb_cancel_free_hours')) {
            return 0.0;
        }
        return r2(((float)$r['court_amount'] - (float)$r['discount']) * (float)MB::setting('pb_cancel_fee_pct') / 100);
    }

    public static function cancel(int $id, string $reason, bool $waiveFee = false): void
    {
        DB::tx(function () use ($id, $reason, $waiveFee) {
            $r = self::lockRes($id);
            if (!in_array($r['status'], ['pending_payment', 'held', 'confirmed'], true)) {
                fail('This booking cannot be cancelled now (it is ' . MB::statusText($r['status']) . ').');
            }
            if (trim($reason) === '') {
                fail('Enter the reason for the cancellation.');
            }
            $fee = in_array($r['status'], ['held', 'pending_payment'], true) && Billing::paidOn('pb_reservation', $id) <= 0 ? 0.0 : self::cancelFee($r);
            if ($fee > 0 && !$waiveFee) {
                self::addCharge($id, 'cancel_fee', 'Cancellation fee (' . MB::setting('pb_cancel_fee_pct') . '% within ' . MB::setting('pb_cancel_free_hours') . ' h)', 1, $fee);
            }
            self::release($id);
            self::setStatus($r, 'cancelled', ['cancel_reason' => mb_substr($reason, 0, 255), 'cancelled_at' => MB::now(), 'cancelled_by' => Auth::id(), 'hold_expires_at' => null],
                $reason . ($fee > 0 ? ($waiveFee ? ' (fee waived)' : ' (fee ' . money($fee) . ')') : ''));
            self::recalc($id);
            Billing::sync('pb_reservation', $id, 'Cancelled: ' . $reason);
            Notify::send('pb', 'booking_cancelled', 'Booking ' . $r['ref_no'] . ' cancelled', $reason, 'pb.reservations', ['a' => 'view', 'id' => $id]);
        });
    }

    public static function noShow(int $id, bool $waiveFee = false): void
    {
        DB::tx(function () use ($id, $waiveFee) {
            $r = self::lockRes($id);
            if (!in_array($r['status'], ['confirmed', 'pending_payment'], true)) {
                fail('Only a confirmed booking can be marked as a no-show.');
            }
            if (strtotime($r['starts_at']) + (int)MB::setting('pb_overtime_grace') * 60 > MB::ts()) {
                fail('A no-show can be recorded only after the start time (' . MB::time($r['starts_at']) . ') plus the grace period.');
            }
            $fee = r2(((float)$r['court_amount'] - (float)$r['discount']) * (float)MB::setting('pb_no_show_fee_pct') / 100);
            if ($fee > 0 && !$waiveFee) {
                self::addCharge($id, 'no_show_fee', 'No-show fee (' . MB::setting('pb_no_show_fee_pct') . '%)', 1, $fee);
            }
            self::release($id, true);
            self::setStatus($r, 'no_show', [], 'Players did not arrive' . ($waiveFee ? ' (fee waived)' : ''));
            self::recalc($id);
            Billing::sync('pb_reservation', $id, 'No show');
        });
    }

    /** Frees the slots (from now on when $futureOnly), returns rentals, gives back membership hours */
    private static function release(int $id, bool $futureOnly = false): void
    {
        if ($futureOnly) {
            DB::run('DELETE FROM pb_court_slots WHERE reservation_id = :r AND slot_at >= :n', ['r' => $id, 'n' => MB::now()]);
        } else {
            DB::run('DELETE FROM pb_court_slots WHERE reservation_id = :r', ['r' => $id]);
        }
        $u = DB::row('SELECT * FROM pb_membership_usage WHERE reservation_id = :r', ['r' => $id]);
        if ($u) {
            DB::run('UPDATE pb_memberships SET hours_used = GREATEST(0, hours_used - :h) WHERE id = :m', ['h' => $u['hours'], 'm' => $u['membership_id']]);
            DB::run('DELETE FROM pb_membership_usage WHERE id = :id', ['id' => $u['id']]);
        }
        foreach (DB::all("SELECT * FROM pb_equipment_rentals WHERE reservation_id = :r AND status = 'out'", ['r' => $id]) as $rent) {
            self::returnRental((int)$rent['id'], (int)$rent['qty'], 0, 0, 0, 'Returned with the cancellation', true);
        }
        DB::run("UPDATE pb_reservation_charges SET is_void = 1 WHERE reservation_id = :r AND kind = 'equipment'", ['r' => $id]);
    }

    /** Moves a booking to another court or time (priced again at the rates of the new time) */
    public static function reschedule(int $id, int $courtId, string $start, int $minutes, string $reason): void
    {
        DB::tx(function () use ($id, $courtId, $start, $minutes, $reason) {
            $r = self::lockRes($id);
            if (!in_array($r['status'], ['pending_payment', 'held', 'confirmed'], true)) {
                fail('Only a booking that has not started can be moved.');
            }
            $ids = array_unique([(int)$r['court_id'], $courtId]);
            sort($ids);
            foreach ($ids as $c) {
                DB::row('SELECT id FROM pb_courts WHERE id = :c FOR UPDATE', ['c' => $c]);
            }
            $end = date('Y-m-d H:i:s', strtotime($start) + $minutes * 60);
            if ($why = self::problem($courtId, $start, $end, $id, true, (int)$r['customer_id'])) {
                fail('Cannot move it there: ' . $why);
            }
            self::release($id);
            $slot = self::slot();
            try {
                for ($t = strtotime($start); $t < strtotime($end); $t += $slot * 60) {
                    DB::insert('pb_court_slots', ['court_id' => $courtId, 'slot_at' => date('Y-m-d H:i:s', $t), 'reservation_id' => $id]);
                }
            } catch (PDOException $e) {
                if ((string)($e->errorInfo[1] ?? '') === '1062') {
                    fail('That time was just booked by someone else.');
                }
                throw $e;
            }
            $price = self::price($courtId, $start, $end, (int)$r['customer_id'], $id);
            if ($price['member_hours'] > 0) {
                DB::insert('pb_membership_usage', ['membership_id' => $price['membership']['id'], 'reservation_id' => $id, 'hours' => $price['member_hours']]);
                DB::run('UPDATE pb_memberships SET hours_used = hours_used + :h WHERE id = :m', ['h' => $price['member_hours'], 'm' => $price['membership']['id']]);
            }
            $court = self::court($courtId);
            DB::update('pb_reservations', ['court_id' => $courtId, 'branch_id' => $court['branch_id'], 'starts_at' => $start, 'ends_at' => $end,
                'court_amount' => $price['gross'], 'discount' => $price['discount'], 'rate_name' => $price['rate_name'], 'membership_id' => $price['membership']['id'] ?? null],
                'id = :id', ['id' => $id]);
            self::recalc($id);
            self::log($courtId, $id, $r['status'], $r['status'], 'Moved from ' . $r['starts_at'] . ' to ' . $start . ': ' . $reason);
            Audit::log('edit', 'pb', 'reservation', $id, $r['ref_no'], ['page_key' => 'pb.reservations', 'reason' => $reason,
                'changes' => [['field' => 'court/time', 'old' => $r['court_id'] . ' ' . $r['starts_at'], 'new' => $courtId . ' ' . $start]]]);
            Billing::sync('pb_reservation', $id, 'Moved: ' . $reason);
        });
    }

    /** Holds that ran out of time are released (unless a payment is waiting to be verified) */
    public static function releaseExpiredHolds(): int
    {
        $n = 0;
        foreach (DB::all("SELECT r.id FROM pb_reservations r WHERE r.status IN ('held','pending_payment') AND r.hold_expires_at IS NOT NULL AND r.hold_expires_at < NOW()
                           AND NOT EXISTS (SELECT 1 FROM bl_invoices i JOIN bl_allocations a ON a.invoice_id = i.id JOIN bl_tenders t ON t.id = a.tender_id
                                            WHERE i.source_type = 'pb_reservation' AND i.source_id = r.id AND t.status = 'pending_review')") as $row) {
            DB::tx(function () use ($row, &$n) {
                $r = self::lockRes((int)$row['id']);
                if (!in_array($r['status'], ['held', 'pending_payment'], true)) {
                    return;
                }
                self::release((int)$r['id']);
                self::setStatus($r, 'expired', ['hold_expires_at' => null], 'Hold ran out before payment');
                self::recalc((int)$r['id']);
                Billing::sync('pb_reservation', (int)$r['id'], 'Hold expired');
                $n++;
            });
        }
        return $n;
    }

    // ================================================================== what each court is doing now

    public static function board(?int $branchId = null): array
    {
        self::tick();
        $now = MB::now();
        $out = [];
        foreach (self::courts($branchId, false) as $c) {
            if ($c['status'] === 'inactive') {
                continue;
            }
            $current = DB::row("SELECT r.*, cu.name AS customer_name FROM pb_reservations r JOIN customers cu ON cu.id = r.customer_id
                                 WHERE r.court_id = :c AND r.status IN ('checked_in','in_progress') ORDER BY r.starts_at LIMIT 1", ['c' => $c['id']]);
            $due = DB::row("SELECT r.*, cu.name AS customer_name FROM pb_reservations r JOIN customers cu ON cu.id = r.customer_id
                             WHERE r.court_id = :c AND r.status IN ('confirmed','held','pending_payment') AND r.ends_at > :n ORDER BY r.starts_at LIMIT 1", ['c' => $c['id'], 'n' => $now]);
            $closure = DB::row('SELECT * FROM pb_court_closures WHERE (court_id = :c OR court_id IS NULL) AND starts_at <= :n AND ends_at > :n2 ORDER BY id LIMIT 1',
                ['c' => $c['id'], 'n' => $now, 'n2' => $now]);
            $state = 'available';
            if ($c['status'] === 'maintenance' || ($closure && $closure['kind'] === 'maintenance')) {
                $state = 'maintenance';
            } elseif ($closure) {
                $state = 'closed';
            } elseif ($current) {
                $state = 'occupied';
            } elseif ($c['floor_state'] === 'cleaning') {
                $state = 'cleaning';
            } elseif ($due && strtotime($due['starts_at']) <= MB::ts() + 30 * 60) {
                $state = 'reserved';
            }
            $paid = $current ? Billing::paidOn('pb_reservation', (int)$current['id']) : 0;
            $out[] = ['court' => $c, 'state' => $state, 'current' => $current, 'next' => $due, 'closure' => $closure,
                'balance' => $current ? max(0, (float)$current['total'] - $paid) : 0.0];
        }
        return $out;
    }

    // ================================================================== equipment rentals

    public static function rent(int $customerId, int $equipmentId, int $qty, ?int $resId = null, bool $sync = true): int
    {
        return DB::tx(function () use ($customerId, $equipmentId, $qty, $resId, $sync) {
            $e = DB::row('SELECT * FROM pb_equipment WHERE id = :id FOR UPDATE', ['id' => $equipmentId]);
            if (!$e || !(int)$e['is_active']) {
                fail('Choose the equipment.');
            }
            $free = (int)$e['qty_total'] - (int)$e['qty_out'] - (int)$e['qty_damaged'];
            if ($qty < 1 || $qty > $free) {
                fail($e['name'] . ': only ' . $free . ' available.');
            }
            $no = Seq::next('pb_rental');
            $id = DB::insert('pb_equipment_rentals', ['rental_no' => $no, 'reservation_id' => $resId, 'customer_id' => $customerId, 'equipment_id' => $equipmentId,
                'qty' => $qty, 'fee' => r2($qty * (float)$e['rental_fee']), 'status' => 'out', 'out_at' => MB::now(), 'created_by' => Auth::id()]);
            DB::run('UPDATE pb_equipment SET qty_out = qty_out + :q WHERE id = :id', ['q' => $qty, 'id' => $equipmentId]);
            DB::insert('pb_equipment_moves', ['equipment_id' => $equipmentId, 'move' => 'out', 'qty' => -$qty, 'rental_id' => $id, 'note' => $no, 'user_id' => Auth::id()]);
            if ($resId) {
                self::addCharge($resId, 'equipment', $e['name'] . ' rental (' . $no . ')', $qty, (float)$e['rental_fee']);
                if ($sync) {
                    self::recalc($resId);
                    Billing::sync('pb_reservation', $resId);
                }
            } elseif ($sync) {
                Billing::sync('pb_rental', $id);
            }
            return $id;
        });
    }

    public static function returnRental(int $rentalId, int $qtyBack, int $qtyDamaged, int $qtyLost, float $damageFee, string $note, bool $quiet = false): void
    {
        DB::tx(function () use ($rentalId, $qtyBack, $qtyDamaged, $qtyLost, $damageFee, $note, $quiet) {
            $r = DB::row('SELECT * FROM pb_equipment_rentals WHERE id = :id FOR UPDATE', ['id' => $rentalId]);
            if (!$r || $r['status'] !== 'out') {
                fail('This rental is not out.');
            }
            if ($qtyBack + $qtyDamaged + $qtyLost !== (int)$r['qty']) {
                fail('Returned, damaged and lost must add up to ' . (int)$r['qty'] . '.');
            }
            $e = DB::row('SELECT * FROM pb_equipment WHERE id = :id FOR UPDATE', ['id' => $r['equipment_id']]);
            DB::run('UPDATE pb_equipment SET qty_out = qty_out - :q, qty_damaged = qty_damaged + :d, qty_total = qty_total - :l WHERE id = :id',
                ['q' => $r['qty'], 'd' => $qtyDamaged, 'l' => $qtyLost, 'id' => $e['id']]);
            foreach ([['return', $qtyBack], ['damaged', $qtyDamaged], ['lost', $qtyLost]] as [$mv, $q]) {
                if ($q > 0) {
                    DB::insert('pb_equipment_moves', ['equipment_id' => $e['id'], 'move' => $mv, 'qty' => $mv === 'return' ? $q : 0, 'rental_id' => $rentalId,
                        'note' => mb_substr($r['rental_no'] . ' ' . $note, 0, 160), 'user_id' => Auth::id()]);
                }
            }
            $fee = r2($damageFee + $qtyLost * (float)$e['replacement_fee']);
            DB::update('pb_equipment_rentals', ['status' => $qtyLost ? 'lost' : ($qtyDamaged ? 'damaged' : 'returned'), 'qty_returned' => $qtyBack,
                'damage_fee' => $fee, 'returned_at' => MB::now(), 'note' => mb_substr($note, 0, 160) ?: null], 'id = :id', ['id' => $rentalId]);
            if ($fee > 0) {
                $desc = $e['name'] . ' ' . ($qtyLost ? 'lost (' . $qtyLost . ')' : 'damaged') . ', ' . $r['rental_no'];
                if ($r['reservation_id']) {
                    self::addCharge((int)$r['reservation_id'], 'damage', $desc, 1, $fee);
                }
            }
            if (!$quiet) {
                if ($r['reservation_id']) {
                    self::recalc((int)$r['reservation_id']);
                    Billing::sync('pb_reservation', (int)$r['reservation_id']);
                } else {
                    Billing::sync('pb_rental', $rentalId);
                }
            }
        });
    }

    /** A rental not tied to a booking (Billing provider) */
    public static function rentalBilling(int $id): ?array
    {
        $r = DB::row('SELECT r.*, e.name AS equipment, e.rental_fee FROM pb_equipment_rentals r JOIN pb_equipment e ON e.id = r.equipment_id WHERE r.id = :id', ['id' => $id]);
        if (!$r || $r['reservation_id']) {
            return null;
        }
        $charges = [['desc' => $r['equipment'] . ' rental', 'qty' => (int)$r['qty'], 'price' => (float)$r['rental_fee'], 'account' => self::account('equipment')]];
        if ((float)$r['damage_fee'] > 0) {
            $charges[] = ['desc' => $r['equipment'] . ' damage / loss', 'qty' => 1, 'price' => (float)$r['damage_fee'], 'account' => self::account('damage')];
        }
        return ['business' => 'pb', 'branch_id' => null, 'customer_id' => (int)$r['customer_id'], 'date' => substr($r['out_at'], 0, 10), 'ref' => $r['rental_no'],
            'memo' => 'Equipment rental ' . $r['rental_no'], 'billable' => true, 'charges' => $charges];
    }

    // ================================================================== memberships

    public static function sellMembership(int $customerId, int $planId, string $startsOn, ?int $renewFrom = null): int
    {
        MB::requireEnabled('pb');
        return DB::tx(function () use ($customerId, $planId, $startsOn, $renewFrom) {
            $plan = DB::row('SELECT * FROM pb_membership_plans WHERE id = :id AND is_active = 1', ['id' => $planId]);
            if (!$plan) {
                fail('Choose a membership plan.');
            }
            if (!valid_date($startsOn)) {
                fail('Enter the start date.');
            }
            if (DB::value('SELECT is_walk_in FROM mb_customer_profiles WHERE customer_id = :c', ['c' => $customerId])) {
                fail('A membership needs the member\'s own profile, not the walk-in profile.');
            }
            $ends = date('Y-m-d', strtotime($startsOn . ($plan['period'] === 'annual' ? ' +1 year' : ' +1 month') . ' -1 day'));
            $id = DB::insert('pb_memberships', ['member_no' => Seq::next('pb_member'), 'customer_id' => $customerId, 'plan_id' => $planId, 'starts_on' => $startsOn,
                'ends_on' => $ends, 'price' => $plan['price'], 'hours_included' => $plan['included_hours'], 'status' => 'active', 'renewed_from_id' => $renewFrom,
                'created_by' => Auth::id()]);
            DB::run("UPDATE mb_customer_profiles SET classification = 'member' WHERE customer_id = :c AND classification = 'regular'", ['c' => $customerId]);
            Billing::sync('pb_membership', $id);
            Audit::log('create', 'pb', 'membership', $id, (string)DB::value('SELECT member_no FROM pb_memberships WHERE id = :id', ['id' => $id]), ['page_key' => 'pb.memberships', 'amount' => $plan['price']]);
            return $id;
        });
    }

    public static function membershipBilling(int $id): ?array
    {
        $m = DB::row('SELECT m.*, p.name AS plan, p.period FROM pb_memberships m JOIN pb_membership_plans p ON p.id = m.plan_id WHERE m.id = :id', ['id' => $id]);
        if (!$m) {
            return null;
        }
        return ['business' => 'pb', 'branch_id' => null, 'customer_id' => (int)$m['customer_id'], 'date' => $m['starts_on'], 'ref' => $m['member_no'],
            'memo' => 'Membership ' . $m['member_no'] . ': ' . $m['plan'], 'billable' => $m['status'] !== 'cancelled',
            'charges' => [['desc' => $m['plan'] . ' membership, ' . fdate($m['starts_on']) . ' to ' . fdate($m['ends_on']), 'qty' => 1, 'price' => (float)$m['price'], 'account' => self::account('membership')]]];
    }

    public static function expireMemberships(): void
    {
        DB::run("UPDATE pb_memberships SET status = 'expired' WHERE status = 'active' AND ends_on < CURDATE()");
    }
}
