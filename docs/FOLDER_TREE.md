# Folder tree — SaaS POS (Ghana)

The tree as built (all 8 phases). On the server, `backend/pos_app` becomes `/home/USER/pos_app`
and `backend/public_html` + `frontend/dist` become `/home/USER/public_html` — see `DEPLOYMENT.md`.

```
pos/                                   ← repository root (locally: C:\xampp\htdocs\pos)
├── .htaccess                          local-only guard (denies .sql/.md/.txt in the working copy)
├── .gitignore
├── package.json                       root shortcuts: npm run dev | build | db:reset | db:demo
├── postpropt.txt                      the original specification
│
├── docs/
│   ├── ADR.md                         architecture decisions, contradictions, assumptions
│   ├── API.md                         generated route table (php tools/route_table.php)
│   ├── FOLDER_TREE.md                 this file
│   ├── DEPLOYMENT.md                  AvestHost cPanel guide (12 steps)
│   ├── TEST_CHECKLIST.md              manual test of every critical flow + seed logins
│   ├── SECURITY_HARDENING.md          controls and operator checklist
│   ├── BACKUP_RESTORE_RUNBOOK.md      backups, decrypting, test restore, disaster restore
│   ├── INCIDENT_RUNBOOK.md            playbooks for outages, takeovers, data mismatches
│   └── PRIVACY_NOTICE.md              Act 843 template
│
├── database/
│   ├── database.sql                   full schema + seed + immutability triggers (import once)
│   └── migrations/                    NNNN_description.sql, applied by pos_app/cron/migrate.php
│
├── backend/
│   ├── public_html/                   ← upload CONTENTS into /home/USER/public_html
│   │   ├── api/  .htaccess  index.php thin front controller → ../../pos_app/bootstrap.php
│   │   └── uploads/  .htaccess        shop logos + product images only (no scripts executed)
│   │
│   └── pos_app/                       ← upload to /home/USER/pos_app (outside the web root)
│       ├── bootstrap.php              autoloader (no Composer), config load + validation, error handler
│       ├── routes.php                 [method, path, Controller@action, permission, scope, options] — 314 routes
│       ├── config/                    config.php (secrets, not in git) · config.php.example · backup-recipient.crt
│       ├── core/                      Kernel, Router, Request/Response, DB, TenantRepository, Validator, Money,
│       │                              TaxCalculator, TokenService, DeviceProof, Crypto, Totp, RateLimiter,
│       │                              Settings, Mailer, Pdf, Uploader, Logger, StateMachine, Exceptions/ …
│       ├── middleware/                (RequestId + Cors first) → RateLimit → Maintenance → Auth →
│       │                              DeviceProof → Subscription → Scope → Permission → LocationScope →
│       │                              PlanLimit → StepUp → OverrideToken → PeriodLock → Idempotency
│       ├── controllers/               one per resource (Sale, Product, Transfer, PurchaseOrder, Expense,
│       │                              InventoryAudit, Reconciliation, DayClose, Device, Admin* …)
│       ├── services/                  business logic: SaleService, StockService, TransferService,
│       │                              PurchasingService, DebtService, BillingService, ReportService,
│       │                              ReconciliationService (+ Reconciliation/), FraudService,
│       │                              ExportService, BackupService, OutboxWorker, JobRunner,
│       │                              PaymentGateway/, SmsProvider/ …
│       ├── cron/
│       │   ├── run.php                the single every-minute entry point (JobRunner)
│       │   ├── migrate.php            applies database/migrations (--status to preview)
│       │   └── jobs/*.php             one script per job, for hosts that limit run time per cron line
│       ├── tools/                     reset_db.php · seed_demo.php · seed_shops.php · route_table.php ·
│       │                              decrypt_backup.php
│       ├── resources/                 common-passwords.txt (password policy)
│       ├── tests/
│       │   ├── smoke/                 end-to-end API tests: auth_flow, signup, sales, dashboard,
│       │   │                          admin_flow, phase3, phase4 (php tests/smoke/phase4.php)
│       │   ├── static_scan.php        no sessions / cookies / JWT / TODO anywhere
│       │   └── vectors/
│       └── storage/                   logs/ (app-, access-, slow-YYYY-MM-DD.log, cron.log, mail.log),
│                                      private/ (receipts, supplier docs, exports), backups/
│
└── frontend/                          React 18 + Vite + Tailwind + Zustand (built on your PC only)
    ├── index.html  vite.config.js  tailwind.config.js  postcss.config.js  .env (dev proxy)
    ├── public/
    │   ├── .htaccess                  SPA fallback, HTTPS, strict CSP, caching
    │   ├── sw.js                      service worker (offline app shell)
    │   ├── manifest.webmanifest  favicon.svg
    │   └── print/                     a4-invoice.css · labels.css (static so the CSP allows them)
    └── src/
        ├── main.jsx  App.jsx  index.css
        ├── stores/auth.js             session state (tokens in memory / IndexedDB, never cookies)
        ├── lib/                       api.js (device proof, idempotency, refresh) · device.js · offline.js
        │                              (catalogue cache, sale queue, sync) · pricing.js · money.js ·
        │                              till.js (registered till, PIN sign-in, offline PIN check) ·
        │                              unlock.js · display.js · printWindow.js · barcode.js · live.js …
        ├── components/                ui.jsx · kit.jsx · Receipt.jsx · InvoiceA4.js · TillLock.jsx ·
        │                              TillPinLogin.jsx · CameraScan.jsx · ManagerOverride.jsx · StepUp.jsx …
        ├── layouts/AppLayout.jsx      sidebar + top bar for the back office
        ├── pages/                     Dashboard · POS · Sales · Inventory · Transfers · Stocktake ·
        │                              Purchasing · Customers · Expenses · Reports · Controls · Branches ·
        │                              Warehouses · Shifts · AuditLog · Users · Roles · Devices · Billing ·
        │                              Settings · ShopSettings · Security · Login · Register ·
        │                              PublicReceipt (/r/:token, /verify) · CustomerDisplay (/display) …
        └── admin/                     Super Admin console (/super-admin): AdminApp.jsx, adminAuth.js,
                                       pages/ Dashboard · Shops · Shop · Plans · Payments · System · Audit
```
