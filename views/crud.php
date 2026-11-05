<?php
declare(strict_types=1);

/**
 * Setup tables (courts, rates, bays, services, menu items, tables, zones...). One definition gives the list, the add / edit
 * dialog, saving with checks and the audit trail, and removing (or switching off a row that other records still use).
 *
 *   $def = [
 *     'id'     => 'courts',                 // unique on the page; the posted form carries it
 *     'table'  => 'pb_courts', 'pk' => 'id',
 *     'title'  => 'Courts', 'icon' => 'grid-3x3', 'noun' => 'court',
 *     'page'   => 'pb.courts',              // the page right checked for create / edit / delete
 *     'fields' => [ name => [label, type, required, options, default, help, col, max, min, list, render, unique] ],
 *     'fixed'  => ['court_id' => 5],        // set on every row (child tables) and part of the WHERE
 *     'where'  => 'extra SQL', 'params' => [], 'order' => 'sort_order, name',
 *     'validate' => fn(array $data, ?int $id): void,  'after' => fn(int $id, array $data, bool $isNew): void,
 *     'deletable' => fn(array $row): bool|string,     // string = why it cannot be removed
 *     'actions' => fn(array $row): string,            // extra buttons on each row
 *   ];
 *
 * Field types: text, textarea, int, money, decimal, select, check, date, time, days (Mon..Sun as 1..7), multi (codes
 * separated by commas), image (uploaded photo), color.
 */

const CRUD_DAYS = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];

/** Handles a posted add / edit / remove of any of the given definitions (call before layout_start) */
function crud_handle(array ...$defs): void
{
    if (!is_post() || !in_array(p('act'), ['crud_save', 'crud_delete'], true)) {
        return;
    }
    foreach ($defs as $def) {
        if (($def['id'] ?? '') !== p('crud')) {
            continue;
        }
        ops_actions([
            'crud_save' => fn() => crud_save($def),
            'crud_delete' => fn() => crud_delete($def),
        ]);
    }
}

function crud_row(array $def, int $id): ?array
{
    $pk = $def['pk'] ?? 'id';
    $p = ['crud_id' => $id];
    $w = "`$pk` = :crud_id";
    foreach ((array)($def['fixed'] ?? []) as $k => $v) {
        $w .= " AND `$k` = :fx_$k";
        $p["fx_$k"] = $v;
    }
    return DB::row("SELECT * FROM `{$def['table']}` WHERE $w", $p);
}

function crud_save(array $def): string
{
    $id = pint('crud_pk') ?: null;
    Access::require($def['page'], $id ? 'edit' : 'create');
    $old = $id ? crud_row($def, $id) : null;
    if ($id && !$old) {
        fail('That record is no longer there.');
    }
    $data = [];
    foreach ($def['fields'] as $name => $f) {
        if (!empty($f['readonly'])) {
            continue;
        }
        $type = $f['type'] ?? 'text';
        $label = $f['label'] ?? $name;
        $raw = $_POST['f'][$name] ?? null;
        switch ($type) {
            case 'check':
                $v = !empty($raw) ? 1 : 0;
                break;
            case 'int':
                $v = trim((string)$raw) === '' ? null : (int)$raw;
                break;
            case 'money':
            case 'decimal':
                $v = trim((string)$raw) === '' ? null : to_num($raw);
                break;
            case 'days':
            case 'multi':
                $v = implode(',', array_map('strval', array_filter((array)$raw, fn($x) => $x !== '')));
                break;
            case 'select':
                $v = trim((string)$raw);
                if ($v !== '' && !array_key_exists($v, (array)$f['options']) && !array_key_exists((int)$v, (array)$f['options'])) {
                    fail($label . ': choose from the list.');
                }
                $v = $v === '' ? null : $v;
                break;
            case 'image':
                $up = MB::saveUpload('img_' . $name, $f['folder'] ?? 'setup');
                if ($up === null) {
                    continue 2;
                }
                $v = $up;
                break;
            case 'date':
                $v = trim((string)$raw) === '' ? null : date('Y-m-d', strtotime((string)$raw));
                break;
            case 'time':
                $v = trim((string)$raw) === '' ? null : date('H:i:s', strtotime((string)$raw));
                break;
            case 'datetime':
                $v = trim((string)$raw) === '' ? null : date('Y-m-d H:i:s', strtotime(str_replace('T', ' ', (string)$raw)));
                break;
            default:
                $v = trim((string)$raw);
                if (!empty($f['upper'])) {
                    $v = strtoupper($v);
                }
                $v = $v === '' ? null : mb_substr($v, 0, (int)($f['max'] ?? 255));
        }
        if (!empty($f['required']) && ($v === null || $v === '')) {
            fail($label . ' is required.');
        }
        if (isset($f['min']) && $v !== null && (float)$v < (float)$f['min']) {
            fail($label . ' cannot be less than ' . $f['min'] . '.');
        }
        if (!empty($f['unique']) && $v !== null) {
            $p = ['v' => $v];
            $w = "`$name` = :v";
            foreach ((array)($def['fixed'] ?? []) as $k => $fv) {
                $w .= " AND `$k` = :fx_$k";
                $p["fx_$k"] = $fv;
            }
            if ($id) {
                $w .= ' AND `' . ($def['pk'] ?? 'id') . '` <> :me';
                $p['me'] = $id;
            }
            if (DB::value("SELECT COUNT(*) FROM `{$def['table']}` WHERE $w", $p)) {
                fail($label . ' "' . $v . '" is already used.');
            }
        }
        if ($v === null && array_key_exists('default', $f) && !$id) {
            $v = $f['default'];
        }
        if ($v === null && empty($f['nullable']) && in_array($type, ['money', 'decimal', 'int'], true)) {
            $v = 0;
        }
        $data[$name] = $v;
    }
    foreach ((array)($def['fixed'] ?? []) as $k => $v) {
        $data[$k] = $v;
    }
    if (isset($def['validate'])) {
        $data = ($def['validate'])($data, $id) ?? $data;
    }
    $noun = $def['noun'] ?? 'record';
    $pk = $def['pk'] ?? 'id';
    DB::tx(function () use ($def, &$id, $data, $old, $pk) {
        if ($id) {
            DB::update($def['table'], $data, "`$pk` = :crud_id", ['crud_id' => $id]);
        } else {
            $id = (int)DB::insert($def['table'], $data);
        }
        if (isset($def['after'])) {
            ($def['after'])((int)$id, $data, $old === null);
        }
        $label = (string)($data[$def['label_field'] ?? 'name'] ?? $data['code'] ?? $id);
        Audit::log($old ? 'update' : 'create', explode('.', $def['page'])[0], $def['table'], (int)$id, $label, ['page_key' => $def['page'], 'before' => $old, 'after' => $data]);
    });
    return ucfirst($noun) . ($old ? ' saved.' : ' added.');
}

