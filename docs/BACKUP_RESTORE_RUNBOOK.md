# Backup & restore runbook

## What is backed up

| What | How | Where |
|---|---|---|
| Whole database | `mysqldump --single-transaction --routines --triggers`, gzip, streamed (no temp copy of the dump) | `pos_app/storage/backups/db-YYYYMMDD-HHMMSS.sql.gz[.enc]` |
| Uploads (logos, product images) + private files (expense receipts, supplier documents) | one ZIP with `public/` and `private/` folders (skipped when there are no files) | `pos_app/storage/backups/files-YYYYMMDD-HHMMSS.zip[.enc]` |

- Runs every night at **01:30** (job `backup`), plus on demand:
  `php /home/USER/pos_app/cron/run.php --only=backup --force`
- **Encryption**: when `pos_app/config/backup-recipient.crt` exists, every file is sealed in a
  `POSBK1` envelope — a random AES-256-CBC key per file, wrapped with the certificate's RSA key
  (OAEP), plus an HMAC-SHA256 over the whole file. Only the holder of `backup-private.pem` can
  read or modify it. Without the certificate the backup is written **unencrypted** and a warning
  is logged — never run production like that.
- **Retention**: 7 daily, 4 weekly (Sunday), 6 monthly (1st of the month). Older files are deleted after each run.
- **Off-site copy**: `backup.offsite.driver` = `s3` (any S3-compatible bucket), `ftps`, or `email` (small shops only, max size `email.max_mb`).
- Every run is recorded in the `jobs` table and shown under Super Admin → System status.

## Daily check (1 minute)

Super Admin → System status → "Last backup" is from last night and the size is similar to the
day before. A sudden drop in size means something is wrong — investigate the same day.

## Decrypting a backup

On **your PC** (where `backup-private.pem` lives), with PHP 8.1+ installed:

```bash
php backend/pos_app/tools/decrypt_backup.php db-20261222-013000.sql.gz.enc backup-private.pem db.sql.gz [passphrase]
gunzip db.sql.gz
```

The tool checks the HMAC first and refuses a file that was altered or truncated.

## Test restore (do it before go-live, then every 3 months)

Goal: prove that last night's backup produces a working system on a **fresh** cPanel account
(acceptance criterion "a restore from last night's backup onto a fresh cPanel account produces a working system").

1. Create a second cPanel account or a subdomain such as `restore-test.example.com.gh` with its own database `USER_posrestore`.
2. Download the newest `db-*.sql.gz.enc` and `files-*.zip.enc` (from off-site storage, not from the live server — that is what you will have after a disaster).
3. Decrypt both on your PC (above).
4. Import: `mysql -u USER_posrestore -p USER_posrestore < db.sql`
   (phpMyAdmin works for small databases; use Terminal for anything above ~50 MB).
5. Deploy the code exactly as in `DEPLOYMENT.md` steps 3–4, with a `config.php` that points at the
   restore database and uses the **same** `crypto.*` keys as production (from your password manager).
6. Unzip the files archive: its `public/` folder into `public_html/uploads/` and its `private/` folder into `pos_app/storage/private/`.
7. Run `php pos_app/cron/migrate.php --status` → nothing pending.
8. Run `php pos_app/cron/run.php --only=recon_nightly --force`. Expected: no critical
   reconciliation exceptions (stock = Σ movements, audit chain valid).
9. Sign in as a manager, open yesterday's sales report and compare the total with production.
10. Verify one old receipt at `/verify` (proves the receipt HMAC keys are right).
11. Record the date, backup file name, time taken and result in your operations log. Delete the test account.

## Real restore (disaster)

1. Put the live site in maintenance mode (Super Admin → System, or `maintenance.enabled = true`).
   Tills keep selling offline and will sync later.
2. Take a backup of the **current** state first, even if it is damaged (`--only=backup --force`) — it may contain sales made after the last good backup.
3. Pick the newest good backup. Decrypt it on your PC.
4. Drop and recreate the database in cPanel (or import into a new database and switch `db.name`).
5. Import, restore uploads, run migrations, run `recon_nightly` as in the test restore.
6. Turn maintenance off. Offline tills now upload their queued sales; the server de-duplicates by `client_uuid`, so nothing is counted twice.
7. Sales made **online** between the backup and the failure are lost from the database. Recover them from:
   - the damaged-state backup from step 2 (compare `sales.id` ranges),
   - MoMo provider statements (Controls → Settlement import),
   - paper/PDF receipts customers bring back (`/verify` will show them as not found — re-enter them as adjustments with the receipt as evidence).
8. Write an incident report (`INCIDENT_RUNBOOK.md`).

## Lost keys

| Lost | Consequence | Action |
|---|---|---|
| `backup-private.pem` | Existing backups cannot be read | Create a new pair now, upload the new `.crt`, take a fresh backup immediately, delete the unreadable old ones |
| `crypto.secretbox_keys` | Encrypted shop settings (SMS/payment keys) and MFA secrets unreadable | Shops re-enter provider keys; users re-enrol MFA (Super Admin can reset MFA) |
| `crypto.receipt_hmac_keys` | Old receipts fail `/verify` | Add a new key id; new receipts verify; publish a notice |
