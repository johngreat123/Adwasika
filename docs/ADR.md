# Architecture Decision Record — Multi-Tenant SaaS POS (Ghana)

Status: **Accepted** (Phase 1) · Date: 2026-12-16 · Applies to: backend (pure PHP 8.1+), frontend (React 18 PWA), MySQL 5.7+/MariaDB 10.4+, AvestHost cPanel shared hosting.

This record covers the 13 items Section 13 asks for. It also lists the contradictions found in the spec and how each one was settled. Where the spec contradicted itself, the **safer and more consistent** option was taken, as Section 0 requires.

---

## 0. Contradictions and gaps found in the spec (and what we chose)

| # | Issue in the spec | Decision |
|---|---|---|
| C1 | `roles.shop_id NULL = system role`, yet the owner "toggles permissions per role" in a matrix. Editing a shared system role would change every tenant. | Roles with `shop_id IS NULL` are **templates** only. When a shop is created, the templates are **copied** into shop-owned roles (`shop_id = X`, `is_system = 1`). Built-in copies cannot be deleted or renamed, but the owner can edit their permissions. The **Shop Owner** role is locked to *all permissions* so an owner can never lock themselves out. |
| C2 | `permissions(id, key, …)`: `key` is a reserved word in MySQL. | The column is named `perm_key`. |
| C3 | `transfer_items`, `sale_items`, `user_locations` and similar are listed without `shop_id`, but Section 3 says *every tenant table has `shop_id`*. | **Every** tenant table, child tables included, has `shop_id`. Child→parent FKs are **composite** `(shop_id, parent_id) → parent(shop_id, id)`, so the database itself refuses a cross-tenant reference. |
| C4 | §8 says `POST /api/sales`, but §11C-1 puts everything under `/api/v1/`. | Everything is under `/api/v1/`. |
| C5 | "Sales are never updated" (§11C-6), yet sales need a status (voided/refunded), a review flag (offline price drift) and an SMS status. | `sales` rows are **append-only**. A void or refund is a **new `sales` row** (`sale_type = 'void' | 'refund'`, `original_sale_id`) with negative lines and payments. The "voided / partly refunded" state of a sale is **derived** from its reversal rows. Review flags live in `reconciliation_exceptions`, and SMS state lives in `outbox` / `sms_logs`. A DB trigger blocks `UPDATE`/`DELETE` on `sales`, `sale_items`, `sale_payments`, `stock_movements`, `customer_debts`, `debt_payments` and `audit_logs`. |
| C6 | The receipt `verify_code = HMAC(server_secret, …)`, but the seed data is written before any secret exists. | The verify code is **not stored**. It is **recomputed** from the HMAC key, which is identified by `sales.verify_key_id`. Seeded sales therefore verify as soon as the operator sets the key, and keys can be rotated by id. |
| C7 | "Upload the backend to `public_html/api`" vs. "config outside `public_html`". | Only a **thin front controller** (`public_html/api/index.php` + `.htaccess`) sits in the web root. All PHP code, config, logs, private files and cron live in `~/pos_app/` **outside** the web root. When that is impossible (or on local XAMPP), `pos_app/.htaccess` denies every request. |
| C8 | §3A.4 asks for device binding for "a browser or POS terminal", but devices are also described as POS tills only. | `devices` covers every client: `type = pos_till | browser | mobile`. Browsers are created silently at login. A till has to be **registered** by an owner or manager to get a `pos_dv` credential and PIN sign-in. Super-admin browsers have `shop_id = NULL`. |
| C9 | An offline PIN verifier (PBKDF2 of a 4–6 digit PIN) can be brute-forced offline: 10⁶ guesses × 310k iterations is hours on a GPU. | Kept because the spec requires it, with the risk written down. Verifiers go **only** to registered, non-revoked tills of the cashier's branch, are encrypted at rest in IndexedDB with a separate **non-extractable AES-GCM WebCrypto key** made on that till, are wiped after 10 bad attempts, and are re-issued (with a new salt) when a PIN changes. Offline selling is capped at 72 h. |
| C10 | Permissions-Policy "camera only on POS routes", but the frontend is a single-page app: response headers are set once per document load. | `.htaccess` sends `camera=(self)` only for documents loaded under `/pos…`. The back office opens the POS with a **full page navigation** (not client-side routing), so the right policy applies. |
| C11 | `X-Frame-Options: DENY` "except the customer display route". | The customer display opens as a **separate window** (`window.open` + `BroadcastChannel`), not an iframe. `DENY` / `frame-ancestors 'none'` therefore applies **everywhere**, with no exception. |
| C12 | Profit = Σ(sell − cost) − discounts, but sell prices may include tax. | Profit = **net revenue (after discounts, excluding tax)** − cost snapshot. Tax is never revenue. |
| C13 | The spec states no Ghana tax rates. | The seed adds **example** components (VAT 15 %, NHIL 2.5 %, GETFund 2.5 %, all on the net base = 20 % effective, prices tax-inclusive). They are fully editable and support compounding. **The operator must confirm current GRA rates before go-live.** |
| C14 | §4.2: registration creates a "Head Office" branch, but the seed has Accra and Kumasi. | Registration creates `Main Warehouse` + `Head Office`. The seed shop was set up by hand to match §12. |

