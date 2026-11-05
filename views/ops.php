<?php
declare(strict_types=1);

/**
 * Small building blocks of the operations pages: action buttons that post, the post handler that answers them,
 * paging, empty states and AJAX answers. Every action is checked on the server with Access::require (the page
 * right) and, where it touches a business, MB::requireBiz.
 */

/**
 * Runs the action of a posted form: $handlers = [act => fn() => success message]. Success and refusals both come back
 * as a message on the page the user came from (or $back).
 */
function ops_actions(array $handlers, ?string $back = null): void
{
    if (!is_post()) {
        return;
    }
    $act = (string)p('act');
    if (!isset($handlers[$act])) {
        return;
    }
    $back ??= (string)($_SERVER['HTTP_REFERER'] ?? '') ?: current_url();
    $ajax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch';
    try {
        $msg = $handlers[$act]();
        if ($ajax) {
            json_out(['ok' => true, 'message' => is_string($msg) ? $msg : 'Done.'] + (is_array($msg) ? $msg : []));
        }
        if (is_string($msg) && $msg !== '') {
            flash('success', $msg);
        }
        if (is_array($msg) && isset($msg['redirect'])) {
            if (!empty($msg['message'])) {
                flash('success', $msg['message']);
            }
            redirect($msg['redirect']);
        }
    } catch (UserError $e) {
        if (DB::inTransaction()) {
            DB::rollBack();
        }
        if ($ajax) {
            json_out(['ok' => false, 'error' => $e->getMessage()], 422);
        }
        flash('danger', $e->getMessage());
    }
    redirect($back);
}

/** A button that posts one action (with a confirmation question when given) */
function act_btn(string $act, string $label, array $fields = [], string $class = 'btn-outline-secondary', string $icon = '', string $confirm = '', string $action = ''): string
{
    $h = '<form method="post" class="d-inline"' . ($action !== '' ? ' action="' . h($action) . '"' : '') . '>' . csrf_field() . '<input type="hidden" name="act" value="' . h($act) . '">';
    foreach ($fields as $k => $v) {
        $h .= '<input type="hidden" name="' . h((string)$k) . '" value="' . h((string)$v) . '">';
    }
    return $h . '<button class="btn btn-sm ' . h($class) . '"' . ($confirm !== '' ? ' data-confirm="' . h($confirm) . '"' : '') . '>'
        . ($icon !== '' ? '<i class="bi bi-' . h($icon) . '"></i> ' : '') . h($label) . '</button></form>';
}

function pager(int $total, int $per, int $page): string
{
    $pages = max(1, (int)ceil($total / $per));
    if ($pages <= 1) {
        return '<div class="small text-muted mt-2">' . $total . ' record' . ($total === 1 ? '' : 's') . '</div>';
    }
    $h = '<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mt-2 no-print"><span class="small text-muted">' . $total . ' records, page ' . $page . ' of ' . $pages . '</span><div class="seg">';
    $show = array_unique(array_filter([1, $page - 2, $page - 1, $page, $page + 1, $page + 2, $pages], fn($n) => $n >= 1 && $n <= $pages));
    sort($show);
    $prev = 0;
    foreach ($show as $n) {
        if ($prev && $n > $prev + 1) {
            $h .= '<a class="disabled">...</a>';
        }
        $h .= '<a class="' . ($n === $page ? 'on' : '') . '" href="' . h(current_url(['pg' => $n])) . '">' . $n . '</a>';
        $prev = $n;
    }
    return $h . '</div></div>';
}

function page_no(): int
{
    return max(1, (int)g('pg', '1'));
}

function empty_state(string $text, string $icon = 'inbox'): string
{
    return '<div class="empty"><i class="bi bi-' . h($icon) . '"></i>' . h($text) . '</div>';
}

function peso($v): string
{
    return MB::peso($v);
}

/** Business filter as segmented keys (only the businesses the user may see) */
function biz_seg(?string $current, string $param = 'biz', bool $withAll = true): string
{
    $h = '<div class="seg">';
    if ($withAll) {
        $h .= '<a class="' . ($current ? '' : 'on') . '" href="' . h(current_url([$param => null, 'pg' => null])) . '">All</a>';
    }
    foreach (MB::bizOptions() as $c => $n) {
        $h .= '<a class="' . ($current === $c ? 'on' : '') . '" href="' . h(current_url([$param => $c, 'pg' => null])) . '">' . h($n) . '</a>';
    }
    return $h . '</div>';
}

