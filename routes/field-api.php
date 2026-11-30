<?php

use App\Http\Controllers\Api\Field\FieldChangesController;
use App\Http\Controllers\Api\Field\FieldCustomerController;
use App\Http\Controllers\Api\Field\FieldDirectoryController;
use App\Http\Controllers\Api\Field\FieldHrAttendanceController;
use App\Http\Controllers\Api\Field\FieldPaymentController;
use App\Http\Controllers\Api\Field\FieldPayrollController;
use App\Http\Controllers\Api\Field\FieldPerformanceController;
use App\Http\Middleware\EnsureHrAttendanceV2Enabled;
use App\Http\Middleware\EnsurePayrollV2Enabled;
use Illuminate\Support\Facades\Route;

/*
| Field Operations integration API v1 (prefix /api/field/v1, bearer token).
| Registered by App\Providers\FieldApiServiceProvider; answers 404 unless FIELD_API_ENABLED=true.
*/

Route::get('/health', [FieldDirectoryController::class, 'health'])->name('health');
Route::get('/branches', [FieldDirectoryController::class, 'branches'])->name('branches');
Route::get('/employees', [FieldDirectoryController::class, 'employees'])->name('employees');
Route::get('/payment-methods', [FieldDirectoryController::class, 'paymentMethods'])->name('payment-methods');

Route::get('/customers', [FieldCustomerController::class, 'index'])->name('customers.index');
Route::get('/customers/{customerId}', [FieldCustomerController::class, 'show'])->whereNumber('customerId')->name('customers.show');
Route::get('/customers/{customerId}/payments', [FieldCustomerController::class, 'payments'])->whereNumber('customerId')->name('customers.payments');

Route::post('/payments', [FieldPaymentController::class, 'store'])->name('payments.store');
Route::get('/payments/by-idempotency-key/{key}', [FieldPaymentController::class, 'byKey'])->name('payments.by-key');

Route::get('/changes', [FieldChangesController::class, 'index'])->name('changes.index');

Route::get('/performance', [FieldPerformanceController::class, 'index'])->name('performance.index');

// HR attendance v2 (404 unless HR_ATTENDANCE_V2_ENABLED=true). Writes need `field-api.hr-write`.
Route::middleware(EnsureHrAttendanceV2Enabled::class)->group(function () {
    Route::get('/shifts', [FieldHrAttendanceController::class, 'shifts'])->name('hr.shifts');
    Route::put('/shifts', [FieldHrAttendanceController::class, 'updateShifts'])->name('hr.shifts.update');
    Route::get('/weekly-offs', [FieldHrAttendanceController::class, 'weeklyOffs'])->name('hr.weekly-offs');
    Route::put('/weekly-offs', [FieldHrAttendanceController::class, 'updateWeeklyOffs'])->name('hr.weekly-offs.update');
    Route::get('/holidays', [FieldHrAttendanceController::class, 'holidays'])->name('hr.holidays');
    Route::put('/holidays', [FieldHrAttendanceController::class, 'updateHolidays'])->name('hr.holidays.update');
    Route::get('/hr-employee-rules', [FieldHrAttendanceController::class, 'employeeRules'])->name('hr.employee-rules');
    Route::put('/hr-employee-rules', [FieldHrAttendanceController::class, 'updateEmployeeRules'])->name('hr.employee-rules.update');
    Route::post('/attendance-events', [FieldHrAttendanceController::class, 'storeEvents'])->name('hr.attendance-events.store');
    Route::get('/attendance-days', [FieldHrAttendanceController::class, 'attendanceDays'])->name('hr.attendance-days');
    Route::put('/attendance-days/{employeeId}/{date}', [FieldHrAttendanceController::class, 'correctDay'])
        ->whereNumber('employeeId')->where('date', '\d{4}-\d{2}-\d{2}')->name('hr.attendance-days.correct');
    Route::get('/attendance-summary', [FieldHrAttendanceController::class, 'summary'])->name('hr.attendance-summary');
    Route::get('/off-day-plans', [FieldHrAttendanceController::class, 'plans'])->name('hr.off-day-plans');
    Route::put('/off-day-plans', [FieldHrAttendanceController::class, 'updatePlan'])->name('hr.off-day-plans.update');
});

// Payroll v2 (404 unless PAYROLL_V2_ENABLED=true). PUT /employee-targets needs `field-api.hr-write`.
Route::middleware(EnsurePayrollV2Enabled::class)->group(function () {
    Route::get('/payroll/{year}/{month}/lines', [FieldPayrollController::class, 'lines'])
        ->where(['year' => '\d{4}', 'month' => '\d{1,2}'])->name('payroll.lines');
    Route::get('/advances', [FieldPayrollController::class, 'advances'])->name('payroll.advances');
    Route::get('/employee-targets', [FieldPayrollController::class, 'targets'])->name('payroll.employee-targets');
    Route::put('/employee-targets', [FieldPayrollController::class, 'updateTargets'])->name('payroll.employee-targets.update');
    Route::get('/employee-performance', [FieldPayrollController::class, 'performance'])->name('payroll.employee-performance');
});
