# Security hardening

How the system protects shop data, and the settings an operator must get right. Read with
`ADR.md` (design decisions) and `INCIDENT_RUNBOOK.md` (what to do when something goes wrong).

## Design summary

| Area | Control |
|---|---|
| Sessions | No PHP sessions, no cookies, no JWT. Opaque bearer access tokens (short-lived, memory only) + refresh tokens stored in IndexedDB next to a **non-extractable** device key. `tests/static_scan.php` enforces this. |
| Device binding | Every request carries `X-Device-Proof` (ECDSA P-256 over method, path, body hash, time, nonce). A token copied to another machine is useless; replayed proofs (`jti`) are rejected. |
| Refresh | Rotating refresh tokens with family tracking. Reuse outside a 10 s grace window revokes the whole family and grant. |
| MFA | TOTP. Mandatory for shop owners and Super Admins; backup codes; step-up (password or code, 5 min) for money and admin actions. |
| Tenant isolation | Every tenant query goes through `TenantRepository`, which refuses SQL without `shop_id = :shop_id`. IDs from other shops return 404, never 403. |
| Money | Server computes every total in integer pesewas. Client prices are ignored. Mutations need an `Idempotency-Key`; reusing a key with another body → 422. |
| Maker–checker | The creator of a transfer, adjustment, expense, supplier invoice or stocktake cannot approve it. Manager overrides use a single-use, 60 s, action-bound token. |
| Ledgers | Stock movements, payments and audit logs are append-only (DB triggers where the host allows). Audit log is a SHA-256 hash chain verified nightly. |
| Receipts | HMAC verify code over shop, number, total and time; public `/verify` and `/r/{token}` show nothing private. |
| Secrets at rest | Provider keys, MFA secrets and grace payloads encrypted with libsodium secretbox (versioned keys). Backups encrypted to an offline RSA key. |
| Browser | Strict CSP (`script-src 'self'`, no inline script/style), HSTS, `X-Frame-Options: DENY`, camera/USB only under `/pos`. |
| Rate limits | Per IP and per account for login, PIN, step-up, public receipt lookups; stored in `rate_limits`. |

## Operator checklist (production)

- [ ] `app.env = production`, `app.debug = false` (the app refuses to boot otherwise).
- [ ] All `CHANGE_ME` values replaced; each crypto key generated separately; copies in a password manager.
- [ ] `config.php` is `600`, outside `public_html`; `pos_app/` is not web-reachable (test: `https://DOMAIN/pos_app/config/config.php` → 404).
- [ ] HTTPS forced; HSTS header present (`curl -I https://DOMAIN`).
- [ ] `payments.mock.enabled = false` when live gateways are configured; webhook secrets set.
- [ ] Seed accounts changed or suspended; Super Admin e-mail is a real mailbox you control; MFA on.
- [ ] Super Admin accounts: one per person, no shared logins.
- [ ] `cors.allowed_origins` contains only your domain.
- [ ] `trust_proxy_headers = false` unless you are behind Cloudflare with `trusted_proxies` set (otherwise IP rate limits can be bypassed).
- [ ] `backup-recipient.crt` on the server, private key offline; off-site copy configured.
- [ ] cPanel account: strong password + cPanel 2FA; FTP accounts removed when not in use (use SFTP / File Manager).
- [ ] phpMyAdmin is not left logged in; remote MySQL disabled unless needed.
- [ ] Uptime monitor and cron e-mail go to someone who reads them.
- [ ] Review Super Admin → Security events weekly; review Audit log → Verify chain monthly.

## Shop owner checklist

- [ ] Each staff member has their own account; nobody shares the owner login.
- [ ] Cashier role has only `pos.sell` (+ shift); discounts and refunds need a manager.
- [ ] Set "Lock idle till after" (Settings → Shop → Options), e.g. 5 minutes.
- [ ] Remove staff the day they leave (Users → deactivate) and revoke their devices.
- [ ] Close the day every evening (Controls → Day close) and lock finished months.
- [ ] Review Controls → Fraud review and reconciliation exceptions daily.

## Key rotation

1. Add a new key id in `config.php` (`k2`, `r2`), set `secretbox_current` / `receipt_hmac_current` to it.
2. Keep the old ids — existing records name the key that sealed them.
3. Re-encrypt settings by re-saving provider keys in each shop's settings (optional).
4. Remove an old key only when no record references it.

## Reporting a vulnerability

Send details to the platform operator's security mailbox. Do not test against other shops' data.
