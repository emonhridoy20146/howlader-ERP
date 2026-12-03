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

## HR attendance (v2): shifts, weekly offs, holidays, punches

Added 2026-11-30. **Off by default** (`HR_ATTENDANCE_V2_ENABLED=false`): every endpoint below answers 404, the ERP
settings pages answer 404, and the attendance grid and employee profile look and behave exactly as before. When on,
the ERP is the single source of attendance truth: the field app, admin-web and the ERP screens all read the same
computed days through `App\Services\Hr\AttendanceDayService`.

Nothing existing is rewritten: `attendance_records` and salary tables are not touched (the grid keeps saving its own
rows as before). The old salary sheets do not use v2; finalizing a month's salary sheet only **locks** v2 days for that month.
Payroll v2 (below) uses v2 days, and finalizing a payroll v2 month locks them too.

### Rules (owner, 2026-11-30)

All times are Asia/Dhaka wall-clock (`config/hr_attendance.php`).

| Topic | Rule |
|---|---|
| Shift | Employee override (`hr_shifts.employee_id`) → the employee's profile check-in/out times → branch shift → default 10:00–19:00. Grace 15 min. Branch = the employee's lowest-id branch. |
| Weekly off | Employee override → branch weekdays (e.g. `["fri"]`). |
| Holiday | Issued by admin for all branches (`branch_ids: null`) or selected branches. Paid. Wins over weekly off. |
| No check-in on a working day | Absent (`pending` while the day is not over). No leave balances. A check-out with no check-in is still absent (correct it). |
| Late | From shift start to first check-in. ≤ 15 min: not late. > 15 and < 120 min: **small**. ≥ 120 min: **big** = half duty that day (`status: half_day`). |
| Late deduction (month) | `floor(small lates / 3) + 0.5 × big lates` days. Resets monthly. |
| Off-day duty | On a weekly off, first check-in **before 16:00** = off-day duty (`status: off_day_duty`), paid at the employee's rate (default 300, editable). Counts whether or not the staff pre-selected work. |
| Off-day overtime | On a weekly off, minutes after **21:00**, regardless of check-in time. |
| Normal overtime | Minutes after shift end. Shown as stats; paid manually. |
| Midnight | Punches before 04:00 belong to the previous day, so an out at 00:30 closes yesterday (overtime included). Overnight shifts (end ≤ start) end the next day. |
| Off-day plan | Staff may choose `work`/`off` for a weekly off from 2 days before (00:00) until 12:00 that day. Plan only: counting depends on check-in time. |
| Manual entry | ERP grid times (status present/half day) become manual punches `erp-grid:{employee}:{date}:in|out` and go through the same rules. Other grid statuses remove those grid punches. |
| Correction | ERP day page or `PUT /attendance-days/{employee}/{date}`: override first in / last out and/or force a status (`present` waives the late penalty; `half_day` replaces it; `absent`, `holiday`, `weekly_off`; `auto` = rules decide). A reason is required; every correction is kept in `attendance_day_corrections` (who, when, why, before/after). |
| Lock | Once the month's salary sheet is finalized, its days are frozen on next read (`locked: true`) and corrections answer 409 `LOCKED`. Punches for a locked day are stored but do not change it. |

Day `status`: `present`, `half_day`, `absent`, `holiday`, `weekly_off`, `off_day_duty`, `pending`, `not_employed`.
Month `payable_days` = present + half days + holidays + weekly offs (incl. off-day duties) − late deduction days − 0.5 × manual half days.

### Permissions

- Reads need only the field token. **Every write** needs the integration user to hold `field-api.hr-write`
  (403 `FORBIDDEN` otherwise). Grant it to the integration role in the ERP role editor; it is separate from `payment.create`.
- ERP screens: viewing follows attendance access (`attendance-record.view-any`); changing rules needs
  `hr-attendance-settings.manage`; correcting a day needs `attendance-record.correct`.

### Endpoints (`/api/field/v1`, bearer token)

