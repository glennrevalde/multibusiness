<?php
declare(strict_types=1);

/**
 * The three businesses and what they share: which business a user may work with, branches, the settings of the
 * operations side, the walk-in customer, status labels, numbering and one-time request keys.
 *
 * Every business is an accounting class (its own profit and loss) with a stock location and an income account,
 * kept in mb_businesses. Nothing here posts to the books; Billing and StockUse do, through Txn::save.
 */
final class MB
{
    public const BIZ = ['pb' => 'Pickleball', 'cw' => 'Carwash', 'cf' => 'Coffee Shop'];
    public const ICON = ['pb' => 'grid-3x2-gap', 'cw' => 'droplet-half', 'cf' => 'cup-hot'];

    /** settings of the operations side, with their defaults (kept in the settings table as mb_<key>) */
    public const SETTINGS = [
        'vat_registered'      => '1',     // the businesses charge VAT
        'prices_include_vat'  => '1',     // menu and rate prices already include VAT
        'pb_slot_minutes'     => '30',
        'pb_min_minutes'      => '60',
        'pb_max_minutes'      => '240',
        'pb_advance_days'     => '14',
        'pb_hold_minutes'     => '15',    // a booking started online is held this long for payment
        'pb_deposit_pct'      => '50',    // deposit asked to confirm a booking
        'pb_deposit_refundable' => '1',
        'pb_cancel_free_hours' => '24',   // free cancellation up to this many hours before the start
        'pb_cancel_fee_pct'   => '50',    // fee (percent of court time) when cancelled later
        'pb_no_show_fee_pct'  => '100',
        'pb_turnover_minutes' => '10',    // cleaning between games
        'pb_extra_player_fee' => '100',   // per player above the court's capacity
        'pb_coach_rate'       => '800',   // coaching add-on, per hour
        'pb_overtime_grace'   => '10',    // minutes before overtime is charged
        'cw_open_bays_first'  => '1',
        'cf_guest_checkout'   => '1',
        'cf_pickup_lead_minutes' => '15',
        'cf_loyalty_peso_per_point' => '50', // one point per this many pesos spent
        'cf_loyalty_point_value' => '1',     // pesos a point is worth when redeemed
        'cf_birthday_points'  => '50',
        'cf_max_redeem_pct'   => '50',       // at most this share of an order can be paid with points
        'default_float'       => '2000',     // starting cash suggested when a drawer is opened
        'hr_late_grace'       => '10',       // minutes after the shift start before a time-in counts as late
        'usage_approval_amount' => '1000',   // wastage worth more than this waits for a manager
        'wastage_account_code' => '5500',    // account charged with wastage and spoilage
        'receipt_width'       => '80',       // 58, 80 or a4
        'receipt_footer'      => 'Thank you! This is not an official receipt unless stated by the BIR permit printed above.',
        'receipt_permit'      => '',         // BIR permit / accreditation line, printed only when filled in
        'bank_account_code'   => '1010',     // where bank transfers land
        'gateway_enabled'     => '0',
        'gateway_secret'      => '',         // shared secret for the payment gateway callback signature
        'notify_email'        => '0',
        'notify_sms'          => '0',
        'online_booking'      => '1',
        'online_ordering'     => '1',
        'public_company_code' => '',
        'pay_instructions'    => "GCash or Maya: 0917 555 0142 (Clubhouse Sports & Leisure Hub)\nBank transfer: BPI 0123-4567-89, Clubhouse Sports & Leisure Hub Inc.",
    ];

    /** the clock of the operations side: real time, or a moment set by the sample data and the tests */
    public static ?int $clock = null;

    public static function ts(): int
    {
        return self::$clock ?? time();
    }

    public static function now(): string
    {
        return date('Y-m-d H:i:s', self::ts());
    }

    /** Moves the clock (PHP and the database session alike); null goes back to real time */
    public static function setClock(?int $ts): void
    {
        self::$clock = $ts;
        $GLOBALS['APP_CLOCK'] = $ts;
        DB::run($ts ? 'SET timestamp = ' . (int)$ts : 'SET timestamp = DEFAULT');
    }

    private static ?array $biz = null;
    private static array $scopeCache = [];
    private static ?bool $ready = null;

