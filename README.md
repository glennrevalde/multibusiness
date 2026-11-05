# G-SMaRT Multi-Business System

One system for a pickleball club, a carwash and a coffee shop under one roof, with the complete G-SMaRT accounting system built in.

Every booking, carwash job and coffee order is billed and paid at a shared counter. Each payment is posted straight to the books: the general ledger, receivables, inventory, VAT and the financial statements. Each business is kept apart as its own class.

The system is written in plain PHP, MySQL, HTML, CSS and JavaScript. There is no framework and no build step. It runs on XAMPP, WAMP, Laragon or any Apache/nginx host with PHP 8.1+, and the database works on MySQL 5.5 or newer.

---

## 1. Requirements

| | |
|---|---|
| PHP | 8.1 or newer (8.2+ recommended), with `pdo_mysql` and `mbstring` (both on by default in XAMPP) |
| Database | MySQL 5.5.3 or newer (5.5, 5.6, 5.7, 8.x) or MariaDB 5.5 or newer |
| Web server | Apache (the `.htaccess` files are included) or nginx (section 3) |
| Browser | Any current browser on a computer, tablet or phone |

**PHP and MySQL versions are separate.** The database can be as old as MySQL 5.5, but the PHP code needs PHP 8.1 or newer. Old XAMPP packages that ship MySQL 5.5 (XAMPP 1.7.4 to 1.8.2) come with PHP 5, which cannot run this system. With one of those, install a current XAMPP, or point a PHP 8 install at your MySQL 5.5 server in `config/config.php`.

Bootstrap 5.3.3, Bootstrap Icons and the fonts are included in `assets/vendor/`, so no internet connection is needed on the server or the PCs.

---

## 2. Install with XAMPP (Windows)

1. Unzip the folder into `C:\xampp\htdocs\`, so that you have `C:\xampp\htdocs\gsmart-multibusiness\index.php`.
2. Start **Apache** and **MySQL** in the XAMPP Control Panel.
3. Open `config/config.php` and check the MySQL password. It is set to `Jeglen`, the same as your accounting system. A fresh XAMPP `root` has no password; in that case change `'Jeglen'` on the `'pass'` line to `''`.
4. Open <http://localhost/phpmyadmin>, go to **Import**, choose **one** of the two files below and click **Go**:

   | File | What it holds |
   |---|---|
   | `database/gsmart_multibusiness_clean.sql` | **Clean data only.** The company profile, chart of accounts, tax codes and payment methods. The three businesses with their courts, rates, carwash services and prices, vehicle classes and coffee menu. Users, roles and page access. No customers, transactions, stock or history. Use this one to start for real. |
   | `database/gsmart_multibusiness.sql` | **All sample data.** Everything above, plus 30 days of operations: 145 court bookings, 170 carwash jobs, 433 coffee orders, payments, refunds, cashier sessions, purchases, stock use, staff schedules and time logs. There are 2,337 accounting transactions and the books balance. Use this one to learn and demonstrate the system. |

   Either file creates two databases: `gsmart_multibusiness` (the company) and `gsmart_multibusiness_master` (the platform that holds the list of companies and the Super Admin). Importing drops and recreates their tables, so never import over a database in use.
5. Open <http://localhost/gsmart-multibusiness/> and log in with one of the accounts in section 5.

**Keep `storage/platform/multi_company.json`.** Both SQL files have multi-company switched on, and this small file is the switch. If it is missing after an import, the system runs as one company and the Super Admin cannot log in.

The sample data is dated around **5 November 2026**. For sample data dated around today, run the command-line installer with `--demo` (section 4).

---

## 3. Install on Ubuntu / Debian with Apache

```bash
sudo apt install apache2 php php-mysql php-mbstring mariadb-server
sudo cp -r gsmart-multibusiness /var/www/html/
sudo chown -R www-data:www-data /var/www/html/gsmart-multibusiness/storage
sudo a2enmod rewrite headers && sudo systemctl restart apache2