| Method & path | Body / query | Answer |
|---|---|---|
| `GET /shifts` | | `data[]`: `{id, scope: branch\|employee, branch_id, employee_id, start_time, end_time, grace_minutes, updated_at}`, `defaults` |
| `PUT /shifts` | `{items:[{branch_id \| employee_id, start_time:"HH:MM", end_time, grace_minutes?}]}`; `{employee_id, clear:true}` removes an override | the saved rows |
| `GET /weekly-offs` | | `data[]`: `{id, scope, branch_id, employee_id, weekdays:["fri"]}` |
| `PUT /weekly-offs` | `{items:[{branch_id \| employee_id, weekdays:["sun".."sat"]}]}` or `clear:true` | the saved rows |
| `GET /holidays` | `year` or `from`/`to` | `data[]`: `{id, date, name, branch_ids: null\|[ids]}` |
| `PUT /holidays` | `{items:[{id?, date, name, branch_ids?}]}` (no id = new; `branch_ids` empty/absent = all); `{id, delete:true}` | the saved rows |
| `GET /hr-employee-rules` | | `{employee_id, off_day_duty_rate, is_default}` per employee |
| `PUT /hr-employee-rules` | `{items:[{employee_id, off_day_duty_rate: number\|null}]}` (null = default) | as GET |
| `POST /attendance-events` | `{events:[{client_id, employee_id, type: in\|out\|break_start\|break_end, at: ISO-8601, source?: app\|manual\|system, lat?, lng?, accuracy_m?, selfie_url?, device?, note?}]}` (≤ 500) | per event `{client_id, status: created\|duplicate, id, attendance_date, locked}` |
| `GET /attendance-days` | `from`, `to` (≤ 62 days, default today), `employee_id` or `branch_id` (default all active) | `data[]`: day (below) |
| `PUT /attendance-days/{employee}/{date}` | `{first_in?: "HH:MM"\|ISO\|null, last_out?, status?: auto\|present\|absent\|half_day\|holiday\|weekly_off, reason, actor_name?}` | the corrected day |
| `GET /attendance-summary` | `month=YYYY-MM`, `employee_id` or `branch_id` | per employee: `present_days, absent_days, half_days, manual_half_days, holidays, weekly_offs, off_day_duties, pending_days, small_lates, big_lates, late_deduction_days, overtime_normal_min, overtime_off_day_min, overtime_days, payable_days, off_day_duty_rate, off_day_duty_pay, locked` |
| `GET /off-day-plans` | `from`, `to`, `employee_id` or `branch_id` | `{employee_id, date, choice, chosen_at, source}` |
| `PUT /off-day-plans` | `{employee_id, date, choice: work\|off}` | the plan; 422 `PLAN_WINDOW_CLOSED` / `NOT_OFF_DAY` |

Punch `client_id` makes the batch idempotent: a repeat answers `duplicate` with the first event's id (the first one wins).
A punch more than 10 minutes in the future is refused (422). Send `at` with its offset; the ERP converts to Dhaka time.
`actor_name` records who corrected a day in admin-web (the ERP user is the integration user).

A day:

```json
{"employee_id":7,"date":"2026-11-23","status":"present","day_kind":"working","branch_id":3,"holiday_name":null,
 "shift_start":"10:00","shift_end":"19:00","first_in":"2026-11-23T10:30:00+06:00","last_out":"2026-11-23T20:00:00+06:00",
 "late_min":30,"late_kind":"small","half_day":false,"off_day_duty":false,"overtime_min":60,"plan_choice":null,
 "source":"app","correction":null,"locked":false}
```

`source`: `app`, `manual`, `system`, `mixed`, `correction` or `none`. `correction` (when set): `{status, first_in, last_out, reason, by_user_id, by_name, at, channel}`; `channel` is
where the latest correction was made, `erp` (ERP day page) or `field_api` (`PUT /attendance-days`), `null` for corrections
made before 2026-12-04.

Errors use the usual shape `{message, error:{code, details}}`: `VALIDATION_FAILED` (422), `FORBIDDEN` (403),
`NOT_FOUND` (404), `LOCKED` (409), `FUTURE_DATE`, `PLAN_WINDOW_CLOSED`, `NOT_OFF_DAY` (422).

### Webhooks

With `FIELD_WEBHOOK_ENABLED=true` the existing outbox also sends:

| `type` | When | Ids |
|---|---|---|
| `attendance.changed` | a punch was stored, a day corrected or an off-day plan set | `employeeId`, `branchId`; a correction also sends `date` (`Y-m-d`) and `channel` (`erp` or `field_api`) |
| `hr_settings.changed` | a branch shift / weekly off changed, or a holiday for that branch (all-branch holidays send one per active branch) | `branchId` |
| `hr_settings.changed` | an employee's shift / weekly off override or duty rate changed | `employeeId` (+ `branchId` for context) |

Re-read `/attendance-days` (or `/shifts`, `/weekly-offs`, `/holidays`) for the ids given. A correction notice names
its day, so corrections of different days are separate notices (not coalesced); `channel: field_api` is field-api's own
correction coming back and can be ignored there. `date` and `channel` are the only non-id fields a body may carry
(`FieldWebhookEvent::STRING_FIELDS`, exact shapes; anything else is dropped). Days computed from a settings
change are refreshed on the next read; no bulk recompute runs.

### ERP screens

