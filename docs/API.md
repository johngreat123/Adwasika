# API reference

Generated from `pos_app/routes.php` by `tools/route_table.php` — do not edit by hand.

Base URL: `/api`. Every response uses the envelope `{success, data, message, errors, meta}`.
Auth modes: **tenant** (pos_at / pos_ak), **public**, **optional**, **device** (pos_dv till credential), **admin** (pos_sa), **refresh** (refresh token in body).
Flags: **pos** = allowed for PIN (till) grants, **api** = allowed for API keys (GET), **proof** = X-Device-Proof required, **step-up** = re-auth within 5 min, **tx=false** = not wrapped in the idempotency transaction, **sub** = exempt/readonly when the subscription lapsed.

Total routes: **314**

## /v1/admin/audit-logs

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/admin/audit-logs` | AdminStatusController@auditLogs | — | — | admin | — |  |

## /v1/admin/auth

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| POST | `/v1/admin/auth/login` | AdminAuthController@login | — | — | public | none | rate=login_per_ip |
| POST | `/v1/admin/auth/mfa` | AdminAuthController@mfa | — | — | public | none | rate=login_per_ip |
| POST | `/v1/admin/auth/signout` | AdminAuthController@signout | — | — | admin | none |  |
| POST | `/v1/admin/auth/step-up` | AdminAuthController@stepUp | — | — | admin | none | proof |
| GET | `/v1/admin/auth/me` | AdminAuthController@me | — | — | admin | — |  |

## /v1/admin/dashboard

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/admin/dashboard` | AdminDashboardController@index | — | — | admin | — |  |

## /v1/admin/grants

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| POST | `/v1/admin/grants/revoke-all` | AdminStatusController@revokeAllGrants | — | — | admin | optional | proof, step-up |

## /v1/admin/jobs

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/admin/jobs` | AdminStatusController@jobs | — | — | admin | — |  |

## /v1/admin/maintenance

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| POST | `/v1/admin/maintenance` | AdminStatusController@maintenance | — | — | admin | optional | proof, step-up |

## /v1/admin/outbox

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/admin/outbox` | AdminStatusController@outbox | — | — | admin | — |  |
| POST | `/v1/admin/outbox/{id}/retry` | AdminStatusController@retryOutbox | — | — | admin | optional | proof |

## /v1/admin/payments

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/admin/payments` | AdminPaymentsController@index | — | — | admin | — |  |
| POST | `/v1/admin/payments/{id}/reverify` | AdminPaymentsController@reverify | — | — | admin | optional | proof, tx=false |

## /v1/admin/plans

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/admin/plans` | AdminPlansController@index | — | — | admin | — |  |
| POST | `/v1/admin/plans` | AdminPlansController@store | — | — | admin | optional | proof, step-up |
| PATCH | `/v1/admin/plans/{id}` | AdminPlansController@update | — | — | admin | optional | proof, step-up |
| DELETE | `/v1/admin/plans/{id}` | AdminPlansController@destroy | — | — | admin | optional | proof, step-up |

## /v1/admin/reconciliation

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/admin/reconciliation` | AdminStatusController@reconciliation | — | — | admin | — |  |

## /v1/admin/revenue

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/admin/revenue` | AdminDashboardController@revenue | — | — | admin | — |  |

## /v1/admin/security-events

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/admin/security-events` | AdminStatusController@securityEvents | — | — | admin | — |  |

## /v1/admin/shops

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/admin/shops` | AdminShopsController@index | — | — | admin | — |  |
| POST | `/v1/admin/shops` | AdminShopsController@store | — | — | admin | required | proof, step-up |
| GET | `/v1/admin/shops/{id}` | AdminShopsController@show | — | — | admin | — |  |
| POST | `/v1/admin/shops/{id}/approve` | AdminShopsController@approve | — | — | admin | optional | proof |
| POST | `/v1/admin/shops/{id}/suspend` | AdminShopsController@suspend | — | — | admin | optional | proof, step-up |
| POST | `/v1/admin/shops/{id}/reactivate` | AdminShopsController@reactivate | — | — | admin | optional | proof, step-up |
| POST | `/v1/admin/shops/{id}/extend` | AdminShopsController@extend | — | — | admin | required | proof, step-up |
| POST | `/v1/admin/shops/{id}/change-plan` | AdminShopsController@changePlan | — | — | admin | optional | proof, step-up |
| POST | `/v1/admin/shops/{id}/impersonate` | AdminImpersonationController@start | — | — | admin | optional | proof, step-up |
| POST | `/v1/admin/shops/{id}/revoke-grants` | AdminShopsController@revokeGrants | — | — | admin | optional | proof, step-up |

## /v1/admin/status

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/admin/status` | AdminStatusController@index | — | — | admin | — |  |

## /v1/api-keys

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/api-keys` | ApiKeyController@index | `apikey.manage` | — | tenant | — | feature=api_access |
| POST | `/v1/api-keys` | ApiKeyController@store | `apikey.manage` | — | tenant | optional | proof, step-up, feature=api_access |
| DELETE | `/v1/api-keys/{id}` | ApiKeyController@destroy | `apikey.manage` | — | tenant | optional | proof |