# a MySQL user just for the system (it creates a database for each new company)
sudo mysql -e "CREATE USER 'gsmart'@'localhost' IDENTIFIED BY 'choose-a-strong-password';
               GRANT ALL PRIVILEGES ON *.* TO 'gsmart'@'localhost'; FLUSH PRIVILEGES;"

mysql -u gsmart -p < /var/www/html/gsmart-multibusiness/database/gsmart_multibusiness_clean.sql
```

Allow `.htaccess` in the site's `<Directory>` block (`AllowOverride All`), or block the inner folders yourself. Put the database user and password in `config/config.php`, or in the environment variables of section 9. Then open `http://your-server/gsmart-multibusiness/`.

**nginx.** Use this server block instead of the `.htaccess` files:

```nginx
root /var/www/gsmart-multibusiness;
index index.php;
location ~ ^/(app|config|database|modules|storage|tools|views|docs)/ { deny all; }
location ~ /\.  { deny all; }
location ~ \.(sql|md)$ { deny all; }
location ~ \.php$ { include fastcgi_params; fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name; fastcgi_pass unix:/run/php/php8.2-fpm.sock; }
```

---

## 4. Install from the command line (instead of importing)

```bash
php tools/install.php --platform                  # clean database, multi-company on (same as the clean .sql file)
php tools/install.php --demo --platform           # with 30 days of sample operations dated around today
php tools/install.php --drop --demo --platform     # drops both databases first (DELETES ALL DATA)
php tools/install.php                             # one company only, no Super Admin (deletes the multi-company switch)
```

The database settings come from `config/config.php` or the environment variables of section 9. `--platform` creates the Super Admin `superadmin` / `Super@12345`.

To write your own importable `.sql` file (for a backup or another server):

```bash
php tools/export_sql.php --out=backup-2026-11-30.sql
```

---

## 5. User accounts, lowest to highest

Every staff account below is in both SQL files. The customer account is only in the sample-data file.

| # | Username | Password | Name | Role | Business | What they can do |
|---|---|---|---|---|---|---|
| 1 | `miguel.ramos@mail.test` | `Demo@12345` | Miguel Ramos | Customer (online portal) | All three | Log in at `portal.php` to book courts, order coffee, follow orders and see their bookings, orders and washes. Sample data only. |
| 2 | `rider1` | `Demo@12345` | Jun Aquino | Delivery Rider | Coffee Shop | Only their own deliveries: pick-up, out for delivery, proof of delivery, failed delivery and the cash on delivery they hold. |
| 3 | `barista1` | `Demo@12345` | Kim Reyes | Barista / Kitchen | Coffee Shop | The kitchen display: items from waiting to ready, hand-over and sold-out items. |
| 4 | `cwattendant` | `Demo@12345` | Rey Navarro | Carwash Attendant | Carwash | Arrivals and job orders, the queue and bay board, start and stop, materials used, quality checks and release. |
| 5 | `pbattendant` | `Demo@12345` | Migo Santos | Pickleball Attendant | Pickleball | Bookings and walk-ins, check-in and check-out, extensions, the court board, equipment rentals and returns. |
| 6 | `cashier1` | `Demo@12345` | Ella Ramos | Cashier | All three | The shared counter: checkout for all three businesses, the coffee POS, cashier sessions and cash drops, payment verification, receipts and refund requests. |
| 7 | `invclerk` | `Demo@12345` | Dan Villanueva | Inventory Clerk | All three | Materials and ingredients: receiving, transfers to the carwash and coffee bar, counts, wastage, purchase requests and the materials ledger. |
| 8 | `auditor` | `Demo@12345` | Grace Uy | Auditor | All three | View-only access to every business, transaction, report and the audit trail. Cannot create or change anything. |
| 9 | `accountant` | `Demo@12345` | Ana Cruz | Accountant | All three | The books: Financial, Fixed Assets, Banking and reconciliation, BIR reports, every report, inventory adjustments and the review of operations postings. |
| 10 | `pbmanager` | `Demo@12345` | Paolo Bautista | Business Manager | Pickleball | Runs the courts: rates, closures, plans, approvals, staff schedules, stock and purchase requests, and Pickleball reports. |
| 11 | `cwmanager` | `Demo@12345` | Carlo Villareal | Business Manager | Carwash | The same for the carwash: services, prices, bays, fleet accounts, approvals and Carwash reports. |
| 12 | `cfmanager` | `Demo@12345` | Bea Dizon | Business Manager | Coffee Shop | The same for the coffee shop: menu, recipes, modifiers, promotions, tables, delivery and Coffee Shop reports. |
| 13 | `admin` | `Admin@12345` | Liza Mercado | Administrator (Company Owner) | All three | Everything in the company: users, roles, page access, business settings, the closing date, backups and the audit trail. Must choose a new password at the first log-in. |
| 14 | `superadmin` | `Super@12345` | Platform Super Admin | Super Admin | All companies | Adds and manages companies, their owners, Company Codes and databases. Can open any company to work inside it. Logs in on the same log-in page and lands on the platform pages. |

