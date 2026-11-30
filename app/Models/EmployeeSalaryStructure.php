<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Payroll v2: an employee's salary components. Gross = sum of the six components. */
class EmployeeSalaryStructure extends Model
{
    public const COMPONENTS = [
        'basic_salary' => 'Basic',
        'house_rent_allowance' => 'House rent',
        'medical_allowance' => 'Medical',
        'transport_allowance' => 'Transport',
        'mobile_allowance' => 'Mobile',
        'other_allowance' => 'Other',
    ];

    protected $fillable = ['employee_id', 'basic_salary', 'house_rent_allowance', 'medical_allowance', 'transport_allowance',
        'mobile_allowance', 'other_allowance', 'notes', 'updated_by'];

    protected function casts(): array
    {
        return array_fill_keys(array_keys(self::COMPONENTS), 'decimal:2');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function gross(): float
    {
        return round(array_sum(array_map(fn ($c) => (float) $this->{$c}, array_keys(self::COMPONENTS))), 2);
    }
}
