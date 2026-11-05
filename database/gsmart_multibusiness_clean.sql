-- =====================================================================
--  G-SMaRT Multi-Business System - clean database (set-up data only, no transactions)
--  Generated 2026-11-05 17:36:52 +08:00
--  Company database `gsmart_multibusiness`: 152 tables, 1771 rows (0 accounting transactions)
--  Platform database `gsmart_multibusiness_master`: companies, Super Admins, usernames (multi-company on)
--  Company profile, chart of accounts, the three businesses, courts, rates, services, menu, users and roles.
--  No sample customers, transactions or stock.
--
--  Import:  phpMyAdmin > Import > choose this file > Go   (or Navicat: Execute SQL File)
--      or:  mysql -u root -p < gsmart_multibusiness_clean.sql
--  Works on MySQL 5.5.3 or newer (5.5, 5.6, 5.7, 8.x) and MariaDB 5.5 or newer.
--  Import as root (or a user with CREATE, INSERT, REFERENCES and TRIGGER privileges).
--  WARNING: importing drops and recreates every table of the databases below.
-- =====================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;
SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';
SET time_zone = '+08:00';

CREATE DATABASE IF NOT EXISTS `gsmart_multibusiness` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `gsmart_multibusiness`;

-- ---------------------------------------------------------------------
--  1. TABLES: accounting
-- ---------------------------------------------------------------------
-- =====================================================================
--  G-SMaRT Multi-Business System - database schema
--  MySQL 5.5.3+ / 5.6 / 5.7 / 8.x and MariaDB 5.5+ (XAMPP / WAMP / Laragon)
--  MySQL 5.5 rules followed here: only TIMESTAMP columns default to
--  CURRENT_TIMESTAMP (one per table), indexed text columns stay within
--  767 bytes (utf8mb4), and foreign key columns match exactly.
-- =====================================================================