Change every password before going live, and switch off the sample accounts you do not need (**System Administration → User Accounts**).

A manager or attendant who is given one business never sees the other two. Their menus, lists, boards, reports and actions are limited to it, and the server checks this on every action, not only in the menu. Change a person's businesses on **Business Settings → Staff Business Access**.

---

## 6. The customer pages

These pages are for customers and need no staff log-in. They read the company from `?c=<company id>` (the first company when it is left out), so a second company's customers use, for example, `book.php?c=2`.

| Page | What the customer does |
|---|---|
| `book.php` | Picks a date and a free court slot and sees the price. The slot is held for 15 minutes while the customer pays the deposit (GCash, Maya or bank transfer with a reference and a photo of the proof). They get a booking reference. |
| `order.php` | Orders from the coffee menu (sizes, options, add-ons) for pick-up or delivery, and pays online, at the counter or cash on delivery. |
| `track.php` | Follows a coffee order with the link given after ordering, or a court booking with its reference and mobile number. |
| `portal.php` | Customer account: register, log in (locked for a while after 5 wrong passwords), upcoming and past bookings, orders and washes, and cancelling a booking within the cancellation rules. |
| `gateway.php` | The callback address for an online payment gateway (section 9). It is not a page for people. |

Online payments made by reference wait under **Billing & Cashier → Payments → For verification** until the cashier confirms them against the GCash, Maya or bank record. Only then are they posted to the books.

---

## 7. How the businesses and the accounting work together

The operations pages and the accounting system share one database and post through the same engine (`Txn::save`), so nothing is exported, imported or re-keyed.

- **Classes.** Pickleball, Carwash and Coffee Shop are classes in the chart of accounts. Every line the businesses post carries its class, so **Income Statement by Class**, **Balance Sheet by Class** and **Trial Balance by Class** show each business on its own and the company in total.
- **One invoice per service.** Each booking, carwash job, coffee order, equipment rental and membership has one invoice. The invoice follows the service: extensions, extra players, add-ons, discounts and cancellation or no-show fees change it, and a void cancels it.
- **One payment, several businesses.** A customer who played on a court, ordered coffee and had the car washed pays once at the counter. The payment is a Customer Payment applied to each invoice, so the money lands in each business's class. It can be cash, card, GCash, Maya, bank transfer, cheque or voucher, or a split across several of them. Loyalty points can be redeemed on coffee orders.
- **Cashier sessions.** Every drawer is opened with a float, takes cash in and out, is counted by denomination at closing and is reviewed by a supervisor. A drawer that is short or over posts the difference to **Cash Over and Short**.
- **Materials and ingredients.** Carwash chemicals and coffee ingredients are inventory items. A carwash service's materials and a drink's recipe are deducted when the job or order is completed. They post as inventory adjustments at average cost to each business's cost account. Wastage above a set amount waits for a manager's approval.
- **Refunds.** A refund is requested, approved and paid out of the drawer, the bank or as customer credit. Each step is posted and listed in the audit trail.
- **Duplicates and double bookings are refused by the database itself.** A court slot, a bay or a payment reference can be taken only once, even when two people press the button at the same moment.
- **Everything else is the accounting system as it was:** chart of accounts, journal entries, receivables, payables, purchasing, inventory, fixed assets, banking, BIR reports, closing date, budgets, report designer and audit trail.

