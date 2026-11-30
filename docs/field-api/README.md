# Field Operations API (`/api/field/v1`)

This module is the API that the Howlader Field Operations backend (field-api) uses to read customers and post field collections. It was built against a copy of the real data first and tested there. It is **off by default**: every route answers 404 until `FIELD_API_ENABLED=true`.

The full contract is `erp-integration-spec.md` in the field-api repository (docs/). The field-by-field mapping is `erp-mapping.md` in the same folder.

## What it adds

Everything is a new file, except for one line in `bootstrap/providers.php` and the new block in `.env.example`. No existing route, table, model or service is changed. The only new table is `field_payment_requests`.

| File | Purpose |
|---|---|
| `config/field_api.php` | On/off switch, token hashes, integration user, back-date window, rate limit |
| `app/Providers/FieldApiServiceProvider.php` | Registers the routes under `/api/field/v1` and the rate limiter |
| `app/Http/Middleware/AuthenticateFieldApiToken.php` | Checks the bearer token against a SHA-256 hash and logs in the integration user. Answers 404 while the API is off |
| `routes/field-api.php` | The 9 endpoints |
| `app/Http/Controllers/Api/Field/FieldDirectoryController.php` | `/health`, `/branches`, `/employees`, `/payment-methods` |
| `app/Http/Controllers/Api/Field/FieldCustomerController.php` | `/customers` (paged delta sync), `/customers/{id}`, `/customers/{id}/payments` |
| `app/Http/Controllers/Api/Field/FieldPaymentController.php` | `POST /payments`, `GET /payments/by-idempotency-key/{key}` |
| `app/Services/FieldApi/FieldCustomerPresenter.php` | Builds the customer, invoice, plan and payment JSON. Never returns NID numbers or images |
| `app/Services/FieldApi/FieldPaymentIntake.php` | Checks a field collection in the ERP's own order, then records it through the existing `PaymentService::recordAndAllocate` |
| `app/Services/FieldApi/FieldApiError.php` | Error codes (spec §6) |
| `app/Models/FieldPaymentRequest.php` | Idempotency record for each field collection |
| `database/migrations/2026_11_20_000001_create_field_payment_requests_table.php` | Creates `field_payment_requests` |
| `app/Console/Commands/FieldApiSetupCommand.php` | `php artisan field-api:setup`: creates the integration role and user (not an admin, `payment.create` only) and prints a new token once |
| `tests/Feature/FieldApi/FieldApiTest.php` | 6 feature tests |

A field collection becomes a normal ERP payment, made by the integration user, with the staff member's ERP employee as the collector. The office sees it like any other payment and can remove it the usual way; field-api then shows it as removed.

## Turn it on (production)

1. Back up the database.
2. Deploy this code as usual.
3. Run `php artisan migrate`. This creates only `field_payment_requests`.
4. Run `php artisan field-api:setup`. Add `--allow-same-day` only if the owner decides that one installment invoice may take two payments on the same day (OD-27; the default is no, and field-api then shows the second one to the office as a conflict).
5. Put the three printed lines (`FIELD_API_USER_ID`, `FIELD_API_TOKEN_SHA256`, `FIELD_API_ENABLED=true`) into `.env`. Keep the printed token: it goes to field-api as `ERP_API_TOKEN` and is never stored in the ERP.
6. Run `php artisan config:cache && php artisan route:cache`.
7. Check `curl -H "Authorization: Bearer <token>" https://<erp-host>/api/field/v1/health`. It should answer `{"status":"ok", ...}`.

The API must be reached over HTTPS. If the ERP sits behind a firewall, allow field-api's server address.

## `.env` names

```dotenv
FIELD_WEBHOOK_ENABLED=false
FIELD_WEBHOOK_URL=
FIELD_WEBHOOK_SECRET=
FIELD_WEBHOOK_COALESCE_SECONDS=10
FIELD_API_ENABLED=false
FIELD_API_USER_ID=
FIELD_API_TOKEN_SHA256=
FIELD_API_TOKEN_NEXT_SHA256=
FIELD_API_MAX_BACKDATE_DAYS=
FIELD_API_RATE_PER_MINUTE=300
```

`FIELD_API_MAX_BACKDATE_DAYS` empty means a collection of any past date is accepted (owner decision OD-28, as the office can with the back-date permission); a number limits it to that many days back. A date in the future is always refused.

`FIELD_API_TOKEN_NEXT_SHA256` lets a new token work alongside the old one while field-api is switched over (run `field-api:setup` again to get a new token).

## Switch off

Set `FIELD_API_ENABLED=false` and run `php artisan config:cache`. Every route then answers 404. The table can stay.

