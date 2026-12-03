<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * One change notice for the field system (outbox row). Written after the ERP transaction commits,
 * sent by FieldWebhookSender, listed by GET /api/field/v1/changes. Ids only, never PII or amounts.
 */
class FieldWebhookEvent extends Model
{
    use HasUuids;

    public const CUSTOMER_CREATED = 'customer.created';

    public const CUSTOMER_UPDATED = 'customer.updated';

    public const SALES_INVOICE_POSTED = 'sales_invoice.posted';

    public const SALES_INVOICE_UPDATED = 'sales_invoice.updated';

    public const SALES_INVOICE_CANCELLED = 'sales_invoice.cancelled';

    public const SALES_INVOICE_RETURNED = 'sales_invoice.returned';

    public const PAYMENT_CREATED = 'payment.created';

    public const PAYMENT_UPDATED = 'payment.updated';

    public const PAYMENT_DELETED = 'payment.deleted';

    public const PAYMENT_REALLOCATED = 'payment.reallocated';

    public const INSTALLMENT_SCHEDULE_CHANGED = 'installment_schedule.changed';

    public const INSTALLMENT_SCHEDULE_WRITTEN_OFF = 'installment_schedule.written_off';

    public const EMPLOYEE_CREATED = 'employee.created';

    public const EMPLOYEE_UPDATED = 'employee.updated';

    /** HR attendance v2: a day changed for this employee (punch, correction). */
    public const ATTENDANCE_CHANGED = 'attendance.changed';

    /** HR attendance v2: shift / weekly off / holiday / duty-rate setting changed (branchId or employeeId). */
    public const HR_SETTINGS_CHANGED = 'hr_settings.changed';

    /** Payroll v2: an employee's payslip, advance or target changed (employeeId, + branchId for context). */
    public const PAYROLL_CHANGED = 'payroll.changed';

    /** Id fields a payload may carry, in body order. */
    public const ID_FIELDS = ['customerId', 'salesInvoiceId', 'paymentId', 'employeeId', 'branchId'];

    /**
     * Non-id fields a payload may carry, with the exact shape allowed (anything else is dropped, so no PII or
     * amounts can leak): attendance.changed from a correction names the day and who made it.
     */
    public const STRING_FIELDS = [
        'date' => '/^\d{4}-\d{2}-\d{2}$/',
        'channel' => '/^(erp|field_api)$/',
    ];

    public const UPDATED_AT = null;

    protected $table = 'field_webhook_events';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = [
        'id', 'type', 'dedupe_key', 'payload', 'attempts', 'next_attempt_at', 'sent_at', 'last_error', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'attempts' => 'integer',
            'next_attempt_at' => 'datetime',
            'sent_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function newUniqueId(): string
    {
        return (string) Str::uuid7();
    }

    /**
     * The JSON body sent to the field system and listed by /changes:
     * {id, type, occurredAt, customerId?, salesInvoiceId?, paymentId?, employeeId?, branchId?, date?, channel?}.
     *
     * @return array<string, mixed>
     */
    public function toBody(): array
    {
        $payload = (array) $this->payload;
        $body = ['id' => (string) $this->id, 'type' => (string) $this->type, 'occurredAt' => (string) ($payload['occurredAt'] ?? '')];
        foreach (self::ID_FIELDS as $field) {
            if (isset($payload[$field]) && (int) $payload[$field] > 0) {
                $body[$field] = (int) $payload[$field];
            }
        }
        foreach (self::cleanStrings($payload) as $field => $value) {
            $body[$field] = $value;
        }

        return $body;
    }

    /**
     * The allowed string fields of a payload (STRING_FIELDS), dropping anything of another shape.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, string>
     */
    public static function cleanStrings(array $payload): array
    {
        $out = [];
        foreach (self::STRING_FIELDS as $field => $pattern) {
            $v = $payload[$field] ?? null;
            if (is_string($v) && preg_match($pattern, $v) === 1) {
                $out[$field] = $v;
            }
        }

        return $out;
    }
}
