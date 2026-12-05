<?php

namespace EhsaanHridoy\CoinPay;

use EhsaanHridoy\CoinPay\Console\Commands\VerifyCoinPayInvoicesCommand;
use Illuminate\Support\ServiceProvider;

class CoinPayServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/coin-pay.php', 'coin-pay');

        $this->app->singleton(CoinPayManager::class, fn (): CoinPayManager => new CoinPayManager);
        $this->app->alias(CoinPayManager::class, 'coin-pay');
    }

    public function boot(): void
    {
        if ((bool) config('coin-pay.load_migrations', true)) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/coin-pay.php' => config_path('coin-pay.php'),
            ], 'coin-pay-config');

            $this->publishes([
                __DIR__.'/../database/migrations' => database_path('migrations'),
            ], 'coin-pay-migrations');

            $this->commands([
                VerifyCoinPayInvoicesCommand::class,
            ]);
        }
    }
}