function crud_delete(array $def): string
{
    Access::require($def['page'], 'delete');
    $id = pint('crud_pk');
    $row = crud_row($def, $id);
    if (!$row) {
        fail('That record is no longer there.');
    }
    $pk = $def['pk'] ?? 'id';
    $noun = $def['noun'] ?? 'record';
    if (isset($def['deletable'])) {
        $ok = ($def['deletable'])($row);
        if ($ok !== true) {
            if (array_key_exists('is_active', $row)) {
                DB::update($def['table'], ['is_active' => 0], "`$pk` = :id", ['id' => $id]);
                Audit::log('deactivate', explode('.', $def['page'])[0], $def['table'], $id, (string)($row['name'] ?? $row['code'] ?? $id), ['page_key' => $def['page']]);
                return ucfirst($noun) . ' switched off instead: ' . (is_string($ok) ? $ok : 'other records use it') . '.';
            }
            fail(is_string($ok) ? ucfirst($ok) . '.' : 'Other records use this ' . $noun . '.');
        }
    }
    try {
        DB::run("DELETE FROM `{$def['table']}` WHERE `$pk` = :id", ['id' => $id]);
    } catch (PDOException $e) {
        if (array_key_exists('is_active', $row)) {
            DB::update($def['table'], ['is_active' => 0], "`$pk` = :id", ['id' => $id]);
            return ucfirst($noun) . ' is used by other records, so it was switched off instead.';
        }
        fail('Other records use this ' . $noun . ', so it cannot be removed.');
    }
    Audit::log('delete', explode('.', $def['page'])[0], $def['table'], $id, (string)($row['name'] ?? $row['code'] ?? $id), ['page_key' => $def['page'], 'before' => $row]);
    return ucfirst($noun) . ' removed.';
}

/** Value of a field as shown in the list */
function crud_cell(array $f, $v, array $row): string
{
    if (isset($f['render'])) {
        return ($f['render'])($v, $row);
    }
    switch ($f['type'] ?? 'text') {
        case 'check':
            return (int)$v ? '<i class="bi bi-check2 text-success" aria-label="Yes"></i>' : '<span class="muted">No</span>';
        case 'money':
            return '<span class="num">' . h(money($v)) . '</span>';
        case 'decimal':
            return '<span class="num">' . h(rtrim(rtrim(number_format((float)$v, 4, '.', ','), '0'), '.')) . '</span>';
        case 'select':
            return h((string)($f['options'][$v] ?? $v ?? ''));
        case 'days':
            $d = array_filter(explode(',', (string)$v));
            return count($d) === 7 ? 'Every day' : h(implode(' ', array_map(fn($x) => CRUD_DAYS[(int)$x] ?? $x, $d)));
        case 'multi':
            return h(implode(', ', array_map(fn($x) => (string)($f['options'][$x] ?? $x), array_filter(explode(',', (string)$v)))));
        case 'time':
            return $v ? h(date('g:i A', strtotime((string)$v))) : '';
        case 'date':
            return $v ? h(fdate($v)) : '';
        case 'datetime':
            return $v ? h(date('M j, Y g:i A', strtotime((string)$v))) : '';
        case 'image':
            return $v ? '<img class="crud-thumb" src="' . h(url('file.upload', ['f' => $v])) . '" alt="">' : '';
        default:
            return h((string)($v ?? ''));
    }
}

