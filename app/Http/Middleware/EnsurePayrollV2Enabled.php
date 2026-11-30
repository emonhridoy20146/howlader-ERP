<?php

namespace App\Http\Middleware;

use App\Models\PayrollRun;
use App\Services\Payroll\PayrollService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Payroll v2 routes answer 404 until PAYROLL_V2_ENABLED=true (and the tables are migrated). */
class EnsurePayrollV2Enabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! PayrollService::enabled() || ! PayrollRun::tableReady()) {
            return $request->expectsJson() || $request->is('api/*')
                ? response()->json(['message' => 'Not found.', 'error' => ['code' => 'NOT_FOUND']], 404)
                : abort(404);
        }

        return $next($request);
    }
}