---

## 1. Unified `locations` model

- One `locations` table: `type ∈ {main_warehouse, branch_warehouse, branch}`. **Stock, movements, transfers, audits, shifts and devices refer only to `location_id`.**
- `branches` holds branch business data (receipt overrides, opening hours, manager) and links **1:1** to its `locations` row (`branches.location_id UNIQUE`).
- `locations.branch_id` points to the parent branch, and only for `branch_warehouse`.
- **Exactly one main warehouse per shop** is enforced in the DB through a nullable column `main_marker` (= 1 only for the main warehouse) with `UNIQUE(shop_id, main_marker)`. NULLs do not collide, so this works on MySQL 5.7, which has no partial indexes.
- How the spec's wording maps onto it: "warehouse" (generic) = `main_warehouse` or `branch_warehouse`; "branch" = `branch`; "Warehouse Stock" on the dashboard = Σ qty over warehouse-type locations; "warehouse code" `WH-TEMA-001` = `locations.code`.

## 2. Transfer modes

`settings.transfer_mode` per shop:
- **two_step** (default): `draft → pending → approved | partially_approved | rejected → in_transit → completed`, with `cancelled` allowed from `draft/pending/approved`. **Dispatch** writes `transfer_out` at the source, and **Receive** writes `transfer_in` at the destination. If `qty_received ≠ qty_dispatched`, the difference becomes a `transfer_variances` row that a manager must resolve, usually by posting an approved `damage`/`adjustment` against the source.
- **one_step**: approving moves the stock in one transaction (`transfer_out` + `transfer_in`) and the status goes straight to `completed`.
- **pos_fetch**: an instant transfer from the branch's own warehouse to the branch, always one-step and done inside a single transaction, allowed only with `transfer.instant_fetch` or the shop policy `pos_fetch_auto_approve`. Otherwise a `pending` request is raised.
- Every transition is a **guarded UPDATE** (`WHERE status = :expected`). A row count of 0 returns 409. Each change writes `stock_transfer_events (who, from_status, to_status, reason, at)`.
- **Maker–checker:** `created_by ≠ approved_by` is enforced in the service and backed by a DB check in the guarded UPDATE (`AND created_by <> :approver`).
- Available stock is checked at **approve and dispatch**, never at request time.

## 3. Stock ledger + cached balance, locking, deadlock avoidance

- `stock_movements` is the **source of truth** (append-only; a trigger blocks UPDATE/DELETE). `product_stock.qty` is a **cache**, updated in the **same transaction**.
- The single entry point is `StockService::move(array $lines, string $type, string $refType, int $refId, …)`:
  1. **Sort lines by `(location_id, product_id)`**. Every code path then locks in the same order, so circular waits cannot occur and deadlocks are avoided.
  2. `INSERT IGNORE` any missing `product_stock` rows (qty 0), then `SELECT … FOR UPDATE` on all of them in that order.
  3. Check `qty + change ≥ 0` unless `allow_negative_stock` is on. Otherwise raise `InsufficientStock` (409, lists the lines).
  4. Insert `stock_movements` (with `qty_after`) and update `product_stock`.