/** The input of a field in the dialog */
function crud_input(array $f, string $name, string $formId): string
{
    $type = $f['type'] ?? 'text';
    $label = h($f['label'] ?? $name);
    $req = !empty($f['required']) ? ' required' : '';
    $id = $formId . '_' . $name;
    $nm = 'f[' . h($name) . ']';
    $help = !empty($f['help']) ? '<div class="form-text">' . h($f['help']) . '</div>' : '';
    $col = $f['col'] ?? ($type === 'textarea' || $type === 'days' || $type === 'multi' ? 'col-12' : 'col-sm-6');
    $ro = !empty($f['readonly']) ? ' disabled' : '';
    $h = '<div class="' . h($col) . '">';
    switch ($type) {
        case 'check':
            return $h . '<label class="form-check mt-sm-4"><input class="form-check-input" type="checkbox" name="' . $nm . '" value="1" data-f="' . h($name) . '"' . $ro . '> <span class="form-check-label">' . $label . '</span></label>' . $help . '</div>';
        case 'textarea':
            return $h . '<label class="form-label" for="' . $id . '">' . $label . '</label><textarea class="form-control" id="' . $id . '" name="' . $nm . '" rows="2" data-f="' . h($name) . '"' . $req . $ro . '></textarea>' . $help . '</div>';
        case 'select':
            return $h . '<label class="form-label" for="' . $id . '">' . $label . '</label><select class="form-select" id="' . $id . '" name="' . $nm . '" data-f="' . h($name) . '"' . $req . $ro . '>'
                . (empty($f['required']) ? '<option value="">' . h($f['blank'] ?? '') . '</option>' : '') . options((array)$f['options']) . '</select>' . $help . '</div>';
        case 'days':
        case 'multi':
            $opts = $type === 'days' ? CRUD_DAYS : (array)$f['options'];
            $h .= '<div class="form-label">' . $label . '</div><div class="check-keys" data-f="' . h($name) . '" data-multi>';
            foreach ($opts as $k => $l) {
                $h .= '<label><input type="checkbox" name="' . $nm . '[]" value="' . h((string)$k) . '"><span>' . h($l) . '</span></label>';
            }
            return $h . '</div>' . $help . '</div>';
        case 'image':
            return $h . '<label class="form-label" for="' . $id . '">' . $label . '</label><input class="form-control" type="file" accept="image/*" id="' . $id . '" name="img_' . h($name) . '">'
                . '<div class="form-text">JPG, PNG or WebP, up to 6 MB. Leave empty to keep the current photo.</div></div>';
        default:
            $t = ['int' => 'number', 'money' => 'text', 'decimal' => 'text', 'date' => 'date', 'time' => 'time', 'datetime' => 'datetime-local', 'color' => 'color'][$type] ?? 'text';
            $extra = in_array($type, ['money', 'decimal'], true) ? ' inputmode="decimal" class="form-control text-end"' : ' class="form-control' . ($type === 'int' ? ' text-end' : '') . '"';
            if (!empty($f['max']) && $type === 'text') {
                $extra .= ' maxlength="' . (int)$f['max'] . '"';
            }
            if (!empty($f['upper'])) {
                $extra .= ' style="text-transform:uppercase"';
            }
            if (!empty($f['placeholder'])) {
                $extra .= ' placeholder="' . h($f['placeholder']) . '"';
            }
            return $h . '<label class="form-label" for="' . $id . '">' . $label . '</label><input type="' . $t . '" id="' . $id . '" name="' . $nm . '" data-f="' . h($name) . '"' . $extra . $req . $ro . '>' . $help . '</div>';
    }
}