- **HR · Attendance** (grid): with v2 on, extra columns Computed status, In/out, Late, Overtime and a Details link; a
  "Shifts, offs & holidays" button.
- **Shifts, offs & holidays** (`/hr/attendance/v2/settings`): branch defaults, employee overrides (shift, weekly off,
  off-day duty rate), holidays for all or selected branches.
- **Attendance day** (`/hr/attendance/v2/days/{employee}/{date}`): computed day, punches with source/device/location,
  correction form and correction history.
- **Employee profile**: this month's attendance summary, and overtime (days, normal, off-day, total) for this month and
  the last 6 months with the monthly average and off-day duty count.

### Tables (one migration, new tables only)

`database/migrations/2026_11_30_100001_create_hr_attendance_v2_tables.php`: `hr_shifts`, `hr_weekly_offs`,
`hr_holidays`, `hr_employee_rules`, `off_day_plans`, `attendance_events`, `attendance_days`,
`attendance_day_corrections`. `down()` drops only these.

### Files

New: `config/hr_attendance.php`, `app/Services/Hr/{AttendanceRulesService, AttendanceDayService, HrSettingsService,
AttendanceGridBridge, HrAttendanceException}.php`, `app/Models/{HrShift, HrWeeklyOff, HrHoliday, HrEmployeeRule,
OffDayPlan, AttendanceEvent, AttendanceDay, AttendanceDayCorrection}.php`, `app/Casts/DateOnly.php`,
`app/Http/Controllers/Api/Field/FieldHrAttendanceController.php`, `app/Http/Controllers/HrAttendanceV2Controller.php`,
`app/Http/Middleware/EnsureHrAttendanceV2Enabled.php`, `resources/views/hr/attendance-v2/*`, tests
`tests/Unit/AttendanceRulesServiceTest.php`, `tests/Feature/FieldApi/FieldHrAttendanceApiTest.php`,
`tests/Feature/HrAttendanceV2Test.php`.

Small hooks in existing files: routes (`routes/field-api.php`, `routes/web.php`), three permissions in
`config/permissions.php`, two calls in `AttendanceController` (computed columns, grid → punches; both no-ops while off),
the grid view's extra columns, one `@includeWhen` in `hr/employees/show.blade.php`, the two webhook types in
`FieldWebhookEvent` / `FieldWebhookRecorder`, and `FieldApiError::render()`.

### Turn it on (production)

1. Back up the database, deploy, run `php artisan migrate` (creates only the tables above).
2. Run `php artisan permissions:sync` (or the usual permission sync) so the three new permissions exist, then give
   `field-api.hr-write` to the field integration role and `hr-attendance-settings.manage` / `attendance-record.correct`
   to the HR roles that need them.
3. Set branch shifts and weekly offs on **HR · Attendance → Shifts, offs & holidays** (or `PUT /shifts`, `/weekly-offs`).
4. `.env`: `HR_ATTENDANCE_V2_ENABLED=true`, then `php artisan config:cache && php artisan route:cache`.

To switch off, set it back to `false` and cache the config: the endpoints and pages answer 404 and the grid is as before;
the tables can stay.

## Payroll v2: payslips, advances, employee targets

Added 2026-11-30. **Off by default** (`PAYROLL_V2_ENABLED=false`): every endpoint below answers 404 `NOT_FOUND`. Rules,
screens, GL and deploy steps: `docs/hr/payroll-v2.md`. Reads need only the field token; `PUT /employee-targets` also
needs `field-api.hr-write` (403 `FORBIDDEN` otherwise).

| Method & path | Query / body | Answer |
|---|---|---|
| `GET /payroll/{year}/{month}/lines` | `employee_id?` | `data[]`: payslip lines (below); `meta`: `{month, status: draft\|finalized, finalized_at, totals:{gross, deductions, additions, advance_deduction, net}}`. 404 `NOT_FOUND` when the month has no payroll |
| `GET /advances` | `employee_id?` | `data[]`: `{id, employee_id, date, amount, planned_monthly_deduction, wallet_id, notes, created_at}`; `balances[]`: `{employee_id, advanced, recovered, outstanding, planned_next_deduction}` (recovered = deducted on finalized payrolls) |
| `GET /employee-targets` | `month=YYYY-MM` (default this month), `employee_id?` | `data[]`: `{employee_id, month, sales_target, collection_target, notes, updated_at}` (null = no target of that kind) |
| `PUT /employee-targets` | `{items:[{employee_id, month: "YYYY-MM", sales_target?, collection_target?, notes?}]}` (≤ 500; both null/absent = remove) | the saved rows, or `{employee_id, month, removed: true}` |
| `GET /employee-performance` | `month=YYYY-MM`, `employee_id?` | `data[]`: `{employee_id, month, sales_target, collection_target, sales, collections, sales_achievement_pct, collection_achievement_pct, branches:[{branch_id, branch_name, sales, sales_count, collections}]}` |

