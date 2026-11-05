<?php
declare(strict_types=1);

/**
 * Materials and ingredients leaving stock through operations: carwash job materials, coffee recipes at the bar,
 * wastage and spillage. Each one is an accounting Inventory Adjustment at the business's stock location, costed
 * at the weighted average of the books, charged to the business's cost account under its class.
 *
 * Each source and purpose is posted once: mb_postings has a unique key on (source, purpose), claimed before the
 * stock moves, so a retried or double-clicked request can never take the stock twice. Stock may not go below
 * zero unless the item allows it, or the user has the approve right on Wastage & Other Usage.
 */
final class StockUse
{
    /**
     * $lines = [[item_id, qty in the item's base unit, description]]. Returns the adjustment's id (an existing one when the
     * source was posted already) or null when there was nothing to take.
     */
    public static function consume(string $business, string $sourceType, int $sourceId, string $purpose, array $lines, string $memo,
                                   ?string $date = null, bool $allowNegative = false, ?int $siteId = null, ?int $accountId = null): ?int
    {
        return DB::tx(function () use ($business, $sourceType, $sourceId, $purpose, $lines, $memo, $date, $allowNegative, $siteId, $accountId) {
            $byItem = [];
            foreach ($lines as $l) {
                $q = round((float)$l[1], 6);
                if ($q <= 0 || !(int)$l[0]) {
                    continue;
                }
                $k = (int)$l[0];
                $byItem[$k] = ['qty' => ($byItem[$k]['qty'] ?? 0) + $q, 'desc' => $l[2] ?? null];
            }
            if (!$byItem) {
                return null;
            }
            try {
                DB::insert('mb_postings', ['source_type' => $sourceType, 'source_id' => $sourceId, 'purpose' => $purpose, 'created_by' => Auth::id()]);
            } catch (PDOException $e) {
                if ((string)($e->errorInfo[1] ?? '') === '1062') {
                    $t = DB::value('SELECT txn_id FROM mb_postings WHERE source_type = :s AND source_id = :i AND purpose = :p', ['s' => $sourceType, 'i' => $sourceId, 'p' => $purpose]);
                    return $t ? (int)$t : null;
                }
                throw $e;
            }
            $biz = MB::biz($business);
            $site = $siteId ?: (int)($biz['site_id'] ?? 0);
            if (!$site) {
                fail('No stock location is set for ' . MB::name($business) . ' (Business Settings > Businesses & Branches).');
            }
            $txLines = [];
            $short = [];
            foreach ($byItem as $itemId => $x) {
                $item = DB::row('SELECT i.id, i.code, i.name, i.item_type, i.unit, COALESCE(p.allow_negative, 0) AS allow_negative
                                   FROM items i LEFT JOIN mb_item_profiles p ON p.item_id = i.id WHERE i.id = :id', ['id' => $itemId]);
                if (!$item || !Stock::isTracked($item['item_type'])) {
                    continue;
                }
                $have = Stock::onHand($itemId, $site);
                if ($have - $x['qty'] < -0.000001 && !(int)$item['allow_negative'] && !$allowNegative) {
                    $short[] = $item['name'] . ' (needs ' . qty($x['qty']) . ' ' . $item['unit'] . ', ' . qty($have) . ' on hand)';
                }
                $txLines[] = ['line_kind' => 'item', 'item_id' => $itemId, 'qty' => -round($x['qty'], 4), 'description' => mb_substr((string)($x['desc'] ?: $memo), 0, 255),
                    'site_id' => $site, 'class_id' => $biz['class_id'] ?? null];
            }
            if ($short) {
                fail('Not enough stock at ' . DB::value('SELECT name FROM sites WHERE id = :s', ['s' => $site]) . ': ' . implode('; ', $short)
                    . '. Receive the stock first, or ask a manager to approve going below zero.');
            }
            if (!$txLines) {
                return null;
            }
            $txnId = Txn::save('inventory_adjustment', [
                'txn_date' => $date ?? today(), 'site_id' => $site, 'status' => 'open', 'memo' => mb_substr($memo, 0, 255),
                'account_id' => $accountId ?: (int)($biz['cost_account_id'] ?? 0) ?: Accts::get('inventory_adjustment'),
                'class_id' => $biz['class_id'] ?? null, 'ref_no' => mb_substr($sourceType . '#' . $sourceId, 0, 60),
            ], $txLines, null, ['reason' => $memo]);
            $cost = r2(-(float)DB::value('SELECT COALESCE(SUM(cost_amount),0) FROM transaction_lines WHERE txn_id = :t', ['t' => $txnId]));
            DB::update('mb_postings', ['txn_id' => $txnId, 'amount' => abs($cost)], 'source_type = :s AND source_id = :i AND purpose = :p',
                ['s' => $sourceType, 'i' => $sourceId, 'p' => $purpose]);
            return $txnId;
        });
    }

    /** Cost of each item line of an adjustment, by item (positive amounts) */
    public static function costs(int $txnId): array
    {
        return array_map(fn($v) => abs((float)$v), DB::pairs('SELECT item_id, SUM(cost_amount) FROM transaction_lines WHERE txn_id = :t GROUP BY item_id', ['t' => $txnId]));
    }

    public static function posted(string $sourceType, int $sourceId, string $purpose): ?array
    {
        return DB::row('SELECT * FROM mb_postings WHERE source_type = :s AND source_id = :i AND purpose = :p', ['s' => $sourceType, 'i' => $sourceId, 'p' => $purpose]);
    }

    /** Average cost now (per base unit) */
    public static function unitCost(int $itemId): float
    {
        $r = DB::row('SELECT avg_cost, cost FROM items WHERE id = :id', ['id' => $itemId]);
        return $r ? ((float)$r['avg_cost'] > 0 ? (float)$r['avg_cost'] : (float)$r['cost']) : 0.0;
    }

    /** Materials of the businesses at or below their reorder level, at the business's own location */
    public static function lowStock(?string $business = null): array
    {
        $p = [];
        $cond = $business ? 'AND p.business = :b' : '';
        if ($business) {
            $p['b'] = $business;
        }
        $rows = DB::all("SELECT i.id, i.code, i.name, i.unit, i.reorder_point, p.min_stock, p.business, b.site_id,
                                COALESCE(s.qty_on_hand, 0) AS on_hand
                           FROM mb_item_profiles p JOIN items i ON i.id = p.item_id
                           JOIN mb_businesses b ON b.code = p.business
                           LEFT JOIN item_site_stock s ON s.item_id = i.id AND s.site_id = b.site_id
                          WHERE i.is_active = 1 $cond ORDER BY p.business, i.name", $p);
        $out = [];
        foreach ($rows as $r) {
            $level = max((float)$r['reorder_point'], (float)$r['min_stock']);
            if ($level > 0 && (float)$r['on_hand'] <= $level) {
                $r['level'] = $level;
                $out[] = $r;
            }
        }
        return $out;
    }

    /** Quantity typed in a unit of the item's U/M set, in the item's base unit */
    public static function toBase(int $itemId, float $qty, ?int $uomId): float
    {
        if (!$uomId) {
            return $qty;
        }
        if (!Uom::unitBelongsTo($uomId, $itemId)) {
            fail('The unit chosen does not belong to that item.');
        }
        return round($qty * Uom::factor($uomId), 6);
    }

    /** Units of an item's set: [uom_id => code] (empty when the item has a single unit) */
    public static function units(int $itemId): array
    {
        return DB::pairs('SELECT u.id, u.code FROM uom_units u JOIN items i ON i.uom_set_id = u.set_id WHERE i.id = :i ORDER BY u.factor DESC', ['i' => $itemId]);
    }

    /** Materials for drop-downs: [id => "Name (unit)"] for one business */
    public static function itemOptions(?string $business = null): array
    {
        $p = [];
        $sql = "SELECT i.id, CONCAT(i.name, ' (', COALESCE(i.unit, ''), ')') FROM items i LEFT JOIN mb_item_profiles p ON p.item_id = i.id
                 WHERE i.is_active = 1 AND i.item_type = 'inventory'";
        if ($business) {
            $sql .= ' AND (p.business = :b OR p.business IS NULL)';
            $p['b'] = $business;
        }
        return DB::pairs($sql . ' ORDER BY i.name', $p);
    }

    // ================================================================== wastage and other usage

    public const USAGE_REASONS = ['expired' => 'Expired or spoiled', 'spilled' => 'Spilled or broken', 'remade' => 'Remade (wrong order)', 'sampling' => 'Tasting and samples',
        'staff_meal' => 'Staff meals', 'cleaning' => 'Cleaning the premises', 'damaged' => 'Damaged in storage', 'other' => 'Other'];

    /**
     * Records material used outside a job or an order. $lines = [[item_id, qty, uom_id or null]]. Within the user's limit
     * it is posted at once (an adjustment to the Wastage account, or to the business's cost account for cleaning and
     * staff meals); above it, it waits for a manager (approve right on Wastage & Other Usage).
     */
    public static function recordUsage(string $business, array $lines, string $reason, string $note): int
    {
        MB::requireBiz($business);
        if (!isset(self::USAGE_REASONS[$reason])) {
            fail('Choose the reason.');
        }
        if (trim($note) === '' && $reason === 'other') {
            fail('Describe what the material was used for.');
        }
        $rows = [];
        $est = 0.0;
        foreach ($lines as $l) {
            $item = (int)$l[0];
            $q = (float)$l[1];
            if (!$item || $q <= 0) {
                continue;
            }
            $base = self::toBase($item, $q, isset($l[2]) && $l[2] ? (int)$l[2] : null);
            $rows[] = [$item, $base];
            $est += $base * self::unitCost($item);
        }
        if (!$rows) {
            fail('Enter at least one material and its quantity.');
        }
        return DB::tx(function () use ($business, $rows, $reason, $note, $est) {
            $no = Seq::next('ops_usage');
            $limit = (float)MB::setting('usage_approval_amount');
            $needsOk = $limit > 0 && $est > $limit && !Access::can('ops.usage', 'approve');
            $id = DB::insert('ops_stock_usage', ['usage_no' => $no, 'business' => $business, 'site_id' => MB::siteId($business), 'reason' => $reason,
                'note' => mb_substr(trim($note), 0, 255) ?: null, 'status' => $needsOk ? 'submitted' : 'posted', 'total_cost' => r2($est), 'created_by' => Auth::id()]);
            foreach ($rows as [$item, $q]) {
                DB::insert('ops_stock_usage_lines', ['usage_id' => $id, 'item_id' => $item, 'qty' => $q, 'cost' => r2($q * self::unitCost($item))]);
            }
            if ($needsOk) {
                Notify::send($business, 'approval', 'Usage ' . $no . ' to approve: ' . money($est), self::USAGE_REASONS[$reason], 'ops.usage', [], null, 'ops.usage');
            } else {
                self::postUsage($id);
            }
            return $id;
        });
    }

    public static function approveUsage(int $id, bool $ok, string $note = ''): void
    {
        DB::tx(function () use ($id, $ok, $note) {
            $u = DB::row("SELECT * FROM ops_stock_usage WHERE id = :id AND status = 'submitted' FOR UPDATE", ['id' => $id]);
            if (!$u) {
                fail('This usage is not waiting for approval.');
            }
            if ($ok) {
                DB::update('ops_stock_usage', ['approved_by' => Auth::id()], 'id = :id', ['id' => $id]);
                self::postUsage($id);
            } else {
                DB::update('ops_stock_usage', ['status' => 'rejected', 'approved_by' => Auth::id(), 'note' => mb_substr(($u['note'] ? $u['note'] . ' / ' : '') . 'Rejected: ' . $note, 0, 255)], 'id = :id', ['id' => $id]);
            }
            Audit::log($ok ? 'approve' : 'reject', 'ops', 'stock_usage', $id, $u['usage_no'], ['page_key' => 'ops.usage', 'amount' => $u['total_cost'], 'reason' => $note ?: null]);
        });
    }

    private static function postUsage(int $id): void
    {
        $u = DB::row('SELECT * FROM ops_stock_usage WHERE id = :id', ['id' => $id]);
        $lines = DB::all('SELECT l.item_id, l.qty, i.name FROM ops_stock_usage_lines l JOIN items i ON i.id = l.item_id WHERE l.usage_id = :u', ['u' => $id]);
        $acct = in_array($u['reason'], ['cleaning', 'staff_meal', 'sampling'], true) ? (int)(MB::biz($u['business'])['cost_account_id'] ?? 0)
            : (int)(DB::value("SELECT id FROM accounts WHERE code = :c", ['c' => MB::setting('wastage_account_code')]) ?: 0);
        $memo = (self::USAGE_REASONS[$u['reason']] ?? 'Usage') . ' ' . $u['usage_no'] . ($u['note'] ? ': ' . $u['note'] : '');
        $txn = self::consume($u['business'], 'wastage', $id, 'wastage', array_map(fn($l) => [(int)$l['item_id'], (float)$l['qty'], $l['name']], $lines), $memo, null, false, (int)$u['site_id'], $acct ?: null);
        $costs = $txn ? self::costs($txn) : [];
        foreach (DB::all('SELECT id, item_id FROM ops_stock_usage_lines WHERE usage_id = :u', ['u' => $id]) as $l) {
            DB::update('ops_stock_usage_lines', ['cost' => r2($costs[(int)$l['item_id']] ?? 0)], 'id = :id', ['id' => $l['id']]);
        }
        DB::update('ops_stock_usage', ['status' => 'posted', 'txn_id' => $txn, 'total_cost' => r2(array_sum($costs))], 'id = :id', ['id' => $id]);
    }
}