    public static function reset(): void
    {
        self::$biz = null;
        self::$scopeCache = [];
        self::$ready = null;
    }

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                DB::value('SELECT COUNT(*) FROM mb_businesses WHERE 1 = 0');
                self::$ready = true;
            } catch (Throwable $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    // ------------------------------------------------------------------ settings

    public static function setting(string $key): string
    {
        return Settings::get('mb_' . $key, self::SETTINGS[$key] ?? '');
    }

    public static function settingNum(string $key): float
    {
        return (float)self::setting($key);
    }

    // ------------------------------------------------------------------ businesses

    public static function businesses(): array
    {
        if (self::$biz === null) {
            self::$biz = [];
            if (self::ready()) {
                foreach (DB::all('SELECT * FROM mb_businesses ORDER BY sort_order, id') as $b) {
                    self::$biz[$b['code']] = $b;
                }
            }
        }
        return self::$biz;
    }

    public static function biz(string $code): ?array
    {
        return self::businesses()[$code] ?? null;
    }

    public static function name(?string $code): string
    {
        return $code ? (self::biz($code)['name'] ?? self::BIZ[$code] ?? $code) : 'All businesses';
    }

    public static function enabled(string $code): bool
    {
        return (int)(self::biz($code)['is_enabled'] ?? 0) === 1;
    }

    public static function classId(string $code): ?int
    {
        $c = self::biz($code)['class_id'] ?? null;
        return $c ? (int)$c : null;
    }

    public static function siteId(string $code): ?int
    {
        $s = self::biz($code)['site_id'] ?? null;
        return $s ? (int)$s : null;
    }

    /** Which businesses a user may work with: their scope rows, or every business when they have none */
    public static function allowed(?int $userId = null): array
    {
        $userId ??= Auth::id();
        if (!$userId) {
            return [];
        }
        if (isset(self::$scopeCache[$userId])) {
            return self::$scopeCache[$userId];
        }
        $all = array_keys(self::businesses());
        if (Access::isAdmin($userId)) {
            return self::$scopeCache[$userId] = $all;
        }
        $rows = DB::column('SELECT DISTINCT business FROM mb_user_scopes WHERE user_id = :u', ['u' => $userId]);
        return self::$scopeCache[$userId] = $rows ? array_values(array_intersect($all, $rows)) : $all;
    }

    public static function can(string $code, ?int $userId = null): bool
    {
        return in_array($code, self::allowed($userId), true);
    }

    /** Stops the request when the user may not work with this business (checked on every action, not only in menus) */
    public static function requireBiz(string $code): void
    {
        if (!self::can($code)) {
            Audit::log('access_denied', 'mbs', 'business', null, $code, ['page_key' => $GLOBALS['CURRENT_PAGE'] ?? '', 'reason' => 'Not assigned to ' . self::name($code)]);
            Access::denyPage((string)($GLOBALS['CURRENT_PAGE'] ?? 'home.dashboard'));
        }
    }

    /** Stops new work in a business that was switched off (its records stay readable) */
    public static function requireEnabled(string $code): void
    {
        if (!self::enabled($code)) {
            fail(self::name($code) . ' is switched off in Business Settings. Its records can still be viewed, but no new work can be recorded.');
        }
    }

    /** Business filter value from the query string, limited to what the user may see */
    public static function bizFilter(string $param = 'biz'): ?string
    {
        $b = (string)g($param);
        return $b !== '' && self::can($b) ? $b : null;
    }

    /** SQL condition limiting a column holding a business code to the user's businesses */
    public static function bizCond(string $col, array &$params, string $tag = 'mbz'): string
    {
        $allowed = self::allowed();
        if (count($allowed) === count(self::businesses())) {
            return '1 = 1';
        }
        [$in, $p] = DB::in($tag, $allowed ?: ['--']);
        $params += $p;
        return "$col IN $in";
    }

    // ------------------------------------------------------------------ branches

    public static function branches(bool $activeOnly = true): array
    {
        if (!self::ready()) {
            return [];
        }
        return DB::pairs('SELECT id, name FROM mb_branches' . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY id');
    }

    public static function defaultBranch(): ?int
    {
        $id = self::ready() ? DB::value('SELECT id FROM mb_branches WHERE is_active = 1 ORDER BY id LIMIT 1') : null;
        return $id ? (int)$id : null;
    }

    public static function branchName($id): string
    {
        static $names = null;
        $names ??= self::branches(false);
        return $id ? ($names[(int)$id] ?? '') : '';
    }

    // ------------------------------------------------------------------ customers

    /** The shared walk-in customer (sales to people who do not want a profile) */
    public static function walkInId(): int
    {
        $id = DB::value("SELECT customer_id FROM mb_customer_profiles WHERE is_walk_in = 1 ORDER BY customer_id LIMIT 1");
        if ($id) {
            return (int)$id;
        }
        return DB::tx(function () {
            $cid = DB::insert('customers', ['name' => 'Walk-in Customer', 'notes' => 'Shared profile for sales to customers without a profile']);
            DB::insert('mb_customer_profiles', ['customer_id' => $cid, 'classification' => 'walk_in', 'is_walk_in' => 1]);
            return $cid;
        });
    }

    /** Creates a customer (accounting customer + profile) or returns the one with that mobile number */
    public static function findOrCreateCustomer(string $name, string $phone = '', string $email = ''): int
    {
        $name = trim($name);
        $phone = trim($phone);
        $email = strtolower(trim($email));
        if ($phone !== '') {
            $id = DB::value('SELECT id FROM customers WHERE (mobile = :p OR phone = :p2) AND is_active = 1 ORDER BY id LIMIT 1', ['p' => $phone, 'p2' => $phone]);
            if ($id) {
                return (int)$id;
            }
        }
        if ($email !== '') {
            $id = DB::value('SELECT id FROM customers WHERE email = :e AND is_active = 1 ORDER BY id LIMIT 1', ['e' => $email]);
            if ($id) {
                return (int)$id;
            }
        }
        if ($name === '') {
            return self::walkInId();
        }
        $base = mb_substr($name, 0, 100);
        $unique = $base;
        $n = 1;
        while (DB::value('SELECT id FROM customers WHERE name = :n', ['n' => $unique])) {
            $unique = $base . ' (' . (++$n) . ')';
        }
        return DB::tx(function () use ($unique, $phone, $email) {
            $cid = DB::insert('customers', ['name' => $unique, 'mobile' => $phone ?: null, 'email' => $email ?: null,
                'terms_id' => DB::value("SELECT id FROM terms WHERE net_days = 0 ORDER BY id LIMIT 1") ?: null]);
            DB::insert('mb_customer_profiles', ['customer_id' => $cid, 'classification' => 'regular']);
            Audit::log('create', 'crm', 'customer', $cid, $unique, ['page_key' => 'crm.customers']);
            return $cid;
        });
    }

    public static function customerName($id): string
    {
        return $id ? (string)DB::value('SELECT name FROM customers WHERE id = :id', ['id' => (int)$id]) : '';
    }

    public static function customerOptions(): array
    {
        return DB::pairs("SELECT c.id, CONCAT(c.name, IF(c.mobile IS NULL OR c.mobile = '', '', CONCAT(' (', c.mobile, ')')))
                            FROM customers c LEFT JOIN mb_customer_profiles p ON p.customer_id = c.id
                           WHERE c.is_active = 1 AND c.parent_id IS NULL AND (p.merged_into_id IS NULL)
                           ORDER BY (p.is_walk_in = 1) DESC, c.name");
    }

    // ------------------------------------------------------------------ one-time requests

    /** A key for a form that must be carried out at most once (put in a hidden field) */
    public static function newKey(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function keyField(string $name = 'idem'): string
    {
        $v = is_post() && is_string($_POST[$name] ?? null) ? (string)$_POST[$name] : self::newKey();
        return '<input type="hidden" name="' . h($name) . '" value="' . h($v) . '">';
    }

    /**
     * Claims a one-time key. Returns null when the key is new (go ahead), or the result of the request that
     * already used it (do not do it again). Run inside the transaction that does the work.
     */
    public static function claim(string $key, string $scope): ?string
    {
        if (!preg_match('/^[A-Za-z0-9_\-:.]{8,64}$/', $key)) {
            fail('The form was not sent completely. Refresh the page and try again.');
        }
        // the unique key decides: a second request with the same key waits for the first one and then finds it taken
        try {
            DB::insert('mb_idempotency', ['idem_key' => $key, 'scope' => $scope, 'user_id' => Auth::id()]);
        } catch (PDOException $e) {
            if ((string)($e->errorInfo[1] ?? '') !== '1062') {
                throw $e;
            }
            return (string)(DB::value('SELECT result_ref FROM mb_idempotency WHERE idem_key = :k', ['k' => $key]) ?? '-');
        }
        return null;
    }

    public static function claimed(string $key, string $ref): void
    {
        DB::update('mb_idempotency', ['result_ref' => $ref], 'idem_key = :k', ['k' => $key]);
    }

    // ------------------------------------------------------------------ display

    public static function peso($v): string
    {
        return '₱' . number_format((float)$v, 2);
    }

    /** status => [label, tone] for the plain text labels (.st) */
    public const STATUS = [
        // bookings
        'pending_payment' => ['Pending payment', 'warn'], 'held' => ['Held', 'warn'], 'confirmed' => ['Confirmed', 'info'],
        'checked_in' => ['Checked in', 'court'], 'in_progress' => ['In progress', 'court'], 'completed' => ['Completed', 'ok'],
        'cancelled' => ['Cancelled', 'bad'], 'expired' => ['Expired', 'idle'], 'no_show' => ['No show', 'bad'],
        // carwash
        'appointment' => ['Appointment', 'info'], 'queued' => ['Queued', 'warn'], 'assigned' => ['Bay assigned', 'info'], 'washing' => ['Washing', 'run'],
        'paused' => ['Paused', 'warn'], 'detailing' => ['Detailing', 'run'], 'quality_check' => ['Quality check', 'info'], 'rework' => ['Rework', 'bad'],
        'released' => ['Released', 'ok'],
        // coffee
        'pending' => ['Pending', 'warn'], 'accepted' => ['Accepted', 'info'], 'preparing' => ['Preparing', 'run'], 'ready' => ['Ready', 'ok'],
        'served' => ['Served', 'ok'], 'parked' => ['Parked', 'idle'], 'waiting' => ['Waiting', 'idle'],
        'pending_confirmation' => ['Pending confirmation', 'warn'], 'ready_for_dispatch' => ['Ready for dispatch', 'info'],
        'picked_up' => ['Picked up', 'run'], 'out_for_delivery' => ['Out for delivery', 'run'], 'delivered' => ['Delivered', 'ok'], 'failed' => ['Failed delivery', 'bad'],
        // billing
        'open' => ['Open', 'warn'], 'partial' => ['Partly paid', 'warn'], 'paid' => ['Paid', 'ok'], 'void' => ['Void', 'idle'],
        'posted' => ['Posted', 'ok'], 'pending_review' => ['For verification', 'warn'], 'rejected' => ['Rejected', 'bad'], 'initiated' => ['Started', 'idle'],
        'requested' => ['Requested', 'warn'], 'approved' => ['Approved', 'info'], 'closed' => ['Closed', 'ok'], 'reviewed' => ['Reviewed', 'ok'],
        // stock, staff
        'draft' => ['Draft', 'idle'], 'submitted' => ['Submitted', 'warn'], 'ordered' => ['Ordered', 'ok'], 'active' => ['Active', 'ok'], 'inactive' => ['Inactive', 'idle'],
        'maintenance' => ['Maintenance', 'bad'], 'available' => ['Available', 'ok'], 'occupied' => ['Occupied', 'run'], 'cleaning' => ['Cleaning', 'warn'],
        'out' => ['Out', 'run'], 'returned' => ['Returned', 'ok'], 'damaged' => ['Damaged', 'bad'], 'lost' => ['Lost', 'bad'], 'resolved' => ['Resolved', 'ok'],
        'on_hold' => ['On hold', 'warn'], 'on_leave' => ['On leave', 'warn'], 'resigned' => ['Resigned', 'idle'],
    ];

    public static function statusText(?string $s): string
    {
        return self::STATUS[(string)$s][0] ?? ucwords(str_replace('_', ' ', (string)$s));
    }

    public static function status(?string $s, bool $live = false): string
    {
        [$label, $tone] = self::STATUS[(string)$s] ?? [ucwords(str_replace('_', ' ', (string)$s)), 'idle'];
        return '<span class="st st-' . h($tone) . ($live ? ' live' : '') . '">' . h($label) . '</span>';
    }

    public static function bizLabel(?string $code): string
    {
        if (!$code) {
            return '';
        }
        return '<span class="biz-tag biz-' . h($code) . '"><i class="bi bi-' . h(self::ICON[$code] ?? 'circle') . '"></i>' . h(self::name($code)) . '</span>';
    }

    /** Minutes in words: 95 -> "1 h 35 min" */
    public static function minutes(int $m): string
    {
        if ($m < 60) {
            return $m . ' min';
        }
        return intdiv($m, 60) . ' h' . ($m % 60 ? ' ' . ($m % 60) . ' min' : '');
    }

    public static function time(?string $dt): string
    {
        return $dt ? date('g:i A', strtotime($dt)) : '';
    }

    /** Business picker for list filters */
    public static function bizOptions(): array
    {
        $out = [];
        foreach (self::allowed() as $c) {
            $out[$c] = self::name($c);
        }
        return $out;
    }

    /** File uploads of the operations side (photos, proofs): images only, renamed, outside the web folders' scripts */
    public static function saveUpload(string $field, string $folder): ?string
    {
        $f = $_FILES[$field] ?? null;
        if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
            fail('The file could not be uploaded.');
        }
        if ($f['size'] > 6 * 1024 * 1024) {
            fail('The picture is too large (6 MB at most).');
        }
        $info = @getimagesize($f['tmp_name']);
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$info['mime'] ?? ''] ?? null;
        if (!$ext) {
            fail('Only JPG, PNG or WebP pictures can be uploaded.');
        }
        $dir = self::uploadDir($folder);
        $name = date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) {
            fail('The file could not be saved. Make the storage folder writable by the web server.');
        }
        return $folder . '/' . $name;
    }

    public static function uploadDir(string $folder = ''): string
    {
        $base = APP_ROOT . '/storage/' . (Tenant::id() ? 'companies/' . Tenant::storageKey((int)Tenant::id()) . '/' : '') . 'ops';
        $dir = $base . ($folder !== '' ? '/' . preg_replace('/[^a-z0-9_]/', '', $folder) : '');
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir;
    }
}
