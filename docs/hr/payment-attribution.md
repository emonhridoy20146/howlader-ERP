# Payment attribution (HR / targets plan, phase 1 "foundation")

Added 2026-11-30. Lets every payment say **which branch** it belongs to and **how it was taken**, credits money to the
**employee who collected it** (not only the login that keyed it), and links employees to their logins. Nothing here
changes an amount, an allocation, a balance, a journal or a wallet.

## What changed

| Area | Change |
|---|---|
| `payments` table | Two new nullable columns: `branch_id` (branch of the invoice the payment went to) and `source` (`office`, `field_app`, `pos_posting`, `installment_advance`, `historical`, `backfill`), plus indexes `(branch_id, payment_date)` and `(source)`. Migration `2026_11_30_000002_add_branch_and_source_to_payments_table.php` |
| New payments | Every path fills both columns: office / payment register (`office`), field app (`field_app`), payments taken while posting an invoice (`pos_posting`), installment advance at posting or by the repair tool (`installment_advance`), admin historical payments (`historical`), refunds (`office`, branch of the return) |
| Payments at posting | When the poster names no collector, the payment's collecting employee (`referrer_employee_id`) is the invoice's referrer (the salesperson). Before, it was empty. Installment advances already did this |
| Reports | *Customer payments by branch* and *Monthly collection* (screen and print) show a second table, **By collecting employee** (column "Collected by (employee)"), grouped by `referrer_employee_id`, under the existing **By collector** table (grouped by the user who keyed it, unchanged). Payments with no employee show as "No employee"; both tables add up to the same total |
| Representative-wise sales | Optional: `REPORTS_REP_SALES_INCLUDE_INSTALLMENTS=true` makes it count active installment invoices too (the same invoices the dashboard counts as sales). Default `false`: posted invoices only, as before |
| Employees | The employee form's **Linked user account** now refuses a login that another employee already has (and shows which employee in the list). `User::employee()` returns the employee linked to a login |
| Field API | `GET /api/field/v1/performance` (see `docs/field-api/README.md`) |

`source` meanings:

| `source` | Payment |
|---|---|
| `office` | Recorded in the office (invoice page, payment register, refunds); the default |
| `field_app` | Recorded by the field app through `POST /api/field/v1/payments` |
| `pos_posting` | Taken while posting the invoice (cash sale paid in full, payments entered on the post form) |
| `installment_advance` | The installment down payment ("Installment advance payment") |
| `historical` | Admin historical payment (notes start `[historical_payment]` or `[no_wallet_gl]`) |
| `backfill` | Other backfill-only rows (notes contain `[backfill]` without a historical prefix) |

## Deploy (production)

1. Back up the database.
2. Deploy the code and run `php artisan migrate`. On MySQL 8 the two columns are added instantly (nullable, no
   default, no foreign key) and the two indexes are built online, so the table is not locked for long.
3. New payments are labelled from now on. Old rows keep `NULL` until step 4; reports and the performance endpoint
   work either way (old rows count as `office`, old field-app rows are still recognised by their notes).
4. Fill old rows, ideally outside shop hours:

   ```bash
   php artisan payments:backfill-attribution --dry-run          # counts only, writes nothing
   php artisan payments:backfill-attribution --sleep=50         # chunks of 500, 50 ms pause between chunks
   ```

   It only writes `source` / `branch_id` where they are still empty, one short transaction per chunk, without
   touching `updated_at` or firing events (no webhooks). Running it again is harmless. Options: `--chunk=500`,
   `--sleep=0` (ms), `--posting-window=600` (seconds after posting in which a payment by the posting user counts as
   taken at posting).

   Rules for old rows, first match wins: a `field_payment_requests` row or notes starting `[field_app]` → `field_app`;
   notes starting `[historical_payment]` / `[no_wallet_gl]` → `historical`; notes containing `[backfill]` →
   `backfill`; reference "Installment advance payment" → `installment_advance`; created within the posting window of
   its invoice by the user who posted it → `pos_posting`; otherwise `office`. Branch = branch of the first invoice
   it is allocated to (refunds: the return order's branch).

5. Optional, only if the owner wants old at-sale payments credited to the salesperson:
   `php artisan payments:backfill-attribution --fill-posting-referrer` sets `referrer_employee_id` = invoice referrer
   on `pos_posting` payments that have no collecting employee. This changes who those old payments show under in the
   "By collecting employee" tables and the performance endpoint; nothing else.
6. Optional: `REPORTS_REP_SALES_INCLUDE_INSTALLMENTS=true` in `.env`, then `php artisan config:cache`.

Rollback: the migration's `down()` drops the indexes and the two columns; the code still runs without them only after
reverting the code too.

## Employee ↔ login

Uniqueness is checked by the form, not by a database index, so a live database that already has two employees on
one login still migrates. To find such duplicates:

```sql
SELECT user_id, COUNT(*) FROM employees WHERE user_id IS NOT NULL GROUP BY user_id HAVING COUNT(*) > 1;
```

## Tests

```bash
php artisan test tests/Feature/PaymentAttributionTest.php tests/Feature/FieldApi
```