-- ---------------------------------------------------------------------
--  SYSTEM ADMINISTRATION AND SECURITY
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS settings;
CREATE TABLE settings (
  setting_key   VARCHAR(60)  NOT NULL PRIMARY KEY,
  setting_value TEXT         NULL,
  updated_at    TIMESTAMP    NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS users;
CREATE TABLE users (
  id                   INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  username             VARCHAR(50)  NOT NULL,
  password_hash        VARCHAR(255) NOT NULL,
  full_name            VARCHAR(120) NOT NULL,
  email                VARCHAR(120) NULL,
  employee_no          VARCHAR(30)  NULL,
  pos_default_site_id  INT UNSIGNED NULL,                 -- the site this user's POS Register opens on
  pos_default_class_id INT UNSIGNED NULL,                 -- the class every new sale of theirs starts with
  status               ENUM('active','inactive','locked') NOT NULL DEFAULT 'active',
  approval_status      VARCHAR(10)  NOT NULL DEFAULT 'approved',  -- approved / pending / rejected (joined with the Company Code)
  created_via          VARCHAR(12)  NOT NULL DEFAULT 'admin',     -- admin / registration / provisioning / setup / platform
  approved_by          INT UNSIGNED NULL,                         -- who approved or rejected the registration
  approved_at          DATETIME     NULL,
  rejected_reason      VARCHAR(255) NULL,
  is_platform          TINYINT(1)   NOT NULL DEFAULT 0,           -- the account a Super Admin works through inside the company
  must_change_password TINYINT(1)   NOT NULL DEFAULT 1,
  password_changed_at  DATETIME     NULL,
  failed_attempts      INT          NOT NULL DEFAULT 0,
  last_login_at        DATETIME     NULL,
  last_login_ip        VARCHAR(45)  NULL,
  created_by           INT UNSIGNED NULL,
  created_at           TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at           DATETIME     NULL,                  -- set by the application (DB::update)
  UNIQUE KEY uq_users_username (username),
  KEY ix_users_approval (approval_status),
  KEY ix_users_pos_site (pos_default_site_id),
  KEY ix_users_pos_class (pos_default_class_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS roles;
CREATE TABLE roles (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(60)  NOT NULL,
  description VARCHAR(255) NULL,
  is_admin    TINYINT(1)   NOT NULL DEFAULT 0,   -- full access to everything
  is_system   TINYINT(1)   NOT NULL DEFAULT 0,   -- standard role shipped with the system
  all_sites   TINYINT(1)   NOT NULL DEFAULT 1,   -- 0 = limited to role_sites
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME     NULL,                  -- set by the application (DB::update)
  UNIQUE KEY uq_roles_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS user_roles;
CREATE TABLE user_roles (
  user_id INT UNSIGNED NOT NULL,
  role_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (user_id, role_id),
  CONSTRAINT fk_ur_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_ur_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS modules;
CREATE TABLE modules (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code       VARCHAR(20)  NOT NULL,
  name       VARCHAR(80)  NOT NULL,
  icon       VARCHAR(40)  NULL,
  sort_order INT          NOT NULL DEFAULT 0,
  UNIQUE KEY uq_modules_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS pages;
CREATE TABLE pages (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  page_key     VARCHAR(60)  NOT NULL,
  module_id    INT UNSIGNED NOT NULL,
  name         VARCHAR(120) NOT NULL,
  page_type    ENUM('center','transaction','list','report','setup','admin') NOT NULL DEFAULT 'transaction',
  menu_group   VARCHAR(40)  NULL,
  sort_order   INT          NOT NULL DEFAULT 0,
  show_in_menu TINYINT(1)   NOT NULL DEFAULT 1,
  description  VARCHAR(255) NULL,
  UNIQUE KEY uq_pages_key (page_key),
  CONSTRAINT fk_pages_module FOREIGN KEY (module_id) REFERENCES modules(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Page access + action permissions per role (View = allowed)
DROP TABLE IF EXISTS role_page_access;
CREATE TABLE role_page_access (
  role_id     INT UNSIGNED NOT NULL,
  page_id     INT UNSIGNED NOT NULL,
  allowed     TINYINT(1)   NOT NULL DEFAULT 0,
  can_create  TINYINT(1)   NOT NULL DEFAULT 0,
  can_edit    TINYINT(1)   NOT NULL DEFAULT 0,
  can_delete  TINYINT(1)   NOT NULL DEFAULT 0,
  can_print   TINYINT(1)   NOT NULL DEFAULT 0,
  can_approve TINYINT(1)   NOT NULL DEFAULT 0,
  PRIMARY KEY (role_id, page_id),
  CONSTRAINT fk_rpa_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE,
  CONSTRAINT fk_rpa_page FOREIGN KEY (page_id) REFERENCES pages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- User-level overrides always take precedence over roles
DROP TABLE IF EXISTS user_page_overrides;
CREATE TABLE user_page_overrides (
  user_id     INT UNSIGNED NOT NULL,
  page_id     INT UNSIGNED NOT NULL,
  allowed     TINYINT(1)   NOT NULL DEFAULT 0,
  can_create  TINYINT(1)   NOT NULL DEFAULT 0,
  can_edit    TINYINT(1)   NOT NULL DEFAULT 0,
  can_delete  TINYINT(1)   NOT NULL DEFAULT 0,
  can_print   TINYINT(1)   NOT NULL DEFAULT 0,
  can_approve TINYINT(1)   NOT NULL DEFAULT 0,
  reason      VARCHAR(255) NULL,
  created_by  INT UNSIGNED NULL,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, page_id),
  CONSTRAINT fk_upo_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_upo_page FOREIGN KEY (page_id) REFERENCES pages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Sensitive permissions set separately from the grid
--  view_costs, view_bank_balances, credit_limit_override, coa_changes,
--  closed_period_changes (0/1); max_discount_pct, max_price_override_pct,
--  max_amount (number, blank = unlimited)
DROP TABLE IF EXISTS role_special_permissions;
CREATE TABLE role_special_permissions (
  role_id    INT UNSIGNED NOT NULL,
  perm_key   VARCHAR(40)  NOT NULL,
  perm_value VARCHAR(40)  NULL,
  PRIMARY KEY (role_id, perm_key),
  CONSTRAINT fk_rsp_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Permanent, read-only audit trail (see triggers at the end of the file)
DROP TABLE IF EXISTS audit_trail;
CREATE TABLE audit_trail (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  user_id     INT UNSIGNED NULL,
  username    VARCHAR(50)  NULL,
  user_roles  VARCHAR(255) NULL,
  ip_address  VARCHAR(45)  NULL,
  workstation VARCHAR(255) NULL,
  site_id     INT UNSIGNED NULL,
  terminal_id INT UNSIGNED NULL,
  module      VARCHAR(20)  NOT NULL,
  page_key    VARCHAR(60)  NULL,
  action      VARCHAR(30)  NOT NULL,
  record_type VARCHAR(40)  NULL,
  record_id   BIGINT       NULL,
  record_ref  VARCHAR(160) NULL,
  amount      DECIMAL(15,2) NULL,
  changes     LONGTEXT     NULL,   -- JSON [{field, old, new}]
  snapshot    LONGTEXT     NULL,   -- JSON copy of the record
  reason      VARCHAR(255) NULL,
  approved_by VARCHAR(50)  NULL,
  KEY ix_audit_date (created_at),
  KEY ix_audit_user (user_id, created_at),
  KEY ix_audit_record (record_type, record_id),
  KEY ix_audit_action (action),
  KEY ix_audit_module (module)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS memorized_reports;
CREATE TABLE memorized_reports (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(120) NOT NULL,
  group_name  VARCHAR(60)  NULL,
  report_key  VARCHAR(60)  NOT NULL,
  query_string TEXT        NULL,
  is_shared   TINYINT(1)   NOT NULL DEFAULT 0,
  schedule    VARCHAR(10)  NULL,          -- daily, weekly, monthly (tools/send_scheduled_reports.php)
  email_to    VARCHAR(255) NULL,
  last_sent_at DATETIME    NULL,
  created_by  INT UNSIGNED NOT NULL,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_mr_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS sequences;
CREATE TABLE sequences (
  seq_key VARCHAR(30) NOT NULL PRIMARY KEY,
  prefix  VARCHAR(10) NOT NULL DEFAULT '',
  next_no INT UNSIGNED NOT NULL DEFAULT 1,
  pad     TINYINT      NOT NULL DEFAULT 5
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
--  CHART OF ACCOUNTS AND LISTS
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS accounts;
CREATE TABLE accounts (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code            VARCHAR(20)  NOT NULL,
  name            VARCHAR(120) NOT NULL,
  account_type    ENUM('Bank','Accounts Receivable','Other Current Asset','Fixed Asset','Other Asset',
                       'Accounts Payable','Credit Card','Other Current Liability','Long Term Liability',
                       'Equity','Income','Other Income','Cost of Goods Sold','Expense','Other Expense') NOT NULL,
  category        ENUM('Asset','Liability','Equity','Income','Expense') NOT NULL,
  normal_balance  ENUM('Debit','Credit') NOT NULL,
  parent_id       INT UNSIGNED NULL,
  description     VARCHAR(255) NULL,
  bank_account_no VARCHAR(40)  NULL,
  with_sl         TINYINT(1)   NOT NULL DEFAULT 0,    -- keeps a subsidiary ledger: every entry needs a name
  is_active       TINYINT(1)   NOT NULL DEFAULT 1,
  is_system       TINYINT(1)   NOT NULL DEFAULT 0,
  created_at      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME     NULL,                  -- set by the application (DB::update)
  UNIQUE KEY uq_accounts_code (code),
  KEY ix_acc_with_sl (with_sl),
  CONSTRAINT fk_accounts_parent FOREIGN KEY (parent_id) REFERENCES accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Module default accounts (ar, ap, undeposited_funds, output_tax, ...)
DROP TABLE IF EXISTS default_accounts;
CREATE TABLE default_accounts (
  setting_key VARCHAR(40)  NOT NULL PRIMARY KEY,
  label       VARCHAR(120) NOT NULL,
  module      VARCHAR(20)  NOT NULL,
  account_id  INT UNSIGNED NULL,
  CONSTRAINT fk_da_account FOREIGN KEY (account_id) REFERENCES accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS terms;
CREATE TABLE terms (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(40)  NOT NULL,
  net_days      INT          NOT NULL DEFAULT 0,
  discount_pct  DECIMAL(5,2) NOT NULL DEFAULT 0,
  discount_days INT          NOT NULL DEFAULT 0,
  is_active     TINYINT(1)   NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS tax_codes;
CREATE TABLE tax_codes (
  id                  INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code                VARCHAR(20)  NOT NULL,
  name                VARCHAR(80)  NOT NULL,
  rate                DECIMAL(6,3) NOT NULL DEFAULT 0,
  sales_account_id    INT UNSIGNED NULL,   -- Output Tax
  purchase_account_id INT UNSIGNED NULL,   -- Input Tax
  is_active           TINYINT(1)   NOT NULL DEFAULT 1,
  UNIQUE KEY uq_tax_code (code),
  CONSTRAINT fk_tax_sales FOREIGN KEY (sales_account_id) REFERENCES accounts(id),
  CONSTRAINT fk_tax_purch FOREIGN KEY (purchase_account_id) REFERENCES accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS payment_methods;
CREATE TABLE payment_methods (
  id                  INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name                VARCHAR(40)  NOT NULL,
  method_type         ENUM('cash','check','card','ewallet','bank_transfer','voucher','other') NOT NULL DEFAULT 'other',
  clearing_account_id INT UNSIGNED NULL,   -- POS clearing account for card / e-wallet / voucher / bank
  is_active           TINYINT(1)   NOT NULL DEFAULT 1,
  show_in_pos         TINYINT(1)   NOT NULL DEFAULT 1,   -- offered as a payment option at the POS register
  CONSTRAINT fk_pm_account FOREIGN KEY (clearing_account_id) REFERENCES accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS price_levels;
CREATE TABLE price_levels (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(40)  NOT NULL,
  adjust_pct DECIMAL(6,2) NOT NULL DEFAULT 0,  -- e.g. -10 = 10% below standard price
  is_active  TINYINT(1)   NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS sales_reps;
CREATE TABLE sales_reps (
  id        INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name      VARCHAR(80)  NOT NULL,
  initials  VARCHAR(10)  NULL,
  user_id   INT UNSIGNED NULL,
  commission_pct DECIMAL(5,2) NOT NULL DEFAULT 0,
  is_active TINYINT(1)   NOT NULL DEFAULT 1,
  CONSTRAINT fk_rep_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS customer_types;
CREATE TABLE customer_types (
  id   INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(60)  NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS billing_groups;
CREATE TABLE billing_groups (
  id   INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(60)  NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Class List: your own way of splitting the books (branches, departments, projects ...).
-- Every transaction can carry a class; the ledger keeps it, so financial reports can filter by it.
DROP TABLE IF EXISTS classes;
CREATE TABLE classes (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(80)  NOT NULL,
  description VARCHAR(255) NULL,
  is_active   TINYINT(1)   NOT NULL DEFAULT 1,
  sort_order  INT          NOT NULL DEFAULT 0,
  created_by  INT UNSIGNED NULL,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME     NULL,                  -- set by the application (DB::update)
  UNIQUE KEY uq_classes_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Employees and other names (payees and subsidiary ledgers that are neither customers nor vendors)
DROP TABLE IF EXISTS other_names;
CREATE TABLE other_names (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name_type   VARCHAR(10)  NOT NULL DEFAULT 'other',  -- employee, other
  name        VARCHAR(120) NOT NULL,
  employee_no VARCHAR(30)  NULL,
  position    VARCHAR(80)  NULL,
  phone       VARCHAR(40)  NULL,
  address     VARCHAR(255) NULL,
  tin         VARCHAR(30)  NULL,
  notes       VARCHAR(255) NULL,
  is_active   TINYINT(1)   NOT NULL DEFAULT 1,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME     NULL,                  -- set by the application (DB::update)
  KEY ix_other_names_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
--  CUSTOMERS AND VENDORS
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS customers;
CREATE TABLE customers (
  id                  INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  parent_id           INT UNSIGNED NULL,          -- job / project under a customer
  name                VARCHAR(120) NOT NULL,
  company_name        VARCHAR(120) NULL,
  contact_person      VARCHAR(120) NULL,
  phone               VARCHAR(40)  NULL,
  mobile              VARCHAR(40)  NULL,
  email               VARCHAR(120) NULL,
  billing_address     VARCHAR(255) NULL,
  shipping_address    VARCHAR(255) NULL,
  tin                 VARCHAR(30)  NULL,
  wht_ids             VARCHAR(100) NULL,          -- withholding taxes it usually withholds from its payments
  terms_id            INT UNSIGNED NULL,
  credit_limit        DECIMAL(15,2) NOT NULL DEFAULT 0,  -- 0 = no limit
  price_level_id      INT UNSIGNED NULL,
  tax_code_id         INT UNSIGNED NULL,
  payment_method_id   INT UNSIGNED NULL,
  customer_type_id    INT UNSIGNED NULL,
  sales_rep_id        INT UNSIGNED NULL,
  billing_group_id    INT UNSIGNED NULL,
  allow_pos_charge    TINYINT(1)   NOT NULL DEFAULT 0,  -- approved account customer at the POS
  notes               TEXT         NULL,
  is_active           TINYINT(1)   NOT NULL DEFAULT 1,
  created_at          TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME     NULL,                  -- set by the application (DB::update)
  KEY ix_customers_name (name),
  CONSTRAINT fk_cust_parent FOREIGN KEY (parent_id) REFERENCES customers(id),
  CONSTRAINT fk_cust_terms  FOREIGN KEY (terms_id) REFERENCES terms(id),
  CONSTRAINT fk_cust_pl     FOREIGN KEY (price_level_id) REFERENCES price_levels(id),
  CONSTRAINT fk_cust_tax    FOREIGN KEY (tax_code_id) REFERENCES tax_codes(id),
  CONSTRAINT fk_cust_pm     FOREIGN KEY (payment_method_id) REFERENCES payment_methods(id),
  CONSTRAINT fk_cust_type   FOREIGN KEY (customer_type_id) REFERENCES customer_types(id),
  CONSTRAINT fk_cust_rep    FOREIGN KEY (sales_rep_id) REFERENCES sales_reps(id),
  CONSTRAINT fk_cust_bg     FOREIGN KEY (billing_group_id) REFERENCES billing_groups(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS vendors;
CREATE TABLE vendors (
  id                         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name                       VARCHAR(120) NOT NULL,
  company_name               VARCHAR(120) NULL,
  contact_person             VARCHAR(120) NULL,
  phone                      VARCHAR(40)  NULL,
  fax                        VARCHAR(40)  NULL,
  email                      VARCHAR(120) NULL,
  address                    VARCHAR(255) NULL,
  tin                        VARCHAR(30)  NULL,
  terms_id                   INT UNSIGNED NULL,
  credit_limit               DECIMAL(15,2) NOT NULL DEFAULT 0,
  default_expense_account_id INT UNSIGNED NULL,
  tax_code_id                INT UNSIGNED NULL,
  account_no                 VARCHAR(40)  NULL,   -- our account number with the vendor
  wht_ids                    VARCHAR(100) NULL,   -- withholding taxes usually withheld from it (withholding_taxes ids, "1,3")
  notes                      TEXT         NULL,
  is_active                  TINYINT(1)   NOT NULL DEFAULT 1,
  created_at                 TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at                 DATETIME     NULL,                  -- set by the application (DB::update)
  KEY ix_vendors_name (name),
  CONSTRAINT fk_vend_terms FOREIGN KEY (terms_id) REFERENCES terms(id),
  CONSTRAINT fk_vend_exp   FOREIGN KEY (default_expense_account_id) REFERENCES accounts(id),
  CONSTRAINT fk_vend_tax   FOREIGN KEY (tax_code_id) REFERENCES tax_codes(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS entity_notes;
CREATE TABLE entity_notes (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  entity_type ENUM('customer','vendor','item') NOT NULL,
  entity_id   INT UNSIGNED NOT NULL,
  note        TEXT         NOT NULL,
  is_todo     TINYINT(1)   NOT NULL DEFAULT 0,
  due_date    DATE         NULL,
  is_done     TINYINT(1)   NOT NULL DEFAULT 0,
  created_by  INT UNSIGNED NULL,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_notes_entity (entity_type, entity_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
--  INVENTORY
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS sites;
CREATE TABLE sites (
  id        INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code      VARCHAR(20)  NOT NULL,
  name      VARCHAR(80)  NOT NULL,
  site_type ENUM('warehouse','store','stockroom','van','damaged','other') NOT NULL DEFAULT 'warehouse',
  address   VARCHAR(255) NULL,
  is_active TINYINT(1)   NOT NULL DEFAULT 1,
  UNIQUE KEY uq_sites_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS item_categories;
CREATE TABLE item_categories (
  id   INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(60)  NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Units of measure: a set holds the base unit (stock and costs are kept in it)
-- plus the larger or smaller units a document may be entered in
DROP TABLE IF EXISTS uom_sets;
CREATE TABLE uom_sets (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(60)  NOT NULL,
  uom_kind   VARCHAR(10)  NOT NULL DEFAULT 'count',  -- count, weight, volume, length, time, other
  base_unit  VARCHAR(20)  NOT NULL,
  is_active  TINYINT(1)   NOT NULL DEFAULT 1,
  created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME     NULL,                  -- set by the application (DB::update)
  UNIQUE KEY uq_uom_sets_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS uom_units;
CREATE TABLE uom_units (
  id                  INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  set_id              INT UNSIGNED NOT NULL,
  code                VARCHAR(20)  NOT NULL,
  name                VARCHAR(60)  NOT NULL,
  factor              DECIMAL(15,6) NOT NULL DEFAULT 1,  -- base units in one of this unit
  is_base             TINYINT(1)   NOT NULL DEFAULT 0,
  is_sales_default    TINYINT(1)   NOT NULL DEFAULT 0,
  is_purchase_default TINYINT(1)   NOT NULL DEFAULT 0,
  sort_order          INT          NOT NULL DEFAULT 0,
  UNIQUE KEY uq_uom_units (set_id, code),
  CONSTRAINT fk_uom_units_set FOREIGN KEY (set_id) REFERENCES uom_sets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS items;
CREATE TABLE items (
  id                   INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  item_type            ENUM('service','inventory','non_inventory','assembly','other_charge','subtotal','group','discount','payment') NOT NULL,
  code                 VARCHAR(40)  NOT NULL,
  barcode              VARCHAR(60)  NULL,
  name                 VARCHAR(120) NOT NULL,
  description          VARCHAR(255) NULL,
  purchase_description VARCHAR(255) NULL,
  category_id          INT UNSIGNED NULL,
  unit                 VARCHAR(20)  NULL,
  uom_set_id           INT UNSIGNED NULL,                  -- U/M set (blank = single unit)
  sales_uom_id         INT UNSIGNED NULL,                  -- unit offered first on sales forms
  purchase_uom_id      INT UNSIGNED NULL,                  -- unit offered first on purchase forms
  cost                 DECIMAL(15,4) NOT NULL DEFAULT 0,  -- standard purchase cost
  avg_cost             DECIMAL(15,4) NOT NULL DEFAULT 0,  -- weighted average cost
  sales_price          DECIMAL(15,4) NOT NULL DEFAULT 0,
  discount_pct         DECIMAL(6,2)  NOT NULL DEFAULT 0,  -- discount items: percent (0 = use sales_price as amount)
  income_account_id    INT UNSIGNED NULL,
  cogs_account_id      INT UNSIGNED NULL,
  asset_account_id     INT UNSIGNED NULL,
  expense_account_id   INT UNSIGNED NULL,
  tax_code_id          INT UNSIGNED NULL,
  group_variance_account_id INT UNSIGNED NULL,             -- group items: account of the group price less the consolidated price
  preferred_vendor_id  INT UNSIGNED NULL,
  reorder_point        DECIMAL(15,4) NOT NULL DEFAULT 0,
  max_stock            DECIMAL(15,4) NOT NULL DEFAULT 0,
  build_point          DECIMAL(15,4) NOT NULL DEFAULT 0,
  is_active            TINYINT(1)   NOT NULL DEFAULT 1,
  created_at           TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at           DATETIME     NULL,                  -- set by the application (DB::update)
  UNIQUE KEY uq_items_code (code),
  KEY ix_items_barcode (barcode),
  CONSTRAINT fk_items_cat    FOREIGN KEY (category_id) REFERENCES item_categories(id),
  CONSTRAINT fk_items_inc    FOREIGN KEY (income_account_id) REFERENCES accounts(id),
  CONSTRAINT fk_items_cogs   FOREIGN KEY (cogs_account_id) REFERENCES accounts(id),
  CONSTRAINT fk_items_asset  FOREIGN KEY (asset_account_id) REFERENCES accounts(id),
  CONSTRAINT fk_items_exp    FOREIGN KEY (expense_account_id) REFERENCES accounts(id),
  CONSTRAINT fk_items_tax    FOREIGN KEY (tax_code_id) REFERENCES tax_codes(id),
  CONSTRAINT fk_items_gvar   FOREIGN KEY (group_variance_account_id) REFERENCES accounts(id),
  CONSTRAINT fk_items_vendor FOREIGN KEY (preferred_vendor_id) REFERENCES vendors(id),
  CONSTRAINT fk_items_uom    FOREIGN KEY (uom_set_id) REFERENCES uom_sets(id),
  CONSTRAINT fk_items_suom   FOREIGN KEY (sales_uom_id) REFERENCES uom_units(id),
  CONSTRAINT fk_items_puom   FOREIGN KEY (purchase_uom_id) REFERENCES uom_units(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Bill of materials for assemblies, and members of group items
DROP TABLE IF EXISTS item_components;
CREATE TABLE item_components (
  parent_item_id    INT UNSIGNED NOT NULL,
  component_item_id INT UNSIGNED NOT NULL,
  qty               DECIMAL(15,4) NOT NULL DEFAULT 1,
  PRIMARY KEY (parent_item_id, component_item_id),
  CONSTRAINT fk_ic_parent FOREIGN KEY (parent_item_id) REFERENCES items(id) ON DELETE CASCADE,
  CONSTRAINT fk_ic_comp   FOREIGN KEY (component_item_id) REFERENCES items(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Processing formulas (multi-output bills of materials) for disassembly,
-- de-kitting / break-bulk and co-product / by-product processing
DROP TABLE IF EXISTS process_formulas;
CREATE TABLE process_formulas (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code         VARCHAR(30)  NOT NULL,
  name         VARCHAR(120) NOT NULL,
  process_type VARCHAR(20)  NOT NULL DEFAULT 'co_product',  -- disassembly, dekit, co_product
  alloc_method VARCHAR(20)  NOT NULL DEFAULT 'sales_value', -- sales_value, standard_cost, quantity, weight, percent, average_cost, manual
  site_id      INT UNSIGNED NULL,                           -- usual processing site
  description  VARCHAR(255) NULL,
  is_active    TINYINT(1)   NOT NULL DEFAULT 1,
  created_by   INT UNSIGNED NULL,
  created_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME     NULL,                           -- set by the application (DB::update)
  UNIQUE KEY uq_pf_code (code),
  CONSTRAINT fk_pf_site FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Formula lines, quantities per batch. input = consumed, output = produced, cost = labor / overhead absorbed
DROP TABLE IF EXISTS process_formula_lines;
CREATE TABLE process_formula_lines (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  formula_id  INT UNSIGNED NOT NULL,
  line_no     INT          NOT NULL DEFAULT 0,
  line_type   VARCHAR(10)  NOT NULL,                  -- input, output, cost
  item_id     INT UNSIGNED NULL,
  account_id  INT UNSIGNED NULL,                      -- cost lines: account credited
  description VARCHAR(255) NULL,
  qty         DECIMAL(15,4) NOT NULL DEFAULT 0,
  output_role VARCHAR(12)  NULL,                      -- co_product, by_product, scrap
  alloc_basis DECIMAL(15,4) NOT NULL DEFAULT 0,       -- price / weight / percent per unit, by-product value per unit, manual amount per batch
  amount      DECIMAL(15,2) NOT NULL DEFAULT 0,       -- cost lines: amount per batch
  KEY ix_pfl_formula (formula_id),
  KEY ix_pfl_item (item_id),
  CONSTRAINT fk_pfl_formula FOREIGN KEY (formula_id) REFERENCES process_formulas(id) ON DELETE CASCADE,
  CONSTRAINT fk_pfl_item    FOREIGN KEY (item_id) REFERENCES items(id),
  CONSTRAINT fk_pfl_account FOREIGN KEY (account_id) REFERENCES accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS price_level_items;
CREATE TABLE price_level_items (
  price_level_id INT UNSIGNED NOT NULL,
  item_id        INT UNSIGNED NOT NULL,
  custom_price   DECIMAL(15,4) NOT NULL,
  PRIMARY KEY (price_level_id, item_id),
  CONSTRAINT fk_pli_level FOREIGN KEY (price_level_id) REFERENCES price_levels(id) ON DELETE CASCADE,
  CONSTRAINT fk_pli_item  FOREIGN KEY (item_id) REFERENCES items(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS item_site_stock;
CREATE TABLE item_site_stock (
  item_id     INT UNSIGNED NOT NULL,
  site_id     INT UNSIGNED NOT NULL,
  qty_on_hand DECIMAL(15,4) NOT NULL DEFAULT 0,
  PRIMARY KEY (item_id, site_id),
  CONSTRAINT fk_iss_item FOREIGN KEY (item_id) REFERENCES items(id) ON DELETE CASCADE,
  CONSTRAINT fk_iss_site FOREIGN KEY (site_id) REFERENCES sites(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
--  TRANSACTIONS (all modules)
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS transactions;
CREATE TABLE transactions (
  id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  txn_type           VARCHAR(30)  NOT NULL,
  -- estimate, sales_order, invoice, sales_receipt, statement_charge, finance_charge,
  -- payment, credit_memo, refund, purchase_order, bill, vendor_credit, item_receipt,
  -- bill_payment, check, deposit, transfer, journal, inventory_adjustment,
  -- inventory_transfer, build_assembly, pos_sale, pos_return, depreciation,
  -- asset_disposal, bank_charge, bank_interest, item_processing, cash_voucher, vendor_advance
  txn_no             VARCHAR(30)  NULL,
  txn_date           DATE         NOT NULL,
  due_date           DATE         NULL,
  ship_date          DATE         NULL,
  ref_no             VARCHAR(60)  NULL,
  customer_id        INT UNSIGNED NULL,
  vendor_id          INT UNSIGNED NULL,
  payee_name         VARCHAR(120) NULL,
  account_id         INT UNSIGNED NULL,     -- AR / AP / bank / deposit-to / from account
  account2_id        INT UNSIGNED NULL,     -- transfer-to / cash-back / adjustment account
  site_id            INT UNSIGNED NULL,
  site2_id           INT UNSIGNED NULL,     -- transfer-to site
  terms_id           INT UNSIGNED NULL,
  sales_rep_id       INT UNSIGNED NULL,
  payment_method_id  INT UNSIGNED NULL,
  billing_address    VARCHAR(255) NULL,
  shipping_address   VARCHAR(255) NULL,
  memo               VARCHAR(255) NULL,
  customer_message   VARCHAR(255) NULL,
  subtotal           DECIMAL(15,2) NOT NULL DEFAULT 0,
  tax_total          DECIMAL(15,2) NOT NULL DEFAULT 0,
  discount_amount    DECIMAL(15,2) NOT NULL DEFAULT 0,
  withholding_amount DECIMAL(15,2) NOT NULL DEFAULT 0,
  cash_back_amount   DECIMAL(15,2) NOT NULL DEFAULT 0,
  total              DECIMAL(15,2) NOT NULL DEFAULT 0,
  status             VARCHAR(20)  NOT NULL DEFAULT 'open',
  -- open, closed, paid, partial, pending, accepted, suspended, completed, void
  is_pending         TINYINT(1)   NOT NULL DEFAULT 0,
  is_voided          TINYINT(1)   NOT NULL DEFAULT 0,
  void_reason        VARCHAR(255) NULL,
  voided_by          INT UNSIGNED NULL,
  voided_at          DATETIME     NULL,
  to_be_printed      TINYINT(1)   NOT NULL DEFAULT 0,
  is_printed         TINYINT(1)   NOT NULL DEFAULT 0,
  restock            TINYINT(1)   NOT NULL DEFAULT 1,     -- credit memos / POS returns
  credit_disposition VARCHAR(10)  NULL,                   -- keep, apply, refund
  progress_pct       DECIMAL(6,2) NULL,                   -- progress invoicing
  source_txn_id      BIGINT UNSIGNED NULL,                -- converted from / refund of
  terminal_id        INT UNSIGNED NULL,
  pos_shift_id       INT UNSIGNED NULL,
  receipt_no         VARCHAR(30)  NULL,
  amount_tendered    DECIMAL(15,2) NOT NULL DEFAULT 0,
  change_given       DECIMAL(15,2) NOT NULL DEFAULT 0,
  approved_by        INT UNSIGNED NULL,
  batch_ref          VARCHAR(40)  NULL,
  process_type       VARCHAR(20)  NULL,                   -- item processing: disassembly, dekit, co_product
  alloc_method       VARCHAR(20)  NULL,                   -- item processing: cost allocation method
  process_formula_id INT UNSIGNED NULL,                   -- item processing: formula used
  process_batches    DECIMAL(15,4) NULL,                  -- item processing: formula batches run
  class_id           INT UNSIGNED NULL,                   -- class of the whole transaction (lines may override it)
  other_name_id      INT UNSIGNED NULL,                   -- payee from Employees & Other Names
  received_via       VARCHAR(12)  NULL,                   -- receipt = Receive Items, bill = Receive Items and Enter Bills
  created_by         INT UNSIGNED NULL,
  created_at         TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_by         INT UNSIGNED NULL,
  updated_at         DATETIME     NULL,                  -- set by the application (DB::update)
  KEY ix_txn_type_date (txn_type, txn_date),
  KEY ix_txn_customer (customer_id, txn_date),
  KEY ix_txn_vendor (vendor_id, txn_date),
  KEY ix_txn_status (status),
  KEY ix_txn_source (source_txn_id),
  KEY ix_txn_shift (pos_shift_id),
  KEY ix_txn_formula (process_formula_id),
  KEY ix_txn_class (class_id),
  KEY ix_txn_other_name (other_name_id),
  CONSTRAINT fk_txn_class    FOREIGN KEY (class_id) REFERENCES classes(id),
  CONSTRAINT fk_txn_other_name FOREIGN KEY (other_name_id) REFERENCES other_names(id),
  CONSTRAINT fk_txn_customer FOREIGN KEY (customer_id) REFERENCES customers(id),
  CONSTRAINT fk_txn_vendor   FOREIGN KEY (vendor_id) REFERENCES vendors(id),
  CONSTRAINT fk_txn_account  FOREIGN KEY (account_id) REFERENCES accounts(id),
  CONSTRAINT fk_txn_formula  FOREIGN KEY (process_formula_id) REFERENCES process_formulas(id) ON DELETE SET NULL,
  CONSTRAINT fk_txn_account2 FOREIGN KEY (account2_id) REFERENCES accounts(id),
  CONSTRAINT fk_txn_site     FOREIGN KEY (site_id) REFERENCES sites(id),
  CONSTRAINT fk_txn_site2    FOREIGN KEY (site2_id) REFERENCES sites(id),
  CONSTRAINT fk_txn_terms    FOREIGN KEY (terms_id) REFERENCES terms(id),
  CONSTRAINT fk_txn_rep      FOREIGN KEY (sales_rep_id) REFERENCES sales_reps(id),
  CONSTRAINT fk_txn_pm       FOREIGN KEY (payment_method_id) REFERENCES payment_methods(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS transaction_lines;
CREATE TABLE transaction_lines (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  txn_id          BIGINT UNSIGNED NOT NULL,
  line_no         INT          NOT NULL DEFAULT 0,
  line_kind       VARCHAR(10)  NOT NULL DEFAULT 'item',   -- item, expense, journal, deposit, component, input, output, cost
  item_id         INT UNSIGNED NULL,
  account_id      INT UNSIGNED NULL,
  description     VARCHAR(255) NULL,
  qty             DECIMAL(15,4) NOT NULL DEFAULT 0,
  unit            VARCHAR(20)  NULL,
  uom_id          INT UNSIGNED NULL,                      -- unit the line was entered in
  uom_factor      DECIMAL(15,6) NOT NULL DEFAULT 1,       -- base units in one entered unit
  uom_qty         DECIMAL(15,4) NOT NULL DEFAULT 0,       -- quantity as entered
  uom_rate        DECIMAL(15,4) NOT NULL DEFAULT 0,       -- price as entered
  rate            DECIMAL(15,4) NOT NULL DEFAULT 0,
  discount_kind   VARCHAR(3)    NOT NULL DEFAULT 'pct',   -- pct = percent of the line, amt = amount off
  discount_pct    DECIMAL(6,2)  NOT NULL DEFAULT 0,
  discount_amount DECIMAL(15,2) NOT NULL DEFAULT 0,
  amount          DECIMAL(15,2) NOT NULL DEFAULT 0,       -- journal: + debit / - credit
  tax_code_id     INT UNSIGNED NULL,
  tax_amount      DECIMAL(15,2) NOT NULL DEFAULT 0,
  site_id         INT UNSIGNED NULL,
  customer_id     INT UNSIGNED NULL,                      -- customer:job for billable costs / journal
  vendor_id       INT UNSIGNED NULL,
  is_billable     TINYINT(1)   NOT NULL DEFAULT 0,
  billed_txn_id   BIGINT UNSIGNED NULL,                   -- invoice that billed this cost
  ref_txn_id      BIGINT UNSIGNED NULL,                   -- deposit: payment / receipt being deposited
  pos_shift_id    INT UNSIGNED NULL,                      -- deposit: the POS shift whose cash the line deposits
  source_line_id  BIGINT UNSIGNED NULL,                   -- estimate / SO / PO line
  qty_fulfilled   DECIMAL(15,4) NOT NULL DEFAULT 0,       -- SO invoiced / PO received
  amount_fulfilled DECIMAL(15,2) NOT NULL DEFAULT 0,      -- estimate progress-invoiced
  is_closed       TINYINT(1)   NOT NULL DEFAULT 0,
  cost_amount     DECIMAL(15,2) NOT NULL DEFAULT 0,       -- COGS captured at posting
  value_change    DECIMAL(15,2) NOT NULL DEFAULT 0,       -- inventory value adjustment
  output_role     VARCHAR(12)  NULL,                      -- item processing output: co_product, by_product, scrap
  alloc_basis     DECIMAL(15,4) NOT NULL DEFAULT 0,       -- item processing: price / weight / percent / value entered
  alloc_pct       DECIMAL(9,4)  NOT NULL DEFAULT 0,       -- item processing: share of the total cost
  planned_qty     DECIMAL(15,4) NULL,                     -- item processing: quantity expected by the formula
  class_id        INT UNSIGNED NULL,                      -- class of this line (blank = the transaction's class)
  other_name_id   INT UNSIGNED NULL,                      -- subsidiary ledger: employee / other name
  group_item_id   INT UNSIGNED NULL,                      -- item group sold: the group this line belongs to
  group_ref       INT UNSIGNED NULL,                      -- which group of the document (several of the same group can be on it)
  group_qty       DECIMAL(15,4) NULL,                     -- groups sold on the line's group
  group_rate      DECIMAL(15,4) NULL,                     -- price of one group
  group_role      VARCHAR(10)  NULL,                      -- member = an item of the group, variance = group price less consolidated price
  KEY ix_tl_txn (txn_id),
  KEY ix_tl_group (group_item_id),
  KEY ix_tl_item (item_id),
  KEY ix_tl_ref (ref_txn_id),
  KEY ix_tl_shift (pos_shift_id),
  KEY ix_tl_source (source_line_id),
  KEY ix_tl_class (class_id),
  KEY ix_tl_other_name (other_name_id),
  CONSTRAINT fk_tl_class   FOREIGN KEY (class_id) REFERENCES classes(id),
  CONSTRAINT fk_tl_other_name FOREIGN KEY (other_name_id) REFERENCES other_names(id),
  CONSTRAINT fk_tl_txn     FOREIGN KEY (txn_id) REFERENCES transactions(id) ON DELETE CASCADE,
  CONSTRAINT fk_tl_item    FOREIGN KEY (item_id) REFERENCES items(id),
  CONSTRAINT fk_tl_account FOREIGN KEY (account_id) REFERENCES accounts(id),
  CONSTRAINT fk_tl_tax     FOREIGN KEY (tax_code_id) REFERENCES tax_codes(id),
  CONSTRAINT fk_tl_site    FOREIGN KEY (site_id) REFERENCES sites(id),
  CONSTRAINT fk_tl_cust    FOREIGN KEY (customer_id) REFERENCES customers(id),
  CONSTRAINT fk_tl_uom     FOREIGN KEY (uom_id) REFERENCES uom_units(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Payments / credits applied to invoices and bills
DROP TABLE IF EXISTS payment_applications;
CREATE TABLE payment_applications (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  payment_txn_id BIGINT UNSIGNED NOT NULL,   -- payment, credit memo, bill payment, vendor credit
  target_txn_id  BIGINT UNSIGNED NOT NULL,   -- invoice, statement/finance charge, bill
  amount         DECIMAL(15,2) NOT NULL DEFAULT 0,
  discount       DECIMAL(15,2) NOT NULL DEFAULT 0,
  withholding    DECIMAL(15,2) NOT NULL DEFAULT 0,
  created_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_pa_payment (payment_txn_id),
  KEY ix_pa_target (target_txn_id),
  CONSTRAINT fk_pa_payment FOREIGN KEY (payment_txn_id) REFERENCES transactions(id) ON DELETE CASCADE,
  CONSTRAINT fk_pa_target  FOREIGN KEY (target_txn_id) REFERENCES transactions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Withholding Tax Table (BIR Reports): the taxes a payment can have withheld
DROP TABLE IF EXISTS withholding_taxes;
CREATE TABLE withholding_taxes (
  id                    INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code                  VARCHAR(20)  NOT NULL,
  atc                   VARCHAR(10)  NULL,                   -- BIR alphanumeric tax code (WC158, WC160, WV010 ...)
  name                  VARCHAR(100) NOT NULL,
  tax_kind              ENUM('income','vat') NOT NULL DEFAULT 'income',   -- expanded withholding of income tax, or VAT / business tax withheld
  rate                  DECIMAL(9,4) NOT NULL DEFAULT 0,     -- percent
  base_type             ENUM('net_of_vat','gross') NOT NULL DEFAULT 'net_of_vat',
  applies_to            ENUM('purchases','sales','both') NOT NULL DEFAULT 'both',
  payable_account_id    INT UNSIGNED NULL,                   -- withheld from suppliers (blank = module default)
  receivable_account_id INT UNSIGNED NULL,                   -- withheld by customers (blank = module default)
  description           VARCHAR(255) NULL,
  sort_order            INT          NOT NULL DEFAULT 0,
  is_active             TINYINT(1)   NOT NULL DEFAULT 1,
  created_at            TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at            DATETIME     NULL,
  UNIQUE KEY uq_wht_code (code),
  CONSTRAINT fk_wht_payable FOREIGN KEY (payable_account_id) REFERENCES accounts(id),
  CONSTRAINT fk_wht_receivable FOREIGN KEY (receivable_account_id) REFERENCES accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Taxes withheld by a payment (bill payment or customer payment), by document paid and type: BIR Form 2307 and the BIR Reports
DROP TABLE IF EXISTS payment_withholdings;
CREATE TABLE payment_withholdings (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  payment_txn_id BIGINT UNSIGNED NOT NULL,
  target_txn_id  BIGINT UNSIGNED NULL,        -- the bill / invoice it was withheld on
  wht_id         INT UNSIGNED NOT NULL,
  tax_kind       ENUM('income','vat') NOT NULL DEFAULT 'income',
  atc            VARCHAR(10)  NULL,
  rate           DECIMAL(9,4) NOT NULL DEFAULT 0,
  base           DECIMAL(15,2) NOT NULL DEFAULT 0,
  amount         DECIMAL(15,2) NOT NULL DEFAULT 0,
  account_id     INT UNSIGNED NULL,
  created_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_pw_payment (payment_txn_id),
  KEY ix_pw_target (target_txn_id),
  KEY ix_pw_wht (wht_id),
  CONSTRAINT fk_pw_payment FOREIGN KEY (payment_txn_id) REFERENCES transactions(id) ON DELETE CASCADE,
  CONSTRAINT fk_pw_target  FOREIGN KEY (target_txn_id) REFERENCES transactions(id) ON DELETE SET NULL,
  CONSTRAINT fk_pw_wht     FOREIGN KEY (wht_id) REFERENCES withholding_taxes(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Item group sales (System Administration > Track Item Group Sales transactions): one row per group sold on a document
DROP TABLE IF EXISTS item_group_sales;
CREATE TABLE item_group_sales (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  txn_id         BIGINT UNSIGNED NOT NULL,
  group_ref      INT UNSIGNED NOT NULL DEFAULT 0,
  group_item_id  INT UNSIGNED NOT NULL,
  txn_type       VARCHAR(30)  NOT NULL,
  txn_date       DATE         NOT NULL,
  customer_id    INT UNSIGNED NULL,
  site_id        INT UNSIGNED NULL,
  terminal_id    INT UNSIGNED NULL,
  class_id       INT UNSIGNED NULL,
  sales_rep_id   INT UNSIGNED NULL,
  created_by     INT UNSIGNED NULL,
  qty            DECIMAL(15,4) NOT NULL DEFAULT 0,   -- groups sold
  group_price    DECIMAL(15,4) NOT NULL DEFAULT 0,   -- price of one group
  amount         DECIMAL(15,2) NOT NULL DEFAULT 0,   -- what the groups sold for (before tax)
  consolidated   DECIMAL(15,2) NOT NULL DEFAULT 0,   -- the items of the groups at their own prices
  variance       DECIMAL(15,2) NOT NULL DEFAULT 0,   -- amount less consolidated (to the price variance account)
  tax_amount     DECIMAL(15,2) NOT NULL DEFAULT 0,
  created_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_igs_txn (txn_id),
  KEY ix_igs_group (group_item_id, txn_date),
  KEY ix_igs_date (txn_type, txn_date),
  CONSTRAINT fk_igs_txn   FOREIGN KEY (txn_id) REFERENCES transactions(id) ON DELETE CASCADE,
  CONSTRAINT fk_igs_group FOREIGN KEY (group_item_id) REFERENCES items(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Card and e-wallet receipts ticked to settle on Make Deposits (v32, Details > Settle)
DROP TABLE IF EXISTS clearing_settlements;
CREATE TABLE clearing_settlements (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  deposit_txn_id  BIGINT UNSIGNED NOT NULL,                -- the deposit that holds the settlement
  account_id      INT UNSIGNED    NOT NULL,                -- the card / e-wallet clearing account
  receipt_txn_id  BIGINT UNSIGNED NOT NULL,                -- the POS sale, payment or sales receipt settled
  amount          DECIMAL(15,2)   NOT NULL DEFAULT 0,      -- what of it was settled
  created_at      TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_cs_deposit (deposit_txn_id),
  KEY ix_cs_receipt (account_id, receipt_txn_id),
  KEY ix_cs_receipt_txn (receipt_txn_id),
  CONSTRAINT fk_cs_deposit FOREIGN KEY (deposit_txn_id) REFERENCES transactions(id) ON DELETE CASCADE,
  CONSTRAINT fk_cs_receipt FOREIGN KEY (receipt_txn_id) REFERENCES transactions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- General ledger (generated automatically by the posting engine)
DROP TABLE IF EXISTS journal_lines;
CREATE TABLE journal_lines (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  txn_id            BIGINT UNSIGNED NOT NULL,
  txn_date          DATE         NOT NULL,
  account_id        INT UNSIGNED NOT NULL,
  debit             DECIMAL(15,2) NOT NULL DEFAULT 0,
  credit            DECIMAL(15,2) NOT NULL DEFAULT 0,
  customer_id       INT UNSIGNED NULL,
  vendor_id         INT UNSIGNED NULL,
  item_id           INT UNSIGNED NULL,
  site_id           INT UNSIGNED NULL,
  class_id          INT UNSIGNED NULL,
  other_name_id     INT UNSIGNED NULL,
  memo              VARCHAR(255) NULL,
  cleared           TINYINT(1)   NOT NULL DEFAULT 0,
  reconciliation_id INT UNSIGNED NULL,
  created_at        TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_jl_account_date (account_id, txn_date),
  KEY ix_jl_txn (txn_id),
  KEY ix_jl_customer (customer_id),
  KEY ix_jl_vendor (vendor_id),
  KEY ix_jl_class (class_id, txn_date),
  KEY ix_jl_other_name (other_name_id),
  CONSTRAINT fk_jl_class   FOREIGN KEY (class_id) REFERENCES classes(id),
  CONSTRAINT fk_jl_other_name FOREIGN KEY (other_name_id) REFERENCES other_names(id),
  CONSTRAINT fk_jl_txn     FOREIGN KEY (txn_id) REFERENCES transactions(id) ON DELETE CASCADE,
  CONSTRAINT fk_jl_account FOREIGN KEY (account_id) REFERENCES accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Perpetual inventory movements (generated automatically)
DROP TABLE IF EXISTS inventory_movements;
CREATE TABLE inventory_movements (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  txn_id      BIGINT UNSIGNED NOT NULL,
  txn_line_id BIGINT UNSIGNED NULL,
  txn_date    DATE         NOT NULL,
  item_id     INT UNSIGNED NOT NULL,
  site_id     INT UNSIGNED NOT NULL,
  qty         DECIMAL(15,4) NOT NULL DEFAULT 0,
  unit_cost   DECIMAL(15,4) NOT NULL DEFAULT 0,
  total_cost  DECIMAL(15,2) NOT NULL DEFAULT 0,
  qty_after   DECIMAL(15,4) NOT NULL DEFAULT 0,    -- total on hand (all sites) after the movement
  avg_after   DECIMAL(15,4) NOT NULL DEFAULT 0,    -- average cost after the movement
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_im_item_date (item_id, txn_date),
  KEY ix_im_txn (txn_id),
  CONSTRAINT fk_im_txn  FOREIGN KEY (txn_id) REFERENCES transactions(id) ON DELETE CASCADE,
  CONSTRAINT fk_im_item FOREIGN KEY (item_id) REFERENCES items(id),
  CONSTRAINT fk_im_site FOREIGN KEY (site_id) REFERENCES sites(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
--  VENDORS - RECEIPT MANAGEMENT
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS receipt_documents;
CREATE TABLE receipt_documents (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  file_path     VARCHAR(255) NOT NULL,
  original_name VARCHAR(255) NULL,
  mime_type     VARCHAR(80)  NULL,
  source        ENUM('upload','email','mobile') NOT NULL DEFAULT 'upload',
  vendor_id     INT UNSIGNED NULL,
  receipt_date  DATE         NULL,
  amount        DECIMAL(15,2) NULL,
  account_id    INT UNSIGNED NULL,
  memo          VARCHAR(255) NULL,
  status        ENUM('for_review','matched','created','rejected') NOT NULL DEFAULT 'for_review',
  linked_txn_id BIGINT UNSIGNED NULL,
  uploaded_by   INT UNSIGNED NULL,
  uploaded_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  reviewed_by   INT UNSIGNED NULL,
  reviewed_at   DATETIME     NULL,
  CONSTRAINT fk_rd_vendor  FOREIGN KEY (vendor_id) REFERENCES vendors(id),
  CONSTRAINT fk_rd_account FOREIGN KEY (account_id) REFERENCES accounts(id),
  CONSTRAINT fk_rd_txn     FOREIGN KEY (linked_txn_id) REFERENCES transactions(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
--  FIXED ASSETS
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS asset_categories;
CREATE TABLE asset_categories (
  id                     INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name                   VARCHAR(80)  NOT NULL,
  asset_account_id       INT UNSIGNED NOT NULL,
  accum_dep_account_id   INT UNSIGNED NOT NULL,
  dep_expense_account_id INT UNSIGNED NOT NULL,
  default_method         ENUM('straight_line','declining_balance','units_of_production','syd') NOT NULL DEFAULT 'straight_line',
  default_life_years     DECIMAL(5,2) NOT NULL DEFAULT 5,
  is_active              TINYINT(1)   NOT NULL DEFAULT 1,
  CONSTRAINT fk_ac_asset FOREIGN KEY (asset_account_id) REFERENCES accounts(id),
  CONSTRAINT fk_ac_accum FOREIGN KEY (accum_dep_account_id) REFERENCES accounts(id),
  CONSTRAINT fk_ac_exp   FOREIGN KEY (dep_expense_account_id) REFERENCES accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS asset_locations;
CREATE TABLE asset_locations (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(120) NOT NULL,
  is_active   TINYINT(1)   NOT NULL DEFAULT 1,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME     NULL,
  UNIQUE KEY uq_asset_locations_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS fixed_assets;
CREATE TABLE fixed_assets (
  id                  INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  asset_no            VARCHAR(30)  NOT NULL,
  description         VARCHAR(160) NOT NULL,
  category_id         INT UNSIGNED NOT NULL,
  location            VARCHAR(120) NULL,
  location_id         INT UNSIGNED NULL,
  site_id             INT UNSIGNED NULL,
  class_id            INT UNSIGNED NULL,      -- default class (depreciation entry when no class is chosen)
  serial_no           VARCHAR(60)  NULL,
  vendor_id           INT UNSIGNED NULL,
  acquisition_date    DATE         NOT NULL,
  cost                DECIMAL(15,2) NOT NULL,
  salvage_value       DECIMAL(15,2) NOT NULL DEFAULT 0,
  useful_life_years   DECIMAL(5,2) NOT NULL,
  method              ENUM('straight_line','declining_balance','units_of_production','syd') NOT NULL,
  db_multiplier       DECIMAL(4,2) NOT NULL DEFAULT 2.00,
  total_units         DECIMAL(15,2) NULL,      -- units of production
  unit_label          VARCHAR(30)  NULL,
  -- change in estimate: new basis applied from basis_date forward
  basis_date          DATE         NULL,
  basis_nbv           DECIMAL(15,2) NULL,
  basis_life_months   INT          NULL,
  -- existing assets: depreciation recorded before the system was used
  opening_accum_dep   DECIMAL(15,2) NOT NULL DEFAULT 0,
  opening_through     DATE         NULL,
  acquisition_txn_id  BIGINT UNSIGNED NULL,
  status              ENUM('active','fully_depreciated','disposed') NOT NULL DEFAULT 'active',
  disposal_date       DATE         NULL,
  disposal_proceeds   DECIMAL(15,2) NULL,
  disposal_txn_id     BIGINT UNSIGNED NULL,
  notes               TEXT         NULL,
  current_meter       DECIMAL(15,2) NULL,     -- odometer / running hours
  meter_unit          VARCHAR(20)  NULL,
  created_at          TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME     NULL,                  -- set by the application (DB::update)
  UNIQUE KEY uq_fa_no (asset_no),
  KEY ix_fa_location (location_id),
  KEY ix_fa_class (class_id),
  CONSTRAINT fk_fa_location FOREIGN KEY (location_id) REFERENCES asset_locations(id),
  CONSTRAINT fk_fa_class  FOREIGN KEY (class_id) REFERENCES classes(id),
  CONSTRAINT fk_fa_cat    FOREIGN KEY (category_id) REFERENCES asset_categories(id),
  CONSTRAINT fk_fa_site   FOREIGN KEY (site_id) REFERENCES sites(id),
  CONSTRAINT fk_fa_vendor FOREIGN KEY (vendor_id) REFERENCES vendors(id),
  CONSTRAINT fk_fa_acq    FOREIGN KEY (acquisition_txn_id) REFERENCES transactions(id) ON DELETE SET NULL,
  CONSTRAINT fk_fa_disp   FOREIGN KEY (disposal_txn_id) REFERENCES transactions(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS asset_depreciation;
CREATE TABLE asset_depreciation (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  asset_id     INT UNSIGNED NOT NULL,
  period_year  SMALLINT     NOT NULL,
  period_month TINYINT      NOT NULL,
  units_used   DECIMAL(15,2) NULL,
  amount       DECIMAL(15,2) NOT NULL,
  txn_id       BIGINT UNSIGNED NOT NULL,
  created_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_ad_period (asset_id, period_year, period_month),
  CONSTRAINT fk_ad_asset FOREIGN KEY (asset_id) REFERENCES fixed_assets(id) ON DELETE CASCADE,
  CONSTRAINT fk_ad_txn   FOREIGN KEY (txn_id) REFERENCES transactions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS asset_meter_readings;
CREATE TABLE asset_meter_readings (
  asset_id     INT UNSIGNED NOT NULL,
  period_year  SMALLINT     NOT NULL,
  period_month TINYINT      NOT NULL,
  units        DECIMAL(15,2) NOT NULL,
  entered_by   INT UNSIGNED NULL,
  entered_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (asset_id, period_year, period_month),
  CONSTRAINT fk_amr_asset FOREIGN KEY (asset_id) REFERENCES fixed_assets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- fixed asset maintenance and preventive maintenance
DROP TABLE IF EXISTS asset_pm_schedules;
CREATE TABLE asset_pm_schedules (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  asset_id         INT UNSIGNED NOT NULL,
  task_name        VARCHAR(160) NOT NULL,
  task_type        VARCHAR(30)  NOT NULL DEFAULT 'other',  -- registration, change_oil, cleaning, inspection, insurance, other
  interval_value   INT          NULL,                      -- repeat every N ... (NULL = one time only)
  interval_unit    VARCHAR(10)  NULL,                      -- days, weeks, months, years
  meter_interval   DECIMAL(15,2) NULL,                     -- or every N km / hours
  next_due_date    DATE         NULL,
  next_due_meter   DECIMAL(15,2) NULL,
  remind_days      INT          NOT NULL DEFAULT 14,       -- start reminding this many days before the due date
  last_done_date   DATE         NULL,
  last_done_meter  DECIMAL(15,2) NULL,
  assigned_to      VARCHAR(120) NULL,
  notes            VARCHAR(255) NULL,
  is_active        TINYINT(1)   NOT NULL DEFAULT 1,
  created_by       INT UNSIGNED NULL,
  created_at       TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       DATETIME     NULL,
  KEY ix_pm_asset (asset_id),
  KEY ix_pm_due (is_active, next_due_date),
  CONSTRAINT fk_pm_asset FOREIGN KEY (asset_id) REFERENCES fixed_assets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS asset_maintenance;
CREATE TABLE asset_maintenance (
  id                  INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  maint_no            VARCHAR(30)  NOT NULL,
  asset_id            INT UNSIGNED NOT NULL,
  maint_date          DATE         NOT NULL,
  maint_type          VARCHAR(20)  NOT NULL DEFAULT 'repair',     -- repair, preventive, inspection, upgrade
  status              VARCHAR(20)  NOT NULL DEFAULT 'completed',  -- in_progress, completed, void
  problem             VARCHAR(255) NULL,                          -- what was reported / why
  description         TEXT         NULL,                          -- maintenance description: the work done
  vendor_id           INT UNSIGNED NULL,                          -- supplier of the parts / service
  performed_by        VARCHAR(120) NULL,                          -- mechanic, technician or shop
  ref_no              VARCHAR(60)  NULL,                          -- supplier invoice / job order no.
  meter_reading       DECIMAL(15,2) NULL,
  downtime_days       DECIMAL(7,2) NULL,
  parts_total         DECIMAL(15,2) NOT NULL DEFAULT 0,
  labor_total         DECIMAL(15,2) NOT NULL DEFAULT 0,
  tax_total           DECIMAL(15,2) NOT NULL DEFAULT 0,
  total               DECIMAL(15,2) NOT NULL DEFAULT 0,
  with_vat            TINYINT(1)   NOT NULL DEFAULT 0,
  payment_mode        VARCHAR(20)  NOT NULL DEFAULT 'none',       -- none, bill, check, cash_voucher
  pay_account_id      INT UNSIGNED NULL,                          -- bank (check) or cash account (cash voucher)
  parts_account_id    INT UNSIGNED NULL,
  labor_account_id    INT UNSIGNED NULL,
  class_id            INT UNSIGNED NULL,
  txn_id              BIGINT UNSIGNED NULL,                       -- the bill, check or cash voucher created for it
  schedule_id         INT UNSIGNED NULL,                          -- preventive maintenance task completed by this record
  next_service_date   DATE         NULL,
  notes               TEXT         NULL,
  void_reason         VARCHAR(255) NULL,
  created_by          INT UNSIGNED NULL,
  created_at          TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME     NULL,
  UNIQUE KEY uq_maint_no (maint_no),
  KEY ix_maint_asset (asset_id, maint_date),
  KEY ix_maint_vendor (vendor_id),
  KEY ix_maint_txn (txn_id),
  KEY ix_maint_class (class_id),
  KEY ix_maint_schedule (schedule_id),
  CONSTRAINT fk_maint_asset    FOREIGN KEY (asset_id) REFERENCES fixed_assets(id),
  CONSTRAINT fk_maint_vendor   FOREIGN KEY (vendor_id) REFERENCES vendors(id),
  CONSTRAINT fk_maint_class    FOREIGN KEY (class_id) REFERENCES classes(id),
  CONSTRAINT fk_maint_txn      FOREIGN KEY (txn_id) REFERENCES transactions(id) ON DELETE SET NULL,
  CONSTRAINT fk_maint_schedule FOREIGN KEY (schedule_id) REFERENCES asset_pm_schedules(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS asset_maintenance_parts;
CREATE TABLE asset_maintenance_parts (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  maintenance_id  INT UNSIGNED NOT NULL,
  line_no         INT          NOT NULL DEFAULT 0,
  part_no         VARCHAR(60)  NULL,
  description     VARCHAR(200) NOT NULL,
  serial_no       VARCHAR(60)  NULL,
  model_no        VARCHAR(60)  NULL,
  size_spec       VARCHAR(60)  NULL,
  brand           VARCHAR(60)  NULL,
  qty             DECIMAL(15,4) NOT NULL DEFAULT 1,
  unit            VARCHAR(20)  NULL,
  unit_cost       DECIMAL(15,4) NOT NULL DEFAULT 0,
  amount          DECIMAL(15,2) NOT NULL DEFAULT 0,
  warranty_until  DATE         NULL,
  KEY ix_mparts_maint (maintenance_id),
  KEY ix_mparts_partno (part_no),
  CONSTRAINT fk_mparts_maint FOREIGN KEY (maintenance_id) REFERENCES asset_maintenance(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS asset_maintenance_labor;
CREATE TABLE asset_maintenance_labor (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  maintenance_id  INT UNSIGNED NOT NULL,
  line_no         INT          NOT NULL DEFAULT 0,
  description     VARCHAR(200) NOT NULL,
  worker          VARCHAR(120) NULL,
  charge_type     VARCHAR(10)  NOT NULL DEFAULT 'hourly',   -- hourly (man-hours x rate) or bulk (one charge)
  hours           DECIMAL(9,2) NOT NULL DEFAULT 0,
  rate            DECIMAL(15,4) NOT NULL DEFAULT 0,
  amount          DECIMAL(15,2) NOT NULL DEFAULT 0,
  KEY ix_mlabor_maint (maintenance_id),
  CONSTRAINT fk_mlabor_maint FOREIGN KEY (maintenance_id) REFERENCES asset_maintenance(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS asset_maintenance_photos;
CREATE TABLE asset_maintenance_photos (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  maintenance_id  INT UNSIGNED NOT NULL,
  file_name       VARCHAR(120) NOT NULL,      -- name inside storage/maintenance/
  original_name   VARCHAR(190) NULL,
  mime_type       VARCHAR(60)  NULL,
  file_size       INT UNSIGNED NOT NULL DEFAULT 0,
  caption         VARCHAR(190) NULL,
  uploaded_by     INT UNSIGNED NULL,
  created_at      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_mphotos_maint (maintenance_id),
  CONSTRAINT fk_mphotos_maint FOREIGN KEY (maintenance_id) REFERENCES asset_maintenance(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS asset_pm_log;
CREATE TABLE asset_pm_log (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  schedule_id     INT UNSIGNED NOT NULL,
  asset_id        INT UNSIGNED NOT NULL,
  task_name       VARCHAR(160) NOT NULL,
  due_date        DATE         NULL,
  done_date       DATE         NOT NULL,
  done_meter      DECIMAL(15,2) NULL,
  maintenance_id  INT UNSIGNED NULL,
  remarks         VARCHAR(255) NULL,
  done_by         INT UNSIGNED NULL,          -- the user who acknowledged that the task is complete
  created_at      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_pmlog_schedule (schedule_id),
  KEY ix_pmlog_asset (asset_id, done_date),
  CONSTRAINT fk_pmlog_schedule FOREIGN KEY (schedule_id) REFERENCES asset_pm_schedules(id) ON DELETE CASCADE,
  CONSTRAINT fk_pmlog_asset    FOREIGN KEY (asset_id) REFERENCES fixed_assets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------
--  POINT OF SALE
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS pos_terminals;
CREATE TABLE pos_terminals (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code            VARCHAR(20)  NOT NULL,
  name            VARCHAR(80)  NOT NULL,
  site_id         INT UNSIGNED NOT NULL,
  cash_account_id INT UNSIGNED NOT NULL,
  receipt_prefix  VARCHAR(10)  NOT NULL DEFAULT 'OR',
  next_receipt_no INT UNSIGNED NOT NULL DEFAULT 1,
  next_z_no       INT UNSIGNED NOT NULL DEFAULT 1,
  is_active       TINYINT(1)   NOT NULL DEFAULT 1,
  class_id        INT UNSIGNED NULL,                      -- default class of sales made at this terminal
  UNIQUE KEY uq_term_code (code),
  CONSTRAINT fk_term_class FOREIGN KEY (class_id) REFERENCES classes(id),
  CONSTRAINT fk_term_site FOREIGN KEY (site_id) REFERENCES sites(id),
  CONSTRAINT fk_term_cash FOREIGN KEY (cash_account_id) REFERENCES accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS pos_shifts;
CREATE TABLE pos_shifts (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  terminal_id    INT UNSIGNED NOT NULL,
  cashier_id     INT UNSIGNED NOT NULL,
  business_date  DATE         NOT NULL,
  opened_at      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  opening_float  DECIMAL(15,2) NOT NULL DEFAULT 0,
  closed_at      DATETIME     NULL,
  expected_cash  DECIMAL(15,2) NULL,
  counted_cash   DECIMAL(15,2) NULL,
  over_short     DECIMAL(15,2) NULL,
  over_short_txn_id BIGINT UNSIGNED NULL,
  deposit_txn_id BIGINT UNSIGNED NULL,
  status         ENUM('open','closed') NOT NULL DEFAULT 'open',
  closed_by      INT UNSIGNED NULL,
  corrected_by   INT UNSIGNED NULL,          -- who last corrected the closing entries (float, drops, count)
  corrected_at   DATETIME     NULL,
  KEY ix_shift_term (terminal_id, status),
  CONSTRAINT fk_shift_term FOREIGN KEY (terminal_id) REFERENCES pos_terminals(id),
  CONSTRAINT fk_shift_user FOREIGN KEY (cashier_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS pos_tenders;
CREATE TABLE pos_tenders (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  txn_id            BIGINT UNSIGNED NOT NULL,
  payment_method_id INT UNSIGNED NOT NULL,
  amount            DECIMAL(15,2) NOT NULL,     -- net amount applied to the sale (after change)
  reference         VARCHAR(60)  NULL,
  KEY ix_pt_txn (txn_id),
  CONSTRAINT fk_pt_txn FOREIGN KEY (txn_id) REFERENCES transactions(id) ON DELETE CASCADE,
  CONSTRAINT fk_pt_pm  FOREIGN KEY (payment_method_id) REFERENCES payment_methods(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS pos_cash_drops;
CREATE TABLE pos_cash_drops (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  shift_id    INT UNSIGNED NOT NULL,
  amount      DECIMAL(15,2) NOT NULL,
  reason      VARCHAR(255) NULL,
  created_by  INT UNSIGNED NOT NULL,
  approved_by INT UNSIGNED NULL,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_cd_shift FOREIGN KEY (shift_id) REFERENCES pos_shifts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS pos_readings;
CREATE TABLE pos_readings (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  reading_type   ENUM('X','Z') NOT NULL,
  terminal_id    INT UNSIGNED NOT NULL,
  shift_id       INT UNSIGNED NOT NULL,
  z_no           INT UNSIGNED NULL,
  business_date  DATE         NOT NULL,
  first_receipt  VARCHAR(30)  NULL,
  last_receipt   VARCHAR(30)  NULL,
  sales_count    INT          NOT NULL DEFAULT 0,
  gross_sales    DECIMAL(15,2) NOT NULL DEFAULT 0,
  discounts      DECIMAL(15,2) NOT NULL DEFAULT 0,
  returns        DECIMAL(15,2) NOT NULL DEFAULT 0,
  voids          DECIMAL(15,2) NOT NULL DEFAULT 0,
  net_sales      DECIMAL(15,2) NOT NULL DEFAULT 0,
  tax            DECIMAL(15,2) NOT NULL DEFAULT 0,
  tenders_json   TEXT         NULL,
  cash_drops     DECIMAL(15,2) NOT NULL DEFAULT 0,
  expected_cash  DECIMAL(15,2) NOT NULL DEFAULT 0,
  counted_cash   DECIMAL(15,2) NULL,
  over_short     DECIMAL(15,2) NULL,
  created_by     INT UNSIGNED NOT NULL,
  created_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_pr_term  FOREIGN KEY (terminal_id) REFERENCES pos_terminals(id),
  CONSTRAINT fk_pr_shift FOREIGN KEY (shift_id) REFERENCES pos_shifts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One-time approval codes a supervisor generates for a cashier or clerk (used once, then expired)
DROP TABLE IF EXISTS approval_codes;
CREATE TABLE approval_codes (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code          VARCHAR(12)  NOT NULL,
  purpose       VARCHAR(160) NULL,
  for_user_id   INT UNSIGNED NULL,          -- the user it is meant for (NULL: any user)
  page_key      VARCHAR(60)  NULL,          -- the page it may approve on (NULL: any page the issuer may approve on)
  max_amount    DECIMAL(15,2) NULL,
  status        VARCHAR(10)  NOT NULL DEFAULT 'open',   -- open / used / expired / cancelled
  issued_by     INT UNSIGNED NOT NULL,
  issued_at     DATETIME     NOT NULL,
  expires_at    DATETIME     NOT NULL,
  used_by       INT UNSIGNED NULL,
  used_at       DATETIME     NULL,
  used_on       VARCHAR(160) NULL,
  used_txn_id   BIGINT UNSIGNED NULL,
  cancelled_by  INT UNSIGNED NULL,
  cancelled_at  DATETIME     NULL,
  UNIQUE KEY uq_approval_codes_code (code),
  KEY ix_approval_codes_status (status, expires_at),
  KEY ix_approval_codes_issued (issued_by, issued_at),
  CONSTRAINT fk_apc_issuer FOREIGN KEY (issued_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
--  BANKING
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS bank_reconciliations;
CREATE TABLE bank_reconciliations (
  id                 INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  account_id         INT UNSIGNED NOT NULL,
  statement_date     DATE         NOT NULL,
  beginning_balance  DECIMAL(15,2) NOT NULL DEFAULT 0,
  ending_balance     DECIMAL(15,2) NOT NULL DEFAULT 0,
  cleared_balance    DECIMAL(15,2) NOT NULL DEFAULT 0,
  difference         DECIMAL(15,2) NOT NULL DEFAULT 0,
  service_charge_txn_id BIGINT UNSIGNED NULL,
  interest_txn_id    BIGINT UNSIGNED NULL,
  service_charge     DECIMAL(15,2) NOT NULL DEFAULT 0,
  service_date       DATE         NULL,
  service_account_id INT UNSIGNED NULL,
  interest_earned    DECIMAL(15,2) NOT NULL DEFAULT 0,
  interest_date      DATE         NULL,
  interest_account_id INT UNSIGNED NULL,
  class_id           INT UNSIGNED NULL,
  status             ENUM('in_progress','completed') NOT NULL DEFAULT 'in_progress',
  created_by         INT UNSIGNED NULL,
  created_at         TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  completed_by       INT UNSIGNED NULL,
  completed_at       DATETIME     NULL,
  KEY ix_br_account (account_id, statement_date),
  CONSTRAINT fk_br_account FOREIGN KEY (account_id) REFERENCES accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Snapshot of the items cleared in each reconciliation (used by the reports)
DROP TABLE IF EXISTS reconciliation_items;
CREATE TABLE reconciliation_items (
  reconciliation_id INT UNSIGNED NOT NULL,
  txn_id            BIGINT UNSIGNED NOT NULL,
  amount            DECIMAL(15,2) NOT NULL,   -- + deposit / - payment
  cleared           TINYINT(1)   NOT NULL DEFAULT 1,
  PRIMARY KEY (reconciliation_id, txn_id),
  CONSTRAINT fk_ri_rec FOREIGN KEY (reconciliation_id) REFERENCES bank_reconciliations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cleared transactions changed after reconciliation
DROP TABLE IF EXISTS reconciliation_discrepancies;
CREATE TABLE reconciliation_discrepancies (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  reconciliation_id INT UNSIGNED NULL,
  account_id        INT UNSIGNED NOT NULL,
  txn_id            BIGINT UNSIGNED NOT NULL,
  txn_ref           VARCHAR(80)  NULL,
  change_type       VARCHAR(20)  NOT NULL,   -- amount changed, voided, deleted, uncleared
  cleared_amount    DECIMAL(15,2) NOT NULL DEFAULT 0,
  new_amount        DECIMAL(15,2) NOT NULL DEFAULT 0,
  changed_by        INT UNSIGNED NULL,
  changed_at        TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_rd_account (account_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
--  SECURITY - site and terminal assignments
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS role_sites;
CREATE TABLE role_sites (
  role_id INT UNSIGNED NOT NULL,
  site_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (role_id, site_id),
  CONSTRAINT fk_rs_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE,
  CONSTRAINT fk_rs_site FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS user_sites;
CREATE TABLE user_sites (
  user_id INT UNSIGNED NOT NULL,
  site_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (user_id, site_id),
  CONSTRAINT fk_us_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_us_site FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS user_terminals;
CREATE TABLE user_terminals (
  user_id     INT UNSIGNED NOT NULL,
  terminal_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (user_id, terminal_id),
  CONSTRAINT fk_ut_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_ut_term FOREIGN KEY (terminal_id) REFERENCES pos_terminals(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------
--  Memorized transactions, budgets and forecasts, report layouts,
--  CSV imports and database backups
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS memorized_txns;
CREATE TABLE memorized_txns (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name           VARCHAR(120) NOT NULL,
  group_name     VARCHAR(60)  NULL,
  txn_type       VARCHAR(30)  NOT NULL,
  entity_label   VARCHAR(160) NULL,               -- customer / supplier / payee, for the list
  amount         DECIMAL(15,2) NOT NULL DEFAULT 0,
  payload        LONGTEXT     NOT NULL,           -- the header and the lines of the saved transaction
  how            VARCHAR(20)  NOT NULL DEFAULT 'remind',   -- remind, auto, none (list only)
  frequency      VARCHAR(10)  NOT NULL DEFAULT 'monthly',  -- daily, weekly, months, quarterly, yearly
  every_n        INT          NOT NULL DEFAULT 1,
  next_date      DATE         NULL,
  days_in_advance INT         NOT NULL DEFAULT 5,
  remaining      INT          NULL,               -- how many are left to enter (NULL = no limit)
  end_date       DATE         NULL,
  last_entered   DATE         NULL,
  entered_count  INT          NOT NULL DEFAULT 0,
  is_active      TINYINT(1)   NOT NULL DEFAULT 1,
  notes          VARCHAR(255) NULL,
  created_by     INT UNSIGNED NULL,
  created_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME     NULL,
  KEY ix_mt_due (is_active, next_date),
  KEY ix_mt_type (txn_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS budgets;
CREATE TABLE budgets (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(120) NOT NULL,
  kind          VARCHAR(10)  NOT NULL DEFAULT 'pl',   -- pl = income statement, bs = balance sheet, forecast = sales forecast
  fiscal_year   SMALLINT     NOT NULL,
  start_month   TINYINT      NOT NULL DEFAULT 1,      -- the month the fiscal year starts in
  class_id      INT UNSIGNED NULL,
  customer_id   INT UNSIGNED NULL,                    -- forecast for one customer (NULL = all customers)
  notes         VARCHAR(255) NULL,
  is_active     TINYINT(1)   NOT NULL DEFAULT 1,
  created_by    INT UNSIGNED NULL,
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME     NULL,
  UNIQUE KEY uq_budget (kind, fiscal_year, name),
  KEY ix_budget_class (class_id),
  KEY ix_budget_customer (customer_id),
  CONSTRAINT fk_budget_class    FOREIGN KEY (class_id) REFERENCES classes(id),
  CONSTRAINT fk_budget_customer FOREIGN KEY (customer_id) REFERENCES customers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS budget_lines;
CREATE TABLE budget_lines (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  budget_id    INT UNSIGNED NOT NULL,
  account_id   INT UNSIGNED NOT NULL,
  customer_id  INT UNSIGNED NULL,                 -- forecasts: the customer the amounts belong to
  period_month TINYINT      NOT NULL,             -- 1..12, counted from the start of the fiscal year
  amount       DECIMAL(15,2) NOT NULL DEFAULT 0,
  UNIQUE KEY uq_budget_line (budget_id, account_id, customer_id, period_month),
  KEY ix_bl_account (account_id),
  CONSTRAINT fk_bl_budget   FOREIGN KEY (budget_id) REFERENCES budgets(id) ON DELETE CASCADE,
  CONSTRAINT fk_bl_account  FOREIGN KEY (account_id) REFERENCES accounts(id),
  CONSTRAINT fk_bl_customer FOREIGN KEY (customer_id) REFERENCES customers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS report_layouts;
CREATE TABLE report_layouts (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  report_key   VARCHAR(60)  NOT NULL,
  name         VARCHAR(120) NOT NULL,
  title        VARCHAR(160) NULL,                 -- a heading of your own for the print-out
  columns      TEXT         NULL,                 -- key:Heading, one per line, in the order they print; a leading - means hidden
  options      TEXT         NULL,                 -- name=value, one per line: negatives, zeros, decimals, density and the rest
  is_shared    TINYINT(1)   NOT NULL DEFAULT 0,
  is_default   TINYINT(1)   NOT NULL DEFAULT 0,
  created_by   INT UNSIGNED NULL,
  created_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME     NULL,
  KEY ix_rl_report (report_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS import_batches;
CREATE TABLE import_batches (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  import_type   VARCHAR(40)  NOT NULL,
  file_name     VARCHAR(190) NULL,
  rows_total    INT          NOT NULL DEFAULT 0,
  rows_ok       INT          NOT NULL DEFAULT 0,
  rows_failed   INT          NOT NULL DEFAULT 0,
  created_ids   LONGTEXT     NULL,                -- what the import created, so it can be traced
  messages      LONGTEXT     NULL,
  created_by    INT UNSIGNED NULL,
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_ib_type (import_type, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS backup_log;
CREATE TABLE backup_log (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  action       VARCHAR(10)  NOT NULL,             -- backup, restore
  file_name    VARCHAR(190) NOT NULL,
  file_size    BIGINT UNSIGNED NOT NULL DEFAULT 0,
  tables_count INT          NOT NULL DEFAULT 0,
  rows_count   INT          NOT NULL DEFAULT 0,
  note         VARCHAR(255) NULL,
  created_by   INT UNSIGNED NULL,
  created_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_bl_action (action, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
--  2. TABLES: multi-business (courts, carwash, coffee shop, billing, customers, staff, stock)
-- ---------------------------------------------------------------------
-- =====================================================================
--  G-SMaRT Multi-Business System - operations tables
--  Pickleball courts, Carwash, Coffee Shop, shared billing, cashier
--  sessions, customers, employees, stock and procurement.
--
--  MySQL 5.5.3+ / 5.6 / 5.7 / 8.x and MariaDB 5.5+. Same rules as
--  schema.sql: InnoDB, DECIMAL money, one TIMESTAMP DEFAULT
--  CURRENT_TIMESTAMP per table, indexed text within 767 bytes.
--
--  Money and stock reach the books only through the accounting engine
--  (app/Txn.php): every invoice, payment, refund and stock movement made
--  here is an ordinary accounting transaction, linked by txn_id.
-- =====================================================================


-- ---------------------------------------------------------------------
--  CORE: businesses, branches, who may work where
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS mb_businesses;
CREATE TABLE mb_businesses (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code          VARCHAR(4)   NOT NULL,                 -- pb, cw, cf
  name          VARCHAR(80)  NOT NULL,
  class_id      INT UNSIGNED NULL,                     -- accounting class: the business's own P&L
  site_id       INT UNSIGNED NULL,                     -- stock location its materials are used from
  service_item_id INT UNSIGNED NULL,                   -- accounting item carried on its invoice lines
  income_account_id INT UNSIGNED NULL,                 -- default income account
  cost_account_id   INT UNSIGNED NULL,                 -- materials / ingredients used (cost of sales)
  is_enabled    TINYINT(1)   NOT NULL DEFAULT 1,       -- switched off: pages stay readable, no new work
  online_enabled TINYINT(1)  NOT NULL DEFAULT 1,       -- offered on the public booking / ordering pages
  receipt_header VARCHAR(255) NULL,
  sort_order    INT          NOT NULL DEFAULT 0,
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME     NULL,
  UNIQUE KEY uq_mb_businesses_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS mb_branches;
CREATE TABLE mb_branches (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code        VARCHAR(12)  NOT NULL,
  name        VARCHAR(80)  NOT NULL,
  address     VARCHAR(255) NULL,
  phone       VARCHAR(40)  NULL,
  open_time   TIME         NOT NULL DEFAULT '06:00:00',
  close_time  TIME         NOT NULL DEFAULT '22:00:00',
  businesses  VARCHAR(20)  NOT NULL DEFAULT 'pb,cw,cf', -- which businesses run here
  tin         VARCHAR(30)  NULL,
  is_active   TINYINT(1)   NOT NULL DEFAULT 1,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_mb_branches_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- a user limited to some businesses / branches (no row = every business the user's pages allow)
DROP TABLE IF EXISTS mb_user_scopes;
CREATE TABLE mb_user_scopes (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id     INT UNSIGNED NOT NULL,
  business    VARCHAR(4)   NOT NULL,
  branch_id   INT UNSIGNED NULL,
  created_by  INT UNSIGNED NULL,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_mb_scope (user_id, business, branch_id),
  KEY ix_mb_scope_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- stock locations (accounting sites) belonging to a business
DROP TABLE IF EXISTS mb_stock_locations;
CREATE TABLE mb_stock_locations (
  site_id     INT UNSIGNED NOT NULL PRIMARY KEY,
  business    VARCHAR(4)   NULL,                       -- NULL = central storeroom
  branch_id   INT UNSIGNED NULL,
  purpose     VARCHAR(20)  NOT NULL DEFAULT 'consumption'  -- consumption, storeroom, damaged
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- materials, ingredients and packaging (accounting items) used by a business
DROP TABLE IF EXISTS mb_item_profiles;
CREATE TABLE mb_item_profiles (
  item_id       INT UNSIGNED NOT NULL PRIMARY KEY,
  business      VARCHAR(4)   NULL,
  kind          VARCHAR(12)  NOT NULL DEFAULT 'consumable', -- consumable, ingredient, packaging
  min_stock     DECIMAL(15,4) NOT NULL DEFAULT 0,
  allow_negative TINYINT(1)  NOT NULL DEFAULT 0,
  updated_at    DATETIME     NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- every automatic accounting posting made from operations, once per source and purpose (idempotency guard)
DROP TABLE IF EXISTS mb_postings;
CREATE TABLE mb_postings (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  source_type VARCHAR(20)  NOT NULL,                   -- cw_job, cf_order_item, cf_order, session, wastage, ...
  source_id   BIGINT UNSIGNED NOT NULL,
  purpose     VARCHAR(20)  NOT NULL,                   -- materials, recipe, over_short, wastage
  txn_id      BIGINT UNSIGNED NULL,
  amount      DECIMAL(15,2) NOT NULL DEFAULT 0,
  created_by  INT UNSIGNED NULL,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_mb_postings (source_type, source_id, purpose),
  KEY ix_mb_postings_txn (txn_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- a request that must be carried out at most once (double clicks, refreshes, retried callbacks)
DROP TABLE IF EXISTS mb_idempotency;
CREATE TABLE mb_idempotency (
  idem_key    VARCHAR(64)  NOT NULL PRIMARY KEY,
  scope       VARCHAR(30)  NOT NULL,
  result_ref  VARCHAR(60)  NULL,
  user_id     INT UNSIGNED NULL,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS mb_notifications;
CREATE TABLE mb_notifications (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  business    VARCHAR(4)   NULL,
  event       VARCHAR(30)  NOT NULL,                   -- booking_new, job_ready, order_new, low_stock, approval, ...
  title       VARCHAR(160) NOT NULL,
  body        VARCHAR(255) NULL,
  link_page   VARCHAR(60)  NULL,
  link_params VARCHAR(160) NULL,
  for_user_id INT UNSIGNED NULL,                       -- one person
  for_page    VARCHAR(60)  NULL,                       -- everyone who can open this page
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_mb_notif_created (created_at),
  KEY ix_mb_notif_user (for_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS mb_notification_reads;
CREATE TABLE mb_notification_reads (
  notification_id BIGINT UNSIGNED NOT NULL,
  user_id         INT UNSIGNED NOT NULL,
  read_at         TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (notification_id, user_id),
  KEY ix_mb_nread_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
--  CUSTOMERS (the accounting customer is the one profile; this adds the rest)
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS mb_customer_profiles;
CREATE TABLE mb_customer_profiles (
  customer_id     INT UNSIGNED NOT NULL PRIMARY KEY,
  classification  VARCHAR(20)  NOT NULL DEFAULT 'regular',  -- regular, member, fleet, corporate, walk_in
  birthday        DATE         NULL,
  preferences     VARCHAR(255) NULL,
  is_walk_in      TINYINT(1)   NOT NULL DEFAULT 0,
  loyalty_points  DECIMAL(12,2) NOT NULL DEFAULT 0,
  merged_into_id  INT UNSIGNED NULL,                    -- a duplicate merged into another profile
  consent_marketing TINYINT(1) NOT NULL DEFAULT 0,
  created_at      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME     NULL,
  KEY ix_mb_cp_class (classification)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS mb_customer_addresses;
CREATE TABLE mb_customer_addresses (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  customer_id INT UNSIGNED NOT NULL,
  label       VARCHAR(40)  NOT NULL DEFAULT 'Home',
  address     VARCHAR(255) NOT NULL,
  landmark    VARCHAR(160) NULL,
  zone_id     INT UNSIGNED NULL,
  is_default  TINYINT(1)   NOT NULL DEFAULT 0,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_mb_ca_customer (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- notes, feedback and complaints, by business
DROP TABLE IF EXISTS mb_feedback;
CREATE TABLE mb_feedback (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  customer_id  INT UNSIGNED NULL,
  business     VARCHAR(4)   NULL,
  kind         VARCHAR(12)  NOT NULL DEFAULT 'note',   -- note, feedback, complaint
  rating       TINYINT      NULL,
  subject      VARCHAR(160) NOT NULL,
  details      TEXT         NULL,
  source_type  VARCHAR(20)  NULL,
  source_id    BIGINT UNSIGNED NULL,
  status       VARCHAR(12)  NOT NULL DEFAULT 'open',   -- open, resolved
  resolution   VARCHAR(255) NULL,
  resolved_by  INT UNSIGNED NULL,
  resolved_at  DATETIME     NULL,
  created_by   INT UNSIGNED NULL,
  created_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_mb_fb_customer (customer_id),
  KEY ix_mb_fb_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS mb_loyalty_ledger;
CREATE TABLE mb_loyalty_ledger (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  customer_id INT UNSIGNED NOT NULL,
  business    VARCHAR(4)   NULL,
  points      DECIMAL(12,2) NOT NULL,                  -- + earned, - redeemed / expired
  reason      VARCHAR(30)  NOT NULL,                   -- earn, redeem, birthday, adjust, reverse
  source_type VARCHAR(20)  NULL,
  source_id   BIGINT UNSIGNED NULL,
  created_by  INT UNSIGNED NULL,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_mb_loyalty_src (customer_id, reason, source_type, source_id),
  KEY ix_mb_loyalty_customer (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- log-ins of customers on the public pages (book courts, order coffee, see history)
DROP TABLE IF EXISTS mb_customer_accounts;
CREATE TABLE mb_customer_accounts (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  customer_id    INT UNSIGNED NOT NULL,
  email          VARCHAR(120) NOT NULL,
  password_hash  VARCHAR(255) NOT NULL,
  status         VARCHAR(10)  NOT NULL DEFAULT 'active',
  failed_attempts INT         NOT NULL DEFAULT 0,
  locked_until   DATETIME     NULL,
  reset_hash     VARCHAR(64)  NULL,
  reset_expires  DATETIME     NULL,
  last_login_at  DATETIME     NULL,
  created_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_mb_ca_email (email),
  UNIQUE KEY uq_mb_ca_customer (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
--  EMPLOYEES
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS mb_employees;
CREATE TABLE mb_employees (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  employee_no   VARCHAR(20)  NOT NULL,
  full_name     VARCHAR(120) NOT NULL,
  position      VARCHAR(60)  NOT NULL,
  phone         VARCHAR(40)  NULL,
  email         VARCHAR(120) NULL,
  status        VARCHAR(12)  NOT NULL DEFAULT 'active',   -- active, on_leave, resigned
  employment    VARCHAR(12)  NOT NULL DEFAULT 'regular',  -- regular, probationary, contractual, part_time
  hired_on      DATE         NULL,
  user_id       INT UNSIGNED NULL,                        -- linked log-in
  other_name_id INT UNSIGNED NULL,                        -- accounting "Employees & Other Names"
  is_rider      TINYINT(1)   NOT NULL DEFAULT 0,
  commission_pct DECIMAL(6,2) NOT NULL DEFAULT 0,          -- optional commission on the jobs they work
  notes         VARCHAR(255) NULL,
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME     NULL,
  UNIQUE KEY uq_mb_emp_no (employee_no),
  KEY ix_mb_emp_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS mb_employee_assignments;
CREATE TABLE mb_employee_assignments (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  employee_id INT UNSIGNED NOT NULL,
  business    VARCHAR(4)   NOT NULL,
  branch_id   INT UNSIGNED NULL,
  UNIQUE KEY uq_mb_ea (employee_id, business, branch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS mb_shifts;
CREATE TABLE mb_shifts (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  employee_id INT UNSIGNED NOT NULL,
  business    VARCHAR(4)   NOT NULL,
  branch_id   INT UNSIGNED NULL,
  shift_date  DATE         NOT NULL,
  start_time  TIME         NOT NULL,
  end_time    TIME         NOT NULL,
  role_note   VARCHAR(60)  NULL,
  created_by  INT UNSIGNED NULL,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_mb_shift_date (shift_date),
  KEY ix_mb_shift_emp (employee_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS mb_time_logs;
CREATE TABLE mb_time_logs (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  employee_id INT UNSIGNED NOT NULL,
  business    VARCHAR(4)   NULL,
  time_in     DATETIME     NOT NULL,
  time_out    DATETIME     NULL,
  source      VARCHAR(10)  NOT NULL DEFAULT 'self',    -- self, manager
  note        VARCHAR(160) NULL,
  created_by  INT UNSIGNED NULL,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_mb_tl_emp (employee_id, time_in)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
--  BILLING: invoices (accounting invoices), collections, refunds, drawers
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS bl_invoices;
CREATE TABLE bl_invoices (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  txn_id        BIGINT UNSIGNED NULL,                    -- the accounting invoice
  invoice_no    VARCHAR(30)  NULL,
  business      VARCHAR(4)   NOT NULL,
  branch_id     INT UNSIGNED NULL,
  customer_id   INT UNSIGNED NOT NULL,
  source_type   VARCHAR(20)  NOT NULL,                   -- pb_reservation, pb_rental, pb_membership, cw_job, cf_order
  source_id     BIGINT UNSIGNED NOT NULL,
  source_ref    VARCHAR(30)  NULL,
  visit_id      BIGINT UNSIGNED NULL,                    -- links the invoices of one visit (court + coffee, wash + coffee)
  invoice_date  DATE         NOT NULL,
  due_date      DATE         NULL,
  gross         DECIMAL(15,2) NOT NULL DEFAULT 0,        -- before discounts
  discount      DECIMAL(15,2) NOT NULL DEFAULT 0,
  tax           DECIMAL(15,2) NOT NULL DEFAULT 0,
  total         DECIMAL(15,2) NOT NULL DEFAULT 0,
  paid          DECIMAL(15,2) NOT NULL DEFAULT 0,
  balance       DECIMAL(15,2) NOT NULL DEFAULT 0,
  status        VARCHAR(10)  NOT NULL DEFAULT 'open',    -- open, partial, paid, void
  deposit_required DECIMAL(15,2) NOT NULL DEFAULT 0,
  is_refundable_deposit TINYINT(1) NOT NULL DEFAULT 1,
  sig           VARCHAR(40)  NULL,                       -- fingerprint of the lines last posted (unchanged = not posted again)
  created_by    INT UNSIGNED NULL,
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME     NULL,
  UNIQUE KEY uq_bl_inv_source (source_type, source_id),
  KEY ix_bl_inv_customer (customer_id, status),
  KEY ix_bl_inv_business (business, invoice_date),
  KEY ix_bl_inv_visit (visit_id),
  KEY ix_bl_inv_txn (txn_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- a visit: several businesses used by one customer on one occasion
DROP TABLE IF EXISTS bl_visits;
CREATE TABLE bl_visits (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  visit_no    VARCHAR(20)  NOT NULL,
  customer_id INT UNSIGNED NOT NULL,
  branch_id   INT UNSIGNED NULL,
  visit_date  DATE         NOT NULL,
  note        VARCHAR(160) NULL,
  created_by  INT UNSIGNED NULL,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_bl_visit_no (visit_no),
  KEY ix_bl_visit_customer (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- one collection: a customer settling one or more invoices, with one or more tenders
DROP TABLE IF EXISTS bl_receipts;
CREATE TABLE bl_receipts (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  receipt_no    VARCHAR(20)  NOT NULL,
  customer_id   INT UNSIGNED NOT NULL,
  branch_id     INT UNSIGNED NULL,
  session_id    INT UNSIGNED NULL,                       -- cashier drawer it went into
  channel       VARCHAR(10)  NOT NULL DEFAULT 'counter', -- counter, online, gateway, rider
  amount        DECIMAL(15,2) NOT NULL DEFAULT 0,        -- applied to invoices
  tendered      DECIMAL(15,2) NOT NULL DEFAULT 0,
  change_given  DECIMAL(15,2) NOT NULL DEFAULT 0,
  status        VARCHAR(12)  NOT NULL DEFAULT 'posted',  -- posted, pending, void
  idem_key      VARCHAR(64)  NULL,
  note          VARCHAR(255) NULL,
  void_reason   VARCHAR(255) NULL,
  voided_by     INT UNSIGNED NULL,
  voided_at     DATETIME     NULL,
  created_by    INT UNSIGNED NULL,
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_bl_receipt_no (receipt_no),
  UNIQUE KEY uq_bl_receipt_idem (idem_key),
  KEY ix_bl_receipt_customer (customer_id),
  KEY ix_bl_receipt_session (session_id),
  KEY ix_bl_receipt_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- each payment method used on a collection; a posted tender is one accounting Customer Payment
DROP TABLE IF EXISTS bl_tenders;
CREATE TABLE bl_tenders (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  receipt_id    BIGINT UNSIGNED NOT NULL,
  payment_method_id INT UNSIGNED NOT NULL,
  method_type   VARCHAR(15)  NOT NULL,
  amount        DECIMAL(15,2) NOT NULL,
  reference     VARCHAR(80)  NULL,                       -- e-wallet / bank reference, card approval
  status        VARCHAR(16)  NOT NULL DEFAULT 'posted',  -- initiated, pending_review, posted, rejected
  txn_id        BIGINT UNSIGNED NULL,                    -- accounting payment
  verified_by   INT UNSIGNED NULL,
  verified_at   DATETIME     NULL,
  reject_reason VARCHAR(255) NULL,
  proof_file    VARCHAR(120) NULL,
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_bl_tender_receipt (receipt_id),
  KEY ix_bl_tender_status (status),
  KEY ix_bl_tender_txn (txn_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS bl_allocations;
CREATE TABLE bl_allocations (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  tender_id   BIGINT UNSIGNED NOT NULL,
  invoice_id  BIGINT UNSIGNED NOT NULL,
  amount      DECIMAL(15,2) NOT NULL,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_bl_alloc_tender (tender_id),
  KEY ix_bl_alloc_invoice (invoice_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS bl_refunds;
CREATE TABLE bl_refunds (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  refund_no     VARCHAR(20)  NOT NULL,
  customer_id   INT UNSIGNED NOT NULL,
  tender_id     BIGINT UNSIGNED NULL,                    -- the payment refunded
  business      VARCHAR(4)   NULL,
  source_type   VARCHAR(20)  NULL,
  source_id     BIGINT UNSIGNED NULL,
  amount        DECIMAL(15,2) NOT NULL,
  method_type   VARCHAR(15)  NOT NULL DEFAULT 'cash',
  payment_method_id INT UNSIGNED NULL,
  reason        VARCHAR(255) NOT NULL,
  status        VARCHAR(12)  NOT NULL DEFAULT 'requested', -- requested, approved, paid, rejected
  session_id    INT UNSIGNED NULL,
  txn_id        BIGINT UNSIGNED NULL,                    -- accounting refund
  requested_by  INT UNSIGNED NULL,
  approved_by   INT UNSIGNED NULL,
  approved_at   DATETIME     NULL,
  paid_at       DATETIME     NULL,
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_bl_refund_no (refund_no),
  KEY ix_bl_refund_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- callbacks from a payment gateway, each kept once
DROP TABLE IF EXISTS bl_gateway_events;
CREATE TABLE bl_gateway_events (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  provider    VARCHAR(20)  NOT NULL,
  event_id    VARCHAR(100) NOT NULL,
  reference   VARCHAR(100) NULL,
  amount      DECIMAL(15,2) NULL,
  status      VARCHAR(20)  NOT NULL,
  signature_ok TINYINT(1)  NOT NULL DEFAULT 0,
  payload     TEXT         NULL,
  tender_id   BIGINT UNSIGNED NULL,
  result      VARCHAR(160) NULL,
  received_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_bl_gw_event (provider, event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS bl_sessions;
CREATE TABLE bl_sessions (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  session_no      VARCHAR(20)  NOT NULL,
  branch_id       INT UNSIGNED NULL,
  station         VARCHAR(40)  NOT NULL DEFAULT 'Front counter',
  cashier_id      INT UNSIGNED NOT NULL,
  opened_at       DATETIME     NOT NULL,
  opening_float   DECIMAL(15,2) NOT NULL DEFAULT 0,
  status          VARCHAR(10)  NOT NULL DEFAULT 'open',  -- open, closed, reviewed
  closed_at       DATETIME     NULL,
  expected_cash   DECIMAL(15,2) NULL,
  counted_cash    DECIMAL(15,2) NULL,
  over_short      DECIMAL(15,2) NULL,
  denominations   VARCHAR(255) NULL,
  close_note      VARCHAR(255) NULL,
  over_short_txn_id BIGINT UNSIGNED NULL,
  reviewed_by     INT UNSIGNED NULL,
  reviewed_at     DATETIME     NULL,
  review_note     VARCHAR(255) NULL,
  created_at      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_bl_session_no (session_no),
  KEY ix_bl_session_cashier (cashier_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS bl_cash_moves;
CREATE TABLE bl_cash_moves (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  session_id  INT UNSIGNED NOT NULL,
  direction   VARCHAR(4)   NOT NULL,                     -- in, out
  amount      DECIMAL(15,2) NOT NULL,
  reason      VARCHAR(160) NOT NULL,
  created_by  INT UNSIGNED NULL,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_bl_cm_session (session_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
--  PICKLEBALL
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS pb_courts;
CREATE TABLE pb_courts (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code          VARCHAR(12)  NOT NULL,
  name          VARCHAR(60)  NOT NULL,
  branch_id     INT UNSIGNED NULL,
  location      VARCHAR(80)  NULL,
  setting       VARCHAR(8)   NOT NULL DEFAULT 'indoor',  -- indoor, outdoor
  surface       VARCHAR(40)  NULL,
  capacity      TINYINT      NOT NULL DEFAULT 4,
  facilities    VARCHAR(255) NULL,
  description   VARCHAR(255) NULL,
  photo         VARCHAR(120) NULL,
  status        VARCHAR(12)  NOT NULL DEFAULT 'active',  -- active, maintenance, inactive
  floor_state   VARCHAR(12)  NOT NULL DEFAULT 'ready',   -- ready, cleaning (turnover between games)
  floor_state_at DATETIME    NULL,
  sort_order    INT          NOT NULL DEFAULT 0,
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME     NULL,
  UNIQUE KEY uq_pb_court_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- hourly rates: a court (or every court, court_id NULL), days of week, a time band, an effective date
DROP TABLE IF EXISTS pb_court_rates;
CREATE TABLE pb_court_rates (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  court_id     INT UNSIGNED NULL,
  name         VARCHAR(40)  NOT NULL,                    -- Off-peak, Peak, Weekend, Holiday
  days         VARCHAR(20)  NOT NULL DEFAULT '1,2,3,4,5,6,7', -- ISO days 1 = Mon
  start_time   TIME         NOT NULL DEFAULT '00:00:00',
  end_time     TIME         NOT NULL DEFAULT '23:59:59',
  hourly_rate  DECIMAL(12,2) NOT NULL,
  member_rate  DECIMAL(12,2) NULL,
  is_holiday   TINYINT(1)   NOT NULL DEFAULT 0,
  priority     INT          NOT NULL DEFAULT 0,
  effective_from DATE       NULL,
  effective_to   DATE       NULL,
  is_active    TINYINT(1)   NOT NULL DEFAULT 1,
  created_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_pb_rate_court (court_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS pb_holidays;
CREATE TABLE pb_holidays (
  holiday_date DATE NOT NULL PRIMARY KEY,
  name         VARCHAR(80) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- closures, maintenance blocks and special schedules
DROP TABLE IF EXISTS pb_court_closures;
CREATE TABLE pb_court_closures (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  court_id    INT UNSIGNED NULL,                         -- NULL = every court
  kind        VARCHAR(12)  NOT NULL DEFAULT 'closure',   -- closure, maintenance, event
  starts_at   DATETIME     NOT NULL,
  ends_at     DATETIME     NOT NULL,
  reason      VARCHAR(160) NOT NULL,
  created_by  INT UNSIGNED NULL,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_pb_closure_time (starts_at, ends_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS pb_reservations;
CREATE TABLE pb_reservations (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  ref_no        VARCHAR(20)  NOT NULL,
  court_id      INT UNSIGNED NOT NULL,
  branch_id     INT UNSIGNED NULL,
  customer_id   INT UNSIGNED NOT NULL,
  channel       VARCHAR(10)  NOT NULL DEFAULT 'walk_in', -- online, walk_in, staff, phone
  kind          VARCHAR(12)  NOT NULL DEFAULT 'regular', -- regular, tournament, private_event, coaching
  starts_at     DATETIME     NOT NULL,
  ends_at       DATETIME     NOT NULL,
  players       TINYINT      NOT NULL DEFAULT 4,
  status        VARCHAR(16)  NOT NULL DEFAULT 'pending_payment',
  -- pending_payment, held, confirmed, checked_in, in_progress, completed, cancelled, expired, no_show
  hold_expires_at DATETIME   NULL,
  rate_name     VARCHAR(60)  NULL,                       -- the rate(s) applied, as booked
  court_amount  DECIMAL(12,2) NOT NULL DEFAULT 0,        -- price as booked (kept when rates change)
  addons_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  discount      DECIMAL(12,2) NOT NULL DEFAULT 0,
  discount_note VARCHAR(80)  NULL,
  fees_amount   DECIMAL(12,2) NOT NULL DEFAULT 0,        -- overtime, extra players, cancellation
  total         DECIMAL(12,2) NOT NULL DEFAULT 0,
  deposit_required DECIMAL(12,2) NOT NULL DEFAULT 0,
  membership_id INT UNSIGNED NULL,
  visit_id      BIGINT UNSIGNED NULL,
  recurring_group VARCHAR(20) NULL,                      -- the series a recurring booking belongs to
  checked_in_at  DATETIME    NULL,
  checked_out_at DATETIME    NULL,
  overtime_minutes INT       NOT NULL DEFAULT 0,
  cancel_reason VARCHAR(255) NULL,
  cancelled_at  DATETIME     NULL,
  cancelled_by  INT UNSIGNED NULL,
  notes         VARCHAR(255) NULL,
  created_by    INT UNSIGNED NULL,
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME     NULL,
  UNIQUE KEY uq_pb_res_ref (ref_no),
  KEY ix_pb_res_court_time (court_id, starts_at, ends_at),
  KEY ix_pb_res_status (status),
  KEY ix_pb_res_customer (customer_id),
  KEY ix_pb_res_hold (hold_expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- the slots a live booking holds: the unique key makes a double booking impossible, even at the same instant
DROP TABLE IF EXISTS pb_court_slots;
CREATE TABLE pb_court_slots (
  court_id       INT UNSIGNED NOT NULL,
  slot_at        DATETIME     NOT NULL,
  reservation_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (court_id, slot_at),
  KEY ix_pb_slot_res (reservation_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS pb_reservation_players;
CREATE TABLE pb_reservation_players (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  reservation_id BIGINT UNSIGNED NOT NULL,
  name           VARCHAR(80)  NOT NULL,
  customer_id    INT UNSIGNED NULL,
  is_member      TINYINT(1)   NOT NULL DEFAULT 0,
  KEY ix_pb_rp_res (reservation_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- add-ons on a booking: coaching, extra players, overtime, extension, cancellation fee, equipment
DROP TABLE IF EXISTS pb_reservation_charges;
CREATE TABLE pb_reservation_charges (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  reservation_id BIGINT UNSIGNED NOT NULL,
  kind           VARCHAR(16)  NOT NULL,                  -- coaching, extra_player, overtime, extension, cancel_fee, no_show_fee, equipment, other
  description    VARCHAR(120) NOT NULL,
  qty            DECIMAL(10,2) NOT NULL DEFAULT 1,
  unit_price     DECIMAL(12,2) NOT NULL DEFAULT 0,
  amount         DECIMAL(12,2) NOT NULL DEFAULT 0,
  is_void        TINYINT(1)   NOT NULL DEFAULT 0,
  created_by     INT UNSIGNED NULL,
  created_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_pb_rc_res (reservation_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- every change of a booking's status, and of a court's floor state
DROP TABLE IF EXISTS pb_status_log;
CREATE TABLE pb_status_log (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  court_id       INT UNSIGNED NULL,
  reservation_id BIGINT UNSIGNED NULL,
  old_status     VARCHAR(16)  NULL,
  new_status     VARCHAR(16)  NOT NULL,
  note           VARCHAR(160) NULL,
  user_id        INT UNSIGNED NULL,
  created_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_pb_sl_res (reservation_id),
  KEY ix_pb_sl_court (court_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS pb_equipment;
CREATE TABLE pb_equipment (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code         VARCHAR(20)  NOT NULL,
  name         VARCHAR(80)  NOT NULL,
  branch_id    INT UNSIGNED NULL,
  qty_total    INT          NOT NULL DEFAULT 0,
  qty_out      INT          NOT NULL DEFAULT 0,
  qty_damaged  INT          NOT NULL DEFAULT 0,
  rental_fee   DECIMAL(10,2) NOT NULL DEFAULT 0,         -- per booking
  replacement_fee DECIMAL(10,2) NOT NULL DEFAULT 0,      -- charged when lost
  is_active    TINYINT(1)   NOT NULL DEFAULT 1,
  created_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_pb_equip_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS pb_equipment_rentals;
CREATE TABLE pb_equipment_rentals (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  rental_no      VARCHAR(20)  NOT NULL,
  reservation_id BIGINT UNSIGNED NULL,
  customer_id    INT UNSIGNED NOT NULL,
  equipment_id   INT UNSIGNED NOT NULL,
  qty            INT          NOT NULL DEFAULT 1,
  fee            DECIMAL(10,2) NOT NULL DEFAULT 0,
  status         VARCHAR(10)  NOT NULL DEFAULT 'out',    -- out, returned, damaged, lost
  qty_returned   INT          NOT NULL DEFAULT 0,
  damage_fee     DECIMAL(10,2) NOT NULL DEFAULT 0,
  out_at         DATETIME     NOT NULL,
  returned_at    DATETIME     NULL,
  note           VARCHAR(160) NULL,
  created_by     INT UNSIGNED NULL,
  created_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_pb_rental_no (rental_no),
  KEY ix_pb_rental_res (reservation_id),
  KEY ix_pb_rental_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS pb_equipment_moves;
CREATE TABLE pb_equipment_moves (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  equipment_id INT UNSIGNED NOT NULL,
  move         VARCHAR(12)  NOT NULL,                    -- purchase, out, return, damaged, lost, repaired, adjust
  qty          INT          NOT NULL,
  rental_id    BIGINT UNSIGNED NULL,
  note         VARCHAR(160) NULL,
  user_id      INT UNSIGNED NULL,
  created_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_pb_em_equip (equipment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS pb_membership_plans;
CREATE TABLE pb_membership_plans (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code          VARCHAR(20)  NOT NULL,
  name          VARCHAR(80)  NOT NULL,
  period        VARCHAR(8)   NOT NULL DEFAULT 'monthly', -- monthly, annual
  price         DECIMAL(12,2) NOT NULL,
  included_hours DECIMAL(8,2) NOT NULL DEFAULT 0,        -- court hours included per period
  discount_pct  DECIMAL(6,2) NOT NULL DEFAULT 0,         -- off court time beyond the included hours
  coffee_discount_pct DECIMAL(6,2) NOT NULL DEFAULT 0,   -- member perk at the coffee shop
  advance_days  INT          NOT NULL DEFAULT 14,        -- members may book further ahead
  is_active     TINYINT(1)   NOT NULL DEFAULT 1,
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_pb_plan_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS pb_memberships;
CREATE TABLE pb_memberships (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  member_no     VARCHAR(20)  NOT NULL,
  customer_id   INT UNSIGNED NOT NULL,
  plan_id       INT UNSIGNED NOT NULL,
  starts_on     DATE         NOT NULL,
  ends_on       DATE         NOT NULL,
  price         DECIMAL(12,2) NOT NULL,                  -- as sold
  hours_included DECIMAL(8,2) NOT NULL DEFAULT 0,
  hours_used    DECIMAL(8,2) NOT NULL DEFAULT 0,
  status        VARCHAR(10)  NOT NULL DEFAULT 'active',  -- active, expired, cancelled
  renewed_from_id INT UNSIGNED NULL,
  created_by    INT UNSIGNED NULL,
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_pb_member_no (member_no),
  KEY ix_pb_member_customer (customer_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS pb_membership_usage;
CREATE TABLE pb_membership_usage (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  membership_id  INT UNSIGNED NOT NULL,
  reservation_id BIGINT UNSIGNED NOT NULL,
  hours          DECIMAL(8,2) NOT NULL,
  created_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_pb_mu_res (reservation_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
--  CARWASH
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS cw_vehicle_classes;
CREATE TABLE cw_vehicle_classes (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code        VARCHAR(12)  NOT NULL,
  name        VARCHAR(40)  NOT NULL,
  sort_order  INT          NOT NULL DEFAULT 0,
  is_active   TINYINT(1)   NOT NULL DEFAULT 1,
  UNIQUE KEY uq_cw_vc_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS cw_bays;
CREATE TABLE cw_bays (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code          VARCHAR(12)  NOT NULL,
  name          VARCHAR(60)  NOT NULL,
  branch_id     INT UNSIGNED NULL,
  bay_type      VARCHAR(12)  NOT NULL DEFAULT 'wash',    -- wash, detailing, dry
  vehicle_classes VARCHAR(80) NULL,                      -- class ids it takes ("" = all)
  equipment     VARCHAR(255) NULL,
  status        VARCHAR(12)  NOT NULL DEFAULT 'available', -- available, cleaning, maintenance, inactive
  current_job_id BIGINT UNSIGNED NULL,
  status_at     DATETIME     NULL,
  sort_order    INT          NOT NULL DEFAULT 0,
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_cw_bay_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS cw_services;
CREATE TABLE cw_services (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code          VARCHAR(20)  NOT NULL,
  name          VARCHAR(80)  NOT NULL,
  category      VARCHAR(20)  NOT NULL DEFAULT 'wash',    -- wash, detailing, add_on, package
  description   VARCHAR(255) NULL,
  est_minutes   INT          NOT NULL DEFAULT 30,
  attendants    TINYINT      NOT NULL DEFAULT 1,
  is_package    TINYINT(1)   NOT NULL DEFAULT 0,
  package_items VARCHAR(120) NULL,                       -- service ids a package includes
  is_addon      TINYINT(1)   NOT NULL DEFAULT 0,
  is_active     TINYINT(1)   NOT NULL DEFAULT 1,
  sort_order    INT          NOT NULL DEFAULT 0,
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME     NULL,
  UNIQUE KEY uq_cw_service_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS cw_service_prices;
CREATE TABLE cw_service_prices (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  service_id    INT UNSIGNED NOT NULL,
  vehicle_class_id INT UNSIGNED NOT NULL,
  price         DECIMAL(12,2) NOT NULL,
  est_minutes   INT          NULL,
  UNIQUE KEY uq_cw_price (service_id, vehicle_class_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- standard materials of a service (per vehicle class, or for every class)
DROP TABLE IF EXISTS cw_service_materials;
CREATE TABLE cw_service_materials (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  service_id    INT UNSIGNED NOT NULL,
  vehicle_class_id INT UNSIGNED NULL,
  item_id       INT UNSIGNED NOT NULL,
  qty           DECIMAL(15,4) NOT NULL,                  -- in the unit below
  uom_id        INT UNSIGNED NULL,
  qty_base      DECIMAL(15,6) NOT NULL,                  -- in the item's base unit
  KEY ix_cw_sm_service (service_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS cw_vehicles;
CREATE TABLE cw_vehicles (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  customer_id   INT UNSIGNED NULL,
  plate_no      VARCHAR(16)  NOT NULL,
  vehicle_class_id INT UNSIGNED NOT NULL,
  brand         VARCHAR(40)  NULL,
  model         VARCHAR(40)  NULL,
  color         VARCHAR(30)  NULL,
  year          SMALLINT     NULL,
  preferences   VARCHAR(160) NULL,
  photo         VARCHAR(120) NULL,
  is_active     TINYINT(1)   NOT NULL DEFAULT 1,
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_cw_plate (plate_no),
  KEY ix_cw_vehicle_customer (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- approved fleet / corporate accounts that wash on credit
DROP TABLE IF EXISTS cw_fleet_accounts;
CREATE TABLE cw_fleet_accounts (
  customer_id    INT UNSIGNED NOT NULL PRIMARY KEY,
  credit_limit   DECIMAL(15,2) NOT NULL DEFAULT 0,
  billing_cycle  VARCHAR(10)  NOT NULL DEFAULT 'monthly', -- weekly, semi_monthly, monthly
  contact_person VARCHAR(80)  NULL,
  status         VARCHAR(10)  NOT NULL DEFAULT 'active', -- active, on_hold
  approved_by    INT UNSIGNED NULL,
  approved_at    DATETIME     NULL,
  created_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS cw_jobs;
CREATE TABLE cw_jobs (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  job_no        VARCHAR(20)  NOT NULL,
  queue_no      VARCHAR(8)   NOT NULL,
  branch_id     INT UNSIGNED NULL,
  customer_id   INT UNSIGNED NOT NULL,
  vehicle_id    INT UNSIGNED NOT NULL,
  vehicle_class_id INT UNSIGNED NOT NULL,
  plate_no      VARCHAR(16)  NOT NULL,
  channel       VARCHAR(10)  NOT NULL DEFAULT 'walk_in', -- walk_in, appointment, fleet
  appointment_at DATETIME    NULL,
  priority      TINYINT      NOT NULL DEFAULT 0,
  status        VARCHAR(14)  NOT NULL DEFAULT 'queued',
  -- appointment, queued, assigned, washing, paused, detailing, quality_check, rework, completed, released, cancelled, no_show
  bay_id        INT UNSIGNED NULL,                       -- last bay used
  active_bay_id INT UNSIGNED NULL,                       -- set only while the job holds a bay (unique below)
  arrived_at    DATETIME     NOT NULL,
  assigned_at   DATETIME     NULL,
  started_at    DATETIME     NULL,
  paused_seconds INT         NOT NULL DEFAULT 0,
  paused_at     DATETIME     NULL,
  wash_done_at  DATETIME     NULL,
  qc_at         DATETIME     NULL,
  completed_at  DATETIME     NULL,
  released_at   DATETIME     NULL,
  est_minutes   INT          NOT NULL DEFAULT 0,
  subtotal      DECIMAL(12,2) NOT NULL DEFAULT 0,
  discount      DECIMAL(12,2) NOT NULL DEFAULT 0,
  discount_note VARCHAR(80)  NULL,
  total         DECIMAL(12,2) NOT NULL DEFAULT 0,
  is_complimentary TINYINT(1) NOT NULL DEFAULT 0,
  charge_to_account TINYINT(1) NOT NULL DEFAULT 0,       -- fleet credit
  material_cost DECIMAL(12,2) NOT NULL DEFAULT 0,
  materials_posted TINYINT(1) NOT NULL DEFAULT 0,
  rework_count  TINYINT      NOT NULL DEFAULT 0,
  visit_id      BIGINT UNSIGNED NULL,
  notes         VARCHAR(255) NULL,
  cancel_reason VARCHAR(255) NULL,
  created_by    INT UNSIGNED NULL,
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME     NULL,
  UNIQUE KEY uq_cw_job_no (job_no),
  UNIQUE KEY uq_cw_job_active_bay (active_bay_id),
  KEY ix_cw_job_status (status),
  KEY ix_cw_job_arrived (arrived_at),
  KEY ix_cw_job_customer (customer_id),
  KEY ix_cw_job_vehicle (vehicle_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS cw_job_services;
CREATE TABLE cw_job_services (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  job_id      BIGINT UNSIGNED NOT NULL,
  service_id  INT UNSIGNED NOT NULL,
  name        VARCHAR(80)  NOT NULL,                     -- as sold
  price       DECIMAL(12,2) NOT NULL,                    -- as sold
  est_minutes INT          NOT NULL DEFAULT 0,
  is_extra    TINYINT(1)   NOT NULL DEFAULT 0,           -- added after the job started
  is_void     TINYINT(1)   NOT NULL DEFAULT 0,
  created_by  INT UNSIGNED NULL,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_cw_js_job (job_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS cw_job_staff;
CREATE TABLE cw_job_staff (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  job_id      BIGINT UNSIGNED NOT NULL,
  employee_id INT UNSIGNED NOT NULL,
  role        VARCHAR(20)  NOT NULL DEFAULT 'washer',
  assigned_at DATETIME     NOT NULL,
  released_at DATETIME     NULL,
  KEY ix_cw_jst_job (job_id),
  KEY ix_cw_jst_emp (employee_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- standard and actual materials of a job; stock is taken once, when the usage is finalized
DROP TABLE IF EXISTS cw_job_materials;
CREATE TABLE cw_job_materials (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  job_id       BIGINT UNSIGNED NOT NULL,
  item_id      INT UNSIGNED NOT NULL,
  std_qty      DECIMAL(15,6) NOT NULL DEFAULT 0,         -- base unit
  actual_qty   DECIMAL(15,6) NOT NULL DEFAULT 0,         -- base unit
  unit_cost    DECIMAL(15,4) NOT NULL DEFAULT 0,         -- at posting
  cost         DECIMAL(12,2) NOT NULL DEFAULT 0,
  variance_note VARCHAR(160) NULL,
  approved_by  INT UNSIGNED NULL,
  KEY ix_cw_jm_job (job_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS cw_job_events;
CREATE TABLE cw_job_events (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  job_id      BIGINT UNSIGNED NOT NULL,
  event       VARCHAR(20)  NOT NULL,                     -- created, queued, assigned, started, paused, resumed, ...
  old_status  VARCHAR(14)  NULL,
  new_status  VARCHAR(14)  NULL,
  bay_id      INT UNSIGNED NULL,
  note        VARCHAR(255) NULL,
  user_id     INT UNSIGNED NULL,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_cw_je_job (job_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS cw_quality_checks;
CREATE TABLE cw_quality_checks (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  job_id      BIGINT UNSIGNED NOT NULL,
  checklist   TEXT         NOT NULL,                     -- point=1|0 lines
  passed      TINYINT(1)   NOT NULL,
  notes       VARCHAR(255) NULL,
  checked_by  INT UNSIGNED NULL,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_cw_qc_job (job_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS cw_job_photos;
CREATE TABLE cw_job_photos (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  job_id      BIGINT UNSIGNED NOT NULL,
  stage       VARCHAR(8)   NOT NULL DEFAULT 'before',    -- before, after
  file_name   VARCHAR(120) NOT NULL,
  uploaded_by INT UNSIGNED NULL,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_cw_jp_job (job_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
--  COFFEE SHOP
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS cf_categories;
CREATE TABLE cf_categories (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(60)  NOT NULL,
  income_account_id INT UNSIGNED NULL,
  sort_order    INT          NOT NULL DEFAULT 0,
  is_active     TINYINT(1)   NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS cf_items;
CREATE TABLE cf_items (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  sku           VARCHAR(20)  NOT NULL,
  name          VARCHAR(80)  NOT NULL,
  category_id   INT UNSIGNED NOT NULL,
  description   VARCHAR(255) NULL,
  photo         VARCHAR(120) NULL,
  price         DECIMAL(10,2) NOT NULL,                  -- base price (no variant)
  cost_estimate DECIMAL(10,2) NOT NULL DEFAULT 0,
  tax_class     VARCHAR(10)  NOT NULL DEFAULT 'vat',     -- vat, exempt, zero
  prep_minutes  INT          NOT NULL DEFAULT 5,
  temps         VARCHAR(10)  NOT NULL DEFAULT '',        -- '', hot, iced, hot,iced
  status        VARCHAR(10)  NOT NULL DEFAULT 'available', -- available, hidden, sold_out, archived
  online        TINYINT(1)   NOT NULL DEFAULT 1,
  sort_order    INT          NOT NULL DEFAULT 0,
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME     NULL,
  UNIQUE KEY uq_cf_item_sku (sku),
  KEY ix_cf_item_cat (category_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- sizes (Small / Medium / Large) with their own price
DROP TABLE IF EXISTS cf_variants;
CREATE TABLE cf_variants (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  item_id     INT UNSIGNED NOT NULL,
  name        VARCHAR(30)  NOT NULL,
  price       DECIMAL(10,2) NOT NULL,
  sort_order  INT          NOT NULL DEFAULT 0,
  is_active   TINYINT(1)   NOT NULL DEFAULT 1,
  KEY ix_cf_var_item (item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS cf_modifier_groups;
CREATE TABLE cf_modifier_groups (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(40)  NOT NULL,                     -- Sweetness, Milk, Extra shots, Syrup, Toppings
  min_pick    TINYINT      NOT NULL DEFAULT 0,
  max_pick    TINYINT      NOT NULL DEFAULT 1,
  temp_only   VARCHAR(6)   NOT NULL DEFAULT '',          -- '', hot, iced: offered only for that temperature
  excludes_group_id INT UNSIGNED NULL,                   -- cannot be combined with this other group
  sort_order  INT          NOT NULL DEFAULT 0,
  is_active   TINYINT(1)   NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS cf_modifier_options;
CREATE TABLE cf_modifier_options (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  group_id    INT UNSIGNED NOT NULL,
  name        VARCHAR(40)  NOT NULL,
  price       DECIMAL(10,2) NOT NULL DEFAULT 0,
  item_id     INT UNSIGNED NULL,                         -- ingredient it adds (oat milk, syrup, espresso)
  qty_base    DECIMAL(15,6) NOT NULL DEFAULT 0,          -- how much of it, in the item's base unit
  replaces_item_id INT UNSIGNED NULL,                    -- the recipe ingredient it replaces (fresh milk -> oat milk)
  is_default  TINYINT(1)   NOT NULL DEFAULT 0,
  sort_order  INT          NOT NULL DEFAULT 0,
  is_active   TINYINT(1)   NOT NULL DEFAULT 1,
  KEY ix_cf_mo_group (group_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS cf_item_modifier_groups;
CREATE TABLE cf_item_modifier_groups (
  item_id     INT UNSIGNED NOT NULL,
  group_id    INT UNSIGNED NOT NULL,
  PRIMARY KEY (item_id, group_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- recipe (bill of materials) of an item, or of one size of it
DROP TABLE IF EXISTS cf_recipe_lines;
CREATE TABLE cf_recipe_lines (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  menu_item_id INT UNSIGNED NOT NULL,
  variant_id  INT UNSIGNED NULL,                         -- NULL = every size
  temp        VARCHAR(6)   NOT NULL DEFAULT '',          -- '', hot, iced
  item_id     INT UNSIGNED NOT NULL,                     -- accounting inventory item
  qty         DECIMAL(15,4) NOT NULL,
  uom_id      INT UNSIGNED NULL,
  qty_base    DECIMAL(15,6) NOT NULL,
  KEY ix_cf_rl_item (menu_item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS cf_tables;
CREATE TABLE cf_tables (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code        VARCHAR(10)  NOT NULL,
  branch_id   INT UNSIGNED NULL,
  seats       TINYINT      NOT NULL DEFAULT 2,
  area        VARCHAR(30)  NULL,
  status      VARCHAR(10)  NOT NULL DEFAULT 'open',      -- open, occupied, clearing
  status_at   DATETIME     NULL,
  is_active   TINYINT(1)   NOT NULL DEFAULT 1,
  UNIQUE KEY uq_cf_table_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS cf_delivery_zones;
CREATE TABLE cf_delivery_zones (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(60)  NOT NULL,
  areas         VARCHAR(255) NULL,                       -- barangays / villages covered
  fee           DECIMAL(10,2) NOT NULL DEFAULT 0,
  min_order     DECIMAL(10,2) NOT NULL DEFAULT 0,
  est_minutes   INT          NOT NULL DEFAULT 30,
  open_time     TIME         NOT NULL DEFAULT '08:00:00',
  close_time    TIME         NOT NULL DEFAULT '20:00:00',
  is_active     TINYINT(1)   NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS cf_promotions;
CREATE TABLE cf_promotions (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code          VARCHAR(20)  NULL,                       -- voucher code (NULL = applied automatically)
  name          VARCHAR(80)  NOT NULL,
  kind          VARCHAR(10)  NOT NULL DEFAULT 'percent', -- percent, fixed, bogo, bundle
  value         DECIMAL(10,2) NOT NULL DEFAULT 0,
  applies_to    VARCHAR(10)  NOT NULL DEFAULT 'order',   -- order, category, item
  target_id     INT UNSIGNED NULL,
  min_order     DECIMAL(10,2) NOT NULL DEFAULT 0,
  happy_from    TIME         NULL,                       -- happy hour window
  happy_to      TIME         NULL,
  days          VARCHAR(20)  NOT NULL DEFAULT '1,2,3,4,5,6,7',
  starts_on     DATE         NULL,
  ends_on       DATE         NULL,
  max_uses      INT          NOT NULL DEFAULT 0,         -- 0 = unlimited
  uses          INT          NOT NULL DEFAULT 0,
  per_customer  INT          NOT NULL DEFAULT 0,
  stackable     TINYINT(1)   NOT NULL DEFAULT 0,
  online_only   TINYINT(1)   NOT NULL DEFAULT 0,
  is_active     TINYINT(1)   NOT NULL DEFAULT 1,
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_cf_promo_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS cf_orders;
CREATE TABLE cf_orders (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  order_no      VARCHAR(20)  NOT NULL,
  branch_id     INT UNSIGNED NULL,
  customer_id   INT UNSIGNED NOT NULL,
  source        VARCHAR(10)  NOT NULL DEFAULT 'pos',     -- pos, online, court, carwash
  order_type    VARCHAR(10)  NOT NULL DEFAULT 'walk_in', -- walk_in, dine_in, takeout, pickup, delivery
  table_id      INT UNSIGNED NULL,
  status        VARCHAR(18)  NOT NULL DEFAULT 'pending', -- pending, accepted, preparing, ready, served, completed, cancelled, parked
  delivery_status VARCHAR(22) NULL,                      -- pending_confirmation .. delivered / failed
  pickup_at     DATETIME     NULL,
  subtotal      DECIMAL(12,2) NOT NULL DEFAULT 0,
  discount      DECIMAL(12,2) NOT NULL DEFAULT 0,
  promo_id      INT UNSIGNED NULL,
  promo_note    VARCHAR(80)  NULL,
  delivery_fee  DECIMAL(10,2) NOT NULL DEFAULT 0,
  total         DECIMAL(12,2) NOT NULL DEFAULT 0,
  payment_mode  VARCHAR(10)  NOT NULL DEFAULT 'now',     -- now, cod, account, online
  visit_id      BIGINT UNSIGNED NULL,
  link_type     VARCHAR(20)  NULL,                       -- pb_reservation / cw_job it was ordered during
  link_id       BIGINT UNSIGNED NULL,
  customer_name VARCHAR(80)  NULL,                       -- name on the cup
  notes         VARCHAR(255) NULL,
  track_token   VARCHAR(32)  NULL,
  accepted_at   DATETIME     NULL,
  ready_at      DATETIME     NULL,
  completed_at  DATETIME     NULL,
  cancel_reason VARCHAR(255) NULL,
  cancelled_at  DATETIME     NULL,
  created_by    INT UNSIGNED NULL,
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME     NULL,
  UNIQUE KEY uq_cf_order_no (order_no),
  UNIQUE KEY uq_cf_order_token (track_token),
  KEY ix_cf_order_status (status),
  KEY ix_cf_order_created (created_at),
  KEY ix_cf_order_customer (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS cf_order_items;
CREATE TABLE cf_order_items (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  order_id      BIGINT UNSIGNED NOT NULL,
  menu_item_id  INT UNSIGNED NOT NULL,
  variant_id    INT UNSIGNED NULL,
  temp          VARCHAR(6)   NOT NULL DEFAULT '',
  name          VARCHAR(80)  NOT NULL,                   -- as ordered
  variant_name  VARCHAR(30)  NULL,                       -- as ordered
  category_id   INT UNSIGNED NULL,
  qty           INT          NOT NULL DEFAULT 1,
  unit_price    DECIMAL(10,2) NOT NULL,                  -- size price + modifiers, as ordered
  discount      DECIMAL(10,2) NOT NULL DEFAULT 0,
  amount        DECIMAL(12,2) NOT NULL,
  tax_class     VARCHAR(10)  NOT NULL DEFAULT 'vat',
  notes         VARCHAR(160) NULL,
  status        VARCHAR(10)  NOT NULL DEFAULT 'waiting', -- waiting, preparing, ready, served, cancelled
  started_at    DATETIME     NULL,
  ready_at      DATETIME     NULL,
  consumed      TINYINT(1)   NOT NULL DEFAULT 0,         -- recipe taken from stock (once)
  recipe_cost   DECIMAL(12,2) NOT NULL DEFAULT 0,
  KEY ix_cf_oi_order (order_id),
  KEY ix_cf_oi_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS cf_order_item_mods;
CREATE TABLE cf_order_item_mods (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  order_item_id BIGINT UNSIGNED NOT NULL,
  option_id     INT UNSIGNED NOT NULL,
  group_name    VARCHAR(40)  NOT NULL,
  name          VARCHAR(40)  NOT NULL,
  price         DECIMAL(10,2) NOT NULL DEFAULT 0,
  KEY ix_cf_oim_item (order_item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS cf_order_events;
CREATE TABLE cf_order_events (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  order_id      BIGINT UNSIGNED NOT NULL,
  order_item_id BIGINT UNSIGNED NULL,
  old_status    VARCHAR(22)  NULL,
  new_status    VARCHAR(22)  NOT NULL,
  note          VARCHAR(160) NULL,
  user_id       INT UNSIGNED NULL,
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_cf_oe_order (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS cf_deliveries;
CREATE TABLE cf_deliveries (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  order_id      BIGINT UNSIGNED NOT NULL,
  zone_id       INT UNSIGNED NULL,
  address       VARCHAR(255) NOT NULL,
  landmark      VARCHAR(160) NULL,
  contact_name  VARCHAR(80)  NOT NULL,
  contact_phone VARCHAR(40)  NOT NULL,
  instructions  VARCHAR(255) NULL,
  rider_id      INT UNSIGNED NULL,                       -- mb_employees.id
  status        VARCHAR(22)  NOT NULL DEFAULT 'pending_confirmation',
  -- pending_confirmation, accepted, preparing, ready_for_dispatch, assigned, picked_up, out_for_delivery, delivered, cancelled, failed
  est_dispatch_at DATETIME   NULL,
  assigned_at   DATETIME     NULL,
  picked_up_at  DATETIME     NULL,
  delivered_at  DATETIME     NULL,
  failed_reason VARCHAR(255) NULL,
  cod_amount    DECIMAL(12,2) NOT NULL DEFAULT 0,
  cod_collected DECIMAL(12,2) NOT NULL DEFAULT 0,
  remittance_id INT UNSIGNED NULL,
  proof_file    VARCHAR(120) NULL,
  proof_name    VARCHAR(80)  NULL,                       -- received by
  third_party   VARCHAR(40)  NULL,                       -- Lalamove, Grab... when handed to an outside courier
  third_party_ref VARCHAR(60) NULL,
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_cf_delivery_order (order_id),
  KEY ix_cf_del_rider (rider_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS cf_rider_remittances;
CREATE TABLE cf_rider_remittances (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  remit_no      VARCHAR(20)  NOT NULL,
  rider_id      INT UNSIGNED NOT NULL,
  session_id    INT UNSIGNED NULL,
  expected      DECIMAL(12,2) NOT NULL,
  received      DECIMAL(12,2) NOT NULL,
  variance      DECIMAL(12,2) NOT NULL DEFAULT 0,
  note          VARCHAR(160) NULL,
  received_by   INT UNSIGNED NULL,
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_cf_remit_no (remit_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
--  STOCK AND PROCUREMENT (the ledger itself is the accounting inventory)
-- ---------------------------------------------------------------------

DROP TABLE IF EXISTS ops_purchase_requests;
CREATE TABLE ops_purchase_requests (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  pr_no         VARCHAR(20)  NOT NULL,
  business      VARCHAR(4)   NULL,
  branch_id     INT UNSIGNED NULL,
  site_id       INT UNSIGNED NULL,
  vendor_id     INT UNSIGNED NULL,                       -- suggested supplier
  needed_by     DATE         NULL,
  purpose       VARCHAR(255) NULL,
  status        VARCHAR(12)  NOT NULL DEFAULT 'draft',   -- draft, submitted, approved, rejected, ordered, cancelled
  est_total     DECIMAL(15,2) NOT NULL DEFAULT 0,
  po_txn_id     BIGINT UNSIGNED NULL,                    -- the accounting purchase order made from it
  requested_by  INT UNSIGNED NULL,
  approved_by   INT UNSIGNED NULL,
  approved_at   DATETIME     NULL,
  decision_note VARCHAR(255) NULL,
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME     NULL,
  UNIQUE KEY uq_ops_pr_no (pr_no),
  KEY ix_ops_pr_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS ops_purchase_request_lines;
CREATE TABLE ops_purchase_request_lines (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  request_id  INT UNSIGNED NOT NULL,
  item_id     INT UNSIGNED NOT NULL,
  qty         DECIMAL(15,4) NOT NULL,
  est_cost    DECIMAL(15,4) NOT NULL DEFAULT 0,
  note        VARCHAR(160) NULL,
  KEY ix_ops_prl_req (request_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- usage that is not a sale or a job: wastage, spillage, damage, expiry, staff meals, samples
DROP TABLE IF EXISTS ops_stock_usage;
CREATE TABLE ops_stock_usage (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  usage_no    VARCHAR(20)  NOT NULL,
  business    VARCHAR(4)   NULL,
  site_id     INT UNSIGNED NOT NULL,
  reason      VARCHAR(12)  NOT NULL,                     -- wastage, spillage, damaged, expired, sample, staff_meal, return
  note        VARCHAR(255) NULL,
  txn_id      BIGINT UNSIGNED NULL,                      -- accounting inventory adjustment
  total_cost  DECIMAL(15,2) NOT NULL DEFAULT 0,
  status      VARCHAR(10)  NOT NULL DEFAULT 'posted',    -- pending (needs approval), posted, rejected
  created_by  INT UNSIGNED NULL,
  approved_by INT UNSIGNED NULL,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_ops_usage_no (usage_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS ops_stock_usage_lines;
CREATE TABLE ops_stock_usage_lines (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  usage_id    INT UNSIGNED NOT NULL,
  item_id     INT UNSIGNED NOT NULL,
  qty         DECIMAL(15,4) NOT NULL,                    -- base unit, taken out
  cost        DECIMAL(15,2) NOT NULL DEFAULT 0,
  KEY ix_ops_sul_usage (usage_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- reusable tools and supplies kept apart from consumable stock (towels, buffers, vacuum, paddles kept for staff)
DROP TABLE IF EXISTS ops_tools;
CREATE TABLE ops_tools (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code        VARCHAR(20)  NOT NULL,
  name        VARCHAR(80)  NOT NULL,
  business    VARCHAR(4)   NULL,
  qty         INT          NOT NULL DEFAULT 0,
  qty_in_use  INT          NOT NULL DEFAULT 0,
  qty_damaged INT          NOT NULL DEFAULT 0,
  location    VARCHAR(60)  NULL,
  condition_note VARCHAR(160) NULL,
  unit_value  DECIMAL(12,2) NOT NULL DEFAULT 0,
  is_active   TINYINT(1)   NOT NULL DEFAULT 1,
  updated_at  DATETIME     NULL,
  UNIQUE KEY uq_ops_tool_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
--  FOREIGN KEYS (added after every table exists)
-- ---------------------------------------------------------------------
ALTER TABLE mb_customer_profiles ADD CONSTRAINT fk_mbcp_customer FOREIGN KEY (customer_id) REFERENCES customers(id);
ALTER TABLE mb_customer_addresses ADD CONSTRAINT fk_mbca_customer FOREIGN KEY (customer_id) REFERENCES customers(id);
ALTER TABLE mb_customer_accounts ADD CONSTRAINT fk_mbacc_customer FOREIGN KEY (customer_id) REFERENCES customers(id);
ALTER TABLE mb_loyalty_ledger ADD CONSTRAINT fk_mbll_customer FOREIGN KEY (customer_id) REFERENCES customers(id);
ALTER TABLE mb_employee_assignments ADD CONSTRAINT fk_mbea_employee FOREIGN KEY (employee_id) REFERENCES mb_employees(id);
ALTER TABLE mb_shifts ADD CONSTRAINT fk_mbsh_employee FOREIGN KEY (employee_id) REFERENCES mb_employees(id);
ALTER TABLE mb_time_logs ADD CONSTRAINT fk_mbtl_employee FOREIGN KEY (employee_id) REFERENCES mb_employees(id);
ALTER TABLE bl_invoices ADD CONSTRAINT fk_blinv_customer FOREIGN KEY (customer_id) REFERENCES customers(id);
ALTER TABLE bl_invoices ADD CONSTRAINT fk_blinv_txn FOREIGN KEY (txn_id) REFERENCES transactions(id);
ALTER TABLE bl_receipts ADD CONSTRAINT fk_blrc_customer FOREIGN KEY (customer_id) REFERENCES customers(id);
ALTER TABLE bl_receipts ADD CONSTRAINT fk_blrc_session FOREIGN KEY (session_id) REFERENCES bl_sessions(id);
ALTER TABLE bl_tenders ADD CONSTRAINT fk_bltd_receipt FOREIGN KEY (receipt_id) REFERENCES bl_receipts(id);
ALTER TABLE bl_tenders ADD CONSTRAINT fk_bltd_method FOREIGN KEY (payment_method_id) REFERENCES payment_methods(id);
ALTER TABLE bl_tenders ADD CONSTRAINT fk_bltd_txn FOREIGN KEY (txn_id) REFERENCES transactions(id);
ALTER TABLE bl_allocations ADD CONSTRAINT fk_blal_tender FOREIGN KEY (tender_id) REFERENCES bl_tenders(id);
ALTER TABLE bl_allocations ADD CONSTRAINT fk_blal_invoice FOREIGN KEY (invoice_id) REFERENCES bl_invoices(id);
ALTER TABLE bl_refunds ADD CONSTRAINT fk_blrf_customer FOREIGN KEY (customer_id) REFERENCES customers(id);
ALTER TABLE bl_cash_moves ADD CONSTRAINT fk_blcm_session FOREIGN KEY (session_id) REFERENCES bl_sessions(id);
ALTER TABLE pb_court_rates ADD CONSTRAINT fk_pbrate_court FOREIGN KEY (court_id) REFERENCES pb_courts(id);
ALTER TABLE pb_reservations ADD CONSTRAINT fk_pbres_court FOREIGN KEY (court_id) REFERENCES pb_courts(id);
ALTER TABLE pb_reservations ADD CONSTRAINT fk_pbres_customer FOREIGN KEY (customer_id) REFERENCES customers(id);
ALTER TABLE pb_court_slots ADD CONSTRAINT fk_pbslot_court FOREIGN KEY (court_id) REFERENCES pb_courts(id);
ALTER TABLE pb_court_slots ADD CONSTRAINT fk_pbslot_res FOREIGN KEY (reservation_id) REFERENCES pb_reservations(id);
ALTER TABLE pb_reservation_players ADD CONSTRAINT fk_pbrp_res FOREIGN KEY (reservation_id) REFERENCES pb_reservations(id);
ALTER TABLE pb_reservation_charges ADD CONSTRAINT fk_pbrc_res FOREIGN KEY (reservation_id) REFERENCES pb_reservations(id);
ALTER TABLE pb_equipment_rentals ADD CONSTRAINT fk_pber_equipment FOREIGN KEY (equipment_id) REFERENCES pb_equipment(id);
ALTER TABLE pb_equipment_rentals ADD CONSTRAINT fk_pber_customer FOREIGN KEY (customer_id) REFERENCES customers(id);
ALTER TABLE pb_equipment_moves ADD CONSTRAINT fk_pbem_equipment FOREIGN KEY (equipment_id) REFERENCES pb_equipment(id);
ALTER TABLE pb_memberships ADD CONSTRAINT fk_pbms_customer FOREIGN KEY (customer_id) REFERENCES customers(id);
ALTER TABLE pb_memberships ADD CONSTRAINT fk_pbms_plan FOREIGN KEY (plan_id) REFERENCES pb_membership_plans(id);
ALTER TABLE pb_membership_usage ADD CONSTRAINT fk_pbmu_membership FOREIGN KEY (membership_id) REFERENCES pb_memberships(id);
ALTER TABLE cw_service_prices ADD CONSTRAINT fk_cwsp_service FOREIGN KEY (service_id) REFERENCES cw_services(id);
ALTER TABLE cw_service_prices ADD CONSTRAINT fk_cwsp_class FOREIGN KEY (vehicle_class_id) REFERENCES cw_vehicle_classes(id);
ALTER TABLE cw_service_materials ADD CONSTRAINT fk_cwsm_service FOREIGN KEY (service_id) REFERENCES cw_services(id);
ALTER TABLE cw_service_materials ADD CONSTRAINT fk_cwsm_item FOREIGN KEY (item_id) REFERENCES items(id);
ALTER TABLE cw_vehicles ADD CONSTRAINT fk_cwv_customer FOREIGN KEY (customer_id) REFERENCES customers(id);
ALTER TABLE cw_vehicles ADD CONSTRAINT fk_cwv_class FOREIGN KEY (vehicle_class_id) REFERENCES cw_vehicle_classes(id);
ALTER TABLE cw_fleet_accounts ADD CONSTRAINT fk_cwfa_customer FOREIGN KEY (customer_id) REFERENCES customers(id);
ALTER TABLE cw_jobs ADD CONSTRAINT fk_cwj_customer FOREIGN KEY (customer_id) REFERENCES customers(id);
ALTER TABLE cw_jobs ADD CONSTRAINT fk_cwj_vehicle FOREIGN KEY (vehicle_id) REFERENCES cw_vehicles(id);
ALTER TABLE cw_jobs ADD CONSTRAINT fk_cwj_bay FOREIGN KEY (bay_id) REFERENCES cw_bays(id);
ALTER TABLE cw_job_services ADD CONSTRAINT fk_cwjs_job FOREIGN KEY (job_id) REFERENCES cw_jobs(id);
ALTER TABLE cw_job_services ADD CONSTRAINT fk_cwjs_service FOREIGN KEY (service_id) REFERENCES cw_services(id);
ALTER TABLE cw_job_staff ADD CONSTRAINT fk_cwjst_job FOREIGN KEY (job_id) REFERENCES cw_jobs(id);
ALTER TABLE cw_job_staff ADD CONSTRAINT fk_cwjst_employee FOREIGN KEY (employee_id) REFERENCES mb_employees(id);
ALTER TABLE cw_job_materials ADD CONSTRAINT fk_cwjm_job FOREIGN KEY (job_id) REFERENCES cw_jobs(id);
ALTER TABLE cw_job_materials ADD CONSTRAINT fk_cwjm_item FOREIGN KEY (item_id) REFERENCES items(id);
ALTER TABLE cw_job_events ADD CONSTRAINT fk_cwje_job FOREIGN KEY (job_id) REFERENCES cw_jobs(id);
ALTER TABLE cw_quality_checks ADD CONSTRAINT fk_cwqc_job FOREIGN KEY (job_id) REFERENCES cw_jobs(id);
ALTER TABLE cw_job_photos ADD CONSTRAINT fk_cwjp_job FOREIGN KEY (job_id) REFERENCES cw_jobs(id);
ALTER TABLE cf_items ADD CONSTRAINT fk_cfi_category FOREIGN KEY (category_id) REFERENCES cf_categories(id);
ALTER TABLE cf_variants ADD CONSTRAINT fk_cfv_item FOREIGN KEY (item_id) REFERENCES cf_items(id);
ALTER TABLE cf_modifier_options ADD CONSTRAINT fk_cfmo_group FOREIGN KEY (group_id) REFERENCES cf_modifier_groups(id);
ALTER TABLE cf_recipe_lines ADD CONSTRAINT fk_cfrl_menu FOREIGN KEY (menu_item_id) REFERENCES cf_items(id);
ALTER TABLE cf_recipe_lines ADD CONSTRAINT fk_cfrl_item FOREIGN KEY (item_id) REFERENCES items(id);
ALTER TABLE cf_orders ADD CONSTRAINT fk_cfo_customer FOREIGN KEY (customer_id) REFERENCES customers(id);
ALTER TABLE cf_order_items ADD CONSTRAINT fk_cfoi_order FOREIGN KEY (order_id) REFERENCES cf_orders(id);
ALTER TABLE cf_order_items ADD CONSTRAINT fk_cfoi_menu FOREIGN KEY (menu_item_id) REFERENCES cf_items(id);
ALTER TABLE cf_order_item_mods ADD CONSTRAINT fk_cfoim_item FOREIGN KEY (order_item_id) REFERENCES cf_order_items(id);
ALTER TABLE cf_order_events ADD CONSTRAINT fk_cfoe_order FOREIGN KEY (order_id) REFERENCES cf_orders(id);
ALTER TABLE cf_deliveries ADD CONSTRAINT fk_cfd_order FOREIGN KEY (order_id) REFERENCES cf_orders(id);
ALTER TABLE ops_purchase_request_lines ADD CONSTRAINT fk_opsprl_req FOREIGN KEY (request_id) REFERENCES ops_purchase_requests(id);
ALTER TABLE ops_purchase_request_lines ADD CONSTRAINT fk_opsprl_item FOREIGN KEY (item_id) REFERENCES items(id);
ALTER TABLE ops_stock_usage_lines ADD CONSTRAINT fk_opssul_usage FOREIGN KEY (usage_id) REFERENCES ops_stock_usage(id);
ALTER TABLE ops_stock_usage_lines ADD CONSTRAINT fk_opssul_item FOREIGN KEY (item_id) REFERENCES items(id);

-- ---------------------------------------------------------------------
--  3. DATA
-- ---------------------------------------------------------------------

-- settings (87 rows)
INSERT INTO `settings` (`setting_key`,`setting_value`,`updated_at`) VALUES
('adopt_group_price','1','2026-11-05 17:36:46'),
('allow_negative_stock','1','2026-11-05 17:36:46'),
('audit_retention_years','10','2026-11-05 17:36:46'),
('bir_signatory_name','','2026-11-05 17:36:46'),
('bir_signatory_tin','','2026-11-05 17:36:46'),
('bir_signatory_title','','2026-11-05 17:36:46'),
('bir_zip_code','','2026-11-05 17:36:46'),
('block_zero_cost_processing','1','2026-11-05 17:36:46'),
('block_zero_cost_sales','1','2026-11-05 17:36:46'),
('bt_printer_autoprint','0','2026-11-05 17:36:46'),
('bt_printer_cut','0','2026-11-05 17:36:46'),
('bt_printer_enabled','0','2026-11-05 17:36:46'),
('bt_printer_feed','4','2026-11-05 17:36:46'),
('bt_printer_name','','2026-11-05 17:36:46'),
('bt_printer_width','32','2026-11-05 17:36:46'),
('closing_date','','2026-11-05 17:36:46'),
('company_address','18 Marcos Highway, Brgy. Santolan, Pasig City, Metro Manila','2026-11-05 17:36:46'),
('company_email','hello@clubhousehub.test','2026-11-05 17:36:46'),
('company_logo','','2026-11-05 17:36:46'),
('company_name','Clubhouse Sports & Leisure Hub','2026-11-05 17:36:46'),
('company_phone','(02) 8706-2210','2026-11-05 17:36:46'),
('company_tin','010-555-210-000','2026-11-05 17:36:46'),
('costing_method','weighted_average','2026-11-05 17:36:46'),
('finance_charge_grace_days','0','2026-11-05 17:36:46'),
('finance_charge_min','50','2026-11-05 17:36:46'),
('finance_charge_on_charges','0','2026-11-05 17:36:46'),
('finance_charge_rate','12','2026-11-05 17:36:46'),
('fiscal_year_start_month','1','2026-11-05 17:36:46'),
('item_search_by_page','','2026-11-05 17:36:46'),
('item_search_format','code_name','2026-11-05 17:36:46'),
('large_discount_pct','10','2026-11-05 17:36:46'),
('logo_targets','','2026-11-05 17:36:46'),
('max_failed_logins','5','2026-11-05 17:36:46'),
('mb_bank_account_code','1010','2026-11-05 17:36:46'),
('mb_cf_birthday_points','50','2026-11-05 17:36:46'),
('mb_cf_guest_checkout','1','2026-11-05 17:36:46'),
('mb_cf_loyalty_peso_per_point','50','2026-11-05 17:36:46'),
('mb_cf_loyalty_point_value','1','2026-11-05 17:36:46'),
('mb_cf_max_redeem_pct','50','2026-11-05 17:36:46'),
('mb_cf_pickup_lead_minutes','15','2026-11-05 17:36:46'),
('mb_cw_open_bays_first','1','2026-11-05 17:36:46'),
('mb_default_float','2000','2026-11-05 17:36:46'),
('mb_gateway_enabled','0','2026-11-05 17:36:46'),
('mb_gateway_secret','','2026-11-05 17:36:46'),
('mb_hr_late_grace','10','2026-11-05 17:36:46'),
('mb_notify_email','0','2026-11-05 17:36:46'),
('mb_notify_sms','0','2026-11-05 17:36:46'),
('mb_online_booking','1','2026-11-05 17:36:46'),
('mb_online_ordering','1','2026-11-05 17:36:46'),
('mb_pay_instructions','GCash or Maya: 0917 555 0142 (Clubhouse Sports & Leisure Hub)\nBank transfer: BPI 0123-4567-89, Clubhouse Sports & Leisure Hub Inc.','2026-11-05 17:36:46'),
('mb_pb_advance_days','14','2026-11-05 17:36:46'),
('mb_pb_cancel_fee_pct','50','2026-11-05 17:36:46'),
('mb_pb_cancel_free_hours','24','2026-11-05 17:36:46'),
('mb_pb_coach_rate','800','2026-11-05 17:36:46'),
('mb_pb_deposit_pct','50','2026-11-05 17:36:46'),
('mb_pb_deposit_refundable','1','2026-11-05 17:36:46'),
('mb_pb_extra_player_fee','100','2026-11-05 17:36:46'),
('mb_pb_hold_minutes','15','2026-11-05 17:36:46'),
('mb_pb_max_minutes','240','2026-11-05 17:36:46'),
('mb_pb_min_minutes','60','2026-11-05 17:36:46'),
('mb_pb_no_show_fee_pct','100','2026-11-05 17:36:46'),
('mb_pb_overtime_grace','10','2026-11-05 17:36:46'),
('mb_pb_slot_minutes','30','2026-11-05 17:36:46'),
('mb_pb_turnover_minutes','10','2026-11-05 17:36:46'),
('mb_prices_include_vat','1','2026-11-05 17:36:46'),
('mb_public_company_code','','2026-11-05 17:36:46'),
('mb_receipt_footer','Thank you! This is not an official receipt unless stated by the BIR permit printed above.','2026-11-05 17:36:46'),
('mb_receipt_permit','','2026-11-05 17:36:46'),
('mb_receipt_width','80','2026-11-05 17:36:46'),
('mb_usage_approval_amount','1000','2026-11-05 17:36:46'),
('mb_vat_registered','1','2026-11-05 17:36:46'),
('mb_wastage_account_code','5500','2026-11-05 17:36:46'),
('pos_posting_mode','per_sale','2026-11-05 17:36:46'),
('pos_receipt_footer','Thank you for playing, washing and sipping with us!','2026-11-05 17:36:46'),
('pos_receipt_show_customer','1','2026-11-05 17:36:46'),
('pos_receipt_title','OFFICIAL RECEIPT','2026-11-05 17:36:46'),
('pos_receipt_title_charge','CHARGE INVOICE','2026-11-05 17:36:46'),
('pos_receipt_title_payment','ACKNOWLEDGEMENT RECEIPT','2026-11-05 17:36:46'),
('pos_receipt_title_return','RETURN / REFUND','2026-11-05 17:36:46'),
('pw_expiry_days','180','2026-11-05 17:36:46'),
('pw_min_length','8','2026-11-05 17:36:46'),
('pw_require_number','1','2026-11-05 17:36:46'),
('pw_require_symbol','1','2026-11-05 17:36:46'),
('pw_require_upper','1','2026-11-05 17:36:46'),
('session_timeout_minutes','30','2026-11-05 17:36:46'),
('track_group_sales','1','2026-11-05 17:36:46'),
('withholding_agent','1','2026-11-05 17:36:46');

-- users (12 rows)
INSERT INTO `users` (`id`,`username`,`password_hash`,`full_name`,`email`,`employee_no`,`pos_default_site_id`,`pos_default_class_id`,`status`,`approval_status`,`created_via`,`approved_by`,`approved_at`,`rejected_reason`,`is_platform`,`must_change_password`,`password_changed_at`,`failed_attempts`,`last_login_at`,`last_login_ip`,`created_by`,`created_at`,`updated_at`) VALUES
(1,'admin','$2y$10$wr1iaY04gsPko2Pyw3mR2uh3EKKSLQxrbtMrmIVLjjMvs9MOQSJau','Liza Mercado','admin@clubhousehub.test','EMP-001',NULL,NULL,'active','approved','admin',NULL,NULL,NULL,0,1,'2026-11-05 17:36:46',0,NULL,NULL,NULL,'2026-11-05 17:36:46',NULL),
(2,'pbmanager','$2y$10$YUNnBrsh/eafzz85U7Moce3fbb1s4olxCgeqgaFZY2Iqjhj3SZIYK','Paolo Bautista','pbmanager@clubhousehub.test','EMP-002',NULL,NULL,'active','approved','admin',NULL,NULL,NULL,0,0,'2026-11-05 17:36:46',0,NULL,NULL,NULL,'2026-11-05 17:36:46',NULL),
(3,'cwmanager','$2y$10$xbCv5l6H.HCmFDFeWcdpKeQheovac0VlNWgG4MBQSCMBEzGC4iK8.','Carlo Villareal','cwmanager@clubhousehub.test','EMP-003',NULL,NULL,'active','approved','admin',NULL,NULL,NULL,0,0,'2026-11-05 17:36:47',0,NULL,NULL,NULL,'2026-11-05 17:36:47',NULL),
(4,'cfmanager','$2y$10$0SMsJrN8shSerZpaoKrDm.xPVwOGFMCQxicQDxtdKPzbbcFlLTDfG','Bea Dizon','cfmanager@clubhousehub.test','EMP-004',NULL,NULL,'active','approved','admin',NULL,NULL,NULL,0,0,'2026-11-05 17:36:47',0,NULL,NULL,NULL,'2026-11-05 17:36:47',NULL),
(5,'accountant','$2y$10$uLXd5BTVOghxC5M3GxeNM..CMdSXTS0N8D4M96WPxZN6hKm7P9Gpu','Ana Cruz','accountant@clubhousehub.test','EMP-005',NULL,NULL,'active','approved','admin',NULL,NULL,NULL,0,0,'2026-11-05 17:36:47',0,NULL,NULL,NULL,'2026-11-05 17:36:47',NULL),
(6,'auditor','$2y$10$PoZLzcYzuPTD3DFQ9a1ZburrMsDfGTrPcOhCgZumotQTiMN0/BTve','Grace Uy','auditor@clubhousehub.test','EMP-006',NULL,NULL,'active','approved','admin',NULL,NULL,NULL,0,0,'2026-11-05 17:36:47',0,NULL,NULL,NULL,'2026-11-05 17:36:47',NULL),
(7,'invclerk','$2y$10$rn.oRdVl5usNTcxeiBxSiOAFVa/yX6skbD.BATsQYBZeZnoGEjSku','Dan Villanueva','invclerk@clubhousehub.test','EMP-007',NULL,NULL,'active','approved','admin',NULL,NULL,NULL,0,0,'2026-11-05 17:36:47',0,NULL,NULL,NULL,'2026-11-05 17:36:47',NULL),
(8,'cashier1','$2y$10$GSHdj9CElZw465AUAtGbke9fTTP5OBTnEXdXRQ3nbbZCArifS1yWW','Ella Ramos','cashier1@clubhousehub.test','EMP-008',NULL,NULL,'active','approved','admin',NULL,NULL,NULL,0,0,'2026-11-05 17:36:47',0,NULL,NULL,NULL,'2026-11-05 17:36:47',NULL),
(9,'pbattendant','$2y$10$1vekntoMYMq6cHTjM4pKwuaeY98bhEYnZFJBfZNgQVI21eYdIjHdC','Migo Santos','pbattendant@clubhousehub.test','EMP-009',NULL,NULL,'active','approved','admin',NULL,NULL,NULL,0,0,'2026-11-05 17:36:47',0,NULL,NULL,NULL,'2026-11-05 17:36:47',NULL),
(10,'cwattendant','$2y$10$g5z.mTJeNy3RxgbKGXm5jeWjTGu2AtxVAXaZRC5gQs2hTNwqk58RC','Rey Navarro','cwattendant@clubhousehub.test','EMP-010',NULL,NULL,'active','approved','admin',NULL,NULL,NULL,0,0,'2026-11-05 17:36:47',0,NULL,NULL,NULL,'2026-11-05 17:36:47',NULL),
(11,'barista1','$2y$10$r/Br5jT194QiquyOmspILOPxv5YQv6ZhWWYUW50T/W0k1EIToxJi.','Kim Reyes','barista1@clubhousehub.test','EMP-011',NULL,NULL,'active','approved','admin',NULL,NULL,NULL,0,0,'2026-11-05 17:36:47',0,NULL,NULL,NULL,'2026-11-05 17:36:47',NULL),
(12,'rider1','$2y$10$Ba5GUL//BV.75hWHtUV7CetuQwVJ4MPUm0gkFMnzt8DlDx9BupuKe','Jun Aquino','rider1@clubhousehub.test','EMP-012',NULL,NULL,'active','approved','admin',NULL,NULL,NULL,0,0,'2026-11-05 17:36:47',0,NULL,NULL,NULL,'2026-11-05 17:36:47',NULL);

-- roles (10 rows)
INSERT INTO `roles` (`id`,`name`,`description`,`is_admin`,`is_system`,`all_sites`,`created_at`,`updated_at`) VALUES
(1,'Administrator','Everything in every business and module: users, roles, page access, business settings, the closing date, backups and the audit trail.',1,1,1,'2026-11-05 17:36:46',NULL),
(2,'Business Manager','Runs the businesses assigned to them (Staff Business Access): pricing and set-up, approvals, staff schedules, stock and purchase requests, and their reports.',0,1,1,'2026-11-05 17:36:46',NULL),
(3,'Accountant','The books: Financial, Fixed Assets, Banking and reconciliation, BIR Reports, every report, and posting reviews of the operations side.',0,1,1,'2026-11-05 17:36:46',NULL),
(4,'Auditor','View-only access to every business, every transaction, every report and the audit trail. Cannot create or change anything.',0,1,1,'2026-11-05 17:36:46',NULL),
(5,'Inventory Clerk','Materials and ingredients: receiving, transfers to the carwash and coffee bar, counts, wastage, purchase requests and the materials ledger.',0,1,1,'2026-11-05 17:36:46',NULL),
(6,'Cashier','The shared counter: checkout for all three businesses, the coffee POS, cashier sessions and cash drops, payment verification, receipts and refund requests.',0,1,1,'2026-11-05 17:36:46',NULL),
(7,'Pickleball Attendant','The courts: bookings and walk-ins, check-in and check-out, extensions, the court board, equipment rentals and returns.',0,1,1,'2026-11-05 17:36:46',NULL),
(8,'Carwash Attendant','The carwash: arrivals and job orders, the queue and bay board, start and stop, materials used, quality checks and vehicle release.',0,1,1,'2026-11-05 17:36:46',NULL),
(9,'Barista / Kitchen','The coffee bar: the kitchen display, item progress from waiting to ready, order hand-over, and sold-out items.',0,1,1,'2026-11-05 17:36:46',NULL),
(10,'Delivery Rider','Their own deliveries only: pick-up, out for delivery, proof of delivery, failed deliveries and the cash on delivery they hold.',0,1,1,'2026-11-05 17:36:46',NULL);

-- user_roles (12 rows)
INSERT INTO `user_roles` (`user_id`,`role_id`) VALUES
(1,1),
(2,2),
(3,2),
(4,2),
(5,3),
(6,4),
(7,5),
(8,6),
(9,7),
(10,8),
(11,9),
(12,10);

-- modules (19 rows)
INSERT INTO `modules` (`id`,`code`,`name`,`icon`,`sort_order`) VALUES
(1,'home','Home','house-door',1),
(2,'pb','Pickleball','grid-3x2-gap',2),
(3,'cw','Carwash','droplet-half',3),
(4,'cf','Coffee Shop','cup-hot',4),
(5,'bill','Billing & Cashier','receipt-cutoff',5),
(6,'crm','Customer Hub','person-vcard',6),
(7,'hr','Employees','person-badge',7),
(8,'ops','Stock & Purchasing','boxes',8),
(9,'coa','Financial','journal-bookmark',10),
(10,'fa','Fixed Assets','building',11),
(11,'cust','Customers & A/R','people',12),
(12,'vend','Vendors & A/P','truck',13),
(13,'inv','Inventory','box-seam',14),
(14,'pos','Retail POS','cart',15),
(15,'bank','Banking','bank',16),
(16,'bir','BIR Reports','file-earmark-ruled',17),
(17,'mbs','Business Settings','sliders2',20),
(18,'admin','System Administration','shield-lock',21),
(19,'company','Company','buildings',22);

-- pages (280 rows)
INSERT INTO `pages` (`id`,`page_key`,`module_id`,`name`,`page_type`,`menu_group`,`sort_order`,`show_in_menu`,`description`) VALUES
(1,'home.dashboard',1,'Operations Dashboard','center','Home',10,1,NULL),
(2,'home.acct_dashboard',1,'Accounting Overview','center','Home',20,1,NULL),
(3,'home.reports',1,'Report Center','center','Home',30,1,NULL),
(4,'home.memorized',1,'Memorized Reports','list','Home',40,1,NULL),
(5,'home.report_layouts',1,'Saved Report Layouts','list','Home',50,1,NULL),
(6,'home.search',1,'Search','center','Home',60,0,NULL),
(7,'home.find',1,'Find','center','Home',70,1,NULL),
(8,'rpt.find',1,'Find Results','report','Reports',80,0,NULL),
(9,'pb.board',2,'Court Board','center','Operations',90,1,NULL),
(10,'pb.calendar',2,'Reservation Calendar','center','Operations',100,1,NULL),
(11,'pb.reservations',2,'Reservations','transaction','Operations',110,1,NULL),
(12,'pb.rentals',2,'Equipment Rentals','transaction','Operations',120,1,NULL),
(13,'pb.memberships',2,'Memberships','transaction','Operations',130,1,NULL),
(14,'pb.courts',2,'Courts, Rates & Closures','setup','Setup',140,1,NULL),
(15,'pb.equipment',2,'Equipment','setup','Setup',150,1,NULL),
(16,'pb.plans',2,'Membership Plans','setup','Setup',160,1,NULL),
(17,'rpt.pb_bookings',2,'Bookings Report','report','Pickleball Reports',170,1,NULL),
(18,'rpt.pb_cancellations',2,'Cancellations and No-shows','report','Pickleball Reports',180,1,NULL),
(19,'rpt.pb_utilization',2,'Court Utilization','report','Pickleball Reports',190,1,NULL),
(20,'rpt.pb_peak',2,'Peak Periods','report','Pickleball Reports',200,1,NULL),
(21,'rpt.pb_sales',2,'Court Sales vs Collections','report','Pickleball Reports',210,1,NULL),
(22,'rpt.pb_rentals',2,'Equipment Rental Report','report','Pickleball Reports',220,1,NULL),
(23,'rpt.pb_membership',2,'Membership Revenue and Usage','report','Pickleball Reports',230,1,NULL),
(24,'rpt.pb_unpaid',2,'Unpaid Reservations','report','Pickleball Reports',240,1,NULL),
(25,'cw.board',3,'Bay Board','center','Operations',250,1,NULL),
(26,'cw.jobs',3,'Job Orders','transaction','Operations',260,1,NULL),
(27,'cw.vehicles',3,'Vehicles','list','Operations',270,1,NULL),
(28,'cw.fleet',3,'Fleet Accounts','list','Operations',280,1,NULL),
(29,'cw.services',3,'Services, Packages & Materials','setup','Setup',290,1,NULL),
(30,'cw.bays',3,'Bays & Vehicle Classes','setup','Setup',300,1,NULL),
(31,'rpt.cw_daily',3,'Vehicles by Day','report','Carwash Reports',310,1,NULL),
(32,'rpt.cw_service_mix',3,'Service Mix','report','Carwash Reports',320,1,NULL),
(33,'rpt.cw_revenue',3,'Carwash Revenue Analysis','report','Carwash Reports',330,1,NULL),
(34,'rpt.cw_job_profit',3,'Material Cost and Gross Profit by Job','report','Carwash Reports',340,1,NULL),
(35,'rpt.cw_staff',3,'Attendant Productivity','report','Carwash Reports',350,1,NULL),
(36,'rpt.cw_durations',3,'Waiting and Washing Times','report','Carwash Reports',360,1,NULL),
(37,'rpt.cw_bay_util',3,'Bay Utilization','report','Carwash Reports',370,1,NULL),
(38,'rpt.cw_pending',3,'Pending Jobs','report','Carwash Reports',380,1,NULL),
(39,'cf.pos',4,'Coffee POS','transaction','Operations',390,1,NULL),
(40,'cf.kitchen',4,'Kitchen Display','center','Operations',400,1,NULL),
(41,'cf.orders',4,'Orders','transaction','Operations',410,1,NULL),
(42,'cf.dispatch',4,'Delivery Dispatch','center','Operations',420,1,NULL),
(43,'cf.rider',4,'My Deliveries','center','Operations',430,1,NULL),
(44,'cf.menu',4,'Menu, Sizes & Recipes','setup','Setup',440,1,NULL),
(45,'cf.modifiers',4,'Modifiers','setup','Setup',450,1,NULL),
(46,'cf.tables',4,'Tables & Delivery Zones','setup','Setup',460,1,NULL),
(47,'cf.promos',4,'Promotions & Vouchers','setup','Setup',470,1,NULL),
(48,'rpt.cf_sales',4,'Coffee Sales Analysis','report','Coffee Reports',480,1,NULL),
(49,'rpt.cf_products',4,'Best and Least Sellers','report','Coffee Reports',490,1,NULL),
(50,'rpt.cf_discounts',4,'Discounts, Cancellations and Refunds','report','Coffee Reports',500,1,NULL),
(51,'rpt.cf_ingredients',4,'Ingredient Usage and Wastage','report','Coffee Reports',510,1,NULL),
(52,'rpt.cf_delivery',4,'Deliveries and COD','report','Coffee Reports',520,1,NULL),
(53,'rpt.cf_returning',4,'Customer Return Frequency','report','Coffee Reports',530,1,NULL),
(54,'bill.checkout',5,'Checkout','transaction','Operations',540,1,NULL),
(55,'bill.invoices',5,'Invoices','list','Operations',550,1,NULL),
(56,'bill.payments',5,'Collections & Verification','transaction','Operations',560,1,NULL),
(57,'bill.sessions',5,'Cashier Sessions','transaction','Operations',570,1,NULL),
(58,'bill.refunds',5,'Refunds','transaction','Operations',580,1,NULL),
(59,'bill.print',5,'Print Receipt','list','Operations',590,0,NULL),
(60,'rpt.bl_collections',5,'Collections by Method and Business','report','Billing Reports',600,1,NULL),
(61,'rpt.bl_consolidated',5,'Business Summary (Sales, Collections, Receivables)','report','Billing Reports',610,1,NULL),
(62,'rpt.bl_receivables',5,'Open Invoices by Business','report','Billing Reports',620,1,NULL),
(63,'rpt.bl_sessions',5,'Cashier Session Summary','report','Billing Reports',630,1,NULL),
(64,'crm.customers',6,'Customer Profiles','list','Customers',640,1,NULL),
(65,'crm.feedback',6,'Feedback & Complaints','list','Customers',650,1,NULL),
(66,'rpt.crm_activity',6,'Customer Activity Across Businesses','report','Customer Reports',660,1,NULL),
(67,'hr.employees',7,'Employees','list','Staff',670,1,NULL),
(68,'hr.schedule',7,'Shift Schedule','transaction','Staff',680,1,NULL),
(69,'hr.attendance',7,'Time Logs','transaction','Staff',690,1,NULL),
(70,'rpt.hr_attendance',7,'Attendance Summary','report','Staff Reports',700,1,NULL),
(71,'rpt.hr_performance',7,'Staff Activity and Commissions','report','Staff Reports',710,1,NULL),
(72,'ops.stock',8,'Stock Overview','center','Stock',720,1,NULL),
(73,'ops.usage',8,'Wastage & Other Usage','transaction','Stock',730,1,NULL),
(74,'ops.requests',8,'Purchase Requests','transaction','Stock',740,1,NULL),
(75,'ops.ledger',8,'Materials Ledger','center','Stock',750,1,NULL),
(76,'ops.tools',8,'Reusable Tools','list','Stock',760,1,NULL),
(77,'rpt.ops_low_stock',8,'Low Stock by Business','report','Stock Reports',770,1,NULL),
(78,'rpt.ops_consumption',8,'Materials Cost by Business and Source','report','Stock Reports',780,1,NULL),
(79,'mbs.businesses',17,'Businesses & Branches','setup','Setup',790,1,NULL),
(80,'mbs.settings',17,'Operations Settings','setup','Setup',800,1,NULL),
(81,'mbs.access',17,'Staff Business Access','setup','Setup',810,1,NULL),
(82,'coa.accounts',9,'Chart of Accounts','list','Lists',820,1,NULL),
(83,'coa.classes',9,'Class List','list','Lists',830,1,NULL),
(84,'coa.names',9,'Employees & Other Names','list','Lists',840,1,NULL),
(85,'coa.memorized_txns',9,'Memorized Transactions','list','Lists',850,1,NULL),
(86,'coa.budgets',9,'Set Up Budgets','setup','Setup',860,1,NULL),
(87,'coa.journal',9,'Make Journal Entries','transaction','Transactions',870,1,NULL),
(88,'coa.default_accounts',9,'Module Default Accounts','setup','Setup',880,1,NULL),
(89,'coa.lists',9,'Terms, Tax Codes & Other Lists','setup','Setup',890,1,NULL),
(90,'rpt.trial_balance',9,'Trial Balance','report','Reports',900,1,NULL),
(91,'rpt.trial_balance_class',9,'Trial Balance by Class','report','Reports',910,1,NULL),
(92,'rpt.balance_sheet',9,'Balance Sheet','report','Reports',920,1,NULL),
(93,'rpt.balance_sheet_class',9,'Balance Sheet by Class','report','Reports',930,1,NULL),
(94,'rpt.trial_balance_range',9,'Trial Balance by Date Range','report','Reports',940,1,NULL),
(95,'rpt.trial_balance_totals',9,'Trial Balance of Totals','report','Reports',950,1,NULL),
(96,'rpt.balance_sheet_range',9,'Balance Sheet by Date Range','report','Reports',960,1,NULL),
(97,'rpt.budget_income',9,'Income Statement vs Budget','report','Reports',970,1,NULL),
(98,'rpt.budget_balance',9,'Balance Sheet vs Budget','report','Reports',980,1,NULL),
(99,'rpt.income_statement',9,'Income Statement','report','Reports',990,1,NULL),
(100,'rpt.income_statement_class',9,'Income Statement by Class','report','Reports',1000,1,NULL);
INSERT INTO `pages` (`id`,`page_key`,`module_id`,`name`,`page_type`,`menu_group`,`sort_order`,`show_in_menu`,`description`) VALUES
(101,'rpt.cmp_is_month',9,'Comparative Income Statement by Month','report','Reports',1010,1,NULL),
(102,'rpt.cmp_is_quarter',9,'Comparative Income Statement by Quarter','report','Reports',1020,1,NULL),
(103,'rpt.cmp_is_year',9,'Comparative Income Statement by Year','report','Reports',1030,1,NULL),
(104,'rpt.cmp_is_custom',9,'Comparative Income Statement by Custom Range','report','Reports',1040,1,NULL),
(105,'rpt.cmp_bs_month',9,'Comparative Balance Sheet by Month','report','Reports',1050,1,NULL),
(106,'rpt.cmp_bs_quarter',9,'Comparative Balance Sheet by Quarter','report','Reports',1060,1,NULL),
(107,'rpt.cmp_bs_year',9,'Comparative Balance Sheet by Year','report','Reports',1070,1,NULL),
(108,'rpt.cmp_bs_custom',9,'Comparative Balance Sheet by Custom Date','report','Reports',1080,1,NULL),
(109,'rpt.cash_flow',9,'Statement of Cash Flows','report','Reports',1090,1,NULL),
(110,'rpt.cash_flow_class',9,'Statement of Cash Flows by Class','report','Reports',1100,1,NULL),
(111,'rpt.general_ledger',9,'General Ledger','report','Reports',1110,1,NULL),
(112,'rpt.subsidiary_ledger',9,'Subsidiary Ledger','report','Reports',1120,1,NULL),
(113,'rpt.schedule_of_accounts',9,'Schedule of Accounts','report','Reports',1130,1,NULL),
(114,'rpt.journal',9,'Journal','report','Reports',1140,1,NULL),
(115,'fa.register',10,'Fixed Asset Register','center','Transactions',1150,1,NULL),
(116,'fa.depreciation',10,'Run Depreciation','transaction','Transactions',1160,1,NULL),
(117,'fa.disposal',10,'Dispose of Assets','transaction','Transactions',1170,1,NULL),
(118,'fa.maintenance',10,'Asset Maintenance','transaction','Transactions',1180,1,NULL),
(119,'fa.pm',10,'Preventive Maintenance','transaction','Transactions',1190,1,NULL),
(120,'fa.categories',10,'Asset Categories','setup','Setup',1200,1,NULL),
(121,'fa.locations',10,'Asset Locations','setup','Setup',1210,1,NULL),
(122,'rpt.fa_register',10,'Fixed Asset Register Report','report','Reports',1220,1,NULL),
(123,'rpt.fa_schedule',10,'Depreciation Schedule by Asset','report','Reports',1230,1,NULL),
(124,'rpt.fa_by_category',10,'Depreciation by Category','report','Reports',1240,1,NULL),
(125,'rpt.fa_additions',10,'Additions and Disposals','report','Reports',1250,1,NULL),
(126,'rpt.fa_maint_history',10,'Maintenance History','report','Reports',1260,1,NULL),
(127,'rpt.fa_maint_cost',10,'Maintenance Cost by Asset','report','Reports',1270,1,NULL),
(128,'rpt.fa_maint_parts',10,'Spare Parts Used','report','Reports',1280,1,NULL),
(129,'rpt.fa_maint_labor',10,'Maintenance Labor','report','Reports',1290,1,NULL),
(130,'rpt.fa_pm_upcoming',10,'Upcoming Preventive Maintenance','report','Reports',1300,1,NULL),
(131,'rpt.fa_pm_log',10,'Completed Preventive Maintenance','report','Reports',1310,1,NULL),
(132,'cust.center',11,'Customer Center','center','Transactions',1320,1,NULL),
(133,'cust.estimates',11,'Create Estimates','transaction','Transactions',1330,1,NULL),
(134,'cust.sales_orders',11,'Create Sales Orders','transaction','Transactions',1340,1,NULL),
(135,'cust.invoices',11,'Create Invoices','transaction','Transactions',1350,1,NULL),
(136,'cust.batch_invoices',11,'Create Batch Invoices','transaction','Transactions',1360,1,NULL),
(137,'cust.sales_receipts',11,'Enter Sales Receipts','transaction','Transactions',1370,1,NULL),
(138,'cust.statement_charges',11,'Enter Statement Charges','transaction','Transactions',1380,1,NULL),
(139,'cust.statements',11,'Create Statements','transaction','Transactions',1390,1,NULL),
(140,'cust.finance_charges',11,'Assess Finance Charges','transaction','Transactions',1400,1,NULL),
(141,'cust.forecast',11,'Set Up Forecast','setup','Transactions',1410,1,NULL),
(142,'cust.payments',11,'Receive Payments','transaction','Transactions',1420,1,NULL),
(143,'cust.credit_memos',11,'Create Credit Memos/Refunds','transaction','Transactions',1430,1,NULL),
(144,'rpt.ar_aging_summary',11,'A/R Aging Summary','report','Customer and Receivables Reports',1440,1,NULL),
(145,'rpt.ar_aging_detail',11,'A/R Aging Detail','report','Customer and Receivables Reports',1450,1,NULL),
(146,'rpt.customer_balance_summary',11,'Customer Balance Summary','report','Customer and Receivables Reports',1460,1,NULL),
(147,'rpt.customer_balance_detail',11,'Customer Balance Detail','report','Customer and Receivables Reports',1470,1,NULL),
(148,'rpt.open_invoices',11,'Open Invoices','report','Customer and Receivables Reports',1480,1,NULL),
(149,'rpt.collections',11,'Collections Report','report','Customer and Receivables Reports',1490,1,NULL),
(150,'rpt.avg_days_summary',11,'Average Days to Pay Summary','report','Customer and Receivables Reports',1500,1,NULL),
(151,'rpt.avg_days_detail',11,'Average Days to Pay','report','Customer and Receivables Reports',1510,1,NULL),
(152,'rpt.ar_graph',11,'Accounts Receivable Graph','report','Customer and Receivables Reports',1520,1,NULL),
(153,'rpt.unbilled_costs',11,'Unbilled Cost by Job','report','Customer and Receivables Reports',1530,1,NULL),
(154,'rpt.txn_list_customer',11,'Transaction List by Customer','report','Customer and Receivables Reports',1540,1,NULL),
(155,'rpt.item_price_list',11,'Item Price List','report','Customer and Receivables Reports',1550,1,NULL),
(156,'rpt.sales_customer_summary',11,'Sales by Customer Summary','report','Sales Reports',1560,1,NULL),
(157,'rpt.forecast_vs_actual',11,'Forecast vs Actual by Customer','report','Sales Reports',1570,1,NULL),
(158,'rpt.sales_customer_detail',11,'Sales by Customer Detail','report','Sales Reports',1580,1,NULL),
(159,'rpt.income_customer_summary',11,'Income by Customer Summary','report','Sales Reports',1590,1,NULL),
(160,'rpt.income_customer_detail',11,'Income by Customer Detail','report','Sales Reports',1600,1,NULL),
(161,'rpt.sales_item_summary',11,'Sales by Item Summary','report','Sales Reports',1610,1,NULL),
(162,'rpt.sales_item_detail',11,'Sales by Item Detail','report','Sales Reports',1620,1,NULL),
(163,'rpt.sales_item_group',11,'Sales by Item Group','report','Sales Reports',1630,1,NULL),
(164,'rpt.sales_rep_summary',11,'Sales by Rep Summary','report','Sales Reports',1640,1,NULL),
(165,'rpt.sales_rep_detail',11,'Sales by Rep Detail','report','Sales Reports',1650,1,NULL),
(166,'rpt.inventory_sales_site',11,'Inventory Sales by Site','report','Sales Reports',1660,1,NULL),
(167,'rpt.sales_inv_movement',11,'Sales Report Through Inventory Movement','report','Sales Reports',1670,1,NULL),
(168,'rpt.pending_sales',11,'Pending Sales','report','Sales Reports',1680,1,NULL),
(169,'rpt.open_so_customer',11,'Open Sales Orders by Customer','report','Sales Reports',1690,1,NULL),
(170,'rpt.open_so_item',11,'Open Sales Orders by Item','report','Sales Reports',1700,1,NULL),
(171,'vend.center',12,'Vendor Center','center','Transactions',1710,1,NULL),
(172,'vend.bill_tracker',12,'Bill Tracker','center','Transactions',1720,1,NULL),
(173,'vend.bills',12,'Enter Bills','transaction','Transactions',1730,1,NULL),
(174,'vend.debit_memos',12,'Supplier Debit Memos','transaction','Transactions',1740,1,NULL),
(175,'vend.pay_bills',12,'Pay Bills','transaction','Transactions',1750,1,NULL),
(176,'vend.receipts',12,'Receipt Management','transaction','Transactions',1760,1,NULL),
(177,'vend.purchase_orders',12,'Create Purchase Orders','transaction','Transactions',1770,1,NULL),
(178,'vend.receive_bill',12,'Receive Items and Enter Bills','transaction','Transactions',1780,1,NULL),
(179,'vend.receive_items',12,'Receive Items','transaction','Transactions',1790,1,NULL),
(180,'vend.bill_received',12,'Enter Bill for Received Items','transaction','Transactions',1800,1,NULL),
(181,'vend.advances',12,'Advances to Suppliers','transaction','Transactions',1810,1,NULL),
(182,'rpt.ap_aging_summary',12,'A/P Aging Summary','report','Vendors and Payables Reports',1820,1,NULL),
(183,'rpt.ap_aging_detail',12,'A/P Aging Detail','report','Vendors and Payables Reports',1830,1,NULL),
(184,'rpt.vendor_balance_summary',12,'Vendor Balance Summary','report','Vendors and Payables Reports',1840,1,NULL),
(185,'rpt.vendor_balance_detail',12,'Vendor Balance Detail','report','Vendors and Payables Reports',1850,1,NULL),
(186,'rpt.unpaid_bills',12,'Unpaid Bills Detail','report','Vendors and Payables Reports',1860,1,NULL),
(187,'rpt.txn_list_vendor',12,'Transaction List by Vendor','report','Vendors and Payables Reports',1870,1,NULL),
(188,'rpt.vendor_contacts',12,'Vendor Contact List','report','Vendors and Payables Reports',1880,1,NULL),
(189,'rpt.expenses_vendor_summary',12,'Expenses by Vendor Summary','report','Vendors and Payables Reports',1890,1,NULL),
(190,'rpt.expenses_vendor_detail',12,'Expenses by Vendor Detail','report','Vendors and Payables Reports',1900,1,NULL),
(191,'rpt.vendor_advances',12,'Advances to Suppliers','report','Vendors and Payables Reports',1910,1,NULL),
(192,'inv.center',13,'Inventory Center','center','Transactions',1920,1,NULL),
(193,'inv.items',13,'Item List','list','Lists',1930,1,NULL),
(194,'inv.categories',13,'Category List','list','Lists',1940,1,NULL),
(195,'inv.sites',13,'Inventory Site List','list','Lists',1950,1,NULL),
(196,'inv.uom',13,'U/M Set List','list','Lists',1960,1,NULL),
(197,'inv.formulas',13,'Processing Formulas (Multi-Output BOM)','list','Lists',1970,1,NULL),
(198,'inv.transfers',13,'Transfer Inventory','transaction','Transactions',1980,1,NULL),
(199,'inv.adjust',13,'Adjust Quantity/Value on Hand','transaction','Transactions',1990,1,NULL),
(200,'inv.build',13,'Build Assemblies','transaction','Transactions',2000,1,NULL);
INSERT INTO `pages` (`id`,`page_key`,`module_id`,`name`,`page_type`,`menu_group`,`sort_order`,`show_in_menu`,`description`) VALUES
(201,'inv.process',13,'Disassemble / Process Items','transaction','Transactions',2010,1,NULL),
(202,'inv.physical_count',13,'Physical Inventory Count','transaction','Transactions',2020,1,NULL),
(203,'inv.change_prices',13,'Change Item Prices','transaction','Transactions',2030,1,NULL),
(204,'inv.set_prices',13,'Set Item Prices and Levels','transaction','Transactions',2040,1,NULL),
(205,'rpt.qoh_by_site',13,'Quantity on Hand by Site','report','Inventory Reports',2050,1,NULL),
(206,'rpt.inv_valuation_summary',13,'Inventory Valuation Summary','report','Inventory Reports',2060,1,NULL),
(207,'rpt.inv_valuation_site',13,'Inventory Valuation Summary by Site','report','Inventory Reports',2070,1,NULL),
(208,'rpt.inv_valuation_detail',13,'Inventory Valuation Detail','report','Inventory Reports',2080,1,NULL),
(209,'rpt.avg_cost_changes',13,'Average Cost Changes','report','Inventory Reports',2090,1,NULL),
(210,'rpt.stock_status_item',13,'Inventory Stock Status by Item','report','Inventory Reports',2100,1,NULL),
(211,'rpt.stock_status_vendor',13,'Inventory Stock Status by Vendor','report','Inventory Reports',2110,1,NULL),
(212,'rpt.stock_status_site',13,'Inventory Stock Status by Site','report','Inventory Reports',2120,1,NULL),
(213,'rpt.physical_worksheet',13,'Physical Inventory Worksheet','report','Inventory Reports',2130,1,NULL),
(214,'rpt.pending_builds',13,'Pending Builds','report','Inventory Reports',2140,1,NULL),
(215,'rpt.pending_builds_site',13,'Pending Builds by Site','report','Inventory Reports',2150,1,NULL),
(216,'rpt.processing_register',13,'Processing & Disassembly Register','report','Inventory Reports',2160,1,NULL),
(217,'rpt.coproduct_costs',13,'Co-product & By-product Cost Allocation','report','Inventory Reports',2170,1,NULL),
(218,'rpt.process_yield',13,'Processing Yield Analysis','report','Inventory Reports',2180,1,NULL),
(219,'rpt.negative_inventory',13,'Negative Inventory Listing','report','Inventory Reports',2190,1,NULL),
(220,'rpt.inv_no_movement',13,'No. of Days Inventory Has No Movement','report','Inventory Reports',2200,1,NULL),
(221,'rpt.inv_custom',13,'Customized Inventory Report','report','Inventory Reports',2210,1,NULL),
(222,'rpt.inv_movement_summary',13,'Inventory Movement Summary Report','report','Inventory Reports',2220,1,NULL),
(223,'rpt.inv_movement_detail',13,'Inventory Movement Detailed Report','report','Inventory Reports',2230,1,NULL),
(224,'rpt.inv_movement_txns',13,'Inventory Movement Transactions','report','Inventory Reports',2240,0,NULL),
(225,'pos.register',14,'POS Register','transaction','Transactions',2250,1,NULL),
(226,'pos.shifts',14,'Shifts, Cash Drops & Readings','transaction','Transactions',2260,1,NULL),
(227,'pos.receipts',14,'POS Receipts, Returns & Voids','transaction','Transactions',2270,1,NULL),
(228,'pos.approval_codes',14,'Approval Codes','transaction','Transactions',2280,1,NULL),
(229,'pos.terminals',14,'POS Terminals','setup','Setup',2290,1,NULL),
(230,'rpt.pos_sales_txn',14,'POS Sales by Transaction No. (detail)','report','Reports',2300,1,NULL),
(231,'rpt.pos_sales_item',14,'POS Sales by Item','report','Reports',2310,1,NULL),
(232,'rpt.pos_sales_item_group',14,'POS Sales by Item Group','report','Reports',2320,1,NULL),
(233,'rpt.pos_sales_category',14,'POS Sales by Category','report','Reports',2330,1,NULL),
(234,'rpt.pos_sales_cashier',14,'POS Sales by Cashier & Payment Method','report','Reports',2340,1,NULL),
(235,'rpt.pos_sales_payment',14,'POS Sales by Payment Method','report','Reports',2350,0,NULL),
(236,'rpt.pos_sales_hour',14,'POS Sales by Hour','report','Reports',2360,1,NULL),
(237,'rpt.pos_daily_summary',14,'POS Daily Sales Summary','report','Reports',2370,1,NULL),
(238,'rpt.pos_readings',14,'X- and Z-Reading Summary','report','Reports',2380,1,NULL),
(239,'rpt.pos_discount_log',14,'POS Discount Log','report','Reports',2390,1,NULL),
(240,'rpt.pos_void_log',14,'POS Void and Refund Log','report','Reports',2400,1,NULL),
(241,'rpt.pos_ending_inventory',14,'Ending Inventory - POS Cashier','report','Reports',2410,1,NULL),
(242,'bank.write_checks',15,'Write Checks','transaction','Transactions',2420,1,NULL),
(243,'bank.cash_voucher',15,'Cash Voucher','transaction','Transactions',2430,1,NULL),
(244,'bank.register',15,'Use Register','center','Transactions',2440,1,NULL),
(245,'bank.deposits',15,'Make Deposits','transaction','Transactions',2450,1,NULL),
(246,'bank.transfers',15,'Transfer Funds','transaction','Transactions',2460,1,NULL),
(247,'bank.reconcile',15,'Reconcile','transaction','Transactions',2470,1,NULL),
(248,'rpt.recon_summary',15,'Reconciliation Summary','report','Reports',2480,1,NULL),
(249,'rpt.recon_detail',15,'Reconciliation Detail','report','Reports',2490,1,NULL),
(250,'rpt.recon_discrepancy',15,'Reconciliation Discrepancy','report','Reports',2500,1,NULL),
(251,'rpt.check_register',15,'Check Register','report','Reports',2510,1,NULL),
(252,'bir.form_2307',16,'Print BIR Form 2307','transaction','Transactions',2520,1,NULL),
(253,'bir.wht_table',16,'Withholding Tax Table','setup','Setup',2530,1,NULL),
(254,'rpt.bir_wht_summary',16,'Summary of Taxes Withheld from Vendors/Suppliers','report','BIR Reports',2540,1,NULL),
(255,'rpt.bir_ewt_register',16,'Expanded Withholding Tax Register (1% / 2%)','report','BIR Reports',2550,1,NULL),
(256,'rpt.bir_remittance',16,'Withholding Tax Remittances (0619-E, 1601-EQ, 1600-VT)','report','BIR Reports',2560,1,NULL),
(257,'rpt.bir_vat_withholding',16,'VAT Withholding Register (1600-VT)','report','BIR Reports',2570,1,NULL),
(258,'rpt.bir_sales_register',16,'Output VAT / Sales Register','report','BIR Reports',2580,1,NULL),
(259,'rpt.bir_purchase_register',16,'Input VAT / Purchases Register','report','BIR Reports',2590,1,NULL),
(260,'rpt.bir_cvat_withheld',16,'Creditable VAT Withheld Schedule (2550Q Schedule 3)','report','BIR Reports',2600,1,NULL),
(261,'rpt.bir_2550q',16,'Quarterly VAT Return Worksheet (2550Q)','report','BIR Reports',2610,1,NULL),
(262,'admin.users',18,'User Accounts','admin','Setup',2620,1,NULL),
(263,'admin.roles',18,'User Role Configuration','admin','Setup',2630,1,NULL),
(264,'admin.page_access',18,'Page Access Configuration','admin','Setup',2640,1,NULL),
(265,'admin.effective_access',18,'Effective Access (View as User)','admin','Setup',2650,1,NULL),
(266,'admin.settings',18,'Company, Security & Closing Date','admin','Setup',2660,1,NULL),
(267,'admin.utilities',18,'Utilities: Verify & Rebuild Data','admin','Setup',2670,1,NULL),
(268,'admin.import',18,'Import from CSV','admin','Utilities',2680,1,NULL),
(269,'admin.backup',18,'Backup & Restore','admin','Utilities',2690,1,NULL),
(270,'admin.multi_company',18,'Multi-Company Setup','admin','Setup',2700,1,NULL),
(271,'admin.audit_trail',18,'Audit Trail','report','Audit Reports',2710,1,NULL),
(272,'admin.txn_history',18,'Transaction History','report','Audit Reports',2720,1,NULL),
(273,'rpt.voided_deleted_summary',18,'Voided and Deleted Transactions Summary','report','Audit Reports',2730,1,NULL),
(274,'rpt.voided_deleted_detail',18,'Voided and Deleted Transactions Detail','report','Audit Reports',2740,1,NULL),
(275,'rpt.user_activity',18,'User Activity','report','Audit Reports',2750,1,NULL),
(276,'rpt.login_history',18,'Login History','report','Audit Reports',2760,1,NULL),
(277,'rpt.user_access',18,'User Access and Permission Changes','report','Audit Reports',2770,1,NULL),
(278,'company.profile',19,'Company Profile & Code','admin','Company',2780,1,NULL),
(279,'company.users',19,'Employees & Users','admin','Company',2790,1,NULL),
(280,'company.join_requests',19,'Join Requests','admin','Company',2800,1,NULL);

-- role_page_access (611 rows)
INSERT INTO `role_page_access` (`role_id`,`page_id`,`allowed`,`can_create`,`can_edit`,`can_delete`,`can_print`,`can_approve`) VALUES
(2,1,1,0,0,0,1,0),
(2,2,1,0,0,0,1,0),
(2,3,1,0,0,0,1,0),
(2,4,1,0,0,0,1,0),
(2,5,1,0,0,0,1,0),
(2,6,1,0,0,0,1,0),
(2,7,1,0,0,0,1,0),
(2,8,1,0,0,0,1,0),
(2,9,1,1,1,1,1,1),
(2,10,1,1,1,1,1,1),
(2,11,1,1,1,1,1,1),
(2,12,1,1,1,1,1,1),
(2,13,1,1,1,1,1,1),
(2,14,1,1,1,1,1,1),
(2,15,1,1,1,1,1,1),
(2,16,1,1,1,1,1,1),
(2,17,1,0,0,0,1,0),
(2,18,1,0,0,0,1,0),
(2,19,1,0,0,0,1,0),
(2,20,1,0,0,0,1,0),
(2,21,1,0,0,0,1,0),
(2,22,1,0,0,0,1,0),
(2,23,1,0,0,0,1,0),
(2,24,1,0,0,0,1,0),
(2,25,1,1,1,1,1,1),
(2,26,1,1,1,1,1,1),
(2,27,1,1,1,1,1,1),
(2,28,1,1,1,1,1,1),
(2,29,1,1,1,1,1,1),
(2,30,1,1,1,1,1,1),
(2,31,1,0,0,0,1,0),
(2,32,1,0,0,0,1,0),
(2,33,1,0,0,0,1,0),
(2,34,1,0,0,0,1,0),
(2,35,1,0,0,0,1,0),
(2,36,1,0,0,0,1,0),
(2,37,1,0,0,0,1,0),
(2,38,1,0,0,0,1,0),
(2,39,1,1,1,1,1,1),
(2,40,1,1,1,1,1,1),
(2,41,1,1,1,1,1,1),
(2,42,1,1,1,1,1,1),
(2,43,1,1,1,1,1,1),
(2,44,1,1,1,1,1,1),
(2,45,1,1,1,1,1,1),
(2,46,1,1,1,1,1,1),
(2,47,1,1,1,1,1,1),
(2,48,1,0,0,0,1,0),
(2,49,1,0,0,0,1,0),
(2,50,1,0,0,0,1,0),
(2,51,1,0,0,0,1,0),
(2,52,1,0,0,0,1,0),
(2,53,1,0,0,0,1,0),
(2,54,1,1,1,1,1,1),
(2,55,1,1,1,1,1,1),
(2,56,1,1,1,1,1,1),
(2,57,1,1,1,1,1,1),
(2,58,1,1,1,1,1,1),
(2,59,1,1,1,1,1,1),
(2,60,1,0,0,0,1,0),
(2,61,1,0,0,0,1,0),
(2,62,1,0,0,0,1,0),
(2,63,1,0,0,0,1,0),
(2,64,1,1,1,1,1,1),
(2,65,1,1,1,1,1,1),
(2,66,1,0,0,0,1,0),
(2,67,1,1,1,1,1,1),
(2,68,1,1,1,1,1,1),
(2,69,1,1,1,1,1,1),
(2,70,1,0,0,0,1,0),
(2,71,1,0,0,0,1,0),
(2,72,1,1,1,1,1,1),
(2,73,1,1,1,1,1,1),
(2,74,1,1,1,1,1,1),
(2,75,1,1,1,1,1,1),
(2,76,1,1,1,1,1,1),
(2,77,1,0,0,0,1,0),
(2,78,1,0,0,0,1,0),
(2,79,1,0,0,0,1,0),
(2,80,1,0,0,0,1,0),
(2,100,1,0,0,0,1,0),
(2,177,1,0,0,0,1,0),
(2,179,1,1,1,0,1,0),
(2,192,1,0,0,0,1,0),
(2,193,1,0,0,0,1,0),
(2,202,1,0,0,0,1,0),
(2,205,1,0,0,0,1,0),
(2,212,1,0,0,0,1,0),
(3,1,1,0,0,0,1,0),
(3,2,1,0,0,0,1,0),
(3,3,1,0,0,0,1,0),
(3,4,1,0,0,0,1,0),
(3,5,1,0,0,0,1,0),
(3,6,1,0,0,0,1,0),
(3,7,1,0,0,0,1,0),
(3,8,1,0,0,0,1,0),
(3,17,1,0,0,0,1,0),
(3,18,1,0,0,0,1,0),
(3,19,1,0,0,0,1,0),
(3,20,1,0,0,0,1,0);
INSERT INTO `role_page_access` (`role_id`,`page_id`,`allowed`,`can_create`,`can_edit`,`can_delete`,`can_print`,`can_approve`) VALUES
(3,21,1,0,0,0,1,0),
(3,22,1,0,0,0,1,0),
(3,23,1,0,0,0,1,0),
(3,24,1,0,0,0,1,0),
(3,31,1,0,0,0,1,0),
(3,32,1,0,0,0,1,0),
(3,33,1,0,0,0,1,0),
(3,34,1,0,0,0,1,0),
(3,35,1,0,0,0,1,0),
(3,36,1,0,0,0,1,0),
(3,37,1,0,0,0,1,0),
(3,38,1,0,0,0,1,0),
(3,48,1,0,0,0,1,0),
(3,49,1,0,0,0,1,0),
(3,50,1,0,0,0,1,0),
(3,51,1,0,0,0,1,0),
(3,52,1,0,0,0,1,0),
(3,53,1,0,0,0,1,0),
(3,55,1,0,0,0,1,0),
(3,56,1,0,0,0,1,0),
(3,57,1,0,0,0,1,1),
(3,58,1,0,0,0,1,0),
(3,59,1,0,0,0,1,0),
(3,60,1,0,0,0,1,0),
(3,61,1,0,0,0,1,0),
(3,62,1,0,0,0,1,0),
(3,63,1,0,0,0,1,0),
(3,64,1,0,0,0,1,0),
(3,72,1,0,0,0,1,0),
(3,75,1,0,0,0,1,0),
(3,77,1,0,0,0,1,0),
(3,78,1,0,0,0,1,0),
(3,82,1,1,1,1,1,0),
(3,83,1,1,1,1,1,0),
(3,84,1,1,1,1,1,0),
(3,85,1,1,1,1,1,0),
(3,86,1,1,1,1,1,0),
(3,87,1,1,1,1,1,0),
(3,88,1,1,1,1,1,0),
(3,89,1,1,1,1,1,0),
(3,90,1,1,1,1,1,0),
(3,91,1,1,1,1,1,0),
(3,92,1,1,1,1,1,0),
(3,93,1,1,1,1,1,0),
(3,94,1,1,1,1,1,0),
(3,95,1,1,1,1,1,0),
(3,96,1,1,1,1,1,0),
(3,97,1,1,1,1,1,0),
(3,98,1,1,1,1,1,0),
(3,99,1,1,1,1,1,0),
(3,100,1,1,1,1,1,0),
(3,101,1,1,1,1,1,0),
(3,102,1,1,1,1,1,0),
(3,103,1,1,1,1,1,0),
(3,104,1,1,1,1,1,0),
(3,105,1,1,1,1,1,0),
(3,106,1,1,1,1,1,0),
(3,107,1,1,1,1,1,0),
(3,108,1,1,1,1,1,0),
(3,109,1,1,1,1,1,0),
(3,110,1,1,1,1,1,0),
(3,111,1,1,1,1,1,0),
(3,112,1,1,1,1,1,0),
(3,113,1,1,1,1,1,0),
(3,114,1,1,1,1,1,0),
(3,115,1,1,1,1,1,0),
(3,116,1,1,1,1,1,0),
(3,117,1,1,1,1,1,0),
(3,118,1,1,1,1,1,0),
(3,119,1,1,1,1,1,0),
(3,120,1,1,1,1,1,0),
(3,121,1,1,1,1,1,0),
(3,122,1,1,1,1,1,0),
(3,123,1,1,1,1,1,0),
(3,124,1,1,1,1,1,0),
(3,125,1,1,1,1,1,0),
(3,126,1,1,1,1,1,0),
(3,127,1,1,1,1,1,0),
(3,128,1,1,1,1,1,0),
(3,129,1,1,1,1,1,0),
(3,130,1,1,1,1,1,0),
(3,131,1,1,1,1,1,0),
(3,132,1,1,1,0,1,0),
(3,133,1,1,1,0,1,0),
(3,134,1,1,1,0,1,0),
(3,135,1,1,1,0,1,0),
(3,136,1,1,1,0,1,0),
(3,137,1,1,1,0,1,0),
(3,138,1,1,1,0,1,0),
(3,139,1,1,1,0,1,0),
(3,140,1,1,1,0,1,0),
(3,141,1,1,1,0,1,0),
(3,142,1,1,1,0,1,0),
(3,143,1,1,1,0,1,0),
(3,144,1,1,1,0,1,0),
(3,145,1,1,1,0,1,0),
(3,146,1,1,1,0,1,0),
(3,147,1,1,1,0,1,0),
(3,148,1,1,1,0,1,0),
(3,149,1,1,1,0,1,0);
INSERT INTO `role_page_access` (`role_id`,`page_id`,`allowed`,`can_create`,`can_edit`,`can_delete`,`can_print`,`can_approve`) VALUES
(3,150,1,1,1,0,1,0),
(3,151,1,1,1,0,1,0),
(3,152,1,1,1,0,1,0),
(3,153,1,1,1,0,1,0),
(3,154,1,1,1,0,1,0),
(3,155,1,1,1,0,1,0),
(3,156,1,1,1,0,1,0),
(3,157,1,1,1,0,1,0),
(3,158,1,1,1,0,1,0),
(3,159,1,1,1,0,1,0),
(3,160,1,1,1,0,1,0),
(3,161,1,1,1,0,1,0),
(3,162,1,1,1,0,1,0),
(3,163,1,1,1,0,1,0),
(3,164,1,1,1,0,1,0),
(3,165,1,1,1,0,1,0),
(3,166,1,1,1,0,1,0),
(3,167,1,1,1,0,1,0),
(3,168,1,1,1,0,1,0),
(3,169,1,1,1,0,1,0),
(3,170,1,1,1,0,1,0),
(3,171,1,1,1,0,1,0),
(3,172,1,1,1,0,1,0),
(3,173,1,1,1,0,1,0),
(3,174,1,1,1,0,1,0),
(3,175,1,1,1,0,1,0),
(3,176,1,1,1,0,1,0),
(3,177,1,1,1,0,1,0),
(3,178,1,1,1,0,1,0),
(3,179,1,1,1,0,1,0),
(3,180,1,1,1,0,1,0),
(3,181,1,1,1,0,1,0),
(3,182,1,1,1,0,1,0),
(3,183,1,1,1,0,1,0),
(3,184,1,1,1,0,1,0),
(3,185,1,1,1,0,1,0),
(3,186,1,1,1,0,1,0),
(3,187,1,1,1,0,1,0),
(3,188,1,1,1,0,1,0),
(3,189,1,1,1,0,1,0),
(3,190,1,1,1,0,1,0),
(3,191,1,1,1,0,1,0),
(3,192,1,0,0,0,1,0),
(3,193,1,0,0,0,1,0),
(3,199,1,1,1,0,1,0),
(3,205,1,0,0,0,1,0),
(3,206,1,0,0,0,1,0),
(3,207,1,0,0,0,1,0),
(3,208,1,0,0,0,1,0),
(3,209,1,0,0,0,1,0),
(3,210,1,0,0,0,1,0),
(3,211,1,0,0,0,1,0),
(3,212,1,0,0,0,1,0),
(3,213,1,0,0,0,1,0),
(3,214,1,0,0,0,1,0),
(3,215,1,0,0,0,1,0),
(3,216,1,0,0,0,1,0),
(3,217,1,0,0,0,1,0),
(3,218,1,0,0,0,1,0),
(3,219,1,0,0,0,1,0),
(3,220,1,0,0,0,1,0),
(3,221,1,0,0,0,1,0),
(3,222,1,0,0,0,1,0),
(3,223,1,0,0,0,1,0),
(3,224,1,0,0,0,1,0),
(3,242,1,1,1,1,1,0),
(3,243,1,1,1,1,1,0),
(3,244,1,1,1,1,1,0),
(3,245,1,1,1,1,1,0),
(3,246,1,1,1,1,1,0),
(3,247,1,1,1,1,1,0),
(3,248,1,1,1,1,1,0),
(3,249,1,1,1,1,1,0),
(3,250,1,1,1,1,1,0),
(3,251,1,1,1,1,1,0),
(3,252,1,1,1,1,1,0),
(3,253,1,1,1,1,1,0),
(3,254,1,1,1,1,1,0),
(3,255,1,1,1,1,1,0),
(3,256,1,1,1,1,1,0),
(3,257,1,1,1,1,1,0),
(3,258,1,1,1,1,1,0),
(3,259,1,1,1,1,1,0),
(3,260,1,1,1,1,1,0),
(3,261,1,1,1,1,1,0),
(3,267,1,0,0,0,1,0),
(4,1,1,0,0,0,1,0),
(4,2,1,0,0,0,1,0),
(4,3,1,0,0,0,1,0),
(4,4,1,0,0,0,1,0),
(4,5,1,0,0,0,1,0),
(4,6,1,0,0,0,1,0),
(4,7,1,0,0,0,1,0),
(4,8,1,0,0,0,1,0),
(4,9,1,0,0,0,1,0),
(4,10,1,0,0,0,1,0),
(4,11,1,0,0,0,1,0),
(4,12,1,0,0,0,1,0),
(4,13,1,0,0,0,1,0),
(4,14,1,0,0,0,1,0);
INSERT INTO `role_page_access` (`role_id`,`page_id`,`allowed`,`can_create`,`can_edit`,`can_delete`,`can_print`,`can_approve`) VALUES
(4,15,1,0,0,0,1,0),
(4,16,1,0,0,0,1,0),
(4,17,1,0,0,0,1,0),
(4,18,1,0,0,0,1,0),
(4,19,1,0,0,0,1,0),
(4,20,1,0,0,0,1,0),
(4,21,1,0,0,0,1,0),
(4,22,1,0,0,0,1,0),
(4,23,1,0,0,0,1,0),
(4,24,1,0,0,0,1,0),
(4,25,1,0,0,0,1,0),
(4,26,1,0,0,0,1,0),
(4,27,1,0,0,0,1,0),
(4,28,1,0,0,0,1,0),
(4,29,1,0,0,0,1,0),
(4,30,1,0,0,0,1,0),
(4,31,1,0,0,0,1,0),
(4,32,1,0,0,0,1,0),
(4,33,1,0,0,0,1,0),
(4,34,1,0,0,0,1,0),
(4,35,1,0,0,0,1,0),
(4,36,1,0,0,0,1,0),
(4,37,1,0,0,0,1,0),
(4,38,1,0,0,0,1,0),
(4,40,1,0,0,0,1,0),
(4,41,1,0,0,0,1,0),
(4,42,1,0,0,0,1,0),
(4,43,1,0,0,0,1,0),
(4,44,1,0,0,0,1,0),
(4,45,1,0,0,0,1,0),
(4,46,1,0,0,0,1,0),
(4,47,1,0,0,0,1,0),
(4,48,1,0,0,0,1,0),
(4,49,1,0,0,0,1,0),
(4,50,1,0,0,0,1,0),
(4,51,1,0,0,0,1,0),
(4,52,1,0,0,0,1,0),
(4,53,1,0,0,0,1,0),
(4,55,1,0,0,0,1,0),
(4,56,1,0,0,0,1,0),
(4,57,1,0,0,0,1,0),
(4,58,1,0,0,0,1,0),
(4,59,1,0,0,0,1,0),
(4,60,1,0,0,0,1,0),
(4,61,1,0,0,0,1,0),
(4,62,1,0,0,0,1,0),
(4,63,1,0,0,0,1,0),
(4,64,1,0,0,0,1,0),
(4,65,1,0,0,0,1,0),
(4,66,1,0,0,0,1,0),
(4,67,1,0,0,0,1,0),
(4,68,1,0,0,0,1,0),
(4,69,1,0,0,0,1,0),
(4,70,1,0,0,0,1,0),
(4,71,1,0,0,0,1,0),
(4,72,1,0,0,0,1,0),
(4,73,1,0,0,0,1,0),
(4,74,1,0,0,0,1,0),
(4,75,1,0,0,0,1,0),
(4,76,1,0,0,0,1,0),
(4,77,1,0,0,0,1,0),
(4,78,1,0,0,0,1,0),
(4,79,1,0,0,0,1,0),
(4,80,1,0,0,0,1,0),
(4,82,1,0,0,0,1,0),
(4,83,1,0,0,0,1,0),
(4,84,1,0,0,0,1,0),
(4,85,1,0,0,0,1,0),
(4,86,1,0,0,0,1,0),
(4,87,1,0,0,0,1,0),
(4,88,1,0,0,0,1,0),
(4,89,1,0,0,0,1,0),
(4,90,1,0,0,0,1,0),
(4,91,1,0,0,0,1,0),
(4,92,1,0,0,0,1,0),
(4,93,1,0,0,0,1,0),
(4,94,1,0,0,0,1,0),
(4,95,1,0,0,0,1,0),
(4,96,1,0,0,0,1,0),
(4,97,1,0,0,0,1,0),
(4,98,1,0,0,0,1,0),
(4,99,1,0,0,0,1,0),
(4,100,1,0,0,0,1,0),
(4,101,1,0,0,0,1,0),
(4,102,1,0,0,0,1,0),
(4,103,1,0,0,0,1,0),
(4,104,1,0,0,0,1,0),
(4,105,1,0,0,0,1,0),
(4,106,1,0,0,0,1,0),
(4,107,1,0,0,0,1,0),
(4,108,1,0,0,0,1,0),
(4,109,1,0,0,0,1,0),
(4,110,1,0,0,0,1,0),
(4,111,1,0,0,0,1,0),
(4,112,1,0,0,0,1,0),
(4,113,1,0,0,0,1,0),
(4,114,1,0,0,0,1,0),
(4,115,1,0,0,0,1,0),
(4,116,1,0,0,0,1,0),
(4,117,1,0,0,0,1,0);
INSERT INTO `role_page_access` (`role_id`,`page_id`,`allowed`,`can_create`,`can_edit`,`can_delete`,`can_print`,`can_approve`) VALUES
(4,118,1,0,0,0,1,0),
(4,119,1,0,0,0,1,0),
(4,120,1,0,0,0,1,0),
(4,121,1,0,0,0,1,0),
(4,122,1,0,0,0,1,0),
(4,123,1,0,0,0,1,0),
(4,124,1,0,0,0,1,0),
(4,125,1,0,0,0,1,0),
(4,126,1,0,0,0,1,0),
(4,127,1,0,0,0,1,0),
(4,128,1,0,0,0,1,0),
(4,129,1,0,0,0,1,0),
(4,130,1,0,0,0,1,0),
(4,131,1,0,0,0,1,0),
(4,132,1,0,0,0,1,0),
(4,133,1,0,0,0,1,0),
(4,134,1,0,0,0,1,0),
(4,135,1,0,0,0,1,0),
(4,137,1,0,0,0,1,0),
(4,138,1,0,0,0,1,0),
(4,139,1,0,0,0,1,0),
(4,140,1,0,0,0,1,0),
(4,141,1,0,0,0,1,0),
(4,143,1,0,0,0,1,0),
(4,144,1,0,0,0,1,0),
(4,145,1,0,0,0,1,0),
(4,146,1,0,0,0,1,0),
(4,147,1,0,0,0,1,0),
(4,148,1,0,0,0,1,0),
(4,149,1,0,0,0,1,0),
(4,150,1,0,0,0,1,0),
(4,151,1,0,0,0,1,0),
(4,152,1,0,0,0,1,0),
(4,153,1,0,0,0,1,0),
(4,154,1,0,0,0,1,0),
(4,155,1,0,0,0,1,0),
(4,156,1,0,0,0,1,0),
(4,157,1,0,0,0,1,0),
(4,158,1,0,0,0,1,0),
(4,159,1,0,0,0,1,0),
(4,160,1,0,0,0,1,0),
(4,161,1,0,0,0,1,0),
(4,162,1,0,0,0,1,0),
(4,163,1,0,0,0,1,0),
(4,164,1,0,0,0,1,0),
(4,165,1,0,0,0,1,0),
(4,166,1,0,0,0,1,0),
(4,167,1,0,0,0,1,0),
(4,168,1,0,0,0,1,0),
(4,169,1,0,0,0,1,0),
(4,170,1,0,0,0,1,0),
(4,171,1,0,0,0,1,0),
(4,172,1,0,0,0,1,0),
(4,173,1,0,0,0,1,0),
(4,174,1,0,0,0,1,0),
(4,176,1,0,0,0,1,0),
(4,177,1,0,0,0,1,0),
(4,182,1,0,0,0,1,0),
(4,183,1,0,0,0,1,0),
(4,184,1,0,0,0,1,0),
(4,185,1,0,0,0,1,0),
(4,186,1,0,0,0,1,0),
(4,187,1,0,0,0,1,0),
(4,188,1,0,0,0,1,0),
(4,189,1,0,0,0,1,0),
(4,190,1,0,0,0,1,0),
(4,191,1,0,0,0,1,0),
(4,192,1,0,0,0,1,0),
(4,193,1,0,0,0,1,0),
(4,194,1,0,0,0,1,0),
(4,195,1,0,0,0,1,0),
(4,196,1,0,0,0,1,0),
(4,197,1,0,0,0,1,0),
(4,198,1,0,0,0,1,0),
(4,200,1,0,0,0,1,0),
(4,201,1,0,0,0,1,0),
(4,202,1,0,0,0,1,0),
(4,203,1,0,0,0,1,0),
(4,204,1,0,0,0,1,0),
(4,205,1,0,0,0,1,0),
(4,206,1,0,0,0,1,0),
(4,207,1,0,0,0,1,0),
(4,208,1,0,0,0,1,0),
(4,209,1,0,0,0,1,0),
(4,210,1,0,0,0,1,0),
(4,211,1,0,0,0,1,0),
(4,212,1,0,0,0,1,0),
(4,213,1,0,0,0,1,0),
(4,214,1,0,0,0,1,0),
(4,215,1,0,0,0,1,0),
(4,216,1,0,0,0,1,0),
(4,217,1,0,0,0,1,0),
(4,218,1,0,0,0,1,0),
(4,219,1,0,0,0,1,0),
(4,220,1,0,0,0,1,0),
(4,221,1,0,0,0,1,0),
(4,222,1,0,0,0,1,0),
(4,223,1,0,0,0,1,0),
(4,224,1,0,0,0,1,0),
(4,227,1,0,0,0,1,0);
INSERT INTO `role_page_access` (`role_id`,`page_id`,`allowed`,`can_create`,`can_edit`,`can_delete`,`can_print`,`can_approve`) VALUES
(4,228,1,0,0,0,1,0),
(4,229,1,0,0,0,1,0),
(4,230,1,0,0,0,1,0),
(4,231,1,0,0,0,1,0),
(4,232,1,0,0,0,1,0),
(4,233,1,0,0,0,1,0),
(4,234,1,0,0,0,1,0),
(4,235,1,0,0,0,1,0),
(4,236,1,0,0,0,1,0),
(4,237,1,0,0,0,1,0),
(4,238,1,0,0,0,1,0),
(4,239,1,0,0,0,1,0),
(4,240,1,0,0,0,1,0),
(4,241,1,0,0,0,1,0),
(4,242,1,0,0,0,1,0),
(4,243,1,0,0,0,1,0),
(4,244,1,0,0,0,1,0),
(4,247,1,0,0,0,1,0),
(4,248,1,0,0,0,1,0),
(4,249,1,0,0,0,1,0),
(4,250,1,0,0,0,1,0),
(4,251,1,0,0,0,1,0),
(4,252,1,0,0,0,1,0),
(4,253,1,0,0,0,1,0),
(4,254,1,0,0,0,1,0),
(4,255,1,0,0,0,1,0),
(4,256,1,0,0,0,1,0),
(4,257,1,0,0,0,1,0),
(4,258,1,0,0,0,1,0),
(4,259,1,0,0,0,1,0),
(4,260,1,0,0,0,1,0),
(4,261,1,0,0,0,1,0),
(4,271,1,0,0,0,1,0),
(4,272,1,0,0,0,1,0),
(4,273,1,0,0,0,1,0),
(4,274,1,0,0,0,1,0),
(4,275,1,0,0,0,1,0),
(4,276,1,0,0,0,1,0),
(4,277,1,0,0,0,1,0),
(5,1,1,0,0,0,1,0),
(5,69,1,1,0,0,0,0),
(5,72,1,1,1,0,1,0),
(5,73,1,1,1,0,1,0),
(5,74,1,1,1,0,1,0),
(5,75,1,1,1,0,1,0),
(5,76,1,1,1,0,1,0),
(5,77,1,1,1,0,1,0),
(5,78,1,1,1,0,1,0),
(5,177,1,0,0,0,1,0),
(5,179,1,1,1,0,1,0),
(5,192,1,0,0,0,1,0),
(5,193,1,1,1,0,1,0),
(5,195,1,0,0,0,1,0),
(5,196,1,0,0,0,1,0),
(5,198,1,1,1,0,1,0),
(5,199,1,1,1,0,1,0),
(5,202,1,0,0,0,1,0),
(5,205,1,0,0,0,1,0),
(5,210,1,0,0,0,1,0),
(5,212,1,0,0,0,1,0),
(5,213,1,0,0,0,1,0),
(5,222,1,0,0,0,1,0),
(5,223,1,0,0,0,1,0),
(5,224,1,0,0,0,1,0),
(6,1,1,0,0,0,0,0),
(6,9,1,0,0,0,1,0),
(6,10,1,0,0,0,1,0),
(6,11,1,1,1,0,1,0),
(6,25,1,0,0,0,1,0),
(6,26,1,0,0,0,1,0),
(6,39,1,1,1,0,1,0),
(6,40,1,0,0,0,1,0),
(6,41,1,1,1,0,1,0),
(6,42,1,0,0,0,1,0),
(6,54,1,1,0,0,1,0),
(6,55,1,0,0,0,1,0),
(6,56,1,1,0,0,1,0),
(6,57,1,1,0,0,1,0),
(6,58,1,1,0,0,0,0),
(6,59,1,0,0,0,1,0),
(6,60,1,0,0,0,1,0),
(6,64,1,1,0,0,1,0),
(6,68,1,0,0,0,0,0),
(6,69,1,1,0,0,0,0),
(7,1,1,0,0,0,0,0),
(7,9,1,1,1,0,1,0),
(7,10,1,1,1,0,1,0),
(7,11,1,1,1,0,1,0),
(7,12,1,1,1,0,1,0),
(7,13,1,0,0,0,1,0),
(7,15,1,0,0,0,1,0),
(7,59,1,0,0,0,1,0),
(7,64,1,1,0,0,1,0),
(7,68,1,0,0,0,0,0),
(7,69,1,1,0,0,0,0),
(8,1,1,0,0,0,0,0),
(8,25,1,1,1,0,1,0),
(8,26,1,1,1,0,1,0),
(8,27,1,1,1,0,1,0),
(8,59,1,0,0,0,1,0);
INSERT INTO `role_page_access` (`role_id`,`page_id`,`allowed`,`can_create`,`can_edit`,`can_delete`,`can_print`,`can_approve`) VALUES
(8,64,1,1,0,0,1,0),
(8,68,1,0,0,0,0,0),
(8,69,1,1,0,0,0,0),
(9,1,1,0,0,0,0,0),
(9,40,1,1,1,0,1,0),
(9,41,1,0,1,0,1,0),
(9,44,1,0,0,0,1,0),
(9,68,1,0,0,0,0,0),
(9,69,1,1,0,0,0,0),
(10,43,1,1,1,0,1,0),
(10,69,1,1,0,0,0,0);

-- role_special_permissions (23 rows)
INSERT INTO `role_special_permissions` (`role_id`,`perm_key`,`perm_value`) VALUES
(2,'credit_limit_override','1'),
(2,'max_amount','50000'),
(2,'max_discount_pct','30'),
(2,'max_price_override_pct','20'),
(2,'view_costs','1'),
(3,'coa_changes','1'),
(3,'design_reports','1'),
(3,'max_amount',''),
(3,'view_bank_balances','1'),
(3,'view_costs','1'),
(4,'view_bank_balances','1'),
(4,'view_costs','1'),
(5,'max_amount','20000'),
(5,'view_costs','1'),
(6,'max_amount','5000'),
(6,'max_discount_pct','10'),
(6,'view_costs','0'),
(7,'max_discount_pct','5'),
(7,'view_costs','0'),
(8,'max_discount_pct','0'),
(8,'view_costs','0'),
(9,'view_costs','0'),
(10,'view_costs','0');

-- audit_trail (1 rows)
INSERT INTO `audit_trail` (`id`,`created_at`,`user_id`,`username`,`user_roles`,`ip_address`,`workstation`,`site_id`,`terminal_id`,`module`,`page_key`,`action`,`record_type`,`record_id`,`record_ref`,`amount`,`changes`,`snapshot`,`reason`,`approved_by`) VALUES
(1,'2026-11-05 17:36:47',1,'admin','Administrator','cli','CLI',NULL,NULL,'admin','admin.multi_company','multi_company_setup','company',1,'Clubhouse Sports & Leisure Hub',NULL,NULL,NULL,'Registered as Company 1 of the platform. Company Owner: admin. Super Admin: superadmin.',NULL);

-- sequences (38 rows)
INSERT INTO `sequences` (`seq_key`,`prefix`,`next_no`,`pad`) VALUES
('adjustment','ADJ-',1,6),
('advance_apply','AAP-',1,5),
('asset','FA-',1,5),
('bill','BILL-',1,5),
('bl_receipt','OR-',1,6),
('bl_refund','RF-',1,5),
('bl_session','CS-',1,5),
('bl_visit','VS-',1,5),
('build','BLD-',1,5),
('cash_voucher','CAV-',1,5),
('cf_order','CF-',1,6),
('cf_remit','RM-',1,5),
('check','',2001,4),
('credit_memo','CM-',1,5),
('cw_job','CW-',1,6),
('debit_memo','DM-',1,5),
('deposit','DEP-',1,5),
('estimate','EST-',1,5),
('finance_charge','FC-',1,5),
('inv_transfer','IT-',1,5),
('invoice','INV-',1,6),
('item_receipt','IR-',1,5),
('journal','JE-',1,5),
('maintenance','MNT-',1,5),
('ops_pr','PR-',1,5),
('ops_usage','WU-',1,5),
('payment','PMT-',1,6),
('pb_member','MEM-',1,5),
('pb_rental','RNT-',1,5),
('pb_reservation','PB-',1,6),
('pos','POS-',1,6),
('processing','PRC-',1,5),
('purchase_order','PO-',1,5),
('sales_order','SO-',1,5),
('sales_receipt','SR-',1,5),
('statement_charge','SC-',1,5),
('transfer','TRF-',1,5),
('vendor_advance','ADV-',1,5);

-- accounts (90 rows)
INSERT INTO `accounts` (`id`,`code`,`name`,`account_type`,`category`,`normal_balance`,`parent_id`,`description`,`bank_account_no`,`with_sl`,`is_active`,`is_system`,`created_at`,`updated_at`) VALUES
(1,'1000','Cash','Bank','Asset','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(2,'1001','Cash on Hand - Cashier Drawers','Bank','Asset','Debit',1,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(3,'1005','Petty Cash Fund','Bank','Asset','Debit',1,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(4,'1010','Cash in Bank - BDO Current','Bank','Asset','Debit',1,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(5,'1020','Cash in Bank - BPI Savings','Bank','Asset','Debit',1,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(6,'1050','Undeposited Funds','Other Current Asset','Asset','Debit',NULL,NULL,NULL,0,1,1,'2026-11-05 17:36:46',NULL),
(7,'1060','Card Clearing','Other Current Asset','Asset','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(8,'1065','E-wallet Clearing (GCash / Maya)','Other Current Asset','Asset','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(9,'1070','P.O. Card Clearing','Other Current Asset','Asset','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(10,'1100','Accounts Receivable','Accounts Receivable','Asset','Debit',NULL,NULL,NULL,0,1,1,'2026-11-05 17:36:46',NULL),
(11,'1150','Allowance for Doubtful Accounts','Other Current Asset','Asset','Credit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(12,'1200','Inventory - Materials and Ingredients','Other Current Asset','Asset','Debit',NULL,NULL,NULL,0,1,1,'2026-11-05 17:36:46',NULL),
(13,'1300','Input Tax','Other Current Asset','Asset','Debit',NULL,NULL,NULL,0,1,1,'2026-11-05 17:36:46',NULL),
(14,'1310','Creditable Withholding Tax','Other Current Asset','Asset','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(15,'1315','Creditable VAT Withheld','Other Current Asset','Asset','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(16,'1400','Prepaid Expenses','Other Current Asset','Asset','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(17,'1410','Advances to Suppliers','Other Current Asset','Asset','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(18,'1510','Leasehold Improvements','Fixed Asset','Asset','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(19,'1515','Accumulated Depreciation - Leasehold Improvements','Fixed Asset','Asset','Credit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(20,'1520','Machinery and Equipment','Fixed Asset','Asset','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(21,'1525','Accumulated Depreciation - Machinery','Fixed Asset','Asset','Credit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(22,'1530','Transportation Equipment','Fixed Asset','Asset','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(23,'1535','Accumulated Depreciation - Transportation','Fixed Asset','Asset','Credit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(24,'1540','Furniture and Fixtures','Fixed Asset','Asset','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(25,'1545','Accumulated Depreciation - Furniture','Fixed Asset','Asset','Credit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(26,'1550','Computer and POS Equipment','Fixed Asset','Asset','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(27,'1555','Accumulated Depreciation - Computer and POS','Fixed Asset','Asset','Credit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(28,'1600','Security Deposits','Other Asset','Asset','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(29,'2000','Accounts Payable','Accounts Payable','Liability','Credit',NULL,NULL,NULL,0,1,1,'2026-11-05 17:36:46',NULL),
(30,'2050','Company Credit Card','Credit Card','Liability','Credit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(31,'2100','Output Tax','Other Current Liability','Liability','Credit',NULL,NULL,NULL,0,1,1,'2026-11-05 17:36:46',NULL),
(32,'2110','Withholding Tax Payable','Other Current Liability','Liability','Credit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(33,'2115','VAT Withheld Payable','Other Current Liability','Liability','Credit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(34,'2120','Gift Vouchers Outstanding','Other Current Liability','Liability','Credit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(35,'2130','Customer Deposits','Other Current Liability','Liability','Credit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(36,'2200','Accrued Expenses','Other Current Liability','Liability','Credit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(37,'2210','Commissions Payable','Other Current Liability','Liability','Credit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(38,'2500','Loans Payable','Long Term Liability','Liability','Credit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(39,'3000','Owner\'s Capital','Equity','Equity','Credit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(40,'3100','Owner\'s Drawings','Equity','Equity','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(41,'3200','Retained Earnings','Equity','Equity','Credit',NULL,NULL,NULL,0,1,1,'2026-11-05 17:36:46',NULL),
(42,'3900','Opening Balance Equity','Equity','Equity','Credit',NULL,NULL,NULL,0,1,1,'2026-11-05 17:36:46',NULL),
(43,'4000','Sales','Income','Income','Credit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(44,'4010','Service Income','Income','Income','Credit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(45,'4020','Delivery Income','Income','Income','Credit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(46,'4050','Sales Returns and Allowances','Income','Income','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(47,'4060','Sales Discounts','Income','Income','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(48,'4070','Item Group Price Variance','Income','Income','Credit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(49,'4080','Reimbursable Expense Income','Income','Income','Credit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(50,'4100','Pickleball Revenue','Income','Income','Credit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(51,'4110','Court Rental Income','Income','Income','Credit',50,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(52,'4120','Coaching Income','Income','Income','Credit',50,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(53,'4130','Equipment Rental Income','Income','Income','Credit',50,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(54,'4140','Membership Fees','Income','Income','Credit',50,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(55,'4150','Cancellation and No-show Fees','Income','Income','Credit',50,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(56,'4200','Carwash Revenue','Income','Income','Credit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(57,'4210','Carwash Service Income','Income','Income','Credit',56,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(58,'4220','Detailing Income','Income','Income','Credit',56,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(59,'4300','Coffee Shop Revenue','Income','Income','Credit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(60,'4310','Beverage Sales','Income','Income','Credit',59,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(61,'4320','Food Sales','Income','Income','Credit',59,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(62,'4330','Delivery Fees','Income','Income','Credit',59,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(63,'4800','Finance Charge Income','Other Income','Income','Credit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(64,'4810','Interest Income','Other Income','Income','Credit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(65,'4820','Gain (Loss) on Disposal of Assets','Other Income','Income','Credit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(66,'5000','Cost of Goods Sold','Cost of Goods Sold','Expense','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(67,'5050','Purchase Discounts','Cost of Goods Sold','Expense','Credit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(68,'5100','Inventory Adjustments and Shrinkage','Cost of Goods Sold','Expense','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(69,'5200','Direct Labor Absorbed','Cost of Goods Sold','Expense','Credit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(70,'5300','Carwash Materials Used','Cost of Goods Sold','Expense','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(71,'5400','Coffee Ingredients and Packaging Used','Cost of Goods Sold','Expense','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(72,'5500','Wastage and Spoilage','Cost of Goods Sold','Expense','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(73,'6000','Salaries and Wages','Expense','Expense','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(74,'6005','Commissions','Expense','Expense','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(75,'6010','Rent Expense','Expense','Expense','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(76,'6020','Electricity','Expense','Expense','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(77,'6025','Water','Expense','Expense','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(78,'6030','Repairs and Maintenance','Expense','Expense','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(79,'6040','Office and Cleaning Supplies','Expense','Expense','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(80,'6050','Fuel and Oil','Expense','Expense','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(81,'6060','Meals and Representation','Expense','Expense','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(82,'6070','Professional Fees','Expense','Expense','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(83,'6080','Bank and Merchant Charges','Expense','Expense','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(84,'6090','Depreciation Expense','Expense','Expense','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(85,'6100','Freight and Delivery','Expense','Expense','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(86,'6110','Purchases - Non-inventory','Expense','Expense','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(87,'6120','Advertising and Promotions','Expense','Expense','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(88,'6200','Cash Over and Short','Expense','Expense','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(89,'6900','Miscellaneous Expense','Expense','Expense','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL),
(90,'7000','Interest Expense','Other Expense','Expense','Debit',NULL,NULL,NULL,0,1,0,'2026-11-05 17:36:46',NULL);

-- default_accounts (32 rows)
INSERT INTO `default_accounts` (`setting_key`,`label`,`module`,`account_id`) VALUES
('ap','Accounts Payable','vend',29),
('ar','Accounts Receivable','cust',10),
('card_clearing','Card Clearing','pos',7),
('cash_on_hand','Cash on Hand (Register)','pos',2),
('cash_over_short','Cash Over and Short','pos',88),
('cogs','Cost of Goods Sold','inv',66),
('cvat_withheld','Creditable VAT Withheld','cust',15),
('cwt','Creditable Withholding Tax','cust',14),
('default_expense','Default Purchases / Expense','vend',86),
('ewallet_clearing','E-wallet Clearing','pos',8),
('finance_charge_income','Finance Charge Income','cust',63),
('gain_loss_disposal','Gain / Loss on Disposal of Assets','fa',65),
('group_price_variance','Item Group Price Variance','inv',48),
('input_tax','Input Tax','vend',13),
('interest_income','Interest Income','bank',64),
('inventory_adjustment','Inventory Adjustment (Shrinkage)','inv',68),
('inventory_asset','Inventory Asset','inv',12),
('merchant_fees','Bank / Merchant Charges','bank',83),
('opening_equity','Opening Balance Equity','coa',42),
('output_tax','Output Tax','cust',31),
('processing_absorbed','Processing Labor & Overhead Absorbed','inv',69),
('processing_variance','Processing / Disassembly Variance','inv',68),
('purchase_discounts','Purchase Discounts','vend',67),
('reimbursable_income','Reimbursable Expense Income','cust',49),
('retained_earnings','Retained Earnings','coa',41),
('sales_discounts','Sales Discounts','cust',47),
('sales_income','Default Sales Income','cust',43),
('sales_returns','Sales Returns and Allowances','cust',46),
('undeposited_funds','Undeposited Funds','cust',6),
('vat_withheld_payable','VAT Withheld Payable','vend',33),
('vendor_advances','Advances to Suppliers','vend',17),
('wht_payable','Withholding Tax Payable (Expanded)','vend',32);

-- terms (4 rows)
INSERT INTO `terms` (`id`,`name`,`net_days`,`discount_pct`,`discount_days`,`is_active`) VALUES
(1,'Due on receipt',0,'0.00',0,1),
(2,'Net 15',15,'0.00',0,1),
(3,'Net 30',30,'0.00',0,1),
(4,'Semi-monthly billing',15,'0.00',0,1);

-- tax_codes (4 rows)
INSERT INTO `tax_codes` (`id`,`code`,`name`,`rate`,`sales_account_id`,`purchase_account_id`,`is_active`) VALUES
(1,'VAT12','VAT 12%','12.000',31,13,1),
(2,'ZR','Zero-rated','0.000',31,13,1),
(3,'EX','VAT-exempt','0.000',31,13,1),
(4,'NT','Non-taxable','0.000',31,13,1);

-- payment_methods (7 rows)
INSERT INTO `payment_methods` (`id`,`name`,`method_type`,`clearing_account_id`,`is_active`,`show_in_pos`) VALUES
(1,'Cash','cash',NULL,1,1),
(2,'GCash','ewallet',8,1,1),
(3,'Maya','ewallet',8,1,1),
(4,'Credit/Debit Card','card',7,1,1),
(5,'Bank Transfer','bank_transfer',NULL,1,0),
(6,'Check','check',NULL,1,0),
(7,'Gift Voucher','voucher',34,1,1);

-- price_levels (10 rows)
INSERT INTO `price_levels` (`id`,`name`,`adjust_pct`,`is_active`) VALUES
(1,'Member','-10.00',1),
(2,'Corporate','-5.00',1),
(3,'Price Level 3','0.00',1),
(4,'Price Level 4','0.00',1),
(5,'Price Level 5','0.00',1),
(6,'Price Level 6','0.00',1),
(7,'Price Level 7','0.00',1),
(8,'Price Level 8','0.00',1),
(9,'Price Level 9','0.00',1),
(10,'Price Level 10','0.00',1);

-- customer_types (4 rows)
INSERT INTO `customer_types` (`id`,`name`) VALUES
(1,'Individual'),
(2,'Corporate / Fleet'),
(3,'Member'),
(4,'Government');

-- billing_groups (1 rows)
INSERT INTO `billing_groups` (`id`,`name`) VALUES
(1,'Fleet accounts (monthly)');

-- classes (3 rows)
INSERT INTO `classes` (`id`,`name`,`description`,`is_active`,`sort_order`,`created_by`,`created_at`,`updated_at`) VALUES
(1,'Pickleball','Pickleball courts: bookings, coaching, rentals, memberships',1,1,NULL,'2026-11-05 17:36:46',NULL),
(2,'Carwash','Carwash and detailing',1,2,NULL,'2026-11-05 17:36:46',NULL),
(3,'Coffee Shop','Coffee shop: counter, courtside, lounge and delivery',1,3,NULL,'2026-11-05 17:36:46',NULL);

-- other_names (17 rows)
INSERT INTO `other_names` (`id`,`name_type`,`name`,`employee_no`,`position`,`phone`,`address`,`tin`,`notes`,`is_active`,`created_at`,`updated_at`) VALUES
(1,'employee','Liza Mercado','EMP-001','General Manager',NULL,NULL,NULL,NULL,1,'2026-11-05 17:36:46',NULL),
(2,'employee','Paolo Bautista','EMP-002','Pickleball Manager',NULL,NULL,NULL,NULL,1,'2026-11-05 17:36:46',NULL),
(3,'employee','Carlo Villareal','EMP-003','Carwash Manager',NULL,NULL,NULL,NULL,1,'2026-11-05 17:36:47',NULL),
(4,'employee','Bea Dizon','EMP-004','Cafe Manager',NULL,NULL,NULL,NULL,1,'2026-11-05 17:36:47',NULL),
(5,'employee','Ana Cruz','EMP-005','Accountant',NULL,NULL,NULL,NULL,1,'2026-11-05 17:36:47',NULL),
(6,'employee','Grace Uy','EMP-006','Internal Auditor',NULL,NULL,NULL,NULL,1,'2026-11-05 17:36:47',NULL),
(7,'employee','Dan Villanueva','EMP-007','Storekeeper',NULL,NULL,NULL,NULL,1,'2026-11-05 17:36:47',NULL),
(8,'employee','Ella Ramos','EMP-008','Cashier',NULL,NULL,NULL,NULL,1,'2026-11-05 17:36:47',NULL),
(9,'employee','Migo Santos','EMP-009','Court Attendant',NULL,NULL,NULL,NULL,1,'2026-11-05 17:36:47',NULL),
(10,'employee','Rey Navarro','EMP-010','Washer / Detailer',NULL,NULL,NULL,NULL,1,'2026-11-05 17:36:47',NULL),
(11,'employee','Kim Reyes','EMP-011','Barista',NULL,NULL,NULL,NULL,1,'2026-11-05 17:36:47',NULL),
(12,'employee','Jun Aquino','EMP-012','Delivery Rider',NULL,NULL,NULL,NULL,1,'2026-11-05 17:36:47',NULL),
(13,'employee','Arnel Cruz','EMP-013','Washer',NULL,NULL,NULL,NULL,1,'2026-11-05 17:36:47',NULL),
(14,'employee','Ben Tolentino','EMP-014','Washer / Detailer',NULL,NULL,NULL,NULL,1,'2026-11-05 17:36:47',NULL),
(15,'employee','Coach Tina Lopez','EMP-015','Pickleball Coach',NULL,NULL,NULL,NULL,1,'2026-11-05 17:36:47',NULL),
(16,'employee','Joy Fernandez','EMP-016','Barista',NULL,NULL,NULL,NULL,1,'2026-11-05 17:36:47',NULL),
(17,'employee','Mark Sison','EMP-017','Delivery Rider',NULL,NULL,NULL,NULL,1,'2026-11-05 17:36:47',NULL);

-- customers (1 rows)
INSERT INTO `customers` (`id`,`parent_id`,`name`,`company_name`,`contact_person`,`phone`,`mobile`,`email`,`billing_address`,`shipping_address`,`tin`,`wht_ids`,`terms_id`,`credit_limit`,`price_level_id`,`tax_code_id`,`payment_method_id`,`customer_type_id`,`sales_rep_id`,`billing_group_id`,`allow_pos_charge`,`notes`,`is_active`,`created_at`,`updated_at`) VALUES
(1,NULL,'Walk-in Customer',NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,'0.00',NULL,NULL,NULL,NULL,NULL,NULL,0,'Shared profile for sales to customers without a profile',1,'2026-11-05 17:36:47',NULL);

-- sites (5 rows)
INSERT INTO `sites` (`id`,`code`,`name`,`site_type`,`address`,`is_active`) VALUES
(1,'MAIN','Central Storeroom','warehouse',NULL,1),
(2,'CW-SUP','Carwash Supply Room','stockroom',NULL,1),
(3,'CF-BAR','Coffee Bar Storeroom','stockroom',NULL,1),
(4,'PB-SHOP','Court Front Desk','store',NULL,1),
(5,'DMG','Damaged and Expired','damaged',NULL,1);

-- item_categories (8 rows)
INSERT INTO `item_categories` (`id`,`name`) VALUES
(1,'Carwash Chemicals'),
(2,'Carwash Supplies'),
(3,'Coffee and Tea'),
(4,'Dairy and Milk'),
(5,'Syrups and Sauces'),
(6,'Bakery and Food'),
(7,'Packaging'),
(8,'Services');

-- uom_sets (4 rows)
INSERT INTO `uom_sets` (`id`,`name`,`uom_kind`,`base_unit`,`is_active`,`created_at`,`updated_at`) VALUES
(1,'Piece','count','pc',1,'2026-11-05 17:36:46',NULL),
(2,'Weight (kg)','weight','kg',1,'2026-11-05 17:36:46',NULL),
(3,'Volume (L)','volume','L',1,'2026-11-05 17:36:46',NULL),
(4,'Time (hour)','time','hr',1,'2026-11-05 17:36:46',NULL);

-- uom_units (9 rows)
INSERT INTO `uom_units` (`id`,`set_id`,`code`,`name`,`factor`,`is_base`,`is_sales_default`,`is_purchase_default`,`sort_order`) VALUES
(1,1,'pc','Piece','1.000000',1,1,0,0),
(2,1,'pack','Pack of 50','50.000000',0,0,1,1),
(3,1,'box','Box of 100','100.000000',0,0,0,2),
(4,2,'kg','Kilogram','1.000000',1,1,1,0),
(5,2,'g','Gram','0.001000',0,0,0,1),
(6,3,'L','Liter','1.000000',1,1,1,0),
(7,3,'mL','Milliliter','0.001000',0,0,0,1),
(8,3,'gal','Gallon (3.785 L)','3.785000',0,0,0,2),
(9,4,'hr','Hour','1.000000',1,1,1,0);

-- items (34 rows)
INSERT INTO `items` (`id`,`item_type`,`code`,`barcode`,`name`,`description`,`purchase_description`,`category_id`,`unit`,`uom_set_id`,`sales_uom_id`,`purchase_uom_id`,`cost`,`avg_cost`,`sales_price`,`discount_pct`,`income_account_id`,`cogs_account_id`,`asset_account_id`,`expense_account_id`,`tax_code_id`,`group_variance_account_id`,`preferred_vendor_id`,`reorder_point`,`max_stock`,`build_point`,`is_active`,`created_at`,`updated_at`) VALUES
(1,'service','PB-SVC',NULL,'Pickleball Services','Pickleball Services',NULL,8,'svc',NULL,NULL,NULL,'0.0000','0.0000','0.0000','0.00',51,NULL,NULL,NULL,1,NULL,NULL,'0.0000','0.0000','0.0000',1,'2026-11-05 17:36:46',NULL),
(2,'service','CW-SVC',NULL,'Carwash Services','Carwash Services',NULL,8,'svc',NULL,NULL,NULL,'0.0000','0.0000','0.0000','0.00',57,NULL,NULL,NULL,1,NULL,NULL,'0.0000','0.0000','0.0000',1,'2026-11-05 17:36:46',NULL),
(3,'service','CF-SVC',NULL,'Coffee Shop Sales','Coffee Shop Sales',NULL,8,'svc',NULL,NULL,NULL,'0.0000','0.0000','0.0000','0.00',60,NULL,NULL,NULL,1,NULL,NULL,'0.0000','0.0000','0.0000',1,'2026-11-05 17:36:46',NULL),
(4,'inventory','CW-SHAMPOO',NULL,'Car Shampoo (concentrate)','Car Shampoo (concentrate)','Car Shampoo (concentrate)',1,'L',3,NULL,NULL,'180.0000','0.0000','0.0000','0.00',43,70,12,NULL,1,NULL,NULL,'8.0000','40.0000','0.0000',1,'2026-11-05 17:36:47',NULL),
(5,'inventory','CW-DEGREASER',NULL,'Engine and Wheel Degreaser','Engine and Wheel Degreaser','Engine and Wheel Degreaser',1,'L',3,NULL,NULL,'220.0000','0.0000','0.0000','0.00',43,70,12,NULL,1,NULL,NULL,'5.0000','25.0000','0.0000',1,'2026-11-05 17:36:47',NULL),
(6,'inventory','CW-TIREBLK',NULL,'Tire Black Dressing','Tire Black Dressing','Tire Black Dressing',1,'L',3,NULL,NULL,'260.0000','0.0000','0.0000','0.00',43,70,12,NULL,1,NULL,NULL,'4.0000','20.0000','0.0000',1,'2026-11-05 17:36:47',NULL),
(7,'inventory','CW-GLASS',NULL,'Glass Cleaner','Glass Cleaner','Glass Cleaner',1,'L',3,NULL,NULL,'150.0000','0.0000','0.0000','0.00',43,70,12,NULL,1,NULL,NULL,'4.0000','20.0000','0.0000',1,'2026-11-05 17:36:47',NULL),
(8,'inventory','CW-INTERIOR',NULL,'Interior Cleaner and Protectant','Interior Cleaner and Protectant','Interior Cleaner and Protectant',1,'L',3,NULL,NULL,'340.0000','0.0000','0.0000','0.00',43,70,12,NULL,1,NULL,NULL,'3.0000','15.0000','0.0000',1,'2026-11-05 17:36:47',NULL),
(9,'inventory','CW-WAX',NULL,'Carnauba Paste Wax','Carnauba Paste Wax','Carnauba Paste Wax',1,'kg',2,NULL,NULL,'1200.0000','0.0000','0.0000','0.00',43,70,12,NULL,1,NULL,NULL,'1.0000','5.0000','0.0000',1,'2026-11-05 17:36:47',NULL),
(10,'inventory','CW-POLISH',NULL,'Polishing Compound','Polishing Compound','Polishing Compound',1,'kg',2,NULL,NULL,'950.0000','0.0000','0.0000','0.00',43,70,12,NULL,1,NULL,NULL,'1.0000','5.0000','0.0000',1,'2026-11-05 17:36:47',NULL),
(11,'inventory','CW-WATERTX',NULL,'Water Softener Treatment','Water Softener Treatment','Water Softener Treatment',1,'L',3,NULL,NULL,'120.0000','0.0000','0.0000','0.00',43,70,12,NULL,1,NULL,NULL,'10.0000','60.0000','0.0000',1,'2026-11-05 17:36:47',NULL),
(12,'inventory','CW-SCENT',NULL,'Air Freshener (hanging)','Air Freshener (hanging)','Air Freshener (hanging)',2,'pc',1,NULL,NULL,'25.0000','0.0000','0.0000','0.00',43,70,12,NULL,1,NULL,NULL,'30.0000','200.0000','0.0000',1,'2026-11-05 17:36:47',NULL),
(13,'inventory','CF-BEANS',NULL,'Espresso Beans (house blend)','Espresso Beans (house blend)','Espresso Beans (house blend)',3,'kg',2,NULL,NULL,'950.0000','0.0000','0.0000','0.00',43,71,12,NULL,1,NULL,NULL,'3.0000','20.0000','0.0000',1,'2026-11-05 17:36:47',NULL),
(14,'inventory','CF-MILK',NULL,'Fresh Milk','Fresh Milk','Fresh Milk',4,'L',3,NULL,NULL,'95.0000','0.0000','0.0000','0.00',43,71,12,NULL,1,NULL,NULL,'15.0000','80.0000','0.0000',1,'2026-11-05 17:36:47',NULL),
(15,'inventory','CF-OATMILK',NULL,'Oat Milk','Oat Milk','Oat Milk',4,'L',3,NULL,NULL,'210.0000','0.0000','0.0000','0.00',43,71,12,NULL,1,NULL,NULL,'5.0000','30.0000','0.0000',1,'2026-11-05 17:36:47',NULL),
(16,'inventory','CF-CREAM',NULL,'Whipping Cream','Whipping Cream','Whipping Cream',4,'L',3,NULL,NULL,'320.0000','0.0000','0.0000','0.00',43,71,12,NULL,1,NULL,NULL,'2.0000','10.0000','0.0000',1,'2026-11-05 17:36:47',NULL),
(17,'inventory','CF-SYR-VAN',NULL,'Vanilla Syrup','Vanilla Syrup','Vanilla Syrup',5,'L',3,NULL,NULL,'480.0000','0.0000','0.0000','0.00',43,71,12,NULL,1,NULL,NULL,'1.0000','6.0000','0.0000',1,'2026-11-05 17:36:47',NULL),
(18,'inventory','CF-SYR-CAR',NULL,'Caramel Syrup','Caramel Syrup','Caramel Syrup',5,'L',3,NULL,NULL,'480.0000','0.0000','0.0000','0.00',43,71,12,NULL,1,NULL,NULL,'1.0000','6.0000','0.0000',1,'2026-11-05 17:36:47',NULL),
(19,'inventory','CF-SAUCE-CHO',NULL,'Chocolate Sauce','Chocolate Sauce','Chocolate Sauce',5,'L',3,NULL,NULL,'420.0000','0.0000','0.0000','0.00',43,71,12,NULL,1,NULL,NULL,'1.0000','6.0000','0.0000',1,'2026-11-05 17:36:47',NULL),
(20,'inventory','CF-SUGAR',NULL,'Simple Syrup (house)','Simple Syrup (house)','Simple Syrup (house)',5,'L',3,NULL,NULL,'60.0000','0.0000','0.0000','0.00',43,71,12,NULL,1,NULL,NULL,'3.0000','15.0000','0.0000',1,'2026-11-05 17:36:47',NULL),
(21,'inventory','CF-MATCHA',NULL,'Matcha Powder','Matcha Powder','Matcha Powder',3,'kg',2,NULL,NULL,'2400.0000','0.0000','0.0000','0.00',43,71,12,NULL,1,NULL,NULL,'0.5000','3.0000','0.0000',1,'2026-11-05 17:36:47',NULL),
(22,'inventory','CF-TEA',NULL,'Black Tea Leaves','Black Tea Leaves','Black Tea Leaves',3,'kg',2,NULL,NULL,'800.0000','0.0000','0.0000','0.00',43,71,12,NULL,1,NULL,NULL,'0.5000','3.0000','0.0000',1,'2026-11-05 17:36:47',NULL),
(23,'inventory','CF-PEARLS',NULL,'Tapioca Pearls','Tapioca Pearls','Tapioca Pearls',3,'kg',2,NULL,NULL,'180.0000','0.0000','0.0000','0.00',43,71,12,NULL,1,NULL,NULL,'2.0000','10.0000','0.0000',1,'2026-11-05 17:36:47',NULL),
(24,'inventory','CF-FRAPPE',NULL,'Frappe Base Powder','Frappe Base Powder','Frappe Base Powder',3,'kg',2,NULL,NULL,'520.0000','0.0000','0.0000','0.00',43,71,12,NULL,1,NULL,NULL,'1.0000','6.0000','0.0000',1,'2026-11-05 17:36:47',NULL),
(25,'inventory','CF-ICE',NULL,'Tube Ice','Tube Ice','Tube Ice',3,'kg',2,NULL,NULL,'8.0000','0.0000','0.0000','0.00',43,71,12,NULL,1,NULL,NULL,'20.0000','100.0000','0.0000',1,'2026-11-05 17:36:47',NULL),
(26,'inventory','CF-CROISSANT',NULL,'Butter Croissant (frozen)','Butter Croissant (frozen)','Butter Croissant (frozen)',6,'pc',1,NULL,NULL,'38.0000','0.0000','0.0000','0.00',43,71,12,NULL,1,NULL,NULL,'20.0000','120.0000','0.0000',1,'2026-11-05 17:36:47',NULL),
(27,'inventory','CF-CAKE',NULL,'Chocolate Cake Slice','Chocolate Cake Slice','Chocolate Cake Slice',6,'pc',1,NULL,NULL,'65.0000','0.0000','0.0000','0.00',43,71,12,NULL,1,NULL,NULL,'8.0000','40.0000','0.0000',1,'2026-11-05 17:36:47',NULL),
(28,'inventory','CF-SANDBREAD',NULL,'Ciabatta Bread','Ciabatta Bread','Ciabatta Bread',6,'pc',1,NULL,NULL,'22.0000','0.0000','0.0000','0.00',43,71,12,NULL,1,NULL,NULL,'15.0000','80.0000','0.0000',1,'2026-11-05 17:36:47',NULL),
(29,'inventory','CF-HAM',NULL,'Smoked Ham Slices','Smoked Ham Slices','Smoked Ham Slices',6,'kg',2,NULL,NULL,'620.0000','0.0000','0.0000','0.00',43,71,12,NULL,1,NULL,NULL,'1.0000','6.0000','0.0000',1,'2026-11-05 17:36:47',NULL),
(30,'inventory','CF-CHEESE',NULL,'Cheddar Cheese Slices','Cheddar Cheese Slices','Cheddar Cheese Slices',6,'kg',2,NULL,NULL,'540.0000','0.0000','0.0000','0.00',43,71,12,NULL,1,NULL,NULL,'1.0000','6.0000','0.0000',1,'2026-11-05 17:36:47',NULL),
(31,'inventory','CF-CUP-H',NULL,'Hot Cup with Lid (12 oz)','Hot Cup with Lid (12 oz)','Hot Cup with Lid (12 oz)',7,'pc',1,NULL,NULL,'6.5000','0.0000','0.0000','0.00',43,71,12,NULL,1,NULL,NULL,'150.0000','1000.0000','0.0000',1,'2026-11-05 17:36:47',NULL),
(32,'inventory','CF-CUP-C',NULL,'Cold Cup with Lid (16 oz)','Cold Cup with Lid (16 oz)','Cold Cup with Lid (16 oz)',7,'pc',1,NULL,NULL,'7.5000','0.0000','0.0000','0.00',43,71,12,NULL,1,NULL,NULL,'150.0000','1000.0000','0.0000',1,'2026-11-05 17:36:47',NULL),
(33,'inventory','CF-STRAW',NULL,'Paper Straw','Paper Straw','Paper Straw',7,'pc',1,NULL,NULL,'1.2000','0.0000','0.0000','0.00',43,71,12,NULL,1,NULL,NULL,'200.0000','2000.0000','0.0000',1,'2026-11-05 17:36:47',NULL),
(34,'inventory','CF-BAG',NULL,'Paper Takeout Bag','Paper Takeout Bag','Paper Takeout Bag',7,'pc',1,NULL,NULL,'4.0000','0.0000','0.0000','0.00',43,71,12,NULL,1,NULL,NULL,'100.0000','600.0000','0.0000',1,'2026-11-05 17:36:47',NULL);

-- withholding_taxes (3 rows)
INSERT INTO `withholding_taxes` (`id`,`code`,`atc`,`name`,`tax_kind`,`rate`,`base_type`,`applies_to`,`payable_account_id`,`receivable_account_id`,`description`,`sort_order`,`is_active`,`created_at`,`updated_at`) VALUES
(1,'WT-GOODS','WC158','WT on Goods','income','1.0000','net_of_vat','both',NULL,NULL,'Goods bought from regular suppliers by top withholding agents (RR 11-2018)',10,1,'2026-11-05 17:36:46',NULL),
(2,'WT-SERVICES','WC160','WT on Services','income','2.0000','net_of_vat','both',NULL,NULL,'Services bought from regular suppliers by top withholding agents (RR 11-2018)',20,1,'2026-11-05 17:36:46',NULL),
(3,'WT-VAT','WV010','WT on VAT','vat','5.0000','net_of_vat','both',NULL,NULL,'Creditable VAT withheld by government buyers on VATable purchases',30,1,'2026-11-05 17:36:46',NULL);

-- asset_categories (5 rows)
INSERT INTO `asset_categories` (`id`,`name`,`asset_account_id`,`accum_dep_account_id`,`dep_expense_account_id`,`default_method`,`default_life_years`,`is_active`) VALUES
(1,'Leasehold Improvements',18,19,84,'straight_line','10.00',1),
(2,'Machinery and Equipment',20,21,84,'straight_line','5.00',1),
(3,'Transportation Equipment',22,23,84,'declining_balance','5.00',1),
(4,'Furniture and Fixtures',24,25,84,'straight_line','5.00',1),
(5,'Computer and POS Equipment',26,27,84,'declining_balance','3.00',1);

-- pos_terminals (1 rows)
INSERT INTO `pos_terminals` (`id`,`code`,`name`,`site_id`,`cash_account_id`,`receipt_prefix`,`next_receipt_no`,`next_z_no`,`is_active`,`class_id`) VALUES
(1,'POS-01','Front Desk Retail Counter',4,2,'FD1-',1,1,1,1);

-- mb_businesses (3 rows)
INSERT INTO `mb_businesses` (`id`,`code`,`name`,`class_id`,`site_id`,`service_item_id`,`income_account_id`,`cost_account_id`,`is_enabled`,`online_enabled`,`receipt_header`,`sort_order`,`created_at`,`updated_at`) VALUES
(1,'pb','Pickleball',1,4,1,51,68,1,1,NULL,1,'2026-11-05 17:36:46',NULL),
(2,'cw','Carwash',2,2,2,57,70,1,1,NULL,2,'2026-11-05 17:36:46',NULL),
(3,'cf','Coffee Shop',3,3,3,60,71,1,1,NULL,3,'2026-11-05 17:36:46',NULL);

-- mb_branches (1 rows)
INSERT INTO `mb_branches` (`id`,`code`,`name`,`address`,`phone`,`open_time`,`close_time`,`businesses`,`tin`,`is_active`,`created_at`) VALUES
(1,'PSG','Pasig Main','18 Marcos Highway, Brgy. Santolan, Pasig City, Metro Manila','(02) 8706-2210','06:00:00','22:00:00','pb,cw,cf','010-555-210-000',1,'2026-11-05 17:36:46');

-- mb_user_scopes (7 rows)
INSERT INTO `mb_user_scopes` (`id`,`user_id`,`business`,`branch_id`,`created_by`,`created_at`) VALUES
(1,2,'pb',NULL,NULL,'2026-11-05 17:36:46'),
(2,3,'cw',NULL,NULL,'2026-11-05 17:36:47'),
(3,4,'cf',NULL,NULL,'2026-11-05 17:36:47'),
(4,9,'pb',NULL,NULL,'2026-11-05 17:36:47'),
(5,10,'cw',NULL,NULL,'2026-11-05 17:36:47'),
(6,11,'cf',NULL,NULL,'2026-11-05 17:36:47'),
(7,12,'cf',NULL,NULL,'2026-11-05 17:36:47');

-- mb_stock_locations (5 rows)
INSERT INTO `mb_stock_locations` (`site_id`,`business`,`branch_id`,`purpose`) VALUES
(1,NULL,1,'storeroom'),
(2,'cw',1,'consumption'),
(3,'cf',1,'consumption'),
(4,'pb',1,'consumption'),
(5,NULL,1,'damaged');

-- mb_item_profiles (31 rows)
INSERT INTO `mb_item_profiles` (`item_id`,`business`,`kind`,`min_stock`,`allow_negative`,`updated_at`) VALUES
(4,'cw','consumable','8.0000',0,NULL),
(5,'cw','consumable','5.0000',0,NULL),
(6,'cw','consumable','4.0000',0,NULL),
(7,'cw','consumable','4.0000',0,NULL),
(8,'cw','consumable','3.0000',0,NULL),
(9,'cw','consumable','1.0000',0,NULL),
(10,'cw','consumable','1.0000',0,NULL),
(11,'cw','consumable','10.0000',0,NULL),
(12,'cw','consumable','30.0000',0,NULL),
(13,'cf','ingredient','3.0000',0,NULL),
(14,'cf','ingredient','15.0000',0,NULL),
(15,'cf','ingredient','5.0000',0,NULL),
(16,'cf','ingredient','2.0000',0,NULL),
(17,'cf','ingredient','1.0000',0,NULL),
(18,'cf','ingredient','1.0000',0,NULL),
(19,'cf','ingredient','1.0000',0,NULL),
(20,'cf','ingredient','3.0000',0,NULL),
(21,'cf','ingredient','0.5000',0,NULL),
(22,'cf','ingredient','0.5000',0,NULL),
(23,'cf','ingredient','2.0000',0,NULL),
(24,'cf','ingredient','1.0000',0,NULL),
(25,'cf','ingredient','20.0000',0,NULL),
(26,'cf','ingredient','20.0000',0,NULL),
(27,'cf','ingredient','8.0000',0,NULL),
(28,'cf','ingredient','15.0000',0,NULL),
(29,'cf','ingredient','1.0000',0,NULL),
(30,'cf','ingredient','1.0000',0,NULL),
(31,'cf','packaging','150.0000',0,NULL),
(32,'cf','packaging','150.0000',0,NULL),
(33,'cf','packaging','200.0000',0,NULL),
(34,'cf','packaging','100.0000',0,NULL);

-- mb_customer_profiles (1 rows)
INSERT INTO `mb_customer_profiles` (`customer_id`,`classification`,`birthday`,`preferences`,`is_walk_in`,`loyalty_points`,`merged_into_id`,`consent_marketing`,`created_at`,`updated_at`) VALUES
(1,'walk_in',NULL,NULL,1,'0.00',NULL,0,'2026-11-05 17:36:47',NULL);

-- mb_employees (17 rows)
INSERT INTO `mb_employees` (`id`,`employee_no`,`full_name`,`position`,`phone`,`email`,`status`,`employment`,`hired_on`,`user_id`,`other_name_id`,`is_rider`,`commission_pct`,`notes`,`created_at`,`updated_at`) VALUES
(1,'EMP-001','Liza Mercado','General Manager','0917-55001-1001','admin@clubhousehub.test','active','regular','2026-07-29',1,1,0,'0.00',NULL,'2026-11-05 17:36:46',NULL),
(2,'EMP-002','Paolo Bautista','Pickleball Manager','0917-55002-1002','pbmanager@clubhousehub.test','active','regular','2026-07-20',2,2,0,'0.00',NULL,'2026-11-05 17:36:46',NULL),
(3,'EMP-003','Carlo Villareal','Carwash Manager','0917-55003-1003','cwmanager@clubhousehub.test','active','regular','2026-07-11',3,3,0,'0.00',NULL,'2026-11-05 17:36:47',NULL),
(4,'EMP-004','Bea Dizon','Cafe Manager','0917-55004-1004','cfmanager@clubhousehub.test','active','regular','2026-07-02',4,4,0,'0.00',NULL,'2026-11-05 17:36:47',NULL),
(5,'EMP-005','Ana Cruz','Accountant','0917-55005-1005','accountant@clubhousehub.test','active','regular','2026-06-23',5,5,0,'0.00',NULL,'2026-11-05 17:36:47',NULL),
(6,'EMP-006','Grace Uy','Internal Auditor','0917-55006-1006','auditor@clubhousehub.test','active','regular','2026-06-14',6,6,0,'0.00',NULL,'2026-11-05 17:36:47',NULL),
(7,'EMP-007','Dan Villanueva','Storekeeper','0917-55007-1007','invclerk@clubhousehub.test','active','regular','2026-06-05',7,7,0,'0.00',NULL,'2026-11-05 17:36:47',NULL),
(8,'EMP-008','Ella Ramos','Cashier','0917-55008-1008','cashier1@clubhousehub.test','active','regular','2026-05-27',8,8,0,'0.00',NULL,'2026-11-05 17:36:47',NULL),
(9,'EMP-009','Migo Santos','Court Attendant','0917-55009-1009','pbattendant@clubhousehub.test','active','regular','2026-05-18',9,9,0,'0.00',NULL,'2026-11-05 17:36:47',NULL),
(10,'EMP-010','Rey Navarro','Washer / Detailer','0917-55010-1010','cwattendant@clubhousehub.test','active','regular','2026-05-09',10,10,0,'5.00',NULL,'2026-11-05 17:36:47',NULL),
(11,'EMP-011','Kim Reyes','Barista','0917-55011-1011','barista1@clubhousehub.test','active','regular','2026-04-30',11,11,0,'0.00',NULL,'2026-11-05 17:36:47',NULL),
(12,'EMP-012','Jun Aquino','Delivery Rider','0917-55012-1012','rider1@clubhousehub.test','active','regular','2026-04-21',12,12,1,'0.00',NULL,'2026-11-05 17:36:47',NULL),
(13,'EMP-013','Arnel Cruz','Washer','0918-40013-2013',NULL,'active','regular','2026-07-08',NULL,13,0,'5.00',NULL,'2026-11-05 17:36:47',NULL),
(14,'EMP-014','Ben Tolentino','Washer / Detailer','0918-40014-2014',NULL,'active','regular','2026-07-08',NULL,14,0,'5.00',NULL,'2026-11-05 17:36:47',NULL),
(15,'EMP-015','Coach Tina Lopez','Pickleball Coach','0918-40015-2015',NULL,'active','regular','2026-07-08',NULL,15,0,'0.00',NULL,'2026-11-05 17:36:47',NULL),
(16,'EMP-016','Joy Fernandez','Barista','0918-40016-2016',NULL,'active','regular','2026-07-08',NULL,16,0,'0.00',NULL,'2026-11-05 17:36:47',NULL),
(17,'EMP-017','Mark Sison','Delivery Rider','0918-40017-2017',NULL,'active','regular','2026-07-08',NULL,17,1,'0.00',NULL,'2026-11-05 17:36:47',NULL);

-- mb_employee_assignments (18 rows)
INSERT INTO `mb_employee_assignments` (`id`,`employee_id`,`business`,`branch_id`) VALUES
(3,1,'cf',1),
(2,1,'cw',1),
(1,1,'pb',1),
(4,2,'pb',1),
(5,3,'cw',1),
(6,4,'cf',1),
(9,8,'cf',1),
(8,8,'cw',1),
(7,8,'pb',1),
(10,9,'pb',1),
(11,10,'cw',1),
(12,11,'cf',1),
(13,12,'cf',1),
(14,13,'cw',1),
(15,14,'cw',1),
(16,15,'pb',1),
(17,16,'cf',1),
(18,17,'cf',1);

-- pb_courts (4 rows)
INSERT INTO `pb_courts` (`id`,`code`,`name`,`branch_id`,`location`,`setting`,`surface`,`capacity`,`facilities`,`description`,`photo`,`status`,`floor_state`,`floor_state_at`,`sort_order`,`created_at`,`updated_at`) VALUES
(1,'C1','Court 1',1,'Covered hall','indoor','Acrylic hard court',4,'LED lights, fans, benches, scoreboard','Court 1, regulation size with permanent net',NULL,'active','ready',NULL,1,'2026-11-05 17:36:47',NULL),
(2,'C2','Court 2',1,'Covered hall','indoor','Acrylic hard court',4,'LED lights, fans, benches, scoreboard','Court 2, regulation size with permanent net',NULL,'active','ready',NULL,2,'2026-11-05 17:36:47',NULL),
(3,'C3','Court 3',1,'Covered hall','indoor','Acrylic hard court',4,'LED lights, fans, benches, scoreboard','Court 3, regulation size with permanent net',NULL,'active','ready',NULL,3,'2026-11-05 17:36:47',NULL),
(4,'C4','Court 4',1,'Rooftop','outdoor','Cushioned outdoor court',4,'LED lights, shade sail, benches','Court 4, regulation size with permanent net',NULL,'active','ready',NULL,4,'2026-11-05 17:36:47',NULL);

-- pb_court_rates (5 rows)
INSERT INTO `pb_court_rates` (`id`,`court_id`,`name`,`days`,`start_time`,`end_time`,`hourly_rate`,`member_rate`,`is_holiday`,`priority`,`effective_from`,`effective_to`,`is_active`,`created_at`) VALUES
(1,NULL,'Off-peak','1,2,3,4,5','06:00:00','17:00:00','400.00','340.00',0,0,NULL,NULL,1,'2026-11-05 17:36:47'),
(2,NULL,'Peak','1,2,3,4,5','17:00:00','22:00:00','600.00','500.00',0,10,NULL,NULL,1,'2026-11-05 17:36:47'),
(3,NULL,'Weekend','6,7','06:00:00','22:00:00','650.00','550.00',0,10,NULL,NULL,1,'2026-11-05 17:36:47'),
(4,NULL,'Holiday','1,2,3,4,5,6,7','06:00:00','22:00:00','700.00','600.00',1,20,NULL,NULL,1,'2026-11-05 17:36:47'),
(5,4,'Outdoor','1,2,3,4,5,6,7','06:00:00','17:00:00','350.00','300.00',0,5,NULL,NULL,1,'2026-11-05 17:36:47');

-- pb_holidays (8 rows)
INSERT INTO `pb_holidays` (`holiday_date`,`name`) VALUES
('2026-01-01','New Year\'s Day'),
('2026-11-30','Bonifacio Day'),
('2026-12-25','Christmas Day'),
('2026-12-30','Rizal Day'),
('2027-01-01','New Year\'s Day'),
('2027-11-30','Bonifacio Day'),
('2027-12-25','Christmas Day'),
('2027-12-30','Rizal Day');

-- pb_equipment (5 rows)
INSERT INTO `pb_equipment` (`id`,`code`,`name`,`branch_id`,`qty_total`,`qty_out`,`qty_damaged`,`rental_fee`,`replacement_fee`,`is_active`,`created_at`) VALUES
(1,'PDL-STD','Paddle (standard)',1,16,0,0,'80.00','1800.00',1,'2026-11-05 17:36:47'),
(2,'PDL-PRO','Paddle (carbon pro)',1,6,0,0,'150.00','6500.00',1,'2026-11-05 17:36:47'),
(3,'BALL-IN','Indoor balls (set of 3)',1,20,0,0,'40.00','450.00',1,'2026-11-05 17:36:47'),
(4,'BALL-OUT','Outdoor balls (set of 3)',1,10,0,0,'40.00','450.00',1,'2026-11-05 17:36:47'),
(5,'TOWEL','Court towel',1,25,0,0,'20.00','250.00',1,'2026-11-05 17:36:47');

-- pb_equipment_moves (5 rows)
INSERT INTO `pb_equipment_moves` (`id`,`equipment_id`,`move`,`qty`,`rental_id`,`note`,`user_id`,`created_at`) VALUES
(1,1,'purchase',16,NULL,'Opening count',NULL,'2026-11-05 17:36:47'),
(2,2,'purchase',6,NULL,'Opening count',NULL,'2026-11-05 17:36:47'),
(3,3,'purchase',20,NULL,'Opening count',NULL,'2026-11-05 17:36:47'),
(4,4,'purchase',10,NULL,'Opening count',NULL,'2026-11-05 17:36:47'),
(5,5,'purchase',25,NULL,'Opening count',NULL,'2026-11-05 17:36:47');

-- pb_membership_plans (3 rows)
INSERT INTO `pb_membership_plans` (`id`,`code`,`name`,`period`,`price`,`included_hours`,`discount_pct`,`coffee_discount_pct`,`advance_days`,`is_active`,`created_at`) VALUES
(1,'MON-BASIC','Monthly Player','monthly','1500.00','4.00','10.00','5.00',14,1,'2026-11-05 17:36:47'),
(2,'MON-PLUS','Monthly Plus','monthly','3200.00','10.00','15.00','10.00',21,1,'2026-11-05 17:36:47'),
(3,'ANNUAL','Annual Club Member','annual','15000.00','60.00','20.00','10.00',30,1,'2026-11-05 17:36:47');

-- cw_vehicle_classes (6 rows)
INSERT INTO `cw_vehicle_classes` (`id`,`code`,`name`,`sort_order`,`is_active`) VALUES
(1,'MC','Motorcycle',1,1),
(2,'SEDAN','Sedan',2,1),
(3,'HATCH','Hatchback',3,1),
(4,'SUV','SUV / Crossover',4,1),
(5,'PICKUP','Pickup',5,1),
(6,'VAN','Van',6,1);

-- cw_bays (4 rows)
INSERT INTO `cw_bays` (`id`,`code`,`name`,`branch_id`,`bay_type`,`vehicle_classes`,`equipment`,`status`,`current_job_id`,`status_at`,`sort_order`,`created_at`) VALUES
(1,'B1','Bay 1',1,'wash','2,3,4,5,6','Pressure washer, foam cannon','available',NULL,NULL,1,'2026-11-05 17:36:47'),
(2,'B2','Bay 2',1,'wash','2,3,4,5,6','Pressure washer, foam cannon','available',NULL,NULL,2,'2026-11-05 17:36:47'),
(3,'B3','Bay 3 (Moto)',1,'wash','1','Low-pressure washer, stand','available',NULL,NULL,3,'2026-11-05 17:36:47'),
(4,'B4','Detailing Bay',1,'detailing','','Polisher, extractor, steam cleaner','available',NULL,NULL,4,'2026-11-05 17:36:47');

-- cw_services (10 rows)
INSERT INTO `cw_services` (`id`,`code`,`name`,`category`,`description`,`est_minutes`,`attendants`,`is_package`,`package_items`,`is_addon`,`is_active`,`sort_order`,`created_at`,`updated_at`) VALUES
(1,'BASIC','Basic Exterior Wash','wash','Basic Exterior Wash',25,1,0,NULL,0,1,1,'2026-11-05 17:36:47',NULL),
(2,'INOUT','Interior + Exterior Wash','wash','Interior + Exterior Wash',45,2,0,NULL,0,1,2,'2026-11-05 17:36:47',NULL),
(3,'PREMIUM','Premium Wash (wash, vacuum, tire black, wax)','wash','Premium Wash (wash, vacuum, tire black, wax)',60,2,0,NULL,0,1,3,'2026-11-05 17:36:47',NULL),
(4,'MOTO','Motorcycle Wash','wash','Motorcycle Wash',20,1,0,NULL,0,1,4,'2026-11-05 17:36:47',NULL),
(5,'UNDER','Underwash','add_on','Underwash',15,1,0,NULL,1,1,5,'2026-11-05 17:36:47',NULL),
(6,'VACUUM','Vacuum','add_on','Vacuum',15,1,0,NULL,1,1,6,'2026-11-05 17:36:47',NULL),
(7,'ENGINE','Engine Bay Cleaning','add_on','Engine Bay Cleaning',20,1,0,NULL,1,1,7,'2026-11-05 17:36:47',NULL),
(8,'WAX','Wax and Polish','add_on','Wax and Polish',30,1,0,NULL,1,1,8,'2026-11-05 17:36:47',NULL),
(9,'DETAIL-INT','Interior Detailing','detailing','Interior Detailing',120,2,0,NULL,0,1,9,'2026-11-05 17:36:47',NULL),
(10,'DETAIL-EXT','Exterior Detailing (clay, polish, sealant)','detailing','Exterior Detailing (clay, polish, sealant)',150,2,0,NULL,0,1,10,'2026-11-05 17:36:47',NULL);

-- cw_service_prices (49 rows)
INSERT INTO `cw_service_prices` (`id`,`service_id`,`vehicle_class_id`,`price`,`est_minutes`) VALUES
(1,1,1,'120.00',25),
(2,1,2,'200.00',25),
(3,1,3,'190.00',25),
(4,1,4,'250.00',31),
(5,1,5,'260.00',25),
(6,1,6,'300.00',31),
(7,2,2,'350.00',45),
(8,2,3,'330.00',45),
(9,2,4,'420.00',56),
(10,2,5,'440.00',45),
(11,2,6,'500.00',56),
(12,3,2,'550.00',60),
(13,3,3,'520.00',60),
(14,3,4,'650.00',75),
(15,3,5,'680.00',60),
(16,3,6,'750.00',75),
(17,4,1,'150.00',20),
(18,5,2,'150.00',15),
(19,5,3,'150.00',15),
(20,5,4,'200.00',19),
(21,5,5,'220.00',15),
(22,5,6,'250.00',19),
(23,6,1,'60.00',15),
(24,6,2,'100.00',15),
(25,6,3,'100.00',15),
(26,6,4,'130.00',19),
(27,6,5,'130.00',15),
(28,6,6,'160.00',19),
(29,7,2,'250.00',20),
(30,7,3,'250.00',20),
(31,7,4,'300.00',25),
(32,7,5,'320.00',20),
(33,7,6,'350.00',25),
(34,8,1,'150.00',30),
(35,8,2,'400.00',30),
(36,8,3,'380.00',30),
(37,8,4,'500.00',38),
(38,8,5,'520.00',30),
(39,8,6,'600.00',38),
(40,9,2,'1800.00',120),
(41,9,3,'1700.00',120),
(42,9,4,'2300.00',150),
(43,9,5,'2400.00',120),
(44,9,6,'2800.00',150),
(45,10,2,'2500.00',150),
(46,10,3,'2300.00',150),
(47,10,4,'3000.00',188),
(48,10,5,'3100.00',150),
(49,10,6,'3500.00',188);

-- cw_service_materials (31 rows)
INSERT INTO `cw_service_materials` (`id`,`service_id`,`vehicle_class_id`,`item_id`,`qty`,`uom_id`,`qty_base`) VALUES
(1,1,NULL,4,'80.0000',7,'0.080000'),
(2,1,NULL,6,'25.0000',7,'0.025000'),
(3,1,NULL,7,'20.0000',7,'0.020000'),
(4,1,NULL,11,'300.0000',7,'0.300000'),
(5,2,NULL,4,'100.0000',7,'0.100000'),
(6,2,NULL,6,'30.0000',7,'0.030000'),
(7,2,NULL,7,'25.0000',7,'0.025000'),
(8,2,NULL,11,'350.0000',7,'0.350000'),
(9,4,NULL,4,'40.0000',7,'0.040000'),
(10,4,NULL,6,'10.0000',7,'0.010000'),
(11,4,NULL,11,'120.0000',7,'0.120000'),
(12,2,NULL,8,'30.0000',7,'0.030000'),
(13,3,2,4,'100.0000',7,'0.100000'),
(14,3,2,6,'30.0000',7,'0.030000'),
(15,3,2,7,'20.0000',7,'0.020000'),
(16,3,2,9,'25.0000',5,'0.025000'),
(17,3,2,12,'1.0000',NULL,'1.000000'),
(18,3,NULL,4,'130.0000',7,'0.130000'),
(19,3,NULL,6,'40.0000',7,'0.040000'),
(20,3,NULL,7,'25.0000',7,'0.025000'),
(21,3,NULL,9,'35.0000',5,'0.035000'),
(22,3,NULL,12,'1.0000',NULL,'1.000000'),
(23,5,NULL,5,'60.0000',7,'0.060000'),
(24,7,NULL,5,'120.0000',7,'0.120000'),
(25,8,NULL,9,'30.0000',5,'0.030000'),
(26,8,NULL,10,'15.0000',5,'0.015000'),
(27,9,NULL,8,'250.0000',7,'0.250000'),
(28,9,NULL,12,'1.0000',NULL,'1.000000'),
(29,10,NULL,10,'120.0000',5,'0.120000'),
(30,10,NULL,9,'80.0000',5,'0.080000'),
(31,10,NULL,4,'150.0000',7,'0.150000');

-- cf_categories (8 rows)
INSERT INTO `cf_categories` (`id`,`name`,`income_account_id`,`sort_order`,`is_active`) VALUES
(1,'Hot Coffee',60,1,1),
(2,'Iced Coffee',60,2,1),
(3,'Non-Coffee',60,3,1),
(4,'Tea and Milk Tea',60,4,1),
(5,'Frappes',60,5,1),
(6,'Pastries and Cakes',61,6,1),
(7,'Sandwiches',61,7,1),
(8,'Add-ons',60,8,1);

-- cf_items (12 rows)
INSERT INTO `cf_items` (`id`,`sku`,`name`,`category_id`,`description`,`photo`,`price`,`cost_estimate`,`tax_class`,`prep_minutes`,`temps`,`status`,`online`,`sort_order`,`created_at`,`updated_at`) VALUES
(1,'CF-AMR','Americano',1,'Double espresso over water',NULL,'140.00','38.00','vat',4,'hot,iced','available',1,0,'2026-11-05 17:36:47',NULL),
(2,'CF-LAT','Cafe Latte',1,'Espresso with steamed or cold milk',NULL,'160.00','38.00','vat',4,'hot,iced','available',1,0,'2026-11-05 17:36:47',NULL),
(3,'CF-CAP','Cappuccino',1,'Espresso, milk and thick foam',NULL,'160.00','38.00','vat',4,'hot','available',1,0,'2026-11-05 17:36:47',NULL),
(4,'CF-SPL','Spanish Latte',2,'Latte sweetened with condensed milk',NULL,'180.00','38.00','vat',4,'hot,iced','available',1,0,'2026-11-05 17:36:47',NULL),
(5,'CF-CML','Caramel Macchiato',2,'Vanilla, milk, espresso and caramel',NULL,'185.00','38.00','vat',4,'hot,iced','available',1,0,'2026-11-05 17:36:47',NULL),
(6,'CF-MOC','Chocolate',3,'Rich chocolate and milk',NULL,'150.00','42.00','vat',4,'hot,iced','available',1,0,'2026-11-05 17:36:47',NULL),
(7,'CF-MAT','Matcha Latte',3,'Ceremonial-grade matcha and milk',NULL,'180.00','42.00','vat',4,'hot,iced','available',1,0,'2026-11-05 17:36:47',NULL),
(8,'CF-MTEA','Classic Milk Tea',4,'Black tea, milk, choice of pearls',NULL,'130.00','42.00','vat',4,'iced','available',1,0,'2026-11-05 17:36:47',NULL),
(9,'CF-FRP','Mocha Frappe',5,'Blended coffee, chocolate and ice',NULL,'190.00','42.00','vat',6,'iced','available',1,0,'2026-11-05 17:36:47',NULL),
(10,'CF-CRO','Butter Croissant',6,'Flaky, baked fresh each morning',NULL,'95.00','45.00','vat',3,'','available',1,0,'2026-11-05 17:36:47',NULL),
(11,'CF-CAKE','Chocolate Cake',6,'A slice of dark chocolate cake',NULL,'145.00','45.00','vat',2,'','available',1,0,'2026-11-05 17:36:47',NULL),
(12,'CF-HCS','Ham and Cheese Sandwich',7,'Smoked ham and cheddar on toasted ciabatta',NULL,'185.00','45.00','vat',8,'','available',1,0,'2026-11-05 17:36:47',NULL);

-- cf_variants (27 rows)
INSERT INTO `cf_variants` (`id`,`item_id`,`name`,`price`,`sort_order`,`is_active`) VALUES
(1,1,'Small','120.00',0,1),
(2,1,'Medium','140.00',1,1),
(3,1,'Large','160.00',2,1),
(4,2,'Small','140.00',0,1),
(5,2,'Medium','160.00',1,1),
(6,2,'Large','180.00',2,1),
(7,3,'Small','140.00',0,1),
(8,3,'Medium','160.00',1,1),
(9,3,'Large','180.00',2,1),
(10,4,'Small','160.00',0,1),
(11,4,'Medium','180.00',1,1),
(12,4,'Large','200.00',2,1),
(13,5,'Small','165.00',0,1),
(14,5,'Medium','185.00',1,1),
(15,5,'Large','205.00',2,1),
(16,6,'Small','130.00',0,1),
(17,6,'Medium','150.00',1,1),
(18,6,'Large','170.00',2,1),
(19,7,'Small','160.00',0,1),
(20,7,'Medium','180.00',1,1),
(21,7,'Large','200.00',2,1),
(22,8,'Small','110.00',0,1),
(23,8,'Medium','130.00',1,1),
(24,8,'Large','150.00',2,1),
(25,9,'Small','170.00',0,1),
(26,9,'Medium','190.00',1,1),
(27,9,'Large','210.00',2,1);

-- cf_modifier_groups (6 rows)
INSERT INTO `cf_modifier_groups` (`id`,`name`,`min_pick`,`max_pick`,`temp_only`,`excludes_group_id`,`sort_order`,`is_active`) VALUES
(1,'Sweetness',1,1,'',NULL,1,1),
(2,'Milk',0,1,'',NULL,2,1),
(3,'Extra shots',0,2,'',NULL,3,1),
(4,'Syrup',0,2,'',NULL,4,1),
(5,'Toppings',0,2,'',NULL,5,1),
(6,'Ice level',0,1,'iced',NULL,6,1);

-- cf_modifier_options (15 rows)
INSERT INTO `cf_modifier_options` (`id`,`group_id`,`name`,`price`,`item_id`,`qty_base`,`replaces_item_id`,`is_default`,`sort_order`,`is_active`) VALUES
(1,1,'0%','0.00',NULL,'0.000000',NULL,0,0,1),
(2,1,'25%','0.00',20,'0.005000',NULL,0,1,1),
(3,1,'50%','0.00',20,'0.010000',NULL,1,2,1),
(4,1,'75%','0.00',20,'0.015000',NULL,0,3,1),
(5,1,'100%','0.00',20,'0.020000',NULL,0,4,1),
(6,2,'Fresh milk','0.00',NULL,'0.000000',NULL,1,5,1),
(7,2,'Oat milk','40.00',15,'0.000000',14,0,6,1),
(8,3,'Extra espresso shot','40.00',13,'0.009000',NULL,0,7,1),
(9,4,'Vanilla syrup','30.00',17,'0.015000',NULL,0,8,1),
(10,4,'Caramel syrup','30.00',18,'0.015000',NULL,0,9,1),
(11,5,'Whipped cream','30.00',16,'0.030000',NULL,0,10,1),
(12,5,'Chocolate drizzle','20.00',19,'0.010000',NULL,0,11,1),
(13,5,'Tapioca pearls','25.00',23,'0.050000',NULL,0,12,1),
(14,6,'Regular ice','0.00',NULL,'0.000000',NULL,1,13,1),
(15,6,'Less ice','0.00',NULL,'0.000000',NULL,0,14,1);

-- cf_item_modifier_groups (36 rows)
INSERT INTO `cf_item_modifier_groups` (`item_id`,`group_id`) VALUES
(1,1),
(1,3),
(1,4),
(1,6),
(2,1),
(2,2),
(2,3),
(2,4),
(2,5),
(2,6),
(3,1),
(3,2),
(3,3),
(3,4),
(4,2),
(4,3),
(4,5),
(4,6),
(5,1),
(5,2),
(5,3),
(5,4),
(5,5),
(5,6),
(6,1),
(6,2),
(6,5),
(6,6),
(7,1),
(7,2),
(7,5),
(7,6),
(8,1),
(8,5),
(8,6),
(9,5);

-- cf_recipe_lines (105 rows)
INSERT INTO `cf_recipe_lines` (`id`,`menu_item_id`,`variant_id`,`temp`,`item_id`,`qty`,`uom_id`,`qty_base`) VALUES
(1,1,1,'',13,'14.0000',5,'0.014000'),
(2,1,1,'iced',25,'150.0000',5,'0.150000'),
(3,1,2,'',13,'18.0000',5,'0.018000'),
(4,1,2,'iced',25,'150.0000',5,'0.150000'),
(5,1,3,'',13,'20.0000',5,'0.020000'),
(6,1,3,'iced',25,'150.0000',5,'0.150000'),
(7,1,NULL,'hot',31,'1.0000',NULL,'1.000000'),
(8,1,NULL,'iced',32,'1.0000',NULL,'1.000000'),
(9,1,NULL,'iced',33,'1.0000',NULL,'1.000000'),
(10,2,4,'',13,'14.0000',5,'0.014000'),
(11,2,4,'hot',14,'180.0000',7,'0.180000'),
(12,2,4,'iced',14,'140.0000',7,'0.140000'),
(13,2,4,'iced',25,'150.0000',5,'0.150000'),
(14,2,5,'',13,'18.0000',5,'0.018000'),
(15,2,5,'hot',14,'220.0000',7,'0.220000'),
(16,2,5,'iced',14,'180.0000',7,'0.180000'),
(17,2,5,'iced',25,'150.0000',5,'0.150000'),
(18,2,6,'',13,'20.0000',5,'0.020000'),
(19,2,6,'hot',14,'250.0000',7,'0.250000'),
(21,2,6,'iced',25,'150.0000',5,'0.150000'),
(22,2,NULL,'hot',31,'1.0000',NULL,'1.000000'),
(23,2,NULL,'iced',32,'1.0000',NULL,'1.000000'),
(24,2,NULL,'iced',33,'1.0000',NULL,'1.000000'),
(25,3,7,'',13,'14.0000',5,'0.014000'),
(26,3,7,'hot',14,'180.0000',7,'0.180000'),
(27,3,7,'iced',14,'140.0000',7,'0.140000'),
(28,3,7,'iced',25,'150.0000',5,'0.150000'),
(29,3,8,'',13,'18.0000',5,'0.018000'),
(30,3,8,'hot',14,'220.0000',7,'0.220000'),
(31,3,8,'iced',14,'180.0000',7,'0.180000'),
(32,3,8,'iced',25,'150.0000',5,'0.150000'),
(33,3,9,'',13,'20.0000',5,'0.020000'),
(34,3,9,'hot',14,'250.0000',7,'0.250000'),
(35,3,9,'iced',14,'210.0000',7,'0.210000'),
(36,3,9,'iced',25,'150.0000',5,'0.150000'),
(37,3,NULL,'hot',31,'1.0000',NULL,'1.000000'),
(38,3,NULL,'iced',32,'1.0000',NULL,'1.000000'),
(39,3,NULL,'iced',33,'1.0000',NULL,'1.000000'),
(40,4,10,'',13,'14.0000',5,'0.014000'),
(41,4,10,'hot',14,'180.0000',7,'0.180000'),
(42,4,10,'iced',14,'140.0000',7,'0.140000'),
(43,4,10,'iced',25,'150.0000',5,'0.150000'),
(44,4,11,'',13,'18.0000',5,'0.018000'),
(45,4,11,'hot',14,'220.0000',7,'0.220000'),
(46,4,11,'iced',14,'180.0000',7,'0.180000'),
(47,4,11,'iced',25,'150.0000',5,'0.150000'),
(48,4,12,'',13,'20.0000',5,'0.020000'),
(49,4,12,'hot',14,'250.0000',7,'0.250000'),
(50,4,12,'iced',14,'210.0000',7,'0.210000'),
(51,4,12,'iced',25,'150.0000',5,'0.150000'),
(52,4,NULL,'hot',31,'1.0000',NULL,'1.000000'),
(53,4,NULL,'iced',32,'1.0000',NULL,'1.000000'),
(54,4,NULL,'iced',33,'1.0000',NULL,'1.000000'),
(55,5,13,'',13,'14.0000',5,'0.014000'),
(56,5,13,'hot',14,'180.0000',7,'0.180000'),
(57,5,13,'iced',14,'140.0000',7,'0.140000'),
(58,5,13,'iced',25,'150.0000',5,'0.150000'),
(59,5,14,'',13,'18.0000',5,'0.018000'),
(60,5,14,'hot',14,'220.0000',7,'0.220000'),
(61,5,14,'iced',14,'180.0000',7,'0.180000'),
(62,5,14,'iced',25,'150.0000',5,'0.150000'),
(63,5,15,'',13,'20.0000',5,'0.020000'),
(64,5,15,'hot',14,'250.0000',7,'0.250000'),
(65,5,15,'iced',14,'210.0000',7,'0.210000'),
(66,5,15,'iced',25,'150.0000',5,'0.150000'),
(67,5,NULL,'hot',31,'1.0000',NULL,'1.000000'),
(68,5,NULL,'iced',32,'1.0000',NULL,'1.000000'),
(69,5,NULL,'iced',33,'1.0000',NULL,'1.000000'),
(70,5,NULL,'',17,'15.0000',7,'0.015000'),
(71,5,NULL,'',18,'15.0000',7,'0.015000'),
(72,2,6,'iced',14,'250.0000',7,'0.250000'),
(73,2,6,'iced',20,'20.0000',7,'0.020000'),
(74,6,NULL,'',19,'30.0000',7,'0.030000'),
(75,6,NULL,'',14,'220.0000',7,'0.220000'),
(76,6,NULL,'iced',25,'180.0000',5,'0.180000'),
(77,6,NULL,'hot',31,'1.0000',NULL,'1.000000'),
(78,6,NULL,'iced',32,'1.0000',NULL,'1.000000'),
(79,6,NULL,'iced',33,'1.0000',NULL,'1.000000'),
(80,7,NULL,'',21,'6.0000',5,'0.006000'),
(81,7,NULL,'',14,'220.0000',7,'0.220000'),
(82,7,NULL,'iced',25,'180.0000',5,'0.180000'),
(83,7,NULL,'hot',31,'1.0000',NULL,'1.000000'),
(84,7,NULL,'iced',32,'1.0000',NULL,'1.000000'),
(85,7,NULL,'iced',33,'1.0000',NULL,'1.000000'),
(86,8,NULL,'',22,'8.0000',5,'0.008000'),
(87,8,NULL,'',14,'120.0000',7,'0.120000'),
(88,8,NULL,'iced',25,'180.0000',5,'0.180000'),
(89,8,NULL,'hot',31,'1.0000',NULL,'1.000000'),
(90,8,NULL,'iced',32,'1.0000',NULL,'1.000000'),
(91,8,NULL,'iced',33,'1.0000',NULL,'1.000000'),
(92,9,NULL,'',24,'35.0000',5,'0.035000'),
(93,9,NULL,'',13,'14.0000',5,'0.014000'),
(94,9,NULL,'',19,'20.0000',7,'0.020000'),
(95,9,NULL,'',14,'150.0000',7,'0.150000'),
(96,9,NULL,'iced',25,'180.0000',5,'0.180000'),
(97,9,NULL,'hot',31,'1.0000',NULL,'1.000000'),
(98,9,NULL,'iced',32,'1.0000',NULL,'1.000000'),
(99,9,NULL,'iced',33,'1.0000',NULL,'1.000000'),
(100,10,NULL,'',26,'1.0000',NULL,'1.000000'),
(101,10,NULL,'',34,'1.0000',NULL,'1.000000');
INSERT INTO `cf_recipe_lines` (`id`,`menu_item_id`,`variant_id`,`temp`,`item_id`,`qty`,`uom_id`,`qty_base`) VALUES
(102,11,NULL,'',27,'1.0000',NULL,'1.000000'),
(103,12,NULL,'',28,'1.0000',NULL,'1.000000'),
(104,12,NULL,'',29,'60.0000',5,'0.060000'),
(105,12,NULL,'',30,'30.0000',5,'0.030000'),
(106,12,NULL,'',34,'1.0000',NULL,'1.000000');

-- cf_tables (8 rows)
INSERT INTO `cf_tables` (`id`,`code`,`branch_id`,`seats`,`area`,`status`,`status_at`,`is_active`) VALUES
(1,'T1',1,2,'Indoor','open',NULL,1),
(2,'T2',1,2,'Indoor','open',NULL,1),
(3,'T3',1,4,'Indoor','open',NULL,1),
(4,'T4',1,4,'Indoor','open',NULL,1),
(5,'T5',1,6,'Courtside','open',NULL,1),
(6,'T6',1,4,'Courtside','open',NULL,1),
(7,'L1',1,4,'Carwash lounge','open',NULL,1),
(8,'L2',1,4,'Carwash lounge','open',NULL,1);

-- cf_delivery_zones (3 rows)
INSERT INTO `cf_delivery_zones` (`id`,`name`,`areas`,`fee`,`min_order`,`est_minutes`,`open_time`,`close_time`,`is_active`) VALUES
(1,'Santolan and Rosario','Santolan, Rosario, Maybunga','49.00','300.00',25,'08:00:00','20:00:00',1),
(2,'Pasig Center','Kapitolyo, San Antonio, Ugong','79.00','400.00',35,'08:00:00','20:00:00',1),
(3,'Marikina West','Concepcion, Tumana, Malanday','99.00','500.00',45,'08:00:00','20:00:00',1);

-- cf_promotions (3 rows)
INSERT INTO `cf_promotions` (`id`,`code`,`name`,`kind`,`value`,`applies_to`,`target_id`,`min_order`,`happy_from`,`happy_to`,`days`,`starts_on`,`ends_on`,`max_uses`,`uses`,`per_customer`,`stackable`,`online_only`,`is_active`,`created_at`) VALUES
(1,NULL,'Happy Hour 20% off Iced Coffee','percent','20.00','category',2,'0.00','14:00:00','16:00:00','1,2,3,4,5',NULL,NULL,0,0,0,0,0,1,'2026-11-05 17:36:47'),
(2,'WELCOME50','Welcome voucher P50 off','fixed','50.00','order',NULL,'250.00',NULL,NULL,'1,2,3,4,5,6,7',NULL,NULL,0,0,1,0,0,1,'2026-11-05 17:36:47'),
(3,NULL,'Croissant Buy 1 Take 1 (Saturday)','bogo','0.00','item',10,'0.00',NULL,NULL,'6',NULL,NULL,0,0,0,0,0,1,'2026-11-05 17:36:47');

-- ---------------------------------------------------------------------
--  4. AUDIT TRAIL PROTECTION (created after the data is loaded)
-- ---------------------------------------------------------------------
-- ---------------------------------------------------------------------
--  Audit trail protection: entries can never be changed or deleted,
--  not even by administrators or directly in the database.
-- ---------------------------------------------------------------------
DROP TRIGGER IF EXISTS trg_audit_trail_no_update;
DROP TRIGGER IF EXISTS trg_audit_trail_no_delete;

DELIMITER $$
CREATE TRIGGER trg_audit_trail_no_update BEFORE UPDATE ON audit_trail
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Audit trail entries are read-only and cannot be changed.';
END$$

CREATE TRIGGER trg_audit_trail_no_delete BEFORE DELETE ON audit_trail
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Audit trail entries are permanent and cannot be deleted.';
END$$
DELIMITER ;

-- ---------------------------------------------------------------------
--  5. PLATFORM DATABASE (multi-company: Super Admin, companies, codes, usernames)
--     The program finds it through storage/platform/multi_company.json.
-- ---------------------------------------------------------------------
CREATE DATABASE IF NOT EXISTS `gsmart_multibusiness_master` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `gsmart_multibusiness_master`;
DROP TABLE IF EXISTS `registration_attempts`;
DROP TABLE IF EXISTS `platform_settings`;
DROP TABLE IF EXISTS `platform_audit`;
DROP TABLE IF EXISTS `company_provisioning_log`;
DROP TABLE IF EXISTS `user_company_links`;
DROP TABLE IF EXISTS `user_company_memberships`;
DROP TABLE IF EXISTS `company_codes`;
DROP TABLE IF EXISTS `company_databases`;
DROP TABLE IF EXISTS `companies`;
DROP TABLE IF EXISTS `super_admins`;
-- =====================================================================
--  G-SMaRT Multi-Business System - master (platform) database
--  MySQL 5.5.3+ / 5.6 / 5.7 / 8.x and MariaDB 5.5+
--
--  One master database serves every company. It holds the companies,
--  the database each company uses, their Company Codes, which company
--  every username belongs to, the Super Admin accounts and the
--  platform's own audit log. Company records (transactions, lists,
--  users and their roles) stay in each company's own database.
--
--  The system creates this database and runs this file itself when the
--  first company is registered (System Administration > Multi-Company
--  Setup). Every statement can be run again safely.
-- =====================================================================


-- Super Admin accounts: they manage the platform and every company, and belong to no company
CREATE TABLE IF NOT EXISTS super_admins (
  id                   INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  username             VARCHAR(50)  NOT NULL,
  password_hash        VARCHAR(255) NOT NULL,
  full_name            VARCHAR(120) NOT NULL,
  email                VARCHAR(120) NULL,
  status               ENUM('active','inactive','locked') NOT NULL DEFAULT 'active',
  must_change_password TINYINT(1)   NOT NULL DEFAULT 0,
  password_changed_at  DATETIME     NULL,
  failed_attempts      INT          NOT NULL DEFAULT 0,
  last_login_at        DATETIME     NULL,
  last_login_ip        VARCHAR(45)  NULL,
  created_by           INT UNSIGNED NULL,
  created_at           TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_super_admins_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The companies. A company is usable only while its status is 'active'.
CREATE TABLE IF NOT EXISTS companies (
  id                  INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name                VARCHAR(150) NOT NULL,
  address             VARCHAR(255) NULL,
  contact_person      VARCHAR(120) NULL,
  phone               VARCHAR(60)  NULL,
  email               VARCHAR(120) NULL,
  tin                 VARCHAR(40)  NULL,
  status              ENUM('provisioning','active','failed','inactive') NOT NULL DEFAULT 'provisioning',
  owner_user_id       INT UNSIGNED NULL,               -- the Company Owner: a user id inside the company database
  require_approval    TINYINT(1)   NOT NULL DEFAULT 1, -- employees who join with the Company Code wait for approval
  join_role_id        INT UNSIGNED NULL,               -- role suggested for (or, without approval, given to) employees who join
  template_company_id INT UNSIGNED NULL,               -- the company whose set-up was copied
  notes               VARCHAR(255) NULL,
  last_error          TEXT         NULL,               -- why the last set-up attempt failed
  created_by          INT UNSIGNED NULL,               -- super_admins.id
  created_at          TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  activated_at        DATETIME     NULL,
  deactivated_at      DATETIME     NULL,
  updated_at          DATETIME     NULL,
  UNIQUE KEY uq_companies_name (name),
  KEY ix_companies_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Company -> database. The database name is made by the system and never typed by a user.
CREATE TABLE IF NOT EXISTS company_databases (
  company_id          INT UNSIGNED NOT NULL PRIMARY KEY,
  db_name             VARCHAR(64)  NOT NULL,
  is_primary          TINYINT(1)   NOT NULL DEFAULT 0, -- the original database (Company 1): never created or dropped by the platform
  created_by_platform TINYINT(1)   NOT NULL DEFAULT 0, -- 1 = the platform created it (and may drop it if its set-up fails)
  table_count         INT          NULL,
  triggers_ok         TINYINT(1)   NOT NULL DEFAULT 0, -- audit trail protection triggers are in place
  created_at          TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  verified_at         DATETIME     NULL,
  UNIQUE KEY uq_company_databases_name (db_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Company Codes: an employee types one to say which company they are joining. It is never a password.
-- Only one code of a company is 'active'; a regenerated code retires the old one for good.
CREATE TABLE IF NOT EXISTS company_codes (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  company_id  INT UNSIGNED NOT NULL,
  code        VARCHAR(20)  NOT NULL,
  status      ENUM('active','disabled','retired') NOT NULL DEFAULT 'active',
  expires_at  DATETIME     NULL,
  created_by  VARCHAR(80)  NULL,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  retired_at  DATETIME     NULL,
  UNIQUE KEY uq_company_codes_code (code),
  KEY ix_company_codes_company (company_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which company every username belongs to (the log-in page reads it). Usernames are unique across companies.
-- The account itself (password, roles, lock-out) stays in the company database.
CREATE TABLE IF NOT EXISTS user_company_memberships (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  company_id      INT UNSIGNED NOT NULL,
  company_user_id INT UNSIGNED NOT NULL,
  username        VARCHAR(50)  NOT NULL,
  full_name       VARCHAR(120) NULL,
  email           VARCHAR(120) NULL,
  status          VARCHAR(12)  NOT NULL DEFAULT 'active',  -- active, inactive, locked, pending, rejected
  created_via     VARCHAR(12)  NOT NULL DEFAULT 'admin',   -- admin, registration, provisioning, setup (never 'link': see user_company_links)
  joined_at       DATETIME     NULL,
  updated_at      DATETIME     NULL,
  UNIQUE KEY uq_memberships_username (username),
  UNIQUE KEY uq_memberships_company_user (company_id, company_user_id),
  KEY ix_memberships_company (company_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Access to another company: a user of one company (home) who may also work in another company with the same
-- log-in, switching between them from the top bar. The other company holds a linked account (users.created_via =
-- 'link') with its own roles; it never logs in by itself. Made by that company's administrator (User Accounts).
CREATE TABLE IF NOT EXISTS user_company_links (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  home_company_id INT UNSIGNED NOT NULL,
  home_user_id    INT UNSIGNED NOT NULL,
  username        VARCHAR(50)  NOT NULL,
  company_id      INT UNSIGNED NOT NULL,              -- the company the user may switch to
  company_user_id INT UNSIGNED NOT NULL,              -- the linked account in that company's database
  status          VARCHAR(12)  NOT NULL DEFAULT 'active',  -- active, removed
  granted_by      VARCHAR(80)  NULL,
  granted_at      DATETIME     NULL,
  removed_by      VARCHAR(80)  NULL,
  removed_at      DATETIME     NULL,
  removed_reason  VARCHAR(255) NULL,
  last_switch_at  DATETIME     NULL,
  UNIQUE KEY uq_links_home_company (home_company_id, home_user_id, company_id),
  UNIQUE KEY uq_links_company_user (company_id, company_user_id),
  KEY ix_links_company (company_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every step of setting up a company database, for the Super Admin to follow and to recover from
CREATE TABLE IF NOT EXISTS company_provisioning_log (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  company_id INT UNSIGNED NOT NULL,
  attempt    INT          NOT NULL DEFAULT 1,
  step       VARCHAR(60)  NOT NULL,
  ok         TINYINT(1)   NOT NULL DEFAULT 1,
  message    TEXT         NULL,
  created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_provisioning_company (company_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The platform's own audit log: companies created, changed, switched on and off, owners, codes,
-- Super Admin log-ins and every time a Super Admin opened a company
CREATE TABLE IF NOT EXISTS platform_audit (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  actor_type  VARCHAR(12)  NOT NULL,              -- super_admin, owner, user, guest, system
  actor_id    INT UNSIGNED NULL,
  actor_name  VARCHAR(80)  NULL,
  company_id  INT UNSIGNED NULL,
  action      VARCHAR(40)  NOT NULL,
  details     TEXT         NULL,
  ip_address  VARCHAR(45)  NULL,
  KEY ix_platform_audit_company (company_id, id),
  KEY ix_platform_audit_action (action, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Platform-wide settings (database name prefix for new companies, default approval rule, ...)
CREATE TABLE IF NOT EXISTS platform_settings (
  setting_key   VARCHAR(60) NOT NULL PRIMARY KEY,
  setting_value TEXT        NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Attempts on the join page, so Company Codes cannot be guessed by trying many of them
CREATE TABLE IF NOT EXISTS registration_attempts (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  ip_address  VARCHAR(45)  NOT NULL,
  ok          TINYINT(1)   NOT NULL DEFAULT 0,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_registration_attempts_ip (ip_address, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- super_admins (1 rows)
INSERT INTO `super_admins` (`id`,`username`,`password_hash`,`full_name`,`email`,`status`,`must_change_password`,`password_changed_at`,`failed_attempts`,`last_login_at`,`last_login_ip`,`created_by`,`created_at`) VALUES
(1,'superadmin','$2y$10$T6fA90NldIaVxaqIfZap4.ixwVgZ.z5HS5Qw4gZ/X.aDrRdziDX7q','Platform Super Admin','superadmin@gsmart.local','active',0,'2026-11-05 17:36:47',0,NULL,NULL,NULL,'2026-11-05 17:36:47');

-- companies (1 rows)
INSERT INTO `companies` (`id`,`name`,`address`,`contact_person`,`phone`,`email`,`tin`,`status`,`owner_user_id`,`require_approval`,`join_role_id`,`template_company_id`,`notes`,`last_error`,`created_by`,`created_at`,`activated_at`,`deactivated_at`,`updated_at`) VALUES
(1,'Clubhouse Sports & Leisure Hub','18 Marcos Highway, Brgy. Santolan, Pasig City, Metro Manila','Liza Mercado','(02) 8706-2210','hello@clubhousehub.test','010-555-210-000','active',1,0,NULL,NULL,'The original database, registered as Company 1',NULL,NULL,'2026-11-05 17:36:47','2026-11-05 17:36:47',NULL,NULL);

-- company_databases (1 rows)
INSERT INTO `company_databases` (`company_id`,`db_name`,`is_primary`,`created_by_platform`,`table_count`,`triggers_ok`,`created_at`,`verified_at`) VALUES
(1,'gsmart_multibusiness',1,0,152,1,'2026-11-05 17:36:47','2026-11-05 17:36:47');

-- company_codes (1 rows)
INSERT INTO `company_codes` (`id`,`company_id`,`code`,`status`,`expires_at`,`created_by`,`created_at`,`retired_at`) VALUES
(1,1,'CSLGK2T8','active',NULL,'setup:admin','2026-11-05 17:36:47',NULL);

-- user_company_memberships (12 rows)
INSERT INTO `user_company_memberships` (`id`,`company_id`,`company_user_id`,`username`,`full_name`,`email`,`status`,`created_via`,`joined_at`,`updated_at`) VALUES
(1,1,1,'admin','Liza Mercado','admin@clubhousehub.test','active','admin','2026-11-05 17:36:46','2026-11-05 17:36:47'),
(2,1,2,'pbmanager','Paolo Bautista','pbmanager@clubhousehub.test','active','admin','2026-11-05 17:36:46','2026-11-05 17:36:47'),
(3,1,3,'cwmanager','Carlo Villareal','cwmanager@clubhousehub.test','active','admin','2026-11-05 17:36:47','2026-11-05 17:36:47'),
(4,1,4,'cfmanager','Bea Dizon','cfmanager@clubhousehub.test','active','admin','2026-11-05 17:36:47','2026-11-05 17:36:47'),
(5,1,5,'accountant','Ana Cruz','accountant@clubhousehub.test','active','admin','2026-11-05 17:36:47','2026-11-05 17:36:47'),
(6,1,6,'auditor','Grace Uy','auditor@clubhousehub.test','active','admin','2026-11-05 17:36:47','2026-11-05 17:36:47'),
(7,1,7,'invclerk','Dan Villanueva','invclerk@clubhousehub.test','active','admin','2026-11-05 17:36:47','2026-11-05 17:36:47'),
(8,1,8,'cashier1','Ella Ramos','cashier1@clubhousehub.test','active','admin','2026-11-05 17:36:47','2026-11-05 17:36:47'),
(9,1,9,'pbattendant','Migo Santos','pbattendant@clubhousehub.test','active','admin','2026-11-05 17:36:47','2026-11-05 17:36:47'),
(10,1,10,'cwattendant','Rey Navarro','cwattendant@clubhousehub.test','active','admin','2026-11-05 17:36:47','2026-11-05 17:36:47'),
(11,1,11,'barista1','Kim Reyes','barista1@clubhousehub.test','active','admin','2026-11-05 17:36:47','2026-11-05 17:36:47'),
(12,1,12,'rider1','Jun Aquino','rider1@clubhousehub.test','active','admin','2026-11-05 17:36:47','2026-11-05 17:36:47');

-- platform_audit (1 rows)
INSERT INTO `platform_audit` (`id`,`created_at`,`actor_type`,`actor_id`,`actor_name`,`company_id`,`action`,`details`,`ip_address`) VALUES
(1,'2026-11-05 17:36:47','user',1,'admin',1,'platform_setup','The existing database was registered as Company 1 (Clubhouse Sports & Leisure Hub); owner admin; Super Admin superadmin created','cli');

-- platform_settings (1 rows)
INSERT INTO `platform_settings` (`setting_key`,`setting_value`) VALUES
('default_require_approval','0');

USE `gsmart_multibusiness`;

SET FOREIGN_KEY_CHECKS = 1;
