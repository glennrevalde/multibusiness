<?php
declare(strict_types=1);

/**
 * Set-up data of a G-SMaRT Multi-Business company: what it needs to start working, and nothing that happened.
 *
 *   accounting  - modules and pages, chart of accounts with an income and cost range per business, default accounts,
 *                 terms, tax codes, withholding taxes, payment methods, units, sites, classes, number series
 *   people      - roles with their page rights, one staff account per role, the employees behind them
 *   businesses  - Pickleball, Carwash and Coffee Shop with their class, stock location, income and cost accounts
 *   operations  - courts and rates, equipment, membership plans; vehicle classes, bays, services, prices and
 *                 standard materials; menu, sizes, modifiers, recipes, tables, delivery zones, promotions
 *   materials   - the stock items the carwash and the coffee bar use (no stock on hand: receive it first)
 *
 * Sample customers, suppliers and every transaction are in tools/demo_data.php.
 */
function seed_master_data(): void
{
    $reg = require APP_ROOT . '/app/registry.php';

    // ---------------------------------------------------------------- settings
    $settings = Settings::DEFAULTS;
    $settings['company_name'] = 'Clubhouse Sports & Leisure Hub';
    $settings['company_address'] = '18 Marcos Highway, Brgy. Santolan, Pasig City, Metro Manila';
    $settings['company_tin'] = '010-555-210-000';
    $settings['company_phone'] = '(02) 8706-2210';
    $settings['company_email'] = 'hello@clubhousehub.test';
    $settings['pos_receipt_footer'] = "Thank you for playing, washing and sipping with us!";
    $settings['pw_expiry_days'] = '180';
    foreach ($settings as $k => $v) {
        DB::insert('settings', ['setting_key' => $k, 'setting_value' => $v]);
    }
    foreach (MB::SETTINGS as $k => $v) {
        DB::insert('settings', ['setting_key' => 'mb_' . $k, 'setting_value' => $v]);
    }
    Settings::flush();

    // ---------------------------------------------------------------- modules & pages
    $moduleIds = [];
    foreach ($reg['modules'] as $code => [$name, $icon, $sort]) {
        $moduleIds[$code] = DB::insert('modules', ['code' => $code, 'name' => $name, 'icon' => $icon, 'sort_order' => $sort]);
    }
    $pageIds = [];
    $sort = 0;
    foreach ($reg['pages'] as $key => [$module, $name, $type, $group, $file, $params, $menu]) {
        $pageIds[$key] = DB::insert('pages', [
            'page_key' => $key, 'module_id' => $moduleIds[$module], 'name' => $name, 'page_type' => $type,
            'menu_group' => $group, 'sort_order' => ++$sort * 10, 'show_in_menu' => $menu,
        ]);
    }

    // ---------------------------------------------------------------- chart of accounts
    $typeInfo = [
        'Bank' => ['Asset', 'Debit'], 'Accounts Receivable' => ['Asset', 'Debit'], 'Other Current Asset' => ['Asset', 'Debit'],
        'Fixed Asset' => ['Asset', 'Debit'], 'Other Asset' => ['Asset', 'Debit'], 'Accounts Payable' => ['Liability', 'Credit'],
        'Credit Card' => ['Liability', 'Credit'], 'Other Current Liability' => ['Liability', 'Credit'], 'Long Term Liability' => ['Liability', 'Credit'],
        'Equity' => ['Equity', 'Credit'], 'Income' => ['Income', 'Credit'], 'Other Income' => ['Income', 'Credit'],
        'Cost of Goods Sold' => ['Expense', 'Debit'], 'Expense' => ['Expense', 'Debit'], 'Other Expense' => ['Expense', 'Debit'],
    ];
    $coa = [
        ['1000', 'Cash', 'Bank', null, null],
        ['1001', 'Cash on Hand - Cashier Drawers', 'Bank', null, '1000'],
        ['1005', 'Petty Cash Fund', 'Bank', null, '1000'],
        ['1010', 'Cash in Bank - BDO Current', 'Bank', null, '1000'],
        ['1020', 'Cash in Bank - BPI Savings', 'Bank', null, '1000'],
        ['1050', 'Undeposited Funds', 'Other Current Asset', null, null],
        ['1060', 'Card Clearing', 'Other Current Asset', null, null],
        ['1065', 'E-wallet Clearing (GCash / Maya)', 'Other Current Asset', null, null],
        ['1070', 'P.O. Card Clearing', 'Other Current Asset', null, null],
        ['1100', 'Accounts Receivable', 'Accounts Receivable', null, null],
        ['1150', 'Allowance for Doubtful Accounts', 'Other Current Asset', 'Credit', null],
        ['1200', 'Inventory - Materials and Ingredients', 'Other Current Asset', null, null],
        ['1300', 'Input Tax', 'Other Current Asset', null, null],
        ['1310', 'Creditable Withholding Tax', 'Other Current Asset', null, null],
        ['1315', 'Creditable VAT Withheld', 'Other Current Asset', null, null],
        ['1400', 'Prepaid Expenses', 'Other Current Asset', null, null],
        ['1410', 'Advances to Suppliers', 'Other Current Asset', null, null],
        ['1510', 'Leasehold Improvements', 'Fixed Asset', null, null],
        ['1515', 'Accumulated Depreciation - Leasehold Improvements', 'Fixed Asset', 'Credit', null],
        ['1520', 'Machinery and Equipment', 'Fixed Asset', null, null],
        ['1525', 'Accumulated Depreciation - Machinery', 'Fixed Asset', 'Credit', null],
        ['1530', 'Transportation Equipment', 'Fixed Asset', null, null],
        ['1535', 'Accumulated Depreciation - Transportation', 'Fixed Asset', 'Credit', null],
        ['1540', 'Furniture and Fixtures', 'Fixed Asset', null, null],
        ['1545', 'Accumulated Depreciation - Furniture', 'Fixed Asset', 'Credit', null],
        ['1550', 'Computer and POS Equipment', 'Fixed Asset', null, null],
        ['1555', 'Accumulated Depreciation - Computer and POS', 'Fixed Asset', 'Credit', null],
        ['1600', 'Security Deposits', 'Other Asset', null, null],
        ['2000', 'Accounts Payable', 'Accounts Payable', null, null],
        ['2050', 'Company Credit Card', 'Credit Card', null, null],
        ['2100', 'Output Tax', 'Other Current Liability', null, null],
        ['2110', 'Withholding Tax Payable', 'Other Current Liability', null, null],
        ['2115', 'VAT Withheld Payable', 'Other Current Liability', null, null],
        ['2120', 'Gift Vouchers Outstanding', 'Other Current Liability', null, null],
        ['2130', 'Customer Deposits', 'Other Current Liability', null, null],
        ['2200', 'Accrued Expenses', 'Other Current Liability', null, null],
        ['2210', 'Commissions Payable', 'Other Current Liability', null, null],
        ['2500', 'Loans Payable', 'Long Term Liability', null, null],
        ['3000', "Owner's Capital", 'Equity', null, null],
        ['3100', "Owner's Drawings", 'Equity', 'Debit', null],
        ['3200', 'Retained Earnings', 'Equity', null, null],
        ['3900', 'Opening Balance Equity', 'Equity', null, null],
        ['4000', 'Sales', 'Income', null, null],
        ['4010', 'Service Income', 'Income', null, null],
        ['4020', 'Delivery Income', 'Income', null, null],
        ['4050', 'Sales Returns and Allowances', 'Income', 'Debit', null],
        ['4060', 'Sales Discounts', 'Income', 'Debit', null],
        ['4070', 'Item Group Price Variance', 'Income', null, null],
        ['4080', 'Reimbursable Expense Income', 'Income', null, null],
        ['4100', 'Pickleball Revenue', 'Income', null, null],
        ['4110', 'Court Rental Income', 'Income', null, '4100'],
        ['4120', 'Coaching Income', 'Income', null, '4100'],
        ['4130', 'Equipment Rental Income', 'Income', null, '4100'],
        ['4140', 'Membership Fees', 'Income', null, '4100'],
        ['4150', 'Cancellation and No-show Fees', 'Income', null, '4100'],
        ['4200', 'Carwash Revenue', 'Income', null, null],
        ['4210', 'Carwash Service Income', 'Income', null, '4200'],
        ['4220', 'Detailing Income', 'Income', null, '4200'],
        ['4300', 'Coffee Shop Revenue', 'Income', null, null],
        ['4310', 'Beverage Sales', 'Income', null, '4300'],
        ['4320', 'Food Sales', 'Income', null, '4300'],
        ['4330', 'Delivery Fees', 'Income', null, '4300'],
        ['4800', 'Finance Charge Income', 'Other Income', null, null],
        ['4810', 'Interest Income', 'Other Income', null, null],
        ['4820', 'Gain (Loss) on Disposal of Assets', 'Other Income', null, null],
        ['5000', 'Cost of Goods Sold', 'Cost of Goods Sold', null, null],
        ['5050', 'Purchase Discounts', 'Cost of Goods Sold', 'Credit', null],
        ['5100', 'Inventory Adjustments and Shrinkage', 'Cost of Goods Sold', null, null],
        ['5200', 'Direct Labor Absorbed', 'Cost of Goods Sold', 'Credit', null],
        ['5300', 'Carwash Materials Used', 'Cost of Goods Sold', null, null],
        ['5400', 'Coffee Ingredients and Packaging Used', 'Cost of Goods Sold', null, null],
        ['5500', 'Wastage and Spoilage', 'Cost of Goods Sold', null, null],
        ['6000', 'Salaries and Wages', 'Expense', null, null],
        ['6005', 'Commissions', 'Expense', null, null],
        ['6010', 'Rent Expense', 'Expense', null, null],
        ['6020', 'Electricity', 'Expense', null, null],
        ['6025', 'Water', 'Expense', null, null],
        ['6030', 'Repairs and Maintenance', 'Expense', null, null],
        ['6040', 'Office and Cleaning Supplies', 'Expense', null, null],
        ['6050', 'Fuel and Oil', 'Expense', null, null],
        ['6060', 'Meals and Representation', 'Expense', null, null],
        ['6070', 'Professional Fees', 'Expense', null, null],
        ['6080', 'Bank and Merchant Charges', 'Expense', null, null],
        ['6090', 'Depreciation Expense', 'Expense', null, null],
        ['6100', 'Freight and Delivery', 'Expense', null, null],
        ['6110', 'Purchases - Non-inventory', 'Expense', null, null],
        ['6120', 'Advertising and Promotions', 'Expense', null, null],
        ['6200', 'Cash Over and Short', 'Expense', null, null],
        ['6900', 'Miscellaneous Expense', 'Expense', null, null],
        ['7000', 'Interest Expense', 'Other Expense', null, null],
    ];
    $acct = [];
    foreach ($coa as [$code, $name, $type, $nb, $parent]) {
        [$cat, $normal] = $typeInfo[$type];
        $acct[$code] = DB::insert('accounts', [
            'code' => $code, 'name' => $name, 'account_type' => $type, 'category' => $cat,
            'normal_balance' => $nb ?? $normal, 'parent_id' => $parent ? $acct[$parent] : null,
            'is_system' => in_array($code, ['1050', '1100', '1200', '2000', '2100', '1300', '3200', '3900'], true) ? 1 : 0,
        ]);
    }
    $defaults = [
        'ar' => '1100', 'undeposited_funds' => '1050', 'sales_income' => '4000', 'sales_returns' => '4050',
        'sales_discounts' => '4060', 'finance_charge_income' => '4800', 'reimbursable_income' => '4080', 'cwt' => '1310',
        'output_tax' => '2100', 'ap' => '2000', 'input_tax' => '1300', 'purchase_discounts' => '5050',
        'default_expense' => '6110', 'inventory_asset' => '1200', 'cogs' => '5000', 'inventory_adjustment' => '5100',
        'cash_on_hand' => '1001', 'cash_over_short' => '6200', 'card_clearing' => '1060', 'ewallet_clearing' => '1065',
        'merchant_fees' => '6080', 'interest_income' => '4810', 'retained_earnings' => '3200', 'opening_equity' => '3900',
        'gain_loss_disposal' => '4820', 'processing_variance' => '5100', 'processing_absorbed' => '5200',
        'cvat_withheld' => '1315', 'wht_payable' => '2110', 'vat_withheld_payable' => '2115', 'vendor_advances' => '1410',
        'group_price_variance' => '4070',
    ];
    foreach (Accts::KEYS as $key => [$label, $module]) {
        DB::insert('default_accounts', ['setting_key' => $key, 'label' => $label, 'module' => $module, 'account_id' => $acct[$defaults[$key]]]);
    }
    Accts::reset();

    // ---------------------------------------------------------------- lists
    $terms = [];
    foreach ([['Due on receipt', 0, 0, 0], ['Net 15', 15, 0, 0], ['Net 30', 30, 0, 0], ['Semi-monthly billing', 15, 0, 0]] as [$n, $d, $p, $dd]) {
        $terms[$n] = DB::insert('terms', ['name' => $n, 'net_days' => $d, 'discount_pct' => $p, 'discount_days' => $dd]);
    }
    $tax = [];
    $tax['VAT12'] = DB::insert('tax_codes', ['code' => 'VAT12', 'name' => 'VAT 12%', 'rate' => 12, 'sales_account_id' => $acct['2100'], 'purchase_account_id' => $acct['1300']]);
    $tax['ZR'] = DB::insert('tax_codes', ['code' => 'ZR', 'name' => 'Zero-rated', 'rate' => 0, 'sales_account_id' => $acct['2100'], 'purchase_account_id' => $acct['1300']]);
    $tax['EX'] = DB::insert('tax_codes', ['code' => 'EX', 'name' => 'VAT-exempt', 'rate' => 0, 'sales_account_id' => $acct['2100'], 'purchase_account_id' => $acct['1300']]);
    $tax['NT'] = DB::insert('tax_codes', ['code' => 'NT', 'name' => 'Non-taxable', 'rate' => 0, 'sales_account_id' => $acct['2100'], 'purchase_account_id' => $acct['1300']]);
    foreach ([
        ['WT-GOODS', 'WC158', 'WT on Goods', 'income', 1, 'Goods bought from regular suppliers by top withholding agents (RR 11-2018)', 10],
        ['WT-SERVICES', 'WC160', 'WT on Services', 'income', 2, 'Services bought from regular suppliers by top withholding agents (RR 11-2018)', 20],
        ['WT-VAT', 'WV010', 'WT on VAT', 'vat', 5, 'Creditable VAT withheld by government buyers on VATable purchases', 30],
    ] as [$code, $atc, $name, $kind, $rate, $desc, $sortNo]) {
        DB::insert('withholding_taxes', ['code' => $code, 'atc' => $atc, 'name' => $name, 'tax_kind' => $kind, 'rate' => $rate,
            'base_type' => 'net_of_vat', 'applies_to' => 'both', 'description' => $desc, 'sort_order' => $sortNo]);
    }
    Withholding::reset();
    foreach ([
        ['Cash', 'cash', null, 1], ['GCash', 'ewallet', '1065', 1], ['Maya', 'ewallet', '1065', 1], ['Credit/Debit Card', 'card', '1060', 1],
        ['Bank Transfer', 'bank_transfer', null, 0], ['Check', 'check', null, 0], ['Gift Voucher', 'voucher', '2120', 1],
    ] as [$n, $t, $a, $pos]) {
        DB::insert('payment_methods', ['name' => $n, 'method_type' => $t, 'clearing_account_id' => $a ? $acct[$a] : null, 'show_in_pos' => $pos]);
    }
    foreach ([['Member', -10], ['Corporate', -5], ['Price Level 3', 0], ['Price Level 4', 0], ['Price Level 5', 0], ['Price Level 6', 0], ['Price Level 7', 0], ['Price Level 8', 0], ['Price Level 9', 0], ['Price Level 10', 0]] as [$n, $p]) {
        DB::insert('price_levels', ['name' => $n, 'adjust_pct' => $p]);
    }
    foreach (['Individual', 'Corporate / Fleet', 'Member', 'Government'] as $n) {
        DB::insert('customer_types', ['name' => $n]);
    }
    DB::insert('billing_groups', ['name' => 'Fleet accounts (monthly)']);

    // ---------------------------------------------------------------- units of measure
    $uomSets = [];
    $uomUnits = [];
    foreach ([
        ['Piece', 'count', 'pc', [['pc', 'Piece', 1, 'S'], ['pack', 'Pack of 50', 50, 'P'], ['box', 'Box of 100', 100, '']]],
        ['Weight (kg)', 'weight', 'kg', [['kg', 'Kilogram', 1, 'SP'], ['g', 'Gram', 0.001, '']]],
        ['Volume (L)', 'volume', 'L', [['L', 'Liter', 1, 'SP'], ['mL', 'Milliliter', 0.001, ''], ['gal', 'Gallon (3.785 L)', 3.785, '']]],
        ['Time (hour)', 'time', 'hr', [['hr', 'Hour', 1, 'SP']]],
    ] as [$sName, $kind, $baseUnit, $units]) {
        $sid = DB::insert('uom_sets', ['name' => $sName, 'uom_kind' => $kind, 'base_unit' => $baseUnit, 'is_active' => 1]);
        $uomSets[$baseUnit] = $sid;
        $so = 0;
        foreach ($units as [$code, $uName, $factor, $flags]) {
            $uomUnits[$code] = DB::insert('uom_units', ['set_id' => $sid, 'code' => $code, 'name' => $uName, 'factor' => $factor,
                'is_base' => $factor == 1 ? 1 : 0, 'is_sales_default' => str_contains($flags, 'S') ? 1 : 0,
                'is_purchase_default' => str_contains($flags, 'P') ? 1 : 0, 'sort_order' => $so++]);
        }
    }
    $cat = [];
    foreach (['Carwash Chemicals', 'Carwash Supplies', 'Coffee and Tea', 'Dairy and Milk', 'Syrups and Sauces', 'Bakery and Food', 'Packaging', 'Services'] as $n) {
        $cat[$n] = DB::insert('item_categories', ['name' => $n]);
    }

    // ---------------------------------------------------------------- classes, sites, terminal
    $class = [];
    foreach ([['Pickleball', 'Pickleball courts: bookings, coaching, rentals, memberships', 1], ['Carwash', 'Carwash and detailing', 2],
        ['Coffee Shop', 'Coffee shop: counter, courtside, lounge and delivery', 3]] as [$cn, $cd, $co]) {
        $class[$cn] = DB::insert('classes', ['name' => $cn, 'description' => $cd, 'sort_order' => $co]);
    }
    Classes::reset();
    $site = [];
    foreach ([['MAIN', 'Central Storeroom', 'warehouse'], ['CW-SUP', 'Carwash Supply Room', 'stockroom'], ['CF-BAR', 'Coffee Bar Storeroom', 'stockroom'],
        ['PB-SHOP', 'Court Front Desk', 'store'], ['DMG', 'Damaged and Expired', 'damaged']] as [$c, $n, $t]) {
        $site[$c] = DB::insert('sites', ['code' => $c, 'name' => $n, 'site_type' => $t]);
    }
    $term = DB::insert('pos_terminals', ['code' => 'POS-01', 'name' => 'Front Desk Retail Counter', 'site_id' => $site['PB-SHOP'], 'cash_account_id' => $acct['1001'], 'receipt_prefix' => 'FD1-', 'class_id' => $class['Pickleball']]);

    // ---------------------------------------------------------------- roles
    $pageDefs = [];
    foreach ($reg['pages'] as $k => $d) {
        $pageDefs[$k] = ['module' => $d[0], 'type' => $d[2], 'group' => $d[3]];
    }
    $adminSetup = ['admin.users', 'admin.roles', 'admin.page_access', 'admin.effective_access', 'admin.settings', 'admin.utilities', 'admin.import',
        'admin.backup', 'admin.multi_company', 'company.profile', 'company.users', 'company.join_requests', 'mbs.access'];
    $select = function (string $pattern) use ($pageDefs): array {
        if (isset($pageDefs[$pattern])) {
            return [$pattern];
        }
        [$a, $b] = explode(':', $pattern, 2) + [1 => '*'];
        $out = [];
        foreach ($pageDefs as $k => $d) {
            if ($a === 'group') {
                if ($d['group'] === $b) {
                    $out[] = $k;
                }
                continue;
            }
            if ($d['module'] !== $a) {
                continue;
            }
            if ($b === '*' || ($b === 'report' && $d['type'] === 'report') || ($b === '!report' && $d['type'] !== 'report') || ($b === 'setup' && $d['type'] === 'setup')) {
                $out[] = $k;
            }
        }
        return $out;
    };
    $ops = ['pb:!report' => 'CEDPA', 'cw:!report' => 'CEDPA', 'cf:!report' => 'CEDPA', 'bill:!report' => 'CEDPA', 'crm:!report' => 'CEDPA',
        'hr:!report' => 'CEDPA', 'ops:!report' => 'CEDPA', 'pb:report' => 'P', 'cw:report' => 'P', 'cf:report' => 'P', 'bill:report' => 'P', 'crm:report' => 'P',
        'hr:report' => 'P', 'ops:report' => 'P'];
    $roleDefs = [
        'Administrator' => [
            'desc' => 'Everything in every business and module: users, roles, page access, business settings, the closing date, backups and the audit trail.',
            'admin' => 1, 'pages' => [], 'special' => [],
        ],
        'Business Manager' => [
            'desc' => 'Runs the businesses assigned to them (Staff Business Access): pricing and set-up, approvals, staff schedules, stock and purchase requests, and their reports.',
            'pages' => $ops + ['home:*' => 'P', 'mbs.businesses' => 'P', 'mbs.settings' => 'P', 'inv.center' => 'P', 'inv.items' => 'P', 'inv.physical_count' => 'P',
                'vend.purchase_orders' => 'P', 'vend.receive_items' => 'CEP', 'rpt.income_statement_class' => 'P', 'rpt.qoh_by_site' => 'P', 'rpt.stock_status_site' => 'P'],
            'special' => ['view_costs' => '1', 'max_discount_pct' => '30', 'max_amount' => '50000', 'max_price_override_pct' => '20', 'credit_limit_override' => '1'],
        ],
        'Accountant' => [
            'desc' => 'The books: Financial, Fixed Assets, Banking and reconciliation, BIR Reports, every report, and posting reviews of the operations side.',
            'pages' => ['home:*' => 'P', 'coa:*' => 'CEDP', 'fa:*' => 'CEDP', 'bank:*' => 'CEDP', 'bir:*' => 'CEDP',
                'cust:*' => 'CEP', 'vend:*' => 'CEP', 'inv:report' => 'P', 'inv.center' => 'P', 'inv.items' => 'P', 'inv.adjust' => 'CEP',
                'bill.invoices' => 'P', 'bill.payments' => 'P', 'bill.sessions' => 'PA', 'bill.refunds' => 'P', 'bill.print' => 'P',
                'pb:report' => 'P', 'cw:report' => 'P', 'cf:report' => 'P', 'bill:report' => 'P', 'ops:report' => 'P', 'ops.ledger' => 'P', 'ops.stock' => 'P',
                'crm.customers' => 'P', 'admin.utilities' => 'P'],
            'special' => ['view_costs' => '1', 'view_bank_balances' => '1', 'coa_changes' => '1', 'design_reports' => '1', 'max_amount' => ''],
        ],
        'Auditor' => [
            'desc' => 'View-only access to every business, every transaction, every report and the audit trail. Cannot create or change anything.',
            'pages' => ['*' => 'P'], 'deny' => array_merge($adminSetup, ['pos.register', 'pos.shifts', 'cf.pos', 'bill.checkout',
                // entry forms with nothing to read without the right to enter
                'bank.deposits', 'bank.transfers', 'cust.batch_invoices', 'cust.payments', 'inv.adjust', 'vend.advances', 'vend.bill_received', 'vend.pay_bills',
                'vend.receive_bill', 'vend.receive_items']),
            'special' => ['view_costs' => '1', 'view_bank_balances' => '1'],
        ],
        'Inventory Clerk' => [
            'desc' => 'Materials and ingredients: receiving, transfers to the carwash and coffee bar, counts, wastage, purchase requests and the materials ledger.',
            'pages' => ['home.dashboard' => 'P', 'ops:*' => 'CEP', 'inv.center' => 'P', 'inv.items' => 'CEP', 'inv.sites' => 'P', 'inv.transfers' => 'CEP',
                'inv.adjust' => 'CEP', 'inv.physical_count' => 'P', 'inv.uom' => 'P', 'vend.purchase_orders' => 'P', 'vend.receive_items' => 'CEP',
                'rpt.qoh_by_site' => 'P', 'rpt.stock_status_item' => 'P', 'rpt.stock_status_site' => 'P', 'rpt.physical_worksheet' => 'P', 'rpt.inv_movement_summary' => 'P',
                'rpt.inv_movement_detail' => 'P', 'rpt.inv_movement_txns' => 'P', 'hr.attendance' => 'C'],
            'special' => ['view_costs' => '1', 'max_amount' => '20000'],
        ],
        'Cashier' => [
            'desc' => 'The shared counter: checkout for all three businesses, the coffee POS, cashier sessions and cash drops, payment verification, receipts and refund requests.',
            'pages' => ['home.dashboard' => '', 'bill.checkout' => 'CP', 'bill.invoices' => 'P', 'bill.payments' => 'CP', 'bill.sessions' => 'CP', 'bill.refunds' => 'C', 'bill.print' => 'P',
                'cf.pos' => 'CEP', 'cf.orders' => 'CEP', 'cf.kitchen' => 'P', 'cf.dispatch' => 'P', 'pb.board' => 'P', 'pb.calendar' => 'P', 'pb.reservations' => 'CEP',
                'cw.board' => 'P', 'cw.jobs' => 'P', 'crm.customers' => 'CP', 'rpt.bl_collections' => 'P', 'hr.attendance' => 'C', 'hr.schedule' => ''],
            'special' => ['view_costs' => '0', 'max_discount_pct' => '10', 'max_amount' => '5000'],
        ],
        'Pickleball Attendant' => [
            'desc' => 'The courts: bookings and walk-ins, check-in and check-out, extensions, the court board, equipment rentals and returns.',
            'pages' => ['home.dashboard' => '', 'pb.board' => 'CEP', 'pb.calendar' => 'CEP', 'pb.reservations' => 'CEP', 'pb.rentals' => 'CEP', 'pb.memberships' => 'P',
                'pb.equipment' => 'P', 'crm.customers' => 'CP', 'bill.print' => 'P', 'hr.attendance' => 'C', 'hr.schedule' => ''],
            'special' => ['view_costs' => '0', 'max_discount_pct' => '5'],
        ],
        'Carwash Attendant' => [
            'desc' => 'The carwash: arrivals and job orders, the queue and bay board, start and stop, materials used, quality checks and vehicle release.',
            'pages' => ['home.dashboard' => '', 'cw.board' => 'CEP', 'cw.jobs' => 'CEP', 'cw.vehicles' => 'CEP', 'crm.customers' => 'CP', 'bill.print' => 'P', 'hr.attendance' => 'C', 'hr.schedule' => ''],
            'special' => ['view_costs' => '0', 'max_discount_pct' => '0'],
        ],
        'Barista / Kitchen' => [
            'desc' => 'The coffee bar: the kitchen display, item progress from waiting to ready, order hand-over, and sold-out items.',
            'pages' => ['home.dashboard' => '', 'cf.kitchen' => 'CEP', 'cf.orders' => 'EP', 'cf.menu' => 'P', 'hr.attendance' => 'C', 'hr.schedule' => ''],
            'special' => ['view_costs' => '0'],
        ],
        'Delivery Rider' => [
            'desc' => 'Their own deliveries only: pick-up, out for delivery, proof of delivery, failed deliveries and the cash on delivery they hold.',
            'pages' => ['cf.rider' => 'CEP', 'hr.attendance' => 'C'],
            'special' => ['view_costs' => '0'],
        ],
    ];
    $roleIds = [];
    foreach ($roleDefs as $name => $def) {
        $rid = DB::insert('roles', ['name' => $name, 'description' => $def['desc'], 'is_admin' => $def['admin'] ?? 0, 'is_system' => 1, 'all_sites' => 1]);
        $roleIds[$name] = $rid;
        $grant = [];
        foreach ($def['pages'] as $pattern => $letters) {
            $keys = $pattern === '*' ? array_keys($pageDefs) : $select($pattern);
            foreach ($keys as $k) {
                $grant[$k] = ($grant[$k] ?? '') . $letters;
            }
        }
        foreach ($def['deny'] ?? [] as $k) {
            unset($grant[$k]);
        }
        foreach ($grant as $k => $letters) {
            DB::insert('role_page_access', [
                'role_id' => $rid, 'page_id' => $pageIds[$k], 'allowed' => 1,
                'can_create' => (int)str_contains($letters, 'C'), 'can_edit' => (int)str_contains($letters, 'E'),
                'can_delete' => (int)str_contains($letters, 'D'), 'can_print' => (int)str_contains($letters, 'P'),
                'can_approve' => (int)str_contains($letters, 'A'),
            ]);
        }
        foreach ($def['special'] as $k => $v) {
            DB::insert('role_special_permissions', ['role_id' => $rid, 'perm_key' => $k, 'perm_value' => $v]);
        }
    }

    // ---------------------------------------------------------------- businesses and the branch
    $branch = DB::insert('mb_branches', ['code' => 'PSG', 'name' => 'Pasig Main', 'address' => $settings['company_address'], 'phone' => $settings['company_phone'],
        'open_time' => '06:00:00', 'close_time' => '22:00:00', 'businesses' => 'pb,cw,cf', 'tin' => $settings['company_tin']]);
    $svc = [];
    foreach ([['PB-SVC', 'Pickleball Services', '4110', $class['Pickleball']], ['CW-SVC', 'Carwash Services', '4210', $class['Carwash']], ['CF-SVC', 'Coffee Shop Sales', '4310', $class['Coffee Shop']]] as [$c, $n, $inc, $cl]) {
        $svc[$c] = DB::insert('items', ['item_type' => 'service', 'code' => $c, 'name' => $n, 'description' => $n, 'income_account_id' => $acct[$inc],
            'tax_code_id' => $tax['VAT12'], 'unit' => 'svc', 'category_id' => $cat['Services']]);
    }
    foreach ([
        ['pb', 'Pickleball', $class['Pickleball'], $site['PB-SHOP'], $svc['PB-SVC'], '4110', '5100', 1],
        ['cw', 'Carwash', $class['Carwash'], $site['CW-SUP'], $svc['CW-SVC'], '4210', '5300', 2],
        ['cf', 'Coffee Shop', $class['Coffee Shop'], $site['CF-BAR'], $svc['CF-SVC'], '4310', '5400', 3],
    ] as [$code, $name, $cl, $st, $item, $inc, $cost, $so]) {
        DB::insert('mb_businesses', ['code' => $code, 'name' => $name, 'class_id' => $cl, 'site_id' => $st, 'service_item_id' => $item,
            'income_account_id' => $acct[$inc], 'cost_account_id' => $acct[$cost], 'sort_order' => $so]);
        DB::insert('mb_stock_locations', ['site_id' => $st, 'business' => $code, 'branch_id' => $branch, 'purpose' => 'consumption']);
    }
    DB::insert('mb_stock_locations', ['site_id' => $site['MAIN'], 'business' => null, 'branch_id' => $branch, 'purpose' => 'storeroom']);
    DB::insert('mb_stock_locations', ['site_id' => $site['DMG'], 'business' => null, 'branch_id' => $branch, 'purpose' => 'damaged']);
    MB::reset();

    // ---------------------------------------------------------------- staff: users, employees, business access
    $users = [
        // username, name, role, password, must change, businesses, position, employee no, rider
        ['admin', 'Liza Mercado', 'Administrator', 'Admin@12345', 1, [], 'General Manager', 'EMP-001', 0],
        ['pbmanager', 'Paolo Bautista', 'Business Manager', 'Demo@12345', 0, ['pb'], 'Pickleball Manager', 'EMP-002', 0],
        ['cwmanager', 'Carlo Villareal', 'Business Manager', 'Demo@12345', 0, ['cw'], 'Carwash Manager', 'EMP-003', 0],
        ['cfmanager', 'Bea Dizon', 'Business Manager', 'Demo@12345', 0, ['cf'], 'Cafe Manager', 'EMP-004', 0],
        ['accountant', 'Ana Cruz', 'Accountant', 'Demo@12345', 0, [], 'Accountant', 'EMP-005', 0],
        ['auditor', 'Grace Uy', 'Auditor', 'Demo@12345', 0, [], 'Internal Auditor', 'EMP-006', 0],
        ['invclerk', 'Dan Villanueva', 'Inventory Clerk', 'Demo@12345', 0, [], 'Storekeeper', 'EMP-007', 0],
        ['cashier1', 'Ella Ramos', 'Cashier', 'Demo@12345', 0, [], 'Cashier', 'EMP-008', 0],
        ['pbattendant', 'Migo Santos', 'Pickleball Attendant', 'Demo@12345', 0, ['pb'], 'Court Attendant', 'EMP-009', 0],
        ['cwattendant', 'Rey Navarro', 'Carwash Attendant', 'Demo@12345', 0, ['cw'], 'Washer / Detailer', 'EMP-010', 0],
        ['barista1', 'Kim Reyes', 'Barista / Kitchen', 'Demo@12345', 0, ['cf'], 'Barista', 'EMP-011', 0],
        ['rider1', 'Jun Aquino', 'Delivery Rider', 'Demo@12345', 0, ['cf'], 'Delivery Rider', 'EMP-012', 1],
    ];
    foreach ($users as [$u, $full, $role, $pw, $must, $biz, $pos, $empNo, $rider]) {
        $uid = DB::insert('users', [
            'username' => $u, 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'full_name' => $full, 'email' => $u . '@clubhousehub.test',
            'employee_no' => $empNo, 'status' => 'active', 'must_change_password' => $must, 'password_changed_at' => date('Y-m-d H:i:s'),
        ]);
        DB::insert('user_roles', ['user_id' => $uid, 'role_id' => $roleIds[$role]]);
        foreach ($biz as $b) {
            DB::insert('mb_user_scopes', ['user_id' => $uid, 'business' => $b, 'branch_id' => null]);
        }
        $other = DB::insert('other_names', ['name_type' => 'employee', 'name' => $full, 'employee_no' => $empNo, 'position' => $pos]);
        $eid = DB::insert('mb_employees', ['employee_no' => $empNo, 'full_name' => $full, 'position' => $pos, 'email' => $u . '@clubhousehub.test',
            'phone' => '0917-55' . substr($empNo, -3) . '-' . (1000 + (int)substr($empNo, -3)), 'status' => 'active', 'employment' => 'regular',
            'hired_on' => date('Y-m-d', strtotime('-' . (90 + (int)substr($empNo, -3) * 9) . ' days')), 'user_id' => $uid, 'other_name_id' => $other, 'is_rider' => $rider,
            'commission_pct' => $role === 'Carwash Attendant' ? 5 : 0]);
        foreach ($biz ?: ($role === 'Cashier' || $role === 'Administrator' ? ['pb', 'cw', 'cf'] : []) as $b) {
            DB::insert('mb_employee_assignments', ['employee_id' => $eid, 'business' => $b, 'branch_id' => $branch]);
        }
    }
    // staff without a log-in of their own: more washers, a coach, a second barista and rider
    foreach ([
        ['EMP-013', 'Arnel Cruz', 'Washer', ['cw'], 0, 5], ['EMP-014', 'Ben Tolentino', 'Washer / Detailer', ['cw'], 0, 5],
        ['EMP-015', 'Coach Tina Lopez', 'Pickleball Coach', ['pb'], 0, 0], ['EMP-016', 'Joy Fernandez', 'Barista', ['cf'], 0, 0],
        ['EMP-017', 'Mark Sison', 'Delivery Rider', ['cf'], 1, 0],
    ] as [$empNo, $full, $pos, $biz, $rider, $comm]) {
        $other = DB::insert('other_names', ['name_type' => 'employee', 'name' => $full, 'employee_no' => $empNo, 'position' => $pos]);
        $eid = DB::insert('mb_employees', ['employee_no' => $empNo, 'full_name' => $full, 'position' => $pos, 'status' => 'active', 'employment' => 'regular',
            'hired_on' => date('Y-m-d', strtotime('-120 days')), 'other_name_id' => $other, 'is_rider' => $rider, 'commission_pct' => $comm,
            'phone' => '0918-40' . substr($empNo, -3) . '-2' . substr($empNo, -3)]);
        foreach ($biz as $b) {
            DB::insert('mb_employee_assignments', ['employee_id' => $eid, 'business' => $b, 'branch_id' => $branch]);
        }
    }

    // ---------------------------------------------------------------- materials and ingredients (stock items, nothing on hand yet)
    $item = [];
    $mkItem = function (string $code, string $name, string $unit, float $cost, string $catName, string $business, string $kind, float $reorder, float $max)
        use (&$item, $acct, $tax, $cat, $uomSets) {
        $item[$code] = DB::insert('items', ['item_type' => 'inventory', 'code' => $code, 'name' => $name, 'description' => $name, 'purchase_description' => $name,
            'category_id' => $cat[$catName], 'unit' => $unit, 'uom_set_id' => $uomSets[$unit] ?? null, 'cost' => $cost, 'avg_cost' => 0, 'sales_price' => 0,
            'income_account_id' => $acct['4000'], 'cogs_account_id' => $acct[$business === 'cw' ? '5300' : '5400'], 'asset_account_id' => $acct['1200'],
            'tax_code_id' => $tax['VAT12'], 'reorder_point' => $reorder, 'max_stock' => $max]);
        DB::insert('mb_item_profiles', ['item_id' => $item[$code], 'business' => $business, 'kind' => $kind, 'min_stock' => $reorder]);
    };
    foreach ([
        ['CW-SHAMPOO', 'Car Shampoo (concentrate)', 'L', 180, 'Carwash Chemicals', 8, 40],
        ['CW-DEGREASER', 'Engine and Wheel Degreaser', 'L', 220, 'Carwash Chemicals', 5, 25],
        ['CW-TIREBLK', 'Tire Black Dressing', 'L', 260, 'Carwash Chemicals', 4, 20],
        ['CW-GLASS', 'Glass Cleaner', 'L', 150, 'Carwash Chemicals', 4, 20],
        ['CW-INTERIOR', 'Interior Cleaner and Protectant', 'L', 340, 'Carwash Chemicals', 3, 15],
        ['CW-WAX', 'Carnauba Paste Wax', 'kg', 1200, 'Carwash Chemicals', 1, 5],
        ['CW-POLISH', 'Polishing Compound', 'kg', 950, 'Carwash Chemicals', 1, 5],
        ['CW-WATERTX', 'Water Softener Treatment', 'L', 120, 'Carwash Chemicals', 10, 60],
        ['CW-SCENT', 'Air Freshener (hanging)', 'pc', 25, 'Carwash Supplies', 30, 200],
    ] as [$c, $n, $u, $cost, $ct, $ro, $mx]) {
        $mkItem($c, $n, $u, $cost, $ct, 'cw', 'consumable', $ro, $mx);
    }
    foreach ([
        ['CF-BEANS', 'Espresso Beans (house blend)', 'kg', 950, 'Coffee and Tea', 'ingredient', 3, 20],
        ['CF-MILK', 'Fresh Milk', 'L', 95, 'Dairy and Milk', 'ingredient', 15, 80],
        ['CF-OATMILK', 'Oat Milk', 'L', 210, 'Dairy and Milk', 'ingredient', 5, 30],
        ['CF-CREAM', 'Whipping Cream', 'L', 320, 'Dairy and Milk', 'ingredient', 2, 10],
        ['CF-SYR-VAN', 'Vanilla Syrup', 'L', 480, 'Syrups and Sauces', 'ingredient', 1, 6],
        ['CF-SYR-CAR', 'Caramel Syrup', 'L', 480, 'Syrups and Sauces', 'ingredient', 1, 6],
        ['CF-SAUCE-CHO', 'Chocolate Sauce', 'L', 420, 'Syrups and Sauces', 'ingredient', 1, 6],
        ['CF-SUGAR', 'Simple Syrup (house)', 'L', 60, 'Syrups and Sauces', 'ingredient', 3, 15],
        ['CF-MATCHA', 'Matcha Powder', 'kg', 2400, 'Coffee and Tea', 'ingredient', 0.5, 3],
        ['CF-TEA', 'Black Tea Leaves', 'kg', 800, 'Coffee and Tea', 'ingredient', 0.5, 3],
        ['CF-PEARLS', 'Tapioca Pearls', 'kg', 180, 'Coffee and Tea', 'ingredient', 2, 10],
        ['CF-FRAPPE', 'Frappe Base Powder', 'kg', 520, 'Coffee and Tea', 'ingredient', 1, 6],
        ['CF-ICE', 'Tube Ice', 'kg', 8, 'Coffee and Tea', 'ingredient', 20, 100],
        ['CF-CROISSANT', 'Butter Croissant (frozen)', 'pc', 38, 'Bakery and Food', 'ingredient', 20, 120],
        ['CF-CAKE', 'Chocolate Cake Slice', 'pc', 65, 'Bakery and Food', 'ingredient', 8, 40],
        ['CF-SANDBREAD', 'Ciabatta Bread', 'pc', 22, 'Bakery and Food', 'ingredient', 15, 80],
        ['CF-HAM', 'Smoked Ham Slices', 'kg', 620, 'Bakery and Food', 'ingredient', 1, 6],
        ['CF-CHEESE', 'Cheddar Cheese Slices', 'kg', 540, 'Bakery and Food', 'ingredient', 1, 6],
        ['CF-CUP-H', 'Hot Cup with Lid (12 oz)', 'pc', 6.5, 'Packaging', 'packaging', 150, 1000],
        ['CF-CUP-C', 'Cold Cup with Lid (16 oz)', 'pc', 7.5, 'Packaging', 'packaging', 150, 1000],
        ['CF-STRAW', 'Paper Straw', 'pc', 1.2, 'Packaging', 'packaging', 200, 2000],
        ['CF-BAG', 'Paper Takeout Bag', 'pc', 4, 'Packaging', 'packaging', 100, 600],
    ] as [$c, $n, $u, $cost, $ct, $kind, $ro, $mx]) {
        $mkItem($c, $n, $u, $cost, $ct, 'cf', $kind, $ro, $mx);
    }
    $ml = $uomUnits['mL'];
    $g = $uomUnits['g'];

    // ---------------------------------------------------------------- pickleball
    $courts = [];
    foreach ([['C1', 'Court 1', 'indoor', 'Acrylic hard court', 1], ['C2', 'Court 2', 'indoor', 'Acrylic hard court', 2], ['C3', 'Court 3', 'indoor', 'Acrylic hard court', 3],
        ['C4', 'Court 4', 'outdoor', 'Cushioned outdoor court', 4]] as [$c, $n, $set, $surf, $so]) {
        $courts[$c] = DB::insert('pb_courts', ['code' => $c, 'name' => $n, 'branch_id' => $branch, 'location' => $set === 'indoor' ? 'Covered hall' : 'Rooftop', 'setting' => $set,
            'surface' => $surf, 'capacity' => 4, 'facilities' => $set === 'indoor' ? 'LED lights, fans, benches, scoreboard' : 'LED lights, shade sail, benches',
            'description' => $n . ', regulation size with permanent net', 'status' => 'active', 'sort_order' => $so]);
    }
    foreach ([
        [null, 'Off-peak', '1,2,3,4,5', '06:00:00', '17:00:00', 400, 340, 0, 0],
        [null, 'Peak', '1,2,3,4,5', '17:00:00', '22:00:00', 600, 500, 0, 10],
        [null, 'Weekend', '6,7', '06:00:00', '22:00:00', 650, 550, 0, 10],
        [null, 'Holiday', '1,2,3,4,5,6,7', '06:00:00', '22:00:00', 700, 600, 1, 20],
        [$courts['C4'], 'Outdoor', '1,2,3,4,5,6,7', '06:00:00', '17:00:00', 350, 300, 0, 5],
    ] as [$court, $n, $days, $st, $en, $rate, $mrate, $hol, $prio]) {
        DB::insert('pb_court_rates', ['court_id' => $court, 'name' => $n, 'days' => $days, 'start_time' => $st, 'end_time' => $en, 'hourly_rate' => $rate,
            'member_rate' => $mrate, 'is_holiday' => $hol, 'priority' => $prio]);
    }
    foreach ([['12-25', 'Christmas Day'], ['12-30', 'Rizal Day'], ['01-01', "New Year's Day"], ['11-30', 'Bonifacio Day']] as [$md, $hn]) {
        $y = (int)date('Y');
        foreach ([$y, $y + 1] as $yr) {
            DB::run('INSERT IGNORE INTO pb_holidays (holiday_date, name) VALUES (:d, :n)', ['d' => $yr . '-' . $md, 'n' => $hn]);
        }
    }
    foreach ([['PDL-STD', 'Paddle (standard)', 16, 80, 1800], ['PDL-PRO', 'Paddle (carbon pro)', 6, 150, 6500], ['BALL-IN', 'Indoor balls (set of 3)', 20, 40, 450],
        ['BALL-OUT', 'Outdoor balls (set of 3)', 10, 40, 450], ['TOWEL', 'Court towel', 25, 20, 250]] as [$c, $n, $q, $fee, $rep]) {
        $eqId = DB::insert('pb_equipment', ['code' => $c, 'name' => $n, 'branch_id' => $branch, 'qty_total' => $q, 'rental_fee' => $fee, 'replacement_fee' => $rep]);
        DB::insert('pb_equipment_moves', ['equipment_id' => $eqId, 'move' => 'purchase', 'qty' => $q, 'note' => 'Opening count']);
    }
    foreach ([['MON-BASIC', 'Monthly Player', 'monthly', 1500, 4, 10, 5, 14], ['MON-PLUS', 'Monthly Plus', 'monthly', 3200, 10, 15, 10, 21],
        ['ANNUAL', 'Annual Club Member', 'annual', 15000, 60, 20, 10, 30]] as [$c, $n, $per, $price, $hrs, $disc, $cdisc, $adv]) {
        DB::insert('pb_membership_plans', ['code' => $c, 'name' => $n, 'period' => $per, 'price' => $price, 'included_hours' => $hrs, 'discount_pct' => $disc,
            'coffee_discount_pct' => $cdisc, 'advance_days' => $adv]);
    }

    // ---------------------------------------------------------------- carwash
    $vc = [];
    foreach ([['MC', 'Motorcycle', 1], ['SEDAN', 'Sedan', 2], ['HATCH', 'Hatchback', 3], ['SUV', 'SUV / Crossover', 4], ['PICKUP', 'Pickup', 5], ['VAN', 'Van', 6]] as [$c, $n, $so]) {
        $vc[$c] = DB::insert('cw_vehicle_classes', ['code' => $c, 'name' => $n, 'sort_order' => $so]);
    }
    $carClasses = implode(',', [$vc['SEDAN'], $vc['HATCH'], $vc['SUV'], $vc['PICKUP'], $vc['VAN']]);
    foreach ([['B1', 'Bay 1', 'wash', $carClasses, 'Pressure washer, foam cannon'], ['B2', 'Bay 2', 'wash', $carClasses, 'Pressure washer, foam cannon'],
        ['B3', 'Bay 3 (Moto)', 'wash', (string)$vc['MC'], 'Low-pressure washer, stand'], ['B4', 'Detailing Bay', 'detailing', '', 'Polisher, extractor, steam cleaner']] as $i => [$c, $n, $t, $cls, $eq]) {
        DB::insert('cw_bays', ['code' => $c, 'name' => $n, 'branch_id' => $branch, 'bay_type' => $t, 'vehicle_classes' => $cls, 'equipment' => $eq, 'sort_order' => $i + 1]);
    }
    $service = [];
    $prices = [
        // code, name, category, minutes, attendants, addon, [MC, SEDAN, HATCH, SUV, PICKUP, VAN]
        ['BASIC', 'Basic Exterior Wash', 'wash', 25, 1, 0, [120, 200, 190, 250, 260, 300]],
        ['INOUT', 'Interior + Exterior Wash', 'wash', 45, 2, 0, [null, 350, 330, 420, 440, 500]],
        ['PREMIUM', 'Premium Wash (wash, vacuum, tire black, wax)', 'wash', 60, 2, 0, [null, 550, 520, 650, 680, 750]],
        ['MOTO', 'Motorcycle Wash', 'wash', 20, 1, 0, [150, null, null, null, null, null]],
        ['UNDER', 'Underwash', 'add_on', 15, 1, 1, [null, 150, 150, 200, 220, 250]],
        ['VACUUM', 'Vacuum', 'add_on', 15, 1, 1, [60, 100, 100, 130, 130, 160]],
        ['ENGINE', 'Engine Bay Cleaning', 'add_on', 20, 1, 1, [null, 250, 250, 300, 320, 350]],
        ['WAX', 'Wax and Polish', 'add_on', 30, 1, 1, [150, 400, 380, 500, 520, 600]],
        ['DETAIL-INT', 'Interior Detailing', 'detailing', 120, 2, 0, [null, 1800, 1700, 2300, 2400, 2800]],
        ['DETAIL-EXT', 'Exterior Detailing (clay, polish, sealant)', 'detailing', 150, 2, 0, [null, 2500, 2300, 3000, 3100, 3500]],
    ];
    $order = ['MC', 'SEDAN', 'HATCH', 'SUV', 'PICKUP', 'VAN'];
    foreach ($prices as $i => [$c, $n, $catg, $mins, $att, $addon, $row]) {
        $service[$c] = DB::insert('cw_services', ['code' => $c, 'name' => $n, 'category' => $catg, 'est_minutes' => $mins, 'attendants' => $att, 'is_addon' => $addon, 'sort_order' => $i + 1,
            'description' => $n]);
        foreach ($row as $k => $p) {
            if ($p !== null) {
                DB::insert('cw_service_prices', ['service_id' => $service[$c], 'vehicle_class_id' => $vc[$order[$k]], 'price' => $p,
                    'est_minutes' => $order[$k] === 'SUV' || $order[$k] === 'VAN' ? (int)round($mins * 1.25) : $mins]);
            }
        }
    }
    $bom = function (string $svcCode, string $itemCode, float $qty, ?int $uom, ?string $classCode = null) use ($service, $item, $vc) {
        $base = $uom ? round($qty * (float)DB::value('SELECT factor FROM uom_units WHERE id = :u', ['u' => $uom]), 6) : $qty;
        DB::insert('cw_service_materials', ['service_id' => $service[$svcCode], 'vehicle_class_id' => $classCode ? $vc[$classCode] : null, 'item_id' => $item[$itemCode],
            'qty' => $qty, 'uom_id' => $uom, 'qty_base' => $base]);
    };
    foreach (['BASIC' => [80, 25, 20, 300], 'INOUT' => [100, 30, 25, 350], 'MOTO' => [40, 10, 0, 120]] as $s => [$sh, $tb, $gl, $wt]) {
        $bom($s, 'CW-SHAMPOO', $sh, $ml);
        if ($tb) {
            $bom($s, 'CW-TIREBLK', $tb, $ml);
        }
        if ($gl) {
            $bom($s, 'CW-GLASS', $gl, $ml);
        }
        $bom($s, 'CW-WATERTX', $wt, $ml);
    }
    $bom('INOUT', 'CW-INTERIOR', 30, $ml);
    // the example of the brief: Premium, sedan: shampoo 100 mL, tire black 30 mL, glass cleaner 20 mL
    $bom('PREMIUM', 'CW-SHAMPOO', 100, $ml, 'SEDAN');
    $bom('PREMIUM', 'CW-TIREBLK', 30, $ml, 'SEDAN');
    $bom('PREMIUM', 'CW-GLASS', 20, $ml, 'SEDAN');
    $bom('PREMIUM', 'CW-WAX', 25, $g, 'SEDAN');
    $bom('PREMIUM', 'CW-SCENT', 1, null, 'SEDAN');
    $bom('PREMIUM', 'CW-SHAMPOO', 130, $ml);
    $bom('PREMIUM', 'CW-TIREBLK', 40, $ml);
    $bom('PREMIUM', 'CW-GLASS', 25, $ml);
    $bom('PREMIUM', 'CW-WAX', 35, $g);
    $bom('PREMIUM', 'CW-SCENT', 1, null);
    $bom('UNDER', 'CW-DEGREASER', 60, $ml);
    $bom('ENGINE', 'CW-DEGREASER', 120, $ml);
    $bom('WAX', 'CW-WAX', 30, $g);
    $bom('WAX', 'CW-POLISH', 15, $g);
    $bom('DETAIL-INT', 'CW-INTERIOR', 250, $ml);
    $bom('DETAIL-INT', 'CW-SCENT', 1, null);
    $bom('DETAIL-EXT', 'CW-POLISH', 120, $g);
    $bom('DETAIL-EXT', 'CW-WAX', 80, $g);
    $bom('DETAIL-EXT', 'CW-SHAMPOO', 150, $ml);

    // ---------------------------------------------------------------- coffee shop
    $ccat = [];
    foreach ([['Hot Coffee', '4310'], ['Iced Coffee', '4310'], ['Non-Coffee', '4310'], ['Tea and Milk Tea', '4310'], ['Frappes', '4310'],
        ['Pastries and Cakes', '4320'], ['Sandwiches', '4320'], ['Add-ons', '4310']] as $i => [$n, $inc]) {
        $ccat[$n] = DB::insert('cf_categories', ['name' => $n, 'income_account_id' => $acct[$inc], 'sort_order' => $i + 1]);
    }
    $grp = [];
    foreach ([['Sweetness', 1, 1, '', 1], ['Milk', 0, 1, '', 2], ['Extra shots', 0, 2, '', 3], ['Syrup', 0, 2, '', 4], ['Toppings', 0, 2, '', 5], ['Ice level', 0, 1, 'iced', 6]] as [$n, $min, $max, $temp, $so]) {
        $grp[$n] = DB::insert('cf_modifier_groups', ['name' => $n, 'min_pick' => $min, 'max_pick' => $max, 'temp_only' => $temp, 'sort_order' => $so]);
    }
    $opt = [];
    $mkOpt = function (string $group, string $name, float $price, ?string $itemCode = null, float $qtyBase = 0, ?string $replaces = null, int $default = 0) use (&$opt, $grp, $item) {
        $opt[$group . ':' . $name] = DB::insert('cf_modifier_options', ['group_id' => $grp[$group], 'name' => $name, 'price' => $price,
            'item_id' => $itemCode ? $item[$itemCode] : null, 'qty_base' => $qtyBase, 'replaces_item_id' => $replaces ? $item[$replaces] : null, 'is_default' => $default,
            'sort_order' => count($opt)]);
    };
    foreach (['0%' => 0, '25%' => 0.005, '50%' => 0.01, '75%' => 0.015, '100%' => 0.02] as $n => $sy) {
        $mkOpt('Sweetness', $n, 0, $sy > 0 ? 'CF-SUGAR' : null, $sy, null, $n === '50%' ? 1 : 0);
    }
    $mkOpt('Milk', 'Fresh milk', 0, null, 0, null, 1);
    $mkOpt('Milk', 'Oat milk', 40, 'CF-OATMILK', 0, 'CF-MILK');
    $mkOpt('Extra shots', 'Extra espresso shot', 40, 'CF-BEANS', 0.009);
    $mkOpt('Syrup', 'Vanilla syrup', 30, 'CF-SYR-VAN', 0.015);
    $mkOpt('Syrup', 'Caramel syrup', 30, 'CF-SYR-CAR', 0.015);
    $mkOpt('Toppings', 'Whipped cream', 30, 'CF-CREAM', 0.03);
    $mkOpt('Toppings', 'Chocolate drizzle', 20, 'CF-SAUCE-CHO', 0.01);
    $mkOpt('Toppings', 'Tapioca pearls', 25, 'CF-PEARLS', 0.05);
    $mkOpt('Ice level', 'Regular ice', 0, null, 0, null, 1);
    $mkOpt('Ice level', 'Less ice', 0);
    // whipped cream and pearls do not go together on the same drink: a separate pearls group would be the place; kept as one group with max 2

    $menuItem = function (string $sku, string $name, string $catName, float $price, array $variants, string $temps, array $groups, int $prep, string $desc, float $costEst)
        use ($ccat, $grp) {
        $id = DB::insert('cf_items', ['sku' => $sku, 'name' => $name, 'category_id' => $ccat[$catName], 'description' => $desc, 'price' => $price, 'cost_estimate' => $costEst,
            'tax_class' => 'vat', 'prep_minutes' => $prep, 'temps' => $temps, 'status' => 'available', 'online' => 1]);
        $vids = [];
        foreach ($variants as $i => [$vn, $vp]) {
            $vids[$vn] = DB::insert('cf_variants', ['item_id' => $id, 'name' => $vn, 'price' => $vp, 'sort_order' => $i]);
        }
        foreach ($groups as $gname) {
            DB::insert('cf_item_modifier_groups', ['item_id' => $id, 'group_id' => $grp[$gname]]);
        }
        return [$id, $vids];
    };
    $recipe = function (int $menuId, ?int $variantId, string $temp, string $itemCode, float $qty, ?int $uom) use ($item) {
        $base = $uom ? round($qty * (float)DB::value('SELECT factor FROM uom_units WHERE id = :u', ['u' => $uom]), 6) : $qty;
        DB::insert('cf_recipe_lines', ['menu_item_id' => $menuId, 'variant_id' => $variantId, 'temp' => $temp, 'item_id' => $item[$itemCode], 'qty' => $qty, 'uom_id' => $uom, 'qty_base' => $base]);
    };
    $sizes = fn(float $s, float $m, float $l) => [['Small', $s], ['Medium', $m], ['Large', $l]];
    $milkDrinkGroups = ['Sweetness', 'Milk', 'Extra shots', 'Syrup', 'Toppings', 'Ice level'];
    // espresso-based drinks: shots by size, milk by size and temperature, a cup each
    foreach ([
        ['CF-AMR', 'Americano', 'Hot Coffee', [120, 140, 160], 'hot,iced', ['Sweetness', 'Extra shots', 'Syrup', 'Ice level'], 'Double espresso over water', false],
        ['CF-LAT', 'Cafe Latte', 'Hot Coffee', [140, 160, 180], 'hot,iced', $milkDrinkGroups, 'Espresso with steamed or cold milk', true],
        ['CF-CAP', 'Cappuccino', 'Hot Coffee', [140, 160, 180], 'hot', ['Sweetness', 'Milk', 'Extra shots', 'Syrup'], 'Espresso, milk and thick foam', true],
        ['CF-SPL', 'Spanish Latte', 'Iced Coffee', [160, 180, 200], 'hot,iced', ['Milk', 'Extra shots', 'Toppings', 'Ice level'], 'Latte sweetened with condensed milk', true],
        ['CF-CML', 'Caramel Macchiato', 'Iced Coffee', [165, 185, 205], 'hot,iced', $milkDrinkGroups, 'Vanilla, milk, espresso and caramel', true],
    ] as [$sku, $n, $catName, [$ps, $pm, $pl], $temps, $groups, $desc, $milk]) {
        [$mid, $v] = $menuItem($sku, $n, $catName, $pm, $sizes($ps, $pm, $pl), $temps, $groups, 4, $desc, 38);
        foreach (['Small' => [14, 180, 140], 'Medium' => [18, 220, 180], 'Large' => [20, 250, 210]] as $size => [$beans, $milkHot, $milkIced]) {
            $recipe($mid, $v[$size], '', 'CF-BEANS', $beans, $g);
            if ($milk) {
                $recipe($mid, $v[$size], 'hot', 'CF-MILK', $milkHot, $ml);
                $recipe($mid, $v[$size], 'iced', 'CF-MILK', $milkIced, $ml);
            }
            $recipe($mid, $v[$size], 'iced', 'CF-ICE', 150, $g);
        }
        $recipe($mid, null, 'hot', 'CF-CUP-H', 1, null);
        $recipe($mid, null, 'iced', 'CF-CUP-C', 1, null);
        $recipe($mid, null, 'iced', 'CF-STRAW', 1, null);
        if ($sku === 'CF-CML') {
            $recipe($mid, null, '', 'CF-SYR-VAN', 15, $ml);
            $recipe($mid, null, '', 'CF-SYR-CAR', 15, $ml);
        }
    }
    // the example of the brief: Large Iced Latte = 20 g coffee, 250 mL milk, 20 mL syrup, ice, one cup / lid / straw
    $lat = (int)DB::value("SELECT id FROM cf_items WHERE sku = 'CF-LAT'");
    $latL = (int)DB::value("SELECT id FROM cf_variants WHERE item_id = :i AND name = 'Large'", ['i' => $lat]);
    DB::run("DELETE FROM cf_recipe_lines WHERE menu_item_id = :m AND variant_id = :v AND temp = 'iced' AND item_id = :milk", ['m' => $lat, 'v' => $latL, 'milk' => $item['CF-MILK']]);
    $recipe($lat, $latL, 'iced', 'CF-MILK', 250, $ml);
    $recipe($lat, $latL, 'iced', 'CF-SUGAR', 20, $ml);
    foreach ([
        ['CF-MOC', 'Chocolate', 'Non-Coffee', [130, 150, 170], 'hot,iced', ['Sweetness', 'Milk', 'Toppings', 'Ice level'], 'Rich chocolate and milk', [['CF-SAUCE-CHO', 30, 'mL'], ['CF-MILK', 220, 'mL']]],
        ['CF-MAT', 'Matcha Latte', 'Non-Coffee', [160, 180, 200], 'hot,iced', ['Sweetness', 'Milk', 'Toppings', 'Ice level'], 'Ceremonial-grade matcha and milk', [['CF-MATCHA', 6, 'g'], ['CF-MILK', 220, 'mL']]],
        ['CF-MTEA', 'Classic Milk Tea', 'Tea and Milk Tea', [110, 130, 150], 'iced', ['Sweetness', 'Toppings', 'Ice level'], 'Black tea, milk, choice of pearls', [['CF-TEA', 8, 'g'], ['CF-MILK', 120, 'mL']]],
        ['CF-FRP', 'Mocha Frappe', 'Frappes', [170, 190, 210], 'iced', ['Toppings'], 'Blended coffee, chocolate and ice', [['CF-FRAPPE', 35, 'g'], ['CF-BEANS', 14, 'g'], ['CF-SAUCE-CHO', 20, 'mL'], ['CF-MILK', 150, 'mL']]],
    ] as [$sku, $n, $catName, [$ps, $pm, $pl], $temps, $groups, $desc, $ings]) {
        [$mid, $v] = $menuItem($sku, $n, $catName, $pm, $sizes($ps, $pm, $pl), $temps, $groups, $sku === 'CF-FRP' ? 6 : 4, $desc, 42);
        foreach ($ings as [$ic, $q, $u]) {
            $recipe($mid, null, '', $ic, $q, $u === 'g' ? $g : $ml);
        }
        $recipe($mid, null, 'iced', 'CF-ICE', 180, $g);
        $recipe($mid, null, 'hot', 'CF-CUP-H', 1, null);
        $recipe($mid, null, 'iced', 'CF-CUP-C', 1, null);
        $recipe($mid, null, 'iced', 'CF-STRAW', 1, null);
    }
    foreach ([
        ['CF-CRO', 'Butter Croissant', 'Pastries and Cakes', 95, 3, 'Flaky, baked fresh each morning', [['CF-CROISSANT', 1, null], ['CF-BAG', 1, null]]],
        ['CF-CAKE', 'Chocolate Cake', 'Pastries and Cakes', 145, 2, 'A slice of dark chocolate cake', [['CF-CAKE', 1, null]]],
        ['CF-HCS', 'Ham and Cheese Sandwich', 'Sandwiches', 185, 8, 'Smoked ham and cheddar on toasted ciabatta', [['CF-SANDBREAD', 1, null], ['CF-HAM', 60, 'g'], ['CF-CHEESE', 30, 'g'], ['CF-BAG', 1, null]]],
    ] as [$sku, $n, $catName, $price, $prep, $desc, $ings]) {
        [$mid] = $menuItem($sku, $n, $catName, $price, [], '', [], $prep, $desc, 45);
        foreach ($ings as [$ic, $q, $u]) {
            $recipe($mid, null, '', $ic, $q, $u === 'g' ? $g : null);
        }
    }
    foreach ([['T1', 2, 'Indoor'], ['T2', 2, 'Indoor'], ['T3', 4, 'Indoor'], ['T4', 4, 'Indoor'], ['T5', 6, 'Courtside'], ['T6', 4, 'Courtside'], ['L1', 4, 'Carwash lounge'], ['L2', 4, 'Carwash lounge']] as [$c, $s, $a]) {
        DB::insert('cf_tables', ['code' => $c, 'branch_id' => $branch, 'seats' => $s, 'area' => $a]);
    }
    foreach ([['Santolan and Rosario', 'Santolan, Rosario, Maybunga', 49, 300, 25], ['Pasig Center', 'Kapitolyo, San Antonio, Ugong', 79, 400, 35],
        ['Marikina West', 'Concepcion, Tumana, Malanday', 99, 500, 45]] as [$n, $areas, $fee, $min, $est]) {
        DB::insert('cf_delivery_zones', ['name' => $n, 'areas' => $areas, 'fee' => $fee, 'min_order' => $min, 'est_minutes' => $est, 'open_time' => '08:00:00', 'close_time' => '20:00:00']);
    }
    DB::insert('cf_promotions', ['code' => null, 'name' => 'Happy Hour 20% off Iced Coffee', 'kind' => 'percent', 'value' => 20, 'applies_to' => 'category', 'target_id' => $ccat['Iced Coffee'],
        'happy_from' => '14:00:00', 'happy_to' => '16:00:00', 'days' => '1,2,3,4,5']);
    DB::insert('cf_promotions', ['code' => 'WELCOME50', 'name' => 'Welcome voucher P50 off', 'kind' => 'fixed', 'value' => 50, 'applies_to' => 'order', 'min_order' => 250,
        'per_customer' => 1]);
    DB::insert('cf_promotions', ['code' => null, 'name' => 'Croissant Buy 1 Take 1 (Saturday)', 'kind' => 'bogo', 'value' => 0, 'applies_to' => 'item',
        'target_id' => (int)DB::value("SELECT id FROM cf_items WHERE sku = 'CF-CRO'"), 'days' => '6']);

    // ---------------------------------------------------------------- the walk-in profile and fixed asset categories
    MB::walkInId();
    foreach ([
        ['Leasehold Improvements', '1510', '1515', 'straight_line', 10],
        ['Machinery and Equipment', '1520', '1525', 'straight_line', 5],
        ['Transportation Equipment', '1530', '1535', 'declining_balance', 5],
        ['Furniture and Fixtures', '1540', '1545', 'straight_line', 5],
        ['Computer and POS Equipment', '1550', '1555', 'declining_balance', 3],
    ] as [$n, $a, $ad, $m, $life]) {
        DB::insert('asset_categories', ['name' => $n, 'asset_account_id' => $acct[$a], 'accum_dep_account_id' => $acct[$ad],
            'dep_expense_account_id' => $acct['6090'], 'default_method' => $m, 'default_life_years' => $life]);
    }

    // ---------------------------------------------------------------- sequences
    foreach ([
        ['estimate', 'EST-', 1, 5], ['sales_order', 'SO-', 1, 5], ['invoice', 'INV-', 1, 6], ['sales_receipt', 'SR-', 1, 5],
        ['statement_charge', 'SC-', 1, 5], ['finance_charge', 'FC-', 1, 5], ['payment', 'PMT-', 1, 6], ['credit_memo', 'CM-', 1, 5],
        ['purchase_order', 'PO-', 1, 5], ['bill', 'BILL-', 1, 5], ['item_receipt', 'IR-', 1, 5], ['check', '', 2001, 4],
        ['deposit', 'DEP-', 1, 5], ['transfer', 'TRF-', 1, 5], ['journal', 'JE-', 1, 5], ['adjustment', 'ADJ-', 1, 6],
        ['inv_transfer', 'IT-', 1, 5], ['build', 'BLD-', 1, 5], ['asset', 'FA-', 1, 5], ['pos', 'POS-', 1, 6],
        ['processing', 'PRC-', 1, 5], ['cash_voucher', 'CAV-', 1, 5],
        ['maintenance', 'MNT-', 1, 5], ['debit_memo', 'DM-', 1, 5], ['vendor_advance', 'ADV-', 1, 5], ['advance_apply', 'AAP-', 1, 5],
        // operations
        ['pb_reservation', 'PB-', 1, 6], ['pb_rental', 'RNT-', 1, 5], ['pb_member', 'MEM-', 1, 5], ['cw_job', 'CW-', 1, 6], ['cf_order', 'CF-', 1, 6],
        ['bl_receipt', 'OR-', 1, 6], ['bl_refund', 'RF-', 1, 5], ['bl_visit', 'VS-', 1, 5], ['bl_session', 'CS-', 1, 5], ['cf_remit', 'RM-', 1, 5],
        ['ops_pr', 'PR-', 1, 5], ['ops_usage', 'WU-', 1, 5],
    ] as [$k, $pfx, $next, $pad]) {
        DB::insert('sequences', ['seq_key' => $k, 'prefix' => $pfx, 'next_no' => $next, 'pad' => $pad]);
    }
}
