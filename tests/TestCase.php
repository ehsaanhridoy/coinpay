<?php

namespace EhsaanHridoy\CoinPay\Tests;

use EhsaanHridoy\CoinPay\CoinPayServiceProvider;
use EhsaanHridoy\CoinPay\Facades\CoinPay;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    /**
     * @param  Application  $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            CoinPayServiceProvider::class,
        ];
    }

    /**
     * @param  Application  $app
     * @return array<string, class-string>
     */
    protected function getPackageAliases($app): array
    {
        return [
            'CoinPay' => CoinPay::class,
        ];
    }

    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);

        $app['config']->set('coin-pay.enabled', true);
        $app['config']->set('coin-pay.reference_prefix', 'CP');

        $app['config']->set('coin-pay.networks.bep20.enabled', true);
        $app['config']->set('coin-pay.networks.bep20.wallet_address', '0x1111111111111111111111111111111111111111');
        $app['config']->set('coin-pay.networks.bep20.rpc_endpoints', ['https://rpc.example.test']);

        $app['config']->set('coin-pay.networks.trc20.enabled', true);
        $app['config']->set('coin-pay.networks.trc20.wallet_address', 'T9yD14Nj9j7xAB4dbGeiX9h8unkKHxuWwb');

        $app['config']->set('coin-pay.networks.ltc.enabled', true);
        $app['config']->set('coin-pay.networks.ltc.wallet_address', 'ltc1qxy2kgdygjrsqtzq2n0yrf2493p83kkfjhx0wlh');
        $app['config']->set('coin-pay.networks.ltc.fallback_rate', 100.00);
    }

    protected function defineDatabaseMigrations(): void
    {
        Schema::create('test_users', function (Blueprint $table): void {
            $table->id();
            $table->string('email')->unique();
            $table->decimal('balance', 16, 4)->default(0);
            $table->timestamps();
        });

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }
}
