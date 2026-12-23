# Deployment guide — AvestHost cPanel (shared hosting)

This guide puts SaaS POS Ghana on a cPanel account with **no Composer, no Node and no root access**
on the server. You build the React app on your own PC and upload plain files.

Replace `USER` with your cPanel user name and `pos.example.com.gh` with your domain everywhere below.

## Final layout on the server

```
/home/USER/
├── pos_app/                 ← contents of backend/pos_app      (NOT web-reachable)
│   ├── bootstrap.php
│   ├── config/config.php    ← your real config (secrets)
│   ├── config/backup-recipient.crt
│   ├── controllers/ core/ middleware/ services/ resources/ tools/ cron/
│   ├── migrations/          ← contents of database/migrations
│   └── storage/             ← logs, private files, exports, backups (writable)
└── public_html/             ← web root
    ├── index.html, assets/, sw.js, manifest.webmanifest, print/, favicon.svg, .htaccess   ← frontend/dist
    ├── api/                 ← backend/public_html/api  (index.php + .htaccess)
    └── uploads/             ← backend/public_html/uploads (logos, product images; writable)
```

`public_html/api/index.php` loads `../../pos_app/bootstrap.php`. Keeping `pos_app` outside
`public_html` means config, logs, backups and private files can never be downloaded.

---

## 1. PHP version and extensions

1. cPanel → **MultiPHP Manager** → tick the domain → set **PHP 8.1** or newer (8.2/8.3 recommended) → Apply.
2. cPanel → **Select PHP Version** → **Extensions**. Enable:
   `pdo_mysql`, `mbstring`, `openssl`, `sodium`, `gd` (or `imagick`), `bcmath`, `fileinfo`, `zip`, `zlib`, `curl`, `intl`.
3. In **Options** (same screen) set: `memory_limit = 256M`, `upload_max_filesize = 8M`,
   `post_max_size = 10M`, `max_execution_time = 60`, `display_errors = Off`,
   `session.auto_start = Off` (the app never uses sessions).

Check: cPanel → Terminal → `php -v` and `php -m | grep -E "sodium|pdo_mysql|bcmath"`.

## 2. Database

1. cPanel → **MySQL Database Wizard**:
   - database: `USER_pos`
   - user: `USER_posapp`, a long random password (use the generator)
   - privileges: **ALL PRIVILEGES** on `USER_pos` only.
2. cPanel → **phpMyAdmin** → select `USER_pos` → **Import** → choose `database/database.sql` → Go.
3. **If the import times out** (the file is ~150 KB, but slow hosts can still stop):
   - Use cPanel Terminal instead:
     `mysql -u USER_posapp -p USER_pos < ~/database.sql`
   - or split the file at the `IMMUTABILITY TRIGGERS` banner and import the two halves separately.
4. **If the trigger section fails** with "you do not have the SUPER privilege and binary logging is
   enabled": the tables and seed are already imported — only the triggers are missing. That is
   safe: the app enforces append-only ledgers itself and the nightly reconciliation verifies the
   audit hash chain. Ask AvestHost support to set `log_bin_trust_function_creators=1` if you want
   the triggers too, then run only the trigger section.

## 3. Upload the backend and set permissions

1. On your PC zip `backend/pos_app` → upload with cPanel **File Manager** to `/home/USER/` → Extract.
   You now have `/home/USER/pos_app`.
2. Upload `database/migrations/*` into `/home/USER/pos_app/migrations/`.
3. Upload `backend/public_html/api` and `backend/public_html/uploads` into `/home/USER/public_html/`.
4. Copy `pos_app/config/config.php.example` to `pos_app/config/config.php` and edit it (step 7).
5. Permissions (File Manager → Permissions, or Terminal):
   ```bash
   cd /home/USER
   find pos_app public_html -type d -exec chmod 755 {} \;
   find pos_app public_html -type f -exec chmod 644 {} \;
   chmod 600 pos_app/config/config.php
   chmod -R 755 pos_app/storage public_html/uploads     # must be writable by your user (PHP runs as you)
   ```
   Never use 777. On cPanel PHP runs as your own user, so 755/644 is writable for the app.

## 4. Build and upload the frontend

On your PC (Node 18+):

```bash
cd frontend
npm ci
npm run build          # outputs frontend/dist
```

The app always calls the API on its own origin at `/api/v1/...`, so no API URL has to be baked in.
The SPA and `/api` must therefore live on the **same domain**. Put that origin in
`cors.allowed_origins` in config.php (e.g. `['https://pos.example.com.gh']`).

Upload the **contents** of `frontend/dist` into `/home/USER/public_html/` (keep the existing
`api/` and `uploads/` folders). `dist/.htaccess` is the SPA fallback: it forces HTTPS, sends
`/api` and `/uploads` to their own folders, and routes every other path (`/dashboard`, `/pos`,
`/r/{token}`, `/verify`, `/display`, `/super-admin/...`) to `index.html`.

If cPanel added a `# php -- BEGIN cPanel-generated handler` block to `public_html/.htaccess`,
keep that block at the **top** of the new file.

