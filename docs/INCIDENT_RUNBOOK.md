# Incident runbook

For the platform operator. Keep calm, write down times as you go, and fix forward.

## First 10 minutes (any incident)

1. **Scope**: one shop or everyone? Check `/api/v1/health?token=…`, Super Admin → System status, and the uptime monitor.
2. **Contain** (pick what fits):
   - whole platform: maintenance mode (Super Admin → System, or `maintenance.enabled = true`) — tills keep selling offline;
   - one shop: Super Admin → Shops → the shop → **Revoke sessions** / Suspend;
   - one user/device: shop owner → Users → deactivate, Devices → revoke.
3. **Preserve evidence**: take a backup now (`php pos_app/cron/run.php --only=backup --force`) and copy `pos_app/storage/logs/*` for the period.
4. Start an incident note: time detected, who, what was seen, actions taken.

## Playbooks

### Site down / 500 errors
- `tail -100 pos_app/storage/logs/app-$(date +%F).log` — look for the exception.
- Recent upload? Roll back the code folders (keep `config/` and `storage/`).
- `Database connection failed` → cPanel MySQL status, user password, `db.*` in config; disk quota (cPanel → Disk Usage).
- "refuses to boot in production" → a `CHANGE_ME` value or bad key length in config.php.

### Cron not running (health: `cron.ok = false`)
- Run the cron line by hand without `--quiet`; fix the PHP path or error shown.
- A stale `cron_tick` lock clears itself after `jobs.lock_ttl_seconds` (120 s).
- After an outage run `php pos_app/cron/run.php --force` once to catch up.

### Outbox / SMS stuck (dead letters rising)
- Super Admin → System → Outbox: read the error, fix provider keys or credit, then **Retry**.
- SMS provider down: reminders and receipts wait in the queue; nothing is lost.

### Suspected account takeover
1. Revoke all sessions for the user (or the shop); reset password; reset MFA.
2. Audit log → filter by user and the last 7 days; check refunds, voids, price changes, payouts, new users.
3. Security events → logins from new devices/IPs; refresh-token reuse alerts.
4. Reverse fraudulent actions through normal flows (refund/void/adjustment with reason "incident #…") — never edit the database by hand.

### Data mismatch (reconciliation critical exception)
- Controls → Reconciliation → open the exception. Stock ≠ Σ movements or a broken audit chain means someone changed the database directly.
- Check cPanel/phpMyAdmin access logs and who has the DB password; rotate it.
- Compare with last night's backup to find the changed rows; correct with an adjustment and document it.

### Cash / MoMo discrepancy at a branch
- Shifts → the shift → over/short and the blind count; Controls → Settlement import for the MoMo statement; Fraud review for voids/refunds by that cashier.

### Lost or stolen till / phone
- Settings → Devices → revoke the device (rejected on the very next request). Queued offline sales on that device are lost unless it is recovered; its sales already uploaded are safe.
- Reset the PINs of cashiers who used it.

### Data breach (personal data exposed)
- Contain as above, rotate secrets (`SECURITY_HARDENING.md` → Key rotation), and preserve logs.
- Ghana Data Protection Act, 2012 (Act 843): assess what personal data was affected and notify the Data Protection Commission and the affected people as the Act requires. Take legal advice.

## After the incident

- Write the timeline, root cause, what worked, what did not, and the follow-up tasks with owners.
- Add a check to `TEST_CHECKLIST.md` or a reconciliation rule so the same problem is caught earlier next time.