## /v1/audit-logs

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/audit-logs` | AuditLogController@index | `auditlog.view` | — | tenant | — |  |
| GET | `/v1/audit-logs/verify` | AuditLogController@verify | `auditlog.view` | — | tenant | — |  |
| GET | `/v1/audit-logs/export` | AuditLogController@export | `auditlog.view` | — | tenant | — | step-up, sub=readonly, feature=audit_log_export |

## /v1/auth

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| POST | `/v1/auth/login` | AuthController@login | — | — | public | none | rate=login_per_ip |
| POST | `/v1/auth/mfa` | AuthController@mfa | — | — | public | none | rate=login_per_ip |
| POST | `/v1/auth/pin` | AuthController@pin | — | — | device | none | sub=exempt |
| POST | `/v1/auth/pin/reset-request` | PinResetController@request | — | — | device | none | sub=exempt |
| GET | `/v1/auth/pin/reset-status` | PinResetController@status | — | — | device | — | sub=exempt |
| POST | `/v1/auth/pin/reset-complete` | PinResetController@complete | — | — | device | none | sub=exempt |
| POST | `/v1/auth/refresh` | AuthController@refresh | — | — | refresh | none |  |
| POST | `/v1/auth/signout` | AuthController@signout | — | — | tenant | none | pos, sub=exempt |
| POST | `/v1/auth/signout-all` | AuthController@signoutAll | — | — | tenant | none | proof, sub=exempt |
| POST | `/v1/auth/step-up` | AuthController@stepUp | — | — | tenant | none | proof, sub=exempt |
| POST | `/v1/auth/override` | AuthController@override | `pos.sell` | — | tenant | none | pos, proof |
| GET | `/v1/auth/grants` | AuthController@grants | — | — | tenant | — | sub=exempt |
| DELETE | `/v1/auth/grants/{id}` | AuthController@revokeGrant | — | — | tenant | optional | proof, sub=exempt |
| POST | `/v1/auth/password/forgot` | AuthController@forgot | — | — | public | none | rate=password_forgot |
| POST | `/v1/auth/password/reset` | AuthController@reset | — | — | public | none | rate=password_forgot |
| POST | `/v1/auth/password/change` | AuthController@changePassword | — | — | tenant | none | proof, sub=exempt |
| POST | `/v1/auth/invite/accept` | AuthController@acceptInvite | — | — | public | optional | rate=login_per_ip |
| GET | `/v1/auth/me` | AuthController@me | — | — | tenant | — | pos, sub=exempt |
| POST | `/v1/auth/pin/set` | AuthController@setPin | — | — | tenant | optional | proof, step-up, sub=exempt |
| POST | `/v1/auth/mfa/setup` | AuthController@mfaSetup | — | — | tenant | optional | proof, step-up, sub=exempt |
| POST | `/v1/auth/mfa/confirm` | AuthController@mfaConfirm | — | — | tenant | optional | proof, sub=exempt |
| POST | `/v1/auth/mfa/disable` | AuthController@mfaDisable | — | — | tenant | optional | proof, step-up, sub=exempt |
| POST | `/v1/auth/mfa/backup-codes` | AuthController@mfaBackupCodes | — | — | tenant | optional | proof, step-up, sub=exempt |

## /v1/billing

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/billing` | BillingController@index | `billing.manage` | — | tenant | — | sub=exempt |
| GET | `/v1/billing/payments` | BillingController@payments | `billing.manage` | — | tenant | — | sub=exempt |
| POST | `/v1/billing/checkout` | BillingController@checkout | `billing.manage` | — | tenant | required | proof, tx=false, sub=exempt |
| POST | `/v1/billing/payments/{reference}/verify` | BillingController@verify | `billing.manage` | — | tenant | optional | proof, tx=false, sub=exempt |
| POST | `/v1/billing/cancel` | BillingController@cancel | `billing.manage` | — | tenant | optional | proof, step-up, sub=exempt |

## /v1/branches

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/branches` | BranchController@index | `location.view \| dashboard.view` | — | tenant | — |  |
| GET | `/v1/branches/{id}` | BranchController@show | `location.view` | — | tenant | — |  |
| POST | `/v1/branches` | BranchController@store | `location.manage` | — | tenant | optional | proof, limit=branches |
| PATCH | `/v1/branches/{id}` | BranchController@update | `location.manage` | — | tenant | optional | proof |

## /v1/catalog

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/catalog` | CatalogController@delta | `pos.sell \| product.view` | — | tenant | — | pos, etag |

## /v1/catalog-setup

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/catalog-setup` | CatalogSetupController@show | `product.view \| settings.view` | — | tenant | — |  |
| POST | `/v1/catalog-setup/business-type` | CatalogSetupController@applyType | `settings.manage` | — | tenant | optional | proof |

## /v1/categories

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/categories` | CategoryController@index | `product.view \| pos.sell` | — | tenant | — | pos, api |
| POST | `/v1/categories` | CategoryController@store | `category.manage` | — | tenant | optional |  |
| PATCH | `/v1/categories/{id}` | CategoryController@update | `category.manage` | — | tenant | optional |  |
| DELETE | `/v1/categories/{id}` | CategoryController@destroy | `category.manage` | — | tenant | optional | proof |

## /v1/client-errors

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| POST | `/v1/client-errors` | ClientErrorController@store | — | — | optional | none | pos, sub=exempt, rate=client_errors_ip |