/** The tabs of a page (segmented keys that change one query parameter) */
function ops_tabs(array $tabs, string $current, string $param = 'tab'): string
{
    $h = '<div class="mb-3"><div class="seg" role="tablist">';
    foreach ($tabs as $k => $label) {
        $on = $current === (string)$k;
        $h .= '<a class="' . ($on ? 'on' : '') . '" role="tab" aria-selected="' . ($on ? 'true' : 'false') . '" href="' . h(current_url([$param => $k, 'pg' => null, 'a' => null, 'id' => null])) . '">' . $label . '</a>';
    }
    return $h . '</div></div>';
}

/** Customer picker with a quick "new customer" option (name + mobile) */
function customer_picker(string $name = 'customer_id', $value = null, bool $allowNew = true, string $label = 'Customer'): string
{
    $opts = MB::customerOptions();
    $h = '<label class="form-label">' . h($label) . '</label><select class="form-select" name="' . h($name) . '" data-combo>'
        . options($opts, $value ?: MB::walkInId()) . '</select>';
    if ($allowNew) {
        $h .= '<details class="mt-1 small"><summary class="text-muted" style="cursor:pointer">New customer instead</summary><div class="row g-2 mt-1">'
            . '<div class="col-7"><input class="form-control form-control-sm" name="new_name" placeholder="Full name" value="' . h(p('new_name')) . '"></div>'
            . '<div class="col-5"><input class="form-control form-control-sm" name="new_mobile" placeholder="Mobile no." value="' . h(p('new_mobile')) . '"></div></div></details>';
    }
    return $h;
}

/** The customer chosen on a form (a new one is made from the name and mobile when filled in) */
function posted_customer(string $name = 'customer_id'): int
{
    $new = trim((string)p('new_name'));
    if ($new !== '') {
        return MB::findOrCreateCustomer($new, (string)p('new_mobile'));
    }
    $id = pint($name);
    if (!$id || !DB::value('SELECT id FROM customers WHERE id = :id', ['id' => $id])) {
        return MB::walkInId();
    }
    return $id;
}

/** Line of a definition list */
function dl_row(string $label, string $html): string
{
    return '<dt>' . h($label) . '</dt><dd>' . $html . '</dd>';
}

/** Time ago in words for the boards */
function ago(?string $dt): string
{
    if (!$dt) {
        return '';
    }
    $m = (int)floor((MB::ts() - strtotime($dt)) / 60);
    if ($m < 1) {
        return 'just now';
    }
    if ($m < 60) {
        return $m . ' min ago';
    }
    if ($m < 1440) {
        return floor($m / 60) . ' h ' . ($m % 60) . ' min ago';
    }
    return fdatetime($dt);
}

/** Epoch milliseconds for the live timers (data-since, data-left) */
function ms(?string $dt): int
{
    return $dt ? strtotime($dt) * 1000 : 0;
}

/** Paid / balance line of an invoice for a source */
function pay_state(string $type, int $id): string
{
    $inv = Billing::invoiceFor($type, $id);
    if (!$inv) {
        return '<span class="muted">Not billed yet</span>';
    }
    if ($inv['status'] === 'void') {
        return MB::status('void');
    }
    return MB::status($inv['status']) . ($inv['status'] !== 'paid' ? ' <span class="muted">' . h(peso($inv['balance'])) . ' due</span>' : '');
}

/** "Collect at checkout" link for a customer's open invoices */
function checkout_link(int $customerId, string $label = 'Collect payment', string $class = 'btn-primary', array $extra = []): string
{
    if (!Access::can('bill.checkout', 'create')) {
        return '';
    }
    return '<a class="btn btn-sm ' . h($class) . '" href="' . h(url('bill.checkout', ['customer' => $customerId] + $extra)) . '"><i class="bi bi-cash-coin"></i> ' . h($label) . '</a>';
}

/** Button link to another page, shown only when the user may open that page */
function page_btn(string $pageKey, array $params, string $label, string $class = 'btn-outline-secondary', string $icon = ''): string
{
    return Access::page($pageKey) ? btn_link(url($pageKey, $params), $label, $class, $icon) : '';
}
