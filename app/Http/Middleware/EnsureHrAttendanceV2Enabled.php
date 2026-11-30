<?php

namespace App\Http\Middleware;

use App\Services\Hr\AttendanceDayService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** HR attendance v2 routes answer 404 until HR_ATTENDANCE_V2_ENABLED=true. */
class EnsureHrAttendanceV2Enabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! AttendanceDayService::enabled()) {
            return $request->expectsJson() || $request->is('api/*')
                ? response()->json(['message' => 'Not found.', 'error' => ['code' => 'NOT_FOUND']], 404)
                : abort(404);
        }

        return $next($request);
    }
}