- The natural-key UNIQUE `(shop_id, reference_type, reference_id, product_id, location_id, type)` makes a replayed movement impossible. A reference with the same product twice (e.g. two cart lines of one product) is **merged per product** before `move()`.
- Transactions stay short: no HTTP calls inside them. InnoDB deadlock errors (1213) and lock wait timeouts (1205) are retried up to 3 times with jitter.

## 4. Money, rounding and tax order (identical in PHP and JS)

- Storage: `DECIMAL(12,2)` for money, `DECIMAL(12,3)` for quantities. In code, money is an **integer of pesewas**. PHP uses native 64-bit ints (and `bcmath` for division with large values). JS uses **`BigInt`**, because pesewas × rate parts-per-million can go past 2⁵³.
- Rates are converted to **integer ppm of percent** (15 % → 150 000; 100 % → 1 000 000).
- **Rounding:** half-up (away from zero for negatives) at every step listed below. **Allocation:** largest-remainder (Hamilton) method, ties broken by lower index or `sort_order`.
- **Order of operations, per sale:**
  1. Line gross = `round(unit_price_pesewas × qty_milli / 1000)`.
  2. Line discount: amount, or `round(gross × pct)`. Capped at gross. `line_after = gross − line_disc`.
  3. Cart discount (amount or %) is **allocated across lines pro rata to `line_after`** with largest remainder, so Σ allocations equals the cart discount exactly.
  4. Line taxable amount `A = line_after − cart_alloc`.
  5. Tax per line, using the product's tax class components:
     - Effective ppm per component: `net` base → `r`. `compound` (on component k) → `r + round(r × r_k / 1 000 000)`. `R = Σ effective`.
     - **Prices tax-inclusive:** `net = round(A × 1 000 000 / (1 000 000 + R))`, `T = A − net`. `T` is split across components **by largest remainder, weighted by effective ppm**. Line total = A.
     - **Prices tax-exclusive:** `net = A`, each component = `round(base × r / 1 000 000)` (a compound base includes the component it compounds on), line total = `A + Σ tax`.
  6. Sale totals = Σ lines (gross, discounts, net, tax per component, total). No re-rounding at sale level.
- Cash change = tendered − total (cash only). Split payments must add up to the total exactly.
- A shared file `tests/vectors/money_tax_vectors.json` feeds both the PHP and JS test runners (Phase 8).
- Worked example (seed sale 1): 2 × Milo @ ₵45.00 incl. 20 % → A = 9 000 p; net = 7 500; T = 1 500 → VAT 1 125, NHIL 187.5, GETFund 187.5 → floors 1125/187/187, with the remaining 1 p going to NHIL (tie, lower sort order) → **VAT 11.25, NHIL 1.88, GETFund 1.87**.

## 5. Offline sync conflicts + idempotency

- Every offline sale carries `client_uuid` (UUID v7), `device_id`, `offline_created_at`, the cart **as the till priced it**, and `device_signature = ECDSA-P256(canonical_json(sale))`.
- `POST /api/v1/sync/sales` takes at most 50 sales per batch, in creation order. For each item the server:
  1. checks the device signature against the device's **non-revoked** key (fail → `rejected`, `security_events` row);
  2. dedupes by `UNIQUE(shop_id, client_uuid)` (hit → `duplicate`, returns the existing sale);
  3. **reprices from the DB**. Policy `offline_price_policy`: `server_price` (default: record at the server price) or `device_price_if_within_threshold`. If the difference exceeds `price_drift_threshold`, it raises a reconciliation exception (`flagged`);
  4. stock: an offline sale **cannot be refused** for lack of stock (the goods are already gone). It posts with `allow_negative` **for this movement only** and raises a critical `negative_stock` exception for the manager.
- **Must be online:** credit/owe sales (credit limit check), warehouse fetch (it queues a *pending request* instead), refunds/voids (need a manager override token), loyalty redemption. Loyalty *earning* is allowed offline and is calculated at sync.
- **Sale numbers:** offline receipts print a provisional `OFF-{deviceShort}-{seq}` plus "OFFLINE – PENDING SYNC". The server gives the real `sale_no` at sync and keeps `client_ref` for the link.
- The daily manifest (`sync_manifests`: count, total, hash of sorted `client_uuid`s) is compared at every sync, which is reconciliation #8.

