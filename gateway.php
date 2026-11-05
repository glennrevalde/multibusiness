<?php
declare(strict_types=1);

/**
 * Payment gateway callback (webhook). The gateway POSTs JSON:
 *   {"provider": "paymongo", "event_id": "evt_123", "reference": "PB-000123", "amount": 550.00, "status": "paid", "method": "gcash"}
 * signed with the shared secret of Operations Settings: header X-Signature = hex HMAC-SHA256 of the raw body.
 *
 *   - A bad or missing signature is refused (401) and nothing is recorded in the books.
 *   - Every event is stored once (unique provider + event id): a callback sent twice records the payment once.
 *   - A paid event becomes a collection on the invoice of the booking / order / job named by the reference, posted
 *     at once (the gateway already confirmed the money), and the booking or order moves on as with any payment.
 */
require __DIR__ . '/app/bootstrap.php';
require __DIR__ . '/views/layout.php';
PublicSite::boot();
header('Content-Type: application/json');

$out = function (int $code, array $body): never {
    http_response_code($code);
    echo json_encode($body);
    exit;
};
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    $out(405, ['ok' => false, 'error' => 'POST only']);
}
if (MB::setting('gateway_enabled') !== '1' || MB::setting('gateway_secret') === '') {
    $out(503, ['ok' => false, 'error' => 'Gateway callbacks are switched off']);
}
$raw = (string)file_get_contents('php://input');
if (strlen($raw) > 20000) {
    $out(413, ['ok' => false, 'error' => 'Too large']);
}
$sig = strtolower(trim((string)($_SERVER['HTTP_X_SIGNATURE'] ?? '')));
$good = hash_equals(hash_hmac('sha256', $raw, MB::setting('gateway_secret')), $sig);
$e = json_decode($raw, true);
if (!$good) {
    Audit::log('access_denied', 'bill', 'gateway', null, 'Bad gateway signature', ['page_key' => 'bill.payments', 'reason' => 'from ' . ($_SERVER['REMOTE_ADDR'] ?? '?')]);
    $out(401, ['ok' => false, 'error' => 'Bad signature']);
}
if (!is_array($e) || empty($e['event_id']) || empty($e['reference'])) {
    $out(422, ['ok' => false, 'error' => 'event_id and reference are required']);
}
$provider = mb_substr(preg_replace('/[^a-z0-9_]/', '', strtolower((string)($e['provider'] ?? 'gateway'))), 0, 20) ?: 'gateway';
$eventId = mb_substr((string)$e['event_id'], 0, 80);
$ref = strtoupper(mb_substr(trim((string)$e['reference']), 0, 40));
$amount = round((float)($e['amount'] ?? 0), 2);
$status = mb_substr(strtolower((string)($e['status'] ?? '')), 0, 20);

try {
    $evId = DB::insert('bl_gateway_events', ['provider' => $provider, 'event_id' => $eventId, 'reference' => $ref, 'amount' => $amount, 'status' => $status,
        'signature_ok' => 1, 'payload' => mb_substr($raw, 0, 4000), 'received_at' => date('Y-m-d H:i:s')]);
} catch (PDOException $ex) {
    if ((string)($ex->errorInfo[1] ?? '') === '1062') {
        $out(200, ['ok' => true, 'duplicate' => true]);
    }
    throw $ex;
}
if ($status !== 'paid') {
    DB::update('bl_gateway_events', ['result' => 'ignored: ' . $status], 'id = :id', ['id' => $evId]);
    $out(200, ['ok' => true, 'result' => 'ignored']);
}
try {
    $inv = DB::row("SELECT * FROM bl_invoices WHERE source_ref = :r AND status IN ('open','partial') ORDER BY id DESC LIMIT 1", ['r' => $ref]);
    if (!$inv) {
        fail('No open invoice for ' . $ref);
    }
    $inv = Billing::refresh((int)$inv['id']);
    if ($amount <= 0 || $amount > (float)$inv['balance'] + 0.004) {
        fail('Amount ' . $amount . ' does not fit the balance ' . $inv['balance']);
    }
    $method = (int)DB::value("SELECT id FROM payment_methods WHERE is_active = 1 AND method_type = :t ORDER BY (LOWER(name) = :n) DESC, id LIMIT 1",
        ['t' => in_array(strtolower((string)($e['method'] ?? '')), ['card', 'credit_card'], true) ? 'card' : 'ewallet', 'n' => strtolower((string)($e['method'] ?? ''))]);
    $rid = Billing::collect(['customer_id' => (int)$inv['customer_id'], 'allocations' => [(int)$inv['id'] => $amount], 'channel' => 'gateway', 'idem' => 'gw-' . substr(hash('sha256', $provider . '|' . $eventId), 0, 48),
        'note' => 'Gateway ' . $provider . ' ' . $eventId, 'tenders' => [['method_id' => $method, 'amount' => $amount, 'reference' => mb_substr($eventId, 0, 60)]]]);
    $tender = (int)DB::value('SELECT id FROM bl_tenders WHERE receipt_id = :r ORDER BY id LIMIT 1', ['r' => $rid]);
    DB::update('bl_gateway_events', ['tender_id' => $tender, 'result' => 'posted'], 'id = :id', ['id' => $evId]);
    $out(200, ['ok' => true, 'result' => 'posted', 'receipt' => DB::value('SELECT receipt_no FROM bl_receipts WHERE id = :r', ['r' => $rid])]);
} catch (UserError $ex) {
    DB::update('bl_gateway_events', ['result' => mb_substr('refused: ' . $ex->getMessage(), 0, 160)], 'id = :id', ['id' => $evId]);
    Notify::send(null, 'payment_review', 'Gateway payment needs attention', $ref . ': ' . $ex->getMessage(), 'bill.payments', ['tab' => 'review'], null, 'bill.payments');
    $out(200, ['ok' => false, 'result' => 'refused', 'error' => $ex->getMessage()]);
}