## 5. SSL and HTTPS

1. cPanel → **SSL/TLS Status** → **Run AutoSSL** (Let's Encrypt). Wait until the domain shows a green padlock.
2. The shipped `.htaccess` already redirects HTTP → HTTPS (308) and sends HSTS.
3. cPanel → **Domains** → turn on **Force HTTPS Redirect** as well.
4. Check: `curl -I http://pos.example.com.gh/` → `308` to `https://`.

The app refuses to issue device keys over plain HTTP in production (WebCrypto needs a secure context).

## 6. Cron jobs (exact lines)

cPanel → **Cron Jobs**. Set "Cron Email" to an address you read. Add **one** line — the job
runner decides itself which jobs are due each minute:

| Schedule | Command |
|---|---|
| `* * * * *` | `/usr/local/bin/php /home/USER/pos_app/cron/run.php --quiet >> /home/USER/pos_app/storage/logs/cron.log 2>&1` |

What the runner does and when (from `services/JobRunner.php`):

| Job | When | What |
|---|---|---|
| `outbox` | every minute | e-mails, SMS hand-off, webhooks (retry with back-off, dead-letter) |
| `sms` | every minute | sends queued SMS through the provider |
| `data_export` | on request | builds shop data exports (ZIP) |
| `recon_15min`, `fraud_scan` | every 15 min | quick reconciliation, fraud rules |
| `recon_hourly`, `billing_sweep`, `export_expire` | hourly | subscriptions → grace/expired, delete old exports |
| `recon_daily` | 01:00 | daily summaries vs. sales |
| `backup` | 01:30 | encrypted database + uploads backup, off-site copy |
| `recon_nightly` | 02:00 | stock = Σ movements, audit hash chain, cash, debts |
| `cleanup` | 03:00 | expired nonces, idempotency keys, tokens, old logs |
| `debt_reminders` | 08:00 | SMS reminders for overdue warehouse credit |

Each job also has its own script in `pos_app/cron/jobs/` (e.g. `backup.php`). Use these only if
your host limits run time per cron line; then schedule each script at the time in the table
instead of the single line above.

Hosts sometimes use a different PHP path: run `which php` in Terminal and use that path.

## 7. Secrets and production mode

Edit `/home/USER/pos_app/config/config.php`. The app **refuses to boot** in production while any
value still contains `CHANGE_ME`, while `app.debug` is true, or when a key has the wrong length.

Generate each 32-byte key separately (cPanel Terminal):

```bash
php -r "echo base64_encode(random_bytes(32)), PHP_EOL;"
```

| Setting | Value |
|---|---|
| `app.env` | `production` |
| `app.debug` | `false` |
| `app.url` | `https://pos.example.com.gh` |
| `db.name` / `db.user` / `db.pass` | from step 2 |
| `crypto.secretbox_keys.k1` | new 32-byte key (encrypts SMS/payment keys, MFA secrets) |
| `crypto.receipt_hmac_keys.r1` | new 32-byte key (receipt verify codes) |
| `crypto.pseudonym_key` | new 32-byte key |
| `payments.mock.enabled` | `false` once a real gateway is configured |
| `payments.paystack.*` / `payments.hubtel.*` | live keys and webhook secrets from the gateway dashboard |
| `sms.*` | provider API key, sender ID, `delivery_report_secret` |
| `mail.transport` / `mail.from_email` | `mail` (PHP mail through cPanel's Exim) and a real mailbox on your domain, e.g. `no-reply@pos.example.com.gh` (create it in cPanel → Email Accounts so SPF/DKIM pass) |
| `health.token` | random string (`php -r "echo bin2hex(random_bytes(24)), PHP_EOL;"`) |
| `backup.mysqldump_path` | output of `which mysqldump` |

**Store a copy of every key in a password manager.** Losing `secretbox_keys` makes encrypted
settings and MFA secrets unreadable; losing `receipt_hmac_keys` makes old receipts unverifiable.
To rotate, add `k2`/`r2`, set `*_current` to the new id and keep the old one (records store their key id).

Payment webhooks to register in the gateway dashboards:
`https://pos.example.com.gh/api/v1/webhooks/payments/paystack` and `https://pos.example.com.gh/api/v1/webhooks/payments/hubtel`.
SMS delivery reports: `https://pos.example.com.gh/api/v1/webhooks/sms/PROVIDER`.

## 8. Smoke test, passwords and MFA

1. Open `https://pos.example.com.gh/api/v1/health` → `{"success":true,"data":{"status":"ok",...}}`.
2. Super Admin: `https://pos.example.com.gh/super-admin/login` → `admin@platform.test` / `Password@123`.
   You are forced to enrol an authenticator app (MFA). Then **change the e-mail and password**.
3. Shop owner: `https://pos.example.com.gh/login` → shop `melcom-demo`, `owner@melcomdemo.test` /
   `Password@123` → enrol MFA → change the password.
4. Ring up one cash sale at a branch till, print the receipt, open `/verify` and check it.
5. **Change or disable every seeded account** (Users page → reset password / deactivate), or
   suspend the demo shops from Super Admin → Shops → (shop) → Suspend once you no longer need them.
6. Run the manual checks in `docs/TEST_CHECKLIST.md`.

## 9. Confirm the job runner heartbeat

1. Wait two minutes after adding the cron line.
2. Super Admin → **System status**: "Cron" shows a last run under 2 minutes ago, outbox has no dead letters.
3. Or: `https://pos.example.com.gh/api/v1/health?token=YOUR_HEALTH_TOKEN` → `checks.cron.ok = true`.
4. If not: `tail -50 /home/USER/pos_app/storage/logs/cron.log`, and run the line by hand in Terminal
   without `--quiet` to see the error.

## 10. Encrypted backups and a test restore

Create the backup key pair **on your own PC**, never on the server:

```bash
openssl req -x509 -newkey rsa:3072 -sha256 -days 3650 -nodes \
  -keyout backup-private.pem -out backup-recipient.crt -subj "/CN=SaaS POS backups"
```

- Upload only `backup-recipient.crt` to `/home/USER/pos_app/config/` (644).
- Keep `backup-private.pem` offline (password manager + USB stick in a safe). Without it the backups cannot be read.
- Configure `backup.offsite.driver` (`s3`, `ftps` or `email`) so a copy leaves the server.
- Retention: 7 daily, 4 weekly, 6 monthly (`backup.keep_*`).

Run one backup now: `php /home/USER/pos_app/cron/run.php --only=backup --force`.
Then do the **test restore** in `docs/BACKUP_RESTORE_RUNBOOK.md` before go-live. A backup that was
never restored is not a backup.

## 11. Uptime monitoring and alerts

1. Register `https://pos.example.com.gh/api/v1/health` in an uptime monitor (UptimeRobot, Better
   Stack, Freshping …), interval 5 minutes, alert by e-mail and SMS.
2. Add a second keyword monitor on `https://pos.example.com.gh/api/v1/health?token=YOUR_HEALTH_TOKEN`
   expecting `"status":"ok"` — it also fails when cron stops, the disk is above 85 % or the outbox is stuck.
3. Keep the cPanel **Cron Email** pointed at a monitored inbox: `run.php --quiet` prints only when a job fails, so any e-mail from cron needs attention.

## 11a. Live updates (SSE) and Power BI

- **Live updates**: dashboards, lists and the bell refresh within seconds through
  `GET /api/v1/events/stream` (server-sent events). The browser first gets a one-hour ticket from
  `POST /api/v1/events/ticket`, because EventSource cannot send headers and the app uses no cookies.
  - Each open stream holds one PHP worker for `sse.max_seconds` (default 25 s), then reconnects.
    On shared hosting with a low process limit keep it at 15–25 s; if live updates still exhaust
    workers, set `sse.max_seconds` to 5. Every screen also refreshes every 30–120 s and on focus,
    so nothing breaks without SSE.
  - Nothing to configure in Apache: the stream turns off output buffering and sends
    `X-Accel-Buffering: no`. If a proxy or CDN sits in front, exclude `/api/v1/events/stream` from buffering and caching.
- **Power BI / Excel**: Enterprise shops create read-only API keys under Shop settings → API keys & Power BI
  (scope `analytics`). Power Query calls `GET /api/v1/reports/{key}` with `Authorization: Bearer pos_ak_…`.
  The keys cannot write and are rate-limited per key (default 60 requests a minute). Nothing to configure on the server.

## 12. Update procedure (every release)

1. **Maintenance on**: Super Admin → System → Maintenance mode (or set `maintenance.enabled = true`).
   Tills keep selling offline and sync after step 6. Add your IP to `maintenance.allow_ips`.
2. **Backup**: `php /home/USER/pos_app/cron/run.php --only=backup --force` and confirm the new file in `pos_app/storage/backups/`.
3. **Upload**:
   - backend: replace `pos_app/` code folders (keep `config/config.php`, `config/*.crt` and `storage/`)
   - API front controller: `public_html/api/`
   - frontend: new `dist/` contents into `public_html/` (delete the old `assets/` folder first)
   - new migration files into `pos_app/migrations/`.
4. **Migrations**: `php /home/USER/pos_app/cron/migrate.php --status`, then `php /home/USER/pos_app/cron/migrate.php`.
5. **Health check**: `/api/v1/health?token=…` is `ok`, sign in as a test user, ring up a test sale.
6. **Maintenance off.** Watch `storage/logs/app-YYYY-MM-DD.log` and Super Admin → System for 15 minutes.

Migrations shipped so far (all safe to re-run):

| File | What it adds |
|---|---|
| `0001_baseline.sql` | marks the schema from `database.sql` |
| `0002_shift_schedule.sql` | cashier shift times; the till signs the cashier out at the end of the shift |
| `0003_pin_reset.sql` | PIN lock after 3–4 wrong PINs and manager-approved PIN reset |
| `0004_business_types.sql` | business type per shop, shop units and product fields, product variants |

Rollback: restore the previous code folders and, only if a migration damaged data, the backup from step 2
(see the restore runbook). Migrations are fixed **forward** — never edit an applied migration file.