## /v1/customers

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/customers` | CustomerController@index | `customer.view` | — | tenant | — | pos, api |
| GET | `/v1/customers/lookup` | CustomerController@lookup | `customer.view` | — | tenant | — | pos |
| POST | `/v1/customers` | CustomerController@store | `customer.manage` | — | tenant | optional | pos |
| GET | `/v1/customers/{id}` | CustomerController@show | `customer.view` | — | tenant | — | pos |
| PATCH | `/v1/customers/{id}` | CustomerController@update | `customer.manage` | — | tenant | optional | pos |
| DELETE | `/v1/customers/{id}` | CustomerController@destroy | `customer.manage` | — | tenant | optional | proof |
| GET | `/v1/customers/{id}/sales` | CustomerController@sales | `customer.view` | — | tenant | — |  |
| GET | `/v1/customers/{id}/debts` | DebtController@customerDebts | `debt.view` | — | tenant | — | pos |
| POST | `/v1/customers/{id}/debt-payments` | DebtController@pay | `debt.collect` | body:location_id | tenant | required | pos, proof |
| POST | `/v1/customers/{id}/debt-write-off` | DebtController@writeOff | `debt.write_off` | — | tenant | required | proof, step-up |
| GET | `/v1/customers/{id}/loyalty` | LoyaltyController@history | `customer.view` | — | tenant | — | pos |
| POST | `/v1/customers/{id}/loyalty/adjust` | LoyaltyController@adjust | `loyalty.manage` | — | tenant | required | proof |

## /v1/dashboard

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/dashboard` | DashboardController@index | `dashboard.view` | query:location_id | tenant | — |  |
| GET | `/v1/dashboard/branches` | DashboardController@branches | `dashboard.view` | — | tenant | — |  |
| GET | `/v1/dashboard/warehouses` | DashboardController@warehouses | `dashboard.view` | — | tenant | — |  |

## /v1/day-closures

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/day-closures` | DayCloseController@index | `day.close \| recon.view` | query:location_id | tenant | — |  |
| POST | `/v1/day-closures/check` | DayCloseController@check | `day.close` | body:location_id | tenant | none |  |
| POST | `/v1/day-closures/close` | DayCloseController@close | `day.close` | body:location_id | tenant | optional | proof |
| POST | `/v1/day-closures/{id}/reopen` | DayCloseController@reopen | `period.lock` | — | tenant | optional | proof, step-up |

## /v1/debt-payments

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/debt-payments` | DebtController@payments | `debt.view` | — | tenant | — |  |

## /v1/debts

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/debts` | DebtController@index | `debt.view` | — | tenant | — |  |
| GET | `/v1/debts/ageing` | DebtController@ageing | `debt.view \| report.financial` | — | tenant | — |  |

## /v1/devices

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/devices` | DeviceController@index | `device.manage` | — | tenant | — |  |
| POST | `/v1/devices/register` | DeviceController@register | `device.manage` | body:location_id | tenant | optional | proof, step-up |
| PATCH | `/v1/devices/{id}` | DeviceController@update | `device.manage` | body:location_id | tenant | optional | proof |
| POST | `/v1/devices/{id}/revoke` | DeviceController@revoke | `device.manage` | — | tenant | optional | proof, step-up |
| GET | `/v1/devices/current` | DeviceController@current | — | — | device | — | sub=exempt |
| POST | `/v1/devices/heartbeat` | DeviceController@heartbeat | — | — | device | none | sub=exempt |
| GET | `/v1/devices/pin-verifiers` | DeviceController@pinVerifiers | — | — | device | — | feature=offline_pos |
| POST | `/v1/devices/pin-verifiers/wiped` | DeviceController@pinVerifiersWiped | — | — | device | none |  |

## /v1/downloads

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/downloads/{token}` | ExportController@download | — | — | public | — | rate=public_receipt_ip |

## /v1/events

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| POST | `/v1/events/ticket` | EventStreamController@ticket | — | — | tenant | none | pos, proof, sub=exempt |
| GET | `/v1/events/stream` | EventStreamController@stream | — | — | public | — |  |

## /v1/expense-categories

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/expense-categories` | ExpenseController@categories | `expense.view \| expense.create` | — | tenant | — |  |
| POST | `/v1/expense-categories` | ExpenseController@storeCategory | `expense.approve \| settings.manage` | — | tenant | optional |  |
| PATCH | `/v1/expense-categories/{id}` | ExpenseController@updateCategory | `expense.approve \| settings.manage` | — | tenant | optional |  |
| DELETE | `/v1/expense-categories/{id}` | ExpenseController@destroyCategory | `expense.approve \| settings.manage` | — | tenant | optional | proof |