## 6. Costing method and cost snapshot

- `settings.costing_method`: `last_cost` (default, simple) or `weighted_average`.
  - **Last cost:** each goods receipt sets `products.buy_price = unit_cost` from the GRN.
  - **Weighted average (moving):** `new_avg = (on_hand_all_locations × old_avg + qty_in × cost_in) / (on_hand + qty_in)`, rounded half-up to pesewas. When on-hand ≤ 0 it resets to `cost_in`. This smooths price swings and is what GRA-style valuations usually expect.
- Every `sale_items` row stores a **snapshot** of `unit_cost` taken inside the checkout transaction. Profit reports use **only** the snapshot, never today's `buy_price`. A void or refund copies the original snapshot, so reversals cancel exactly.

## 7. Opaque-token design (§3A)

- **Format:** `{prefix}_{selector12}{verifier32}{checksum6}` in base62. `random_bytes` only. The checksum is CRC32 over prefix+selector+verifier, so malformed tokens are rejected **before** any DB hit.
- **Storage:** `selector` in plain text (UNIQUE) and `verifier_hash = sha256(verifier)`, compared with `hash_equals`. Logs only ever show `prefix_selector…`, and the log scrubber masks anything token-shaped.
- **Grants** (`auth_grants`): one sign-in of one user or admin on one device. Scopes, `auth_level`, `elevated_until`, `impersonated_by` and the absolute expiry live **only in the DB**. Revocation therefore takes effect on the very next request, with no `token_version`.
- **Validation** is one query (token ⨝ grant ⨝ user ⨝ shop ⨝ subscription ⨝ device). `last_used_at` is written at most once a minute. APCu caching is optional and off by default (≤ 30 s, deleted on revoke).
- **Device binding:** a WebCrypto ECDSA P-256 key, `extractable:false`, kept in IndexedDB. The SPKI is registered in `device_keys`. `X-Device-Proof` = `b64url(payload).b64url(sig)` with `htm, htu, iat, jti, ath, bh`. The server converts raw `r‖s` to DER, runs `openssl_verify`, checks ±120 s against `X-Server-Time`-corrected client clocks, and records the jti in `auth_nonces` (UNIQUE, 5 min).
- **Refresh:** single use and rotated. `used_at` / `replaced_by` link the **family**. **Grace:** the same old token from the **same device key** within 10 s gets back the *same* new pair. The new pair's plaintext is kept, **encrypted with the app key**, in `auth_tokens.grace_payload` for 10 s only, then wiped. **Reuse** outside grace, or from another key, revokes the family and the grant, writes a `security_events` row, and alerts the user and owner. Tabs share one refresh through Web Locks + `BroadcastChannel`.
- **PIN sign-in:** only with a `pos_dv` credential + device proof from a **registered till of the cashier's branch**. It gives a `pos`-scoped grant pinned to that till's branch. PINs are bcrypt-hashed, trivial PINs are refused, and failures are throttled per device and per cashier.
- **Step-up:** `elevated_until = now + 5 min` on the grant, after a password or TOTP. **Manager override:** `pos_ot` lasting 60 s, single use, bound to `action_hash = sha256(action|canonical params)`, with the approver logged.
- **Why there are no sessions, cookies or JWT:** sessions are stateful files on shared hosting and need cookies, which bring CSRF and cookie theft. A JWT cannot be revoked before it expires and exposes its claims. Opaque, DB-checked, device-bound bearer tokens revoke instantly, carry no readable data, cannot be replayed from another machine, and remove CSRF entirely because nothing is sent automatically.

## 8. Shared-hosting constraints

