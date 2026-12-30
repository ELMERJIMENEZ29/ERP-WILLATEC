<?php

namespace App\Providers;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        if ($this->app->environment('testing') || defined('WILLATEC_TEST_RUN') || defined('PHPUNIT_COMPOSER_INSTALL')) {
            // Laravel combina las conexiones de fábrica con las del proyecto.
            $config = $this->app['config'];
            $config->set('database.connections', array_intersect_key($config->get('database.connections'), ['pgsql_testing' => true]));
            \App\Services\TestingDatabaseGuard::check($this->app);
        }

        \Illuminate\Support\Facades\Event::listen(\Illuminate\Console\Events\CommandStarting::class, function ($event) {
            if (! in_array($event->command, ['migrate:fresh', 'migrate:refresh', 'migrate:reset', 'migrate:rollback', 'db:wipe', 'db:truncate'], true)) {
                return;
            }
            if ($this->app->environment('local', 'testing') || config('database.connections.'.config('database.default').'.database') === 'erp_willatec' || defined('WILLATEC_TEST_RUN') || defined('PHPUNIT_COMPOSER_INSTALL')) {
                $target = $event->input->getParameterOption('--database', null);
                \App\Services\TestingDatabaseGuard::check($this->app, $target);
            }
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::before(function ($user) {
            return $user->hasRole('superadmin') ? true : null;
        });
    }
}