## Change webhooks (ERP → field-api, within seconds)

Added 2026-11-30. Off by default (`FIELD_WEBHOOK_ENABLED=false`): then nothing is recorded or sent and the ERP behaves exactly as before. When on, the ERP tells field-api *which* record changed a moment after the change is saved; field-api then reads the current data through the endpoints above. The delta sync stays as the safety net.

**What is sent.** `POST FIELD_WEBHOOK_URL` with a JSON body of ids only (no names, phones or amounts):

```json
{"id":"01a22cc5-79cb-7335-b3d2-db94fadd8ca4","type":"payment.created","occurredAt":"2026-11-30T05:00:00.000Z",
 "customerId":12,"salesInvoiceId":340,"paymentId":5521,"branchId":3}
```

`customerId`, `salesInvoiceId`, `paymentId`, `employeeId` and `branchId` appear only when known. Headers:

| Header | Value |
|---|---|
| `X-Field-Event-Id` | the event `id` (a UUID; use it to ignore repeats) |
| `X-Field-Timestamp` | unix seconds when this attempt was sent |
| `X-Field-Signature` | `sha256=` + hex HMAC-SHA256 with key `FIELD_WEBHOOK_SECRET` over `timestamp + "." + rawBody` |

field-api's receiver is `<field-api base>/api/v1/erp/webhook`; it holds the same secret as `ERP_WEBHOOK_SECRET`. It checks the signature against the raw body and refuses timestamps more than 300 s off (401), answers 404 while its secret is not set, and 200 `{received, eventId, status}` when accepted. Any 2xx counts as delivered; anything else (401, 404 "receiver not ready", 5xx) or no answer within 5 s is retried with the back-off below, never treated as final.

`customerId` is always present on customer, invoice, payment and schedule events when the record has a customer; for invoice and payment events it is the invoice's customer (a payment with no invoice uses its own customer).

| `type` | When |
|---|---|
| `customer.created`, `customer.updated` | a customer is added, or its name, phones, address, location, branch, status etc. change (a change of only the outstanding balance is not sent; the payment/invoice events cover it) |
| `sales_invoice.posted` | an invoice leaves draft (or is created posted). Drafts are never sent |
| `sales_invoice.updated` | any other change to a posted invoice (paid amount, due date, sale type, branch, revision, restore …) |
| `sales_invoice.cancelled` | status becomes cancelled, or the invoice is deleted |
| `sales_invoice.returned` | status becomes returned, a return order is approved, or a return is rolled back |
| `payment.created` | an inbound payment is recorded, from any source (office, field app, import) |
| `payment.updated` | an inbound payment's method, amount or notes change |
| `payment.deleted` | an inbound payment is removed (office "remove payment", invoice permanently deleted) |
| `payment.reallocated` | an existing payment's allocation to an invoice is added, changed or removed while the payment stays |
| `installment_schedule.changed` | schedule lines are added, removed, rescheduled or re-amounted (not when a payment only fills them) |
| `installment_schedule.written_off` | a debt write-off on the invoice is made or reversed |
| `employee.created`, `employee.updated` | an employee is added or changed |

Outbound payments (refunds) are not sent.

**How it works.** Model observers (`app/Observers/FieldApi/FieldWebhookObserver.php`, registered by `FieldApiServiceProvider`) write a row to the outbox table `field_webhook_events` only after the database transaction commits; a rolled-back change records nothing. Repeated changes to the same record (same type and main id) within `FIELD_WEBHOOK_COALESCE_SECONDS` (default 10) become one event as long as it has not been tried yet. Right after the response has gone to the user, the ERP tries to send the new events once (at most one 5 s timeout per request: it stops at the first failure). The rest is sent by `php artisan field-webhook:dispatch`, which the scheduler runs every minute, with back-off after a failed attempt of 1 min, 5 min, 15 min, then every hour, until the event is 24 h old. Sent events (and given-up ones) are deleted after 7 days.

Nothing here can break an ERP request: the observers only read, every step catches its own errors (they go to the log as `field-webhook: …`), and sending happens after commit and after the response.

Changes made with bulk SQL updates (some repair/maintenance commands, e.g. `customers:assign-branch-from-last-invoice`, `customers:recalculate-outstanding`) do not fire model events and are not sent; the delta sync (`/customers?updated_since=`) still picks them up.

**Catching up: `GET /api/field/v1/changes`** (same bearer token as the other endpoints). Lists the kept events oldest first, sent or not, each with the same body as the webhook.