- **No Composer and no Node on the server.** PHP libraries are hand-written (router, TOTP, SMTP-less `mail()`, ECDSA via `openssl_verify`) or vendored with pinned SHA-256 checksums noted in `pos_app/vendor/CHECKSUMS.txt`. The frontend is built locally and only `dist/` is uploaded.
- **No daemons and no WebSockets:** one cPanel cron line runs `php ~/pos_app/cron/run.php` every minute. Notifications poll every 30–60 s.
- **Memory and time limits:** CSV exports stream (`fputcsv` to `php://output`, chunked by keyset pagination). Long jobs are time-boxed to about 50 s and resume from a stored cursor (`jobs.cursor`). Imports are batched.
- **File permissions:** 644 files, 755 dirs; `pos_app/storage/*` and `public_html/uploads` are writable by the cPanel user (suPHP/PHP-FPM runs as that user, so 0777 is never needed).
- **Authorization header:** some CGI/FPM setups strip it, so `api/.htaccess` copies it into `HTTP_AUTHORIZATION`.
- **No `GET_LOCK` dependency:** some hosts run ProxySQL or MaxScale. Locks use a `job_locks` row with a TTL (`INSERT … ON DUPLICATE KEY UPDATE … WHERE expires_at < NOW()`), and `GET_LOCK` is an optional fast path.

## 9. Idempotency layers (§11D)

- **Layer 1:** `IdempotencyMiddleware` runs `INSERT … status='processing', locked_until=NOW()+30s`. On a duplicate it applies the replay, 422, 409 or takeover rules. The **business transaction and the final `UPDATE idempotency_keys SET status='completed', response_* …` commit together** in one PDO transaction. The service is handed a `TxContext` and the middleware writes the response row before `COMMIT`. A crash before COMMIT leaves `processing` with an expired lock. The next retry takes over with `UPDATE … WHERE locked_until < NOW()`, which is atomic, so only one takeover wins. Layer 2 guarantees the re-run cannot double-write.
- **Layer 2:** natural UNIQUE keys on `sales.client_uuid`, `sale_payments.client_payment_uuid`, `(method, provider_reference)`, the movement natural key, `webhook_events(provider,event_id)`, `payments.reference`, `debt_payments.client_uuid`, `outbox.dedupe_key`, `jobs(job_name, run_window)`, and one active invite per contact. Guarded status updates cover workflows.
- **Layer 3 (client):** the key is created **once per intent**, kept with the queued action in IndexedDB, and **reused on every retry** (timeout ≠ failure).

## 10. Outbox + job runner

- Side effects (SMS, email, webhooks, notifications) are `INSERT`ed into `outbox` **inside** the business transaction, with `dedupe_key UNIQUE`. A rollback means no SMS, and a commit means a guaranteed SMS.
- `cron/run.php` (CLI-only guard):
  1. writes a `cron_heartbeat` row to `jobs`;
  2. picks the due job definitions (`subscriptions`, `debt_reminders`, `sms_queue`/`outbox`, `reconcile_*`, `cleanup`, `backup`, `daily_summary_rebuild`) and inserts `jobs(job_name, run_window)`. The UNIQUE key makes each window run once;
  3. takes `job_locks` (TTL lease, renewed while running) so slow runs never overlap.
- Outbox retry backoff: 1 m, 5 m, 30 m, 2 h, 12 h, then `dead_letter`. Super Admin has a "retry" action that resets attempts. Outbox rows are claimed with `UPDATE … SET claimed_by=?, claimed_until=? WHERE status='pending' AND next_attempt_at<=NOW() AND (claimed_until IS NULL OR claimed_until<NOW()) LIMIT 20`, and then the rows are selected by `claimed_by`.

## 11. Reconciliation philosophy, day-end and period close

- Reconciliations **detect and report only** (`reconciliation_runs`, `reconciliation_exceptions`). Fixes go through the normal approved paths (adjustment, reversal, correction entry). The **only** auto-fix is rebuilding `daily_sales_summary`, which is derived data, and every rebuild is logged.
- **Branch end of day** (`day_closures`) needs all shifts closed, every device's queue at 0 (last manifest matched), and recons 1–3 passed or acknowledged.
- **Period lock** (`period_locks`, by month): any write dated inside a locked month is refused (422 `PERIOD_LOCKED`). Corrections are dated today.
- Audits (stocktake): a **snapshot** of system qty is frozen at `start`. Sales during the count are **not** blocked. At posting, the variance = `counted − (snapshot + net movements at that location between snapshot_at and counted_at for that product)`. Every movement row has a timestamp, so this is exact.

