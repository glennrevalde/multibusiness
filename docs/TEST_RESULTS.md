# Test results

Run 2026-11-05 17:39 on a fresh test database (`gsmart_multibusiness_test`), clean install, clock set to 2026-11-07 08:00.

| Test | What is checked | Result | Details | ms |
|---|---|---|---|---|
| P1.1 | Create a court, its rate and availability; create a customer | PASS | court T1 at P500/hour, 32 slots | 8 |
| P1.2 | Reserve an open court; refuse an overlapping booking | PASS | refused: Test Court, Sat Nov 7 10:30 AM: Another booking (PB-00000... | 21 |
| P1.3 | Concurrent booking attempts on one slot: only one wins | PASS | 5 processes at once, 1 booked, 4 refused | 1251 |
| P1.4 | Deposit and remaining balance; payment applied to the booking invoice | PASS | deposit 250 of 500, change 50, balance 250 | 12 |
| P1.5 | Check in and out; extend when free; refuse a conflicting extension | PASS | extended to 11:30, second extension refused, total 750 | 24 |
| P1.6 | Cancellation, no-show and refund; occupancy and the books follow | PASS | refund 500 paid after approval, no-show fee 500.00 | 53 |
| P1.7 | Reservation, collection, utilization and membership/rental reports agree with the records | PASS | bookings, utilization, collections (250.00), membership and rentals reports match | 39 |
| P2.1 | Create a bay, a package, vehicle classes, materials and opening stock | PASS | bay BT, package of Basic + Vacuum, stock received by bill | 24 |
| P2.2 | Register a new and a returning vehicle; job, queue and a suitable bay | PASS | plate normalized, unsuitable bay refused | 15 |
| P2.3 | Refuse a conflicting bay assignment; record the start time and the staff | PASS | busy bay refused; 2 processes on one bay: 1 assigned | 1236 |
| P2.4 | Actual materials, an extra service and the quality check | PASS | wax added, +20% shampoo with a note, QC passed | 19 |
| P2.5 | Collect, release, clear the bay; materials leave stock exactly once | PASS | shampoo out once (0.096 L), bay to cleaning | 25 |
| P2.6 | Job cost, gross profit, utilization and productivity are computed from the records | PASS | materials 113.03, margin 644.11 | 2 |
| P3.1 | Category, menu item, size, option, price and recipe: create, change and remove | PASS | Large iced uses 220 mL milk + ice; small repriced to 125 | 6 |
| P3.2 | Receive ingredients; walk-in order paid in cash with the right change | PASS | total 320, tendered 500, change 180 | 34 |
| P3.3 | Items move through the bar; the order status follows the items | PASS | waiting > preparing > ready | 10 |
| P3.4 | Recipe quantities leave stock once; stock and sales reports agree | PASS | milk 0.44 L once; products report 2 sold, 320 | 3 |
| P3.5 | Pickup and delivery; rider assigned; cash on delivery remitted | PASS | delivered by EMP-012, COD 529.00 remitted | 46 |
| P3.6 | Cancel before and after preparation: materials used only when prepared | PASS | not prepared: nothing used; prepared: 18 g beans stay used | 41 |
| P3.7 | Size pricing, promotion rules, out-of-stock refusal and the receipt | PASS | sizes 125/160, voucher once per customer, no-milk order refused | 20 |
| P4.1 | One customer in every business: every history links to the same profile | PASS | booking and wash on one profile | 24 |
| P4.2 | Court booking plus coffee ordered on the court: one visit, two invoices, one payment split by invoice | PASS | one payment of 810.00: 650.00 Pickleball + 160.00 Coffee | 24 |
| P4.3 | Carwash job plus coffee in the lounge: separate revenue and separate material costs | PASS | coffee income/cost/class apart from carwash | 26 |
| P4.4 | Consolidated payment reconciles: collections by business equal the invoice allocations | PASS | report = allocations = payments in the books | 1 |
| P4.5 | Duplicate and simultaneous requests: payment, stock posting, bay, booking | PASS | 3 identical payments at once: 1 receipt; 2 identical stock postings at once: 1 adjustment | 2464 |
| P4.6 | Refund out of the drawer, drawer closed short, accountant postings and totals | PASS | refund 650.00 in cash, drawer 20 short posted, books balanced | 36 |
| P4.7 | Unauthorized users are stopped at other businesses and at approvals (real logins, real pages) | PASS | cwmanager, cashier and rider refused 5 times, each logged | 427 |
| P4.8 | Pages and records are real: pages render the stored records; gateway callback once; books balance | PASS | receipt page shows OR-000006; forged callback 401, signed callback posted once; 39 transactions, books balance | 214 |

**28 of 28 passed.**
