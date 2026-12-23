# SaaS POS Ghana

A multi-tenant, subscription-based **point of sale and inventory system** for Ghanaian retail:
supermarkets, provision stores, pharmacies, hardware, electronics, agro shops, and craft shops
such as Krobo bead makers. Each shop registers, picks a plan and runs its own branches,
warehouses, tills and staff. **No shop can ever see another shop's data.**

Tills sell for **cash and MoMo**, online or offline, and sync by themselves when the network
comes back. Warehouses handle wholesale and customer credit. Owners watch every branch live,
dig into analytics, and can pull their data into **Power BI or Excel**.

![Dashboard](docs/screenshots/dashboard.png)

---

## Contents

- [Screenshots](#screenshots)
- [Features](#features)
- [How stock moves](#how-stock-moves)
- [Tech stack and architecture](#tech-stack-and-architecture)
- [Run it locally (XAMPP)](#run-it-locally-xampp)
- [Tests](#tests)
- [Power BI and Excel](#power-bi-and-excel)
- [Security](#security)
- [Deployment](#deployment)
- [Documentation](#documentation)

---

## Screenshots

| | |
|---|---|
| **Till (POS)**: scan or type a code, `3*CODE` for quantities, cash or MoMo, keyboard shortcuts | **Analytics**: sales trend with value axis and hover readout, KPIs, branch comparison, best sellers |
| ![POS till](docs/screenshots/pos-till.png) | ![Analytics](docs/screenshots/analytics.png) |
| **Profit and payment mix**: profit by branch, payment methods, each card has a table view and CSV export | **Works offline**: back-office pages open from data saved on the device, with a clear banner |
| ![Profit](docs/screenshots/analytics-profit.png) | ![Offline](docs/screenshots/offline.png) |
| **Any kind of shop**: business type, own units (strand, gross, hank…) and product fields | **Product variants**: colour × size variants, each with its own SKU, barcode and stock |
| ![Products and units](docs/screenshots/products-and-units.png) | ![Variants](docs/screenshots/product-variants.png) |
| **Inventory**: per-shop units, stock status, categories | **Reports**: 20 reports with filters, CSV and PDF export |
| ![Inventory](docs/screenshots/inventory.png) | ![Reports](docs/screenshots/reports.png) |
| **Register a shop**: plan, billing period and "What do you sell?" | **Sign in**: shop ID + email/phone; cashiers use staff number + PIN on a registered till |
| ![Register](docs/screenshots/register.png) | ![Login](docs/screenshots/login.png) |

---

## Features

**Shops and subscriptions**
- Self-service sign-up with Starter, Pro and Enterprise plans, monthly or yearly (2 months free), a trial and grace period.
- Plan limits on branches, warehouses and users. Features are switched per plan (for example, API access on Enterprise).
- Super Admin console for the platform operator: shops, plans, payments, revenue, system status, maintenance mode and support sessions (every action audited).
- **Any business type**: general, grocery, beads & crafts, fashion, pharmacy, hardware, electronics, agro, cosmetics, food. Each type brings starter categories, units and product fields. Shops add their own units (e.g. *pouch*) and fields (text, number or a list of choices).
- **Product variants**: pick colours × sizes (or any list fields) and the system creates each variant with its own SKU, barcode, price and stock.

**Till (branch counter)**
- Cashiers sign in with staff number + PIN, only on a till registered to their branch. Managers and back-office staff use email/phone + password.
- Scan, type a code or name, `3*CODE`, camera barcode scanning, held/parked sales, loyalty, customer display, idle lock.
- **Cash and MoMo only at the counter**: no credit at a branch till.
- Shift with an opening float, blind close, over/short and manager sign-off, X and Z reports.
- **Shift times**: a manager gives each cashier a shift. The till counts down and signs the cashier out when the time is up.
- **PIN lock and reset**: after 3 or 4 wrong PINs (a shop setting) the cashier is locked. They request a reset, a manager approves it, and the cashier chooses the new PIN.
- Manager PIN overrides for big discounts, payouts and voids (single use, expire after 60 s).
- Receipts for 58 mm / 80 mm thermal (Epson-compatible) and A4 invoices for wholesale. Each receipt has a QR code and a public `/verify` page that detects edited receipts.

**Offline first**
- The till keeps its catalogue, tax rules and a sales outbox in IndexedDB. It sells with no internet and syncs exactly once when back online.
- Back-office pages (dashboard, analytics, inventory, sales, reports…) save their last answer per shop and user, so they open offline with a "showing data saved at…" banner.
- A service worker precaches the whole app.
- Switching shops on a shared computer deletes the other shop's cached data. Signing out deletes your saved pages.

**Stock, warehouses and purchasing**
- Branches, main and branch warehouses. Stock per location with reorder levels, an append-only stock ledger and adjustments with reasons.
- Transfers: request → approve → dispatch → receive, with in-transit tracking and discrepancies.
- Wholesale and **customer credit run from the warehouse**: debts, ageing and payments.
- Suppliers, purchase orders, goods received notes (GRN), supplier invoices and payments, price history.
- Stocktakes (blind counts, variance approval), expenses with approval, day close and period locks, reconciliation and fraud alerts.

**Live dashboard, analytics and reports**
- Dashboard KPIs, a 7-day trend with a value axis and hover tooltip, branch and warehouse cards.
- **Live updates** over server-sent events: a sale at any till shows on the owner's dashboard within seconds.
- **Analytics page**:
  - sales trend
  - branch comparison
  - best sellers
  - categories
  - payment methods
  - profit by branch
  - busy-hours heatmap

  Filter by period and location. Every chart switches to a table and downloads as CSV.
- 20 reports: sales, profit, P&L, stock, valuation, dead stock, movements, transfers, expenses, debts ageing, the GRA tax report (VAT, NHIL, GETFund) and shift Z-reports. All export to CSV or PDF.
- **Power BI and Excel**: read-only API keys and a ready-made Power Query file ([below](#power-bi-and-excel)).

**Staff and permissions**
- Roles with fine-grained permissions (owner, manager, cashier, warehouse, accounts, procurement, or your own). Staff are limited to their branches.
- Cost and profit are hidden from roles without `cost.view`.

---

## How stock moves

| Sale type | Stock reduced at | Payment |
|---|---|---|
| Counter sale (branch till) | **the branch** | cash or MoMo |
| Wholesale sale | **the warehouse** | cash, MoMo, bank or credit |
| Branch refill | only by a **warehouse → branch transfer** | — |

---

## Tech stack and architecture

| Layer | Choice |
|---|---|
| Backend | PHP 8.1+ with PDO, **no framework and no Composer**: own router, middleware, validator and services. Runs on cPanel shared hosting. |
| Database | MySQL / MariaDB. Every tenant table carries `shop_id` with composite foreign keys `(shop_id, id)`, so rows cannot point across shops. |
| Auth | **No PHP sessions, no cookies, no JWT.** Opaque bearer tokens (selector + hashed verifier), refresh-token families with reuse detection, and a per-device key that signs every request (`X-Device-Proof`). TOTP MFA is required for owners and admins. |
| Frontend | React 18, Vite, Tailwind CSS and Zustand. Charts are hand-built SVG (no chart library). |
| Offline | IndexedDB (catalogue, sales outbox, saved pages) and a service worker. |
| Live | Server-sent events with short-lived signed tickets (EventSource cannot send headers). |
| API | One envelope everywhere: `{success, data, message, errors, meta}`. 314 routes, listed in [docs/API.md](docs/API.md). |

```
backend/
  public_html/      web root: api/index.php front controller, uploads/
  pos_app/          outside the web root: core/, middleware/, controllers/, services/,
                    cron/ (jobs, migrations), tools/, tests/, config/
frontend/           React app (src/pages, src/components, src/lib, src/stores)
docs/               deployment, API, tests, security, runbooks, screenshots
database/           schema, seed and migrations (kept private: not in this repository)
```

More detail is in [docs/FOLDER_TREE.md](docs/FOLDER_TREE.md) and [docs/ADR.md](docs/ADR.md).

---

## Run it locally (XAMPP)

**Requirements:**
- XAMPP with PHP 8.1+ and MariaDB/MySQL.
- PHP extensions `pdo_mysql`, `mbstring`, `openssl`, `sodium`, `gd`, `bcmath`, `intl`, `zip`, `curl`.
- Node 18+ (only on your computer, to build the frontend).

1. **Code**: clone into `C:\xampp\htdocs\pos` (or any folder Apache serves as `/pos`).
2. **Database**: the schema and seed (`database/database.sql` and `database/migrations/`) are
   **kept out of this repository on purpose**. Get them from the project owner and put them in `database/`. Then:
   ```bash
   npm run db:demo                                  # imports schema + demo shops (resets the local DB)
   C:/xampp/php/php.exe backend/pos_app/cron/migrate.php   # applies any pending migrations
   ```
3. **Config**: copy `backend/pos_app/config/config.php.example` to `config.php` and fill in the
   database login and secrets. `config.php` is git-ignored: never commit it.
4. **Frontend**:
   ```bash
   npm run install:frontend
   npm run dev        # http://localhost:5173 (proxies /api to Apache)
   npm run build      # production build in frontend/dist
   npm run preview    # serve the build at http://localhost:4173 (service worker on)
   ```
5. Open `http://localhost:5173/login` (shops) or `/super-admin/login` (platform admin).
   Demo shop IDs and sign-ins are listed in [docs/TEST_CHECKLIST.md](docs/TEST_CHECKLIST.md).
   The demo password is for local testing only: change every password on a real server.

---

## Tests

```bash
php backend/pos_app/tests/static_scan.php              # bans sessions, cookies, JWT, TODOs
php backend/pos_app/tools/route_table.php --check      # every route has a handler
php backend/pos_app/tests/smoke/tenant_isolation.php   # 900+ checks: no shop sees or changes another
php backend/pos_app/tests/smoke/catalog_setup.php      # business types, units, fields, variants
php backend/pos_app/tests/smoke/powerbi_feed.php       # read-only API key feed
php backend/pos_app/tests/smoke/shift_timer.php        # shift times and sign-out
php backend/pos_app/tests/smoke/pin_reset.php          # PIN lock and approved reset
php backend/pos_app/tests/smoke/live_events.php        # live updates (SSE)
php backend/pos_app/tests/smoke/phase4.php             # purchasing → stock → audit end to end
php backend/pos_app/tests/smoke/auth_core.php          # tokens, refresh families, device proof, step-up
php backend/pos_app/tests/smoke/signup.php             # self-service registration and trial
```

These create their own throwaway shops where needed and can be re-run.

`sales.php`, `phase3.php`, `auth_flow.php` and `admin_flow.php` are written for a **freshly imported**
database (`npm run db:demo`). They enrol MFA for the seeded owner and admin and expect the original
stock counts.

The manual release checklist is [docs/TEST_CHECKLIST.md](docs/TEST_CHECKLIST.md).

---

## Power BI and Excel

1. On the Enterprise plan, the owner opens **Settings → API keys & Power BI → New key** and ticks
   **Analytics** (read-only: sales, stock, profit, P&L and tax).
2. Click **Power BI file with this key**. It downloads a `.pq` Power Query file with the key filled in.
   The Analytics page also offers the file without a key.
3. **Power BI Desktop**: *Get Data → Blank Query → Advanced Editor* → paste → *Done*.
   **Excel**: *Data → Get Data → From Other Sources → Blank Query*.
4. The query returns one row per report. Expand `Data` (or *Add as New Query*) to load a report.
   Money arrives in cedis, columns are typed and named as in the app, and it covers the last 365 days.

Under the hood it is `GET /api/v1/reports/{key}?from=…&to=…` with `Authorization: Bearer pos_ak_…`.
Keys can be limited to IP addresses, are rate-limited, can never write, and stop working the
moment they are revoked. On other plans, every chart and report downloads as CSV, which opens
straight in Excel or Power BI.

---

## Security

- **Tenant isolation:**
  - every query is scoped by `shop_id`;
  - composite foreign keys stop cross-shop references;
  - a location id from another shop is refused (403);
  - the isolation test signs in as staff of one shop and tries every list and `{id}` route against another.
- Device-bound tokens, refresh-token reuse detection, step-up re-authentication for sensitive actions, rate limits, and a security events log.
- **Append-only ledgers:**
  - stock movements;
  - payments;
  - an audit log with a hash chain, verified nightly.
- Encrypted backups (the recipient's public certificate is on the server; the private key stays offline).
- More detail: [docs/SECURITY_HARDENING.md](docs/SECURITY_HARDENING.md).

---

## Deployment

Built for cPanel shared hosting (no Composer or Node on the server). Build the frontend locally and upload:

1. Upload `frontend/dist` and `backend/public_html` into `public_html/`.
2. Upload `backend/pos_app` outside the web root.
3. Import the database and run the migrations.
4. Add the cron line for the job runner.

Step by step, including SSL, cron lines, secrets, backups, live-update (SSE) tuning and the release procedure:
[docs/DEPLOYMENT.md](docs/DEPLOYMENT.md).

---

## Documentation

| File | What it covers |
|---|---|
| [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md) | AvestHost / cPanel deployment, cron, migrations, SSE, updates |
| [docs/API.md](docs/API.md) | every route: method, permission, auth mode, flags (generated) |
| [docs/TEST_CHECKLIST.md](docs/TEST_CHECKLIST.md) | manual release checklist and demo sign-ins |
| [docs/ADR.md](docs/ADR.md) | architecture decisions and assumptions |
| [docs/SECURITY_HARDENING.md](docs/SECURITY_HARDENING.md) | security controls and operator checklist |
| [docs/BACKUP_RESTORE_RUNBOOK.md](docs/BACKUP_RESTORE_RUNBOOK.md) | backups, decryption, test restore |
| [docs/INCIDENT_RUNBOOK.md](docs/INCIDENT_RUNBOOK.md) | outages, account takeover, data mismatches |
| [docs/PRIVACY_NOTICE.md](docs/PRIVACY_NOTICE.md) | Data Protection Act 2012 (Act 843) notice template |
| [docs/FOLDER_TREE.md](docs/FOLDER_TREE.md) | full folder tree |