## /v1/expenses

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/expenses` | ExpenseController@index | `expense.view` | query:location_id | tenant | — |  |
| POST | `/v1/expenses` | ExpenseController@store | `expense.create` | body:location_id | tenant | required | proof, period=body:expense_date |
| GET | `/v1/expenses/{id}` | ExpenseController@show | `expense.view` | service | tenant | — |  |
| POST | `/v1/expenses/{id}/receipt` | ExpenseController@uploadReceipt | `expense.create` | service | tenant | optional |  |
| GET | `/v1/expenses/{id}/receipt` | ExpenseController@receipt | `expense.view` | service | tenant | — |  |
| POST | `/v1/expenses/{id}/approve` | ExpenseController@approve | `expense.approve` | service | tenant | optional | proof |
| POST | `/v1/expenses/{id}/reject` | ExpenseController@reject | `expense.approve` | service | tenant | optional | proof |
| POST | `/v1/expenses/{id}/void` | ExpenseController@void | `expense.approve` | service | tenant | optional | proof, step-up |

## /v1/exports

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/exports` | ExportController@index | `data.export` | — | tenant | — | sub=readonly |
| POST | `/v1/exports` | ExportController@store | `data.export` | — | tenant | required | proof, step-up, sub=exempt |

## /v1/fraud-alerts

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/fraud-alerts` | FraudController@index | `fraud.view` | query:location_id | tenant | — |  |
| POST | `/v1/fraud-alerts/{id}/review` | FraudController@review | `fraud.view` | — | tenant | optional | proof |

## /v1/goods-receipts

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/goods-receipts` | GoodsReceiptController@index | `po.view \| po.receive` | query:location_id | tenant | — |  |
| POST | `/v1/goods-receipts` | GoodsReceiptController@store | `po.receive` | body:location_id | tenant | required | proof |
| GET | `/v1/goods-receipts/{id}` | GoodsReceiptController@show | `po.view \| po.receive` | service | tenant | — |  |

## /v1/health

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/health` | HealthController@show | — | — | public | — | rate=public_receipt_ip |

## /v1/held-sales

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/held-sales` | HeldSaleController@index | `pos.hold` | query:location_id | tenant | — | pos |
| POST | `/v1/held-sales` | HeldSaleController@store | `pos.hold` | body:location_id | tenant | optional | pos, proof |
| POST | `/v1/held-sales/{id}/resume` | HeldSaleController@resume | `pos.hold` | service | tenant | optional | pos, proof |
| DELETE | `/v1/held-sales/{id}` | HeldSaleController@discard | `pos.hold` | service | tenant | optional | pos, proof |

## /v1/inventory-audits

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/inventory-audits` | InventoryAuditController@index | `audit.view` | query:location_id | tenant | — |  |
| POST | `/v1/inventory-audits` | InventoryAuditController@store | `audit.create` | body:location_id | tenant | optional | proof |
| GET | `/v1/inventory-audits/{id}` | InventoryAuditController@show | `audit.view \| audit.count` | service | tenant | — |  |
| POST | `/v1/inventory-audits/{id}/start` | InventoryAuditController@start | `audit.create` | service | tenant | optional | proof |
| PUT | `/v1/inventory-audits/{id}/counts` | InventoryAuditController@counts | `audit.count` | service | tenant | optional | proof |
| POST | `/v1/inventory-audits/{id}/submit` | InventoryAuditController@submit | `audit.count` | service | tenant | optional | proof |
| POST | `/v1/inventory-audits/{id}/approve` | InventoryAuditController@approve | `audit.approve` | service | tenant | required | proof |
| POST | `/v1/inventory-audits/{id}/reject` | InventoryAuditController@reject | `audit.approve` | service | tenant | optional | proof |
| POST | `/v1/inventory-audits/{id}/cancel` | InventoryAuditController@cancel | `audit.create` | service | tenant | optional | proof |

## /v1/invitations

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/invitations` | UserController@invitations | `user.view` | — | tenant | — |  |
| POST | `/v1/invitations/{id}/resend` | UserController@resendInvitation | `user.manage` | — | tenant | optional | rate=invite_per_shop |
| DELETE | `/v1/invitations/{id}` | UserController@revokeInvitation | `user.manage` | — | tenant | optional | proof |

## /v1/labels

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| POST | `/v1/labels` | BarcodeController@labels | `barcode.print` | — | tenant | none |  |

## /v1/locations

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/locations` | LocationController@index | `location.view \| stock.view \| pos.sell` | — | tenant | — | pos, api |
| GET | `/v1/locations/{id}` | LocationController@show | `location.view \| stock.view` | param:id | tenant | — |  |
| POST | `/v1/locations/{id}/deactivate` | LocationController@deactivate | `location.manage` | param:id | tenant | optional | proof, step-up |
| POST | `/v1/locations/{id}/activate` | LocationController@activate | `location.manage` | param:id | tenant | optional | proof |

## /v1/me

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/me/capabilities` | MeController@capabilities | — | — | tenant | — | pos, sub=exempt |

## /v1/notifications

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/notifications` | NotificationController@index | `notification.view` | — | tenant | — | pos, sub=exempt |
| GET | `/v1/notifications/unread-count` | NotificationController@unreadCount | `notification.view` | — | tenant | — | pos, sub=exempt |
| POST | `/v1/notifications/{id}/read` | NotificationController@markRead | `notification.view` | — | tenant | none | pos, sub=exempt |
| POST | `/v1/notifications/read-all` | NotificationController@markAllRead | `notification.view` | — | tenant | none | pos, sub=exempt |

## /v1/period-locks

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/period-locks` | PeriodLockController@index | `period.lock \| report.financial` | — | tenant | — |  |
| POST | `/v1/period-locks` | PeriodLockController@lock | `period.lock` | — | tenant | optional | proof |
| POST | `/v1/period-locks/{period}/unlock` | PeriodLockController@unlock | `period.lock` | — | tenant | optional | proof, step-up |

