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

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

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

SET FOREIGN_KEY_CHECKS = 1;
