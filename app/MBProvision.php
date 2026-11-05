<?php
declare(strict_types=1);

/**
 * The operations set-up a new company receives (called by Provision while its database is built):
 *
 *   - the three businesses wired to the new books: a class each, a stock location each (plus the damaged-goods
 *     location), the service item each invoices with, and the template's income and cost accounts (the chart of
 *     accounts is copied with the same ids, so the account links carry over);
 *   - one branch with the new company's address;
 *   - the lists that are not about the template's own premises: vehicle classes, menu categories, option groups and
 *     their options (without ingredient links, since items are not copied), membership plans and holidays.
 * Not copied: courts, bays, services and prices, menu items and recipes, delivery zones, tables, customers, staff and
 * every operational record. The company sets those up itself (or starts from the defaults shown in Setup).
 */
final class MBProvision
{
    public static function seed(Sql $new, Sql $tpl, array $company): string
    {
        $tables = $tpl->column("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'mb_businesses'");
        if (!$tables) {
            return 'No operations set-up in the template';
        }
        $done = [];
        $siteMap = [];
        foreach ($tpl->all('SELECT l.*, s.code, s.name, s.site_type FROM mb_stock_locations l JOIN sites s ON s.id = l.site_id') as $l) {
            if ($l['purpose'] === 'storeroom') {
                $siteMap[(int)$l['site_id']] = (int)$new->value("SELECT id FROM sites WHERE code = 'MAIN'");
                continue;
            }
            $exists = $new->value('SELECT id FROM sites WHERE code = :c', ['c' => $l['code']]);
            $siteMap[(int)$l['site_id']] = $exists ? (int)$exists : $new->insert('sites', ['code' => $l['code'], 'name' => $l['name'], 'site_type' => $l['site_type'] ?: 'warehouse', 'is_active' => 1]);
        }
        $branch = $new->insert('mb_branches', ['code' => 'MAIN', 'name' => 'Main branch', 'address' => (string)($company['address'] ?? '') ?: null, 'phone' => (string)($company['phone'] ?? '') ?: null,
            'open_time' => '06:00:00', 'close_time' => '22:00:00', 'businesses' => 'pb,cw,cf', 'tin' => (string)($company['tin'] ?? '') ?: null, 'is_active' => 1]);
        foreach ($tpl->all('SELECT l.* FROM mb_stock_locations l') as $l) {
            $new->insert('mb_stock_locations', ['site_id' => $siteMap[(int)$l['site_id']] ?? (int)$new->value("SELECT id FROM sites WHERE code = 'MAIN'"), 'business' => $l['business'], 'branch_id' => $branch, 'purpose' => $l['purpose']]);
        }
        foreach ($tpl->all('SELECT b.*, c.name AS class_name, i.code AS item_code, i.name AS item_name, i.description AS item_desc, i.income_account_id AS item_income, i.tax_code_id, i.unit, i.category_id
                              FROM mb_businesses b JOIN classes c ON c.id = b.class_id JOIN items i ON i.id = b.service_item_id ORDER BY b.sort_order') as $b) {
            $class = $new->value('SELECT id FROM classes WHERE name = :n', ['n' => $b['class_name']]) ?: $new->insert('classes', ['name' => $b['class_name'], 'is_active' => 1]);
            $item = $new->insert('items', ['item_type' => 'service', 'code' => $b['item_code'], 'name' => $b['item_name'], 'description' => $b['item_desc'], 'income_account_id' => $b['item_income'],
                'tax_code_id' => $b['tax_code_id'], 'unit' => $b['unit'], 'category_id' => $b['category_id']]);
            $new->insert('mb_businesses', ['code' => $b['code'], 'name' => $b['name'], 'class_id' => (int)$class, 'site_id' => $siteMap[(int)$b['site_id']] ?? null, 'service_item_id' => $item,
                'income_account_id' => $b['income_account_id'], 'cost_account_id' => $b['cost_account_id'], 'is_enabled' => 1, 'online_enabled' => 1, 'sort_order' => $b['sort_order']]);
        }
        $done[] = 'businesses, classes, stock locations and service items';
        foreach (['cw_vehicle_classes', 'cf_categories', 'pb_membership_plans', 'pb_holidays', 'cf_modifier_groups'] as $t) {
            $new->exec("INSERT INTO `$t` SELECT * FROM `" . $tpl->value('SELECT DATABASE()') . "`.`$t`");
            $done[] = $t;
        }
        $new->exec('INSERT INTO cf_modifier_options (id, group_id, name, price, item_id, qty_base, replaces_item_id, is_default, sort_order, is_active)
                    SELECT id, group_id, name, price, NULL, 0, NULL, is_default, sort_order, is_active FROM `' . $tpl->value('SELECT DATABASE()') . '`.cf_modifier_options');
        $done[] = 'cf_modifier_options (without ingredients)';
        // nothing of the template's own channels: no payment instructions, gateway secret or BIR permit line
        foreach (['mb_gateway_secret', 'mb_gateway_enabled', 'mb_pay_instructions', 'mb_receipt_permit', 'mb_public_company_code'] as $k) {
            $new->run('INSERT INTO settings (setting_key, setting_value) VALUES (:k, \'\') ON DUPLICATE KEY UPDATE setting_value = \'\'', ['k' => $k]);
        }
        return implode(', ', $done);
    }
}