## /v1/permissions

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/permissions` | RoleController@permissions | `user.view \| role.manage` | — | tenant | — |  |

## /v1/pin-resets

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/pin-resets` | PinResetController@index | `user.manage` | — | tenant | — |  |
| POST | `/v1/pin-resets/{id}/approve` | PinResetController@approve | `user.manage` | — | tenant | optional | proof |
| POST | `/v1/pin-resets/{id}/reject` | PinResetController@reject | `user.manage` | — | tenant | optional | proof |

## /v1/pos

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| POST | `/v1/pos/quote` | PosController@quote | `pos.sell` | body:location_id | tenant | none | pos |

## /v1/products

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/products` | ProductController@index | `product.view` | query:location_id | tenant | — | pos, api |
| GET | `/v1/products/lookup` | ProductController@lookup | `product.view \| pos.sell` | query:location_id | tenant | — | pos |
| GET | `/v1/products/{id}` | ProductController@show | `product.view` | — | tenant | — | pos, api |
| POST | `/v1/products` | ProductController@store | `product.create` | — | tenant | optional | proof |
| PATCH | `/v1/products/{id}` | ProductController@update | `product.edit \| price.edit` | — | tenant | optional | proof |
| DELETE | `/v1/products/{id}` | ProductController@destroy | `product.delete` | — | tenant | optional | proof |
| POST | `/v1/products/{id}/variants` | ProductController@variants | `product.create` | — | tenant | required | proof |
| POST | `/v1/products/{id}/image` | ProductController@uploadImage | `product.edit` | — | tenant | optional |  |
| DELETE | `/v1/products/{id}/image` | ProductController@deleteImage | `product.edit` | — | tenant | optional |  |
| POST | `/v1/products/{id}/barcode` | BarcodeController@change | `barcode.change` | — | tenant | optional | proof, step-up |
| GET | `/v1/products/{id}/barcode-history` | BarcodeController@history | `product.view` | — | tenant | — |  |
| GET | `/v1/products/{id}/price-history` | ProductController@priceHistory | `cost.view \| price.edit` | — | tenant | — |  |
| POST | `/v1/products/import` | ProductController@import | `product.import` | — | tenant | required | proof |

## /v1/public

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/public/shops/{slug}` | PublicController@shop | — | — | public | — | rate=public_receipt_ip |
| GET | `/v1/public/business-types` | CatalogSetupController@types | — | — | public | — |  |
| GET | `/v1/public/plans` | PublicController@plans | — | — | public | — |  |
| POST | `/v1/public/register` | RegistrationController@register | — | — | public | optional | rate=login_per_ip |
| GET | `/v1/public/receipts/{token}` | PublicReceiptController@show | — | — | public | — | rate=public_receipt_ip |
| GET | `/v1/public/verify/{shop}/{saleNo}` | PublicReceiptController@verify | — | — | public | — | rate=public_receipt_ip |
| GET | `/v1/public/invitations/{token}` | AuthController@invitePreview | — | — | public | — | rate=public_receipt_ip |
| GET | `/v1/public/mock-checkout/{reference}` | BillingController@mockCheckoutInfo | — | — | public | — | rate=public_receipt_ip |
| POST | `/v1/public/mock-checkout/{reference}` | BillingController@mockCheckoutPay | — | — | public | optional | tx=false, rate=public_receipt_ip |

## /v1/purchase-orders

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/purchase-orders` | PurchaseOrderController@index | `po.view` | query:location_id | tenant | — |  |
| POST | `/v1/purchase-orders` | PurchaseOrderController@store | `po.create` | body:location_id | tenant | optional | proof, feature=purchasing |
| GET | `/v1/purchase-orders/{id}` | PurchaseOrderController@show | `po.view` | service | tenant | — |  |
| PATCH | `/v1/purchase-orders/{id}` | PurchaseOrderController@update | `po.create` | service | tenant | optional | proof |
| POST | `/v1/purchase-orders/{id}/send` | PurchaseOrderController@send | `po.approve` | service | tenant | optional | proof |
| POST | `/v1/purchase-orders/{id}/cancel` | PurchaseOrderController@cancel | `po.approve` | service | tenant | optional | proof |
| POST | `/v1/purchase-orders/{id}/close` | PurchaseOrderController@close | `po.approve` | service | tenant | optional | proof |

## /v1/reconciliation

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/reconciliation/summary` | ReconciliationController@summary | `recon.view` | — | tenant | — | feature=reconciliation |
| GET | `/v1/reconciliation/runs` | ReconciliationController@runs | `recon.view` | — | tenant | — |  |
| POST | `/v1/reconciliation/run` | ReconciliationController@run | `recon.run` | — | tenant | optional | proof, tx=false |
| GET | `/v1/reconciliation/exceptions` | ReconciliationController@exceptions | `recon.view` | query:location_id | tenant | — |  |
| GET | `/v1/reconciliation/exceptions/{id}` | ReconciliationController@exception | `recon.view` | — | tenant | — |  |
| POST | `/v1/reconciliation/exceptions/{id}/status` | ReconciliationController@setStatus | `recon.resolve` | — | tenant | optional | proof |