| Query | Meaning |
|---|---|
| `since` | an event `id` (events after it), or a time: ISO 8601 (e.g. an event's `occurredAt`) or unix seconds. Empty = from the oldest kept event |
| `limit` | 1–500, default 200 |

Answer: `{"data":[…events…],"meta":{"next":"<last id>"|null,"has_more":false}}`. Pass `meta.next` as the next `since`; it is null when the page is empty (keep the cursor you have). Answers 404 while `FIELD_WEBHOOK_ENABLED` is off. An event id that is no longer kept answers 410 `CURSOR_EXPIRED`: catch up with a time or the delta sync.

**Files.** `config/field_api.php` (`webhook` block), `app/Models/FieldWebhookEvent.php`, `app/Services/FieldApi/FieldWebhookRecorder.php`, `app/Services/FieldApi/FieldWebhookSender.php`, `app/Observers/FieldApi/FieldWebhookObserver.php`, `app/Console/Commands/FieldWebhookDispatchCommand.php`, `app/Http/Controllers/Api/Field/FieldChangesController.php`, `database/migrations/2026_11_30_000001_create_field_webhook_events_table.php` (creates only `field_webhook_events`), `tests/Feature/FieldApi/FieldWebhookTest.php`. Existing files get only additions: the observer registration in `FieldApiServiceProvider`, the `/changes` route, the schedule line in `routes/console.php`, and one recorder call in `SalesInvoiceController::forceDelete` (payments removed there with a bulk delete).

**Turn it on (production).**

1. Back up the database, deploy, run `php artisan migrate` (creates only `field_webhook_events`).
2. Make sure the server cron runs the Laravel scheduler every minute: `* * * * * cd /path/to/erp && php artisan schedule:run >> /dev/null 2>&1`. Without it, events are still sent right after each change, but failed ones are not retried and old ones are not pruned.
3. In `.env`: `FIELD_WEBHOOK_URL=https://<field-api base>/api/v1/erp/webhook`, `FIELD_WEBHOOK_SECRET=<long random string, the same value as field-api's ERP_WEBHOOK_SECRET>`, then `FIELD_WEBHOOK_ENABLED=true`. Run `php artisan config:cache && php artisan route:cache`.
4. Check: change a test customer's address and run `php artisan field-webhook:dispatch`; it prints how many were sent and failed. `field_webhook_events.last_error` shows why a send failed.

To switch off, set `FIELD_WEBHOOK_ENABLED=false` and run `php artisan config:cache`. Recording and sending stop at once; the table can stay.

## Performance: `GET /api/field/v1/performance`

Added 2026-11-30. Read-only, same bearer token, on whenever the API is on. Sales and collections per branch and per
employee for a period, for the field app's targets and HR screens.

| Query | Meaning |
|---|---|
| `from`, `to` | required, `YYYY-MM-DD`, both inclusive, `to` ≥ `from`, at most 366 days |
| `branch_id` | optional: one branch (the invoice's branch) |
| `employee_id` | optional: only that employee's sales (invoice referrer) and collections (collecting employee) |

Errors: 422 `VALIDATION_FAILED` with the field messages in `error.details`.

**What is counted.**

- **Sales**: invoices counted as sales in the ERP (status `posted`, plus `active` installment invoices), dated
  (`invoice_date`) in the period, without fully returned ones (status `returned`, or every line returned); drafts and
  cancelled invoices are left out. Credited to the invoice referrer (`sales_invoices.referrer_id`), amount =
  `grand_total`, split by sale type (`cash` = the ERP's `default`, `credit`, `installment`).
- **Collections**: inbound payments dated (`payment_date`) in the period, on the same set of invoices, counted by
  the amount allocated to the invoice (the cash part; settlement discounts are not money in). Credited to the
  collecting employee (`payments.referrer_employee_id`), not to the user who keyed it, so field-app money shows
  under the person who collected it. Refunds (outbound) are left out. Kinds:
  `down_payment` (installment advance), `at_sale` (taken when the invoice was posted), `installment` (later
  payments on installment invoices), `due` (later payments on credit or cash invoices). Channel: `field_app`
  (recorded through `POST /payments`) or `office` (everything else).
- **Unattributed**: sales with no referrer and collections with no collecting employee (or one that no longer
  exists). Without `employee_id`, for every figure in a branch: sum of `employees` + `unattributed` = `totals`, and the
  sum of the branches = the top `totals`.

Payments recorded before 2026-11-30 have no `source` until `php artisan payments:backfill-attribution` has run (see
`docs/hr/payment-attribution.md`). Until then such a payment counts as `office`, except an old field-app payment
(notes start with `[field_app]`), which already counts as `field_app`, and an advance payment (by its reference); an
old payment taken at posting counts as `due` instead of `at_sale`.

```json
{"data":{"from":"2026-11-01","to":"2026-11-30","branch_id":null,"employee_id":null,"currency":"BDT",
 "totals":{"sales":{...},"collections":{...}},
 "branches":[{"branch_id":3,"branch_code":"B03","branch_name":"Bhanga",
   "totals":{"sales":{...},"collections":{...}},
   "unattributed":{"sales":{...},"collections":{...}},
   "employees":[{"employee_id":12,"employee_code":"EMP-00012","name":"Rahim Uddin","user_id":40,
     "sales":{"count":3,"amount":"61000.00",
       "cash":{"count":1,"amount":"15000.00"},"credit":{"count":0,"amount":"0.00"},"installment":{"count":2,"amount":"46000.00"}},
     "collections":{"amount":"23500.00","field_app":"18000.00","office":"5500.00",
       "down_payment":{"amount":"5000.00","field_app":"0.00","office":"5000.00","payment_count":2},
       "at_sale":{"amount":"0.00","field_app":"0.00","office":"0.00","payment_count":0},
       "installment":{"amount":"18000.00","field_app":"18000.00","office":"0.00","payment_count":9},
       "due":{"amount":"500.00","field_app":"0.00","office":"500.00","payment_count":1}}}]}]}}
```

Money is a string with two decimals, as elsewhere in this API. `payment_count` counts payments per kind and channel
(a payment split over two invoices of different kinds counts in each). Branches and employees are ordered by id.

**Files.** `app/Http/Controllers/Api/Field/FieldPerformanceController.php`,
`app/Services/FieldApi/FieldPerformanceReport.php`, the route in `routes/field-api.php`,
`tests/Feature/FieldApi/FieldPerformanceTest.php`.

## Changes

- **2026-11-30, performance endpoint and payment attribution.** New `GET /performance` (above). Field collections
  are now saved with `payments.source = field_app` and `payments.branch_id` (the invoice's branch); see
  `docs/hr/payment-attribution.md` for the two new payment columns and the backfill command. No change to amounts,
  allocations, postings or the existing endpoints' answers.
- **2026-11-30, change webhooks.** New, off by default: see "Change webhooks" above. Adds the table
  `field_webhook_events`, `GET /changes`, the command `field-webhook:dispatch` (scheduled every minute) and the
  `.env` names `FIELD_WEBHOOK_ENABLED`, `FIELD_WEBHOOK_URL`, `FIELD_WEBHOOK_SECRET`, `FIELD_WEBHOOK_COALESCE_SECONDS`.
  No existing table, money logic or behaviour changes.
- **2026-11-22, collector without an ERP employee (field-api contract 1.35.0, ADR-049 there).** `POST /payments` takes
  `collector_employee_id` OR `collector_name` (at least one; 422 `VALIDATION_FAILED` without both). A given employee id must
  still be an active employee (`COLLECTOR_NOT_LINKED` otherwise). Without one, the payment is made with an empty referrer
  (`payments.referrer_employee_id` is nullable; the ERP's own advance payments already do this, and the reports show such
  payments under "none"), `reference_no` is the collector's name and the notes say `Collected by <name> (no ERP employee)`,
  so the office always sees who collected it. The customer read returns that name as `collector_name` for such field
  payments. Only `FieldPaymentController`, `FieldPaymentIntake` and `FieldCustomerPresenter` change: no table, migration,
  route, model, setting or office screen. The idempotency hash is unchanged for requests that send an employee id.
- **2026-11-18, invoice viewer (field-api contract 1.14.0).** The customer read adds, all read-only and additive:
  invoice `subtotal`, `tax_total`, `settlement_discount` (discounts given with live inbound payments) and `refunded`
  (refunds of returns that were not rolled back); per line item `unit_price`, `discount_amount`, `service_charge`,
  `tax_amount`; per installment plan `penalty_rate`; per schedule line `written_off` (from
  `installment_writeoff_allocations`) and `payments` (from `installment_payment_allocations`: payment id, number,
  date and the amount that went to that line, oldest first; removed payments are left out). No table, route,
  model or setting changes, and no migration. Invoices imported from DiziCashier (`S-…`) were paid without
  allocation rows, so their lines come with an empty `payments` list.

## Tests

```bash
php artisan test tests/Feature/FieldApi
```

All 25 pass (`php artisan test tests/Feature/FieldApi`; 12 of them in `FieldWebhookTest`, 3 in `FieldPerformanceTest`). The 2026-11-22 change touches only the three field API files above.
