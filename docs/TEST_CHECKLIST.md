# Manual test checklist

Run before every release on a staging copy, and once on production after go-live (with a test
shop). Tick each box; any failure blocks the release.

Seed logins (password `Password@123`, change them on production):

| Who | Where | Sign in |
|---|---|---|
| Super Admin | `/super-admin/login` | `admin@platform.test` |
| Owner | `/login`, shop `melcom-demo` | `owner@melcomdemo.test` |
| Accounts | same shop | `accounts@melcomdemo.test` |
| Procurement | same shop | `procurement@melcomdemo.test` |
| Branch manager | same shop | `accra.manager@melcomdemo.test` (staff MEL-S002, PIN 1470) |
| Cashier | same shop | `cashier.accra@melcomdemo.test` (staff MEL-S004, PIN 2580) |
| Warehouse | same shop | `warehouse@melcomdemo.test` |

Automated checks first:

```bash
php backend/pos_app/tests/static_scan.php        # no sessions / cookies / JWT / TODO
php backend/pos_app/tools/route_table.php --check # every route has a handler
php backend/pos_app/tests/smoke/phase4.php        # purchasing → audit end-to-end (70 checks)
php backend/pos_app/cron/migrate.php --status     # nothing pending
php backend/pos_app/tests/smoke/tenant_isolation.php  # no shop can see or change another shop (900+ checks)
php backend/pos_app/tests/smoke/catalog_setup.php     # business types, units, product fields, variants
php backend/pos_app/tests/smoke/powerbi_feed.php      # read-only API key feed for Power BI / Excel
php backend/pos_app/tests/smoke/shift_timer.php       # shift times and sign-out at the end of the shift
php backend/pos_app/tests/smoke/pin_reset.php         # PIN lock and manager-approved reset
php backend/pos_app/tests/smoke/live_events.php       # live updates (SSE) ticket and stream
```

## 1. Sign-up and subscription
- [ ] Register a new shop at `/register` → owner is asked to enrol MFA → dashboard opens on the trial.
- [ ] Billing → pay with MoMo (mock/test gateway) → subscription becomes active once, even if the webhook is delivered 3 times.
- [ ] A webhook with a wrong signature is rejected (401) and logged.
- [ ] Super Admin → Shops → **New shop** creates a shop; the owner e-mail appears in the mail log.
- [ ] Expire a test subscription (Super Admin → extend by −N days, or wait for `billing_sweep`): POS returns 402, Billing and data export still work.
- [ ] Plan limit: creating one more branch/user than the plan allows is refused with a clear message.

## 2. Users, branches, permissions
- [ ] Owner creates a branch and a warehouse; both appear in the location pickers.
- [ ] Owner creates a cashier assigned to one branch; the cashier sees only that branch.
- [ ] A custom role without `report.financial` cannot open profit reports (menu hidden, API 403).
- [ ] Cashier API responses never contain `buy_price`, cost or profit (DevTools → Network → products).

## 3. Till (branch) — cash and MoMo only
- [ ] On the till computer, a manager opens Settings → Tills & devices → **Register this computer as a till** (branch + optional pre-created till) → confirms with password.
- [ ] Sign out → the login page shows **Cashier sign-in** with the till name; staff number + PIN (keypad) opens the POS; a wrong PIN is refused.
- [ ] "Manager / back-office sign-in" on the same till still works with e-mail and password.
- [ ] Open shift with a float. Scan / type a code, `3*CODE` adds three, +/−/Delete edit lines.
- [ ] No "credit" option at a branch till. Pay cash → change is correct; pay MoMo with a reference.
- [ ] Receipt prints on 80 mm; QR on the receipt opens `/r/{token}`; `/verify` says **Genuine**.
- [ ] Change the total of a receipt by hand (e.g. in the URL / form) → `/verify` says the code does not match.
- [ ] Camera button scans a barcode (Chrome/Edge/Opera on a phone or laptop with a camera).
- [ ] Monitor icon opens the customer display; it shows the basket live and the change after payment.
- [ ] Leave the till idle past "Lock idle till after" → lock screen; wrong password refused; right password unlocks; "Switch cashier" signs out.
- [ ] Price sent from the browser is ignored (edit the request in DevTools → server total unchanged).
- [ ] Two tills sell the last unit at the same moment → exactly one succeeds.
- [ ] Discount above the threshold asks for a manager PIN; the override works once only and expires after 60 s.
- [ ] Close shift with a blind count → over/short is shown correctly.

- [ ] Give a cashier a shift time (Staff → edit → Shift). On the till the countdown runs from the start to the closing time; at zero the cashier is signed out and cannot sign in again until the next shift.
- [ ] A cashier who enters the wrong PIN 3 times (or 4, per Shop settings) is locked; the till offers **Request a PIN reset**; a manager approves it under Staff; the cashier chooses a new PIN on the till and it is the only PIN that works.
- [ ] The till login shows only the cashier sign-in (no back-office sign-in link for cashiers).
- [ ] A counter sale lowers the **branch** stock; a wholesale (warehouse) sale lowers the **warehouse** stock; the branch is only refilled by a warehouse → branch transfer.