/** List + add / edit dialog of one definition */
function crud_render(array $def): string
{
    $pk = $def['pk'] ?? 'id';
    $p = (array)($def['params'] ?? []);
    $w = '1 = 1';
    foreach ((array)($def['fixed'] ?? []) as $k => $v) {
        $w .= " AND `$k` = :fx_$k";
        $p["fx_$k"] = $v;
    }
    if (!empty($def['where'])) {
        $w .= ' AND ' . $def['where'];
    }
    $rows = $def['rows'] ?? DB::all("SELECT * FROM `{$def['table']}` WHERE $w ORDER BY " . ($def['order'] ?? "`$pk`") . (!empty($def['limit']) ? ' LIMIT ' . (int)$def['limit'] : ''), $p);
    $formId = 'crud_' . $def['id'];
    $canAdd = Access::can($def['page'], 'create') && ($def['can_add'] ?? true);
    $canEdit = Access::can($def['page'], 'edit');
    $canDel = Access::can($def['page'], 'delete') && ($def['can_delete'] ?? true);
    $cols = array_filter($def['fields'], fn($f) => $f['list'] ?? true);
    $noun = $def['noun'] ?? 'record';
    $defaults = [];
    foreach ($def['fields'] as $n => $f) {
        if (array_key_exists('default', $f)) {
            $defaults[$n] = $f['default'];
        }
    }

    $h = '<div class="card mb-3 crud" id="' . h($formId) . '_card"><div class="card-header"><i class="bi bi-' . h($def['icon'] ?? 'list-ul') . '"></i> ' . h($def['title'])
        . '<span class="ms-auto d-flex align-items-center gap-2"><span class="small text-muted">' . count($rows) . '</span>'
        . ($canAdd ? '<button type="button" class="btn btn-sm btn-primary" data-crud-open="' . h($formId) . '" data-row="' . h(json_encode($defaults)) . '"><i class="bi bi-plus-lg"></i> Add ' . h($noun) . '</button>' : '')
        . '</span></div>';
    if (!empty($def['intro'])) {
        $h .= '<div class="card-body py-2 small text-muted border-bottom">' . $def['intro'] . '</div>';
    }
    if ($rows) {
        $h .= '<div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0"><thead><tr>';
        foreach ($cols as $n => $f) {
            $num = in_array($f['type'] ?? 'text', ['money', 'decimal', 'int'], true);
            $h .= '<th' . ($num ? ' class="text-end"' : '') . '>' . h($f['short'] ?? $f['label'] ?? $n) . '</th>';
        }
        $h .= '<th></th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $inactive = array_key_exists('is_active', $r) && !(int)$r['is_active'];
            $h .= '<tr class="' . ($inactive ? 'is-off' : '') . '">';
            foreach ($cols as $n => $f) {
                $num = in_array($f['type'] ?? 'text', ['money', 'decimal', 'int'], true);
                $cell = crud_cell($f, $r[$n] ?? null, $r);
                $h .= '<td' . ($num ? ' class="num"' : '') . '>' . (in_array($n, ['code', 'sku'], true) && !isset($f['render']) ? '<span class="ref">' . $cell . '</span>' : $cell) . '</td>';
            }
            $h .= '<td class="text-end text-nowrap">' . (isset($def['actions']) ? ($def['actions'])($r) . ' ' : '');
            if ($canEdit) {
                $h .= '<button type="button" class="btn btn-sm btn-outline-secondary" data-crud-open="' . h($formId) . '" data-pk="' . h((string)$r[$pk]) . '" data-row="' . h(json_encode($r)) . '"><i class="bi bi-pencil"></i> Edit</button> ';
            }
            if ($canDel) {
                $h .= '<form method="post" class="d-inline">' . csrf_field() . '<input type="hidden" name="act" value="crud_delete"><input type="hidden" name="crud" value="' . h($def['id']) . '"><input type="hidden" name="crud_pk" value="' . h((string)$r[$pk]) . '">'
                    . '<button class="btn btn-sm btn-link text-danger" data-confirm="Remove this ' . h($noun) . '? If other records use it, it is switched off instead." aria-label="Remove"><i class="bi bi-trash3"></i></button></form>';
            }
            $h .= '</td></tr>';
        }
        $h .= '</tbody></table></div>';
    } else {
        $h .= empty_state($def['empty'] ?? 'Nothing set up yet.', $def['icon'] ?? 'inbox');
    }
    $h .= '</div>';

    if ($canAdd || $canEdit) {
        $h .= '<div class="modal fade" id="' . h($formId) . '" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered' . (count($def['fields']) > 6 ? ' modal-lg' : '') . '"><div class="modal-content">'
            . '<form method="post" enctype="multipart/form-data">' . csrf_field() . '<input type="hidden" name="act" value="crud_save"><input type="hidden" name="crud" value="' . h($def['id']) . '"><input type="hidden" name="crud_pk" value="">'
            . '<div class="modal-header"><h5 class="modal-title" data-title-add="Add ' . h($noun) . '" data-title-edit="Edit ' . h($noun) . '">' . h(ucfirst($noun)) . '</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>'
            . '<div class="modal-body"><div class="row g-3">';
        foreach ($def['fields'] as $n => $f) {
            if (!empty($f['form_hidden'])) {
                continue;
            }
            $h .= crud_input($f, $n, $formId);
        }
        $h .= '</div></div><div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Save</button></div></form></div></div></div>';
    }
    return $h;
}
