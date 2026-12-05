<?php

namespace Sario\CoinPay;

use Illuminate\Support\ServiceProvider;
use Sario\CoinPay\Console\Commands\VerifyCoinPayInvoicesCommand;

class CoinPayServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/coinpay.php', 'coinpay');

        $this->app->singleton(CoinPayManager::class, fn (): CoinPayManager => new CoinPayManager);
        $this->app->alias(CoinPayManager::class, 'coinpay');
    }

    public function boot(): void
    {
        if ((bool) config('coinpay.load_migrations', true)) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/coinpay.php' => config_path('coinpay.php'),
            ], 'coinpay-config');

            $this->publishes([
                __DIR__.'/../database/migrations' => database_path('migrations'),
            ], 'coinpay-migrations');

            $this->commands([
                VerifyCoinPayInvoicesCommand::class,
            ]);
        }
    }
}
