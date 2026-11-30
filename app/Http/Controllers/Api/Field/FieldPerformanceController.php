<?php

namespace App\Http\Controllers\Api\Field;

use App\Http\Controllers\Controller;
use App\Services\FieldApi\FieldApiError;
use App\Services\FieldApi\FieldPerformanceReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

/**
 * GET /performance?from=YYYY-MM-DD&to=YYYY-MM-DD&branch_id=&employee_id=: sales and collections per branch and
 * per employee for the period (both dates inclusive, at most 366 days). Read-only; see docs/field-api/README.md.
 */
class FieldPerformanceController extends Controller
{
    public const MAX_DAYS = 366;

    public function index(Request $request, FieldPerformanceReport $report): JsonResponse
    {
        $v = Validator::make($request->query(), [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'employee_id' => ['nullable', 'integer', 'min:1'],
        ]);
        if ($v->fails()) {
            return (new FieldApiError('VALIDATION_FAILED', 'Invalid query.', 422, $v->errors()->toArray()))->toResponse();
        }

        $from = (string) $request->query('from');
        $to = (string) $request->query('to');
        if (Carbon::parse($from)->diffInDays(Carbon::parse($to)) + 1 > self::MAX_DAYS) {
            return (new FieldApiError('VALIDATION_FAILED', 'Invalid query.', 422, ['to' => ['The period may be at most '.self::MAX_DAYS.' days.']]))->toResponse();
        }

        $data = $report->build(
            $from,
            $to,
            $request->filled('branch_id') ? (int) $request->query('branch_id') : null,
            $request->filled('employee_id') ? (int) $request->query('employee_id') : null,
        );

        return response()->json(['data' => $data]);
    }
}