## /v1/report-filters

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/report-filters` | ReportController@savedFilters | `report.sales \| report.stock \| report.financial` | — | tenant | — |  |
| POST | `/v1/report-filters` | ReportController@saveFilter | `report.sales \| report.stock \| report.financial` | — | tenant | optional |  |
| DELETE | `/v1/report-filters/{id}` | ReportController@deleteFilter | `report.sales \| report.stock \| report.financial` | — | tenant | optional |  |

## /v1/reports

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/reports` | ReportController@catalogue | `report.sales \| report.stock \| report.financial \| report.profit \| report.tax` | — | tenant | — | sub=readonly |
| GET | `/v1/reports/{key}` | ReportController@show | `report.sales \| report.stock \| report.financial \| report.profit \| report.tax` | query:location_id | tenant | — | api, sub=readonly |
| GET | `/v1/reports/{key}/export` | ReportController@export | `report.export` | query:location_id | tenant | — | sub=readonly |

## /v1/roles

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/roles` | RoleController@index | `user.view \| role.manage` | — | tenant | — |  |
| GET | `/v1/roles/{id}` | RoleController@show | `user.view \| role.manage` | — | tenant | — |  |
| POST | `/v1/roles` | RoleController@store | `role.manage` | — | tenant | optional | proof, step-up |
| PATCH | `/v1/roles/{id}` | RoleController@update | `role.manage` | — | tenant | optional | proof, step-up |
| DELETE | `/v1/roles/{id}` | RoleController@destroy | `role.manage` | — | tenant | optional | proof, step-up |
| PUT | `/v1/roles/{id}/permissions` | RoleController@setPermissions | `role.manage` | — | tenant | optional | proof, step-up |

## /v1/sales

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| POST | `/v1/sales` | SaleController@checkout | `pos.sell` | body:location_id | tenant | required | pos, proof |
| GET | `/v1/sales` | SaleController@index | `report.sales \| pos.sell` | query:location_id | tenant | — | pos, api |
| GET | `/v1/sales/lookup` | SaleController@lookup | `pos.sell \| pos.refund \| report.sales` | — | tenant | — | pos |
| GET | `/v1/sales/{id}` | SaleController@show | `report.sales \| pos.sell` | service | tenant | — | pos, api |
| GET | `/v1/sales/{id}/receipt` | SaleController@receipt | `report.sales \| pos.sell` | service | tenant | — | pos |
| POST | `/v1/sales/{id}/void` | SaleController@void | `pos.sell` | service | tenant | required | pos, proof |
| POST | `/v1/sales/{id}/refund` | SaleController@refund | `pos.sell` | service | tenant | required | pos, proof |
| POST | `/v1/sales/{id}/sms-receipt` | SaleController@smsReceipt | `pos.sell` | service | tenant | optional | pos, feature=sms |

## /v1/security-events

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/security-events` | AuditLogController@securityEvents | `grants.manage \| auditlog.view` | — | tenant | — |  |

## /v1/settings

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/settings` | SettingsController@index | `settings.view` | — | tenant | — | etag, sub=readonly |
| PATCH | `/v1/settings` | SettingsController@update | `settings.manage` | — | tenant | optional | proof |
| PUT | `/v1/settings/secrets/{key}` | SettingsController@setSecret | `settings.secrets` | — | tenant | optional | proof, step-up |

## /v1/settlements

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/settlements/statements` | SettlementController@index | `recon.view \| report.financial` | — | tenant | — |  |
| POST | `/v1/settlements/statements` | SettlementController@import | `recon.resolve` | — | tenant | required | proof |
| GET | `/v1/settlements/statements/{id}` | SettlementController@show | `recon.view \| report.financial` | — | tenant | — |  |
| POST | `/v1/settlements/lines/{id}/match` | SettlementController@match | `recon.resolve` | — | tenant | optional | proof |
| POST | `/v1/settlements/lines/{id}/ignore` | SettlementController@ignore | `recon.resolve` | — | tenant | optional | proof |

