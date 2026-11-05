<?php
declare(strict_types=1);

/**
 * In-app notifications: new and cancelled bookings, courts about to start, overtime, carwash jobs ready to release,
 * new coffee orders, orders ready, rider pickups, low stock, payments to verify, approvals.
 *
 * A notification goes to one person, or to everyone who can open a page (and who may work with its business).
 * Read / unread is kept per person. E-mail and SMS are optional channels switched on in Operations Settings;
 * without a mail or SMS gateway configured they are only recorded, never faked as sent.
 */
final class Notify
{
    public static function ready(): bool
    {
        return MB::ready();
    }

    public static function send(?string $business, string $event, string $title, string $body = '', ?string $linkPage = null, array $linkParams = [],
                                ?int $forUser = null, ?string $forPage = null): int
    {
        return DB::insert('mb_notifications', [
            'business' => $business, 'event' => mb_substr($event, 0, 30), 'title' => mb_substr($title, 0, 160), 'body' => $body !== '' ? mb_substr($body, 0, 255) : null,
            'link_page' => $linkPage, 'link_params' => $linkParams ? http_build_query($linkParams) : null,
            'for_user_id' => $forUser, 'for_page' => $forPage ?? ($forUser ? null : $linkPage),
        ]);
    }

    /** The notifications this user may see (newest first) */
    public static function visible(int $limit = 50, bool $unreadOnly = false, ?int $userId = null): array
    {
        $userId ??= Auth::id();
        if (!$userId) {
            return [];
        }
        $p = ['u' => $userId, 'u2' => $userId];
        $sql = 'SELECT n.*, r.read_at FROM mb_notifications n
                  LEFT JOIN mb_notification_reads r ON r.notification_id = n.id AND r.user_id = :u
                 WHERE (n.for_user_id = :u2 OR n.for_user_id IS NULL) AND n.created_at >= NOW() - INTERVAL 14 DAY'
            . ($unreadOnly ? ' AND r.read_at IS NULL' : '') . ' ORDER BY n.id DESC LIMIT 300';
        $out = [];
        foreach (DB::all($sql, $p) as $n) {
            if ($n['for_user_id'] === null) {
                if ($n['for_page'] && !Access::page((string)$n['for_page'], $userId)) {
                    continue;
                }
                if ($n['business'] && !MB::can((string)$n['business'], $userId)) {
                    continue;
                }
            }
            $out[] = $n;
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    public static function unreadCount(?int $userId = null): int
    {
        try {
            return count(self::visible(100, true, $userId));
        } catch (Throwable $e) {
            return 0;
        }
    }

    public static function markRead(array $ids, ?int $userId = null): void
    {
        $userId ??= Auth::id();
        foreach ($ids as $id) {
            DB::run('INSERT IGNORE INTO mb_notification_reads (notification_id, user_id) VALUES (:n, :u)', ['n' => (int)$id, 'u' => $userId]);
        }
    }

    public static function link(array $n): ?string
    {
        if (!$n['link_page'] || !Access::pageDef((string)$n['link_page'])) {
            return null;
        }
        parse_str((string)$n['link_params'], $params);
        return url((string)$n['link_page'], $params);
    }

    /**
     * Time-based alerts, checked whenever someone opens a page (at most once a minute): courts starting within
     * 15 minutes, sessions running into overtime, booking holds that ran out, low stock once a day.
     */
    public static function sweep(): void
    {
        if (!self::ready()) {
            return;
        }
        $key = 'mb_sweep_at' . (Tenant::id() ? ':' . Tenant::id() : '');
        if (PHP_SAPI !== 'cli' && (int)($_SESSION[$key] ?? 0) > MB::ts() - 60) {
            return;
        }
        $_SESSION[$key] = MB::ts();
        PB::releaseExpiredHolds();
        foreach (DB::all("SELECT r.id, r.ref_no, r.starts_at, c.name AS court FROM pb_reservations r JOIN pb_courts c ON c.id = r.court_id
                           WHERE r.status = 'confirmed' AND r.starts_at BETWEEN NOW() AND NOW() + INTERVAL 15 MINUTE") as $r) {
            self::once('pb', 'court_soon', 'pb_reservation', (int)$r['id'], $r['court'] . ' starts at ' . MB::time($r['starts_at']), 'Booking ' . $r['ref_no'] . ' is about to start.', 'pb.board');
        }
        foreach (DB::all("SELECT r.id, r.ref_no, c.name AS court FROM pb_reservations r JOIN pb_courts c ON c.id = r.court_id
                           WHERE r.status IN ('checked_in','in_progress') AND r.ends_at < NOW() - INTERVAL " . (int)MB::setting('pb_overtime_grace') . " MINUTE") as $r) {
            self::once('pb', 'overtime', 'pb_reservation', (int)$r['id'], $r['court'] . ' is in overtime', 'Booking ' . $r['ref_no'] . ' passed its end time. Check out or extend it.', 'pb.board');
        }
        $day = date('Ymd');
        if (!DB::value("SELECT id FROM mb_notifications WHERE event = 'low_stock' AND link_params = :d", ['d' => 'day=' . $day])) {
            $low = StockUse::lowStock();
            if ($low) {
                self::send(null, 'low_stock', count($low) . ' item(s) at or below their reorder level', implode(', ', array_slice(array_map(fn($l) => $l['name'], $low), 0, 6)),
                    'ops.stock', ['day' => $day], null, 'ops.stock');
            }
        }
    }

    /** One notification per record and event */
    public static function once(?string $biz, string $event, string $srcType, int $srcId, string $title, string $body, string $page): void
    {
        $tag = $srcType . '=' . $srcId;
        if (!DB::value('SELECT id FROM mb_notifications WHERE event = :e AND link_params = :t', ['e' => $event, 't' => $tag])) {
            DB::insert('mb_notifications', ['business' => $biz, 'event' => $event, 'title' => mb_substr($title, 0, 160), 'body' => $body, 'link_page' => $page,
                'link_params' => $tag, 'for_page' => $page]);
        }
    }
}