Targets are one total per employee and month across all branches. Achievement uses the same counting as
`GET /performance` (sales by invoice referrer, collections by collecting employee); `%` is null without a target.

A payslip line:

```json
{"id":41,"month":"2026-11","status":"finalized","finalized_at":"2026-12-02T10:00:00+06:00","employee_id":7,
 "employee_code":"EMP-00007","name":"Rahim Uddin","branch_id":3,
 "components":{"basic_salary":"10000.00","house_rent_allowance":"5000.00","medical_allowance":"1000.00",
   "transport_allowance":"1000.00","mobile_allowance":"500.00","other_allowance":"500.00"},
 "gross":"18000.00","per_day_rate":"600.00",
 "attendance":{"days_in_month":30,"not_employed_days":0,"absent_days":2,"half_days":1,"small_lates":4,
   "small_late_deduction_days":1,"holidays":1,"weekly_offs":4,"off_day_duties":1,"pending_days":0},
 "deductions":{"absent":"1200.00","half_day":"300.00","late":"600.00","not_employed":"0.00","total":"2100.00","applied":"2100.00","capped":false},
 "additions":{"off_day_rate":"300.00","off_day_pay":"300.00","performance_bonus":"0.00","overtime_bonus":"0.00","total":"300.00"},
 "advance":{"outstanding":"3000.00","planned":"1000.00","deduction":"1000.00","carried_forward":"2000.00"},
 "net":"15200.00","paid":"0.00","unpaid":"15200.00",
 "stats":{"present_days":24,"overtime_days":0,"overtime_hours":0,"overtime_avg_min_per_day":0,"sales_target":"50000.00",
   "sales":"12500.00","sales_achievement_pct":25,"collections":"0.00","collection_achievement_pct":null,"branches":[...]},
 "manual":["performance_bonus"],"updated_at":"2026-12-01T09:00:00+06:00"}
```

`manual` lists the values an admin set by hand (each with a reason in the ERP). A draft line can still change; show
`status` to staff.

**Webhook.** With `FIELD_WEBHOOK_ENABLED=true` the outbox also sends `payroll.changed` with `employeeId` (+ `branchId`)
when the employee's line is calculated, edited, finalized or paid, an advance is given, or their target changes. Re-read
`/payroll/{year}/{month}/lines?employee_id=`, `/advances` or `/employee-targets` for that employee (the event carries no month).

**Files.** `app/Http/Controllers/Api/Field/FieldPayrollController.php`, `app/Http/Middleware/EnsurePayrollV2Enabled.php`,
the routes in `routes/field-api.php`, `tests/Feature/FieldApi/FieldPayrollApiTest.php`.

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

- **2026-12-04, correction channel.** Additive: `attendance_days.correction_channel` (nullable, `erp` | `field_api`,
  migration `2026_12_04_000001_add_correction_channel_to_attendance_days`), set by every correction;
  `GET /attendance-days` and `PUT /attendance-days/{employee}/{date}` return it as `correction.channel`; the
  `attendance.changed` notice of a correction adds `date` and `channel`. Lets field-api import ERP corrections as
  overrides with source `erp` and skip its own. Older field-api versions ignore the new fields.
- **2026-11-30, payroll v2.** New, off by default (`PAYROLL_V2_ENABLED`): see "Payroll v2" above and
  `docs/hr/payroll-v2.md`. Adds 7 tables, 5 field endpoints, the webhook type `payroll.changed`, ERP payroll screens and
  the permissions `payroll.view|edit|finalize|disburse|advances|targets`. Old salary sheets are not changed; a finalized
  payroll v2 month locks its attendance like a finalized salary sheet.
- **2026-11-30, HR attendance v2.** New, off by default (`HR_ATTENDANCE_V2_ENABLED`): see "HR attendance (v2)" above.
  Adds 8 tables, 14 field endpoints, the webhook types `attendance.changed` and `hr_settings.changed`, ERP settings and
  day pages, and the permissions `field-api.hr-write`, `hr-attendance-settings.manage`, `attendance-record.correct`.
  `attendance_records` and salary data are not changed.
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
php artisan test tests/Unit/AttendanceRulesServiceTest.php tests/Feature/HrAttendanceV2Test.php
php artisan test tests/Feature/PayrollV2ServiceTest.php tests/Feature/PayrollV2PagesTest.php
```

All 25 pass (`php artisan test tests/Feature/FieldApi`; 12 of them in `FieldWebhookTest`, 3 in `FieldPerformanceTest`). The 2026-11-22 change touches only the three field API files above.
