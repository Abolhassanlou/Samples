<?php

namespace Modules\Chat\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Chat\Console\Commands\PurgeTeamChats;
use Modules\Chat\Observers\AssignmentObserver;
use Modules\Chat\Observers\EventTeamMemberObserver;
use Modules\Chat\Observers\EventTeamObserver;
use Modules\Shift\Models\Assignment;
use Modules\Shift\Models\EventTeam;
use Modules\Shift\Models\EventTeamMember;

class ChatServiceProvider extends ServiceProvider
{
    protected string $moduleName = 'Chat';

    protected string $moduleNameLower = 'chat';

    public function boot(): void
    {
        $this->registerConfig();
        $this->registerRoutes();
        $this->registerObservers();
        $this->registerScheduledCleanup();
        // Deliberately NOT calling loadMigrationsFrom() — see Authentication
        // module's README for why. Migrations live in `database/tenant-migrations`
        // and are picked up only by `php artisan tenants:migrate`.
    }

    public function register(): void
    {
        //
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

    /**
     * Nightly: delete team chats whose retention time is over (see
     * PurgeTeamChats). Needs the usual `schedule:run` cron entry; to try it
     * by hand run `php artisan chat:purge-team-chats`.
     */
    protected function registerScheduledCleanup(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->commands([PurgeTeamChats::class]);

        $this->app->booted(function () {
            $this->app->make(Schedule::class)->command(PurgeTeamChats::class)->dailyAt('03:15');
        });
    }

    /**
     * Shift has no idea this module exists — same "observe from the
     * outside" pattern the Notification module uses on Shift/Assignment,
     * and Transaction uses on Payment's WorkLog.
     */
    protected function registerObservers(): void
    {
        Assignment::observe(AssignmentObserver::class);
        // Each Event team gets its own group chat, kept in step with its members.
        EventTeamMember::observe(EventTeamMemberObserver::class);
        EventTeam::observe(EventTeamObserver::class);
    }
}
