<?php
declare(strict_types=1);

/**
 * Coffee shop: the menu with sizes, hot / iced, modifiers and recipes; orders from the counter, the courts, the
 * carwash lounge and online; the bar's item-by-item progress; delivery with riders, proof and cash on delivery;
 * promotions and loyalty points.
 *
 * Names, sizes, prices, discounts and VAT class are copied onto the order when it is taken, so later menu changes
 * never change an order. Stock is checked before an order is accepted (what is on hand less what open orders
 * still need), and the recipe is taken from stock once, when the bar starts preparing the item. Cancelling an
 * order never puts back what was already used.
 */
final class CF
{
    public const ORDER_TYPES = ['walk_in' => 'Walk-in', 'dine_in' => 'Dine-in', 'takeout' => 'Takeout', 'pickup' => 'Pickup', 'delivery' => 'Delivery'];
    public const KITCHEN = ['accepted', 'preparing', 'ready'];

    // ================================================================== menu

    public static function menu(bool $onlineOnly = false): array
    {
        $cats = DB::all('SELECT * FROM cf_categories WHERE is_active = 1 ORDER BY sort_order, name');
        $items = DB::all("SELECT * FROM cf_items WHERE status IN ('available','sold_out')" . ($onlineOnly ? ' AND online = 1' : '') . ' ORDER BY sort_order, name');
        $vars = [];
        foreach (DB::all('SELECT * FROM cf_variants WHERE is_active = 1 ORDER BY sort_order, price') as $v) {
            $vars[(int)$v['item_id']][] = $v;
        }
        $groups = [];
        foreach (DB::all('SELECT g.*, ig.item_id FROM cf_modifier_groups g JOIN cf_item_modifier_groups ig ON ig.group_id = g.id WHERE g.is_active = 1 ORDER BY g.sort_order, g.id') as $g) {
            $groups[(int)$g['item_id']][] = (int)$g['id'];
        }
        $options = [];
        foreach (DB::all('SELECT * FROM cf_modifier_options WHERE is_active = 1 ORDER BY sort_order, id') as $o) {
            $options[(int)$o['group_id']][] = $o;
        }
        $gdefs = [];
        foreach (DB::all('SELECT * FROM cf_modifier_groups WHERE is_active = 1') as $g) {
            $g['options'] = $options[(int)$g['id']] ?? [];
            $gdefs[(int)$g['id']] = $g;
        }
        $out = [];
        foreach ($cats as $c) {
            $c['items'] = [];
            foreach ($items as $i) {
                if ((int)$i['category_id'] === (int)$c['id']) {
                    $i['variants'] = $vars[(int)$i['id']] ?? [];
                    $i['groups'] = array_values(array_filter(array_map(fn($gid) => $gdefs[$gid] ?? null, $groups[(int)$i['id']] ?? [])));
                    $c['items'][] = $i;
                }
            }
            if ($c['items']) {
                $out[] = $c;
            }
        }
        return $out;
    }

    /**
     * Prices and checks one line: the size belongs to the item, the temperature is offered, every option belongs to a
     * group of the item, picks stay within each group's minimum and maximum, temperature-only groups and groups that
     * exclude each other are respected. Returns what is copied onto the order.
     */
    public static function priceLine(int $itemId, ?int $variantId, string $temp, array $optionIds, int $qty = 1): array
    {
        $item = DB::row('SELECT i.*, c.name AS category FROM cf_items i JOIN cf_categories c ON c.id = i.category_id WHERE i.id = :id', ['id' => $itemId]);
        if (!$item || !in_array($item['status'], ['available'], true)) {
            fail(($item['name'] ?? 'That item') . ' is not available right now.');
        }
        if ($qty < 1 || $qty > 99) {
            fail('Enter a quantity from 1 to 99.');
        }
        $price = (float)$item['price'];
        $vname = null;
        $vars = DB::all('SELECT * FROM cf_variants WHERE item_id = :i AND is_active = 1', ['i' => $itemId]);
        if ($vars) {
            $v = null;
            foreach ($vars as $x) {
                if ((int)$x['id'] === (int)$variantId) {
                    $v = $x;
                }
            }
            if (!$v) {
                fail('Choose the size of ' . $item['name'] . '.');
            }
            $price = (float)$v['price'];
            $vname = $v['name'];
        } else {
            $variantId = null;
        }
        $temps = array_filter(explode(',', (string)$item['temps']));
        if ($temps) {
            if (!in_array($temp, $temps, true)) {
                fail('Choose hot or iced for ' . $item['name'] . '.');
            }
        } else {
            $temp = '';
        }
        $groupIds = array_map('intval', DB::column('SELECT group_id FROM cf_item_modifier_groups WHERE item_id = :i', ['i' => $itemId]));
        $groups = [];
        if ($groupIds) {
            foreach (DB::all('SELECT * FROM cf_modifier_groups WHERE id IN (' . implode(',', $groupIds) . ') AND is_active = 1') as $g) {
                $g['picked'] = [];
                $groups[(int)$g['id']] = $g;
            }
        }
        $mods = [];
        foreach (array_unique(array_filter(array_map('intval', $optionIds))) as $oid) {
            $o = DB::row('SELECT * FROM cf_modifier_options WHERE id = :id AND is_active = 1', ['id' => $oid]);
            if (!$o || !isset($groups[(int)$o['group_id']])) {
                fail('An option chosen does not belong to ' . $item['name'] . '.');
            }
            $g = $groups[(int)$o['group_id']];
            if ($g['temp_only'] !== '' && $g['temp_only'] !== $temp) {
                fail($g['name'] . ' is only for ' . $g['temp_only'] . ' drinks.');
            }
            $groups[(int)$o['group_id']]['picked'][] = $o;
            $mods[] = ['option_id' => (int)$o['id'], 'group_name' => $g['name'], 'name' => $o['name'], 'price' => (float)$o['price']];
            $price += (float)$o['price'];
        }
        foreach ($groups as $g) {
            $n = count($g['picked']);
            if ($g['temp_only'] !== '' && $g['temp_only'] !== $temp) {
                continue;
            }
            if ($n < (int)$g['min_pick']) {
                fail('Choose ' . $g['name'] . ' for ' . $item['name'] . '.');
            }
            if ($n > (int)$g['max_pick']) {
                fail($g['name'] . ': choose at most ' . (int)$g['max_pick'] . '.');
            }
            if ($n && $g['excludes_group_id'] && !empty($groups[(int)$g['excludes_group_id']]['picked'])) {
                fail($g['name'] . ' cannot be combined with ' . $groups[(int)$g['excludes_group_id']]['name'] . '.');
            }
        }
        return ['menu_item_id' => $itemId, 'variant_id' => $variantId, 'temp' => $temp, 'name' => $item['name'], 'variant_name' => $vname,
            'category_id' => (int)$item['category_id'], 'qty' => $qty, 'unit_price' => r2($price), 'amount' => r2($price * $qty), 'tax_class' => $item['tax_class'],
            'mods' => $mods, 'prep' => (int)$item['prep_minutes']];
    }