## /v1/shifts

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/shifts` | ShiftController@index | `shift.view_all \| shift.open` | query:location_id | tenant | — | pos |
| GET | `/v1/shifts/current` | ShiftController@current | `shift.open` | — | tenant | — | pos |
| GET | `/v1/shifts/{id}` | ShiftController@show | `shift.view_all \| shift.open` | service | tenant | — | pos |
| POST | `/v1/shifts/open` | ShiftController@open | `shift.open` | body:location_id | tenant | required | pos, proof |
| POST | `/v1/shifts/{id}/cash-movements` | ShiftController@cashMovement | `shift.open` | service | tenant | required | pos, proof |
| GET | `/v1/shifts/{id}/x-report` | ShiftController@xReport | `shift.open \| shift.view_all` | service | tenant | — | pos |
| POST | `/v1/shifts/{id}/close` | ShiftController@close | `shift.close` | service | tenant | required | pos, proof |
| POST | `/v1/shifts/{id}/signoff` | ShiftController@signoff | `shift.signoff` | service | tenant | optional | pos, proof |
| POST | `/v1/shifts/{id}/extend` | ShiftController@extend | `shift.open \| shift.view_all` | service | tenant | optional | pos, proof |
| POST | `/v1/shifts/{id}/time-up` | ShiftController@timeUp | `shift.open` | service | tenant | optional | pos, proof |

## /v1/shop

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| DELETE | `/v1/shop/grants` | GrantController@revokeShopGrants | `grants.manage` | — | tenant | optional | proof, step-up |
| GET | `/v1/shop` | SettingsController@shop | — | — | tenant | — | pos, sub=readonly |
| PATCH | `/v1/shop` | SettingsController@updateShop | `settings.manage` | — | tenant | optional | proof |
| POST | `/v1/shop/logo` | SettingsController@uploadLogo | `settings.manage` | — | tenant | optional |  |
| DELETE | `/v1/shop/logo` | SettingsController@deleteLogo | `settings.manage` | — | tenant | optional | proof |

## /v1/stock

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/stock` | StockController@index | `stock.view` | query:location_id | tenant | — | pos, api |
| GET | `/v1/stock/product/{id}` | StockController@byProduct | `stock.view` | — | tenant | — | pos |
| GET | `/v1/stock/movements` | StockController@movements | `stock.movements` | query:location_id | tenant | — |  |
| GET | `/v1/stock/low` | StockController@low | `stock.view` | query:location_id | tenant | — |  |
| PATCH | `/v1/stock/reorder-levels` | StockController@reorderLevels | `stock.adjust` | body:location_id | tenant | optional | proof |
| GET | `/v1/stock/adjustments` | AdjustmentController@index | `stock.view \| stock.adjust` | query:location_id | tenant | — |  |
| GET | `/v1/stock/adjustments/{id}` | AdjustmentController@show | `stock.view \| stock.adjust` | service | tenant | — |  |
| POST | `/v1/stock/adjustments` | AdjustmentController@store | `stock.adjust` | body:location_id | tenant | required | proof, period=body:business_date |
| POST | `/v1/stock/adjustments/{id}/approve` | AdjustmentController@approve | `stock.adjust_approve` | service | tenant | required | proof |
| POST | `/v1/stock/adjustments/{id}/reject` | AdjustmentController@reject | `stock.adjust_approve` | service | tenant | optional | proof |
| POST | `/v1/stock/adjustments/{id}/cancel` | AdjustmentController@cancel | `stock.adjust` | service | tenant | optional | proof |

## /v1/supplier-invoices

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/supplier-invoices` | SupplierInvoiceController@index | `supplier_invoice.manage \| supplier_payment.manage` | — | tenant | — |  |
| POST | `/v1/supplier-invoices` | SupplierInvoiceController@store | `supplier_invoice.manage` | — | tenant | required | proof, period=body:invoice_date |
| GET | `/v1/supplier-invoices/{id}` | SupplierInvoiceController@show | `supplier_invoice.manage \| supplier_payment.manage` | — | tenant | — |  |
| POST | `/v1/supplier-invoices/{id}/attachment` | SupplierInvoiceController@attach | `supplier_invoice.manage` | — | tenant | optional |  |
| GET | `/v1/supplier-invoices/{id}/attachment` | SupplierInvoiceController@attachment | `supplier_invoice.manage \| supplier_payment.manage` | — | tenant | — |  |
| POST | `/v1/supplier-invoices/{id}/rematch` | SupplierInvoiceController@rematch | `supplier_invoice.manage` | — | tenant | optional | proof |
| POST | `/v1/supplier-invoices/{id}/override-match` | SupplierInvoiceController@overrideMatch | `supplier_invoice.manage` | — | tenant | optional | proof, step-up |
| POST | `/v1/supplier-invoices/{id}/approve` | SupplierInvoiceController@approve | `supplier_payment.manage` | — | tenant | optional | proof |
| POST | `/v1/supplier-invoices/{id}/void` | SupplierInvoiceController@void | `supplier_invoice.manage` | — | tenant | optional | proof, step-up |

## /v1/supplier-payments

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/supplier-payments` | SupplierInvoiceController@payments | `supplier_payment.manage` | — | tenant | — |  |
| POST | `/v1/supplier-payments` | SupplierInvoiceController@pay | `supplier_payment.manage` | — | tenant | required | proof |

## /v1/suppliers

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/suppliers` | SupplierController@index | `supplier.view` | — | tenant | — | api |
| POST | `/v1/suppliers` | SupplierController@store | `supplier.manage` | — | tenant | optional |  |
| GET | `/v1/suppliers/{id}` | SupplierController@show | `supplier.view` | — | tenant | — |  |
| PATCH | `/v1/suppliers/{id}` | SupplierController@update | `supplier.manage` | — | tenant | optional |  |
| DELETE | `/v1/suppliers/{id}` | SupplierController@destroy | `supplier.manage` | — | tenant | optional | proof |

## /v1/sync

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| POST | `/v1/sync/sales` | SyncController@sales | `pos.sell` | — | tenant | required | pos, proof, feature=offline_pos |
| POST | `/v1/sync/manifest` | SyncController@manifest | `pos.sell` | — | tenant | none | pos, proof |

## /v1/tax-classes

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/tax-classes` | TaxController@classes | `settings.view \| product.view` | — | tenant | — | pos |
| POST | `/v1/tax-classes` | TaxController@storeClass | `settings.tax` | — | tenant | optional | proof |
| PATCH | `/v1/tax-classes/{id}` | TaxController@updateClass | `settings.tax` | — | tenant | optional | proof |

