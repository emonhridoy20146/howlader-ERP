<?php

namespace App\Http\Middleware;

use App\Models\InstallmentPlan;
use App\Models\ReturnOrder;
use App\Models\SalesInvoice;
use App\Support\BranchAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks opening another branch's invoice, installment plan or return by URL.
 * Runs on every authenticated web route and only acts when one of those
 * documents is bound to the route.
 */
class EnsureBranchDocumentAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        if (! $route) {
            return $next($request);
        }

        $user = $request->user();
        if (BranchAccess::allowedIds($user) === null) {
            return $next($request);
        }

        foreach ($route->parameters() as $parameter) {
            $branchId = match (true) {
                $parameter instanceof SalesInvoice => $parameter->branch_id,
                $parameter instanceof InstallmentPlan => $parameter->salesInvoice?->branch_id,
                $parameter instanceof ReturnOrder => $parameter->branch_id,
                default => false,
            };

            if ($branchId === false) {
                continue;
            }

            if ($parameter instanceof ReturnOrder && $parameter->intake_branch_id
                && BranchAccess::canAccess($user, (int) $parameter->intake_branch_id)) {
                continue;
            }

            if (! BranchAccess::canAccess($user, $branchId !== null ? (int) $branchId : null)) {
                abort(403, 'This document belongs to a branch you are not assigned to.');
            }
        }

        return $next($request);
    }
}