## 12. CIA controls summary

| Control | Where |
|---|---|
| Device-bound opaque tokens, rotation + reuse detection | §7 above; `auth_*`, `device_keys`, `auth_nonces` |
| Step-up (5 min) + action-bound override (60 s) | `auth_grants.elevated_until`, `one_time_tokens.action_hash` |
| Tamper-evident audit log | `audit_logs.prev_hash/row_hash`, chained per shop (`shop_id NULL` = platform chain); triggers block UPDATE/DELETE; nightly recon #13 |
| Signed receipts | HMAC-SHA256(key[verify_key_id], `shop_id|sale_no|total|created_at`) → first 10 chars Base32 → QR → `/verify/{sale_no}?c=` |
| Device-signed offline sales | `sales.device_signature`, checked at sync |
| Encryption at rest | libsodium `secretbox`, key id prefixed to ciphertext: `v{key_id}:{b64(nonce‖ct)}` |
| Field redaction | Serializer strips cost, profit, supplier prices and secrets by permission |
| Backups | Daily `mysqldump` → gzip → **openssl CMS (smime) with the operator's public certificate**. Only the public key is on the server, so a server compromise cannot decrypt old backups. Retention 7 daily, 4 weekly, 6 monthly. Off-site via S3-compatible upload (hand-written SigV4), FTPS or e-mail. **RPO ≤ 24 h, RTO ≤ 4 h**. Monthly restore test. |

## 13. Assumptions (where the spec was silent)

1. **One shop = one tenant = one subscription.** Shops are reached via `?shop=slug` or a subdomain; staff log in with email/phone, which is unique **per shop**. The login page asks for the shop slug if it isn't in the URL.
2. **Email/phone uniqueness:** unique per shop, not globally. One person working for two shops has two user rows.
3. **Phone storage:** `233XXXXXXXXX` (12 digits). Valid mobile prefixes are 020/023/024/025/026/027/028/050/053/054/055/056/057/059. Landlines (03X) are also accepted for shops.
4. **Sale numbers:** `{PREFIX}-{000001}` per shop. Transfers `TRF-000001`, POs `PO-000001`, GRNs `GRN-000001`, audits `AUD-000001`, refunds and voids take the sale sequence (with `sale_type` telling them apart).
5. **Weighing-scale barcodes:** EAN-13 with prefix `2X` (configurable), PLU 5 digits, value 5 digits (price in pesewas or weight in grams, set per shop).
6. **Loyalty:** default earn 1 point per ₵10 of net spend (floored), redeem 1 point = ₵0.10. Points are a separate append-only ledger (`loyalty_transactions`), and `customers.loyalty_points` is a cache.
7. **Credit limit 0 means no credit allowed.**
8. **Trial:** 14 days, all Pro features, no payment needed. Grace is 3 days. Annual billing = 10 × monthly.
9. **Plan "Premium"** in the mockup = **Pro** in §4.1. The mockup label is decorative.
10. **Timezone:** the DB session runs at `+00:00` (Africa/Accra = UTC+0, no DST). Every `DATETIME` is Accra local time, which is also UTC.
11. **Soft delete** (`deleted_at`) applies to products, categories, customers, suppliers, locations, roles, users, tax components and expense categories. Ledgers are never deleted.
12. **CAPTCHA** is optional (Cloudflare Turnstile or hCaptcha). With no keys set, the progressive delay alone is used.
13. **E-mail** goes through PHP `mail()` (cPanel's exim). There is no SMTP library, which keeps Composer out.
14. **Images** are re-encoded to WebP with GD (JPEG fallback when GD has no WebP), at most 1200 px, metadata stripped.
15. **The seed's audit log is empty.** The hash chain starts at the first real action, so no fake chain is seeded.
16. **The DB user cannot create triggers on some hosts** (when binary logging is on, `SUPER` is needed). The immutability triggers sit at the **end** of `database.sql`. If that block fails, the schema and seed are already in, and the deployment guide explains the fallback: app-level enforcement plus the nightly recon #13.