## /v1/tax-components

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/tax-components` | TaxController@components | `settings.view \| pos.sell` | — | tenant | — | pos |
| POST | `/v1/tax-components` | TaxController@storeComponent | `settings.tax` | — | tenant | optional | proof |
| PATCH | `/v1/tax-components/{id}` | TaxController@updateComponent | `settings.tax` | — | tenant | optional | proof |
| DELETE | `/v1/tax-components/{id}` | TaxController@destroyComponent | `settings.tax` | — | tenant | optional | proof |

## /v1/transfer-variances

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/transfer-variances` | TransferController@variances | `transfer.view \| transfer.variance_resolve` | query:location_id | tenant | — |  |
| POST | `/v1/transfer-variances/{id}/resolve` | TransferController@resolveVariance | `transfer.variance_resolve` | service | tenant | required | proof |

## /v1/transfers

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/transfers` | TransferController@index | `transfer.view \| transfer.request` | query:location_id | tenant | — |  |
| GET | `/v1/transfers/{id}` | TransferController@show | `transfer.view \| transfer.request` | service | tenant | — | pos |
| POST | `/v1/transfers` | TransferController@store | `transfer.request \| transfer.create_push` | service | tenant | required | proof, feature=transfers |
| PATCH | `/v1/transfers/{id}` | TransferController@update | `transfer.request \| transfer.create_push` | service | tenant | optional | proof |
| POST | `/v1/transfers/{id}/submit` | TransferController@submit | `transfer.request \| transfer.create_push` | service | tenant | required | proof |
| POST | `/v1/transfers/{id}/approve` | TransferController@approve | `transfer.approve` | service | tenant | required | proof |
| POST | `/v1/transfers/{id}/reject` | TransferController@reject | `transfer.approve` | service | tenant | optional | proof |
| POST | `/v1/transfers/{id}/dispatch` | TransferController@dispatch | `transfer.dispatch \| transfer.approve` | service | tenant | required | proof |
| POST | `/v1/transfers/{id}/receive` | TransferController@receive | `transfer.receive` | service | tenant | required | proof |
| POST | `/v1/transfers/{id}/cancel` | TransferController@cancel | `transfer.cancel \| transfer.request` | service | tenant | optional | proof |
| POST | `/v1/transfers/pos-fetch` | TransferController@posFetch | `pos.sell` | service | tenant | required | pos, proof |

## /v1/users

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/users/{id}/grants` | GrantController@userGrants | `grants.manage` | — | tenant | — |  |
| DELETE | `/v1/users/{id}/grants` | GrantController@revokeUserGrants | `grants.manage` | — | tenant | optional | proof |
| GET | `/v1/users` | UserController@index | `user.view` | — | tenant | — |  |
| GET | `/v1/users/{id}` | UserController@show | `user.view` | — | tenant | — |  |
| PATCH | `/v1/users/{id}` | UserController@update | `user.manage` | — | tenant | optional | proof |
| POST | `/v1/users` | UserController@store | `user.manage` | — | tenant | optional | proof, limit=users |
| POST | `/v1/users/invite` | UserController@invite | `user.manage` | — | tenant | optional | proof, limit=users, rate=invite_per_shop |
| POST | `/v1/users/{id}/suspend` | UserController@suspend | `user.manage` | — | tenant | optional | proof, step-up |
| POST | `/v1/users/{id}/activate` | UserController@activate | `user.manage` | — | tenant | optional | proof, limit=users |
| POST | `/v1/users/{id}/role` | UserController@changeRole | `role.manage` | — | tenant | optional | proof, step-up |
| POST | `/v1/users/{id}/transfer` | UserController@transfer | `user.transfer` | body:to_location_id | tenant | optional | proof |
| PUT | `/v1/users/{id}/locations` | UserController@setLocations | `user.manage` | — | tenant | optional | proof |
| POST | `/v1/users/{id}/reset-pin` | UserController@resetPin | `user.manage` | — | tenant | optional | proof, step-up |
| POST | `/v1/users/{id}/reset-mfa` | UserController@resetMfa | `user.manage` | — | tenant | optional | proof, step-up |
| GET | `/v1/users/{id}/transfer-history` | UserController@transferHistory | `user.view` | — | tenant | — |  |

## /v1/warehouses

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| GET | `/v1/warehouses` | WarehouseController@index | `location.view \| stock.view` | — | tenant | — |  |
| GET | `/v1/warehouses/{id}` | WarehouseController@show | `location.view \| stock.view` | param:id | tenant | — |  |
| POST | `/v1/warehouses` | WarehouseController@store | `location.manage` | — | tenant | optional | proof, feature=multi_warehouse, limit=warehouses |
| PATCH | `/v1/warehouses/{id}` | WarehouseController@update | `location.manage` | param:id | tenant | optional | proof |

## /v1/webhooks

| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |
|---|---|---|---|---|---|---|---|
| POST | `/v1/webhooks/payments/{provider}` | WebhookController@payment | — | — | public | none |  |
| POST | `/v1/webhooks/sms/{provider}` | WebhookController@smsDelivery | — | — | public | none |  |