    /** Ingredients one unit of a line takes: [item_id => qty base] (recipe of its size and temperature, changed by its options) */
    public static function recipe(int $menuItemId, ?int $variantId, string $temp, array $optionIds): array
    {
        $rows = DB::all('SELECT * FROM cf_recipe_lines WHERE menu_item_id = :m AND (variant_id = :v OR variant_id IS NULL) AND (temp = :t OR temp = \'\')',
            ['m' => $menuItemId, 'v' => (int)$variantId, 't' => $temp]);
        // a size-specific line replaces the general line of the same ingredient
        $need = [];
        $specific = [];
        foreach ($rows as $r) {
            if ($r['variant_id'] !== null) {
                $specific[(int)$r['item_id']] = true;
            }
        }
        foreach ($rows as $r) {
            if ($r['variant_id'] === null && isset($specific[(int)$r['item_id']])) {
                continue;
            }
            $need[(int)$r['item_id']] = ($need[(int)$r['item_id']] ?? 0) + (float)$r['qty_base'];
        }
        foreach ($optionIds as $oid) {
            $o = DB::row('SELECT * FROM cf_modifier_options WHERE id = :id', ['id' => (int)$oid]);
            if (!$o || !$o['item_id']) {
                continue;
            }
            $q = (float)$o['qty_base'];
            if ($o['replaces_item_id'] && isset($need[(int)$o['replaces_item_id']])) {
                $q = $q > 0 ? $q : $need[(int)$o['replaces_item_id']];
                unset($need[(int)$o['replaces_item_id']]);
            }
            $need[(int)$o['item_id']] = ($need[(int)$o['item_id']] ?? 0) + $q;
        }
        return $need;
    }

