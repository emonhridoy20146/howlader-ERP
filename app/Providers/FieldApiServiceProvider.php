<?php

namespace App\Providers;

use App\Http\Middleware\AuthenticateFieldApiToken;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\InstallmentPlan;
use App\Models\InstallmentSchedule;
use App\Models\InvoiceDebtWriteoff;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\ReturnOrder;
use App\Models\SalesInvoice;
use App\Observers\FieldApi\FieldWebhookObserver;
use App\Services\FieldApi\FieldWebhookRecorder;
use App\Services\FieldApi\FieldWebhookSender;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Self-contained Field Operations integration API (/api/field/v1).
 * Registers its own routes and rate limiter; touches no existing route, table or service.
 * The routes answer 404 until FIELD_API_ENABLED=true (checked per request by the middleware).
 * Also registers the change-webhook observers; they do nothing until FIELD_WEBHOOK_ENABLED=true.
 */
class FieldApiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(FieldWebhookRecorder::class);
        $this->app->singleton(FieldWebhookSender::class);
    }

    public function boot(): void
    {
        foreach ([Customer::class, Employee::class, SalesInvoice::class, ReturnOrder::class, Payment::class,
            PaymentAllocation::class, InstallmentSchedule::class, InstallmentPlan::class, InvoiceDebtWriteoff::class] as $model) {
            $model::observe(FieldWebhookObserver::class);
        }

        RateLimiter::for('field-api', fn (Request $request) => Limit::perMinute((int) config('field_api.rate_per_minute', 300))
            ->by('field-api|'.sha1((string) $request->bearerToken())));

        if (! $this->app->routesAreCached()) {
            Route::prefix('api/field/v1')
                ->middleware([AuthenticateFieldApiToken::class, 'throttle:field-api', SubstituteBindings::class])
                ->name('field-api.')
                ->group(base_path('routes/field-api.php'));
        }
    }
}
