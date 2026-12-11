<?php

namespace Modules\Billing\Providers;

use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Modules\Billing\Contracts\PaymentGatewayInterface;
use Modules\Billing\Services\BillingOwners;
use Modules\Billing\Services\PaymentGatewayManager;
use Saucebase\Core\Providers\ModuleServiceProvider;

class BillingServiceProvider extends ModuleServiceProvider
{
    public function register(): void
    {
        parent::register();

        $this->app->singleton(PaymentGatewayManager::class);

        $this->app->bind(PaymentGatewayInterface::class, function ($app) {
            return $app->make(PaymentGatewayManager::class)->driver();
        });

        $this->app->singleton(BillingOwners::class);
    }

    public function boot(): void
    {
        parent::boot();

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            // One run at a time, on one replica; a run killed mid-way frees its lock after an
            // hour, not the default day.
            foreach (config('billing.schedule', []) as $command => $cron) {
                $schedule->command($command)->cron($cron)->withoutOverlapping(60)->onOneServer();
            }
        });
    }

    protected function shareInertiaData(): void
    {
        Inertia::share(
            'billing.plan',
            fn () => $this->app
                ->make(BillingOwners::class)
                ->for(Auth::user() instanceof User ? Auth::user() : null)
                ?->planName()
        );
    }

    /**
     * Register config.
     */
    protected function registerConfig(): void
    {
        parent::registerConfig();

        $this->mergeConfigFrom(module_path('billing', 'config/services.php'), 'services');
    }
}