    /** What open orders still need from stock (accepted but not yet prepared) */
    public static function committed(?int $excludeOrderId = null): array
    {
        $out = [];
        $p = [];
        $ex = '';
        if ($excludeOrderId) {
            $ex = ' AND o.id <> :x';
            $p['x'] = $excludeOrderId;
        }
        foreach (DB::all("SELECT oi.* FROM cf_order_items oi JOIN cf_orders o ON o.id = oi.order_id
                           WHERE oi.consumed = 0 AND oi.status = 'waiting' AND o.status IN ('pending','accepted','preparing') $ex", $p) as $oi) {
            $opts = array_map('intval', DB::column('SELECT option_id FROM cf_order_item_mods WHERE order_item_id = :i', ['i' => $oi['id']]));
            foreach (self::recipe((int)$oi['menu_item_id'], $oi['variant_id'] ? (int)$oi['variant_id'] : null, (string)$oi['temp'], $opts) as $item => $q) {
                $out[$item] = ($out[$item] ?? 0) + $q * (int)$oi['qty'];
            }
        }
        return $out;
    }

    /** Refuses an order the stock cannot make (on hand at the bar less what other open orders need) */
    public static function assertStock(array $lines, ?int $excludeOrderId = null): void
    {
        $need = [];
        foreach ($lines as $l) {
            foreach (self::recipe((int)$l['menu_item_id'], $l['variant_id'] ? (int)$l['variant_id'] : null, (string)$l['temp'], array_column($l['mods'], 'option_id')) as $item => $q) {
                $need[$item] = ($need[$item] ?? 0) + $q * (int)$l['qty'];
            }
        }
        if (!$need) {
            return;
        }
        $site = MB::siteId('cf');
        $held = self::committed($excludeOrderId);
        $short = [];
        foreach ($need as $item => $q) {
            $allow = (int)DB::value('SELECT allow_negative FROM mb_item_profiles WHERE item_id = :i', ['i' => $item]);
            $free = Stock::onHand($item, $site) - ($held[$item] ?? 0);
            if (!$allow && $free + 0.000001 < $q) {
                $short[] = DB::value('SELECT name FROM items WHERE id = :i', ['i' => $item]);
            }
        }
        if ($short) {
            fail('Not enough stock to make this order: ' . implode(', ', array_unique($short)) . ' running out. Remove those drinks or mark the menu items sold out.');
        }
    }

    // ================================================================== promotions and points

    public static function promoFor(?string $code, array $lines, float $subtotal, int $customerId, string $source): array
    {
        $now = date('H:i:s', MB::ts());
        $dow = (string)date('N', MB::ts());
        $found = [];
        $rows = DB::all("SELECT * FROM cf_promotions WHERE is_active = 1 AND (starts_on IS NULL OR starts_on <= CURDATE()) AND (ends_on IS NULL OR ends_on >= CURDATE())");
        foreach ($rows as $p) {
            if ($p['code'] !== null && strcasecmp((string)$p['code'], (string)$code) !== 0) {
                continue;
            }
            if (!in_array($dow, explode(',', (string)$p['days']), true)) {
                continue;
            }
            if ($p['happy_from'] && ($now < $p['happy_from'] || $now > $p['happy_to'])) {
                continue;
            }
            if ((int)$p['online_only'] && $source !== 'online') {
                continue;
            }
            if ($subtotal < (float)$p['min_order']) {
                continue;
            }
            if ((int)$p['max_uses'] > 0 && (int)$p['uses'] >= (int)$p['max_uses']) {
                continue;
            }
            if ((int)$p['per_customer'] > 0 && !DB::value('SELECT is_walk_in FROM mb_customer_profiles WHERE customer_id = :c', ['c' => $customerId])
                && (int)DB::value("SELECT COUNT(*) FROM cf_orders WHERE customer_id = :c AND promo_id = :p AND status <> 'cancelled'", ['c' => $customerId, 'p' => $p['id']]) >= (int)$p['per_customer']) {
                continue;
            }
            $base = 0.0;
            $units = [];
            foreach ($lines as $l) {
                $hit = $p['applies_to'] === 'order' || ($p['applies_to'] === 'category' && (int)$l['category_id'] === (int)$p['target_id'])
                    || ($p['applies_to'] === 'item' && (int)$l['menu_item_id'] === (int)$p['target_id']);
                if ($hit) {
                    $base += (float)$l['amount'];
                    for ($i = 0; $i < (int)$l['qty']; $i++) {
                        $units[] = (float)$l['unit_price'];
                    }
                }
            }
            if ($base <= 0) {
                continue;
            }
            $disc = 0.0;
            switch ($p['kind']) {
                case 'percent':
                    $disc = $base * (float)$p['value'] / 100;
                    break;
                case 'fixed':
                    $disc = min($base, (float)$p['value']);
                    break;
                case 'bogo':
                    sort($units);
                    $free = intdiv(count($units), 2);
                    $disc = array_sum(array_slice($units, 0, $free));
                    break;
                case 'bundle':
                    $disc = count($units) >= 2 ? min($base, (float)$p['value']) : 0;
                    break;
            }
            if ($disc > 0) {
                $found[] = ['promo' => $p, 'discount' => r2($disc)];
            }
        }
        if ($code !== null && $code !== '' && !array_filter($found, fn($f) => $f['promo']['code'] !== null)) {
            fail('The voucher code ' . $code . ' is not valid for this order.');
        }
        if (!$found) {
            return [];
        }
        // not stackable: the best one only; stackable ones add up
        usort($found, fn($a, $b) => $b['discount'] <=> $a['discount']);
        $stack = array_values(array_filter($found, fn($f) => (int)$f['promo']['stackable'] === 1));
        if (count($stack) > 1 && array_sum(array_column($stack, 'discount')) > $found[0]['discount']) {
            return $stack;
        }
        return [$found[0]];
    }

    // ================================================================== orders

    /**
     * $d: customer_id, source, order_type, table_id, lines [[item_id, variant_id, temp, options[], qty, notes]], promo_code,
     *     redeem_points, delivery [zone_id, address, landmark, contact_name, contact_phone, instructions], link_type, link_id,
     *     payment_mode (now|later|cod|online), notes, customer_name, park (bool), pickup_at, created_at (sample data)
     */
    public static function create(array $d): int
    {
        MB::requireEnabled('cf');
        return DB::tx(function () use ($d) {
            $customerId = (int)($d['customer_id'] ?: MB::walkInId());
            // ordered during a court booking or a carwash visit: the same customer, one visit
            if (!empty($d['link_type']) && !empty($d['link_id'])) {
                $customerId = Visits::customerOf((string)$d['link_type'], (int)$d['link_id']) ?: $customerId;
            }
            $type = $d['order_type'] ?? 'walk_in';
            if (!isset(self::ORDER_TYPES[$type])) {
                fail('Choose the order type.');
            }
            $source = $d['source'] ?? 'pos';
            $lines = [];
            foreach ((array)$d['lines'] as $l) {
                $pl = self::priceLine((int)$l['item_id'], !empty($l['variant_id']) ? (int)$l['variant_id'] : null, (string)($l['temp'] ?? ''), (array)($l['options'] ?? []), (int)($l['qty'] ?? 1));
                $pl['notes'] = mb_substr(trim((string)($l['notes'] ?? '')), 0, 160) ?: null;
                $lines[] = $pl;
            }
            if (!$lines) {
                fail('Add at least one item to the order.');
            }
            $park = !empty($d['park']);
            if (!$park) {
                self::assertStock($lines);
            }
            $subtotal = r2(array_sum(array_column($lines, 'amount')));
            $promos = $park ? [] : self::promoFor(isset($d['promo_code']) ? trim((string)$d['promo_code']) : null, $lines, $subtotal, $customerId, $source);
            $discount = r2(array_sum(array_column($promos, 'discount')));
            $notes = array_map(fn($p) => $p['promo']['name'], $promos);
            // member perk at the café
            $mem = PB::membership($customerId, today());
            if ($mem && (float)$mem['coffee_discount_pct'] > 0) {
                $md = r2(($subtotal - $discount) * (float)$mem['coffee_discount_pct'] / 100);
                $discount += $md;
                $notes[] = 'Member ' . rtrim(rtrim(number_format((float)$mem['coffee_discount_pct'], 2), '0'), '.') . '%';
            }
            $fee = 0.0;
            $zone = null;
            if ($type === 'delivery') {
                $del = (array)($d['delivery'] ?? []);
                $zone = DB::row('SELECT * FROM cf_delivery_zones WHERE id = :z AND is_active = 1', ['z' => (int)($del['zone_id'] ?? 0)]);
                if (!$zone) {
                    fail('Choose the delivery area.');
                }
                if ($subtotal < (float)$zone['min_order']) {
                    fail('The minimum order for ' . $zone['name'] . ' is ' . money($zone['min_order']) . '.');
                }
                $t = date('H:i:s', MB::ts());
                if (empty($d['created_at']) && ($t < $zone['open_time'] || $t > $zone['close_time'])) {
                    fail('Delivery to ' . $zone['name'] . ' runs from ' . date('g:i A', strtotime($zone['open_time'])) . ' to ' . date('g:i A', strtotime($zone['close_time'])) . '.');
                }
                foreach (['address' => 'address', 'contact_name' => 'contact name', 'contact_phone' => 'contact number'] as $k => $label) {
                    if (trim((string)($del[$k] ?? '')) === '') {
                        fail('Enter the ' . $label . ' for the delivery.');
                    }
                }
                $fee = (float)$zone['fee'];
            }
            if ($type === 'dine_in' && empty($d['table_id']) && $source === 'pos') {
                fail('Choose the table for a dine-in order.');
            }
            // loyalty points paid as a discount
            $redeem = 0.0;
            $pts = max(0, (float)($d['redeem_points'] ?? 0));
            if ($pts > 0) {
                $have = Billing::points($customerId);
                if ($pts > $have) {
                    fail('The customer has ' . qty($have) . ' points.');
                }
                $redeem = r2(min($pts * MB::settingNum('cf_loyalty_point_value'), ($subtotal - $discount) * MB::settingNum('cf_max_redeem_pct') / 100));
                $pts = $redeem / max(0.01, MB::settingNum('cf_loyalty_point_value'));
                $notes[] = 'Points ' . qty($pts);
            }
            $discount = r2(min($subtotal, $discount + $redeem));
            $total = r2($subtotal - $discount + $fee);
            $created = $d['created_at'] ?? MB::now();
            $status = $park ? 'parked' : ($source === 'online' ? 'pending' : (in_array($d['payment_mode'] ?? 'now', ['later', 'account'], true) ? 'accepted' : 'pending'));
            $visit = null;
            if (!empty($d['link_type']) && !empty($d['link_id'])) {
                $visit = Visits::link((string)$d['link_type'], (int)$d['link_id'], $customerId);
            }
            $id = DB::insert('cf_orders', [
                'order_no' => Seq::next('cf_order'), 'branch_id' => $d['branch_id'] ?? MB::defaultBranch(), 'customer_id' => $customerId, 'source' => $source,
                'order_type' => $type, 'table_id' => !empty($d['table_id']) ? (int)$d['table_id'] : null, 'status' => $status,
                'delivery_status' => $type === 'delivery' ? ($status === 'pending' ? 'pending_confirmation' : 'accepted') : null,
                'pickup_at' => !empty($d['pickup_at']) ? date('Y-m-d H:i:s', strtotime($d['pickup_at'])) : null,
                'subtotal' => $subtotal, 'discount' => $discount, 'promo_id' => $promos[0]['promo']['id'] ?? null, 'promo_note' => $notes ? mb_substr(implode(', ', $notes), 0, 80) : null,
                'delivery_fee' => $fee, 'total' => $total, 'payment_mode' => $d['payment_mode'] ?? 'now', 'visit_id' => $visit,
                'link_type' => $d['link_type'] ?? null, 'link_id' => $d['link_id'] ?? null, 'customer_name' => mb_substr((string)($d['customer_name'] ?? ''), 0, 80) ?: null,
                'notes' => mb_substr((string)($d['notes'] ?? ''), 0, 255) ?: null, 'track_token' => bin2hex(random_bytes(12)),
                'accepted_at' => $status === 'accepted' ? $created : null, 'created_by' => Auth::id(), 'created_at' => $created,
            ]);
            foreach ($lines as $l) {
                $oi = DB::insert('cf_order_items', ['order_id' => $id, 'menu_item_id' => $l['menu_item_id'], 'variant_id' => $l['variant_id'], 'temp' => $l['temp'],
                    'name' => $l['name'], 'variant_name' => $l['variant_name'], 'category_id' => $l['category_id'], 'qty' => $l['qty'], 'unit_price' => $l['unit_price'],
                    'amount' => $l['amount'], 'tax_class' => $l['tax_class'], 'notes' => $l['notes']]);
                foreach ($l['mods'] as $m) {
                    DB::insert('cf_order_item_mods', ['order_item_id' => $oi] + $m);
                }
            }
            if ($type === 'delivery') {
                $del = (array)$d['delivery'];
                DB::insert('cf_deliveries', ['order_id' => $id, 'zone_id' => (int)$zone['id'], 'address' => mb_substr(trim((string)$del['address']), 0, 255),
                    'landmark' => mb_substr(trim((string)($del['landmark'] ?? '')), 0, 160) ?: null, 'contact_name' => mb_substr(trim((string)$del['contact_name']), 0, 80),
                    'contact_phone' => mb_substr(trim((string)$del['contact_phone']), 0, 40), 'instructions' => mb_substr(trim((string)($del['instructions'] ?? '')), 0, 255) ?: null,
                    'status' => $status === 'pending' ? 'pending_confirmation' : 'accepted', 'est_dispatch_at' => date('Y-m-d H:i:s', strtotime($created) + (int)$zone['est_minutes'] * 60),
                    'cod_amount' => ($d['payment_mode'] ?? '') === 'cod' ? $total : 0]);
            }
            if (!empty($d['table_id']) && !$park) {
                DB::update('cf_tables', ['status' => 'occupied', 'status_at' => $created], 'id = :id', ['id' => (int)$d['table_id']]);
            }
            foreach ($promos as $p) {
                DB::run('UPDATE cf_promotions SET uses = uses + 1 WHERE id = :id', ['id' => $p['promo']['id']]);
            }
            if ($pts > 0) {
                DB::insert('mb_loyalty_ledger', ['customer_id' => $customerId, 'business' => 'cf', 'points' => -round($pts, 2), 'reason' => 'redeem', 'source_type' => 'cf_order', 'source_id' => $id, 'created_by' => Auth::id()]);
                Billing::syncPoints($customerId);
            }
            $o = DB::row('SELECT * FROM cf_orders WHERE id = :id', ['id' => $id]);
            self::event($id, null, null, $status, 'Order taken (' . self::ORDER_TYPES[$type] . ', ' . $source . ')');
            if (!$park) {
                Billing::sync('cf_order', $id);
            }
            if ($status === 'pending' && $source === 'online') {
                Notify::send('cf', 'order_new', 'New online order ' . $o['order_no'], self::ORDER_TYPES[$type] . ', ' . money($total), 'cf.orders', ['a' => 'view', 'id' => $id]);
            } elseif ($status === 'accepted') {
                Notify::send('cf', 'order_new', 'New order ' . $o['order_no'] . ' for the bar', self::ORDER_TYPES[$type], 'cf.kitchen');
            }
            Audit::log('create', 'cf', 'order', $id, $o['order_no'], ['page_key' => 'cf.orders', 'amount' => $total]);
            return $id;
        });
    }

    public static function event(int $orderId, ?int $itemId, ?string $old, string $new, string $note = ''): void
    {
        DB::insert('cf_order_events', ['order_id' => $orderId, 'order_item_id' => $itemId, 'old_status' => $old, 'new_status' => $new,
            'note' => $note !== '' ? mb_substr($note, 0, 160) : null, 'user_id' => Auth::id()]);
    }

    /** What an order bills (Billing provider) */
    public static function billing(int $id): ?array
    {
        $o = DB::row('SELECT * FROM cf_orders WHERE id = :id', ['id' => $id]);
        if (!$o) {
            return null;
        }
        $charges = [];
        foreach (DB::all("SELECT oi.*, c.income_account_id FROM cf_order_items oi LEFT JOIN cf_categories c ON c.id = oi.category_id WHERE oi.order_id = :o AND oi.status <> 'cancelled' ORDER BY oi.id", ['o' => $id]) as $l) {
            $mods = DB::column('SELECT name FROM cf_order_item_mods WHERE order_item_id = :i', ['i' => $l['id']]);
            $desc = $l['name'] . ($l['variant_name'] ? ' ' . $l['variant_name'] : '') . ($l['temp'] ? ' (' . $l['temp'] . ')' : '') . ($mods ? ', ' . implode(', ', $mods) : '');
            $charges[] = ['desc' => $desc, 'qty' => (int)$l['qty'], 'price' => (float)$l['unit_price'], 'account' => $l['income_account_id'] ? (int)$l['income_account_id'] : null,
                'tax' => $l['tax_class']];
        }
        // discounts follow the items left (a partly cancelled order keeps its discount in proportion)
        $live = r2(array_sum(array_map(fn($c) => $c['qty'] * $c['price'], $charges)));
        if ((float)$o['discount'] > 0 && $live > 0) {
            $disc = r2(min($live, (float)$o['discount'] * ($live / max(0.01, (float)$o['subtotal']))));
            $charges[] = ['kind' => 'discount', 'desc' => 'Discount: ' . ($o['promo_note'] ?: 'promotion'), 'qty' => 1, 'price' => -$disc];
        }
        if ((float)$o['delivery_fee'] > 0 && $charges) {
            $acct = DB::value("SELECT id FROM accounts WHERE code = '4330'");
            $charges[] = ['desc' => 'Delivery fee', 'qty' => 1, 'price' => (float)$o['delivery_fee'], 'account' => $acct ? (int)$acct : null];
        }
        return ['business' => 'cf', 'branch_id' => $o['branch_id'], 'customer_id' => (int)$o['customer_id'], 'date' => substr($o['created_at'], 0, 10),
            'ref' => $o['order_no'], 'memo' => 'Coffee order ' . $o['order_no'] . ' (' . (self::ORDER_TYPES[$o['order_type']] ?? $o['order_type']) . ')',
            'billable' => !in_array($o['status'], ['parked', 'cancelled'], true), 'charges' => $charges, 'visit_id' => $o['visit_id']];
    }

    /** A counter order paid in full goes to the bar */
    public static function afterPayment(int $id): void
    {
        $o = DB::row('SELECT * FROM cf_orders WHERE id = :id FOR UPDATE', ['id' => $id]);
        if (!$o || $o['status'] !== 'pending' || $o['source'] === 'online') {
            return;
        }
        $inv = Billing::invoiceFor('cf_order', $id);
        if ($inv && in_array($inv['status'], ['paid'], true)) {
            self::accept($id, true);
        }
    }

    public static function accept(int $id, bool $quiet = false): void
    {
        DB::tx(function () use ($id, $quiet) {
            $o = DB::row('SELECT * FROM cf_orders WHERE id = :id FOR UPDATE', ['id' => $id]);
            if (!$o || $o['status'] !== 'pending') {
                fail('Only a pending order can be accepted.');
            }
            $lines = [];
            foreach (DB::all('SELECT * FROM cf_order_items WHERE order_id = :o', ['o' => $id]) as $oi) {
                $oi['mods'] = DB::all('SELECT option_id FROM cf_order_item_mods WHERE order_item_id = :i', ['i' => $oi['id']]);
                $lines[] = $oi;
            }
            self::assertStock($lines, $id);
            DB::update('cf_orders', ['status' => 'accepted', 'accepted_at' => MB::now()], 'id = :id', ['id' => $id]);
            if ($o['order_type'] === 'delivery') {
                DB::update('cf_deliveries', ['status' => 'accepted'], 'order_id = :o', ['o' => $id]);
                DB::update('cf_orders', ['delivery_status' => 'accepted'], 'id = :id', ['id' => $id]);
            }
            self::event($id, null, 'pending', 'accepted', 'Sent to the bar');
            Notify::send('cf', 'order_new', 'Order ' . $o['order_no'] . ' for the bar', self::ORDER_TYPES[$o['order_type']] ?? '', 'cf.kitchen');
        });
    }

    /** Recalls a parked cart: it becomes a pending order (stock checked, invoiced) */
    public static function unpark(int $id): void
    {
        DB::tx(function () use ($id) {
            $o = DB::row('SELECT * FROM cf_orders WHERE id = :id FOR UPDATE', ['id' => $id]);
            if (!$o || $o['status'] !== 'parked') {
                fail('This order is not parked.');
            }
            $lines = [];
            foreach (DB::all('SELECT * FROM cf_order_items WHERE order_id = :o', ['o' => $id]) as $oi) {
                $oi['mods'] = DB::all('SELECT option_id FROM cf_order_item_mods WHERE order_item_id = :i', ['i' => $oi['id']]);
                $lines[] = $oi;
            }
            self::assertStock($lines, $id);
            DB::update('cf_orders', ['status' => 'pending'], 'id = :id', ['id' => $id]);
            self::event($id, null, 'parked', 'pending', 'Recalled');
            Billing::sync('cf_order', $id);
        });
    }

    // ================================================================== the bar

    /** One item moves on: waiting -> preparing (its recipe leaves stock) -> ready -> served; or cancelled */
    public static function itemStatus(int $orderItemId, string $new): void
    {
        DB::tx(function () use ($orderItemId, $new) {
            $oi = DB::row('SELECT * FROM cf_order_items WHERE id = :id FOR UPDATE', ['id' => $orderItemId]);
            if (!$oi) {
                fail('Item not found.');
            }
            $o = DB::row('SELECT * FROM cf_orders WHERE id = :id FOR UPDATE', ['id' => $oi['order_id']]);
            if (!in_array($o['status'], ['accepted', 'preparing', 'ready', 'served'], true)) {
                fail('This order is not at the bar (it is ' . MB::statusText($o['status']) . ').');
            }
            $flow = ['waiting' => ['preparing', 'cancelled'], 'preparing' => ['ready', 'cancelled'], 'ready' => ['served', 'preparing'], 'served' => [], 'cancelled' => []];
            if (!in_array($new, $flow[$oi['status']] ?? [], true)) {
                fail('An item that is ' . MB::statusText($oi['status']) . ' cannot become ' . MB::statusText($new) . '.');
            }
            $upd = ['status' => $new];
            if ($new === 'preparing') {
                $upd['started_at'] = $oi['started_at'] ?: MB::now();
            }
            if ($new === 'ready') {
                $upd['ready_at'] = MB::now();
            }
            DB::update('cf_order_items', $upd, 'id = :id', ['id' => $orderItemId]);
            self::event((int)$o['id'], $orderItemId, $oi['status'], $new, $oi['name']);
            if ($new === 'preparing' && !(int)$oi['consumed']) {
                self::consume($orderItemId);
            }
            if ($new === 'cancelled') {
                Billing::sync('cf_order', (int)$o['id'], 'Item cancelled: ' . $oi['name']);
            }
            self::deriveStatus((int)$o['id']);
        });
    }

    /** Takes the recipe of one order line from the bar's stock (once) */
    public static function consume(int $orderItemId, bool $allowNegative = true): void
    {
        $oi = DB::row('SELECT oi.*, o.order_no, o.created_at FROM cf_order_items oi JOIN cf_orders o ON o.id = oi.order_id WHERE oi.id = :id', ['id' => $orderItemId]);
        $opts = array_map('intval', DB::column('SELECT option_id FROM cf_order_item_mods WHERE order_item_id = :i', ['i' => $orderItemId]));
        $lines = [];
        foreach (self::recipe((int)$oi['menu_item_id'], $oi['variant_id'] ? (int)$oi['variant_id'] : null, (string)$oi['temp'], $opts) as $item => $q) {
            $lines[] = [$item, $q * (int)$oi['qty'], $oi['order_no'] . ' ' . $oi['name']];
        }
        // the stock was checked when the order was accepted; at the bar the drink is made even if a count is off
        $txnId = StockUse::consume('cf', 'cf_order_item', $orderItemId, 'recipe', $lines,
            'Coffee ' . $oi['order_no'] . ': ' . $oi['qty'] . ' x ' . $oi['name'] . ($oi['variant_name'] ? ' ' . $oi['variant_name'] : ''), today(), $allowNegative);
        $cost = $txnId ? array_sum(StockUse::costs($txnId)) : 0.0;
        DB::update('cf_order_items', ['consumed' => 1, 'recipe_cost' => r2($cost)], 'id = :id', ['id' => $orderItemId]);
    }

    /** The order's status from its items */
    public static function deriveStatus(int $orderId): void
    {
        $o = DB::row('SELECT * FROM cf_orders WHERE id = :id', ['id' => $orderId]);
        $st = DB::column("SELECT status FROM cf_order_items WHERE order_id = :o", ['o' => $orderId]);
        $live = array_values(array_filter($st, fn($s) => $s !== 'cancelled'));
        $new = $o['status'];
        if (!$live) {
            $new = 'cancelled';
        } elseif (count(array_filter($live, fn($s) => $s === 'served')) === count($live)) {
            $new = 'served';
        } elseif (count(array_filter($live, fn($s) => in_array($s, ['ready', 'served'], true))) === count($live)) {
            $new = 'ready';
        } elseif (array_filter($live, fn($s) => in_array($s, ['preparing', 'ready', 'served'], true))) {
            $new = 'preparing';
        }
        if ($new === $o['status']) {
            return;
        }
        $upd = ['status' => $new];
        if ($new === 'ready') {
            $upd['ready_at'] = MB::now();
            Notify::send('cf', 'order_ready', 'Order ' . $o['order_no'] . ' is ready', ($o['customer_name'] ?: MB::customerName($o['customer_id'])) . ', ' . (self::ORDER_TYPES[$o['order_type']] ?? ''),
                $o['order_type'] === 'delivery' ? 'cf.dispatch' : 'cf.orders', $o['order_type'] === 'delivery' ? [] : ['a' => 'view', 'id' => $orderId]);
        }
        if ($new === 'cancelled') {
            $upd['cancelled_at'] = MB::now();
        }
        DB::update('cf_orders', $upd, 'id = :id', ['id' => $orderId]);
        self::event($orderId, null, $o['status'], $new, 'From the items');
        if ($o['order_type'] === 'delivery') {
            $ds = ['preparing' => 'preparing', 'ready' => 'ready_for_dispatch', 'cancelled' => 'cancelled'][$new] ?? null;
            $cur = DB::value('SELECT status FROM cf_deliveries WHERE order_id = :o', ['o' => $orderId]);
            if ($ds && in_array($cur, ['accepted', 'preparing', 'pending_confirmation'], true)) {
                DB::update('cf_deliveries', ['status' => $ds], 'order_id = :o', ['o' => $orderId]);
                DB::update('cf_orders', ['delivery_status' => $ds], 'id = :id', ['id' => $orderId]);
            }
        }
        if ($new === 'served' && $o['order_type'] !== 'delivery') {
            self::complete($orderId);
        }
    }

    /** The whole order at once (the bar's "all ready", the counter's "served / picked up") */
    public static function orderStep(int $orderId, string $to): void
    {
        DB::tx(function () use ($orderId, $to) {
            $o = DB::row('SELECT * FROM cf_orders WHERE id = :id FOR UPDATE', ['id' => $orderId]);
            if (!$o) {
                fail('Order not found.');
            }
            $items = DB::all("SELECT * FROM cf_order_items WHERE order_id = :o AND status <> 'cancelled'", ['o' => $orderId]);
            $path = ['preparing' => ['waiting' => 'preparing'], 'ready' => ['waiting' => 'preparing', 'preparing' => 'ready'], 'served' => ['waiting' => 'preparing', 'preparing' => 'ready', 'ready' => 'served']];
            if (!isset($path[$to])) {
                fail('Unknown step.');
            }
            foreach ($items as $it) {
                $s = $it['status'];
                while (isset($path[$to][$s])) {
                    $next = $path[$to][$s];
                    self::itemStatus((int)$it['id'], $next);
                    $s = $next;
                }
            }
        });
    }

    public static function complete(int $orderId): void
    {
        $o = DB::row('SELECT * FROM cf_orders WHERE id = :id', ['id' => $orderId]);
        if (in_array($o['status'], ['completed', 'cancelled'], true)) {
            return;
        }
        DB::update('cf_orders', ['status' => 'completed', 'completed_at' => MB::now()], 'id = :id', ['id' => $orderId]);
        self::event($orderId, null, $o['status'], 'completed', 'Handed over');
        if ($o['table_id']) {
            $open = (int)DB::value("SELECT COUNT(*) FROM cf_orders WHERE table_id = :t AND status IN ('pending','accepted','preparing','ready','served') AND id <> :id", ['t' => $o['table_id'], 'id' => $orderId]);
            if (!$open) {
                DB::update('cf_tables', ['status' => 'clearing', 'status_at' => MB::now()], 'id = :id', ['id' => $o['table_id']]);
            }
        }
    }

    /** Cancels an order: items not started are dropped; what the bar already made stays used (never put back in stock) */
    public static function cancel(int $orderId, string $reason): void
    {
        DB::tx(function () use ($orderId, $reason) {
            $o = DB::row('SELECT * FROM cf_orders WHERE id = :id FOR UPDATE', ['id' => $orderId]);
            if (!$o || in_array($o['status'], ['completed', 'cancelled'], true)) {
                fail('This order cannot be cancelled now.');
            }
            if (trim($reason) === '') {
                fail('Enter the reason for the cancellation.');
            }
            if ($o['order_type'] === 'delivery' && in_array(DB::value('SELECT status FROM cf_deliveries WHERE order_id = :o', ['o' => $orderId]), ['picked_up', 'out_for_delivery'], true)) {
                fail('The rider already has this order. Record a failed delivery instead.');
            }
            $made = (int)DB::value('SELECT COUNT(*) FROM cf_order_items WHERE order_id = :o AND consumed = 1', ['o' => $orderId]);
            DB::run("UPDATE cf_order_items SET status = 'cancelled' WHERE order_id = :o AND status <> 'cancelled'", ['o' => $orderId]);
            DB::update('cf_orders', ['status' => 'cancelled', 'cancel_reason' => mb_substr($reason, 0, 255), 'cancelled_at' => MB::now()], 'id = :id', ['id' => $orderId]);
            if ($o['order_type'] === 'delivery') {
                DB::update('cf_deliveries', ['status' => 'cancelled'], 'order_id = :o', ['o' => $orderId]);
                DB::update('cf_orders', ['delivery_status' => 'cancelled'], 'id = :id', ['id' => $orderId]);
            }
            if ($o['table_id']) {
                DB::update('cf_tables', ['status' => 'clearing', 'status_at' => MB::now()], 'id = :id', ['id' => $o['table_id']]);
            }
            DB::run("DELETE FROM mb_loyalty_ledger WHERE source_type = 'cf_order' AND source_id = :o AND reason = 'redeem'", ['o' => $orderId]);
            Billing::syncPoints((int)$o['customer_id']);
            self::event($orderId, null, $o['status'], 'cancelled', $reason . ($made ? ' (' . $made . ' item(s) already made: ingredients stay used)' : ''));
            if ($o['status'] !== 'parked') {
                Billing::sync('cf_order', $orderId, 'Cancelled: ' . $reason);
            }
            Audit::log('cancel', 'cf', 'order', $orderId, $o['order_no'], ['page_key' => 'cf.orders', 'reason' => $reason, 'amount' => $o['total']]);
        });
    }

    /** Open orders for the kitchen display */
    public static function kitchen(): array
    {
        $orders = DB::all("SELECT o.*, c.name AS customer, t.code AS table_code FROM cf_orders o JOIN customers c ON c.id = o.customer_id
                            LEFT JOIN cf_tables t ON t.id = o.table_id WHERE o.status IN ('accepted','preparing','ready') ORDER BY o.accepted_at, o.id");
        foreach ($orders as &$o) {
            $o['items'] = DB::all("SELECT * FROM cf_order_items WHERE order_id = :o AND status <> 'cancelled' ORDER BY id", ['o' => $o['id']]);
            foreach ($o['items'] as &$it) {
                $it['mods'] = DB::column('SELECT name FROM cf_order_item_mods WHERE order_item_id = :i', ['i' => $it['id']]);
            }
            unset($it);
            $inv = Billing::invoiceFor('cf_order', (int)$o['id']);
            $o['pay_status'] = $inv['status'] ?? 'open';
            $o['eta'] = (int)DB::value('SELECT MAX(i.prep_minutes) FROM cf_order_items oi JOIN cf_items i ON i.id = oi.menu_item_id WHERE oi.order_id = :o', ['o' => $o['id']]);
        }
        unset($o);
        return $orders;
    }

    // ================================================================== delivery

    public static function riders(): array
    {
        return DB::pairs("SELECT id, full_name FROM mb_employees WHERE is_rider = 1 AND status = 'active' ORDER BY full_name");
    }

    public static function riderOfUser(?int $userId = null): ?array
    {
        $userId ??= Auth::id();
        return DB::row('SELECT * FROM mb_employees WHERE user_id = :u AND is_rider = 1', ['u' => $userId]);
    }

    public static function deliveryStep(int $orderId, string $to, array $data = []): void
    {
        DB::tx(function () use ($orderId, $to, $data) {
            $d = DB::row('SELECT * FROM cf_deliveries WHERE order_id = :o FOR UPDATE', ['o' => $orderId]);
            $o = DB::row('SELECT * FROM cf_orders WHERE id = :id FOR UPDATE', ['id' => $orderId]);
            if (!$d) {
                fail('This is not a delivery order.');
            }
            $allowed = ['assigned' => ['ready_for_dispatch', 'preparing', 'accepted', 'assigned'], 'picked_up' => ['assigned'], 'out_for_delivery' => ['picked_up'],
                'delivered' => ['out_for_delivery', 'picked_up'], 'failed' => ['out_for_delivery', 'picked_up', 'assigned']];
            if (!in_array($d['status'], $allowed[$to] ?? [], true)) {
                fail('A delivery that is ' . MB::statusText($d['status']) . ' cannot become ' . MB::statusText($to) . '.');
            }
            $upd = ['status' => $to];
            $now = MB::now();
            if ($to === 'assigned') {
                $rider = (int)($data['rider_id'] ?? 0);
                if (!$rider || !DB::value('SELECT id FROM mb_employees WHERE id = :r AND is_rider = 1 AND status = \'active\'', ['r' => $rider])) {
                    if (empty($data['third_party'])) {
                        fail('Choose a rider (or the outside courier).');
                    }
                    $rider = null;
                }
                $inv = Billing::invoiceFor('cf_order', $orderId);
                $upd += ['rider_id' => $rider, 'assigned_at' => $now, 'cod_amount' => $o['payment_mode'] === 'cod' ? (float)($inv['balance'] ?? $o['total']) : 0,
                    'third_party' => !empty($data['third_party']) ? mb_substr((string)$data['third_party'], 0, 40) : null,
                    'third_party_ref' => !empty($data['third_party_ref']) ? mb_substr((string)$data['third_party_ref'], 0, 60) : null];
                if ($rider && ($uid = DB::value('SELECT user_id FROM mb_employees WHERE id = :r', ['r' => $rider]))) {
                    Notify::send('cf', 'rider_assigned', 'Delivery ' . $o['order_no'] . ' assigned to you', $d['address'], 'cf.rider', [], (int)$uid);
                }
            }
            if ($to === 'picked_up') {
                if (!in_array($o['status'], ['ready', 'served'], true)) {
                    fail('The order is not ready at the bar yet.');
                }
                $upd['picked_up_at'] = $now;
                foreach (DB::column("SELECT id FROM cf_order_items WHERE order_id = :o AND status = 'ready'", ['o' => $orderId]) as $iid) {
                    DB::update('cf_order_items', ['status' => 'served'], 'id = :id', ['id' => $iid]);
                }
                DB::update('cf_orders', ['status' => 'served'], 'id = :id', ['id' => $orderId]);
            }
            if ($to === 'delivered') {
                $upd['delivered_at'] = $now;
                $upd['proof_name'] = mb_substr(trim((string)($data['proof_name'] ?? '')), 0, 80) ?: null;
                if (!empty($data['proof_file'])) {
                    $upd['proof_file'] = $data['proof_file'];
                }
                if (!$upd['proof_name'] && empty($data['proof_file'])) {
                    fail('Proof of delivery: enter who received the order or attach a photo.');
                }
                $cod = r2((float)($data['cod_collected'] ?? 0));
                if ((float)$d['cod_amount'] > 0 && abs($cod - (float)$d['cod_amount']) > 0.004) {
                    fail('Cash on delivery: collect ' . money($d['cod_amount']) . ' (entered ' . money($cod) . ').');
                }
                $upd['cod_collected'] = $cod;
                self::complete($orderId);
            }
            if ($to === 'failed') {
                if (trim((string)($data['reason'] ?? '')) === '') {
                    fail('Enter why the delivery failed.');
                }
                $upd['failed_reason'] = mb_substr((string)$data['reason'], 0, 255);
            }
            DB::update('cf_deliveries', $upd, 'order_id = :o', ['o' => $orderId]);
            DB::update('cf_orders', ['delivery_status' => $to], 'id = :id', ['id' => $orderId]);
            self::event($orderId, null, $d['status'], $to, (string)($data['reason'] ?? $data['proof_name'] ?? ''));
            if ($to === 'delivered' || $to === 'failed') {
                Notify::send('cf', 'delivery_' . $to, 'Delivery ' . $o['order_no'] . ' ' . ($to === 'delivered' ? 'delivered' : 'failed'), (string)($upd['failed_reason'] ?? $d['address']), 'cf.dispatch');
            }
        });
    }

    /** COD a rider still holds: delivered, collected, not yet remitted */
    public static function riderCash(int $riderId): array
    {
        return DB::all("SELECT d.*, o.order_no, o.customer_id FROM cf_deliveries d JOIN cf_orders o ON o.id = d.order_id
                         WHERE d.rider_id = :r AND d.status = 'delivered' AND d.cod_collected > 0 AND d.remittance_id IS NULL ORDER BY d.delivered_at", ['r' => $riderId]);
    }

    /** The cashier receives a rider's cash: each COD order is paid at the counter (cash in this drawer), the difference is recorded */
    public static function remit(int $riderId, float $received, string $note, string $idem): int
    {
        return DB::tx(function () use ($riderId, $received, $note, $idem) {
            if (($done = MB::claim($idem, 'remittance')) !== null) {
                return (int)substr($done, 1);
            }
            $rows = self::riderCash($riderId);
            if (!$rows) {
                fail('This rider has no cash on delivery to remit.');
            }
            $expected = r2(array_sum(array_column($rows, 'cod_collected')));
            $cash = DB::row("SELECT id FROM payment_methods WHERE method_type = 'cash' AND is_active = 1 ORDER BY id LIMIT 1");
            $rid = DB::insert('cf_rider_remittances', ['remit_no' => Seq::next('cf_remit'), 'rider_id' => $riderId, 'session_id' => Billing::openSession()['id'] ?? null,
                'expected' => $expected, 'received' => r2($received), 'variance' => r2($received - $expected), 'note' => mb_substr($note, 0, 160) ?: null, 'received_by' => Auth::id()]);
            foreach ($rows as $d) {
                $inv = Billing::invoiceFor('cf_order', (int)$d['order_id']);
                if ($inv && (float)$inv['balance'] > 0.004) {
                    Billing::collect(['customer_id' => (int)$d['customer_id'], 'allocations' => [(int)$inv['id'] => min((float)$inv['balance'], (float)$d['cod_collected'])],
                        'tenders' => [['method_id' => (int)$cash['id'], 'amount' => min((float)$inv['balance'], (float)$d['cod_collected'])]], 'channel' => 'counter',
                        'note' => 'COD remitted by rider (' . $d['order_no'] . ')']);
                }
                DB::update('cf_deliveries', ['remittance_id' => $rid], 'id = :id', ['id' => $d['id']]);
            }
            if (abs($received - $expected) >= 0.01) {
                Notify::send('cf', 'approval', 'Rider remittance short/over by ' . money($received - $expected), 'Remittance ' . DB::value('SELECT remit_no FROM cf_rider_remittances WHERE id = :id', ['id' => $rid]), 'cf.dispatch');
            }
            MB::claimed($idem, 'R' . $rid);
            return $rid;
        });
    }
}
