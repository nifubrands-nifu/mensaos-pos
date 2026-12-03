<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(\App\Plugins\PluginManager::class);
        $this->app->bind(\App\Services\Devices\Transport::class, \App\Services\Devices\TcpTransport::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Plugin classes load from plugins/<id>/ (see PluginManager); nothing about them is known to Composer.
        $this->app->make(\App\Plugins\PluginManager::class)->registerAutoloaders();

        // Back Office sync (Phase 11): journal of sales/payments/shifts, and the published configuration applied to the running config.
        \App\Services\Sync\Journal::register();
        \App\Services\Host\ReservationSync::register();
        \App\Services\Hub\Install::applyToRuntime();     // cloud address and token from the setup wizard (before the package is read)
        \App\Services\Sync\SyncConfig::applyToRuntime();

        // No user is made on the till. Every till gets its people, the System Admin included, from the Back Office as soon as it is connected.
    }
}
