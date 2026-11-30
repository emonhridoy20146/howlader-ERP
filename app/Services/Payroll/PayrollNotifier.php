<?php

namespace App\Services\Payroll;

use App\Models\FieldWebhookEvent;
use App\Services\FieldApi\FieldWebhookRecorder;

/** Sends `payroll.changed` (employeeId, branchId) through the field webhook outbox. No-op while webhooks are off. */
class PayrollNotifier
{
    public function __construct(private readonly FieldWebhookRecorder $recorder) {}

    public function employee(int $employeeId, ?int $branchId = null): void
    {
        $this->recorder->record(FieldWebhookEvent::PAYROLL_CHANGED, array_filter(['employeeId' => $employeeId, 'branchId' => $branchId]));
    }
}