---

## 8. Several companies

The Super Admin runs the platform. Each company has a **database of its own**, so no company can see, change or report on another's records.

- **Adding a company.** Log in as `superadmin` and open **New company**. Enter the company's details, choose the company whose set-up is copied, and give the owner's account. The system then:
  - creates the database `gsmart_multibusiness_company_002` (then `_003`, and so on) with every table;
  - copies the set-up lists: chart of accounts, tax codes, roles and page access, the three businesses and their classes, vehicle classes, menu categories, membership plans, holidays and modifier groups;
  - creates the owner's account;
  - checks the new database;
  - switches the company on.

  No customers, transactions, users, stock or payment-gateway secrets are copied.
- **Company Code.** Each company gets a code (shown on **Company → Company Profile & Code**). New employees use it to join from `register.php`, and the owner approves them under **Company → Join Requests**.
- **Logging in.** Everyone, including the Super Admin, uses the same log-in page. The username decides the company. Usernames are unique across all companies.
- **Managing companies.** The Super Admin can switch a company off or on, change its owner, regenerate its code, run database updates on every company, and read the platform audit log.
- **The MySQL user.** The user in `config/config.php` creates the company databases, so it needs CREATE and DROP on databases, and the usual rights plus TRIGGER inside them. XAMPP's `root` has them all.
- **Emergency switch.** To switch multi-company off in an emergency, move `storage/platform/multi_company.json` away. The first company then runs alone; put the file back to return.

---

## 9. Configuration

**`config/config.php`** holds the database connection, time zone (`Asia/Manila`), currency and debug mode. These environment variables override it:

| Variable | Meaning |
|---|---|
| `DB_HOST`, `DB_PORT` | MySQL server (default `localhost`, `3306`) |
| `DB_NAME` | the first company's database (default `gsmart_multibusiness`) |
| `DB_USER`, `DB_PASS` | MySQL user and password |
| `APP_DEBUG` | `1` shows full error messages. Use it only while troubleshooting; keep it off on a live server. |

**Business Settings → Operations Settings** holds the business rules:

- **Courts:** slot length, minimum and maximum booking, how far ahead, hold time, deposit, cancellation window and fees, no-show fee, turnover time, extra-player and coaching fees, overtime grace.
- **Coffee shop:** pick-up lead time and loyalty points.
- **Counter:** the default drawer float, the late-arrival grace for time logs, and the wastage amount that needs approval.
- **Receipts and payments:** receipt width (58 mm, 80 mm or A4), the receipt footer and BIR permit line, VAT, the payment instructions shown to online customers, and online booking and ordering on or off.

**Payment gateway (optional).** Switch on gateway callbacks in Operations Settings and enter a shared secret. The gateway then POSTs JSON to `gateway.php` with the header `X-Signature` set to the hex HMAC-SHA256 of the body, signed with that secret:

```json
{"provider": "paymongo", "event_id": "evt_123", "reference": "PB-000123", "amount": 550.00, "status": "paid", "method": "gcash"}
```

A wrong signature is refused, and an event sent twice is recorded once. A paid event becomes a collection on the invoice of the booking, order or job named by `reference`.

**Scheduled report e-mails.** Run `tools/send_scheduled_reports.php` once a day:

- Linux: `0 6 * * * php /var/www/gsmart-multibusiness/tools/send_scheduled_reports.php`
- Windows: `C:\xampp\php\php.exe C:\xampp\htdocs\gsmart-multibusiness\tools\send_scheduled_reports.php`

**`storage/`** must be writable by the web server. It holds uploaded payment proofs and receipts, the company logo, backups and the multi-company switch. The web server cannot serve these files directly; they are sent only to logged-in users with access.