## 4. Offline
- [ ] Load the till online once, then disconnect the network (DevTools → Offline, or unplug).
- [ ] Sell for several sales: provisional receipts, "N to sync" badge.
- [ ] Lock and unlock the till while offline (password checked on the device).
- [ ] Reconnect → queue drains to zero, each sale exists once on the server, stock reduced once.
- [ ] Submit the same queued sale twice (retry) → one sale.
- [ ] Change a barcode online → after catalogue sync the old barcode says "not found" offline too.
- [ ] Back office: open Dashboard, Analytics, Inventory and Sales online, then go offline → each opens with the saved data and the banner "You are offline — showing data saved at …"; reconnect → the banner goes and the data refreshes by itself.
- [ ] Sign out on a shared computer, sign in as another shop → none of the first shop's saved pages, catalogue or queued sales are shown or counted.

## 4a. Any kind of shop (beads, pharmacy, hardware …)
- [ ] Register a shop and choose **What do you sell?** (e.g. Beads & crafts) → bead categories, units (strand, gross, hank …) and product fields (bead type, colour, size, length) are ready.
- [ ] Shop settings → Products & units: add a unit (e.g. pouch) and a field; switch the business type → own units and fields are kept.
- [ ] Add a product with field values; **Make variants** (e.g. 2 colours × 2 sizes) → 4 products, each with its own SKU, barcode and stock; running it again with one more colour adds only the new ones.
- [ ] The till catalogue shows the variants and finds them by barcode.

## 4b. Dashboard, analytics and Power BI
- [ ] Dashboard: KPI cards, the 7-day trend with a value axis and hover tooltip; a sale on a till shows within seconds (live updates).
- [ ] Analytics: period and location filters; sales trend, branch comparison, best sellers, categories, payment methods, profit by branch (owner/accounts) and busy-hours heatmap; each card switches to a table and downloads CSV.
- [ ] Enterprise owner: Shop settings → API keys & Power BI → New key (scope analytics) → step-up → key shown once → **Power BI file with this key** downloads a `.pq`.
- [ ] Power BI Desktop → Blank Query → Advanced Editor → paste the file → the Feed table lists every report; expanding one shows cedis (not pesewas) and typed dates.
- [ ] Revoke the key → the next Power BI refresh fails with 401.

## 5. Warehouse and credit
- [ ] At a warehouse location the POS offers bank and **credit**; credit needs a customer within the limit.
- [ ] A4 invoice prints with "ON CREDIT", bill-to customer and signatures.
- [ ] Customers → record a credit payment → oldest debts are cleared first (FIFO); receipt issued.
- [ ] Debt reminder SMS is queued at 08:00 for overdue debts (check SMS log).

## 6. Stock
- [ ] Transfer warehouse → branch: request, approve (not by the requester), dispatch, receive; every step has user, time and reason.
- [ ] Approving the same transfer in two browsers at once → one succeeds, the other gets 409.
- [ ] Stock adjustment by its creator cannot be approved by the same person.
- [ ] Stocktake: start, count (scan adds +1), submit, approve → variances posted as movements.
- [ ] Print shelf labels (50×30 and A4 sheet) — barcodes scan.

## 7. Purchasing, expenses, controls
- [ ] PO → send → receive (GRN) → supplier invoice → 3-way match → approve → pay.
- [ ] Expense with receipt photo → approve by someone else → void needs step-up.
- [ ] Reports: sales, profit, stock valuation, hourly heatmap; CSV and PDF export download.
- [ ] Controls → run reconciliation; settlement import of a MoMo CSV matches by sale number.
- [ ] Day close checklist → close; reopening needs step-up; locked periods refuse back-dated changes.
- [ ] Change one `product_stock.qty` row by hand → next nightly reconciliation raises a **critical** exception.
- [ ] Edit an `audit_logs` row by hand → Audit log → Verify chain reports the break.

## 8. Security
- [ ] Shop A user changes an ID in a request to Shop B's record → 404 on every endpoint tried.
- [ ] Shop A user signs in with Shop B's shop ID → refused; Shop A's location id in a Shop B report filter → 403.
- [ ] Copy an access token to another browser → requests needing a device proof fail.
- [ ] Replay a request with the same `X-Device-Proof` → rejected.
- [ ] Reuse an `Idempotency-Key` with a different body → 422; same body → original response.
- [ ] Refresh token used twice outside the 10 s grace → whole session family revoked.
- [ ] Two tabs refreshing at the same moment do **not** sign the user out.
- [ ] Revoke a device under Settings → Devices → its very next request is rejected.
- [ ] Cashier PIN sign-in works only on a registered till of their branch.
- [ ] 10 wrong passwords → rate limited; a security event is recorded.

## 9. Operations
- [ ] `/api/v1/health` is ok; `?token=` shows cron < 2 min, disk < 85 %, outbox not stuck.
- [ ] Super Admin → System status lists every job with a recent success.
- [ ] Backup ran, file is encrypted (`.enc`), and the test restore in `BACKUP_RESTORE_RUNBOOK.md` passed this quarter.
- [ ] Maintenance mode shows the maintenance page; operator IP still gets through; tills keep selling offline.
