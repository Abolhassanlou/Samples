<?php

namespace Modules\Shift\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Employee\Contracts\ReservedTimeProvider;
use Modules\Shift\Console\Commands\SendShiftReminders;
use Modules\Shift\Models\Assignment;
use Modules\Shift\Observers\AssignmentTeamObserver;
use Modules\Shift\Services\ReservedTimes;

class ShiftServiceProvider extends ServiceProvider
{
    protected string $moduleName = 'Shift';

    protected string $moduleNameLower = 'shift';

    public function boot(): void
    {
        $this->registerConfig();
        $this->registerRoutes();
        $this->registerViews();
        $this->registerCommands();
        $this->registerSchedule();
        // A worker whose assignment ends leaves their team that day.
        Assignment::observe(AssignmentTeamObserver::class);
        // Deliberately NOT calling loadMigrationsFrom() — see Authentication
        // module's README for why. Migrations live in `database/tenant-migrations`
        // and are picked up only by `php artisan tenants:migrate`.
    }

    public function register(): void
    {
        // Employee's availability editor refuses to drop hours a worker is
        // already booked into, but only knows the ReservedTimeProvider
        // contract — what counts as "booked" (an active Assignment) is
        // Shift's to say. Plain bind(), not bindIf(): Employee registers a
        // do-nothing default with bindIf(), and this must replace it.
        $this->app->bind(ReservedTimeProvider::class, ReservedTimes::class);
    }

    protected function registerConfig(): void
    {
        $this->publishes([
            module_path($this->moduleName, 'config/config.php') => config_path($this->moduleNameLower.'.php'),
        ], 'config');

        $this->mergeConfigFrom(
            module_path($this->moduleName, 'config/config.php'), $this->moduleNameLower
        );
    }

    protected function registerViews(): void
    {
        $this->loadViewsFrom(module_path($this->moduleName, 'resources/views'), $this->moduleNameLower);
    }

    protected function registerCommands(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([SendShiftReminders::class]);
        }
    }

    /**
     * Registered here (like the Employee module does) so the module stays
     * self-contained. Every five minutes is plenty for "a day / an hour
     * before"; withoutOverlapping stops a slow mail server from stacking runs.
     * Needs the server's usual `schedule:run` cron entry.
     */
    protected function registerSchedule(): void
    {
        $this->app->booted(function () {
            $this->app->make(Schedule::class)
                ->command(SendShiftReminders::class)
                ->everyFiveMinutes()
                ->withoutOverlapping();
        });
    }

    protected function registerRoutes(): void
    {
        Route::middleware([
            'api',
            \Stancl\Tenancy\Middleware\InitializeTenancyBySubdomain::class,
            \Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains::class,
        ])
            ->prefix('api')
            ->group(module_path($this->moduleName, 'routes/api.php'));
    }
}