---

## 10. Access control and security

- A user can open a page if any of their roles allows it, unless a user override says otherwise. Each page grants create, edit, delete/void, print and approve separately (**System Administration → Page Access Configuration**).
- Business scope (section 5) is checked on every action.
- Voids, refunds, large discounts, price overrides, cash-drawer reviews and wastage above the limit need someone with *approve* rights. Nobody can approve their own.
- Every denied page, failed approval, permission change, void and refund is written to the audit trail. Database triggers stop the audit trail from being changed or deleted.
- Passwords are hashed. Log-ins lock after repeated failures, and sessions time out.
- Every form carries a CSRF token, and every query uses prepared statements.
- Uploads are checked by type and size and kept in `storage/`, which the web server does not serve.

---

## 11. Backups and restore

- **In the program:** **System Administration → Backup & Restore** makes a backup, keeps it in `storage/backups/` and can restore it.
- **Command line:** `php tools/export_sql.php --out=backup.sql` writes a complete importable file. With several companies it includes the platform database too.
- **phpMyAdmin:** Export works as well. Back up `gsmart_multibusiness_master` together with every company database.

Keep a copy off the server, and make one before every month-end close.

---

## 12. Tests

`php tools/tests.php` builds a separate test database and runs 28 checks. It covers bookings and payments, carwash jobs, coffee orders, the accounting postings, race conditions (two cashiers paying the same invoice at once, two attendants assigning the same bay) and security (other businesses, approvals, forged gateway callbacks). It writes the results to `docs/TEST_RESULTS.md`; the latest run passed 28 of 28.

---

## 13. Folder structure

```
index.php, login.php        staff entry (index.php?p=<page key>)
book.php, order.php,        customer pages (section 6)
track.php, portal.php
gateway.php                 payment gateway callback
platform.php                Super Admin pages (several companies)
register.php                employees join a company with its Company Code
manual.php                  the built-in User's Manual
app/                        core classes: DB, Auth, Access, Audit, Txn, Stock, MB, PB, CW, CF, Billing, StockUse ...
app/registry.php            every page (drives the menus and Page Access Configuration)
app/reports/                report definitions (mb.php holds the operations reports)
modules/pb, cw, cf          Pickleball, Carwash, Coffee Shop
modules/bill, crm, hr, ops  Billing & Cashier, Customer Hub, Employees, Stock & Purchasing
modules/mbs                 Business Settings
modules/...                 the accounting modules (coa, cust, vend, inv, bank, fa, bir, admin, company, platform)
views/                      layouts, shared components and the manual chapters
assets/                     CSS, JavaScript, fonts, Bootstrap and screenshots (no build step)
config/config.php           database and app settings
database/                   the two importable .sql files, schema.sql, mb_schema.sql, master_schema.sql, triggers.sql
tools/                      installer, sample data, SQL export, tests, scheduled reports, platform tool
storage/                    uploads, backups, company folders, multi-company switch (not web-accessible)
docs/TEST_RESULTS.md        the latest test run
```

---

## 14. Before going live

1. Import `gsmart_multibusiness_clean.sql` (or run `php tools/install.php --platform`).
2. Log in as `admin` and choose a new password. Change the `superadmin` password, and switch off the sample staff accounts you do not need.
3. Create a MySQL user for the system instead of `root`.
4. Use HTTPS, which makes the session cookie secure automatically. Keep `APP_DEBUG` off.
5. Enter your company details, BIR permit line, payment instructions and opening balances. Then check the courts, rates, services, prices, menu and recipes under each business.
6. Set the closing date after each month is closed, and keep backups off the server.

---

## 15. User's Manual

The manual is built in, with 15 chapters. Chapter 2 covers the courts, carwash, coffee shop, billing, customers, employees and stock. The other chapters cover the accounting modules, administration, the Company Owner and the Super Admin.

Every page has a **Help** button that opens the manual at that page's section. The manual has its own search and printable chapters, and it works on phones.
#   m u l t i b u s i n e s s  
 