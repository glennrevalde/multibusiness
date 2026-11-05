<?php
declare(strict_types=1);

/**
 * A visit ties together what one customer used on one occasion: a court booking and the drinks ordered for it, a
 * carwash job and the coffee bought in the lounge while waiting. Each keeps its own invoice, business, costs and
 * revenue; the visit lets the cashier settle them together and the reports show them side by side.
 */
final class Visits
{
    private const SOURCES = ['pb_reservation' => 'pb_reservations', 'cw_job' => 'cw_jobs'];

    public static function customerOf(string $type, int $id): ?int
    {
        $t = self::SOURCES[$type] ?? null;
        if (!$t) {
            return null;
        }
        $c = DB::value("SELECT customer_id FROM $t WHERE id = :id", ['id' => $id]);
        return $c ? (int)$c : null;
    }

    /** The visit of a booking or job (made the first time something is added to it) */
    public static function link(string $type, int $id, int $customerId): ?int
    {
        $t = self::SOURCES[$type] ?? null;
        if (!$t) {
            fail('Unknown visit link.');
        }
        $row = DB::row("SELECT * FROM $t WHERE id = :id FOR UPDATE", ['id' => $id]);
        if (!$row) {
            fail('The booking or job to link to was not found.');
        }
        if ($row['visit_id']) {
            return (int)$row['visit_id'];
        }
        $date = substr((string)($row['starts_at'] ?? $row['arrived_at'] ?? today()), 0, 10);
        $vid = DB::insert('bl_visits', ['visit_no' => Seq::next('bl_visit'), 'customer_id' => (int)$row['customer_id'], 'branch_id' => $row['branch_id'] ?? null,
            'visit_date' => $date, 'note' => ($type === 'pb_reservation' ? 'Court ' : 'Carwash ') . ($row['ref_no'] ?? $row['job_no']), 'created_by' => Auth::id()]);
        DB::update($t, ['visit_id' => $vid], 'id = :id', ['id' => $id]);
        DB::run('UPDATE bl_invoices SET visit_id = :v WHERE source_type = :t AND source_id = :i', ['v' => $vid, 't' => $type, 'i' => $id]);
        return $vid;
    }

    /** Bookings and jobs open now that a coffee order can be linked to: [type:id => label] */
    public static function openLinks(): array
    {
        $out = [];
        foreach (DB::all("SELECT r.id, r.ref_no, c.name AS court, cu.name AS customer, r.starts_at FROM pb_reservations r JOIN pb_courts c ON c.id = r.court_id
                           JOIN customers cu ON cu.id = r.customer_id WHERE r.status IN ('confirmed','checked_in','in_progress') AND DATE(r.starts_at) = CURDATE() ORDER BY r.starts_at") as $r) {
            $out['pb_reservation:' . $r['id']] = 'Court: ' . $r['court'] . ' ' . MB::time($r['starts_at']) . ', ' . $r['customer'] . ' (' . $r['ref_no'] . ')';
        }
        foreach (DB::all("SELECT j.id, j.job_no, j.plate_no, cu.name AS customer FROM cw_jobs j JOIN customers cu ON cu.id = j.customer_id
                           WHERE j.status IN ('queued','assigned','washing','paused','detailing','quality_check','rework','completed') ORDER BY j.arrived_at") as $j) {
            $out['cw_job:' . $j['id']] = 'Carwash: ' . $j['plate_no'] . ', ' . $j['customer'] . ' (' . $j['job_no'] . ')';
        }
        return $out;
    }
}
