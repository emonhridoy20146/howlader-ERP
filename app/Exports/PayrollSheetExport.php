<?php

namespace App\Exports;

use App\Models\PayrollLine;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;

/** Payroll v2: the month's sheet (selected employees) as a spreadsheet. */
class PayrollSheetExport implements FromCollection, WithHeadings, WithTitle
{
    public const COLUMNS = [
        'employee_code' => 'Code', 'name' => 'Employee', 'basic_salary' => 'Basic', 'house_rent_allowance' => 'House rent',
        'medical_allowance' => 'Medical', 'transport_allowance' => 'Transport', 'mobile_allowance' => 'Mobile',
        'other_allowance' => 'Other', 'gross_salary' => 'Gross', 'per_day_rate' => 'Per day', 'not_employed_days' => 'Not employed days',
        'absent_days' => 'Absent days', 'half_days' => 'Half days', 'small_lates' => 'Small lates',
        'small_late_deduction_days' => 'Late deduction days', 'deductions_applied' => 'Deductions', 'off_day_duties' => 'Off-day duties',
        'off_day_pay' => 'Off-day pay', 'performance_bonus' => 'Performance bonus', 'overtime_bonus' => 'Overtime bonus',
        'additions_total' => 'Additions', 'advance_outstanding' => 'Advance outstanding', 'advance_deduction' => 'Advance deducted',
        'net_salary' => 'Net', 'paid_amount' => 'Paid',
    ];

    /** @param Collection<int, PayrollLine> $lines */
    public function __construct(private readonly Collection $lines, private readonly string $title) {}

    public function collection(): Collection
    {
        return $this->lines->map(function ($l): array {
            $row = [];
            foreach (array_keys(self::COLUMNS) as $c) {
                $row[] = match ($c) {
                    'employee_code' => $l->employee?->employee_code,
                    'name' => $l->employee?->fullName(),
                    default => is_numeric($l->{$c}) ? (float) $l->{$c} : $l->{$c},
                };
            }

            return $row;
        });
    }

    public function headings(): array
    {
        return array_values(self::COLUMNS);
    }

    public function title(): string
    {
        return mb_substr($this->title, 0, 31);
    }
}
